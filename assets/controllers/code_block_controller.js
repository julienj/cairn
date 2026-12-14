/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * A code block of a rendered text (Markdown/CodeBlockRenderer puts it on
 * the `<pre>`): a button to copy it, a copy of the one `Ui:CodeCopy`
 * holds, which the `clipboard` controller of the same `<pre>` answers;
 * and its colours when it names a language the highlighter knows, which
 * is only fetched then. The server sends the code as text; a live
 * component that redraws writes it again (`data-skip-morph`: morphed, our
 * spans would stay beside the text), so the block is painted again
 * whenever something else than us changed it.
 */
export default class extends Controller {
    static targets = ['code'];

    connect() {
        const template = document.querySelector('template[data-code-copy-template]');
        if (template) {
            this.button = template.content.firstElementChild.cloneNode(true);
            this.element.append(this.button);
        }
        this.observer = new MutationObserver(() => this.paint());
        this.paint();
    }

    disconnect() {
        this.observer.disconnect();
        this.button?.remove();
    }

    async paint() {
        const language = /(?:^|\s)language-(\S+)/.exec(this.codeTarget.className)?.[1];
        if (!language) {
            return;
        }
        const { lowlight, toNodes } = await import('../highlighting.js');
        if (!lowlight.registered(language) || !this.element.isConnected) {
            return;
        }
        // Our own changes are not ones to answer.
        this.observer.disconnect();
        this.codeTarget.replaceChildren(...toNodes(lowlight.highlight(language, this.codeTarget.textContent)));
        this.observer.observe(this.codeTarget, { childList: true, characterData: true, subtree: true });
    }
}
