import { Controller } from '@hotwired/stimulus';

/*
 * A panel sliding in from the right, with a backdrop. Escape closes it; the
 * `focus` target receives the focus when it opens. Closed, the panel is
 * `inert`, so that the keyboard does not wander in what is off the screen,
 * and the focus goes back to what opened it.
 */
export default class extends Controller {
    static targets = ['panel', 'backdrop', 'focus'];

    connect() {
        this.onKeydown = (event) => {
            if (event.key === 'Escape') {
                this.close();
            }
        };
        document.addEventListener('keydown', this.onKeydown);
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
    }

    open() {
        this.opener = document.activeElement;
        this.panelTarget.inert = false;
        this.panelTarget.classList.remove('translate-x-full');
        this.backdropTarget.classList.remove('hidden');
        if (this.hasFocusTarget) {
            this.focusTarget.focus();
        }
    }

    close() {
        if (this.panelTarget.inert) {
            return;
        }
        const inside = this.panelTarget.contains(document.activeElement);
        this.panelTarget.inert = true;
        this.panelTarget.classList.add('translate-x-full');
        this.backdropTarget.classList.add('hidden');
        if (inside && this.opener?.isConnected) {
            this.opener.focus();
        }
    }
}
