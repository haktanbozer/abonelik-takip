<?php
$uye = yeniUye();
$diger = yeniUye();

foreach (['1.250,50' => '1250.50', '1.250' => '1250.00', '1250.5' => '1250.50', '99,9' => '99.90', '0' => '0.00'] as $yazilan => $beklenen) {
    esit("tutar {$yazilan}", $beklenen, alan(abonelik($uye, ['price' => (string)$yazilan]), 'price'));
}
$adet = deger('SELECT COUNT(*) FROM subscriptions');
foreach (['abc', '-5', '', '1,2,3'] as $kotu) {
    $y = abonelikIstegi($uye, ['title' => 'Korunan ad', 'price' => $kotu, 'notes' => 'korunan not']);
    kontrol("geçersiz tutar \"{$kotu}\" reddedilir, girilenler korunur", deger('SELECT COUNT(*) FROM subscriptions') === $adet
        && $y->iceriyor('value="Korunan ad"') && $y->iceriyor('korunan not'));
}

$y = abonelikIstegi($uye, ['yeni_ekle' => 1]);
esit('kaydet ve yeni ekle', 'abonelik-ekle.php?eklendi=' . deger('SELECT MAX(id) FROM subscriptions'), $y->baslik('Location'));

foreach (['digital', 'utility', 'telecom', 'insurance', 'bes', 'vehicle', 'general'] as $tur) {
    $id = abonelik($uye, [], $tur);
    esit("yalnızca temel alanlarla {$tur}", 302, duzenle($uye, $id, [])->kod);
}

// Düzenleme kayıtlı bilgiyi kaybetmez
$id = abonelik($uye, ['installation_no' => 'T-9', 'cashback_amount' => '12,50', 'document' => pngDosyasi()], 'utility');
$form = $uye->get("abonelik-duzenle.php?id={$id}");
kontrol('düzenleme formu kayıtlı değerlerle gelir', $form->iceriyor('value="T-9"') && $form->iceriyor('value="12,50"') && $form->iceriyor('value="100,00"'));
$belge = alan($id, 'attachment_file');
duzenle($uye, $id, ['title' => 'Yeni ad', 'price' => '120', 'installation_no' => 'T-9']);
esit('düzenleme kaydedilir, belge kalır', ['Yeni ad', '120.00', $belge], [alan($id, 'title'), alan($id, 'price'), alan($id, 'attachment_file')]);
esit('fiyat değişimi geçmişe yazılır', '1', deger('SELECT COUNT(*) FROM subscription_price_history WHERE subscription_id = ?', [$id]));
duzenle($uye, $id, ['remove_document' => 1]);
kontrol('belge kaldırılınca dosya silinir', alan($id, 'attachment_file') === null && !file_exists(Ortam::$kok . '/' . $belge));

duzenle($uye, $id, ['status' => 'canceled']);
esit('iptal edildi seçilebilir', 'canceled', alan($id, 'status'));
kontrol('iptal durumu formda seçili gelir', $uye->get("abonelik-duzenle.php?id={$id}")->iceriyor('value="canceled" selected'));
duzenle($uye, $id, ['currency' => 'XX<', 'billing_cycle' => 'zz', 'payer_user_id' => 999999]);
esit('geçersiz seçimler varsayılana döner', ['TRY', 'monthly', (string)$uye->uyeId], [alan($id, 'currency'), alan($id, 'billing_cycle'), alan($id, 'payer_user_id')]);

$d = abonelik($uye, ['website_url' => 'netflix.com'], 'digital');
esit('şemasız adres tamamlanır', 'https://netflix.com', deger('SELECT website_url FROM subscription_digital_details WHERE subscription_id = ?', [$d]));

$uye->post('kredi-kartlari.php', ['action' => 'add_card', 'bank_name' => 'B', 'card_name' => 'K', 'statement_cut_day' => 1, 'due_day' => 10]);
$kart = deger('SELECT MAX(id) FROM credit_cards');
$k = abonelik($uye, ['is_auto_pay' => 1, 'credit_card_id' => $kart, 'payer_user_id' => $diger->uyeId]);
kontrol('ödeyen kişi başkasının kartını kayıtlı görür', $diger->get("abonelik-duzenle.php?id={$k}")->iceriyor('Kayıtlı kart (başka üyeye ait)'));
duzenle($diger, $k, ['is_auto_pay' => 1, 'credit_card_id' => $kart]);
esit('ödeyenin düzenlemesi kartı koparmaz', $kart, alan($k, 'credit_card_id'));
