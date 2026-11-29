import { Controller } from '@hotwired/stimulus';

/*
 * Copies the `text` value, or else the text of the `source` target, when
 * the button is used, and says so for a moment by showing the `done`
 * target in place of the `idle` one. A `text` value that is an address
 * relative to the page (`#comment-12`) is copied as an absolute one.
 *
 * A button that only has a tooltip to say it with names the words as its
 * `said` param: they take the place of its tooltip for that moment, and
 * the tooltip of the page (`tooltip` controller) is asked to show them.
 *
 * <button title="Copy" data-action="clipboard#copy" data-clipboard-said-param="Copied">
 */
export default class extends Controller {
    static targets = ['source', 'idle', 'done'];
    static values = { text: String };

    async copy(event) {
        // read now: an event has no current target left once its handler waited
        const button = event.currentTarget;
        const said = event.params.said;
        await navigator.clipboard.writeText(this.hasTextValue ? new URL(this.textValue, window.location.href).href : this.sourceTarget.textContent.trim());
        this.toggle(true);
        if (said) {
            this.say(button, said);
        }
        clearTimeout(this.timeout);
        this.timeout = setTimeout(() => {
            this.toggle(false);
            this.unsay();
        }, 2000);
    }

    disconnect() {
        clearTimeout(this.timeout);
        this.unsay();
    }

    toggle(done) {
        this.idleTargets.forEach((element) => { element.hidden = done; });
        this.doneTargets.forEach((element) => { element.hidden = !done; });
    }

    /* The tooltip reads `data-tip`, where it puts a `title` aside, and comes when the pointer does. */
    say(button, text) {
        this.told ??= { button, tip: button.dataset.tip ?? button.getAttribute('title') ?? '' };
        button.removeAttribute('title');
        button.dataset.tip = text;
        button.dispatchEvent(new PointerEvent('pointerover', { bubbles: true }));
    }

    unsay() {
        if (this.told) {
            this.told.button.dataset.tip = this.told.tip;
            this.told = null;
        }
    }
}
