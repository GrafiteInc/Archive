<?php

namespace Grafite\Archive\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use JsonException;
use RuntimeException;

class ArchiveReader
{
    /**
     * Read only the header line of an archive.
     */
    public function header(string $disk, string $path): array
    {
        $stream = $this->openStream($disk, $path);

        try {
            return $this->readHeader($stream, $path);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Stream every record of an archive, verifying its integrity as it goes.
     *
     * The integrity checks run as the collection is consumed: a damaged or
     * tampered archive throws a RuntimeException at the point it is detected,
     * which for truncation is only once the stream has been fully read.
     */
    public function records(string $disk, string $path): LazyCollection
    {
        return LazyCollection::make(function () use ($disk, $path) {
            $stream = $this->openStream($disk, $path);

            try {
                $header = $this->readHeader($stream, $path);

                yield from $header['encrypted']
                    ? $this->readEncrypted($stream, $header, $path)
                    : $this->readPlain($stream, $header, $path);
            } finally {
                fclose($stream);
            }
        });
    }

    /**
     * @param  resource  $stream
     */
    protected function readPlain($stream, array $header, string $path): \Generator
    {
        $recordCount = 0;

        while (($line = $this->nextLine($stream)) !== null) {
            $recordCount++;

            yield $this->decodeJson($line, $path);
        }

        $this->assertCount('record_count', $header['manifest']['record_count'], $recordCount, $path);
    }

    /**
     * @param  resource  $stream
     */
    protected function readEncrypted($stream, array $header, string $path): \Generator
    {
        $manifest = $header['manifest'];
        $seal = $this->decodeJson($this->decrypt((string) ($header['seal'] ?? ''), $path, 'seal'), $path);

        foreach (['archive_id', 'record_count', 'chunk_count'] as $key) {
            if (($seal[$key] ?? null) !== ($manifest[$key] ?? null)) {
                throw new RuntimeException("Archive [{$path}] manifest does not match its seal ({$key}).");
            }
        }

        $chunkIndex = 0;
        $recordCount = 0;

        while (($line = $this->nextLine($stream)) !== null) {
            $chunk = $this->decodeJson($this->decrypt($line, $path, "chunk {$chunkIndex}"), $path);

            if (($chunk['archive_id'] ?? null) !== $seal['archive_id']) {
                throw new RuntimeException("Archive [{$path}] chunk {$chunkIndex} belongs to a different archive.");
            }

            if (($chunk['index'] ?? null) !== $chunkIndex) {
                throw new RuntimeException("Archive [{$path}] chunk {$chunkIndex} is out of order.");
            }

            foreach ((array) ($chunk['records'] ?? []) as $record) {
                $recordCount++;

                yield $record;
            }

            $chunkIndex++;
        }

        $this->assertCount('chunk_count', $seal['chunk_count'], $chunkIndex, $path);
        $this->assertCount('record_count', $seal['record_count'], $recordCount, $path);
    }

    /**
     * @return resource
     */
    protected function openStream(string $disk, string $path)
    {
        $stream = Storage::disk($disk)->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("Unable to open archive [{$path}] on disk [{$disk}].");
        }

        return $stream;
    }

    /**
     * @param  resource  $stream
     */
    protected function readHeader($stream, string $path): array
    {
        $line = $this->nextLine($stream);

        if ($line === null) {
            throw new RuntimeException("Archive [{$path}] is empty.");
        }

        $header = $this->decodeJson($line, $path);

        if (($header['format'] ?? null) !== ArchiveManager::FORMAT
            || ($header['version'] ?? null) !== ArchiveManager::VERSION
            || ! isset($header['manifest']) || ! is_array($header['manifest'])) {
            throw new RuntimeException("Archive [{$path}] is not a supported archive format.");
        }

        $header['encrypted'] = (bool) ($header['encrypted'] ?? false);

        return $header;
    }

    /**
     * @param  resource  $stream
     */
    protected function nextLine($stream): ?string
    {
        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\r\n");

            if ($line !== '') {
                return $line;
            }
        }

        return null;
    }

    protected function decrypt(string $payload, string $path, string $label): string
    {
        try {
            return Crypt::decryptString($payload);
        } catch (DecryptException $exception) {
            throw new RuntimeException("Archive [{$path}] {$label} could not be decrypted.", 0, $exception);
        }
    }

    protected function decodeJson(string $line, string $path): array
    {
        try {
            $value = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Archive [{$path}] contains invalid JSON.", 0, $exception);
        }

        if (! is_array($value)) {
            throw new RuntimeException("Archive [{$path}] contains an unexpected value.");
        }

        return $value;
    }

    protected function assertCount(string $key, mixed $expected, int $actual, string $path): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(
                'Archive [%s] %s mismatch: expected %s, found %d.',
                $path,
                $key,
                var_export($expected, true),
                $actual
            ));
        }
    }
}
