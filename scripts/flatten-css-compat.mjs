import fs from 'node:fs/promises';
import path from 'node:path';
import { createHash } from 'node:crypto';
import postcss from 'postcss';
import cascadeLayers from '@csstools/postcss-cascade-layers';
import { transform } from 'lightningcss';

const buildDirectory = path.resolve('public/build');
const manifest = JSON.parse(await fs.readFile(path.join(buildDirectory, 'manifest.json'), 'utf8'));
const stylesheets = Object.fromEntries(
    Object.entries(manifest)
        .filter(([entry, asset]) => entry.startsWith('resources/css/') && asset.file.endsWith('.css'))
        .map(([entry, asset]) => [entry, asset.file])
);

for (const name of ['desktop-auth-dark.css', 'admin-main-dark.css']) {
    stylesheets['assets/' + name] = 'assets/' + name;
}

const legacyManifest = {};
for (const [entry, asset] of Object.entries(stylesheets)) {
    const source = await fs.readFile(path.join(buildDirectory, asset), 'utf8');
    const flattened = await postcss([cascadeLayers()]).process(source, { from: asset });
    // Old Chromium ignores @property registrations. Preserve Tailwind's
    // initial transform, border and shadow values on each element.
    const defaults = postcss.rule({ selector: '*, ::before, ::after' });
    flattened.root.walkAtRules('property', rule => {
        if (! rule.params.startsWith('--tw-')) return;
        const initial = rule.nodes.find(node => node.prop === 'initial-value');
        if (initial) defaults.append({ prop: rule.params, value: initial.value });
    });
    if (defaults.nodes.length) flattened.root.prepend(defaults);

    const result = transform({
        filename: asset,
        code: Buffer.from(flattened.root.toString()),
        targets: { chrome: 80 << 16 },
        minify: true,
    });
    const hash = createHash('sha256').update(result.code).digest('hex').slice(0, 16);
    const legacyAsset = 'assets/legacy-' + hash + '.css';
    await fs.writeFile(path.join(buildDirectory, legacyAsset), result.code);
    legacyManifest[entry] = legacyAsset;
}

await fs.writeFile(path.join(buildDirectory, 'legacy-css.json'), JSON.stringify(legacyManifest, null, 2));
console.log('Generated legacy WebView stylesheets for ' + Object.keys(legacyManifest).length + ' entries.');
