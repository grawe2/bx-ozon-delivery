<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\TextField;

/** @internal The active generation and import cursor change together in a single transaction. */
final class SyncTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_chestnov_ozon_sync';
    }

    public static function getMap(): array
    {
        return [(new IntegerField('ACCOUNT_ID'))->configurePrimary(), new TextField('PROGRESS')];
    }
}
