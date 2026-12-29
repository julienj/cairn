import { Controller } from '@hotwired/stimulus';

/*
 * Asks again before something is lost (Ui:Confirm, once on every page).
 * What carries `data-confirm`, the question, is held when pressed: the
 * click is stopped before anything hears it, and a dialog cloned from the
 * template asks, named after what was pressed. Confirmed, the same
 * element is pressed again and let through, so whatever it does is done
 * as if nothing had asked: a form sent, a live action, a link followed.
 *
 * <button data-confirm="Delete this release for good?">Delete the release</button>
 *
 * The button that confirms says what was pressed (its text, else its
 * accessible name), or `data-confirm-label`. The focus starts on the
 * button that gives up, and goes back to what was pressed, or to the
 * button of its menu, which closed when the focus left it. Escape gives
 * up here and nowhere else: a dialog under this one stays open.
 */
export default class extends Controller {
    static targets = ['template', 'dialog', 'message', 'accept', 'cancel'];

    ask(event) {
        const pressed = event.target instanceof Element ? event.target.closest('[data-confirm]') : null;
        if (!pressed || pressed.disabled) {
            return;
        }
        if (this.confirmed === pressed) {
            this.confirmed = null;

            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (this.hasDialogTarget || !this.hasTemplateTarget) {
            return;
        }

        this.pressed = pressed;
        this.element.append(this.templateTarget.content.cloneNode(true));
        const label = pressed.dataset.confirmLabel || pressed.textContent.trim() || pressed.getAttribute('aria-label') || '';
        // the title of a Ui:Dialog: its heading, and the name of the dialog
        this.dialogTarget.querySelector('h2').textContent = label;
        this.dialogTarget.querySelector('[role="dialog"]').setAttribute('aria-label', label);
        this.messageTarget.textContent = pressed.dataset.confirm;
        this.acceptTarget.append(label);
        this.cancelTarget.focus();
    }

    accept() {
        const pressed = this.pressed;
        this.close();
        if (pressed?.isConnected) {
            this.confirmed = pressed;
            pressed.click();
            this.confirmed = null;
        }
    }

    cancel(event) {
        // a browser picking an autofill suggestion sends a keydown without a key, which the `esc` filter lets through
        if (!this.hasDialogTarget || ('keydown' === event?.type && 'Escape' !== event.key)) {
            return;
        }
        // the dialog under this one would close with the same key
        event?.preventDefault();
        event?.stopImmediatePropagation();
        const pressed = this.pressed;
        this.close();
        const shown = pressed?.getClientRects().length > 0;
        (shown ? pressed : pressed?.closest('[data-controller~="dropdown"]')?.querySelector('[aria-expanded]'))?.focus();
    }

    close() {
        this.dialogTarget.remove();
        this.pressed = null;
    }
}
