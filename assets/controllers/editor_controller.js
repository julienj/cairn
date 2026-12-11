/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Editor, Extension } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { Markdown } from '@tiptap/markdown';
import Mention from '@tiptap/extension-mention';
import Image from '@tiptap/extension-image';
import { Placeholder } from '@tiptap/extensions';
import CodeBlockLowlight from '@tiptap/extension-code-block-lowlight';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import { LANGUAGES, declaredOnly } from '../highlighting.js';

/*
 * Rich editor over a markdown textarea (Ui:Form:Editor). The textarea,
 * hidden, stays the value: forms submit it and live components bind it
 * with data-model; every change writes the markdown back and fires
 * `input`. `#` suggests issues (`#MD-SPT-12`), `@` people
 * (`@[Claire Martin](user:12)`), pasted markdown is read as such, pasted
 * or dropped images are uploaded,
 * other files offered to the page as `editor:files`. A code block
 * names its language in a menu of its corner and is coloured as it will
 * be once saved (highlighting.js). The address of a link is asked in a
 * small panel under the text it is put on (the button, or Mod+K), where
 * a link that exists is changed or taken off.
 * Mod+Enter and Escape are dispatched as `editor:submit` and
 * `editor:cancel` for the page to act on; `reset` empties it when the
 * page asks (a comment was posted). The text is a named field for a
 * screen reader: it takes the `aria-*` written on the root, and the label
 * written for the `id` of the root, which a click brings the caret from.
 * The toolbar is one stop of the Tab key (`roam`). Lazy: TipTap and ProseMirror
 * are only fetched on a page that has an editor.
 */

/*
 * Only the attachments of this instance are drawn as images, as on the
 * page that shows the text (MarkdownRenderer): a remote image would tell
 * its host who opens the editor. Another address is drawn as its text;
 * the markdown written back is left as it was.
 */
const ATTACHMENT_URL = /^\/attachments\/[0-9a-f-]{36}\/[A-Za-z0-9._-]+$/i;

const AttachmentImage = Image.extend({
    renderHTML({ HTMLAttributes }) {
        if (ATTACHMENT_URL.test(HTMLAttributes.src ?? '')) {
            return this.parent({ HTMLAttributes });
        }

        return ['span', { class: 'text-muted' }, String(HTMLAttributes.src ?? '')];
    },
});

/*
 * What tells a pasted text is markdown with blocks in it: a list, a
 * title, a quote, a fence. A text without any is left to the editor, which
 * keeps its lines as they are (a log, an address).
 */
const MARKDOWN_BLOCK = /^ {0,3}(?:[-*+] +\S|\d{1,9}[.)] +\S|#{1,6} +\S|> ?\S|```|~~~)/m;

const COMMANDS = {
    bold: (chain) => chain.toggleBold(),
    italic: (chain) => chain.toggleItalic(),
    strike: (chain) => chain.toggleStrike(),
    code: (chain) => chain.toggleCode(),
    bulletList: (chain) => chain.toggleBulletList(),
    orderedList: (chain) => chain.toggleOrderedList(),
    taskList: (chain) => chain.toggleTaskList(),
    blockquote: (chain) => chain.toggleBlockquote(),
    codeBlock: (chain) => chain.toggleCodeBlock(),
};

/*
 * A code block with the menu of its language in its corner, shown when
 * the block is hovered or holds the caret (always on a touch screen): the language
 * is what the markdown writes after the fence (```php), and a name the
 * highlighter does not know is kept as it was typed.
 */
const codeBlock = (labels) =>
    CodeBlockLowlight.extend({
        addNodeView() {
            return ({ node, editor, getPos }) => {
                const dom = document.createElement('div');
                dom.className = 'group/code relative';
                const select = document.createElement('select');
                select.contentEditable = 'false';
                select.setAttribute('aria-label', labels.language);
                select.className = 'absolute right-1.5 top-1.5 z-10 rounded border-0 bg-transparent py-0.5 pl-2 pr-7 font-sans text-xs text-code-comment opacity-0 transition-opacity hover:text-code-text focus:text-code-text focus:opacity-100 focus:ring-1 focus:ring-focus group-hover/code:opacity-100 group-data-caret/code:opacity-100 [@media(hover:none)]:opacity-100';
                const pre = document.createElement('pre');
                const code = document.createElement('code');
                pre.append(code);
                dom.append(select, pre);

                // The options are built again when the language changes, not at each key typed in the block.
                let shown;
                const show = (language) => {
                    select.disabled = !editor.isEditable;
                    if (language === shown) {
                        return;
                    }
                    shown = language;
                    const names = !language || LANGUAGES.includes(language) ? LANGUAGES : [language, ...LANGUAGES];
                    select.replaceChildren(new Option(labels.plain, ''), ...names.map((name) => new Option(name, name)));
                    select.value = language ?? '';
                };
                show(node.attrs.language);
                // The menu stays while the caret is in the block: nobody finds it by hovering what they are typing in.
                const caret = () => {
                    const { $from } = editor.state.selection;
                    dom.toggleAttribute('data-caret', editor.isFocused && $from.parent.type === node.type && $from.before() === getPos());
                };
                editor.on('transaction', caret);
                select.addEventListener('change', () => {
                    editor.commands.command(({ tr }) => {
                        tr.setNodeMarkup(getPos(), undefined, { language: select.value || null });
                        return true;
                    });
                });

                return {
                    dom,
                    contentDOM: code,
                    update: (updated) => {
                        if (updated.type !== node.type) {
                            return false;
                        }
                        show(updated.attrs.language);
                        return true;
                    },
                    // The menu is ours: the editor neither takes its keys nor reads its changes.
                    stopEvent: (event) => event.target === select,
                    ignoreMutation: (mutation) => !code.contains(mutation.target),
                    destroy: () => editor.off('transaction', caret),
                };
            };
        },
    }).configure({ lowlight: declaredOnly });

/*
 * A reference written in the text: an atomic node with `id` and `label`,
 * shown as `text`, read from and written to markdown by `pattern` and
 * `markdown`. The same patterns are parsed on the server (Markdown/): a
 * reference glued to a word (`abc#MD-SPT-1`) is text there, so here too.
 * The suggestion menu is configured per editor.
 */
const reference = ({ name, cssClass, pattern, attrs, markdown, text }) => {
    const anchored = new RegExp(`^(?:${pattern.source})`);

    return Mention.extend({
        name,
        markdownTokenName: name,
        markdownTokenizer: {
            name,
            level: 'inline',
            start: (src) => src.search(pattern),
            tokenize: (src, tokens) => {
                if (/\w$/.test(tokens.at(-1)?.raw ?? '')) {
                    return undefined;
                }
                const match = anchored.exec(src);
                return match ? { type: name, raw: match[0], attrs: attrs(match) } : undefined;
            },
        },
        parseMarkdown: (token, helpers) => helpers.createNode(name, token.attrs),
        renderMarkdown: (node) => markdown(node.attrs),
    }).configure({
        HTMLAttributes: { class: cssClass },
        renderText: ({ node }) => text(node.attrs),
        renderHTML: ({ options, node }) => ['span', options.HTMLAttributes, text(node.attrs)],
    });
};

const IssueReference = reference({
    name: 'issueReference',
    cssClass: 'issue-reference',
    pattern: /#([A-Z0-9]+-[A-Z0-9]+-\d+)\b/,
    attrs: (match) => ({ id: match[1], label: match[1] }),
    markdown: ({ id }) => `#${id}`,
    text: ({ id }) => `#${id}`,
});

// A person or a team: the id says which, `user:12` or `team:3`, as the markdown does.
const UserMention = reference({
    name: 'userMention',
    cssClass: 'mention',
    pattern: /@\[([^\]\n]+)\]\(((?:user|team):\d+)\)/,
    attrs: (match) => ({ id: match[2], label: match[1] }),
    markdown: ({ id, label }) => `@[${String(label).replace(/[[\]]/g, '')}](${id})`,
    text: ({ label }) => `@${label}`,
});

export default class extends Controller {
    static targets = ['input', 'content', 'button', 'linkPanel', 'linkInput', 'linkRemove'];
    static values = {
        issuesUrl: String,
        usersUrl: String,
        uploadUrl: String,
        placeholder: String,
        languageLabel: String,
        plainText: String,
        uploadFailed: String,
        imagesOnly: String,
        autofocus: Boolean,
        editable: { type: Boolean, default: true },
    };

    connect() {
        this.suggesting = false;
        // A restored page may still hold the previous editor's DOM.
        this.contentTarget.replaceChildren();

        const label = this.element.id ? document.querySelector(`label[for="${CSS.escape(this.element.id)}"]`) : null;
        const named = { role: 'textbox', 'aria-multiline': 'true' };
        for (const name of ['aria-label', 'aria-labelledby', 'aria-describedby', 'aria-invalid']) {
            if (this.element.hasAttribute(name)) {
                named[name] = this.element.getAttribute(name);
            }
        }
        if (label && !named['aria-label'] && !named['aria-labelledby']) {
            label.id ||= `${this.element.id}_label`;
            named['aria-labelledby'] = label.id;
        }
        this.label = label;
        this.onLabel = () => this.editor?.commands.focus();
        label?.addEventListener('click', this.onLabel);

        this.editor = new Editor({
            element: this.contentTarget,
            content: this.inputTarget.value,
            contentType: 'markdown',
            autofocus: this.autofocusValue ? 'end' : false,
            editable: this.editableValue,
            extensions: [
                StarterKit.configure({ underline: false, codeBlock: false, heading: { levels: [2, 3] }, link: { openOnClick: false } }),
                codeBlock({ language: this.languageLabelValue, plain: this.plainTextValue }),
                TaskList,
                TaskItem.configure({ nested: true }),
                Markdown,
                AttachmentImage,
                Placeholder.configure({ placeholder: this.placeholderValue }),
                IssueReference.configure({ suggestion: this.suggestion('#', this.issuesUrlValue, (issue) => ({ id: issue.key, label: issue.key, hint: issue.title })) }),
                UserMention.configure({ suggestion: this.suggestion('@', this.usersUrlValue, (member) => ({ id: `${member.team ? 'team' : 'user'}:${member.id}`, label: member.name, hint: member.hint })) }),
                Extension.create({
                    name: 'pageKeys',
                    addKeyboardShortcuts: () => ({
                        'Mod-k': () => {
                            this.openLink();
                            return true;
                        },
                        'Mod-Enter': () => {
                            this.dispatch('submit');
                            return true;
                        },
                        Escape: () => {
                            // While a suggestion menu is open, Escape closes it instead.
                            if (this.suggesting) {
                                return false;
                            }
                            this.dispatch('cancel');
                            return true;
                        },
                    }),
                }),
            ],
            editorProps: {
                attributes: { class: 'prose prose-sm max-w-none min-h-[inherit] focus:outline-none', ...named },
                handlePaste: (view, event) => this.uploadAll(event.clipboardData?.files) || this.pasteMarkdown(event.clipboardData),
                handleDrop: (view, event, slice, moved) => !moved && this.uploadAll(event.dataTransfer?.files),
            },
            onUpdate: () => this.write(),
            onTransaction: () => this.refreshButtons(),
        });
    }

    disconnect() {
        this.label?.removeEventListener('click', this.onLabel);
        this.editor?.destroy();
        this.popup?.remove();
    }

    run({ params: { command } }) {
        if ('link' === command) {
            this.openLink();
            return;
        }
        COMMANDS[command]?.(this.editor.chain().focus()).run();
    }

    /* The arrows go from a tool to the next, Home and End to either end; the one reached is where Tab comes back to. */
    roam(event) {
        const tools = this.buttonTargets.filter((button) => !button.disabled);
        const index = tools.indexOf(event.target);
        if (index < 0 || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }
        const next = {
            ArrowRight: (index + 1) % tools.length,
            ArrowLeft: (index - 1 + tools.length) % tools.length,
            Home: 0,
            End: tools.length - 1,
        }[event.key];
        if (undefined === next) {
            return;
        }
        event.preventDefault();
        tools.forEach((tool, position) => tool.setAttribute('tabindex', position === next ? '0' : '-1'));
        tools[next].focus();
    }

    /*
     * The panel of a link, under the text selected: the whole link when the
     * caret is in one, whose address it shows.
     */
    openLink() {
        if (!this.editor.isEditable) {
            return;
        }
        // The focus goes to the field, at once: asked for the editor from a button, it would come a frame later and close the panel.
        this.editor.chain().extendMarkRange('link').run();
        const { from, to } = this.editor.state.selection;
        const start = this.editor.view.coordsAtPos(from);
        const end = this.editor.view.coordsAtPos(to);
        const root = this.element.getBoundingClientRect();
        const panel = this.linkPanelTarget;
        panel.hidden = false;
        panel.style.top = `${end.bottom - root.top + 6}px`;
        panel.style.left = `${Math.max(4, Math.min(start.left - root.left, root.width - panel.offsetWidth - 4))}px`;
        this.linkRemoveTarget.hidden = !this.editor.isActive('link');
        this.linkInputTarget.value = this.editor.getAttributes('link').href ?? '';
        this.linkInputTarget.removeAttribute('aria-invalid');
        this.linkInputTarget.focus();
        this.linkInputTarget.select();
    }

    /* An address of the web and nothing else: one typed without its scheme gets https. Left empty, the link goes. */
    applyLink() {
        const typed = this.linkInputTarget.value.trim();
        if ('' === typed) {
            this.removeLink();
            return;
        }
        const href = /^[a-z][a-z0-9+.-]*:/i.test(typed) ? typed : `https://${typed}`;
        if (!/^https?:\/\/[^\s/]+\S*$/i.test(href)) {
            this.linkInputTarget.setAttribute('aria-invalid', 'true');
            return;
        }
        const chain = this.editor.chain().focus();
        if (this.editor.state.selection.empty) {
            // Nothing to put it on: the address is written, as a link.
            chain.insertContent({ type: 'text', text: typed, marks: [{ type: 'link', attrs: { href } }] }).run();
        } else {
            chain.setLink({ href }).run();
        }
        this.closeLink();
    }

    removeLink() {
        this.editor.chain().focus().unsetLink().run();
        this.closeLink();
    }

    closeLink() {
        this.linkPanelTarget.hidden = true;
    }

    linkKey(event) {
        if ('Enter' === event.key) {
            // Never the form the editor is in.
            event.preventDefault();
            this.applyLink();
        } else if ('Escape' === event.key) {
            // Closes the panel and nothing behind it: neither the edit nor a dialog.
            event.preventDefault();
            event.stopPropagation();
            this.closeLink();
            this.editor.commands.focus();
        }
    }

    /* A button of the panel leaves the focus in the field, so that using it is not leaving. */
    linkPress(event) {
        if (event.target !== this.linkInputTarget) {
            event.preventDefault();
        }
    }

    linkLeft(event) {
        if (!this.linkPanelTarget.contains(event.relatedTarget)) {
            this.closeLink();
        }
    }

    reset() {
        this.editor.commands.clearContent();
        this.write();
    }

    write() {
        this.inputTarget.value = this.editor.getMarkdown();
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    refreshButtons() {
        for (const button of this.buttonTargets) {
            button.setAttribute('aria-pressed', String(this.editor.isActive(button.dataset.editorCommandParam)));
        }
    }

    /*
     * Images go to the server one by one, then into the text at the cursor.
     * Any file is taken over, so that the browser never opens a dropped one.
     */
    /*
     * Files pasted or dropped in the text: the pictures go in it, where it
     * can send them, and the rest is offered to what holds the editor
     * (`editor:files`, taken by a dropzone as files of the form). Only what
     * nobody takes is refused.
     */
    uploadAll(files) {
        const all = Array.from(files ?? []);
        if (0 === all.length) {
            return false;
        }
        const images = '' === this.uploadUrlValue ? [] : all.filter((file) => file.type.startsWith('image/'));
        const others = all.filter((file) => !images.includes(file));
        images.forEach((file) => this.upload(file));
        if (others.length > 0 && !this.dispatch('files', { detail: { files: others }, cancelable: true }).defaultPrevented) {
            this.toast('' === this.uploadUrlValue ? this.uploadFailedValue : this.imagesOnlyValue);
        }

        return true;
    }

    /*
     * A text pasted as text (from a terminal, a file, another tracker) is
     * read as the markdown it is, blocks included; the editor alone only
     * reads what stands in a line. What was copied from a page comes with
     * its HTML and is left to the editor, as is anything pasted in a code
     * block, and what a code editor copied, which sends HTML too: code is
     * not markdown.
     */
    pasteMarkdown(data) {
        const text = data?.getData('text/plain') ?? '';
        const formatted = data?.types.includes('text/html');
        if (formatted || this.editor.isActive('codeBlock') || !MARKDOWN_BLOCK.test(text)) {
            return false;
        }

        return this.editor.commands.insertContent(text, { contentType: 'markdown' });
    }

    toast(message) {
        window.dispatchEvent(new CustomEvent('toast:show', { detail: { message } }));
    }

    async upload(file) {
        const body = new FormData();
        body.append('file', file);
        try {
            const response = await fetch(this.uploadUrlValue, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            // A failure the controller did not decide itself (a proxy, a crash) comes as HTML.
            const result = response.headers.get('Content-Type')?.includes('application/json') ? await response.json() : {};
            if (!response.ok) {
                throw new Error(result.error ?? this.uploadFailedValue);
            }
            this.editor.chain().focus().setImage({ src: result.url, alt: result.name }).run();
        } catch (error) {
            this.toast(error.message || this.uploadFailedValue);
        }
    }

    /* A suggestion fed by a JSON endpoint, drawn as a small menu under the caret. */
    suggestion(char, url, toItem) {
        let request = null;
        const items = async ({ query }) => {
            if ('' === url) {
                return [];
            }
            request?.abort();
            request = new AbortController();
            try {
                const response = await fetch(`${url}?q=${encodeURIComponent(query)}`, { signal: request.signal, headers: { Accept: 'application/json' } });
                return (await response.json()).map(toItem);
            } catch {
                return [];
            }
        };

        const render = () => {
            let state = null;
            let selected = 0;
            const choose = (index) => {
                const item = state.items[index];
                if (item) {
                    state.command({ id: item.id, label: item.label });
                }
            };
            const draw = (props) => {
                state = props;
                selected = Math.min(selected, Math.max(0, state.items.length - 1));
                this.popup.replaceChildren(...state.items.map((item, index) => this.option(item, index === selected, () => choose(index))));
                this.popup.hidden = 0 === state.items.length;
                this.editor.view.dom.setAttribute('aria-activedescendant', this.popup.hidden ? '' : this.popup.children[selected].id);
                const rect = state.clientRect?.();
                if (rect) {
                    Object.assign(this.popup.style, { top: `${rect.bottom + 6}px`, left: `${rect.left}px` });
                }
            };

            return {
                onStart: (props) => {
                    this.suggesting = true;
                    selected = 0;
                    this.popup ??= Object.assign(document.createElement('div'), {
                        role: 'listbox',
                        className: 'fixed z-50 w-80 max-w-[calc(100vw-2rem)] rounded-md border border-line bg-overlay p-1 shadow-lg',
                    });
                    document.body.append(this.popup);
                    draw(props);
                },
                onUpdate: draw,
                onKeyDown: ({ event }) => {
                    if (0 === state.items.length) {
                        return false;
                    }
                    if ('ArrowDown' === event.key || 'ArrowUp' === event.key) {
                        selected = (selected + ('ArrowDown' === event.key ? 1 : -1) + state.items.length) % state.items.length;
                        draw(state);
                        return true;
                    }
                    if ('Enter' === event.key || 'Tab' === event.key) {
                        choose(selected);
                        return true;
                    }
                    return 'Escape' === event.key;
                },
                onExit: () => {
                    this.suggesting = false;
                    this.popup?.remove();
                    this.editor.view.dom.removeAttribute('aria-activedescendant');
                },
            };
        };

        return { char, items, render };
    }

    option({ id, label, hint }, selected, choose) {
        const option = document.createElement('button');
        option.type = 'button';
        option.role = 'option';
        option.id = `${this.element.id || 'editor'}-option-${id}`;
        option.setAttribute('aria-selected', String(selected));
        option.className = `flex w-full items-baseline gap-2 rounded px-2 py-1.5 text-left text-sm ${selected ? 'bg-brand-soft text-brand' : 'text-body hover:bg-subtle'}`;
        option.addEventListener('mousedown', (event) => { event.preventDefault(); choose(); });
        option.append(Object.assign(document.createElement('span'), { className: 'shrink-0 font-medium', textContent: label }));
        if (hint) {
            option.append(Object.assign(document.createElement('span'), { className: 'truncate text-muted', textContent: hint }));
        }

        return option;
    }
}
