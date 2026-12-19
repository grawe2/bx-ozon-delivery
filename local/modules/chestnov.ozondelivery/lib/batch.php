<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use DomainException;
use RuntimeException;
use Throwable;

/** Small, interactive operations on existing bindings. Never create or cancel orders in bulk. */
final class Batch
{
    public const LIMIT = 5;
    private const REVIEW = 'chestnov.ozondelivery.batch.review';
    private const MAX_BYTES = 16777216;

    public static function handle(object $request): array
    {
        global $USER, $APPLICATION;
        try {
            if (!$request->isPost() || !check_bitrix_sessid() || !Access::canUse()) {
                throw new RuntimeException('Недостаточно прав или истёк сеанс. Обновите страницу.');
            }
            $action = $request->getPost('batch_action');
            if (!in_array($action, ['refresh', 'review', 'approve', 'labels'], true)) {
                throw new RuntimeException('Неизвестная групповая операция.');
            }
            if ($action !== 'labels' && !Access::canWrite()) {
                throw new RuntimeException('Для этого действия требуется право изменения заказов.');
            }
            if ($action === 'approve') {
                $session = Application::getInstance()->getSession();
                $review = $session->get(self::REVIEW);
                $nonce = $request->getPost('batch_nonce');
                if ($request->getPost('batch_confirm') !== 'Y' || !is_string($nonce)
                    || !is_array($review) || $review['user'] !== (int)$USER->GetID()
                    || !hash_equals($review['nonce'], $nonce) || $review['expires'] < time()) {
                    throw new RuntimeException('Подтверждение устарело. Заново выберите отгрузки и проверьте список.');
                }
                $session->remove(self::REVIEW);
                // The submitted form cannot change the reviewed set, even by modifying hidden fields.
                $selection = $review['selection'];
            } else {
                $selection = $request->getPost('batch_selection');
            }
            if (!is_array($selection) || !$selection || count($selection) > self::LIMIT) {
                throw new RuntimeException('Выберите от 1 до ' . self::LIMIT . ' отгрузок.');
            }
            $rows = [];
            foreach ($selection as $id => $revision) {
                if (!is_int($id) || $id < 1 || !is_scalar($revision) || (int)$revision < 1
                    || (string)(int)$revision !== (string)$revision) {
                    throw new RuntimeException('Проверьте выбранные отгрузки.');
                }
                $rows[$id] = self::checked($id, (int)$revision, $action);
            }
            if ($action === 'review') {
                $nonce = bin2hex(random_bytes(32));
                Application::getInstance()->getSession()->set(self::REVIEW, [
                    'user' => (int)$USER->GetID(), 'expires' => time() + 300, 'nonce' => $nonce,
                    'selection' => $selection, 'digest' => self::digest($rows),
                ]);
                return ['review' => $rows, 'nonce' => $nonce];
            }
            if ($action === 'approve' && !hash_equals($review['digest'], self::digest($rows))) {
                throw new RuntimeException('Список отправлений изменился. Повторите проверку.');
            }
            if ($action === 'labels') {
                $zip = self::archive($rows);
                $APPLICATION->RestartBuffer();
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="ozon-labels-' . date('Ymd-His') . '.zip"');
                header('Cache-Control: private, no-store');
                header('X-Content-Type-Options: nosniff');
                echo $zip;
                exit;
            }

            $results = [];
            foreach ($rows as $id => $row) {
                try {
                    $current = self::checked($id, (int)$row['REVISION'], $action);
                    if (self::digest([$row]) !== self::digest([$current])) {
                        throw new RuntimeException('Данные изменились. Обновите страницу.');
                    }
                    if ($action === 'approve') {
                        Orders::approve($current);
                        $message = 'Запрос на сборку отправлен. Проверьте статус позже.';
                    } else {
                        $message = 'Статус Ozon — ' . Orders::statusTitle(Orders::refresh($current));
                    }
                    $results[$id] = ['ok' => true, 'text' => $message];
                } catch (Throwable $e) {
                    $results[$id] = ['ok' => false, 'text' => self::error($e)];
                }
            }
            return ['results' => $results];
        } catch (Throwable $e) {
            return ['error' => self::error($e)];
        }
    }

    private static function checked(int $id, int $revision, string $action): array
    {
        $row = Shipments::find($id);
        if (!$row || !($action === 'labels' ? Access::canView((int)$row['ORDER_ID']) : Access::canEdit((int)$row['ORDER_ID']))) {
            throw new RuntimeException('Отгрузка не найдена или недоступна. Проверьте список.');
        }
        if ((int)$row['REVISION'] !== $revision) {
            throw new RuntimeException('Отгрузка №' . $id . ' изменилась. Обновите список и проверьте её заново.');
        }
        $business = $row['MODE'] === 'business';
        $allowed = match ($action) {
            'refresh' => Orders::canRefresh($row),
            'review', 'approve' => $business && $row['STATE'] === 'CREATED' && Orders::canCancel($row),
            'labels' => $business && $row['STATE'] === 'APPROVED'
                && strtolower((string)($row['REMOTE_STATUS'] ?? '')) === 'ready_for_shipping',
        };
        if (!$allowed || empty($row['OZON_NUMBER'])) {
            throw new RuntimeException('Отгрузка №' . $id . ' не подходит для выбранного действия.');
        }
        if ($business && $row['STATE'] === 'MULTI' && $action === 'refresh') {
            $numbers = Tracking::data($row)['numbers'];
            if (count($numbers) < 2 || count($numbers) > 100 || count(array_unique($numbers)) !== count($numbers)) {
                throw new RuntimeException('Проверьте номера посылок отгрузки №' . $id . '.');
            }
        } elseif ($business) {
            Orders::posting($row);
        }
        return $row;
    }

    private static function digest(array $rows): string
    {
        $selection = [];
        foreach ($rows as $row) {
            $selection[] = [(int)$row['SHIPMENT_ID'], (int)$row['ORDER_ID'], (int)$row['REVISION'],
                (int)$row['ACCOUNT_ID'], $row['MODE'], $row['OZON_NUMBER'], $row['POSTINGS'], $row['STATE']];
        }
        return hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
    }

    private static function error(Throwable $e): string
    {
        return in_array(get_class($e), [RuntimeException::class, DomainException::class], true)
            ? $e->getMessage() : 'Операция не завершена. Проверьте состояние отгрузки в Ozon.';
    }

    /** Small ZIP32 archive using STORE. PDF data is already compressed. No temp files or ext-zip required. */
    private static function archive(array $rows): string
    {
        $files = $directory = '';
        $now = getdate();
        $date = (($now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday'];
        $time = ($now['hours'] << 11) | ($now['minutes'] << 5) | ($now['seconds'] >> 1);
        $size = 0;
        foreach ($rows as $id => $selected) {
            $row = self::checked($id, (int)$selected['REVISION'], 'labels');
            if (self::digest([$row]) !== self::digest([$selected])) {
                throw new RuntimeException('Данные изменились. Обновите список отгрузок.');
            }
            $pdf = Api::label((int)$row['ACCOUNT_ID'], Orders::posting($row));
            $length = strlen($pdf);
            $size += $length;
            if ($size > self::MAX_BYTES) {
                throw new RuntimeException('Общий размер этикеток превышает 16 МБ. Выберите меньше отгрузок.');
            }
            if (!str_starts_with($pdf, '%PDF-')) {
                throw new RuntimeException('Не удалось получить PDF для отгрузки №' . $id . '.');
            }
            $name = 'ozon-' . $id . '.pdf';
            $header = pack('vvvvvVVVvv', 20, 0, 0, $time, $date, crc32($pdf), $length, $length, strlen($name), 0);
            $directory .= pack('Vv', 0x02014b50, 20) . $header . pack('vvvVV', 0, 0, 0, 0, strlen($files)) . $name;
            $files .= pack('V', 0x04034b50) . $header . $name;
            $files .= $pdf;
        }
        $footer = pack('VvvvvVVv', 0x06054b50, 0, 0, count($rows), count($rows), strlen($directory), strlen($files), 0);
        $files .= $directory . $footer;
        return $files;
    }
}
