<?php
require_once __DIR__ . '/db.php';

// Zaten oturum açmışsa yönlendir
if (isset($_SESSION['user_id']) || hatirlaIleGir()) {
    header("Location: index.php");
    exit;
}

$error = '';
$infoMsg = '';

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'logout') {
        $infoMsg = 'Oturumunuz başarıyla kapatıldı.';
    } elseif ($_GET['msg'] === 'inactive') {
        $error = 'Hesabınız yönetici tarafından dondurulmuştur. Lütfen yöneticinizle iletişime geçin.';
    } elseif ($_GET['msg'] === 'deleted') {
        $error = 'Hesabınız bulunamadı. Lütfen yöneticinizle iletişime geçin.';
    } elseif ($_GET['msg'] === 'unauthorized') {
        $error = 'Bu sayfaya erişim için yönetici (Admin) yetkisi gerekmektedir.';
    } elseif ($_GET['msg'] === 'session_revoked') {
        $error = 'Bu cihazdaki oturum kapatıldı. Devam etmek için yeniden giriş yapın.';
    } elseif ($_GET['msg'] === 'session_expired') {
        $error = 'Şifreniz değiştirildiği için güvenlik nedeniyle mevcut oturumunuz sonlandırıldı. Lütfen yeni şifrenizle tekrar giriş yapın.';
    }
}

$ip_address = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$attempt = false;
$kilitli = false;

try {
    $stmt = $pdo->prepare("SELECT attempts, last_attempt, locked_until FROM login_attempts WHERE ip_address = ?");
    $stmt->execute([$ip_address]);
    $attempt = $stmt->fetch();

    if ($attempt && !empty($attempt['locked_until']) && strtotime($attempt['locked_until']) > time()) {
        $kilitli = true;
        $kalan_dakika = ceil((strtotime($attempt['locked_until']) - time()) / 60);
        $error = "Çok fazla hatalı giriş denemesi! Güvenlik sebebiyle giriş {$kalan_dakika} dakika kilitlendi.";
    }
} catch (Exception $e) {
    sistemLogla("Login attempts tablosu hatası: " . $e->getMessage(), 'ERROR');
}

/** Hatalı şifre veya kodu bu IP adresine yazar; [hata metni, giriş kilitlendi mi] döner. */
function hataliDeneme($ad, $metin) {
    $d = ipHatasiKaydet($ad);
    if ($d['kilitli']) {
        sistemLogla("Brute-Force Şüphesi Kilitlendi: {$ad}", 'SECURITY');
        return ['5 kez hatalı giriş yapıldı! Güvenliğiniz için giriş 15 dakika kilitlendi.', true];
    }
    return [$metin . ' (Kalan deneme hakkı: ' . (5 - $d['sayi']) . ')', false];
}

// Şifresi doğrulanmış, ikinci adımı bekleyen giriş
$bekleyen = $_SESSION['iki_adim'] ?? null;
if ($bekleyen && (isset($_GET['vazgec']) || $bekleyen['zaman'] < time() - IKI_ADIM_SURE)) {
    unset($_SESSION['iki_adim']);
    if (!isset($_GET['vazgec'])) {
        $error = 'Kod girme süresi doldu. Lütfen yeniden giriş yapın.';
    }
    $bekleyen = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$kilitli) {
    csrfKontrol($_POST['csrf_token'] ?? '');

    if (isset($_POST['kod'])) {
        $user = null;
        if ($bekleyen) {
            $stmt = $pdo->prepare("SELECT id, username, email, full_name, role, status, password_changed_at FROM users WHERE id = ?");
            $stmt->execute([$bekleyen['id']]);
            $user = $stmt->fetch();
            // Bu arada hesap dondurulmuş veya şifre değişmiş olabilir
            if (!$user || $user['status'] === 'inactive' || (!empty($user['password_changed_at']) && strtotime($user['password_changed_at']) > $bekleyen['zaman'])) {
                unset($_SESSION['iki_adim']);
                $bekleyen = $user = null;
            }
        }
        if (!$user) {
            $error = $error ?: 'Lütfen yeniden giriş yapın.';
        } else {
            $sonuc = ikinciAdimDogrula($user['id'], $_POST['kod']);
            if ($sonuc === '') {
                girisiTamamla($user, $bekleyen['hatirla'], 'şifre ve doğrulama koduyla');
                header("Location: secim.php");
                exit;
            }
            if ($sonuc === 'kilitli') {
                unset($_SESSION['iki_adim']);
                $bekleyen = null;
                $error = 'Çok fazla hatalı kod girildi. 30 dakika sonra tekrar deneyin.';
            } else {
                girisKaydet($user['id'], false, 'Şifre doğru, doğrulama kodu hatalı');
                list($error, $kilitli) = hataliDeneme($user['username'], 'Kod hatalı veya daha önce kullanıldı.');
            }
        }
    } else {
        unset($_SESSION['iki_adim']);
        $bekleyen = null;
        $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

        if ($username === '' || $password === '') {
            $error = 'Lütfen kullanıcı adı ve şifrenizi girin.';
        } else {
            $stmt = $pdo->prepare("SELECT id, username, email, password, full_name, role, status, totp_enabled_at FROM users WHERE username = ? OR email = ?");
            $stmt->execute([$username, $username]);
            $user = $stmt->fetch();

            // Kullanıcı adı ve e-posta aynı sayaca yazılsın; olmayan hesaplar da aynı şekilde davransın
            $hesapHash = $user ? hesapAnahtari($user['id']) : hash('sha256', 'ad:' . mb_strtolower($username, 'UTF-8'));

            // Kullanıcı yoksa da aynı süre harcansın ki yanıt süresinden hesap varlığı anlaşılmasın
            $ornekHash = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
            $sifreDogru = password_verify($password, $user ? $user['password'] : $ornekHash) && $user;

            if (hesapKilitliMi($hesapHash)) {
                $error = 'Bu hesaba çok fazla hatalı deneme yapıldı. Lütfen birkaç dakika sonra tekrar deneyin.';
            } elseif (!$sifreDogru) {
                if ($user) {
                    girisKaydet($user['id'], false, 'Hatalı şifre');
                }
                // Hesap bazlı eşik yüksek, süre kısa tutulur ki hesap sahibi kolayca dışarıda bırakılamasın
                if (denemeArtir('account_login_attempts', 'account_hash', $hesapHash, 20, 300)['kilitli']) {
                    sistemLogla("Hesap girişi geçici olarak kilitlendi: {$username}", 'SECURITY');
                }
                list($error, $kilitli) = hataliDeneme($username, 'Hatalı kullanıcı adı veya şifre!');
            } elseif (($user['status'] ?? 'active') === 'inactive') {
                $error = 'Hesabınız askıya alınmıştır. Lütfen sistem yöneticisi ile görüşün.';
                sistemLogla("Pasif Kullanıcı Giriş Denemesi: {$user['username']}", 'WARNING');
            } else {
                if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                }
                if ($user['totp_enabled_at']) {
                    session_regenerate_id(true);
                    $_SESSION['iki_adim'] = ['id' => $user['id'], 'zaman' => time(), 'hatirla' => !empty($_POST['remember_me'])];
                    header("Location: login.php");
                } else {
                    girisiTamamla($user, !empty($_POST['remember_me']), 'şifreyle');
                    header("Location: secim.php");
                }
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Giriş Yap - Abonelik Takip</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/png" href="icons/favicon.png">
    <link rel="apple-touch-icon" href="icons/icon-192x192.png">
    <meta name="theme-color" content="#0f172a">
    <link rel="stylesheet" href="dist/style.css?v=<?= filemtime(__DIR__ . '/dist/style.css') ?>">
    <script nonce="<?= cspNonce() ?>">
        if (localStorage.getItem('color-theme') === 'dark' || (!('color-theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }
    </script>
</head>
<body class="bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100 flex items-center justify-center min-h-screen relative p-4 transition-colors">

    <!-- Tema Değiştirici -->
    <button id="theme-toggle" type="button" aria-label="Açık / koyu tema" class="absolute top-5 right-5 text-slate-500 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white p-2.5 rounded-2xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 shadow-sm transition">
        <svg id="theme-toggle-light-icon" class="hidden w-5 h-5 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>
        <svg id="theme-toggle-dark-icon" class="hidden w-5 h-5 text-slate-600 dark:text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>
    </button>

    <div class="bg-white dark:bg-slate-900 p-8 rounded-3xl shadow-xl w-full max-w-md border border-slate-200 dark:border-slate-800 transition-colors">
        
        <div class="text-center mb-8">
            <img src="icons/icon-192x192.png" alt="Abonelik ve Fatura Takip" class="w-16 h-16 rounded-2xl mx-auto mb-3 shadow-xl shadow-purple-500/20 object-cover hover:scale-105 transition-transform">
            <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Abonelik Takip</h1>
            <p class="text-slate-500 dark:text-slate-400 text-xs mt-1">Dijital, Fatura ve Telekomünikasyon Yönetimi</p>
        </div>

        <?php if (!empty($infoMsg)): ?>
            <div class="bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-400 border border-blue-200 dark:border-blue-500/20 p-3.5 rounded-xl mb-5 text-center text-xs font-semibold">
                <?= htmlspecialchars($infoMsg) ?>
            </div>
        <?php endif; ?>
        
        <?php if (!empty($error)): ?>
            <div class="bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-400 border border-rose-200 dark:border-rose-500/20 p-3.5 rounded-xl mb-5 text-center text-xs font-semibold">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <?php if (!$kilitli && $bekleyen): ?>
        <form method="POST" class="space-y-4">
            <?= csrfAlaniniEkle() ?>
            <div>
                <label for="kod" class="block text-sm font-bold text-slate-700 dark:text-slate-300 mb-1.5">Doğrulama kodu</label>
                <input type="text" name="kod" id="kod" required autofocus autocomplete="one-time-code" inputmode="numeric" maxlength="20" aria-describedby="kod-aciklama"
                    class="w-full p-3 bg-slate-50 dark:bg-slate-950 border border-slate-200 dark:border-slate-800 rounded-xl focus:ring-2 focus:ring-blue-500 outline-none text-slate-900 dark:text-white text-lg text-center tracking-wider transition">
                <p id="kod-aciklama" class="mt-2 text-xs text-slate-600 dark:text-slate-400">Doğrulama uygulamanızdaki 6 haneli kodu girin.</p>
            </div>
            <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold py-3.5 rounded-xl transition shadow-lg shadow-blue-600/30 text-sm">Doğrula</button>
            <div class="flex items-center justify-between text-sm">
                <button type="button" id="kurtarma-ac" class="py-2 font-semibold text-blue-600 dark:text-blue-400">Kurtarma kodu kullan</button>
                <a href="login.php?vazgec=1" class="py-2 text-slate-600 dark:text-slate-400">Vazgeç</a>
            </div>
        </form>
        <?php elseif (!$kilitli): ?>
        <form method="POST" class="space-y-4">
            <?= csrfAlaniniEkle() ?>
            <div>
                <label for="username" class="block text-xs font-bold text-slate-600 dark:text-slate-400 uppercase tracking-wider mb-1.5">Kullanıcı Adı veya E-Posta</label>
                <input type="text" name="username" id="username" required autocomplete="username"
                    class="w-full p-3 bg-slate-50 dark:bg-slate-950 border border-slate-200 dark:border-slate-800 rounded-xl focus:ring-2 focus:ring-blue-500 outline-none text-slate-900 dark:text-white text-sm transition">
            </div>
            <div>
                <label for="password" class="block text-xs font-bold text-slate-600 dark:text-slate-400 uppercase tracking-wider mb-1.5">Şifre</label>
                <input type="password" name="password" id="password" required autocomplete="current-password"
                    class="w-full p-3 bg-slate-50 dark:bg-slate-950 border border-slate-200 dark:border-slate-800 rounded-xl focus:ring-2 focus:ring-blue-500 outline-none text-slate-900 dark:text-white text-sm transition">
            </div>
            <div class="flex items-center justify-between text-xs text-slate-600 dark:text-slate-400 pt-1">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="remember_me" class="rounded bg-slate-100 dark:bg-slate-950 border-slate-300 dark:border-slate-800 text-blue-600 focus:ring-0">
                    <span>Beni Hatırla (<?= HATIRLA_GUN ?> gün)</span>
                </label>
            </div>
            <button type="submit"
                class="w-full bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold py-3.5 rounded-xl transition shadow-lg shadow-blue-600/30 text-sm">
                Güvenli Giriş Yap
            </button>
            <button type="button" id="passkey-giris" hidden
                class="w-full border border-slate-300 dark:border-slate-700 text-slate-800 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-800 font-bold py-3.5 rounded-xl transition text-sm">
                Parmak izi veya Face ID ile gir
            </button>
            <p id="passkey-hata" role="alert" class="text-center text-sm font-semibold text-rose-700 dark:text-rose-400" hidden></p>
        </form>
        <?php else: ?>
            <div class="text-center py-4 space-y-3">
                <p class="text-slate-500 dark:text-slate-400 text-xs">Giriş denemeleri geçici olarak askıya alındı.</p>
                <button type="button" data-yenile class="bg-slate-200 dark:bg-slate-800 text-slate-800 dark:text-slate-200 px-4 py-2 rounded-xl text-xs hover:bg-slate-300 dark:hover:bg-slate-700 transition">
                    Durumu Kontrol Et
                </button>
            </div>
        <?php endif; ?>

    </div>

    <script nonce="<?= cspNonce() ?>">
        var themeToggleDarkIcon = document.getElementById('theme-toggle-dark-icon');
        var themeToggleLightIcon = document.getElementById('theme-toggle-light-icon');

        function updateToggleIcons() {
            var isDark = document.documentElement.classList.contains('dark');
            if (isDark) {
                themeToggleLightIcon.classList.remove('hidden');
                themeToggleDarkIcon.classList.add('hidden');
            } else {
                themeToggleLightIcon.classList.add('hidden');
                themeToggleDarkIcon.classList.remove('hidden');
            }
        }
        updateToggleIcons();

        var themeToggleBtn = document.getElementById('theme-toggle');
        if (themeToggleBtn) {
            themeToggleBtn.addEventListener('click', function() {
                var isDark = document.documentElement.classList.contains('dark');
                if (isDark) {
                    document.documentElement.classList.remove('dark');
                    localStorage.setItem('color-theme', 'light');
                } else {
                    document.documentElement.classList.add('dark');
                    localStorage.setItem('color-theme', 'dark');
                }
                updateToggleIcons();
            });
        }

        // PWA Service Worker Kaydı
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function() {
                navigator.serviceWorker.register('sw.js')
                    .catch(function(err) { console.warn('[PWA] SW Hatası:', err); });
            });
        }
    </script>
    <script src="assets/kimlik.js?v=<?= filemtime(__DIR__ . '/assets/kimlik.js') ?>"></script>
    <script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>"></script>
</body>
</html>
