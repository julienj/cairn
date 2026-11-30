import { Controller } from '@hotwired/stimulus';

/*
 * A form that was refused comes back with its fields marked
 * (`aria-invalid`, written by the form theme): the first one gets the
 * focus, so that the keyboard is where there is something to correct
 * and a screen reader reads the error tied to it. On the body, which
 * every page render replaces; a dialog does the same for its own fields.
 *
 * <body data-controller="first-error">
 */
export default class extends Controller {
    connect() {
        const first = this.element.querySelector('[aria-invalid="true"]');
        if (first?.matches('input, select, textarea, button') && first.getClientRects().length > 0) {
            first.focus();
        }
    }
}
