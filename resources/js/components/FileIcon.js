import { computed, defineComponent } from 'vue';
import { fileKind } from '../utils/file-kinds';

/**
 * The tile a file shows when it has no thumbnail.
 *
 * Which is most of the time, and that is a deployment constraint rather than a
 * choice: these servers have GD but not Imagick — the same reason QR labels are
 * SVG — so a PDF's first page cannot be rasterised. Only images get a real
 * thumbnail. See App\Services\Files\ThumbnailGenerator.
 */
export default defineComponent({
    name: 'FileIcon',
    props: {
        mimeType: { type: String, default: '' },
        folder: { type: Boolean, default: false },
        size: { type: String, default: 'lg' },
    },
    setup(props) {
        const descriptor = computed(() => {
            if (props.folder) {
                return { icon: 'fa-solid fa-folder', tone: 'bg-sky-100 text-[#07559e]' };
            }

            // The table is shared with the register's type badge, so a
            // format the badge names correctly cannot be a generic page here.
            return fileKind({ mimeType: props.mimeType });
        });

        const box = computed(() => (props.size === 'sm'
            ? 'h-10 w-10 rounded-lg text-base'
            : 'h-16 w-16 rounded-xl text-2xl'));

        return { box, descriptor };
    },
    template: `
    <span class="inline-flex shrink-0 items-center justify-center" :class="[box, descriptor.tone]" aria-hidden="true">
        <i :class="descriptor.icon"></i>
    </span>
`,
});
