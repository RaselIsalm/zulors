<template>
    <div class="flex gap-2 items-center leading-none">
        <button v-if="hasBack" type="button" :aria-label="backLabel" @click="goBack"
            class="shrink-0 cursor-pointer rounded-sm text-lab-pr focus-visible:outline-2 focus-visible:outline-brand-900">
            <SvgIcon name="arrow-left" :type="iconType" classes="size-icon-normal" aria-hidden="true" />
        </button>
        <div class="flex-1">
            <h1 class="text-title-3 2xl:text-title-2 font-bold text-lab-pr2 leading-tight">
                {{ titleText }}
            </h1>
        </div>
    </div>
</template>

<script>
    import { defineComponent, ref } from 'vue';
    import { useRouter } from 'vue-router';

    export default defineComponent({
        emits: ['back'],
        props: {
            backLabel: String,
            hasBack: {
                type: Boolean,
                default: true
            },
            titleText: {
                type: String,
                default: ''
            },
            iconType: {
                type: String,
                default: 'solid'
            },
            backStep: {
                type: Number,
                default: 1
            },
            navigateBack: {
                type: Boolean,
                default: true
            },
            backHome: {
                type: Boolean,
                default: false
            }
        },
        setup: function(props, context) {
            const router = useRouter();

            return {
                goBack: () => {
                    if(props.navigateBack) {
                        if(props.backHome) {
                            router.push({ name: 'home_index' });
                        }
                        else {
                            router.go(-props.backStep);
                        }
                    }
                    else {
                        context.emit('back');
                    }
                }
            }
        }
    });
</script>
