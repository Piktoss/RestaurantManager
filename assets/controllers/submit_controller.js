import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['button'];

    connect() {
        this.restore = () => {
            delete this.element.dataset.pending;
            this.element.removeAttribute('aria-busy');
            this.element.querySelectorAll('button[data-submission-disabled]').forEach(button => {
                button.disabled = false;
                delete button.dataset.submissionDisabled;
            });
        };
        window.addEventListener('pageshow', this.restore);
        this.restore();
    }

    disconnect() {
        window.removeEventListener('pageshow', this.restore);
    }

    start(event) {
        if (event.defaultPrevented) return;
        if (this.element.dataset.pending === 'true') {
            event.preventDefault();
            return;
        }
        const message = this.element.dataset.confirm;
        if (message && this.element.dataset.confirmApproved !== 'true') {
            event.preventDefault();
            const confirmation = new CustomEvent('maison:confirm', {
                bubbles: true, cancelable: true,
                detail: { message, form: this.element, submitter: event.submitter },
            });
            this.element.dispatchEvent(confirmation);
            if (!confirmation.defaultPrevented && window.confirm(message)) {
                this.element.dataset.confirmApproved = 'true';
                this.element.requestSubmit(event.submitter || undefined);
            }
            return;
        }
        delete this.element.dataset.confirmApproved;
        this.element.dataset.pending = 'true';
        this.element.setAttribute('aria-busy', 'true');
        if (this.element.method.toLowerCase() !== 'get') document.documentElement.dataset.mutationPending = 'true';
        queueMicrotask(() => this.element.querySelectorAll('button[type="submit"]:not(:disabled)').forEach(button => {
            button.dataset.submissionDisabled = 'true';
            button.disabled = true;
        }));
    }
}
