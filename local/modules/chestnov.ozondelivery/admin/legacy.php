<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Legacy;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true || !$USER->IsAdmin()) {
    exit;
}
?>
<h2>Проверка привязок MAXYSS</h2>
<p>Для совпавших Seller ID можно заполнить пустые настройки артикула Ozon.
    Исходные данные MAXYSS останутся без изменений. Данные авторизации и заказы не переносятся.</p>
<?php
try {
    $preview = Legacy::preview($catalogs, $page);
    $page = $preview['page'];
    $key = $preview['count'] ? Legacy::issue($preview, $userId) : '';
} catch (Throwable $e) {
    $warning = get_class($e) === RuntimeException::class ? $e->getMessage()
        : 'Не удалось прочитать сопоставления MAXYSS. Проверьте версию и наличие таблицы в базе сайта.';
    echo '<p>' . $h($warning) . '</p>';
    return;
}
?>
<p>Всего продавцов в MAXYSS — <?=$preview['total']?>. Страница <?=$page?> из <?=$preview['pages']?>.
    <?php if ($page > 1): ?><a href="<?=$h($listUrl(['page'=>$page-1]))?>">← Назад</a><?php endif; ?>
    <?php if ($page < $preview['pages']): ?><a href="<?=$h($listUrl(['page'=>$page+1]))?>">Далее →</a><?php endif; ?>
</p>
<?php if ($preview['rows']): ?>
    <div class="adm-list-table-wrap">
    <table class="adm-list-table">
        <thead><tr class="adm-list-table-header">
            <?php foreach (['Seller ID', 'Кабинет', 'Каталог', 'Источник артикула', 'Результат проверки'] as $title): ?>
                <th scope="col" class="adm-list-table-cell"><?=$h($title)?></th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($preview['rows'] as $row): ?>
            <?php foreach ($row['fields'] ?: [['status'=>$row['issue']]] as $field): ?>
                <tr class="adm-list-table-row">
                    <td class="adm-list-table-cell"><?=$h($row['seller'])?></td>
                    <td class="adm-list-table-cell">
                        <?php if ($row['name'] === ''): ?>
                            <a href="<?=$h($base)?>&amp;mode=seller#oz-account">Добавить Seller</a>
                        <?php else: ?>
                            <?=$h($row['name'])?>
                        <?php endif; ?>
                    </td>
                    <td class="adm-list-table-cell">
                        <?=$h($field['catalog'] ?? '')?> <?=!empty($field['block']) ? '['.$field['block'].']' : ''?>
                    </td>
                    <td class="adm-list-table-cell"><?=$h($field['label'] ?? '')?></td>
                    <td class="adm-list-table-cell"><?=$h($field['status'])?></td>
                </tr>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>
<?php if ($key !== ''): ?>
    <form method="post" action="<?=$h($listUrl())?>">
        <?=bitrix_sessid_post()?>
        <input type="hidden" name="operation" value="legacy">
        <input type="hidden" name="preview" value="<?=$h($key)?>">
        <p><label><input type="checkbox" name="confirm" value="Y" required>
            Проверил привязки на этой странице и подтверждаю добавление новых</label>
            <button type="submit" class="adm-btn-save">Добавить привязки (<?=$preview['count']?>)</button>
        </p>
    </form>
<?php else: ?>
    <p>На этой странице нет новых привязок для переноса.</p>
<?php endif; ?>
