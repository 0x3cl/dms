import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineComponent } from 'vue';
import AdminShell from '../../components/AdminShell';
import Button from '../../components/Button';
import Card from '../../components/Card';
import { readableSize } from '../../utils/file-rows';

/**
 * The same bytes, filed more than once.
 *
 * The screen is a list of *groups*, not of files, because a duplicate is a
 * relationship rather than a property: a row saying "this file is a
 * duplicate" leaves the reader to go and find what of, which is the whole
 * work. Each group states what one copy costs, how many there are, and what
 * deleting all but one would give back — and then names every copy with its
 * folder, its owner and its tracking code where it has one.
 *
 * **Nothing here deletes anything.** The group is a finding, and which copy
 * is the one to keep is a judgement about the office: a scan filed twice
 * under two tracking codes may be two real filings, and the copy in a shared
 * folder may be the one its grantee relies on. So every row links into My
 * Files, where deleting is the act it already is, with its own confirmation
 * and its own trail. A "delete the others" button here would be one click
 * between a report and somebody else's storage.
 *
 * The scope switch is a choice and not an inference from the role: an
 * administrator tidying their own files is doing something different from one
 * looking at the institute's.
 */
export default defineComponent({
    name: 'FileDuplicates',
    components: { AdminShell, Button, Card, Head, Link },
    props: {
        groups: { type: Array, required: true },
        scope: { type: String, required: true },
        canBrowseEveryone: { type: Boolean, default: false },
        reclaimable: { type: Number, default: 0 },
    },
    setup(props) {
        const copies = computed(() => props.groups.reduce((sum, group) => sum + group.count, 0));

        const show = (scope) => router.get('/files/duplicates', scope === 'everyone' ? { scope } : {}, {
            preserveState: true,
            preserveScroll: true,
        });

        const when = (value) => (value ? new Date(value).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) : '—');

        return { copies, readableSize, show, when };
    },
    template: `
    <Head title="Duplicates" />
    <AdminShell active="files-duplicates" title="Duplicates">
        <div class="space-y-5">
            <Card>
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-[.18em] text-[#07559e]">Storage</p>
                        <h2 class="mt-1 text-xl font-bold uppercase tracking-wide text-slate-900">The same bytes, filed twice</h2>
                        <p class="mt-2 max-w-2xl text-sm text-slate-500">
                            Matched on the sha256 every upload already carries, so these are identical files and not merely similar ones. Nothing is deleted from this screen — which copy to keep is a judgement about the office.
                        </p>
                    </div>
                    <div v-if="canBrowseEveryone" class="flex gap-2" data-tour="duplicates-scope">
                        <Button :variant="scope === 'mine' ? 'primary' : 'ghost'" @click="show('mine')">My files</Button>
                        <Button :variant="scope === 'everyone' ? 'primary' : 'ghost'" @click="show('everyone')">Everyone's</Button>
                    </div>
                </div>

                <div v-if="groups.length" class="mt-6 grid gap-4 sm:grid-cols-3" data-tour="duplicates-totals">
                    <div class="rounded-xl bg-slate-50 p-4">
                        <p class="text-xs font-bold uppercase tracking-wide text-slate-500">Groups</p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-slate-900">{{ groups.length }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-4">
                        <p class="text-xs font-bold uppercase tracking-wide text-slate-500">Copies in all</p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-slate-900">{{ copies }}</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-4">
                        <p class="text-xs font-bold uppercase tracking-wide text-slate-500">Reclaimable</p>
                        <p class="mt-1 text-2xl font-bold tabular-nums text-slate-900">{{ readableSize(reclaimable) }}</p>
                    </div>
                </div>
            </Card>

            <Card v-for="(group, index) in groups" :key="group.checksum" :data-tour="index === 0 ? 'duplicates-group' : null">
                <div class="flex flex-wrap items-baseline justify-between gap-3 border-b border-slate-100 pb-3">
                    <p class="font-semibold text-slate-800">
                        {{ group.count }} copies · {{ readableSize(group.size_bytes) }} each
                    </p>
                    <p class="text-sm text-slate-500">
                        <span class="font-semibold text-slate-700">{{ readableSize(group.reclaimable) }}</span> would be freed by keeping one
                    </p>
                </div>
                <ul class="divide-y divide-slate-100">
                    <li v-for="file in group.files" :key="file.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <span class="min-w-0">
                            <span class="block truncate font-semibold text-slate-800" :title="file.name">{{ file.name }}</span>
                            <span class="block truncate text-xs text-slate-500">
                                <span v-if="file.folder">in {{ file.folder }}</span>
                                <span v-else>at the top level</span>
                                · {{ file.owner || 'Unknown' }} · added {{ when(file.created_at) }}
                            </span>
                        </span>
                        <span class="flex shrink-0 items-center gap-2">
                            <Link v-if="file.code" :href="'/documents/view/' + file.code" class="rounded-full bg-sky-50 px-2.5 py-1 text-xs font-bold text-[#07559e] hover:bg-sky-100">{{ file.code }}</Link>
                            <span v-else class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-500">Not filed</span>
                        </span>
                    </li>
                </ul>
            </Card>

            <Card v-if="!groups.length">
                <p class="py-14 text-center text-sm text-slate-500">
                    <i class="fa-solid fa-circle-check mb-3 block text-2xl text-emerald-500" aria-hidden="true"></i>
                    Nothing is filed twice{{ scope === 'everyone' ? ' anywhere in storage' : '' }}.
                </p>
            </Card>
        </div>
    </AdminShell>
`,
});
