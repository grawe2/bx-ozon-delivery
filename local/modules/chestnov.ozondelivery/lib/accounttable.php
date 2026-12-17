<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;

/** @internal Use Accounts for all operations on the encrypted credentials. */
final class AccountTable extends DataManager
{
    public static function getTableName(): string
    {
        return 'b_chestnov_ozon_account';
    }

    public static function getMap(): array
    {
        return [
            (new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
            (new StringField('MODE'))->configureSize(12)->configureRequired(),
            (new StringField('METHOD_ID'))->configureSize(20)->configureDefaultValue('0'),
            (new StringField('SELLER_ID'))->configureSize(20)->configureRequired(),
            (new StringField('NAME'))->configureSize(150)->configureRequired(),
            (new StringField('CLIENT_ID'))->configureSize(36)->configureRequired(),
            (new TextField('CREDENTIALS'))->configureRequired(),
            (new IntegerField('EXPIRES_AT'))->configureDefaultValue(0),
            new TextField('MAPPING'),
        ];
    }
}
