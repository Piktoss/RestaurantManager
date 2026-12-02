import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'toggle'];

    toggle() {
        const visible = this.inputTarget.type === 'password';
        this.inputTarget.type = visible ? 'text' : 'password';
        this.toggleTarget.setAttribute('aria-pressed', String(visible));
        this.toggleTarget.setAttribute('aria-label', visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
    }
}
