<?php
/** @var Ortam $ortam */
require_once Ortam::$kok . '/kimlik.php'; // totpKodu, base64url

$ortam->postaSunucusu();
$uye = yeniUye();
$ad = deger('SELECT username FROM users WHERE id = ?', [$uye->uyeId]);
$ortam->postalar();
$iphone = 'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
// Posta yanıt gönderildikten sonra yollanabilir
$posta = function ($konu) use ($ortam, $ad) {
    for ($i = 0; $i < 30; $i++) {
        foreach ($ortam->postalar() as $p) {
            if (strpos($p['metin'], $konu) !== false && strpos($p['kime'], "{$ad}@example.com") !== false) return $p['metin'];
        }
        usleep(100000);
    }
    return null;
};
$sifirla = function () { sql('DELETE FROM login_attempts'); sql('DELETE FROM account_login_attempts'); };
$islem = function (Tarayici $t, $ad, array $ek = []) { return $t->post('hesap-guvenligi.php', ['islem' => $ad, 'sifre' => SIFRE] + $ek); };

// --- Yeni cihaz ve oturumlar ---
esit('ilk cihaz sessizce tanınır', '1', deger('SELECT COUNT(*) FROM known_devices WHERE user_id = ?', [$uye->uyeId]));
$telefon = new Tarayici();
$telefon->istek('login.php', ['csrf_token' => $telefon->jeton(), 'username' => $ad, 'password' => SIFRE, 'remember_me' => 'on'], [$iphone]);
$m = $posta('Yeni cihazdan giriş');
kontrol('yeni cihazdan girişte e-posta gider', $m && strpos($m, 'iPhone · Safari') !== false, $m);
$telefon->post('cikis.php', []);
$telefon->get('cikis.php?csrf_token=x');
$ayni = new Tarayici();
$ayni->cerezler['ABONELIK_CIHAZ'] = $telefon->cerezler['ABONELIK_CIHAZ'];
$ayni->giris($ad);
usleep(400000);
esit('tanınan cihaz için e-posta gitmez', 0, count($ortam->postalar()));

$y = $uye->get('hesap-guvenligi.php');
kontrol('açık oturumlar listelenir', $y->iceriyor('Bu cihaz') && $y->iceriyor('iPhone · Safari'));
$yabanci = yeniUye();
$oturum = deger("SELECT id FROM user_sessions WHERE user_id = ? AND device_name LIKE 'iPhone%'", [$uye->uyeId]);
$islem($yabanci, 'oturum_kapat', ['id' => $oturum]);
esit('başkasının oturumu kapatılamaz', $oturum, deger('SELECT id FROM user_sessions WHERE id = ?', [$oturum]));

// Hatırlama kaydı duruyorsa oturum kendiliğinden yenilenir, uzaktan kapatılınca yenilenmez
$t2 = new Tarayici();
$t2->giris($ad, SIFRE, ['remember_me' => 'on']);
sql('DELETE FROM user_sessions WHERE user_id = ? AND remember_selector = ?', [$uye->uyeId, substr(urldecode($t2->cerezler['ABONELIK_HATIRLA']), 0, 24)]);
esit('kaydı kaybolan hatırlanan oturum yenilenir', 200, $t2->get('index.php')->kod);
$kimlik = deger('SELECT id FROM user_sessions WHERE remember_selector = ?', [substr(urldecode($t2->cerezler['ABONELIK_HATIRLA']), 0, 24)]);
$islem($uye, 'oturum_kapat', ['id' => $kimlik]);
esit('uzaktan kapatılan cihaz düşer', 'login.php?msg=session_revoked', $t2->get('index.php')->baslik('Location'));
esit('hatırlama çereziyle de geri giremez', 302, $t2->get('index.php')->kod);
esit('kapatılan cihaz tanınanlardan çıkar', '0', deger('SELECT COUNT(*) FROM known_devices WHERE device_hash = ?', [hash('sha256', $t2->cerezler['ABONELIK_CIHAZ'])]));
$ayni->jeton();
$islem($uye, 'digerlerini_kapat');
esit('diğerlerini kapat AJAX oturumlarını da düşürür', 401, $ayni->post('ajax.php', ['action' => 'butce_guncelle', 'monthly_budget' => '5'])->kod);
esit('işlemi yapan oturum açık kalır', ['1', 200], [deger('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$uye->uyeId]), $uye->get('index.php')->kod]);

// --- İki adımlı giriş ---
esit('TOTP, RFC 6238 örneğiyle uyuşur', ['287082', '081804', '353130'], array_map(function ($sn) {
    return totpKodu('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv($sn, 30));
}, [59, 1111111109, 20000000000]));
kontrol('kurulum şifre ister', $uye->post('hesap-guvenligi.php', ['islem' => 'totp_basla', 'sifre' => 'yanlis'])->iceriyor('Giriş şifreniz hatalı'));
$y = $islem($uye, 'totp_basla');
preg_match('/secret=([A-Z2-7]{32})/', $y->govde, $e);
$gizli = $e[1] ?? '';
$kod = function ($fark = 0) use ($gizli) { return totpKodu($gizli, intdiv(time(), 30) + $fark); };
$adimiGeriAl = function () use ($uye) { sql('UPDATE users SET totp_last_step = 0 WHERE id = ?', [$uye->uyeId]); };
kontrol('yanlış kodla açılmaz', $islem($uye, 'totp_onayla', ['kod' => '000000'])->iceriyor('Kod uyuşmadı') && deger('SELECT totp_enabled_at FROM users WHERE id = ?', [$uye->uyeId]) === null);
$kurulumKodu = $kod();
$y = $islem($uye, 'totp_onayla', ['kod' => $kurulumKodu]);
preg_match_all('/<code[^>]*>([A-Z2-7]{4}-[A-Z2-7]{4}-[A-Z2-7]{4})</', $y->govde, $e);
$kurtarma = $e[1];
esit('açılınca 10 kurtarma kodu verilir', 10, count(array_unique($kurtarma)));
$s = satir('SELECT totp_secret FROM users WHERE id = ?', [$uye->uyeId]);
kontrol('gizli anahtar ve kodlar açık saklanmaz', strpos($s['totp_secret'], 'gcm1:') === 0 && deger('SELECT COUNT(*) FROM recovery_codes WHERE code_hash LIKE ?', [substr($kurtarma[0], 0, 4) . '%']) === '0');
$islem($uye, 'totp_basla');
kontrol('açıkken üzerine yenisi kurulamaz', !$uye->get('hesap-guvenligi.php')->iceriyor('otpauth'));

$iki = function ($ilkKod, $hatirla = false) use ($ad) {
    $t = new Tarayici();
    $y = $t->giris($ad, SIFRE, $hatirla ? ['remember_me' => 'on'] : []);
    return [$t, $y, $ilkKod === null ? null : $t->post('login.php', ['kod' => $ilkKod])];
};
list($t, $y) = $iki(null);
esit('doğru şifre tek başına yetmez', ['login.php', 302], [$y->baslik('Location'), $t->get('index.php')->kod]);
kontrol('kod ekranı gelir', $t->get('login.php')->iceriyor('name="kod"'));
esit('kod girilmeden AJAX çalışmaz', 401, $t->post('ajax.php', ['action' => 'butce_guncelle'])->kod);
esit('kurulumda kullanılan kod tekrar kullanılamaz', 200, $t->post('login.php', ['kod' => $kurulumKodu])->kod);
$adimiGeriAl();
$kullanilan = $kod();
esit('doğru kodla girilir', 'secim.php', $t->post('login.php', ['kod' => substr($kullanilan, 0, 3) . ' ' . substr($kullanilan, 3)])->baslik('Location'));
esit('girişten sonra sayfalar açılır', 200, $t->get('index.php')->kod);
esit('aynı kod ikinci kez geçmez', 200, $iki($kullanilan)[2]->kod);
esit('kurtarma koduyla girilir', 'secim.php', $iki(strtolower($kurtarma[0]))[2]->baslik('Location'));
esit('kurtarma kodu bir kez geçer', 200, $iki($kurtarma[0])[2]->kod);
$sifirla();
$adimiGeriAl();
list($t) = $iki($kod(), true);
$h = new Tarayici();
$h->cerezler['ABONELIK_HATIRLA'] = $t->cerezler['ABONELIK_HATIRLA'];
esit('hatırlanan cihazda kod yeniden sorulmaz', 200, $h->get('index.php')->kod);

$ortam->postalar();
for ($i = 0; $i < 10; $i++) {
    sql('DELETE FROM login_attempts'); // her deneme farklı IP'den gelmiş gibi
    $son = $iki('000000')[2];
}
kontrol('10 hatalı kodda kilitlenir ve haber verilir', $son->iceriyor('30 dakika') && $posta('Hatalı doğrulama kodu') !== null);
sql('DELETE FROM login_attempts');
$adimiGeriAl();
esit('kilitliyken doğru kod da geçmez', 200, $iki($kod())[2]->kod);
$sifirla();
for ($i = 0; $i < 5; $i++) $son = $iki('000000')[2];
kontrol('aynı IP 5 hatalı kodda kilitlenir', $son->iceriyor('15 dakika kilitlendi'));
$sifirla();

$islem($uye, 'totp_kapat', ['kod' => '000000']);
kontrol('kapatmak için kod gerekir', deger('SELECT totp_enabled_at FROM users WHERE id = ?', [$uye->uyeId]) !== null);
$sifirla();
$islem($uye, 'totp_kapat', ['kod' => $kurtarma[1]]);
esit('kapatılınca yalnızca şifre yeter', 'secim.php', $iki(null)[1]->baslik('Location'));

// --- Passkey: yazılımla taklit edilen kimlik doğrulayıcı ---
$anahtar = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$spki = base64_decode(preg_replace('/-----.*?-----|\s/', '', openssl_pkey_get_details($anahtar)['key']));
$credId = random_bytes(32);
$adres = preg_replace('#^http://|/$#', '', Ortam::$adres);
$istemci = function ($tur, $istek, $kaynak = null) use ($adres) {
    return json_encode(['type' => $tur, 'challenge' => $istek, 'origin' => $kaynak ?: "https://{$adres}", 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
};
$auth = function ($bayrak, $sayac) use ($credId) {
    return hash('sha256', '127.0.0.1', true) . chr($bayrak) . pack('N', $sayac) . ($bayrak & 64 ? str_repeat("\0", 16) . pack('n', 32) . $credId : '');
};
$json = function ($y) { return json_decode($y->govde, true); };

kontrol('passkey eklemek şifre ister', $json($uye->post('passkey.php', ['islem' => 'kayit_secenek', 'sifre' => 'yanlis']))['success'] === false);
esit('oturumsuz passkey eklenemez', 401, (new Tarayici())->post('passkey.php', ['islem' => 'kayit_secenek', 'sifre' => SIFRE])->kod);
$kaydet = function ($c, $a) use ($uye, $credId, $spki, $json) {
    return $json($uye->post('passkey.php', ['islem' => 'kayit', 'ad' => 'Telefonum <b>', 'id' => base64url($credId), 'istemci' => base64url($c), 'dogrulayici' => base64url($a), 'anahtar' => base64url($spki)]));
};
$secenek = function () use ($uye, $json) { return $json($uye->post('passkey.php', ['islem' => 'kayit_secenek', 'sifre' => SIFRE]))['secenek']; };
$s = $secenek();
kontrol('başka adresten gelen kayıt reddedilir', !$kaydet($istemci('webauthn.create', $s['challenge'], 'https://sahte.example'), $auth(69, 0))['success']);
kontrol('istek ikinci kez kullanılamaz', !$kaydet($istemci('webauthn.create', $s['challenge']), $auth(69, 0))['success']);
$s = $secenek();
kontrol('passkey kaydedilir', $kaydet($istemci('webauthn.create', $s['challenge']), $auth(69, 0))['success']);
$y = $uye->get('hesap-guvenligi.php');
kontrol('passkey listede, adı kaçışlı', $y->iceriyor('Telefonum &lt;b&gt;'));

$gir = function (array $degisen = []) use ($istemci, $auth, $anahtar, $credId, $s, $json) {
    $t = new Tarayici();
    $istek = $json($t->post('passkey.php', ['islem' => 'giris_secenek']))['secenek'];
    $c = $istemci($degisen['tur'] ?? 'webauthn.get', $degisen['istek'] ?? $istek['challenge'], $degisen['kaynak'] ?? null);
    $a = $auth($degisen['bayrak'] ?? 5, $degisen['sayac'] ?? 0);
    openssl_sign($a . hash('sha256', $c, true), $imza, $degisen['anahtar'] ?? $anahtar, OPENSSL_ALGO_SHA256);
    $alanlar = ['islem' => 'giris', 'id' => base64url($credId), 'istemci' => base64url($c), 'dogrulayici' => base64url($a), 'imza' => base64url($imza), 'kullanici' => $degisen['kullanici'] ?? $s['user']['id']];
    return [$json($t->post('passkey.php', $alanlar)), $t];
};
list($r, $t) = $gir();
kontrol('passkey ile girilir', $r['success'] && $t->get('index.php')->kod === 200, $r);
$baska = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
foreach (['başka anahtarın imzası' => ['anahtar' => $baska], 'sahte adres' => ['kaynak' => 'https://sahte.example'], 'eski istek' => ['istek' => base64url(random_bytes(32))],
    'kullanıcı doğrulaması yok' => ['bayrak' => 1], 'yanlış işlem türü' => ['tur' => 'webauthn.create'], 'başka üyenin kimliği' => ['kullanici' => base64url(random_bytes(32))]] as $ne => $degisen) {
    list($r, $t) = $gir($degisen);
    kontrol("passkey reddi: {$ne}", $r['success'] === false && $t->get('index.php')->kod === 302, $r);
}
$gir(['sayac' => 5]);
kontrol('passkey reddi: geriye giden sayaç', $gir(['sayac' => 5])[0]['success'] === false);
sql("UPDATE users SET status = 'inactive' WHERE id = ?", [$uye->uyeId]);
kontrol('dondurulmuş hesap passkey ile giremez', $gir(['sayac' => 9])[0]['success'] === false);
sql("UPDATE users SET status = 'active' WHERE id = ?", [$uye->uyeId]);

$pk = deger('SELECT id FROM passkeys WHERE user_id = ?', [$uye->uyeId]);
$islem($yabanci, 'passkey_sil', ['id' => $pk]);
esit('başkasının passkey\'i silinemez', $pk, deger('SELECT id FROM passkeys WHERE id = ?', [$pk]));

// --- Yönetici sıfırlaması ---
kontrol('yönetici formunda sıfırlama düğmesi', yonetici()->get("admin.php?edit_user={$uye->uyeId}")->iceriyor('Giriş güvenliğini sıfırla'));
yonetici()->post('admin.php', ['giris_sifirla' => $uye->uyeId]);
esit('yönetici sıfırlar, oturumlar kapanır', ['0', 302], [deger('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$uye->uyeId]), $uye->get('index.php')->kod]);
$yabanci->post('admin.php', ['giris_sifirla' => yonetici()->uyeId]);
esit('üye başkasını sıfırlayamaz', 200, yonetici()->get('index.php')->kod);
esit('kimlik.php doğrudan açılamaz', 403, (new Tarayici())->get('kimlik.php')->kod);
