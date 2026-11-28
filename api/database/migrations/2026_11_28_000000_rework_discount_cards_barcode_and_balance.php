<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Discount cards are now registered by the customer's phone number and
     * delivered to the customer (SMS or e-mail) as a personal barcode. The
     * card's percentage is always credited to its balance; the customer
     * then chooses how much of each bill to settle from that balance.
     */
    public function up(): void
    {
        Schema::table('discount_cards', function (Blueprint $table) {
            if (! Schema::hasColumn('discount_cards', 'barcode_token')) {
                $table->string('barcode_token', 64)->nullable()->unique();
            }
            if (! Schema::hasColumn('discount_cards', 'delivery_channel')) {
                $table->string('delivery_channel', 10)->nullable(); // sms|email
            }
            if (! Schema::hasColumn('discount_cards', 'card_sent_at')) {
                $table->dateTime('card_sent_at')->nullable();
            }
        });

        // Existing cards get a barcode too, so they can be re-sent.
        DB::table('discount_cards')->whereNull('barcode_token')->orderBy('id')->each(function ($card) {
            DB::table('discount_cards')->where('id', $card->id)->update(['barcode_token' => Str::random(40)]);
        });

        if (! Schema::hasColumn('orders', 'balance_paid_amount')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->decimal('balance_paid_amount', 12, 3)->default(0);
            });
        }

        // Waiters/bartenders now scan cards themselves — a new permission
        // for using (not administering) discount cards. The seeder covers
        // fresh installs; this covers existing databases.
        if (Schema::hasTable('permissions') && Schema::hasTable('roles')) {
            $permissionClass = Permission::class;
            $roleClass = Role::class;

            $permission = $permissionClass::firstOrCreate(['name' => 'use discount cards', 'guard_name' => 'web']);
            foreach (['owner', 'manager', 'waiter', 'bartender', 'super_admin'] as $roleName) {
                $role = $roleClass::where('name', $roleName)->where('guard_name', 'web')->first();
                $role?->givePermissionTo($permission);
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        Schema::table('discount_cards', function (Blueprint $table) {
            $table->dropUnique(['barcode_token']);
            $table->dropColumn(['barcode_token', 'delivery_channel', 'card_sent_at']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('balance_paid_amount');
        });
    }
};
