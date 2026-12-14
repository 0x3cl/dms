<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * What every test needs present before it does anything.
 *
 * Two things, both of them load-bearing rather than sample data:
 *
 * - the document types, because a tracking code takes its abbreviation from
 *   the document's type, so an unseeded install cannot accept an upload at all;
 * - the roles and permissions, because every module route is gated and a user
 *   built by the factory is assigned `Staff` on creation — a role that has to
 *   exist by then.
 *
 * The two settings rows are here for a third reason: both are singletons their
 * screens render, and the acceptance sweep opens every module's screen with
 * only that module's read grant held. A missing row is a page that cannot
 * render, failing a test about permissions for a reason that has nothing to do
 * with them.
 */
class TestSupportSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DocumentTypeSeeder::class);
        $this->call(RolePermissionSeeder::class);
        $this->call(UploadSettingSeeder::class);
        $this->call(BackupSettingSeeder::class);
    }
}
