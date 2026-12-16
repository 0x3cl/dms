<?php

namespace App\Services\Setup;

use App\Models\DocumentType;
use App\Models\GoogleDriveSetting;
use App\Models\UploadSetting;
use App\Services\Backups\BackupPrerequisites;
use App\Support\Roles;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * Whether this installation is actually set up, asked of the installation
 * rather than of a checklist somebody keeps by hand.
 *
 * Everything here is a thing no migration, seeder or test can put right,
 * because none of it is a row this application writes: a symlink, a filesystem
 * permission, a PHP extension, a daemon, a cron entry, an OAuth consent, a
 * compiled bundle. Each one of them has already cost a morning here — the
 * reason `php artisan storage:link` is shouted about in the README is that
 * without it every uploaded file and every QR label 404s while the register
 * looks perfectly healthy, which is the shape of every failure in this list:
 * **the application reports success and the thing does not work.**
 *
 * `App\Services\Backups\BackupPrerequisites` is the precedent and is reused
 * rather than restated — its four checks are lifted in whole, because a second
 * answer to "is there a dump tool" is how two screens come to disagree about
 * one server. This adds the questions that are not about backups.
 *
 * ## Three states, and `null` is not a failure
 *
 * `true`, `false`, `null` — exactly the vocabulary the backups strip already
 * speaks, for the reason stated there: a worker reports itself through the
 * cache, so an install on the array driver can only answer "nothing has
 * reported". A check that cries wolf on a healthy server is one nobody reads
 * when something really is wrong.
 *
 * ## Required and optional, which is a different question from passing
 *
 * Google Drive is not a defect when nobody has connected it, and a local
 * `APP_URL` is correct on a laptop and wrong on a deployment. Those carry
 * `required: false`, so `healthy()` ignores them and the page can say "optional"
 * rather than painting a developer's machine red. Conflating the two would make
 * a green screen impossible on every install that does not use every feature,
 * which is the point at which a readiness screen stops being read.
 *
 * ## It only ever reads
 *
 * No check writes anything a person would see, repairs anything, or shells out.
 * The one write is a probe file on each disk — the only honest way to ask
 * whether a disk is writable, and `BackupPrerequisites::writable()`'s own
 * answer to the same question — and it is removed immediately. A readiness
 * page that changes the thing it is describing is a page nobody can trust
 * twice, and this one is refreshed by reloading it.
 */
class SetupInspector
{
    public function __construct(private readonly BackupPrerequisites $backups) {}

    /**
     * Every check, grouped the way the page reads them.
     *
     * A group is a heading and nothing more: the verdict is per check, so a
     * group holding one failure and four passes says so rather than going red
     * as a whole.
     *
     * @return list<array{key: string, label: string, summary: string, checks: list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}>}>
     */
    public function groups(): array
    {
        return [
            [
                'key' => 'application',
                'label' => 'Application',
                'summary' => 'The settings everything else is built on.',
                'checks' => $this->application(),
            ],
            [
                'key' => 'storage',
                'label' => 'Storage and PHP',
                'summary' => 'Where uploaded bytes go, and what this PHP build can do with them.',
                'checks' => $this->storage(),
            ],
            [
                'key' => 'database',
                'label' => 'Database',
                'summary' => 'The schema, and the rows a fresh install cannot work without.',
                'checks' => $this->database(),
            ],
            [
                'key' => 'realtime',
                'label' => 'Realtime',
                'summary' => 'Live notifications and trails. Optional — every page works without it.',
                'checks' => $this->realtime(),
            ],
            [
                'key' => 'backups',
                'label' => 'Backups',
                'summary' => 'What taking a backup needs, and where an off-site copy goes.',
                'checks' => $this->backups(),
            ],
            [
                'key' => 'frontend',
                'label' => 'Frontend assets',
                'summary' => 'The compiled bundle every page is rendered by.',
                'checks' => $this->frontend(),
            ],
        ];
    }

    /** Whether anything *required* is known to be missing. */
    public function healthy(): bool
    {
        foreach ($this->flat() as $check) {
            if ($check['required'] && $check['ok'] === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every check in one list, for a console command and for a count.
     *
     * @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool, group: string}>
     */
    public function flat(): array
    {
        $flat = [];

        foreach ($this->groups() as $group) {
            foreach ($group['checks'] as $check) {
                $flat[] = $check + ['group' => $group['label']];
            }
        }

        return $flat;
    }

    /**
     * How the page summarises itself: how many passed, failed, and cannot be
     * told from here.
     *
     * Counted from the same list the page renders rather than recounted on the
     * client, because two counts over one fact is how a screen comes to
     * contradict itself — the reasoning behind the trail's `All versions` tab.
     *
     * @return array{total: int, passed: int, failed: int, unknown: int, optional: int, healthy: bool}
     */
    public function summary(): array
    {
        $checks = $this->flat();
        $required = array_values(array_filter($checks, fn (array $check): bool => $check['required']));

        return [
            'total' => count($checks),
            'passed' => count(array_filter($checks, fn (array $check): bool => $check['ok'] === true)),
            'failed' => count(array_filter($required, fn (array $check): bool => $check['ok'] === false)),
            'unknown' => count(array_filter($checks, fn (array $check): bool => $check['ok'] === null)),
            'optional' => count($checks) - count($required),
            'healthy' => $this->healthy(),
        ];
    }

    // ------------------------------------------------------------- the groups

    /** @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}> */
    private function application(): array
    {
        $key = (string) config('app.key');
        $url = trim((string) config('app.url'));
        $production = app()->environment('production');
        $debug = (bool) config('app.debug');

        /*
         * A local URL is the right answer on a laptop and the wrong one on a
         * server, and nothing here can tell which this is beyond the
         * environment — so outside production it is `null` and says what it
         * costs rather than reporting a fault on every developer's machine.
         * What it costs is specific: the PowerPoint and legacy-Office viewer is
         * Microsoft fetching a signed URL from this server, and a QR label
         * encodes an absolute address somebody's phone has to resolve.
         */
        $reachable = $url !== '' && preg_match('/localhost|127\.0\.0\.1|\.test($|\/)|\.local($|\/)/i', $url) !== 1;

        return [
            [
                'key' => 'app_key',
                'label' => 'Application key',
                'ok' => $key !== '',
                'required' => true,
                'detail' => $key !== ''
                    ? 'Set. Sessions, and the Cloud Backup account\'s stored credentials, can be decrypted.'
                    : 'Missing. Run `php artisan key:generate`. Nothing encrypted can be read without it, '
                        .'and a backup restored under a different key loses the connected Drive account.',
            ],
            [
                'key' => 'app_url',
                'label' => 'Public address',
                'ok' => $url === '' ? false : ($reachable ? true : ($production ? false : null)),
                'required' => $production,
                'detail' => match (true) {
                    $url === '' => 'APP_URL is empty. QR labels encode an absolute address, so they would point at nothing.',
                    $reachable => $url.' — reachable, so QR labels resolve and the Office viewer has something to fetch.',
                    $production => $url.' is a local address on a production install. Printed labels will not resolve.',
                    default => $url.' is local, which is right for development. PowerPoint and legacy Office previews '
                        .'cannot work here, because Microsoft\'s viewer fetches the file from this server.',
                },
            ],
            [
                'key' => 'debug',
                'label' => 'Debug mode',
                'ok' => $production && $debug ? false : true,
                'required' => true,
                'detail' => $production && $debug
                    ? 'APP_DEBUG is on in production. A stack trace names paths, queries and configuration to anyone who causes an error.'
                    : ($debug ? 'On, which is right outside production.' : 'Off.'),
            ],
        ];
    }

    /** @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}> */
    private function storage(): array
    {
        $link = public_path('storage');
        $linked = is_link($link) || is_dir($link);

        $extensions = [
            'gd' => 'QR labels are drawn with GD. `endroid/qr-code` is used precisely because these servers have GD and not Imagick.',
            'zip' => 'An uploaded archive is read entry by entry with ZipArchive, and a backup is written as one.',
            'fileinfo' => 'Every upload is checked against what its bytes actually are, not only its extension.',
        ];

        $checks = [
            [
                'key' => 'storage_link',
                'label' => 'Public storage link',
                'ok' => $linked,
                'required' => true,
                'detail' => $linked
                    ? 'public/storage is in place.'
                    : 'Missing. Run `php artisan storage:link`. Without it uploaded files and QR labels 404 '
                        .'while every page that lists them looks perfectly healthy.',
            ],
            [
                'key' => 'documents_disk',
                'label' => 'Document storage is writable',
                'ok' => $this->diskWritable('documents'),
                'required' => true,
                'detail' => $this->diskWritable('documents')
                    ? 'Uploaded bytes can be written and removed.'
                    : 'The documents disk cannot be written to. Give the web server\'s user ownership of storage/ '
                        .'(e.g. sudo chown -R www-data:www-data storage).',
            ],
            [
                'key' => 'framework_storage',
                'label' => 'Framework storage is writable',
                'ok' => is_writable(storage_path('framework')) && is_writable(storage_path('logs')),
                'required' => true,
                'detail' => is_writable(storage_path('framework')) && is_writable(storage_path('logs'))
                    ? 'Compiled views, sessions and logs can be written.'
                    : 'storage/framework or storage/logs cannot be written to, so views, sessions and the log have nowhere to go.',
            ],
        ];

        foreach ($extensions as $extension => $why) {
            $loaded = extension_loaded($extension);

            $checks[] = [
                'key' => 'php_'.$extension,
                'label' => 'PHP extension: '.$extension,
                'ok' => $loaded,
                'required' => true,
                'detail' => $loaded ? 'Loaded. '.$why : 'Not loaded. '.$why,
            ];
        }

        return $checks;
    }

    /** @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}> */
    private function database(): array
    {
        try {
            DB::connection()->getPdo();
            $connected = true;
        } catch (Throwable $exception) {
            $connected = false;
            $failure = $exception->getMessage();
        }

        if (! $connected) {
            /*
             * Everything below this reads a table, so there is nothing to say
             * about the schema or the seed data until there is a connection.
             * Reporting four separate failures from one cause is how a screen
             * sends somebody looking in four places.
             */
            return [[
                'key' => 'db_connection',
                'label' => 'Database connection',
                'ok' => false,
                'required' => true,
                'detail' => 'Cannot connect: '.($failure ?? 'unknown error').'. Check the DB_* settings in .env.',
            ]];
        }

        $pending = $this->pendingMigrations();
        $types = DocumentType::query()->count();
        $superadmin = Role::query()->where('name', Roles::SUPERADMIN)->exists();
        $policy = UploadSetting::query()->exists();

        return [
            [
                'key' => 'db_connection',
                'label' => 'Database connection',
                'ok' => true,
                'required' => true,
                'detail' => 'Connected to `'.DB::connection()->getDatabaseName().'`.',
            ],
            [
                'key' => 'migrations',
                'label' => 'Schema is current',
                'ok' => $pending === null ? null : $pending === 0,
                'required' => true,
                'detail' => match (true) {
                    $pending === null => 'The migrations table could not be read, so this install has probably never been migrated. Run `php artisan migrate`.',
                    $pending === 0 => 'Every migration has run.',
                    default => $pending.' migration'.($pending === 1 ? '' : 's').' pending. Run `php artisan migrate`.',
                },
            ],
            [
                'key' => 'document_types',
                'label' => 'Document types',
                'ok' => $types > 0,
                'required' => true,
                'detail' => $types > 0
                    ? $types.' types on file. Each one is a tracking-code prefix.'
                    : 'None. Nothing can be filed, because a tracking code takes its prefix from a type. Run `php artisan db:seed`.',
            ],
            [
                'key' => 'superadmin_role',
                'label' => 'Roles',
                'ok' => $superadmin,
                'required' => true,
                'detail' => $superadmin
                    ? 'The '.Roles::SUPERADMIN.' role exists.'
                    : 'The '.Roles::SUPERADMIN.' role is missing, so nobody holds the access model. Run `php artisan db:seed`.',
            ],
            [
                'key' => 'upload_policy',
                'label' => 'Upload rules',
                'ok' => $policy,
                'required' => false,
                'detail' => $policy
                    ? 'A policy row is on file; what may be uploaded is an administrator\'s to edit under Upload Rules.'
                    : 'No policy row. Uploads fall back to document formats with archives off — too strict, never "anything goes".',
            ],
        ];
    }

    /** @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}> */
    private function realtime(): array
    {
        $connection = (string) config('broadcasting.default');
        $key = (string) config('broadcasting.connections.reverb.key');
        $secret = (string) config('broadcasting.connections.reverb.secret');
        $configured = $connection === 'reverb' && $key !== '' && $secret !== '';

        $checks = [[
            'key' => 'reverb_config',
            'label' => 'Reverb is configured',
            'ok' => $configured ? true : null,
            'required' => false,
            'detail' => $configured
                ? 'BROADCAST_CONNECTION is reverb and both the key and the secret are set.'
                : 'Not configured ('.($connection === '' ? 'no connection' : $connection).'). Every page still works from its '
                    .'own data; notifications and trails simply will not update by themselves. '
                    .'VITE_REVERB_APP_KEY must be set for the browser, and REVERB_APP_SECRET must never gain a VITE_ twin.',
        ]];

        /*
         * Asked only once it is configured, because "is the daemon up" is a
         * question about an installation that wanted one. A TCP connect rather
         * than an HTTP request: it answers the one thing that matters, with a
         * tenth of a second's budget, and never needs the app's own key.
         */
        if ($configured) {
            $host = (string) (config('reverb.servers.reverb.host') ?: '127.0.0.1');
            // The server binds 0.0.0.0; a probe has to name an address to dial.
            $host = in_array($host, ['0.0.0.0', '::', ''], true) ? '127.0.0.1' : $host;
            $port = (int) (config('broadcasting.connections.reverb.options.port') ?: config('reverb.servers.reverb.port') ?: 8080);
            $up = $this->canConnect($host, $port);

            $checks[] = [
                'key' => 'reverb_running',
                'label' => 'Reverb is running',
                'ok' => $up,
                'required' => false,
                'detail' => $up
                    ? 'Answering on '.$host.':'.$port.'.'
                    : 'Nothing is listening on '.$host.':'.$port.'. Run `php artisan reverb:start` under a supervisor. '
                        .'Until then every broadcast is a logged warning and nothing else — see App\\Support\\Realtime.',
            ];
        }

        return $checks;
    }

    /** @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}> */
    private function backups(): array
    {
        $checks = [];

        /*
         * Lifted whole from the module that owns these four questions. They are
         * `required: false` here and required *there*: an office that has not
         * set up backups is not a broken install, and the Backups page is where
         * somebody who wants one is told what it needs.
         */
        foreach ($this->backups->all() as $key => $check) {
            $checks[] = [
                'key' => 'backup_'.$key,
                'label' => $check['label'],
                'ok' => $check['ok'],
                'required' => false,
                'detail' => $check['detail'],
            ];
        }

        $drive = GoogleDriveSetting::current();

        $checks[] = [
            'key' => 'google_drive',
            'label' => 'Off-site copies (Google Drive)',
            'ok' => match (true) {
                $drive->isConfigured() => true,
                $drive->hasClient() => false,
                default => null,
            },
            'required' => false,
            'detail' => match (true) {
                $drive->isConfigured() => 'Connected. Archives are copied into "'.$drive->folderOrDefault().'".',
                $drive->hasClient() => 'An OAuth client is on file but nobody has granted consent, so no copy can be made. '
                    .'Finish connecting the account under Cloud Backup.',
                default => 'Not connected. Backups stay on this server only — which is no copy at all if the server is what fails.',
            },
        ];

        return $checks;
    }

    /** @return list<array{key: string, label: string, detail: string, ok: bool|null, required: bool}> */
    private function frontend(): array
    {
        $manifest = public_path('build/manifest.json');
        $built = is_file($manifest);
        $hot = is_file(public_path('hot'));

        return [[
            'key' => 'vite_build',
            'label' => 'Compiled assets',
            'ok' => $built ? true : ($hot ? null : false),
            'required' => ! $hot,
            'detail' => match (true) {
                $built => 'public/build/manifest.json is in place.',
                $hot => 'No build, but the Vite dev server is running, which is how development is meant to look. '
                    .'A deployment needs `npm run build`.',
                default => 'No build and no dev server: every page will fail to render. Run `npm run build`.',
            },
        ]];
    }

    // ------------------------------------------------------------- the asking

    /**
     * Whether a disk can be written to, asked of the disk.
     *
     * `is_writable()` on a path would answer about the developer's own
     * filesystem rather than about the disk the bytes actually go to, and would
     * report a faked disk in a test as broken. This is
     * `BackupPrerequisites::writable()`'s question, asked of any disk.
     */
    private function diskWritable(string $disk): bool
    {
        try {
            $filesystem = Storage::disk($disk);

            return $filesystem->makeDirectory('.setup-check')
                && $filesystem->deleteDirectory('.setup-check');
        } catch (Throwable) {
            return false;
        }
    }

    /** How many migrations have not run, or null if that cannot be told. */
    private function pendingMigrations(): ?int
    {
        try {
            $migrator = app('migrator');

            if (! $migrator instanceof Migrator || ! $migrator->repositoryExists()) {
                return null;
            }

            $ran = $migrator->getRepository()->getRan();
            $files = $migrator->getMigrationFiles($migrator->paths() ?: [database_path('migrations')]);

            return count(array_diff(array_keys($files), $ran));
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether anything is listening there, on a budget a page can afford. */
    private function canConnect(string $host, int $port): bool
    {
        $socket = @fsockopen($host, $port, $errno, $error, 0.3);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
