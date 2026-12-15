import { ANCHORS, buttonStyles, clamp, createButton, MARGIN, placeAlong, pointOf, SIZE, STONES, viewport } from './button.js';

const KEY = 'cairn-widget-open';
const BEGUN = 'cairn-widget-begun';
/* How long what is noted waits before going to the frame, so that a burst goes as one message, in milliseconds. */
const NOTED_WAIT = 300;
/* The panel beside its button: how wide and how tall it gets, and what it leaves between them, in pixels. */
const WIDTH = 480;
const HEIGHT = 760;
const GAP = 12;
/* How the panel and its outline go to their place: the spring of the button, which lands with them. */
const SPRING = '.5s cubic-bezier(.2, 1.2, .3, 1)';
/* How much closer than any other an anchor of the button seems, when the panel is held near the place it gives, in pixels. */
const PULL = 56;
/*
 * How much the height the pointer takes the button to weighs, beside where the panel is held: a tall panel lies
 * almost the same above and below its button, and the pointer says which. It takes the button as far up as it goes
 * itself in the room it has above, and as far down: the band is near the top of the window when the panel is tall.
 */
const LEAN = 0.5;
/* The mark of Cairn as the frame draws it in its band. */
const MARK = `<svg width="24" height="24" viewBox="0 0 64 64" fill="none" stroke="currentColor" stroke-width="4" stroke-linejoin="round">${STONES}</svg>`;
/* The window too narrow for a card beside the button: the panel takes the whole of it, and covers its button. */
const NARROW = '(max-width: 640px)';

/*
 * What the widget shows on the site: its button, and the panel that
 * holds a page of Cairn in a frame the site cannot read. Both live in a
 * closed shadow tree, out of reach of the styles of the site and of its
 * own. The panel is a card that opens from the button, wherever the
 * button was moved to: above or below it on the top and bottom edges,
 * beside it on the left and right ones, as tall as the window allows; on
 * a narrow window it takes the whole of it. The button stays and closes
 * it, as the band of the frame does. Held by that band, the panel moves
 * as a window by its title bar, and its button follows: they land where
 * the panel comes nearest to where it is held, among the places it takes
 * beside its button, an anchor drawing it as it draws the button, and
 * the button keeping the height the pointer takes it to. While
 * it is held, a dashed outline shows that place and the button goes
 * beside it, both with the spring of the button, and the panel goes there
 * when let go: it never stays anywhere else. The panel has one size: it holds a form, which gains nothing from
 * another. The frame is only asked for once the button is aimed at, and
 * the panel shows the shape of the form until the frame has drawn itself:
 * it is never a blank card. Whether the panel is open is kept in the sessionStorage of the site, so that it
 * stays open from page to page in this tab.
 *
 * The frame and the script talk by messages, each checking where the
 * other's come from: the script hands over what it noted (`report()`),
 * again whenever it notes more while the panel is open (the function
 * returned, which waits for a burst to end), closes the panel when asked to, takes the whole widget out of the
 * picture while the frame takes a screenshot, and makes the panel a dialog over the
 * page while the screenshot is edited. It moves the panel as the band is
 * dragged (`cairn:grab`, `cairn:drag`, `cairn:drop`), and
 * tells the frame to take the keyboard when the panel was opened by hand (`cairn:focus`).
 * Escape closes the panel, from the button as from the frame. The frame
 * says when an issue is begun (`cairn:draft`): the button carries a dot.
 */
export function createPanel({ cairn, address, label, report }) {
    const host = document.createElement('div');
    host.setAttribute('data-cairn-widget', '');
    const root = host.attachShadow({ mode: 'closed' });

    const style = document.createElement('style');
    style.textContent = `
:host { all: initial !important; }
:host([data-away]) { opacity: 0 !important; pointer-events: none !important; }
${buttonStyles}
.panel { position: fixed; left: var(--left); top: var(--top); z-index: 2147483647; width: var(--width); height: var(--height); overflow: hidden; border-radius: 14px; background: #fff; color-scheme: light dark; box-shadow: 0 0 0 1px rgba(17, 24, 39, .1), 0 2px 6px rgba(17, 24, 39, .08), 0 24px 56px -12px rgba(17, 24, 39, .35); transform-origin: var(--origin); opacity: 0; scale: .96; visibility: hidden; transition: opacity .15s, scale .15s, visibility 0s .15s; }
.panel.open { opacity: 1; scale: 1; visibility: visible; transition: opacity .18s, scale .3s cubic-bezier(.2, 1.15, .3, 1); }
.panel.open.landing { transition: opacity .18s, scale .3s cubic-bezier(.2, 1.15, .3, 1), left ${SPRING}, top ${SPRING}; }
.outline { position: fixed; left: var(--left); top: var(--top); z-index: 2147483645; box-sizing: border-box; width: var(--width); height: var(--height); border: 1.5px dashed rgba(99, 102, 241, .7); border-radius: 14px; background: rgba(99, 102, 241, .06); pointer-events: none; opacity: 0; transition: opacity .2s, left ${SPRING}, top ${SPRING}, width ${SPRING}, height ${SPRING}; }
.outline[data-shown] { opacity: 1; }
.panel.wide { top: 32px; right: 32px; bottom: 32px; left: 32px; width: auto; height: auto; border-radius: 12px; box-shadow: 0 24px 64px rgba(17, 24, 39, .35); }
.panel { --line: #e5e7eb; --sunken: #f3f4f6; --brand: #4f46e5; }
.waiting { position: absolute; inset: 0; z-index: 1; display: flex; flex-direction: column; background: inherit; border-radius: inherit; pointer-events: none; transition: opacity .2s; }
.waiting.gone { opacity: 0; visibility: hidden; transition: opacity .2s, visibility 0s .2s; }
.waiting header { flex: none; box-sizing: border-box; display: flex; align-items: center; gap: 8px; height: 48px; padding-left: 16px; border-bottom: 1px solid var(--line); color: var(--brand); }
.waiting div { display: grid; gap: 16px; padding: 16px; }
.waiting i { display: block; border-radius: 6px; background: var(--sunken); animation: cairn-wait 2s cubic-bezier(.4, 0, .6, 1) infinite; }
.waiting header i { width: 120px; height: 14px; }
.waiting .name { width: 80px; height: 12px; margin: 4px 0; border-radius: 4px; }
.waiting .field { height: 36px; margin-top: 4px; }
@keyframes cairn-wait { 50% { opacity: .5; } }
.backdrop { position: fixed; inset: 0; z-index: 2147483647; background: rgba(17, 24, 39, .55); }
@media ${NARROW} { .panel, .panel.wide { inset: 0; width: auto; height: auto; border-radius: 0; } }
@media (prefers-color-scheme: dark) { .outline { border-color: rgba(165, 180, 252, .7); background: rgba(165, 180, 252, .08); } .panel { --line: #2d343e; --sunken: #262d37; --brand: #a5b4fc; background: #161b22; box-shadow: 0 0 0 1px rgba(255, 255, 255, .12), 0 24px 56px -12px rgba(0, 0, 0, .6); } }
iframe { display: block; width: 100%; height: 100%; border: 0; }
[hidden] { display: none !important; }
@media (prefers-reduced-motion: reduce) { *, *::before, *::after { transition-duration: .01ms !important; animation: none !important; } }
`;
    const panel = document.createElement('div');
    panel.className = 'panel';
    // Behind the panel while it is a dialog over the page: the site stays out of reach meanwhile.
    const backdrop = document.createElement('div');
    backdrop.className = 'backdrop';
    backdrop.hidden = true;
    // Where the panel lands, while its band is dragged.
    const outline = document.createElement('div');
    outline.className = 'outline';
    let frame = null;
    // What the panel shows until its frame has drawn itself: the shape of what comes, never a blank card.
    const waiting = document.createElement('div');
    waiting.className = 'waiting';
    waiting.setAttribute('aria-hidden', 'true');
    waiting.innerHTML = `<header>${MARK}<i></i></header><div>${['', '', 'height: 152px', 'width: 224px'].map((shape) => `<span><i class="name"></i><i class="field" style="${shape}"></i></span>`).join('')}</div>`;
    panel.appendChild(waiting);

    const send = (message) => frame?.contentWindow?.postMessage(message, cairn);
    let pending = null;
    const noted = () => {
        // a closed panel is told nothing: it gets the whole report when it opens
        if (null === frame || !shown || null !== pending) {
            return;
        }
        pending = window.setTimeout(() => {
            pending = null;
            if (shown) {
                send({ type: 'cairn:context', report: report() });
            }
        }, NOTED_WAIT);
    };

    // Where something of the panel goes, as the styles read it.
    const draw = (element, { left, top, wide, tall }) => {
        element.style.setProperty('--left', `${left}px`);
        element.style.setProperty('--top', `${top}px`);
        element.style.setProperty('--width', `${wide}px`);
        element.style.setProperty('--height', `${tall}px`);
    };
    // The card against a place of its button, kept in the window.
    const beside = ({ edge, x, y }) => {
        const { width, height } = viewport();
        const reach = MARGIN + SIZE + GAP;
        const wide = Math.min(WIDTH, width - 2 * MARGIN);
        const stacked = 'top' === edge || 'bottom' === edge;
        const tall = Math.min(HEIGHT, height - MARGIN - (stacked ? reach : MARGIN));
        if (stacked) {
            return { left: clamp(x - wide / 2, MARGIN, width - MARGIN - wide), top: 'top' === edge ? reach : height - reach - tall, wide, tall };
        }

        return { left: 'left' === edge ? reach : width - reach - wide, top: clamp(y - tall / 2, MARGIN, height - MARGIN - tall), wide, tall };
    };
    // The place of the button whose panel comes nearest to a panel held there, the button nearest to the height the
    // pointer takes it to: an anchor when it comes close.
    const nearest = (held, height) => {
        let best = null;
        const weigh = (place, pull) => {
            const centre = pointOf(place);
            const there = beside({ edge: place.edge, ...centre });
            const cost = Math.hypot(there.left - held.left, there.top - held.top) + LEAN * Math.abs(centre.y - height) - pull;
            if (null === best || cost < best.cost) {
                best = { place: { edge: place.edge, at: place.at }, cost };
            }
        };
        ANCHORS.forEach((anchor) => weigh(anchor, PULL));
        for (const edge of ['top', 'right', 'bottom', 'left']) {
            const across = 'top' === edge || 'bottom' === edge;
            const place = placeAlong(edge, across ? held.left + held.wide / 2 : held.top + held.tall / 2);
            // the ends of the left and right edges are corners, which the top and bottom ones tell
            if (across || (place.at > 0 && place.at < 1)) {
                weigh(place, 0);
            }
        }

        return best.place;
    };
    // Where the panel is.
    let laid = { left: 0, top: 0, wide: WIDTH, tall: HEIGHT };
    const lay = () => {
        const { x, y } = button.position();
        laid = beside(button.position());
        draw(panel, laid);
        // it opens from the button
        panel.style.setProperty('--origin', `${clamp(x - laid.left, 0, laid.wide)}px ${clamp(y - laid.top, 0, laid.tall)}px`);
    };
    let shown = false;
    // A narrow window, where the panel takes the whole of it and does not move.
    const narrow = window.matchMedia?.(NARROW);
    // While the band is held: where the panel and its button stood when it was taken, and the place it would land beside.
    let held = null;
    let carried = null;
    const landing = () => {
        panel.classList.add('landing');
        window.clearTimeout(landing.timer);
        landing.timer = window.setTimeout(() => panel.classList.remove('landing'), 600);
    };

    // The frame, asked for as soon as the button is aimed at: it is on its way when the panel opens.
    const ask = () => {
        if (null !== frame) {
            return;
        }
        // laid out before it is asked for: the frame draws itself at the size it will have
        lay();
        frame = document.createElement('iframe');
        // asked in the name of this site: Cairn answers no other, and lets no other frame the answer
        frame.src = `${address}?site=${encodeURIComponent(window.location.origin)}`;
        frame.title = label;
        frame.allow = 'display-capture';
        panel.appendChild(frame);
    };

    // Opened by hand, the panel takes the keyboard: its frame is told to put it where the writing starts. A panel
    // found open from the page before takes nothing from the site.
    let handed = false;
    const hand = () => {
        if (handed && null !== frame) {
            frame.focus({ preventScroll: true });
            send({ type: 'cairn:focus' });
        }
    };

    const show = (open, byHand = false) => {
        shown = open;
        handed = open && byHand;
        if (open) {
            ask();
            lay();
            // drawn closed once, so that the first opening is seen too
            panel.getBoundingClientRect();
        }
        panel.classList.toggle('open', open);
        button.open(open);
        keep(KEY, open);
        if (open) {
            send({ type: 'cairn:context', report: report() });
            hand();
        }
    };
    const button = createButton(label, {
        onClick: () => show(!shown, true),
        // moved by hand, the button takes the panel along; moved by the window, the panel is only laid out again
        onMove: (byHand) => {
            if (byHand) {
                landing();
            }
            lay();
        },
        onAim: ask,
        onEscape: () => shown && show(false),
    });

    window.addEventListener('message', (event) => {
        if (event.origin !== cairn || null === frame || event.source !== frame.contentWindow) {
            return;
        }
        switch (event.data?.type) {
            case 'cairn:ready':
                waiting.classList.add('gone');
                hand();
                send({ type: 'cairn:context', report: report() });
                break;
            case 'cairn:grab':
                if (!panel.classList.contains('wide') && true !== narrow?.matches) {
                    // the room the pointer has above and below it, which the button has too
                    const pointer = laid.top + clamp(Number(event.data.y) || 0, 0, laid.tall);
                    held = { ...laid, y: button.position().y, up: Math.max(1, pointer), down: Math.max(1, viewport().height - pointer) };
                    carried = null;
                }
                break;
            case 'cairn:drag':
                if (null !== held) {
                    const { width, height } = viewport();
                    const dx = Number(event.data.x) || 0;
                    const dy = Number(event.data.y) || 0;
                    const left = clamp(held.left + dx, 0, width - held.wide);
                    const top = clamp(held.top + dy, 0, height - held.tall);
                    if (null === carried) {
                        // lifted once it moves: a click on the band leaves everything where it is
                        if (left === held.left && top === held.top) {
                            break;
                        }
                        button.carry.lift();
                        // drawn where the panel is, without moving there
                        draw(outline, laid);
                        outline.style.transition = 'none';
                        outline.getBoundingClientRect();
                        outline.style.transition = '';
                        outline.dataset.shown = '';
                    }
                    panel.classList.remove('landing');
                    laid = { left, top, wide: held.wide, tall: held.tall };
                    draw(panel, laid);
                    // the button goes as far as the pointer, in the room each has, even where the panel can go no further
                    const lean = dy < 0 ? (held.y - SIZE / 2) / held.up : (height - SIZE / 2 - held.y) / held.down;
                    carried = nearest(laid, clamp(held.y + dy * lean, SIZE / 2, height - SIZE / 2));
                    button.carry.follow(carried);
                    draw(outline, beside({ edge: carried.edge, ...pointOf(carried) }));
                }
                break;
            case 'cairn:drop':
                if (null !== held) {
                    held = null;
                    delete outline.dataset.shown;
                    if (null !== carried) {
                        button.carry.land(carried);
                        carried = null;
                    }
                }
                break;
            case 'cairn:close':
                // closed from the keyboard or from the frame: the keyboard goes back to the button
                show(false);
                button.focus();
                break;
            case 'cairn:draft':
                // The frame says that an issue is begun, and nothing of it. Kept for the next page of this tab, where
                // the button shows it before the frame is there.
                button.begun(true === event.data.begun);
                keep(BEGUN, true === event.data.begun);
                break;
            case 'cairn:collapse':
                // Out of the picture but still drawn: a frame that is not displayed is slowed down by the
                // browser. Then two frames, for the page to be drawn without the widget.
                host.setAttribute('data-away', '');
                window.requestAnimationFrame(() => window.requestAnimationFrame(() => send({ type: 'cairn:collapsed' })));
                break;
            case 'cairn:expand':
                host.removeAttribute('data-away');
                break;
            case 'cairn:widen':
                panel.classList.add('wide');
                backdrop.hidden = false;
                // the dialog has its own ways out: the button would only show through at its corner
                button.hide(true);
                break;
            case 'cairn:narrow':
                panel.classList.remove('wide');
                backdrop.hidden = true;
                button.hide(false);
                break;
        }
    });

    root.append(style, ...button.nodes, backdrop, outline, panel);
    // Beside the body, not in it: a site that replaces its body to change page (Turbo, htmx) would take the widget away.
    document.documentElement.appendChild(host);
    try {
        button.begun('1' === window.sessionStorage.getItem(BEGUN));
        if ('1' === window.sessionStorage.getItem(KEY)) {
            show(true);
        }
    } catch { /* no storage: the panel starts closed */ }

    return noted;
}

/* Whether something holds in this tab, kept by the site in its sessionStorage for its next page; without storage it lasts as long as this one. */
function keep(key, held) {
    try {
        if (held) {
            window.sessionStorage.setItem(key, '1');
        } else {
            window.sessionStorage.removeItem(key);
        }
    } catch { /* no storage */ }
}
