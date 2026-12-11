// Affiche le total du panier pendant la saisie. Le serveur recalcule tout : ce n'est qu'un repère.
const form = document.querySelector('[data-order-form]');

if (form) {
    const sum = form.querySelector('[data-order-sum]');
    const total = form.querySelector('[data-order-total]');
    const euros = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });

    const update = () => {
        let cents = 0;
        let seats = 0;
        for (const row of form.querySelectorAll('[data-price]')) {
            const quantity = Number(row.querySelector('select')?.value ?? 0);
            cents += quantity * Number(row.dataset.price);
            seats += quantity;
        }
        sum.hidden = seats === 0;
        total.textContent = `${euros.format(cents / 100)} · ${seats} place${seats > 1 ? 's' : ''}`;
    };

    form.addEventListener('change', update);
    update();
}
