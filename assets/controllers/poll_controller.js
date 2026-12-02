import { Controller } from '@hotwired/stimulus';

/** Read-only keyed updates. Forms, focus and pending mutations always take priority. */
export default class extends Controller {
    static targets = ['status'];
    static values = { url: String, kind: String };

    connect() {
        this.dirtyForms = new Set();
        this.lastSuccess = new Date();
        this.showSync();
        this.schedule();
    }

    disconnect() {
        this.disconnected = true;
        clearTimeout(this.timer);
        this.abort?.abort();
    }

    dirty(event) {
        const form = event.target.closest('form');
        if (form) this.dirtyForms.add(form);
    }

    visibility() {
        clearTimeout(this.timer);
        if (document.hidden) this.abort?.abort();
        else this.schedule();
    }

    schedule() {
        clearTimeout(this.timer);
        if (!document.hidden && !this.disconnected) this.timer = window.setTimeout(() => this.load(), 8000);
    }

    refresh(event) {
        event?.preventDefault();
        this.load();
    }

    protectedInteraction() {
        for (const form of this.dirtyForms) {
            if (!form.isConnected) this.dirtyForms.delete(form);
        }
        return this.dirtyForms.size > 0
            || document.documentElement.dataset.mutationPending === 'true'
            || document.querySelector('dialog[open]')
            || this.element.querySelector('[data-poll-key]')?.contains(document.activeElement)
            || [...this.element.querySelectorAll('[data-poll-key]')].some(node => node.contains(document.activeElement));
    }

    async load() {
        if (this.loading || document.hidden || this.disconnected) return;
        if (this.protectedInteraction()) {
            this.statusTarget.textContent = 'Saisie ou action en cours · actualisation en pause';
            this.schedule();
            return;
        }
        this.loading = true;
        this.abort = new AbortController();
        const timeout = window.setTimeout(() => this.abort.abort(), 7000);
        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin', cache: 'no-store', signal: this.abort.signal,
            });
            if (!response.ok || response.headers.get('X-Maison-Fragment') !== this.kindValue) throw new Error('unavailable');
            const documentFragment = new DOMParser().parseFromString(await response.text(), 'text/html');
            // Interaction may have started while the network request was in flight.
            if (!this.protectedInteraction() && !document.hidden && !this.disconnected) {
                this.reconcile(documentFragment);
                this.lastSuccess = new Date();
                this.showSync();
            }
        } catch {
            if (!document.hidden && !this.disconnected) {
                this.statusTarget.dataset.stale = 'true';
                this.statusTarget.textContent = 'Actualisation indisponible · dernière synchronisation à ' + this.formatTime() + '. Réessayez ou reconnectez-vous.';
            }
        } finally {
            clearTimeout(timeout);
            this.loading = false;
            this.schedule();
        }
    }

    reconcile(incoming) {
        const existing = new Map([...this.element.querySelectorAll('[data-poll-key]')].map(node => [node.dataset.pollKey, node]));
        const retained = new Set();
        for (const region of this.element.querySelectorAll('[data-poll-region]')) {
            const name = region.dataset.pollRegion;
            const source = this.kindValue === 'order' ? incoming.body : incoming.querySelector('[data-poll-region="' + name + '"]');
            if (!source) continue;
            let cursor = region.firstElementChild;
            for (const next of source.querySelectorAll('[data-poll-key]')) {
                const key = next.dataset.pollKey;
                retained.add(key);
                let node = existing.get(key);
                if (!node || node.dataset.pollVersion !== next.dataset.pollVersion) {
                    const fresh = document.importNode(next, true);
                    fresh.classList.add('just-arrived');
                    node?.remove();
                    node = fresh;
                }
                if (node !== cursor) region.insertBefore(node, cursor?.isConnected ? cursor : null);
                cursor = node.nextElementSibling;
            }
        }
        existing.forEach((node, key) => { if (!retained.has(key)) node.remove(); });
        for (const count of incoming.querySelectorAll('[data-poll-count]')) {
            const target = this.element.querySelector('[data-poll-count="' + count.dataset.pollCount + '"]');
            if (target) target.textContent = count.textContent;
        }
        for (const empty of incoming.querySelectorAll('[data-poll-empty]')) {
            const target = this.element.querySelector('[data-poll-empty="' + empty.dataset.pollEmpty + '"]');
            if (target) target.hidden = empty.hidden;
        }
        if (this.kindValue === 'order' && incoming.querySelector('[data-order-open="false"]')) {
            this.element.querySelectorAll('[data-order-catalog] form[method="post"] input, [data-order-catalog] form[method="post"] select, [data-order-catalog] form[method="post"] textarea, [data-order-catalog] form[method="post"] button').forEach(control => {
                control.disabled = true;
            });
        }
    }

    formatTime() {
        return this.lastSuccess.toLocaleTimeString('fr-MA', { hour: '2-digit', minute: '2-digit', second: '2-digit', timeZone: 'Africa/Casablanca' });
    }

    showSync() {
        this.statusTarget.dataset.stale = 'false';
        this.statusTarget.textContent = 'Synchronisé à ' + this.formatTime() + ' · toutes les 8 secondes';
    }
}
