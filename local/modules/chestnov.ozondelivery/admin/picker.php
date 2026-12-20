<?php
declare(strict_types=1);

if (!isset($begin, $finish, $newOrder, $esc) || !$newOrder && !$editable) {
    return;
}
$back = $url(['order_id'=>$orderId, 'shipment_id'=>$shipmentId]);
if (!$newOrder && !empty($courierOrder)) {
    require __DIR__ . '/courier.php';
    return;
}
?>
<details class="ch-oz-picker" <?= $newOrder || empty($row['POINT_ID']) || $choice || $found !== null || $error ? 'open' : '' ?>>
    <summary><?= empty($row['POINT_ID']) ? 'Выбрать пункт выдачи' : 'Изменить пункт выдачи' ?></summary>
    <?php if ($newOrder): ?>
        <p>Для доставки курьером Ozon сохраните заказ без выбора ПВЗ. Затем откройте нужную отгрузку и задайте адрес курьера.</p>
    <?php endif; ?>
    <?php if ($newOrder && !$services): ?>
        <p>Служб доставки Ozon в пункты выдачи нет.</p>
    <?php elseif ($choice): ?>
        <div class="adm-detail-content ch-oz-card">
            <strong><?= $esc($choice['name']) ?> · №<?= $esc($choice['id']) ?></strong>
            <p><?= $esc($choice['address']) ?></p>
            <p><?= $esc($choice['hours'] ?? '') ?> <?= $esc($choice['eta']) ?></p>
            <?php if ($choice['estimate'] !== null): ?>
                <p>Оценка Ozon · <?= number_format($choice['estimate'], 2, ',', ' ') ?> ₽</p>
            <?php endif; ?>
            <p>Стоимость в заказе останется <?= number_format($choice['price'], 2, ',', ' ') ?> ₽. Для нескольких отгрузок адрес меняется только в выбранной отгрузке модуля.</p>
        </div>
        <?php $begin('pick_save'); ?>
        <input type="hidden" name="point_id" value="<?= $esc($choice['id']) ?>">
        <input type="hidden" name="digest" value="<?= $esc($choice['digest']) ?>">
        <?php $finish('Сохранить ПВЗ', 'Подтверждаю выбор ПВЗ для отгрузки №'.$shipmentId); ?>
    <?php else: ?>
        <?php if ($newOrder): ?>
            <p>Выберите ту же службу, что и в заказе. При сохранении модуль проверит телефон, товары и доступность ПВЗ. Стоимость в ручном заказе задаёт менеджер.</p>
            <p>Если в заказе несколько отгрузок Ozon, сначала сохраните заказ. Затем выберите пункт для каждой отгрузки отдельно.</p>
        <?php endif; ?>
        <?php $begin('pick_search'); ?>
        <?php if ($newOrder): ?>
            <label>Служба доставки
                <select name="service_id" required><option value="">Выберите службу</option>
                <?php foreach ($services as $serviceId=>$name): ?>
                    <option value="<?= (int)$serviceId ?>" <?= $delivery === (int)$serviceId ? 'selected' : '' ?>><?= $esc($name) ?> · №<?= (int)$serviceId ?></option>
                <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label>Город <input name="city" value="<?= $esc($city) ?>" maxlength="80" placeholder="<?= $newOrder ? 'Введите название' : 'Из заказа' ?>"></label>
        <label>или номер ПВЗ <input name="point_id" value="<?= $esc($pointId) ?>" inputmode="numeric" pattern="[1-9][0-9]{0,18}" maxlength="19"></label>
        <?php $finish('Найти пункты'); ?>
        <?php if ($found === []): ?>
            <p role="status">Нет доступных пунктов. Уточните город или укажите номер ПВЗ.</p>
        <?php elseif ($found): ?>
            <?php if (!$pointId): ?><p>До 50 пунктов рядом с центром города. Для поиска за пределами списка укажите номер ПВЗ.</p><?php endif; ?>
            <?php foreach ($found as $place): ?>
                <div class="adm-detail-content ch-oz-card">
                    <strong><?= $esc($place['name']) ?> · №<?= $esc($place['id']) ?></strong>
                    <p><?= $esc($place['address']) ?></p>
                    <small><?= $esc($place['hours'] ?? '') ?> <?= $esc($place['description'] ?? '') ?></small>
                    <?php if ($newOrder && $popup): ?>
                        <button class="adm-btn" type="button" data-ozon-choice="<?= $delivery ?>:<?= $esc($place['id']) ?>" data-address="<?= $esc($place['address']) ?>">Выбрать</button>
                    <?php elseif (!$newOrder): $begin('pick_check'); ?>
                        <input type="hidden" name="point_id" value="<?= $esc($place['id']) ?>">
                        <?php $finish('Проверить для заказа'); ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($newOrder && !$popup): ?><p>Для привязки откройте выбор из карточки заказа. После сохранения выберите ПВЗ по его номеру в разделе отправлений.</p><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (!$newOrder && ($choice || $found !== null)): ?>
        <a href="<?= $esc($back) ?>">Вернуться без изменений</a>
    <?php endif; ?>
</details>
