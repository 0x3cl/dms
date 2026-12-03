/**
 * Asking to be let into a document, and answering somebody who has asked.
 *
 * `access-requests.read` is what puts the header icon on screen, so the tour
 * is offered to whoever can actually open the panel it walks through. Asking
 * needs no permission: the refusal page carries the form.
 */
export default {
    key: 'access-requests',
    label: 'Ask for access, and answer a request',
    hint: 'When a document is not yours to open',
    module: 'Documents',
    icon: 'fa-solid fa-user-clock',
    paths: ['/documents'],
    permission: 'access-requests.read',
    pages: [
        {
            href: '/documents',
            steps: [
                {
                    popover: {
                        title: 'When you cannot open it',
                        description: 'A private or confidential document you are not tagged on refuses you on a page about that document, not a bounce to the dashboard — so the code stays in the address bar and the page carries the way forward. It never says what the document is about: the title, the type and the uploader are exactly what the refusal exists to withhold.',
                    },
                },
                {
                    popover: {
                        title: 'Request access, from that page',
                        description: 'One button, with an optional line about why you need it. The person who filed the document is notified, and the page tells you a request is already pending rather than letting you send a second.',
                    },
                },
                {
                    element: '[data-tour="access-requests"]',
                    popover: {
                        title: 'Answering one',
                        description: 'Incoming requests, what you have granted, and the ones you have sent, each on its own tab. The count on the icon is what is still waiting on you.',
                    },
                    fallback: {
                        title: 'Answering one',
                        description: 'Requests arrive at the clock-and-person icon in the header, with a count of what is waiting on you.',
                    },
                },
                {
                    popover: {
                        title: 'Granting adds them to the document',
                        description: 'A yes tags the person on the document — the same list the upload form fills in, and the only statement of who may read what. There is no separate permission for deciding: a request goes to whoever holds the document, which is a question about that document rather than about a role.',
                    },
                },
                {
                    popover: {
                        title: 'Declining is an answer',
                        description: 'Say no, with a note if it helps. The asker is notified either way, and a decline takes them to the document the request was about rather than to the dashboard. A notification you receive always lands somewhere the thing it is about can be dealt with.',
                    },
                },
            ],
        },
    ],
};
