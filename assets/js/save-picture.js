/*
 * "Save the code as a picture" on iPhone and iPad. Safari puts a download into Files, but a banking app
 * offers the photos; the share sheet has "Save Image" (and the banking app itself, if it takes pictures).
 * The picture is fetched before the click, because Safari opens the sheet only directly after a tap.
 * `navigator.standalone` exists on Apple's Safari only; the touch check leaves the Mac out.
 * Enhancement only: everywhere else, and when anything fails, the link downloads the picture.
 */
const FILE_NAME = 'payment-code.png';

const prepare = async (root) => {
    const link = root.querySelector('a[download]');
    if (!link) {
        return;
    }
    const response = await fetch(link.href);
    if (!response.ok) {
        return;
    }
    const files = [new File([await response.blob()], FILE_NAME, { type: 'image/png' })];
    if (!navigator.canShare({ files })) {
        return;
    }

    link.addEventListener('click', async (event) => {
        event.preventDefault();
        try {
            await navigator.share({ files });
        } catch (error) {
            if (error.name !== 'AbortError') {
                window.location.assign(link.href);
            }
        }
    });
    const hint = root.querySelector('[data-save-picture-ios]');
    if (hint) {
        hint.hidden = false;
    }
};

if ('standalone' in navigator && navigator.maxTouchPoints > 1 && navigator.canShare) {
    for (const root of document.querySelectorAll('[data-save-picture]')) {
        prepare(root).catch(() => {});
    }
}
