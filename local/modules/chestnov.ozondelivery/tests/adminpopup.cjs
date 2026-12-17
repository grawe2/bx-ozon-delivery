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
    const reply = (route, body) => route.fulfill({status: 200, contentType: 'text/html; charset=utf-8', body});
    let releaseCreate;
    const gate = new Promise(resolve => { releaseCreate = resolve; });
    const createForm = action('create', 'Передать в Ozon', true);
    const standalone = routePath + '?lang=ru';
    let usePhp = false;

    await context.route('**/*', async route => {
        const req = route.request();
        const url = new URL(req.url());
        const get = key => url.searchParams.get(key);
        try {
            assert.equal(url.origin, origin);
            if (req.isNavigationRequest()) {
                assert.equal(req.method(), 'GET', 'Форма карточки не должна отправляться');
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
            assert.equal(get('order_id'), '8');
            assert.equal(req.headers()['x-requested-with'], 'XMLHttpRequest');
            if (usePhp) {
                const query = Object.fromEntries(url.searchParams);
                const post = req.method() === 'POST' ? await postFields(req) : {};
                const input = JSON.stringify({query, post, ids: [11, 12, 13], ajax: true, admin: true});
                const result = spawnSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'adminpopup.php'), '--request'],
                    {input, encoding: 'utf8', windowsHide: true});
                assert.equal(result.status, 0, String(result.error || result.stderr));
                assert.equal(JSON.parse(result.stderr)[0], 200);
                return reply(route, result.stdout);
            }
            const shipment = get('shipment_id');
            if (req.method() === 'GET') {
                gets.push([shipment, get('page')]);
                if (!shipment) {
                    const next = get('page') === '2' ? link(detail, 'Отгрузка №11') : link(popup + '&page=2', 'Вперёд');
                    return reply(route, fragment('<p>Отгрузки заказа №8</p>' + next));
                }
                assert.equal(shipment, '11');
                return reply(route, fragment(action('preview', 'Проверить отправление')));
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
                return route.fulfill({status: 200, contentType: 'application/pdf', body: '%PDF-1.4\n%%EOF'});
            }
            if (fields.operation === 'sync') return route.abort('failed');
            assert.equal(fields.operation, 'create');
            assert.equal(fields.confirm, 'Y');
            if (posts.length === 2) {
                await gate;
                return reply(route, fragment('<p role="alert">Проверьте адрес ПВЗ</p>' + createForm));
            }
            return reply(route, fragment('<p role="status">Заказ Ozon №TEST-001</p>' +
                action('label', 'Скачать этикетку PDF') + action('sync', 'Записать номер в отгрузку'))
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
    assert(await dialog.getByText('Заказ Ozon №TEST-001').isVisible());
    await dialog.getByRole('button', {name: 'Записать номер в отгрузку'}).click();
    await dialog.getByRole('alert').filter({hasText: 'Нет подтверждения операции'}).waitFor();
    await dialog.getByRole('button', {name: 'Загрузить текущее состояние'}).click();
    await dialog.getByRole('button', {name: 'Проверить отправление'}).waitFor();
    assert.deepEqual(posts, ['preview', 'create', 'create', 'label', 'sync'], 'После обрыва допустим только GET');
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
    await dialog.getByRole('button', {name: 'Закрыть', exact: true}).click();
    assert.equal(page.url(), origin + viewUrl);

    // В отдельном разделе обычная ссылка сохраняет штатную навигацию страницы.
    await visit(standalone);
    await page.getByRole('link', {name: 'Открыть вне карточки'}).click();
    await page.getByRole('heading', {name: 'Отгрузка 11'}).waitFor();
    assert.equal(await dialog.count(), 0);
    assert.deepEqual(errors, []);
    console.log('OK: просмотр и редактирование, пагинация, подтверждение, защита от дубля, номер Ozon, PDF, обрыв связи, закрытие, отдельный раздел.');
}

(async () => {
    const browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE, headless: true});
    try { await run(browser); } finally { await browser.close(); }
})().catch(err => { console.error(err); process.exitCode = 1; });
