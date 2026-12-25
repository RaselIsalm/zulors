import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';

const readComponent = async (relativePath) => {
    const source = await readFile(new URL(relativePath, import.meta.url), 'utf8');
    return parse(source).descriptor;
};

test('mobile Marketplace and Jobs always expose the shared plus menu', async () => {
    for(const [path, kind] of [
        ['../../resources/js/spa/apps/mobile/views/marketplace/MarketplaceIndex.vue', 'market'],
        ['../../resources/js/spa/apps/mobile/views/jobs/JobsIndex.vue', 'job'],
    ]) {
        const component = await readComponent(path);
        assert.match(component.template.content, new RegExp(`<CommerceHeaderActions kind="${kind}"`));
        assert.doesNotMatch(component.template.content, /CommerceHeaderActions v-if=/);
    }
});

test('the mobile plus menu keeps bookmarks available and gates only create actions', async () => {
    const component = await readComponent('../../resources/js/spa/apps/mobile/components/layout/CommerceHeaderActions.vue');

    assert.match(component.template.content, /iconName="plus"/);
    assert.match(component.template.content, /v-if="\$config\('features\.business_accounts\.enabled'\)"/);
    assert.match(component.template.content, /v-bind:to="\{ name: savedRoute \}"/);
    assert.match(component.script.content, /'saved_jobs' : 'saved_products'/);
    assert.match(component.script.content, /bookmarksTitleKey: computed\(\(\) => `\$\{props\.kind\}\.nav_menu\.bookmarks\.title`\)/);
});

test('mobile product and job bookmark routes render the matching saved items', async () => {
    const router = await readFile(new URL('../../resources/js/spa/apps/mobile/router/index.js', import.meta.url), 'utf8');
    const component = await readComponent('../../resources/js/spa/apps/mobile/views/bookmarks/CommerceBookmarks.vue');

    assert.match(router, /path: '\/saved\/products'[\s\S]*?name: 'saved_products'/);
    assert.match(router, /path: '\/saved\/jobs'[\s\S]*?name: 'saved_jobs'/);
    assert.match(component.script.content, /type: isJobs\.value \? 'jobs' : 'products'/);
    assert.match(component.template.content, /columns-2/);
    assert.match(component.template.content, /jobs_show/);
    assert.match(component.template.content, /marketplace_show/);
});
