<?php
/** Hareketsizlik kilidi ekranı. pencere=1: açık sayfanın üzerinde (assets/kilit.js) gösterilir. */
require_once __DIR__ . '/db.php';

$pencere = isset($_GET['pencere']);
$don = is_string($_GET['don'] ?? null) && preg_match('/^(?!kilit\.php|cikis\.php)[a-z0-9-]+\.php(\?[^\s\\\\]*)?$/', $_GET['don']) ? $_GET['don'] : 'index.php';

/** Üstteki sayfaya haber verir (pencere) veya yönlendirir */
$bitir = function ($mesaj, $adres) use ($pencere) {
    if (!$pencere) {
        guvenliYonlendir($adres);
    }
    echo '<!DOCTYPE html><title>Kilit</title><script nonce="' . cspNonce() . '">window.parent.postMessage(' . json_encode($mesaj) . ', window.location.origin);</script>';
    exit;
};

$durum = oturumDogrula();
if ($durum !== '' && $durum !== 'locked') {
    $bitir('giris-gerekli', 'login.php' . ($durum === 'login' || $durum === 'error' ? '' : '?msg=' . $durum));
}
if (isset($_GET['kilitle']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    uygulamayiKilitle();
    if (!$pencere) {
        guvenliYonlendir('kilit.php'); // geri/yenile yeniden kilitlemesin
    }
}
if (empty($_SESSION['kilitli'])) {
    $bitir('kilit-acildi', $don);
}

$userId = (int)$_SESSION['user_id'];
$hata = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfKontrol($_POST['csrf_token'] ?? '');
    $hata = sifreOnayi($userId, $_POST['sifre'] ?? '');
    if ($hata === '') {
        kilidiAc();
        $bitir('kilit-acildi', $don);
    }
    girisKaydet($userId, false, 'Kilit ekranında hatalı şifre');
    $_SESSION['kilit_hata'] = ($_SESSION['kilit_hata'] ?? 0) + 1;
    if ($_SESSION['kilit_hata'] >= 5) {
        sistemLogla("Kilit ekranında 5 hatalı şifre, oturum kapatıldı: {$_SESSION['username']}", 'SECURITY');
        hatirlaSil();
        oturumuKapat();
        $bitir('giris-gerekli', 'login.php');
    }
    $hata .= ' Kalan deneme: ' . (5 - $_SESSION['kilit_hata']);
}
$passkeyVar = (bool)passkeyKimlikleri($userId);
$ad = $_SESSION['user_data']['full_name'] ?: $_SESSION['username'];
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Uygulama kilitli - Abonelik Takip</title>
    <link rel="manifest" href="manifest.json">
    <link rel="icon" type="image/png" href="icons/favicon.png">
    <meta name="theme-color" content="#0f172a">
    <link rel="stylesheet" href="dist/style.css?v=<?= filemtime(__DIR__ . '/dist/style.css') ?>">
    <script nonce="<?= cspNonce() ?>">if (localStorage.getItem('color-theme') === 'dark') document.documentElement.classList.add('dark');</script>
</head>
<body class="bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100 flex items-center justify-center min-h-screen p-4">
    <main class="w-full max-w-md bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-3xl p-6 sm:p-8 shadow-xl space-y-5">
        <div class="text-center">
            <img src="icons/icon-96x96.png" alt="" class="w-16 h-16 mx-auto rounded-2xl">
            <h1 class="mt-4 text-2xl font-bold">Uygulama kilitli</h1>
            <p class="mt-1 text-sm text-slate-600 dark:text-slate-400"><?= htmlspecialchars($ad) ?></p>
        </div>
        <?php if ($hata !== ''): ?>
        <p role="alert" class="p-3 rounded-xl text-center text-sm font-semibold bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-400"><?= htmlspecialchars($hata) ?></p>
        <?php endif; ?>
        <?php if ($passkeyVar): ?>
        <button type="button" id="passkey-kilit" data-don="<?= htmlspecialchars($don) ?>" hidden class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3.5 rounded-xl transition text-sm">Parmak izi veya Face ID ile aç</button>
        <p id="passkey-hata" role="alert" class="text-center text-sm font-semibold text-rose-700 dark:text-rose-400" hidden></p>
        <?php endif; ?>
        <form method="POST" action="kilit.php?<?= htmlspecialchars(http_build_query($pencere ? ['pencere' => 1] : ['don' => $don])) ?>" class="space-y-4">
            <?= csrfAlaniniEkle() ?>
            <input type="text" name="username" value="<?= htmlspecialchars($_SESSION['username']) ?>" autocomplete="username" hidden>
            <label class="block text-sm font-bold text-slate-700 dark:text-slate-300">Giriş şifreniz
                <input type="password" name="sifre" required autocomplete="current-password" class="w-full p-3 mt-1 bg-slate-50 dark:bg-slate-950 border border-slate-300 dark:border-slate-700 rounded-xl text-base font-normal focus:ring-2 focus:ring-blue-500 outline-none"></label>
            <button type="submit" class="w-full border border-slate-300 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800 font-bold py-3.5 rounded-xl transition text-sm">Şifreyle aç</button>
        </form>
        <a href="cikis.php?csrf_token=<?= htmlspecialchars($_SESSION['csrf_token']) ?>" target="_top" class="block py-2 text-center text-sm text-slate-600 dark:text-slate-400">Oturumu kapat</a>
    </main>
    <?php if ($passkeyVar): ?><script src="assets/kimlik.js?v=<?= filemtime(__DIR__ . '/assets/kimlik.js') ?>"></script><?php endif; ?>
</body>
</html>
