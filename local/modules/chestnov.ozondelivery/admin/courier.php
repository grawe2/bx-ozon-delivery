<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Courier;

if (empty($courierOrder) || empty($editable) || !isset($row, $begin, $finish, $esc, $scalar, $back)
    || ($row['STATE'] ?? '') !== 'READY') {
    return;
}

$fields = [
    'city'=>['Город или посёлок', 160], 'street'=>['Улица', 200],
    'house_number'=>['Дом и корпус', 50], 'apartment'=>['Квартира или офис, если есть', 50],
    'latitude'=>['Широта', 20], 'longitude'=>['Долгота', 20],
];
$destination = $choice['courier'] ?? $located['courier'] ?? [];
if (!$choice && !in_array($action, ['pick_check', 'pick_save'], true)) {
    try {
        $destination = Courier::fromRow($row) ?? [];
    } catch (DomainException) {
        // Повреждённую запись можно заменить, но не использовать для подстановки адреса.
        $destination = [];
    }
}
$values = [];
foreach ($fields as $key=>$_) {
    $values[$key] = $destination
        ? ($destination['coordinates'][$key] ?? $destination[$key] ?? '')
        : $scalar($key);
}
if (!$destination && ($scalar('locate_house') === 'Y' || $scalar('point_id') !== '')) {
    // Drop stale coordinates after a failed lookup or a changed address without JavaScript.
    $values['latitude'] = $values['longitude'] = '';
}
?>
<details class="ch-oz-picker" data-ozon-courier <?= empty($row['POINT_ID']) || $choice || $located || $error ? 'open' : '' ?>>
    <summary><?= empty($row['POINT_ID']) ? 'Задать адрес курьера Ozon' : 'Изменить адрес курьера Ozon' ?></summary>
    <?php if ($choice): ?>
        <div class="adm-detail-content ch-oz-card">
            <strong><?= $esc($choice['address']) ?></strong>
            <p>Широта <?= $esc($values['latitude']) ?> · долгота <?= $esc($values['longitude']) ?></p>
            <?php if ($choice['eta']): ?><p>Срок доставки <?= $esc($choice['eta']) ?></p><?php endif; ?>
            <p>Стоимость в заказе останется <?= number_format($choice['price'], 2, ',', ' ') ?> ₽.
                При нескольких отгрузках общий адрес заказа не изменится.</p>
        </div>
        <?php $begin('pick_save'); ?>
        <?php foreach ($values as $key=>$value): ?>
            <input type="hidden" name="<?= $key ?>" value="<?= $esc($value) ?>">
        <?php endforeach; ?>
        <input type="hidden" name="point_id" value="<?= $esc($choice['id']) ?>">
        <input type="hidden" name="digest" value="<?= $esc($choice['digest']) ?>">
        <?php $finish('Сохранить адрес', 'Подтверждаю адрес и координаты дома для отгрузки №'.$shipmentId); ?>
        <a href="<?= $esc($back) ?>">Вернуться без изменений</a>
    <?php else: ?>
        <p>Укажите адрес в России. Сверьте координаты дома перед проверкой доставки.</p>
        <?php $begin('pick_check'); ?>
        <?php if ($destination): ?>
            <input type="hidden" name="point_id" value="<?= $esc(Courier::id($destination)) ?>">
        <?php endif; ?>
        <?php foreach ($fields as $key=>[$title, $length]): ?>
            <?php if ($key === 'latitude' && $located): ?>
                <p class="adm-info-message adm-info-message-green" role="status" data-geocode-result>
                    Яндекс нашёл дом <strong><?= $esc($located['formatted']) ?></strong>.
                    Сверьте адрес с заказом. Координаты пока не сохранены.
                </p>
            <?php endif; ?>
            <label><?= $esc($title) ?>
                <input type="text" name="<?= $key ?>" maxlength="<?= $length ?>" value="<?= $esc($values[$key]) ?>"
                    <?= $key === 'apartment' ? '' : 'required' ?>
                    <?= in_array($key, ['latitude','longitude'], true) ? 'inputmode="decimal"' : '' ?>>
            </label>
        <?php endforeach; ?>
        <div class="ch-oz-courier-actions">
            <button type="submit" class="adm-btn">Проверить доставку курьером</button>
            <?php if (Courier::canLocate()): ?>
                <button type="submit" class="adm-btn" name="locate_house" value="Y" formnovalidate>Найти координаты в Яндексе</button>
                <small>При поиске Яндексу передаются населённый пункт, регион, улица и дом. Можно ввести координаты вручную.</small>
            <?php endif; ?>
        </div>
        </form>
    <?php endif; ?>
</details>
