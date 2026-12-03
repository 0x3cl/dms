/**
 * Finding a document from the paper in your hand.
 *
 * `permission: null` because the lookup is reachable by every signed-in
 * account, whatever its role — a label on a folder has to resolve for whoever
 * is carrying it. The *public* page at `/track` answers a visitor with no
 * account at all, which is what the last step explains.
 */
export default {
    key: 'track-document',
    label: 'Track or scan a document',
    hint: 'Code, camera, or a photo of the label',
    module: 'Documents',
    icon: 'fa-solid fa-qrcode',
    paths: ['/documents/track', '/track'],
    permission: null,
    pages: [
        {
            href: '/documents/track',
            steps: [
                {
                    popover: {
                        title: 'You have the paper, not the file',
                        description: 'Three ways in, and you only need one of them: type the tracking code, scan the label with your camera, or upload a photo of it.',
                    },
                },
                {
                    element: '[data-tour="track-methods"]',
                    popover: {
                        title: 'Pick whichever you have',
                        description: 'All three are on screen rather than behind a menu, because uploading a photo of a label is the one nobody guesses is possible — and it is the answer when the camera will not start.',
                    },
                    fallback: {
                        title: 'The three ways in',
                        description: 'Type the code, scan it, or upload a picture of the label.',
                    },
                },
                {
                    element: '[data-tour="track-code"]',
                    popover: {
                        title: 'Type the code',
                        description: 'The code printed on the label, like MEMO-20260110-0001 — the type, the date, then the number. A code that is not in that shape and a code no document carries are told apart, so you know whether to check what you typed or check the label.',
                    },
                    fallback: {
                        title: 'Track by code',
                        description: 'Enter the code printed on the label to open the document.',
                    },
                },
            ],
        },
        {
            href: '/documents/track?method=scan',
            steps: [
                {
                    element: '[data-tour="scanner"]',
                    popover: {
                        title: 'Or point your camera',
                        description: 'Your browser will ask for the camera first. It reads our own labels and a bare code from anywhere else, and the camera is released the moment you leave the page.',
                    },
                    fallback: {
                        title: 'Scanning',
                        description: 'The scanner needs a camera and permission to use it. If neither is available, type the code or upload a photo of the label instead.',
                    },
                },
                {
                    popover: {
                        title: 'What a code gets you',
                        description: 'A tracking code is printed on a folder, so it is not a password. It opens a public document for anybody, including somebody with no account — on the public page at /track, which is a look rather than a copy. A private or confidential document answers that it exists, says you cannot open it, and offers you the one thing that helps: asking whoever filed it.',
                    },
                },
            ],
        },
    ],
};
