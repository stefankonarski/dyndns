/*
 * Welcome to your app's main JavaScript file!
 *
 * We recommend including the built version of this JavaScript file
 * (and its CSS file) in your base layout (base.html.twig).
 */

// any CSS you import will output into a single css file (app.css in this case)
import './styles/app.css';

document.querySelectorAll('[data-confirm]').forEach(button => {
    button.addEventListener('click', event => {
        if (!window.confirm(button.dataset.confirm)) event.preventDefault();
    });
});

document.querySelectorAll('form[data-passkey]').forEach(form => {
    const button = form.querySelector('button');
    const message = form.querySelector('[role=alert]');
    const create = form.dataset.passkey === 'create';
    if (!window.PublicKeyCredential?.parseCreationOptionsFromJSON || !PublicKeyCredential.parseRequestOptionsFromJSON) {
        button.disabled = true;
        message.textContent = 'Passkeys benötigen HTTPS und einen aktuellen Browser.';
        return;
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (button.disabled) return;
        button.disabled = true;
        message.textContent = '';
        try {
            const response = await fetch(form.dataset.options, {
                method: 'POST',
                body: new URLSearchParams({_csrf_token: form.elements._csrf_token.value}),
            });
            if (!response.ok) throw new Error();
            const options = await response.json();
            const credential = create
                ? await navigator.credentials.create({publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(options)})
                : await navigator.credentials.get({publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(options)});
            form.elements.credential.value = JSON.stringify(credential.toJSON());
            form.submit();
        } catch {
            message.textContent = 'Passkey-Vorgang abgebrochen oder nicht möglich. Bitte versuche es erneut.';
            button.disabled = false;
        }
    });
});

const printButton = document.querySelector('[data-print]');
if (printButton) {
    printButton.addEventListener('click', () => window.print());
    window.addEventListener('pagehide', () => document.querySelector('.recovery-sheet ol')?.remove());
}
