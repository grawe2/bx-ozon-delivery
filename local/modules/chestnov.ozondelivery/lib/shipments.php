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

    public static function page(int $orderId, int $page, array $search = [], array $sort = []): array
    {
        global $USER;
        if (!Access::canUse() || ($orderId && !Access::canView($orderId))) {
            throw new RuntimeException('Нет доступа к отправлениям заказа.');
        }
        $filter = $orderId > 0 ? ['=ORDER_ID' => $orderId] : [];
        foreach (['ORDER_ID','SHIPMENT_ID','ACCOUNT_ID'] as $name) {
            if (($search[$name] ?? '') !== '') {
                $filter[] = ['='.$name=>max(0, (int)$search[$name])];
            }
        }
        if (!empty($search['STATE']) && isset(Orders::STATES[$search['STATE']])) {
            $filter['=STATE'] = $search['STATE'];
        }
        $find = trim((string)($search['FIND'] ?? ''));
        if ($find !== '') {
            $any = ['LOGIC'=>'OR', '%OZON_NUMBER'=>$find, '%ADDRESS'=>$find, '%POINT_ID'=>$find];
            if (ctype_digit($find)) $any += ['=ORDER_ID'=>(int)$find, '=SHIPMENT_ID'=>(int)$find];
            $filter[] = $any;
        }
        $key = array_key_first($sort);
        $order = in_array($key, ['SHIPMENT_ID','ORDER_ID','UPDATED_AT','STATE','ACCOUNT_ID','OZON_NUMBER'], true)
            ? [$key=>$sort[$key] === 'ASC' ? 'ASC' : 'DESC'] : [];
        $order += ['SHIPMENT_ID'=>'DESC'];
        if (!$orderId && !$USER->IsAdmin()) {
            return self::employeePage($page, $filter, $order);
        }
        $total = ShipmentRecordTable::getCount($filter);
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = max(1, min($pages, $page));
        $rows = ShipmentRecordTable::getList([
            'filter' => $filter, 'order' => $order,
            'limit' => self::PAGE_SIZE, 'offset' => ($page - 1) * self::PAGE_SIZE,
        ])->fetchAll();
        return compact('rows', 'total', 'page', 'pages');
    }

    /** Return only visible rows. Stop at one extra result rather than reveal global totals. */
    private static function employeePage(int $page, array $filter, array $order): array
    {
        $page = max(1, $page);
        $cursor = $offset = 0;
        $byId = $order === ['SHIPMENT_ID'=>'DESC'];
        $skip = ($page - 1) * self::PAGE_SIZE;
        $rows = [];
        do {
            $chunk = ShipmentRecordTable::getList([
                'select'=>['SHIPMENT_ID', 'ORDER_ID'], 'order'=>$order, 'offset'=>$byId ? 0 : $offset,
                'limit'=>250, 'filter'=>($byId && $cursor ? ['<SHIPMENT_ID'=>$cursor] : []) + $filter,
            ])->fetchAll();
            $offset += count($chunk);
            $allowed = array_flip(Access::visibleOrderIds(array_column($chunk, 'ORDER_ID')));
            foreach ($chunk as $entry) {
                $cursor = (int)$entry['SHIPMENT_ID'];
                if (!isset($allowed[$entry['ORDER_ID']])) {
                    continue;
                }
                if ($skip > 0) {
                    --$skip;
                    continue;
                }
                $rows[$cursor] = (int)$entry['ORDER_ID'];
                if (count($rows) > self::PAGE_SIZE) {
                    break 2;
                }
            }
        } while (count($chunk) === 250);
        $pages = $page + (int)(count($rows) > self::PAGE_SIZE);
        $ids = $rows;
        $rows = $ids ? ShipmentRecordTable::getList([
            'filter'=>['@SHIPMENT_ID'=>array_keys($ids), '@ORDER_ID'=>array_values($ids)],
            'order'=>$order, 'limit'=>self::PAGE_SIZE,
        ])->fetchAll() : [];
        return compact('rows', 'page', 'pages') + ['total'=>null];
    }

    public static function bind(int $orderId, int $shipmentId, int $accountId, array $point,
        ?int $revision = null, ?callable $saveAddress = null): void
    {
        $pointId = trim((string)($point['id'] ?? ''));
        if (min($orderId, $shipmentId, $accountId) < 1 || ($pointId === '' && empty($point['pending']))) {
            throw new RuntimeException('Не удалось определить ПВЗ или отгрузку.');
        }
        self::locked($shipmentId, static function (?array $row) use ($orderId, $shipmentId, $accountId, $pointId, $point, $revision, $saveAddress) {
            if ($row && (int)$row['ORDER_ID'] !== $orderId) {
                throw new RuntimeException('Отгрузка относится к другому заказу.');
            }
            // A tracking number save also triggers sale events. Never move a submitted order.
            if ($revision !== null && ((int)($row['REVISION'] ?? 0) !== $revision || ($row && $row['STATE'] !== 'READY'))) {
                throw new RuntimeException('Отгрузка уже изменилась. Проверьте её перед выбором ПВЗ.');
            }
            if ($row && ($row['STATE'] !== 'READY' || $pointId === '')) {
                return;
            }
            $fields = [
                'ACCOUNT_ID' => $accountId, 'POINT_ID' => $pointId,
                'ADDRESS' => (string)($point['address'] ?? ''), 'NAME' => (string)($point['name'] ?? ''),
                'PHONE' => (string)($point['phone'] ?? ''), 'ETA' => (string)($point['eta'] ?? ''),
                // Before submission, keep the validated destination in the payload. On creation it is replaced by tracking data.
                'POSTINGS' => isset($point['courier']) ? json_encode(['destination'=>$point['courier']], JSON_THROW_ON_ERROR) : '',
            ];
            if ($saveAddress) {
                $db = Application::getConnection();
                $db->startTransaction();
            }
            try {
                if ($saveAddress) {
                    $saveAddress();
                }
                if ($row) {
                    $result = ShipmentRecordTable::update($shipmentId, $fields + ['REVISION' => (int)$row['REVISION'] + 1]);
                } else {
                    $result = ShipmentRecordTable::add($fields + [
                        'SHIPMENT_ID' => $shipmentId, 'ORDER_ID' => $orderId, 'REVISION' => 1,
                        'STATE' => 'READY', 'OZON_NUMBER' => '', 'MODE' => '',
                    ]);
                }
                if (!$result->isSuccess()) {
                    throw new RuntimeException('Не удалось записать место доставки для отгрузки.');
                }
                if ($saveAddress) {
                    $db->commitTransaction();
                }
            } catch (\Throwable $e) {
                if ($saveAddress) {
                    $db->rollbackTransaction();
                }
                throw $e;
            }
        });
    }

    public static function recover(array $row, string $state, array $values): array
    {
        $db = Application::getConnection();
        $key = 'ch_ozon_recover_' . (int)$row['ACCOUNT_ID'];
        if (!$db->lock($key, 3)) {
            throw new RuntimeException('Идёт привязка другого заказа. Повторите позже.');
        }
        try {
            if (ShipmentRecordTable::getCount(['=ACCOUNT_ID'=>(int)$row['ACCOUNT_ID'], '=OZON_NUMBER'=>$values['OZON_NUMBER']])) {
                throw new RuntimeException('Этот заказ Ozon уже привязан к отгрузке.');
            }
            return self::change($row, $state, $values);
        } finally {
            $db->unlock($key);
        }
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
