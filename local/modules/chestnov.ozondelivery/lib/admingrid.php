<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Grid\Options;
use Bitrix\Main\UI\Filter\Options as Filter;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\UI\Extension;
use Bitrix\Main\Page\Asset;

final class AdminGrid
{
    private PageNavigation $nav;
    public readonly array $filter;
    public readonly array $sort;

    public static function load(): void
    {
        Extension::load(['ui.forms', 'ui.alerts', 'ui.buttons', 'ui.buttons.icons', 'main.popup']);
        $asset = Asset::getInstance();
        $asset->addString('<link rel="stylesheet" href="/local/modules/chestnov.ozondelivery/assets/admin-grid.css?v=154">', true);
        $asset->addJs('/local/modules/chestnov.ozondelivery/assets/admin-grid.js');
    }

    public function __construct(
        public readonly string $id, private array $fields, private array $columns,
        array $default, private int $size
    ) {
        $this->nav = new PageNavigation($id);
        $this->nav->allowAllRecords(false)->setPageSize($size)->initFromUri();
        $this->nav->setPageSize($size);
        $this->filter = (new Filter($id))->getFilter($fields);
        $sort = (new Options($id))->getSorting(['sort'=>$default])['sort'] ?? [];
        $key = is_array($sort) ? array_key_first($sort) : null;
        $this->sort = isset($columns[$key]['sort'])
            ? [$key=>strtoupper((string)$sort[$key]) === 'DESC' ? 'DESC' : 'ASC'] : $default;
    }

    public function page(): int
    {
        return max(1, (int)$this->nav->getCurrentPage());
    }

    public function value(string $key): string
    {
        $value = $this->filter[$key] ?? '';
        return is_scalar($value) ? mb_substr(trim((string)$value), 0, 100) : '';
    }

    public function show(array $rows, int $page, int $pages, ?int $total, bool $select): void
    {
        global $APPLICATION;
        $this->nav->setRecordCount($total ?? (($page - 1) * $this->size + count($rows) + (int)($pages > $page)));
        $this->nav->setCurrentPage($page);
        echo '<div class="ch-oz-grid-filter">';
        $APPLICATION->IncludeComponent('bitrix:main.ui.filter', '', [
            'FILTER_ID'=>$this->id, 'GRID_ID'=>$this->id, 'FILTER'=>$this->fields,
            'ENABLE_LABEL'=>true, 'ENABLE_LIVE_SEARCH'=>true,
        ]);
        echo '</div>';
        $APPLICATION->IncludeComponent('bitrix:main.ui.grid', '', [
            'GRID_ID'=>$this->id, 'COLUMNS'=>array_values($this->columns), 'ROWS'=>$rows,
            'SORT'=>$this->sort, 'NAV_OBJECT'=>$this->nav, 'SHOW_PAGESIZE'=>false,
            'SHOW_TOTAL_COUNTER'=>$total !== null, 'TOTAL_ROWS_COUNT'=>$total,
            'SHOW_ROW_CHECKBOXES'=>$select, 'SHOW_CHECK_ALL_CHECKBOXES'=>false,
            'SHOW_SELECTED_COUNTER'=>$select, 'SHOW_ACTION_PANEL'=>false,
            'SHOW_ROW_ACTIONS_MENU'=>true, 'ALLOW_SORT'=>true, 'ALLOW_COLUMNS_SORT'=>true,
            'ALLOW_COLUMNS_RESIZE'=>true, 'ALLOW_PIN_HEADER'=>true, 'SHOW_GRID_SETTINGS_MENU'=>true,
            'AJAX_MODE'=>'Y', 'AJAX_OPTION_JUMP'=>'N', 'AJAX_OPTION_HISTORY'=>'N',
            'AJAX_OPTION_ADDITIONAL'=>$this->id, 'SHOW_NAVIGATION_PANEL'=>true,
        ]);
    }

    public static function columns(array $labels, array $sortable, array $hidden = []): array
    {
        $columns = [];
        foreach ($labels as $key=>$name) {
            $columns[$key] = ['id'=>$key, 'name'=>$name, 'width'=>max(110, mb_strlen($name) * 9 + 68), 'default'=>!in_array($key, $hidden, true)];
            if (in_array($key, $sortable, true)) $columns[$key]['sort'] = $key;
        }
        return $columns;
    }
}
