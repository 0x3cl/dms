import { computed, defineComponent, ref, watch } from 'vue';
import { avatarUrl } from '../avatar';
import { initials } from '../initials';

/**
 * A person's face.
 *
 * Their uploaded photo if they have one, otherwise a generated avatar — see
 * resources/js/avatar.js, which owns the choice and the style. Initials are a
 * placeholder and a fallback rather than the answer they used to be: two grey
 * letters are legible and completely interchangeable, and half a dozen "DC"s
 * in a list of staff say nothing about which Dela Cruz is which.
 *
 * A generated avatar is fetched over the network, so it is allowed to fail:
 * `@error` falls back to initials, which is why this stays a component with
 * state rather than a bare `<img>`. The watcher resets that fallback when the
 * person changes, or a single failure would strand every subsequent avatar
 * rendered through the same element in a paginated list.
 *
 * **The initials sit behind every image rather than instead of one**, which is
 * what makes a list of faces stop looking slow. An `<img>` renders nothing
 * until its bytes arrive, so a page of thirty avatars was thirty empty circles
 * for as long as the slowest one took, and a face that failed outright showed
 * nothing at all until the browser gave up and fired `@error`. Drawing the
 * initials underneath costs one span and means a circle is legible from first
 * paint and is simply replaced, rather than filled in.
 *
 * `decoding="async"` for the same reason: thirty images decoded on the main
 * thread is a stutter on the navigation they arrived with.
 *
 * `person` is any payload carrying `{ name, profile_image, avatar_seed }`. The
 * older `name` / `image` props still work, so call sites that predate generated
 * avatars render unchanged.
 */
export default defineComponent({
    name: 'UserAvatar',
    props: {
        name: { type: String, default: '' },
        /** The stored profile_image path, for callers that pass it separately. */
        image: { type: String, default: null },
        /** A chosen avatar seed, for callers that pass it separately. */
        seed: { type: String, default: null },
        /** Or the whole payload, which is what most callers have to hand. */
        person: { type: Object, default: null },
        /**
         * 'md' everywhere a face sits in a row or a header; 'lg' where the
         * face *is* the card, as on Browse Storage's account folders. Two
         * named sizes rather than a free class, so thirty faces in a list
         * cannot end up thirty sizes.
         */
        size: { type: String, default: 'md' },
    },
    setup(props) {
        const failed = ref(false);

        const subject = computed(() => ({
            name: props.person?.name ?? props.name,
            profile_image: props.person?.profile_image ?? props.image,
            avatar_seed: props.person?.avatar_seed ?? props.seed,
        }));

        watch(subject, () => { failed.value = false; }, { deep: true });

        return {
            failed,
            src: computed(() => avatarUrl(subject.value)),
            sizing: computed(() => (props.size === 'lg'
                ? 'h-20 w-20 border-[3px] text-xl'
                : 'h-10 w-10 border-2 text-sm')),
            label: computed(() => subject.value.name),
            text: computed(() => initials(subject.value.name)),
        };
    },
    template: `
    <span class="relative flex shrink-0 items-center justify-center overflow-hidden rounded-full border-[#07559e] bg-sky-100 font-bold text-[#07559e] shadow-sm" :class="sizing" :title="label">
        <span aria-hidden="true">{{ text }}</span>
        <img
            v-if="!failed"
            :src="src"
            :alt="label"
            class="absolute inset-0 h-full w-full object-cover"
            loading="lazy"
            decoding="async"
            @error="failed = true" />
    </span>
`,
});
