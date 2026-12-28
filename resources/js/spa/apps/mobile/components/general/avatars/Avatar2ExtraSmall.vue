<template>
    <div class="size-2x-small-avatar">
        <div class="size-full rounded-full bg-bg-pr overflow-hidden">
            <img class="size-full object-cover" v-show="isFallback" v-bind:src="$config('user.default_avatar')" alt="Avatar">
            <img v-show="! isFallback" class="size-full object-cover" v-on:error="onError" v-bind:src="avatarSrc || undefined" alt="Avatar">
        </div>
    </div>
</template>

<script>
    import { defineComponent, ref, watch } from 'vue';

    export default defineComponent({
        props: {
            avatarSrc: {
                type: String,
                default: ''
            }
        },
        setup: function(props) {
            const isFallback = ref(!props.avatarSrc);
            watch(() => props.avatarSrc, source => {
                isFallback.value = !source;
            }, { flush: 'sync' });

            return {
                isFallback: isFallback,
                onError: () => {
                    isFallback.value = true;
                }
            }
        }
    });
</script>