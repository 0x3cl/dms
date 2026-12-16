import { computed, defineComponent } from 'vue';

/**
 * How much of an account's storage allowance is in use.
 *
 * One component, because the same two numbers are drawn on My Files, on the
 * account page and on the Users form, and three drawings of one figure is how
 * one of them ends up rounding differently from the refusal.
 *
 * The server sends every figure already formatted as well as raw — the labels
 * have to match the words an upload refusal uses, and a second formatter in the
 * browser is exactly how they stop matching.
 *
 * An account with no ceiling draws no bar. A bar at 0% of nothing is a claim
 * about a limit that does not exist, and people read a track as a budget.
 */
export default defineComponent({
    name: 'StorageAllowance',
    props: {
        storage: { type: Object, default: null },
        // Shown on somebody else's account, where "you" is wrong.
        subject: { type: String, default: 'You' },
        compact: { type: Boolean, default: false },
    },
    setup(props) {
        const limited = computed(() => Boolean(props.storage && props.storage.limit));
        const percent = computed(() => (props.storage?.percent ?? 0));

        // Three bands rather than a gradient: the colour is a verdict, and a
        // verdict somebody has to compare against a key is not one.
        const tone = computed(() => {
            if (percent.value >= 95) return 'bg-rose-500';
            if (percent.value >= 80) return 'bg-amber-500';
            return 'bg-[#00aeef]';
        });

        return { limited, percent, tone };
    },
    template: `
    <div v-if="storage" :class="compact ? '' : 'rounded-xl border border-slate-200 bg-white p-4'">
        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
            <p class="text-sm font-semibold text-slate-700">Storage</p>
            <p class="text-sm text-slate-500">
                <span class="font-semibold text-slate-700">{{ storage.used_label }}</span>
                <template v-if="limited"> of {{ storage.limit_label }} used</template>
                <template v-else> used — no allowance set</template>
            </p>
        </div>

        <div v-if="limited" class="mt-2 h-2 w-full overflow-hidden rounded-full bg-slate-200">
            <div class="h-full rounded-full transition-all" :class="tone" :style="{ width: percent + '%' }"></div>
        </div>

        <p v-if="limited" class="mt-2 text-xs text-slate-500">
            <template v-if="storage.remaining > 0">
                {{ subject }} can still store {{ storage.remaining_label }}.
            </template>
            <template v-else>
                This allowance is full. Emptying the trash frees space — deleted files still count against it.
            </template>
        </p>
    </div>`,
});
