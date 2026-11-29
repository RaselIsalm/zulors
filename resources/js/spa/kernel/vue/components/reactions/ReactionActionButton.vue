<template>
    <div class="relative inline-flex" v-outside-click="closePicker">
        <button
            type="button"
            v-longpress:500="handleLongPress"
            v-on:click.stop="handleClick"
            v-bind:class="buttonClass"
            v-bind:aria-label="ariaLabel"
            v-bind:aria-expanded="pickerOpen"
        >
            <img
                v-if="selectedImageUrl"
                v-bind:src="selectedImageUrl"
                alt="Selected reaction"
                v-bind:class="imageClass"
            >
            <SvgIcon
                v-else
                v-bind:name="iconName"
                v-bind:type="iconType"
                v-bind:classes="`${iconClasses} ${active ? activeIconClass : defaultIconClass}`"
            ></SvgIcon>
        </button>

        <slot v-if="pickerOpen" name="picker"></slot>
    </div>
</template>

<script>
    import { computed, defineComponent, ref } from 'vue';
    import SvgIcon from '@/kernel/vue/components/icons/SvgIcon.vue';

    export default defineComponent({
        emits: ['toggle', 'longpress', 'close'],
        props: {
            active: {
                type: Boolean,
                default: false
            },
            selectedImageUrl: {
                type: String,
                default: ''
            },
            iconName: {
                type: String,
                default: 'heart-rounded'
            },
            iconType: {
                type: String,
                default: 'line'
            },
            iconClasses: {
                type: String,
                default: 'size-6'
            },
            imageClass: {
                type: String,
                default: 'size-6 object-contain'
            },
            buttonClass: {
                type: String,
                default: 'outline-hidden inline-flex size-11 items-center justify-center rounded-full leading-zero text-white transition-transform duration-150 active:scale-90'
            },
            activeIconClass: {
                type: String,
                default: 'text-red-900'
            },
            defaultIconClass: {
                type: String,
                default: 'text-white'
            },
            ariaLabel: {
                type: String,
                default: 'React'
            }
        },
        setup: function(props, context) {
            const pickerOpen = ref(false);

            const closePicker = () => {
                if(! pickerOpen.value) {
                    return;
                }

                pickerOpen.value = false;
                context.emit('close');
            };

            return {
                pickerOpen: pickerOpen,
                active: computed(() => props.active),
                handleClick: () => {
                    if(pickerOpen.value) {
                        closePicker();
                        return;
                    }

                    context.emit('toggle');
                },
                handleLongPress: () => {
                    pickerOpen.value = true;
                    context.emit('longpress');
                },
                closePicker: closePicker
            };
        },
        components: {
            SvgIcon: SvgIcon
        }
    });
</script>
