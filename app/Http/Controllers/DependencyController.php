<?php

namespace App\Http\Controllers;

use App\Models\Division;
use App\Models\DocumentType;
use App\Models\DocumentTypeGroup;
use App\Models\Section;
use App\Models\User;
use App\Services\Files\OwnershipTransferService;
use App\Support\Deletion\DependencyInspector;
use Illuminate\Http\JsonResponse;
use Spatie\Permission\Models\Role;

/**
 * What else is using a record, asked before the delete rather than after.
 *
 * This is the `files.delete-preview` shape applied to the directory
 * modules: the dialog asks when it opens, so somebody learns a division is
 * still holding fourteen people *before* they press Delete, instead of
 * meeting a refusal afterwards. The answer cannot travel on a flash key —
 * there are exactly two, both plain strings — and a count is the kind of
 * thing a sentence loses.
 *
 * It decides nothing. Every `destroy()` asks the same inspector and refuses
 * on its own authority, because a control a page merely disables is a rule
 * only the page keeps. This endpoint exists so the page can explain, not so
 * it can enforce.
 *
 * Each action sits inside its module's own `{module}.delete` group in
 * `routes/web.php`, gated by the grant that reaches the delete itself: the
 * breakdown names sections, people and documents, so a count of what is
 * inside a record is a disclosure about that record.
 */
class DependencyController extends Controller
{
    public function __construct(
        private readonly DependencyInspector $inspector,
        private readonly OwnershipTransferService $transfers,
    ) {}

    public function division(Division $division): JsonResponse
    {
        return response()->json($this->inspector->inspect($division)->toArray());
    }

    public function section(Section $section): JsonResponse
    {
        return response()->json($this->inspector->inspect($section)->toArray());
    }

    public function role(Role $role): JsonResponse
    {
        return response()->json($this->inspector->inspect($role)->toArray());
    }

    public function documentType(DocumentType $documentType): JsonResponse
    {
        return response()->json($this->inspector->inspect($documentType)->toArray());
    }

    public function documentTypeGroup(DocumentTypeGroup $documentTypeGroup): JsonResponse
    {
        return response()->json($this->inspector->inspect($documentTypeGroup)->toArray());
    }

    /**
     * An account, plus the totals the close dialog gates its choice on.
     *
     * `holdings()` rather than a fourth count of the same rows: it is what
     * `UserController::destroy()` and `ProfileController::destroy()` both
     * decide on, so the dialog that asks for the choice and the endpoint
     * that enforces it cannot disagree about whether there is one to make.
     */
    public function user(User $user): JsonResponse
    {
        return response()->json(
            $this->inspector->inspect($user)->toArray()
            + ['holdings' => $this->transfers->holdings($user)]
        );
    }
}
