<?php
/**
 * Abonelik ve Fatura Takip Sistemi - Merkezi AJAX ve API İşleyicisi
 */

if (!ob_get_level()) {
    ob_start();
}

// Hata gösterimini AJAX için kapat (hata olursa JSON olarak yakalayacağız)
ini_set('display_errors', '0');
error_reporting(E_ALL);

/**
 * JSON yanıt fonksiyonu: Tamponu tamamen temizler ve sadece saf JSON döner
 */
function jsonYanit(array $data, int $statusCode = 200) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Beklenmedik fatal error veya parse error durumlarını JSON formatında yakala
register_shutdown_function(function() {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
        if (function_exists('sistemLogla')) {
            sistemLogla("AJAX kritik hata: {$error['message']} ({$error['file']}:{$error['line']})", 'CRITICAL');
        }
        jsonYanit([
            'success' => false,
            'message' => 'Sunucuda beklenmeyen bir hata oluştu.'
        ], 500);
    }
});

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/odeme.php';

// Oturum Doğrulama: sayfalarla aynı kontrol (durum, rol, şifre değişimi), yönlendirme yerine JSON
$oturumDurumu = oturumDogrula();
if ($oturumDurumu !== '') {
    if ($oturumDurumu === 'error') {
        jsonYanit(['success' => false, 'message' => 'Oturumunuz şu anda doğrulanamıyor. Lütfen biraz sonra tekrar deneyin.'], 503);
    }
    if ($oturumDurumu === 'locked') {
        jsonYanit(['success' => false, 'message' => 'Uygulama kilitli. Sayfayı yenileyip kilidi açın.'], 423);
    }
    if ($oturumDurumu === 'inactive' || $oturumDurumu === 'deleted') {
        jsonYanit(['success' => false, 'message' => 'Hesap aktif değil veya silinmiş.'], 403);
    }
    jsonYanit(['success' => false, 'message' => 'Oturum süresi doldu, lütfen tekrar giriş yapın.'], 401);
}

if (ikiAdimGerekliMi()) {
    jsonYanit(['success' => false, 'message' => 'Devam etmek için önce iki adımlı girişi açın.'], 403);
}

$userId = (int)$_SESSION['user_id'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {

    // 1. Abonelik Silme
    case 'sil_abonelik':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) {
            echo json_encode(['success' => false, 'message' => 'Geçersiz abonelik ID.']);
            exit;
        }

        try {
            $pdo->beginTransaction();

            // IDOR & Yetki Kontrolü: Silmeden önce kullanıcının yetkisini doğrula!
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            if (!$isAdmin) {
                $authCheck = $pdo->prepare("SELECT id FROM subscriptions WHERE id = ? AND (user_id = ? OR payer_user_id = ?)");
                $authCheck->execute([$id, $userId, $userId]);
                if ($authCheck->rowCount() === 0) {
                    $pdo->rollBack();
                    sistemLogla("Yetkisiz Abonelik Silme Girişimi Engellendi (IDOR): Sub ID {$id}, User ID {$userId}", 'SECURITY');
                    echo json_encode(['success' => false, 'message' => 'Bu aboneliği silme yetkiniz bulunmuyor.']);
                    exit;
                }
            }

            // Yetki doğrulandıktan sonra alt tabloları temizle
            $pdo->prepare("DELETE FROM subscription_digital_details WHERE subscription_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subscription_utility_details WHERE subscription_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subscription_telecom_details WHERE subscription_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subscription_insurance_details WHERE subscription_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subscription_bes_details WHERE subscription_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subscription_access WHERE subscription_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subscription_shares WHERE subscription_id = ?")->execute([$id]);

            $pdo->prepare("DELETE FROM subscription_price_history WHERE subscription_id = ?")->execute([$id]);

            $stmtAtt = $pdo->prepare("SELECT attachment_file FROM subscriptions WHERE id = ?");
            $stmtAtt->execute([$id]);
            $oldAtt = $stmtAtt->fetchColumn();

            // Harcama geçmişi kalır; yalnızca silinen abonelikle bağı kaldırılır
            $pdo->prepare("UPDATE payments SET subscription_id = NULL WHERE subscription_id = ?")->execute([$id]);

            // Ana kaydı sil
            $del = $pdo->prepare("DELETE FROM subscriptions WHERE id = ?");
            $del->execute([$id]);

            $pdo->commit();
            belgeSil($oldAtt); // dosya ancak kayıt gerçekten silindiyse kaldırılır
            sistemLogla("Abonelik Silindi: ID {$id} (Kullanıcı: {$userId})", 'INFO');
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            $pdo->rollBack();
            sistemLogla("Abonelik silme hatası: " . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'Silme işlemi başarısız oldu. Lütfen tekrar deneyin.']);
        }
        break;

    // 2. Dijital Hesap Şifresi Getirme (Master PIN Korumalı & Üye Yetkilendirmeli)
    case 'sifre_getir':
        csrfKontrol($_POST['csrf_token'] ?? '');

        // subId ve pin POST body'den alınıyor (GET ile log/geçmişe düşmesini önlemek için)
        $subId = (int)($_POST['id'] ?? 0);
        $pin = trim($_POST['pin'] ?? '');

        if (!$subId) {
            jsonYanit(['success' => false, 'message' => 'Geçersiz abonelik seçimi.']);
        }

        // Bu kullanıcının şifreyi görme yetkisi var mı?
        if (!kullaniciSifreGorebilirMi($subId, $userId, $_SESSION['role'] ?? 'USER')) {
            jsonYanit(['success' => false, 'message' => 'Bu aboneliğin hesap şifresini görüntüleme yetkiniz bulunmuyor.']);
        }

        // Kullanıcının Master PIN'i var mı kontrol et
        $hasMasterPin = false;
        try {
            $stmtUserPin = $pdo->prepare("SELECT master_pin_hash FROM users WHERE id = ?");
            $stmtUserPin->execute([$userId]);
            $hasMasterPin = !empty($stmtUserPin->fetchColumn());
        } catch (Exception $e) {}

        // PIN Brute-force koruması (Veritabanı tabanlı: pin_attempts)
        $pinAttempt = null;
        try {
            $stmtPin = $pdo->prepare("SELECT attempts, locked_until FROM pin_attempts WHERE user_id = ?");
            $stmtPin->execute([$userId]);
            $pinAttempt = $stmtPin->fetch();

            if ($pinAttempt && !empty($pinAttempt['locked_until']) && strtotime($pinAttempt['locked_until']) > time()) {
                $kalan = ceil((strtotime($pinAttempt['locked_until']) - time()) / 60);
                jsonYanit(['success' => false, 'message' => "Çok fazla hatalı deneme. PIN erişimi kilitli: {$kalan} dakika."]);
            }
        } catch (Exception $e) {
            sistemLogla("PIN attempt sorgu hatası: " . $e->getMessage(), 'ERROR');
        }

        // Eğer PIN gönderildiyse doğrula
        if (!empty($pin)) {
            if (!masterPinDogrula($pin)) {
                $curAttempts = ($pinAttempt && (empty($pinAttempt['locked_until']) || strtotime($pinAttempt['locked_until']) <= time())) ? (int)$pinAttempt['attempts'] : 0;
                $newAttempts = $curAttempts + 1;

                if ($newAttempts >= 5) {
                    $lockedUntil = date('Y-m-d H:i:s', strtotime('+5 minutes'));
                    $stmtLock = $pdo->prepare("
                        INSERT INTO pin_attempts (user_id, attempts, last_attempt, locked_until)
                        VALUES (?, ?, NOW(), ?)
                        ON DUPLICATE KEY UPDATE attempts = ?, last_attempt = NOW(), locked_until = ?
                    ");
                    $stmtLock->execute([$userId, $newAttempts, $lockedUntil, $newAttempts, $lockedUntil]);
                    sistemLogla("Master PIN Brute-Force Kilitlendi: User ID {$userId}", 'SECURITY');
                    jsonYanit(['success' => false, 'message' => '5 hatalı deneme! Güvenlik nedeniyle doğrulama 5 dakika kilitlendi.']);
                } else {
                    $stmtUpsert = $pdo->prepare("
                        INSERT INTO pin_attempts (user_id, attempts, last_attempt, locked_until)
                        VALUES (?, 1, NOW(), NULL)
                        ON DUPLICATE KEY UPDATE attempts = attempts + 1, last_attempt = NOW(), locked_until = NULL
                    ");
                    $stmtUpsert->execute([$userId]);
                    $kalanHak = 5 - $newAttempts;
                    $errHint = $hasMasterPin ? "Geçersiz Master PIN kodu!" : "Geçersiz giriş şifresi!";
                    jsonYanit(['success' => false, 'message' => "{$errHint} (Kalan deneme hakkı: {$kalanHak})"]);
                }
            }

            // Başarılı doğrulama: Veritabanındaki hatalı deneme kaydını sil ve session'ı da temizle
            try {
                $pdo->prepare("DELETE FROM pin_attempts WHERE user_id = ?")->execute([$userId]);
            } catch (Exception $e) {}
            unset($_SESSION['pin_attempts']);
            unset($_SESSION['pin_lock_until']);
        }

        // Session'da PIN kilidi açık mı?
        if (!masterPinAktifMi()) {
            jsonYanit([
                'success' => false,
                'require_pin' => true,
                'has_pin' => $hasMasterPin,
                'has_passkey' => (bool)passkeyKimlikleri($userId)
            ]);
        }

        try {
            $stmt = $pdo->prepare("
                SELECT dig.account_password_encrypted, dig.encryption_iv 
                FROM subscription_digital_details dig
                WHERE dig.subscription_id = ?
            ");
            $stmt->execute([$subId]);
            $row = $stmt->fetch();

            if (!$row || empty($row['account_password_encrypted'])) {
                jsonYanit(['success' => false, 'message' => 'Bu abonelik için kayıtlı şifre bulunamadı.']);
            }

            $plainPassword = sifreCoz($row['account_password_encrypted'], $row['encryption_iv']);
            if ($plainPassword === false || $plainPassword === '') {
                jsonYanit(['success' => false, 'message' => 'Şifre çözülemedi. Veritabanındaki şifreleme anahtarı (.env) eşleşmiyor olabilir.']);
            }

            // Eski AES-256-CBC kaydını GCM biçimine yükselt
            if (!str_starts_with($row['account_password_encrypted'], SIFRE_GCM_ONEK)) {
                try {
                    $yeni = sifrele($plainPassword);
                    $pdo->prepare("UPDATE subscription_digital_details SET account_password_encrypted = ?, encryption_iv = ? WHERE subscription_id = ? AND account_password_encrypted = ?")
                        ->execute([$yeni['encrypted'], $yeni['iv'], $subId, $row['account_password_encrypted']]);
                } catch (Exception $e) {
                    sistemLogla('Şifre kaydı yükseltilemedi: ' . $e->getMessage(), 'WARNING');
                }
            }

            jsonYanit(['success' => true, 'password' => $plainPassword]);
        } catch (Exception $e) {
            sistemLogla('Şifre çözme hatası: ' . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'Şifre çözme işlemi başarısız oldu.']);
        }
        break;

    // 3. Masraf Paylaşımı Kişi Ekleme
    case 'ortak_ekle':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $subId = (int)($_POST['subscription_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $amount = tutarOku($_POST['amount'] ?? '');

        if (!$subId || empty($name) || $amount === null) {
            echo json_encode(['success' => false, 'message' => 'Eksik bilgi.']);
            exit;
        }

        try {
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            if ($isAdmin) {
                $check = $pdo->prepare("SELECT id FROM subscriptions WHERE id = ?");
                $check->execute([$subId]);
            } else {
                $check = $pdo->prepare("SELECT id FROM subscriptions WHERE id = ? AND (user_id = ? OR payer_user_id = ?)");
                $check->execute([$subId, $userId, $userId]);
            }
            if ($check->rowCount() == 0) {
                echo json_encode(['success' => false, 'message' => 'Yetkisiz erişim.']);
                exit;
            }

            $shareUserId = !empty($_POST['user_id']) ? (int)$_POST['user_id'] : null;
            $shareEmail = null;
            if ($shareUserId) {
                // Üye yalnızca açıkça seçilirse bağlanır; isim benzerliği erişim izni sayılmaz
                $findU = $pdo->prepare("SELECT email FROM users WHERE id = ? AND status = 'active'");
                $findU->execute([$shareUserId]);
                $shareEmail = $findU->fetchColumn();
                if ($shareEmail === false) {
                    jsonYanit(['success' => false, 'message' => 'Seçilen üye bulunamadı.']);
                }
            }

            $stmt = $pdo->prepare("INSERT INTO subscription_shares (subscription_id, user_id, person_name, person_email, share_amount) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$subId, $shareUserId, $name, $shareEmail, $amount]);

            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            sistemLogla('Ortak masraf hatası: ' . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 4. Masraf Paylaşımı Durum Güncelleme
    case 'ortak_durum':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $shareId = (int)($_POST['share_id'] ?? 0);
        $status = !empty($_POST['status']) ? 1 : 0;

        try {
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            if ($isAdmin) {
                $stmt = $pdo->prepare("
                    UPDATE subscription_shares sh
                    JOIN subscriptions s ON sh.subscription_id = s.id
                    SET sh.is_paid = ?, sh.last_paid_date = IF(? = 1, CURRENT_DATE, NULL)
                    WHERE sh.id = ?
                ");
                $stmt->execute([$status, $status, $shareId]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE subscription_shares sh
                    JOIN subscriptions s ON sh.subscription_id = s.id
                    SET sh.is_paid = ?, sh.last_paid_date = IF(? = 1, CURRENT_DATE, NULL)
                    WHERE sh.id = ? AND (s.user_id = ? OR s.payer_user_id = ?)
                ");
                $stmt->execute([$status, $status, $shareId, $userId, $userId]);
            }
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            sistemLogla('Ortak masraf hatası: ' . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 5. Masraf Paylaşımı Silme
    case 'ortak_sil':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $shareId = (int)($_POST['share_id'] ?? 0);

        try {
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            if ($isAdmin) {
                $stmt = $pdo->prepare("
                    DELETE sh FROM subscription_shares sh
                    JOIN subscriptions s ON sh.subscription_id = s.id
                    WHERE sh.id = ?
                ");
                $stmt->execute([$shareId]);
            } else {
                $stmt = $pdo->prepare("
                    DELETE sh FROM subscription_shares sh
                    JOIN subscriptions s ON sh.subscription_id = s.id
                    WHERE sh.id = ? AND (s.user_id = ? OR s.payer_user_id = ?)
                ");
                $stmt->execute([$shareId, $userId, $userId]);
            }
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            sistemLogla('Ortak silme hatası: ' . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'Silme işlemi başarısız oldu. Lütfen tekrar deneyin.']);
        }
        break;

    // 6. Test E-Postası Gönderme
    case 'test_mail':
        csrfKontrol($_POST['csrf_token'] ?? '');

        require_once __DIR__ . '/PHPMailer/Exception.php';
        require_once __DIR__ . '/PHPMailer/PHPMailer.php';
        require_once __DIR__ . '/PHPMailer/SMTP.php';

        $smtpHost = env('SMTP_HOST');
        $smtpPort = (int)env('SMTP_PORT', 587);
        $smtpUser = env('SMTP_USER');
        $smtpPass = env('SMTP_PASS');
        $smtpSecure = env('SMTP_SECURE', 'tls');
        $mailFrom = env('MAIL_FROM_ADDRESS') ?: env('SMTP_FROM_EMAIL') ?: env('SMTP_USER');
        $mailFromName = env('MAIL_FROM_NAME') ?: env('SMTP_FROM_NAME', 'Abonelik Takip Asistanı');

        $toEmail = $_SESSION['user_data']['email'] ?? env('NOTIFICATION_EMAIL');

        if (empty($smtpHost) || empty($smtpUser) || empty($smtpPass)) {
            jsonYanit(['success' => false, 'message' => 'SMTP ayarları eksik! Lütfen .env dosyasını kontrol edin.']);
        }

        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $smtpHost;
            $mail->SMTPAuth   = true;
            $mail->Username   = $smtpUser;
            $mail->Password   = $smtpPass;
            $mail->SMTPSecure = ($smtpSecure === 'ssl') ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : (($smtpSecure === 'none') ? false : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS);
            $mail->Port       = $smtpPort;
            $mail->CharSet    = 'UTF-8';
            $mail->isHTML(true);
            $mail->setFrom($mailFrom, $mailFromName);
            $mail->addAddress($toEmail);
            $mail->Subject = '✓ Abonelik Takip - SMTP Test E-Postası';
            $mail->Body    = "
                <div style='font-family:sans-serif; background:#f8fafc; padding:20px; color:#1e293b;'>
                    <div style='max-width:500px; margin:0 auto; background:#ffffff; border:1px solid #e2e8f0; border-radius:12px; padding:24px;'>
                        <h2 style='color:#0284c7; margin-top:0;'>✓ SMTP Bağlantısı Başarılı!</h2>
                        <p style='font-size:14px; color:#475569;'>Tebrikler! Abonelik Takip Sistemi SMTP e-posta ayarlarınız sorunsuz çalışıyor. Yaklaşan fatura ve taahhüt bitişleriniz bu e-posta adresine bildirilecektir.</p>
                        <p style='font-size:12px; color:#94a3b8; margin-bottom:0;'>Test Zamanı: " . date('d.m.Y H:i:s') . "</p>
                    </div>
                </div>
            ";
            $mail->send();
            jsonYanit(['success' => true, 'message' => "Test e-postası {$toEmail} adresine başarıyla gönderildi!"]);
        } catch (Exception $e) {
            sistemLogla('SMTP Test Mail Hatası: ' . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'E-posta gönderilemedi.' . (($_SESSION['role'] ?? 'USER') === 'ADMIN' ? ' ' . $e->getMessage() : '')]);
        }
        break;

    // 7. Mekana Göre Kategorileri Getirme (İkon & Tür Eşleşmeli)
    case 'kategorileri_getir':
        try {
            $locId = (int)($_GET['location_id'] ?? $_POST['location_id'] ?? 0);
            $types = mekanKategoriTurleri($locId);

            if (!empty($types) && count($types) < 8) {
                $placeholders = implode(',', array_fill(0, count($types), '?'));
                $stmtCats = $pdo->prepare("SELECT id, name, slug, type, icon, color, sort_order FROM categories WHERE type IN ($placeholders) OR (('tax' IN ($placeholders) OR 'vergi' IN ($placeholders)) AND (LOWER(name) LIKE '%vergi%' OR LOWER(slug) LIKE '%vergi%' OR LOWER(name) LIKE '%maliye%' OR name = 'GSS') AND LOWER(name) NOT LIKE '%motorlu%') ORDER BY sort_order ASC, name ASC");
                $stmtCats->execute(array_merge($types, $types, $types));
                $cats = $stmtCats->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $stmtCats = $pdo->query("SELECT id, name, slug, type, icon, color, sort_order FROM categories ORDER BY sort_order ASC, name ASC");
                $cats = $stmtCats->fetchAll(PDO::FETCH_ASSOC);
            }

            echo json_encode([
                'success' => true,
                'categories' => $cats
            ]);
        } catch (Exception $e) {
            sistemLogla('Kategori listesi hatası: ' . $e->getMessage(), 'ERROR');
            echo json_encode([
                'success' => false,
                'message' => 'Kategoriler alınamadı.',
                'categories' => []
            ]);
        }
        break;

    // 8. Ödeme penceresi için önerilen tutar ve vade
    case 'odeme_bilgisi':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $sub = odemeAboneligi((int)($_POST['subscription_id'] ?? 0), $userId, ($_SESSION['role'] ?? 'USER') === 'ADMIN');
        if (!$sub) {
            jsonYanit(['success' => false, 'message' => 'Bu aboneliği güncelleme yetkiniz bulunmuyor.']);
        }
        jsonYanit([
            'success' => true,
            'title' => $sub['title'],
            'amount' => $sub['tutar'],
            'currency' => $sub['currency'],
            'due_date' => $sub['next_payment_date'],
            'due_date_formatted' => tarihFormat($sub['next_payment_date'])
        ]);
        break;

    // 8.1 Ödendi olarak işaretle (dönemi kapatır) veya geçmiş bir ödeme ekle (vadeye dokunmaz)
    case 'odendi_isaretle':
    case 'odeme_ekle':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $subId = (int)($_POST['subscription_id'] ?? $_POST['id'] ?? 0);
        $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
        $donemiKapat = ($action === 'odendi_isaretle');

        $sub = odemeAboneligi($subId, $userId, $isAdmin);
        if (!$sub) {
            sistemLogla("Yetkisiz Ödendi İşaretleme Girişimi (IDOR): Sub ID {$subId}, User ID {$userId}", 'SECURITY');
            jsonYanit(['success' => false, 'message' => 'Bu aboneliği güncelleme yetkiniz bulunmuyor.']);
        }
        $tutar = isset($_POST['amount']) ? tutarOku($_POST['amount']) : $sub['tutar'];
        $tarih = isset($_POST['paid_at']) ? odemeTarihiOku($_POST['paid_at']) : date('Y-m-d');
        if ($tutar === null) {
            jsonYanit(['success' => false, 'message' => 'Geçerli bir tutar girin.']);
        }
        if ($tarih === null) {
            jsonYanit(['success' => false, 'message' => 'Ödeme tarihi bugün veya daha önce olmalı.']);
        }
        try {
            $belge = belgeYukle($_FILES['receipt'] ?? null);
        } catch (RuntimeException $e) {
            jsonYanit(['success' => false, 'message' => $e->getMessage()]);
        }

        try {
            $pdo->beginTransaction();
            $sub = odemeAboneligi($subId, $userId, $isAdmin, true);
            // Aynı dönem iki sekmeden veya çift tıklamayla iki kez ödenmiş sayılmasın
            if (!$sub || ($donemiKapat && isset($_POST['due_date']) && $_POST['due_date'] !== (string)$sub['next_payment_date'])) {
                $pdo->rollBack();
                belgeSil($belge['file'] ?? null);
                jsonYanit(['success' => false, 'message' => 'Bu dönem az önce işaretlenmiş. Sayfayı yenileyip kontrol edin.']);
            }
            $odeme = odemeKaydet($sub, $userId, $tutar, $tarih, $belge, $donemiKapat);
            $pdo->commit();

            sistemLogla("Ödeme Kaydedildi: Abonelik ID {$subId} ({$sub['title']}), " . paraFormat($tutar, $sub['currency']) . ', Yeni Vade: ' . ($odeme['yeni_vade'] ?? '-'), 'INFO');
            if (!$donemiKapat) {
                $mesaj = 'Geçmiş ödeme eklendi.';
            } elseif ($sub['tek_seferlik']) {
                $mesaj = 'Tek seferlik ödeme tamamlandı olarak işaretlendi.';
            } else {
                $mesaj = 'Sonraki vade: ' . tarihFormat($odeme['yeni_vade']) . '.';
            }
            $uyari = $donemiKapat ? olaganDisiUyarisi($subId, $odeme['id'], $tutar, $sub['currency'], $tarih) : '';
            if ($uyari !== '') {
                $mesaj .= ' ' . $uyari;
            }
            jsonYanit([
                'success' => true,
                'message' => $mesaj,
                'payment_id' => $odeme['id'],
                'subscription_id' => $subId,
                'next_payment_date' => $odeme['yeni_vade'],
                'next_payment_date_formatted' => tarihFormat($odeme['yeni_vade'])
            ]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            belgeSil($belge['file'] ?? null);
            sistemLogla("Ödeme kaydetme hatası: " . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'Ödeme kaydedilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 8.2 Ödeme kaydını düzelt, sil / geri al
    case 'odeme_duzenle':
    case 'odeme_sil':
        csrfKontrol($_POST['csrf_token'] ?? '');
        try {
            $pdo->beginTransaction();
            $odeme = odemeGetir((int)($_POST['payment_id'] ?? 0), $userId, ($_SESSION['role'] ?? 'USER') === 'ADMIN', true);
            if (!$odeme) {
                $pdo->rollBack();
                jsonYanit(['success' => false, 'message' => 'Ödeme kaydı bulunamadı veya yetkiniz yok.']);
            }
            if ($action === 'odeme_duzenle') {
                $tutar = tutarOku($_POST['amount'] ?? '');
                $tarih = odemeTarihiOku($_POST['paid_at'] ?? '');
                if ($tutar === null || $tarih === null) {
                    $pdo->rollBack();
                    jsonYanit(['success' => false, 'message' => 'Geçerli bir tutar ve bugünden ileri olmayan bir tarih girin.']);
                }
                $pdo->prepare("UPDATE payments SET amount = ?, paid_at = ? WHERE id = ?")->execute([$tutar, $tarih, $odeme['id']]);
                $mesaj = 'Ödeme kaydı güncellendi.';
            } else {
                $mesaj = odemeGeriAl($odeme)
                    ? 'Ödeme geri alındı. Vade: ' . tarihFormat($odeme['due_date'])
                    : 'Ödeme kaydı silindi. Vade tarihi değişmedi.';
            }
            $pdo->commit();
            if ($action === 'odeme_sil') {
                belgeSil($odeme['receipt_file']);
            }
            sistemLogla("{$mesaj} Ödeme ID {$odeme['id']} ({$odeme['title']}), Kullanıcı: {$userId}", 'INFO');
            jsonYanit(['success' => true, 'message' => $mesaj]);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            sistemLogla("Ödeme kaydı güncelleme hatası: " . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 8.3 Geçmiş dönemde bir ortağın payını ödeyip ödemediği
    case 'odeme_ortak_durum':
        csrfKontrol($_POST['csrf_token'] ?? '');
        try {
            $stmt = $pdo->prepare("SELECT id, payment_id FROM payment_shares WHERE id = ?");
            $stmt->execute([(int)($_POST['payment_share_id'] ?? 0)]);
            $pay = $stmt->fetch();
            if (!$pay || !odemeGetir($pay['payment_id'], $userId, ($_SESSION['role'] ?? 'USER') === 'ADMIN')) {
                jsonYanit(['success' => false, 'message' => 'Kayıt bulunamadı veya yetkiniz yok.']);
            }
            $pdo->prepare("UPDATE payment_shares SET is_paid = ? WHERE id = ?")->execute([!empty($_POST['status']) ? 1 : 0, $pay['id']]);
            jsonYanit(['success' => true, 'message' => 'Ortak payı güncellendi.']);
        } catch (Exception $e) {
            sistemLogla("Ortak payı güncelleme hatası: " . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 9. Deneme Sürümünü Normal Aboneliğe Çevir
    case 'trial_to_normal':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $subId = (int)($_POST['subscription_id'] ?? $_POST['id'] ?? 0);
        if (!$subId) {
            echo json_encode(['success' => false, 'message' => 'Geçersiz abonelik ID.']);
            exit;
        }

        try {
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            $authCheck = $isAdmin ? "1=1" : "(user_id = {$userId} OR payer_user_id = {$userId})";
            $stmt = $pdo->prepare("SELECT id, title FROM subscriptions WHERE id = ? AND {$authCheck}");
            $stmt->execute([$subId]);
            $sub = $stmt->fetch();
            if (!$sub) {
                echo json_encode(['success' => false, 'message' => 'Abonelik bulunamadı veya yetkiniz yok.']);
                exit;
            }

            $pdo->prepare("UPDATE subscriptions SET is_trial = 0, trial_end_date = NULL WHERE id = ?")->execute([$subId]);
            sistemLogla("Abonelik Deneme Sürümünden Normal Aboneliğe Çevrildi: ID {$subId} ({$sub['title']})", 'INFO');
            echo json_encode(['success' => true, 'message' => 'Abonelik başarıyla normal ücretli aboneliğe çevrildi.']);
        } catch (Exception $e) {
            sistemLogla("Deneme sürümü çevirme hatası: " . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 10. Taahhüt Sonrası Zamlı Fiyata Güncelle (Tarifeye Uyarla)
    case 'apply_post_commitment_price':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $subId = (int)($_POST['subscription_id'] ?? $_POST['id'] ?? 0);
        if (!$subId) {
            echo json_encode(['success' => false, 'message' => 'Geçersiz abonelik ID.']);
            exit;
        }

        try {
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            $authCheck = $isAdmin ? "1=1" : "(s.user_id = {$userId} OR s.payer_user_id = {$userId})";
            $stmt = $pdo->prepare("
                SELECT s.id, s.title, s.price, s.currency, t.post_commitment_price 
                FROM subscriptions s
                JOIN subscription_telecom_details t ON s.id = t.subscription_id
                WHERE s.id = ? AND {$authCheck}
            ");
            $stmt->execute([$subId]);
            $row = $stmt->fetch();
            if (!$row || empty($row['post_commitment_price'])) {
                echo json_encode(['success' => false, 'message' => 'Taahhüt sonrası zamlı fiyat bulunamadı veya yetkiniz yok.']);
                exit;
            }

            $oldPrice = (float)($row['price'] ?? 0);
            $newPrice = (float)$row['post_commitment_price'];
            $pdo->prepare("UPDATE subscriptions SET price = ? WHERE id = ?")->execute([$newPrice, $subId]);

            // Fiyat değişimi varsa geçmişe kaydet
            if ($oldPrice > 0 && abs($newPrice - $oldPrice) >= 0.01) {
                $pct = round((($newPrice - $oldPrice) / $oldPrice) * 100, 2);
                try {
                    $stmtHist = $pdo->prepare("
                        INSERT INTO `subscription_price_history` 
                        (`subscription_id`, `user_id`, `old_price`, `new_price`, `percentage_change`, `currency`, `notes`, `changed_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stmtHist->execute([$subId, $_SESSION['user_id'] ?? 1, $oldPrice, $newPrice, $pct, $row['currency'] ?? 'TRY', 'Taahhüt bitişi sonrası yeni tarife fiyatı uygulandı']);
                } catch (Exception $e) {
                    sistemLogla("Taahhüt fiyat geçmişi kaydı hatası: " . $e->getMessage(), 'WARNING');
                }
            }

            sistemLogla("Taahhüt Bitişi Nedeniyle Zamlı Fiyat Uygulandı: ID {$subId} ({$row['title']}) -> " . $newPrice, 'INFO');
            echo json_encode([
                'success' => true,
                'message' => 'Abonelik fiyatı güncel taahhütsüz tarifeye (' . paraFormat($newPrice, $row['currency']) . ') uyarlandı.',
                'new_price' => $newPrice,
                'new_price_formatted' => paraFormat($newPrice, $row['currency'])
            ]);
        } catch (Exception $e) {
            sistemLogla("Tarife uyarlama hatası: " . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 11. Abonelik Durum Değiştirme (Aktif / Dondur / İptal Et)
    case 'durum_degistir':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $subId = (int)($_POST['subscription_id'] ?? $_POST['id'] ?? 0);
        $newStatus = trim($_POST['status'] ?? '');
        if (!$subId || !in_array($newStatus, ['active', 'paused', 'canceled', 'cancelled'])) {
            echo json_encode(['success' => false, 'message' => 'Geçersiz parametreler.']);
            exit;
        }
        if ($newStatus === 'cancelled') $newStatus = 'canceled';

        try {
            $isAdmin = (($_SESSION['role'] ?? 'USER') === 'ADMIN');
            $authCheck = $isAdmin ? "1=1" : "(user_id = {$userId} OR payer_user_id = {$userId})";
            $stmt = $pdo->prepare("SELECT id, title FROM subscriptions WHERE id = ? AND {$authCheck}");
            $stmt->execute([$subId]);
            $sub = $stmt->fetch();
            if (!$sub) {
                echo json_encode(['success' => false, 'message' => 'Abonelik bulunamadı veya yetkiniz yok.']);
                exit;
            }

            $pdo->prepare("UPDATE subscriptions SET status = ? WHERE id = ?")->execute([$newStatus, $subId]);
            $statusLabels = ['active' => 'Aktif', 'paused' => 'Donduruldu', 'canceled' => 'İptal Edildi'];
            $label = $statusLabels[$newStatus] ?? $newStatus;
            sistemLogla("Abonelik Durumu Değiştirildi: ID {$subId} ({$sub['title']}) -> " . $label, 'INFO');
            echo json_encode([
                'success' => true,
                'message' => "'{$sub['title']}' aboneliği başarıyla '{$label}' durumuna alındı."
            ]);
        } catch (Exception $e) {
            sistemLogla("Abonelik durum değiştirme hatası: " . $e->getMessage(), 'ERROR');
            echo json_encode(['success' => false, 'message' => 'İşlem gerçekleştirilemedi. Lütfen tekrar deneyin.']);
        }
        break;

    // 12. Aylık Bütçe Limiti Güncelleme
    case 'butce_guncelle':
        csrfKontrol($_POST['csrf_token'] ?? '');
        $budget = tutarOku($_POST['monthly_budget'] ?? '');
        if ($budget === null) {
            jsonYanit(['success' => false, 'message' => 'Geçerli bir tutar girin.']);
        }
        try {
            $pdo->prepare("UPDATE users SET monthly_budget = ? WHERE id = ?")->execute([$budget, $userId]);
            sistemLogla("AJAX: Aylık Bütçe Hedefi Güncellendi: {$budget} ₺ (User ID {$userId})", 'INFO');
            jsonYanit([
                'success' => true,
                'message' => 'Aylık bütçe hedefiniz başarıyla güncellendi.',
                'monthly_budget' => $budget,
                'monthly_budget_formatted' => paraFormat($budget, 'TRY')
            ]);
        } catch (Exception $e) {
            sistemLogla("Bütçe güncelleme hatası: " . $e->getMessage(), 'ERROR');
            jsonYanit(['success' => false, 'message' => 'Bütçe güncellenirken bir hata oluştu.'], 500);
        }
        break;

    default:
        jsonYanit(['success' => false, 'message' => 'Bilinmeyen işlem.']);
        break;
}
