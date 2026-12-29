/*
 * A text as a search in the page compares it: lowercase and without its
 * accents, so that "ve" finds "Véronique". SearchText::folded() is the same
 * on the server.
 */
export function folded(text) {
    return text.normalize('NFD').replace(/\p{Mn}+/gu, '').toLowerCase();
}
