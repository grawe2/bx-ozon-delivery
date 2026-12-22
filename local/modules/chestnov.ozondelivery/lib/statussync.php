<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use RuntimeException;
use Throwable;

/** Refresh bindings. Explicitly configured sale transitions run as separate one-shot agents. */
final class StatusSync
{
    private const LOCK = 'chestnov_ozon_status_sync';
    private const CURSOR = 'status_cursor';

    public static function agent(): string
    {
        try {
            Accounts::renewExpiring();
        } catch (Throwable) {
            Audit::write('TOKEN_RENEWAL', 0, 0, 'BATCH_FAILED');
        }
        try {
            self::run();
        } catch (Throwable) {
            Audit::write('STATUS_SYNC', 0, 0, 'BATCH_FAILED');
        }
        return '\\' . self::class . '::agent();';
    }

    public static function run(int $limit = 20): array
    {
        $db = Application::getConnection();
        $totals = ['checked' => 0, 'updated' => 0, 'errors' => 0, 'busy' => false];
        if (!$db->lock(self::LOCK, 0)) {
            $totals['busy'] = true;
            return $totals;
        }
        try {
            $deadline = microtime(true) + 15;
            $limit = max(1, min(50, $limit));
            $start = max(0, (int)Option::get(Audit::MODULE, self::CURSOR, '0'));
            $rows = self::page($start, $limit);
            if (!$rows && $start > 0) {
                $rows = self::page(0, $limit);
            }
            $cursor = 0;
            $byAccount = [];
            foreach ($rows as $row) {
                if ($totals['checked'] >= $limit || ($totals['checked'] && microtime(true) >= $deadline)) {
                    break;
                }
                ++$totals['checked'];
                // Even a malformed binding must not block every shipment after it.
                $cursor = (int)$row['SHIPMENT_ID'];
                $id = (int)$row['ACCOUNT_ID'];
                $order = (int)$row['ORDER_ID'];
                try {
                    if (Orders::isTerminal($row)) {
                        // Versions before status polling recorded delivered as APPROVED.
                        $state = Orders::stateForStatus($row['MODE'], $row['REMOTE_STATUS'], $row['STATE']);
                        Shipments::change($row, $state);
                        $changed = true;
                    } elseif ($row['MODE'] === 'business') {
                        if (!isset($byAccount[$id])) {
                            // Do not retry the same failed HTTP call for each row of a batch.
                            $byAccount[$id] = [];
                            $byAccount[$id] = self::fetchPostings($id, array_slice($rows, 0, $limit));
                        }
                        if ($row['STATE'] === 'MULTI') {
                            $changed = Tracking::business($row, $byAccount[$id]);
                        } else {
                            $remote = $byAccount[$id][Orders::posting($row)] ?? throw new RuntimeException('Нет статуса отправления.');
                            $changed = Orders::applyStatus($row, $remote);
                        }
                    } elseif ($row['STATE'] === 'CREATED') {
                        $changed = Tracking::seller($row);
                    } else {
                        $remote = Orders::readStatus($id, $row['OZON_NUMBER']);
                        $changed = Orders::applyStatus($row, $remote);
                    }
                    if ($changed) {
                        ++$totals['updated'];
                        Audit::write('STATUS_SYNC', $id, $order);
                    }
                } catch (Throwable) {
                    ++$totals['errors'];
                    Audit::write('STATUS_SYNC', $id, $order, 'REFRESH_FAILED');
                }
            }
            if ($totals['checked'] === count($rows)) {
                $cursor = 0;
            }
            if ($start !== $cursor) {
                Option::set(Audit::MODULE, self::CURSOR, (string)$cursor);
            }
            return $totals;
        } finally {
            $db->unlock(self::LOCK);
        }
    }

    private static function page(int $cursor, int $limit): array
    {
        // ShipmentRecordTable is defined alongside Shipments.
        require_once __DIR__ . '/shipments.php';
        return ShipmentRecordTable::getList([
            'select' => [
                'SHIPMENT_ID', 'ORDER_ID', 'ACCOUNT_ID', 'REVISION', 'MODE', 'STATE',
                'OZON_NUMBER', 'POSTINGS', 'REMOTE_STATUS', 'DELIVERY_AT',
            ],
            'filter' => [
                '>SHIPMENT_ID' => $cursor,
                [
                    'LOGIC' => 'OR',
                    ['=MODE' => 'business', '@STATE' => ['CREATED', 'APPROVING', 'APPROVED', 'CANCELLING', 'MULTI']],
                    ['=MODE' => 'seller', '@STATE'=>['CANCELLING','CREATED']],
                ],
            ],
            'order' => ['SHIPMENT_ID' => 'ASC'],
            'limit' => $limit + 1,
        ])->fetchAll();
    }

    private static function fetchPostings(int $account, array $rows): array
    {
        $numbers = [];
        foreach ($rows as $row) {
            if ((int)$row['ACCOUNT_ID'] === $account && $row['MODE'] === 'business' && Orders::canRefresh($row)) {
                try {
                    if ($row['STATE'] === 'MULTI') {
                        array_push($numbers, ...Tracking::data($row)['numbers']);
                    } else {
                        $numbers[] = Orders::posting($row);
                    }
                } catch (RuntimeException) {
                    // A missing or ambiguous number is reported separately in the main loop.
                }
            }
        }
        $result = [];
        foreach (array_chunk(array_unique($numbers), 100) as $chunk) {
            $result += Orders::readPostings($account, $chunk);
        }
        return $result;
    }
}
