<template>
    <svg class="svg-icon" v-bind:class="classes" v-html="iconCode" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"></svg>
</template>

<script>
    import { defineComponent, computed, shallowRef, watchEffect } from 'vue';
    import { criticalIcons } from '@/assets/icons/critical.js';
    let fullIconsPromise;
    const loadFullIcons = () => fullIconsPromise ||= import('@/assets/icons/index.js').then(module => module.UIIconsMap).catch(error => { fullIconsPromise = null; throw error; });

    export default defineComponent({
        props: {
            classes: {
                default: 'size-full',
                type: String
            },
            type: {
                default: 'solid',
                type: String
            },
            name: {
                default: '',
                type: String
            }
        },
        setup: function(props) {
            const fullIcons = shallowRef(null);
            let generation = 0;
            watchEffect(() => {
                const current = ++generation;
                if (criticalIcons[props.type]?.[props.name] || fullIcons.value?.[props.type]?.[props.name]) return;
                loadFullIcons().then(icons => { if (current === generation) fullIcons.value = icons; }).catch(() => {});
            });
            const iconCode = computed(() => criticalIcons[props.type]?.[props.name] ?? fullIcons.value?.[props.type]?.[props.name] ?? '');

            return {
                iconCode: iconCode
            };
        }
    });
</script>