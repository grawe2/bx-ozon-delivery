<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Loader;
use Bitrix\Sale\Order;

/** Employee permissions. A customer's access to their own order never grants staff privileges. */
final class Access
{
    public static function canUse(): bool
    {
        return self::right() !== 'D';
    }

    public static function canWrite(): bool
    {
        return self::right() === 'W';
    }

    private static function right(): string
    {
        global $USER;
        if ($USER && $USER->IsAdmin()) {
            return 'W';
        }
        if (!$USER || !is_callable([$USER, 'IsAuthorized']) || !$USER->IsAuthorized() || !Loader::includeModule('sale')) {
            return 'D';
        }
        $groups = $USER->GetUserGroupArray();
        if (!$groups || !in_array(\CMain::GetUserRight('sale', $groups, 'Y', 'Y'), ['U', 'W'], true)) {
            return 'D';
        }
        $right = \CMain::GetUserRight('chestnov.ozondelivery', $groups, 'Y', 'Y');
        return in_array($right, ['R', 'W'], true) ? $right : 'D';
    }

    public static function canCreate(string $site): bool
    {
        global $USER;
        if ($site === '' || !self::canWrite()) {
            return false;
        }
        return $USER->IsAdmin() || \CSaleOrder::CanUserUpdateOrder(0, $USER->GetUserGroupArray(), $site);
    }

    public static function canView(int $orderId): bool
    {
        return $orderId > 0 && self::visibleOrderIds([$orderId]) !== [];
    }

    public static function canEdit(int $orderId): bool
    {
        global $USER;
        if (!self::canWrite() || !self::canView($orderId)) {
            return false;
        }
        return $USER->IsAdmin() || \CSaleOrder::CanUserUpdateOrder($orderId, $USER->GetUserGroupArray());
    }

    /** @return list<int> Existing order IDs visible in the current site and status grants. */
    public static function visibleOrderIds(array $orderIds): array
    {
        global $USER;
        if (!$orderIds || !self::canUse()) {
            return [];
        }
        $ids = [];
        foreach ($orderIds as $raw) {
            if ((is_int($raw) || is_string($raw)) && (int)$raw > 0 && (string)(int)$raw === (string)$raw) {
                $ids[(int)$raw] = (int)$raw;
            }
        }
        if (!$ids || $USER->IsAdmin()) {
            return array_values($ids);
        }
        $groups = $USER->GetUserGroupArray();
        $sites = [];
        $fullSale = \CMain::GetUserRight('sale', $groups, 'Y', 'Y') === 'W';
        if (!$fullSale) {
            // Explicitly restrict every order, even when multiple IDs belong to the same site.
            $grants = \CSaleGroupAccessToSite::GetList([], ['GROUP_ID' => $groups], false, false, ['SITE_ID']);
            while ($grant = $grants->Fetch()) {
                $sites[$grant['SITE_ID']] = true;
            }
            if (!$sites) {
                return [];
            }
        }
        $visible = [];
        foreach (array_chunk($ids, 250) as $chunk) {
            $orders = Order::getList(['select' => ['ID', 'LID'], 'filter' => ['@ID' => $chunk]]);
            $eligible = [];
            while ($order = $orders->fetch()) {
                if ($fullSale || isset($sites[$order['LID']])) {
                    $eligible[] = (int)$order['ID'];
                }
            }
            if (!$eligible) {
                continue;
            }
            // Passing 0 prevents the owner shortcut in CanUserViewOrder and its bulk equivalent.
            if (is_callable(['CSaleOrder', 'checkUserPermissionOrderList'])) {
                $permissions = \CSaleOrder::checkUserPermissionOrderList($eligible, 'view', $groups, 0);
                foreach ($eligible as $id) {
                    if (($permissions[$id] ?? false) === true) {
                        $visible[$id] = true;
                    }
                }
            } else {
                foreach ($eligible as $id) {
                    if (\CSaleOrder::CanUserViewOrder($id, $groups, 0)) {
                        $visible[$id] = true;
                    }
                }
            }
        }
        return array_values(array_intersect_key($ids, $visible));
    }
}
