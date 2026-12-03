<?php

namespace App\Support\Deletion;

use App\Models\ItemShare;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

/**
 * What uses a role.
 *
 * A declaration class rather than a `dependents()` method, because `Role` is
 * Spatie's model: subclassing it to add an interface would mean repointing
 * `config/permission.php` and every import of it, which is a lot of blast
 * radius for one method. One named exception beats owning somebody else's
 * model.
 */
final readonly class RoleDependents implements DeclaresDependents
{
    public function __construct(private Role $role) {}

    public function dependents(): array
    {
        return [
            new Dependent('Accounts holding this role', fn () => $this->role->users()),

            /*
             * Advisory, not blocking, and the distinction is forced by the
             * screens rather than by the schema. `item_shares.role_id`
             * cascades, so these grants vanish with the role and nothing
             * records it — which is worth saying out loud. But no screen in
             * this application lists shares by role, so refusing the delete
             * would send somebody hunting through everyone's storage for
             * rows they cannot see. State the consequence and let it
             * through; the cascade itself is correct, since a share whose
             * grantee is gone grants access to nobody.
             */
            new Dependent(
                'File and folder shares granted to this role',
                fn () => ItemShare::query()->where('role_id', $this->role->getKey()),
                blocking: false,
                consequence: 'These grants end with the role. No file or folder is deleted.',
                nameColumn: 'shareable_type',
            ),
        ];
    }

    public function dependencyNoun(): string
    {
        return 'role';
    }

    public static function handles(Model $model): bool
    {
        return $model instanceof Role;
    }
}
