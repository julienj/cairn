/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { lowlight, toNodes } from '../highlighting.js';

/*
 * Colours a code block of a rendered text (MarkdownRenderer puts it on
 * the `<code>` of a block that names a language). The server sends the
 * code as text; a live component that redraws writes it again
 * (`data-skip-morph`: morphed, our spans would stay beside the text), so
 * the block is painted again whenever something else than us changed it.
 * Lazy: the highlighter is only fetched on a page that shows code.
 */
export default class extends Controller {
    connect() {
        this.observer = new MutationObserver(() => this.paint());
        this.paint();
    }

    disconnect() {
        this.observer.disconnect();
    }

    paint() {
        const language = /(?:^|\s)language-(\S+)/.exec(this.element.className)?.[1];
        if (!language || !lowlight.registered(language)) {
            return;
        }
        // Our own changes are not ones to answer.
        this.observer.disconnect();
        this.element.replaceChildren(...toNodes(lowlight.highlight(language, this.element.textContent)));
        this.observer.observe(this.element, { childList: true, characterData: true, subtree: true });
    }
}
