<?php
/** Raporlardaki grafikler. Renkler src/input.css içindeki .viz-* sınıflarından gelir. */
if (!isset($pdo)) {
    http_response_code(403);
    die('Doğrudan erişim engellendi.');
}

/** Eksen için yuvarlak adım: en fazla 4 aralık */
function grafikAdimi($enBuyuk) {
    if ($enBuyuk <= 0) {
        return 1;
    }
    $ham = $enBuyuk / 4;
    $us = pow(10, floor(log10($ham)));
    foreach ([1, 2, 2.5, 5, 10] as $k) {
        if ($ham <= $k * $us) {
            return $k * $us;
        }
    }
    return 10 * $us;
}

function eksenSayisi($deger, $enBuyuk) {
    if ($enBuyuk >= 10000) {
        return $deger == 0 ? '0' : rtrim(rtrim(number_format($deger / 1000, 1, ',', '.'), '0'), ',') . ' bin';
    }
    return number_format($deger, ($enBuyuk < 4) ? 1 : 0, ',', '.');
}

/**
 * Sütun grafiği ve altında aynı verinin tablosu.
 * @param array $sutunlar [['kisa' => 'Oca', 'uzun' => 'Ocak 2026', 'degerler' => [..seri sırasıyla..]], ...]
 * @param array $seriler [['ad' => .., 'renk' => 'viz-1'], ...]
 */
function sutunGrafik(array $sutunlar, array $seriler, $birim) {
    $enBuyuk = 0;
    foreach ($sutunlar as $s) {
        $enBuyuk = max($enBuyuk, max($s['degerler']));
    }
    $adim = grafikAdimi($enBuyuk);
    $tavan = max($adim, ceil($enBuyuk / $adim) * $adim);
    $etiketlendi = false;
    ob_start();
    ?>
    <?php if (count($seriler) > 1): ?>
        <div class="flex flex-wrap gap-4 mb-3 text-xs text-slate-600 dark:text-slate-400">
            <?php foreach (array_reverse($seriler) as $seri): ?>
                <span class="inline-flex items-center gap-2"><span class="w-3 h-3 rounded-sm <?= $seri['renk'] ?>"></span><?= htmlspecialchars($seri['ad']) ?></span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <div class="flex gap-2 pt-5">
        <div class="relative w-11 h-48 flex-shrink-0 text-xs text-slate-600 dark:text-slate-400 tabular-nums" aria-hidden="true">
            <?php for ($t = 0; $t <= $tavan + $adim / 2; $t += $adim): ?>
                <span class="absolute right-0 translate-y-1/2 whitespace-nowrap" style="bottom: <?= round($t / $tavan * 100, 2) ?>%"><?= eksenSayisi($t, $tavan) ?></span>
            <?php endfor; ?>
        </div>
        <div class="min-w-0 flex-1">
            <div class="relative h-48">
                <?php for ($t = 0; $t <= $tavan + $adim / 2; $t += $adim): ?>
                    <div class="absolute inset-x-0 h-px <?= $t == 0 ? 'bg-slate-400 dark:bg-slate-600' : 'bg-slate-200 dark:bg-slate-800' ?>" style="bottom: <?= round($t / $tavan * 100, 2) ?>%"></div>
                <?php endfor; ?>
                <div class="absolute inset-0 flex">
                    <?php foreach ($sutunlar as $s):
                        $satirlar = [];
                        foreach (array_reverse($seriler, true) as $i => $seri) {
                            $satirlar[] = [$seri['renk'], $seri['ad'], paraFormat($s['degerler'][$i], $birim)];
                        }
                        $okunus = $s['uzun'] . ': ' . implode(', ', array_map(function ($x) { return $x[1] . ' ' . $x[2]; }, $satirlar));
                    ?>
                        <div tabindex="0" role="img" aria-label="<?= htmlspecialchars($okunus) ?>"
                            data-ipucu="<?= htmlspecialchars(json_encode(['baslik' => $s['uzun'], 'satirlar' => $satirlar], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
                            class="flex-1 min-w-0 h-full px-0.5 flex items-end justify-center gap-0.5 rounded-lg hover:bg-slate-500/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">
                            <?php foreach ($seriler as $i => $seri):
                                $d = $s['degerler'][$i];
                                $enYuksekMi = !$etiketlendi && $i === count($seriler) - 1 && $d > 0 && $d >= max(array_column(array_column($sutunlar, 'degerler'), $i));
                                $etiketlendi = $etiketlendi || $enYuksekMi;
                            ?>
                                <div class="relative w-full <?= count($seriler) > 1 ? 'max-w-[14px]' : 'max-w-[24px]' ?> rounded-t <?= $seri['renk'] ?>" style="height: <?= $d > 0 ? max(1, round($d / $tavan * 100, 2)) : 0 ?>%">
                                    <?php if ($enYuksekMi): ?>
                                        <span class="absolute bottom-full left-1/2 -translate-x-1/2 mb-0.5 text-xs font-bold text-slate-900 dark:text-white whitespace-nowrap"><?= number_format($d, 0, ',', '.') ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="flex mt-1.5 text-xs text-slate-600 dark:text-slate-400" aria-hidden="true">
                <?php foreach ($sutunlar as $i => $s): // dar ekranda ay adları birer atlanır ?>
                    <span class="flex-1 min-w-0 flex justify-center"><span class="<?= $i % 2 === 0 ? 'hidden sm:inline' : '' ?> whitespace-nowrap"><?= $s['kisa'] ?></span></span>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <details class="mt-4 text-xs">
        <summary class="cursor-pointer font-bold text-blue-700 dark:text-blue-300 py-1">Tablo olarak göster</summary>
        <table class="w-full mt-2 text-slate-700 dark:text-slate-300">
            <thead><tr class="border-b border-slate-200 dark:border-slate-800">
                <th class="py-2 text-left">Ay</th>
                <?php foreach (array_reverse($seriler) as $seri): ?><th class="py-2 text-right"><?= htmlspecialchars($seri['ad']) ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php foreach ($sutunlar as $s): ?>
                    <tr class="border-b border-slate-100 dark:border-slate-800/60">
                        <td class="py-1.5"><?= $s['uzun'] ?></td>
                        <?php foreach (array_reverse($s['degerler']) as $d): ?><td class="py-1.5 text-right tabular-nums"><?= paraFormat($d, $birim) ?></td><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </details>
    <?php
    return ob_get_clean();
}

/** Büyükten küçüğe yatay çubuklar; 7'den fazlası "Diğer" altında toplanır. $veri: [ad => tutar] */
function yatayCubuklar(array $veri, $birim) {
    arsort($veri);
    if (count($veri) > 8) {
        $kalan = array_sum(array_slice($veri, 7, null, true));
        $veri = array_slice($veri, 0, 7, true);
        $veri['Diğerleri'] = $kalan;
    }
    $enBuyuk = $veri ? max($veri) : 0;
    $toplam = array_sum($veri);
    $html = '<div class="space-y-3">';
    foreach ($veri as $ad => $tutar) {
        $pay = $toplam > 0 ? round($tutar / $toplam * 100) : 0;
        $ipucu = json_encode(['baslik' => (string)$ad, 'satirlar' => [['viz-1', "payı %{$pay}", paraFormat($tutar, $birim)]]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $html .= '<div tabindex="0" role="img" aria-label="' . htmlspecialchars("{$ad}: " . paraFormat($tutar, $birim) . ", payı %{$pay}") . '" data-ipucu="' . htmlspecialchars($ipucu, ENT_QUOTES, 'UTF-8') . '" class="rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">'
            . '<div class="flex justify-between gap-3 text-xs mb-1"><span class="text-slate-700 dark:text-slate-300">' . htmlspecialchars((string)$ad) . '</span>'
            . '<b class="text-slate-900 dark:text-white whitespace-nowrap tabular-nums">' . paraFormat($tutar, $birim) . '</b></div>'
            . '<div class="h-2.5"><div class="viz-1 h-full rounded-r" style="width: ' . ($enBuyuk > 0 ? max(0.5, round($tutar / $enBuyuk * 100, 2)) : 0) . '%"></div></div></div>';
    }
    return $html . '</div>';
}
