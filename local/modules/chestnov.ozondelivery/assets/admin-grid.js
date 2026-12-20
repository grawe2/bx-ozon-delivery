(() => {
    'use strict';
    if (window.chestnovOzonGridLoaded) return;
    window.chestnovOzonGridLoaded = true;
    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-oz-test]');
        if (!button || button.disabled) return;
        const form = button.form;
        const box = form.querySelector('[data-oz-result]');
        const message = box.querySelector('.ui-alert-message');
        const show = (type, text) => {
            box.className = 'ui-alert ui-alert-' + type;
            message.textContent = text;
            box.hidden = false;
        };
        const seller = button.dataset.ozTest === 'seller';
        for (const name of seller ? [] : ['seller_id', 'method_id', 'client_id', 'client_secret']) {
            const field = form.elements[name];
            if (!field.reportValidity()) return;
        }
        const body = new FormData(form);
        body.set('operation', seller ? 'test_seller' : 'test_business');
        body.delete('extended_fbs');
        body.delete('name');
        body.delete('mapping_version');
        const controls = Array.from(form.querySelectorAll('button:enabled'));
        const invalidate = () => { box.hidden = true; };
        form.addEventListener('input', invalidate, {once:true});
        controls.forEach(control => { control.disabled = true; });
        button.classList.add('ui-btn-wait');
        show('primary', 'Проверяем доступ к Ozon…');
        try {
            const response = await fetch(form.action, {
                method:'POST', body, credentials:'same-origin', mode:'same-origin',
                redirect:'error', cache:'no-store', headers:{'X-Requested-With':'XMLHttpRequest'}
            });
            const result = await response.json();
            if (!box.hidden) show(result.warning ? 'warning' : (result.ok ? 'success' : 'danger'), result.message);
        } catch {
            if (!box.hidden) show('danger', 'Не удалось получить ответ. Проверьте соединение и сессию Битрикса.');
        } finally {
            button.classList.remove('ui-btn-wait');
            controls.forEach(control => { control.disabled = false; });
        }
    });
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
