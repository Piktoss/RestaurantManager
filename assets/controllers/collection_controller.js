import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['list', 'row', 'status'];
    static values = { prototype: String, index: Number };

    connect() {
        const indexes = [...this.listTarget.querySelectorAll('[name]')].flatMap(field => [...field.name.matchAll(/\[(\d+)\]/g)].map(match => Number(match[1])));
        this.indexValue = Math.max(this.indexValue, ...indexes.map(index => index + 1));
    }

    add() {
        const template = document.createElement('template');
        template.innerHTML = this.prototypeValue.replaceAll('__name__', String(this.indexValue++));
        const row = template.content.firstElementChild;
        this.listTarget.append(row);
        row.querySelector('select, input, textarea')?.focus();
        this.statusTarget.textContent = 'Une ligne a été ajoutée.';
        this.element.dispatchEvent(new Event('input', { bubbles: true }));
    }

    remove(event) {
        const row = event.target.closest('[data-collection-target="row"]');
        if (!row) return;
        const next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        (next?.querySelector('select, input') || this.element.querySelector('[data-action="collection#add"]'))?.focus();
        this.statusTarget.textContent = 'La ligne a été retirée. Enregistrez pour confirmer.';
        this.element.dispatchEvent(new Event('input', { bubbles: true }));
    }
}
