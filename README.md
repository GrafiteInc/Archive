![Grafite Archive](GrafiteArchive-banner.png)

**Archive** - A simple data archiving package.

[![Build Status](https://github.com/GrafiteInc/Archive/workflows/php-package-tests.yml/badge.svg?branch=main)](https://github.com/GrafiteInc/Archive/actions?query=workflow%3A%22PHP+Package+Tests%22)
[![Maintainability](https://qlty.sh/gh/GrafiteInc/projects/Archive/maintainability.svg)](https://qlty.sh/gh/GrafiteInc/projects/Archive)
[![Packagist](https://img.shields.io/packagist/dt/grafite/archive.svg)](https://packagist.org/packages/grafite/archive)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://opensource.org/licenses/MIT)

The archiving package is designed for helping long term applications with data handling. You have the power to archive old data sets to json storage files in S3 based on time frames. These same files can be restored with the restore command handling a specified date range.

##### Author(s):
* [Matt Lantz](https://github.com/mlantz) ([@mattylantz](http://twitter.com/mattylantz), mattlantz at gmail dot com)

## Requirements

1. PHP 8.4+

## Compatibility and Support

| Laravel Version | Package Tag | Supported |
|-----------------|-------------|-----------|
| ^12.x - ^13.x | 1.x | yes |

### Installation

Start a new Laravel project:
```php
composer create-project laravel/laravel your-project-name
```

Then run the following to add Archive
```php
composer require "grafite/archive"
```

Time to publish those assets!
```php
php artisan vendor:publish --provider="Grafite\Archive\GrafiteArchiveProvider"
```

### Current Command Surface

The package currently provides the first archive workflow command:

```php
php artisan archive:run --model="App\\Models\\Post" --before="2024-12-31 23:59:59"
```

Exports are encrypted by default using Laravel's `APP_KEY`. You can configure default models, scopes, relationships, archive disk, and archive path in `config/archive.php`, then override those defaults from the command line with options such as `--scope`, `--with`, `--without-scopes`, `--without-relationships`, `--unencrypted`, and `--dry-run`.

### Scopes

Archive queries can be narrowed with the model's local scopes. Scopes are written as `name` or `name:arg1,arg2`, and names may be camelCase, snake_case or kebab-case.

```php
class Post extends Model
{
    use Archiveable;

    // Applied by default on every archive run (always allowed).
    protected array $archiveScopes = ['published'];

    // Additional scopes that may be requested with --scope.
    protected array $archiveAllowedScopes = ['byAuthor'];

    public function scopePublished(Builder $query): void { /* ... */ }

    public function scopeByAuthor(Builder $query, string $authorId): void { /* ... */ }
}
```

```php
php artisan archive:run --model="App\\Models\\Post" --scope="byAuthor:42"
```

A `--scope` value (or the `scopes` option passed to `ArchiveManager::archive()`) must be one of the model's default `$archiveScopes` or listed in `$archiveAllowedScopes`. If the model doesn't declare `$archiveAllowedScopes`, the list comes from `archive.query.allowed_scopes` in the config. It must also be a real local scope on the model (`scopeFoo()` or a `#[Scope]` method), and it must receive a number of arguments the scope accepts. Anything else is rejected before a query runs, including query builder methods such as `delete` or `whereRaw`.

### Indexing the Archive Date Column

`--before` and `--after` filter on the archive date column (`archive.query.date_column`, default `created_at`, or a model's `$archiveDateColumn`). **That column must be indexed in your application.** Laravel's `timestamps()` does not index `created_at`, and without an index every archive query can scan the entire table.

Exports are read with `chunkById`, so each chunk filters by the date range and pages by primary key. Use a composite index that leads with the date column and includes the primary key:

```php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'id']);
        });
    }
};
```

A plain `$table->index('created_at')` is the minimum. The date column must be the first column of the index: an index on `['status', 'created_at']` will not serve the range filter.

When a date-filtered `archive:run` finds no index led by the date column, it prints a warning before archiving that model. The archive still runs.

### Archive Format

Archives are streamed in chunks of `archive.query.chunk_size` records (default `500`), so memory use stays flat regardless of how many records are exported. Each archive is a JSON Lines file:

- **Line 1** is a header: `{"format":"grafite-archive","version":2,"encrypted":...,"manifest":{...},"seal":...}`. The manifest includes `archive_id`, `record_count`, `chunk_size`, `chunk_count`, and the filters used.
- **Unencrypted archives** (`*.archive.jsonl`) contain one record per line.
- **Encrypted archives** (`*.archive.enc`) contain one encrypted chunk per line. Each chunk is encrypted independently and carries the archive id and its index. The header `seal` is an encrypted copy of the counts, so reordered, missing, truncated, or swapped-in chunks are detected.

Read an archive back as a lazy stream of records with `ArchiveReader`, which verifies integrity as it reads:

```php
use Grafite\Archive\Services\ArchiveReader;

$reader = app(ArchiveReader::class);

$reader->header('s3', $path)['manifest'];

$reader->records('s3', $path)->each(function (array $record) {
    // ...
});
```

> Archives written before version 2 (a single JSON document with one encrypted `payload`) are not readable by `ArchiveReader`.

## Documentation

[https://documentation.grafite.ca/docs/utilities-archive](https://documentation.grafite.ca/docs/utilities-archive)

## License
Archive is open-sourced software licensed under the [MIT license](http://opensource.org/licenses/MIT)

### Bug Reporting and Feature Requests
Please add as many details as possible regarding submission of issues and feature requests

### Disclaimer
THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
