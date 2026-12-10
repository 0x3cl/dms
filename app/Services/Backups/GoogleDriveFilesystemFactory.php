<?php

namespace App\Services\Backups;

use App\Models\GoogleDriveSetting;
use Google\Service\Drive;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;
use Masbug\Flysystem\GoogleDriveAdapter;
use RuntimeException;

/**
 * Builds the `google` disk from the connection the Cloud Backup module stores,
 * the way UploadPolicy applies the upload_settings row to every upload path.
 *
 * Registered through Storage::extend in AppServiceProvider, so nothing here
 * runs until something actually resolves Storage::disk('google').
 */
class GoogleDriveFilesystemFactory
{
    public function __construct(private readonly GoogleDriveOAuth $oauth) {}

    /**
     * Whether a copy could be attempted at all.
     *
     * This reads the settings row and deliberately never resolves the disk:
     * that is what lets a test pair a connected row with Storage::fake('google').
     */
    public function isConfigured(): bool
    {
        return GoogleDriveSetting::query()->first()?->isConfigured() ?? false;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function make(array $config = []): FilesystemAdapter
    {
        $adapter = $this->adapter($this->connectedSetting());

        return new FilesystemAdapter(new Filesystem($adapter, $config), $adapter, $config);
    }

    /**
     * The same Drive, addressed by parent folder id instead of by display
     * path: a path here is `{folderId}/{filename}`.
     *
     * This is what every write goes through. Asked for a display path the
     * adapter resolves it itself, and when that resolution misses — a cold
     * cache, a listing it is throttling, a folder Drive has not made visible
     * yet — it answers by **creating the folder again**, which is how a single
     * date ended up as six folders of the same name. Given a folder id there
     * is nothing left to resolve and nothing to create.
     */
    public function makeForFolderIds(): FilesystemAdapter
    {
        $adapter = new GoogleDriveAdapter($this->driveService($this->connectedSetting()), null, ['useDisplayPaths' => false, 'useHasDir' => false]);

        return new FilesystemAdapter(new Filesystem($adapter), $adapter);
    }

    private function connectedSetting(): GoogleDriveSetting
    {
        $setting = GoogleDriveSetting::query()->first();

        if ($setting === null || ! $setting->isConfigured()) {
            throw new RuntimeException('Google Drive is not connected. Connect an account on the Cloud Backup page first.');
        }

        return $setting;
    }

    /**
     * The one place a Drive client is built, so the disk and
     * GoogleDriveFolderResolver authenticate exactly the same way.
     */
    public function driveService(GoogleDriveSetting $setting): Drive
    {
        return new Drive($this->oauth->authenticatedClient($setting));
    }

    public function adapter(GoogleDriveSetting $setting): GoogleDriveAdapter
    {
        $service = $this->driveService($setting);

        /*
         * A null root anchors the tree at the account's own My Drive root, and
         * useDisplayPaths turns a write to backup/auto/2026-11-03/… into those
         * real nested folders — so the Drive tree mirrors the server's. The
         * configured folder is prefixed onto the path by the mirror rather
         * than resolved here, which keeps construction free of API calls.
         *
         * Reads still go through display paths, but **no write does**: the
         * folders are created by GoogleDriveFolderResolver and written into by
         * id through makeForFolderIds(), because left to itself this adapter
         * answers a cold cache or a failed listing by creating a second folder
         * with the same name.
         */
        return new GoogleDriveAdapter($service, null, ['useDisplayPaths' => true, 'useHasDir' => false]);
    }
}
