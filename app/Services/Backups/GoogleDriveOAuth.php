<?php

namespace App\Services\Backups;

use App\Models\GoogleDriveSetting;
use Google\Client;
use Google\Service\Drive;
use RuntimeException;

/**
 * The one-time consent that lets DocTrack copy backups into someone's own
 * Google Drive, and the token refresh that keeps it working afterwards.
 *
 * A personal Drive cannot be written to by a service account — it owns no
 * storage quota — so the app acts as the account itself. The consent is asked
 * for once, in a browser; everything after that runs off the refresh token.
 */
class GoogleDriveOAuth
{
    /**
     * Only files this app created. A backup tree is exactly that, so the wider
     * `drive` scope would be asking for access to the person's whole Drive for
     * no gain — and it is one of Google's restricted scopes, which a published
     * app has to pass a security assessment for.
     */
    public const SCOPES = [Drive::DRIVE_FILE];

    /** Where Google sends the browser back to. Must match the Cloud Console entry exactly. */
    public function redirectUri(): string
    {
        return route('cloud-backup.callback');
    }

    /**
     * The consent URL to send the admin to.
     *
     * access_type=offline is what makes Google return a refresh token at all,
     * and prompt=consent forces it to be re-issued even if this client was
     * approved before — without it a re-connect comes back with an access
     * token only and the copy stops working an hour later.
     *
     * $state is echoed back to the callback and must be checked there: it is
     * what stops someone else's authorization code being planted on this
     * install, which would point the backups at *their* Drive.
     */
    public function consentUrl(GoogleDriveSetting $setting, string $state): string
    {
        $client = $this->client($setting);
        $client->setState($state);

        return $client->createAuthUrl();
    }

    /**
     * Trade the one-time code from the callback for a refresh token.
     *
     * @return array{refresh_token: string, account_email: string|null}
     */
    public function exchange(GoogleDriveSetting $setting, string $code): array
    {
        $client = $this->client($setting);
        $token = $client->fetchAccessTokenWithAuthCode($code);

        if (isset($token['error'])) {
            throw new RuntimeException('Google refused the connection: '.($token['error_description'] ?? $token['error']));
        }

        if (($token['refresh_token'] ?? '') === '') {
            throw new RuntimeException('Google did not return a refresh token. Remove DocTrack from your Google account\'s third-party access and connect again.');
        }

        return ['refresh_token' => $token['refresh_token'], 'account_email' => $this->accountEmail($client)];
    }

    /**
     * An authenticated client for the stored connection.
     *
     * The access token lives about an hour, so it is fetched fresh here rather
     * than stored: the refresh token is the durable credential.
     */
    public function authenticatedClient(GoogleDriveSetting $setting): Client
    {
        $client = $this->client($setting);
        $token = $client->fetchAccessTokenWithRefreshToken($setting->refresh_token);

        if (isset($token['error'])) {
            throw new RuntimeException('The Google Drive connection is no longer valid ('.($token['error_description'] ?? $token['error']).'). Reconnect the account on the Cloud Backup page.');
        }

        return $client;
    }

    /** Whose Drive the copies land in, shown on the page so it is never a guess. */
    private function accountEmail(Client $client): ?string
    {
        try {
            return (new Drive($client))->about->get(['fields' => 'user(emailAddress)'])->getUser()?->getEmailAddress();
        } catch (\Throwable) {
            // Only a label; a connection that works without it is still fine.
            return null;
        }
    }

    private function client(GoogleDriveSetting $setting): Client
    {
        if (! $setting->hasClient()) {
            throw new RuntimeException('Save your Google OAuth client ID and secret first.');
        }

        $client = new Client;
        $client->setClientId($setting->client_id);
        $client->setClientSecret($setting->client_secret);
        $client->setRedirectUri($this->redirectUri());
        $client->setScopes(self::SCOPES);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        return $client;
    }
}
