<template>
    <component :is="postHash ? 'RouterLink' : 'div'" :to="postHash ? { name: 'publication_index', params: { hash_id: postHash } } : undefined" :aria-label="postHash ? $t('labels.views') : undefined" class="inline-flex items-center gap-1" @click.stop>
        <span class="shrink-0">
            <SvgIcon name="eye" classes="size-4 text-lab-tr"></SvgIcon>
        </span>
        <span class="text-lab-sc text-par-s font-mono">
            {{ counterValue }}
        </span>
    </component>
</template>

<script>
    import { defineComponent } from 'vue';

    export default defineComponent({
        props: {
            postHash: String,
            counterValue: {
                type: [String, Number],
                default: 0
            }
        }
    });
</script>