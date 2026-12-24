/**
 * Points out part of a page: $pointOut('documents') scrolls the element marked data-point-out="documents" into view
 * and rings it in the theme colour for a moment (.is-pointed-out in app.css). For a button that can't do its job yet,
 * to show where to put it right: Send for approval on a PLKS renewal draft opens the tab with what is missing.
 */
const ANIMATION = 'point-out';

document.addEventListener('alpine:init', () => {
    // On the next frame: after Livewire has updated the page, which would take the class off again
    window.Alpine.magic('pointOut', () => (name) => requestAnimationFrame(() => pointOut(name)));
});

function pointOut(name) {
    const element = document.querySelector(`[data-point-out="${CSS.escape(name)}"]`);
    if (!element) {
        return;
    }

    // Taken off and put back, so a second click plays it again
    element.classList.remove('is-pointed-out');
    void element.offsetWidth;
    element.classList.add('is-pointed-out');

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    element.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'nearest' });

    const done = (event) => {
        if (event.animationName === ANIMATION) {
            element.classList.remove('is-pointed-out');
            element.removeEventListener('animationend', done);
        }
    };
    element.addEventListener('animationend', done);
}
