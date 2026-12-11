// Contrôle des billets : caméra (BarcodeDetector) ou saisie, verdict immédiat.
(() => {
    const root = document.querySelector('[data-scan]');
    if (!root) return;

    const verdict = root.querySelector('[data-scan-verdict]');
    const title = root.querySelector('[data-scan-title]');
    const detail = root.querySelector('[data-scan-detail]');
    const form = root.querySelector('[data-scan-form]');
    const input = form.querySelector('input');
    const time = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Paris' });
    let busy = false;
    let last = { payload: '', at: 0 };

    const show = (state, heading, text) => {
        verdict.dataset.state = state;
        title.textContent = heading;
        detail.textContent = text;
        verdict.classList.remove('is-new');
        void verdict.offsetWidth;
        verdict.classList.add('is-new');
    };

    const check = async (payload) => {
        payload = payload.trim();
        // La caméra relit le même code plusieurs fois par seconde : on ne l'envoie qu'une fois.
        if (!payload || busy || (payload === last.payload && Date.now() - last.at < 3000)) return;
        busy = true;
        last = { payload, at: Date.now() };
        try {
            const response = await fetch(root.dataset.scan, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': root.dataset.csrf, Accept: 'application/json' },
                body: JSON.stringify({ payload }),
            });
            const result = await response.json();
            if (!response.ok) {
                show('error', 'Erreur', result.message ?? 'Réessayez.');
                return;
            }
            const text = {
                valid: `${result.category} · entrée autorisée`,
                already_scanned: `${result.category} · déjà entré à ${result.scannedAt ? time.format(new Date(result.scannedAt)) : '?'}`,
                forged: 'Ce QR code n\'a pas été émis par Guichet.',
                unknown: 'Signature correcte mais billet introuvable.',
                other_event: 'Ce billet est valable pour un autre événement.',
            }[result.status] ?? '';
            show(result.status === 'valid' ? 'valid' : 'refused', result.message, text);
        } catch {
            show('error', 'Réseau indisponible', 'Vérifiez la connexion et rescannez.');
        } finally {
            busy = false;
        }
    };

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        check(input.value);
        input.select();
    });

    // Caméra : seulement si le navigateur sait lire les QR codes.
    const start = root.querySelector('[data-scan-start]');
    const camera = root.querySelector('[data-scan-camera]');
    const video = root.querySelector('[data-scan-video]');
    if (!('BarcodeDetector' in window) || !navigator.mediaDevices?.getUserMedia) {
        root.querySelector('[data-scan-nocamera]').hidden = false;
        return;
    }
    start.hidden = false;
    let stream = null;
    const detector = new window.BarcodeDetector({ formats: ['qr_code'] });

    const stop = () => {
        stream?.getTracks().forEach((t) => t.stop());
        stream = null;
        camera.hidden = true;
        start.hidden = false;
    };
    const loop = async () => {
        if (!stream) return;
        try {
            const codes = await detector.detect(video);
            if (codes[0]) check(codes[0].rawValue);
        } catch { /* image pas encore prête */ }
        setTimeout(loop, 250);
    };
    start.addEventListener('click', async () => {
        try {
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        } catch {
            show('error', 'Caméra refusée', 'Autorisez la caméra, ou saisissez le code.');
            return;
        }
        video.srcObject = stream;
        await video.play();
        camera.hidden = false;
        start.hidden = true;
        loop();
    });
    root.querySelector('[data-scan-stop]').addEventListener('click', stop);
})();
