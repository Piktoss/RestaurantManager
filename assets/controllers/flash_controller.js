import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    dismiss() {
        this.element.classList.add('is-leaving');
        this.timer = window.setTimeout(() => this.element.remove(), 180);
    }

    disconnect() { clearTimeout(this.timer); }
}
