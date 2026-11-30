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
 */
export default class extends Controller {
    static targets = ['close'];

    connect() {
        const fields = [...this.element.querySelectorAll('select, input:not([type=hidden]), textarea')].filter((candidate) => candidate.getClientRects().length > 0);
        const field = fields.find((candidate) => 'true' === candidate.getAttribute('aria-invalid')) ?? fields[0];
        (field ?? (this.hasCloseTarget ? this.closeTarget : null))?.focus();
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
