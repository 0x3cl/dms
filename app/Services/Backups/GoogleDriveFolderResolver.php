<?php

namespace App\Services\Backups;

use App\Models\GoogleDriveSetting;
use Google\Service\Drive\DriveFile;
use Google\Service\Drive\Resource\Files;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * The one place a Google Drive folder is looked up or created.
 *
 * Drive happily holds two folders with the same name in one parent, and the
 * flysystem adapter's implicit mkdir-on-write is a check-then-create that is
 * neither atomic nor reliable: it never seeds its path cache after creating a
 * folder, it suppresses re-listing a parent for ten seconds, and it reads a
 * *failed* listing as "the folder is not there" and creates another one. Two
 * copy jobs for one date — the database archive and the storage archive —
 * therefore used to end up in two folders with the same date on them.
 *
 * So the tree is resolved here, before anything is written, under three rules:
 * the oldest folder of a given name always wins, a folder is created at most
 * once across concurrent workers, and a lookup that *fails* is an error rather
 * than a reason to create anything.
 */
class GoogleDriveFolderResolver
{
    public const FOLDER_MIME = 'application/vnd.google-apps.folder';

    /** Where a display path starts: the connected account's own My Drive. */
    public const ROOT = 'root';

    /** Folder ids are stable, so a resolved one is worth keeping for a week. */
    private const CACHE_TTL = 604800;

    /**
     * Resolved paths for this instance, so one upload walks the tree once.
     *
     * @var array<string, string>
     */
    private array $memo = [];

    private ?Files $files = null;

    private ?GoogleDriveSetting $setting = null;

    public function __construct(private readonly GoogleDriveFilesystemFactory $factory) {}

    /**
     * Resolve a display path, creating whatever part of it is missing, and
     * return the leaf folder's Drive id.
     */
    public function ensure(string $displayPath): string
    {
        $id = $this->walk($displayPath, create: true);

        if ($id === null) {
            throw new RuntimeException("Could not prepare the Google Drive folder {$displayPath}.");
        }

        return $id;
    }

    /** The same walk without creating anything: null when the path is absent. */
    public function idFor(string $displayPath): ?string
    {
        return $this->walk($displayPath, create: false);
    }

    private function walk(string $displayPath, bool $create): ?string
    {
        $segments = array_values(array_filter(explode('/', trim($displayPath, '/')), fn (string $segment) => $segment !== ''));

        if ($segments === []) {
            return self::ROOT;
        }

        $parent = self::ROOT;
        $path = '';

        foreach ($segments as $segment) {
            $path = $path === '' ? $segment : $path.'/'.$segment;
            $id = $this->resolveSegment($path, $parent, $segment, $create);

            if ($id === null) {
                return null;
            }

            $parent = $id;
        }

        return $parent;
    }

    /**
     * One level of the path. The find before the lock is the normal case — the
     * folder is already there and nobody waits for anybody; the lock is only
     * taken when something has to be created, and the find is repeated inside
     * it because the worker that held it first may have just created it.
     */
    private function resolveSegment(string $path, string $parent, string $name, bool $create): ?string
    {
        if (isset($this->memo[$path])) {
            return $this->memo[$path];
        }

        $key = $this->cacheKey($path);
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            if ($this->stillAFolder($cached)) {
                return $this->memo[$path] = $cached;
            }

            // Removed or trashed in Drive: resolve it again rather than write
            // into a folder nobody can see any more.
            Cache::forget($key);
        }

        $id = $this->find($parent, $name);

        if ($id === null && $create) {
            $id = Cache::lock('gdrive-folder-create:'.md5($parent.'/'.$name), 30)
                ->block(45, fn () => $this->find($parent, $name) ?? $this->create($parent, $name));
        }

        if ($id === null) {
            return null;
        }

        Cache::put($key, $id, self::CACHE_TTL);

        return $this->memo[$path] = $id;
    }

    /**
     * The oldest folder of this name in this parent, or null.
     *
     * Ordering by createdTime is what makes the choice deterministic: every
     * worker, and the adapter's own resolution with it, settles on the same
     * folder, so archives keep landing beside the ones already there instead
     * of scattering across same-named siblings.
     *
     * A Drive error is deliberately left to propagate — CopyBackupToGoogleDrive
     * retries, and "the listing failed" must never be mistaken for "no folder".
     */
    private function find(string $parent, string $name): ?string
    {
        $query = sprintf(
            "mimeType = '%s' and name = '%s' and '%s' in parents and trashed = false",
            self::FOLDER_MIME,
            $this->escape($name),
            $parent,
        );

        $files = $this->files()->listFiles([
            'q' => $query,
            'fields' => 'files(id,name,createdTime)',
            'orderBy' => 'createdTime',
            'pageSize' => 10,
            'spaces' => 'drive',
        ])->getFiles();

        if ($files === []) {
            return null;
        }

        $oldest = reset($files);

        return $oldest->getId();
    }

    private function create(string $parent, string $name): string
    {
        $folder = new DriveFile([
            'name' => $name,
            'mimeType' => self::FOLDER_MIME,
            'parents' => [$parent],
        ]);

        return $this->files()->create($folder, ['fields' => 'id'])->getId();
    }

    /**
     * Whether a cached id still points at a live folder. Anything thrown here
     * reads as "no", which costs one listing and never writes into a folder
     * that has since been deleted.
     */
    private function stillAFolder(string $id): bool
    {
        try {
            return $this->files()->get($id, ['fields' => 'id,trashed'])->getTrashed() !== true;
        } catch (Throwable) {
            return false;
        }
    }

    private function escape(string $name): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $name);
    }

    /** Scoped to the connected account, so reconnecting a different Drive resolves afresh. */
    private function cacheKey(string $path): string
    {
        return 'gdrive-folder:'.md5(($this->setting()->account_email ?? '').'|'.$path);
    }

    private function files(): Files
    {
        return $this->files ??= $this->factory->driveService($this->setting())->files;
    }

    private function setting(): GoogleDriveSetting
    {
        if ($this->setting !== null) {
            return $this->setting;
        }

        $setting = GoogleDriveSetting::query()->first();

        if ($setting === null || ! $setting->isConfigured()) {
            throw new RuntimeException('Google Drive is not connected. Connect an account on the Cloud Backup page first.');
        }

        return $this->setting = $setting;
    }
}
