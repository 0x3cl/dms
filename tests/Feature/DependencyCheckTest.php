<?php

namespace Tests\Feature;

use App\Enums\GranteeType;
use App\Enums\ShareAbility;
use App\Models\Division;
use App\Models\DocumentType;
use App\Models\DocumentTypeGroup;
use App\Models\ItemShare;
use App\Models\Section;
use App\Models\User;
use App\Services\Files\FolderService;
use App\Support\Deletion\DeclaresDependents;
use App\Support\Deletion\Deletable;
use App\Support\Deletion\DependencyInspector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What is using a record, asked before the delete rather than after.
 *
 * The office's requirement was that a record still in use is refused with a
 * modal naming *where* it is used. Two halves have to hold together for
 * that to mean anything, and both are asserted here: the endpoint the
 * dialog asks, and the refusal the server makes on its own authority — a
 * disabled button is a rule only the page keeps.
 *
 * The distinction this file exists to pin down is **blocking versus
 * advisory**. A division holding sections cannot be deleted. A document
 * type holding documents can, and must stay that way: it soft-deletes,
 * every document already filed under it keeps its type and goes on opening,
 * and refusing instead would leave an office stuck with the first type
 * anybody mistyped the moment one document was filed through it. Asserting
 * that as a property is what stops a later "let us be consistent" change
 * quietly reversing it.
 */
class DependencyCheckTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        return User::factory()->superadmin()->create();
    }

    private function inspect(Model $subject): array
    {
        return app(DependencyInspector::class)->inspect($subject)->toArray();
    }

    // ---------------------------------------------------------------- blocking

    public function test_the_division_refusal_names_each_dependent_and_its_count(): void
    {
        $division = Division::factory()->create(['name' => 'Research Division']);
        Section::factory()->count(3)->for($division)->create();
        User::factory()->count(2)->create(['division_id' => $division->id]);

        $response = $this->actingAs($this->superadmin())->delete("/divisions/{$division->id}");

        $error = session('error');

        $this->assertStringContainsString('Research Division', $error);
        $this->assertStringContainsString('3 sections', $error);
        $this->assertStringContainsString('2 staff accounts', $error);
        $this->assertModelExists($division);
        $response->assertSessionHas('error');
    }

    public function test_the_endpoint_breaks_a_division_down_by_module(): void
    {
        $division = Division::factory()->create(['name' => 'Research Division']);
        Section::factory()->for($division)->create(['name' => 'Textiles Section']);

        $payload = $this->actingAs($this->superadmin())
            ->getJson("/divisions/{$division->id}/dependencies")
            ->assertOk()
            ->json();

        $this->assertTrue($payload['blocked']);
        $this->assertSame('division', $payload['subject']['noun']);

        $sections = collect($payload['dependencies'])->firstWhere('label', 'Sections');

        $this->assertSame(1, $sections['count']);
        $this->assertTrue($sections['blocking']);
        $this->assertContains('Textiles Section', $sections['examples']);
    }

    /**
     * Three names, not fourteen. A modal listing every one of them is a
     * modal nobody reads, and the count already carries the scale.
     */
    public function test_the_examples_are_capped(): void
    {
        $division = Division::factory()->create();
        Section::factory()->count(9)->for($division)->create();

        $payload = $this->actingAs($this->superadmin())
            ->getJson("/divisions/{$division->id}/dependencies")
            ->json();

        $sections = collect($payload['dependencies'])->firstWhere('label', 'Sections');

        $this->assertSame(9, $sections['count']);
        $this->assertCount(3, $sections['examples']);
    }

    public function test_an_empty_division_reports_nothing_and_is_deleted(): void
    {
        $division = Division::factory()->create();

        $payload = $this->actingAs($this->superadmin())
            ->getJson("/divisions/{$division->id}/dependencies")
            ->json();

        $this->assertFalse($payload['blocked']);
        $this->assertSame([], $payload['dependencies']);

        $this->actingAs($this->superadmin())
            ->delete("/divisions/{$division->id}")
            ->assertSessionHas('success');

        $this->assertSoftDeleted($division);
    }

    // ------------------------------------------------- the soft-delete reading

    /**
     * A closed account still sits in its section, and the old guard could
     * not see it: `Section::users()` applies the soft-delete scope, so a
     * section holding nothing but closed accounts read as empty.
     *
     * It is counted now — and marked, so the reader knows why the number is
     * larger than the list of people they can actually find.
     */
    public function test_a_closed_account_still_assigned_to_a_section_is_counted(): void
    {
        $section = Section::factory()->create();
        $closed = User::factory()->inSection($section)->create(['first_name' => 'Nerissa', 'last_name' => 'Cruz']);
        $closed->delete();

        $payload = $this->inspect($section->fresh());
        $staff = collect($payload['dependencies'])->firstWhere('label', 'Staff accounts');

        $this->assertSame(1, $staff['count']);
        $this->assertSame(0, $staff['live']);
        $this->assertSame(1, $staff['trashed']);
        $this->assertStringContainsString('(deleted)', $staff['examples'][0]);
    }

    /**
     * Counted, but not blocking — and that is the whole of the reasoning.
     *
     * There is no trash screen for a division or a section, so a parent
     * refused because of a row nobody can see and nobody can restore is a
     * parent nobody can ever delete. The cascade this would guard against
     * fires on a force delete, which nothing in this application does.
     */
    public function test_a_division_whose_only_section_is_trashed_is_still_deleted(): void
    {
        $division = Division::factory()->create();
        Section::factory()->for($division)->create()->delete();

        $payload = $this->inspect($division->fresh());

        $this->assertFalse($payload['blocked']);
        $this->assertSame(1, collect($payload['dependencies'])->firstWhere('label', 'Sections')['count']);

        $this->actingAs($this->superadmin())
            ->delete("/divisions/{$division->id}")
            ->assertSessionHas('success');

        $this->assertSoftDeleted($division);
    }

    // ------------------------------------------------------------------ advisory

    /**
     * The decision this file exists to protect: a type in use stays
     * deletable, and what the check adds is the consequence, not a refusal.
     */
    public function test_a_document_type_in_use_is_advisory_and_still_deletable(): void
    {
        $type = DocumentType::factory()->create();

        $payload = $this->inspect($type);

        $this->assertFalse($payload['blocked']);

        foreach ($payload['dependencies'] as $entry) {
            $this->assertFalse($entry['blocking'], "{$entry['label']} must never block a type's deletion.");
            $this->assertNotNull($entry['consequence'], "{$entry['label']} is advisory and must say what happens.");
        }
    }

    public function test_a_group_in_use_is_advisory_and_says_its_types_move_to_other(): void
    {
        $group = DocumentTypeGroup::create(['code' => 'ASSETS', 'name' => 'Assets', 'position' => 1]);
        DocumentType::factory()->count(2)->create(['group_id' => $group->id]);

        $payload = $this->inspect($group);

        $this->assertFalse($payload['blocked']);

        $types = collect($payload['dependencies'])->firstWhere('label', 'Document types in this group');

        $this->assertSame(2, $types['count']);
        $this->assertStringContainsString('Other', $types['consequence']);
    }

    /**
     * Deleting a role revokes every share granted to it — `role_id`
     * cascades — and nothing used to say so. It is stated rather than
     * refused, because no screen lists shares by role, so a refusal would
     * send somebody hunting through everyone's storage for rows they
     * cannot see.
     */
    public function test_a_role_states_the_shares_its_deletion_revokes(): void
    {
        $role = Role::findOrCreate('Records Officer', 'web');
        $folder = app(FolderService::class)->rootFor(User::factory()->create());

        ItemShare::create([
            'shareable_type' => $folder->getMorphClass(),
            'shareable_id' => $folder->id,
            'grantee_type' => GranteeType::Role,
            'role_id' => $role->id,
            'ability' => ShareAbility::View,
        ]);

        $payload = $this->inspect($role);

        $this->assertFalse($payload['blocked'], 'A role nobody holds is deletable even when shares point at it.');

        $shares = collect($payload['dependencies'])
            ->firstWhere('label', 'File and folder shares granted to this role');

        $this->assertSame(1, $shares['count']);
        $this->assertFalse($shares['blocking']);
        $this->assertStringContainsString('No file or folder is deleted', $shares['consequence']);
    }

    public function test_a_role_somebody_holds_is_refused_with_the_count(): void
    {
        $role = Role::findOrCreate('Records Officer', 'web');
        User::factory()->count(2)->create()->each(fn (User $u) => $u->assignRole($role));

        $this->actingAs($this->superadmin())
            ->delete("/roles/{$role->id}")
            ->assertSessionHas('error');

        $this->assertStringContainsString('2 accounts holding this role', session('error'));
        $this->assertModelExists($role);
    }

    // ------------------------------------------------------------------- the gate

    /**
     * The breakdown names sections, people and documents, so a count of
     * what is inside a record is a disclosure about that record. It is
     * gated on exactly the grant that reaches the delete itself.
     */
    public function test_the_endpoint_needs_the_modules_delete_grant(): void
    {
        $division = Division::factory()->create();

        // Staff holds `divisions.read` and not `divisions.delete`.
        $this->actingAs(User::factory()->create())
            ->getJson("/divisions/{$division->id}/dependencies")
            ->assertForbidden();
    }

    public function test_a_guest_cannot_ask(): void
    {
        $division = Division::factory()->create();

        $this->get("/divisions/{$division->id}/dependencies")->assertRedirect('/login');
    }

    // ------------------------------------------------------------- the registry

    /**
     * Every subject declares its dependents, and every advisory entry says
     * what happens. A module added to the registry without a declaration is
     * a check that silently answers "nothing uses this".
     */
    public function test_every_deletable_subject_declares_its_dependents(): void
    {
        foreach (Deletable::SUBJECTS as $key => $subject) {
            $model = new $subject['model'];

            $declaration = $model instanceof DeclaresDependents
                ? $model
                : Deletable::declarationFor($model);

            $this->assertNotSame('', $declaration->dependencyNoun(), "{$key} must name itself in a sentence.");

            foreach ($declaration->dependents() as $dependent) {
                $this->assertNotSame('', $dependent->label, "{$key} has an unnamed dependent.");

                if (! $dependent->blocking) {
                    $this->assertNotNull(
                        $dependent->consequence,
                        "{$key}'s '{$dependent->label}' is advisory, so it must state what happens.",
                    );
                }
            }
        }
    }

    /**
     * And every one of them is reachable, behind its own module's grant.
     *
     * The sibling of ModuleRegistryTest's reasoning: a registry entry whose
     * route nobody declared is a check the dialog cannot ask for, and a
     * route declared outside the gate is a disclosure nobody meant to make.
     */
    public function test_every_deletable_subject_has_a_dependency_route_behind_its_delete_grant(): void
    {
        $routes = collect(Route::getRoutes())->filter(
            fn ($route) => str_ends_with((string) $route->uri(), '/dependencies')
        );

        foreach (Deletable::SUBJECTS as $key => $subject) {
            $route = $routes->first(fn ($r) => str_starts_with((string) $r->uri(), $key.'/'));

            $this->assertNotNull($route, "{$key} has no dependencies route.");
            $this->assertContains(
                'permission:'.$subject['permission'],
                $route->gatherMiddleware(),
                "{$key}'s dependencies route is not behind {$subject['permission']}.",
            );
        }
    }
}
