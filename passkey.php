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

if ($islem === 'giris_secenek') {
    jsonYanit(['success' => true, 'secenek' => [
        'challenge' => passkeyIstegi('webauthn.get'), 'rpId' => passkeyAlani(), 'userVerification' => $dogrula, 'timeout' => 120000
    ]]);
}

if ($islem === 'giris') {
    try {
        $kullanici = passkeyDogrula($alanlar);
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
if (oturumDogrula() !== '') {
    jsonYanit(['success' => false, 'message' => 'Oturum süresi doldu, lütfen tekrar giriş yapın.'], 401);
}
$userId = (int)$_SESSION['user_id'];

if ($islem === 'kayit_secenek') {
    $hata = sifreOnayi($userId, $alanlar['sifre'] ?? '');
    if ($hata !== '') {
        jsonYanit(['success' => false, 'message' => $hata]);
    }
    $stmt = $pdo->prepare("SELECT credential_id FROM passkeys WHERE user_id = ?");
    $stmt->execute([$userId]);
    $kullanici = $_SESSION['user_data'];
    jsonYanit(['success' => true, 'secenek' => [
        'challenge' => passkeyIstegi('webauthn.create'),
        'rp' => ['id' => passkeyAlani(), 'name' => 'Abonelik Takip'],
        'user' => ['id' => base64url(passkeyUyeKimligi($userId)), 'name' => $kullanici['username'], 'displayName' => $kullanici['full_name'] ?: $kullanici['username']],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => $dogrula],
        'excludeCredentials' => $stmt->fetchAll(PDO::FETCH_COLUMN),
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
