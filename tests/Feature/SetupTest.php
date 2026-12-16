<?php

namespace Tests\Feature;

use App\Services\Setup\SetupInspector;
use App\Support\Modules;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The readiness screen, and the two things about it that are rules rather than
 * presentation: who may open it, and what a check is allowed to say.
 */
class SetupTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): \App\Models\User
    {
        Role::findOrCreate(Roles::SUPERADMIN, 'web');

        return tap(\App\Models\User::factory()->create())->assignRole(Roles::SUPERADMIN);
    }

    public function test_a_superadmin_opens_it(): void
    {
        $this->actingAs($this->superadmin())
            ->get('/setup')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('setup/index', false)
                ->has('groups')
                ->has('summary.healthy'));
    }

    /**
     * Gated on the role, which is the point of the module.
     *
     * Everything it reports is a fact about the server and the remedy for each
     * line is a shell, so there is nobody to grant it to who is not already
     * SUPERADMIN — which is why it carries `role:` and not a `{module}.read`
     * checkbox somebody could hand out.
     */
    public function test_an_ordinary_account_may_not_open_it(): void
    {
        $staff = tap(\App\Models\User::factory()->create())
            ->assignRole(tap(Role::findOrCreate(Roles::STAFF, 'web'))->syncPermissions([]));

        $this->actingAs($staff)->get('/setup')->assertForbidden();
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/setup')->assertRedirect('/login');
    }

    /**
     * It is not a permission module, and must not become one by accident.
     *
     * A `setup.*` name in the registry would be a checkbox on the roles screen
     * granting a diagnosis of a machine the holder cannot reach, which is
     * exactly what that registry says it does not hold.
     */
    public function test_it_adds_no_permission_to_the_registry(): void
    {
        $this->assertNotContains('setup', Modules::MODULES);
        $this->assertEmpty(array_filter(
            Modules::permissions(),
            fn (string $permission): bool => str_starts_with($permission, 'setup.'),
        ));
    }

    /**
     * Every check answers in the same vocabulary, asserted as a property over
     * whatever the inspector returns rather than as a list of the checks there
     * are today — so a check added later cannot quietly invent a fourth state
     * or omit the remedy, which is the one field somebody actually came for.
     */
    public function test_every_check_is_shaped_the_same_way(): void
    {
        $checks = app(SetupInspector::class)->flat();

        $this->assertNotEmpty($checks);

        foreach ($checks as $check) {
            $this->assertSame(
                ['key', 'label', 'ok', 'required', 'detail', 'group'],
                array_keys($check),
                'A check changed shape: '.($check['key'] ?? '?'),
            );
            $this->assertContains($check['ok'], [true, false, null], $check['key']);
            $this->assertIsBool($check['required']);
            $this->assertNotSame('', trim((string) $check['detail']), $check['key'].' has no remedy.');
        }
    }

    /**
     * An optional failure is not a broken installation.
     *
     * An install with no Reverb and no Drive account works completely, and a
     * screen that reports it as red is one nobody reads when something really
     * is missing. Reverb is deliberately the subject: this suite runs with
     * `BROADCAST_CONNECTION=null`, so it is genuinely unconfigured here.
     */
    public function test_an_unconfigured_optional_feature_does_not_fail_the_install(): void
    {
        $inspector = app(SetupInspector::class);

        $realtime = collect($inspector->flat())->firstWhere('key', 'reverb_config');

        $this->assertNotNull($realtime);
        $this->assertFalse($realtime['required']);
        $this->assertTrue($inspector->healthy());
        $this->assertSame(0, $inspector->summary()['failed']);
    }

    /** The same list from a shell, for a deploy script to fail on. */
    public function test_the_doctor_command_reports_the_same_verdict(): void
    {
        $this->artisan('setup:doctor')
            ->assertExitCode(app(SetupInspector::class)->healthy() ? 0 : 1);
    }
}
