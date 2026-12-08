<?php

/*
|--------------------------------------------------------------------------
| Archive Config
|--------------------------------------------------------------------------
*/

return [
	'disk' => env('ARCHIVE_DISK', env('FILESYSTEM_DISK', 'local')),

	'path' => env('ARCHIVE_PATH', 'archives'),

	'models' => [],

	'encryption' => [
		'enabled' => true,
		'driver' => 'crypt',
	],

	'query' => [
		'chunk_size' => 500,
		/*
		| The --before / --after filters run range queries on this column (or a
		| model's $archiveDateColumn), so it must be indexed in the host app or
		| each chunk may scan the whole table. Lead the index with the date
		| column and include the primary key, e.g. $table->index(['created_at', 'id']).
		| archive:run warns when a date-filtered run finds no such index.
		*/
		'date_column' => 'created_at',
		'scopes' => [],
		'relationships' => [],
	],

	'fixtures' => [
		'path' => 'fixtures',
		'seeders' => false,
	],
];
