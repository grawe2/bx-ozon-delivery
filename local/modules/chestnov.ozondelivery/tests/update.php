<?php
declare(strict_types=1);

namespace {
    if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) exit;
    define('B_PROLOG_INCLUDED', true);
    class CMain { public static function IsHTTPS(): bool { return true; } }
    function check_bitrix_sessid(): bool { return $GLOBALS['csrf']; }
    function bitrix_sessid_post(): string { return '<input type="hidden" name="sessid" value="TEST">'; }
    function verify(bool $ok, string $message): void { if (!$ok) throw new LogicException($message); }
    function denied(callable $fn, string $message): void {
        try { $fn(); } catch (RuntimeException $e) {
            verify(str_contains($e->getMessage(), $message), $e->getMessage().' / '.$message);
            return;
        }
        throw new LogicException('Expected refusal: '.$message);
    }
}
namespace Chestnov\OzonDelivery {
    function rename(string $from, string $to): bool {
        if (!empty($GLOBALS['failSwitch']) && str_starts_with(basename($from), 'stage-')) {
            throw new \RuntimeException('Simulated switch error');
        }
        return \rename($from, $to);
    }
}
namespace Bitrix\Main\Config {
    class Configuration {
        public static string $dir = '';
        public static function getValue($key): array {return ['update_dir'=>self::$dir];}
    }
}
namespace Bitrix\Main {
    class Application {
        private static array $session = [];
        public static function getInstance(): self {return new self();}
        public function getSession(): self {return $this;}
        public function get($key): mixed {return self::$session[$key] ?? null;}
        public function set($key,$data): void {self::$session[$key]=$data;}
        public function remove($key): void {unset(self::$session[$key]);}
    }
}
namespace Bitrix\Main\Web {
    class HttpClient {
        public static array $data = [], $urls = [];
        public static int $status = 200;
        public static string $commit = '1234567890abcdef1234567890abcdef12345678';
        public function __construct(array $settings) {
            verify(!$settings['redirect'] && !$settings['privateIp'] && !$settings['disableSslVerification']
                && $settings['bodyLengthMax']<=1048577, 'HTTPS request restrictions');
        }
        public function setHeader($name,$value): void {verify($name==='User-Agent', 'No credentials');}
        public function get(string $url): string {
            self::$urls[] = $url;
            if ($url==='https://api.github.com/repos/grawe2/bx-ozon-delivery/git/ref/heads/ozon-delivery') {
                return json_encode(['object'=>['sha'=>self::$commit,'type'=>'commit']]);
            }
            $prefix = 'https://raw.githubusercontent.com/grawe2/bx-ozon-delivery/'.self::$commit.'/local/modules/chestnov.ozondelivery/';
            verify(str_starts_with($url,$prefix),'Unpinned URL');
            return self::$data[substr($url,strlen($prefix))] ?? throw new \LogicException('Unexpected file in download');
        }
        public function getStatus(): int {return self::$status;}
    }
}
namespace {
    use Bitrix\Main\Config\Configuration;
    use Bitrix\Main\Web\HttpClient;
    use Chestnov\OzonDelivery\{Release, GithubUpdate};
    foreach (['audit','release','githubupdate'] as $name) require __DIR__.'/../lib/'.$name.'.php';

    $USER = new class {
        public bool $admin = true;
        public function IsAdmin():bool {return $this->admin;}
        public function GetID(): int {return 13;}
    };
    $csrf = true;
    putenv('CHESTNOV_OZON_UPDATE_DIR');
    $_SERVER['REQUEST_METHOD']='POST';
    $temp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'chestnov-updater-'.bin2hex(random_bytes(12));
    verify(mkdir($temp,0700),'Temporary directory');
    $temp = realpath($temp);
    $_SERVER['DOCUMENT_ROOT'] = $temp.'/shop';
    $root = $_SERVER['DOCUMENT_ROOT'].'/local/modules/'.Release::MODULE;
    $outside = $temp.'/private';
    $check = fn()=>GithubUpdate::handle('update_check',13,'',false);
    $apply = fn($token,$confirm=true)=>GithubUpdate::handle('update_apply',13,$token,$confirm);
    $plan = fn()=>GithubUpdate::plan(13);
    $html = function ($continue='') use ($USER) {
        $h = fn($x)=>htmlspecialchars($x, ENT_QUOTES);
        $userId=13;
        $listUrl = fn()=>'/test';
        $notice = [4=>$continue];
        ob_start();
        require __DIR__.'/../admin/update.php';
        return ob_get_clean();
    };
    try {
        mkdir($root,0755,true);
        mkdir($outside,0700);
        $source = dirname(__DIR__);
        $files = Release::inventory($source);
        foreach ($files as $name=>$digest) {
            $folder = dirname($root.'/'.$name);
            if (!is_dir($folder)) mkdir($folder,0755,true);
            file_put_contents($root.'/'.$name, Release::read($source.'/'.$name));
        }
        $version = Release::version(Release::read($root.'/install/version.php'));
        $current = ['format'=>1,'module'=>Release::MODULE,'version'=>$version,'files'=>$files];
        $publish = static function ($data) { HttpClient::$data['release.json']=json_encode($data,JSON_THROW_ON_ERROR); };
        file_put_contents($root.'/release.json',json_encode($current));
        $publish($current);
        $USER->admin=false;
        denied($check,'администратором');
        $USER->admin=true;
        $csrf=false;
        denied($check,'администратором');
        $csrf=true;
        verify(!HttpClient::$urls,'No HTTP without authorization');
        HttpClient::$status=403;
        denied($check,'HTTP 403');
        HttpClient::$status=200;
        verify(str_contains($check(),'актуальная') && !$plan(),'Same version');
        foreach (['../index.php','lib/../index.php','lib/bad.php.txt','/etc/passwd','lib/a\\b.php','tests/fake.php','install/x/y.php'] as $bad) {
            verify(!Release::validPath($bad),'Disallowed file');
        }
        $target = $current;
        $target['version']='99.0.0';
        $target['files']['../x.php']=str_repeat('a',64);
        $publish($target);
        denied($check,'контрольная сумма');
        unset($target['files']['../x.php']);
        $target['files']['install/index.php']=str_repeat('1',64);
        $publish($target);
        denied($check,'установщик');
        $target['files']['install/index.php']=$files['install/index.php'];
        HttpClient::$data['install/version.php']=str_replace($version,'99.0.0',Release::read($root.'/install/version.php'));
        foreach (range(1,6) as $n) HttpClient::$data['assets/demo'.$n.'.css']='.test'.$n.' {}';
        foreach (HttpClient::$data as $path=>$body) {
            if ($path!=='release.json') $target['files'][$path]=hash('sha256',$body);
        }
        $publish($target);
        Configuration::$dir = $_SERVER['DOCUMENT_ROOT'];
        $check();
        verify(!$plan()['ready'] && !str_contains($html(),'value="update_apply"'),'No web-accessible backups');
        denied(fn()=>$apply($plan()['token']),'закрытую');
        Configuration::$dir = $outside;
        $check();
        $token = $plan()['token'];
        verify($plan()['ready'] && GithubUpdate::plan(12)===null && str_contains($html(),'99.0.0')
            && str_contains($html(),'assets/demo1.css') && !str_contains($html(),'update.js" defer'), 'Review before writing');
        denied(fn()=>$apply('stale'),'Подтвердите');
        denied(fn()=>$apply($token,false),'Подтвердите');
        file_put_contents($root.'/README.md','local edits');
        denied(fn()=>$apply($token),'README.md');
        file_put_contents($root.'/README.md',Release::read($source.'/README.md'));
        $body=HttpClient::$data['assets/demo1.css'];
        HttpClient::$data['assets/demo1.css']='corrupt';
        denied(fn()=>$apply($token),'Контрольная сумма');
        verify(Release::installed($root)===$current,'Intact after failed download');
        HttpClient::$data['assets/demo1.css']=$body;
        verify(str_contains($apply($token),'Подготовлено') && $plan()['progress']>0
            && str_contains($html($token),'update.js" defer'),'Resumable download');
        verify(Release::installed($root)===$current,'No partial installation');
        $failSwitch = true;
        denied(fn()=>$apply($token),'Прежняя папка восстановлена');
        verify(Release::installed($root)===$current && !$plan(),'Automatic rollback after failed switch');
        $failSwitch = false;
        $check();
        $token = $plan()['token'];
        $apply($token);
        $saved = $apply($token);
        verify(str_contains($saved,'99.0.0') && !$plan(),'Finish');
        $backups = glob($outside.'/backup-*');
        verify(count($backups)===1 && Release::installed($backups[0])===$current,'Restorable backup');
        verify(Release::installed($root)===Release::parse(HttpClient::$data['release.json']),'Switched to verified release');
        denied(fn()=>$apply($token),'Подтвердите');
        $publish($current);
        denied($check,'более старой');
        echo "OK GitHub: local fixtures, permissions, pinned download, interruption, local changes, rollback, backup, upgrade and downgrade refusal\n";
    } finally {
        if (is_dir($temp) && dirname($temp) === realpath(sys_get_temp_dir()) && preg_match('/^chestnov-updater-[0-9a-f]{24}$/D',basename($temp))) {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname());
                else rmdir($entry->getPathname());
            }
            rmdir($temp);
        }
    }
}
