import { Controller } from '@hotwired/stimulus';

/*
 * Brings the caret to a field when its key is pressed anywhere on the
 * page: the search of a list, reached without the pointer. The key is
 * left alone while something is being typed, and with a modifier, which
 * is the browser's or another shortcut's.
 *
 * <label data-controller="hotkey" data-hotkey-key-value="/">
 *   <input type="search">
 * </label>
 */
export default class extends Controller {
    static values = { key: String };

    connect() {
        this.press = this.press.bind(this);
        document.addEventListener('keydown', this.press);
    }

    disconnect() {
        document.removeEventListener('keydown', this.press);
    }

    press(event) {
        if (event.key !== this.keyValue || event.defaultPrevented || event.metaKey || event.ctrlKey || event.altKey) {
            return;
        }
        const typing = event.target instanceof HTMLElement
            && (event.target.isContentEditable || event.target.matches('input, textarea, select'));
        const field = this.element.matches('input, textarea') ? this.element : this.element.querySelector('input, textarea');
        if (typing || !field) {
            return;
        }
        event.preventDefault();
        field.focus();
        field.select();
    }
}
