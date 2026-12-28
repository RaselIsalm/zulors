import { createEventUuid } from '@/kernel/services/events/contract.js';
import { AxiosAuth } from '@/kernel/services/axios/index.js';
import EndpointNamespaces from '@/kernel/services/api-client/native/endpoint_namespaces/index.js';

const colibriAPI = function () {
    return Object.assign({
        namespace: '',
        payloadData: {},
        getParams: {},
        response: {},
        onUploadProgress: null,
        signal: null,
        timeoutMs: null,
        headers: {},
        campaignContext: null,
        reliableMutation: false,
        __makeRequest: function(endpointUrl, method) {
            if (typeof AxiosAuth[method] === 'function') {
                const config = {
                    url: `${this.namespace}/${endpointUrl}`,
                    method: method,
                    headers: this.headers,
                    onUploadProgress: this.onUploadProgress,
                    signal: this.signal || undefined,
                    timeout: this.timeoutMs || undefined,
                    data: this.payloadData,
                    params: this.getParams
                };

                const postMutation = this.namespace === 'timeline' && /post\/(reaction\/add|share\/add|bookmarks\/add|comment\/(create|update|delete))$/.test(endpointUrl);
                const reliable = this.reliableMutation && postMutation;
                if (postMutation && this.campaignContext) config.data = {...config.data, ...this.campaignContext};
                if (reliable) config.headers = {...config.headers, 'X-Post-Mutation-Id': config.data?.mutation_id || createEventUuid()};
                const postId = config.data?.post_id || (!endpointUrl.includes('comment/') ? config.data?.id : null);
                const notify = (pending) => { if (reliable && postId) window.dispatchEvent(new CustomEvent('zulors:post-mutation', {detail:{postId,pending}})); };
                notify(true);
                const send = async () => {
                    try {
                        for (let attempt=0;;attempt++) {
                            try { return await AxiosAuth.request(config); }
                            catch (error) {
                                const status=error.response?.status;
                                if (!reliable || attempt >= 2 || error.code === 'ERR_CANCELED' || (status && status !== 429 && status < 500)) throw error;
                                const retryAfter=Number(error.response?.headers?.['retry-after']);
                                await new Promise(resolve=>setTimeout(resolve, Math.min(30000, retryAfter>0?retryAfter*1000:750*(2**attempt))));
                            }
                        }
                    } finally { notify(false); }
                };
                this.response = send();

                return this.response;
            }

            else{
                throw new Error(`Invalid method: ${method}`);
            }
        },
        postMutation: function(enabled) { this.reliableMutation = Boolean(enabled); return this; },
        withCampaign: function(ad, placement) {
            this.campaignContext = ad?.id && ad?.delivery_id ? {campaign_id:ad.id,delivery_id:ad.delivery_id,ad_placement:placement || ad.placement || 'feed'} : null;
            return this;
        },
        sendTo: function (endpointUrl) {
            return this.__makeRequest(endpointUrl, 'post');
        },
        getFrom: function (endpointUrl) {
            return this.__makeRequest(endpointUrl, 'get');
        },
        putTo: function (endpointUrl) {
            return this.__makeRequest(endpointUrl, 'put');
        },
        patchTo: function (endpointUrl) {
            return this.__makeRequest(endpointUrl, 'patch');
        },
        delete: function (endpointUrl) {
            return this.__makeRequest(endpointUrl, 'delete');
        },
        with: function (payloadData) {
            this.payloadData = payloadData;

            return this;
        },
        uploadProgress: function (callback) {
            this.onUploadProgress = callback;

            return this;
        },
        withSignal: function(signal) {
            this.signal = signal || null;

            return this;
        },
        withTimeout: function(timeoutMs) {
            this.timeoutMs = Math.max(1000, Number(timeoutMs) || 30000);

            return this;
        },
        params: function (getParams) {
            this.getParams = getParams;

            return this;
        },
        withHeaders: function(headers) {
            this.headers = headers;

            return this;
        } 
    }, EndpointNamespaces);
}

export { colibriAPI };
