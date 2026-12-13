<template>
	<template v-if="state.isModalOpen">
		<ContentModal>
			<div class="block">
				<div class="p-4">
					<div class="py-3">
						<h4 class="text-par-l text-center text-lab-pr2 font-semibold" v-html="modalData.title"></h4>
						<p class="text-par-m text-center text-lab-pr2 mt-1" v-html="modalData.description"></p>
						<p v-if="state.errorMessage" class="text-par-s text-center text-red-900 mt-3" role="alert">
							{{ state.errorMessage }}
						</p>
					</div>
				</div>
				<div class="border-t border-bord-pr">
					<button type="button" class="w-full py-4 text-par-m font-semibold text-red-900 active:bg-fill-qt disabled:opacity-60" v-bind:disabled="state.isSubmitting" v-on:click.stop.prevent="confirm">
						{{ state.isSubmitting ? modalData.submitting : modalData.confirm }}
					</button>
					<button v-if="modalData.confirmSecondary" type="button" class="w-full py-4 text-par-m font-semibold text-red-900 active:bg-fill-qt border-t border-bord-pr disabled:opacity-60" v-bind:disabled="state.isSubmitting" v-on:click.stop.prevent="confirmSecondary">
						{{ modalData.confirmSecondaryText }}
					</button>
					<button type="button" class="w-full py-4 text-par-m font-medium text-brand-900 active:bg-fill-qt border-t border-bord-pr disabled:opacity-60" v-bind:disabled="state.isSubmitting" v-on:click.stop.prevent="cancel">
						{{ modalData.cancel }}
					</button>
				</div>
			</div>
		</ContentModal>
	</template>
</template>

<script>
	import { defineComponent, reactive, ref, onMounted, onUnmounted } from 'vue';
	import { colibriEventBus } from '@/kernel/events/bus/index.js';
	import { registerNativeBackHandler } from '@M/core/services/native-back/index.js';
	
	import ContentModal from '@M/components/general/modals/ContentModal.vue';

	export default defineComponent({
		setup: function(props) {
			const state = reactive({
				isModalOpen: false,
				isSubmitting: false,
				errorMessage: '',
			});

			const modalData = ref({});

			const modalCallbacks = reactive({
				onConfirm: null,
				onCancel: null,
				onConfirmSecondary: null
			});
			let unregisterNativeBackHandler = null;

			const resetModalData = () => {
				modalData.value = {
					title: '',
					description: '',
					confirm: __t('prompt.confirm_prompt_button'),
					cancel: __t('prompt.cancel_prompt_button'),
					confirmSecondary: false,
					confirmSecondaryText: '',
					closeOnConfirm: false
				};
			};

			const resetCallbacks = () => {
				modalCallbacks.onConfirm = null;
				modalCallbacks.onCancel = null;
				modalCallbacks.onConfirmSecondary = null;
			};

			const closeModal = () => {
				state.isModalOpen = false;
				state.isSubmitting = false;
				state.errorMessage = '';
				resetCallbacks();
			};

			const cancel = () => {
				const onCancel = modalCallbacks.onCancel;

				closeModal();
				onCancel?.();
			};

			onMounted(() => {
				colibriEventBus.on('confirmation-modal:open', (data) => {
					resetModalData();
					resetCallbacks();
					state.isSubmitting = false;
					state.errorMessage = '';

					modalData.value.title = data.title;
					modalData.value.description = data.description;
					modalData.value.submitting = data.submittingButtonText ?? 'Please wait...';
					modalData.value.closeOnSuccess = data.closeOnSuccess !== false;

					if (data.confirmButtonText) {
						modalData.value.confirm = data.confirmButtonText;
					}

					if (data.cancelButtonText) {
						modalData.value.cancel = data.cancelButtonText;
					}
					
					if (data.confirmSecondary) {
						modalData.value.confirmSecondary = true;
						modalData.value.confirmSecondaryText = data.confirmSecondaryText;
					}

					if (data.closeOnConfirm) {
						modalData.value.closeOnConfirm = true;
					}

					modalCallbacks.onConfirm = data.onConfirm;
					modalCallbacks.onCancel = data.onCancel;

					if (data.onConfirmSecondary) {
						modalCallbacks.onConfirmSecondary = data.onConfirmSecondary;
					}

					state.isModalOpen = true;
				});

				unregisterNativeBackHandler = registerNativeBackHandler(() => {
					if(! state.isModalOpen) {
						return false;
					}

					if(! state.isSubmitting) {
						cancel();
					}

					return true;
				});
			});

			onUnmounted(() => {
				if(unregisterNativeBackHandler) {
					unregisterNativeBackHandler();
				}
			});

			return {
				modalData: modalData,
				modalCallbacks: modalCallbacks,
				state: state,
				confirm: async function() {
					if(state.isSubmitting) {
						return;
					}

					if(modalData.value.closeOnConfirm) {
						const onConfirm = modalCallbacks.onConfirm;

						closeModal();

						try {
							const result = onConfirm?.();

							if(result && typeof result.catch === 'function') {
								result.catch((error) => {
									toastError(error?.response?.data?.message || 'Unable to complete this action. Please try again.');
								});
							}
						} catch (error) {
							toastError(error?.response?.data?.message || 'Unable to complete this action. Please try again.');
						}

						return;
					}

					state.isSubmitting = true;
					state.errorMessage = '';

					try {
						await Promise.resolve(modalCallbacks.onConfirm?.());
						if (modalData.value.closeOnSuccess) {
							closeModal();
						}
					} catch (error) {
						state.isSubmitting = false;
						state.errorMessage = error?.response?.data?.message || 'Unable to complete this action. Please try again.';
					}
				},
				cancel: cancel,
				confirmSecondary: async function() {
					if(state.isSubmitting) {
						return;
					}

					state.isSubmitting = true;

					try {
						await Promise.resolve(modalCallbacks.onConfirmSecondary?.());
						closeModal();
					} catch (error) {
						state.isSubmitting = false;
						state.errorMessage = error?.response?.data?.message || 'Unable to complete this action. Please try again.';
					}
				}
			};
		},
		components: {
			ContentModal: ContentModal
		}
	});
</script>
