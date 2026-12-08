import 'alpinejs';

document.addEventListener('alpine:init', () => {
	Alpine.store('confirmModal', {
		isOpen: false,
		content: {
			title: '',
			desc: '',
			cancelButtonText: null,
			confirmButtonText: null,
			reasonRequired: false,
			reasonLabel: '',
			decisionValue: null,
			version: null
		},
		reason: '',
		open: function(options) {
			this.isOpen = true;
			this.content.title = options.title;
			this.content.desc = options.desc;
			this.formAction = options.formAction;
			this.content.reasonRequired = options.reasonRequired === true;
			this.content.reasonLabel = options.reasonLabel || '';
			this.content.decisionValue = options.decisionValue || null;
			this.content.version = options.version || null;
			this.reason = '';
			this.content.cancelButtonText = null;
			this.content.confirmButtonText = null;

			if(options.cancelButtonText) {
				this.content.cancelButtonText = options.cancelButtonText;
			}

			if (options.confirmButtonText) {
				this.content.confirmButtonText = options.confirmButtonText;
			}
		},
		close: function() {
			this.isOpen = false;
		}
	});
});
