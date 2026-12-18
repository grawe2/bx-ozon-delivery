<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\TextField;

/** @internal Minimal read projection. The old module need not be loaded or installed. */
final class LegacyTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'maxyss_ozonlogistics_client_token';
    }

    public static function getMap(): array
    {
        return [(new IntegerField('ID'))->configurePrimary(), new TextField('IBLOCK_PROPERTY')];
    }
}
