<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * sprint_files.file_size: VARCHAR -> BIGINT UNSIGNED.
 *
 * The column has always held a byte count (DropboxController writes
 * $file->getSize()), but it was declared as a string because until now nothing
 * ever did arithmetic with it - it was stored and echoed back to the UI.
 *
 * The quota work makes it the input of a SUM(). Aggregating a VARCHAR is not
 * merely untidy, it is silently wrong: both MySQL and SQLite coerce a
 * non-numeric string to 0 rather than failing, so a single malformed row would
 * quietly under-report usage and hand out free capacity. Typing the column
 * makes the database reject such a value at write time instead.
 *
 * Backfill: any existing non-numeric value is nulled first, in PHP rather than
 * with a driver-specific REGEXP, so the same code path runs on MySQL and on
 * the SQLite used by the test suite. Measured before writing this migration:
 * sprint_files held 0 rows, so the loop is a safety net for other environments
 * (see docs/PROGRESS.md, known blocker #4), not a data migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->nullOutNonNumericSizes();

        Schema::table('sprint_files', function (Blueprint $table) {
            $table->unsignedBigInteger('file_size')->nullable()->change();
        });
    }

    /**
     * Reversible: integers are a strict subset of what the string column
     * accepted, so going back cannot lose or corrupt a value.
     */
    public function down(): void
    {
        Schema::table('sprint_files', function (Blueprint $table) {
            $table->string('file_size')->nullable()->change();
        });
    }

    private function nullOutNonNumericSizes(): void
    {
        DB::table('sprint_files')
            ->select('id', 'file_size')
            ->orderBy('id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    if ($row->file_size === null || ctype_digit((string) $row->file_size)) {
                        continue;
                    }

                    DB::table('sprint_files')->where('id', $row->id)->update(['file_size' => null]);
                }
            });
    }
};
