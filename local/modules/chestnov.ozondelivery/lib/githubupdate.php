<?php
declare(strict_types=1);

namespace Chestnov\OzonDelivery;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Web\HttpClient;
use RuntimeException;
use Throwable;

/** An explicit, administrator-only download pinned to the reviewed commit. */
final class GithubUpdate
{
    private const REPO = 'grawe2/bx-ozon-delivery';
    private const SESSION = 'chestnov.ozondelivery.release';
    private const LIFETIME = 1800;

    private static function fetch(string $url, int $max): string
    {
        try {
            $http = new HttpClient([
                'socketTimeout'=>4, 'streamTimeout'=>10, 'privateIp'=>false, 'redirect'=>false,
                'disableSslVerification'=>false, 'debugLevel'=>0, 'bodyLengthMax'=>$max + 1,
            ]);
            $http->setHeader('User-Agent', 'Chestnov-OzonDelivery-Updater');
            $body = $http->get($url);
            $status = (int)$http->getStatus();
        } catch (Throwable) {
            $status = 0;
            $body = false;
        }
        if ($status !== 200 || !is_string($body) || $body === '' || strlen($body) > $max) {
            throw new RuntimeException('Не удалось получить файлы с GitHub'
                . ($status ? ' (HTTP '.$status.')' : '') . '. Проверьте соединение и повторите позже.');
        }
        return $body;
    }

    private static function raw(string $commit, string $file): string
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $commit) || ($file !== 'release.json' && !Release::validPath($file))) {
            throw new RuntimeException('Некорректная ссылка на выпуск.');
        }
        $url = 'https://raw.githubusercontent.com/'.self::REPO.'/'.$commit.'/local/modules/'.Release::MODULE.'/'.$file;
        return str_replace("\r\n", "\n", self::fetch($url, $file === 'release.json' ? Release::MAX_JSON : Release::MAX_FILE));
    }

    private static function paths(): array
    {
        $site = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        $root = $site.'/local/modules/'.Release::MODULE;
        if (!$site || str_replace('\\','/', (string)realpath($root)) !== str_replace('\\','/', $root) || is_link($root)) {
            throw new RuntimeException('Проверьте расположение локального модуля и корня сайта.');
        }
        $option = Configuration::getValue('chestnov_ozondelivery') ?? [];
        $value = getenv('CHESTNOV_OZON_UPDATE_DIR') ?: ($option['update_dir'] ?? '');
        $dir = is_string($value) && preg_match('~^(?:[a-zA-Z]:[\\\\/]|/)~D', $value) ? realpath($value) : false;
        $norm = static fn(string $s)=>strtolower(rtrim(str_replace('\\','/',$s),'/').'/');
        $usable = $dir && is_dir($dir) && !is_link($value) && !str_starts_with($norm($dir), $norm($site))
            && is_writable($dir) && is_writable(dirname($root)) && stat($dir)['dev'] === stat($root)['dev'];
        return [$root, $usable ? $dir : null];
    }

    public static function plan(int $userId): ?array
    {
        $plan = Application::getInstance()->getSession()->get(self::SESSION);
        if (!is_array($plan) || $plan['user'] !== $userId || $plan['until'] <= time()) return null;
        return $plan;
    }

    public static function handle(string $action, int $userId, string $token, bool $confirmed): string
    {
        global $USER;
        if (!$USER || !$USER->IsAdmin() || $userId < 1 || (int)$USER->GetID() !== $userId
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !\CMain::IsHTTPS() || !check_bitrix_sessid()) {
            throw new RuntimeException('Для обновления войдите администратором по HTTPS и обновите страницу.');
        }
        $session = Application::getInstance()->getSession();
        [$root, $dir] = self::paths();
        if ($action === 'update_check') {
            $session->remove(self::SESSION);
            $current = Release::installed($root);
            $ref = json_decode(self::fetch('https://api.github.com/repos/'.self::REPO.'/git/ref/heads/ozon-delivery', 16384), true);
            $commit = $ref['object']['sha'] ?? null;
            if (($ref['object']['type'] ?? '') !== 'commit' || !is_string($commit)) {
                throw new RuntimeException('GitHub не подтвердил версию ветки ozon-delivery.');
            }
            $target = Release::parse(self::raw($commit, 'release.json'));
            if ($current === $target) {
                return 'Установлена актуальная версия '.$current['version'].'.';
            }
            if ($current['version'] === $target['version']) {
                throw new RuntimeException('На GitHub изменились файлы без смены версии. Автоматическая замена отключена.');
            }
            $changes = Release::changes($current, $target);
            $session->set(self::SESSION, [
                'user'=>$userId, 'until'=>time()+self::LIFETIME, 'token'=>bin2hex(random_bytes(24)),
                'from'=>$current, 'to'=>$target, 'commit'=>$commit, 'changes'=>$changes,
                'ready'=>$dir !== null, 'progress'=>0,
            ]);
            return 'Доступна версия '.$target['version'].'. Проверьте изменения перед установкой.';
        }
        $plan = self::plan($userId);
        if (!$plan || !hash_equals($plan['token'], $token) || $action !== 'update_apply' || !$confirmed) {
            throw new RuntimeException('Подтвердите установку после повторной проверки версии.');
        }
        if (!$dir || !$plan['ready']) {
            throw new RuntimeException('Для установки настройте закрытую папку резервных копий вне корня сайта.');
        }
        $lock = @fopen($dir.'/.chestnov-ozon.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) fclose($lock);
            throw new RuntimeException('Сейчас обновление недоступно. Проверьте права на папку и другие запуски.');
        }
        try {
            if (Release::installed($root) !== $plan['from']) {
                throw new RuntimeException('Установленная версия изменилась. Проверьте обновления заново.');
            }
            $stage = $dir.'/stage-'.$token;
            $progress = self::prepare($root, $stage, $plan);
            if ($progress < count($plan['to']['files'])) {
                $plan['progress'] = $progress;
                $session->set(self::SESSION, $plan);
                return 'Подготовлено файлов — '.$progress.' из '.count($plan['to']['files']).'.';
            }
            if (Release::installed($stage, false) !== $plan['to'] || Release::installed($root) !== $plan['from']) {
                throw new RuntimeException('Изменился состав файлов. Замена остановлена.');
            }
            $backup = 'backup-'.$plan['from']['version'].'-'.gmdate('Ymd-His').'-'.substr($token,0,8);
            $session->remove(self::SESSION);
            self::replace($root, $stage, $dir.'/'.$backup, $plan);
            Audit::write('GITHUB_UPDATE', 0, 0);
            return 'Установлена версия '.$plan['to']['version'].'. Резервная копия — '.$backup.'. Очистите кеш Битрикса и JS/CSS.';
        } catch (Throwable $e) {
            Audit::write('GITHUB_UPDATE', 0, 0, 'UPDATE_FAILED');
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function prepare(string $root, string $stage, array $plan): int
    {
        $end = microtime(true) + 7;
        if (is_link($stage) || (!is_dir($stage) && !@mkdir($stage, 0700))) {
            throw new RuntimeException('Невозможно создать временную папку выпуска.');
        }
        $done = $downloads = $size = 0;
        foreach ($plan['to']['files'] as $name=>$hash) {
            $dest = $stage.'/'.$name;
            $folder = $stage;
            foreach (array_slice(explode('/', $name), 0, -1) as $component) {
                $folder .= '/'.$component;
                if (is_link($folder) || (!is_dir($folder) && !@mkdir($folder, 0755))) {
                    throw new RuntimeException('Не удалось подготовить каталог выпуска.');
                }
            }
            if (file_exists($dest)) {
                $data = Release::read($dest);
            } else {
                if (($plan['from']['files'][$name] ?? null) === $hash) {
                    $data = Release::read($root.'/'.$name);
                } else {
                    if ($downloads && ($downloads >= 5 || microtime(true) >= $end)) return $done;
                    $data = self::raw($plan['commit'], $name);
                    ++$downloads;
                }
                if (!hash_equals($hash, hash('sha256', $data))) {
                    throw new RuntimeException('Контрольная сумма из GitHub не совпала. Проверьте выпуск заново.');
                }
                self::write($dest, $data);
            }
            $size += strlen($data);
            if (!hash_equals($hash, hash('sha256', $data)) || $size > 8388608) {
                throw new RuntimeException('Файлы не прошли проверку размера и контрольных сумм.');
            }
            ++$done;
        }
        $manifest = json_encode($plan['to'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
        $meta = $stage.'/release.json';
        if (!file_exists($meta)) self::write($meta, $manifest);
        return $done;
    }

    private static function write(string $file, string $data): void
    {
        $stream = @fopen($file, 'xb');
        if (!$stream) throw new RuntimeException('Не удалось создать файл обновления.');
        try {
            if (fwrite($stream, $data) !== strlen($data) || !fflush($stream)) {
                throw new RuntimeException('Не удалось сохранить файл обновления. Проверьте свободное место.');
            }
        } finally {
            fclose($stream);
        }
    }

    private static function replace(string $root, string $stage, string $backup, array $plan): void
    {
        if (!@chmod($stage, fileperms($root) & 0777) || file_exists($backup) || !@rename($root, $backup)) {
            throw new RuntimeException('Не удалось сохранить прежнюю версию. Файлы модуля не заменены.');
        }
        try {
            $switched = @rename($stage, $root);
        } catch (Throwable) {
            $switched = false;
        }
        if (!$switched) {
            try {
                $restored = @rename($backup, $root);
            } catch (Throwable) {
                $restored = false;
            }
            if (!$restored) {
                throw new RuntimeException('Восстановите папку модуля из резервной копии '.basename($backup).'.');
            }
            throw new RuntimeException('Не удалось установить новую версию. Прежняя папка восстановлена.');
        }
        clearstatcache(true);
        if (function_exists('opcache_invalidate')) {
            foreach ($plan['from']['files'] + $plan['to']['files'] as $file=>$_) {
                if (str_ends_with($file,'.php')) @opcache_invalidate($root.'/'.$file,true);
            }
        }
    }
}
