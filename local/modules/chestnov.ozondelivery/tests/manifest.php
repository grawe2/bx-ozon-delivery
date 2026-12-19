<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\Release;

if (PHP_SAPI !== 'cli' || defined('B_PROLOG_INCLUDED')) exit;
require_once __DIR__.'/../lib/release.php';
$root = dirname(__DIR__);
$files = Release::inventory($root);
$manifest = [
    'format'=>1, 'module'=>Release::MODULE,
    'version'=>Release::version(Release::read($root.'/install/version.php')),
    'files'=>$files,
];
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
Release::parse($json);
if (($argv[1] ?? '') === '--write' && file_put_contents($root.'/release.json', $json, LOCK_EX) !== strlen($json)) {
    throw new RuntimeException('Не удалось записать release.json.');
}
if (Release::installed($root) !== $manifest) throw new RuntimeException('Обновите release.json перед публикацией.');
echo "OK release ".$manifest['version']." · ".count($files)." files\n";
