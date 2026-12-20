import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const root = new URL('../../', import.meta.url);
const read = path => readFileSync(new URL(path, root), 'utf8');
const preview = read('resources/js/spa/apps/mobile/views/editors/stories/StoryPreview.vue');
const store = read('resources/js/spa/apps/mobile/store/stories/editor.store.js');
const uploader = read('resources/js/spa/apps/mobile/views/editors/stories/StoryFileUploader.vue');
const directUpload = read('resources/js/spa/kernel/services/media/r2-direct-video-upload.js');

test('mobile Story accepts a publish tap during upload and waits for the same transfer', () => {
	assert.match(preview, /v-bind:disabled="! media \|\| isPublishing"/);
	assert.match(preview, /Publish after upload/);
	assert.match(store, /const activeUpload = activeStoryUploads\.get\(this\);\s*if\(activeUpload\) await activeUpload;/);
	assert.match(store, /activeStoryUploads\.set\(this, upload\)/);
	assert.match(store, /performMediaUpload: async function/);
	assert.match(uploader, /if\(! storiesEditorStore\.isPublishing\) toastError\(error\.message\)/);
});

test('Story upload errors identify the failed create, transfer, or finalization stage', () => {
	assert.match(directUpload, /let stage = 'creating the upload session'/);
	assert.match(directUpload, /stage = 'transferring video to storage'/);
	assert.match(directUpload, /stage = 'finalizing the video upload'/);
	assert.match(directUpload, /Story upload failed while \$\{stage\} \(\$\{detail\}\)/);
});

test('the Android story uses the native picker and keeps the selected local preview during transfer', () => {
	assert.match(uploader, /publicationManager\.pick\('story', 'media'\)/);
	assert.match(uploader, /handleMediaUpload\(await materializeNativePreviewFile\(files\[0\]\)\)/);
	assert.match(store, /onCreated: upload => \{[\s\S]*?source_url: this\.storyMediaObjectUrl,[\s\S]*?preview_url: this\.storyMediaObjectUrl,[\s\S]*?is_local_preview: true/);
});
