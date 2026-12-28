<template>
	<div class="px-6 pb-4 border-b border-b-bord-pr">
		<h5 class="text-lab-sc text-par-m mb-2">
			{{ $t('labels.leave_reaction') }}
		</h5>
		<div class="flex hidden-scroll gap-4">
			<div v-for="reactionItem in reactionsList" v-bind:key="reactionItem.unified" v-longpress:500="openMoreReactions"
				v-bind:title="reactionItem.unified" 
				v-on:click="addReaction(reactionItem)" 
			class="cursor-pointer size-9 shrink-0">
				<img class="w-full" v-bind:src="$asset(reactionItem.url)" loading="lazy" alt="Reaction">
			</div>
			<button type="button" class="cursor-pointer size-9 shrink-0 rounded-full bg-fill-qt inline-flex-center" aria-label="More reactions" v-on:click="openMoreReactions">
				<SvgIcon name="plus" type="line" classes="size-6 text-lab-pr"></SvgIcon>
			</button>
		</div>
	</div>
</template>

<script>
    import { defineComponent, ref, onMounted } from 'vue';
    import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

    export default defineComponent({
        emits: ['add', 'more'],
        setup: function(props, context) {
            var reactionsList = ref([]);

			onMounted(() => {
				reactionsList.value = embedder('assets.emojis.animated');
			});

            return {
                reactionsList: reactionsList,
                getEmojiUrl: (image) => {
                    return embedder('links.assets.emoji') + "/" + image;
                },
                addReaction: (emojiItem) => {
                    context.emit('add', emojiItem.unified);
                },
                openMoreReactions: () => context.emit('more')
            }
        },
        components: { SvgIcon }
    });
</script>
