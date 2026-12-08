<?php

namespace Tests\Unit;

use Grafite\Archive\Concerns\Archiveable;
use Grafite\Archive\Services\ArchiveReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArchiveRunCommandTest extends TestCase
{
    protected string $diskRoot;

    public function setUp(): void
    {
        parent::setUp();

        $this->diskRoot = sys_get_temp_dir().'/grafite-archive-tests-'.bin2hex(random_bytes(4));

        config()->set('filesystems.disks.archive-testing', [
            'driver' => 'local',
            'root' => $this->diskRoot,
        ]);

        Storage::disk('archive-testing')->deleteDirectory('archives');

        Schema::create('test_articles', function ($table) {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->timestamps();
        });
    }

    public function tearDown(): void
    {
        Schema::dropIfExists('test_articles');

        if (is_dir($this->diskRoot)) {
            app('files')->deleteDirectory($this->diskRoot);
        }

        parent::tearDown();
    }

    public function test_it_exports_an_encrypted_archive_for_an_archiveable_model(): void
    {
        TestArticle::query()->create([
            'title' => 'Old Post',
            'status' => 'published',
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ]);

        TestArticle::query()->create([
            'title' => 'Recent Post',
            'status' => 'published',
            'created_at' => '2025-01-01 00:00:00',
            'updated_at' => '2025-01-01 00:00:00',
        ]);

        $exitCode = Artisan::call('archive:run', [
            '--model' => TestArticle::class,
            '--before' => '2024-12-31 23:59:59',
            '--disk' => 'archive-testing',
        ]);

        $this->assertSame(0, $exitCode);

        $files = Storage::disk('archive-testing')->files('archives');

        $this->assertCount(1, $files);

        $this->assertStringEndsWith('.archive.enc', $files[0]);

        $reader = app(ArchiveReader::class);
        $header = $reader->header('archive-testing', $files[0]);
        $records = $reader->records('archive-testing', $files[0])->all();

        $this->assertTrue($header['encrypted']);
        $this->assertSame(2, $header['version']);
        $this->assertSame(TestArticle::class, $header['manifest']['model']);
        $this->assertSame(1, $header['manifest']['record_count']);
        $this->assertSame(1, $header['manifest']['chunk_count']);
        $this->assertSame('Old Post', $records[0]['title']);
        $this->assertStringNotContainsString('Old Post', Storage::disk('archive-testing')->get($files[0]));
    }

    public function test_it_can_disable_model_default_scopes_from_the_cli(): void
    {
        TestArticle::query()->create([
            'title' => 'Old Published Post',
            'status' => 'published',
            'created_at' => '2024-01-01 00:00:00',
            'updated_at' => '2024-01-01 00:00:00',
        ]);

        TestArticle::query()->create([
            'title' => 'Old Draft Post',
            'status' => 'draft',
            'created_at' => '2024-02-01 00:00:00',
            'updated_at' => '2024-02-01 00:00:00',
        ]);

        $exitCode = Artisan::call('archive:run', [
            '--model' => TestArticle::class,
            '--before' => '2024-12-31 23:59:59',
            '--disk' => 'archive-testing',
            '--without-scopes' => true,
            '--unencrypted' => true,
        ]);

        $this->assertSame(0, $exitCode);

        $files = Storage::disk('archive-testing')->files('archives');
        $this->assertCount(1, $files);

        $this->assertStringEndsWith('.archive.jsonl', $files[0]);

        $reader = app(ArchiveReader::class);
        $header = $reader->header('archive-testing', $files[0]);
        $records = $reader->records('archive-testing', $files[0])->all();

        $this->assertFalse($header['encrypted']);
        $this->assertNull($header['seal']);
        $this->assertSame([], $header['manifest']['filters']['scopes']);
        $this->assertSame(2, $header['manifest']['record_count']);
        $this->assertSame(['Old Published Post', 'Old Draft Post'], array_column($records, 'title'));
    }

    public static function builderMethodScopes(): array
    {
        return [
            'delete' => ['delete'],
            'whereRaw' => ['whereRaw:1=1'],
            'truncate' => ['truncate'],
        ];
    }

    #[DataProvider('builderMethodScopes')]
    public function test_it_rejects_builder_methods_passed_as_scopes(string $scope): void
    {
        $this->seedTwoArticles();

        foreach ([false, true] as $dryRun) {
            $exitCode = Artisan::call('archive:run', [
                '--model' => TestArticle::class,
                '--disk' => 'archive-testing',
                '--scope' => [$scope],
                '--dry-run' => $dryRun,
            ]);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('is not an allowed archive scope', Artisan::output());
            $this->assertSame(2, TestArticle::query()->count());
            $this->assertSame([], Storage::disk('archive-testing')->allFiles());
        }
    }

    public function test_it_applies_a_default_scope_passed_on_the_cli(): void
    {
        $this->seedTwoArticles();

        $exitCode = Artisan::call('archive:run', [
            '--model' => TestArticle::class,
            '--disk' => 'archive-testing',
            '--scope' => ['published'],
            '--dry-run' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('archived 1 record(s) (dry-run)', Artisan::output());
    }

    public function test_it_warns_when_a_date_filtered_archive_targets_an_unindexed_column(): void
    {
        $exitCode = Artisan::call('archive:run', [
            '--model' => TestArticle::class,
            '--before' => '2024-12-31 23:59:59',
            '--disk' => 'archive-testing',
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('archive date column "created_at" on table "test_articles" has no index', $output);
        $this->assertStringContainsString("\$table->index(['created_at', 'id'])", $output);
        $this->assertCount(1, Storage::disk('archive-testing')->files('archives'));
    }

    public function test_it_does_not_warn_when_the_date_column_is_indexed(): void
    {
        Schema::table('test_articles', function ($table) {
            $table->index(['created_at', 'id']);
        });

        $exitCode = Artisan::call('archive:run', [
            '--model' => TestArticle::class,
            '--after' => '2024-01-01 00:00:00',
            '--disk' => 'archive-testing',
            '--dry-run' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('has no index', Artisan::output());
    }

    public function test_it_does_not_warn_without_a_date_filter(): void
    {
        $exitCode = Artisan::call('archive:run', [
            '--model' => TestArticle::class,
            '--disk' => 'archive-testing',
            '--dry-run' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringNotContainsString('has no index', Artisan::output());
    }

    public function test_it_never_instantiates_a_non_model_class_passed_as_the_model(): void
    {
        CommandSideEffectProbe::$constructed = 0;

        $this->artisan('archive:run', [
            '--model' => CommandSideEffectProbe::class,
            '--before' => '2025-01-01',
        ])
            ->expectsOutputToContain('is not an Eloquent model')
            ->assertFailed();

        $this->assertSame(0, CommandSideEffectProbe::$constructed);
    }

    protected function seedTwoArticles(): void
    {
        TestArticle::query()->create(['title' => 'Published Post', 'status' => 'published']);
        TestArticle::query()->create(['title' => 'Draft Post', 'status' => 'draft']);
    }
}

class TestArticle extends Model
{
    use Archiveable;

    protected $table = 'test_articles';

    protected $guarded = [];

    protected array $archiveScopes = ['published'];

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published');
    }
}
class CommandSideEffectProbe
{
    public static int $constructed = 0;

    public function __construct()
    {
        static::$constructed++;
    }
}
