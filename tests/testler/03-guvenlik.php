<?php
$sahip = yeniUye();
$yabanci = yeniUye();
$id = abonelik($sahip, ['title' => 'Gizli', 'account_username' => 'kullanici1', 'account_password' => "g'iz\"li şifre", 'document' => pngDosyasi('fatura ü.png')], 'digital');

// Erişim
esit('yabancı ayrıntıyı göremez', 302, $yabanci->get("abonelik-detay.php?id={$id}")->kod);
esit('yabancı belgeyi indiremez', 403, $yabanci->get("belge-indir.php?id={$id}")->kod);
esit('sahibi belgeyi indirir', pngIcerigi(), $sahip->get("belge-indir.php?id={$id}&view=1")->govde);
kontrol('yabancı silemez', $yabanci->ajax('sil_abonelik', ['id' => $id])['success'] === false && alan($id, 'id'));
esit('üye yönetici sayfasına giremez', 302, $yabanci->get('log-goruntule.php')->kod);

// Şifre kasası
$kayit = function () use ($id) { return deger('SELECT account_password_encrypted FROM subscription_digital_details WHERE subscription_id = ?', [$id]); };
kontrol('şifre AES-GCM ile saklanır', strpos($kayit(), 'gcm1:') === 0);
kontrol('PIN istenir', !empty($sahip->ajax('sifre_getir', ['id' => $id])['require_pin']));
kontrol('yanlış PIN reddedilir', $sahip->ajax('sifre_getir', ['id' => $id, 'pin' => '0000'])['success'] === false);
esit('doğru PIN şifreyi açar', "g'iz\"li şifre", $sahip->ajax('sifre_getir', ['id' => $id, 'pin' => '1111'])['password'] ?? null);
kontrol('yabancı şifreyi alamaz', $yabanci->ajax('sifre_getir', ['id' => $id, 'pin' => '1111'])['success'] === false);
$iv = random_bytes(16);
$anahtar = hash_pbkdf2('sha256', $ortam->env('APP_SECRET_KEY'), $ortam->env('MASTER_SALT'), 10000, 32, true);
sql('UPDATE subscription_digital_details SET account_password_encrypted = ?, encryption_iv = ? WHERE subscription_id = ?',
    [base64_encode(openssl_encrypt('eski', 'AES-256-CBC', $anahtar, 0, $iv)), base64_encode($iv), $id]);
esit('önceki sürümün CBC kaydı okunur', 'eski', $sahip->ajax('sifre_getir', ['id' => $id])['password'] ?? null);
kontrol('CBC kaydı GCM\'e yükseltilir', strpos($kayit(), 'gcm1:') === 0 && $sahip->ajax('sifre_getir', ['id' => $id])['password'] === 'eski');

// CSRF
esit('CSRF anahtarsız istek reddedilir', 403, $sahip->istek('ajax.php', ['action' => 'sil_abonelik', 'id' => $id])->kod);
esit('dizi biçimli CSRF anahtarı hata vermez', 403, $sahip->istek('ajax.php', ['action' => 'sil_abonelik', 'id' => $id, 'csrf_token' => ['x']])->kod);

// Dosya ve adres
kontrol('PHP dosyası yüklenemez', abonelikIstegi($sahip, ['document' => phpDosyasi()])->iceriyor('Yalnızca PDF'));
$z = abonelik($sahip, ['website_url' => 'javascript:alert(1)'], 'digital');
esit('javascript: adresi kaydedilmez', '', deger('SELECT website_url FROM subscription_digital_details WHERE subscription_id = ?', [$z]));

// Ortak masraf: yalnızca açıkça seçilen üye erişir
$yabanciAd = deger('SELECT username FROM users WHERE id = ?', [$yabanci->uyeId]);
$sahip->ajax('ortak_ekle', ['subscription_id' => $id, 'name' => $yabanciAd, 'amount' => '10']);
esit('isim benzerliği erişim vermez', 302, $yabanci->get("abonelik-detay.php?id={$id}")->kod);
sql("UPDATE subscription_shares SET person_email = 'disaridan@example.com' WHERE subscription_id = ?", [$id]);
$yabanci->post('profil.php', ['form_type' => 'profil', 'full_name' => 'X', 'email' => 'disaridan@example.com', 'current_password' => SIFRE]);
esit('e-posta değiştirmek erişim vermez', 302, $yabanci->get("abonelik-detay.php?id={$id}")->kod);
$sahip->ajax('ortak_ekle', ['subscription_id' => $id, 'name' => 'Seçilen', 'amount' => '10', 'user_id' => $yabanci->uyeId]);
$y = $yabanci->get("abonelik-detay.php?id={$id}");
kontrol('seçilen ortak yalnızca görür', $y->kod === 200 && !$y->iceriyor('data-islem="ortakEkleModal"'));
$pay = deger('SELECT MAX(id) FROM subscription_shares');
$yabanci->ajax('ortak_durum', ['share_id' => $pay, 'status' => 1]);
esit('ortak kendi payını ödendi yapamaz', '0', deger('SELECT is_paid FROM subscription_shares WHERE id = ?', [$pay]));

// Kart
$sahip->post('kredi-kartlari.php', ['action' => 'add_card', 'bank_name' => 'Banka', 'card_name' => 'Kart', 'statement_cut_day' => 1, 'due_day' => 10, 'card_last_4' => '1234', 'limit_amount' => '25.000']);
$kart = deger('SELECT MAX(id) FROM credit_cards');
esit('kart limiti Türkçe biçimde okunur', '25000.00', deger('SELECT limit_amount FROM credit_cards WHERE id = ?', [$kart]));
$k = abonelik($sahip, ['is_auto_pay' => 1, 'credit_card_id' => $kart]);
$yabanci->post('kredi-kartlari.php', ['action' => 'delete_card', 'card_id' => $kart]);
$yabanci->post('profil.php', ['form_type' => 'kart_sil', 'del_type' => 'credit_card', 'target_id' => $kart]);
esit('yabancı kartı silemez ve bağlantısını koparamaz', $kart, alan($k, 'credit_card_id'));
$sahip->post('kredi-kartlari.php', ['action' => 'delete_card', 'card_id' => $kart]);
kontrol('sahibi kartı siler', alan($k, 'credit_card_id') === null && deger('SELECT id FROM credit_cards WHERE id = ?', [$kart]) === null);

// Üye yönetimi
yonetici()->post('admin.php', ['kullanici_ekle' => 1, 'username' => 'kisasifre', 'email' => 'k@example.com', 'password' => 'p', 'master_pin' => '1111', 'role' => 'USER', 'status' => 1]);
esit('kısa şifreyle üye açılamaz', null, deger("SELECT id FROM users WHERE username = 'kisasifre'"));
yonetici()->post('admin.php', ['sil_user_id' => $sahip->uyeId]);
esit('silinen üyenin abonelikleri yöneticiye geçer', (string)yonetici()->uyeId, alan($id, 'user_id'));
