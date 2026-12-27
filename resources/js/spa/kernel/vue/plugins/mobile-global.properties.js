import Num from '@/kernel/helpers/javascript/number/index.js';
import Str from '@/kernel/helpers/javascript/string/basic.js';
import { shallowRef } from 'vue';

const formatting = shallowRef(null);
let formattingPromise;
export const warmMobileFormatters = () => formattingPromise ||= Promise.all([
    import('@/kernel/helpers/md/index.js'),
    import('@/kernel/helpers/javascript/string/index.js')
]).then(([md, str]) => { formatting.value = { md, str }; }).catch(error => { formattingPromise = null; throw error; });
const escapedText = text => String(text ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
const format = (text, options, linkify) => {
    if (formatting.value) return linkify
        ? formatting.value.str.default.make(text).linkifyText(options).value()
        : formatting.value.md.mdInlineRenderer(text, options);
    warmMobileFormatters().catch(() => {});
    return options?.breaks === false ? escapedText(text) : escapedText(text).replaceAll('\n','<br>');
};

export default {
    install(app) {
        app.config.globalProperties.$getRoute = function (name, params = {}) {
            let route = embedder(`routes.${name}`);
            return route;
        };

        app.config.globalProperties.$money = function (amount) {
            let currency = embedder('config.app.currency');

            return `${amount} ${currency.symbol}`;
        };

        app.config.globalProperties.$asset = (path = '') => {
            return embedder('links.assets_url') + path;
        };

        app.config.globalProperties.$link = (path = '') => {
            return embedder(`links.${path}`);
        };

        app.config.globalProperties.$baseUrl = (path = '') => {
            return embedder('links.base_url') + path;
        };

        app.config.globalProperties.$embedder = function(path, defaultValue = undefined) {
            return embedder(path, defaultValue);
        }

        app.config.globalProperties.$config = function(path, defaultValue = undefined) {
            return config(path, defaultValue);
        }

        app.config.globalProperties.$comingSoon = function() {
            alert('This feature is still under development.\nPlease check the new Zulors Telegram channel to stay updated.');
        }

        app.config.globalProperties.$isStandalone = function() {
            return isStandalone();
        }

        app.config.globalProperties.$filters = {
            formatNumber: function(value) {
                return Num.make(value).format().value();
            },
            linkifyText: function(value) {
                return format(value, {}, true);
            },
            fileSize: function(value) {
                return Str.make(value).fileSize().value();
            },
            mediaDuration: function(durationTime) {
                if(! durationTime) {
                    return '';
                }

                let duration = `${durationTime.minutes || '00'}:${durationTime.seconds || '00'}`;

                if(durationTime.hours && durationTime.hours != '00') {
                    duration = `${durationTime.hours}:${duration}`;
                }

                return duration;
            },
            formatTime: function(seconds) {
                return Str.make(seconds).timeFormat().value();
            },
            secondsToDuration: function(seconds) {
                const hours = Math.floor(seconds / 3600);
                const minutes = Math.floor((seconds % 3600) / 60);
                const remainingSeconds = Math.floor(seconds % 60);

                return {
                    hours: hours.toString().padStart(2, '0'),
                    minutes: minutes.toString().padStart(2, '0'),
                    seconds: remainingSeconds.toString().padStart(2, '0')
                };
            }
        };

        app.config.globalProperties.$mdInline = function(text, options = {}) {
            return format(text, options, false);
        };
    }
};
