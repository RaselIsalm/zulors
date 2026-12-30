import postcss from 'postcss';

// The compiled Tailwind stylesheets already list theme, base, components, and
// utilities in cascade order. Keep that order while removing @layer for older
// WebViews. A specificity-based layer polyfill makes the global reset stronger
// than lazy-loaded Vue component styles and strips their padding and borders.
export function flattenCssLayers(css, from) {
    const root = postcss.parse(css, { from });
    root.walkAtRules('layer', rule => {
        if (rule.nodes?.length) rule.replaceWith(...rule.nodes);
        else rule.remove();
    });
    return root;
}
