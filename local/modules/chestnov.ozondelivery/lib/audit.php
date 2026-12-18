<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Config\Option;

/** No request bodies, remote messages or exception text in the Bitrix event log. */
final class Audit
{
    public const MODULE = 'chestnov.ozondelivery';

    public static function write(string $event, int $account, int $orderId, string $result = 'OK',
        ?ApiDiagnostic $diagnostic = null): void
    {
        try {
            if (!preg_match('~^[a-zA-Z_/][a-zA-Z0-9_/-]{1,80}$~D', $event)
                || !preg_match('/^[A-Z][A-Z0-9_]{0,35}$/D', $result)) {
                return;
            }
            \CEventLog::Add([
                'SEVERITY' => $result === 'OK' ? 'INFO' : 'ERROR',
                'AUDIT_TYPE_ID' => $result === 'OK' ? 'CHESTNOV_OZON' : 'CHESTNOV_OZON_ERROR',
                'MODULE_ID' => self::MODULE,
                'ITEM_ID' => $orderId ?: '',
                'REQUEST_URI' => '/local/modules/chestnov.ozondelivery/',
                'DESCRIPTION' => $event . ' · кабинет ' . $account . ' · ' . $result . ($diagnostic?->details() ?? ''),
            ]);
        } catch (\Throwable) {
            // A logging failure must never turn a successful write into a retry.
        }
    }

    public static function request(string $path, int $account, bool $write, ?\Throwable $error,
        ?ApiDiagnostic $diagnostic = null): void
    {
        try {
            if ($error || $write || Option::get(self::MODULE, 'log_reads', 'N') === 'Y') {
                $code = (int)($error?->getCode() ?? 0);
                self::write($path, $account, 0, !$error ? 'OK' : ($code >= 400 && $code <= 599 ? 'HTTP_'.$code : 'FAILED'),
                    $error ? $diagnostic : null);
            }
        } catch (\Throwable) {
            // The options subsystem may be unavailable during installation.
        }
    }
}
