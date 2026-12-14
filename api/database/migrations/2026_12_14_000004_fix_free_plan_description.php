<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The Free plan's description still named the old brand and promised
     * "limited menu size and a single branch", while the plan's limits shown
     * right under it (from max_* columns) can be unlimited. Replace only
     * that exact seeded text; a description an admin wrote is left alone.
     * The limits themselves are shown from the plan's own columns.
     *
     * Rollback restores the previous text.
     */
    private const OLD = [
        'Try RestaurantGo at no cost, with limited menu size and a single branch.',
        'Try RestoAtlas at no cost, with limited menu size and a single branch.',
    ];

    private const NEW = 'Start with RestoAtlas at no cost.';

    public function up(): void
    {
        DB::table('plans')->where('slug', 'free')->whereIn('description', self::OLD)->update(['description' => self::NEW]);
    }

    public function down(): void
    {
        DB::table('plans')->where('slug', 'free')->where('description', self::NEW)->update(['description' => self::OLD[1]]);
    }
};
