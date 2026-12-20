<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Accounts;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$USER->IsAdmin()) {
    exit;
}
$matrix = $view === 'matrix';
['accounts'=>$accounts, 'total'=>$total, 'page'=>$page, 'pages'=>$pages, 'sort'=>$sort, 'direction'=>$direction]
    = Accounts::page($query, $sort, $direction, $page, $matrix);
$titles = ['NAME'=>'Название', 'SELLER_ID'=>'Seller ID', 'ID'=>'Номер кабинета'];
if (!$matrix) {
    $titles += ['MODE'=>'Тип подключения','EXPIRES_AT'=>'Срок доступа'];
    $accessStates = Accounts::accessStates(array_merge(array_keys($accounts), [$id ?? 0]));
}
?>
<form class="adm-toolbar-panel" method="get" action="<?=$h(strtok($base, '?'))?>">
    <input type="hidden" name="lang" value="ru">
    <input type="hidden" name="view" value="<?=$h($view)?>">
    <label>Поиск <input type="text" name="q" value="<?=$h($query)?>" maxlength="100" placeholder="Название или Seller ID"></label>
    <label>Сортировка <select name="sort">
        <?php foreach ($titles as $column => $title): ?>
            <option value="<?=$h($column)?>" <?=$sort === $column ? 'selected' : ''?>><?=$h($title)?></option>
        <?php endforeach; ?>
    </select></label>
    <select name="direction" aria-label="Направление сортировки">
        <option value="ASC" <?=$direction === 'ASC' ? 'selected' : ''?>>По возрастанию</option>
        <option value="DESC" <?=$direction === 'DESC' ? 'selected' : ''?>>По убыванию</option>
    </select>
    <button class="adm-btn" type="submit">Показать</button>
    <a href="<?=$h($base)?>&amp;view=<?=$h($view)?>">Сбросить</a>
</form>
<?php if ($total): ?>
<p>Найдено кабинетов — <?=$total?>. Страница <?=$page?> из <?=$pages?>.
    <?php if ($page > 1): ?><a href="<?=$h($listUrl(['page'=>$page-1]))?>">← Назад</a><?php endif; ?>
    <?php if ($page < $pages): ?><a href="<?=$h($listUrl(['page'=>$page+1]))?>">Далее →</a><?php endif; ?>
</p>
<?php endif; ?>
<?php if (!$accounts): ?>
    <p class="adm-info-message"><?= $query !== '' ? 'Проверьте название или Seller ID.' : ($matrix ? 'Сначала добавьте кабинет Seller.' : 'Нажмите «Добавить кабинет» и выберите тип подключения.') ?></p>
<?php elseif (!$matrix): ?>
<div class="adm-list-table-wrap" style="overflow:auto">
    <table class="adm-list-table">
        <thead><tr class="adm-list-table-header">
            <?php foreach (['Кабинет', 'Подключение', 'Токен доступа', 'Обновление', 'Инфоблоки', 'Действия'] as $title): ?>
                <th scope="col" class="adm-list-table-cell"><?=$h($title)?></th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($accounts as $account):
            $state = $accessStates[$account['ID']] ?? null;
            $editUrl = $listUrl(['edit'=>$account['ID']]);
        ?>
            <tr class="adm-list-table-row">
                <td class="adm-list-table-cell">#<?=$account['ID']?>
                    <a href="<?=$h($editUrl)?>"><?=$h($account['NAME'])?></a>
                    <br>Seller ID <?=$h($account['SELLER_ID'])?>
                </td>
                <td class="adm-list-table-cell"><?=$h($modes[$account['MODE']])?></td>
                <?php if (!$state): ?>
                    <td class="adm-list-table-cell" colspan="4">Кабинет изменился. Обновите список.</td>
                <?php else: ?>
                <td class="adm-list-table-cell">
                    <strong><?=$h($state['status'])?></strong>
                    <?php if ($state['expires']): ?><br><?=$h($state['expires'])?><?php endif; ?>
                    <?php if ($state['remaining']): ?><br>Осталось <?=$h($state['remaining'])?><?php endif; ?>
                </td>
                <td class="adm-list-table-cell"><?=$h($state['renewal'])?></td>
                <td class="adm-list-table-cell"><?= $account['MODE'] === 'business' ? '—' : count($account['MAPPING']) ?></td>
                <td class="adm-list-table-cell">
                    <?php if ($state['canCheck'] || $state['canRenew']): ?>
                        <form method="post" action="<?=$h($listUrl())?>">
                            <?=bitrix_sessid_post()?>
                            <input type="hidden" name="from_list" value="Y">
                            <input type="hidden" name="account_id" value="<?=$account['ID']?>">
                            <?php if ($state['canCheck']): ?>
                                <button class="adm-btn" type="submit" name="operation" value="probe">Проверить подключение</button>
                            <?php else: ?>
                                <button class="adm-btn" type="submit" name="operation" value="refresh">
                                    <?=$state['expires'] ? 'Обновить токен' : 'Получить токен'?>
                                </button>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>
                    <?php if (!$state['canRenew']): ?>
                        <a href="<?=$h($editUrl)?>"><?=$state['readable'] ? 'Авторизовать в Ozon' : 'Настроить кабинет'?></a>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php elseif (!$matrixCatalogs): ?>
    <p>В Битриксе пока нет торговых каталогов.</p>
<?php else: ?>
<p>Общий источник заменит индивидуальные настройки в этой строке для всех продавцов на странице.
    Перед переходом на другую страницу сохраните изменения.</p>
<?php if ($catalogPages > 1): ?>
    <p>Каталоги, страница <?=$catalogPage?> из <?=$catalogPages?>.
        <?php if ($catalogPage > 1): ?><a href="<?=$h($listUrl(['catalog_page'=>$catalogPage-1]))?>">← Назад</a><?php endif; ?>
        <?php if ($catalogPage < $catalogPages): ?><a href="<?=$h($listUrl(['catalog_page'=>$catalogPage+1]))?>">Далее →</a><?php endif; ?>
    </p>
<?php endif; ?>
<form method="post" action="<?=$h($listUrl())?>">
    <?=bitrix_sessid_post()?>
    <input type="hidden" name="operation" value="matrix">
    <?php foreach ($accounts as $account): ?>
        <input type="hidden" name="version[<?=$account['ID']?>]" value="<?=$h(Accounts::mappingVersion($account))?>">
    <?php endforeach; ?>
    <div class="adm-list-table-wrap" style="overflow:auto;max-height:65vh">
    <table class="adm-list-table">
        <thead style="position:sticky;top:0;z-index:2;background:#e4e9ec"><tr class="adm-list-table-header">
            <th class="adm-list-table-cell" scope="col">Каталог</th>
            <th class="adm-list-table-cell" scope="col">Общий источник</th>
            <?php foreach ($accounts as $account): ?>
                <th class="adm-list-table-cell" scope="col"><?=$h($account['NAME'])?><br>Seller ID <?=$h($account['SELLER_ID'])?></th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($matrixCatalogs as $block => $catalog): ?>
            <tr class="adm-list-table-row">
                <th class="adm-list-table-cell" scope="row" style="position:sticky;left:0;background:#f7f9fa">
                    <?=$h($catalog['name'])?> [<?=$block?>]
                </th>
                <?php foreach ([0=>null] + $accounts as $accountId => $account):
                    $current = $account['MAPPING'][$block] ?? null;
                    $unknown = $current !== null && (!is_scalar($current) || !isset($catalog['choices'][$current]));
                    $input = $accountId ? "mapping[$accountId][$block]" : "common[$block]";
                ?>
                <td class="adm-list-table-cell">
                    <select name="<?=$h($input)?>" style="max-width:250px"
                        aria-label="<?=$h(($account['NAME'] ?? 'Общий источник') . ' · ' . $catalog['name'])?>">
                        <?php if (!$accountId || $unknown): ?>
                            <option value="keep" selected><?=$unknown ? 'Недоступное поле — оставить' : 'У каждого свой'?></option>
                        <?php endif; ?>
                        <option value="">Не использовать</option>
                        <?php foreach ($catalog['choices'] as $field => $label): ?>
                            <option value="<?=$h($field)?>" <?=$field === $current ? 'selected' : ''?>><?=$h($label)?></option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <p><label><input type="checkbox" name="confirm" value="Y" required> Подтверждаю изменения для показанных продавцов и каталогов</label>
        <button type="submit" class="adm-btn-save">Сохранить сопоставления</button></p>
</form>
<?php endif; ?>
