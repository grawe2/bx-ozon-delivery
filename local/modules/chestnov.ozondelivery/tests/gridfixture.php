<?php
declare(strict_types=1);

namespace Bitrix\Main\UI\Filter {
    if (PHP_SAPI !== 'cli' || !defined('OZON_GRID_TEST')) exit;
    class Options {
        public static array $values = [];
        public function getFilter(array $fields): array { return self::$values; }
    }
}
namespace Bitrix\Main\Grid {
    class Options {
        public static array $sort = [];
        public function getSorting(array $options): array { return self::$sort ?: $options; }
    }
}
namespace Bitrix\Main\UI {
    class PageNavigation {
        public function allowAllRecords(bool $value): self { return $this; }
        public function setPageSize(int $size): self { return $this; }
        public function initFromUri(): void {}
        public function getCurrentPage(): int { return 1; }
        public function setRecordCount(int $total): void {}
        public function setCurrentPage(int $page): void {}
    }
}
namespace {
    require_once __DIR__.'/../lib/admingrid.php';
    $APPLICATION = new class {
        public array $params = [];
        public function IncludeComponent(string $component, string $template, array $params): void
        {
            $this->params[$component] = $params;
            foreach ($params['ROWS'] ?? [] as $row) echo implode(' ', $row['columns']);
        }
    };
}
