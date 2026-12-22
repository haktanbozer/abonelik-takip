<?php
/**
 * Abonelik ve Fatura Takip Sistemi - Ortak güvenlik katmanı
 *
 * Veritabanına veya .env dosyasına ihtiyaç duymaz; db.php, install.php ve error.php tarafından yüklenir.
 */

if (PHP_VERSION_ID < 70300) {
    http_response_code(500);
    die('Bu uygulama PHP 7.3 veya daha yeni bir sürüm gerektirir. Sunucunuzdaki sürüm: ' . PHP_VERSION);
}

// --- PHP 8 fonksiyonlarının eski sürümler için karşılıkları ---
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

/** Yeni belirlenen giriş şifreleri için en az karakter sayısı. */
const SIFRE_MIN_UZUNLUK = 8;

function httpsMi() {
    return (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Bu istek için üretilen CSP nonce değeri. */
function cspNonce() {
    static $nonce = null;
    if ($nonce === null) {
        $nonce = bin2hex(random_bytes(16));
    }
    return $nonce;
}

function guvenlikBasliklariGonder() {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . cspNonce() . "'; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; "
        . "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'"
    );
    if (httpsMi()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

/** .env konumu. Sunucuda ABONELIK_ENV_PATH tanımlıysa web kökü dışındaki dosya kullanılır. */
function envDosyaYolu() {
    $ozel = $_SERVER['ABONELIK_ENV_PATH'] ?? getenv('ABONELIK_ENV_PATH');
    return (is_string($ozel) && $ozel !== '') ? $ozel : __DIR__ . '/.env';
}

/**
 * Web kökündeki hassas dosya ve klasörleri koruyan dosyaları, yoksa oluşturur.
 * (Nokta ile başlayan dosyalar elle/FTP ile yüklemede kolayca atlandığı için gereklidir.)
 */
function guvenlikDosyalariniOlustur() {
    $yasak = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
           . "<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n";
    $kok = "# Hassas dosyalar web üzerinden okunamaz\n"
         . "<FilesMatch \"(^\\.|\\.(env|sql|log|md|ini|bat|sh|lock|bak|example)$|^(LICENSE|tailwind\\.config\\.js|migrations\\.php|guvenlik\\.php)$)\">\n"
         . preg_replace('/^/m', '    ', rtrim($yasak)) . "\n</FilesMatch>\n\n"
         . "<IfModule mod_alias.c>\n    RedirectMatch 404 \"/\\.git(/|$)\"\n</IfModule>\n";

    $dosyalar = [__DIR__ . '/.htaccess' => $kok];
    foreach (['logs', 'sessions', 'uploads/documents'] as $klasor) {
        $yol = __DIR__ . '/' . $klasor;
        if (!is_dir($yol)) {
            @mkdir($yol, 0750, true);
        }
        $dosyalar[$yol . '/.htaccess'] = $yasak;
        // Dizin listelemeyi her web sunucusunda engeller
        $dosyalar[$yol . '/index.html'] = '';
    }
    foreach ($dosyalar as $yol => $icerik) {
        if (!file_exists($yol)) {
            @file_put_contents($yol, $icerik);
        }
    }
}
