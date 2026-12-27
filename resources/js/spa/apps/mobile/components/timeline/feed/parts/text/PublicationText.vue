<template>
    <div class="markdown-text">
        <div ref="publicationTextHolder" v-bind:data-zulors-content-ready="textReady ? 'true' : 'false'" v-bind:class="[!state.textExpanded ? 'line-clamp-[12]' : '']" class="leading-5 text-lab-pr2 text-par-m font-normal publication-text break-words" v-html="markdownRenderer()"></div>
        <div v-if="state.textOverflow" class="block opacity-90">
            <button v-on:click="state.textExpanded = !state.textExpanded" class="text-par-s text-brand-900 underline outline-hidden font-light">
                {{ state.textExpanded ? $t('labels.show_less') : $t('labels.show_more') }}
            </button>
        </div>
    </div>
</template>

<script>
    import { defineComponent, computed, reactive, ref, onMounted } from 'vue';
    import { checkTextOverflow } from '@/kernel/helpers/html/index.js';
    
    import { renderPublicationText, publicationTextReady } from '@/kernel/services/packaged-shell/markdown.js';

    export default defineComponent({
        props: {
            postContent: {
                type: String,
                default: ''
            }
        },
        setup: function(props) {
            const state = reactive({
                textExpanded: false,
                textOverflow: false
            });

            const publicationTextHolder = ref(null);
            const postContent = computed(() => {
                return props.postContent;
            });

            onMounted(() => {
                state.textOverflow = checkTextOverflow(publicationTextHolder.value, 12);
            });

            return {
                state: state,
                textReady: computed(() => publicationTextReady(postContent.value)),
                markdownRenderer: () => renderPublicationText(postContent.value),
                publicationTextHolder: publicationTextHolder
            };
        }
    });
</script>