<template>
    <a
        v-if="isReady"
        class="shared-media-card"
        v-bind:class="{ 'shared-media-card--reel': isReel }"
        v-bind:href="targetUrl"
        target="_blank"
        rel="noreferrer"
    >
        <div class="shared-media-card__media">
            <video
                v-if="videoUrl"
                v-bind:src="videoUrl"
                v-bind:poster="previewUrl || undefined"
                preload="metadata"
                controls
                playsinline
            ></video>
            <img v-else-if="previewUrl" v-bind:src="previewUrl" v-bind:alt="title" loading="lazy">
            <div v-else class="shared-media-card__fallback">
                <span aria-hidden="true">▶</span>
            </div>
            <span v-if="!videoUrl" class="shared-media-card__play" aria-hidden="true">
                ▶
            </span>
        </div>
        <div class="shared-media-card__meta">
            <div class="flex min-w-0 items-center gap-2">
                <img v-if="creator.avatar_url" class="size-7 shrink-0 rounded-full object-cover" v-bind:src="creator.avatar_url" alt="">
                <span class="truncate text-par-m font-medium">{{ creator.name || creator.username || 'Shared media' }}</span>
            </div>
            <p v-if="title" class="mt-1 line-clamp-2 text-par-s text-lab-sc">{{ title }}</p>
        </div>
    </a>
</template>

<script>
    import { computed, defineComponent } from 'vue';

    export default defineComponent({
        props: {
            snapshot: {
                type: Object,
                required: true,
            },
        },
        setup(props) {
            const metadata = computed(() => props.snapshot?.metadata || {});
            const creator = computed(() => metadata.value.creator || metadata.value.author || metadata.value.seller || {});

            return {
                creator: creator,
                isReel: computed(() => ['reel', 'ig_reel'].includes(String(metadata.value.media_kind || metadata.value.entity || '').toLowerCase())),
                isReady: computed(() => Boolean(
                    metadata.value.entity === 'shared_media'
                    || ['post', 'reel', 'ig_post', 'ig_reel'].includes(String(metadata.value.media_kind || metadata.value.entity || '').toLowerCase())
                    || (metadata.value.platform === 'instagram' && Boolean(metadata.value.media_kind || metadata.value.entity))
                )),
                previewUrl: computed(() => metadata.value.preview_image_url || metadata.value.preview_image_base64 || metadata.value.thumbnail_url || metadata.value.image_url || ''),
                videoUrl: computed(() => metadata.value.video_url || metadata.value.media_url || ''),
                targetUrl: computed(() => props.snapshot?.url || metadata.value.target_url || '#'),
                title: computed(() => metadata.value.title || props.snapshot?.title || ''),
            };
        },
    });
</script>

<style scoped>
    .shared-media-card {
        display: block;
        width: min(100%, 20rem);
        overflow: hidden;
        border: 1px solid var(--color-bord-pr, rgba(127, 127, 127, 0.18));
        border-radius: 0.75rem;
        background: var(--color-bg-pr, #fff);
        color: var(--color-lab-pr, #111827);
    }

    .shared-media-card--reel {
        width: min(100%, 17rem);
    }

    .shared-media-card__media {
        position: relative;
        overflow: hidden;
        aspect-ratio: 4 / 3;
        background: #111;
    }

    .shared-media-card--reel .shared-media-card__media {
        aspect-ratio: 9 / 16;
    }

    .shared-media-card__media img,
    .shared-media-card__media video {
        display: block;
        width: 100%;
        height: 100%;
        object-fit: cover;
    }

    .shared-media-card__fallback {
        display: grid;
        width: 100%;
        height: 100%;
        place-items: center;
        color: #fff;
    }

    .shared-media-card__play {
        position: absolute;
        top: 50%;
        left: 50%;
        display: grid;
        width: 3rem;
        height: 3rem;
        place-items: center;
        border-radius: 999px;
        background: rgba(0, 0, 0, 0.48);
        color: #fff;
        transform: translate(-50%, -50%);
    }

    .shared-media-card__meta {
        padding: 0.75rem;
    }
</style>
