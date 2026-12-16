import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, defineComponent, ref } from 'vue';
import AdminShell from '../../components/AdminShell';
import AvatarField from '../../components/AvatarField';
import Button from '../../components/Button';
import Card from '../../components/Card';
import ConfirmActionModal from '../../components/ConfirmActionModal';
import ThemeToggle from '../../components/ThemeToggle';
import ToggleSwitch from '../../components/ToggleSwitch';
import SearchableSelect from '../../components/SearchableSelect';
import StorageAllowance from '../../components/StorageAllowance';
import useUrlTab from '../../composables/useUrlTab';

/**
 * Profile, password and account deletion on one tabbed screen.
 *
 * The Blade original was three partials in an `<x-app-layout>` whose slot the
 * layout never rendered, calling two routes that did not exist and reading an
 * `email` column the schema did not have — so the page showed nothing at all.
 */
export default defineComponent({
    name: 'Account',
    components: { AdminShell, AvatarField, Button, Card, ConfirmActionModal, Head, ThemeToggle, ToggleSwitch, SearchableSelect, StorageAllowance },
    props: {
        user: { type: Object, required: true },
        /** `{ configured, delivers }` — whether an email would really arrive. */
        mail: { type: Object, default: () => ({ configured: false, delivers: false }) },
        /** This account's own recent attempts, successes and failures alike. */
        signIns: { type: Array, default: () => [] },
        storage: { type: Object, default: null },
        holdings: { type: Object, required: true },
        transferTargets: { type: Array, required: true },
    },
    setup(props) {
        const tab = useUrlTab('tab', ['profile', 'password', 'security', 'danger'], 'profile');

        const profileForm = useForm({
            first_name: props.user.first_name,
            last_name: props.user.last_name,
            email: props.user.email ?? '',
            email_notifications: props.user.email_notifications !== false,
        });
        const submitProfile = () => profileForm.patch('/profile', { preserveScroll: true });

        const passwordForm = useForm({
            current_password: '',
            password: '',
            password_confirmation: '',
        });
        const submitPassword = () => passwordForm.put('/password', {
            preserveScroll: true,
            errorBag: 'updatePassword',
            onSuccess: () => passwordForm.reset(),
        });

        const confirmingDeletion = ref(false);
        const deleteForm = useForm({ password: '', transfer_to: null });
        const confirmDelete = () => deleteForm.delete('/profile', {
            preserveScroll: true,
            errorBag: 'userDeletion',
            onError: () => deleteForm.reset('password'),
        });

        const tabs = [
            { key: 'profile', label: 'Profile', icon: 'fa-solid fa-circle-user' },
            { key: 'password', label: 'Password', icon: 'fa-solid fa-key' },
            { key: 'security', label: 'Security', icon: 'fa-solid fa-shield-halved' },
            { key: 'danger', label: 'Delete account', icon: 'fa-solid fa-triangle-exclamation' },
        ];

        // ---------------------------------------------------------- security
        /*
         * Enrolment is a fetch rather than an Inertia visit, because what
         * comes back is a secret and a drawn symbol that exist only for the
         * length of this enrolment. A visit would put them in page props —
         * which survive a back button, a history entry and a reload — and
         * the whole arrangement here is that an unproved secret is thrown
         * away by closing the tab.
         */
        const enrolling = ref(null);
        const enrol = async () => {
            const response = await fetch('/two-factor/enable', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                    Accept: 'application/json',
                },
            });

            enrolling.value = response.ok ? await response.json() : null;
        };

        const confirmForm = useForm({ code: '' });
        const confirmTwoFactor = () => confirmForm.post('/two-factor/confirm', {
            preserveScroll: true,
            onSuccess: () => { enrolling.value = null; confirmForm.reset(); },
        });

        const disableForm = useForm({ password: '' });
        const disableTwoFactor = () => disableForm.delete('/two-factor', {
            preserveScroll: true,
            onSuccess: () => disableForm.reset(),
        });

        const regenerateForm = useForm({});
        const regenerateCodes = () => regenerateForm.post('/two-factor/recovery-codes', { preserveScroll: true });

        /*
         * The one moment the codes exist outside somebody's hands. They are
         * stored hashed, so there is no screen that can show them again —
         * which the panel says, rather than offering a way back to them.
         */
        const page = usePage();
        const recoveryCodes = computed(() => page.props.recoveryCodes ?? null);

        const whenSignedIn = (value) => (value
            ? new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
            : '—');

        return {
            confirmForm, confirmTwoFactor, disableForm, disableTwoFactor, enrol, enrolling,
            recoveryCodes, regenerateCodes, regenerateForm, whenSignedIn,
            confirmDelete,
            confirmingDeletion,
            deleteForm,
            transferOptions: props.transferTargets.map((target) => ({ value: target.id, label: target.name })),
            passwordForm,
            profileForm,
            submitPassword,
            submitProfile,
            tab,
            tabs,
        };
    },
    template: `
    <Head title="My Account" />
    <AdminShell active="account" title="My Account">
        <div class="space-y-5">
            <Card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Account</p>
                        <h2 class="mt-1 text-2xl font-bold uppercase tracking-wide text-slate-900">{{ user.name }}</h2>
                        <p class="mt-1 text-slate-600">
                            {{ user.employee_id }}
                            <template v-if="user.division"> · {{ user.division }}</template>
                            <template v-if="user.section"> · {{ user.section }}</template>
                        </p>
                    </div>
                    <div class="flex items-center gap-3 rounded-xl border border-slate-200 px-4 py-2">
                        <span class="text-xs font-bold uppercase tracking-wide text-slate-500">Theme</span>
                        <ThemeToggle />
                    </div>
                </div>

                <div data-tour="account-tabs" class="mt-7 flex border-b border-slate-200">
                    <button
                        v-for="item in tabs"
                        :key="item.key"
                        type="button"
                        class="flex items-center justify-center gap-2 border-b-2 px-4 py-3 text-xs font-bold uppercase tracking-wide transition"
                        :class="tab === item.key ? 'border-[#00aeef] text-[#07559e]' : 'border-transparent text-slate-400 hover:text-slate-600'"
                        @click="tab = item.key">
                        <i :class="item.icon" aria-hidden="true"></i><span class="hidden sm:inline">{{ item.label }}</span>
                    </button>
                </div>

                <!--
                    Profile. The avatar is outside the form on purpose: it posts
                    to its own endpoint, so changing a face is one click and does
                    not drag a half-corrected surname along with it.
                -->
                <div v-if="tab === 'profile'" data-tour="account-avatar" class="mt-7 border-b border-slate-200 pb-7">
                    <AvatarField
                        :image="user.profile_image"
                        :seed="user.avatar_seed"
                        :name="user.name"
                        action="/profile/avatar"
                        remove-action="/profile/avatar"
                        label="Your avatar"
                        hint="Pick a generated avatar, or upload a photo — JPG, PNG or WebP, up to 2 MB." />
                </div>

                <form v-if="tab === 'profile'" class="mt-7 grid gap-5 md:grid-cols-2" @submit.prevent="submitProfile">
                    <label>
                        <span class="required-label text-sm font-semibold text-slate-700">First name</span>
                        <input v-model="profileForm.first_name" class="field" :class="{ 'border-rose-500': profileForm.errors.first_name }" />
                        <p v-if="profileForm.errors.first_name" class="error">{{ profileForm.errors.first_name }}</p>
                    </label>
                    <label>
                        <span class="required-label text-sm font-semibold text-slate-700">Last name</span>
                        <input v-model="profileForm.last_name" class="field" :class="{ 'border-rose-500': profileForm.errors.last_name }" />
                        <p v-if="profileForm.errors.last_name" class="error">{{ profileForm.errors.last_name }}</p>
                    </label>
                    <label>
                        <span class="text-sm font-semibold text-slate-700">Email address</span>
                        <input v-model="profileForm.email" type="email" class="field" :class="{ 'border-rose-500': profileForm.errors.email }" />
                        <p v-if="profileForm.errors.email" class="error">{{ profileForm.errors.email }}</p>
                        <p class="mt-1 text-xs text-slate-500">Optional. You sign in with your employee ID — an address is only needed to reset your own password.</p>
                    </label>
                    <div class="md:col-span-2">
                        <span class="text-sm font-semibold text-slate-700">Employee ID</span>
                        <input :value="user.employee_id" disabled class="field cursor-not-allowed bg-slate-50 text-slate-500" />
                        <p class="mt-1 text-xs text-slate-500">Your employee ID and office assignment are managed by the administrator.</p>
                    </div>
                    <!-- The switch lives beside the address rather than on a
                         settings tab of its own, because it is a property of
                         having given one: with no address there is nothing to
                         send to, and the note says so instead of the control
                         silently doing nothing. -->
                    <div class="md:col-span-2 border-t border-slate-200 pt-5">
                        <div class="flex items-start justify-between gap-4">
                            <div class="min-w-0">
                                <span class="text-sm font-semibold text-slate-700">Email me as well as the bell</span>
                                <p class="mt-1 text-xs text-slate-500">
                                    A document shared with you, somebody asking to open one of yours, and the answer to a request you made. Everything still appears in the bell either way.
                                </p>
                                <p v-if="!profileForm.email" class="mt-1 text-xs font-semibold text-amber-600">Add an email address above first — there is nowhere to send to.</p>
                                <p v-else-if="!mail.configured" class="mt-1 text-xs font-semibold text-amber-600">This installation has no mail server configured, so nothing is sent yet.</p>
                                <p v-else-if="!mail.delivers" class="mt-1 text-xs font-semibold text-amber-600">Mail is written to the application log rather than sent, on this installation.</p>
                            </div>
                            <ToggleSwitch v-model="profileForm.email_notifications" :disabled="!profileForm.email" label="Email me as well as the bell" />
                        </div>
                    </div>
                    <div class="flex justify-end gap-3 border-t border-slate-200 pt-5 md:col-span-2">
                        <Button type="submit" variant="primary" :disabled="profileForm.processing"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>{{ profileForm.processing ? 'Saving…' : 'Save changes' }}</Button>
                    </div>
                </form>

                <!-- Password -->
                <form v-if="tab === 'password'" class="mt-7 grid gap-5 md:grid-cols-2" @submit.prevent="submitPassword">
                    <label class="md:col-span-2">
                        <span class="required-label text-sm font-semibold text-slate-700">Current password</span>
                        <input v-model="passwordForm.current_password" type="password" autocomplete="current-password" class="field" :class="{ 'border-rose-500': passwordForm.errors.current_password }" />
                        <p v-if="passwordForm.errors.current_password" class="error">{{ passwordForm.errors.current_password }}</p>
                    </label>
                    <label>
                        <span class="required-label text-sm font-semibold text-slate-700">New password</span>
                        <input v-model="passwordForm.password" type="password" autocomplete="new-password" class="field" :class="{ 'border-rose-500': passwordForm.errors.password }" />
                        <p v-if="passwordForm.errors.password" class="error">{{ passwordForm.errors.password }}</p>
                    </label>
                    <label>
                        <span class="required-label text-sm font-semibold text-slate-700">Confirm new password</span>
                        <input v-model="passwordForm.password_confirmation" type="password" autocomplete="new-password" class="field" :class="{ 'border-rose-500': passwordForm.errors.password_confirmation }" />
                        <p v-if="passwordForm.errors.password_confirmation" class="error">{{ passwordForm.errors.password_confirmation }}</p>
                    </label>
                    <div class="flex justify-end gap-3 border-t border-slate-200 pt-5 md:col-span-2">
                        <Button type="submit" variant="primary" :disabled="passwordForm.processing"><i class="fa-solid fa-key" aria-hidden="true"></i>{{ passwordForm.processing ? 'Saving…' : 'Update password' }}</Button>
                    </div>
                </form>

                <!-- Danger zone -->
                <!-- Security: the second factor, and what this account's
                     sign-ins have looked like. Both are about the account
                     rather than about the person, which is why they sit
                     apart from Profile and not inside it. -->
                <div v-if="tab === 'security'" class="mt-7 space-y-8">
                    <!-- The allowance, where somebody refused an upload comes
                         looking for it. It is on this tab rather than Profile
                         because it is a fact about the account, and the trash
                         counting against it is the part people need told. -->
                    <StorageAllowance :storage="storage" />

                    <div data-tour="account-two-factor">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div class="max-w-xl">
                                <h3 class="text-sm font-bold uppercase tracking-wide text-slate-900">Two-step sign-in</h3>
                                <p class="mt-1 text-sm text-slate-500">
                                    An app on your phone produces a six-digit code that changes every thirty seconds. With this on, your password alone is not enough to sign in as you.
                                </p>
                            </div>
                            <span class="shrink-0 rounded-full px-3 py-1 text-xs font-bold uppercase tracking-wide" :class="user.two_factor ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-500'">
                                {{ user.two_factor ? 'On' : 'Off' }}
                            </span>
                        </div>

                        <!-- One-shot: these are stored hashed, so no screen
                             can show them again. Saying so is the point. -->
                        <div v-if="recoveryCodes" class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4">
                            <p class="text-sm font-bold text-amber-800">Your recovery codes — this is the only time they are shown.</p>
                            <p class="mt-1 text-xs text-amber-700">Each works once, in place of a code from your phone. Keep them somewhere you can reach without that phone.</p>
                            <ul class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3">
                                <li v-for="code in recoveryCodes" :key="code" class="rounded bg-white px-2 py-1 text-center font-mono text-sm tracking-wide text-slate-800">{{ code }}</li>
                            </ul>
                        </div>

                        <!-- Not yet enrolled. -->
                        <div v-if="!user.two_factor" class="mt-5">
                            <Button v-if="!enrolling" variant="primary" @click="enrol"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i>Set it up</Button>
                            <div v-else class="grid gap-6 md:grid-cols-[auto_1fr]">
                                <div class="mx-auto h-44 w-44 md:mx-0" v-html="enrolling.qr"></div>
                                <form class="space-y-4" @submit.prevent="confirmTwoFactor">
                                    <p class="text-sm text-slate-600">Scan this with your authenticator app, then type the code it shows to finish.</p>
                                    <p class="break-all rounded bg-slate-50 px-3 py-2 font-mono text-xs text-slate-600">{{ enrolling.secret }}</p>
                                    <label class="block max-w-[14rem]">
                                        <span class="text-sm font-semibold text-slate-700">Code from the app</span>
                                        <input v-model="confirmForm.code" inputmode="numeric" class="field text-center tracking-[.3em]" :class="{ 'border-rose-500': confirmForm.errors.code }" placeholder="000000" />
                                        <p v-if="confirmForm.errors.code" class="error">{{ confirmForm.errors.code }}</p>
                                    </label>
                                    <div class="flex gap-3">
                                        <Button type="submit" variant="primary" :disabled="confirmForm.processing">{{ confirmForm.processing ? 'Checking…' : 'Turn it on' }}</Button>
                                        <Button type="button" variant="ghost" @click="enrolling = null">Cancel</Button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <!-- Enrolled: a new set of codes, or give it up. -->
                        <div v-else class="mt-5 space-y-5">
                            <Button variant="ghost" :disabled="regenerateForm.processing" @click="regenerateCodes"><i class="fa-solid fa-rotate" aria-hidden="true"></i>New recovery codes</Button>
                            <form class="flex flex-wrap items-end gap-3 border-t border-slate-200 pt-5" @submit.prevent="disableTwoFactor">
                                <label class="block max-w-[18rem] flex-1">
                                    <span class="text-sm font-semibold text-slate-700">Your password, to turn it off</span>
                                    <input v-model="disableForm.password" type="password" autocomplete="current-password" class="field" :class="{ 'border-rose-500': disableForm.errors.password }" />
                                    <p v-if="disableForm.errors.password" class="error">{{ disableForm.errors.password }}</p>
                                </label>
                                <Button type="submit" variant="danger" :disabled="disableForm.processing">Turn it off</Button>
                            </form>
                        </div>
                    </div>

                    <div class="border-t border-slate-200 pt-7">
                        <h3 data-tour="account-sign-ins" class="text-sm font-bold uppercase tracking-wide text-slate-900">Recent sign-ins</h3>
                        <p class="mt-1 text-sm text-slate-500">Your last twenty attempts, including the ones that failed — which are the ones worth reading.</p>
                        <ul class="mt-4 divide-y divide-slate-100">
                            <li v-for="attempt in signIns" :key="attempt.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
                                <span class="flex min-w-0 items-center gap-3">
                                    <i class="shrink-0" :class="attempt.succeeded ? 'fa-solid fa-circle-check text-emerald-500' : 'fa-solid fa-circle-xmark text-rose-500'" aria-hidden="true"></i>
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-slate-800">{{ attempt.succeeded ? 'Signed in' : 'Failed attempt' }}</span>
                                        <span class="block truncate text-xs text-slate-500" :title="attempt.agent">{{ attempt.agent || 'Unknown device' }}</span>
                                    </span>
                                </span>
                                <span class="shrink-0 text-right">
                                    <span class="block text-xs font-semibold text-slate-700">{{ whenSignedIn(attempt.at) }}</span>
                                    <span class="block text-xs text-slate-400">{{ attempt.ip || 'no address' }}</span>
                                </span>
                            </li>
                            <li v-if="!signIns.length" class="py-10 text-center text-sm text-slate-500">Nothing recorded yet.</li>
                        </ul>
                    </div>
                </div>

                <div v-if="tab === 'danger'" class="mt-7">
                    <div class="rounded-xl border border-rose-200 bg-rose-50 p-5">
                        <h3 class="text-sm font-bold uppercase tracking-wide text-rose-800">Close this account</h3>
                        <p class="mt-2 text-sm text-rose-700">Your sign-in access is removed. Documents you uploaded are not deleted — the office register keeps them, and their tracking history stays intact.</p>

                        <div v-if="holdings.total > 0" class="mt-4 rounded-lg bg-white/70 p-4">
                            <p class="text-sm font-bold text-rose-800">This account still holds {{ holdings.total }} item(s)</p>
                            <ul class="mt-2 list-inside list-disc text-sm text-rose-700">
                                <li v-if="holdings.files">{{ holdings.files }} file(s)</li>
                                <li v-if="holdings.folders">{{ holdings.folders }} folder(s)</li>
                                <li v-if="holdings.documents">{{ holdings.documents }} tracked document(s)</li>
                            </ul>
                            <p class="mt-2 text-sm text-rose-700">They have to be handed to someone before the account can be closed — otherwise they would belong to an account nobody can sign into, and nobody could edit them.</p>
                        </div>

                        <Button variant="danger" class="mt-5" @click="confirmingDeletion = true"><i class="fa-solid fa-trash" aria-hidden="true"></i>Close account</Button>
                    </div>
                </div>
            </Card>
        </div>

        <ConfirmActionModal
            :open="confirmingDeletion"
            :processing="deleteForm.processing"
            title="Delete your account?"
            message="This cannot be undone. Enter your password to confirm."
            confirm-label="Delete account"
            tone="danger"
            icon="fa-solid fa-triangle-exclamation"
            @close="confirmingDeletion = false; deleteForm.reset('password')"
            @confirm="confirmDelete">
            <label class="mt-5 block text-left">
                <span class="required-label text-sm font-semibold text-slate-700">Password</span>
                <input v-model="deleteForm.password" type="password" autocomplete="current-password" class="field" :class="{ 'border-rose-500': deleteForm.errors.password }" />
                <p v-if="deleteForm.errors.password" class="error">{{ deleteForm.errors.password }}</p>
            </label>
        </ConfirmActionModal>
    </AdminShell>
`,
});
