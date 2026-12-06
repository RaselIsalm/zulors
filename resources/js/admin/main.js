import '../alpinejs/confirm.modal.js';

import '../alpinejs/components/code.js';

import '../mpa/sidebar.js';
import '../business/ad-preview.js';
import { listenForCampaignStatus } from '../mpa/campaign-realtime.js';

if (document.querySelector('[data-campaign-pending-count]')) {
    void listenForCampaignStatus('admin.campaigns', () => {
        window.dispatchEvent(new Event('campaign:review-changed'));
    });
}
