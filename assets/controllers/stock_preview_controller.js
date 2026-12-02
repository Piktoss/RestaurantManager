import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['output'];
    static values = { url: String };

    connect() {
        this.ingredient = this.element.querySelector('select[name$="[ingredient]"]');
        this.quantity = this.element.querySelector('input[name$="[quantity]"]');
        this.unit = this.element.querySelector('select[name$="[unit]"]');
        this.change = event => {
            clearTimeout(this.timer);
            this.timer = window.setTimeout(() => this.load(event.target === this.ingredient), 250);
        };
        this.element.addEventListener('input', this.change);
        if (this.ingredient?.value) this.load(false);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.abort?.abort();
        this.element.removeEventListener('input', this.change);
    }

    async load(resetUnit) {
        if (!this.ingredient?.value) return;
        this.abort?.abort();
        this.abort = new AbortController();
        const url = new URL(this.urlValue.replace('/0/', '/' + encodeURIComponent(this.ingredient.value) + '/'), location.origin);
        if (!resetUnit && this.quantity.value && this.unit.value) {
            url.searchParams.set('quantity', this.quantity.value);
            url.searchParams.set('unit', this.unit.value);
        }
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: this.abort.signal });
            if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('unavailable');
            const data = await response.json();
            if (!response.ok) {
                this.outputTarget.textContent = response.status === 422 ? data.message : 'La disponibilité ne peut pas être consultée. Actualisez la page.';
                return;
            }
            if (resetUnit) this.unit.value = data.unit;
            this.outputTarget.textContent = 'Disponible : ' + data.available.replace('.', ',') + ' ' + data.unit + ' · Réservé : ' + data.reserved.replace('.', ',') + (data.exceeds ? '. Attention : la quantité dépasse le stock disponible.' : '. Le stock sera vérifié à la confirmation.');
            this.outputTarget.classList.toggle('text-danger', data.exceeds);
            if (resetUnit && this.quantity.value) this.load(false);
        } catch (error) {
            if (error.name !== 'AbortError') this.outputTarget.textContent = 'Disponibilité indisponible. Le stock sera vérifié à la confirmation.';
        }
    }
}
