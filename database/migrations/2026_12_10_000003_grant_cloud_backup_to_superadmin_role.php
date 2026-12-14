<?php

use App\Support\Roles;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * EDIT 4 of 5 for the cloud-backup module — see App\Support\Modules.
 *
 * SUPERADMIN only, and its own migration rather than a second array in the
 * backups grant: the two are separate modules with separate reasons, and a
 * deployment that wants archives without an off-site account should be able to
 * see which grant is which.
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
                ['cloud-backup.read', 'cloud-backup.write'],
            ));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
