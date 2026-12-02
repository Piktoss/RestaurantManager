import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['sidebar', 'main', 'toggle', 'backdrop', 'dialog', 'description'];

    connect() {
        this.media = window.matchMedia('(max-width: 1023px)');
        this.onResize = () => this.reset();
        this.onConfirm = event => this.confirm(event);
        this.onDialogClose = () => this.completeConfirmation();
        this.onTab = event => this.trapFocus(event);
        this.onOutsideClick = event => {
            document.querySelectorAll('.account-menu[open]').forEach(menu => {
                if (!menu.contains(event.target)) menu.open = false;
            });
        };
        this.media.addEventListener('change', this.onResize);
        document.addEventListener('maison:confirm', this.onConfirm);
        document.addEventListener('keydown', this.onTab);
        document.addEventListener('click', this.onOutsideClick);
        this.dialogTarget.addEventListener('close', this.onDialogClose);
        try {
            if (!this.media.matches && localStorage.getItem('maison:sidebar') === 'collapsed') this.element.classList.add('sidebar-collapsed');
        } catch { /* Preferences are optional when local storage is unavailable. */ }
        this.reset();
    }

    disconnect() {
        this.media.removeEventListener('change', this.onResize);
        document.removeEventListener('maison:confirm', this.onConfirm);
        document.removeEventListener('keydown', this.onTab);
        document.removeEventListener('click', this.onOutsideClick);
        this.dialogTarget.removeEventListener('close', this.onDialogClose);
        this.mainTarget.inert = false;
        this.sidebarTarget.inert = false;
    }

    toggle() {
        if (this.media.matches) {
            if (this.sidebarTarget.classList.contains('is-open')) { this.close(); return; }
            this.opener = document.activeElement;
            this.sidebarTarget.inert = false;
            this.sidebarTarget.classList.add('is-open');
            this.sidebarTarget.setAttribute('role', 'dialog');
            this.sidebarTarget.setAttribute('aria-modal', 'true');
            this.toggleTarget.setAttribute('aria-expanded', 'true');
            this.backdropTarget.hidden = false;
            this.mainTarget.inert = true;
            this.sidebarTarget.querySelector('a, button')?.focus();
        } else {
            const collapsed = this.element.classList.toggle('sidebar-collapsed');
            this.toggleTarget.setAttribute('aria-expanded', String(!collapsed));
            try { localStorage.setItem('maison:sidebar', collapsed ? 'collapsed' : 'expanded'); } catch { /* Optional preference. */ }
        }
    }

    close() {
        const wasOpen = this.sidebarTarget.classList.contains('is-open');
        this.sidebarTarget.classList.remove('is-open');
        this.sidebarTarget.removeAttribute('role');
        this.sidebarTarget.removeAttribute('aria-modal');
        this.mainTarget.inert = false;
        this.backdropTarget.hidden = true;
        this.sidebarTarget.inert = this.media.matches;
        this.toggleTarget.setAttribute('aria-expanded', String(!this.media.matches && !this.element.classList.contains('sidebar-collapsed')));
        document.querySelectorAll('.account-menu[open]').forEach(menu => { menu.open = false; });
        if (wasOpen && this.opener?.isConnected) this.opener.focus();
    }

    reset() { this.close(); }

    trapFocus(event) {
        if (event.key !== 'Tab' || !this.media.matches || !this.sidebarTarget.classList.contains('is-open')) return;
        const elements = [...this.sidebarTarget.querySelectorAll('a[href], button:not(:disabled)')].filter(element => element.getClientRects().length);
        const first = elements[0];
        const last = elements.at(-1);
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
        if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
    }

    confirm(event) {
        event.preventDefault();
        if (this.dialogTarget.open) return;
        this.pending = event.detail;
        this.descriptionTarget.textContent = this.pending.message;
        this.dialogTarget.returnValue = 'cancel';
        this.dialogTarget.showModal();
    }

    completeConfirmation() {
        const pending = this.pending;
        this.pending = null;
        if (this.dialogTarget.returnValue === 'confirm' && pending?.form.isConnected) {
            pending.form.dataset.confirmApproved = 'true';
            pending.form.requestSubmit(pending.submitter?.isConnected ? pending.submitter : undefined);
        }
    }
}
