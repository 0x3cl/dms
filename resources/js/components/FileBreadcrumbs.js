import { Link } from '@inertiajs/vue3';
import { defineComponent } from 'vue';

/**
 * Where you are in the tree.
 *
 * The root is never shown by its stored name — it is `root-{id}` and an
 * implementation detail — so the first crumb is the owner's label instead.
 *
 * `prefix` is a crumb *above* that root, for the one tree that has one:
 * Browse Storage, where an account's storage hangs under the list of
 * accounts. It is a prop rather than a second component because the way out
 * of a tree has to look the same at every level of it.
 */
export default defineComponent({
    name: 'FileBreadcrumbs',
    components: { Link },
    props: {
        /** An optional crumb before the root: { label, href, icon? }. */
        prefix: { type: Object, default: null },
        rootLabel: { type: String, default: 'My Files' },
        rootIcon: { type: String, default: 'fa-solid fa-hard-drive' },
        rootHref: { type: String, required: true },
        crumbs: { type: Array, default: () => [] },
    },
    template: `
    <nav class="flex flex-wrap items-center gap-1 text-sm" aria-label="Breadcrumb">
        <template v-if="prefix">
            <Link :href="prefix.href" class="inline-flex items-center gap-2 rounded-lg px-2 py-1 font-bold text-[#07559e] hover:bg-sky-100">
                <i :class="prefix.icon || 'fa-solid fa-users'" aria-hidden="true"></i>{{ prefix.label }}
            </Link>
            <i class="fa-solid fa-chevron-right text-xs text-slate-400" aria-hidden="true"></i>
        </template>
        <Link :href="rootHref" class="inline-flex items-center gap-2 rounded-lg px-2 py-1 font-bold text-[#07559e] hover:bg-sky-100">
            <i :class="rootIcon" aria-hidden="true"></i>{{ rootLabel }}
        </Link>
        <template v-for="(crumb, index) in crumbs" :key="crumb.public_id">
            <i class="fa-solid fa-chevron-right text-xs text-slate-400" aria-hidden="true"></i>
            <Link
                v-if="index < crumbs.length - 1"
                :href="rootHref + (rootHref.includes('?') ? '&' : '?') + 'folder=' + crumb.public_id"
                class="rounded-lg px-2 py-1 font-semibold text-[#07559e] hover:bg-sky-100">{{ crumb.name }}</Link>
            <span v-else class="rounded-lg px-2 py-1 font-bold text-slate-700" aria-current="page">{{ crumb.name }}</span>
        </template>
    </nav>
`,
});
