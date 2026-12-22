<?php
/** @var Ortam $ortam */
require_once Ortam::$kok . '/kimlik.php';
$uye = yeniUye();
$ad = deger('SELECT username FROM users WHERE id = ?', [$uye->uyeId]);
$islem = function (Tarayici $t, $ad, array $ek = []) { return $t->post('hesap-guvenligi.php', ['islem' => $ad, 'sifre' => SIFRE] + $ek); };
$json = function ($y) { return json_decode($y->govde, true); };
// Oturum dosyasındaki son işlem zamanını geriye alır
$beklet = function (Tarayici $t, $saniye) {
    $dosya = Ortam::$kok . '/sessions/sess_' . $t->cerezler['ABONELIK_SESSID'];
    file_put_contents($dosya, preg_replace_callback('/son_islem\|i:(\d+)/', function ($m) use ($saniye) { return 'son_islem|i:' . ($m[1] - $saniye); }, file_get_contents($dosya), -1, $n));
    if ($n !== 1) throw new RuntimeException('son_islem bulunamadı');
};

// --- Kilit ---
$beklet($uye, 7000);
esit('kilit varsayılan olarak kapalı', 200, $uye->get('index.php')->kod);
kontrol('kilit ayarı şifre ister', $uye->post('hesap-guvenligi.php', ['islem' => 'kilit_ayari', 'sifre' => 'yanlis', 'dakika' => 5])->iceriyor('Giriş şifreniz hatalı'));
$islem($uye, 'kilit_ayari', ['dakika' => 7]);
esit('listede olmayan süre kabul edilmez', '0', deger('SELECT lock_minutes FROM users WHERE id = ?', [$uye->uyeId]));
$islem($uye, 'kilit_ayari', ['dakika' => 5]);
kontrol('açılınca sayfalara kilit betiği eklenir', $uye->get('index.php')->iceriyor('data-dakika="5"') && $uye->get('secim.php')->iceriyor('data-dakika="5"'));
$beklet($uye, 200);
esit('süre dolmadan kilitlenmez', 200, $uye->get('index.php')->kod);
$sifreli = abonelik($uye, ['account_password' => 'gizli-sifre'], 'digital');
esit('kasa PIN ile açılır', 'gizli-sifre', $uye->ajax('sifre_getir', ['id' => $sifreli, 'pin' => '1111'])['password'] ?? null);
$beklet($uye, 500);
esit('süre dolunca sayfa kilide yönlenir', 'kilit.php?don=abonelikler.php%3Fq%3DA', $uye->get('abonelikler.php?q=A')->baslik('Location'));
esit('kilitliyken AJAX çalışmaz', 423, $uye->post('ajax.php', ['action' => 'sifre_getir', 'id' => $sifreli])->kod);
esit('kilitliyken belge, dışa aktarma ve passkey ekleme kapalı', [302, 302, 423], [$uye->get('excel-export.php')->kod, $uye->get("belge-indir.php?id={$sifreli}")->kod,
    $uye->post('passkey.php', ['islem' => 'kayit_secenek', 'sifre' => SIFRE])->kod]);
esit('kilitliyken canlı bildirimi kilidi açmaz', [423, 302], [$uye->post('passkey.php', ['islem' => 'canli'])->kod, $uye->get('index.php')->kod]);
$y = $uye->get('kilit.php?don=' . rawurlencode('https://sahte.example'));
kontrol('kilit ekranı', $y->kod === 200 && $y->iceriyor('Uygulama kilitli') && !$y->iceriyor('sahte.example'));
kontrol('yanlış şifre kilidi açmaz', $uye->post('kilit.php', ['sifre' => 'yanlis'])->iceriyor('Kalan deneme: 4') && $uye->get('index.php')->kod === 302);
foreach (['//sahte.example/x.php', 'https://sahte.example/x.php', 'cikis.php', '/\\sahte.example/x.php'] as $kotu) {
    $kilitli = $uye->post('kilit.php?don=' . rawurlencode($kotu), ['sifre' => SIFRE])->baslik('Location');
    kontrol("dış adrese dönülmez: {$kotu}", $kilitli === 'index.php', $kilitli);
    $uye->get('kilit.php?kilitle=1');
}
esit('doğru şifre kaldığı yere döndürür', 'abonelikler.php?q=A', $uye->post('kilit.php?don=abonelikler.php%3Fq%3DA', ['sifre' => SIFRE])->baslik('Location'));
esit('kilit açılınca kullanılır', 200, $uye->get('index.php')->kod);
kontrol('kilitlenince kasa da kapanmıştır', !empty($uye->ajax('sifre_getir', ['id' => $sifreli])['require_pin']));

$t = new Tarayici();
$t->giris($ad, SIFRE, ['remember_me' => 'on']);
$cerez = $t->cerezler['ABONELIK_HATIRLA'];
$yeni = new Tarayici();
$yeni->cerezler = ['ABONELIK_HATIRLA' => $cerez, 'ABONELIK_CIHAZ' => $t->cerezler['ABONELIK_CIHAZ']];
esit('hatırlanan cihaz kilitli açılır', 'kilit.php?don=index.php', $yeni->get('index.php')->baslik('Location'));
preg_match('/name="csrf_token" value="(\w+)"/', $yeni->get('kilit.php')->govde, $m);
for ($i = 0; $i < 5; $i++) $son = $yeni->istek('kilit.php', ['csrf_token' => $m[1], 'sifre' => 'yanlis']);
kontrol('5 hatalı şifrede oturum ve hatırlama kapanır', $son->baslik('Location') === 'login.php'
    && deger('SELECT COUNT(*) FROM remember_tokens WHERE selector = ?', [substr(urldecode($cerez), 0, 24)]) === '0');
sql('DELETE FROM account_login_attempts');

// --- Passkey ile kilit ve kasa ---
$anahtar = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$credId = random_bytes(16);
$pkEkle = function ($userId, $cred, $key) {
    sql('INSERT INTO passkeys (user_id, name, credential_hash, credential_id, public_key, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$userId, 'Test', hash('sha256', $cred), base64url($cred), openssl_pkey_get_details($key)['key'], date('Y-m-d H:i:s')]);
};
$pkEkle($uye->uyeId, $credId, $anahtar);
$imzala = function (Tarayici $t, $amac, $cred, $key, $gonderilenAmac = null) use ($json) {
    $s = $json($t->post('passkey.php', ['islem' => $amac . '_secenek']))['secenek'];
    $c = json_encode(['type' => 'webauthn.get', 'challenge' => $s['challenge'], 'origin' => 'https://' . preg_replace('#^http://|/$#', '', Ortam::$adres)], JSON_UNESCAPED_SLASHES);
    $a = hash('sha256', '127.0.0.1', true) . chr(5) . pack('N', 0);
    openssl_sign($a . hash('sha256', $c, true), $imza, $key, OPENSSL_ALGO_SHA256);
    return $json($t->post('passkey.php', ['islem' => $gonderilenAmac ?: $amac, 'id' => base64url($cred), 'istemci' => base64url($c), 'dogrulayici' => base64url($a), 'imza' => base64url($imza)]));
};
kontrol('PIN penceresine passkey seçeneği bildirilir', $uye->ajax('sifre_getir', ['id' => $sifreli])['has_passkey'] === true);
$uye->get('kilit.php?kilitle=1');
esit('elle kilitlenir', 302, $uye->get('index.php')->kod);
esit('kilitliyken kasa passkey ile de açılmaz', 423, $uye->post('passkey.php', ['islem' => 'kasa_secenek'])->kod);
$baskaAnahtar = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$baskaCred = random_bytes(16);
$pkEkle(yeniUye()->uyeId, $baskaCred, $baskaAnahtar);
kontrol('başka üyenin passkey\'i kilidi açmaz', $imzala($uye, 'kilit', $baskaCred, $baskaAnahtar)['success'] === false && $uye->get('index.php')->kod === 302);
kontrol('passkey kilidi açar', $imzala($uye, 'kilit', $credId, $anahtar)['success'] && $uye->get('index.php')->kod === 200);
kontrol('kilit için verilen onay kasada geçmez', $imzala($uye, 'kilit', $credId, $anahtar, 'kasa')['success'] === false && !empty($uye->ajax('sifre_getir', ['id' => $sifreli])['require_pin']));
kontrol('passkey kasayı PIN sormadan açar', $imzala($uye, 'kasa', $credId, $anahtar)['success'] && ($uye->ajax('sifre_getir', ['id' => $sifreli])['password'] ?? '') === 'gizli-sifre');

// --- Giriş geçmişi ---
(new Tarayici())->giris($ad, 'yanlis');
sql('DELETE FROM login_attempts');
$y = $uye->get('giris-gecmisi.php');
kontrol('başarılı ve hatalı girişler görünür', $y->iceriyor('Şifreyle girildi') && $y->iceriyor('Hatalı şifre') && $y->iceriyor('Kilit ekranında hatalı şifre') && $y->iceriyor('kaydıyla girildi'));
$y = $uye->get('giris-gecmisi.php?hatali=1');
kontrol('yalnızca hatalılar süzülür', $y->iceriyor('Hatalı şifre') && !$y->iceriyor('Şifreyle girildi'));
$diger = yeniUye();
kontrol('üye başkasının geçmişini göremez', !$diger->get("giris-gecmisi.php?uye={$uye->uyeId}")->iceriyor('Hatalı şifre'));
kontrol('yönetici üye seçerek görür', yonetici()->get("giris-gecmisi.php?uye={$uye->uyeId}")->iceriyor('Hatalı şifre'));
sql('UPDATE login_history SET created_at = ? WHERE user_id = ?', [gun(-91) . ' 00:00:00', $uye->uyeId]);
(new Tarayici())->giris($ad);
esit('90 günden eski kayıtlar silinir', '1', deger('SELECT COUNT(*) FROM login_history WHERE user_id = ?', [$uye->uyeId]));

// --- Yöneticilere zorunlu iki adımlı giriş ---
$ortam->envYaz(['YONETICI_IKI_ADIM' => '']);
$yon = yonetici();
esit('iki adımı olmayan yönetici kuruluma yönlenir', ['hesap-guvenligi.php', 'hesap-guvenligi.php'], [$yon->get('index.php')->baslik('Location'), $yon->get('admin.php')->baslik('Location')]);
esit('yönetici AJAX da kapalı', 403, $yon->post('ajax.php', ['action' => 'butce_guncelle', 'monthly_budget' => '1'])->kod);
kontrol('kurulum sayfası açılır ve nedenini söyler', $yon->get('hesap-guvenligi.php')->iceriyor('iki adımlı giriş zorunludur'));
esit('üyeler etkilenmez', 200, $diger->get('index.php')->kod);
preg_match('/secret=([A-Z2-7]{32})/', $islem($yon, 'totp_basla')->govde, $m);
$y = $islem($yon, 'totp_onayla', ['kod' => totpKodu($m[1], intdiv(time(), 30))]);
kontrol('kurunca uyarı kalkar ve site açılır', !$y->iceriyor('zorunludur') && $yon->get('admin.php')->kod === 200);
$ortam->envYaz(['YONETICI_IKI_ADIM' => 'false']);
