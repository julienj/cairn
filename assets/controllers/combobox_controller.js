import { Controller } from '@hotwired/stimulus';
import { folded } from '../search_text.js';

/*
 * A text field with suggestions: the list opens on focus and narrows as
 * the user types; arrows move, Enter or a click fills the field with the
 * suggestion, Escape, Tab or a click outside closes. What is typed and
 * matches nothing stays: a suggestion is a shortcut, not a constraint.
 * The document is listened to only while the list is open.
 *
 * <div data-controller="combobox">
 *   <input data-combobox-target="input" data-action="input->combobox#filter focus->combobox#open keydown->combobox#navigate">
 *   <ul data-combobox-target="list" hidden>
 *     <li><button data-combobox-target="option" data-action="combobox#choose">Maison Dupont</button></li>
 *   </ul>
 * </div>
 */
let serial = 0;

export default class extends Controller {
    static targets = ['input', 'list', 'option'];

    connect() {
        this.active = -1;
        // the field says which list is its own, and which option the arrows reached: a screen reader reads it
        serial += 1;
        this.listTarget.id ||= `combobox-${serial}`;
        this.optionTargets.forEach((option, index) => {
            option.id ||= `${this.listTarget.id}-${index}`;
        });
        this.inputTarget.setAttribute('aria-controls', this.listTarget.id);
        this.onDocumentClick = (event) => {
            if (!this.element.contains(event.target)) {
                this.close();
            }
        };
    }

    disconnect() {
        document.removeEventListener('click', this.onDocumentClick);
    }

    open() {
        this.filter();
    }

    filter() {
        const text = folded(this.inputTarget.value.trim());
        let visible = 0;
        for (const option of this.optionTargets) {
            const matches = folded(option.textContent.trim()).includes(text);
            option.parentElement.hidden = !matches;
            option.removeAttribute('aria-selected');
            visible += matches ? 1 : 0;
        }
        this.inputTarget.removeAttribute('aria-activedescendant');
        this.active = -1;
        visible > 0 ? this.show() : this.close();
    }

    navigate(event) {
        if (event.key === 'Escape' || event.key === 'Tab') {
            if (event.key === 'Escape' && this.isOpen) {
                // so that what holds the field (a dialog) does not close with the list
                event.preventDefault();
            }
            this.close();

            return;
        }
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End', 'Enter'].includes(event.key)) {
            return;
        }
        if ((event.key === 'Home' || event.key === 'End') && this.active < 0) {
            // the caret moves in the text until an option is reached
            return;
        }
        const options = this.visibleOptions;
        if (event.key === 'Enter') {
            if (this.isOpen && this.active >= 0 && options[this.active]) {
                event.preventDefault();
                this.pick(options[this.active]);
            }

            return;
        }
        if (options.length === 0) {
            return;
        }
        event.preventDefault();
        if (!this.isOpen) {
            this.show();
        }
        this.active = {
            ArrowDown: Math.min(this.active + 1, options.length - 1),
            ArrowUp: Math.max(this.active - 1, 0),
            Home: 0,
            End: options.length - 1,
        }[event.key];
        options.forEach((option, index) => {
            if (index === this.active) {
                option.setAttribute('aria-selected', 'true');
                this.inputTarget.setAttribute('aria-activedescendant', option.id);
                option.scrollIntoView({ block: 'nearest' });
            } else {
                option.removeAttribute('aria-selected');
            }
        });
    }

    choose(event) {
        this.pick(event.currentTarget);
    }

    pick(option) {
        this.inputTarget.value = option.textContent.trim();
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.close();
        this.inputTarget.focus();
    }

    show() {
        this.listTarget.hidden = false;
        this.inputTarget.setAttribute('aria-expanded', 'true');
        document.addEventListener('click', this.onDocumentClick);
    }

    close() {
        document.removeEventListener('click', this.onDocumentClick);
        this.listTarget.hidden = true;
        this.inputTarget.setAttribute('aria-expanded', 'false');
        this.inputTarget.removeAttribute('aria-activedescendant');
        this.optionTargets.forEach((option) => option.removeAttribute('aria-selected'));
        this.active = -1;
    }

    get isOpen() {
        return !this.listTarget.hidden;
    }

    get visibleOptions() {
        return this.optionTargets.filter((option) => !option.parentElement.hidden);
    }
}
