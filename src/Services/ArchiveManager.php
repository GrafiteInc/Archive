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
use ReflectionClass;
use ReflectionMethod;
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

    protected const SCOPE_NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_-]*$/';

    protected const MAX_SCOPE_ARGUMENT_LENGTH = 255;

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

    /**
     * Validate the class by name and construct it only once it is known to be
     * a concrete, Archiveable Eloquent model, so a rejected class's constructor
     * never runs.
     */
    protected function resolveModel(string $modelClass): Model
    {
        if (! class_exists($modelClass)) {
            throw new InvalidArgumentException("Model [{$modelClass}] was not found.");
        }

        if (! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("Class [{$modelClass}] is not an Eloquent model.");
        }

        if (! (new ReflectionClass($modelClass))->isInstantiable()) {
            throw new InvalidArgumentException("Model [{$modelClass}] cannot be instantiated.");
        }

        if (! in_array(Archiveable::class, class_uses_recursive($modelClass), true)) {
            throw new RuntimeException("Model [{$modelClass}] must use the Archiveable trait.");
        }

        return new $modelClass();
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

        // Scopes are validated in resolveScopes(). Builder::scopes() only ever
        // dispatches to the model's local scopes, never to Builder methods.
        foreach ($scopes as $scope) {
            [$scopeName, $scopeArgs] = $this->parseScope($scope);
            $query->scopes([$scopeName => $scopeArgs]);
        }

        return $query;
    }

    protected function resolveScopes(Model $model, array $options): array
    {
        if ((bool) ($options['without_scopes'] ?? false)) {
            return [];
        }

        $scopes = array_values(array_filter((array) ($options['scopes'] ?? [])));

        if ($scopes === []) {
            $scopes = array_values(array_filter($model->archiveScopes()));
        }

        return $this->validateScopes($model, $scopes);
    }

    /**
     * Ensure every scope is a local scope on the model that the model has
     * approved for archiving (its default archive scopes or its allowed
     * scopes), called with an acceptable set of arguments.
     */
    protected function validateScopes(Model $model, array $scopes): array
    {
        $modelClass = $model::class;
        $allowed = $this->allowedScopeNames($model);

        foreach ($scopes as $scope) {
            if (! is_string($scope)) {
                throw new InvalidArgumentException("Archive scopes for [{$modelClass}] must be strings.");
            }

            $rawName = trim(Str::before($scope, ':'));

            if (preg_match(self::SCOPE_NAME_PATTERN, $rawName) !== 1) {
                throw new InvalidArgumentException(
                    "Invalid archive scope name for [{$modelClass}]: scope names may only contain letters, numbers, dashes and underscores."
                );
            }

            [$name, $args] = $this->parseScope($scope);

            if (! in_array($name, $allowed, true)) {
                throw new InvalidArgumentException(
                    "Scope [{$rawName}] is not an allowed archive scope on [{$modelClass}]. Add it to the model's \$archiveAllowedScopes or archive.query.allowed_scopes."
                );
            }

            if (! $model->hasNamedScope($name)) {
                throw new InvalidArgumentException(
                    "Scope [{$rawName}] is allowed for archiving but is not a local scope on [{$modelClass}]."
                );
            }

            $this->validateScopeArguments($model, $name, $rawName, $args);
        }

        return $scopes;
    }

    /**
     * @return array<int, string>
     */
    protected function allowedScopeNames(Model $model): array
    {
        $names = [];

        foreach (array_merge($model->archiveScopes(), $model->archiveAllowedScopes()) as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $names[] = Str::camel(trim(Str::before($entry, ':')));
            }
        }

        return array_values(array_unique($names));
    }

    protected function validateScopeArguments(Model $model, string $name, string $rawName, array $args): void
    {
        $modelClass = $model::class;

        foreach ($args as $arg) {
            if (strlen($arg) > self::MAX_SCOPE_ARGUMENT_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $arg) === 1) {
                throw new InvalidArgumentException(
                    "Scope [{$rawName}] on [{$modelClass}] received an invalid argument: arguments must be at most ".self::MAX_SCOPE_ARGUMENT_LENGTH.' characters with no control characters.'
                );
            }
        }

        $method = method_exists($model, 'scope'.ucfirst($name)) ? 'scope'.ucfirst($name) : $name;
        $reflection = new ReflectionMethod($model, $method);

        // The first parameter of a local scope is the query builder.
        $parameters = array_slice($reflection->getParameters(), 1);
        $required = max(0, $reflection->getNumberOfRequiredParameters() - 1);
        $variadic = $parameters !== [] && end($parameters)->isVariadic();
        $given = count($args);

        if ($given < $required || (! $variadic && $given > count($parameters))) {
            throw new InvalidArgumentException(sprintf(
                'Scope [%s] on [%s] expects %s argument(s), %d given.',
                $rawName,
                $modelClass,
                $variadic
                    ? "at least {$required}"
                    : ($required === count($parameters) ? (string) $required : $required.' to '.count($parameters)),
                $given
            ));
        }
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