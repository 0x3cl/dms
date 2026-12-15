/**
 * What kind of file something is, as one table read two ways.
 *
 * A file's family is asked in two vocabularies and neither is available
 * everywhere. A listing row carries an extension; a preview descriptor and a
 * thumbnail tile carry a MIME type; and the two disagree often enough to
 * matter — every OOXML file sniffs as `application/zip`, and `finfo` answers
 * `application/octet-stream` for anything it has no signature for.
 *
 * Two maps would be two statements of one fact, which is the pair that
 * drifts: a format added to the icon table and not to the badge table is a
 * row that draws a generic page beside a correct one. So each family states
 * both patterns, and the lookup tries whichever it was given — the extension
 * first, because it is the thing the file is actually called.
 *
 * The tones are drawn from the families the dark theme remaps, so a utility
 * keeps its meaning there and only its value changes.
 */
const FAMILIES = [
    {
        key: 'image',
        mime: /^image\//,
        ext: /^(png|jpe?g|gif|webp|bmp|tiff?|heic|avif|svg)$/,
        icon: 'fa-solid fa-image',
        tone: 'bg-violet-100 text-violet-700',
    },
    {
        key: 'pdf',
        mime: /pdf$/,
        ext: /^pdf$/,
        icon: 'fa-solid fa-file-pdf',
        tone: 'bg-rose-100 text-rose-700',
    },
    {
        key: 'word',
        mime: /(msword|wordprocessingml|opendocument\.text)/,
        ext: /^(docx?|dotx?|odt|rtf)$/,
        icon: 'fa-solid fa-file-word',
        tone: 'bg-sky-100 text-sky-700',
    },
    {
        key: 'sheet',
        mime: /(ms-excel|spreadsheetml|opendocument\.spreadsheet|csv)/,
        ext: /^(xlsx?|xlsm|xltx?|ods|csv|tsv)$/,
        icon: 'fa-solid fa-file-excel',
        tone: 'bg-emerald-100 text-emerald-700',
    },
    {
        key: 'slides',
        mime: /(ms-powerpoint|presentationml|opendocument\.presentation)/,
        ext: /^(pptx?|potx?|odp)$/,
        icon: 'fa-solid fa-file-powerpoint',
        tone: 'bg-orange-100 text-orange-700',
    },
    {
        key: 'archive',
        mime: /^(application\/zip|application\/x-7z|application\/x-rar|application\/gzip|application\/x-tar)/,
        ext: /^(zip|7z|rar|gz|tar|bz2)$/,
        icon: 'fa-solid fa-file-zipper',
        tone: 'bg-amber-100 text-amber-700',
    },
    {
        key: 'video',
        mime: /^video\//,
        ext: /^(mp4|mov|avi|mkv|webm|m4v)$/,
        icon: 'fa-solid fa-file-video',
        tone: 'bg-indigo-100 text-indigo-700',
    },
    {
        key: 'audio',
        mime: /^audio\//,
        ext: /^(mp3|wav|ogg|oga|m4a|flac|aac)$/,
        icon: 'fa-solid fa-file-audio',
        tone: 'bg-cyan-100 text-cyan-700',
    },
    {
        key: 'text',
        mime: /^text\//,
        ext: /^(txt|md|markdown|log)$/,
        icon: 'fa-solid fa-file-lines',
        tone: 'bg-slate-100 text-slate-600',
    },
];

const FALLBACK = { key: 'other', icon: 'fa-solid fa-file', tone: 'bg-slate-100 text-slate-500' };

/**
 * The family of a file, from whichever of the two it is given.
 *
 * Fails to the generic page rather than guessing: an unknown format drawn as
 * a spreadsheet is worse than one drawn as a file, because the first is a
 * statement and the second is an admission.
 */
export function fileKind({ extension = '', mimeType = '' } = {}) {
    const ext = String(extension ?? '').replace(/^\./, '').toLowerCase();
    const mime = String(mimeType ?? '').toLowerCase();

    if (ext !== '') {
        const byExtension = FAMILIES.find((family) => family.ext.test(ext));

        if (byExtension !== undefined) return byExtension;
    }

    if (mime !== '') {
        const byMime = FAMILIES.find((family) => family.mime.test(mime));

        if (byMime !== undefined) return byMime;
    }

    return FALLBACK;
}
