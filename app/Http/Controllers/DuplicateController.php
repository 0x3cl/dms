<?php

namespace App\Http\Controllers;

use App\Services\Files\DuplicateFinder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The same bytes, filed more than once.
 *
 * A screen rather than a column on the file listing, because a duplicate is
 * not a property of one file — it is a relationship between two, and the only
 * useful view of it puts both on screen with what each one costs.
 *
 * **No new permission.** It reads a person's own storage under `files.read`,
 * and widens to everyone's under `files.manage` — which is already the one
 * name for "the reach across other people's storage". A `files.duplicates`
 * would be a second name for a grant that exists, which is how a role ends up
 * holding half of one.
 *
 * The scope is a *choice* on the screen and not an inference from the role:
 * an administrator tidying their own storage is doing something different
 * from an administrator looking at the institute's, and a page that silently
 * does the second when asked for the first is reporting other people's files
 * to somebody who asked about theirs.
 */
class DuplicateController extends Controller
{
    public function __construct(private readonly DuplicateFinder $duplicates) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $mayBrowse = $user->can('files.manage');
        $everyone = $mayBrowse && $request->query('scope') === 'everyone';

        $groups = $this->duplicates->groupsFor($user, $everyone);

        return Inertia::render('files/duplicates', [
            'scope' => $everyone ? 'everyone' : 'mine',
            'canBrowseEveryone' => $mayBrowse,
            'groups' => array_map(fn (array $group): array => [
                'checksum' => $group['checksum'],
                'size_bytes' => $group['size_bytes'],
                'count' => $group['count'],
                'reclaimable' => $group['reclaimable'],
                'files' => $group['files']->map(fn ($file): array => [
                    'id' => $file->id,
                    'public_id' => $file->public_id,
                    'name' => $file->name,
                    'folder' => $file->folder?->name,
                    'owner' => $file->owner?->displayName(),
                    'code' => $file->document?->code,
                    'created_at' => $file->created_at?->toIso8601String(),
                ])->values()->all(),
            ], $groups),
            // The sum of what every group but its first copy occupies. Stated
            // once on the server so the page cannot arrive at a different
            // figure from the rows it is drawing.
            'reclaimable' => array_sum(array_column($groups, 'reclaimable')),
        ]);
    }
}
