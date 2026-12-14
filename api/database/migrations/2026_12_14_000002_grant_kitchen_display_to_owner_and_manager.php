<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The seeder gives owner and manager the kitchen display, but databases
     * seeded before that never got it, so an owner opening /kds was told
     * the account has no access. Only adds the permission; nothing is
     * removed. Rollback leaves it in place (removing it would lock owners
     * out of a screen the seeder grants them).
     */
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $permission = Permission::firstOrCreate(['name' => 'use kitchen display', 'guard_name' => 'web']);
        foreach (['owner', 'manager'] as $roleName) {
            Role::where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
