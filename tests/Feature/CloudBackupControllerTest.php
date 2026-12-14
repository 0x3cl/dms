<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Models\GoogleDriveSetting;
use App\Models\User;
use App\Services\Backups\GoogleDriveOAuth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Google account, and the one check in it that must not be simplified away.
 *
 * **The OAuth `state`.** Without it, anyone can hand a signed-in administrator
 * a callback URL carrying *their own* authorization code — and every backup
 * from that moment on is uploaded to the attacker's Drive. That is a complete,
 * silent exfiltration of the database, arranged by getting one person to click
 * one link, and it leaves no trace anybody would look at. Three tests here are
 * about it: a mismatched state, a missing one, and a replayed one.
 *
 * The rest is about the credential never coming back out. The secret and the
 * refresh token are encrypted, `$hidden`, and absent from every Inertia prop —
 * asserted as an absence, because the failure is silent: nothing breaks when a
 * secret is shipped to a page, it is simply in the markup.
 */
class CloudBackupControllerTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(bool $write = true): User
    {
        $role = Role::findOrCreate($write ? 'Cloud Admin' : 'Cloud Reader', 'web');
        $role->givePermissionTo(Permission::findOrCreate('cloud-backup.read', 'web'));

        if ($write) {
            $role->givePermissionTo(Permission::findOrCreate('cloud-backup.write', 'web'));
        }

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** A saved client, with no account connected yet. */
    private function client(): GoogleDriveSetting
    {
        return GoogleDriveSetting::query()->create([
            'client_id' => 'original.apps.googleusercontent.com',
            'client_secret' => 'original-secret',
            'folder' => 'DocTrack Backups',
        ]);
    }

    /** A client with consent already granted. */
    private function connected(): GoogleDriveSetting
    {
        $setting = $this->client();

        $setting->fill([
            'refresh_token' => 'a-refresh-token',
            'account_email' => 'records@ptri.dost.gov.ph',
            'connected_at' => now(),
        ])->save();

        return $setting->refresh();
    }

    // ---------------------------------------------------------------- the page

    /** It renders with nothing configured, which is every install on day one. */
    public function test_the_page_renders_with_nothing_configured(): void
    {
        $this->actingAs($this->administrator())
            ->get('/cloud-backup')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('cloud-backup/index', false)
                ->where('setting.configured', false)
                ->where('setting.has_client', false));
    }

    /**
     * **Neither secret reaches the browser.** Asserted over the whole serialized
     * page rather than key by key, because the failure this guards against is
     * somebody adding a prop later that happens to carry the model.
     */
    public function test_no_credential_appears_in_any_prop(): void
    {
        $this->connected();

        $response = $this->actingAs($this->administrator())->get('/cloud-backup')->assertOk();

        $body = $response->getContent();

        $this->assertStringNotContainsString('original-secret', $body);
        $this->assertStringNotContainsString('a-refresh-token', $body);
    }

    /** The redirect URI is shown, because Google refuses a mismatch. */
    public function test_the_redirect_uri_is_shown(): void
    {
        $this->actingAs($this->administrator())
            ->get('/cloud-backup')
            ->assertInertia(fn ($page) => $page->where('redirectUri', app(GoogleDriveOAuth::class)->redirectUri()));
    }

    /** Reading is not writing. */
    public function test_read_alone_cannot_change_the_client(): void
    {
        $reader = $this->administrator(write: false);

        $this->actingAs($reader)
            ->from('/cloud-backup')
            ->put('/cloud-backup', ['client_id' => 'new.apps.googleusercontent.com'])
            ->assertRedirect('/cloud-backup')
            ->assertSessionHas('error');

        $this->actingAs($reader)
            ->from('/cloud-backup')
            ->post('/cloud-backup/test')
            ->assertSessionHas('error');
    }

    // ------------------------------------------------------------- the client

    /**
     * **A blank secret keeps the stored one**, so the folder can be corrected
     * without anybody pasting a credential again — and so the page never has to
     * render one in order to let somebody edit the field beside it.
     */
    public function test_a_blank_secret_keeps_the_stored_one(): void
    {
        $setting = $this->connected();

        $this->actingAs($this->administrator())
            ->put('/cloud-backup', [
                'client_id' => 'original.apps.googleusercontent.com',
                'client_secret' => '',
                'folder' => 'Somewhere Else',
            ])
            ->assertSessionHas('success');

        $setting->refresh();

        $this->assertSame('original-secret', $setting->client_secret);
        $this->assertSame('Somewhere Else', $setting->folder);

        // And the connection survives, because nothing about the client changed.
        $this->assertSame('a-refresh-token', $setting->refresh_token);
    }

    /**
     * Changing either half of the client drops the connection, because a
     * different client cannot use the old client's refresh token — and leaving
     * the token in place means a copy that only fails hours later, on somebody
     * else's screen.
     */
    public function test_changing_the_client_id_drops_the_connection(): void
    {
        $setting = $this->connected();

        $this->actingAs($this->administrator())
            ->put('/cloud-backup', ['client_id' => 'different.apps.googleusercontent.com'])
            ->assertSessionHas('success');

        $setting->refresh();

        $this->assertNull($setting->refresh_token);
        $this->assertNull($setting->account_email);
        $this->assertNull($setting->connected_at);
    }

    /** And so does changing the secret, by the same argument. */
    public function test_changing_the_secret_drops_the_connection(): void
    {
        $setting = $this->connected();

        $this->actingAs($this->administrator())
            ->put('/cloud-backup', [
                'client_id' => 'original.apps.googleusercontent.com',
                'client_secret' => 'a-new-secret',
            ]);

        $this->assertNull($setting->refresh()->refresh_token);
    }

    /** A client ID is required: there is nothing to save without one. */
    public function test_a_client_id_is_required(): void
    {
        $this->actingAs($this->administrator())
            ->put('/cloud-backup', ['client_id' => ''])
            ->assertSessionHasErrors('client_id');
    }

    // ------------------------------------------------------------- connecting

    /** Connecting before there is a client to connect with says so. */
    public function test_connecting_without_a_client_is_refused(): void
    {
        $this->actingAs($this->administrator())
            ->from('/cloud-backup')
            ->get('/cloud-backup/connect')
            ->assertRedirect('/cloud-backup')
            ->assertSessionHas('error');
    }

    /** With one, it leaves for Google and puts a state in the session. */
    public function test_connecting_sends_the_administrator_to_google(): void
    {
        $this->client();

        $response = $this->actingAs($this->administrator())->get('/cloud-backup/connect');

        $response->assertRedirectContains('accounts.google.com');
        $this->assertNotNull(session('cloud_backup_oauth_state'));

        // Offline access and a forced consent, or Google hands back no refresh
        // token on a second authorisation and the connection silently expires.
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('access_type=offline', $location);
        $this->assertStringContainsString('prompt=consent', $location);
    }

    // -------------------------------------------------- the state check

    /**
     * A callback whose state does not match the session is refused, and this is
     * the test that matters most in this file.
     */
    public function test_a_mismatched_state_is_refused(): void
    {
        $setting = $this->client();

        $this->actingAs($this->administrator());
        $this->get('/cloud-backup/connect');

        $this->get('/cloud-backup/callback?code=attacker-code&state=not-the-one')
            ->assertRedirect(route('cloud-backup.index'))
            ->assertSessionHas('error');

        $this->assertNull($setting->refresh()->refresh_token);
    }

    /** A callback with no state at all is the same refusal. */
    public function test_a_missing_state_is_refused(): void
    {
        $setting = $this->client();

        $this->actingAs($this->administrator());

        $this->get('/cloud-backup/callback?code=attacker-code')
            ->assertSessionHas('error');

        $this->assertNull($setting->refresh()->refresh_token);
    }

    /**
     * **The state is single-use.** It is pulled from the session whether or not
     * it matched, so a captured callback URL cannot be replayed — which is the
     * half of this that a `hash_equals` alone would not give.
     */
    public function test_a_state_cannot_be_replayed(): void
    {
        $this->client();

        $this->actingAs($this->administrator());
        $this->get('/cloud-backup/connect');

        $state = session('cloud_backup_oauth_state');

        // First use: the exchange itself will fail without a real Google, but
        // the state has been spent either way, which is the point.
        $this->get("/cloud-backup/callback?code=first&state={$state}");

        $this->assertNull(session('cloud_backup_oauth_state'));

        $this->get("/cloud-backup/callback?code=second&state={$state}")
            ->assertSessionHas('error');
    }

    /** Google's own refusal is reported rather than swallowed. */
    public function test_a_declined_consent_is_reported(): void
    {
        $this->client();

        $this->actingAs($this->administrator());
        $this->get('/cloud-backup/connect');
        $state = session('cloud_backup_oauth_state');

        $this->get("/cloud-backup/callback?error=access_denied&state={$state}")
            ->assertSessionHas('error');
    }

    // ----------------------------------------------------------- disconnecting

    /**
     * Disconnecting forgets the consent and **keeps the client**, so
     * reconnecting is one click — and it is on the activity trail, because
     * taking the off-site copy away is a decision somebody made.
     */
    public function test_disconnecting_keeps_the_client(): void
    {
        $setting = $this->connected();

        $this->actingAs($this->administrator())
            ->delete('/cloud-backup/connection')
            ->assertSessionHas('success');

        $setting->refresh();

        $this->assertNull($setting->refresh_token);
        $this->assertNull($setting->account_email);
        $this->assertSame('original.apps.googleusercontent.com', $setting->client_id);
        $this->assertSame('original-secret', $setting->client_secret);

        $this->assertDatabaseHas('activity_logs', [
            'action' => ActivityAction::CloudBackupDisconnected->value,
        ]);
    }

    /** Testing before anything is connected says so rather than throwing. */
    public function test_testing_without_a_connection_is_refused(): void
    {
        $this->actingAs($this->administrator())
            ->from('/cloud-backup')
            ->post('/cloud-backup/test')
            ->assertRedirect('/cloud-backup')
            ->assertSessionHas('error');
    }

    // ------------------------------------------------------------- the model

    /**
     * An `APP_KEY` rotation must not 500 this page — or the Backups page with
     * it, which reads the same row to decide whether to offer a copy. So the
     * decrypt failure is swallowed and the answer is "not configured".
     */
    public function test_an_undecryptable_secret_reads_as_not_configured(): void
    {
        $setting = $this->connected();

        // What a key rotation leaves behind: ciphertext this key cannot read.
        $setting->getConnection()->table('google_drive_settings')
            ->where('id', $setting->id)
            ->update(['client_secret' => 'not-ciphertext-at-all']);

        $fresh = GoogleDriveSetting::query()->sole();

        $this->assertFalse($fresh->hasClient());
        $this->assertFalse($fresh->isConfigured());

        $this->actingAs($this->administrator())->get('/cloud-backup')->assertOk();
    }
}
