#!/usr/bin/env node
/**
 * Dev-only UI capture via the Chrome DevTools Protocol (no npm packages; Node >= 22).
 *
 * Unlike `chrome --screenshot`, this uses real device emulation, so a 360 px phone really lays
 * out at 360 px. For each page × viewport × color scheme it writes a PNG and reports layout
 * problems (horizontal overflow, elements wider than the viewport).
 *
 *   node tools/ui/screenshots.mjs --base http://127.0.0.1:8090 --out storage/test-output/ui \
 *        --cookie hb_session=abc --page home=/tr --page dashboard=/yonetim/ [--schemes light,dark]
 *
 * Prints a JSON report on stdout. Chrome path: HB_CHROME_PATH or the usual macOS/Linux locations.
 */
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const args = process.argv.slice(2);
const opt = (name, fallback = null) => {
    const i = args.indexOf(`--${name}`);
    return i >= 0 ? args[i + 1] : fallback;
};
const many = (name) => args.flatMap((a, i) => (a === `--${name}` ? [args[i + 1]] : []));

const base = opt('base', 'http://127.0.0.1:8090').replace(/\/$/, '');
const out = opt('out', 'storage/test-output/ui');
const schemes = (opt('schemes', 'light,dark') || 'light').split(',');
const fullPages = (opt('full', '') || '').split(',').filter(Boolean);
const cookies = many('cookie').map((c) => {
    const [name, ...rest] = c.split('=');
    return { name, value: rest.join('=') };
});
const pages = many('page').map((p) => {
    const [name, ...rest] = p.split('=');
    // "name=/path|selector|selector": after loading, click each selector that is visible (e.g. open a menu).
    const [path, ...clicks] = rest.join('=').split('|');
    return { name, path, clicks };
});
const viewports = [
    { name: 'desktop', width: 1440, height: 900, mobile: false, scale: 1 },
    { name: 'mobile', width: 360, height: 780, mobile: true, scale: 2 },
];

const chromeCandidates = [
    process.env.HB_CHROME_PATH,
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Chromium.app/Contents/MacOS/Chromium',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
].filter(Boolean);
const chrome = chromeCandidates.find((p) => existsSync(p));
if (!chrome) {
    console.error('Chrome not found (set HB_CHROME_PATH).');
    process.exit(2);
}

mkdirSync(out, { recursive: true });
const profile = mkdtempSync(join(tmpdir(), 'hb-cdp-'));
const proc = spawn(chrome, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--remote-debugging-port=0', `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore' });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let port = null;
for (let i = 0; i < 100 && !port; i++) {
    await sleep(100);
    const f = join(profile, 'DevToolsActivePort');
    if (existsSync(f)) {
        port = readFileSync(f, 'utf8').split('\n')[0].trim();
    }
}
if (!port) {
    proc.kill();
    console.error('Chrome did not start.');
    process.exit(2);
}

const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
const pageTarget = targets.find((t) => t.type === 'page');
const ws = new WebSocket(pageTarget.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r, { once: true }));

let seq = 0;
const pending = new Map();
const listeners = [];
ws.addEventListener('message', (ev) => {
    const msg = JSON.parse(ev.data);
    if (msg.id && pending.has(msg.id)) {
        const { resolve, reject } = pending.get(msg.id);
        pending.delete(msg.id);
        msg.error ? reject(new Error(msg.error.message)) : resolve(msg.result);
    } else if (msg.method) {
        listeners.forEach((l) => l(msg));
    }
});
const send = (method, params = {}) => new Promise((resolve, reject) => {
    const id = ++seq;
    pending.set(id, { resolve, reject });
    ws.send(JSON.stringify({ id, method, params }));
});
const waitLoad = () => new Promise((resolve) => {
    const timer = setTimeout(resolve, 8000);
    listeners.push(function onEv(m) {
        if (m.method === 'Page.loadEventFired') {
            clearTimeout(timer);
            listeners.splice(listeners.indexOf(onEv), 1);
            resolve();
        }
    });
});

await send('Page.enable');
await send('Network.enable');
const origin = new URL(base);
for (const c of cookies) {
    await send('Network.setCookie', { name: c.name, value: c.value, domain: origin.hostname, path: '/', httpOnly: true });
}

const report = [];
for (const vp of viewports) {
    await send('Emulation.setDeviceMetricsOverride', { width: vp.width, height: vp.height, deviceScaleFactor: vp.scale, mobile: vp.mobile });
    await send('Emulation.setTouchEmulationEnabled', { enabled: vp.mobile });
    let themeScript = null;
    for (const scheme of schemes) {
        await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: scheme }] });
        // The admin panel ignores the OS scheme (dark unless the user picked light): set its stored choice too.
        if (themeScript) {
            await send('Page.removeScriptToEvaluateOnNewDocument', { identifier: themeScript });
        }
        ({ identifier: themeScript } = await send('Page.addScriptToEvaluateOnNewDocument', {
            source: `try { localStorage.setItem('hb_admin_theme', ${JSON.stringify(scheme)}); } catch (e) {}`,
        }));
        for (const page of pages) {
            const loaded = waitLoad();
            await send('Page.navigate', { url: base + page.path });
            await loaded;
            await sleep(250);
            for (const sel of page.clicks) {
                await send('Runtime.evaluate', {
                    expression: `(() => { const el = document.querySelector(${JSON.stringify(sel)}); if (el && el.offsetParent !== null) el.click(); })()`,
                });
                await sleep(250);
            }
            const { result } = await send('Runtime.evaluate', {
                returnByValue: true,
                expression: `(() => {
                    const vw = document.documentElement.clientWidth;
                    const wide = [...document.querySelectorAll('body *')]
                        .filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.right > vw + 1; })
                        .slice(0, 6)
                        .map((e) => e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + (typeof e.className === 'string' && e.className ? '.' + e.className.trim().split(/\\s+/).join('.') : '') + ' right=' + Math.round(e.getBoundingClientRect().right));
                    const small = [...document.querySelectorAll('a, button, input, select, textarea')]
                        .filter((e) => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && (r.height < 24 || r.width < 24); }).length;
                    return { title: document.title, status: document.body ? 'ok' : 'empty', viewport: vw, scrollWidth: document.documentElement.scrollWidth, overflow: document.documentElement.scrollWidth > vw + 1, wide, smallTapTargets: small };
                })()`,
            });
            const file = `${page.name}-${vp.name}-${scheme}.png`;
            let shotParams = { format: 'png', captureBeyondViewport: false };
            if (fullPages.includes(page.name)) {
                const m = await send('Page.getLayoutMetrics');
                const h = Math.min(Math.ceil(m.cssContentSize.height), 12000);
                shotParams = { format: 'png', captureBeyondViewport: true, clip: { x: 0, y: 0, width: vp.width, height: h, scale: 1 } };
            }
            const shot = await send('Page.captureScreenshot', shotParams);
            writeFileSync(join(out, file), Buffer.from(shot.data, 'base64'));
            report.push({ page: page.name, path: page.path, viewport: vp.name, scheme, file: join(out, file), ...result.value });
        }
    }
}

ws.close();
proc.kill();
await sleep(200);
rmSync(profile, { recursive: true, force: true });
console.log(JSON.stringify({ ok: true, shots: report }, null, 2));
