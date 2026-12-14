<?php

use App\Support\Roles;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * EDIT 4 of 5 for the backups module — see App\Support\Modules.
 *
 * SUPERADMIN only, and not part of the `Staff` floor. A gzipped dump is every
 * row in the application — accounts, document bodies, recipient lists, share
 * tokens — in one file, so taking a copy of it is not something an ordinary
 * account holds by default.
 *
 * `down()` is empty on purpose: removing the permission while the route still
 * gates on it locks the module rather than restoring it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $role = Role::query()->where('name', Roles::SUPERADMIN)->first();

        if ($role) {
            $role->givePermissionTo(array_map(
                fn (string $name) => Permission::findOrCreate($name, $role->guard_name),
                [
                    'backups.read',
                    'backups.write',
                    'backups.create',
                    'backups.download',
                    'backups.delete',
                ],
            ));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
