<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A table number may appear only once per hall. Existing data is never
     * changed: if a hall already has duplicate numbers, the index is skipped
     * and a warning is logged. Rename those tables in Restaurant Setup, then
     * re-run this migration to add the index.
     *
     * Rollback: `php artisan migrate:rollback --step=1` drops the index.
     */
    public function up(): void
    {
        $duplicates = DB::table('tables')
            ->select('hall_id', 'table_number')
            ->groupBy('hall_id', 'table_number')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            Log::warning('Skipped unique (hall_id, table_number): duplicates exist.', ['duplicates' => $duplicates->all()]);
            echo "  ! Skipped unique table number per hall: {$duplicates->count()} duplicate number(s) exist.\n";

            return;
        }

        Schema::table('tables', function (Blueprint $table) {
            $table->unique(['hall_id', 'table_number'], 'tables_hall_id_table_number_unique');
        });
    }

    public function down(): void
    {
        if ($this->indexExists()) {
            Schema::table('tables', function (Blueprint $table) {
                $table->dropUnique('tables_hall_id_table_number_unique');
            });
        }
    }

    private function indexExists(): bool
    {
        return collect(Schema::getIndexes('tables'))->contains(fn ($index) => $index['name'] === 'tables_hall_id_table_number_unique');
    }
};
