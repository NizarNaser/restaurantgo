<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Database-level guard behind the API validation: menu prices are never
     * negative, and an order never totals below zero unless it is a reversal
     * (Storno) invoice.
     *
     * MySQL/MariaDB only (SQLite can't add a CHECK to an existing table; the
     * test suite relies on the API validation and Order::booted() instead).
     * Existing data is never changed: if a table already holds a negative
     * value, its constraint is skipped and a warning is logged — fix those
     * rows by hand, then run `php artisan migrate:refresh --path=` on this
     * file to add it.
     *
     * Rollback: `php artisan migrate:rollback --step=1` drops the checks.
     *
     * @var array<string, array{table: string, condition: string}>
     */
    private array $checks = [
        'chk_menu_item_prices_price_non_negative' => ['table' => 'menu_item_prices', 'condition' => 'price >= 0'],
        'chk_menu_items_base_price_non_negative' => ['table' => 'menu_items', 'condition' => 'base_price >= 0'],
        'chk_orders_total_non_negative' => ['table' => 'orders', 'condition' => '(subtotal >= 0 AND total >= 0) OR reversal_of_order_id IS NOT NULL'],
        'chk_order_items_unit_price_non_negative' => ['table' => 'order_items', 'condition' => 'unit_price >= 0'],
    ];

    public function up(): void
    {
        if (! $this->supportsChecks()) {
            return;
        }

        foreach ($this->checks as $name => $check) {
            $violations = DB::table($check['table'])->whereRaw("NOT ({$check['condition']})")->count();

            if ($violations > 0) {
                Log::warning("Skipped CHECK {$name}: {$violations} existing row(s) in {$check['table']} violate it.");
                echo "  ! Skipped {$name}: {$violations} existing row(s) in {$check['table']} violate it.\n";

                continue;
            }

            DB::statement("ALTER TABLE {$check['table']} ADD CONSTRAINT {$name} CHECK ({$check['condition']})");
        }
    }

    public function down(): void
    {
        if (! $this->supportsChecks()) {
            return;
        }

        foreach ($this->checks as $name => $check) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', $check['table'])
                ->where('CONSTRAINT_NAME', $name)
                ->exists();

            if ($exists) {
                DB::statement("ALTER TABLE {$check['table']} DROP CONSTRAINT {$name}");
            }
        }
    }

    private function supportsChecks(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
