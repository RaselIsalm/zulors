import fs from 'node:fs';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import postcss from 'postcss';
import { transform } from 'lightningcss';
import { flattenCssLayers } from './flatten-css-layers.mjs';

const dir = 'android/LocalAndroidPreview/build/packaged-web';
const defaults = JSON.parse(fs.readFileSync('android/LocalAndroidPreview/build/shell-defaults.json', 'utf8'));
const manifest = JSON.parse(fs.readFileSync(`${dir}/manifest.json`, 'utf8'));
const prefix = '/__zulors_app__/';
// Match the website's legacy stylesheet conversion for older Android providers.
for (const entry of ['resources/css/spa/apps/mobile/main.css', 'resources/css/spa/apps/mobile/dark/main.css']) {
    const file = `${dir}/${manifest[entry].file}`;
    const flattened = flattenCssLayers(fs.readFileSync(file, 'utf8'), file);
    const defaults = postcss.rule({ selector: '*, ::before, ::after' });
    flattened.walkAtRules('property', rule => {
        if (!rule.params.startsWith('--tw-')) return;
        const initial = rule.nodes.find(node => node.prop === 'initial-value');
        if (initial) defaults.append({ prop: rule.params, value: initial.value });
    });
    if (defaults.nodes.length) flattened.prepend(defaults);
    fs.writeFileSync(file, transform({ filename: file, code: Buffer.from(flattened.toString()), targets: { chrome: 80 << 16 }, minify: true }).code);
}

fs.mkdirSync(`${dir}/static`, { recursive: true });
for (const name of ['light.png', 'dark.png']) fs.copyFileSync(`public/assets/logos/${name}`, `${dir}/static/${name}`);
fs.copyFileSync('resources/fonts/grand-hotel/GrandHotel-Regular.ttf', `${dir}/static/GrandHotel-Regular.ttf`);
fs.copyFileSync('resources/fonts/grand-hotel/OFL.txt', `${dir}/static/GrandHotel-OFL.txt`);
// No per-user export, CSRF/session cookie or server credential belongs in the APK.
if (Object.keys(defaults).some(k => !['schema', 'embeds'].includes(k))) throw new Error('Unexpected shell default field');
const json = JSON.stringify(defaults).replaceAll('<', '\\u003c');
const entry = manifest['resources/js/spa/apps/mobile/bootstrap/packaged.js'];
const css = key => prefix + manifest[key].file;
const light = css('resources/css/spa/apps/mobile/main.css');
const dark = css('resources/css/spa/apps/mobile/dark/main.css');
const fonts = css('resources/fonts/stylesheet.css');
const html = `<!doctype html><html lang="en" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no,viewport-fit=cover,interactive-widget=resizes-content"><meta name="color-scheme" content="light dark"><title>Zulors</title>
<link rel="stylesheet" href="${fonts}"><link id="shell-theme" rel="stylesheet" href="${light}">
<style>@font-face{font-family:'Grand Hotel';src:url('${prefix}static/GrandHotel-Regular.ttf') format('truetype');font-display:swap}html,body{margin:0;min-height:100%;width:100%;overflow-x:hidden}#zulors-mobile-app{min-height:100dvh}.zulors-boot-shell{min-height:100dvh;display:flex;align-items:center;justify-content:center}.zulors-boot-logo{width:64px;height:64px;object-fit:contain}</style>
</head><body data-theme="light"><div id="zulors-mobile-app"></div>
<script>window.__zulorsPackagedDefaults=${json};try{var s=JSON.parse(localStorage.getItem('zulors.android.shell.v1')||'null');var t=s&&s.embeds&&s.embeds.theme;if(t==='dark'){document.documentElement.dataset.theme='dark';document.body.dataset.theme='dark';document.getElementById('shell-theme').href=${JSON.stringify(dark)};}window.__zulorsPackagedTheme={light:${JSON.stringify(light)},dark:${JSON.stringify(dark)}};}catch(e){}window.__zulorsPackagedDefaults.embeds.assets.logos.url='${prefix}static/'+(document.documentElement.dataset.theme==='dark'?'dark.png':'light.png');</script>
<script type="module" src="${prefix}${entry.file}"></script></body></html>`;
fs.writeFileSync(`${dir}/index.html`, html);
// Include every emitted dynamic route and its dependencies, not only Home.
const files = [];
const walk = root => { for (const name of fs.readdirSync(root)) { const p=path.join(root,name); if(fs.statSync(p).isDirectory()) walk(p); else files.push(path.relative(dir,p)); } };
walk(dir);
fs.writeFileSync(`${dir}/files.json`, JSON.stringify(files));
const visited = new Set(); let raw=0, gzip=0;
function dependency(key) { if(visited.has(key)) return; visited.add(key); const e=manifest[key]; if(!e)throw new Error('Missing manifest entry '+key); if(e.file.endsWith('.js')){const b=fs.readFileSync(`${dir}/${e.file}`);raw+=b.length;gzip+=gzipSync(b).length;} for(const k of e.imports||[]) dependency(k); }
dependency('resources/js/spa/apps/mobile/bootstrap/packaged.js');
dependency('resources/js/spa/apps/mobile/bootstrap/application.js');
// Keep a hard startup budget while accommodating the current 206 KB initial
// graph (feed telemetry, engagement and session handling are loaded at boot).
const budgetGzipBytes = 210000;
const budget={schema:1,initial_js_bytes:raw,initial_js_gzip_bytes:gzip,budget_gzip_bytes:budgetGzipBytes,passes:gzip<=budgetGzipBytes,files:files.length};
fs.writeFileSync(`${dir}/budget.json`,JSON.stringify(budget,null,2));console.log(JSON.stringify(budget));
if(!budget.passes) { console.error('Initial JS exceeds 210 KB gzip budget'); if (!process.argv.includes('--report-only')) process.exitCode=1; }
