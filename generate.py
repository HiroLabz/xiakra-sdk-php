"""Generate the PHP SDK with pinned OpenAPI Generator; no API server required.

Spec preparation (pruning unreachable models, dropping ``anyOf`` that contains ``{}``) is the
C# SDK's ``generate.py`` verbatim, so every SDK is generated from the same input. Generated code
lands in ``src/`` (namespace ``HiroAi``) and is listed in ``generated-files.json``; the
hand-written layer lives in ``src/Hiro/`` and is never touched here.
"""

from __future__ import annotations

import argparse
import copy
import hashlib
import json
import re
import shutil
import subprocess
import tempfile
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent
VERSION = "7.25.0"
SHA256 = "41ce4f6b07f196676439d710759fa1ced7a08066d06ff1bf314681470289efae"
# Hand-written code; a generated file may never land here.
HAND_WRITTEN = ("Hiro/",)


def prepare(spec: dict) -> dict:
    """Prune unreachable models and simplify a JSON Schema tautology for codegen."""
    spec = copy.deepcopy(spec)
    schemas = spec["components"]["schemas"]
    used: set[str] = set()

    def visit(value: object) -> None:
        if isinstance(value, dict):
            ref = value.get("$ref", "")
            if ref.startswith("#/components/schemas/"):
                name = ref.rsplit("/", 1)[1]
                if name not in used:
                    used.add(name)
                    visit(schemas[name])
            for child in value.values():
                visit(child)
        elif isinstance(value, list):
            for child in value:
                visit(child)

    visit(spec["paths"])
    spec["components"]["schemas"] = {k: v for k, v in schemas.items() if k in used}

    def simplify(value: object) -> None:
        if isinstance(value, dict):
            # anyOf containing {} accepts every JSON value, including null. The
            # generator otherwise emits a reference to a nonexistent AnyOf type.
            if {} in value.get("anyOf", []):
                del value["anyOf"]
            for child in value.values():
                simplify(child)
        elif isinstance(value, list):
            for child in value:
                simplify(child)

    simplify(spec)
    return spec


def patch_body_models(spec: dict) -> set[str]:
    """The models sent as a PATCH body: a partial update, where an unset field means keep."""
    names: set[str] = set()
    for item in spec["paths"].values():
        body = item.get("patch", {}).get("requestBody", {})
        for media in body.get("content", {}).values():
            ref = media.get("schema", {}).get("$ref", "")
            if ref.startswith("#/components/schemas/"):
                names.add(ref.rsplit("/", 1)[1])
    return names


# The generated ``ObjectSerializer::sanitizeForSerialization`` writes every property whose
# value is not null, *and* every nullable property whose value is null: it cannot tell "set to
# null" from "never set", so a PATCH that sets one field also sends ``null`` for each nullable
# sibling and the server clears them. A PATCH body model therefore records which properties a
# setter (or the constructor's ``$data``) assigned, and the serializer skips the rest. A
# required property is always written, as in the C# SDK; an explicit 0, false or null is sent.
TRACKING = """
    /** @var array<string, true> Properties a setter or the constructor assigned (generate.py). */
    private array $hiroAssigned = [];

    /** Whether a PATCH body sends this property: required, or assigned by the caller (generate.py). */
    public function hiroIsAssigned(string $property): bool
    {
        return isset($this->hiroAssigned[$property]) || in_array($property, self::HIRO_REQUIRED, true);
    }
"""
SETTER = re.compile(r"(    public function set(\w+)\(\$(\w+)\)\n    \{\n)")
SET_IF_EXISTS = (
    "    private function setIfExists(string $variableName, array $fields, $defaultValue): void\n    {\n"
)
SERIALIZER_ANCHOR = (
    "                foreach ($data::openAPITypes() as $property => $openAPIType) {\n"
)
SERIALIZER_PATCH = SERIALIZER_ANCHOR + (
    "                    // PATCH bodies omit the properties the caller never set (generate.py).\n"
    "                    if (method_exists($data, 'hiroIsAssigned') && !$data->hiroIsAssigned($property)) {\n"
    "                        continue;\n"
    "                    }\n"
)


def omit_unset_fields(source: Path, spec: dict, names: set[str]) -> None:
    """Leave a PATCH body's unset fields out of its JSON (contract item 2)."""
    serializer = source / "ObjectSerializer.php"
    text = serializer.read_text(encoding="utf-8")
    if text.count(SERIALIZER_ANCHOR) != 1:
        raise SystemExit("Generated ObjectSerializer changed shape; update generate.py")
    serializer.write_text(text.replace(SERIALIZER_ANCHOR, SERIALIZER_PATCH), encoding="utf-8")
    schemas = spec["components"]["schemas"]
    for name in sorted(names):
        path = source / "Model" / f"{name}.php"
        text = path.read_text(encoding="utf-8")
        attribute_map = dict(re.findall(r"'(\w+)' => '([^']+)'", text.split("protected static $attributeMap", 1)[1].split("];", 1)[0]))
        required_wire = set(schemas[name].get("required", []))
        required = sorted(prop for prop, wire in attribute_map.items() if wire in required_wire)
        if SET_IF_EXISTS not in text or "    public function __construct(" not in text:
            raise SystemExit(f"Generated {name} changed shape; update generate.py")

        def mark(match: re.Match[str]) -> str:
            return match.group(1) + f"        $this->hiroAssigned['{match.group(3)}'] = true;\n"

        text, setters = SETTER.subn(mark, text)
        if setters != len(attribute_map):
            raise SystemExit(f"Generated {name}: {setters} setters for {len(attribute_map)} properties")
        text = text.replace(
            SET_IF_EXISTS,
            SET_IF_EXISTS + "        if (array_key_exists($variableName, $fields)) {\n"
            "            $this->hiroAssigned[$variableName] = true;\n        }\n",
        )
        constant = "    private const HIRO_REQUIRED = [" + ", ".join(f"'{p}'" for p in required) + "];\n"
        text = text.replace("    public function __construct(", constant + TRACKING + "\n    public function __construct(", 1)
        path.write_text(text, encoding="utf-8")


BROKEN_NAMESPACE = re.compile(r"\\HiroAiModel(\w+)")


def fix_namespaces(source: Path) -> None:
    """Restore the separators the php generator drops from some model references.

    For some model references (36 in this spec: response types and enum query parameters) it
    writes ``\\HiroAiModelChatCompletionResponse`` where it means
    ``\\HiroAi\\Model\\ChatCompletionResponse``, a class that does not exist at runtime.
    """
    models = {p.stem for p in (source / "Model").glob("*.php")}
    for path in sorted(source.rglob("*.php")):
        text = path.read_text(encoding="utf-8")
        if "HiroAiModel" not in text:
            continue

        def repair(match: re.Match[str]) -> str:
            if match.group(1) not in models:
                raise SystemExit(f"{path.name}: unknown model {match.group(0)}")
            return "\\HiroAi\\Model\\" + match.group(1)

        path.write_text(BROKEN_NAMESPACE.sub(repair, text), encoding="utf-8")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--jar", type=Path)
    args = parser.parse_args()
    jar = args.jar or ROOT / ".generator-cache" / f"openapi-generator-cli-{VERSION}.jar"
    if not jar.exists():
        jar.parent.mkdir(parents=True, exist_ok=True)
        urllib.request.urlretrieve(  # noqa: S310 -- fixed HTTPS Maven Central URL
            "https://repo.maven.apache.org/maven2/org/openapitools/"
            f"openapi-generator-cli/{VERSION}/openapi-generator-cli-{VERSION}.jar",
            jar,
        )
    if hashlib.sha256(jar.read_bytes()).hexdigest() != SHA256:
        raise SystemExit("Generator checksum does not match the pinned release")
    java = shutil.which("java")
    if not java:
        raise SystemExit("Java 11+ is required to run OpenAPI Generator")
    actual = subprocess.check_output(  # noqa: S603 -- pinned JAR, no shell
        [java, "-jar", str(jar), "version"], text=True
    ).strip()
    if actual != VERSION:
        raise SystemExit(f"Expected OpenAPI Generator {VERSION}, got {actual}")
    with tempfile.TemporaryDirectory(prefix="hiro-php-") as temp:
        temporary = Path(temp)
        input_path = temporary / "openapi.json"
        spec = json.loads((ROOT / "openapi.json").read_text(encoding="utf-8"))
        input_path.write_text(json.dumps(prepare(spec)), encoding="utf-8")
        output = temporary / "generated"
        subprocess.run(  # noqa: S603 -- pinned JAR, local paths, no shell
            [
                java,
                "-jar",
                str(jar),
                "generate",
                "-i",
                str(input_path),
                "-g",
                "php",
                "--library",
                "guzzle",
                "-o",
                str(output),
                "-c",
                str(ROOT / "generator.json"),
                "--global-property",
                "apiTests=false,modelTests=false,apiDocs=false,modelDocs=false",
            ],
            check=True,
        )
        source = output / "lib"
        fix_namespaces(source)
        omit_unset_fields(source, spec, patch_body_models(spec))
        destination = ROOT / "src"
        manifest = ROOT / "generated-files.json"
        previous = json.loads(manifest.read_text()) if manifest.exists() else []
        current = sorted(p.relative_to(source).as_posix() for p in source.rglob("*") if p.is_file())
        clash = [name for name in current if name.startswith(HAND_WRITTEN)]
        if clash:
            raise SystemExit(f"Generator wrote into the hand-written folder: {clash}")
        # Delete only files previously generated by this script, never the hand-written layer.
        for name in set(previous) - set(current):
            target = (destination / name).resolve()
            if not target.is_relative_to(destination.resolve()) or name.startswith(HAND_WRITTEN):
                raise ValueError(f"Unsafe generated path: {name}")
            target.unlink(missing_ok=True)
        shutil.copytree(source, destination, dirs_exist_ok=True)
        manifest.write_text(json.dumps(current, indent=2) + "\n", encoding="utf-8")
    print(f"Generated {len(current)} files with OpenAPI Generator {VERSION}")


if __name__ == "__main__":
    main()
