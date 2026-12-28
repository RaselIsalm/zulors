<template>
    <div v-if="showSoundbar" class="shadow-xs">
        <SoundbarPlayer></SoundbarPlayer>
    </div>
</template>

<script>
    import { defineComponent, computed, defineAsyncComponent } from 'vue';
    import { useAudioStore } from '@M/store/audio/audio.store.js';

    const SoundbarPlayer = defineAsyncComponent(() => import('@M/components/soundbar/SoundbarPlayer.vue'));

    export default defineComponent({
        setup: function(props) {
            const audioStore = useAudioStore();

            return {
                showSoundbar: computed(() => {
                    return audioStore.audioData !== null;
                })
            };
        },
        components: {
            SoundbarPlayer: SoundbarPlayer
        }
    });
</script>