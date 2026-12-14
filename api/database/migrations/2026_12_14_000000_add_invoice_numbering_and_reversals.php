<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-restaurant invoice numbers and reversal (Storno) invoices.
     *
     * - orders.invoice_number: a number per tenant, given when an order
     *   becomes paid (see Order::booted()). Unique per tenant. Existing
     *   invoices keep a null number and go on showing their order id, so no
     *   existing invoice is renumbered.
     * - tenants.invoice_counter: the last number handed out. Seeded with the
     *   tenant's highest existing paid order id, so a new number can never
     *   repeat a number an old invoice of the same restaurant already shows.
     * - reversal columns: a paid invoice is no longer deleted; it is
     *   cancelled by a reversal invoice (reversal_of_order_id) and keeps
     *   who/when/why on the original.
     *
     * Rollback: `php artisan migrate:rollback --step=1` drops these columns
     * (reversal invoices created meanwhile stay as ordinary rows with
     * negative totals; delete them by hand only after an accountant agrees).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('invoice_number')->nullable()->after('tracking_code');
            $table->unsignedBigInteger('reversal_of_order_id')->nullable()->after('invoice_number');
            $table->timestamp('reversed_at')->nullable()->after('reversal_of_order_id');
            $table->unsignedBigInteger('reversed_by_user_id')->nullable()->after('reversed_at');
            $table->string('reversal_reason', 500)->nullable()->after('reversed_by_user_id');

            $table->unique(['tenant_id', 'invoice_number']);
            // One reversal per invoice, enforced by the database too.
            $table->unique('reversal_of_order_id');
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedInteger('invoice_counter')->default(0);
        });

        DB::table('orders')
            ->where('payment_status', 'paid')
            ->selectRaw('tenant_id, MAX(id) as max_id')
            ->groupBy('tenant_id')
            ->get()
            ->each(fn ($row) => DB::table('tenants')->where('id', $row->tenant_id)->update(['invoice_counter' => $row->max_id]));
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'invoice_number']);
            $table->dropUnique(['reversal_of_order_id']);
            $table->dropColumn(['invoice_number', 'reversal_of_order_id', 'reversed_at', 'reversed_by_user_id', 'reversal_reason']);
        });

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('invoice_counter');
        });
    }
};
