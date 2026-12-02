import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = { since: String };

    connect() {
        this.update();
        this.timer = window.setInterval(() => { if (!document.hidden) this.update(); }, 30000);
    }

    disconnect() { clearInterval(this.timer); }

    update() {
        const since = new Date(this.sinceValue).getTime();
        if (!Number.isFinite(since)) return;
        const minutes = Math.max(0, Math.floor((Date.now() - since) / 60000));
        this.element.textContent = minutes < 1 ? 'À l’instant' : minutes < 60 ? minutes + ' min' : Math.floor(minutes / 60) + ' h ' + minutes % 60 + ' min';
        this.element.title = 'Reçu le ' + new Date(since).toLocaleString('fr-MA', { timeZone: 'Africa/Casablanca' });
    }
}
