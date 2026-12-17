<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use RuntimeException;

/** One binding per real shipment, independent of the number of shipments in a sale order. */
final class Shipments
{
    public const PAGE_SIZE = 25;

    public static function install(): void
    {
        $db = Application::getConnection();
        $table = ShipmentRecordTable::getTableName();
        if (!$db->isTableExists($table)) {
            ShipmentRecordTable::getEntity()->createDbTable();
        }
        if (!$db->isIndexExists($table, ['ORDER_ID'])) {
            $db->createIndex($table, 'ix_chestnov_ozon_shipment_order', ['ORDER_ID']);
        }
    }

    public static function uninstall(): void
    {
        $db = Application::getConnection();
        $table = ShipmentRecordTable::getTableName();
        if ($db->isTableExists($table)) {
            $db->dropTable($table);
        }
    }

    public static function find(int $shipmentId): ?array
    {
        return ShipmentRecordTable::getByPrimary($shipmentId)->fetch() ?: null;
    }

    public static function hasAccount(int $id): bool
    {
        return ShipmentRecordTable::getCount(['=ACCOUNT_ID' => $id]) > 0;
    }

    public static function page(int $orderId, int $page): array
    {
        $filter = $orderId > 0 ? ['=ORDER_ID' => $orderId] : [];
        $total = ShipmentRecordTable::getCount($filter);
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $rows = ShipmentRecordTable::getList([
            'filter' => $filter, 'order' => ['SHIPMENT_ID' => 'DESC'],
            'limit' => self::PAGE_SIZE, 'offset' => ($page - 1) * self::PAGE_SIZE,
        ])->fetchAll();
        return compact('rows', 'total', 'page', 'pages');
    }

    public static function bind(int $orderId, int $shipmentId, int $accountId, array $point): void
    {
        $pointId = trim((string)($point['id'] ?? ''));
        if (min($orderId, $shipmentId, $accountId) < 1 || $pointId === '') {
            throw new RuntimeException('Не удалось определить ПВЗ или отгрузку.');
        }
        self::locked($shipmentId, static function (?array $row) use ($orderId, $shipmentId, $accountId, $pointId, $point) {
            if ($row && (int)$row['ORDER_ID'] !== $orderId) {
                throw new RuntimeException('Отгрузка относится к другому заказу.');
            }
            // A tracking number save also triggers sale events. Never move a submitted order.
            if ($row && $row['STATE'] !== 'READY') {
                return;
            }
            $fields = [
                'ACCOUNT_ID' => $accountId, 'POINT_ID' => $pointId,
                'ADDRESS' => (string)($point['address'] ?? ''), 'NAME' => (string)($point['name'] ?? ''),
                'PHONE' => (string)($point['phone'] ?? ''), 'ETA' => (string)($point['eta'] ?? ''),
            ];
            if ($row) {
                if (!array_diff_assoc($fields, $row)) {
                    return;
                }
                $result = ShipmentRecordTable::update($shipmentId, $fields + ['REVISION' => (int)$row['REVISION'] + 1]);
            } else {
                $result = ShipmentRecordTable::add($fields + [
                    'SHIPMENT_ID' => $shipmentId, 'ORDER_ID' => $orderId, 'REVISION' => 1,
                    'STATE' => 'READY', 'OZON_NUMBER' => '', 'POSTINGS' => '', 'MODE' => '',
                ]);
            }
            if (!$result->isSuccess()) {
                throw new RuntimeException('Не удалось записать ПВЗ для отгрузки.');
            }
        });
    }

    /** Atomically claim this revision before HTTP. Never hold a database lock during an API call. */
    public static function change(array $previous, string $state, array $values = []): array
    {
        return self::locked((int)$previous['SHIPMENT_ID'], static function (?array $row) use ($previous, $state, $values) {
            if (!$row || $row['STATE'] !== $previous['STATE'] || (int)$row['REVISION'] !== (int)$previous['REVISION']) {
                throw new RuntimeException('Отгрузка уже изменилась. Обновите страницу.');
            }
            $update = [
                'STATE' => $state, 'REVISION' => (int)$row['REVISION'] + 1, 'UPDATED_AT' => time(),
            ] + array_intersect_key($values, array_flip(['OZON_NUMBER', 'POSTINGS', 'MODE', 'FINGERPRINT', 'REMOTE_STATUS', 'DELIVERY_AT']));
            if (!ShipmentRecordTable::update((int)$row['SHIPMENT_ID'], $update)->isSuccess()) {
                throw new RuntimeException('Ошибка сохранения статуса. Сверьте заказ в Ozon перед повтором.');
            }
            return $update + $row;
        });
    }

    private static function locked(int $shipmentId, callable $action): mixed
    {
        $db = Application::getConnection();
        $key = 'ch_ozon_shipment_' . $shipmentId;
        if (!$db->lock($key, 3)) {
            throw new RuntimeException('С этой отгрузкой уже работает другой менеджер.');
        }
        try {
            return $action(self::find($shipmentId));
        } finally {
            $db->unlock($key);
        }
    }
}

/** @internal */
final class ShipmentRecordTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_chestnov_ozon_shipment';
    }

    public static function getMap(): array
    {
        return [
            (new IntegerField('SHIPMENT_ID'))->configurePrimary(),
            new IntegerField('ORDER_ID'), new IntegerField('ACCOUNT_ID'),
            new IntegerField('REVISION'), new IntegerField('UPDATED_AT'),
            new StringField('POINT_ID'), new TextField('NAME'), new TextField('ADDRESS'),
            new StringField('PHONE'), new StringField('ETA'), new StringField('MODE'),
            new StringField('STATE'), new StringField('OZON_NUMBER'), new TextField('POSTINGS'),
            new StringField('FINGERPRINT'), new StringField('REMOTE_STATUS'), new StringField('DELIVERY_AT'),
        ];
    }
}
