/*
 * Copy buttons: a click on [data-copy-value] copies its value. The button is un-hidden only when the
 * Clipboard API exists; it then reads data-copied-label for two seconds and [data-copy-status] announces
 * data-copied-status. Enhancement only: without this module the values are text to select.
 */
const COPIED_MS = 2000;

const status = document.querySelector('[data-copy-status]');

if (navigator.clipboard?.writeText) {
    for (const button of document.querySelectorAll('[data-copy-value]')) {
        const label = button.querySelector('.btn__label') ?? button;
        const original = label.textContent;
        let resetTimer = null;
        button.hidden = false;
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(button.dataset.copyValue);
            } catch {
                return;
            }
            label.textContent = button.dataset.copiedLabel ?? original;
            if (status) {
                status.textContent = button.dataset.copiedStatus ?? '';
            }
            window.clearTimeout(resetTimer);
            resetTimer = window.setTimeout(() => {
                label.textContent = original;
                if (status) {
                    status.textContent = '';
                }
            }, COPIED_MS);
        });
    }
}
