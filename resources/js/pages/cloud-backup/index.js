import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, defineComponent, ref } from 'vue';
import AdminShell from '../../components/AdminShell';
import Badge from '../../components/Badge';
import Button from '../../components/Button';
import Card from '../../components/Card';
import ConfirmActionModal from '../../components/ConfirmActionModal';
import { pushToast } from '../../components/ToastStack';

/**
 * The Google account backup archives are copied to.
 *
 * Its own screen rather than a panel on Backups, for the reason the controller
 * states: that page decides *whether* a run is copied, this one decides *where
 * to* and holds the credential that makes it possible.
 *
 * ## Three things here are not ordinary form handling
 *
 * **Connect is a plain `<a href>`, never `router.visit`.** The response is a
 * redirect to Google, and a browser will not let an XHR follow a cross-origin
 * one — the visit would fail with nothing on screen explaining why. This is the
 * same family of constraint as the file routes that have to be reached with an
 * anchor because an Inertia visit cannot follow a file response.
 *
 * **The secret is never prefilled, and the field says so.** The server does not
 * send it and a blank submission keeps the stored one, so the folder can be
 * corrected without anybody pasting a credential again — and the page never has
 * to render one in order to let somebody edit the field beside it.
 *
 * **The folder preview is computed here from the same two values the server
 * uses.** It is a *preview* and not a second answer: the effective folder the
 * server reports is what is shown once the row is saved, and this only answers
 * the question "what will this become" while the box is being typed into, which
 * is the one moment the server cannot.
 */
export default defineComponent({
    name: 'CloudBackup',
    components: { AdminShell, Badge, Button, Card, ConfirmActionModal, Head, Link },
    props: {
        can: { type: Object, required: true },
        redirectUri: { type: String, required: true },
        setting: { type: Object, required: true },
    },
    setup(props) {
        const form = useForm({
            client_id: props.setting.client_id ?? '',
            // Deliberately empty. Blank keeps the stored secret.
            client_secret: '',
            folder: props.setting.folder ?? '',
        });

        const save = () => form.put('/cloud-backup', {
            preserveScroll: true,
            onSuccess: () => { form.client_secret = ''; },
        });

        /*
         * Mirrors GoogleDriveSetting::folderOrDefault(): a blank folder means
         * the default, which carries the environment so a staging install's
         * archives cannot land in the same folder as production's.
         */
        const folderPreview = computed(
            () => (form.folder.trim() === '' ? props.setting.default_folder : form.folder.trim()),
        );

        const connection = computed(() => {
            if (props.setting.configured) {
                return { tone: 'emerald', icon: 'fa-solid fa-circle-check', label: 'Connected' };
            }

            if (props.setting.has_client) {
                return { tone: 'amber', icon: 'fa-solid fa-circle-half-stroke', label: 'Client saved, not connected' };
            }

            return { tone: 'slate', icon: 'fa-solid fa-circle-minus', label: 'Not set up' };
        });

        const testing = ref(false);

        const test = () => {
            testing.value = true;
            router.post('/cloud-backup/test', {}, {
                preserveScroll: true,
                onFinish: () => { testing.value = false; },
            });
        };

        const disconnecting = ref(false);
        const confirmDisconnect = ref(false);

        const disconnect = () => {
            disconnecting.value = true;
            router.delete('/cloud-backup/connection', {
                preserveScroll: true,
                onFinish: () => {
                    disconnecting.value = false;
                    confirmDisconnect.value = false;
                },
            });
        };

        /*
         * A copy button rather than "select this text": the URI has to match
         * what is pasted into the Google Cloud Console character for character,
         * and Google refuses the consent — on its own screen, minutes later —
         * when it does not.
         */
        const copyRedirectUri = async () => {
            try {
                await navigator.clipboard.writeText(props.redirectUri);
                pushToast('Redirect URI copied.');
            } catch {
                pushToast('Could not copy. Select the address and copy it by hand.', 'error');
            }
        };

        return {
            confirmDisconnect, connection, copyRedirectUri, disconnect, disconnecting,
            folderPreview, form, save, test, testing,
        };
    },
    template: `
    <Head title="Cloud Backup" />

    <AdminShell active="cloud-backup" title="Cloud Backup">
        <div class="space-y-6">
            <Card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Off-site copy</p>
                        <h2 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">Google Drive</h2>
                        <p class="mt-2 max-w-2xl text-sm text-slate-600">
                            Backups are kept on this server. Connect a Google account and each new archive is
                            also copied to it, so a lost server is not a lost backup.
                        </p>
                    </div>

                    <Badge :tone="connection.tone">
                        <i :class="connection.icon" class="mr-1.5"></i>{{ connection.label }}
                    </Badge>
                </div>

                <dl v-if="setting.configured" class="mt-5 grid gap-4 border-t border-slate-200 pt-5 sm:grid-cols-3">
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Account</dt>
                        <dd class="mt-1 text-sm text-slate-800">{{ setting.account_email ?? 'Unknown' }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Folder</dt>
                        <dd class="mt-1 text-sm text-slate-800">{{ setting.effective_folder }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Connected</dt>
                        <dd class="mt-1 text-sm text-slate-800">{{ setting.connected_at ?? '—' }}</dd>
                    </div>
                </dl>

                <p v-if="setting.last_test_error" class="mt-4 border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700">
                    <i class="fa-solid fa-triangle-exclamation mr-1.5"></i>
                    Last test failed: {{ setting.last_test_error }}
                </p>
                <p v-else-if="setting.last_tested_at" class="mt-4 text-sm text-emerald-700">
                    <i class="fa-solid fa-circle-check mr-1.5"></i>
                    Last tested {{ setting.last_tested_at }} — the folder was reached and written to.
                </p>

                <div v-if="can.write" class="mt-5 flex flex-wrap gap-2 border-t border-slate-200 pt-5">
                    <!--
                        A plain anchor on purpose: this redirects to Google, and a
                        browser will not let an XHR follow a cross-origin redirect.
                    -->
                    <a
                        v-if="setting.has_client"
                        data-tour="cloud-connect"
                        href="/cloud-backup/connect"
                        class="inline-flex items-center gap-2 rounded-lg bg-[#00aeef] px-4 py-2 text-sm font-semibold text-white hover:bg-[#009bd8]">
                        <i class="fa-brands fa-google-drive"></i>
                        {{ setting.configured ? 'Reconnect Google account' : 'Connect Google account' }}
                    </a>

                    <Button
                        v-if="setting.configured"
                        data-tour="cloud-test"
                        variant="secondary"
                        :disabled="testing"
                        @click="test">
                        <i class="fa-solid fa-plug-circle-check mr-1.5"></i>
                        {{ testing ? 'Testing…' : 'Test connection' }}
                    </Button>

                    <Button v-if="setting.configured" variant="danger" @click="confirmDisconnect = true">
                        <i class="fa-solid fa-plug-circle-xmark mr-1.5"></i>Disconnect
                    </Button>

                    <Button v-if="can.backups" variant="secondary" href="/backups">
                        <i class="fa-solid fa-database mr-1.5"></i>Backups
                    </Button>
                </div>
            </Card>

            <Card>
                <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Step 1</p>
                <h2 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">OAuth client</h2>
                <p class="mt-2 max-w-3xl text-sm text-slate-600">
                    A personal Google Drive can only be written to by the account that owns it, so this
                    application signs in <em>as</em> that account rather than as a service. Create an OAuth
                    client of type <strong>Web application</strong> in the Google Cloud Console, add the
                    redirect URI below to it, then paste its ID and secret here.
                </p>

                <div class="mt-4 border border-slate-200 bg-slate-50 p-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Authorized redirect URI</p>
                    <div class="mt-1 flex flex-wrap items-center gap-2">
                        <code class="break-all text-sm text-slate-800">{{ redirectUri }}</code>
                        <Button variant="secondary" @click="copyRedirectUri">
                            <i class="fa-solid fa-copy mr-1.5"></i>Copy
                        </Button>
                    </div>
                    <p class="mt-2 text-xs text-slate-500">
                        Google refuses the consent unless this matches what is registered character for character.
                    </p>
                </div>

                <form v-if="can.write" data-tour="cloud-client" class="mt-5 space-y-4" @submit.prevent="save">
                    <label class="block">
                        <span class="required-label text-sm font-semibold text-slate-700">Client ID</span>
                        <input
                            v-model="form.client_id"
                            class="field"
                            :class="{ 'border-rose-500': form.errors.client_id }"
                            placeholder="123456789-abc.apps.googleusercontent.com" />
                        <p v-if="form.errors.client_id" class="error">{{ form.errors.client_id }}</p>
                    </label>

                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Client secret</span>
                        <input
                            v-model="form.client_secret"
                            type="password"
                            autocomplete="new-password"
                            class="field"
                            :class="{ 'border-rose-500': form.errors.client_secret }"
                            :placeholder="setting.has_client ? 'Stored — leave blank to keep it' : 'Paste the client secret'" />
                        <p v-if="form.errors.client_secret" class="error">{{ form.errors.client_secret }}</p>
                        <p class="mt-1 text-xs text-slate-500">
                            Never shown back. Leave this blank to change the folder without pasting the secret
                            again; changing either half of the client asks for consent again.
                        </p>
                    </label>

                    <label class="block">
                        <span class="text-sm font-semibold text-slate-700">Drive folder</span>
                        <input
                            v-model="form.folder"
                            class="field"
                            :class="{ 'border-rose-500': form.errors.folder }"
                            :placeholder="setting.default_folder" />
                        <p v-if="form.errors.folder" class="error">{{ form.errors.folder }}</p>
                        <p class="mt-1 text-xs text-slate-500">
                            Archives are filed under <strong>{{ folderPreview }}</strong>, in a folder per date.
                            Left blank it carries the environment, so a staging install cannot write into
                            production's folder.
                        </p>
                    </label>

                    <div class="flex items-center gap-3">
                        <Button type="submit" :disabled="form.processing">
                            {{ form.processing ? 'Saving…' : 'Save client' }}
                        </Button>
                        <p class="text-xs text-slate-500">
                            Last changed by {{ setting.updated_by ?? 'nobody yet' }}.
                        </p>
                    </div>
                </form>
            </Card>

            <Card>
                <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Worth knowing</p>
                <h2 class="mt-1 text-lg font-semibold uppercase tracking-wide text-slate-900">What this does and does not do</h2>
                <ul class="mt-3 space-y-2 text-sm text-slate-600">
                    <li>
                        <i class="fa-solid fa-circle-info mr-1.5 text-[#07559e]"></i>
                        Only new archives are copied. Use <strong>Copy to Drive</strong> on the Backups page
                        for ones taken before the account was connected.
                    </li>
                    <li>
                        <i class="fa-solid fa-circle-info mr-1.5 text-[#07559e]"></i>
                        Deleting an archive here deletes it from this server only. The Drive copy stays — a
                        mirror that empties when somebody tidies the server is not an off-site copy.
                    </li>
                    <li>
                        <i class="fa-solid fa-circle-info mr-1.5 text-[#07559e]"></i>
                        Disconnecting forgets the stored consent and keeps the client, so reconnecting is one
                        click. It does not revoke the grant at Google — that lives in the account's own
                        third-party access list.
                    </li>
                    <li>
                        <i class="fa-solid fa-shield-halved mr-1.5 text-[#07559e]"></i>
                        The grant asked for is <code>drive.file</code>: this application can only see and
                        change the files it created itself, never the rest of the account's Drive.
                    </li>
                </ul>
            </Card>
        </div>

        <ConfirmActionModal
            :open="confirmDisconnect"
            :processing="disconnecting"
            title="Disconnect Google Drive?"
            message="New backups will be kept on this server only. Archives already on Drive are left exactly where they are, and the OAuth client stays saved so reconnecting is one click."
            confirm-label="Disconnect"
            icon="fa-solid fa-plug-circle-xmark"
            @close="confirmDisconnect = false"
            @confirm="disconnect" />
    </AdminShell>
`,
});
