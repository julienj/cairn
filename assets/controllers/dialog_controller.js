import { Controller } from '@hotwired/stimulus';

/*
 * A modal: the first field in sight gets the focus when it opens (not the
 * search of a list still closed), the first one refused when the form
 * comes back with errors; Escape presses the `close` target,
 * unless it just closed a list open inside the modal. Rendered by a live
 * component, that target carries the live action that closes it.
 * Rendered by a page into the `modal`
 * Turbo frame, its closing links call `dismiss`, which empties the frame
 * without a request; when the page was opened at the address of the
 * dialog (the frame was never loaded), the link is followed instead.
 *
 * While it is open the Tab key stays inside: past its last stop it comes
 * back to the first, and the other way round. Closed, it gives the focus
 * back to what opened it, when that is still on the page.
 */
const STOPS = 'a[href], button, input:not([type=hidden]), select, textarea, [tabindex], [contenteditable="true"]';

/* What opened the dialog last drawn, for the one that replaces it in the same place. */
let lastOpener = null;

export default class extends Controller {
    static targets = ['close'];

    connect() {
        // what had the focus when the dialog came, unless something already moved it inside
        const active = document.activeElement;
        if (this.element.contains(active)) {
            this.opener = null;
        } else if (active && active !== document.body) {
            this.opener = active;
        } else {
            // drawn again after a refusal: the dialog it replaces took the focus away with it
            this.opener = lastOpener?.isConnected ? lastOpener : null;
        }
        lastOpener = this.opener;
        this.onTab = (event) => this.keep(event);
        document.addEventListener('keydown', this.onTab);
        const fields = [...this.element.querySelectorAll('select, input:not([type=hidden]), textarea')].filter((candidate) => candidate.getClientRects().length > 0);
        const field = fields.find((candidate) => 'true' === candidate.getAttribute('aria-invalid')) ?? fields[0];
        (field ?? (this.hasCloseTarget ? this.closeTarget : null))?.focus();
    }

    disconnect() {
        document.removeEventListener('keydown', this.onTab);
        // only when the focus was lost with the dialog: whoever closed it may have put it somewhere
        const lost = !document.activeElement || document.activeElement === document.body || !document.activeElement.isConnected;
        if (lost && this.opener?.isConnected) {
            this.opener.focus();
        }
    }

    keep(event) {
        if ('Tab' !== event.key || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }
        const active = document.activeElement;
        // a dialog opened over this one keeps the key for itself
        const other = active?.closest?.('[data-controller~="dialog"]');
        if (other && other !== this.element) {
            return;
        }
        const stops = [...this.element.querySelectorAll(STOPS)].filter(
            (element) => !element.disabled && element.tabIndex >= 0 && element.getClientRects().length > 0,
        );
        if (0 === stops.length) {
            return;
        }
        const first = stops[0];
        const last = stops[stops.length - 1];
        const outside = !this.element.contains(active);
        if (event.shiftKey ? outside || active === first : outside || active === last) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        }
    }

    close(event) {
        // a browser picking an autofill suggestion sends a keydown without a key, which the `esc` filter lets through
        if (event && event.key !== 'Escape') {
            return;
        }
        // Escape belongs to the list open inside the modal (a picker, a menu), whichever of the two hears it first
        if (event && (event.defaultPrevented || this.element.querySelector('[aria-expanded="true"]'))) {
            return;
        }
        if (this.hasCloseTarget) {
            this.closeTarget.click();
        }
    }

    dismiss(event) {
        const frame = this.element.closest('turbo-frame');
        if (!frame || !frame.hasAttribute('src')) {
            return;
        }
        event.preventDefault();
        // without `src` the same link loads the frame again
        frame.removeAttribute('src');
        frame.replaceChildren();
    }
}
