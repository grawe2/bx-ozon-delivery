(() => {
    'use strict';
    if (window.chestnovOzonGridLoaded) return;
    window.chestnovOzonGridLoaded = true;
    document.addEventListener('click', event => {
        const opener = event.target.closest('[data-oz-menu]');
        if (!opener) return;
        event.preventDefault();
        const key = opener.dataset.ozMenu;
        const items = Array.from(opener.parentElement.querySelectorAll('[data-oz-item]'), link => ({
            text: link.textContent,
            ...(link.hash === '#ch-oz-order-search' ? {
                onclick() {
                    BX.PopupMenu.destroy(key);
                    const form = document.getElementById('ch-oz-order-search');
                    form.hidden = false;
                    form.elements.order_id.focus();
                }
            } : {href: link.href})
        }));
        BX.PopupMenu.show(key, opener, items, {autoHide:true, closeByEsc:true});
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('form[data-oz-selection]')) return;
        const grid = BX.Main.gridManager.getInstanceById(form.dataset.ozSelection);
        const ids = grid ? grid.getRows().getSelectedIds() : [];
        const alert = form.querySelector('[role="alert"]');
        const inputs = form.querySelector('[data-oz-values]');
        inputs.replaceChildren();
        if (!ids.length || ids.length > Number(form.dataset.limit)) {
            event.preventDefault();
            alert.hidden = false;
            return;
        }
        alert.hidden = true;
        for (const id of ids) {
            const match = /^(\d+)_(\d+)$/.exec(String(id));
            if (!match) {
                event.preventDefault();
                alert.hidden = false;
                return;
            }
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'batch_selection[' + match[1] + ']';
            input.value = match[2];
            inputs.append(input);
        }
    });
})();
