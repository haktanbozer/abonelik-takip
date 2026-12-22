<?php
/**
 * Hesap güvenliği: deneme sayaçları, açık oturumlar, tanınan cihazlar, iki adımlı giriş (TOTP) ve passkey.
 * db.php tarafından yüklenir.
 */
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit;
}

const CIHAZ_CEREZI = 'ABONELIK_CIHAZ';
const IKI_ADIM_SURE = 300;     // şifreden sonra kodu girmek için saniye
const KURTARMA_KODU_ADEDI = 10;

function tarihSaat($zaman = null) {
    return date('Y-m-d H:i:s', $zaman ?? time());
}

function base64url($ham) {
    return rtrim(strtr(base64_encode($ham), '+/', '-_'), '=');
}

function base64urlCoz($metin) {
    return is_string($metin) ? (string)base64_decode(strtr($metin, '-_', '+/'), true) : '';
}

// --- Deneme sayaçları ---

/** $pencere saniye içindeki denemeyi bir artırır; sınıra ulaşınca kilitler. Eşzamanlı isteklerde de doğru sayar. */
function denemeArtir($tablo, $anahtarKolonu, $anahtar, $sinir, $kilitSaniye, $pencere = 900) {
    global $pdo;
    $simdi = tarihSaat();
    // Atamalar soldan sağa işlenir: locked_until, attempts sütununun yeni değerini görür
    $pdo->prepare("
        INSERT INTO `{$tablo}` (`{$anahtarKolonu}`, attempts, last_attempt, locked_until) VALUES (?, 1, ?, NULL)
        ON DUPLICATE KEY UPDATE
            attempts = IF(locked_until > ? OR (locked_until IS NULL AND last_attempt > ?), attempts + 1, 1),
            locked_until = IF(locked_until > ?, locked_until, IF(attempts >= ?, ?, NULL)),
            last_attempt = ?
    ")->execute([$anahtar, $simdi, $simdi, tarihSaat(time() - $pencere), $simdi, $sinir, tarihSaat(time() + $kilitSaniye), $simdi]);
    $stmt = $pdo->prepare("SELECT attempts, locked_until FROM `{$tablo}` WHERE `{$anahtarKolonu}` = ?");
    $stmt->execute([$anahtar]);
    $kayit = $stmt->fetch();
    return ['sayi' => (int)$kayit['attempts'], 'kilitli' => $kayit['locked_until'] !== null];
}

function ipHatasiKaydet($ad) {
    global $pdo;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $d = denemeArtir('login_attempts', 'ip_address', $ip, 5, 900);
    $pdo->prepare("UPDATE login_attempts SET username = ? WHERE ip_address = ?")->execute([mb_substr($ad, 0, 50, 'UTF-8'), $ip]);
    return $d;
}

function hesapKilitliMi($hash) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT 1 FROM account_login_attempts WHERE account_hash = ? AND locked_until > ?");
    $stmt->execute([$hash, tarihSaat()]);
    return (bool)$stmt->fetchColumn();
}

function hesapAnahtari($userId) {
    return hash('sha256', 'id:' . $userId);
}

function denemeleriSil($hash) {
    global $pdo;
    $pdo->prepare("DELETE FROM account_login_attempts WHERE account_hash = ?")->execute([$hash]);
}

/** Güvenlik ayarları için oturum sahibinin şifresini sorar. Hata metni veya '' döner. */
function sifreOnayi($userId, $sifre) {
    global $pdo;
    $hash = hesapAnahtari($userId);
    if (hesapKilitliMi($hash)) {
        return 'Çok fazla hatalı deneme yapıldı. Birkaç dakika sonra tekrar deneyin.';
    }
    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    if (is_string($sifre) && $sifre !== '' && password_verify($sifre, (string)$stmt->fetchColumn())) {
        return '';
    }
    denemeArtir('account_login_attempts', 'account_hash', $hash, 20, 300);
    return 'Giriş şifreniz hatalı.';
}

// --- Açık oturumlar ---

/** Tarayıcı kimliğinden okunur cihaz adı: "iPhone · Safari" */
function cihazAdi($ua) {
    $bul = function ($liste, $yoksa) use ($ua) {
        foreach ($liste as $desen => $ad) {
            if (preg_match('~' . $desen . '~i', $ua)) {
                return $ad;
            }
        }
        return $yoksa;
    };
    $sistem = $bul(['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'CrOS' => 'ChromeOS', 'Macintosh' => 'Mac', 'Linux' => 'Linux'], 'Bilinmeyen cihaz');
    $tarayici = $bul(['Edg(e|A|iOS)?/' => 'Edge', 'OPR/|Opera' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox|FxiOS' => 'Firefox', 'Chrome|CriOS' => 'Chrome', 'Safari' => 'Safari'], '');
    return $sistem . ($tarayici !== '' ? ' · ' . $tarayici : '');
}

function oturumKaydet($userId) {
    global $pdo;
    $id = bin2hex(random_bytes(16));
    try {
        // Süresi dolmuş, artık açılamayacak oturumlar
        $pdo->prepare("
            DELETE os FROM user_sessions os LEFT JOIN remember_tokens t ON t.selector = os.remember_selector AND t.expires_at > ?
            WHERE os.last_seen < ? AND t.selector IS NULL
        ")->execute([tarihSaat(), tarihSaat(time() - 86400)]);
        $pdo->prepare("INSERT INTO user_sessions (id, user_id, device_name, ip_address, device_hash, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $userId, cihazAdi($_SERVER['HTTP_USER_AGENT'] ?? ''), $_SERVER['REMOTE_ADDR'] ?? '', cihazOzeti(), tarihSaat(), tarihSaat()]);
        $_SESSION['oturum_id'] = $id;
    } catch (Exception $e) {
        sistemLogla("Oturum kaydedilemedi: " . $e->getMessage(), 'ERROR');
    }
}

/** "Beni hatırla" kaydını bu oturuma bağlar ki uzaktan kapatılınca o da silinsin. */
function oturumaHatirlaBagla($secici) {
    global $pdo;
    try {
        $pdo->prepare("DELETE FROM user_sessions WHERE remember_selector = ? AND id <> ?")->execute([$secici, $_SESSION['oturum_id'] ?? '']);
        $pdo->prepare("UPDATE user_sessions SET remember_selector = ? WHERE id = ?")->execute([$secici, $_SESSION['oturum_id'] ?? '']);
    } catch (Exception $e) {
        sistemLogla("Oturum güncellenemedi: " . $e->getMessage(), 'ERROR');
    }
}

function acikOturumlar($userId) {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT os.* FROM user_sessions os
        LEFT JOIN remember_tokens t ON t.selector = os.remember_selector AND t.expires_at > ?
        WHERE os.user_id = ? AND (os.last_seen > ? OR t.selector IS NOT NULL)
        ORDER BY os.id = ? DESC, os.last_seen DESC
    ");
    $stmt->execute([tarihSaat(), $userId, tarihSaat(time() - 28800), $_SESSION['oturum_id'] ?? '']);
    return $stmt->fetchAll();
}

/** Oturumları ve bağlı hatırlama kayıtlarını siler; o cihaz bir daha girerse yeniden haber verilir. */
function oturumlariKapat($userId, $yalniz = null, $haric = null) {
    global $pdo;
    $kosul = 'user_id = ?';
    $p = [$userId];
    if ($yalniz !== null) {
        $kosul .= ' AND id = ?';
        $p[] = $yalniz;
    }
    if ($haric !== null) {
        $kosul .= ' AND id <> ?';
        $p[] = $haric;
    }
    $stmt = $pdo->prepare("SELECT id, remember_selector, device_hash FROM user_sessions WHERE {$kosul}");
    $stmt->execute($p);
    $kapanan = $stmt->fetchAll();
    foreach ($kapanan as $o) {
        if ($o['remember_selector']) {
            $pdo->prepare("DELETE FROM remember_tokens WHERE selector = ?")->execute([$o['remember_selector']]);
        }
        if ($o['device_hash'] && $o['device_hash'] !== cihazOzeti()) {
            $pdo->prepare("DELETE FROM known_devices WHERE user_id = ? AND device_hash = ?")->execute([$userId, $o['device_hash']]);
        }
        $pdo->prepare("DELETE FROM user_sessions WHERE id = ?")->execute([$o['id']]);
    }
    if ($yalniz === null) {
        // Bu özellikten önce oluşturulmuş, hiçbir oturuma bağlı olmayan hatırlama kayıtları
        $pdo->prepare("
            DELETE t FROM remember_tokens t LEFT JOIN user_sessions os ON os.remember_selector = t.selector
            WHERE t.user_id = ? AND os.id IS NULL
        ")->execute([$userId]);
    }
    return count($kapanan);
}

// --- Giriş geçmişi ---

const GIRIS_GECMISI_GUN = 90;

function girisKaydet($userId, $basarili, $ayrinti) {
    global $pdo;
    try {
        if ($basarili) {
            $pdo->prepare("DELETE FROM login_history WHERE created_at < ?")->execute([tarihSaat(time() - GIRIS_GECMISI_GUN * 86400)]);
        }
        $ayrinti = mb_strtoupper(mb_substr($ayrinti, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($ayrinti, 1, 79, 'UTF-8');
        $pdo->prepare("INSERT INTO login_history (user_id, success, detail, device_name, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$userId, $basarili ? 1 : 0, $ayrinti, cihazAdi($_SERVER['HTTP_USER_AGENT'] ?? ''), $_SERVER['REMOTE_ADDR'] ?? '', tarihSaat()]);
    } catch (Exception $e) {
        sistemLogla("Giriş geçmişi yazılamadı: " . $e->getMessage(), 'ERROR');
    }
}

// --- Hareketsizlik kilidi ---

const KILIT_SURELERI = [0, 1, 5, 15, 30, 60]; // dakika; 0 kapalı

function uygulamayiKilitle() {
    $_SESSION['kilitli'] = true;
    unset($_SESSION['pin_verified_until']);
}

function kilidiAc() {
    unset($_SESSION['kilitli'], $_SESSION['kilit_hata']);
    $_SESSION['son_islem'] = time();
}

// --- Tanınan cihazlar ---

/** Tarayıcıyı tanıtan rastgele çerez; yoksa oluşturulur. Veritabanında yalnızca özeti tutulur. */
function cihazOzeti() {
    $deger = $_COOKIE[CIHAZ_CEREZI] ?? '';
    if (!is_string($deger) || !preg_match('/^[a-f0-9]{64}$/', $deger)) {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return null;
        }
        $_COOKIE[CIHAZ_CEREZI] = $deger = bin2hex(random_bytes(32));
        setcookie(CIHAZ_CEREZI, $deger, [
            'expires' => time() + 365 * 86400, 'path' => '/', 'secure' => httpsMi(), 'httponly' => true, 'samesite' => 'Lax'
        ]);
    }
    return hash('sha256', $deger);
}

/** Cihazı tanınanlara ekler. Hesabın başka tanınan cihazı varken yeni cihazdan girilirse e-posta gönderir. */
function cihaziTani(array $kullanici, $yontem = null) {
    global $pdo;
    $ozet = cihazOzeti();
    if ($ozet === null) {
        return;
    }
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS toplam, COALESCE(SUM(device_hash = ?), 0) AS tanidik FROM known_devices WHERE user_id = ?");
        $stmt->execute([$ozet, $kullanici['id']]);
        $d = $stmt->fetch();
        $pdo->prepare("INSERT INTO known_devices (user_id, device_hash, last_seen) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)")
            ->execute([$kullanici['id'], $ozet, tarihSaat()]);
        if ($yontem !== null && $d['toplam'] > 0 && !$d['tanidik']) {
            sistemLogla("Yeni cihazdan giriş: {$kullanici['username']}", 'SECURITY');
            guvenlikPostasi($kullanici['id'], 'Yeni cihazdan giriş yapıldı',
                "Hesabınıza daha önce kullanılmamış bir cihazdan {$yontem} girildi. Siz girdiyseniz bir şey yapmanız gerekmez.");
        }
    } catch (Exception $e) {
        sistemLogla("Cihaz kaydedilemedi: " . $e->getMessage(), 'ERROR');
    }
}

// --- Güvenlik e-postaları ---

function epostaAyarliMi() {
    return env('SMTP_HOST') && env('SMTP_USER') && env('SMTP_PASS');
}

/** Güvenlik e-postasını, sayfa kullanıcıya gönderildikten sonra yollar. $adres verilmezse üyenin kayıtlı adresine gider. */
function guvenlikPostasi($userId, $baslik, $metin, $adres = null) {
    if (!epostaAyarliMi()) {
        return;
    }
    $satirlar = [
        'Zaman' => date('d.m.Y H:i'),
        'Cihaz' => cihazAdi($_SERVER['HTTP_USER_AGENT'] ?? ''),
        'IP adresi' => $_SERVER['REMOTE_ADDR'] ?? '-'
    ];
    register_shutdown_function(function () use ($userId, $baslik, $metin, $satirlar, $adres) {
        global $pdo;
        // Yanıtı ve oturum kilidini bırak; yavaş bir posta sunucusu girişi bekletmesin
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        try {
            $stmt = $pdo->prepare("SELECT email, full_name, username FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $kisi = $stmt->fetch();
            if (!$kisi) {
                return;
            }
            require_once __DIR__ . '/PHPMailer/Exception.php';
            require_once __DIR__ . '/PHPMailer/PHPMailer.php';
            require_once __DIR__ . '/PHPMailer/SMTP.php';
            $ad = $kisi['full_name'] ?: $kisi['username'];
            $tablo = '';
            foreach ($satirlar as $k => $v) {
                $tablo .= "<tr><td style='padding:6px 12px 6px 0; color:#64748b;'>{$k}</td><td style='padding:6px 0; font-weight:bold;'>" . htmlspecialchars($v) . '</td></tr>';
            }
            $baglanti = htmlspecialchars(rtrim(env('APP_URL', ''), '/') . '/hesap-guvenligi.php', ENT_QUOTES);
            $guvenlik = env('SMTP_SECURE', 'tls');

            $posta = new PHPMailer\PHPMailer\PHPMailer(true);
            $posta->isSMTP();
            $posta->Host = env('SMTP_HOST');
            $posta->Port = (int)env('SMTP_PORT', 587);
            $posta->SMTPAuth = true;
            $posta->Username = env('SMTP_USER');
            $posta->Password = env('SMTP_PASS');
            $posta->SMTPSecure = $guvenlik === 'ssl' ? 'ssl' : ($guvenlik === 'none' ? '' : 'tls');
            $posta->Timeout = 8;
            $posta->CharSet = 'UTF-8';
            $posta->isHTML(true);
            $posta->setFrom(env('MAIL_FROM_ADDRESS') ?: env('SMTP_FROM_EMAIL') ?: env('SMTP_USER'), env('MAIL_FROM_NAME') ?: env('SMTP_FROM_NAME', 'Abonelik Takip Asistanı'));
            $posta->addAddress($adres ?: $kisi['email'], $ad);
            $posta->Subject = $baslik;
            $posta->Body = "<!DOCTYPE html><html><body style='font-family:Segoe UI,Roboto,sans-serif; background:#f1f5f9; padding:20px; color:#1e293b; margin:0;'>
                <div style='max-width:560px; margin:0 auto; background:#ffffff; border-radius:16px; padding:24px; font-size:14px; line-height:1.5;'>
                <h1 style='font-size:20px; margin:0 0 12px;'>" . htmlspecialchars($baslik) . "</h1>
                <p>Merhaba <b>" . htmlspecialchars($ad) . "</b>,</p><p>" . htmlspecialchars($metin) . "</p>
                <table style='font-size:14px;'>{$tablo}</table>
                <p><b>Bu siz değilseniz</b> şifrenizi hemen değiştirin ve açık oturumları kapatın.</p>
                <p><a href='{$baglanti}' style='color:#0284c7; font-weight:bold;'>Giriş güvenliğini aç</a></p></div></body></html>";
            $posta->send();
        } catch (Throwable $e) {
            sistemLogla("Güvenlik e-postası gönderilemedi: " . $e->getMessage(), 'WARNING');
        }
    });
}

/** E-posta değişikliğini hem eski hem yeni adrese bildirir. */
function epostaDegisikliginiBildir($userId, $eski, $yeni, $yapan = '') {
    if (strcasecmp((string)$eski, (string)$yeni) === 0) {
        return;
    }
    $gizli = preg_replace('/(?<=^.).*(?=@)/u', '***', $yeni);
    $yapan = ($yapan !== '' ? "{$yapan} tarafından hesabınızın" : 'Hesabınızın');
    if ($eski) {
        guvenlikPostasi($userId, 'E-posta adresiniz değiştirildi', $yapan . " e-posta adresi {$gizli} olarak değiştirildi. Bundan sonraki e-postalar yeni adrese gidecek.", $eski);
    }
    guvenlikPostasi($userId, 'E-posta adresiniz değiştirildi', 'Bu adres artık Abonelik Takip hesabınızda kayıtlı.', $yeni);
}

// --- İki adımlı giriş (TOTP, RFC 6238) ---

/**
 * Yöneticiler iki adımlı girişi açmadan siteyi kullanamaz. .env içinde YONETICI_IKI_ADIM=false ile kapatılır.
 * Şifreleme anahtarı olmayan kurulumda kurulum yapılamayacağı için zorunlu tutulmaz.
 */
function ikiAdimGerekliMi() {
    $k = $_SESSION['user_data'] ?? [];
    return ($k['role'] ?? '') === 'ADMIN' && array_key_exists('totp_enabled_at', $k) && !$k['totp_enabled_at']
        && !in_array(strtolower((string)env('YONETICI_IKI_ADIM')), ['false', 'hayir', 'off'], true)
        && env('APP_SECRET_KEY') && env('MASTER_SALT');
}

const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function rastgeleBase32($uzunluk) {
    $s = '';
    for ($i = 0; $i < $uzunluk; $i++) {
        $s .= BASE32[random_int(0, 31)];
    }
    return $s;
}

function totpKodu($gizli, $adim) {
    $bitler = '';
    foreach (str_split($gizli) as $harf) {
        $bitler .= str_pad(decbin(strpos(BASE32, $harf)), 5, '0', STR_PAD_LEFT);
    }
    $anahtar = '';
    foreach (str_split($bitler, 8) as $sekizli) {
        if (strlen($sekizli) === 8) {
            $anahtar .= chr(bindec($sekizli));
        }
    }
    $ozet = hash_hmac('sha1', pack('N2', intdiv($adim, 4294967296), $adim % 4294967296), $anahtar, true);
    $sayi = unpack('N', substr($ozet, ord($ozet[19]) & 15, 4))[1] & 0x7fffffff;
    return str_pad((string)($sayi % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Kod geçerliyse ait olduğu 30 saniyelik adımı, değilse null döndürür. Bir adımlık saat farkına izin verir. */
function totpAdimi($gizli, $kod) {
    $simdi = intdiv(time(), 30);
    foreach ([0, -1, 1] as $fark) {
        if (hash_equals(totpKodu($gizli, $simdi + $fark), $kod)) {
            return $simdi + $fark;
        }
    }
    return null;
}

function kurtarmaKoduOzeti($kod) {
    return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($kod)));
}

/** Eski kurtarma kodlarını silip yenilerini üretir; kodlar yalnızca bu dönüşte açık halde bulunur. */
function kurtarmaKodlariUret($userId) {
    global $pdo;
    $kodlar = [];
    $pdo->prepare("DELETE FROM recovery_codes WHERE user_id = ?")->execute([$userId]);
    $ekle = $pdo->prepare("INSERT INTO recovery_codes (user_id, code_hash) VALUES (?, ?)");
    while (count($kodlar) < KURTARMA_KODU_ADEDI) {
        $kodlar[] = $kod = implode('-', str_split(rastgeleBase32(12), 4));
        $ekle->execute([$userId, kurtarmaKoduOzeti($kod)]);
    }
    return $kodlar;
}

/**
 * Doğrulama uygulamasındaki kodu veya bir kurtarma kodunu kontrol eder. Her kod bir kez kullanılabilir.
 * @return string '' geçerli, 'hatali' veya 'kilitli'
 */
function ikinciAdimDogrula($userId, $kod) {
    global $pdo;
    $anahtar = hash('sha256', '2adim:' . $userId);
    // Deneme, kod kontrol edilmeden önce sayılır ki aynı anda gönderilen istekler sınırı aşamasın
    $d = denemeArtir('account_login_attempts', 'account_hash', $anahtar, 10, 1800);
    if ($d['sayi'] > 10) {
        return 'kilitli';
    }
    $kod = is_string($kod) ? preg_replace('/\s+/', '', $kod) : '';
    $tamam = false;
    if (preg_match('/^\d{6}$/', $kod)) {
        $stmt = $pdo->prepare("SELECT totp_secret, totp_iv FROM users WHERE id = ? AND totp_enabled_at IS NOT NULL");
        $stmt->execute([$userId]);
        $k = $stmt->fetch();
        $gizli = $k ? sifreCoz($k['totp_secret'], $k['totp_iv']) : '';
        $adim = $gizli !== '' ? totpAdimi($gizli, $kod) : null;
        if ($adim !== null) {
            $stmt = $pdo->prepare("UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_last_step < ?");
            $stmt->execute([$adim, $userId, $adim]);
            $tamam = $stmt->rowCount() === 1;
        }
    } elseif ($kod !== '') {
        $stmt = $pdo->prepare("DELETE FROM recovery_codes WHERE user_id = ? AND code_hash = ?");
        $stmt->execute([$userId, kurtarmaKoduOzeti($kod)]);
        $tamam = $stmt->rowCount() === 1;
        if ($tamam) {
            $kalan = kurtarmaKoduSayisi($userId);
            guvenlikPostasi($userId, 'Kurtarma kodu kullanıldı', "Hesabınızda bir kurtarma kodu kullanıldı. Kalan kod sayısı: {$kalan}.");
        }
    }
    if ($tamam) {
        denemeleriSil($anahtar);
        return '';
    }
    if ($d['sayi'] === 10) {
        sistemLogla("İki adımlı giriş kilitlendi: User ID {$userId}", 'SECURITY');
        guvenlikPostasi($userId, 'Hatalı doğrulama kodu denemeleri', 'Hesabınızda art arda 10 hatalı doğrulama kodu girildi ve kod girişi 30 dakika kapatıldı. Deneyen kişi şifrenizi biliyor olabilir.');
        return 'kilitli';
    }
    return 'hatali';
}

function kurtarmaKoduSayisi($userId) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM recovery_codes WHERE user_id = ?");
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

function ikiAdimiKapat($userId) {
    global $pdo;
    $pdo->prepare("UPDATE users SET totp_secret = NULL, totp_iv = NULL, totp_enabled_at = NULL, totp_last_step = 0 WHERE id = ?")->execute([$userId]);
    $pdo->prepare("DELETE FROM recovery_codes WHERE user_id = ?")->execute([$userId]);
    denemeleriSil(hash('sha256', '2adim:' . $userId));
}

/** Tüm giriş yöntemlerinin ortak son adımı. */
function girisiTamamla(array $kullanici, $hatirla, $yontem) {
    global $pdo;
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address = ?")->execute([$_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
    denemeleriSil(hesapAnahtari($kullanici['id']));
    unset($_SESSION['iki_adim'], $_SESSION['passkey_istek']);
    oturumAc($kullanici);
    if ($hatirla) {
        hatirlaOlustur($kullanici['id']);
    }
    cihaziTani($kullanici, $yontem);
    girisKaydet($kullanici['id'], true, $yontem);
    sistemLogla("Başarılı Giriş ({$yontem}): {$kullanici['username']} ({$kullanici['role']})", 'AUTH');
}

// --- Passkey (WebAuthn) ---

/** Passkey'in bağlı olduğu alan adı */
function passkeyAlani() {
    return strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
}

/** Kişisel bilgi içermeyen sabit üye kimliği */
function passkeyUyeKimligi($userId) {
    return hash_hmac('sha256', 'passkey:' . $userId, sifrelemeAnahtariAl(), true);
}

/** Tek kullanımlık, 5 dakika geçerli meydan okuma üretir. Yanıt yalnızca aynı amaç için kabul edilir. */
function passkeyIstegi($tur, $amac) {
    $deger = base64url(random_bytes(32));
    $_SESSION['passkey_istek'] = ['tur' => $tur, 'amac' => $amac, 'deger' => $deger, 'zaman' => time()];
    return $deger;
}

/** Tarayıcı yanıtının bu siteye, bu isteğe ait ve kullanıcı doğrulamalı olduğunu denetler; authData alanlarını döndürür. */
function passkeyYanitiCoz($tur, $amac, $istemciVerisi, $authData) {
    $istek = $_SESSION['passkey_istek'] ?? null;
    unset($_SESSION['passkey_istek']);
    if (!$istek || $istek['tur'] !== $tur || $istek['amac'] !== $amac || $istek['zaman'] < time() - 300) {
        throw new RuntimeException('İstek zaman aşımına uğradı.');
    }
    $v = json_decode($istemciVerisi, true);
    if (!is_array($v) || ($v['type'] ?? '') !== $tur || !is_string($v['challenge'] ?? null) || !hash_equals($istek['deger'], $v['challenge']) || !empty($v['crossOrigin'])) {
        throw new RuntimeException('İstek doğrulanamadı.');
    }
    $kaynak = is_string($v['origin'] ?? null) ? parse_url($v['origin']) : false;
    $adres = strtolower(($kaynak['host'] ?? '') . (isset($kaynak['port']) ? ':' . $kaynak['port'] : ''));
    $guvenli = ($kaynak['scheme'] ?? '') === 'https' || (($kaynak['scheme'] ?? '') === 'http' && passkeyAlani() === 'localhost');
    if (!$kaynak || !$guvenli || $adres !== strtolower($_SERVER['HTTP_HOST'] ?? '')) {
        throw new RuntimeException('Adres eşleşmiyor.');
    }
    if (strlen($authData) < 37 || !hash_equals(hash('sha256', passkeyAlani(), true), substr($authData, 0, 32))) {
        throw new RuntimeException('Alan adı eşleşmiyor.');
    }
    $bayrak = ord($authData[32]);
    if (($bayrak & 5) !== 5) { // 1: dokunuldu, 4: parmak izi, yüz veya ekran kilidiyle doğrulandı
        throw new RuntimeException('Kullanıcı doğrulaması yapılmadı.');
    }
    $sonuc = ['sayac' => unpack('N', substr($authData, 33, 4))[1], 'kimlik' => null];
    if ($bayrak & 64 && strlen($authData) >= 55) {
        $sonuc['kimlik'] = substr($authData, 55, unpack('n', substr($authData, 53, 2))[1]);
    }
    return $sonuc;
}

/** Yeni passkey kaydeder. Açık anahtar tarayıcıdan SPKI (DER) biçiminde gelir. */
function passkeyKaydet($userId, $ad, array $yanit) {
    global $pdo;
    $kimlik = base64urlCoz($yanit['id'] ?? '');
    $cozulen = passkeyYanitiCoz('webauthn.create', 'kayit', base64urlCoz($yanit['istemci'] ?? ''), base64urlCoz($yanit['dogrulayici'] ?? ''));
    if ($kimlik === '' || $cozulen['kimlik'] !== $kimlik) {
        throw new RuntimeException('Anahtar kimliği geçersiz.');
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(base64urlCoz($yanit['anahtar'] ?? '')), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $anahtar = @openssl_pkey_get_public($pem);
    $bilgi = $anahtar ? openssl_pkey_get_details($anahtar) : null;
    $uygun = $bilgi && (($bilgi['type'] === OPENSSL_KEYTYPE_EC && ($bilgi['ec']['curve_name'] ?? '') === 'prime256v1')
        || ($bilgi['type'] === OPENSSL_KEYTYPE_RSA && $bilgi['bits'] >= 2048));
    if (!$uygun) {
        while (openssl_error_string() !== false); // PHP'nin hata kuyruğunu boşalt
        throw new RuntimeException('Anahtar türü desteklenmiyor.');
    }
    $ad = trim(is_string($ad) ? $ad : '');
    $pdo->prepare("INSERT INTO passkeys (user_id, name, credential_hash, credential_id, public_key, sign_count, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$userId, mb_substr($ad !== '' ? $ad : cihazAdi($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 60, 'UTF-8'), hash('sha256', $kimlik), base64url($kimlik), $pem, $cozulen['sayac'], tarihSaat()]);
}

/** Üyenin passkey kimlikleri */
function passkeyKimlikleri($userId) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT credential_id FROM passkeys WHERE user_id = ?");
    $stmt->execute([$userId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/** Passkey imzasını doğrular ve sahibini döndürür. $userId verilirse passkey o üyenin olmalıdır. */
function passkeyDogrula(array $yanit, $amac, $userId = null) {
    global $pdo;
    $istemci = base64urlCoz($yanit['istemci'] ?? '');
    $authData = base64urlCoz($yanit['dogrulayici'] ?? '');
    $cozulen = passkeyYanitiCoz('webauthn.get', $amac, $istemci, $authData);
    $stmt = $pdo->prepare("
        SELECT p.id AS passkey_id, p.public_key, p.sign_count, u.id, u.username, u.email, u.full_name, u.role, u.status
        FROM passkeys p JOIN users u ON u.id = p.user_id WHERE p.credential_hash = ?
    ");
    $stmt->execute([hash('sha256', base64urlCoz($yanit['id'] ?? ''))]);
    $k = $stmt->fetch();
    if (!$k) {
        throw new RuntimeException('Bu passkey sitede kayıtlı değil. Silinmiş olabilir; şifrenizle girin.');
    }
    if ($userId !== null && (int)$k['id'] !== $userId) {
        throw new RuntimeException('Bu passkey başka bir üyeye ait.');
    }
    $sahip = base64urlCoz($yanit['kullanici'] ?? '');
    if (($sahip !== '' && !hash_equals(passkeyUyeKimligi($k['id']), $sahip))
        || openssl_verify($authData . hash('sha256', $istemci, true), base64urlCoz($yanit['imza'] ?? ''), $k['public_key'], OPENSSL_ALGO_SHA256) !== 1) {
        while (openssl_error_string() !== false);
        girisKaydet($k['id'], false, 'Passkey doğrulanamadı');
        throw new RuntimeException('İmza doğrulanamadı.');
    }
    if (($cozulen['sayac'] > 0 || $k['sign_count'] > 0) && $cozulen['sayac'] <= $k['sign_count']) {
        sistemLogla("Passkey sayacı geriledi, anahtar kopyalanmış olabilir: {$k['username']}", 'SECURITY');
        girisKaydet($k['id'], false, 'Passkey doğrulanamadı');
        throw new RuntimeException('Passkey doğrulanamadı.');
    }
    $pdo->prepare("UPDATE passkeys SET sign_count = ?, last_used_at = ? WHERE id = ?")->execute([$cozulen['sayac'], tarihSaat(), $k['passkey_id']]);
    if ($k['status'] === 'inactive') {
        throw new RuntimeException('Hesabınız askıya alınmıştır. Lütfen sistem yöneticisi ile görüşün.');
    }
    return $k;
}
