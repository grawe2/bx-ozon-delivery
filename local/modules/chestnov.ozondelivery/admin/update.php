<?php
declare(strict_types=1);

use Chestnov\OzonDelivery\GithubUpdate;
use Chestnov\OzonDelivery\Release;

if (!defined('B_PROLOG_INCLUDED') || !B_PROLOG_INCLUDED || !isset($USER, $userId, $h, $listUrl) || !$USER->IsAdmin()) return;
$releasePlan = GithubUpdate::plan($userId);
try {
    $ozonVersion = Release::version(Release::read(dirname(__DIR__).'/install/version.php'));
} catch (RuntimeException) {
    $ozonVersion = 'версия не определена';
}
?>
<details id="ch-oz-update" <?= $releasePlan ? 'open' : '' ?>>
    <summary>Обновление с GitHub · <?= $h($ozonVersion) ?></summary>
    <p>Проверка по запросу администратора. Источник —
        <a href="https://github.com/grawe2/bx-ozon-delivery/tree/ozon-delivery" target="_blank" rel="noopener noreferrer">grawe2/bx-ozon-delivery · ozon-delivery</a>.
        Данные заказов и кабинетов не передаются.</p>
    <form method="post" action="<?= $h($listUrl()) ?>">
        <?= bitrix_sessid_post() ?>
        <button type="submit" class="adm-btn" name="operation" value="update_check">Проверить обновления</button>
    </form>
    <?php if ($releasePlan):
        $changes = $releasePlan['changes'];
        $resume = $releasePlan['progress'] > 0;
        $auto = $resume && hash_equals($releasePlan['token'], $notice[4] ?? ''); ?>
        <p><strong><?= $h($releasePlan['from']['version']) ?> → <?= $h($releasePlan['to']['version']) ?></strong>
            · <a target="_blank" rel="noopener noreferrer" href="https://github.com/grawe2/bx-ozon-delivery/commit/<?= $h($releasePlan['commit']) ?>">Коммит <?= $h(substr($releasePlan['commit'],0,10)) ?></a>
            · <a target="_blank" rel="noopener noreferrer" href="https://github.com/grawe2/bx-ozon-delivery/blob/<?= $h($releasePlan['commit']) ?>/local/modules/chestnov.ozondelivery/README.md">Инструкция к версии</a></p>
        <details><summary>Новых или изменённых файлов — <?= count($changes['write']) ?>, удалённых — <?= count($changes['remove']) ?></summary>
            <ul><?php foreach (['write'=>'Обновить', 'remove'=>'Удалить'] as $type=>$title):
                foreach ($changes[$type] as $path): ?><li><?= $title ?> <code><?= $h($path) ?></code></li><?php endforeach;
            endforeach; ?></ul>
        </details>
        <?php if ($releasePlan['ready']): ?>
            <p>Обновление заменит каталог модуля. Выберите время с низкой нагрузкой. Старая версия останется в закрытой папке резервных копий. Настройки и заказы сохранятся.</p>
            <?php if ($resume): ?>
                <p role="status">Подготовлено <?= (int)$releasePlan['progress'] ?> из <?= count($releasePlan['to']['files']) ?> файлов. Дождитесь сообщения о завершении.</p>
            <?php endif; ?>
            <form id="ch-oz-apply" method="post" action="<?= $h($listUrl()) ?>">
                <?= bitrix_sessid_post() ?>
                <input type="hidden" name="operation" value="update_apply">
                <input type="hidden" name="release_token" value="<?= $h($releasePlan['token']) ?>">
                <?php if ($auto): ?>
                    <input type="hidden" name="confirm" value="Y">
                <?php else: ?>
                    <label><input type="checkbox" name="confirm" value="Y" required autocomplete="off">
                        Проверил изменения и подтверждаю установку версии <?= $h($releasePlan['to']['version']) ?>.</label>
                <?php endif; ?>
                <button class="adm-btn-save" type="submit"><?= $resume ? 'Продолжить обновление' : 'Установить обновление' ?></button>
            </form>
            <?php if ($auto): ?><script src="/local/modules/chestnov.ozondelivery/assets/update.js" defer></script><?php endif; ?>
        <?php else: ?>
            <p>Для установки настройте доступный для записи каталог вне корня сайта на том же диске. Укажите его абсолютный путь в <code>CHESTNOV_OZON_UPDATE_DIR</code> или <code>chestnov_ozondelivery.update_dir</code> и повторите проверку.</p>
        <?php endif; ?>
    <?php endif; ?>
</details>
