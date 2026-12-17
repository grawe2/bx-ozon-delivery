// Окно привязано к текущему заказу. Все операции проверяет тот же обработчик, что и в разделе отправлений.
(() => {
    'use strict';
    const route = '/bitrix/admin/chestnov_ozon_orders.php';
    const card = new URL(location.href);
    const orderId = card.searchParams.get('ID');
    const edit = card.pathname.endsWith('/sale_order_edit.php');
    const once = Symbol.for('chestnov.ozondelivery.admin-orders');
    if (window[once] || !/^\/bitrix\/admin\/sale_order_(view|edit)\.php$/.test(card.pathname)
        || !/^[1-9]\d*$/.test(orderId) || !window.HTMLDialogElement?.prototype.showModal || !window.fetch) return;
    window[once] = true;

    function el(tag, name, text) {
        const node = document.createElement(tag);
        if (name) node.className = name;
        if (text) node.textContent = text;
        return node;
    }

    function scopedUrl(href) {
        const url = new URL(href, location.href);
        if (url.origin !== location.origin || url.pathname !== route
            || url.searchParams.get('order_id') !== orderId) return null;
        url.searchParams.delete('from_order');
        url.searchParams.set('popup', 'Y');
        return url;
    }

    function show(trigger, url) {
        if (document.querySelector('dialog.ch-oz-dialog')) return;
        const dialog = el('dialog', 'ch-oz-dialog');
        const header = el('header', 'ch-oz-header');
        const title = el('h2', '', 'Ozon Доставка');
        title.id = 'ch-oz-dialog-title';
        dialog.setAttribute('aria-labelledby', title.id);
        const close = el('button', 'ch-oz-close', '×');
        close.type = 'button';
        close.setAttribute('aria-label', 'Закрыть');
        close.autofocus = true;
        const heading = el('div');
        heading.append(el('div', 'ch-oz-order-id', 'Заказ №' + orderId), title);
        header.append(heading, close);
        const content = el('div', 'ch-oz-content');
        content.tabIndex = -1;
        const notice = el('p', 'ch-oz-notice');
        notice.setAttribute('role', 'status');
        notice.hidden = true;
        const full = el('a', 'ch-oz-full', 'Открыть в отдельной вкладке ↗');
        full.target = '_blank';
        full.rel = 'noopener noreferrer';
        const footer = el('footer', 'ch-oz-footer');
        footer.append(full);
        dialog.append(header);
        if (edit) dialog.append(el('p', 'ch-oz-edit-note', 'В Ozon передаются сохранённые данные заказа. Если вы внесли правки, сначала сохраните их в Битриксе.'));
        dialog.append(notice, content, footer);
        document.body.append(dialog);

        let pending = null, writing = false, updated = false;
        close.addEventListener('click', () => dialog.close());
        dialog.addEventListener('cancel', event => {
            if (writing) event.preventDefault();
        });
        dialog.addEventListener('close', () => {
            pending?.abort();
            dialog.remove();
            if (trigger.isConnected) trigger.focus({preventScroll: true});
            if (updated && trigger.isConnected) {
                let info = document.getElementById('ch-oz-order-updated');
                if (!info) {
                    info = el('span', 'ch-oz-updated');
                    info.id = 'ch-oz-order-updated';
                    info.setAttribute('role', 'status');
                    trigger.after(info);
                }
                info.textContent = edit
                    ? 'Данные Ozon обновлены. Проверьте отгрузку перед сохранением правок.'
                    : 'Данные Ozon обновлены. Обновите карточку для просмотра изменений.';
            }
        }, {once: true});

        function errorView(target, uncertain) {
            const error = el('p', 'ch-oz-warning', uncertain
                ? 'Нет подтверждения операции. Проверьте состояние отгрузки и кабинет Ozon перед повтором.'
                : 'Не удалось открыть отгрузки. Проверьте подключение и вход в Битрикс.');
            error.setAttribute('role', 'alert');
            const reload = el('button', 'adm-btn', 'Загрузить текущее состояние');
            reload.type = 'button';
            // Never replay a POST, even when the response was lost.
            reload.addEventListener('click', () => load(target));
            content.replaceChildren(error, reload);
        }

        async function load(target, form = null) {
            if (pending || !dialog.open || !target) return;
            const body = form ? new URLSearchParams(new FormData(form)) : null;
            const operation = body?.get('operation');
            writing = ['create', 'approve', 'cancel', 'sync', 'refresh'].includes(operation);
            const controller = new AbortController();
            pending = controller;
            const timer = setTimeout(() => controller.abort(), 90000);
            const page = new URL(target);
            page.searchParams.delete('popup');
            full.href = page.href;
            close.disabled = writing;
            content.inert = true;
            content.setAttribute('aria-busy', 'true');
            notice.hidden = false;
            notice.textContent = form ? 'Выполняем запрос…' : 'Загружаем отгрузки…';
            try {
                const response = await fetch(target.href, {
                    method: form ? 'POST' : 'GET', body,
                    credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                    headers: {'X-Requested-With': 'XMLHttpRequest'}, signal: controller.signal
                });
                if (!response.ok) throw new Error();
                if (operation === 'label' && response.headers.get('Content-Type')?.startsWith('application/pdf')) {
                    const file = await response.blob();
                    if (!dialog.open) return;
                    const download = el('a');
                    download.href = URL.createObjectURL(file);
                    download.download = 'ozon-' + body.get('shipment_id') + '.pdf';
                    dialog.append(download);
                    download.click();
                    download.remove();
                    setTimeout(() => URL.revokeObjectURL(download.href), 60000);
                    return;
                }
                const html = await response.text();
                if (!dialog.open) return;
                const doc = new DOMParser().parseFromString(html, 'text/html');
                const fragment = doc.body.firstElementChild;
                if (!fragment?.matches('.ch-oz-orders') || fragment.dataset.orderId !== orderId
                    || (fragment.dataset.shipmentId && fragment.dataset.shipmentId !== (target.searchParams.get('shipment_id') || '0'))
                    || fragment.querySelector('script, iframe, object, embed')) throw new Error();
                // Do not duplicate the parent page's Bitrix session field IDs.
                fragment.querySelectorAll('input[name="sessid"]').forEach(node => node.removeAttribute('id'));
                if (fragment.dataset.updated === 'Y') updated = true;
                content.replaceChildren(document.importNode(fragment, true));
            } catch {
                if (dialog.open) errorView(target, writing);
            } finally {
                clearTimeout(timer);
                pending = null;
                close.disabled = writing = false;
                content.inert = false;
                content.removeAttribute('aria-busy');
                notice.hidden = true;
                if (dialog.open) {
                    content.scrollTop = 0;
                    content.focus({preventScroll: true});
                }
            }
        }

        content.addEventListener('click', event => {
            const link = event.target.closest('a[href]');
            if (!link) return;
            event.preventDefault();
            const target = scopedUrl(link.href);
            if (target) load(target);
        });
        content.addEventListener('submit', event => {
            event.preventDefault();
            event.stopPropagation();
            const form = event.target;
            if (pending || form.method !== 'post' || !form.reportValidity()) return;
            const target = scopedUrl(form.action);
            if (target && target.searchParams.get('shipment_id') === form.elements.namedItem('shipment_id')?.value) {
                load(target, form);
            }
        });
        dialog.showModal();
        load(url);
    }

    // Preserve the plain admin link for opening in another tab and for browsers without dialog support.
    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest?.('a[href*="chestnov_ozon_orders.php"][href*="from_order=Y"]');
        if (!link) return;
        const url = scopedUrl(link.href);
        if (!url) return;
        event.preventDefault();
        event.stopPropagation();
        show(link, url);
    }, true);
})();
