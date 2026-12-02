import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['form', 'feedback', 'email', 'role', 'button'];
    static values = { preview: String, accept: String, csrf: String };

    connect() {
        this.token = new URLSearchParams(location.hash.slice(1)).get('token');
        // Secrets remain only in this controller's memory, never in URLs, DOM fields or storage.
        history.replaceState(null, '', location.pathname);
        this.abort = new AbortController();
        if (!this.token) {
            this.message('Ce lien d’invitation est invalide ou indisponible. Demandez un nouveau lien à votre responsable.', true);
            return;
        }
        this.preview();
    }

    disconnect() {
        this.abort.abort();
        this.token = null;
        this.formTarget.reset();
    }

    async post(url, fields) {
        fields.set('token', this.token);
        fields.set('_csrf_token', this.csrfValue);
        const response = await fetch(url, {
            method: 'POST', body: new URLSearchParams(fields),
            credentials: 'same-origin', headers: { Accept: 'application/json' },
            cache: 'no-store', signal: this.abort.signal,
        });
        if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('unavailable');
        return { response, data: await response.json() };
    }

    async preview() {
        try {
            const { response, data } = await this.post(this.previewValue, new FormData());
            if (!response.ok) {
                this.message(response.status === 429 ? 'Trop de tentatives. Patientez avant de réessayer.' : 'Cette invitation est expirée, utilisée, révoquée ou invalide. Demandez un nouveau lien à votre responsable.', true);
                return;
            }
            this.emailTarget.value = data.email;
            this.roleTarget.value = data.role === 'CHEF' ? 'Chef de cuisine' : 'Serveur';
            this.feedbackTarget.hidden = true;
            this.formTarget.hidden = false;
        } catch (error) {
            if (error.name !== 'AbortError') this.message('Impossible de vérifier ce lien. Vérifiez votre connexion et rouvrez l’e-mail d’invitation.', true);
        }
    }

    async submit(event) {
        event.preventDefault();
        if (this.buttonTarget.disabled || !this.token) return;
        this.formTarget.querySelectorAll('[aria-invalid]').forEach(field => field.removeAttribute('aria-invalid'));
        this.formTarget.querySelectorAll('.field-errors').forEach(error => { error.textContent = ''; });
        this.buttonTarget.disabled = true;
        this.formTarget.setAttribute('aria-busy', 'true');
        this.buttonTarget.textContent = 'Activation en cours…';
        try {
            const { response, data } = await this.post(this.acceptValue, new FormData(this.formTarget));
            if (response.status === 201) {
                this.token = null;
                this.formTarget.reset();
                this.formTarget.hidden = true;
                this.message('Votre compte est activé. Connectez-vous avec votre adresse e-mail et votre mot de passe.', false);
                return;
            }
            const knownError = [400, 403, 422, 429].includes(response.status);
            this.message(knownError ? (data.message || 'Vérifiez les informations saisies.') : 'L’activation est momentanément indisponible. Réessayez plus tard.', true);
            for (const [name, text] of Object.entries(data.errors || {})) {
                const field = this.formTarget.elements.namedItem(name);
                const error = this.formTarget.querySelector('[id="' + CSS.escape(name) + '-error"]');
                if (field && error) {
                    error.textContent = String(text);
                    field.setAttribute('aria-invalid', 'true');
                    field.setAttribute('aria-describedby', error.id);
                }
            }
            if (response.status === 400) {
                this.formTarget.hidden = true;
                this.message('Cette invitation n’est plus disponible. Demandez un nouveau lien à votre responsable.', true);
            }
        } catch (error) {
            if (error.name !== 'AbortError') this.message('La connexion a été interrompue. Si le compte a déjà été activé, essayez de vous connecter ; sinon, rouvrez le lien d’invitation.', true);
        } finally {
            this.formTarget.querySelectorAll('[name="password"], [name="passwordConfirmation"]').forEach(field => { field.value = ''; });
            this.formTarget.removeAttribute('aria-busy');
            this.buttonTarget.disabled = false;
            this.buttonTarget.textContent = 'Activer mon compte';
        }
    }

    message(text, error) {
        this.feedbackTarget.textContent = text;
        this.feedbackTarget.className = 'alert alert--' + (error ? 'danger' : 'success');
        this.feedbackTarget.hidden = false;
        this.feedbackTarget.setAttribute('role', error ? 'alert' : 'status');
        this.feedbackTarget.focus();
    }
}
