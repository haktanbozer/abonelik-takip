<?php
require_once __DIR__ . '/db.php';

if (isset($_SESSION['user_id'])) {
    // Başka bir sitenin bağlantısı kullanıcının oturumunu kapatamasın
    if (!csrfGecerliMi($_GET['csrf_token'] ?? $_POST['csrf_token'] ?? '')) {
        sistemLogla("Şüpheli Logout CSRF Girişimi: " . ($_SESSION['username'] ?? 'User'), 'SECURITY');
        header("Location: index.php");
        exit;
    }
    sistemLogla("Çıkış Yapıldı: " . ($_SESSION['username'] ?? 'User'), 'AUTH');
}

hatirlaSil();
oturumuKapat();

header("Location: login.php?msg=logout");
exit;
