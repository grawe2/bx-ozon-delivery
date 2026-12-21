// Запуск: node tests/checkout.cjs. Нужен Playwright с Chromium или PLAYWRIGHT_EXECUTABLE.
// Все обращения браузера перехватываются, данные и карта тестовые.
const assert = require('node:assert/strict');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const marker = '<div class="chestnov-ozon" data-delivery="123" data-site="s1" data-lat="55.75" data-lon="37.6" data-phone-id="1" data-address-id="2" data-email-id="4" data-location-id="3" data-location="MSK"></div>';
const html = '<!doctype html><html lang="ru"><head><meta charset="UTF-8"></head><body>' +
    '<form name="ORDER_FORM" id="bx-soa-order-form">' +
    '<input type="radio" name="DELIVERY_ID" value="123" checked><input type="radio" name="DELIVERY_ID" value="456">' +
    '<input name="ORDER_PROP_1"><textarea name="ORDER_PROP_2">Дом</textarea>' +
    '<input name="ORDER_PROP_3" value="MSK"><input name="ORDER_PROP_4">' +
    '<section>' + marker + '</section><aside hidden>' + marker + '</aside></form></body></html>';

async function run(browser) {
    const page = await browser.newPage({viewport: {width: 350, height: 695}, serviceWorkers: 'block'});
    page.setDefaultTimeout(4500);
    const calls = [], errors = [];
    let saved = null, reject = false, dynamic = false, expectedCenter = [55.75, 37.6];
    let clusters, delayPoint, delayPage;
    page.on('pageerror', err => errors.push(err.message));
    await page.route('**/*', async route => {
        const req = route.request();
        if (req.url() === 'https://checkout.invalid/') return route.fulfill({contentType: 'text/html', body: html});
        if (req.url() !== 'https://checkout.invalid/bitrix/tools/chestnov_ozon_pickup.php') {
            errors.push('Неожиданный сетевой запрос ' + req.url());
            return route.abort();
        }
        const body = Object.fromEntries(new URLSearchParams(req.postData()));
        calls.push(body);
        assert.equal(req.method(), 'POST');
        assert.equal(body.delivery, '123');
        assert.equal(body.site, 's1');
        assert.equal(body.sessid, 'test');
        assert(['MSK','EKB'].includes(body.location));
        let json = {ok: true};
        const point = id => ({
            id, name: '<img src=x>', address: 'Город, дом ' + id,
            description: dynamic ? '' : 'Вход со двора <img src=x>',
            hours: id === '1' ? '01.03 10:00–20:00 · 02.03 выходной' : '10:00–20:00',
            lat: 55.74, lon: 37.6
        });
        switch (body.action) {
            case 'restore': json.point = body.location === 'MSK' ? saved : null; break;
            case 'clear':
                assert.equal(body.point, saved.id);
                saved = null;
                break;
            case 'check': json.emailRequired = true; break;
            case 'city':
                assert(body.query.length >= 2 && body.query.length <= 80);
                json.cities = body.query === 'Москва' ? [
                    {name: 'Москва, Россия', lat: 55.75, lon: 37.6},
                    {name: 'Город без координат', lat: null, lon: null}
                ] : [];
                break;
            case 'map': {
                const [lat, lon] = expectedCenter;
                assert(+body.south < lat && +body.north > lat && +body.west < lon && +body.east > lon);
                assert(Math.abs((+body.south + +body.north) / 2 - lat) < 0.00001);
                assert(Math.abs((+body.west + +body.east) / 2 - lon) < 0.00001);
                json.clusters = clusters || [{lat, lon, count: 21, ids: Array.from({length: 21}, (_, i) => String(i + 1))}];
                break;
            }
            case 'points':
                assert(JSON.parse(body.ids).length <= 20);
                if (body.ids === '["22"]' && delayPoint) await delayPoint;
                if (delayPage && JSON.parse(body.ids).length > 1) await delayPage;
                json.points = JSON.parse(body.ids).map(point);
                break;
            case 'courier': {
                if (reject) {
                    json = {ok: false, error: 'Курьер не доставляет по этому адресу'};
                    break;
                }
                const {city, street, house_number, apartment, latitude, longitude, phone} = body;
                saved = {
                    id: 'courier-1234567890abcdef', kind: 'courier', name: 'Курьер Ozon', phone,
                    address: [city, street, house_number, apartment].filter(Boolean).join(', '),
                    courier: {city, street, house_number, apartment, coordinates: {latitude, longitude}},
                    eta: 'до 15.03', emailRequired: true
                };
                json.point = saved;
                break;
            }
            case 'select':
                if (reject) json = {ok: false, error: 'Доставка недоступна'};
                else {
                    saved = {...point(body.point), phone: body.phone, eta: 'Через два дня'};
                    if (dynamic) saved.costText = '325,00 ₽';
                    json.point = saved;
                }
                break;
            default: throw new Error('Неизвестный метод');
        }
        await route.fulfill({json});
    });

    async function init(withCenter = true, cityName = '', courierKey = null) {
        await page.goto('https://checkout.invalid/');
        if (cityName) {
            await page.locator('.chestnov-ozon').evaluateAll((nodes, name) => {
                for (const node of nodes) node.dataset.city = name;
            }, cityName);
        }
        if (!withCenter) {
            await page.locator('.chestnov-ozon').evaluateAll(nodes => nodes.forEach(node => {
                node.dataset.lat = '';
                node.dataset.lon = '';
            }));
        }
        if (courierKey !== null) {
            await page.locator('.chestnov-ozon').evaluateAll((nodes, key) => nodes.forEach(node => {
                Object.assign(node.dataset, {kind: 'courier', key});
            }), courierKey);
        }
        await page.evaluate(() => {
            window.recalculations = [];
            window.contactEvents = [];
            const contact = document.querySelector('[name=ORDER_PROP_1]');
            for (const type of ['input', 'change']) {
                contact.addEventListener(type, () => window.contactEvents.push([type, contact.value]));
            }
            window.BX = {
                bitrix_sessid: () => 'test', addCustomEvent() {},
                Sale: {OrderAjaxComponent: {sendRequest() {
                    const data = new FormData(document.forms.ORDER_FORM);
                    window.recalculations.push([data.get('CHESTNOV_OZON_POINT'), data.get('ORDER_PROP_2')]);
                }}}
            };
        });
        await page.addStyleTag({path: path.join(__dirname, '../assets/checkout.css')});
        await page.addScriptTag({path: path.join(__dirname, '../assets/checkout.js')});
    }

    await init();
    const phone = page.locator('section input[type=tel]'), open = page.locator('section .coz-button');
    const clear = page.locator('section .coz-link');
    const address = page.locator('[name=ORDER_PROP_2]');
    const contact = page.locator('[name=ORDER_PROP_1]');
    const hidden = page.locator('[name=CHESTNOV_OZON_POINT]');
    const formatted = '+7 (999) 555-23-23';
    await page.evaluate(() => {
        document.querySelector('section').className = 'bx-soa-pp-list-description';
        const aside = document.querySelector('aside');
        aside.className = 'bx-soa-pp-company-description';
        aside.hidden = false;
        document.querySelector('form').append(document.createElement('hr'));
    });
    const second = page.locator('aside .coz-button');
    await second.waitFor({state:'hidden'});
    assert(await open.isVisible());
    await page.locator('section').evaluate(el => { el.hidden = true; });
    await second.waitFor({state:'visible'});
    await page.evaluate(() => {
        document.querySelector('section').hidden = false;
        document.querySelector('aside').hidden = true;
    });
    await open.waitFor({state:'visible'});
    await phone.pressSequentially('8999');
    assert.equal(await contact.inputValue(), '+7 (999');
    await phone.pressSequentially('5552323');
    assert.equal(await phone.inputValue(), formatted);
    assert.equal(await contact.inputValue(), formatted);
    assert(await phone.evaluate(input => document.activeElement === input));
    assert.deepEqual(await page.evaluate(() => window.contactEvents.map(([type]) => type)), Array(11).fill('input'));
    assert.equal(await page.locator('aside input[type=tel]').inputValue(), formatted);
    await phone.press('Backspace');
    assert.equal(await contact.inputValue(), '+7 (999) 555-23-2');
    await open.click();
    assert.deepEqual(await page.evaluate(() => window.contactEvents.filter(([type]) => type === 'change')),
        [['change', '+7 (999) 555-23-2']]);
    assert(!calls.some(x => x.action === 'check'), 'Неполный номер не отправляется даже с 10 цифрами вместе с +7');
    await phone.press('3');
    assert.equal(await phone.inputValue(), formatted);
    await phone.evaluate(input => input.setSelectionRange(13, 13));
    await phone.press('Backspace');
    assert.equal(await phone.inputValue(), '+7 (999) 552-32-3');
    await phone.press('5');
    assert.equal(await phone.inputValue(), formatted);
    await phone.evaluate(input => input.setSelectionRange(7, 7));
    await phone.press('Delete');
    assert.equal(await phone.inputValue(), '+7 (999) 552-32-3');
    await phone.press('5');
    assert.equal(await phone.inputValue(), formatted);
    await phone.selectText();
    await page.keyboard.insertText('9995552323');
    assert.equal(await phone.inputValue(), formatted);
    await phone.selectText();
    await page.keyboard.insertText('+7\u00a0(999) 555‑23‑23');
    assert.equal(await phone.inputValue(), formatted);
    await phone.fill('+7');
    await page.keyboard.insertText('8 (999) 555-23-23');
    assert.equal(await phone.inputValue(), formatted);
    await phone.fill('+7');
    await phone.press('Backspace');
    assert.equal(await phone.inputValue(), '');
    assert.equal(await contact.inputValue(), '');
    await phone.fill('799955523234');
    await open.click();
    assert(!calls.some(x => x.action === 'check'), 'Лишние цифры не отбрасываются');
    await phone.fill('000');
    await open.click();
    assert(!calls.some(x => x.action === 'check'));
    await phone.fill('8 (999) 555-23-23');
    assert.equal(await phone.inputValue(), formatted);
    await open.click();
    await page.locator('.coz-item').first().waitFor();
    assert.equal(calls.find(x => x.action === 'check').phone, '79995552323');
    assert.equal(await page.locator('.coz-dialog img').count(), 0);
    assert.equal(await page.locator('.coz-item').count(), 20);
    const first = page.locator('.coz-item').first();
    assert.equal(await first.locator('.coz-description').textContent(), 'Вход со двора <img src=x>');
    await first.getByText('Часы работы', {exact: true}).click();
    assert(await first.getByText('02.03 выходной').isVisible());
    assert(await first.getByText('01.03 10:00–20:00').isVisible());
    assert(await page.locator('.coz-dialog .coz-hint').isVisible());
    assert.equal(await page.locator('.coz-map').isVisible(), false);
    await page.getByText('Показать ещё', {exact: true}).click();
    await page.locator('.coz-item').nth(20).waitFor({state: 'attached'});
    await page.locator('.coz-dialog input').fill('дом 21');
    assert.equal(await page.locator('.coz-item').count(), 1);
    reject = true;
    await page.locator('.coz-item button').click();
    await page.getByText('Доставка недоступна').waitFor();
    assert.equal(await hidden.inputValue(), '');
    reject = false;
    await page.locator('.coz-item button').click();
    await page.locator('dialog').waitFor({state: 'detached'});
    assert.equal(await hidden.inputValue(), '21');
    assert.equal(await address.inputValue(), 'Город, дом 21');
    assert(!await address.isEditable());
    assert.equal(await page.locator('[name=ORDER_PROP_1]').inputValue(), formatted);
    assert.equal(await page.locator('section .coz-description').textContent(), 'Вход со двора <img src=x>');
    assert.equal(await page.locator('section .coz-cost').count(), 0);
    assert.equal(await page.locator('section img').count(), 0);
    assert.deepEqual(await page.evaluate(() => window.recalculations), []);
    assert((await page.locator('aside .coz-status').textContent()).includes('Через два дня'));
    assert(await page.locator('section .coz-hint').isVisible());
    await page.locator('[name=ORDER_PROP_4]').fill('user@example.test');
    await page.locator('[name=ORDER_PROP_4]').blur();
    await page.locator('section .coz-hint').waitFor({state:'hidden'});
    await page.locator('section').evaluate((node, source) => { node.innerHTML = source; }, marker);
    await page.locator('section .coz-status').filter({hasText: 'дом 21'}).waitFor();
    assert.equal(await hidden.count(), 1);
    await address.evaluate(field => {
        const next = document.createElement('input');
        next.name = field.name;
        field.replaceWith(next);
    });
    await page.locator('input[name=ORDER_PROP_2][readonly]').waitFor();
    assert.equal(await address.inputValue(), 'Город, дом 21');
    await page.locator('[name=DELIVERY_ID][value="456"]').check();
    assert.equal(await hidden.count(), 0);
    assert.equal(await address.inputValue(), 'Дом');
    assert(await address.isEditable());
    assert.equal(await open.isVisible(), false);
    await init();
    await page.locator('section .coz-status').filter({hasText: 'дом 21'}).waitFor();
    assert.equal(await hidden.inputValue(), '21');
    assert(!await address.isEditable());
    const restoredPoint = saved;
    await page.locator('[name=ORDER_PROP_1]').fill('+79995552324');
    assert.equal(await hidden.inputValue(), '');
    assert.equal(await phone.inputValue(), '+7 (999) 555-23-24');
    assert.equal(await contact.inputValue(), '+79995552324', 'Не меняем формат ввода в основном поле заказа');
    assert.equal(await address.inputValue(), 'Дом');
    assert(await address.isEditable());
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();
    assert.equal(saved, null);
    assert.equal(calls.filter(call => call.action === 'clear').length, 1);
    const msk = 'Россия, Москва', ekb = 'Россия, Свердловская область, Екатеринбург';
    const geocodes = {[msk]: [55.7631, 37.6246], [ekb]: [56.838, 60.605]};
    async function mockMap(mode = 'off') {
        await page.evaluate(({mode, geocodes}) => {
            window.geocoded = [];
            window.centers = [];
            window.zooms = [];
            window.ymaps = {
                ready: callback => callback(),
                Map: class {
                    constructor(target, options) {
                        window.currentMap = this;
                        this.center = options.center;
                        this.zoom = options.zoom;
                        window.centers.push(this.center);
                        window.zooms.push(this.zoom);
                        this.geoObjects = {removeAll() { target.replaceChildren(); }, add(pin) {
                            const node = document.createElement('button');
                            node.type = 'button';
                            node.textContent = 'Метка ' + (target.childElementCount + 1);
                            node.dataset.lon = pin.xy?.[1];
                            node.onclick = event => pin.click?.(event);
                            target.append(node);
                        }};
                        this.events = {add: (name, cb) => {
                            if (name === 'click') target.onclick = () => cb({get: key => key === 'target' ? this : [55.75, 37.6]});
                            if (name === 'boundschange') this.onBoundsChange = cb;
                        }};
                    }
                    setCenter(xy, zoom) {
                        window.recentered = this.center = xy;
                        this.zoom = zoom;
                        this.onBoundsChange?.();
                    }
                    getCenter() { return this.center; }
                    getBounds() {
                        const [lat, lon] = this.center;
                        return [[lat - 0.1, lon - 0.1], [lat + 0.1, lon + 0.1]];
                    }
                    getZoom() { return this.zoom; }
                    destroy() { window.destroyed = true; }
                },
                Placemark: class {
                    constructor(xy) {
                        this.xy = xy;
                        this.events = {add: (name, cb) => { if (name === 'click') this.click = cb; }};
                    }
                }
            };
            if (mode !== 'off') {
                window.ymaps.geocode = async query => {
                    window.geocoded.push(query);
                    if (mode === 'error') throw new Error('Геокодер недоступен');
                    if (mode === 'pending') await new Promise(resolve => { window.finishGeocode = resolve; });
                    const xy = mode === 'empty' ? null : geocodes[query];
                    return {geoObjects: {
                        getLength: () => xy ? 1 : 0,
                        get: index => index === 0 && xy ? {geometry: {getCoordinates: () => xy}} : undefined
                    }};
                };
            }
        }, {mode, geocodes});
    }
    await mockMap();
    await open.click();
    await page.locator('.coz-map').filter({hasText: 'Метка'}).waitFor();
    await page.keyboard.press('Escape');
    await page.locator('dialog').waitFor({state: 'detached'});
    assert(await page.evaluate(() => window.destroyed));
    saved = restoredPoint;
    await init();
    await page.locator('section .coz-status').filter({hasText: 'дом 21'}).waitFor();
    await page.locator('.chestnov-ozon').evaluateAll(nodes => nodes.forEach(node => { node.dataset.location = 'EKB'; }));
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();
    assert.equal(await hidden.inputValue(), '');
    assert.equal(await page.locator('[name=ORDER_PROP_2]').inputValue(), 'Дом');

    saved = null;
    await init(false);
    await phone.fill('79995552323');
    const mapRequests = () => calls.filter(c => c.action === 'map').length;
    const initial = mapRequests();
    await open.click();
    const city = page.getByPlaceholder('Город или посёлок');
    await city.fill('А');
    await city.press('Enter');
    await page.getByText('Введите от 2 до 80 символов.').waitFor();
    assert(!calls.some(c => c.action === 'city'));
    await city.fill('Нетгорода');
    await page.getByText('Найти', {exact: true}).click();
    await page.getByText(/Ничего не найдено/).waitFor();
    await city.fill(' Москва ');
    await city.press('Enter');
    await page.getByText('Москва, Россия').waitFor();
    assert.equal(await page.getByText('Город без координат').count(), 0);
    assert.equal(mapRequests(), initial);
    await page.getByText('Москва, Россия').click();
    await page.locator('.coz-item button').first().waitFor();
    await page.getByText('Сменить область поиска').click();
    await city.press('Enter');
    await page.getByText('Москва, Россия').click();
    await page.locator('.coz-item button').first().click();
    await page.locator('dialog').waitFor({state: 'detached'});
    assert.equal(await hidden.inputValue(), '1');
    saved = null;
    await page.locator('.chestnov-ozon').evaluateAll(nodes => nodes.forEach(node => { node.dataset.revision = 'test-cart-change'; }));
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();
    assert.equal(await hidden.inputValue(), '');
    assert.equal(await page.locator('[name=ORDER_PROP_2]').inputValue(), 'Дом');
    await mockMap();
    await open.click();
    await page.locator('.coz-map').click();
    await page.locator('.coz-map').filter({hasText: 'Метка'}).waitFor();
    assert.deepEqual(await page.evaluate(() => window.recentered), [55.75, 37.6]);
    await page.keyboard.press('Escape');
    await page.locator('dialog').waitFor({state: 'detached'});
    await open.click();
    await page.locator('.coz-map').filter({hasText: 'Метка'}).waitFor();
    await page.getByText('Сменить область поиска').click();
    assert(await city.isVisible(), 'Сохранённая область не блокирует смену города вручную');
    await closeDialog();

    // Проверяем координаты фактического запроса ПВЗ, а не только вызов геокодера.
    async function openWithGeocoder(mode, withCenter) {
        await init(withCenter, msk);
        await mockMap(mode);
        await phone.fill('79995552323');
        await open.click();
    }
    async function closeDialog() {
        await page.getByRole('button', {name: 'Закрыть', exact: true}).click();
        await page.locator('dialog').waitFor({state: 'detached'});
    }
    const pin = page.locator('.coz-map').filter({hasText: 'Метка'});
    expectedCenter = geocodes[msk];
    await openWithGeocoder('success', true);
    await pin.waitFor();
    assert.deepEqual(await page.evaluate(() => window.geocoded), [msk]);
    assert.deepEqual(await page.evaluate(() => window.centers), [expectedCenter]);
    assert(!await city.isVisible());
    // Уходим от исходного центра, меняем масштаб и закрываем до дебаунса карты.
    expectedCenter = [55.7965, 37.47];
    await page.evaluate(center => window.currentMap.setCenter(center, 16), expectedCenter);
    await closeDialog();
    await open.click();
    await pin.waitFor();
    assert.deepEqual(await page.evaluate(() => window.geocoded), [msk]);
    assert.deepEqual(await page.evaluate(() => window.centers.at(-1)), expectedCenter);
    assert.deepEqual(await page.evaluate(() => window.zooms), [12, 16]);
    assert.equal(calls.filter(c => c.action === 'map').at(-1).zoom, '16');
    await first.locator('button').click();
    await page.locator('dialog').waitFor({state: 'detached'});
    assert.equal(await hidden.inputValue(), '1');
    await open.click();
    await pin.waitFor();
    assert.deepEqual(await page.evaluate(() => window.centers.at(-1)), expectedCenter);
    assert.equal(await page.evaluate(() => window.zooms.at(-1)), 16);
    await closeDialog();
    await clear.click();
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();

    // Битрикс обновляет адрес заказа без перезагрузки страницы.
    expectedCenter = geocodes[ekb];
    await page.locator('[name=ORDER_PROP_3]').fill('EKB');
    const restored = page.waitForRequest(req => {
        const fields = new URLSearchParams(req.postData() || '');
        return fields.get('action') === 'restore' && fields.get('location') === 'EKB';
    }, {timeout: 4500});
    await page.locator('.chestnov-ozon').evaluateAll((nodes, name) => nodes.forEach(node => {
        Object.assign(node.dataset, {location: 'EKB', city: name, lat: '', lon: ''});
    }), ekb);
    await restored;
    await phone.fill('79995552323');
    await open.click();
    await pin.waitFor();
    assert.deepEqual(await page.evaluate(() => window.geocoded), [msk, ekb]);
    assert.deepEqual(await page.evaluate(() => window.centers.at(-1)), expectedCenter);
    assert.equal(await page.evaluate(() => window.zooms.at(-1)), 12, 'В новом городе стандартное приближение');
    assert.equal(calls.filter(c => c.action === 'map').at(-1).location, 'EKB');
    await closeDialog();

    // Если Яндекс не вернул координаты, приоритет у Битрикса, затем у ручного поиска.
    expectedCenter = [55.75, 37.6];
    for (const mode of ['empty', 'error']) {
        await openWithGeocoder(mode, true);
        await pin.waitFor();
        assert.deepEqual(await page.evaluate(() => window.geocoded), [msk]);
        assert.deepEqual(await page.evaluate(() => window.centers), [expectedCenter]);
        await closeDialog();
    }
    // Медленный ответ не сдвигает уже открытую карту с резервного центра.
    await openWithGeocoder('pending', true);
    await pin.waitFor({timeout: 7000});
    assert.deepEqual(await page.evaluate(() => window.centers), [expectedCenter]);
    await page.evaluate(async () => {
        window.finishGeocode();
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });
    assert.deepEqual(await page.evaluate(() => window.centers), [expectedCenter]);
    await closeDialog();
    const beforeFallback = mapRequests();
    await openWithGeocoder('empty', false);
    await city.waitFor();
    assert.deepEqual(await page.evaluate(() => window.geocoded), [msk]);
    assert.equal(mapRequests(), beforeFallback);
    await closeDialog();

    // Закрытый диалог не должен оживать после запоздалого ответа Яндекса.
    await openWithGeocoder('pending', true);
    await page.waitForFunction(() => typeof window.finishGeocode === 'function');
    await closeDialog();
    await page.evaluate(async () => {
        window.finishGeocode();
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    });
    assert.deepEqual(await page.evaluate(() => window.centers), []);
    assert.equal(await page.locator('dialog').count(), 0);
    assert.equal(mapRequests(), beforeFallback);

    // У группы сохраняется поэтапное приближение, одиночная метка открывает карточку.
    expectedCenter = geocodes[msk];
    const [lat, lon] = expectedCenter;
    clusters = [
        {lat, lon, count: 20, ids: Array.from({length: 20}, (_, i) => String(i + 2))},
        {lat, lon: lon + 0.001, count: 1, ids: ['1']},
        {lat, lon: lon + 0.004, count: 1, ids: ['22']}
    ];
    await page.setViewportSize({width: 1152, height: 780});
    await openWithGeocoder('success', true);
    const dot = index => page.locator('.coz-viewport button[data-lon="' + clusters[index].lon + '"]');
    const card = page.locator('.coz-map-card');
    const pick = card.getByRole('button', {name: 'Выбрать этот пункт'});
    const closeCard = card.getByRole('button', {name: 'Закрыть карточку ПВЗ'});
    const afterZoom = zoom => page.waitForRequest(req => {
        const fields = new URLSearchParams(req.postData() || '');
        return fields.get('action') === 'map' && fields.get('zoom') === String(zoom);
    });
    await first.waitFor();
    await Promise.all([afterZoom(14), dot(0).click()]);
    await first.waitFor();
    assert(!await card.isVisible());
    expectedCenter = [lat, lon + 0.001];
    await Promise.all([afterZoom(18), dot(1).click()]);
    await first.waitFor();
    await pick.waitFor();
    assert.deepEqual(await page.evaluate(() => window.currentMap.getCenter()), expectedCenter);
    assert.equal(await card.locator('.coz-address').textContent(), 'Город, дом 1');
    assert.equal(await card.locator('.coz-description').textContent(), 'Вход со двора <img src=x>');
    assert.equal(await card.locator('img').count(), 0);
    await card.locator('summary').click();
    assert(await card.getByText('02.03 выходной').isVisible());
    const mapBox = await page.locator('.coz-viewport').boundingBox();
    const cardBox = await card.boundingBox();
    assert(cardBox.x >= mapBox.x && cardBox.x + cardBox.width <= mapBox.x + mapBox.width);
    assert(cardBox.y > mapBox.y + mapBox.height / 2 && cardBox.y + cardBox.height < mapBox.y + mapBox.height);
    await page.keyboard.press('Escape');
    await card.waitFor({state: 'detached'});
    assert(await first.isVisible());
    assert.equal(await hidden.inputValue(), '');
    // В большом кластере на максимальном приближении остаётся выбор по списку.
    await dot(0).click();
    await first.waitFor();
    assert.equal(await page.locator('.coz-item').count(), 20);
    assert(!await card.isVisible());

    // Адрес из следующей страницы загружается независимо. Поздний ответ не заменит новую карточку.
    let finishPoint;
    delayPoint = new Promise(resolve => { finishPoint = resolve; });
    const loadingPoint = page.waitForRequest(req => new URLSearchParams(req.postData() || '').get('ids') === '["22"]');
    expectedCenter = [lat, lon + 0.004];
    await Promise.all([loadingPoint, dot(2).click()]);
    await card.getByText('Загружаем адрес…').waitFor();
    expectedCenter = [lat, lon + 0.001];
    await dot(1).click();
    finishPoint();
    delayPoint = null;
    await pick.waitFor();
    assert.equal(await card.locator('.coz-address').textContent(), 'Город, дом 1');
    await closeCard.click();
    await card.waitFor({state: 'detached'});
    await dot(1).click();
    await pick.waitFor();
    expectedCenter = [lat, lon];
    await page.evaluate(center => window.currentMap.setCenter(center, 16), expectedCenter);
    await card.waitFor({state: 'detached'});
    await closeDialog();

    // На телефоне карточка заменяет список, метка и кнопка выбора остаются в пределах диалога.
    await page.setViewportSize({width: 350, height: 695});
    await open.click();
    await first.waitFor();
    assert.equal(await page.evaluate(() => window.currentMap.getZoom()), 16);
    expectedCenter = [lat, lon + 0.004];
    await Promise.all([afterZoom(18), dot(2).click()]);
    await pick.waitFor();
    assert.equal(await card.locator('.coz-address').textContent(), 'Город, дом 22');
    assert.equal(await card.locator('.coz-hours').textContent(), 'Часы работы 10:00–20:00');
    const mobileMap = await page.locator('.coz-viewport').boundingBox();
    const mobileCard = await card.boundingBox();
    assert(Math.abs(mobileCard.y - mobileMap.y - mobileMap.height) < 1);
    assert(mobileCard.x >= 0 && mobileCard.x + mobileCard.width <= 350 && mobileCard.y + mobileCard.height <= 695);
    assert(!await first.isVisible());
    await closeCard.click();
    await first.waitFor();
    // Быстрый выбор до завершения загрузки соседних адресов, затем отказ и возврат к списку.
    let finishPage;
    delayPage = new Promise(resolve => { finishPage = resolve; });
    const loadingList = page.waitForRequest(req => {
        const fields = new URLSearchParams(req.postData() || '');
        return fields.get('action') === 'points' && JSON.parse(fields.get('ids')).length > 1;
    });
    expectedCenter = [lat, lon + 0.001];
    await Promise.all([loadingList, dot(1).click()]);
    reject = true;
    await pick.click();
    finishPage();
    delayPage = null;
    await card.getByText('Доставка недоступна').waitFor();
    assert.equal(await hidden.inputValue(), '');
    await closeCard.click();
    await page.getByText('Обновить список адресов').click();
    await first.waitFor();
    reject = false;
    expectedCenter = [lat, lon + 0.004];
    await dot(2).click();
    await pick.click();
    await page.locator('dialog').waitFor({state: 'detached'});
    assert.equal(await hidden.inputValue(), '22');
    assert.equal(await address.inputValue(), 'Город, дом 22');
    await open.click();
    await first.waitFor();
    assert.deepEqual(await page.evaluate(() => window.currentMap.getCenter()), expectedCenter);
    assert.equal(await page.evaluate(() => window.currentMap.getZoom()), 18);
    assert(!await card.isVisible());
    await closeDialog();
    await clear.click();
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();
    clusters = null;
    expectedCenter = [55.75, 37.6];

    // Цена по расчёту Ozon меняется только после явных действий, даже при двух виджетах.
    dynamic = true;
    await init();
    await phone.fill('89995552323');
    await address.evaluate(input => { input.readOnly = true; });
    await open.click();
    await first.locator('button').click();
    await page.locator('section .coz-cost').filter({hasText: '325,00 ₽'}).waitFor();
    assert.equal(await page.locator('section .coz-description').count(), 0);
    await page.locator('section').evaluate((node, source) => { node.innerHTML = source; }, marker);
    await page.locator('section .coz-cost').waitFor();
    assert.deepEqual(await page.evaluate(() => window.recalculations), [['1', 'Город, дом 1']]);
    await clear.click();
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();
    assert.equal(saved, null);
    assert.equal(await hidden.inputValue(), '');
    assert.equal(await address.inputValue(), 'Дом');
    assert(!await address.isEditable(), 'Сохраняется исходная блокировка адреса');
    assert.deepEqual(await page.evaluate(() => window.recalculations), [['1', 'Город, дом 1'], ['', 'Дом']]);
    await address.evaluate(input => { input.readOnly = false; });
    await open.click();
    await first.locator('button').click();
    await page.locator('section .coz-cost').waitFor();
    await init();
    await page.locator('section .coz-cost').waitFor();
    assert.deepEqual(await page.evaluate(() => window.recalculations), []);
    assert.equal(await phone.inputValue(), formatted);
    await phone.press('End');
    await phone.press('Backspace');
    await phone.press('2');
    await page.locator('section .coz-status').filter({hasText: 'не выбран'}).waitFor();
    assert.equal(await phone.inputValue(), '+7 (999) 555-23-22');
    assert.equal(await contact.inputValue(), '+7 (999) 555-23-22');
    assert(await phone.evaluate(input => document.activeElement === input));
    assert.equal(await hidden.inputValue(), '');
    assert(await address.isEditable());
    assert.equal(saved, null);
    assert.deepEqual(await page.evaluate(() => window.recalculations), [['', 'Дом']]);

    // У курьера проверяем именно координаты дома, а не города или сдвинутой вручную карты.
    const courierStart = calls.length;
    await init(true, msk, '');
    await mockMap();
    await phone.fill('89995552323');
    await open.click();
    await page.getByText(/Проверка адреса курьера не настроена/).waitFor();
    await closeDialog();
    await init(true, msk, 'mock-key');
    await mockMap();
    await page.evaluate(() => {
        window.ymaps.geocode = async query => {
            window.geocoded.push(query);
            if (window.mode === 'error') throw new Error('test');
            if (window.mode === 'pending') await new Promise(resolve => { window.finishHouse = resolve; });
            const meta = {
                kind: window.mode === 'city' ? 'locality' : 'house',
                precision: window.mode === 'nearby' ? 'near' : 'exact',
                Address: {country_code: window.mode === 'abroad' ? 'KZ' : 'RU'},
                text: 'Москва, Тестовая улица, дом 15'
            };
            const house = {
                geometry: {getCoordinates: () => [55.733, 37.612]},
                properties: {get: name => name === 'metaDataProperty.GeocoderMetaData' ? meta : undefined}
            };
            return {geoObjects: {get: () => window.mode === 'empty' ? undefined : house}};
        };
        window.ymaps.Placemark = class { constructor(xy) { window.housePin = xy; } };
    });
    await phone.fill('89995552323');
    assert.equal(await open.textContent(), 'Указать адрес курьера');
    await open.click();
    const courier = page.locator('dialog .coz-courier');
    const street = courier.locator('[name=street]'), house = courier.locator('[name=house_number]');
    const apartment = courier.locator('[name=apartment]');
    const lookup = courier.getByRole('button', {name: 'Показать дом на карте'});
    const approve = courier.getByRole('button', {name: 'Подтвердить адрес'});
    assert.equal(await courier.locator('[name=city]').inputValue(), 'Москва');
    assert(!await courier.locator('[name=city]').isEditable());
    assert.equal(await courier.locator('input').count(), 4);
    await street.fill('Тестовая улица');
    await house.fill('15');
    await apartment.fill('418');
    for (const mode of ['error', 'city', 'nearby', 'abroad', 'empty']) {
        await page.evaluate(value => { window.mode = value; }, mode);
        await lookup.click();
        await page.locator('dialog .coz-error').filter({hasText: mode === 'error' ? /Яндекс Карты недоступны/ : /точно определить дом/}).waitFor();
        assert(!await approve.isVisible());
    }
    await page.evaluate(() => { window.mode = 'pending'; });
    await lookup.click();
    await page.waitForFunction(() => typeof window.finishHouse === 'function');
    await apartment.fill('');
    await page.evaluate(() => { window.finishHouse(); window.mode = 'exact'; });
    assert(!await approve.isVisible(), 'Устаревший ответ не должен подтверждать адрес');
    await lookup.click();
    await approve.waitFor();
    assert.deepEqual(await page.evaluate(() => window.housePin), [55.733, 37.612]);
    assert((await page.evaluate(() => window.geocoded)).every(q => q === 'Россия, Москва, Тестовая улица, 15'));
    assert(!calls.some(c => c.action === 'courier'), 'Требуется подтверждение адреса покупателем');
    await apartment.fill('418');
    assert(!await approve.isVisible());
    await lookup.click();
    await approve.waitFor();
    await page.evaluate(() => window.currentMap.setCenter([55.72, 37.68], 12));
    reject = true;
    await approve.click();
    await page.getByText('Курьер не доставляет по этому адресу').waitFor();
    assert.equal(await hidden.inputValue(), '');
    reject = false;
    await approve.click();
    await page.locator('dialog').waitFor({state: 'detached'});
    assert.equal(await hidden.inputValue(), 'courier-1234567890abcdef');
    assert.equal(await address.inputValue(), 'Москва, Тестовая улица, 15, 418');
    assert(!await address.isEditable());
    assert.equal(await open.textContent(), 'Изменить адрес');
    assert.deepEqual(calls.at(-1), {
        action: 'courier', delivery: '123', site: 's1', location: 'MSK', sessid: 'test', phone: '79995552323',
        city: 'Москва', street: 'Тестовая улица', house_number: '15', apartment: '418', latitude: '55.733', longitude: '37.612'
    });
    await init(true, msk, 'mock-key');
    await mockMap('success');
    await page.locator('section .coz-status').filter({hasText: 'Тестовая улица'}).waitFor();
    assert.equal(await hidden.inputValue(), 'courier-1234567890abcdef');
    await open.click();
    assert.equal(await street.inputValue(), 'Тестовая улица');
    assert.equal(await house.inputValue(), '15');
    assert.equal(await apartment.inputValue(), '418');
    await closeDialog();
    await clear.click();
    await page.locator('section .coz-status').filter({hasText: 'не подтверждён'}).waitFor();
    assert.equal(await hidden.inputValue(), '');
    assert.equal(await address.inputValue(), 'Дом');
    assert(await address.isEditable());
    assert(calls.slice(courierStart).every(call => ['check','courier','restore','clear'].includes(call.action)));
    assert.deepEqual(errors, []);
    console.log('OK: карточки ПВЗ, карта и масштаб, телефон, адрес, тариф, сброс, AJAX, сессия, корзина, Яндекс, смена города, резервный поиск и курьер.');
}

(async () => {
    const browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE, headless: true});
    try { await run(browser); } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
