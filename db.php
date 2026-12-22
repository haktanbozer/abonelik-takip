<?php
/**
 * Abonelik ve Fatura Takip Sistemi - Veritabanı, Güvenlik ve Çekirdek Fonksiyonlar
 * stoktakip mimarisi referans alınarak tasarlanmıştır.
 */

// UTF-8 Karakter Kodlama Yapılandırması (Türkçe karakterlerin bozulmasını kesin olarak engeller)
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
require_once __DIR__ . '/guvenlik.php';

// php.ini'deki output_buffering 4096 bayt sonra başlıkları gönderir ve sonraki yönlendirmeler çalışmaz.
// Bu yüzden her durumda sınırsız bir tampon açılır.
ob_start();
if (!headers_sent()) {
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'ajax.php') {
        header('Content-Type: text/html; charset=UTF-8');
    }
    guvenlikBasliklariGonder();
}

// 1. Kurulum Kontrolü: .env yoksa install.php'ye yönlendir
$envFile = envDosyaYolu();
$currentScript = basename($_SERVER['PHP_SELF'] ?? '');

if (!file_exists($envFile)) {
    if ($currentScript !== 'install.php') {
        header("Location: install.php");
        exit;
    }
    return; // install.php çalışırken db.php yüklenirse devam etmesin
}

// 2. .env Dosyasını Oku ve Ortama Yükle
function envYukle($dosya) {
    if (!file_exists($dosya)) return [];
    $satirlar = file($dosya, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $veriler = [];
    foreach ($satirlar as $satir) {
        $satir = trim($satir);
        if (empty($satir) || strpos($satir, '#') === 0) continue;
        if (strpos($satir, '=') !== false) {
            list($anahtar, $deger) = explode('=', $satir, 2);
            $anahtar = trim($anahtar);
            $deger = trim($deger);
            // Tırnak işaretlerini temizle
            if (preg_match('/^"(.*)"$/', $deger, $m) || preg_match("/^'(.*)'$/", $deger, $m)) {
                $deger = stripcslashes($m[1]);
            }
            $veriler[$anahtar] = $deger;
            if (!array_key_exists($anahtar, $_SERVER) && !array_key_exists($anahtar, $_ENV)) {
                putenv("{$anahtar}={$deger}");
                $_ENV[$anahtar] = $deger;
                $_SERVER[$anahtar] = $deger;
            }
        }
    }
    return $veriler;
}

$env = envYukle($envFile);

// Canlı ortamda (production) hata detaylarının ekrana basılmasını engelle, loglara yönlendir
if (env('APP_ENV') === 'production') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL);
}

// PHP ve MySQL aynı saat dilimini kullanır (kilit süreleri, vade ve oturum karşılaştırmaları için)
if (!@date_default_timezone_set((string)env('APP_TIMEZONE', 'Europe/Istanbul'))) {
    date_default_timezone_set('Europe/Istanbul');
}

/** Log ve oturum klasörlerinin üst dizini (STORAGE_PATH ile web kökü dışına taşınabilir). */
function depolamaYolu($klasor) {
    $kok = rtrim((string)env('STORAGE_PATH', ''), '/\\') ?: __DIR__;
    $yol = $kok . '/' . $klasor;
    if (!is_dir($yol)) {
        @mkdir($yol, 0750, true);
    }
    return $yol;
}

// Yalnızca bu alanlar çoklu değer gönderir; diğerlerine dizi gönderilen bozuk istekler alan hiç gelmemiş gibi işlenir
const COKLU_ALANLAR = ['allowed_users', 'location_ids', 'selected_users', 'user_ids'];
foreach ([&$_GET, &$_POST] as &$istekAlanlari) {
    foreach ($istekAlanlari as $ad => $deger) {
        if (in_array($ad, COKLU_ALANLAR, true) ? !is_array($deger) || array_filter($deger, 'is_array') : is_array($deger)) {
            unset($istekAlanlari[$ad]);
        }
    }
}
unset($istekAlanlari, $ad, $deger);

// 3. Güvenli Oturum (Session) Yapılandırması
if (PHP_SAPI === 'cli') {
    $_SESSION = [];
} elseif (session_status() === PHP_SESSION_NONE) {
    $sessionDir = depolamaYolu('sessions');
    if (is_writable($sessionDir)) {
        ini_set('session.save_path', $sessionDir);
        // Özel klasörü sistemin temizlik görevi taramaz, süresi dolan oturumları PHP silsin
        ini_set('session.gc_maxlifetime', '28800'); // 8 saat işlem yapılmayan oturum
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }
    ini_set('session.use_strict_mode', '1');
    // Oturum çerez adını projeye özel yap (aynı domaindeki diğer projelerle çakışmasın)
    session_name('ABONELIK_SESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => httpsMi(),
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

function env($anahtar, $varsayilan = null) {
    global $env;
    return $env[$anahtar] ?? getenv($anahtar) ?: $varsayilan;
}

// 4. Sistem Loglama
function sistemLogla($mesaj, $seviye = 'INFO') {
    $dosya = depolamaYolu('logs') . '/app-' . date('Y-m') . '.log';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'CLI';
    $zaman = date('Y-m-d H:i:s');
    $mesaj = str_replace(["\r", "\n"], ' ', (string)$mesaj); // sahte log satırı eklenmesini önle
    $satir = "[{$zaman}] [{$seviye}] [IP: {$ip}] {$mesaj}" . PHP_EOL;
    @file_put_contents($dosya, $satir, FILE_APPEND | LOCK_EX);
}

// 5. PDO Veritabanı Bağlantısı
try {
    $dbHost = env('DB_HOST', 'localhost');
    $dbPort = env('DB_PORT', '3306');
    $dbName = env('DB_NAME', 'abonelik_takip');
    $dbUser = env('DB_USER', 'root');
    $dbPass = env('DB_PASS', '');

    $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false
    ]);
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '" . date('P') . "'");

    // 5.1. Şema ve Migration Yönetimi: bekleyen sürüm varsa yalnızca bir kez çalışır
    require_once __DIR__ . '/migrations.php';
    semaGuncelle($pdo);
} catch (\PDOException $e) {
    sistemLogla("Veritabanı Bağlantı Hatası: " . $e->getMessage(), 'CRITICAL');
    if (!headers_sent()) {
        header("Location: error.php?code=db");
        exit;
    } else {
        die("Veritabanı bağlantı hatası oluştu. Lütfen .env dosyasını kontrol edin.");
    }
}

// 6. CSRF Koruması
if (PHP_SAPI !== 'cli' && empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function csrfGecerliMi($token) {
    return is_string($token) && $token !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function csrfKontrol($token) {
    if (!csrfGecerliMi($token)) {
        sistemLogla("CSRF Doğrulama Hatası! IP: " . ($_SERVER['REMOTE_ADDR'] ?? 'Bilinmiyor'), 'SECURITY');
        $mesaj = "Güvenlik Hatası: Geçersiz veya süresi dolmuş form oturumu (CSRF). Sayfayı yenileyip tekrar deneyin.";
        if (function_exists('jsonYanit')) {
            jsonYanit(['success' => false, 'message' => $mesaj], 403);
        }
        http_response_code(403);
        die($mesaj);
    }
}

function csrfAlaniniEkle() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token']) . '">';
}

// 7. Kullanıcı Doğrulama ve Güvenlik
// 7.1. "Beni Hatırla": çerezde seçici + gizli anahtar, veritabanında yalnızca anahtarın özeti tutulur
require_once __DIR__ . '/kimlik.php';

const HATIRLA_CEREZI = 'ABONELIK_HATIRLA';
const HATIRLA_GUN = 30;

function hatirlaCerezi($deger, $bitis) {
    if (!headers_sent()) {
        setcookie(HATIRLA_CEREZI, $deger, [
            'expires' => $bitis, 'path' => '/', 'secure' => httpsMi(), 'httponly' => true, 'samesite' => 'Lax'
        ]);
    }
}

function hatirlaOlustur($userId) {
    global $pdo;
    try {
        $secici = bin2hex(random_bytes(12));
        $anahtar = bin2hex(random_bytes(32));
        $bitis = time() + HATIRLA_GUN * 86400;
        $pdo->prepare("DELETE FROM remember_tokens WHERE expires_at < ?")->execute([date('Y-m-d H:i:s')]);
        $pdo->prepare("INSERT INTO remember_tokens (selector, token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?, ?)")
            ->execute([$secici, hash('sha256', $anahtar), $userId, date('Y-m-d H:i:s'), date('Y-m-d H:i:s', $bitis)]);
        hatirlaCerezi($secici . ':' . $anahtar, $bitis);
        oturumaHatirlaBagla($secici);
    } catch (Exception $e) {
        sistemLogla("Beni hatırla kaydı oluşturulamadı: " . $e->getMessage(), 'ERROR');
    }
}

/** Bu tarayıcının hatırlama kaydını siler. */
function hatirlaSil() {
    global $pdo;
    $cerez = $_COOKIE[HATIRLA_CEREZI] ?? '';
    if (!is_string($cerez) || $cerez === '') {
        return;
    }
    try {
        $pdo->prepare("DELETE FROM remember_tokens WHERE selector = ?")->execute([explode(':', $cerez, 2)[0]]);
    } catch (Exception $e) {
        sistemLogla("Beni hatırla kaydı silinemedi: " . $e->getMessage(), 'ERROR');
    }
    hatirlaCerezi('', time() - 42000);
    unset($_COOKIE[HATIRLA_CEREZI]);
}

/** Geçerli hatırlama çerezi varsa oturum açar. Master PIN yine de ayrıca sorulur. */
function hatirlaIleGir() {
    global $pdo;
    $cerez = $_COOKIE[HATIRLA_CEREZI] ?? '';
    if (!is_string($cerez) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $cerez, $m)) {
        return false;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT t.token_hash, t.created_at, u.lock_minutes, u.id, u.username, u.full_name, u.role, u.status, u.password_changed_at
            FROM remember_tokens t JOIN users u ON u.id = t.user_id
            WHERE t.selector = ? AND t.expires_at > ?
        ");
        $stmt->execute([$m[1], date('Y-m-d H:i:s')]);
        $kayit = $stmt->fetch();
    } catch (Exception $e) {
        sistemLogla("Beni hatırla kaydı okunamadı: " . $e->getMessage(), 'ERROR');
        return false;
    }
    if (!$kayit || !hash_equals($kayit['token_hash'], hash('sha256', $m[2]))
        || $kayit['status'] === 'inactive'
        || (!empty($kayit['password_changed_at']) && $kayit['password_changed_at'] > $kayit['created_at'])) {
        hatirlaSil();
        return false;
    }
    oturumAc($kayit);
    oturumaHatirlaBagla($m[1]);
    cihaziTani($kayit, '"Beni hatırla" kaydıyla');
    girisKaydet($kayit['id'], true, '"Beni hatırla" kaydıyla');
    if ($kayit['lock_minutes'] > 0) {
        uygulamayiKilitle(); // uygulama yeniden açılmış; hatırlanan cihazda da kilit sorulsun
    }
    sistemLogla("Beni Hatırla ile Giriş: {$kayit['username']}", 'AUTH');
    return true;
}

/** Doğrulanmış kullanıcı için yeni oturum başlatır. */
function oturumAc(array $kullanici) {
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['user_id'] = $kullanici['id'];
    $_SESSION['username'] = $kullanici['username'];
    $_SESSION['user_name'] = $kullanici['full_name'] ?? $kullanici['username'];
    $_SESSION['role'] = $kullanici['role'] ?? 'USER';
    $_SESSION['login_time'] = $_SESSION['son_islem'] = time();
    unset($_SESSION['kilitli'], $_SESSION['kilit_hata'], $_SESSION['pin_verified_until']);
    oturumKaydet($kullanici['id']);
}

function oturumuKapat() {
    global $pdo;
    if (!empty($_SESSION['oturum_id'])) {
        try {
            $pdo->prepare("DELETE FROM user_sessions WHERE id = ?")->execute([$_SESSION['oturum_id']]);
        } catch (Exception $e) {
            sistemLogla("Oturum kaydı silinemedi: " . $e->getMessage(), 'ERROR');
        }
    }
    $_SESSION = [];
    if (ini_get("session.use_cookies") && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

function oturumSahibi() {
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT u.id, u.username, u.email, u.full_name, u.role, u.status, u.password_changed_at,
                   u.totp_enabled_at, u.lock_minutes, os.last_seen
            FROM users u LEFT JOIN user_sessions os ON os.user_id = u.id AND os.id = ?
            WHERE u.id = ?
        ");
        $stmt->execute([$_SESSION['oturum_id'] ?? '', $_SESSION['user_id']]);
        return $stmt->fetch();
    } catch (PDOException $e) {
        if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
            throw $e;
        }
        // Yeni tablo veya sütunlar oluşturulamamış (ör. veritabanı yetkisi eksik): site yine de açılabilsin
        sistemLogla("Veritabanı güncellemesi eksik: " . $e->getMessage(), 'ERROR');
        $stmt = $pdo->prepare("SELECT id, username, email, full_name, role, status, password_changed_at, ? AS last_seen FROM users WHERE id = ?");
        $stmt->execute([tarihSaat(), $_SESSION['user_id']]);
        return $stmt->fetch();
    }
}

/**
 * Oturumu veritabanıyla karşılaştırır; rol ve durum her istekte güncellenir.
 * Sayfalar ve AJAX aynı kontrolü kullanır.
 *
 * @return string Geçerliyse '', değilse neden: 'login' | 'deleted' | 'inactive' | 'session_expired' | 'session_revoked' | 'locked' | 'error'
 *                'locked' dışındaki nedenlerde oturum kapatılmıştır.
 */
function oturumDogrula() {
    global $pdo;
    static $sonuc = null;
    if ($sonuc !== null) {
        return $sonuc;
    }
    if (!isset($_SESSION['user_id']) && !hatirlaIleGir()) {
        return $sonuc = 'login';
    }
    try {
        $kullanici = oturumSahibi();
    } catch (PDOException $e) {
        sistemLogla("Kullanıcı Doğrulama Hatası: " . $e->getMessage(), 'ERROR');
        return $sonuc = 'error';
    }

    if (!$kullanici) {
        $sonuc = 'deleted';
    } elseif ($kullanici['status'] === 'inactive') {
        $sonuc = 'inactive';
    } elseif (!empty($kullanici['password_changed_at'])
        && strtotime($kullanici['password_changed_at']) > (int)($_SESSION['login_time'] ?? 0)) {
        // Şifre, bu oturum açıldıktan sonra değişmiş
        sistemLogla("Şifre Değişimi Nedeniyle Oturum Düşürüldü: {$kullanici['username']} (ID: {$kullanici['id']})", 'SECURITY');
        $sonuc = 'session_expired';
    } elseif (isset($_SESSION['oturum_id']) && $kullanici['last_seen'] === null) {
        // Kaydı silinmiş oturum. Hatırlama kaydı duruyorsa uzaktan kapatılmamış, yalnızca yenilenmiştir
        unset($_SESSION['user_id'], $_SESSION['oturum_id']);
        if (hatirlaIleGir()) {
            return $sonuc = oturumuSurdur(oturumSahibi());
        }
        $sonuc = 'session_revoked';
    } else {
        if (!isset($_SESSION['oturum_id'])) {
            // Oturum listesi eklenmeden önce açılmış oturum
            cihaziTani($kullanici);
            oturumKaydet($kullanici['id']);
        } elseif (strtotime($kullanici['last_seen']) < time() - 300) {
            $pdo->prepare("UPDATE user_sessions SET last_seen = ?, ip_address = ? WHERE id = ?")
                ->execute([tarihSaat(), $_SERVER['REMOTE_ADDR'] ?? '', $_SESSION['oturum_id']]);
        }
        return $sonuc = oturumuSurdur($kullanici);
    }
    oturumuKapat();
    return $sonuc;
}

/** Geçerli oturumun bilgilerini yeniler; hareketsizlik kilidi gerekiyorsa 'locked' döndürür. */
function oturumuSurdur(array $kullanici) {
    $_SESSION['user_data'] = $kullanici;
    $_SESSION['role'] = $kullanici['role'] ?? 'USER';
    $sure = (int)($kullanici['lock_minutes'] ?? 0) * 60;
    // 90 saniye pay: sayfadaki hareketler sunucuya dakikada bir bildirilir
    if ($sure > 0 && time() - ($_SESSION['son_islem'] ?? time()) > $sure + 90) {
        uygulamayiKilitle();
    }
    if (!empty($_SESSION['kilitli'])) {
        return 'locked';
    }
    $_SESSION['son_islem'] = time();
    return '';
}

function girisKontrol() {
    $durum = oturumDogrula();
    if ($durum === '') {
        if (ikiAdimGerekliMi() && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'hesap-guvenligi.php') {
            guvenliYonlendir('hesap-guvenligi.php');
        }
        return;
    }
    if ($durum === 'locked') {
        $don = $_SERVER['REQUEST_METHOD'] === 'GET' ? basename($_SERVER['SCRIPT_NAME']) . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '') : 'index.php';
        guvenliYonlendir('kilit.php?don=' . rawurlencode($don));
    }
    if ($durum === 'error') {
        http_response_code(503);
        die('Oturumunuz şu anda doğrulanamıyor. Lütfen biraz sonra tekrar deneyin.');
    }
    guvenliYonlendir('login.php' . ($durum === 'login' ? '' : '?msg=' . $durum));
}

function adminKontrol() {
    girisKontrol();
    if (($_SESSION['role'] ?? 'USER') !== 'ADMIN') {
        sistemLogla("Yetkisiz Admin Sayfası Erişimi: " . ($_SESSION['username'] ?? 'Bilinmeyen'), 'SECURITY');
        guvenliYonlendir("index.php?msg=unauthorized");
    }
}

/**
 * Güvenli Yönlendirme (Header'lar gönderilmiş olsa bile JS/Meta ile yönlendirir, beyaz sayfa üretmez)
 */
function guvenliYonlendir($url) {
    if (!headers_sent()) {
        header("Location: " . $url);
        exit;
    }
    echo '<script nonce="' . cspNonce() . '">window.location.replace(' . json_encode($url, JSON_HEX_TAG) . ');</script>';
    echo '<noscript><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"></noscript>';
    exit;
}

// 8. AES-256 Şifreleme / Çözme Yardımcıları (Kullanıcı Adı & Şifre Saklama)
const SIFRE_GCM_ONEK = 'gcm1:';

function sifrelemeAnahtariAl($legacy = false) {
    static $anahtarlar = [];
    $tur = $legacy ? 'legacy' : 'pbkdf2';
    if (!isset($anahtarlar[$tur])) {
        // Sabit değerler yalnızca anahtarsız eski kurulumların kayıtlarını okuyabilmek içindir; bkz. sifrele()
        $secret = env('APP_SECRET_KEY', 'default_secret_key_32_characters');
        $salt   = env('MASTER_SALT', 'default_salt_string');
        $anahtarlar[$tur] = $legacy
            ? hash('sha256', $secret . $salt, true)
            : hash_pbkdf2('sha256', $secret, $salt, 10000, 32, true);
    }
    return $anahtarlar[$tur];
}

/** AES-256-GCM ile şifreler (değiştirilmiş veri çözülürken fark edilir). */
function sifrele($duzMetin) {
    $duzMetin = (string)$duzMetin;
    if ($duzMetin === '') return ['encrypted' => null, 'iv' => null];
    if (!env('APP_SECRET_KEY') || !env('MASTER_SALT')) {
        throw new RuntimeException('.env içinde APP_SECRET_KEY ve MASTER_SALT tanımlı değil; şifre kaydedilemez.');
    }
    $iv = random_bytes(12);
    $etiket = '';
    $sifreli = openssl_encrypt($duzMetin, 'aes-256-gcm', sifrelemeAnahtariAl(), OPENSSL_RAW_DATA, $iv, $etiket);
    if ($sifreli === false) {
        throw new RuntimeException('Şifreleme başarısız oldu.');
    }
    return [
        'encrypted' => SIFRE_GCM_ONEK . base64_encode($sifreli . $etiket),
        'iv'        => base64_encode($iv)
    ];
}

function sifreCoz($sifreliMetin, $iv) {
    if (empty($sifreliMetin) || empty($iv)) return '';
    if (str_starts_with($sifreliMetin, SIFRE_GCM_ONEK)) {
        $ham = (string)base64_decode(substr($sifreliMetin, strlen(SIFRE_GCM_ONEK)), true);
        $hamIv = (string)base64_decode($iv, true);
        if (strlen($ham) <= 16 || strlen($hamIv) !== 12) return '';
        $plain = openssl_decrypt(substr($ham, 0, -16), 'aes-256-gcm', sifrelemeAnahtariAl(), OPENSSL_RAW_DATA, $hamIv, substr($ham, -16));
        return $plain === false ? '' : $plain;
    }
    return sifreCozEski($sifreliMetin, $iv);
}

/** Önceki sürümlerin AES-256-CBC kayıtlarını çözer. */
function sifreCozEski($sifreliMetin, $iv) {
    $decodedSifreli = base64_decode($sifreliMetin, true);
    $decodedIv = base64_decode($iv, true);
    if ($decodedSifreli === false || $decodedIv === false || strlen($decodedIv) !== 16) {
        // Ham veri veya geçersiz IV durumunda uyarı vermeden dene
        $rawIv = (string)base64_decode($iv);
        if (strlen($rawIv) === 16) {
            $plain = @openssl_decrypt($sifreliMetin, 'AES-256-CBC', sifrelemeAnahtariAl(), 0, $rawIv);
            if ($plain !== false) return $plain;
            $plain = @openssl_decrypt($sifreliMetin, 'AES-256-CBC', sifrelemeAnahtariAl(true), 0, $rawIv);
            if ($plain !== false) return $plain;
        }
        return '';
    }
    // 1. Önce modern PBKDF2 anahtarı ile çözmeyi dene
    $plain = @openssl_decrypt($decodedSifreli, 'AES-256-CBC', sifrelemeAnahtariAl(), 0, $decodedIv);
    if ($plain === false) {
        $plain = @openssl_decrypt($sifreliMetin, 'AES-256-CBC', sifrelemeAnahtariAl(), 0, $decodedIv);
    }
    // 2. Başarısız olursa eski (SHA-256) anahtar ile çözmeyi dene (Mevcut kayıtlar için %100 kesintisiz uyumluluk)
    if ($plain === false || $plain === '') {
        $plain = @openssl_decrypt($decodedSifreli, 'AES-256-CBC', sifrelemeAnahtariAl(true), 0, $decodedIv);
        if ($plain === false) {
            $plain = @openssl_decrypt($sifreliMetin, 'AES-256-CBC', sifrelemeAnahtariAl(true), 0, $decodedIv);
        }
    }
    return $plain !== false ? $plain : '';
}

// 9. Master PIN Kontrolü (Dijital Şifreleri Görmek İçin)
/**
 * Master PIN'i (veya yerine giriş şifresini) doğrular. Hatalar bir gün boyunca toplanır; 5 hatada PIN 15 dakika
 * kilitlenir ve oturum kapatılır ki açık kalmış bir oturumdan PIN denenemesin.
 *
 * @return array ['hata' => '' | metin, 'cikis' => oturum kapatıldı mı]
 */
function masterPinDogrula($userId, $pin) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT locked_until FROM pin_attempts WHERE user_id = ? AND locked_until > ?");
    $stmt->execute([$userId, tarihSaat()]);
    $kilit = $stmt->fetchColumn();
    if ($kilit) {
        return ['hata' => 'Çok fazla hatalı PIN denemesi yapıldı. ' . ceil((strtotime($kilit) - time()) / 60) . ' dakika sonra tekrar deneyin.', 'cikis' => false];
    }
    // Deneme, PIN kontrol edilmeden önce sayılır ki aynı anda gönderilen istekler sınırı aşamasın
    $deneme = denemeArtir('pin_attempts', 'user_id', $userId, 5, 900, 86400)['sayi'];
    if ($deneme <= 5) {
        $stmt = $pdo->prepare("SELECT password, master_pin_hash FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $k = $stmt->fetch();
        if ($k && $pin !== '' && ((!empty($k['master_pin_hash']) && password_verify($pin, $k['master_pin_hash'])) || password_verify($pin, $k['password']))) {
            $pdo->prepare("DELETE FROM pin_attempts WHERE user_id = ?")->execute([$userId]);
            return ['hata' => '', 'cikis' => false];
        }
        if ($deneme < 5) {
            return ['hata' => 'Master PIN hatalı. Kalan deneme: ' . (5 - $deneme), 'cikis' => false];
        }
        sistemLogla("Master PIN 5 kez hatalı girildi, oturum kapatıldı: User ID {$userId}", 'SECURITY');
        guvenlikPostasi($userId, 'Hatalı Master PIN denemeleri', 'Hesabınız açıkken Master PIN 5 kez hatalı girildi. PIN 15 dakika kilitlendi ve o cihazdaki oturum kapatıldı.');
    }
    hatirlaSil();
    oturumuKapat();
    return ['hata' => 'Master PIN 5 kez hatalı girildi. Güvenliğiniz için oturum kapatıldı.', 'cikis' => true];
}

/** Kayıtlı şifreleri 15 dakika boyunca görüntülenebilir yapar. */
function kasayiAc() {
    $_SESSION['pin_verified_until'] = time() + 900;
}

function masterPinAktifMi() {
    return isset($_SESSION['pin_verified_until']) && $_SESSION['pin_verified_until'] > time();
}

function kullaniciSifreGorebilirMi($subscriptionId, $userId, $userRole = 'USER') {
    global $pdo;
    // 1. Yönetici ise her zaman görüntüleyebilir
    if ($userRole === 'ADMIN') return true;

    try {
        // 2. Aboneliği oluşturan veya ödeyen kişi ise
        $stmt = $pdo->prepare("SELECT user_id, payer_user_id FROM subscriptions WHERE id = ?");
        $stmt->execute([$subscriptionId]);
        $sub = $stmt->fetch();
        if ($sub && ($sub['user_id'] == $userId || $sub['payer_user_id'] == $userId)) {
            return true;
        }

        // 3. Erişim izni verilen üyeler arasında mı?
        $stmtAcc = $pdo->prepare("SELECT id FROM subscription_access WHERE subscription_id = ? AND user_id = ? AND can_view_credentials = 1");
        $stmtAcc->execute([$subscriptionId, $userId]);
        return ($stmtAcc->rowCount() > 0);
    } catch (Exception $e) {
        return false;
    }
}

// 9.1 Konum & Mekan Yetki Kontrolü
function kullaniciKonumGorebilirMi($locationId, $userId, $userRole = 'USER') {
    global $pdo;
    if (empty($locationId)) return true; // Genel / Mekansız
    if ($userRole === 'ADMIN') return true;

    // 1. Kullanıcı mekanın sahibi mi?
    $stmt = $pdo->prepare("SELECT 1 FROM locations WHERE id = ? AND user_id = ?");
    $stmt->execute([$locationId, $userId]);
    if ($stmt->fetchColumn()) {
        return true;
    }

    // 2. location_access tablosunda yetkisi var mı?
    $stmtAcc = $pdo->prepare("SELECT 1 FROM location_access WHERE location_id = ? AND user_id = ?");
    $stmtAcc->execute([$locationId, $userId]);
    return (bool)$stmtAcc->fetchColumn();
}

// 9.2 Kullanıcının Yetkili Olduğu Konumları Getir
function kullaniciKonumlariGetir($userId, $userRole = 'USER') {
    global $pdo;
    if ($userRole === 'ADMIN') {
        return $pdo->query("SELECT * FROM locations ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    $stmt = $pdo->prepare("
        SELECT DISTINCT l.* FROM locations l 
        LEFT JOIN location_access la ON l.id = la.location_id 
        WHERE l.user_id = ? OR la.user_id = ? 
        ORDER BY l.id ASC
    ");
    $stmt->execute([$userId, $userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 9.3 Mekana / Konuma Uygun Kategori Türlerini Döndür
function mekanKategoriTurleri($locationOrId) {
    global $pdo;
    
    // Sistemde tanımlı tüm bağlı türleri dinamik al (istek başına bir kez)
    static $kayitliTurler = null;
    $allRegisteredTypes = $kayitliTurler ?? ['digital', 'utility', 'telecom', 'insurance', 'bes', 'vehicle', 'general', 'tax'];
    try {
        if ($kayitliTurler === null) {
            $dbTypes = $pdo->query("SELECT type_key FROM category_types ORDER BY sort_order ASC")->fetchAll(PDO::FETCH_COLUMN);
            $kayitliTurler = $dbTypes ?: $allRegisteredTypes;
            $allRegisteredTypes = $kayitliTurler;
        }
    } catch (Exception $e) {}

    if (empty($locationOrId)) {
        return $allRegisteredTypes;
    }

    $loc = is_array($locationOrId) ? $locationOrId : null;
    if (!$loc && is_numeric($locationOrId)) {
        $stmt = $pdo->prepare("SELECT * FROM locations WHERE id = ?");
        $stmt->execute([(int)$locationOrId]);
        $loc = $stmt->fetch();
    }
    if (!$loc) {
        return $allRegisteredTypes;
    }

    $icon = strtolower($loc['icon'] ?? '');
    $cleanName = str_replace(['İ', 'I', 'ı'], ['i', 'i', 'i'], $loc['name'] ?? '');
    $cleanName = mb_strtolower($cleanName, 'UTF-8');

    // 1. Vergi / Maliye / Harç / KDV (İkon veya Mekan Adı)
    if ($icon === 'tax' || strpos($icon, '💰') !== false || strpos($cleanName, 'vergi') !== false || strpos($cleanName, 'maliye') !== false || 
        strpos($cleanName, 'harc') !== false || strpos($cleanName, 'harç') !== false || 
        strpos($cleanName, 'kdv') !== false || strpos($cleanName, 'stopaj') !== false || 
        strpos($cleanName, 'tax') !== false) {
        return ['tax', 'vergi'];
    }

    // 2. Ev / Fiziksel / Konut / Ofis / Şehirler (İstanbul, Sakarya vb.) -> Ev Faturaları & Telekom
    if (in_array($icon, ['home', 'building', 'sun', '🏠', '🏡', '🏢', '🏖️']) || 
        strpos($cleanName, 'ev') !== false || strpos($cleanName, 'konut') !== false || 
        strpos($cleanName, 'daire') !== false || strpos($cleanName, 'apartman') !== false ||
        strpos($cleanName, 'istanbul') !== false || strpos($cleanName, 'sakarya') !== false ||
        strpos($cleanName, 'ofis') !== false || strpos($cleanName, 'yazlık') !== false ||
        strpos($cleanName, 'yazlik') !== false) {
        return ['utility', 'telecom'];
    }

    // 3. Dijital / Bulut / Servis
    if (in_array($icon, ['globe', 'cloud', '💻', '🌐', '☁️']) || strpos($cleanName, 'dijital') !== false || strpos($cleanName, 'digital') !== false || strpos($cleanName, 'online') !== false || strpos($cleanName, 'bulut') !== false) {
        return ['digital'];
    }

    // 4. Sigorta / Poliçe / Kasko
    if (in_array($icon, ['shield', '🛡️', '🛡']) || strpos($cleanName, 'sigorta') !== false || strpos($cleanName, 'kasko') !== false || strpos($cleanName, 'poliçe') !== false || strpos($cleanName, 'police') !== false || strpos($cleanName, 'dask') !== false) {
        return ['insurance'];
    }

    // 5. Bireysel Emeklilik (BES) / Finans
    if (in_array($icon, ['chart', 'trending-up', '📈', '📊']) || strpos($cleanName, 'bes') !== false || strpos($cleanName, 'emeklilik') !== false || strpos($cleanName, 'fon') !== false) {
        return ['bes'];
    }

    // 6. Araç / Taşıt
    if (in_array($icon, ['car', '🚗', '🚙', '🚘']) || strpos($cleanName, 'araç') !== false || strpos($cleanName, 'arac') !== false || strpos($cleanName, 'araba') !== false || strpos($cleanName, 'taşıt') !== false || strpos($cleanName, 'tasit') !== false) {
        return ['vehicle'];
    }

    // 7. Özel Tanımlı Bağlı Tür Eşleşmesi (category_types tablosundan dinamik kontrol)
    try {
        $checkCustom = $pdo->prepare("SELECT type_key FROM category_types WHERE LOWER(type_key) = ? OR LOWER(name) LIKE ?");
        $checkCustom->execute([$cleanName, "%{$cleanName}%"]);
        $customType = $checkCustom->fetchColumn();
        if ($customType) {
            return [$customType, 'general'];
        }
    } catch (Exception $e) {}

    return $allRegisteredTypes;
}

// 10. Formatlayıcılar
function paraFormat($tutar, $paraBirimi = 'TRY') {
    $semboller = [
        'TRY' => '₺',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£'
    ];
    $sembol = $semboller[$paraBirimi] ?? preg_replace('/[^A-Za-z]/', '', (string)$paraBirimi);
    return number_format((float)$tutar, 2, ',', '.') . ' ' . $sembol;
}

/** Ödeme periyodunun bir yılda kaç kez tekrarlandığı */
function yillikOdemeSayisi($periyot) {
    $sayilar = ['annual' => 1, 'semi_annual' => 2, 'quarterly' => 4, 'one_time' => 0];
    return $sayilar[$periyot] ?? 12;
}

/**
 * subscriptions tablosundaki bir tutarı aylığa çeviren SQL ifadesi.
 * Sorguda s (subscriptions), c (categories) ve ins (subscription_insurance_details) takma adları bulunmalıdır.
 */
function aylikTutarSql($kolon = 's.price', $taksitKolonu = 'ins.installment_amount') {
    return "CASE
        WHEN c.type = 'insurance' AND ins.payment_type = 'installment' AND COALESCE(ins.installment_amount, 0) > 0 THEN {$taksitKolonu}
        WHEN s.billing_cycle = 'annual' THEN {$kolon} / 12
        WHEN s.billing_cycle = 'quarterly' THEN {$kolon} / 3
        WHEN s.billing_cycle = 'semi_annual' THEN {$kolon} / 6
        WHEN s.billing_cycle = 'one_time' THEN 0
        ELSE {$kolon} END";
}

/**
 * Aktif aboneliklerin aylık tutarlarını gruplayıp para birimlerini ayrı ayrı toplar.
 * Farklı para birimleri tek sayıda toplanamayacağı için sonuç [grup => ['TRY' => .., 'USD' => ..]] biçimindedir.
 *
 * @param string $grupSql Gruplanacak ifade, ör. s.location_id
 * @param string $kosulSql " AND ..." biçiminde ek koşul
 */
function aylikDovizToplamlari($grupSql, $kosulSql = '', array $parametreler = []) {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT {$grupSql} as grup, s.currency, SUM(" . aylikTutarSql() . ") as toplam
        FROM subscriptions s
        LEFT JOIN categories c ON s.category_id = c.id
        LEFT JOIN subscription_insurance_details ins ON s.id = ins.subscription_id
        WHERE s.status = 'active' {$kosulSql}
        GROUP BY grup, s.currency
        ORDER BY FIELD(s.currency, 'GBP', 'EUR', 'USD', 'TRY') DESC
    ");
    $stmt->execute($parametreler);
    $sonuc = [];
    foreach ($stmt->fetchAll() as $satir) {
        $sonuc[(string)$satir['grup']][$satir['currency'] ?: 'TRY'] = (float)$satir['toplam'];
    }
    return $sonuc;
}

/** ['TRY' => 100, 'USD' => 20] → "100,00 ₺ + 20,00 $" */
function dovizMetni($toplamlar) {
    $parcalar = [];
    foreach ((array)$toplamlar as $birim => $tutar) {
        if ((float)$tutar > 0) {
            $parcalar[] = paraFormat($tutar, $birim);
        }
    }
    return $parcalar ? implode(' + ', $parcalar) : paraFormat(0);
}

function tarihFormat($tarih, $format = 'd.m.Y') {
    if (empty($tarih) || $tarih === '0000-00-00') return '-';
    $ts = strtotime($tarih);
    return $ts ? date($format, $ts) : '-';
}

function kalanGunHesapla($hedefTarih) {
    if (empty($hedefTarih)) return null;
    $bugun = new DateTime('today');
    $hedef = new DateTime($hedefTarih);
    $fark = (int)$bugun->diff($hedef)->format('%r%a');
    return $fark;
}

// 10.4. Abonelik Fiyat & Zam Geçmişini Getir
function abonelikFiyatGecmisi($subscriptionId) {
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT h.*, u.full_name as user_name
            FROM subscription_price_history h
            LEFT JOIN users u ON h.user_id = u.id
            WHERE h.subscription_id = ?
            ORDER BY h.changed_at DESC, h.id DESC
        ");
        $stmt->execute([(int)$subscriptionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// 10.5. Aboneliğin Son 1 Yıldaki Fiyat Değişimini Hesapla
function abonelikSon1YilZamOrani($subscriptionId, $currentPrice) {
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            SELECT old_price, new_price, changed_at 
            FROM subscription_price_history 
            WHERE subscription_id = ? AND changed_at >= DATE_SUB(NOW(), INTERVAL 1 YEAR)
            ORDER BY changed_at ASC, id ASC
            LIMIT 1
        ");
        $stmt->execute([(int)$subscriptionId]);
        $firstChange = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($firstChange && (float)$firstChange['old_price'] > 0) {
            $basePrice = (float)$firstChange['old_price'];
            $current = (float)$currentPrice;
            $diff = $current - $basePrice;
            if (abs($diff) >= 0.01) {
                $pct = round(($diff / $basePrice) * 100, 1);
                return [
                    'has_hike' => true,
                    'percentage' => $pct,
                    'is_increase' => ($pct > 0),
                    'base_price' => $basePrice,
                    'current_price' => $current,
                    'start_date' => $firstChange['changed_at']
                ];
            }
        }
    } catch (Exception $e) {}
    return ['has_hike' => false];
}

// 10.6. Atıl Abonelik ve Tasarruf Dedektörü: İptal Edilebilecek / Tasarruf Sağlanabilecek Servisleri Listele
function tasarrufOnerileriniGetir($userId = null, $isAdmin = false, $locationId = null) {
    global $pdo;
    $items = [];
    $savingsByCurrency = [];

    try {
        $locSql = "";
        $params = [];
        if (!empty($locationId)) {
            $locSql = " AND s.location_id = ? ";
            $params[] = (int)$locationId;
        }

        $authSql = "";
        if (!$isAdmin && !empty($userId)) {
            $authSql = " AND (s.user_id = ? OR s.payer_user_id = ? OR EXISTS (SELECT 1 FROM subscription_access sa WHERE sa.subscription_id = s.id AND sa.user_id = ?)) ";
            $params[] = (int)$userId;
            $params[] = (int)$userId;
            $params[] = (int)$userId;
        }

        // 1. Dondurulmuş / Askıya Alınmış Abonelikler (Atıl Servisler)
        $qPaused = "
            SELECT s.id, s.title, s.price, s.currency, s.billing_cycle, s.status, s.icon, s.color,
                   c.name as category_name, c.type as category_type
            FROM subscriptions s
            LEFT JOIN categories c ON s.category_id = c.id
            WHERE s.status = 'paused' {$locSql} {$authSql}
            ORDER BY s.price DESC
        ";
        $stmtP = $pdo->prepare($qPaused);
        $stmtP->execute($params);
        while ($row = $stmtP->fetch(PDO::FETCH_ASSOC)) {
            $price = (float)$row['price'];
            $curr = $row['currency'] ?: 'TRY';
            $mult = yillikOdemeSayisi($row['billing_cycle']);
            $annualSavings = $price * $mult;
            if ($annualSavings > 0) {
                $savingsByCurrency[$curr] = ($savingsByCurrency[$curr] ?? 0) + $annualSavings;
                $items[] = [
                    'id' => (int)$row['id'],
                    'title' => $row['title'],
                    'category_name' => $row['category_name'] ?: 'Abonelik',
                    'icon' => $row['icon'] ?: 'pause-circle',
                    'color' => $row['color'] ?: 'amber',
                    'type' => 'paused',
                    'badge' => '⏸️ Dondurulmuş (Atıl)',
                    'badge_class' => 'bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20',
                    'annual_savings' => $annualSavings,
                    'currency' => $curr,
                    'recommendation' => 'Bu servis dondurulmuş / atıl durumda. Tamamen iptal ederseniz yılda ' . paraFormat($annualSavings, $curr) . ' tasarruf edersiniz.',
                    'can_cancel_direct' => true
                ];
            }
        }

        // 2. Deneme Süresi Bitmek Üzere veya Yeni Dolmuş Olanlar (Tasarruf Fırsatı)
        $qTrial = "
            SELECT s.id, s.title, s.price, s.currency, s.billing_cycle, s.trial_end_date, s.icon, s.color,
                   c.name as category_name,
                   DATEDIFF(s.trial_end_date, CURRENT_DATE) as gun_farki
            FROM subscriptions s
            LEFT JOIN categories c ON s.category_id = c.id
            WHERE s.status = 'active' AND s.is_trial = 1
              AND s.trial_end_date IS NOT NULL
              AND s.trial_end_date <= DATE_ADD(CURRENT_DATE, INTERVAL 7 DAY)
              {$locSql} {$authSql}
            ORDER BY s.trial_end_date ASC
        ";
        $stmtT = $pdo->prepare($qTrial);
        $stmtT->execute($params);
        while ($row = $stmtT->fetch(PDO::FETCH_ASSOC)) {
            $price = (float)$row['price'];
            $curr = $row['currency'] ?: 'TRY';
            $mult = yillikOdemeSayisi($row['billing_cycle']);
            $annualSavings = $price * $mult;
            $gunFarki = (int)$row['gun_farki'];
            $sureMetin = ($gunFarki < 0) ? abs($gunFarki) . ' gün önce doldu' : ($gunFarki === 0 ? 'bugün doluyor' : $gunFarki . ' gün kaldı');
            if ($annualSavings > 0) {
                $savingsByCurrency[$curr] = ($savingsByCurrency[$curr] ?? 0) + $annualSavings;
                $items[] = [
                    'id' => (int)$row['id'],
                    'title' => $row['title'],
                    'category_name' => $row['category_name'] ?: 'Deneme Sürümü',
                    'icon' => $row['icon'] ?: 'clock',
                    'color' => $row['color'] ?: 'purple',
                    'type' => 'trial_ending',
                    'badge' => '⏳ Deneme Bitişi (' . $sureMetin . ')',
                    'badge_class' => 'bg-purple-500/10 text-purple-600 dark:text-purple-400 border border-purple-500/20',
                    'annual_savings' => $annualSavings,
                    'currency' => $curr,
                    'recommendation' => 'Deneme süresi ' . $sureMetin . '. Kullanmayacaksanız iptal ederek yılda ' . paraFormat($annualSavings, $curr) . ' tasarruf edebilirsiniz.',
                    'can_cancel_direct' => true
                ];
            }
        }

        // 3. Taahhüt Bitişi Yaklaşan ve Taahhütsüz Fiyatı Yüksek Olanlar (Zam Önleme Tasarrufu)
        $qComm = "
            SELECT s.id, s.title, s.price, s.currency, s.icon, s.color,
                   tel.post_commitment_price, tel.commitment_end, tel.operator_name,
                   c.name as category_name,
                   DATEDIFF(tel.commitment_end, CURRENT_DATE) as gun_farki
            FROM subscriptions s
            JOIN subscription_telecom_details tel ON s.id = tel.subscription_id
            LEFT JOIN categories c ON s.category_id = c.id
            WHERE s.status = 'active'
              AND tel.commitment_end IS NOT NULL
              AND tel.commitment_end <= DATE_ADD(CURRENT_DATE, INTERVAL 30 DAY)
              AND tel.post_commitment_price > s.price
              {$locSql} {$authSql}
            ORDER BY tel.commitment_end ASC
        ";
        $stmtC = $pdo->prepare($qComm);
        $stmtC->execute($params);
        while ($row = $stmtC->fetch(PDO::FETCH_ASSOC)) {
            $oldP = (float)$row['price'];
            $newP = (float)$row['post_commitment_price'];
            $fark = $newP - $oldP;
            $curr = $row['currency'] ?: 'TRY';
            $annualRisk = $fark * 12;
            $gunFarki = (int)$row['gun_farki'];
            $sureMetin = ($gunFarki < 0) ? abs($gunFarki) . ' gün önce doldu' : ($gunFarki === 0 ? 'bugün bitiyor' : $gunFarki . ' gün kaldı');
            if ($annualRisk > 0) {
                $savingsByCurrency[$curr] = ($savingsByCurrency[$curr] ?? 0) + $annualRisk;
                $items[] = [
                    'id' => (int)$row['id'],
                    'title' => $row['title'],
                    'category_name' => $row['operator_name'] ?: 'Telekom',
                    'icon' => $row['icon'] ?: 'wifi',
                    'color' => $row['color'] ?: 'rose',
                    'type' => 'commitment_ending',
                    'badge' => '⚡ Taahhüt Zammı Riski (' . $sureMetin . ')',
                    'badge_class' => 'bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20',
                    'annual_savings' => $annualRisk,
                    'currency' => $curr,
                    'recommendation' => 'Taahhüt bitince fiyat ' . paraFormat($newP, $curr) . ' olacak. Yenileme veya iptal ile yılda ' . paraFormat($annualRisk, $curr) . ' ek maliyeti önleyebilirsiniz.',
                    'can_cancel_direct' => false
                ];
            }
        }

    } catch (Exception $e) {
        sistemLogla("Tasarruf önerileri hesaplama hatası: " . $e->getMessage(), 'ERROR');
    }

    return [
        'total_annual_savings' => $savingsByCurrency,
        'count' => count($items),
        'items' => $items
    ];
}

// 10.7. Form girdisi yardımcıları
/** "1.250,50", "1250.50" ve binlik ayraçlı "1.250" biçimlerini okur; geçersizse null döner. */
function tutarOku($deger) {
    $deger = preg_replace('/\s|\xC2\xA0/', '', is_scalar($deger) ? (string)$deger : '');
    if (strpos($deger, ',') !== false) {
        $deger = str_replace(',', '.', str_replace('.', '', $deger));
    } elseif (preg_match('/^[1-9]\d{0,2}(\.\d{3})+$/', $deger)) {
        $deger = str_replace('.', '', $deger);
    }
    return preg_match('/^\d{1,8}(\.\d+)?$/', $deger) ? round((float)$deger, 2) : null;
}

/**
 * Formdaki isteğe bağlı tutar alanı: boşsa null döner.
 * @throws RuntimeException Yazılan değer tutar değilse, kullanıcıya gösterilebilir mesajla
 */
function tutarAlani($ad, $etiket) {
    $ham = trim(is_scalar($_POST[$ad] ?? '') ? (string)($_POST[$ad] ?? '') : '');
    if ($ham === '') {
        return null;
    }
    $tutar = tutarOku($ham);
    if ($tutar === null) {
        throw new RuntimeException("{$etiket} geçerli bir tutar olmalı (örn. 1.250,50).");
    }
    return $tutar;
}

/** Kategorinin formda ve listelerde kullanılan türü (vergi adlı kategoriler 'tax' sayılır, MTV hariç) */
function kategoriTuru(array $kategori) {
    $metin = mb_strtolower(str_replace(['İ', 'I'], ['i', 'ı'], $kategori['name'] . ' ' . ($kategori['slug'] ?? '')), 'UTF-8');
    if (!preg_match('/motorlu|mtv/u', $metin) && preg_match('/vergi|maliye|\bgss\b/u', $metin)) {
        return 'tax';
    }
    return $kategori['type'] === 'vergi' ? 'tax' : ($kategori['type'] ?: 'general');
}

function secenekDogrula($deger, array $izinliler, $varsayilan) {
    return in_array($deger, $izinliler, true) ? $deger : $varsayilan;
}

/** Yalnızca http/https adreslerini kabul eder; javascript: gibi adresler için boş döner. */
function guvenliUrl($url) {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (!preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url)) {
        $url = 'https://' . ltrim($url, '/');
    }
    return preg_match('#^https?://[^\s/]#i', $url) ? $url : '';
}

/** Düğmeyi assets/app.js üzerinden bir sayfa fonksiyonuna bağlayan öznitelikler (satır içi onclick yerine) */
function jsIslem($fonksiyon, array $parametreler = []) {
    return 'data-islem="' . htmlspecialchars($fonksiyon, ENT_QUOTES, 'UTF-8') . '" data-parametre="'
        . htmlspecialchars(json_encode($parametreler, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8') . '"';
}

/**
 * Formdan gelen poliçe/fatura belgesini kaydeder.
 * @return array|null ['file' => ..., 'name' => ...]; dosya seçilmediyse null
 * @throws RuntimeException Kullanıcıya gösterilebilir hata mesajıyla
 */
function belgeYukle($dosya) {
    if (!is_array($dosya) || !is_int($dosya['error'] ?? null) || $dosya['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (in_array($dosya['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $dosya['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('Yüklenen poliçe/sözleşme dosyası izin verilen boyutu (en fazla 10 MB) aşıyor.');
    }
    if ($dosya['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Belge yüklenemedi. Lütfen tekrar deneyin.');
    }
    $uzanti = strtolower(pathinfo($dosya['name'], PATHINFO_EXTENSION));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($dosya['tmp_name']);
    if (!in_array($uzanti, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)
        || !in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new RuntimeException('Yalnızca PDF, JPG, PNG ve WEBP formatında poliçe veya sözleşme belgeleri yüklenebilir.');
    }
    $ad = 'uploads/documents/doc_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $uzanti;
    if (!is_dir(__DIR__ . '/uploads/documents')) {
        guvenlikDosyalariniOlustur();
    }
    if (!move_uploaded_file($dosya['tmp_name'], __DIR__ . '/' . $ad)) {
        throw new RuntimeException('Belge sunucuya kaydedilirken bir hata oluştu.');
    }
    return ['file' => $ad, 'name' => mb_substr($dosya['name'], 0, 255)];
}

function belgeSil($dosya) {
    if (!empty($dosya)) {
        $yol = realpath(__DIR__ . '/' . ltrim($dosya, '/\\'));
        $kok = realpath(__DIR__ . '/uploads/documents');
        if ($yol && $kok && strpos($yol, $kok . DIRECTORY_SEPARATOR) === 0) {
            @unlink($yol);
        }
    }
}

/**
 * Kredi kartını veya banka hesabını siler ve aboneliklerdeki bağlantısını kaldırır.
 * Kayıt kullanıcıya ait değilse hiçbir şeyi değiştirmez ve false döner.
 */
function odemeAraciSil($tur, $id, $userId, $isAdmin = false) {
    global $pdo;
    list($tablo, $kolon) = $tur === 'credit_card'
        ? ['credit_cards', 'credit_card_id']
        : ['payment_methods', 'payment_method_id'];

    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare("DELETE FROM {$tablo} WHERE id = ?" . ($isAdmin ? '' : ' AND user_id = ?'));
        $del->execute($isAdmin ? [$id] : [$id, $userId]);
        $silindi = $del->rowCount() > 0;
        if ($silindi) {
            $pdo->prepare("UPDATE subscriptions SET {$kolon} = NULL WHERE {$kolon} = ?")->execute([$id]);
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
    if (!$silindi) {
        sistemLogla("Yetkisiz ödeme aracı silme girişimi engellendi: {$tablo} ID {$id}, User ID {$userId}", 'SECURITY');
    }
    return $silindi;
}

// 11. CSP NONCE
$cspNonce = cspNonce();
