<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use RuntimeException;

/** Copy only unambiguous product identifiers to already configured Seller accounts. */
final class Legacy
{
    private const LIMIT = 20;
    private const SESSION = 'chestnov.ozondelivery.legacy';

    public static function preview(array $catalogs, int $page): array
    {
        if (!Application::getConnection()->isTableExists(LegacyTable::getTableName())) {
            throw new RuntimeException('Таблица MAXYSS не найдена в этой базе. Сопоставления можно задать вручную.');
        }
        $total = (int)LegacyTable::getCount();
        $pages = max(1, (int)ceil($total / self::LIMIT));
        $page = max(1, min($pages, $page));
        $source = LegacyTable::getList([
            'select'=>['ID','IBLOCK_PROPERTY'], 'order'=>['ID'=>'ASC'],
            'limit'=>self::LIMIT, 'offset'=>($page-1)*self::LIMIT,
        ])->fetchAll();
        $sellers = Accounts::sellers(array_map('strval', array_column($source, 'ID')));
        $rows = $changes = [];
        $count = 0;
        foreach ($source as $record) {
            $seller = (string)$record['ID'];
            $account = $sellers[$seller] ?? null;
            $values = json_decode((string)$record['IBLOCK_PROPERTY'], true, 8);
            $entry = ['seller'=>$seller, 'name'=>$account['NAME'] ?? '', 'issue'=>'', 'fields'=>[]];
            if (!$account) {
                $entry['issue'] = 'Подключите Ozon Seller с этим Seller ID и откройте перенос заново.';
            } elseif (!is_array($values)) {
                $entry['issue'] = 'Нет настроек или формат данных не поддерживается.';
            } else {
                foreach ($values as $block => $sourceCode) {
                    if ($sourceCode === '' || $sourceCode === null) {
                        continue;
                    }
                    $catalog = is_int($block) && $block > 0 ? ($catalogs[$block] ?? null) : null;
                    $field = $catalog && is_string($sourceCode) ? self::field($sourceCode, $catalog) : null;
                    $label = $field !== null ? $catalog['choices'][$field] : '';
                    if (!$catalog) {
                        $status = 'Каталог не найден';
                    } elseif (array_key_exists($block, $account['MAPPING'])) {
                        $status = 'Уже настроено, пропускаем';
                    } elseif ($field === null) {
                        $status = 'Источник не найден или неоднозначен';
                    } else {
                        $status = 'Будет добавлено';
                        $id = $account['ID'];
                        $changes[$id]['version'] = Accounts::mappingVersion($account);
                        $changes[$id]['fields'][$block] = $field;
                        ++$count;
                    }
                    $entry['fields'][] = [
                        'block'=>is_int($block) ? $block : 0, 'catalog'=>$catalog['name'] ?? '',
                        'label'=>$label, 'status'=>$status,
                    ];
                }
                if (!$entry['fields']) {
                    $entry['issue'] = 'Привязок нет.';
                }
            }
            $rows[] = $entry;
        }
        return compact('rows','changes','count','page','pages','total');
    }

    private static function field(string $code, array $catalog): string|int|null
    {
        // Plain ID, XML_ID and numeric codes may be property codes, never infer an element field.
        $element = ['ELEMENT_FIELD_ID'=>'ID', 'ELEMENT_FIELD_XML_ID'=>'XML_ID'][$code] ?? null;
        $properties = $catalog['codes'][$code] ?? [];
        if ($element !== null && !$properties && isset($catalog['choices'][$element])) {
            return $element;
        }
        if ($element === null && count($properties) === 1 && isset($catalog['choices'][$properties[0]])) {
            return $properties[0];
        }
        return null;
    }

    private static function digest(array $preview): string
    {
        return hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR));
    }

    public static function issue(array $preview, int $userId): string
    {
        $key = bin2hex(random_bytes(24));
        $session = Application::getInstance()->getSession();
        $plans = (array)$session->get(self::SESSION);
        $plans[$key] = [
            'user'=>$userId, 'until'=>time()+900, 'page'=>$preview['page'], 'digest'=>self::digest($preview),
        ];
        $session->set(self::SESSION, array_slice($plans, -5, null, true));
        return $key;
    }

    /** The submitted form never contains target account IDs or field values. */
    public static function apply(array $catalogs, string $key, int $userId, bool $confirmed): int
    {
        if (!$confirmed) {
            throw new RuntimeException('Подтвердите перенос проверенных привязок.');
        }
        $session = Application::getInstance()->getSession();
        $plans = (array)$session->get(self::SESSION);
        $plan = $plans[$key] ?? null;
        if (!$plan || $userId < 1 || $plan['user'] !== $userId || $plan['until'] <= time()) {
            throw new RuntimeException('Подтверждение устарело. Откройте предпросмотр заново.');
        }
        unset($plans[$key]);
        $session->set(self::SESSION, $plans);
        $preview = self::preview($catalogs, $plan['page']);
        if (!$preview['count'] || !hash_equals($plan['digest'], self::digest($preview))) {
            throw new RuntimeException('Сопоставления изменились. Проверьте обновлённый список перед переносом.');
        }
        return Accounts::applyMappings($preview['changes'], true);
    }
}
