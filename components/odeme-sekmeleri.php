<?php
/** Ödemeler bölümünün sekmeleri */
if (!isset($activePage)) {
    http_response_code(403);
    die('Doğrudan erişim engellendi.');
}
?>
<div class="inline-flex p-1 bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl text-sm font-bold">
    <?php foreach (['odeme-gecmisi.php' => 'Geçmiş', 'raporlar.php' => 'Raporlar'] as $adres => $ad): ?>
        <a href="<?= $adres ?>" <?= $activePage === $adres ? 'aria-current="page"' : '' ?> class="px-4 py-2 rounded-lg transition <?= $activePage === $adres ? 'bg-white dark:bg-slate-800 text-blue-700 dark:text-blue-300 shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white' ?>"><?= $ad ?></a>
    <?php endforeach; ?>
</div>
