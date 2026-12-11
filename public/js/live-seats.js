// Places restantes en direct : le serveur diffuse au plus deux mises à jour par seconde et par événement.
const script = document.currentScript;
const hub = script?.dataset.liveHub;
const numbers = new Intl.NumberFormat('fr-FR');
const plural = (n) => (n > 1 ? 's' : '');

function flash(element) {
    element.classList.remove('is-live-updated');
    void element.offsetWidth;
    element.classList.add('is-live-updated');
}

function setText(element, text) {
    if (element.textContent.trim() !== text) {
        element.textContent = text;
        flash(element);
    }
}

function apply(slug, data) {
    for (const scope of document.querySelectorAll(`[data-live-seats="${CSS.escape(slug)}"]`)) {
        for (const [id, available] of Object.entries(data.categories)) {
            scope.querySelector(`[data-seats-row="${id}"]`)?.classList.toggle('is-soldout', available === 0);
            const cell = scope.querySelector(`[data-seats-category="${id}"]`);
            if (cell) {
                setText(cell, available === 0 ? 'Complet' : numbers.format(available) + (cell.dataset.seatsSuffix ?? ''));
            }
        }
        const badge = scope.querySelector('[data-seats-remaining]');
        if (badge) {
            badge.classList.toggle('badge-soldout', data.remaining === 0);
            setText(badge, data.remaining === 0 ? 'Complet' : `${numbers.format(data.remaining)} place${plural(data.remaining)}`);
        }
    }
}

if (hub && 'EventSource' in window) {
    const source = new EventSource(hub);
    const status = document.querySelectorAll('[data-live-status]');
    source.addEventListener('open', () => status.forEach((el) => { el.hidden = false; }));
    source.addEventListener('error', () => status.forEach((el) => { el.hidden = true; }));
    source.addEventListener('message', (event) => {
        const data = JSON.parse(event.data);
        apply(data.slug, data);
    });
}
