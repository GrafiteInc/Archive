<?php

namespace Tests\Unit;

use Grafite\Archive\Concerns\Archiveable;
use Grafite\Archive\Services\ArchiveManager;
use Grafite\Archive\Services\ArchiveReader;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ArchiveManagerTest extends TestCase
{
    protected const DISK = 'archive-testing';

    protected string $diskRoot;

    public function setUp(): void
    {
        parent::setUp();

        $this->diskRoot = sys_get_temp_dir().'/grafite-archive-tests-'.bin2hex(random_bytes(4));

        config()->set('filesystems.disks.'.self::DISK, [
            'driver' => 'local',
            'root' => $this->diskRoot,
        ]);

        Schema::create('stream_entries', function ($table) {
            $table->id();
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
        });

        Schema::create('stream_notes', function ($table) {
            $table->id();
            $table->unsignedBigInteger('stream_entry_id');
            $table->string('note');
        });
    }

    public function tearDown(): void
    {
        Schema::dropIfExists('stream_notes');
        Schema::dropIfExists('stream_entries');

        if (is_dir($this->diskRoot)) {
            app('files')->deleteDirectory($this->diskRoot);
        }

        parent::tearDown();
    }

    public static function encryptionModes(): array
    {
        return [
            'encrypted' => [true],
            'unencrypted' => [false],
        ];
    }

    #[DataProvider('encryptionModes')]
    public function test_large_exports_use_bounded_memory_and_are_complete(bool $encrypt): void
    {
        if (! function_exists('memory_reset_peak_usage')) {
            $this->markTestSkipped('memory_reset_peak_usage() requires PHP 8.2+.');
        }

        $rows = 20000;
        $bodySize = 1000;
        config()->set('archive.query.chunk_size', 500);

        // A first, small export warms up one-time costs (class loading, encrypter, disk
        // adapter) so the measurements below only reflect per-record work.
        $this->seedEntries(2000, $bodySize);
        $this->archiveMeasuringPeak($encrypt);
        [$smallGrowth] = $this->archiveMeasuringPeak($encrypt);

        $this->seedEntries($rows - 2000, $bodySize, 2001);
        [$peakGrowth, $result] = $this->archiveMeasuringPeak($encrypt);

        $payloadBytes = $rows * $bodySize;

        $this->assertLessThan(
            8 * 1024 * 1024,
            $peakGrowth,
            sprintf('Archiving %d bytes of records grew peak memory by %d bytes.', $payloadBytes, $peakGrowth)
        );
        $this->assertLessThan(
            $smallGrowth + 1024 * 1024,
            $peakGrowth,
            sprintf('Peak memory grew from %d bytes (2k rows) to %d bytes (20k rows).', $smallGrowth, $peakGrowth)
        );

        $this->assertSame($rows, $result['record_count']);
        $this->assertSame(40, $result['manifest']['chunk_count']);
        $this->assertSame(500, $result['manifest']['chunk_size']);

        $expectedId = 1;
        $count = 0;

        foreach (app(ArchiveReader::class)->records(self::DISK, $result['path']) as $record) {
            $this->assertSame($expectedId++, $record['id']);
            $this->assertSame($bodySize, strlen($record['body']));
            $count++;
        }

        $this->assertSame($rows, $count);
    }

    public function test_date_column_without_an_index_is_reported_unindexed(): void
    {
        $this->assertFalse($this->manager()->dateColumnIndexed(StreamEntry::class));
    }

    public function test_date_column_leading_an_index_is_reported_indexed(): void
    {
        Schema::table('stream_entries', function ($table) {
            $table->index(['created_at', 'id']);
        });

        $this->assertTrue($this->manager()->dateColumnIndexed(StreamEntry::class));
    }

    public function test_date_column_that_is_not_the_leading_index_column_is_reported_unindexed(): void
    {
        Schema::table('stream_entries', function ($table) {
            $table->index(['title', 'created_at']);
        });

        $this->assertFalse($this->manager()->dateColumnIndexed(StreamEntry::class));
    }

    public function test_index_check_uses_the_models_custom_date_column(): void
    {
        Schema::table('stream_entries', function ($table) {
            $table->index('updated_at');
        });

        $this->assertFalse($this->manager()->dateColumnIndexed(StreamEntry::class));
        $this->assertTrue($this->manager()->dateColumnIndexed(UpdatedStreamEntry::class));
    }

    public function test_it_uses_the_configured_chunk_size(): void
    {
        $this->seedEntries(5);
        config()->set('archive.query.chunk_size', 2);

        $result = $this->manager()->archive(StreamEntry::class, ['disk' => self::DISK]);

        $this->assertSame(5, $result['record_count']);
        $this->assertSame(3, $result['manifest']['chunk_count']);
        $this->assertCount(4, $this->lines($result['path']));
        $this->assertCount(5, app(ArchiveReader::class)->records(self::DISK, $result['path'])->all());
    }

    public function test_unencrypted_archives_write_one_record_per_line(): void
    {
        $this->seedEntries(3);

        $result = $this->manager()->archive(StreamEntry::class, [
            'disk' => self::DISK,
            'encrypt' => false,
            'chunk_size' => 2,
        ]);

        $lines = $this->lines($result['path']);

        $this->assertStringEndsWith('.archive.jsonl', $result['path']);
        $this->assertCount(4, $lines);
        $this->assertSame('Entry 1', json_decode($lines[1], true)['title']);
        $this->assertSame('Entry 3', json_decode($lines[3], true)['title']);
    }

    public function test_an_empty_export_produces_a_valid_archive(): void
    {
        $result = $this->manager()->archive(StreamEntry::class, ['disk' => self::DISK]);

        $this->assertSame(0, $result['record_count']);
        $this->assertSame(0, $result['manifest']['chunk_count']);
        $this->assertSame([], app(ArchiveReader::class)->records(self::DISK, $result['path'])->all());
    }

    public function test_dry_run_counts_without_writing(): void
    {
        $this->seedEntries(7);

        $result = $this->manager()->archive(StreamEntry::class, [
            'disk' => self::DISK,
            'dry_run' => true,
            'chunk_size' => 3,
        ]);

        $this->assertNull($result['path']);
        $this->assertSame(7, $result['record_count']);
        $this->assertSame(3, $result['manifest']['chunk_count']);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_dry_run_does_not_hydrate_serialize_encrypt_or_store_records(): void
    {
        $this->seedEntries(7);

        Crypt::spy();
        Storage::spy();
        DB::enableQueryLog();

        $result = $this->manager()->archive(StreamEntry::class, [
            'disk' => self::DISK,
            'dry_run' => true,
            'encrypt' => true,
            'chunk_size' => 3,
        ]);

        $queries = DB::getQueryLog();

        Crypt::shouldNotHaveReceived('encryptString');
        Storage::shouldNotHaveReceived('disk');

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('count(*)', $queries[0]['query']);

        $this->assertNull($result['path']);
        $this->assertSame(7, $result['record_count']);
        $this->assertSame(3, $result['manifest']['chunk_count']);
        $this->assertNull($result['manifest']['archive_id']);
    }

    public function test_relationships_are_eager_loaded_per_chunk(): void
    {
        $this->seedEntries(3);
        DB::table('stream_notes')->insert([
            ['stream_entry_id' => 1, 'note' => 'first'],
            ['stream_entry_id' => 3, 'note' => 'third'],
        ]);

        $result = $this->manager()->archive(StreamEntry::class, [
            'disk' => self::DISK,
            'relationships' => ['notes'],
            'chunk_size' => 2,
        ]);

        $records = app(ArchiveReader::class)->records(self::DISK, $result['path'])->all();

        $this->assertSame(['notes'], $result['manifest']['filters']['relationships']);
        $this->assertSame('first', $records[0]['notes'][0]['note']);
        $this->assertSame([], $records[1]['notes']);
        $this->assertSame('third', $records[2]['notes'][0]['note']);
    }

    public static function builderMethodScopes(): array
    {
        return [
            'delete' => ['delete'],
            'forceDelete' => ['forceDelete'],
            'truncate' => ['truncate'],
            'update' => ['update:title,x'],
            'whereRaw' => ['whereRaw:1=1'],
            'selectRaw' => ['selectRaw:1'],
            'orWhereRaw' => ['orWhereRaw:1=1'],
            'toBase' => ['toBase'],
            'snake-cased whereRaw' => ['where_raw:1=1'],
            'non-identifier name' => ['->delete'],
        ];
    }

    #[DataProvider('builderMethodScopes')]
    public function test_builder_methods_cannot_be_invoked_as_scopes(string $scope): void
    {
        $this->seedEntries(3);

        foreach ([false, true] as $dryRun) {
            $this->assertScopeRejected(ScopedStreamEntry::class, [$scope], null, $dryRun);
        }

        $this->assertSame(3, DB::table('stream_entries')->count());
        $this->assertSame(['Entry 1', 'Entry 2', 'Entry 3'], DB::table('stream_entries')->orderBy('id')->pluck('title')->all());
    }

    public function test_a_local_scope_that_is_not_allowed_is_rejected(): void
    {
        $this->seedEntries(2);

        $this->assertScopeRejected(ScopedStreamEntry::class, ['secret'], 'Scope [secret] is not an allowed archive scope');
    }

    public function test_an_allowed_scope_that_is_not_a_local_scope_is_rejected(): void
    {
        $this->seedEntries(2);
        config()->set('archive.query.allowed_scopes', ['ghost', 'delete']);

        $this->assertScopeRejected(PlainScopedStreamEntry::class, ['ghost'], 'is not a local scope');
        $this->assertScopeRejected(PlainScopedStreamEntry::class, ['delete'], 'is not a local scope');
        $this->assertSame(2, DB::table('stream_entries')->count());
    }

    public function test_allowed_scopes_are_applied_with_arguments(): void
    {
        $this->seedEntries(5);

        $this->assertSame(1, $this->dryRunCount(ScopedStreamEntry::class, ['titled:Entry 2']));
        $this->assertSame(3, $this->dryRunCount(ScopedStreamEntry::class, ['id_between:2,4']));
        $this->assertSame(4, $this->dryRunCount(ScopedStreamEntry::class, ['id-between:2']));
        $this->assertSame(2, $this->dryRunCount(ScopedStreamEntry::class, ['titleIn:Entry 1,Entry 5']));
        $this->assertSame(2, $this->dryRunCount(ScopedStreamEntry::class, ['recent']));

        $result = $this->manager()->archive(ScopedStreamEntry::class, [
            'disk' => self::DISK,
            'scopes' => ['titled:Entry 3'],
        ]);

        $records = app(ArchiveReader::class)->records(self::DISK, $result['path'])->all();

        $this->assertSame(['titled:Entry 3'], $result['manifest']['filters']['scopes']);
        $this->assertSame(['Entry 3'], array_column($records, 'title'));
    }

    public function test_default_scopes_are_allowed_without_being_listed(): void
    {
        $this->seedEntries(3);
        config()->set('archive.query.scopes', ['titled:Entry 1']);

        $this->assertSame(1, $this->dryRunCount(PlainScopedStreamEntry::class, []));
        $this->assertSame(1, $this->dryRunCount(PlainScopedStreamEntry::class, ['titled:Entry 2']));
    }

    public function test_config_allowed_scopes_apply_when_the_model_declares_none(): void
    {
        $this->seedEntries(3);

        $this->assertScopeRejected(PlainScopedStreamEntry::class, ['titled:Entry 2'], 'is not an allowed archive scope');

        config()->set('archive.query.allowed_scopes', ['titled']);

        $this->assertSame(1, $this->dryRunCount(PlainScopedStreamEntry::class, ['titled:Entry 2']));
    }

    public function test_scope_arguments_are_validated(): void
    {
        $this->seedEntries(2);

        $this->assertScopeRejected(ScopedStreamEntry::class, ['titled'], 'expects 1 argument(s), 0 given');
        $this->assertScopeRejected(ScopedStreamEntry::class, ['titled:a,b'], 'expects 1 argument(s), 2 given');
        $this->assertScopeRejected(ScopedStreamEntry::class, ['idBetween:1,2,3'], 'expects 1 to 2 argument(s), 3 given');
        $this->assertScopeRejected(ScopedStreamEntry::class, ['recent:1'], 'expects 0 argument(s), 1 given');
        $this->assertScopeRejected(ScopedStreamEntry::class, ['titled:'.str_repeat('x', 256)], 'invalid argument');
        $this->assertScopeRejected(ScopedStreamEntry::class, ["titled:Entry\x001"], 'invalid argument');
    }

    public function test_non_string_scopes_are_rejected(): void
    {
        $this->assertScopeRejected(ScopedStreamEntry::class, [['delete']], 'must be strings');
    }

    public function test_reader_rejects_a_dropped_chunk(): void
    {
        $path = $this->encryptedArchiveOfThreeChunks();
        $lines = $this->lines($path);
        unset($lines[2]);
        $this->rewrite($path, $lines);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('out of order');

        app(ArchiveReader::class)->records(self::DISK, $path)->all();
    }

    public function test_reader_rejects_a_truncated_archive(): void
    {
        $path = $this->encryptedArchiveOfThreeChunks();
        $lines = $this->lines($path);
        array_pop($lines);
        $this->rewrite($path, $lines);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('chunk_count mismatch');

        app(ArchiveReader::class)->records(self::DISK, $path)->all();
    }

    public function test_reader_rejects_reordered_chunks(): void
    {
        $path = $this->encryptedArchiveOfThreeChunks();
        $lines = $this->lines($path);
        [$lines[1], $lines[2]] = [$lines[2], $lines[1]];
        $this->rewrite($path, $lines);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('out of order');

        app(ArchiveReader::class)->records(self::DISK, $path)->all();
    }

    public function test_reader_rejects_chunks_spliced_from_another_archive(): void
    {
        $path = $this->encryptedArchiveOfThreeChunks();
        $otherPath = $this->encryptedArchiveOfThreeChunks('other');
        $lines = $this->lines($path);
        $lines[1] = $this->lines($otherPath)[1];
        $this->rewrite($path, $lines);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('different archive');

        app(ArchiveReader::class)->records(self::DISK, $path)->all();
    }

    public function test_reader_rejects_a_tampered_manifest(): void
    {
        $path = $this->encryptedArchiveOfThreeChunks();
        $lines = $this->lines($path);
        $header = json_decode($lines[0], true);
        $header['manifest']['record_count'] = 99;
        $lines[0] = json_encode($header);
        $this->rewrite($path, $lines);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match its seal');

        app(ArchiveReader::class)->records(self::DISK, $path)->all();
    }

    public function test_reader_rejects_unsupported_formats(): void
    {
        Storage::disk(self::DISK)->put('legacy.archive.json', json_encode(['manifest' => [], 'payload' => '']));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not a supported archive format');

        app(ArchiveReader::class)->header(self::DISK, 'legacy.archive.json');
    }

    public function test_non_model_classes_are_never_instantiated(): void
    {
        SideEffectProbe::$constructed = 0;

        $this->assertModelRejected(SideEffectProbe::class, InvalidArgumentException::class, 'is not an Eloquent model');

        $this->assertSame(0, SideEffectProbe::$constructed);
    }

    public function test_models_without_the_archiveable_trait_are_never_instantiated(): void
    {
        UnarchiveableProbe::$constructed = 0;

        $this->assertModelRejected(UnarchiveableProbe::class, RuntimeException::class, 'must use the Archiveable trait');

        $this->assertSame(0, UnarchiveableProbe::$constructed);
    }

    public function test_abstract_models_are_rejected(): void
    {
        $this->assertModelRejected(AbstractArchiveableEntry::class, InvalidArgumentException::class, 'cannot be instantiated');
    }

    public function test_unknown_classes_are_rejected(): void
    {
        $this->assertModelRejected('Tests\\Unit\\DoesNotExist', InvalidArgumentException::class, 'was not found');
    }

    /**
     * Every public entry point that resolves a model must reject the class.
     *
     * @param  class-string<\Throwable>  $exception
     */
    protected function assertModelRejected(string $modelClass, string $exception, string $message): void
    {
        $calls = [
            'archive' => fn () => $this->manager()->archive($modelClass, ['disk' => self::DISK]),
            'archive (dry run)' => fn () => $this->manager()->archive($modelClass, ['disk' => self::DISK, 'dry_run' => true]),
            'dateColumnIndexed' => fn () => $this->manager()->dateColumnIndexed($modelClass),
        ];

        foreach ($calls as $label => $call) {
            try {
                $call();
            } catch (\Throwable $thrown) {
                $this->assertInstanceOf($exception, $thrown, "{$label} threw the wrong exception: ".$thrown->getMessage());
                $this->assertStringContainsString($message, $thrown->getMessage(), $label);

                continue;
            }

            $this->fail("Expected {$label} to reject [{$modelClass}].");
        }

        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    protected function archiveMeasuringPeak(bool $encrypt): array
    {
        gc_collect_cycles();
        $baseline = memory_get_usage();
        memory_reset_peak_usage();

        $result = $this->manager()->archive(StreamEntry::class, [
            'disk' => self::DISK,
            'encrypt' => $encrypt,
        ]);

        return [memory_get_peak_usage() - $baseline, $result];
    }

    protected function manager(): ArchiveManager
    {
        return app(ArchiveManager::class);
    }

    protected function dryRunCount(string $modelClass, array $scopes): int
    {
        return $this->manager()->archive($modelClass, [
            'disk' => self::DISK,
            'scopes' => $scopes,
            'dry_run' => true,
        ])['record_count'];
    }

    protected function assertScopeRejected(string $modelClass, array $scopes, ?string $message, bool $dryRun = false): void
    {
        try {
            $this->manager()->archive($modelClass, [
                'disk' => self::DISK,
                'scopes' => $scopes,
                'dry_run' => $dryRun,
            ]);
        } catch (InvalidArgumentException $exception) {
            if ($message !== null) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }

            $this->assertSame([], Storage::disk(self::DISK)->allFiles());

            return;
        }

        $this->fail('Expected scopes ['.json_encode($scopes).'] to be rejected.');
    }

    protected function seedEntries(int $count, int $bodySize = 10, int $startId = 1): void
    {
        $body = str_repeat('x', $bodySize);

        foreach (array_chunk(range($startId, $startId + $count - 1), 500) as $ids) {
            DB::table('stream_entries')->insert(array_map(fn (int $id) => [
                'id' => $id,
                'title' => "Entry {$id}",
                'body' => $body,
                'created_at' => '2024-01-01 00:00:00',
                'updated_at' => '2024-01-01 00:00:00',
            ], $ids));
        }
    }

    protected function encryptedArchiveOfThreeChunks(string $subPath = 'archives'): string
    {
        if (! DB::table('stream_entries')->exists()) {
            $this->seedEntries(5);
        }

        return $this->manager()->archive(StreamEntry::class, [
            'disk' => self::DISK,
            'path' => $subPath,
            'chunk_size' => 2,
        ])['path'];
    }

    protected function lines(string $path): array
    {
        return array_values(array_filter(explode("\n", Storage::disk(self::DISK)->get($path))));
    }

    protected function rewrite(string $path, array $lines): void
    {
        Storage::disk(self::DISK)->put($path, implode("\n", $lines)."\n");
    }
}

class StreamEntry extends Model
{
    use Archiveable;

    protected $table = 'stream_entries';

    protected $guarded = [];

    public function notes(): HasMany
    {
        return $this->hasMany(StreamNote::class);
    }
}

class UpdatedStreamEntry extends Model
{
    use Archiveable;

    protected $table = 'stream_entries';

    protected $guarded = [];

    protected string $archiveDateColumn = 'updated_at';
}

class ScopedStreamEntry extends Model
{
    use Archiveable;

    protected $table = 'stream_entries';

    protected $guarded = [];

    protected array $archiveAllowedScopes = ['titled', 'idBetween', 'title_in', 'recent'];

    public function scopeTitled(Builder $query, string $title): void
    {
        $query->where('title', $title);
    }

    public function scopeIdBetween(Builder $query, $from, $to = null): void
    {
        $query->where('id', '>=', (int) $from)->when($to !== null, fn ($q) => $q->where('id', '<=', (int) $to));
    }

    public function scopeTitleIn(Builder $query, string ...$titles): void
    {
        $query->whereIn('title', $titles);
    }

    public function scopeSecret(Builder $query): void
    {
        $query->where('id', '>', 0);
    }

    #[Scope]
    protected function recent(Builder $query): void
    {
        $query->where('id', '>', 3);
    }
}

class PlainScopedStreamEntry extends Model
{
    use Archiveable;

    protected $table = 'stream_entries';

    protected $guarded = [];

    public function scopeTitled(Builder $query, string $title): void
    {
        $query->where('title', $title);
    }
}

class StreamNote extends Model
{
    protected $table = 'stream_notes';

    protected $guarded = [];

    public $timestamps = false;
}

class SideEffectProbe
{
    public static int $constructed = 0;

    public function __construct()
    {
        static::$constructed++;
    }
}

class UnarchiveableProbe extends Model
{
    public static int $constructed = 0;

    protected $table = 'stream_entries';

    public function __construct(array $attributes = [])
    {
        static::$constructed++;

        parent::__construct($attributes);
    }
}

abstract class AbstractArchiveableEntry extends Model
{
    use Archiveable;

    protected $table = 'stream_entries';
}
