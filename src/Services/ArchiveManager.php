<?php

namespace Grafite\Archive\Services;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Grafite\Archive\Concerns\Archiveable;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ArchiveManager
{
    public function __construct(
        protected Repository $config,
        protected Filesystem $files,
    ) {
    }

    public const FORMAT = 'grafite-archive';

    public const VERSION = 2;

    protected const TEMP_STREAM = 'php://temp/maxmemory:2097152';

    public function archive(string $modelClass, array $options = []): array
    {
        $model = $this->resolveModel($modelClass);
        $relationships = $this->resolveRelationships($model, $options);
        $scopes = $this->resolveScopes($model, $options);
        $query = $this->buildQuery($model, $options, $scopes, $relationships);
        $chunkSize = $this->resolveChunkSize($options);
        $encrypted = (bool) ($options['encrypt'] ?? $this->config->get('archive.encryption.enabled', true));

        if ((bool) ($options['dry_run'] ?? false)) {
            $recordCount = $query->count();
            $manifest = $this->buildManifest($model, $modelClass, $options, $scopes, $relationships, [
                'archive_id' => null,
                'record_count' => $recordCount,
                'chunk_size' => $chunkSize,
                'chunk_count' => (int) ceil($recordCount / $chunkSize),
            ]);

            return [
                'model' => $modelClass,
                'path' => null,
                'record_count' => $recordCount,
                'manifest' => $manifest,
            ];
        }

        $archiveId = (string) Str::uuid();
        $body = $this->openTempStream();
        $output = null;

        try {
            $recordCount = 0;
            $chunkCount = 0;

            $query->chunkById(
                $chunkSize,
                function (Collection $chunk) use ($body, $encrypted, $archiveId, &$recordCount, &$chunkCount) {
                    $recordCount += $this->writeChunk($body, $chunk, $encrypted, $archiveId, $chunkCount);
                    $chunkCount++;
                },
                $model->getQualifiedKeyName(),
                $model->getKeyName()
            );

            $manifest = $this->buildManifest($model, $modelClass, $options, $scopes, $relationships, [
                'archive_id' => $archiveId,
                'record_count' => $recordCount,
                'chunk_size' => $chunkSize,
                'chunk_count' => $chunkCount,
            ]);

            $disk = (string) (($options['disk'] ?? null) ?: $this->config->get('archive.disk', 'local'));
            $path = $this->archivePath($modelClass, $encrypted, $options['path'] ?? null);

            $output = $this->openTempStream();
            $this->writeLine($output, $this->encodeJson($this->buildHeader($manifest, $encrypted)));

            rewind($body);

            if (stream_copy_to_stream($body, $output) === false) {
                throw new RuntimeException('Unable to assemble the archive stream.');
            }

            rewind($output);

            if (Storage::disk($disk)->writeStream($path, $output) === false) {
                throw new RuntimeException("Unable to write archive [{$path}] to disk [{$disk}].");
            }
        } finally {
            fclose($body);

            if (is_resource($output)) {
                fclose($output);
            }
        }

        return [
            'model' => $modelClass,
            'path' => $path,
            'record_count' => $recordCount,
            'manifest' => $manifest,
        ];
    }

    /**
     * Determine whether the model's archive date column leads an index on its table.
     *
     * Range filters can only use an index whose first column is the date column.
     * Returns null when the index metadata cannot be read, so callers can skip
     * the check rather than fail.
     */
    public function dateColumnIndexed(string $modelClass): ?bool
    {
        $model = $this->resolveModel($modelClass);
        $column = Str::afterLast($model->archiveDateColumn(), '.');

        try {
            $indexes = $model->getConnection()->getSchemaBuilder()->getIndexes($model->getTable());
        } catch (Throwable) {
            return null;
        }

        foreach ($indexes as $index) {
            $leading = $index['columns'][0] ?? null;

            if (is_string($leading) && strcasecmp($leading, $column) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write one chunk of records to the body stream and return how many were written.
     *
     * Unencrypted archives get one JSON record per line. Encrypted archives get one
     * independently encrypted line per chunk, tagged with the archive id and the
     * chunk index so a reader can detect reordered, dropped or spliced chunks.
     *
     * @param  resource  $stream
     */
    protected function writeChunk($stream, Collection $chunk, bool $encrypted, string $archiveId, int $index): int
    {
        if (! $encrypted) {
            foreach ($chunk as $record) {
                $this->writeLine($stream, $this->encodeJson($record->toArray()));
            }

            return $chunk->count();
        }

        $records = [];

        foreach ($chunk as $record) {
            $records[] = $record->toArray();
        }

        $this->writeLine($stream, Crypt::encryptString($this->encodeJson([
            'archive_id' => $archiveId,
            'index' => $index,
            'records' => $records,
        ])));

        return count($records);
    }

    protected function buildManifest(
        Model $model,
        string $modelClass,
        array $options,
        array $scopes,
        array $relationships,
        array $counts,
    ): array {
        return [
            'version' => self::VERSION,
            'archive_id' => $counts['archive_id'],
            'model' => $modelClass,
            'record_count' => $counts['record_count'],
            'chunk_size' => $counts['chunk_size'],
            'chunk_count' => $counts['chunk_count'],
            'exported_at' => now()->toIso8601String(),
            'date_column' => $model->archiveDateColumn(),
            'filters' => [
                'before' => $this->normalizeDateValue($options['before'] ?? null),
                'after' => $this->normalizeDateValue($options['after'] ?? null),
                'scopes' => $scopes,
                'relationships' => $relationships,
            ],
        ];
    }

    /**
     * The header is plaintext, so encrypted archives carry an encrypted seal of
     * the counts that a reader can use to authenticate the manifest.
     */
    protected function buildHeader(array $manifest, bool $encrypted): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'encrypted' => $encrypted,
            'manifest' => $manifest,
            'seal' => $encrypted
                ? Crypt::encryptString($this->encodeJson([
                    'archive_id' => $manifest['archive_id'],
                    'record_count' => $manifest['record_count'],
                    'chunk_count' => $manifest['chunk_count'],
                ]))
                : null,
        ];
    }

    protected function resolveChunkSize(array $options): int
    {
        return max(1, (int) ($options['chunk_size'] ?? $this->config->get('archive.query.chunk_size', 500)));
    }

    /**
     * @return resource
     */
    protected function openTempStream()
    {
        $stream = fopen(self::TEMP_STREAM, 'w+b');

        if ($stream === false) {
            throw new RuntimeException('Unable to open a temporary stream for the archive.');
        }

        return $stream;
    }

    /**
     * @param  resource  $stream
     */
    protected function writeLine($stream, string $line): void
    {
        if (fwrite($stream, $line."\n") === false) {
            throw new RuntimeException('Unable to write to the temporary archive stream.');
        }
    }

    protected function encodeJson(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    protected function resolveModel(string $modelClass): Model
    {
        if (! class_exists($modelClass)) {
            throw new InvalidArgumentException("Model [{$modelClass}] was not found.");
        }

        $model = new $modelClass();

        if (! $model instanceof Model) {
            throw new InvalidArgumentException("Class [{$modelClass}] is not an Eloquent model.");
        }

        if (! in_array(Archiveable::class, class_uses_recursive($modelClass), true)) {
            throw new RuntimeException("Model [{$modelClass}] must use the Archiveable trait.");
        }

        return $model;
    }

    protected function buildQuery(Model $model, array $options, array $scopes, array $relationships): Builder
    {
        $query = $model->newQuery();
        $dateColumn = $model->archiveDateColumn();

        if ($relationships !== []) {
            $query->with($relationships);
        }

        if (! empty($options['after'])) {
            $query->where($dateColumn, '>=', $this->parseDateValue($options['after']));
        }

        if (! empty($options['before'])) {
            $query->where($dateColumn, '<=', $this->parseDateValue($options['before']));
        }

        foreach ($scopes as $scope) {
            [$scopeName, $scopeArgs] = $this->parseScope($scope);
            $query->{$scopeName}(...$scopeArgs);
        }

        return $query;
    }

    protected function resolveScopes(Model $model, array $options): array
    {
        if ((bool) ($options['without_scopes'] ?? false)) {
            return [];
        }

        $scopes = array_values(array_filter((array) ($options['scopes'] ?? [])));

        if ($scopes !== []) {
            return $scopes;
        }

        return array_values(array_filter($model->archiveScopes()));
    }

    protected function resolveRelationships(Model $model, array $options): array
    {
        if ((bool) ($options['without_relationships'] ?? false)) {
            return [];
        }

        $relationships = array_values(array_filter((array) ($options['relationships'] ?? [])));

        if ($relationships !== []) {
            return $relationships;
        }

        return array_values(array_filter($model->archiveRelationships()));
    }

    protected function parseScope(string $scope): array
    {
        [$name, $serializedArgs] = array_pad(explode(':', $scope, 2), 2, null);

        return [
            Str::camel(trim($name)),
            $serializedArgs === null || $serializedArgs === ''
                ? []
                : array_map('trim', explode(',', $serializedArgs)),
        ];
    }

    protected function parseDateValue(DateTimeInterface|string $value): CarbonInterface
    {
        return $value instanceof DateTimeInterface
            ? Carbon::instance($value)
            : Carbon::parse($value);
    }

    protected function normalizeDateValue(DateTimeInterface|string|null $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->parseDateValue($value)->toIso8601String();
    }

    protected function archivePath(string $modelClass, bool $encrypted, ?string $pathOverride = null): string
    {
        $basePath = trim((string) ($pathOverride ?: $this->config->get('archive.path', 'archives')), '/');
        $stamp = now()->format('YmdHis');
        $modelName = Str::snake(class_basename($modelClass));
        $extension = $encrypted ? 'archive.enc' : 'archive.jsonl';

        return $basePath.'/'.$modelName.'-'.$stamp.'.'.$extension;
    }
}