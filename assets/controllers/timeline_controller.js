import { Controller } from '@hotwired/stimulus';

/*
 * A list of what happened, read with or without each of its kinds: a
 * button per kind (`data-kind`, pressed while its lines show) hides and
 * shows the lines of that kind (`line` targets, `data-kind`). What says
 * how long passed between two lines (`gap` targets) shows while both do.
 * Another button writes what the list holds under its title (`help`
 * target), for whoever has no pointer to read it under.
 */
export default class extends Controller {
    static targets = ['line', 'gap', 'help'];

    toggle({ currentTarget }) {
        const shown = 'true' !== currentTarget.getAttribute('aria-pressed');
        currentTarget.setAttribute('aria-pressed', String(shown));
        for (const line of this.lineTargets) {
            if (line.dataset.kind === currentTarget.dataset.kind) {
                line.hidden = !shown;
            }
        }
        for (const gap of this.gapTargets) {
            gap.hidden = [gap.previousElementSibling, gap.nextElementSibling].some((line) => !line || line.hidden);
        }
    }

    explain({ currentTarget }) {
        const shown = this.helpTarget.hidden;
        this.helpTarget.hidden = !shown;
        currentTarget.setAttribute('aria-expanded', String(shown));
    }
}
