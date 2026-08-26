import '@testing-library/jest-dom';

// jsdom does not implement layout/scrolling APIs. Several pages (e.g. the
// chat Room) call scrollIntoView() in a useEffect; without a stub that throws
// during render and fails otherwise-unrelated tests.
if (typeof Element !== 'undefined' && !Element.prototype.scrollIntoView) {
    Element.prototype.scrollIntoView = () => {};
}
