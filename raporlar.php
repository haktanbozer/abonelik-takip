<?php
$pageTitle = "Harcama Raporları - Abonelik Takip";
require_once __DIR__ . '/db.php';
girisKontrol();
require_once __DIR__ . '/odeme.php';
require_once __DIR__ . '/components/grafik.php';

$userId = (int)$_SESSION['user_id'];
$isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
$uyeFiltresi = $isAdmin ? (int)($_GET['uye'] ?? 0) : 0;
$kimin = $isAdmin ? $uyeFiltresi : $userId; // 0: tüm üyeler
$odemeKosulu = $kimin > 0 ? ' AND p.payer_user_id = ?' : '';
$abonelikKosulu = "s.status = 'active'" . ($kimin > 0 ? ' AND COALESCE(s.payer_user_id, s.user_id) = ?' : '');
$kiminParam = $kimin > 0 ? [$kimin] : [];

$ayIsimleri = [1 => 'Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
$ayAdi = function ($ay) use ($ayIsimleri) {
    return $ayIsimleri[(int)substr($ay, 5)] . ' ' . substr($ay, 0, 4);
};
$ayKisa = function ($ay) use ($ayIsimleri) {
    return mb_substr($ayIsimleri[(int)substr($ay, 5)], 0, 3, 'UTF-8');
};
$ayEkle = function ($ay, $n) {
    return date('Y-m', strtotime("{$n} months", strtotime($ay . '-01')));
};
$aySirasi = function ($ilk) use ($ayEkle) {
    $aylar = [];
    for ($i = 0; $i < 12; $i++) {
        $aylar[] = $ayEkle($ilk, $i);
    }
    return $aylar;
};

$buAy = date('Y-m');
$yil = is_string($_GET['donem'] ?? null) && preg_match('/^20\d\d$/', $_GET['donem']) ? $_GET['donem'] : '';
$aylar = $aySirasi($yil !== '' ? $yil . '-01' : $ayEkle($buAy, -11));
$donemAdi = $yil !== '' ? $yil : 'Son 12 ay';

$hata = '';
$birim = 'TRY';
$birimler = ['TRY'];
$yillar = [];
$uyeler = [];
$buYil = array_fill_keys($aylar, 0.0);
$gecenYil = array_fill_keys($aylar, 0.0);
$kategoriler = [];
$kisiler = [];
$olaganDisi = [];
$ongoru = [];
$kapananlar = [];
$bekleyenler = [];

try {
    // Filtre seçenekleri: yalnızca verisi olan yıllar ve para birimleri
    $stmt = $pdo->prepare("SELECT DISTINCT YEAR(p.paid_at) FROM payments p WHERE 1 = 1 {$odemeKosulu} ORDER BY 1 DESC");
    $stmt->execute($kiminParam);
    $yillar = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $pdo->prepare("
        SELECT p.currency FROM payments p WHERE 1 = 1 {$odemeKosulu}
        UNION SELECT s.currency FROM subscriptions s WHERE {$abonelikKosulu}
    ");
    $stmt->execute(array_merge($kiminParam, $kiminParam));
    $bulunan = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if ($bulunan) {
        $birimler = array_values(array_intersect(['TRY', 'USD', 'EUR', 'GBP'], $bulunan)) ?: $bulunan;
    }
    $birim = in_array($_GET['birim'] ?? '', $birimler, true) ? $_GET['birim'] : $birimler[0];

    if ($isAdmin) {
        $uyeler = $pdo->query("SELECT id, COALESCE(NULLIF(full_name, ''), username) as ad FROM users ORDER BY ad ASC")->fetchAll();
    }

    // Seçili dönem ve bir önceki yılın aynı ayları
    $stmt = $pdo->prepare("
        SELECT DATE_FORMAT(p.paid_at, '%Y-%m') as ay, SUM(p.amount) as toplam
        FROM payments p
        WHERE p.currency = ? AND p.paid_at >= ? AND p.paid_at < ? {$odemeKosulu}
        GROUP BY ay
    ");
    $stmt->execute(array_merge([$birim, $ayEkle($aylar[0], -12) . '-01', $ayEkle($aylar[11], 1) . '-01'], $kiminParam));
    foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $ay => $toplam) {
        if (isset($buYil[$ay])) {
            $buYil[$ay] = (float)$toplam;
        } else {
            $gecenYil[$ayEkle($ay, 12)] = (float)$toplam; // sütunlar aynı ay hizasında dursun
        }
    }

    $dagilim = function ($alan) use ($pdo, $birim, $aylar, $ayEkle, $odemeKosulu, $kiminParam) {
        $stmt = $pdo->prepare("
            SELECT {$alan} as ad, SUM(p.amount) as toplam
            FROM payments p LEFT JOIN users u ON u.id = p.payer_user_id
            WHERE p.currency = ? AND p.paid_at >= ? AND p.paid_at < ? {$odemeKosulu}
            GROUP BY ad
        ");
        $stmt->execute(array_merge([$birim, $aylar[0] . '-01', $ayEkle($aylar[11], 1) . '-01'], $kiminParam));
        return array_map('floatval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    };
    $kategoriler = $dagilim("COALESCE(NULLIF(p.category_name, ''), 'Kategorisiz')");
    if ($isAdmin && $uyeFiltresi === 0) {
        $kisiler = $dagilim("COALESCE(NULLIF(u.full_name, ''), u.username, 'Bilinmiyor')");
    }

    // Bu ay: vadesi bu ayda olup ödenenler ve hâlâ bekleyenler (önceki aylardan kalanlar dahil)
    $aySonu = date('Y-m-t');
    $stmt = $pdo->prepare("
        SELECT p.subscription_id, p.title, p.amount, COALESCE(p.expected_amount, p.amount) as beklenen
        FROM payments p
        WHERE p.closes_period = 1 AND p.currency = ? AND p.due_date BETWEEN ? AND ? {$odemeKosulu}
        ORDER BY ABS(p.amount - COALESCE(p.expected_amount, p.amount)) DESC
    ");
    $stmt->execute(array_merge([$birim, $buAy . '-01', $aySonu], $kiminParam));
    $kapananlar = $stmt->fetchAll();

    $abonelikler = odemeAbonelikleri($abonelikKosulu . ' AND s.currency = ? AND s.next_payment_date IS NOT NULL', array_merge($kiminParam, [$birim]));
    $bekleyenler = array_filter($abonelikler, function ($s) use ($aySonu) {
        return $s['next_payment_date'] <= $aySonu;
    });

    // Önümüzdeki 12 tam ay
    $ongoru = beklenenOdemeler($abonelikler, $aySirasi($ayEkle($buAy, 1)));

    // Olağan dışı faturalar: son 90 günün ödemeleri, kendi geçmişiyle karşılaştırılır
    $stmt = $pdo->prepare("
        SELECT p.subscription_id, p.title, p.amount, p.paid_at
        FROM payments p JOIN subscriptions s ON s.id = p.subscription_id
        WHERE p.currency = ? {$odemeKosulu}
          AND EXISTS (SELECT 1 FROM payments y WHERE y.subscription_id = p.subscription_id AND y.paid_at >= ?)
        ORDER BY p.subscription_id, p.paid_at DESC, p.id DESC
    ");
    $sinir = date('Y-m-d', strtotime('-90 days'));
    $stmt->execute(array_merge([$birim], $kiminParam, [$sinir]));
    $gruplar = [];
    foreach ($stmt->fetchAll() as $o) {
        $gruplar[$o['subscription_id']][] = $o;
    }
    foreach ($gruplar as $grup) {
        foreach ($grup as $i => $o) {
            if ($o['paid_at'] < $sinir) {
                break;
            }
            $fark = olaganDisiFark((float)$o['amount'], array_column(array_slice($grup, $i + 1, 6), 'amount'));
            if ($fark) {
                $olaganDisi[] = $o + $fark;
            }
        }
    }
    usort($olaganDisi, function ($a, $b) {
        return strcmp($b['paid_at'], $a['paid_at']);
    });
} catch (Exception $e) {
    sistemLogla("Rapor hatası: " . $e->getMessage(), 'ERROR');
    $hata = 'Raporlar yüklenemedi. Lütfen tekrar deneyin.';
}

$toplam = array_sum($buYil);
// Ortalama tamamlanan aylardan alınır; ilk ödemeden önceki boş aylar ve bitmemiş ay ortalamayı düşürmesin
$sayilanAylar = array_filter($aylar, function ($ay) use ($buAy) { return $ay < $buAy; });
while ($sayilanAylar && $buYil[reset($sayilanAylar)] == 0) {
    array_shift($sayilanAylar);
}
$ortalama = $sayilanAylar ? array_sum(array_intersect_key($buYil, array_flip($sayilanAylar))) / count($sayilanAylar) : null;

// Yıl karşılaştırması adil olsun: bitmemiş ay ve önceki yılda kaydın henüz başlamadığı aylar sayılmaz
$karsilastirilan = array_filter($aylar, function ($ay) use ($buAy) { return $ay < $buAy; });
while ($karsilastirilan && $gecenYil[reset($karsilastirilan)] == 0) {
    array_shift($karsilastirilan);
}
$gecenVar = !empty($karsilastirilan);
$gecenToplam = array_sum(array_intersect_key($gecenYil, array_flip($karsilastirilan)));
$ayniToplam = array_sum(array_intersect_key($buYil, array_flip($karsilastirilan)));
$degisim = $gecenVar ? (int)round(($ayniToplam - $gecenToplam) / $gecenToplam * 100) : null;

$odenenBeklenen = array_sum(array_column($kapananlar, 'beklenen'));
$odenen = array_sum(array_column($kapananlar, 'amount'));
$kalan = array_sum(array_column($bekleyenler, 'tutar'));
$sapma = $odenen - $odenenBeklenen;
$sapanlar = array_filter($kapananlar, function ($k) { return abs($k['amount'] - $k['beklenen']) >= 0.01; });

$kart = 'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm p-5';
$baslik = 'text-base font-bold text-slate-900 dark:text-white';
$aciklama = 'text-xs text-slate-600 dark:text-slate-400 mt-0.5 mb-4';
$secim = 'p-2.5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl text-sm text-slate-900 dark:text-white';
require_once __DIR__ . '/header.php';
?>

<div class="space-y-6">
    <?php require __DIR__ . '/components/odeme-sekmeleri.php'; ?>

    <div>
        <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Harcama Raporları</h1>
        <p class="text-xs sm:text-sm text-slate-600 dark:text-slate-400 mt-1">Kaydedilen ödemelerden hesaplanır.</p>
    </div>

    <form method="GET" class="flex flex-wrap items-center gap-2">
        <select name="donem" data-otomatik-gonder aria-label="Dönem" class="<?= $secim ?>">
            <option value="">Son 12 ay</option>
            <?php foreach ($yillar as $y): ?>
                <option value="<?= (int)$y ?>" <?= $yil === (string)$y ? 'selected' : '' ?>><?= (int)$y ?></option>
            <?php endforeach; ?>
        </select>
        <?php if (count($birimler) > 1): ?>
            <select name="birim" data-otomatik-gonder aria-label="Para birimi" class="<?= $secim ?>">
                <?php foreach ($birimler as $b): ?>
                    <option value="<?= htmlspecialchars($b) ?>" <?= $birim === $b ? 'selected' : '' ?>><?= htmlspecialchars($b) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
        <?php if (count($uyeler) > 1): ?>
            <select name="uye" data-otomatik-gonder aria-label="Üye" class="<?= $secim ?>">
                <option value="0">Tüm üyeler</option>
                <?php foreach ($uyeler as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= $uyeFiltresi === (int)$u['id'] ? 'selected' : '' ?>><?= htmlspecialchars($u['ad']) ?></option>
                <?php endforeach; ?>
            </select>
        <?php endif; ?>
    </form>

    <?php if ($hata): ?>
        <div class="p-4 bg-rose-50 dark:bg-rose-500/10 border border-rose-300 dark:border-rose-500/30 rounded-2xl text-sm text-rose-700 dark:text-rose-300"><?= $hata ?></div>
    <?php else: ?>

    <?php if ($toplam <= 0): ?>
        <div class="<?= $kart ?> text-center py-10">
            <h2 class="<?= $baslik ?>"><?= $donemAdi ?> için kayıtlı ödeme yok</h2>
            <p class="text-sm text-slate-600 dark:text-slate-400 mt-2">Ödemeleri "Ödendi" işaretledikçe grafikler dolar. Eski ödemeleri aboneliğin detay sayfasından ekleyebilirsiniz.</p>
        </div>
    <?php else: ?>
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="<?= $kart ?>">
            <h2 class="text-xs text-slate-600 dark:text-slate-400"><?= $donemAdi ?> toplamı</h2>
            <div class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= paraFormat($toplam, $birim) ?></div>
        </div>
        <div class="<?= $kart ?>">
            <h2 class="text-xs text-slate-600 dark:text-slate-400">Aylık ortalama</h2>
            <?php if ($ortalama !== null): ?>
                <div class="text-2xl font-bold text-slate-900 dark:text-white mt-1"><?= paraFormat($ortalama, $birim) ?></div>
                <p class="text-xs text-slate-600 dark:text-slate-400 mt-1">Tamamlanan <?= count($sayilanAylar) ?> aya göre</p>
            <?php else: ?>
                <p class="text-sm text-slate-600 dark:text-slate-400 mt-2">Bu ay bitince hesaplanır.</p>
            <?php endif; ?>
        </div>
        <div class="<?= $kart ?>">
            <h2 class="text-xs text-slate-600 dark:text-slate-400">Bir yıl öncesine göre</h2>
            <?php if ($gecenVar): ?>
                <div class="text-2xl font-bold mt-1 <?= $degisim > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300' ?>">
                    <?= $degisim === 0 ? 'Değişmedi' : ($degisim > 0 ? '▲ %' . $degisim . ' arttı' : '▼ %' . abs($degisim) . ' azaldı') ?>
                </div>
                <p class="text-xs text-slate-600 dark:text-slate-400 mt-1">Tamamlanan <?= count($karsilastirilan) ?> ay: <?= paraFormat($gecenToplam, $birim) ?> → <?= paraFormat($ayniToplam, $birim) ?></p>
            <?php else: ?>
                <p class="text-sm text-slate-600 dark:text-slate-400 mt-2">Karşılaştırılacak kayıt yok.</p>
            <?php endif; ?>
        </div>
    </div>

    <div class="<?= $kart ?>">
        <h2 class="<?= $baslik ?>">Aylık ödemeler</h2>
        <p class="<?= $aciklama ?>"><?= $donemAdi ?>, <?= htmlspecialchars($birim) ?></p>
        <?php
        $sutunlar = [];
        foreach ($aylar as $ay) {
            $sutunlar[] = ['kisa' => $ayKisa($ay), 'uzun' => $ayAdi($ay), 'degerler' => $gecenVar ? [$gecenYil[$ay], $buYil[$ay]] : [$buYil[$ay]]];
        }
        $seriler = [['ad' => $donemAdi, 'renk' => 'viz-1']];
        if ($gecenVar) {
            array_unshift($seriler, ['ad' => 'Bir yıl önce', 'renk' => 'viz-soluk']);
        }
        echo sutunGrafik($sutunlar, $seriler, $birim);
        ?>
    </div>

    <div class="grid grid-cols-1 <?= count($kisiler) > 1 ? 'lg:grid-cols-2' : '' ?> gap-6">
        <div class="<?= $kart ?>">
            <h2 class="<?= $baslik ?>">Kategorilere göre</h2>
            <p class="<?= $aciklama ?>"><?= $donemAdi ?></p>
            <?= yatayCubuklar($kategoriler, $birim) ?>
        </div>
        <?php if (count($kisiler) > 1): ?>
        <div class="<?= $kart ?>">
            <h2 class="<?= $baslik ?>">Ödeyen kişiye göre</h2>
            <p class="<?= $aciklama ?>"><?= $donemAdi ?></p>
            <?= yatayCubuklar($kisiler, $birim) ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="<?= $kart ?>">
            <h2 class="<?= $baslik ?>">Bu ay beklenen ve ödenen</h2>
            <p class="<?= $aciklama ?>"><?= $ayAdi($buAy) ?> vadeli ödemeler<?= $kalan > 0 ? '; kalan tutara gecikenler dahildir' : '' ?></p>
            <dl class="text-sm divide-y divide-slate-100 dark:divide-slate-800">
                <?php foreach (['Beklenen' => $odenenBeklenen + $kalan, 'Ödenen' => $odenen, 'Kalan (' . count($bekleyenler) . ' ödeme)' => $kalan] as $ad => $t): ?>
                    <div class="flex justify-between gap-3 py-2">
                        <dt class="text-slate-600 dark:text-slate-400"><?= $ad ?></dt>
                        <dd class="font-bold text-slate-900 dark:text-white tabular-nums"><?= paraFormat($t, $birim) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
            <?php if ($sapanlar): ?>
                <p class="text-sm mt-3 text-slate-700 dark:text-slate-300">Ödenen faturalar beklenenden <b><?= paraFormat(abs($sapma), $birim) ?> <?= $sapma >= 0 ? 'fazla' : 'az' ?></b> geldi:</p>
                <ul class="mt-2 text-xs text-slate-700 dark:text-slate-300 space-y-1">
                    <?php foreach (array_slice($sapanlar, 0, 5) as $k): ?>
                        <li class="flex justify-between gap-3">
                            <span><?= htmlspecialchars($k['title']) ?></span>
                            <span class="whitespace-nowrap tabular-nums"><?= paraFormat($k['beklenen'], $birim) ?> → <b><?= paraFormat($k['amount'], $birim) ?></b></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>

        <div class="<?= $kart ?>">
            <h2 class="<?= $baslik ?>">Olağan dışı faturalar</h2>
            <p class="<?= $aciklama ?>">Son 90 günde, önceki ödemelerinin ortalamasından en az %<?= OLAGAN_DISI_YUZDE ?> farklı gelenler</p>
            <?php if (!$olaganDisi): ?>
                <p class="text-sm text-slate-600 dark:text-slate-400">Olağan dışı bir fatura yok. Karşılaştırma için bir aboneliğin en az 4 kayıtlı ödemesi olmalı.</p>
            <?php else: ?>
                <ul class="divide-y divide-slate-100 dark:divide-slate-800">
                    <?php foreach (array_slice($olaganDisi, 0, 6) as $o): ?>
                        <li class="py-2.5 flex items-center justify-between gap-3 text-sm">
                            <a href="abonelik-detay.php?id=<?= (int)$o['subscription_id'] ?>" class="min-w-0">
                                <span class="block font-bold text-slate-900 dark:text-white"><?= htmlspecialchars($o['title']) ?></span>
                                <span class="block text-xs text-slate-600 dark:text-slate-400"><?= tarihFormat($o['paid_at']) ?> &bull; ortalaması <?= paraFormat($o['ortalama'], $birim) ?></span>
                            </a>
                            <span class="text-right whitespace-nowrap">
                                <b class="block text-slate-900 dark:text-white"><?= paraFormat($o['amount'], $birim) ?></b>
                                <span class="text-xs font-bold <?= $o['yuzde'] > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300' ?>"><?= $o['yuzde'] > 0 ? '▲ %' . $o['yuzde'] . ' yüksek' : '▼ %' . abs($o['yuzde']) . ' düşük' ?></span>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <?php
    $ongoruToplam = array_map(function ($l) { return array_sum(array_column($l, 'tutar')); }, $ongoru);
    if (array_sum($ongoruToplam) > 0):
        $enPahali = array_search(max($ongoruToplam), $ongoruToplam, true);
        $buyukKalem = $ongoru[$enPahali];
        usort($buyukKalem, function ($a, $b) { return $b['tutar'] <=> $a['tutar']; });
        $sutunlar = [];
        foreach ($ongoruToplam as $ay => $t) {
            $sutunlar[] = ['kisa' => $ayKisa($ay), 'uzun' => $ayAdi($ay), 'degerler' => [$t]];
        }
    ?>
    <div class="<?= $kart ?>">
        <h2 class="<?= $baslik ?>">Önümüzdeki 12 ay</h2>
        <p class="<?= $aciklama ?>">
            Aktif aboneliklerin bugünkü tutarlarıyla beklenen toplam: <b><?= paraFormat(array_sum($ongoruToplam), $birim) ?></b>.
            En yüksek ay <?= $ayAdi($enPahali) ?>; en büyük kalemi <?= htmlspecialchars($buyukKalem[0]['title']) ?> (<?= paraFormat($buyukKalem[0]['tutar'], $birim) ?>).
        </p>
        <?= sutunGrafik($sutunlar, [['ad' => 'Beklenen', 'renk' => 'viz-1']], $birim) ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
