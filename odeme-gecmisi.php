<?php
$pageTitle = "Ödeme Geçmişi - Abonelik Takip";
require_once __DIR__ . '/db.php';
girisKontrol();
require_once __DIR__ . '/odeme.php';

$userId = (int)$_SESSION['user_id'];
$isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');

$ay = is_string($_GET['ay'] ?? null) && preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $_GET['ay']) ? $_GET['ay'] : date('Y-m');
$ayBasi = $ay . '-01';
$sonrakiAy = date('Y-m', strtotime('+1 month', strtotime($ayBasi)));
$oncekiAy = date('Y-m', strtotime('-1 month', strtotime($ayBasi)));
$ayIsimleri = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
$ayAdi = function ($a) use ($ayIsimleri) {
    return $ayIsimleri[(int)substr($a, 5)] . ' ' . substr($a, 0, 4);
};

// Üye kendi ödediklerini ve kendi aboneliklerine yapılan ödemeleri görür
$uyeFiltresi = $isAdmin ? (int)($_GET['uye'] ?? 0) : 0;
$kosul = '';
$kosulParam = [];
if (!$isAdmin) {
    $kosul = ' AND (p.payer_user_id = ? OR s.user_id = ? OR s.payer_user_id = ?)';
    $kosulParam = [$userId, $userId, $userId];
} elseif ($uyeFiltresi > 0) {
    $kosul = ' AND p.payer_user_id = ?';
    $kosulParam = [$uyeFiltresi];
}

$odemeler = [];
$uyeler = [];
$oncekiToplamlar = [];
$hata = '';
try {
    $stmt = $pdo->prepare("
        SELECT p.*, s.id as subscription_id, s.user_id as abonelik_sahibi, s.payer_user_id as abonelik_odeyeni,
               COALESCE(NULLIF(u.full_name, ''), u.username) as payer_name
        FROM payments p
        LEFT JOIN subscriptions s ON s.id = p.subscription_id
        LEFT JOIN users u ON u.id = p.payer_user_id
        WHERE p.paid_at >= ? AND p.paid_at < ? {$kosul}
        ORDER BY p.paid_at DESC, p.id DESC
    ");
    $stmt->execute(array_merge([$ayBasi, $sonrakiAy . '-01'], $kosulParam));
    $odemeler = odemeOrtaklariniEkle($stmt->fetchAll());

    $stmt = $pdo->prepare("
        SELECT p.currency, SUM(p.amount) as toplam
        FROM payments p LEFT JOIN subscriptions s ON s.id = p.subscription_id
        WHERE p.paid_at >= ? AND p.paid_at < ? {$kosul}
        GROUP BY p.currency
        ORDER BY FIELD(p.currency, 'GBP', 'EUR', 'USD', 'TRY') DESC
    ");
    $stmt->execute(array_merge([$oncekiAy . '-01', $ayBasi], $kosulParam));
    $oncekiToplamlar = array_map('floatval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

    if ($isAdmin) {
        $uyeler = $pdo->query("SELECT id, COALESCE(NULLIF(full_name, ''), username) as ad FROM users ORDER BY ad ASC")->fetchAll();
    }
} catch (Exception $e) {
    sistemLogla("Ödeme geçmişi hatası: " . $e->getMessage(), 'ERROR');
    $hata = 'Ödeme geçmişi yüklenemedi. Lütfen tekrar deneyin.';
}

// Toplamlar: para birimleri karıştırılmaz
$toplamlar = [];
$kategoriler = [];
foreach ($odemeler as &$o) {
    $o['duzenlenebilir'] = $isAdmin || ($o['subscription_id']
        ? ($o['abonelik_sahibi'] == $userId || $o['abonelik_odeyeni'] == $userId)
        : $o['payer_user_id'] == $userId);
    $tutar = (float)$o['amount'];
    $kat = $o['category_name'] ?: 'Diğer';
    $toplamlar[$o['currency']] = ($toplamlar[$o['currency']] ?? 0) + $tutar;
    $kategoriler[$kat][$o['currency']] = ($kategoriler[$kat][$o['currency']] ?? 0) + $tutar;
}
unset($o);
if (isset($toplamlar['TRY'])) {
    $toplamlar = ['TRY' => $toplamlar['TRY']] + $toplamlar;
}
uasort($kategoriler, function ($a, $b) {
    return ($b['TRY'] ?? 0) <=> ($a['TRY'] ?? 0);
});

$baglanti = function ($a) use ($uyeFiltresi) {
    return 'odeme-gecmisi.php?ay=' . $a . ($uyeFiltresi ? '&amp;uye=' . $uyeFiltresi : '');
};
require_once __DIR__ . '/header.php';
?>

<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-4 border-b border-slate-200 dark:border-slate-800">
        <div>
            <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Ödeme Geçmişi</h1>
            <p class="text-xs sm:text-sm text-slate-600 dark:text-slate-400 mt-1">"Ödendi" olarak işaretlediğiniz ödemeler, gerçek tutarlarıyla.</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <?php if ($isAdmin && count($uyeler) > 1): ?>
                <form method="GET">
                    <input type="hidden" name="ay" value="<?= $ay ?>">
                    <select name="uye" data-otomatik-gonder aria-label="Üye" class="p-2.5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl text-xs text-slate-900 dark:text-white">
                        <option value="0">Tüm üyeler</option>
                        <?php foreach ($uyeler as $u): ?>
                            <option value="<?= (int)$u['id'] ?>" <?= $uyeFiltresi === (int)$u['id'] ? 'selected' : '' ?>><?= htmlspecialchars($u['ad']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
            <div class="flex items-center bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl p-1 shadow-sm">
                <a href="<?= $baglanti($oncekiAy) ?>" aria-label="Önceki ay" class="px-3 py-2 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-xl font-bold">&larr;</a>
                <span class="px-3 text-sm font-bold text-slate-900 dark:text-white whitespace-nowrap"><?= $ayAdi($ay) ?></span>
                <?php if ($ay < date('Y-m')): ?>
                    <a href="<?= $baglanti($sonrakiAy) ?>" aria-label="Sonraki ay" class="px-3 py-2 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-xl font-bold">&rarr;</a>
                <?php else: ?>
                    <span class="px-3 py-2 text-slate-300 dark:text-slate-700 font-bold" aria-hidden="true">&rarr;</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($hata): ?>
        <div class="p-4 bg-rose-50 dark:bg-rose-500/10 border border-rose-300 dark:border-rose-500/30 rounded-2xl text-sm text-rose-700 dark:text-rose-300"><?= $hata ?></div>
    <?php else: ?>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="space-y-6">
            <div class="p-5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm">
                <h2 class="text-xs font-bold text-slate-600 dark:text-slate-400">Bu ay ödenen</h2>
                <div class="text-2xl font-extrabold text-slate-900 dark:text-white mt-1"><?= dovizMetni($toplamlar) ?></div>
                <p class="text-xs text-slate-600 dark:text-slate-400 mt-2">
                    <?= $ayAdi($oncekiAy) ?>: <b><?= dovizMetni($oncekiToplamlar) ?></b>
                </p>
            </div>

            <?php if (!empty($kategoriler)): ?>
            <div class="p-5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm">
                <h2 class="text-base font-bold text-slate-900 dark:text-white mb-3">Kategoriler</h2>
                <div class="space-y-3">
                    <?php foreach ($kategoriler as $ad => $kt):
                        $yuzde = !empty($toplamlar['TRY']) ? round((($kt['TRY'] ?? 0) / $toplamlar['TRY']) * 100) : 0;
                    ?>
                        <div>
                            <div class="flex items-center justify-between gap-3 text-xs mb-1">
                                <span class="font-semibold text-slate-700 dark:text-slate-300"><?= htmlspecialchars($ad) ?></span>
                                <span class="font-bold text-slate-900 dark:text-white whitespace-nowrap"><?= dovizMetni($kt) ?></span>
                            </div>
                            <div class="w-full h-2 bg-slate-100 dark:bg-slate-800 rounded-full overflow-hidden">
                                <div class="h-full bg-blue-500 rounded-full" style="width: <?= $yuzde ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="lg:col-span-2 p-5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm">
            <h2 class="text-base font-bold text-slate-900 dark:text-white mb-2">Ödemeler (<?= count($odemeler) ?>)</h2>
            <?php if (empty($odemeler)): ?>
                <p class="py-8 text-center text-sm text-slate-600 dark:text-slate-400">
                    <?= $ayAdi($ay) ?> için kayıtlı ödeme yok.<br>
                    Bir aboneliği "Ödendi" işaretlediğinizde burada görünür. Eski ödemeleri aboneliğin detay sayfasından ekleyebilirsiniz.
                </p>
            <?php else:
                $odemeBasligiGoster = true;
                require __DIR__ . '/components/odeme-satirlari.php';
            endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
