import './stimulus_bootstrap.js';

function restorePage() {
    delete document.documentElement.dataset.mutationPending;
    document.querySelector('[data-error-summary]')?.focus({ preventScroll: false });
}

document.addEventListener('turbo:load', restorePage);
window.addEventListener('pageshow', restorePage);
