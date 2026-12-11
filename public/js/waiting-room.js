// Interroge la file d'attente au rythme demandé par le serveur, puis ouvre la réservation.
const room = document.querySelector('[data-waiting-room]');

async function poll() {
    let delay = 5;
    try {
        const response = await fetch(room.dataset.waitingRoom, { cache: 'no-store' });
        if (response.ok) {
            const status = await response.json();
            if (status.state === 'admitted' || status.state === 'unknown') {
                window.location.assign(room.dataset.enter);
                return;
            }
            for (const panel of room.querySelectorAll('[data-state]')) {
                panel.hidden = panel.dataset.state !== status.state;
            }
            showPosition(status.position.toLocaleString('fr-FR'));
            delay = status.retry_after;
        }
    } catch {
        // Coupure réseau passagère : la place est conservée 30 secondes, on réessaie.
    }
    schedule(delay);
}

// Le nouveau rang est « recollé » par-dessus l'ancien : l'animation ne se joue que s'il change.
function showPosition(text) {
    const number = room.querySelector('[data-position]');
    if (number.textContent.trim() === text) {
        return;
    }
    number.textContent = text;
    number.classList.remove('is-updated');
    void number.offsetWidth;
    number.classList.add('is-updated');
}

function schedule(seconds) {
    // Léger décalage aléatoire, pour que les navigateurs n'interrogent pas tous au même instant.
    setTimeout(poll, seconds * 1000 * (0.8 + Math.random() * 0.4));
}

if (room) {
    schedule(Number(room.dataset.retryAfter));
}
