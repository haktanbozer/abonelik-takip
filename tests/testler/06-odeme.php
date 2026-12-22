<?php
$sahip = yeniUye();
$izinli = yeniUye();
$yabanci = yeniUye();
$bugun = date('Y-m-d');
$vade = function ($id) { return alan($id, 'next_payment_date'); };
$odemeSayisi = function ($id) { return deger('SELECT COUNT(*) FROM payments WHERE subscription_id = ?', [$id]); };

$e = abonelik($sahip, ['title' => 'Elektrik', 'price' => '850', 'next_payment_date' => '2025-01-31', 'due_day' => 31, 'allowed_users' => [$izinli->uyeId]], 'utility');
$sahip->ajax('ortak_ekle', ['subscription_id' => $e, 'name' => 'Can', 'amount' => '100']);
$ortak = deger('SELECT MAX(id) FROM subscription_shares');
$sahip->ajax('ortak_durum', ['share_id' => $ortak, 'status' => 1]);

$b = $sahip->ajax('odeme_bilgisi', ['subscription_id' => $e]);
esit('önerilen tutar ve vade', [850, '2025-01-31'], [(int)$b['amount'], $b['due_date']]);
esit('izinli üye ayrıntıyı görür', 200, $izinli->get("abonelik-detay.php?id={$e}")->kod);
kontrol('yalnızca görme izni olan ödeme işleyemez', $izinli->ajax('odendi_isaretle', ['subscription_id' => $e])['success'] === false && $odemeSayisi($e) === '0');
foreach ([['amount' => '-5'], ['amount' => 'abc'], ['paid_at' => gun(2)], ['paid_at' => '2025-02-30'], ['receipt' => phpDosyasi()]] as $kotu) {
    kontrol('geçersiz ' . key($kotu) . ' reddedilir', $sahip->ajax('odendi_isaretle', ['subscription_id' => $e] + $kotu)['success'] === false && $odemeSayisi($e) === '0');
}

$o1 = $sahip->ajax('odendi_isaretle', ['subscription_id' => $e, 'amount' => '1.012,45', 'paid_at' => gun(-1), 'due_date' => '2025-01-31', 'receipt' => pngDosyasi('dekont.png')]);
esit('ödeme kaydı', ['amount' => '1012.45', 'expected_amount' => '850.00', 'paid_at' => gun(-1), 'due_date' => '2025-01-31', 'next_due_date' => '2025-02-28'],
    satir('SELECT amount, expected_amount, paid_at, due_date, next_due_date FROM payments WHERE id = ?', [$o1['payment_id'] ?? 0]));
esit('abonelik fiyatı değişmez', '850.00', alan($e, 'price'));
kontrol('aynı dönem iki kez ödenemez', $sahip->ajax('odendi_isaretle', ['subscription_id' => $e, 'due_date' => '2025-01-31'])['success'] === false && $odemeSayisi($e) === '1');
esit('ortak durumu geçmişe yazılır ve sıfırlanır', ['1', '0'], [deger('SELECT is_paid FROM payment_shares WHERE payment_id = ?', [$o1['payment_id']]), deger('SELECT is_paid FROM subscription_shares WHERE id = ?', [$ortak])]);
$o2 = $sahip->ajax('odendi_isaretle', ['subscription_id' => $e]);
esit('kısa aydan sonra 31 geri gelir', '2025-03-31', $vade($e));
$pay = deger('SELECT id FROM payment_shares WHERE payment_id = ?', [$o2['payment_id']]);
$izinli->ajax('odeme_ortak_durum', ['payment_share_id' => $pay, 'status' => 1]);
esit('izinli üye geçmiş payı değiştiremez', '0', deger('SELECT is_paid FROM payment_shares WHERE id = ?', [$pay]));
$sahip->ajax('odeme_ortak_durum', ['payment_share_id' => $pay, 'status' => 1]);
esit('sahibi geçmiş payı değiştirir', '1', deger('SELECT is_paid FROM payment_shares WHERE id = ?', [$pay]));

esit('dekont indirilir', pngIcerigi(), $sahip->get("belge-indir.php?odeme={$o1['payment_id']}&view=1")->govde);
esit('izinli üye dekontu görür', 200, $izinli->get("belge-indir.php?odeme={$o1['payment_id']}")->kod);
esit('yabancı dekontu göremez', 403, $yabanci->get("belge-indir.php?odeme={$o1['payment_id']}")->kod);
$y = $izinli->get("abonelik-detay.php?id={$e}");
kontrol('izinli üyede düzenleme düğmesi yok', $y->iceriyor('Ödeme geçmişi') && !$y->iceriyor('data-islem="odemeSil"'));
foreach (['odeme_duzenle', 'odeme_sil'] as $islem) {
    kontrol("izinli üye {$islem} yapamaz", $izinli->ajax($islem, ['payment_id' => $o1['payment_id'], 'amount' => '1', 'paid_at' => $bugun])['success'] === false);
}
$sahip->ajax('odeme_duzenle', ['payment_id' => $o1['payment_id'], 'amount' => '1000', 'paid_at' => $bugun]);
$y = $sahip->get('odeme-gecmisi.php');
kontrol('düzeltilen tutar geçmişte görünür', $y->iceriyor('Elektrik') && $y->iceriyor('1.000,00 ₺') && $y->iceriyor('Dekont'));
kontrol('başka üyenin geçmişi görünmez', !$yabanci->get('odeme-gecmisi.php')->iceriyor('Elektrik'));

$dekont = Ortam::$kok . '/' . deger('SELECT receipt_file FROM payments WHERE id = ?', [$o1['payment_id']]);
$sahip->ajax('odeme_sil', ['payment_id' => $o1['payment_id']]);
kontrol('eski ödeme silinince vade değişmez, dekont silinir', $vade($e) === '2025-03-31' && !file_exists($dekont));
$sahip->ajax('odeme_sil', ['payment_id' => $o2['payment_id']]);
esit('son ödeme geri alınınca vade ve ortak durumu döner', ['2025-02-28', '1'], [$vade($e), deger('SELECT is_paid FROM subscription_shares WHERE id = ?', [$ortak])]);
$sahip->ajax('odeme_ekle', ['subscription_id' => $e, 'amount' => '700', 'paid_at' => '2024-12-05']);
kontrol('geçmiş ödeme vadeyi değiştirmez', $vade($e) === '2025-02-28' && $sahip->get('odeme-gecmisi.php?ay=2024-12')->iceriyor('700,00 ₺'));

$o3 = $sahip->ajax('odendi_isaretle', ['subscription_id' => $e]);
$sahip->ajax('sil_abonelik', ['id' => $e]);
kontrol('abonelik silinse de geçmiş kalır', $sahip->get('odeme-gecmisi.php')->iceriyor('(abonelik silindi)'));
kontrol('silinmiş aboneliğin ödemesi silinebilir', $sahip->ajax('odeme_sil', ['payment_id' => $o3['payment_id']])['success']);

// Vade hesabı
foreach ([
    ['her ay', 'monthly', '2027-12-31', '2028-01-31'], ['3 ayda bir', 'quarterly', '2027-11-30', '2028-02-29'],
    ['6 ayda bir', 'semi_annual', '2027-08-31', '2028-02-29'], ['yılda bir', 'annual', '2028-02-29', '2029-02-28'], ['tek seferlik', 'one_time', '2027-01-10', null],
] as $v) {
    $id = abonelik($sahip, ['billing_cycle' => $v[1], 'next_payment_date' => $v[2]]);
    $o = $sahip->ajax('odendi_isaretle', ['subscription_id' => $id]);
    esit("sonraki vade: {$v[0]}", $v[3], $vade($id));
    $sahip->ajax('odeme_sil', ['payment_id' => $o['payment_id']]);
    esit("geri alma: {$v[0]}", [$v[2], $v[1]], [$vade($id), alan($id, 'billing_cycle')]);
}
$bes = abonelik($sahip, ['next_payment_date' => '2027-01-03', 'bes_company' => 'B'], 'bes');
$sahip->ajax('odendi_isaretle', ['subscription_id' => $bes]);
esit('BES çekim günü boşsa ödeme günü korunur', '2027-02-03', $vade($bes));
$p = abonelik($sahip, ['price' => '1200', 'ins_payment_type' => 'installment', 'ins_installment_count' => 12, 'ins_start_date' => gun(-40), 'ins_end_date' => gun(300)], 'insurance');
$o = $sahip->ajax('odendi_isaretle', ['subscription_id' => $p]);
esit('taksitli poliçede taksit kaydedilir', '100.00', deger('SELECT amount FROM payments WHERE id = ?', [$o['payment_id'] ?? 0]));
