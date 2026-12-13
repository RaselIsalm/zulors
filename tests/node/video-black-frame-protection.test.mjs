import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { parse } from '@vue/compiler-sfc';

for(const platform of ['mobile', 'desktop']) {
    test(`${platform} Messenger circle video keeps its thumbnail until a decoded frame`, async () => {
        const component = parse((await readFile(new URL('../../resources/js/spa/kernel/vue/components/players/CircleVideoPlayer.vue', import.meta.url))).toString()).descriptor;

        assert.match(component.template.content, /thumbnailUrl && ! state\.hasVisualFrame/);
        assert.match(component.template.content, /state\.hasVisualFrame \? 'relative z-0 block w-full h-auto opacity-100'/);
        assert.match(component.script.content, /revealAfterDecodedFrame\(videoPlayerRef\.value/);
        assert.match(component.script.content, /loadeddata.*revealVideoFrame/s);
        assert.doesNotMatch(component.template.content, /! state\.isLoaded.*bg-black\/50/);
    });

    test(`${platform} Reel keeps poster until a decoded frame is composited`, async () => {
        const path = `../../resources/js/spa/apps/${platform}/components/reels/ReelVideoPlayer.vue`;
        const component = parse((await readFile(new URL(path, import.meta.url))).toString()).descriptor;

        assert.match(component.script.content, /revealAfterDecodedFrame\(videoPlayerRef\.value/);
        assert.doesNotMatch(component.script.content, /const handleLoadedData = \(\) => \{[\s\S]{0,100}state\.hasVisualFrame = true/);
        assert.match(component.template.content, /v-if="showPosterCover"/);
    });

    test(`${platform} feed retains the last visual frame while a segment stalls`, async () => {
        const path = `../../resources/js/spa/apps/${platform}/components/players/video/VideoPlayer.vue`;
        const component = parse((await readFile(new URL(path, import.meta.url))).toString()).descriptor;
        const waitingHandler = component.script.content.match(/const handleVideoWaiting = \(\) => \{([\s\S]*?)\n\s*\};/)?.[1] || '';

        assert.doesNotMatch(waitingHandler, /hasVisualFrame\s*=\s*false/);
        assert.match(component.template.content, /v-if="thumbnailUrl && !state\.hasVisualFrame"/);
        assert.match(component.template.content, /state\.hasVisualFrame \? 'relative z-0 opacity-100'/);
    });

    test(`${platform} Story uses a poster backdrop and waits for a decoded frame`, async () => {
        const path = `../../resources/js/spa/apps/${platform}/views/stories/parts/media/StoryVideo.vue`;
        const component = parse((await readFile(new URL(path, import.meta.url))).toString()).descriptor;

        assert.match(component.template.content, /class="story-media-backdrop"/);
        assert.doesNotMatch(component.template.content, /<video[\s\S]*?story-media-backdrop/);
        assert.match(component.script.content, /revealAfterDecodedFrame\(storyVideo\.value/);
        assert.match(component.script.content, /hasVisualFrame\.value = true/);
        assert.match(component.template.content, /!hasVisualFrame/);
        assert.match(component.script.content, /zulors:app-pause/);
        assert.match(component.script.content, /zulors:app-resume/);
    });

    test(`${platform} ad video waits for viewport and a decoded frame`, async () => {
        const componentName = platform === 'mobile' ? 'AdCard.vue' : 'AdGridItem.vue';
        const path = `../../resources/js/spa/apps/${platform}/components/ads/${componentName}`;
        const component = parse((await readFile(new URL(path, import.meta.url))).toString()).descriptor;

        const sidebar = parse((await readFile(new URL('../../resources/js/spa/kernel/vue/components/ads/SponsoredSidebarCard.vue', import.meta.url))).toString()).descriptor;
        const sequence = parse((await readFile(new URL('../../resources/js/spa/kernel/vue/components/ads/AdMediaSequence.vue', import.meta.url))).toString()).descriptor;

        assert.match(component.template.content, /<SponsoredSidebarCard/);
        assert.match(sidebar.template.content, /<AdMediaSequence/);
        assert.doesNotMatch(sequence.template.content, /autoplay/);
        assert.match(sequence.template.content, /item\.thumbnail_url && !hasVisualFrame/);
        assert.match(sequence.scriptSetup.content, /new IntersectionObserver/);
        assert.match(sequence.scriptSetup.content, /enabled\.value && !paused\.value/);
        assert.match(sequence.scriptSetup.content, /revealAfterDecodedFrame\(video\.value/);
        assert.match(sequence.scriptSetup.content, /media:pause-all/);
    });
}
