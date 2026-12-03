/**
 * The two settings modules an office actually maintains: the kinds of document
 * it files, and what may be uploaded.
 */
const types = {
    key: 'document-types',
    label: 'Arrange document types',
    hint: 'Groups, abbreviations, retiring one',
    module: 'Settings',
    icon: 'fa-solid fa-tags',
    paths: ['/document-types', '/document-type-groups'],
    permission: 'document-types.read',
    pages: [
        {
            href: '/document-types',
            steps: [
                {
                    popover: {
                        title: 'What the upload form offers',
                        description: 'A type is the kind of thing being filed, and its abbreviation is what starts every tracking code it issues — MEMO in MEMO-20260110-0001.',
                    },
                },
                {
                    element: '[data-tour="types-groups"]',
                    popover: {
                        title: 'Groups first, types inside them',
                        description: 'The module opens on the groups, because somebody looking at twenty types wants to know what kinds of thing the office files before which exact type. A card shows how many of its types the upload form is offering, and opens to the list.',
                    },
                    fallback: {
                        title: 'Groups first, types inside them',
                        description: 'Each card here is a group. Open one to see the types filed under it.',
                    },
                },
                {
                    element: '[data-tour="types-add-group"]',
                    popover: {
                        title: 'Add, rename, reorder, remove',
                        description: 'A group is office vocabulary, so it is yours to change — and it gates nothing. Deleting one does not retire its types: they move to Other and keep working, which is a page of its own rather than a gap.',
                    },
                    fallback: {
                        title: 'Managing groups',
                        description: 'Add group creates one. A group can be renamed or removed, and removing it moves its types to Other rather than retiring them.',
                    },
                },
                {
                    element: '[data-tour="types-all"]',
                    popover: {
                        title: 'Or see every type at once',
                        description: 'All types ignores the arrangement — useful for finding one when you cannot remember which group somebody filed it under.',
                    },
                    fallback: {
                        title: 'Every type at once',
                        description: 'All types lists them regardless of group.',
                    },
                },
                {
                    element: '[data-tour="types-note"]',
                    popover: {
                        title: 'The one thing that locks',
                        description: 'A type’s abbreviation is stamped into every code it has issued, and those are printed on folders — so it is asked for once and then fixed. The name can be corrected freely. A group’s own code is generated and never shown, which is why renaming a group is nothing to think about.',
                    },
                    fallback: {
                        title: 'The one thing that locks',
                        description: 'A type’s abbreviation is fixed once it has issued a code, because those codes are printed on paper. Its name can be corrected at any time.',
                    },
                },
                {
                    popover: {
                        title: 'Deleting a type retires the option, not the record',
                        description: 'Documents already filed under it keep their type and stay in the register; only the upload form loses the choice. It can be restored from the Deleted filter inside its group.',
                    },
                },
            ],
        },
    ],
};

const uploads = {
    key: 'upload-rules',
    label: 'Set what can be uploaded',
    hint: 'Types, sizes, archives',
    module: 'Settings',
    icon: 'fa-solid fa-sliders',
    paths: ['/upload-settings'],
    permission: 'upload-settings.read',
    pages: [
        {
            href: '/upload-settings',
            steps: [
                {
                    popover: {
                        title: 'One policy, every upload',
                        description: 'A tracked document, a file in somebody’s own storage, and each entry inside a zip are all governed by this one page — there is no per-module version to find first. The browser is told the limits so it can refuse early, but the server is what enforces them.',
                    },
                },
                {
                    element: '[data-tour="upload-tabs"]',
                    popover: {
                        title: 'Three panels',
                        description: 'What may be uploaded, how big and how many, and what happens with archives.',
                    },
                    fallback: {
                        title: 'Three panels',
                        description: 'File types, sizes and counts, and archives.',
                    },
                },
                {
                    element: '[data-tour="upload-types"]',
                    popover: {
                        title: 'Tick a format to permit it',
                        description: 'A format not ticked is refused. It is a catalogue rather than a text box on purpose: a type typed by hand is a permission nobody can verify, where one stray character reads on screen as a grant that is not there.',
                    },
                    fallback: {
                        title: 'Permitted formats',
                        description: 'The File types panel is a catalogue — tick what the office accepts. Anything unticked is refused.',
                    },
                },
                {
                    popover: {
                        title: 'Each format has its own size window',
                        description: 'A 200 MB video and a 2 MB signature scan are both reasonable, and one ceiling cannot say so. Leave a size blank to use the default. The file’s real contents are checked against what its name claims, so a renamed program is refused whatever it is called.',
                    },
                },
                {
                    popover: {
                        title: 'And some things are never yours to allow',
                        description: 'Program and script formats are refused by the application itself and are not on the list. A veto an administrator can empty is not a veto.',
                    },
                },
                {
                    popover: {
                        title: 'Saving changes what the forms say',
                        description: 'The limits shown beside every upload field come from here, so a change is visible to staff immediately — there is nothing to deploy and no second list to keep in step.',
                    },
                },
            ],
        },
    ],
};

export default [types, uploads];
