/*
 * The counter of the widget: all there is in the page a site frames, out
 * of sight, to know how many issues were already reported from the page
 * it shows (templates/widget/counter.html.twig). It is the frame of the
 * panel without the panel: neither the styles nor the scripts of the
 * application, only what counts. It reads the widget token that frame
 * keeps for this site (the same storage, which the site cannot read),
 * asks Cairn for the count of the page the site names (`cairn:page`), and
 * tells the script of the site a number and its sentence (`cairn:count`),
 * and whether an account is linked here at all (`cairn:account`). The
 * script takes it away as soon as it asks for the frame of the panel,
 * which counts by itself (widget_frame_controller.js).
 */
const { project, site, url } = document.body.dataset;
const key = `cairn-widget:${project}:${site}`;

const tell = (type, said) => window.parent.postMessage({ type, ...said }, site);
const nobody = () => {
    tell('cairn:account', { linked: false });
    tell('cairn:count', { count: 0, label: '' });
};

let page = null;

async function count(asked) {
    let token = null;
    try {
        token = window.localStorage.getItem(key);
    } catch { /* no storage in this frame: no account is kept here */ }
    if (null === token) {
        nobody();

        return;
    }
    try {
        const response = await fetch(`${url}?page=${encodeURIComponent(asked)}`, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
        if (401 === response.status) {
            // a token Cairn no longer takes is forgotten, as the frame of the panel forgets it
            try {
                window.localStorage.removeItem(key);
            } catch { /* no storage */ }
            nobody();

            return;
        }
        const answer = response.ok ? await response.json() : null;
        // the site moved on meanwhile: the count of that page is being asked
        if (asked === page) {
            tell('cairn:count', { count: Number.isInteger(answer?.count) ? answer.count : 0, label: 'string' === typeof answer?.label ? answer.label : '' });
        }
    } catch { /* Cairn cannot be reached: the button keeps what it shows */ }
}

if (window.parent !== window && project && site && url) {
    window.addEventListener('message', (event) => {
        if (event.source === window.parent && event.origin === site && 'cairn:page' === event.data?.type && 'string' === typeof event.data.url) {
            page = event.data.url;
            count(page);
        }
    });
    // Says it is there; the site answers with the page it is on, which names it.
    window.parent.postMessage({ type: 'cairn:ready' }, '*');
}
