<?php

namespace App\Support\Deletion;

use App\Models\Division;
use App\Models\DocumentType;
use App\Models\DocumentTypeGroup;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;

/**
 * Every record whose deletion is checked, and the grant that reaches it.
 *
 * One list, for the same reason `App\Support\Modules` is one list: a module
 * added here and not to its route is a check nobody runs, and a route added
 * without an entry here is a gate nobody declared. `DataIntegrityTest` walks
 * this, so neither half can land alone.
 *
 * The permission is the module's own `delete` grant — the same one that
 * reaches the delete itself. The breakdown names sections and people, so it
 * is a disclosure about the record and is gated exactly as the act is.
 */
final class Deletable
{
    /** @var array<string, array{model: class-string<Model>, permission: string}> */
    public const SUBJECTS = [
        'divisions' => ['model' => Division::class, 'permission' => 'divisions.delete'],
        'sections' => ['model' => Section::class, 'permission' => 'sections.delete'],
        'roles' => ['model' => Role::class, 'permission' => 'roles.delete'],
        'users' => ['model' => User::class, 'permission' => 'users.delete'],
        'document-types' => ['model' => DocumentType::class, 'permission' => 'document-types.delete'],
        'document-type-groups' => ['model' => DocumentTypeGroup::class, 'permission' => 'document-types.delete'],
    ];

    /** The declaration for a model that cannot carry the contract itself. */
    public static function declarationFor(Model $model): DeclaresDependents
    {
        if (RoleDependents::handles($model)) {
            /** @var Role $model */
            return new RoleDependents($model);
        }

        throw new InvalidArgumentException($model::class.' does not declare what depends on it.');
    }
}
