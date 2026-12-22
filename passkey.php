<?php
/** Passkey (parmak izi, Face ID) ile kayıt ve giriş için JSON uçları */
ini_set('display_errors', '0');

function jsonYanit(array $data, $durum = 200) {
    http_response_code($durum);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonYanit(['success' => false, 'message' => 'Geçersiz istek.'], 405);
}
csrfKontrol($_POST['csrf_token'] ?? '');

$alanlar = array_filter($_POST, 'is_string');
$islem = $alanlar['islem'] ?? '';
$dogrula = 'required'; // telefonda parmak izi/yüz, bilgisayarda Windows Hello/Touch ID veya cihaz PIN'i

/** Mevcut bir passkey ile doğrulama isteği; $userId verilirse yalnızca onun passkey'leri kabul edilir */
$dogrulamaSecenekleri = function ($amac, $userId = null) use ($dogrula) {
    return ['success' => true, 'secenek' => [
        'challenge' => passkeyIstegi('webauthn.get', $amac), 'rpId' => passkeyAlani(), 'userVerification' => $dogrula, 'timeout' => 120000,
        'allowCredentials' => $userId === null ? [] : passkeyKimlikleri($userId)
    ]];
};

if ($islem === 'giris_secenek') {
    jsonYanit($dogrulamaSecenekleri('giris'));
}

if ($islem === 'giris') {
    try {
        $kullanici = passkeyDogrula($alanlar, 'giris');
    } catch (RuntimeException $e) {
        if ($e instanceof PDOException) {
            sistemLogla('Passkey girişi hatası: ' . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'Giriş yapılamadı. Şifrenizle deneyin.'], 500);
        }
        sistemLogla('Passkey ile giriş reddedildi: ' . $e->getMessage(), 'WARNING');
        jsonYanit(['success' => false, 'message' => $e->getMessage()]);
    }
    girisiTamamla($kullanici, !empty($alanlar['remember_me']), 'passkey ile');
    jsonYanit(['success' => true, 'adres' => 'secim.php']);
}

// Buradan sonrası oturum ister
$durum = oturumDogrula();
$kilitIslemi = in_array($islem, ['kilit_secenek', 'kilit'], true);
if ($durum === 'locked' && !$kilitIslemi) {
    jsonYanit(['success' => false, 'message' => 'Uygulama kilitli.'], 423);
}
if ($durum !== '' && $durum !== 'locked') {
    jsonYanit(['success' => false, 'message' => 'Oturum süresi doldu, lütfen tekrar giriş yapın.'], 401);
}
$userId = (int)$_SESSION['user_id'];

// Sayfada hareket var; sunucudaki hareketsizlik süresi oturumDogrula() içinde sıfırlandı
if ($islem === 'canli') {
    jsonYanit(['success' => true]);
}

if ($islem === 'kilit_secenek' || $islem === 'kasa_secenek') {
    jsonYanit($dogrulamaSecenekleri(strtok($islem, '_'), $userId));
}

if ($islem === 'kilit' || $islem === 'kasa') {
    try {
        passkeyDogrula($alanlar, $islem, $userId);
    } catch (PDOException $e) {
        sistemLogla('Passkey doğrulama hatası: ' . $e->getMessage(), 'ERROR');
        jsonYanit(['success' => false, 'message' => 'Doğrulama yapılamadı.'], 500);
    } catch (RuntimeException $e) {
        jsonYanit(['success' => false, 'message' => $e->getMessage()]);
    }
    if ($islem === 'kilit') {
        kilidiAc();
    } else {
        kasayiAc();
        $pdo->prepare("DELETE FROM pin_attempts WHERE user_id = ?")->execute([$userId]);
    }
    jsonYanit(['success' => true]);
}

if ($islem === 'kayit_secenek') {
    $hata = sifreOnayi($userId, $alanlar['sifre'] ?? '');
    if ($hata !== '') {
        jsonYanit(['success' => false, 'message' => $hata]);
    }
    $kullanici = $_SESSION['user_data'];
    jsonYanit(['success' => true, 'secenek' => [
        'challenge' => passkeyIstegi('webauthn.create', 'kayit'),
        'rp' => ['id' => passkeyAlani(), 'name' => 'Abonelik Takip'],
        'user' => ['id' => base64url(passkeyUyeKimligi($userId)), 'name' => $kullanici['username'], 'displayName' => $kullanici['full_name'] ?: $kullanici['username']],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => $dogrula],
        'excludeCredentials' => passkeyKimlikleri($userId),
        'attestation' => 'none',
        'timeout' => 120000
    ]]);
}

if ($islem === 'kayit') {
    try {
        passkeyKaydet($userId, $alanlar['ad'] ?? '', $alanlar);
    } catch (PDOException $e) {
        sistemLogla('Passkey kaydedilemedi: ' . $e->getMessage(), 'ERROR');
        jsonYanit(['success' => false, 'message' => 'Passkey kaydedilemedi.']);
    } catch (RuntimeException $e) {
        jsonYanit(['success' => false, 'message' => $e->getMessage()]);
    }
    sistemLogla("Passkey eklendi: {$_SESSION['username']}", 'AUTH');
    guvenlikPostasi($userId, 'Hesabınıza passkey eklendi', 'Hesabınıza parmak izi, yüz tanıma veya cihaz kilidiyle giriş için yeni bir passkey eklendi.');
    jsonYanit(['success' => true]);
}

jsonYanit(['success' => false, 'message' => 'Geçersiz istek.'], 400);
