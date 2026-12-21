<?php
/**
 * Ödeme geçmişi satırları. Beklenen: $odemeler (odemeOrtaklariniEkle ile), her satırda 'duzenlenebilir';
 * $odemeBasligiGoster true ise abonelik adı da yazılır.
 */
if (!isset($odemeler)) {
    http_response_code(403);
    die('Doğrudan erişim engellendi.');
}
?>
<div class="divide-y divide-slate-100 dark:divide-slate-800">
    <?php foreach ($odemeler as $o): ?>
        <div class="py-3">
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <div class="min-w-0">
                    <?php if (!empty($odemeBasligiGoster)): ?>
                        <?php if (!empty($o['subscription_id'])): ?>
                            <a href="abonelik-detay.php?id=<?= (int)$o['subscription_id'] ?>" class="text-sm font-bold text-slate-900 dark:text-white hover:text-blue-600 dark:hover:text-blue-400"><?= htmlspecialchars($o['title']) ?></a>
                        <?php else: ?>
                            <span class="text-sm font-bold text-slate-900 dark:text-white"><?= htmlspecialchars($o['title']) ?></span>
                            <span class="text-xs text-slate-600 dark:text-slate-400">(abonelik silindi)</span>
                        <?php endif; ?>
                    <?php endif; ?>
                    <div class="text-xs text-slate-600 dark:text-slate-400">
                        <span class="font-semibold text-slate-800 dark:text-slate-200"><?= tarihFormat($o['paid_at']) ?></span>
                        <?php if (!empty($o['due_date'])): ?>&bull; Vadesi <?= tarihFormat($o['due_date']) ?><?php endif; ?>
                        <?php if (!empty($o['payer_name'])): ?>&bull; <?= htmlspecialchars($o['payer_name']) ?><?php endif; ?>
                        <?php if (!empty($o['payment_source'])): ?>&bull; <?= htmlspecialchars($o['payment_source']) ?><?php endif; ?>
                        <?php if (!empty($o['receipt_file'])): ?>
                            &bull; <a href="belge-indir.php?odeme=<?= (int)$o['id'] ?>&view=1" target="_blank" rel="noopener" class="font-bold text-blue-600 dark:text-blue-400 hover:underline">Dekont</a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="flex items-center gap-2 ml-auto">
                    <span class="text-sm font-bold text-slate-900 dark:text-white whitespace-nowrap"><?= paraFormat($o['amount'], $o['currency']) ?></span>
                    <?php if ($o['duzenlenebilir']): ?>
                        <button type="button" <?= jsIslem('odemeDuzenle', [(int)$o['id'], (float)$o['amount'], $o['paid_at'], $o['currency']]) ?> class="px-2.5 py-1.5 bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 rounded-lg text-xs font-bold transition">Düzelt</button>
                        <button type="button" <?= jsIslem('odemeSil', [(int)$o['id']]) ?> class="px-2.5 py-1.5 bg-rose-50 dark:bg-rose-500/10 hover:bg-rose-100 dark:hover:bg-rose-500/20 text-rose-700 dark:text-rose-300 rounded-lg text-xs font-bold transition">Sil</button>
                    <?php endif; ?>
                </div>
            </div>
            <?php if (!empty($o['ortaklar'])): ?>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <?php foreach ($o['ortaklar'] as $pay): ?>
                        <button type="button" <?= $o['duzenlenebilir'] ? jsIslem('odemeOrtakDurum', [(int)$pay['id'], $pay['is_paid'] ? 0 : 1]) : 'disabled' ?>
                            class="px-2.5 py-1.5 rounded-lg text-xs font-semibold border <?= $pay['is_paid'] ? 'bg-emerald-50 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30' : 'bg-rose-50 dark:bg-rose-500/20 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30' ?>">
                            <?= htmlspecialchars($pay['person_name']) ?>: <?= paraFormat($pay['amount'], $o['currency']) ?> <?= $pay['is_paid'] ? '✓ ödedi' : '✗ bekliyor' ?>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>
