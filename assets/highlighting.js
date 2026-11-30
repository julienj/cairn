import { common, createLowlight } from 'lowlight';
import dockerfile from 'highlight.js/lib/languages/dockerfile';
import nginx from 'highlight.js/lib/languages/nginx';
import twig from 'highlight.js/lib/languages/twig';

/*
 * The one highlighter of code blocks, shared by the editor and by the
 * text once rendered (code-highlight controller), so that a block reads
 * the same while it is written and afterwards. A block is coloured only
 * when it names a language known here; nothing is ever guessed.
 */
export const lowlight = createLowlight({ ...common, dockerfile, nginx, twig });

/* For the editor, whose plugin would otherwise guess the language of a block that names none. */
export const declaredOnly = { ...lowlight, highlightAuto: () => ({ children: [] }) };

/* What the editor offers, by the name the markdown keeps (```php). */
export const LANGUAGES = lowlight.listLanguages().sort();

/* The tree lowlight answers, as nodes of the page: text and spans, never HTML read from a string. */
export const toNodes = (tree) =>
    tree.children.map((child) => {
        if ('text' === child.type) {
            return document.createTextNode(child.value);
        }
        const span = document.createElement('span');
        span.className = (child.properties?.className ?? []).join(' ');
        span.append(...toNodes(child));

        return span;
    });
