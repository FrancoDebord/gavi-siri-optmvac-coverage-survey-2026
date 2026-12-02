import { toast } from '../lib/dialog';

/** Gestion d'un espace photos : boutons de copie du lien, du code PIN et du message à partager (data-copy-text). */
export default function photoProjectsPage() {
    // Envoi des documents par e-mail : l'objet proposé suit le choix (factures, rapports, les deux), sauf s'il a été modifié.
    const subject = document.querySelector('[data-mail-subject]');
    const choices = document.querySelectorAll('[data-mail-type]');
    let proposed = [...choices].find((c) => c.checked)?.dataset.subject ?? subject?.value;
    // Autre adresse d'expéditeur : saisir l'adresse coche « Autre adresse ».
    document.querySelector('[data-sender-email]')?.addEventListener('input', () => {
        const other = document.getElementById('sender-autre');
        if (other) other.checked = true;
    });
    choices.forEach((choice) => choice.addEventListener('change', () => {
        if (subject && subject.value === proposed) subject.value = choice.dataset.subject;
        proposed = choice.dataset.subject;
    }));

    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-copy-text]');
        if (!button) return;
        try {
            await navigator.clipboard.writeText(button.dataset.copyText);
            toast('Copié dans le presse-papiers.');
        } catch {
            window.prompt('Copiez le texte :', button.dataset.copyText);
        }
    });
}
