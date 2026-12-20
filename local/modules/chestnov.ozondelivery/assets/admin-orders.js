// Окно привязано к текущему заказу. Все операции проверяет тот же обработчик, что и в разделе отправлений.
(() => {
    'use strict';
    const route = '/bitrix/admin/chestnov_ozon_orders.php';
    const card = new URL(location.href);
    const edit = card.pathname.endsWith('/sale_order_edit.php');
    const id = card.searchParams.get('ID');
    const creating = card.pathname.endsWith('/sale_order_create.php') || (edit && (!id || id === '0'));
    const orderId = creating ? '0' : id;
    const once = Symbol.for('chestnov.ozondelivery.admin-orders');
    if (window[once]) return;
    window[once] = true;

    function resetCoordinates(event) {
        const field = event.target;
        const form = field.closest?.('.ch-oz-orders [data-ozon-courier] form[data-operation="pick_check"]');
        if (!form || !['city', 'street', 'house_number', 'apartment', 'latitude', 'longitude'].includes(field.name)) return;
        if (field.name !== 'latitude' && field.name !== 'longitude') {
            form.elements.namedItem('latitude').value = '';
            form.elements.namedItem('longitude').value = '';
        }
        form.querySelector('[data-geocode-result]')?.remove();
        form.querySelector('input[name="point_id"]')?.remove();
    }
    document.addEventListener('input', resetCoordinates);
    document.addEventListener('change', resetCoordinates);
    if (!/^\/bitrix\/admin\/sale_order_(view|edit|create)\.php$/.test(card.pathname)
        || (!creating && !/^[1-9]\d*$/.test(orderId)) || !window.HTMLDialogElement?.prototype.showModal || !window.fetch) return;

    function el(tag, name, text) {
        const node = document.createElement(tag);
        if (name) node.className = name;
        if (text) node.textContent = text;
        return node;
    }

    function scopedUrl(href) {
        const url = new URL(href, location.href);
        const query = url.searchParams;
        if (url.origin !== location.origin || url.pathname !== route) return null;
        if (creating) {
            if (query.get('new_order') !== 'Y' || (query.get('order_id') || '0') !== '0'
                || (query.get('shipment_id') || '0') !== '0') return null;
        } else if (query.has('new_order') || query.get('order_id') !== orderId) return null;
        url.searchParams.delete('from_order');
        url.searchParams.set('popup', 'Y');
        return url;
    }

    function orderForm() {
        // Панель Битрикса содержит и другие формы. Имя основной формы зависит от шаблона.
        const forms = Array.from(document.forms).filter(form => {
            if (form.closest('dialog') || form.method !== 'post') return false;
            const action = new URL(form.action, location.href);
            return action.origin === location.origin && /^\/bitrix\/admin\/sale_order_(create|edit)\.php$/.test(action.pathname);
        });
        const candidates = forms.filter(form => form.querySelector(
            '[name^="SHIPMENT["][name$="[DELIVERY_ID]"], [name^="ORDER_PROP_"], input[name="FIND_BUYER"]'
        ) || (form.elements.namedItem('USER_ID') && form.elements.namedItem('PERSON_TYPE_ID')));
        if (candidates.length) return candidates.length === 1 ? candidates[0] : null;
        const named = forms.filter(form => [form.id, form.name].some(value =>
            /^(?:sale[_-]?)?order(?:[_-]?(?:create|edit))?[_-]?form$/i.test(value)));
        return named.length === 1 ? named[0] : null;
    }

    function selectPoint(trigger, choice) {
        const value = choice.dataset.ozonChoice;
        const address = choice.dataset.address?.trim();
        const form = orderForm();
        if (!form || !address || !/^[1-9]\d*:[1-9]\d*$/.test(value)) return false;
        const name = 'CHESTNOV_OZON_MANUAL';
        let field = form.elements.namedItem(name);
        if (field && !(field instanceof HTMLInputElement && field.type === 'hidden')) return false;
        if (!field) {
            field = el('input');
            field.type = 'hidden';
            field.name = name;
            form.append(field);
        }
        field.value = value;
        const note = document.getElementById('ch-oz-new-point') || el('span', 'ch-oz-updated');
        note.id = 'ch-oz-new-point';
        note.setAttribute('role', 'status');
        const clear = el('button', 'adm-btn', 'Сбросить выбор ПВЗ');
        clear.type = 'button';
        clear.addEventListener('click', () => {
            field.remove();
            note.remove();
            trigger.focus({preventScroll: true});
        });
        note.replaceChildren(el('strong', '', 'ПВЗ Ozon · ' + address), ' Проверим доставку при сохранении заказа. ', clear);
        trigger.after(note);
        return true;
    }

    function show(trigger, url) {
        if (document.querySelector('dialog.ch-oz-dialog')) return;
        const dialog = el('dialog', 'ch-oz-dialog adm-detail-content');
        const header = el('header', 'ch-oz-header adm-detail-title');
        const title = el('strong', '', creating ? 'Выбрать ПВЗ Ozon' : 'Ozon Доставка');
        title.id = 'ch-oz-dialog-title';
        dialog.setAttribute('aria-labelledby', title.id);
        const close = el('button', 'ch-oz-close adm-btn', '×');
        close.type = 'button';
        close.setAttribute('aria-label', 'Закрыть');
        close.autofocus = true;
        const heading = el('div');
        heading.append(el('div', 'ch-oz-order-id', creating ? 'Новый заказ' : 'Заказ №' + orderId), title);
        header.append(heading, close);
        const content = el('div', 'ch-oz-content');
        content.tabIndex = -1;
        const notice = el('p', 'ch-oz-notice adm-info-message');
        notice.setAttribute('role', 'status');
        notice.hidden = true;
        const full = el('a', 'ch-oz-full', 'Открыть в отдельной вкладке ↗');
        full.target = '_blank';
        full.rel = 'noopener noreferrer';
        const footer = el('footer', 'ch-oz-footer adm-detail-content-btns');
        footer.append(full);
        dialog.append(header);
        if (edit && !creating) dialog.append(el('p', 'ch-oz-edit-note adm-info-message', 'В Ozon передаются сохранённые данные заказа. Если вы внесли правки, сначала сохраните их в Битриксе.'));
        dialog.append(notice, content);
        if (!creating) dialog.append(footer);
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
            if (!creating && updated && trigger.isConnected) {
                let info = document.getElementById('ch-oz-order-updated');
                if (!info) {
                    info = el('span', 'ch-oz-updated');
                    info.id = 'ch-oz-order-updated';
                    info.setAttribute('role', 'status');
                    trigger.after(info);
                }
                info.textContent = edit
                    ? 'Данные Ozon обновлены. Скопируйте несохранённые правки и перезагрузите карточку перед сохранением, чтобы не вернуть старый адрес или трек-номер.'
                    : 'Данные Ozon обновлены. Обновите карточку для просмотра изменений.';
            }
        }, {once: true});

        function errorView(target, uncertain) {
            const error = el('p', 'adm-info-message adm-info-message-red', uncertain
                ? 'Нет подтверждения операции. Проверьте состояние отгрузки и кабинет Ozon перед повтором.'
                : 'Не удалось открыть отгрузки. Проверьте подключение и вход в Битрикс.');
            error.setAttribute('role', 'alert');
            const reload = el('button', 'adm-btn', 'Загрузить текущее состояние');
            reload.type = 'button';
            // Never replay a POST, even when the response was lost.
            reload.addEventListener('click', () => load(target));
            content.replaceChildren(error, reload);
        }

        async function load(target, form = null, locate = false) {
            if (pending || !dialog.open || !target) return;
            const body = form ? new URLSearchParams(new FormData(form)) : null;
            if (locate) body.set('locate_house', 'Y');
            const operation = body?.get('operation');
            writing = ['create', 'approve', 'cancel', 'sync', 'refresh', 'pick_save', 'recover'].includes(operation);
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
            notice.textContent = form ? 'Выполняем запрос…' : creating ? 'Загружаем поиск ПВЗ…' : 'Загружаем отгрузки…';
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
                    const number = body.get('posting');
                    const suffix = number ? '-' + number.replace(/[^a-zA-Z0-9._-]/g, '_') : '';
                    download.download = 'ozon-' + body.get('shipment_id') + suffix + '.pdf';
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
                    || (creating && fragment.dataset.shipmentId !== '0')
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
            const choice = event.target.closest('button[data-ozon-choice]');
            if (creating && choice && !pending) {
                event.preventDefault();
                if (selectPoint(trigger, choice)) dialog.close();
                else {
                    notice.hidden = false;
                    notice.textContent = 'Не удалось привязать ПВЗ к форме заказа. Проверьте форму и выбранный пункт.';
                }
                return;
            }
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
            const locate = event.submitter?.name === 'locate_house';
            if (pending || form.method !== 'post' || (!locate && !form.reportValidity())) return;
            const target = scopedUrl(form.action);
            if (target && target.searchParams.get('shipment_id') === form.elements.namedItem('shipment_id')?.value) {
                load(target, form, locate);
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
