import '@testing-library/jest-dom/vitest';

// The menu and the filters are native popovers that the site's stylesheet lays out in the page on wide screens. Tests do not load that stylesheet,
// so do the same here; otherwise their contents would count as hidden and escape the accessibility checks.
const wide = document.createElement('style');
wide.textContent = '[popover] { display: block !important; }';
document.head.append(wide);

// jsdom does no layout, so it has no scrollIntoView. The suggestions list calls it to keep the chosen row in sight.
Element.prototype.scrollIntoView ??= () => {};
