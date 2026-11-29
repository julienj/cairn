import { Controller } from '@hotwired/stimulus';

/*
 * One tooltip for the whole page, in place of the browser's: quick, the
 * same everywhere, and shown to the keyboard as to the pointer. Its bubble
 * is the `template` target (Ui:Tooltip), copied once. It reads
 * what the templates already say: the `title` of an element is taken when
 * the pointer or the focus reaches it, and given back when they leave. In
 * between it is put aside, with the titles of what holds the element, so
 * that the browser does not show its own as well. Nothing stays changed
 * on the page: what a live component redraws is read again the same way.
 * `data-kbd="⌘ B"` adds the keys of a shortcut after the text, and
 * `data-tip`, set by another controller for a moment, is shown in place
 * of the title.
 *
 * The first tooltip waits a moment; the next ones, while the pointer goes
 * from one to another, do not.
 *
 * <div data-controller="tooltip"><template data-tooltip-target="template">…</template></div>
 */
const DELAY = 450;
const WARM = 400;

export default class extends Controller {
    static targets = ['template'];

    owner = null;
    held = [];
    shown = false;

    connect() {
        this.over = (event) => this.enter(event.target, true);
        this.focus = (event) => this.enter(event.target, false);
        this.leave = () => this.hide();
        document.addEventListener('pointerover', this.over);
        document.addEventListener('focusin', this.focus);
        ['focusout', 'pointerdown', 'keydown'].forEach((type) => document.addEventListener(type, this.leave));
        window.addEventListener('scroll', this.leave, true);
    }

    disconnect() {
        this.hide();
        this.bubble?.remove();
        this.bubble = null;
        document.removeEventListener('pointerover', this.over);
        document.removeEventListener('focusin', this.focus);
        ['focusout', 'pointerdown', 'keydown'].forEach((type) => document.removeEventListener(type, this.leave));
        window.removeEventListener('scroll', this.leave, true);
    }

    enter(target, pointer) {
        if (!(target instanceof Element) || this.stays(target)) {
            return;
        }
        // first, so that what was put aside is back where the next owner is looked for
        this.hide();
        const owner = target.closest('[title], [data-tip]');
        if (!owner || (!pointer && !owner.matches(':focus-visible'))) {
            return;
        }
        this.owner = owner;
        const text = this.hold(owner);
        if (text === '' || owner.matches('[aria-expanded="true"]')) {
            return;
        }
        this.timer = setTimeout(() => this.show(owner, text), pointer && Date.now() - (this.shownAt ?? 0) > WARM ? DELAY : 0);
    }

    /*
     * Whether the pointer or the focus is still on what the tooltip is
     * about: inside it, and on nothing there that has a title of its own.
     */
    stays(target) {
        if (!this.owner?.contains(target)) {
            return false;
        }
        const near = target.closest('[title], [data-tip]');

        return !near || near.contains(this.owner);
    }

    /*
     * Puts aside the `title` of an element and of what holds it, and says
     * what to show: nothing when the title only repeats what is written
     * there or beside it (the name next to an avatar), unless that text is
     * cut: a title is then how it is read whole. An element that had no
     * other name keeps this one for a screen reader meanwhile.
     */
    hold(owner) {
        const title = owner.getAttribute('title');
        for (let element = owner; element; element = element.parentElement) {
            const own = element.getAttribute('title');
            if (own === null) {
                continue;
            }
            const named = element.textContent.trim() === '' && !element.hasAttribute('aria-label') && own.trim() !== '';
            element.removeAttribute('title');
            if (named) {
                element.setAttribute('aria-label', own);
            }
            this.held.push({ element, title: own, named });
        }
        if (owner.dataset.tip) {
            return owner.dataset.tip;
        }
        if (title === null || title.trim() === '') {
            return '';
        }
        const cut = [owner, ...owner.querySelectorAll('*')].some((element) => element.scrollWidth > element.clientWidth);
        const beside = (owner.parentElement?.textContent ?? '').replace(owner.textContent, '');
        const repeats = owner.textContent.trim() === title.trim() || beside.includes(title);

        return repeats && !cut ? '' : title;
    }

    /* Gives back what `hold()` put aside, unless the page wrote a title again since. */
    release() {
        this.held.forEach(({ element, title, named }) => {
            if (!element.hasAttribute('title')) {
                element.setAttribute('title', title);
            }
            if (named && element.getAttribute('aria-label') === title) {
                element.removeAttribute('aria-label');
            }
        });
        this.held = [];
    }

    show(owner, text) {
        if (!owner.isConnected) {
            return;
        }
        this.bubble ??= this.build();
        this.bubble.replaceChildren(document.createTextNode(text));
        (owner.dataset.kbd ?? '').split(' ').filter(Boolean).forEach((key) => {
            const kbd = document.createElement('kbd');
            kbd.textContent = key;
            this.bubble.append(kbd);
        });
        this.bubble.hidden = false;
        this.shown = true;
        const box = owner.getBoundingClientRect();
        const size = this.bubble.getBoundingClientRect();
        const above = box.top - size.height - 7;
        this.bubble.style.top = `${above < 6 ? box.bottom + 7 : above}px`;
        this.bubble.style.left = `${Math.min(Math.max(6, box.left + box.width / 2 - size.width / 2), window.innerWidth - size.width - 6)}px`;
        // the next frame, for the bubble to ease in; it may be hidden again by then
        this.frame = requestAnimationFrame(() => this.shown && this.bubble?.setAttribute('data-open', ''));
    }

    hide() {
        clearTimeout(this.timer);
        cancelAnimationFrame(this.frame);
        if (this.shown) {
            this.shown = false;
            this.shownAt = Date.now();
            this.bubble.removeAttribute('data-open');
            this.bubble.hidden = true;
        }
        this.release();
        this.owner = null;
    }

    build() {
        const bubble = this.templateTarget.content.firstElementChild.cloneNode(true);
        document.body.append(bubble);

        return bubble;
    }
}
