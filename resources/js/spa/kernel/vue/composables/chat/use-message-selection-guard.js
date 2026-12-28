import { onMounted, onBeforeUnmount } from 'vue';

// Only message rows suppress the WebView selection toolbar. Composer selection
// and Copy text from the message menu keep their normal behavior.
let users = 0;
const clearMessageSelection = () => {
    const selection = window.getSelection();
    if (!selection?.rangeCount || selection.isCollapsed) return;
    const message = node => (node?.nodeType === 1 ? node : node?.parentElement)?.closest?.('.chat-message');
    if (message(selection.anchorNode) || message(selection.focusNode)) selection.removeAllRanges();
};

const preventMessageSelection = event => {
    if (event.target?.closest?.('.chat-message')) event.preventDefault();
};
export function useMessageSelectionGuard() {
    onMounted(() => {
        if (users++ === 0) {
            document.addEventListener('selectionchange', clearMessageSelection);
            document.addEventListener('selectstart', preventMessageSelection, true);
            document.addEventListener('dragstart', preventMessageSelection, true);
        }
    });
    onBeforeUnmount(() => {
        if (--users === 0) {
            document.removeEventListener('selectionchange', clearMessageSelection);
            document.removeEventListener('selectstart', preventMessageSelection, true);
            document.removeEventListener('dragstart', preventMessageSelection, true);
        }
    });
}
