<?php

declare(strict_types=1);

namespace HiroAi\Tests;

use Psr\Http\Message\StreamInterface;

/**
 * A response body that hands out pre-cut chunks one read at a time, as a socket would; `''`
 * entries are reads where nothing arrived yet. Records how many reads happened, so a test can
 * prove frames were yielded before the body was consumed.
 */
final class ChunkStream implements StreamInterface
{
    public int $reads = 0;
    public bool $closed = false;

    /** @param list<string> $chunks @param bool $stallAtEnd keep answering '' instead of EOF */
    public function __construct(private array $chunks, private readonly bool $stallAtEnd = false)
    {
    }

    public function __toString(): string
    {
        $all = implode('', $this->chunks);
        $this->chunks = [];
        return $all;
    }

    public function close(): void
    {
        $this->closed = true;
        $this->chunks = [];
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return 0;
    }

    public function eof(): bool
    {
        return $this->closed || ($this->chunks === [] && !$this->stallAtEnd);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('Not seekable');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('Not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('Not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $this->reads++;
        if ($this->closed) {
            return '';
        }
        return array_shift($this->chunks) ?? '';
    }

    public function getContents(): string
    {
        return (string) $this;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
