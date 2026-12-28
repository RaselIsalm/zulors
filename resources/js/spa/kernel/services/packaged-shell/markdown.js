import { shallowRef } from 'vue';
const renderer = shallowRef(null);
let pending;
export const escapeText = text => String(text ?? '').replace(/[&<>"']/g, char => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[char]));
// Plain paragraphs have the same output without loading the rich text parser.
export const isPlainText = text => !/[<>&*_`~\\[\]@]|(?:https?:\/\/|www\.)/i.test(String(text ?? ''));
export const loadMarkdownRenderer = () => pending ||= Promise.all([
    import('markdown-it'), import('@/kernel/plugins/markdownit/mention.plugin.js')
]).then(([parser, mention]) => {
    const md = new parser.default({ html: true, breaks: true, linkify: true });
    md.use(mention.default);
    renderer.value = md;
    return md;
}).catch(error => { pending = null; throw error; });
export function renderPublicationText(text) {
    if (isPlainText(text)) return escapeText(text).replaceAll('\n', '<br>\n');
    if (renderer.value) return renderer.value.renderInline(String(text ?? ''));
    loadMarkdownRenderer().catch(() => {});
    return escapeText(text).replaceAll('\n', '<br>\n');
}
export const publicationTextReady = text => isPlainText(text) || Boolean(renderer.value);
