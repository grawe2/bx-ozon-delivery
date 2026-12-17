<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/** @internal Keep external int64 IDs as decimal strings in the index. */
final class PointTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_chestnov_ozon_point';
    }

    public static function getMap(): array
    {
        return [
            (new IntegerField('ACCOUNT_ID'))->configurePrimary(),
            (new IntegerField('GENERATION'))->configurePrimary(),
            (new StringField('POINT_ID'))->configureSize(20)->configurePrimary(),
            new FloatField('LATITUDE'), new FloatField('LONGITUDE'),
            new TextField('ADDRESS'), new TextField('TITLE'), new TextField('HOURS'),
        ];
    }
}
