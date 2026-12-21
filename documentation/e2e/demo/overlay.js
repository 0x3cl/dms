/**
 * The demo's own chrome, injected into the page before anything else runs.
 *
 * It draws what driver.js draws during a real tutorial — a dimmed page, a ring
 * round the element being talked about, a popover of narration and the DOST-PTRI
 * mascot beside it — but it is **not** driver.js and deliberately does not reuse
 * it. driver.js is driven by clicking Next, which is a person's job; this is
 * driven from outside the browser, has to hold a step on screen for as long as
 * the narration takes to read, and has to be filmable. Reusing the in-app runner
 * would mean filming a demo of the demo machinery.
 *
 * Everything here is `position: fixed` at the top of the stacking order and
 * `pointer-events: none` except where a click is wanted, so the application
 * underneath is never altered by being filmed: nothing is scrolled, no class is
 * added to an application element, and no application style is touched. A demo
 * that changes the screen it is demonstrating is showing the wrong screen.
 */
(() => {
    if (window.__demo) {
        return;
    }

    const Z = 2147483000;
    const POSES = [
        'welcome', 'thinking', 'pointing', 'excited', 'thumbs-up', 'celebration',
        'applause', 'arms-crossed', 'cheer', 'clipboard', 'flask', 'gear',
        'hard-hat', 'heart', 'laptop', 'presenting', 'question', 'running',
    ];
    const FIRST_POSE = 'welcome';
    const LAST_POSE = 'celebration';
    /** Middle steps are dealt out of a shuffled bag, as the in-app mascot does. */
    const middle = POSES.filter((pose) => pose !== FIRST_POSE && pose !== LAST_POSE);

    let bag = [];
    const nextPose = (position) => {
        if (position === 'first') {
            return FIRST_POSE;
        }

        if (position === 'last') {
            return LAST_POSE;
        }

        if (bag.length === 0) {
            bag = middle.slice().sort(() => Math.random() - 0.5);
        }

        return bag.pop();
    };

    const css = `
    .demo-layer { position: fixed; inset: 0; z-index: ${Z}; pointer-events: none; font-family: Poppins, ui-sans-serif, system-ui, sans-serif; }
    .demo-ring { position: fixed; border-radius: 14px; box-shadow: 0 0 0 4px rgba(0,174,239,.95), 0 18px 48px rgba(0,0,0,.35); transition: all .42s cubic-bezier(.4,0,.2,1); opacity: 0; }
    .demo-ring.on { opacity: 1; }
    /*
     * The dimming is four panels around the element rather than one box-shadow
     * with a 9999px spread. The shadow is the shorter spelling and it is not
     * reliably painted beyond the viewport, which leaves the page undimmed and
     * the highlight meaning nothing — a failure that looks like a styling
     * preference in a still and is invisible until somebody compares two.
     */
    .demo-shade { position: fixed; background: rgba(8,19,33,.60); opacity: 0; transition: opacity .35s ease; }
    .demo-shade.on { opacity: 1; }
    .demo-pop { position: fixed; width: 460px; max-height: 62vh; overflow: hidden; background: #fff; color: #0f172a; border-radius: 18px; padding: 20px 22px; box-shadow: 0 24px 60px rgba(8,19,33,.45); opacity: 0; transform: translateY(10px); transition: opacity .3s ease, transform .3s ease; border-top: 5px solid #00aeef; }
    .demo-pop.on { opacity: 1; transform: translateY(0); }
    .demo-pop .demo-eyebrow { font-size: 11px; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; color: #0a6bb8; margin: 0 0 6px; }
    .demo-pop h3 { margin: 0 0 8px; font-size: 20px; line-height: 1.25; font-weight: 700; color: #082033; }
    .demo-pop p { margin: 0; font-size: 14.5px; line-height: 1.6; color: #334155; }
    .demo-pop .demo-progress { margin-top: 14px; height: 4px; border-radius: 999px; background: #e2e8f0; overflow: hidden; }
    .demo-pop .demo-progress span { display: block; height: 100%; background: linear-gradient(90deg,#00aeef,#0a6bb8); transition: width .4s ease; }
    .demo-mascot { position: fixed; width: 150px; height: 180px; object-fit: contain; opacity: 0; transition: opacity .25s ease, transform .25s ease; transform: translateY(8px); filter: drop-shadow(0 12px 24px rgba(0,0,0,.35)); }
    .demo-mascot.on { opacity: 1; transform: translateY(0); }
    .demo-chip { position: fixed; top: 16px; right: 16px; display: flex; align-items: center; gap: 10px; background: rgba(8,32,51,.92); color: #fff; border-radius: 999px; padding: 8px 16px; font-size: 12px; font-weight: 600; letter-spacing: .04em; box-shadow: 0 10px 30px rgba(0,0,0,.35); opacity: 0; transition: opacity .3s ease; }
    .demo-chip.on { opacity: 1; }
    .demo-chip b { font-weight: 700; color: #7fd8ff; }
    .demo-title { position: fixed; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 18px; background: radial-gradient(120% 120% at 50% 0%, #0a6bb8 0%, #082033 70%); color: #fff; text-align: center; opacity: 0; transition: opacity .5s ease; padding: 48px; }
    .demo-title.on { opacity: 1; }
    .demo-title .demo-kicker { font-size: 12px; letter-spacing: .3em; text-transform: uppercase; color: #7fd8ff; font-weight: 700; }
    .demo-title h1 { margin: 0; font-size: 46px; line-height: 1.12; font-weight: 800; max-width: 18ch; }
    .demo-title p { margin: 0; font-size: 17px; color: #cfe9fb; max-width: 60ch; line-height: 1.6; }
    .demo-title img { width: 190px; height: 228px; object-fit: contain; }
    .demo-cursor { position: fixed; width: 22px; height: 22px; margin: -11px 0 0 -11px; border-radius: 999px; background: rgba(0,174,239,.35); border: 2px solid #00aeef; opacity: 0; transition: left .5s cubic-bezier(.4,0,.2,1), top .5s cubic-bezier(.4,0,.2,1), opacity .2s ease, transform .18s ease; }
    .demo-cursor.on { opacity: 1; }
    .demo-cursor.tap { transform: scale(.55); background: rgba(0,174,239,.7); }
    `;

    const layer = document.createElement('div');
    layer.className = 'demo-layer';
    layer.innerHTML = `
        <style>${css}</style>
        <div class="demo-shade" data-demo="shade-top"></div>
        <div class="demo-shade" data-demo="shade-right"></div>
        <div class="demo-shade" data-demo="shade-bottom"></div>
        <div class="demo-shade" data-demo="shade-left"></div>
        <div class="demo-ring" data-demo="ring"></div>
        <div class="demo-pop" data-demo="pop">
            <p class="demo-eyebrow" data-demo="eyebrow"></p>
            <h3 data-demo="title"></h3>
            <p data-demo="body"></p>
            <div class="demo-progress"><span data-demo="bar"></span></div>
        </div>
        <img class="demo-mascot" data-demo="mascot" alt="" />
        <div class="demo-chip" data-demo="chip"><span data-demo="chip-module"></span><b data-demo="chip-count"></b></div>
        <div class="demo-title" data-demo="titlecard">
            <img data-demo="titlecard-mascot" alt="" />
            <span class="demo-kicker" data-demo="titlecard-kicker"></span>
            <h1 data-demo="titlecard-title"></h1>
            <p data-demo="titlecard-body"></p>
        </div>
        <div class="demo-cursor" data-demo="cursor"></div>
    `;

    const mount = () => {
        if (!layer.isConnected && document.body) {
            document.body.appendChild(layer);
        }
    };

    if (document.body) {
        mount();
    } else {
        document.addEventListener('DOMContentLoaded', mount, { once: true });
    }

    const el = (name) => layer.querySelector(`[data-demo="${name}"]`);
    const on = (name, state) => el(name).classList.toggle('on', state);

    const SHADES = ['shade-top', 'shade-right', 'shade-bottom', 'shade-left'];

    /** Dim everything but `rect`; with no rect, dim the lot. */
    const shade = (rect) => {
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const hole = rect
            ? { top: Math.max(0, rect.top - 6), left: Math.max(0, rect.left - 6), right: Math.min(vw, rect.right + 6), bottom: Math.min(vh, rect.bottom + 6) }
            : { top: 0, left: 0, right: 0, bottom: 0 };

        const box = (name, style) => {
            const node = el(name);

            Object.assign(node.style, { top: `${style.top}px`, left: `${style.left}px`, width: `${Math.max(0, style.width)}px`, height: `${Math.max(0, style.height)}px` });
            node.classList.add('on');
        };

        if (!rect) {
            box('shade-top', { top: 0, left: 0, width: vw, height: vh });
            ['shade-right', 'shade-bottom', 'shade-left'].forEach((name) => {
                el(name).classList.remove('on');
            });

            return;
        }

        box('shade-top', { top: 0, left: 0, width: vw, height: hole.top });
        box('shade-bottom', { top: hole.bottom, left: 0, width: vw, height: vh - hole.bottom });
        box('shade-left', { top: hole.top, left: 0, width: hole.left, height: hole.bottom - hole.top });
        box('shade-right', { top: hole.top, left: hole.right, width: vw - hole.right, height: hole.bottom - hole.top });
    };

    /**
     * Where the popover goes.
     *
     * Beside the element where there is room, and in the middle of the free half
     * of the screen otherwise. The mascot then stands on whichever side of the
     * popover has space, exactly as `mascot.js` places it — a figure drawn over
     * the thing being pointed at is pointing at itself.
     */
    const place = (rect) => {
        const pop = el('pop');
        const mascot = el('mascot');
        const pad = 18;
        const vw = window.innerWidth;
        const vh = window.innerHeight;

        pop.style.visibility = 'hidden';
        pop.style.left = '0px';
        pop.style.top = '0px';
        const box = pop.getBoundingClientRect();

        let top;
        let left;

        if (!rect) {
            top = (vh - box.height) / 2;
            left = (vw - box.width) / 2;
        } else {
            // Below, above, right, left — the first side with room for the
            // whole popover. A popover drawn over the element it is describing
            // is the one arrangement that makes a highlight pointless, so the
            // sides are tried before anything is clamped into place.
            const below = vh - rect.bottom - pad * 2;
            const above = rect.top - pad * 2;
            const right = vw - rect.right - pad * 2;
            const leftRoom = rect.left - pad * 2;

            if (below >= box.height) {
                top = rect.bottom + pad;
                left = rect.left + rect.width / 2 - box.width / 2;
            } else if (above >= box.height) {
                top = rect.top - box.height - pad;
                left = rect.left + rect.width / 2 - box.width / 2;
            } else if (right >= box.width) {
                top = rect.top + rect.height / 2 - box.height / 2;
                left = rect.right + pad;
            } else if (leftRoom >= box.width) {
                top = rect.top + rect.height / 2 - box.height / 2;
                left = rect.left - box.width - pad;
            } else {
                // Nothing fits beside it — the element is most of the screen.
                // Sit in whichever half has more of it free.
                top = below >= above ? vh - box.height - pad : pad;
                left = (vw - box.width) / 2;
            }

            left = Math.min(Math.max(pad, left), vw - box.width - pad);
        }

        top = Math.min(Math.max(pad, top), vh - box.height - pad);
        pop.style.top = `${top}px`;
        pop.style.left = `${left}px`;
        pop.style.visibility = 'visible';

        const roomRight = vw - (left + box.width);
        const onRight = roomRight > 170;
        mascot.style.left = onRight ? `${left + box.width + 12}px` : `${Math.max(8, left - 162)}px`;
        mascot.style.top = `${Math.min(Math.max(8, top + box.height - 180), vh - 188)}px`;
    };

    const api = {
        /** The chip that names the module being shown, top right, for the whole scene. */
        chip(module, index, count) {
            mount();
            el('chip-module').textContent = module;
            el('chip-count').textContent = count ? `${index} / ${count}` : '';
            on('chip', true);
        },

        /** A full-screen card between scenes. */
        async titleCard({ kicker, title, body, pose = 'presenting' }) {
            mount();
            el('titlecard-kicker').textContent = kicker ?? '';
            el('titlecard-title').textContent = title ?? '';
            el('titlecard-body').textContent = body ?? '';
            el('titlecard-mascot').src = `/images/mascot/staff/${pose}.png`;
            on('titlecard', true);
        },

        hideTitleCard() {
            on('titlecard', false);
        },

        /**
         * Draw one step: ring the element if there is one, write the narration,
         * and bring the mascot back in a new pose.
         *
         * `rect` is measured here rather than passed in, so the ring is where the
         * element is at the moment it is drawn — a page that is still settling
         * moves its own boxes, and a ring measured a frame early lands beside
         * the thing it is supposed to be ringing.
         */
        step({ selector, eyebrow, title, body, index, total, position }) {
            mount();

            const target = selector ? document.querySelector(selector) : null;
            const rect = target ? target.getBoundingClientRect() : null;

            el('eyebrow').textContent = eyebrow ?? '';
            el('title').textContent = title ?? '';
            el('body').textContent = body ?? '';
            el('bar').style.width = total ? `${Math.round((index / total) * 100)}%` : '0%';

            if (rect && rect.width > 0 && rect.height > 0) {
                const ring = el('ring');
                ring.style.left = `${rect.left - 6}px`;
                ring.style.top = `${rect.top - 6}px`;
                ring.style.width = `${rect.width + 12}px`;
                ring.style.height = `${rect.height + 12}px`;
                on('ring', true);
                shade(rect);
            } else {
                on('ring', false);
                shade(null);
            }

            place(rect && rect.width > 0 ? rect : null);
            on('pop', true);

            const mascot = el('mascot');
            mascot.src = `/images/mascot/staff/${nextPose(position)}.png`;
            on('mascot', true);

            return Boolean(rect && rect.width > 0);
        },

        /** Take everything down, for a clean still of the page itself. */
        clear() {
            ['ring', 'pop', 'mascot', 'cursor', ...SHADES].forEach((name) => on(name, false));
        },

        /** Move the marker over an element, and flash it where a click lands. */
        async pointAt(selector, { tap = false } = {}) {
            mount();
            const target = document.querySelector(selector);

            if (!target) {
                return false;
            }

            const rect = target.getBoundingClientRect();
            const cursor = el('cursor');
            cursor.style.left = `${rect.left + rect.width / 2}px`;
            cursor.style.top = `${rect.top + rect.height / 2}px`;
            on('cursor', true);

            if (tap) {
                await new Promise((resolve) => setTimeout(resolve, 520));
                cursor.classList.add('tap');
                await new Promise((resolve) => setTimeout(resolve, 200));
                cursor.classList.remove('tap');
            }

            return true;
        },

        hideCursor() {
            on('cursor', false);
        },

        /** Is the element on the page, and drawn? */
        present(selector) {
            const target = document.querySelector(selector);

            if (!target) {
                return false;
            }

            const rect = target.getBoundingClientRect();

            return rect.width > 0 && rect.height > 0;
        },
    };

    window.__demo = api;
})();
