<?php
require_once __DIR__ . '/db.php';
girisKontrol();

$userId = (int)$_SESSION['user_id'];
$error = '';
$success = '';

// Kategorileri, Konumları, Ödeme Yöntemlerini ve Aktif Üyeleri Çek
try {
    $categories = $pdo->query("SELECT * FROM categories ORDER BY sort_order ASC, name ASC")->fetchAll();
    
    // Konumlar (Admin tümünü, normal kullanıcı sadece yetkili olduğu mekanları görebilir)
    $userRole = $_SESSION['role'] ?? 'USER';
    $locations = kullaniciKonumlariGetir($userId, $userRole);

    // Ödeme Yöntemleri (Admin tümünü, normal kullanıcı sadece kendisininkileri görebilir)
    if ($userRole === 'ADMIN') {
        $paymentMethods = $pdo->query("SELECT * FROM payment_methods ORDER BY title ASC")->fetchAll();
    } else {
        $stmtPm = $pdo->prepare("SELECT * FROM payment_methods WHERE user_id = ? ORDER BY title ASC");
        $stmtPm->execute([$userId]);
        $paymentMethods = $stmtPm->fetchAll();
    }
    
    // Aktif Kullanıcılar (Ödeme sorumlusu atama ve şifre paylaşımı için)
    $stmtUsers = $pdo->query("SELECT id, username, full_name, role FROM users WHERE status = 'active' ORDER BY full_name ASC, username ASC");
    $allUsers = $stmtUsers->fetchAll();

    // Kullanıcının Tanımlı Kredi Kartları
    $stmtCards = $pdo->prepare("SELECT id, bank_name, card_name, card_last_4 FROM credit_cards WHERE user_id = ? AND is_active = 1 ORDER BY bank_name ASC");
    $stmtCards->execute([$userId]);
    $creditCards = $stmtCards->fetchAll();
} catch (Exception $e) {
    sistemLogla("Kategori ve kullanıcı çekme hatası: " . $e->getMessage(), 'ERROR');
    $categories = [];
    $locations = [];
    $paymentMethods = [];
    $allUsers = [];
    $creditCards = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfKontrol($_POST['csrf_token'] ?? '');

    $categoryId = (int)($_POST['category_id'] ?? 0);
    $locationId = !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
    $payerUserId = !empty($_POST['payer_user_id']) ? (int)$_POST['payer_user_id'] : $userId;
    $paymentMethodId = !empty($_POST['payment_method_id']) ? (int)$_POST['payment_method_id'] : null;
    $creditCardId = !empty($_POST['credit_card_id']) ? (int)$_POST['credit_card_id'] : null;

    // IDOR Güvenliği: Kredi kartı ve mekan doğrulama
    $userRole = $_SESSION['role'] ?? 'USER';
    $isAdmin = ($userRole === 'ADMIN');
    if ($creditCardId !== null && !$isAdmin) {
        $checkCard = $pdo->prepare("SELECT id FROM credit_cards WHERE id = ? AND user_id = ? AND is_active = 1");
        $checkCard->execute([$creditCardId, $userId]);
        if ($checkCard->rowCount() === 0) {
            $creditCardId = null; // Başkasına ait kartın izinsiz bağlanması engellendi
        }
    }
    if ($paymentMethodId !== null && !$isAdmin) {
        $checkPm = $pdo->prepare("SELECT id FROM payment_methods WHERE id = ? AND user_id = ?");
        $checkPm->execute([$paymentMethodId, $userId]);
        if ($checkPm->rowCount() === 0) {
            $paymentMethodId = null; // Başkasına ait ödeme yönteminin izinsiz bağlanması engellendi
        }
    }
    if ($locationId !== null) {
        if (!kullaniciKonumGorebilirMi($locationId, $userId, $userRole)) {
            $error = 'Seçtiğiniz mekana erişim veya abonelik atama yetkiniz bulunmuyor.';
            sistemLogla("Yetkisiz Mekan Atama Girişimi Engellendi (IDOR): User ID {$userId}, Location ID {$locationId}", 'SECURITY');
            $locationId = null;
        } else {
            $checkLoc = $pdo->prepare("SELECT id FROM locations WHERE id = ?");
            $checkLoc->execute([$locationId]);
            if ($checkLoc->rowCount() === 0) {
                $locationId = null;
            }
        }
    }
    // Ödeyen, var olan bir üye olmalı
    $checkPayer = $pdo->prepare("SELECT 1 FROM users WHERE id = ?");
    $checkPayer->execute([$payerUserId]);
    if (!$checkPayer->fetchColumn()) {
        $payerUserId = $userId;
    }

    $title = trim($_POST['title'] ?? '');
    $planTier = trim($_POST['plan_tier'] ?? '');
    $price = 0.0;
    $cashbackAmount = 0.0;
    $postPrice = null;
    $deviceFee = 0.0;
    $instAmount = null;
    try {
        $price = tutarAlani('price', 'Tutar');
        if ($price === null) {
            throw new RuntimeException('Lütfen tutarı girin.');
        }
        $cashbackAmount = tutarAlani('cashback_amount', 'Nakit iade') ?? 0.0;
        $postPrice = tutarAlani('post_commitment_price', 'Taahhüt sonrası fiyat');
        $deviceFee = tutarAlani('device_rental_fee', 'Cihaz kirası') ?? 0.0;
        $instAmount = tutarAlani('ins_installment_amount', 'Aylık taksit');
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    $currency = secenekDogrula($_POST['currency'] ?? '', ['TRY', 'USD', 'EUR', 'GBP'], 'TRY');
    $billingCycle = secenekDogrula($_POST['billing_cycle'] ?? '', ['monthly', 'annual', 'quarterly', 'semi_annual', 'one_time'], 'monthly');
    $nextPaymentDate = !empty($_POST['next_payment_date']) ? $_POST['next_payment_date'] : null;
    $isTrial = !empty($_POST['is_trial']) ? 1 : 0;
    $trialEndDate = ($isTrial && !empty($_POST['trial_end_date'])) ? $_POST['trial_end_date'] : null;
    $isAutoPay = !empty($_POST['is_auto_pay']) ? 1 : 0;
    $autoPayType = $isAutoPay ? secenekDogrula($_POST['auto_pay_type'] ?? '', ['credit_card', 'bank_account', 'other'], 'credit_card') : null;
    $notes = trim($_POST['notes'] ?? '');

    if (!is_array($_POST['allowed_users'] ?? [])) {
        $_POST['allowed_users'] = [];
    }

    // Belge / Poliçe / Sözleşme Dosyası (diğer alanlar geçerliyse yüklenir)
    $yeniBelge = null;
    if (empty($error) && !empty($title) && !empty($categoryId)) {
        try {
            $yeniBelge = belgeYukle($_FILES['document'] ?? null);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
    $attachmentFile = $yeniBelge['file'] ?? null;
    $attachmentName = $yeniBelge['name'] ?? null;

    if (empty($title) || empty($categoryId)) {
        $error = 'Lütfen başlık ve kategorisini seçin.';
    } elseif (empty($error)) {
        try {
            $pdo->beginTransaction();

            // Kategori tipini öğren
            $stmtCatType = $pdo->prepare("SELECT type FROM categories WHERE id = ?");
            $stmtCatType->execute([$categoryId]);
            $categoryType = $stmtCatType->fetchColumn() ?: 'general';

            // Sigorta taksitli ödeme tutar ve döngü senkronizasyonu
            $insPayType = $_POST['ins_payment_type'] ?? 'single';
            if ($categoryType === 'insurance' && $insPayType === 'installment') {
                $billingCycle = 'monthly';
                $instCount = (int)($_POST['ins_installment_count'] ?? 1);
                if (($price <= 0 || empty($price)) && $instAmount > 0 && $instCount > 0) {
                    $price = $instAmount * $instCount;
                }

                $insStart = !empty($_POST['ins_start_date']) ? $_POST['ins_start_date'] : null;
                $insEnd = !empty($_POST['ins_end_date']) ? $_POST['ins_end_date'] : null;
                $startDay = !empty($insStart) ? (int)date('j', strtotime($insStart)) : (!empty($nextPaymentDate) ? (int)date('j', strtotime($nextPaymentDate)) : (int)date('j'));

                // Eğer sonraki ödeme tarihi poliçe bitişiyle (1 yıl sonrası) aynı girilmişse veya 60 günden fazlaysa, ilk aylık taksit gününe çek
                if (empty($nextPaymentDate) || (!empty($insEnd) && $nextPaymentDate === $insEnd) || strtotime($nextPaymentDate) > strtotime('+60 days')) {
                    $curY = (int)date('Y');
                    $curM = (int)date('n');
                    $maxD = (int)date('t', strtotime(sprintf('%04d-%02d-01', $curY, $curM)));
                    $useD = min($startDay, $maxD);
                    $nextPaymentDate = sprintf('%04d-%02d-%02d', $curY, $curM, $useD);
                }
            }

            // 1. Ana Abonelik Kaydı (payer_user_id, credit_card_id, is_auto_pay ve belge eki ile)
            $stmtSub = $pdo->prepare("
                INSERT INTO subscriptions 
                (user_id, payer_user_id, location_id, category_id, payment_method_id, credit_card_id, is_auto_pay, auto_pay_type, title, plan_tier, price, cashback_amount, currency, billing_cycle, next_payment_date, is_trial, trial_end_date, notes, attachment_file, attachment_name)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtSub->execute([
                $userId, $payerUserId, $locationId, $categoryId, $paymentMethodId, $creditCardId, $isAutoPay, $autoPayType, $title, $planTier, $price, $cashbackAmount, $currency, $billingCycle, $nextPaymentDate, $isTrial, $trialEndDate, $notes, $attachmentFile, $attachmentName
            ]);
            $subscriptionId = $pdo->lastInsertId();

            // 2. Kategori Tipine Göre Detay Kaydı
            if ($categoryType === 'digital') {
                $accUsername = trim($_POST['account_username'] ?? '');
                $accPassword = $_POST['account_password'] ?? '';
                $websiteUrl  = guvenliUrl($_POST['website_url'] ?? '');
                $profileCount = (int)($_POST['profile_count'] ?? 1);
                $sharedWith   = (int)($_POST['shared_with_count'] ?? 0);

                $encryptedData = sifrele($accPassword);

                $stmtDig = $pdo->prepare("
                    INSERT INTO subscription_digital_details
                    (subscription_id, account_username, account_password_encrypted, encryption_iv, website_url, profile_count, shared_with_count)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtDig->execute([
                    $subscriptionId, $accUsername, $encryptedData['encrypted'], $encryptedData['iv'], $websiteUrl, $profileCount, $sharedWith
                ]);
            } elseif ($categoryType === 'utility') {
                $companyName = trim($_POST['company_name'] ?? '');
                $subscriberNo = trim($_POST['subscriber_no'] ?? '');
                $meterNo = trim($_POST['meter_no'] ?? '');
                $installationNo = trim($_POST['installation_no'] ?? '');
                $billingCutDay = !empty($_POST['billing_cut_day']) ? (int)$_POST['billing_cut_day'] : null;
                $dueDay = !empty($_POST['due_day']) ? (int)$_POST['due_day'] : null;
                $isUtilAutoPay = !empty($_POST['is_auto_pay']) ? 1 : 0;
                $utilAutoPayType = !empty($_POST['auto_pay_type']) ? $_POST['auto_pay_type'] : null;
                $utilAutoPayBank = '';
                $utilAutoPaySourceTitle = '';

                $stmtUtil = $pdo->prepare("
                    INSERT INTO subscription_utility_details
                    (subscription_id, company_name, subscriber_no, meter_no, installation_no, billing_cut_day, due_day, is_auto_pay, auto_pay_type, auto_pay_bank, auto_pay_source_title)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtUtil->execute([
                    $subscriptionId, $companyName, $subscriberNo, $meterNo, $installationNo, $billingCutDay, $dueDay,
                    $isUtilAutoPay, $utilAutoPayType, $utilAutoPayBank, $utilAutoPaySourceTitle
                ]);
            } elseif ($categoryType === 'telecom') {
                $operatorName = trim($_POST['operator_name'] ?? '');
                $serviceType = $_POST['service_type'] ?? 'mobile';
                $phoneOrLine = trim($_POST['phone_or_line_no'] ?? '');
                $speedQuota = trim($_POST['speed_or_quota'] ?? '');
                $commStart = !empty($_POST['commitment_start']) ? $_POST['commitment_start'] : null;
                $commEnd = !empty($_POST['commitment_end']) ? $_POST['commitment_end'] : null;
                $isTelAutoPay = !empty($_POST['is_auto_pay']) ? 1 : 0;
                $telAutoPayType = !empty($_POST['auto_pay_type']) ? $_POST['auto_pay_type'] : null;
                $telAutoPayBank = '';
                $telAutoPaySourceTitle = '';

                $stmtTel = $pdo->prepare("
                    INSERT INTO subscription_telecom_details
                    (subscription_id, operator_name, service_type, phone_or_line_no, speed_or_quota, commitment_start, commitment_end, post_commitment_price, device_rental_fee, is_auto_pay, auto_pay_type, auto_pay_bank, auto_pay_source_title)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtTel->execute([
                    $subscriptionId, $operatorName, $serviceType, $phoneOrLine, $speedQuota, $commStart, $commEnd, $postPrice, $deviceFee,
                    $isTelAutoPay, $telAutoPayType, $telAutoPayBank, $telAutoPaySourceTitle
                ]);
            } elseif ($categoryType === 'insurance') {
                $insType = $_POST['ins_type'] ?? 'insurance';
                $insCompany = trim($_POST['ins_company'] ?? '');
                $insPolicyNo = trim($_POST['ins_policy_no'] ?? '');
                $insItem = trim($_POST['ins_item'] ?? '');
                $insAgencyName = trim($_POST['ins_agency_name'] ?? '');
                $insAgencyPhone = trim($_POST['ins_agency_phone'] ?? '');
                $insStart = !empty($_POST['ins_start_date']) ? $_POST['ins_start_date'] : null;
                $insEnd = !empty($_POST['ins_end_date']) ? $_POST['ins_end_date'] : null;
                $insPayType = $_POST['ins_payment_type'] ?? 'single';
                $insInstallCount = (int)($_POST['ins_installment_count'] ?? 1);
                $insInstallAmount = $instAmount;
                if ($insPayType === 'installment' && empty($insInstallAmount) && $price > 0 && $insInstallCount > 0) {
                    $insInstallAmount = round($price / $insInstallCount, 2);
                }

                $stmtIns = $pdo->prepare("
                    INSERT INTO subscription_insurance_details
                    (subscription_id, insurance_type, company_name, policy_no, insured_item, agency_name, agency_phone, policy_start_date, policy_end_date, payment_type, installment_count, installment_amount)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtIns->execute([
                    $subscriptionId, $insType, $insCompany, $insPolicyNo, $insItem, $insAgencyName, $insAgencyPhone, $insStart, $insEnd, $insPayType, $insInstallCount, $insInstallAmount
                ]);
            } elseif ($categoryType === 'bes') {
                $besCompany = trim($_POST['bes_company'] ?? '');
                $besContractNo = trim($_POST['bes_contract_no'] ?? '');
                $besPaymentDay = !empty($_POST['bes_payment_day']) ? (int)$_POST['bes_payment_day'] : null;
                $besOwnerRelation = trim($_POST['bes_owner_relation'] ?? 'Kendim');
                $besAutoPaySource = trim($_POST['bes_auto_pay_source'] ?? '');

                $stmtBes = $pdo->prepare("
                    INSERT INTO subscription_bes_details
                    (subscription_id, company_name, contract_no, payment_day, owner_relation, auto_pay_source)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmtBes->execute([
                    $subscriptionId, $besCompany, $besContractNo, $besPaymentDay, $besOwnerRelation, $besAutoPaySource
                ]);
            }

            // Bilgileri görüntüleme / şifre izni verilen üyeleri subscription_access tablosuna kaydet (Tüm kategoriler için)
            if (!empty($_POST['allowed_users']) && is_array($_POST['allowed_users'])) {
                $stmtAccess = $pdo->prepare("INSERT IGNORE INTO subscription_access (subscription_id, user_id, can_view_credentials) VALUES (?, ?, 1)");
                foreach ($_POST['allowed_users'] as $allowedUid) {
                    $allowedUid = (int)$allowedUid;
                    if ($allowedUid > 0 && $allowedUid !== $userId) {
                        $stmtAccess->execute([$subscriptionId, $allowedUid]);
                    }
                }
            }

            $pdo->commit();
            sistemLogla("Yeni Abonelik Eklendi: {$title} (ID: {$subscriptionId})", 'INFO');

            header('Location: ' . (!empty($_POST['yeni_ekle']) ? 'abonelik-ekle.php?eklendi=' . (int)$subscriptionId : 'abonelikler.php?msg=added'));
            exit;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($yeniBelge) {
                belgeSil($yeniBelge['file']); // kayıt geri alındı, yüklenen dosya ortada kalmasın
            }
            sistemLogla("Abonelik ekleme hatası: " . $e->getMessage(), 'ERROR');
            $error = 'Abonelik kaydedilirken bir hata oluştu. Lütfen bilgileri kontrol edip tekrar deneyin.';
        }
    }
}

$pageTitle = "Yeni Abonelik Ekle - Abonelik Takip";
require_once __DIR__ . '/header.php';
?>

<div class="max-w-3xl mx-auto">
    
    <div class="flex items-center justify-between mb-6 pb-4 border-b border-slate-200 dark:border-slate-800">
        <div>
            <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Yeni abonelik</h1>
            <p class="text-xs sm:text-sm text-slate-500 dark:text-slate-400 mt-1">Birkaç alan yeterli; ayrıntıları sonra da ekleyebilirsiniz.</p>
        </div>
        <a href="abonelikler.php" class="px-3.5 py-1.5 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-slate-700 text-xs font-semibold rounded-xl transition shadow-sm">
            ← Listeye Dön
        </a>
    </div>

    <?php if (!$error && !empty($_GET['eklendi'])): ?>
        <div class="mb-4 p-4 bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-300 dark:border-emerald-500/30 rounded-2xl text-sm text-emerald-800 dark:text-emerald-300">
            Abonelik kaydedildi. <a href="abonelik-detay.php?id=<?= (int)$_GET['eklendi'] ?>" class="font-bold underline">Görüntüle</a>
        </div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="mb-6 p-4 bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/20 rounded-2xl text-rose-600 dark:text-rose-400 text-sm flex items-center gap-2">
            <span>⚠</span>
            <span><?= htmlspecialchars($error) ?></span>
        </div>
    <?php endif; ?>

    <?php require __DIR__ . '/components/abonelik-formu.php'; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
