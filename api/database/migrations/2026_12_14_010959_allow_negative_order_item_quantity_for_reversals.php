<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A reversal (Storno) invoice mirrors the original's lines with negative
 * quantities, but order_items.quantity was UNSIGNED, so MySQL rejected every
 * reversal with "Out of range value for column 'quantity'". Only the column
 * type changes; no existing row is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->integer('quantity')->change();
        });
    }

    /**
     * Refuses to run once reversal lines exist: making the column unsigned
     * again would fail on them (or corrupt them), and reversals must never be
     * deleted. Undo such a state with a counter-entry, not a rollback.
     */
    public function down(): void
    {
        if (DB::table('order_items')->where('quantity', '<', 0)->exists()) {
            throw new RuntimeException('Order lines with negative quantities (reversal invoices) exist; the quantity column cannot be made unsigned again.');
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->change();
        });
    }
};
