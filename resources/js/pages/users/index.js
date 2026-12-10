import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineComponent, reactive, ref } from 'vue';
import AdminShell from '../../components/AdminShell';
import Badge from '../../components/Badge';
import Card from '../../components/Card';
import ConfirmActionModal from '../../components/ConfirmActionModal';
import ConfirmationCodeField from '../../components/ConfirmationCodeField';
import ConfirmDependencyModal from '../../components/ConfirmDependencyModal';
import IndexControls from '../../components/IndexControls';
import Pagination from '../../components/Pagination';
import SearchableSelect from '../../components/SearchableSelect';
import UserAvatar from '../../components/UserAvatar';
import RowActions from '../../components/RowActions';
import { formatTimestamp } from '../../utils/format-date';

/**
 * The accounts list, which replaced the employee directory.
 *
 * There is no "Account" column any more because there is nothing left to link:
 * a row *is* an account. What took its place is Role, which is the thing about
 * a person this screen actually decides.
 *
 * **The table carries four columns, not seven.** Email, division and section
 * were on every row and read on almost none of them: they pushed the table past
 * the viewport, so the Actions column — the only part of a row anybody clicks —
 * sat behind a horizontal scroll. What a person scanning this list needs is who
 * somebody is and what they can reach; everything else is a question about *one*
 * account, which is what the View dialog answers.
 *
 * Nothing was dropped from the payload to do it. The rows already carry every
 * field, so View costs no request.
 */
export default defineComponent({
    name: 'UsersIndex',
    components: { AdminShell, Badge, Card, ConfirmActionModal, ConfirmationCodeField, ConfirmDependencyModal, Head, IndexControls, Link, Pagination, RowActions, SearchableSelect, UserAvatar },
    props: {
        users: { type: Object, required: true },
        sections: { type: Array, default: () => [] },
        roles: { type: Array, default: () => [] },
        filters: { type: Object, required: true },
        /** How many accounts are closed, so the tab appears only when there are. */
        closedCount: { type: Number, default: 0 },
    },
    setup(props) {
        const filters = reactive({ ...props.filters });

        const load = () => router.get('/users', filters, {
            preserveScroll: true,
            preserveState: true,
            replace: true,
        });

        let timer = null;
        const search = () => {
            clearTimeout(timer);
            timer = setTimeout(load, 350);
        };

        const page = (url) => router.get(url, {}, { preserveScroll: true });

        // Closing an account has to ask where its files go before it can
        // happen, so the modal carries the picker rather than a bare Yes.
        const closing = ref(null);
        const transferTo = ref('');
        const processing = ref(false);

        /*
         * Which of the two answers was given — '' until one is.
         *
         * The picker used to stand alone and default to "Nobody", so an
         * untouched dialog meant "leave everything with the closed
         * account": the blank that the server's own refusal exists to
         * reject, offered as the path of least resistance. Two choices with
         * neither preselected is what makes it a decision; the endpoint
         * still refuses a payload that says neither.
         */
        const choice = ref('');

        const transferOptions = computed(() => props.users.data
            .filter((candidate) => candidate.id !== closing.value?.id)
            .map((candidate) => ({
                value: candidate.id,
                label: `${candidate.name} (${candidate.employee_id})`,
            })));

        /** What the account still holds, as the dependency check reported it. */
        const holdings = ref(null);
        const holdsSomething = computed(() => (holdings.value?.total ?? 0) > 0);

        // An account holding nothing has nothing to decide about, so the
        // question is not asked and Confirm is not held for it.
        const closeBlocked = computed(() => holdsSomething.value
            && (choice.value === '' || (choice.value === 'transfer' && !transferTo.value)));

        const cancelClose = () => {
            if (!processing.value) {
                closing.value = null;
                transferTo.value = '';
                choice.value = '';
                holdings.value = null;
            }
        };

        const confirmClose = () => {
            processing.value = true;

            const handingOver = choice.value === 'transfer' && transferTo.value;

            router.delete(`/users/${closing.value.id}`, {
                data: {
                    transfer_to: handingOver ? transferTo.value : null,
                    keep_files: !handingOver,
                },
                preserveScroll: true,
                onFinish: () => {
                    processing.value = false;
                    closing.value = null;
                    transferTo.value = '';
                    choice.value = '';
                    holdings.value = null;
                },
            });
        };

        /*
         * Open accounts or closed ones, as a tab rather than a second page.
         *
         * Closing has always been a soft delete; what it lacked was the other
         * half of one. A closed account appeared on no screen, so the dialog
         * could promise that nothing was deleted and nobody could check, and
         * the only way back was a hand-written UPDATE.
         */
        const viewingClosed = computed(() => filters.status === 'closed');

        /*
         * Reopening, and erasing.
         *
         * Reopening is one column cleared and is confirmed with a sentence:
         * it grants somebody their sign-in back, which is a decision, and
         * nothing about it is irreversible. Erasing asserts a server-issued
         * code, like every other act in this application that cannot be
         * undone — the account's history outlives it, but the account does
         * not.
         */
        const reopening = ref(null);
        const purging = ref(null);
        const purgeCode = ref('');
        const purgeCodeValid = ref(false);
        const purgeError = ref('');

        const confirmReopen = () => {
            processing.value = true;

            router.post(`/users/${reopening.value.id}/restore`, {}, {
                preserveScroll: true,
                onFinish: () => {
                    processing.value = false;
                    reopening.value = null;
                },
            });
        };

        const confirmPurge = () => {
            processing.value = true;
            purgeError.value = '';

            router.delete(`/users/${purging.value.id}/purge`, {
                data: { confirmation: purgeCode.value },
                preserveScroll: true,
                onError: (errors) => {
                    // The code is spent whether or not it matched, so the
                    // dialog stays open with a fresh one rather than leaving
                    // somebody retyping a number that can no longer work.
                    purgeError.value = errors.confirmation ?? 'That account could not be deleted.';
                    purgeCode.value = '';
                    purgeCodeValid.value = false;
                },
                onFinish: () => {
                    processing.value = false;
                },
                onSuccess: () => {
                    purging.value = null;
                },
            });
        };

        /** What this row offers, which is not the same list once it is closed. */
        const rowActions = (user) => (viewingClosed.value
            ? [
                { key: 'view', label: 'View details', icon: 'fa-solid fa-eye' },
                { key: 'reopen', label: 'Reopen account', icon: 'fa-solid fa-rotate-left', tone: 'primary' },
                { key: 'purge', label: 'Delete permanently', icon: 'fa-solid fa-trash', tone: 'danger' },
            ]
            : [
                { key: 'view', label: 'View details', icon: 'fa-solid fa-eye' },
                { key: 'edit', label: 'Edit', icon: 'fa-solid fa-pen', tone: 'primary', href: '/users/' + user.id + '/edit?tab=personal' },
                { key: 'close', label: 'Close account', icon: 'fa-solid fa-user-slash', tone: 'danger' },
            ]);

        const act = (user, action) => {
            if (action.key === 'view') viewing.value = user;
            if (action.key === 'close') closing.value = user;
            if (action.key === 'reopen') reopening.value = user;
            if (action.key === 'purge') purging.value = user;
        };

        const roleOf = (user) => user.roles?.[0]?.name ?? '—';

        const roleTone = (user) => (roleOf(user) === 'SUPERADMIN' ? 'sky' : 'slate');

        // The whole of an account, for the one at a time somebody actually
        // wants it. Built from the row that is already on the page, so opening
        // this costs no request.
        const viewing = ref(null);

        const details = computed(() => {
            const user = viewing.value;

            if (!user) return [];

            return [
                { label: 'Employee ID', value: user.employee_id },
                { label: 'First name', value: user.first_name || '—' },
                { label: 'Last name', value: user.last_name || '—' },
                // Stated plainly rather than left blank: an account without one
                // cannot reset its own password, which is the thing somebody
                // looking at this screen needs to know.
                { label: 'Email address', value: user.email || 'None — cannot self-serve a password reset' },
                { label: 'Division', value: user.division?.name || '—' },
                { label: 'Section', value: user.section?.name || '—' },
                { label: 'Role', value: roleOf(user) },
                { label: 'Account created', value: formatTimestamp(user.created_at) },
                { label: 'Last updated', value: formatTimestamp(user.updated_at) },
            ];
        });

        return {
            act,
            cancelClose,
            confirmPurge,
            confirmReopen,
            purgeCode,
            purgeCodeValid,
            purgeError,
            purging,
            reopening,
            rowActions,
            viewingClosed,
            choice,
            closeBlocked,
            closing,
            confirmClose,
            details,
            holdings,
            holdsSomething,
            filters,
            load,
            page,
            processing,
            roleOf,
            roleTone,
            search,
            transferOptions,
            transferTo,
            viewing,
        };
    },
    template: `
    <Head title="Users" />
    <AdminShell active="users" title="Users">
        <Card>
            <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Directory</p>
            <h2 class="mt-1 text-2xl font-bold uppercase tracking-wide text-slate-900">User accounts</h2>
            <p class="mt-2 text-slate-600">Everyone who can sign in, the office they sit in, and the role that decides what they reach.</p>

            <div class="mt-7">
                <IndexControls
                    v-model:entries="filters.entries"
                    v-model:search="filters.search"
                    :add-href="viewingClosed ? '' : '/users/create'"
                    add-label="Add user"
                    search-placeholder="Search name, ID or email"
                    @search="search">
                    <template #filters>
                        <label>
                            Section
                            <select v-model="filters.section" class="field" @change="load">
                                <option :value="null">All sections</option>
                                <option v-for="section in sections" :key="section.id" :value="section.id">
                                    {{ section.name }}<template v-if="section.division"> — {{ section.division }}</template>
                                </option>
                            </select>
                        </label>
                        <!--
                            Open accounts or closed ones, in the filter row
                            and not as a tab bar above it: it is one more way
                            of narrowing the same list, exactly like the
                            section and the role beside it, and two controls
                            over one question is how a screen ends up
                            contradicting itself. The count is on the option,
                            because "Closed" with nothing in it is worth
                            knowing before the table is reloaded to find out.
                        -->
                        <label>
                            Status
                            <select v-model="filters.status" class="field" @change="load">
                                <option value="open">Open accounts</option>
                                <option value="closed">Closed accounts<template v-if="closedCount"> ({{ closedCount }})</template></option>
                            </select>
                        </label>
                        <label>
                            Role
                            <select v-model="filters.role" class="field" @change="load">
                                <option value="">All roles</option>
                                <option v-for="role in roles" :key="role" :value="role">{{ role }}</option>
                            </select>
                        </label>
                    </template>
                </IndexControls>
            </div>

            <div class="mt-6 overflow-x-auto">
                <table class="w-full min-w-[640px] text-left">
                    <thead>
                        <tr class="border-b border-slate-200 text-xs font-bold uppercase tracking-wide text-slate-500">
                            <th class="py-3 pr-4">Employee ID</th>
                            <th class="py-3 pr-4">Name</th>
                            <th class="py-3 pr-4">Role</th>
                            <th class="py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="user in users.data" :key="user.id" class="border-b border-slate-100 transition hover:bg-sky-50/50" :class="user.deleted_at ? 'opacity-70' : ''">
                            <td class="py-3 pr-4 font-bold text-slate-800">
                                {{ user.employee_id }}
                                <span v-if="user.deleted_at" class="mt-0.5 block text-xs font-semibold uppercase tracking-wide text-slate-400">Closed</span>
                            </td>
                            <td class="py-3 pr-4">
                                <button type="button" class="flex items-center gap-3 text-left" @click="viewing = user">
                                    <UserAvatar :person="user" class="!h-9 !w-9 !text-xs" />
                                    <span class="min-w-0">
                                        <span class="block truncate font-semibold text-slate-800">{{ user.last_name }}, {{ user.first_name }}</span>
                                        <!-- The office, under the name rather than in two columns of
                                             its own: it is context for who this is, not something
                                             anybody reads down the page. -->
                                        <span class="block truncate text-xs text-slate-500">
                                            {{ user.division?.name || 'No division' }}<template v-if="user.section?.name"> · {{ user.section.name }}</template>
                                        </span>
                                    </span>
                                </button>
                            </td>
                            <td class="py-3 pr-4"><Badge :tone="roleTone(user)">{{ roleOf(user) }}</Badge></td>
                            <td class="py-3 text-right whitespace-nowrap">
                                <RowActions
                                    :label="'Actions for ' + user.name"
                                    :actions="rowActions(user)"
                                    @select="act(user, $event)" />
                            </td>
                        </tr>
                        <tr v-if="!users.data.length">
                            <td colspan="4" class="py-10 text-center text-slate-500">
                                <span v-if="viewingClosed">No closed accounts. Closing one puts it here, where it can be reopened or deleted for good.</span>
                                <span v-else>No accounts match that search.</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination :pagination="users" @page="page" />
        </Card>

        <!--
            The whole account, one at a time. This uses ConfirmActionModal's own
            label/value list rather than laying one out again, so it is a
            read-only dialog with nothing to keep in step — and its only button
            closes it.

            No backticks in here: this comment is inside a JavaScript template
            literal, and one would end the string.
        -->
        <ConfirmActionModal
            :open="Boolean(viewing)"
            :title="viewing ? viewing.name : 'Account'"
            :details="details"
            :cancel-label="null"
            confirm-label="Close"
            icon="fa-solid fa-circle-user"
            wider
            @close="viewing = null"
            @confirm="viewing = null">
            <div class="text-left">
                <div class="flex items-center gap-4 rounded-xl bg-slate-50 px-4 py-3">
                    <UserAvatar :person="viewing" class="!h-16 !w-16 !text-lg" />
                    <span class="min-w-0">
                        <span class="block truncate font-bold text-slate-800">{{ viewing?.name }}</span>
                        <span class="block truncate text-sm text-slate-600">{{ viewing?.employee_id }} · {{ roleOf(viewing ?? {}) }}</span>
                    </span>
                </div>
                <Link v-if="viewing" :href="'/users/' + viewing.id + '/edit?tab=personal'" class="mt-4 inline-flex items-center gap-2 text-sm font-bold text-[#07559e] hover:text-[#043d78]">
                    <i class="fa-solid fa-pen" aria-hidden="true"></i>Edit this account
                </Link>
            </div>
        </ConfirmActionModal>

        <!--
            The breakdown says what the account holds; the two choices below
            are what to do about it. Neither is preselected, because the one
            thing this dialog may not do is let an untouched form mean
            "leave it all with an account nobody can sign in to".
        -->
        <ConfirmDependencyModal
            :open="Boolean(closing)"
            :processing="processing"
            :subject="closing"
            :endpoint="closing ? '/users/' + closing.id + '/dependencies' : ''"
            noun="account"
            title="Close this account?"
            :message="closing ? closing.name + ' will no longer be able to sign in. Their audit trail stays intact, and nothing they filed is deleted.' : ''"
            confirm-label="Close account"
            :confirm-disabled="closeBlocked"
            @loaded="holdings = $event?.holdings ?? null"
            @close="cancelClose"
            @confirm="confirmClose">
            <div v-if="holdsSomething" class="mt-5 space-y-3 text-left">
                <span class="text-sm font-semibold text-slate-700">What happens to what they hold</span>

                <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-3" :class="choice === 'transfer' ? 'border-[#07559e] bg-sky-50' : 'border-slate-200'">
                    <input v-model="choice" type="radio" value="transfer" class="mt-1" />
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold text-slate-800">Hand them to somebody</span>
                        <span class="mt-1 block text-xs text-slate-500">Files, folders and tracked documents change owner. Who uploaded what does not change.</span>
                    </span>
                </label>

                <div v-if="choice === 'transfer'" class="pl-7">
                    <SearchableSelect v-model="transferTo" :options="transferOptions" placeholder="Choose an account" />
                </div>

                <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-3" :class="choice === 'keep' ? 'border-[#07559e] bg-sky-50' : 'border-slate-200'">
                    <input v-model="choice" type="radio" value="keep" class="mt-1" />
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold text-slate-800">Leave them with this closed account</span>
                        <span class="mt-1 block text-xs text-slate-500">Everything stays exactly where it is. Nobody can sign in as this account, so only an administrator reaches them, under this name in Browse Buckets.</span>
                    </span>
                </label>
            </div>
        </ConfirmDependencyModal>

        <!--
            Reopening, confirmed with a sentence and no code: it is not
            destructive, and the thing worth stating is what it restores —
            a sign-in — rather than what it costs.
        -->
        <ConfirmActionModal
            :open="reopening !== null"
            :processing="processing"
            title="Reopen this account?"
            :message="(reopening?.name ?? 'This account') + ' will be able to sign in again, with the role and the office it had when it was closed. Anything handed to somebody else at closing time stays with them.'"
            confirm-label="Reopen"
            tone="primary"
            icon="fa-solid fa-rotate-left"
            @close="reopening = null"
            @confirm="confirmReopen" />

        <!--
            Erasing, confirmed against the server like every other act here
            that nothing can undo. What it does not take is the audit trail:
            every history column pointing at an account is nullOnDelete
            beside a name snapshot, so what this person did stays on record
            under their name.
        -->
        <ConfirmActionModal
            :open="purging !== null"
            :processing="processing"
            title="Delete this account permanently?"
            :message="(purging?.name ?? 'This account') + ' is erased for good — the sign-in, the role and the office record. The audit trail keeps their name against everything they did. An account that still holds files cannot be deleted; reopen it and close it again, handing them to somebody.'"
            confirm-label="Delete permanently"
            :confirm-disabled="!purgeCodeValid"
            tone="danger"
            icon="fa-solid fa-trash"
            @close="purging = null"
            @confirm="confirmPurge">
            <ConfirmationCodeField
                v-model="purgeCode"
                :active="purging !== null"
                purpose="purge"
                :error="purgeError"
                @update:valid="purgeCodeValid = $event" />
        </ConfirmActionModal>
</AdminShell>
`,
});
