import { Controller } from '@hotwired/stimulus';

/*
 * The filter bar of a list whose results load in a Turbo frame: a GET form
 * that is drawn once and submitted on every change, so its menus stay as
 * the user left them.
 *
 * <form method="get" data-turbo-frame="issues" data-view="list" data-controller="filters"
 *       data-action="change->filters#submit input->filters#search click->filters#clearMenu">
 *   <div data-filter-menu data-filter-view="list">
 *     <span data-filter-menu-summary hidden></span> <span data-filter-menu-more hidden></span>
 *     <button type="button" data-filter-menu-clear>
 *     … <label data-filter-label="Léa Fontaine"><input type="checkbox" name="assignees[]"> … </label> …
 *   </div>
 *   <input type="search" name="q">
 *   <button type="button" data-filters-target="clear" data-action="filters#clear" hidden>
 *
 * Since the form is not redrawn, the controller keeps up to date what the
 * server drew first: what each menu says is chosen (the names of the first
 * two values, the count of the others) and its highlight (`data-active`),
 * the "clear" button (for the filters of the view shown: a menu marked
 * `data-filter-view` is of that view alone), and the view the form says it shows
 * (`data-view`, from the checked `view` radio). When the back button
 * brings the page back it also reads its controls again from the address:
 * the results are those of an earlier address, the form is as it was left
 * since. A page Turbo just fetched is left as the server drew it: the bare
 * address of a list is redirected to the view its reader keeps, and Turbo
 * renders that page before it puts the address it was redirected to in
 * the bar.
 * Empty fields are left out of the address. Typing in the search field submits after a pause and
 * replaces the address instead of adding one to the history per pause.
 */
/* How Turbo came to the page being shown: `restore` for the back and forward buttons, null for a page the browser loaded itself. */
let visitAction = null;
document.addEventListener('turbo:visit', (event) => {
    visitAction = event.detail.action;
});

/* How many chosen values a menu names before it counts the others: the same as `Ui:Filter:Menu` draws. */
const SHOWN = 2;

export default class extends Controller {
    static targets = ['clear'];

    connect() {
        this.clean = (event) => {
            for (const [name, value] of [...event.formData.entries()]) {
                if ('' === value) {
                    event.formData.delete(name);
                }
            }
        };
        this.element.addEventListener('formdata', this.clean);
        if (null === visitAction || 'restore' === visitAction) {
            this.sync();
        }
        this.refresh();
    }

    disconnect() {
        this.element.removeEventListener('formdata', this.clean);
        clearTimeout(this.pause);
    }

    submit(event) {
        if ('search' === event?.target?.type) {
            return;
        }
        this.send('advance');
    }

    search(event) {
        if ('search' !== event.target.type) {
            return;
        }
        clearTimeout(this.pause);
        this.pause = setTimeout(() => this.send('replace'), 300);
    }

    /** The checkboxes that filter what is shown: those of a menu of another view (`data-filter-view`) wait for it. */
    boxes() {
        return [...this.element.querySelectorAll('input[type="checkbox"]')].filter((box) => {
            const only = box.closest('[data-filter-view]')?.dataset.filterView;
            return !only || only === this.element.dataset.view;
        });
    }

    /** Unchecks every filter of the view and empties the search; the grouping, the view and open or all stay. */
    clear() {
        this.boxes().forEach((box) => {
            box.checked = false;
        });
        this.element.querySelectorAll('input[type="search"]').forEach((field) => {
            field.value = '';
        });
        this.send('advance');
    }

    /** Unchecks the values of one menu, from the button beside its trigger. */
    clearMenu(event) {
        const button = event.target.closest('[data-filter-menu-clear]');
        if (!button) {
            return;
        }
        button.closest('[data-filter-menu]').querySelectorAll('input[type="checkbox"]').forEach((box) => {
            box.checked = false;
        });
        this.send('advance');
    }

    /** Sets every control of the form to what the address says. */
    sync() {
        const chosen = new Map();
        for (const [name, value] of new URLSearchParams(window.location.search)) {
            const key = name.replace(/\[\d*\]$/, '[]');
            chosen.set(key, [...(chosen.get(key) || []), value]);
        }
        this.element.querySelectorAll('input[name]').forEach((input) => {
            const values = chosen.get(input.name) || [];
            if ('checkbox' === input.type) {
                input.checked = values.includes(input.value);
            } else if ('radio' === input.type) {
                input.checked = (values[0] || '') === input.value;
            } else if ('search' === input.type) {
                input.value = values[0] || '';
            }
        });
    }

    send(action) {
        clearTimeout(this.pause);
        this.refresh();
        this.element.dataset.turboAction = action;
        this.element.requestSubmit();
    }

    refresh() {
        const view = this.element.querySelector('input[name="view"]:checked');
        if (view) {
            this.element.dataset.view = view.value || 'list';
        }
        this.element.querySelectorAll('[data-filter-menu]').forEach((menu) => {
            const chosen = [...menu.querySelectorAll('input:checked')].filter((input) => '' !== input.value);
            const labels = chosen.map((input) => {
                const option = input.closest('label');
                return (option?.dataset.filterLabel ?? option?.querySelector('span')?.textContent ?? '').trim().replace(/\s+/g, ' ');
            });
            const summary = menu.querySelector('[data-filter-menu-summary]');
            if (summary) {
                summary.textContent = labels.slice(0, SHOWN).join(', ');
                summary.hidden = 0 === labels.length;
                // The trigger names every value once it counts some of them; before that the names say themselves whole when cut.
                const trigger = summary.closest('button');
                if (labels.length > SHOWN) {
                    trigger?.setAttribute('title', labels.join(', '));
                    summary.removeAttribute('title');
                } else {
                    trigger?.removeAttribute('title');
                    summary.setAttribute('title', labels.join(', '));
                }
            }
            const more = menu.querySelector('[data-filter-menu-more]');
            if (more) {
                more.textContent = `+${Math.max(labels.length - SHOWN, 0)}`;
                more.hidden = labels.length <= SHOWN;
            }
            menu.toggleAttribute('data-active', chosen.length > 0);
        });
        if (this.hasClearTarget) {
            const filtered = this.boxes().some((box) => box.checked)
                || [...this.element.querySelectorAll('input[type="search"]')].some((field) => '' !== field.value.trim());
            this.clearTarget.hidden = !filtered;
        }
    }
}
