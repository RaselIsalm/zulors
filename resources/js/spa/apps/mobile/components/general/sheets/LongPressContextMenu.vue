<template>
    <ActionSheet v-if="open" v-on:close="close" v-bind:isMuted="true">
        <div v-on:click.stop>
            <div class="mb-4">
                <ActionSheetReactions v-on:add="addReaction" v-on:more="openMoreReactions"></ActionSheetReactions>
            </div>
            <ActionSheetGroup>
                <ActionSheetItem
                    v-for="action in primaryActions"
                    v-bind:key="action.key"
                    v-on:click="select(action)"
                    v-bind:iconName="action.iconName"
                    v-bind:iconType="action.iconType || 'line'"
                    v-bind:itemColor="action.itemColor"
                    v-bind:textLabel="action.textLabel"
                    v-bind:disabled="action.disabled"
                ></ActionSheetItem>
            </ActionSheetGroup>
            <div v-if="destructiveActions.length" class="mt-4">
                <ActionSheetGroup>
                    <ActionSheetItem
                        v-for="action in destructiveActions"
                        v-bind:key="action.key"
                        v-on:click="select(action)"
                        v-bind:iconName="action.iconName"
                        v-bind:iconType="action.iconType || 'line'"
                        v-bind:itemColor="action.itemColor || 'text-red-900'"
                        v-bind:textLabel="action.textLabel"
                        v-bind:disabled="action.disabled"
                    ></ActionSheetItem>
                </ActionSheetGroup>
            </div>
        </div>
    </ActionSheet>
</template>

<script>
    import { defineComponent, computed, watch, onBeforeUnmount } from 'vue';
    import ActionSheet from '@M/components/general/sheets/ActionSheet.vue';
    import ActionSheetItem from '@M/components/general/sheets/ActionSheetItem.vue';
    import ActionSheetGroup from '@M/components/general/sheets/ActionSheetGroup.vue';
    import ActionSheetReactions from '@M/components/general/sheets/ActionSheetReactions.vue';

    let activeClose = null;

    export default defineComponent({
        props: {
            open: { type: Boolean, default: false },
            actions: { type: Array, default: () => [] }
        },
        emits: ['close', 'action', 'reaction', 'more'],
        setup(props, context) {
            const close = () => {
                if (activeClose === close) activeClose = null;
                context.emit('close');
            };

            watch(() => props.open, (isOpen) => {
                if (isOpen) {
                    if (activeClose && activeClose !== close) activeClose();
                    activeClose = close;
                } else if (activeClose === close) {
                    activeClose = null;
                }
            }, { immediate: true });

            onBeforeUnmount(() => {
                if (activeClose === close) activeClose = null;
            });

            return {
                primaryActions: computed(() => props.actions.filter((action) => ! action.destructive)),
                destructiveActions: computed(() => props.actions.filter((action) => action.destructive)),
                close: close,
                select: (action) => {
                    if (! action.disabled) context.emit('action', action.key);
                },
                addReaction: (reactionId) => context.emit('reaction', reactionId),
                openMoreReactions: () => context.emit('more')
            };
        },
        components: { ActionSheet, ActionSheetItem, ActionSheetGroup, ActionSheetReactions }
    });
</script>
