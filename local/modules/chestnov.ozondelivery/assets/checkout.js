// Виджет ПВЗ в описании службы доставки. Все данные заказа проверяются на сервере.
(() => {
    'use strict';
    const marker = '.chestnov-ozon[data-delivery]';
    const fieldName = 'CHESTNOV_OZON_POINT';
    const once = Symbol.for('chestnov.ozondelivery.checkout');
    if (window[once]) return;
    window[once] = true;

    function element(tag, cls, text) {
        const el = document.createElement(tag);
        if (cls) el.className = 'coz-' + cls;
        if (text) el.textContent = text;
        return el;
    }

    function button(text, fn, cls = 'button') {
        const el = element('button', cls, text);
        el.type = 'button';
        el.addEventListener('click', fn);
        return el;
    }

    function phone(value) {
        const raw = String(value || '').trim();
        if (!/^\+?[\d ()-]+$/.test(raw)) return '';
        const digits = raw.replace(/\D/g, '');
        // У неполного номера с маской уже может быть 10 цифр вместе с кодом страны.
        if (/^\+/.test(raw) && !/^7\d{10}$/.test(digits)) return '';
        return /^(?:7|8)?\d{10}$/.test(digits) ? '7' + digits.slice(-10) : '';
    }

    function maskPhone(value, input) {
        const raw = value.replace(/\s/g, ' ').replace(/[‐‑–—]/g, '-');
        const digits = raw.replace(/\D/g, '');
        const prefix = /^[78]/.test(digits) && (digits.length !== 10 || /^\s*(?:\+|[78]\s*\()/.test(raw));
        const local = digits.slice(Number(prefix));
        // Не превращаем длинные и иностранные номера в чужой российский номер.
        if (!/^\s*\+?[\d ()-]*$/.test(raw) || local.length > 10 || (/^\s*\+/.test(raw) && !digits.startsWith('7'))) return raw;
        let formatted = digits ? '+7' : '';
        if (local) formatted += ' (' + local.slice(0, 3);
        if (local.length > 3) formatted += ') ' + local.slice(3, 6);
        if (local.length > 6) formatted += '-' + local.slice(6, 8);
        if (local.length > 8) formatted += '-' + local.slice(8);
        if (input && formatted !== input.value) {
            // Сохраняем позицию среди цифр, даже если на пути появилась скобка или дефис.
            const left = raw.slice(0, input.selectionStart).replace(/\D/g, '').length;
            const index = Math.max(0, left - Number(prefix));
            const caret = [...formatted.matchAll(/\d/g)][index + 1]?.index ?? formatted.length;
            input.value = formatted;
            input.setSelectionRange(caret, caret);
        }
        return formatted;
    }

    function deletePhoneDigit(event) {
        const input = event.target;
        if (!input.value.startsWith('+7') || !event.cancelable) return;
        const back = event.inputType === 'deleteContentBackward';
        if (!back && event.inputType !== 'deleteContentForward') return;
        let start = input.selectionStart, end = input.selectionEnd;
        if (start !== end) return;
        if (input.value === '+7') return input.select();
        // Backspace и Delete удаляют ближайшую цифру, пропуская разделители.
        if (back) {
            while (start > 2 && !/\d/.test(input.value[start - 1])) start--;
            if (start <= 2) return event.preventDefault();
            input.setSelectionRange(start - 1, end);
        } else {
            end = Math.max(2, end);
            while (end < input.value.length && !/\d/.test(input.value[end])) end++;
            input.setSelectionRange(Math.max(2, start), end + 1);
        }
    }

    function pointCard(point) {
        const card = element('div', 'card');
        const title = point.name && point.name !== point.address ? point.name : 'ПВЗ Ozon';
        card.append(element('strong', 'name', title), element('div', 'address', point.address));
        if (point.description && point.description !== title && point.description !== point.address) {
            card.append(element('div', 'description', point.description));
        }
        if (point.hours) {
            const days = point.hours.split(' · ');
            if (days.length === 1) {
                card.append(element('div', 'hours', 'Часы работы ' + point.hours));
            } else {
                const hours = element('details', 'hours');
                hours.append(element('summary', '', 'Часы работы'));
                for (const day of days) hours.append(element('div', '', day));
                card.append(hours);
            }
        }
        if (point.eta) card.append(element('div', 'eta', 'Срок доставки ' + point.eta));
        if (point.costText) card.append(element('strong', 'cost', 'Тариф Ozon ' + point.costText));
        return card;
    }

    function coords(lat, lon) {
        if (lat == null || lon == null || lat === '' || lon === '') return null;
        const a = Number(lat), b = Number(lon);
        return Math.abs(a) <= 90 && Math.abs(b) <= 180 && (a || b) ? [a, b] : null;
    }

    async function request(state, action, extra = {}, signal) {
        const sessid = window.BX?.bitrix_sessid?.();
        if (!sessid) throw new Error('Обновите страницу для проверки сеанса.');
        const {delivery, site, location} = state.cfg;
        const body = new URLSearchParams({action, delivery, site, location, sessid,
            phone: phone(state.tel), ...extra});
        const controller = new AbortController();
        const stop = () => controller.abort();
        if (signal?.aborted) stop();
        signal?.addEventListener('abort', stop, {once: true});
        const timeout = setTimeout(stop, 30000);
        let data;
        try {
            const response = await fetch('/bitrix/tools/chestnov_ozon_pickup.php', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'X-Requested-With': 'XMLHttpRequest'}, body, signal: controller.signal
            });
            data = await response.json();
            if (!response.ok && !data?.error) throw new Error();
        } catch {
            throw new Error('Не удалось связаться со службой доставки. Повторите попытку.');
        } finally {
            clearTimeout(timeout);
            signal?.removeEventListener('abort', stop);
        }
        if (data?.ok !== true) throw new Error(data?.error || 'Проверка доставки не пройдена.');
        return data;
    }

    // Используем уже подключённый API 2.1 либо ключ, указанный владельцем магазина.
    let loading;
    function maps(key) {
        if (!window.ymaps && !key) return Promise.resolve(null);
        if (loading) return loading;
        loading = new Promise(resolve => {
            const done = api => { clearTimeout(timer); resolve(api); };
            const timer = setTimeout(() => done(null), 6500);
            const ready = () => {
                if (!window.ymaps?.ready) return done(null);
                window.ymaps.ready(() => done(window.ymaps.Map ? window.ymaps : null));
            };
            if (window.ymaps) return ready();
            const script = element('script');
            script.src = 'https://api-maps.yandex.ru/2.1/?lang=ru_RU&apikey=' + encodeURIComponent(key);
            script.async = true;
            script.onload = ready;
            script.onerror = () => done(null);
            document.head.append(script);
        }).finally(() => { loading = null; });
        return loading;
    }

    // null — совпадений нет, undefined — геокодер недоступен или запрос отменён.
    function geocode(api, query, signal, delay) {
        if (!query || typeof api?.geocode !== 'function' || signal.aborted) return Promise.resolve();
        return new Promise(resolve => {
            const finish = place => {
                clearTimeout(timeout);
                signal.removeEventListener('abort', cancel);
                resolve(place);
            };
            const cancel = () => finish();
            const timeout = setTimeout(cancel, delay);
            signal.addEventListener('abort', cancel, {once: true});
            Promise.resolve().then(() => api.geocode(query, {results: 1})).then(response => {
                finish(response?.geoObjects?.get(0) ?? null);
            }).catch(cancel);
        });
    }

    function position(place) {
        const xy = place?.geometry?.getCoordinates?.();
        return Array.isArray(xy) ? coords(xy[0], xy[1]) : null;
    }

    // Область просмотра остаётся только в памяти этой формы. Изменение корзины
    // или тарифа не сбрасывает её, а другой населённый пункт получает свой центр.
    const views = new WeakMap();
    function chooser(state) {
        const courier = state.cfg.kind === 'courier';
        const dialog = element('dialog', 'dialog');
        dialog.setAttribute('aria-label', courier ? 'Адрес курьера Ozon' : 'Выбор пункта выдачи Ozon');
        const head = element('div', 'head');
        head.append(element('strong', 'title', courier ? 'Курьер Ozon' : 'Пункты выдачи Ozon'), button('Закрыть', close, 'link'));
        const layout = element('div', 'layout');
        const canvas = element('div', 'map');
        const viewport = element('div', 'viewport');
        if (!courier) canvas.append(viewport);
        const panel = element('div', 'panel');
        const status = element('div', 'status', 'Проверяем доступность доставки…');
        status.setAttribute('role', 'status');
        const search = element('input', 'input');
        search.type = 'search';
        search.placeholder = 'Поиск по загруженным адресам';
        search.setAttribute('aria-label', search.placeholder);
        const list = element('div', 'list');
        const more = button('Показать ещё', () => loadPage(), 'link');
        const expand = button('Расширить область поиска', () => { radius *= 2; refresh(); }, 'link');
        more.hidden = expand.hidden = search.hidden = canvas.hidden = true;
        const actions = element('div', 'actions');
        actions.append(more, expand);
        panel.append(status, search, list, actions);
        layout.append(canvas, panel);
        dialog.append(head, layout);
        document.body.append(dialog);
        const life = new AbortController();
        state.close = close;
        let map, api, timer, pending, preview, radius = 8, ids = [], selecting = false;
        const results = new Map();
        const {site, location, city, lat, lon} = state.cfg;
        const cityKey = JSON.stringify([site, location, city, location || city ? null : coords(lat, lon)]);
        const previous = views.get(state.form);
        const view = previous?.cityKey === cityKey ? previous : null;
        let center = view?.center || coords(lat, lon);
        let manualCity = false;
        const alive = () => !life.signal.aborted && forms.get(state.form) === state;

        function close() {
            if (life.signal.aborted) return;
            life.abort();
            hideCard();
            pending?.abort();
            clearTimeout(timer);
            if (!courier && map && center) {
                const xy = map.getCenter();
                const position = coords(xy?.[0], xy?.[1]);
                const zoom = map.getZoom();
                if (position && Number.isFinite(zoom)) {
                    views.set(state.form, {cityKey, center: position, zoom, manualCity});
                }
            }
            map?.destroy();
            state.close = null;
            if (dialog.open && dialog.close) dialog.close();
            dialog.remove();
        }

        function notice(text, error = false) {
            status.classList.toggle('coz-error', error);
            status.textContent = text;
        }

        function render() {
            const query = search.value.toLowerCase().trim();
            list.replaceChildren();
            for (const point of results.values()) {
                if (query && !(point.address + ' ' + point.name).toLowerCase().includes(query)) continue;
                const row = element('div', 'item');
                row.append(pointCard(point));
                const pick = button('Выбрать', () => select(point));
                pick.setAttribute('aria-label', 'Выбрать ' + point.address);
                row.append(pick);
                list.append(row);
            }
            if (!list.childElementCount) {
                notice(query ? 'Среди загруженных адресов совпадений нет.' : 'В этой области нет доступных адресов.');
            } else {
                notice('Найдено адресов в списке: ' + list.childElementCount);
            }
            search.hidden = results.size === 0;
        }

        async function select(point, card = null) {
            if (selecting) return;
            if (!card) hideCard();
            selecting = true;
            clearTimeout(timer);
            pending?.abort();
            panel.setAttribute('aria-busy', 'true');
            notice('Проверяем доставку заказа в выбранный пункт…');
            if (card) {
                card.pick.disabled = true;
                card.message.classList.remove('coz-error');
                card.message.textContent = status.textContent;
            }
            try {
                const data = await request(state, 'select', {point: point.id}, life.signal);
                if (!alive()) return;
                if (!data.point?.address || String(data.point.id) !== String(point.id)) {
                    throw new Error('Выберите другой пункт выдачи.');
                }
                close();
                setPoint(state, data.point, true);
            } catch (e) {
                if (alive()) {
                    notice(e.message, true);
                    // При быстром выборе с карты запрос соседних ПВЗ мог быть отменён.
                    if (map && !list.childElementCount) {
                        list.append(button('Обновить список адресов', refresh, 'link'));
                    }
                    if (card && preview === card) {
                        card.message.classList.add('coz-error');
                        card.message.textContent = e.message;
                    }
                }
            } finally {
                selecting = false;
                if (card) card.pick.disabled = false;
                panel.removeAttribute('aria-busy');
            }
        }

        function startRequest() {
            pending?.abort();
            pending = new AbortController();
            return pending.signal;
        }

        function courierForm() {
            const unavailable = 'Яндекс Карты недоступны. Попробуйте ещё раз позже или выберите другую доставку.';
            if (!api?.geocode || !api.Map || !api.Placemark) return notice(unavailable, true);
            list.remove();
            actions.remove();
            const form = element('form', 'courier');
            const locality = city?.split(',').pop().trim() || '';
            const fields = {};
            function field(name, title, max) {
                const label = element('label', 'label', title);
                const input = element('input', 'input');
                input.name = name;
                input.required = name !== 'apartment';
                input.maxLength = max;
                input.value = state.point?.courier?.[name] || '';
                fields[name] = input;
                label.append(input);
                form.append(label);
            }
            field('city', 'Город или посёлок', 160);
            if (locality) {
                fields.city.value = locality;
                fields.city.readOnly = true;
                fields.city.title = 'Чтобы сменить город, измените местоположение в заказе.';
            }
            field('street', 'Улица', 200);
            field('house_number', 'Дом и корпус', 50);
            field('apartment', 'Квартира или офис, если есть', 50);
            const preview = element('div', 'preview');
            const submit = element('button', 'button', 'Показать дом на карте');
            submit.type = 'submit';
            form.append(preview, submit);
            panel.append(form);
            let verified = null;
            function resetHouse() {
                pending?.abort();
                verified = null;
                map?.destroy();
                map = null;
                canvas.hidden = true;
                preview.replaceChildren();
                submit.textContent = 'Показать дом на карте';
                submit.disabled = false;
                notice('Укажите адрес до дома и проверьте точку на карте.');
            }
            resetHouse();
            form.addEventListener('input', resetHouse);
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (!alive() || submit.disabled || selecting) return;
                const address = Object.fromEntries(Object.entries(fields).map(([name, input]) => [name, input.value.trim()]));
                if (!address.city || !address.street || !address.house_number) return notice('Укажите город, улицу и дом.', true);
                const key = JSON.stringify(address);
                if (verified && verified.key !== key) resetHouse();
                const signal = startRequest();
                submit.disabled = true;
                try {
                    if (!verified) {
                        // Квартиру и телефон не передаём геокодеру. Центр города для курьера не подходит.
                        const area = locality ? city : address.city;
                        const region = /^Россия(,|$)/i.test(area) ? area : 'Россия, ' + area;
                        notice('Ищем дом на Яндекс Картах…');
                        const place = await geocode(api, [region, address.street, address.house_number].join(', '), signal, 8000);
                        if (!alive() || signal.aborted) return;
                        if (place === undefined) return notice(unavailable, true);
                        const meta = place?.properties?.get('metaDataProperty.GeocoderMetaData');
                        const country = place?.getCountryCode?.() || meta?.Address?.country_code || meta?.AddressDetails?.Country?.CountryNameCode;
                        const xy = position(place);
                        if (!xy || meta?.kind !== 'house' || meta.precision !== 'exact' || country !== 'RU') {
                            return notice('Не удалось точно определить дом в России. Уточните улицу, номер дома и корпус.', true);
                        }
                        canvas.hidden = false;
                        map = new api.Map(canvas, {center: xy, zoom: 17, controls: ['zoomControl']}, {autoFitToViewport: 'always'});
                        map.geoObjects.add(new api.Placemark(xy, {}, {preset: 'islands#blueDotIcon'}));
                        const found = place.getAddressLine?.() || meta.text || [region, address.street, address.house_number].join(', ');
                        preview.textContent = found + (address.apartment ? ', кв. / офис ' + address.apartment : '');
                        verified = {key, latitude: String(xy[0]), longitude: String(xy[1])};
                        submit.textContent = 'Подтвердить адрес';
                        return notice('Проверьте адрес и метку на карте.');
                    }
                    selecting = true;
                    form.inert = true;
                    notice('Проверяем доставку курьером…');
                    const {latitude, longitude} = verified;
                    const {point} = await request(state, 'courier', {...address, latitude, longitude}, signal);
                    if (!alive() || signal.aborted) return;
                    if (!point?.address || point.kind !== 'courier' || !/^courier-[a-f0-9]{16}$/.test(point.id)) {
                        throw new Error('Служба доставки не подтвердила адрес.');
                    }
                    close();
                    setPoint(state, point, true);
                } catch (e) {
                    if (!alive() || signal.aborted) return;
                    if (!selecting) resetHouse();
                    notice(selecting ? e.message : unavailable, true);
                } finally {
                    if (alive() && !signal.aborted) {
                        form.inert = false;
                        submit.disabled = selecting = false;
                    }
                }
            });
        }

        // Ручной поиск меняет область просмотра, но не код местоположения заказа.
        function cityPicker() {
            const controls = element('div', 'actions');
            const input = element('input', 'input');
            input.type = 'search';
            input.maxLength = 80;
            input.placeholder = 'Город или посёлок';
            input.setAttribute('aria-label', input.placeholder);
            const change = button('Сменить область поиска', resetSearch, 'link');
            change.hidden = true;
            controls.append(input, button('Найти', find));
            panel.insertBefore(controls, search);
            panel.insertBefore(change, status);
            input.addEventListener('keydown', event => {
                if (event.key === 'Enter') { event.preventDefault(); find(); }
            });
            input.addEventListener('input', () => {
                pending?.abort();
                list.replaceChildren();
                notice('Введите название населённого пункта и нажмите «Найти».');
            });

            function resetSearch() {
                if (selecting) return;
                hideCard();
                center = null;
                views.delete(state.form);
                clearTimeout(timer);
                pending?.abort();
                results.clear();
                ids = [];
                radius = 8;
                map?.geoObjects.removeAll();
                list.replaceChildren();
                change.hidden = search.hidden = more.hidden = expand.hidden = true;
                controls.hidden = false;
                notice(map ? 'Найдите город или укажите место на карте.' : 'Уточните город для поиска пунктов выдачи.');
                input.focus();
                input.select();
            }

            function choose(xy) {
                if (!alive() || !xy || center) return;
                pending?.abort();
                controls.hidden = true;
                change.hidden = false;
                center = xy;
                list.replaceChildren();
                if (map) {
                    notice('Ищем пункты выдачи…');
                    map.setCenter(xy, 12, {duration: 0});
                    clearTimeout(timer);
                    timer = setTimeout(refresh, 350);
                } else {
                    refresh();
                }
            }

            async function find() {
                const query = input.value.trim();
                if (query.length < 2 || query.length > 80) {
                    notice('Введите от 2 до 80 символов.', true);
                    input.focus();
                    return;
                }
                const signal = startRequest();
                list.replaceChildren();
                notice('Ищем населённый пункт…');
                try {
                    const data = await request(state, 'city', {query}, signal);
                    if (!alive() || signal.aborted) return;
                    for (const city of data.cities || []) {
                        const xy = coords(city.lat, city.lon);
                        if (!xy || !city.name) continue;
                        const row = element('div', 'item');
                        row.append(button(city.name, () => choose(xy), 'link'));
                        list.append(row);
                    }
                    notice(list.childElementCount ? 'Выберите населённый пункт.' : 'Ничего не найдено. Проверьте название города.');
                } catch (e) {
                    if (alive() && !signal.aborted) notice(e.message, true);
                }
            }

            if (center) {
                controls.hidden = true;
                change.hidden = false;
            } else resetSearch();
            return choose;
        }

        async function loadPage() {
            if (selecting) return;
            const signal = startRequest();
            const batch = ids.slice(0, 20);
            more.hidden = true;
            notice('Загружаем адреса…');
            try {
                if (batch.length) {
                    const data = await request(state, 'points', {ids: JSON.stringify(batch)}, signal);
                    if (signal.aborted || !alive()) return;
                    for (const p of data.points || []) {
                        if (p?.address && batch.includes(String(p.id))) results.set(String(p.id), p);
                    }
                    ids.splice(0, batch.length);
                }
                render();
            } catch (e) {
                if (!signal.aborted && alive()) notice(e.message, true);
            } finally {
                if (!signal.aborted && alive()) {
                    more.hidden = !ids.length;
                    expand.hidden = !!map || radius >= 64;
                }
            }
        }

        function hideCard(focusMap = false) {
            if (!preview) return;
            preview.controller.abort();
            preview.node.remove();
            preview = null;
            canvas.classList.remove('coz-with-card');
            if (focusMap) viewport.focus({preventScroll: true});
        }

        async function showCard(group) {
            hideCard();
            const id = group.ids[0];
            const node = element('section', 'map-card');
            node.setAttribute('aria-label', 'Пункт выдачи Ozon');
            const dismiss = button('×', () => hideCard(true), 'link');
            dismiss.setAttribute('aria-label', 'Закрыть карточку ПВЗ');
            const body = element('div', 'map-details');
            const message = element('div', 'status', 'Загружаем адрес…');
            message.setAttribute('role', 'status');
            node.append(dismiss, body, message);
            canvas.append(node);
            canvas.classList.add('coz-with-card');
            // Обновление списка при приближении карты не должно отменять запрос карточки.
            const card = {node, message, controller: new AbortController(), xy: group.xy};
            preview = card;
            const {signal} = card.controller;
            dismiss.focus({preventScroll: true});
            try {
                let point = results.get(id);
                map.setCenter(group.xy, Math.max(18, map.getZoom()), {duration: 0});
                if (!point) {
                    const data = await request(state, 'points', {ids: JSON.stringify([id])}, signal);
                    if (signal.aborted || !alive()) return;
                    point = data.points?.find(item => String(item?.id) === id);
                }
                if (!point?.address) throw new Error('Пункт выдачи недоступен. Выберите другой адрес.');
                message.textContent = '';
                body.append(pointCard(point));
                card.pick = button('Выбрать этот пункт', () => select(point, card));
                node.append(card.pick);
            } catch (e) {
                if (signal.aborted || !alive()) return;
                message.classList.add('coz-error');
                message.textContent = e.message;
            }
        }

        function showClusters(groups) {
            map.geoObjects.removeAll();
            groups.forEach(group => {
                const count = Math.max(Number(group.count) || 0, group.ids.length);
                const pin = new api.Placemark(group.xy, count > 1 ? {iconContent: String(count)} : {}, {
                    preset: count > 1 ? 'islands#blueCircleIcon' : 'islands#blueDotIcon'
                });
                pin.events.add('click', event => {
                    event?.stopPropagation?.();
                    if (selecting || !alive()) return;
                    if (count === 1) return showCard(group);
                    hideCard();
                    if (map.getZoom() < 18) {
                        map.setCenter(group.xy, Math.min(18, map.getZoom() + 2));
                    } else {
                        clearTimeout(timer);
                        ids = group.ids.slice();
                        results.clear();
                        search.value = '';
                        list.replaceChildren();
                        loadPage();
                    }
                });
                map.geoObjects.add(pin);
            });
        }

        // Без карт центр берём из местоположения заказа. Радиус задаётся в километрах.
        async function refresh() {
            if (!alive() || selecting || !center) return;
            const signal = startRequest();
            const [lat, lon] = map ? map.getCenter() : center;
            const dy = radius / 111, dx = dy / Math.max(0.1, Math.cos(lat * Math.PI / 180));
            const [[south, west], [north, east]] = map ? map.getBounds() : [
                [Math.max(-90, lat - dy), Math.max(-180, lon - dx)],
                [Math.min(90, lat + dy), Math.min(180, lon + dx)]
            ];
            const zoom = map ? Math.max(0, Math.min(19, Math.round(map.getZoom()))) : 13 - Math.log2(radius / 8);
            more.hidden = expand.hidden = search.hidden = true;
            search.value = '';
            list.replaceChildren();
            results.clear();
            notice('Ищем пункты выдачи…');
            try {
                const data = await request(state, 'map', {south, west, north, east, zoom}, signal);
                if (signal.aborted || !alive()) return;
                const groups = [];
                for (const item of data.clusters || []) {
                    const xy = coords(item.lat, item.lon);
                    const values = Array.isArray(item.ids) ? item.ids.filter(v => v != null && v !== '').map(String) : [];
                    if (!xy || (!values.length && !(item.count > 1))) continue;
                    const distance = ((xy[0] - lat) / dy) ** 2 + ((xy[1] - lon) / dx) ** 2;
                    groups.push({xy, distance, ids: values, count: item.count});
                }
                groups.sort((a, b) => a.distance - b.distance);
                if (map) showClusters(groups);
                ids = Array.from(new Set(groups.flatMap(g => g.ids)));
                if (map && groups.length && !ids.length) return notice('Приблизьте карту, чтобы увидеть адреса.');
                await loadPage();
            } catch (e) {
                if (signal.aborted || !alive()) return;
                notice(e.message, true);
                list.replaceChildren(button('Повторить поиск', refresh, 'link'));
            }
        }

        async function open() {
            try {
                const check = await request(state, 'check', {}, life.signal);
                if (!alive()) return;
                state.emailRequired = !!check.emailRequired;
                sync(state);
                if (state.emailRequired && !property(state.form, state.cfg.emailId)?.value) {
                    panel.prepend(element('div', 'hint', 'После выбора пункта заполните электронную почту в заказе. Она нужна для получения заказа без аккаунта Ozon.'));
                }
                if (courier && !state.cfg.key?.trim()) {
                    return notice('Проверка адреса курьера не настроена. Выберите другую доставку или обратитесь в магазин.', true);
                }
                notice(courier ? 'Загружаем карту…' : 'Загружаем пункты выдачи…');
                api = await maps(state.cfg.key).catch(() => null);
                if (!alive()) return;
                if (courier) return courierForm();
                if (!view && api && state.cfg.city) {
                    notice('Ищем город на Яндекс Картах…');
                    const xy = position(await geocode(api, state.cfg.city, life.signal, 3500));
                    if (!alive()) return;
                    if (xy) center = xy;
                }
                manualCity = !center || !!view?.manualCity;
                const choose = manualCity ? cityPicker() : null;
                try {
                    if (api) {
                        canvas.hidden = false;
                        viewport.tabIndex = -1;
                        viewport.setAttribute('aria-label', 'Карта пунктов выдачи');
                        map = new api.Map(viewport, {
                            center: center || [61, 90], zoom: view?.zoom ?? (center ? 12 : 3),
                            controls: choose ? ['zoomControl', 'searchControl'] : ['zoomControl']
                        }, {autoFitToViewport: 'always'});
                        map.events.add('click', event => {
                            if (event.get('target') !== map || selecting) return;
                            hideCard();
                            if (choose) choose(coords(...event.get('coords')));
                        });
                        if (choose) {
                            if (!center && !pending) notice('Найдите город или укажите место на карте.');
                            const control = map.controls?.get('searchControl');
                            control?.events.add('resultselect', event => {
                                control.getResult(event.get('index')).then(result => {
                                    if (result?.geometry) choose(coords(...result.geometry.getCoordinates()));
                                }, () => {});
                            });
                        }
                        map.events.add('boundschange', () => {
                            if (selecting || !center) return;
                            if (preview) {
                                const xy = map.getCenter();
                                if (preview.xy.some((value, i) => Math.abs(value - xy[i]) > 0.00001)) hideCard();
                            }
                            clearTimeout(timer);
                            pending?.abort();
                            timer = setTimeout(refresh, 350);
                        });
                    }
                } catch {
                    map?.destroy();
                    map = null;
                    canvas.hidden = true;
                }
                if (center && (!pending || map)) await refresh();
            } catch (e) {
                if (alive()) notice(e.message, true);
            }
        }

        dialog.addEventListener('close', close);
        dialog.addEventListener('cancel', event => {
            if (!preview) return;
            event.preventDefault();
            hideCard(true);
        });
        search.addEventListener('input', render);
        if (dialog.showModal) dialog.showModal();
        else dialog.setAttribute('open', '');
        open();
    }

    const forms = new Map();
    const widgets = new WeakMap();
    function property(form, id) {
        if (!/^[1-9]\d*$/.test(id || '')) return null;
        return form.querySelector('[name="ORDER_PROP_' + id + '"], [name="ORDER_PROP_' + id + '[]"], #soa-property-' + id);
    }

    function unlock(state, field) {
        if (!field) return;
        if (field.hasAttribute('data-coz-locked')) {
            field.readOnly = false;
            field.removeAttribute('data-coz-locked');
        }
        if (state.point && field.value === state.point.address) field.value = state.original ?? '';
    }

    function lock(state, field) {
        if (state.addressField !== field) unlock(state, state.addressField);
        state.addressField = field;
        if (state.original === undefined) state.original = field.value;
        // Не снимаем чужой readonly при возврате к другой службе доставки.
        if (!field.readOnly) {
            field.readOnly = true;
            field.setAttribute('data-coz-locked', '');
        }
    }

    // Только явный выбор и сброс тарифа. При перерисовке формы и restore не вызываем.
    function recalculate(state) {
        const component = window.BX?.Sale?.OrderAjaxComponent || window.BX?.saleOrderAjax;
        if (typeof component?.sendRequest === 'function') {
            component.sendRequest();
        } else {
            const field = property(state.form, state.cfg.addressId)
                || state.form.querySelector('input[name="' + fieldName + '"]');
            field?.dispatchEvent(new Event('change', {bubbles: true}));
        }
    }

    function sync(state, notify = false) {
        const {form, cfg, point, tel} = state;
        const courier = cfg.kind === 'courier';
        let hidden = form.querySelector('input[name="' + fieldName + '"]');
        if (!hidden) {
            hidden = element('input');
            hidden.type = 'hidden';
            hidden.name = fieldName;
            form.append(hidden);
        }
        hidden.value = point ? String(point.id) : '';
        for (const node of state.nodes) {
            const widget = widgets.get(node);
            if (!widget) continue;
            if (widget.input.value !== tel) widget.input.value = tel;
            if (widget.point !== point || widget.message !== state.message) {
                const empty = courier ? 'Адрес курьера не подтверждён' : 'Пункт выдачи не выбран';
                widget.summary.replaceChildren(point ? pointCard(point) : state.message || empty);
                widget.point = point;
                widget.message = state.message;
            }
            widget.clear.hidden = !point;
            widget.open.disabled = !!state.clearing;
            widget.hint.hidden = !state.emailRequired || !!property(form, cfg.emailId)?.value;
            const label = courier ? (point ? 'Изменить адрес' : 'Указать адрес курьера')
                : (point ? 'Изменить пункт выдачи' : 'Выбрать пункт выдачи');
            if (widget.open.textContent !== label) widget.open.textContent = label;
        }
        if (!point) return;
        const address = property(form, cfg.addressId), contact = property(form, cfg.phoneId);
        const changed = [];
        if (address) {
            lock(state, address);
            if (address.value !== point.address) {
                address.value = point.address;
                changed.push(address);
            }
        }
        if (contact && phone(contact.value) !== phone(tel)) {
            contact.value = tel;
            changed.push(contact);
        }
        if (notify && point.costText) return recalculate(state);
        if (notify) for (const field of changed) {
            field.dispatchEvent(new Event('input', {bubbles: true}));
            field.dispatchEvent(new Event('change', {bubbles: true}));
        }
    }

    function setPoint(state, point, notify) {
        if (!point?.id || !point.address) return;
        if ((state.cfg.kind === 'courier') !== (point.kind === 'courier')) return;
        if (!phone(state.tel) && phone(point.phone)) state.tel = maskPhone('+' + phone(point.phone));
        if (typeof point.emailRequired === 'boolean') state.emailRequired = point.emailRequired;
        state.message = '';
        state.point = point;
        sync(state, notify);
    }

    function reset(state) {
        state.close?.();
        state.restore.abort();
        const address = property(state.form, state.cfg.addressId);
        unlock(state, state.addressField);
        if (address !== state.addressField) unlock(state, address);
        state.addressField = null;
        state.form.querySelector('input[name="' + fieldName + '"]')?.remove();
        state.original = undefined;
        state.point = null;
    }

    async function clearPoint(state) {
        const point = state.point;
        if (!point) return;
        reset(state);
        state.emailRequired = false;
        state.clearing = true;
        state.message = 'Сбрасываем выбор…';
        sync(state);
        try {
            await request(state, 'clear', {point: point.id});
            state.message = '';
            if (point.costText && forms.get(state.form) === state) recalculate(state);
        } catch {
            state.message = 'Не удалось сбросить выбор на сервере. Укажите адрес доставки заново.';
        } finally {
            state.clearing = false;
            if (forms.get(state.form) === state) sync(state);
        }
    }

    function changePhone(state, value) {
        if (state.tel === value) return;
        const changed = !phone(value) || phone(state.tel) !== phone(value);
        state.tel = value;
        if (changed) {
            state.emailRequired = false;
            state.restore.abort();
            state.close?.();
            if (state.point) return clearPoint(state);
        }
        sync(state);
    }

    // Стандартное поле получает цифры сразу. Событие change откладываем до завершения
    // ввода, чтобы пересчёт Битрикса не заменил виджет под курсором после каждой цифры.
    function mirrorPhone(state, type) {
        const contact = property(state.form, state.cfg.phoneId);
        if (!contact || state.mirroring || forms.get(state.form) !== state) return;
        if (type === 'input') {
            if (contact.value === state.tel) return;
            contact.value = state.tel;
            state.pendingContact = contact;
        } else {
            if (state.pendingContact !== contact) return;
            state.pendingContact = null;
        }
        state.mirroring = true;
        try {
            contact.dispatchEvent(new Event(type, {bubbles: true}));
        } finally {
            state.mirroring = false;
        }
    }

    function mount(node, state) {
        const previous = widgets.get(node);
        if (previous?.state === state && node.contains(previous.input)) return;
        const input = element('input', 'input');
        input.type = 'tel';
        input.autocomplete = 'tel';
        input.placeholder = '+7 (999) 000-00-00';
        const label = element('label', 'label', 'Телефон получателя');
        label.append(input);
        const summary = element('div', 'status');
        summary.setAttribute('role', 'status');
        const hint = element('div', 'hint', 'Заполните электронную почту в контактных данных заказа для получения без аккаунта Ozon.');
        const open = button('Выбрать пункт выдачи', () => {
            if (state.close) return;
            changePhone(state, input.value);
            if (!phone(state.tel)) {
                input.setCustomValidity('Введите номер телефона с кодом +7.');
                input.reportValidity();
                input.setCustomValidity('');
                input.focus();
                return;
            }
            state.restore.abort();
            chooser(state);
        });
        input.addEventListener('beforeinput', deletePhoneDigit);
        input.addEventListener('input', event => {
            input.setCustomValidity('');
            // После удаления последних цифр в поле может остаться один код страны.
            const fullNumber = state.tel === '+7' && event.data && phone(maskPhone(event.data));
            changePhone(state, maskPhone(fullNumber ? event.data : input.value, input));
            mirrorPhone(state, 'input');
        });
        input.addEventListener('change', () => mirrorPhone(state, 'change'));
        input.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); open.click(); }
        });
        const clear = button('Сбросить выбор', () => clearPoint(state), 'link');
        widgets.set(node, {state, input, summary, open, hint, clear, point: false});
        node.replaceChildren(label, summary, hint, open, clear);
        if (state.cfg.kind === 'courier') node.prepend(element('strong', 'title', 'Курьер Ozon'));
    }

    // У Аспро список и карточка доставки могут одновременно показывать одно описание.
    const observed = new Set();
    const layout = typeof ResizeObserver === 'function' ? new ResizeObserver(queue) : null;
    function showOneDescription(nodes, parents) {
        let visible = false;
        for (const node of nodes) {
            const parent = node.parentElement;
            if (!parent.matches('.bx-soa-pp-list-description, .bx-soa-pp-company-description')) continue;
            parents.add(parent);
            if (!parent.getClientRects().length || getComputedStyle(parent).visibility === 'hidden') continue;
            node.hidden = visible;
            visible = true;
        }
    }

    // Битрикс и Аспро заменяют блоки формы при пересчёте и могут выводить два описания.
    function scan() {
        const groups = new Map();
        const parents = new Set();
        for (const node of document.querySelectorAll(marker)) {
            const form = node.closest('form') || document.querySelector('#bx-soa-order-form,form[name="ORDER_FORM"]');
            if (!form) continue;
            if (!groups.has(form)) groups.set(form, []);
            groups.get(form).push(node);
        }
        for (const [form, state] of forms) {
            if (!form.isConnected) { reset(state); forms.delete(form); }
            else if (!groups.has(form)) groups.set(form, []);
        }
        for (const [form, nodes] of groups) {
            const checked = form.querySelector('input[name="DELIVERY_ID"]:checked, select[name="DELIVERY_ID"]')
                || form.querySelector('input[type="hidden"][name="DELIVERY_ID"]');
            const selected = checked?.value || (!form.querySelector('input[type="radio"][name="DELIVERY_ID"]') && nodes[0]?.dataset.delivery);
            const active = nodes.filter(node => {
                node.hidden = selected !== node.dataset.delivery;
                return !node.hidden;
            });
            let state = forms.get(form);
            if (!active.length && state && ((!checked && !nodes.length) || checked?.value === state.cfg.delivery)) {
                state.nodes = [];
                sync(state);
                continue;
            }
            const cfg = active[0]?.dataset;
            const location = cfg && (cfg.location || property(form, cfg.locationId)?.value || '');
            const id = cfg && [cfg.delivery, cfg.site, cfg.kind, cfg.key, cfg.revision, location, cfg.city, cfg.lat, cfg.lon, cfg.phoneId, cfg.addressId, cfg.emailId].join('|');
            if (state && state.id !== id) {
                reset(state);
                forms.delete(form);
                state = null;
            }
            if (!cfg) continue;
            if (!state) {
                const tel = maskPhone(property(form, cfg.phoneId)?.value || '');
                state = {form, id, tel, cfg: {...cfg, location}, restore: new AbortController()};
                forms.set(form, state);
                request(state, 'restore', {}, state.restore.signal).then(({point}) => {
                    if (!state.restore.signal.aborted && point && (!phone(state.tel) || phone(point.phone) === phone(state.tel))) {
                        setPoint(state, point, false);
                    }
                }).catch(() => { /* При недоступной сессии доступен новый выбор. */ });
            }
            state.nodes = active.filter(node => node.dataset.delivery === cfg.delivery);
            showOneDescription(state.nodes, parents);
            for (const node of state.nodes) mount(node, state);
            sync(state);
        }
        for (const parent of observed) {
            if (parents.has(parent)) continue;
            layout?.unobserve(parent);
            observed.delete(parent);
        }
        for (const parent of parents) {
            if (observed.has(parent)) continue;
            layout?.observe(parent);
            observed.add(parent);
        }
    }

    let frame = 0;
    function queue() {
        if (!frame) frame = requestAnimationFrame(() => { frame = 0; scan(); });
    }
    function init() {
        new MutationObserver(records => {
            if (records.some(r => r.type === 'attributes' ? r.target.matches(marker) : !r.target.closest?.('.coz-dialog,' + marker))) queue();
        }).observe(document.body, {
            subtree: true, childList: true, attributeFilter: ['data-revision', 'data-location', 'data-city', 'data-delivery', 'data-lat', 'data-lon', 'data-kind', 'data-key']
        });
        function updatePhone(event) {
            for (const state of forms.values()) {
                if (!state.mirroring && event.target === property(state.form, state.cfg.phoneId)) {
                    state.pendingContact = null;
                    changePhone(state, maskPhone(event.target.value));
                }
            }
        }
        document.addEventListener('change', event => {
            if (event.target.name === 'DELIVERY_ID') scan();
            else { updatePhone(event); queue(); }
        }, true);
        document.addEventListener('input', updatePhone, true);
        if (window.BX?.addCustomEvent) {
            BX.addCustomEvent('onSaleComponentOrderShowAjaxAnswer', queue);
            BX.addCustomEvent('onAjaxSuccess', queue);
        }
        scan();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once: true});
    else init();
})();
