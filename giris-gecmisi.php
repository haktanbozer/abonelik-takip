<?php
$pageTitle = 'Giriş geçmişi - Abonelik Takip';
require_once __DIR__ . '/db.php';
girisKontrol();

$yonetici = $_SESSION['role'] === 'ADMIN';
$uyeler = $yonetici ? $pdo->query("SELECT id, COALESCE(NULLIF(full_name, ''), username) AS ad FROM users ORDER BY ad")->fetchAll() : [];
$uye = $yonetici ? (int)($_GET['uye'] ?? 0) : (int)$_SESSION['user_id']; // 0: tüm üyeler
$yalnizHatali = isset($_GET['hatali']);
$sayfa = max(1, (int)($_GET['sayfa'] ?? 1));
$adet = 50;

$kosul = 'h.created_at >= ?' . ($uye ? ' AND h.user_id = ?' : '') . ($yalnizHatali ? ' AND h.success = 0' : '');
$stmt = $pdo->prepare("
    SELECT h.*, COALESCE(NULLIF(u.full_name, ''), u.username) AS ad
    FROM login_history h JOIN users u ON u.id = h.user_id
    WHERE {$kosul} ORDER BY h.id DESC LIMIT " . ($adet + 1) . " OFFSET " . (min($sayfa, 10000) - 1) * $adet);
$stmt->execute(array_merge([tarihSaat(time() - GIRIS_GECMISI_GUN * 86400)], $uye ? [$uye] : []));
$kayitlar = $stmt->fetchAll();
$devami = count($kayitlar) > $adet;
$kayitlar = array_slice($kayitlar, 0, $adet);
$adres = function ($s) use ($yonetici, $uye, $yalnizHatali) {
    return 'giris-gecmisi.php?' . http_build_query(array_filter(['uye' => $yonetici ? $uye : 0, 'hatali' => $yalnizHatali ? 1 : 0, 'sayfa' => $s]));
};
$dugme = 'px-4 py-3 bg-slate-100 dark:bg-slate-800 text-slate-800 dark:text-slate-200 rounded-xl font-bold text-sm';

require_once __DIR__ . '/header.php';
?>
<div class="max-w-2xl mx-auto space-y-6">
    <div>
        <a href="hesap-guvenligi.php" class="inline-block py-2 text-sm font-semibold text-blue-600 dark:text-blue-400">&larr; Giriş güvenliği</a>
        <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Giriş geçmişi</h1>
        <p class="mt-1 text-sm text-slate-600 dark:text-slate-400">Son <?= GIRIS_GECMISI_GUN ?> gün. Tanımadığınız başarılı bir giriş görürseniz şifrenizi değiştirin.</p>
    </div>

    <form method="GET" class="flex flex-wrap items-center gap-3">
        <?php if ($yonetici): ?>
        <select name="uye" data-otomatik-gonder aria-label="Üye" class="p-3 bg-white dark:bg-slate-900 border border-slate-300 dark:border-slate-700 rounded-xl text-base text-slate-900 dark:text-white">
            <option value="0">Tüm üyeler</option>
            <?php foreach ($uyeler as $u): ?><option value="<?= (int)$u['id'] ?>" <?= $uye === (int)$u['id'] ? 'selected' : '' ?>><?= htmlspecialchars($u['ad']) ?></option><?php endforeach; ?>
        </select>
        <?php endif; ?>
        <label class="flex items-center gap-2 py-3 text-sm font-semibold text-slate-700 dark:text-slate-300"><input type="checkbox" name="hatali" value="1" data-otomatik-gonder class="w-5 h-5" <?= $yalnizHatali ? 'checked' : '' ?>> Yalnızca hatalı denemeler</label>
    </form>

    <section class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-3xl px-5 py-2 sm:px-6 shadow-sm">
        <?php if (!$kayitlar): ?><p class="py-8 text-center text-sm text-slate-600 dark:text-slate-400">Kayıt yok.</p><?php endif; ?>
        <ul class="divide-y divide-slate-100 dark:divide-slate-800">
            <?php foreach ($kayitlar as $k): ?>
            <li class="flex items-start justify-between gap-3 py-3">
                <div class="min-w-0">
                    <div class="text-sm font-bold <?= $k['success'] ? 'text-slate-900 dark:text-white' : 'text-rose-700 dark:text-rose-400' ?>"><?= $k['success'] ? htmlspecialchars($k['detail']) . ' girildi' : htmlspecialchars($k['detail']) ?></div>
                    <div class="text-sm text-slate-600 dark:text-slate-400"><?= $yonetici && !$uye ? htmlspecialchars($k['ad']) . ' • ' : '' ?><?= htmlspecialchars($k['device_name']) ?> • <?= htmlspecialchars($k['ip_address']) ?></div>
                </div>
                <time class="flex-shrink-0 text-sm text-slate-600 dark:text-slate-400 text-right"><?= date('d.m.Y', strtotime($k['created_at'])) ?><br><?= date('H:i', strtotime($k['created_at'])) ?></time>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php if ($sayfa > 1 || $devami): ?>
    <div class="flex justify-between">
        <span><?php if ($sayfa > 1): ?><a href="<?= htmlspecialchars($adres($sayfa - 1)) ?>" class="<?= $dugme ?> inline-block">&larr; Daha yeni</a><?php endif; ?></span>
        <span><?php if ($devami): ?><a href="<?= htmlspecialchars($adres($sayfa + 1)) ?>" class="<?= $dugme ?> inline-block">Daha eski &rarr;</a><?php endif; ?></span>
    </div>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/footer.php'; ?>
