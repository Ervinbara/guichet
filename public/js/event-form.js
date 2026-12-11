// Ajoute une catégorie de places au formulaire à partir du modèle fourni par Symfony.
(() => {
    const list = document.querySelector('[data-categories]');
    const add = document.querySelector('[data-add-category]');
    if (!list || !add) return;

    add.addEventListener('click', () => {
        const index = Number(list.dataset.index);
        list.dataset.index = String(index + 1);
        const template = document.createElement('template');
        template.innerHTML = list.dataset.prototype.replace(/__name__/g, String(index)).trim();
        const row = template.content.firstElementChild;
        list.append(row);
        row.querySelector('input:not([type=hidden])')?.focus();
    });
})();
