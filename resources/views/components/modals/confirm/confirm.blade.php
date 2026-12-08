<div x-data="{isSubmitting: false}" x-cloak>
	<div x-show="$store.confirmModal.isOpen">
		<x-modals.modal>
			<form x-bind:action="$store.confirmModal.formAction" x-on:submit="isSubmitting = true" method="POST">
				@csrf
				@method('POST')
				<template x-if="$store.confirmModal.content.version">
					<input type="hidden" name="version" x-bind:value="$store.confirmModal.content.version">
				</template>
				<template x-if="$store.confirmModal.content.decisionValue">
					<input type="hidden" name="decision" x-bind:value="$store.confirmModal.content.decisionValue">
				</template>
				<template x-if="$store.confirmModal.content.reasonRequired">
					<div class="px-6 pt-5">
						<label class="block text-left text-par-m font-medium text-lab-pr" x-text="$store.confirmModal.content.reasonLabel"></label>
						<textarea name="reason" maxlength="1000" required rows="3" x-model="$store.confirmModal.reason"
							class="mt-2 block w-full rounded-xl border border-bord-pr bg-input-pr p-3 text-par-m text-lab-pr outline-hidden focus:border-brand-900"
							aria-label="{{ __('Rejection reason') }}"></textarea>
					</div>
				</template>

				<div class="px-8 text-center py-7">
					<h4 x-html="$store.confirmModal.content.title" class="text-title-2 text-lab-pr2 font-semibold mb-1"></h4>
					<p x-html="$store.confirmModal.content.desc" class="text-par-m text-lab-sc mb-4"></p>
				</div>
					<div class="grid grid-cols-2 border-t border-bord-pr">
						<button
							x-bind:disabled="isSubmitting"
							x-on:click="$store.confirmModal.close()"
							type="button"
							class="flex w-full min-h-[3.5rem] items-center justify-center border-r border-bord-pr px-4 py-4 text-par-m font-medium leading-tight text-brand-900 outline-hidden cursor-pointer transition-colors duration-200 ease-in-out hover:bg-fill-fv disabled:opacity-80 disabled:cursor-not-allowed"
							x-text="$store.confirmModal.content.cancelButtonText || '{{ __('labels.cancel_button') }}'">
						</button>
						<button
							x-bind:disabled="isSubmitting"
							type="submit"
							class="flex w-full min-h-[3.5rem] items-center justify-center px-4 py-4 text-par-m font-medium leading-tight text-red-900 outline-hidden cursor-pointer transition-colors duration-200 ease-in-out hover:bg-fill-fv disabled:opacity-80 disabled:cursor-not-allowed"
							x-text="$store.confirmModal.content.confirmButtonText || '{{ __('labels.delete_button') }}'">
						</button>
					</div>
			</form>
		</x-modals.modal>
	</div>
</div>
