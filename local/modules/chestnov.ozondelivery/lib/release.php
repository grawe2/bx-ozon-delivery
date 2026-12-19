<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use RuntimeException;

/** File-only upgrades. Neither scripts nor database migrations are run from a release. */
final class Release
{
    public const MODULE = 'chestnov.ozondelivery';
    public const MAX_FILE = 1048576;
    public const MAX_JSON = 65536;
    private const CORE = [
        'install/index.php', 'install/uninstall.php', 'install/version.php', 'include.php', 'options.php',
        'install/admin/chestnov_ozon_accounts.php', 'install/admin/chestnov_ozon_orders.php',
        'install/tools/chestnov_ozon_pickup.php', 'lib/release.php', 'lib/githubupdate.php',
        'admin/accounts.php', 'admin/orders.php', 'tools/pickup.php', 'assets/checkout.js', 'lib/orders.php',
    ];

    public static function validPath(string $file): bool
    {
        return strlen($file) < 160 && (bool)preg_match(
            '~^(?:README\.md|(?:include|options)\.php|(?:lib|admin|tools|install(?:/admin|/tools)?|lang/ru/install)/[a-z][a-z0-9_-]*\.php|assets/[a-z][a-z0-9_-]*\.(?:js|css|svg))$~D',
            $file
        );
    }

    public static function version(string $text): string
    {
        if (!preg_match("~'VERSION'\s*=>\s*'([0-9]{1,5}\.[0-9]{1,5}\.[0-9]{1,5})'~", $text, $match)) {
            throw new RuntimeException('Не удалось определить версию модуля.');
        }
        return $match[1];
    }

    public static function parse(string $json): array
    {
        $manifest = strlen($json) <= self::MAX_JSON ? json_decode($json, true, 6) : null;
        $files = $manifest['files'] ?? null;
        if (!is_array($files) || count($files) > 200 || array_diff(self::CORE, array_keys($files))
            || ($manifest['module'] ?? null) !== self::MODULE || ($manifest['format'] ?? null) !== 1
            || !is_string($manifest['version'] ?? null)
            || !preg_match('/^\d{1,5}\.\d{1,5}\.\d{1,5}$/D', $manifest['version'])) {
            throw new RuntimeException('Версия или список файлов выпуска не поддерживаются. Проверьте инструкцию в репозитории.');
        }
        foreach ($files as $path=>$digest) {
            if (!is_string($path) || !self::validPath($path) || !is_string($digest)
                || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
                throw new RuntimeException('Неверное имя или контрольная сумма файла в выпуске.');
            }
        }
        ksort($files);
        return ['format'=>1, 'module'=>self::MODULE, 'version'=>$manifest['version'], 'files'=>$files];
    }

    public static function read(string $path): string
    {
        if (is_link($path) || !is_file($path)
            || !is_string($data = @file_get_contents($path, false, null, 0, self::MAX_FILE+1))
            || $data === '' || strlen($data) > self::MAX_FILE) {
            throw new RuntimeException('Не удалось прочитать файл модуля. Проверьте размер, права и наличие ссылок.');
        }
        return str_replace("\r\n", "\n", $data);
    }

    /** Recursively enumerate real files only. Untracked files must never silently disappear. */
    public static function inventory(string $root, bool $developmentFiles = true): array
    {
        clearstatcache();
        if (is_link($root) || !is_dir($root)) {
            throw new RuntimeException('Для обновления нужна обычная папка модуля.');
        }
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $name = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root)+1));
            if ($entry->isLink() || !$entry->isFile()) {
                throw new RuntimeException('В папке модуля обнаружена ссылка или специальный файл.');
            }
            if ($name === 'release.json') continue;
            // Tests are development-only and stay with the backup on a production upgrade.
            if ($developmentFiles && str_starts_with($name, 'tests/')) continue;
            if (!self::validPath($name) || count($files) >= 200) {
                throw new RuntimeException('В модуле обнаружены дополнительные файлы. Сохраните локальные изменения и обновите вручную.');
            }
            $files[$name] = hash('sha256', self::read($root.'/'.$name));
        }
        ksort($files);
        return $files;
    }

    public static function installed(string $root, bool $developmentFiles = true): array
    {
        $current = self::parse(self::read($root.'/release.json'));
        $actual = self::inventory($root, $developmentFiles);
        if ($actual !== $current['files'] || self::version(self::read($root.'/install/version.php')) !== $current['version']) {
            $changed = array_keys(array_diff_assoc($actual, $current['files']) + array_diff_assoc($current['files'], $actual));
            throw new RuntimeException('Файлы отличаются от выпуска. Замена остановлена. Проверьте '
                . implode(', ', array_slice($changed ?: ['install/version.php'], 0, 3)) . '.');
        }
        return $current;
    }

    public static function changes(array $current, array $new): array
    {
        if (version_compare($new['version'], $current['version'], '<=')) {
            throw new RuntimeException('Установка той же или более старой версии заблокирована.');
        }
        $write = array_keys(array_diff_assoc($new['files'], $current['files']));
        $remove = array_keys(array_diff_key($current['files'], $new['files']));
        foreach (array_merge($write, $remove) as $file) {
            if (str_starts_with($file, 'install/') && $file !== 'install/version.php') {
                throw new RuntimeException('Изменился установщик. Проверьте инструкцию к версии и обновите модуль вручную.');
            }
        }
        return compact('write','remove');
    }
}
