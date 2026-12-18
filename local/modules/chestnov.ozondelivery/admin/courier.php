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
$destination = $choice['courier'] ?? [];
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
?>
<details class="ch-oz-picker" <?= empty($row['POINT_ID']) || $choice || $error ? 'open' : '' ?>>
    <summary><?= empty($row['POINT_ID']) ? 'Задать адрес курьера Ozon' : 'Изменить адрес курьера Ozon' ?></summary>
    <?php if ($choice): ?>
        <div class="ch-oz-card">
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
        <p>Укажите адрес в России. Сверьте на карте координаты самого дома, особенно если изменили улицу или номер дома.</p>
        <?php $begin('pick_check'); ?>
        <?php foreach ($fields as $key=>[$title, $length]): ?>
            <label><?= $esc($title) ?>
                <input type="text" name="<?= $key ?>" maxlength="<?= $length ?>" value="<?= $esc($values[$key]) ?>"
                    <?= $key === 'apartment' ? '' : 'required' ?>
                    <?= in_array($key, ['latitude','longitude'], true) ? 'inputmode="decimal"' : '' ?>>
            </label>
        <?php endforeach; ?>
        <?php $finish('Проверить доставку курьером'); ?>
    <?php endif; ?>
</details>
