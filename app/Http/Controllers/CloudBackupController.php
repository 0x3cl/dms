<?php

namespace App\Http\Controllers;

use App\Enums\ActivityAction;
use App\Models\ActivityLog;
use App\Models\GoogleDriveSetting;
use App\Services\Backups\GoogleDriveBackupMirror;
use App\Services\Backups\GoogleDriveOAuth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The Google account the Backups module copies its archives to.
 *
 * Its own module rather than a panel on the Backups page, because it is a
 * **credential and not a schedule**: that page decides whether a run is copied,
 * this one decides where to and holds the means. Two names for one grant is how
 * a role ends up holding half of it.
 *
 * ## Setting it up is two steps, and that is Google's shape rather than ours
 *
 * A personal Drive can only be written to by the account that owns it — a
 * service account owns no storage and is refused with `storageQuotaExceeded` —
 * so this acts as the account: save an OAuth client, then consent once in a
 * browser so Google hands back a refresh token.
 *
 * The connection test is deliberately **synchronous**, so a bad setup fails the
 * request with a message while somebody is still looking at the page, rather
 * than silently failing a queued copy at two in the morning.
 */
class CloudBackupController extends Controller
{
    /** Session key for the one-time OAuth state echoed back by Google. */
    private const STATE_KEY = 'cloud_backup_oauth_state';

    public function index(Request $request, GoogleDriveOAuth $oauth): Response
    {
        return Inertia::render('cloud-backup/index', [
            'setting' => GoogleDriveSetting::current()->toSummaryArray(),
            // Shown so it can be pasted into the Google Cloud Console, which
            // refuses the consent unless it matches character for character.
            'redirectUri' => $oauth->redirectUri(),
            'can' => [
                'write' => $request->user()?->can('cloud-backup.write') ?? false,
                'backups' => $request->user()?->can('backups.read') ?? false,
            ],
        ]);
    }

    /**
     * Save the OAuth client.
     *
     * **A blank secret keeps the stored one**, so the folder can be corrected
     * without pasting the secret again — and so the page never has to render a
     * secret in order to let somebody edit the field beside it.
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'folder' => ['nullable', 'string', 'max:255'],
        ]);

        $setting = GoogleDriveSetting::query()->first() ?? new GoogleDriveSetting;

        if (($data['client_secret'] ?? '') === '') {
            unset($data['client_secret']);
        }

        /*
         * A different client cannot use the old client's refresh token, so
         * changing either half drops the connection and asks for consent again
         * — rather than leaving a token that will only fail at copy time, which
         * is hours later and on somebody else's screen.
         */
        $clientChanged = $setting->exists
            && ($data['client_id'] !== $setting->client_id || array_key_exists('client_secret', $data));

        if ($clientChanged) {
            $data += [
                'refresh_token' => null,
                'account_email' => null,
                'connected_at' => null,
                'last_tested_at' => null,
                'last_test_error' => null,
            ];
        }

        $setting->fill([
            ...$data,
            'updated_by_id' => $request->user()->id,
            'updated_by_name' => $request->user()->name,
        ])->save();

        Storage::forgetDisk('google');

        return back()->with('success', $clientChanged
            ? 'Google client saved. Connect the Google account again to finish.'
            : 'Cloud backup settings updated.');
    }

    /**
     * Send the administrator to Google's consent screen.
     *
     * Reached by a plain link, not an Inertia visit: the response is a redirect
     * to another origin, and a browser will not let an XHR follow one. It has to
     * be a top-level navigation — the same family of constraint as the file
     * responses that are reached with `<a href>` rather than `router.visit`.
     */
    public function connect(Request $request, GoogleDriveOAuth $oauth): RedirectResponse
    {
        $setting = GoogleDriveSetting::query()->first();

        if ($setting === null || ! $setting->hasClient()) {
            return back()->with('error', 'Save your Google OAuth client ID and secret before connecting an account.');
        }

        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        return redirect()->away($oauth->consentUrl($setting, $state));
    }

    /**
     * Where Google sends the browser back with a one-time code.
     *
     * An ordinary redirect back from an external site, so it answers with a
     * redirect and a flash rather than an Inertia response.
     */
    public function callback(Request $request, GoogleDriveOAuth $oauth): RedirectResponse
    {
        $setting = GoogleDriveSetting::query()->first();

        if ($setting === null || ! $setting->hasClient()) {
            return to_route('cloud-backup.index')
                ->with('error', 'Save your Google OAuth client ID and secret before connecting an account.');
        }

        /*
         * The state check, and it is the one thing in this controller that must
         * not be simplified away.
         *
         * Without it anyone can hand a signed-in superadmin a callback URL
         * carrying *their* authorization code, and every backup from then on is
         * uploaded to the attacker's Drive — a complete, silent exfiltration of
         * the database, arranged by getting one administrator to click one link.
         *
         * Single-use: pulled from the session whether or not it matches, so a
         * captured callback URL cannot be replayed.
         */
        $expected = $request->session()->pull(self::STATE_KEY);

        if ($expected === null || ! hash_equals($expected, $request->string('state')->value())) {
            return to_route('cloud-backup.index')->with(
                'error',
                'Google Drive was not connected: that sign-in did not start here. Press Connect Google Drive and try again.',
            );
        }

        if ($request->filled('error')) {
            return to_route('cloud-backup.index')
                ->with('error', 'Google Drive was not connected: '.$request->string('error')->value());
        }

        $code = $request->string('code')->value();

        if ($code === '') {
            return to_route('cloud-backup.index')
                ->with('error', 'Google Drive was not connected: no authorization code came back.');
        }

        try {
            $granted = $oauth->exchange($setting, $code);
        } catch (Throwable $exception) {
            return to_route('cloud-backup.index')->with('error', $exception->getMessage());
        }

        $setting->fill([
            'refresh_token' => $granted['refresh_token'],
            'account_email' => $granted['account_email'],
            'connected_at' => now(),
            'last_tested_at' => null,
            'last_test_error' => null,
            'updated_by_id' => $request->user()->id,
            'updated_by_name' => $request->user()->name,
        ])->save();

        Storage::forgetDisk('google');

        ActivityLog::record($request->user(), ActivityAction::CloudBackupConnected, $setting, [
            'account_email' => $granted['account_email'],
            'folder' => $setting->folderOrDefault(),
        ], $request);

        return to_route('cloud-backup.index')->with(
            'success',
            'Google Drive connected'.($granted['account_email'] !== null ? " as {$granted['account_email']}" : '').'.',
        );
    }

    /**
     * Forget the stored consent.
     *
     * The client stays, so reconnecting is one click. This does not revoke the
     * grant at Google — that lives in the account's own third-party access list,
     * and the page says so, because an administrator who thinks they have
     * revoked something they have not is worse off than one who knows.
     *
     * Nothing already on Drive is touched.
     */
    public function disconnect(Request $request): RedirectResponse
    {
        $setting = GoogleDriveSetting::query()->first();

        if ($setting === null) {
            return back();
        }

        $setting->fill([
            'refresh_token' => null,
            'account_email' => null,
            'connected_at' => null,
            'last_tested_at' => null,
            'last_test_error' => null,
            'updated_by_id' => $request->user()->id,
            'updated_by_name' => $request->user()->name,
        ])->save();

        Storage::forgetDisk('google');

        ActivityLog::record($request->user(), ActivityAction::CloudBackupDisconnected, $setting, [], $request);

        return back()->with('success', 'Google Drive disconnected. Backups will be kept on this server only.');
    }

    /**
     * Write a probe file and remove it, so a bad configuration is reported while
     * the administrator is still looking at the page.
     */
    public function test(): RedirectResponse
    {
        $setting = GoogleDriveSetting::query()->first();

        if ($setting === null || ! $setting->isConfigured()) {
            return back()->with('error', 'Connect a Google account before testing the connection.');
        }

        Storage::forgetDisk('google');

        try {
            $folder = app(GoogleDriveBackupMirror::class)->test();
        } catch (Throwable $exception) {
            /*
             * forceFill + saveQuietly keeps test bookkeeping off the row's
             * "last changed by" and out of the trail — it is not an edit
             * somebody made, it is a thing somebody checked. The same reason
             * `last_run_at` is stamped quietly on the schedule.
             */
            $setting->forceFill([
                'last_tested_at' => now(),
                'last_test_error' => $exception->getMessage(),
            ])->saveQuietly();

            return back()->with('error', "Google Drive connection test failed: {$exception->getMessage()}");
        }

        $setting->forceFill(['last_tested_at' => now(), 'last_test_error' => null])->saveQuietly();

        return back()->with('success', "Google Drive reached. A test file was written to {$folder} and removed.");
    }
}
