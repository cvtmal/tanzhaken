/*
 * Payment links (payments/_owing, payments/link). Every text comes from the page (S7).
 * [data-copy] is what to copy, [data-share] the message for the share sheet.
 * - Phones with a share sheet: the control becomes "Send link" and opens it (WhatsApp, Mail, Copy).
 * - Elsewhere it copies and says so for a moment (data-copied-label).
 * - Without this module, or when copying is refused, the link leads to the page with the link in a field.
 */
const COPIED_MS = 2000;
const canShare = typeof navigator.share === 'function' && window.matchMedia('(pointer: coarse)').matches;
const canCopy = typeof navigator.clipboard?.writeText === 'function';

if (canShare || canCopy) {
    for (const control of document.querySelectorAll('[data-copy]')) {
        const label = control.querySelector('.btn__label');
        const original = canShare ? control.dataset.shareLabel : label.textContent;
        let reset = null;
        label.textContent = original;
        label.setAttribute('aria-live', 'polite');
        control.hidden = false;

        control.addEventListener('click', async (event) => {
            event.preventDefault();
            try {
                if (canShare) {
                    await navigator.share({ text: control.dataset.share });
                    return;
                }
                await navigator.clipboard.writeText(control.dataset.copy);
                label.textContent = control.dataset.copiedLabel;
                window.clearTimeout(reset);
                reset = window.setTimeout(() => {
                    label.textContent = original;
                }, COPIED_MS);
            } catch (error) {
                if (error.name !== 'AbortError' && control.href) {
                    window.location.assign(control.href);
                }
            }
        });
    }
}
