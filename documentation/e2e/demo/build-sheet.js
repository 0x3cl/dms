import { readdir, readFile, writeFile, mkdir } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

/**
 * Turn what the run produced into something somebody can stand in front of.
 *
 * Three outputs, from the one transcript the film wrote:
 *
 * - `index.html` — the deck. Every scene, every still, with the narration
 *   beside it and the clip embedded, so the whole demo is one file to open and
 *   one folder to send.
 * - `script.md` — the same words as plain text, for whoever is presenting and
 *   would rather say them than play them.
 *
 * It reads the transcript and the directory, and knows nothing about DocTrack.
 * A scene added to the tutorials appears here without this file changing.
 */
const OUTPUT = fileURLToPath(new URL('./output/', import.meta.url));
const STILLS = join(OUTPUT, 'stills');
const FILM = join(OUTPUT, 'film');
const TRANSCRIPT = join(OUTPUT, 'script', 'transcript.json');

const escape = (text) => String(text ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const main = async () => {
    if (!existsSync(TRANSCRIPT)) {
        throw new Error(`No transcript at ${TRANSCRIPT}. Run the demo first: npm run demo`);
    }

    const transcript = JSON.parse(await readFile(TRANSCRIPT, 'utf8'));
    const sceneDirs = (await readdir(STILLS, { withFileTypes: true }))
        .filter((entry) => entry.isDirectory())
        .map((entry) => entry.name)
        .sort();
    const clips = existsSync(FILM) ? (await readdir(FILM)).filter((name) => name.endsWith('.webm')).sort() : [];

    const scenes = [];

    for (const dir of sceneDirs) {
        const number = dir.slice(0, 2);
        const key = dir.slice(3);
        const entry = transcript.find((each) => each.tour === key) ?? { label: key, module: '', steps: [] };
        const frames = (await readdir(join(STILLS, dir))).filter((name) => name.endsWith('.png')).sort();

        scenes.push({
            number,
            key,
            dir,
            frames,
            clip: clips.find((name) => name.startsWith(`${number}-`)) ?? null,
            ...entry,
        });
    }

    const html = `<!DOCTYPE html>
<html lang="en" class="">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>DocTrack — feature demo</title>
<style>
:root { color-scheme: light; }
* { box-sizing: border-box; }
body { margin: 0; font-family: Poppins, ui-sans-serif, system-ui, sans-serif; background: #f1f5f9; color: #0f172a; }
header { background: linear-gradient(135deg, #0a6bb8, #082033); color: #fff; padding: 56px 40px; }
header h1 { margin: 0 0 10px; font-size: 40px; font-weight: 800; letter-spacing: -.01em; }
header p { margin: 0; max-width: 72ch; color: #cfe9fb; line-height: 1.65; font-size: 15px; }
nav { position: sticky; top: 0; z-index: 10; display: flex; gap: 8px; overflow-x: auto; background: rgba(255,255,255,.94); backdrop-filter: blur(8px); border-bottom: 1px solid #e2e8f0; padding: 12px 40px; }
nav a { white-space: nowrap; text-decoration: none; font-size: 12px; font-weight: 700; color: #0a6bb8; background: #e0f2fe; border-radius: 999px; padding: 6px 12px; }
main { padding: 40px; display: grid; gap: 40px; max-width: 1400px; margin: 0 auto; }
section { background: #fff; border-radius: 20px; box-shadow: 0 10px 30px rgba(15,23,42,.07); overflow: hidden; }
.head { padding: 24px 28px; border-bottom: 1px solid #e2e8f0; display: flex; align-items: baseline; gap: 14px; flex-wrap: wrap; }
.head .no { font-size: 12px; font-weight: 800; letter-spacing: .18em; color: #0a6bb8; }
.head h2 { margin: 0; font-size: 24px; font-weight: 700; }
.head .module { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .12em; color: #64748b; }
.head .hint { width: 100%; margin: 0; color: #475569; font-size: 14px; }
video { width: 100%; display: block; background: #0f172a; }
.frames { display: grid; grid-template-columns: repeat(auto-fill, minmax(420px, 1fr)); gap: 20px; padding: 24px 28px 28px; }
figure { margin: 0; border: 1px solid #e2e8f0; border-radius: 14px; overflow: hidden; background: #f8fafc; }
figure img { width: 100%; display: block; }
figcaption { padding: 14px 16px; }
figcaption strong { display: block; font-size: 14px; margin-bottom: 4px; }
figcaption span { font-size: 13px; line-height: 1.6; color: #475569; }
footer { padding: 32px 40px 64px; color: #64748b; font-size: 13px; text-align: center; }
</style>
</head>
<body>
<header>
<h1>DocTrack — feature demo</h1>
<p>Filmed from the application itself. Every scene below is one of the guided tours a person can start from the lightbulb in DocTrack's header, walked through the same screens and narrated with the same words — so this deck cannot describe a feature the application does not have.</p>
</header>
<nav>
${scenes.map((scene) => `<a href="#${escape(scene.key)}">${escape(scene.number)} · ${escape(scene.label)}</a>`).join('\n')}
</nav>
<main>
${scenes.map((scene) => `<section id="${escape(scene.key)}">
<div class="head">
<span class="no">${escape(scene.number)}</span>
<h2>${escape(scene.label)}</h2>
<span class="module">${escape(scene.module)}</span>
${scene.hint ? `<p class="hint">${escape(scene.hint)}</p>` : ''}
</div>
${scene.clip ? `<video controls preload="none" src="film/${escape(scene.clip)}"></video>` : ''}
<div class="frames">
${scene.frames.map((frame, index) => {
        const step = scene.steps[index - 1];

        return `<figure>
<img loading="lazy" src="stills/${escape(scene.dir)}/${escape(frame)}" alt="${escape(step?.title ?? scene.label)}" />
<figcaption><strong>${escape(step?.title ?? (index === 0 ? scene.label : 'The screen'))}</strong><span>${escape(step?.body ?? '')}</span></figcaption>
</figure>`;
    }).join('\n')}
</div>
</section>`).join('\n')}
</main>
<footer>Generated from <code>resources/js/tutorials/</code> by <code>npm run demo</code>.</footer>
</body>
</html>
`;

    const markdown = [
        '# DocTrack — demo script',
        '',
        'The narration, scene by scene. Every line is a tutorial step in `resources/js/tutorials/`;',
        'reword it there and this file is reworded by the next run.',
        '',
        ...scenes.flatMap((scene) => [
            `## ${scene.number} · ${scene.label}`,
            '',
            scene.module ? `**${scene.module}**${scene.hint ? ` — ${scene.hint}` : ''}` : '',
            '',
            ...scene.steps.flatMap((step) => [`### ${step.title}`, '', step.body, '']),
        ]),
    ].join('\n');

    await mkdir(OUTPUT, { recursive: true });
    await writeFile(join(OUTPUT, 'index.html'), html, 'utf8');
    await writeFile(join(OUTPUT, 'script.md'), markdown, 'utf8');

    const steps = scenes.reduce((sum, scene) => sum + scene.steps.length, 0);

    process.stdout.write(`${scenes.length} scenes, ${steps} narrated steps, ${clips.length} clips.\n`);
    process.stdout.write(`Open ${join(OUTPUT, 'index.html')}\n`);
};

await main();
