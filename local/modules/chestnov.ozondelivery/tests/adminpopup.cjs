// node tests/adminpopup.cjs. Все страницы и ответы локальные, без Битрикса и API Ozon.
const assert = require('node:assert/strict');
const path = require('node:path');
const {spawnSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const origin = 'https://admin.invalid';
const routePath = '/bitrix/admin/chestnov_ozon_orders.php';
const popup = routePath + '?lang=ru&popup=Y&order_id=8';
const detail = popup + '&shipment_id=11';
const html = body => '<!doctype html><html lang="ru"><head><meta charset="utf-8"></head><body>' + body + '</body></html>';
const fragment = body => '<div class="ch-oz-orders" data-order-id="8">' + body + '</div>';
const link = (href, label) => '<a href="' + href.replaceAll('&', '&amp;') + '">' + label + '</a>';

function card(edit) {
    const url = routePath + '?lang=ru&order_id=8' + (edit ? '&shipment_id=11' : '') + '&from_order=Y';
    return html(
        '<nav>' + link(url, 'Ozon Доставка') + '</nav>' +
        '<form id="order-card" method="post"><input type="hidden" name="sessid" value="outer-session">' +
        '<textarea name="COMMENTS">До редактирования</textarea><input type="checkbox" name="PAID">' +
        '<button type="submit">Сохранить заказ</button></form>'
    );
}

function newCard() {
    const url = routePath + '?lang=ru&new_order=Y&from_order=Y';
    return html(
        '<form method="post" id="search"><input name="search" value="Покупатель"></form>' +
        '<nav>' + link(url, 'Выбрать ПВЗ Ozon') + '</nav>' +
        '<form id="order-card" method="post"><input type="hidden" name="sessid" value="outer-session">' +
        '<select name="SHIPMENT[1][DELIVERY_ID]"><option value="123">Ozon</option></select>' +
        '<textarea name="COMMENTS">Черновик</textarea><button type="submit">Сохранить заказ</button></form>' +
        '<form method="post" id="other" action="/bitrix/admin/other.php"><input name="ORDER_PROP_12"></form>'
    );
}

function action(operation, caption, confirm = false) {
    return '<form method="post" action="' + detail.replaceAll('&', '&amp;') + '">' +
        '<input type="hidden" name="sessid" value="test-session">' +
        '<input type="hidden" name="shipment_id" value="11">' +
        '<input type="hidden" name="revision" value="3">' +
        '<input type="hidden" name="operation" value="' + operation + '">' +
        (confirm ? '<label><input type="checkbox" name="confirm" value="Y" required> Подтверждаю отправку</label>' : '') +
        '<button type="submit">' + caption + '</button></form>';
}

async function postFields(req) {
    const type = req.headers()['content-type'];
    if (type?.startsWith('multipart/form-data')) {
        const parsed = new Response(req.postDataBuffer(), {headers: {'Content-Type': type}});
        return Object.fromEntries(await parsed.formData());
    }
    return Object.fromEntries(new URLSearchParams(req.postData()));
}

async function run(browser) {
    const context = await browser.newContext({serviceWorkers: 'block', viewport: {width: 860, height: 720}});
    const errors = [], posts = [], gets = [];
    const page = await context.newPage();
    page.setDefaultTimeout(5000);
    page.on('pageerror', err => errors.push(err.message));
    const edit = '/bitrix/admin/sale_order_edit.php';
    const view = '/bitrix/admin/sale_order_view.php';
    const create = '/bitrix/admin/sale_order_create.php';
    const reply = (route, body) => route.fulfill({status: 200, contentType: 'text/html; charset=utf-8', body});
    let releaseCreate;
    const gate = new Promise(resolve => { releaseCreate = resolve; });
    const createForm = action('create', 'Передать в Ozon', true);
    const standalone = routePath + '?lang=ru';
    let usePhp = false, finishWrite, writing;
    const draftPosts = [];
    const writes = action('pick_save', 'Сохранить ПВЗ') + action('recover', 'Привязать номер');

    function renderPhp(query, post, ajax) {
        const input = JSON.stringify({query, post, ids: [11, 12, 13, 17], ajax, admin: true});
        const result = spawnSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'adminpopup.php'), '--request'],
            {input, encoding: 'utf8', windowsHide: true});
        assert.equal(result.status, 0, String(result.error || result.stderr));
        assert.equal(JSON.parse(result.stderr)[0], 200);
        return result.stdout;
    }

    await context.route('**/*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        const get = key => url.searchParams.get(key);
        try {
            assert.equal(url.origin, origin);
            if (url.pathname === '/local/modules/chestnov.ozondelivery/assets/admin-orders.js'
                || url.pathname === '/local/modules/chestnov.ozondelivery/assets/admin-orders.css') {
                return route.fulfill({path: path.join(__dirname, '../assets', path.basename(url.pathname))});
            }
            if (req.isNavigationRequest()) {
                if (usePhp && url.pathname === routePath && get('shipment_id') === '17' && !get('popup')) {
                    const post = req.method() === 'POST' ? await postFields(req) : {};
                    return reply(route, html(renderPhp(Object.fromEntries(url.searchParams), post, false)));
                }
                assert.equal(req.method(), 'GET', 'Форма карточки не должна отправляться');
                if (url.pathname === create || (url.pathname === edit && !Number(get('ID')))) return reply(route, newCard());
                if ([view, edit].includes(url.pathname)) {
                    assert.equal(get('ID'), '8');
                    return reply(route, card(url.pathname === edit));
                }
                assert.equal(url.pathname, routePath);
                assert(!get('popup') && !get('from_order'), 'Ожидалось открытие внутри диалога');
                return reply(route, html(get('shipment_id') === '11' ? '<h1>Отгрузка 11</h1>' :
                    link(standalone + '&order_id=8&shipment_id=11', 'Открыть вне карточки')));
            }
            assert.equal(url.pathname, routePath);
            assert.equal(get('popup'), 'Y');
            const draft = get('new_order') === 'Y';
            assert.equal(draft ? get('order_id') || '0' : get('order_id'), draft ? '0' : '8');
            assert.equal(req.headers()['x-requested-with'], 'XMLHttpRequest');
            if (usePhp) {
                const query = Object.fromEntries(url.searchParams);
                const post = req.method() === 'POST' ? await postFields(req) : {};
                if (draft && req.method() === 'POST') {
                    assert.equal(get('shipment_id'), '0');
                    assert.equal(post.shipment_id, '0');
                    assert.equal(post.sessid, 'fixture-session');
                    assert.equal(post.service_id, '123');
                    assert.equal(post.operation, 'pick_search');
                    assert(!('COMMENTS' in post || 'CHESTNOV_OZON_MANUAL' in post));
                    draftPosts.push(post.point_id);
                }
                return reply(route, renderPhp(query, post, true));
            }
            const shipment = get('shipment_id');
            if (req.method() === 'GET') {
                gets.push([shipment, get('page')]);
                if (!shipment) {
                    const next = get('page') === '2' ? link(detail, 'Отгрузка №11') : link(popup + '&page=2', 'Вперёд');
                    return reply(route, fragment('<p>Отгрузки заказа №8</p>' + next));
                }
                assert.equal(shipment, '11');
                return reply(route, fragment(action('preview', 'Проверить отправление') + writes));
            }
            assert.equal(req.method(), 'POST');
            assert.equal(shipment, '11');
            const fields = await postFields(req);
            posts.push(fields.operation);
            assert.equal(fields.sessid, 'test-session');
            assert.equal(fields.revision, '3');
            assert.equal(fields.shipment_id, '11');
            assert(!('COMMENTS' in fields || 'PAID' in fields), 'Данные заказа попали в запрос управления ПВЗ');
            if (fields.operation === 'preview') {
                return reply(route, fragment('<h3>Проверьте получателя</h3>' + createForm));
            }
            if (fields.operation === 'label') {
                if (posts.filter(item => item === 'label').length === 2) assert.equal(fields.posting, 'BOX/002');
                return route.fulfill({status: 200, contentType: 'application/pdf', body: '%PDF-1.4\n%%EOF'});
            }
            if (fields.operation === 'sync') return route.abort('failed');
            if (['pick_save', 'recover'].includes(fields.operation)) {
                await writing;
                return reply(route, fragment('<p role="status">Готово ' + fields.operation + '</p>' + writes));
            }
            assert.equal(fields.operation, 'create');
            assert.equal(fields.confirm, 'Y');
            if (posts.length === 2) {
                await gate;
                return reply(route, fragment('<p role="alert">Проверьте адрес ПВЗ</p>' + createForm));
            }
            return reply(route, fragment('<p role="status">Заказ Ozon №TEST-001</p>' +
                action('label', 'Скачать этикетку PDF') +
                action('label', 'Этикетка второй посылки').replace('</form>', '<input type="hidden" name="posting" value="BOX/002"></form>') +
                action('sync', 'Записать номер в отгрузку'))
                .replace('data-order-id="8"', 'data-order-id="8" data-updated="Y" data-shipment-id="11"'));
        } catch (e) {
            errors.push(e.message);
            await route.abort();
        }
    });

    async function visit(url) {
        await page.goto(origin + url);
        await page.evaluate(() => {
            const bx = id => document.getElementById(id);
            bx.ready = fn => fn();
            bx.bitrix_sessid = () => 'test-session';
            window.BX = bx;
            // Считаем вызовы до ответа, чтобы второй запрос был виден даже при его отмене.
            const fetch = window.fetch.bind(window);
            window.postsStarted = 0;
            window.fetch = (input, options) => {
                if ((options?.method || input?.method)?.toUpperCase() === 'POST') window.postsStarted++;
                return fetch(input, options);
            };
        });
        await page.addStyleTag({path: path.join(__dirname, '../assets/admin-orders.css')});
        await page.addScriptTag({path: path.join(__dirname, '../assets/admin-orders.js')});
    }

    const dialog = page.locator('dialog.ch-oz-dialog');
    const launch = page.getByRole('link', {name: 'Ozon Доставка', exact: true});
    const viewUrl = view + '?ID=8&lang=ru';
    await visit(viewUrl);
    await launch.click();
    await dialog.getByText('Отгрузки заказа №8').waitFor();
    await dialog.getByRole('link', {name: 'Вперёд'}).click();
    await dialog.getByRole('link', {name: 'Отгрузка №11'}).click();
    await dialog.getByRole('button', {name: 'Проверить отправление'}).waitFor();
    assert.deepEqual(gets, [[null, null], [null, '2'], ['11', null]]);
    assert.equal(page.url(), origin + viewUrl);
    await page.keyboard.press('Escape');
    await dialog.waitFor({state: 'hidden'});

    const editUrl = edit + '?ID=8&lang=ru';
    await visit(editUrl);
    const comment = page.locator('#order-card textarea');
    const paid = page.locator('#order-card input[name=PAID]');
    await comment.fill('Несохранённое изменение');
    await paid.check();
    await launch.click();
    await dialog.getByRole('button', {name: 'Проверить отправление'}).click();
    await dialog.getByText('Проверьте получателя').waitFor();
    assert.deepEqual(gets.at(-1), ['11', null]);
    const send = dialog.getByRole('button', {name: 'Передать в Ozon'});
    const confirm = dialog.getByRole('checkbox', {name: 'Подтверждаю отправку'});
    await send.click();
    assert.equal(await page.evaluate(() => window.postsStarted), 1, 'Нужна явная отметка подтверждения');
    await confirm.check();
    try {
        await send.evaluate(button => {
            const form = button.form;
            button.click();
            form.requestSubmit();
        });
        await page.waitForFunction(() => window.postsStarted >= 2);
        assert.equal(await page.evaluate(() => window.postsStarted), 2, 'Повторная отправка до ответа сервера');
    } finally {
        releaseCreate();
    }
    await dialog.getByText('Проверьте адрес ПВЗ').waitFor();
    assert.deepEqual(posts, ['preview', 'create']);
    await confirm.check();
    await send.click();
    await dialog.getByText('Заказ Ozon №TEST-001').waitFor();
    assert.deepEqual(posts, ['preview', 'create', 'create']);
    const separate = new URL(await dialog.locator('a[target="_blank"]').getAttribute('href'), origin);
    assert.equal(separate.searchParams.get('shipment_id'), '11');
    assert(!separate.searchParams.has('popup'));
    const download = page.waitForEvent('download', {timeout: 5000});
    await dialog.getByRole('button', {name: 'Скачать этикетку PDF'}).click();
    assert.equal((await download).suggestedFilename(), 'ozon-11.pdf');
    const second = page.waitForEvent('download', {timeout: 5000});
    await dialog.getByRole('button', {name: 'Этикетка второй посылки'}).click();
    assert.equal((await second).suggestedFilename(), 'ozon-11-BOX_002.pdf');
    assert(await dialog.getByText('Заказ Ozon №TEST-001').isVisible());
    await dialog.getByRole('button', {name: 'Записать номер в отгрузку'}).click();
    await dialog.getByRole('alert').filter({hasText: 'Нет подтверждения операции'}).waitFor();
    await dialog.getByRole('button', {name: 'Загрузить текущее состояние'}).click();
    await dialog.getByRole('button', {name: 'Проверить отправление'}).waitFor();
    assert.deepEqual(posts, ['preview', 'create', 'create', 'label', 'label', 'sync'], 'После обрыва допустим только GET');
    for (const [operation, caption] of [['pick_save', 'Сохранить ПВЗ'], ['recover', 'Привязать номер']]) {
        writing = new Promise(resolve => { finishWrite = resolve; });
        try {
            await dialog.getByRole('button', {name: caption}).click();
            assert(await dialog.getByRole('button', {name: 'Закрыть', exact: true}).isDisabled());
            await page.keyboard.press('Escape');
            assert(await dialog.isVisible(), 'Во время записи нельзя закрыть окно');
        } finally {
            finishWrite();
        }
        await dialog.getByText('Готово ' + operation, {exact: true}).waitFor();
        assert.equal(posts.at(-1), operation);
    }
    await dialog.getByRole('button', {name: 'Закрыть', exact: true}).click();
    await dialog.waitFor({state: 'hidden'});
    await page.getByText(/Данные Ozon обновлены/).waitFor();
    assert.equal(page.url(), origin + editUrl);
    assert.equal(await comment.inputValue(), 'Несохранённое изменение');
    assert(await paid.isChecked());
    assert.equal(await page.locator('#order-card [name=sessid]').inputValue(), 'outer-session');

    // Проверяем совместимость виджета с HTML, который выдаёт сам admin/orders.php.
    usePhp = true;
    await page.setViewportSize({width: 390, height: 730});
    await visit(viewUrl);
    await launch.click();
    await dialog.getByRole('link', {name: /№11/}).click();
    await dialog.getByRole('button', {name: 'Проверить и подготовить заказ'}).click();
    await dialog.getByRole('heading', {name: 'Проверьте получателя и состав отгрузки'}).waitFor();
    assert(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().width <= innerWidth));
    await dialog.getByRole('checkbox').check();
    await dialog.getByRole('button', {name: 'Создать заказ в Ozon'}).click();
    await dialog.getByRole('status').filter({hasText: 'OZ-TEST-11'}).waitFor();
    await dialog.getByRole('link', {name: /Отгрузки заказа/}).click();
    await dialog.getByRole('link', {name: /№12/}).click();
    await dialog.getByRole('button', {name: 'Перейти к отмене'}).click();
    await dialog.getByRole('combobox').selectOption('508');
    await dialog.getByRole('checkbox').check();
    await dialog.getByRole('button', {name: 'Отменить в Ozon'}).click();
    await dialog.getByRole('button', {name: 'Проверить статус отмены'}).waitFor();
    await dialog.getByRole('link', {name: /Отгрузки заказа/}).click();
    await dialog.getByRole('link', {name: /Вперёд/}).click();
    await dialog.getByRole('link', {name: /№17/}).click();
    const courier = dialog.locator('[data-ozon-courier]');
    const field = name => courier.locator('[name="' + name + '"]');
    const locate = courier.getByRole('button', {name: 'Найти координаты в Яндексе'});
    await field('city').fill('Москва');
    await field('street').fill('Тестовая');
    await field('house_number').fill('15');
    await field('apartment').fill('90');
    await locate.click();
    await courier.locator('[data-geocode-result]').waitFor();
    assert.equal(await field('latitude').inputValue(), '55.751');
    assert.equal(await field('longitude').inputValue(), '37.612');
    assert.equal(await field('apartment').inputValue(), '90');
    assert.equal(await field('point_id').count(), 1);
    assert.equal(await courier.locator('sample,script').count(), 0);
    assert(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().width <= innerWidth));
    await field('house_number').fill('16');
    assert.equal(await field('latitude').inputValue(), '');
    assert.equal(await field('longitude').inputValue(), '');
    assert.equal(await field('point_id').count(), 0);
    assert.equal(await courier.locator('[data-geocode-result]').count(), 0);
    await field('house_number').fill('15');
    await locate.click();
    await courier.locator('[data-geocode-result]').waitFor();
    await field('latitude').fill('55.75');
    assert.equal(await field('longitude').inputValue(), '37.612');
    assert.equal(await field('point_id').count(), 0);
    assert.equal(await courier.locator('[data-geocode-result]').count(), 0);
    await courier.getByRole('button', {name: 'Проверить доставку курьером'}).click();
    await courier.getByRole('button', {name: 'Сохранить адрес'}).waitFor();
    assert.equal(await courier.getByRole('checkbox').isChecked(), false);
    await dialog.getByRole('button', {name: 'Закрыть', exact: true}).click();
    assert.equal(page.url(), origin + viewUrl);

    // Создание заказа. Шаблон поиска и кнопка выбора настоящие, ответы Ozon имитирует PHP-тест.
    const pick = page.getByRole('link', {name: 'Выбрать ПВЗ Ozon'});
    const manual = page.locator('#order-card [name="CHESTNOV_OZON_MANUAL"]');
    const note = page.locator('#ch-oz-new-point');
    async function findPoint() {
        await pick.click();
        await dialog.getByText(/При сохранении модуль проверит/).waitFor();
        await dialog.locator('[name="service_id"]').selectOption('123');
        await dialog.locator('[name="point_id"]').fill('42');
        await dialog.getByRole('button', {name: 'Найти пункты'}).click();
        await dialog.getByRole('button', {name: 'Выбрать', exact: true}).waitFor();
    }
    const choose = dialog.getByRole('button', {name: 'Выбрать', exact: true});
    for (const path of [create + '?lang=ru', edit + '?lang=ru']) {
        await visit(path);
        await comment.fill('Новый заказ без сохранения');
        await findPoint();
        assert.equal(await manual.count(), 0, 'Один поиск не должен менять заказ');
        await choose.click();
        await dialog.waitFor({state: 'detached'});
        assert.equal(await manual.inputValue(), '123:42');
        assert.equal(await manual.getAttribute('type'), 'hidden');
        assert.equal(await page.locator('[name=CHESTNOV_OZON_MANUAL]').count(), 1);
        assert.equal(await page.evaluate(() => new FormData(document.getElementById('order-card')).get('CHESTNOV_OZON_MANUAL')), '123:42');
        assert((await note.textContent()).includes('Address-42 <sample>'));
        assert((await note.textContent()).includes('при сохранении заказа'));
        assert.equal(await note.locator('sample').count(), 0);
        assert.equal(await comment.inputValue(), 'Новый заказ без сохранения');
        assert.equal(await page.locator('#search input').inputValue(), 'Покупатель');
        assert.equal(await page.locator('#order-card [name=sessid]').inputValue(), 'outer-session');
        assert.equal(page.url(), origin + path);
        await findPoint();
        await choose.evaluate(button => {
            button.dataset.ozonChoice = '123:43';
            button.dataset.address = 'Другой адрес';
        });
        await choose.click();
        await dialog.waitFor({state: 'detached'});
        assert.equal(await manual.count(), 1);
        assert.equal(await manual.inputValue(), '123:43');
        assert((await note.textContent()).includes('Другой адрес'));
        await note.getByRole('button', {name: 'Сбросить выбор ПВЗ'}).click();
        assert.equal(await manual.count(), 0);
        assert.equal(await note.count(), 0);
    }
    // Если есть две возможные целевые формы, оставляем обе как есть.
    await page.locator('#search').evaluate(form => { form.querySelector('input').name = 'ORDER_PROP_1'; });
    await findPoint();
    await choose.click();
    await dialog.getByText(/Не удалось привязать ПВЗ/).waitFor();
    assert.equal(await page.locator('[name=CHESTNOV_OZON_MANUAL]').count(), 0);
    await page.keyboard.press('Escape');
    await dialog.waitFor({state: 'detached'});
    assert.deepEqual(draftPosts, Array(5).fill('42'));

    // В отдельном разделе обычная ссылка сохраняет штатную навигацию страницы.
    await visit(standalone);
    await page.getByRole('link', {name: 'Открыть вне карточки'}).click();
    await page.getByRole('heading', {name: 'Отгрузка 11'}).waitFor();
    assert.equal(await dialog.count(), 0);

    // Проверяем обработчики из обычного <script defer> на самостоятельной странице после POST.
    await page.goto(origin + standalone + '&order_id=8&shipment_id=17');
    const standaloneField = name => page.locator('[data-ozon-courier] [name="' + name + '"]');
    await standaloneField('city').fill('Москва');
    await standaloneField('street').fill('Тестовая');
    await standaloneField('house_number').fill('15');
    await page.getByRole('button', {name:'Найти координаты в Яндексе'}).click();
    await page.locator('[data-geocode-result]').waitFor();
    assert.equal(await standaloneField('latitude').inputValue(), '55.751');
    await standaloneField('street').fill('Новая улица');
    assert.equal(await standaloneField('latitude').inputValue(), '');
    assert.equal(await standaloneField('longitude').inputValue(), '');
    assert.equal(await standaloneField('point_id').count(), 0);
    assert.equal(await page.locator('[data-geocode-result]').count(), 0);
    assert.deepEqual(errors, []);
    console.log('OK: адрес курьера и сброс координат, новый заказ, поиск, выбор, замена и сброс ПВЗ, сохранение, привязка номера, просмотр, редактирование, пагинация, защита от дубля, PDF, обрыв связи и отдельный раздел.');
}

(async () => {
    const browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE, headless: true});
    try { await run(browser); } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
