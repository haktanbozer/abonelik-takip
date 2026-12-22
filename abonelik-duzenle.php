<?php
require_once __DIR__ . '/db.php';
girisKontrol();

$userId = (int)$_SESSION['user_id'];
$id = (int)($_GET['id'] ?? 0);

if (!$id) {
    header("Location: abonelikler.php");
    exit;
}

$error = '';
$success = '';

// Abonelik ve İlişkili Detayları Çek
try {
    $userRole = $_SESSION['role'] ?? 'USER';
    
    // Yöneticiler tüm abonelikleri, üyeler ise kendi eklediklerini veya ödeyicisi olduklarını düzenleyebilir
    $baseQuery = "
        SELECT s.*, c.name as category_name, c.type as category_type,
               dig.account_username, dig.website_url, dig.profile_count, dig.shared_with_count,
               util.company_name, util.subscriber_no, util.meter_no, util.installation_no, util.billing_cut_day, util.due_day,
               util.is_auto_pay as util_is_auto_pay, util.auto_pay_type as util_auto_pay_type, util.auto_pay_bank as util_auto_pay_bank, util.auto_pay_source_title as util_auto_pay_source_title,
               tel.operator_name, tel.service_type, tel.phone_or_line_no, tel.speed_or_quota, tel.commitment_start, tel.commitment_end, tel.post_commitment_price, tel.device_rental_fee,
               tel.is_auto_pay as tel_is_auto_pay, tel.auto_pay_type as tel_auto_pay_type, tel.auto_pay_bank as tel_auto_pay_bank, tel.auto_pay_source_title as tel_auto_pay_source_title,
               ins.insurance_type as ins_type, ins.company_name as ins_company, ins.policy_no as ins_policy_no, ins.insured_item as ins_item, ins.agency_name as ins_agency_name, ins.agency_phone as ins_agency_phone, ins.policy_start_date as ins_start_date, ins.policy_end_date as ins_end_date, ins.payment_type as ins_payment_type, ins.installment_count as ins_installment_count, ins.installment_amount as ins_installment_amount,
               bes.company_name as bes_company, bes.contract_no as bes_contract_no, bes.payment_day as bes_payment_day, bes.owner_relation as bes_owner_relation, bes.auto_pay_source as bes_auto_pay_source
        FROM subscriptions s
        LEFT JOIN categories c ON s.category_id = c.id
        LEFT JOIN subscription_digital_details dig ON s.id = dig.subscription_id
        LEFT JOIN subscription_utility_details util ON s.id = util.subscription_id
        LEFT JOIN subscription_telecom_details tel ON s.id = tel.subscription_id
        LEFT JOIN subscription_insurance_details ins ON s.id = ins.subscription_id
        LEFT JOIN subscription_bes_details bes ON s.id = bes.subscription_id
    ";

    if ($userRole === 'ADMIN') {
        $stmt = $pdo->prepare($baseQuery . " WHERE s.id = ?");
        $stmt->execute([$id]);
    } else {
        $stmt = $pdo->prepare($baseQuery . " WHERE s.id = ? AND (s.user_id = ? OR s.payer_user_id = ?)");
        $stmt->execute([$id, $userId, $userId]);
    }
    $sub = $stmt->fetch();

    if (!$sub) {
        header("Location: abonelikler.php");
        exit;
    }

    $categories = $pdo->query("SELECT * FROM categories ORDER BY sort_order ASC, name ASC")->fetchAll();
    
    // Konumlar (Admin tümünü, normal kullanıcı sadece yetkili olduğu mekanları görebilir)
    $locations = kullaniciKonumlariGetir($userId, $userRole);

    // Ödeme Yöntemleri (Admin tümünü, normal kullanıcı sadece kendisininkileri görebilir)
    if ($userRole === 'ADMIN') {
        $paymentMethods = $pdo->query("SELECT * FROM payment_methods ORDER BY title ASC")->fetchAll();
    } else {
        $stmtPm = $pdo->prepare("SELECT * FROM payment_methods WHERE user_id = ? ORDER BY title ASC");
        $stmtPm->execute([$userId]);
        $paymentMethods = $stmtPm->fetchAll();
    }
    
    // Kredi Kartları
    if ($userRole === 'ADMIN') {
        $stmtCards = $pdo->query("SELECT id, bank_name, card_name, card_last_4 FROM credit_cards WHERE is_active = 1 ORDER BY bank_name ASC");
    } else {
        $stmtCards = $pdo->prepare("SELECT id, bank_name, card_name, card_last_4 FROM credit_cards WHERE user_id = ? AND is_active = 1 ORDER BY bank_name ASC");
        $stmtCards->execute([$userId]);
    }
    $creditCards = $stmtCards->fetchAll();

    // Aktif Kullanıcılar
    $stmtUsers = $pdo->query("SELECT id, username, full_name, role FROM users WHERE status = 'active' ORDER BY full_name ASC, username ASC");
    $allUsers = $stmtUsers->fetchAll();

    // Bu abonelik için şifreyi görebilen kullanıcı ID'leri
    $stmtAcc = $pdo->prepare("SELECT user_id FROM subscription_access WHERE subscription_id = ? AND can_view_credentials = 1");
    $stmtAcc->execute([$id]);
    $currentAllowedUsers = $stmtAcc->fetchAll(PDO::FETCH_COLUMN) ?: [];

} catch (Exception $e) {
    sistemLogla("Abonelik düzenleme veri çekme hatası: " . $e->getMessage(), 'ERROR');
    header("Location: abonelikler.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfKontrol($_POST['csrf_token'] ?? '');

    $categoryId = (int)($_POST['category_id'] ?? $sub['category_id']);
    $locationId = !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
    $payerUserId = !empty($_POST['payer_user_id']) ? (int)$_POST['payer_user_id'] : ($sub['payer_user_id'] ?: $userId);
    $paymentMethodId = !empty($_POST['payment_method_id']) ? (int)$_POST['payment_method_id'] : null;
    $creditCardId = !empty($_POST['credit_card_id']) ? (int)$_POST['credit_card_id'] : null;

    // IDOR Güvenliği: Kredi kartı, ödeme yöntemi ve mekan doğrulama
    $isAdmin = ($userRole === 'ADMIN');
    if ($creditCardId !== null && !$isAdmin && $creditCardId !== (int)$sub['credit_card_id']) {
        $checkCard = $pdo->prepare("SELECT id FROM credit_cards WHERE id = ? AND user_id = ? AND is_active = 1");
        $checkCard->execute([$creditCardId, $userId]);
        if ($checkCard->rowCount() === 0) {
            $creditCardId = null;
        }
    }
    if ($paymentMethodId !== null && !$isAdmin && $paymentMethodId !== (int)$sub['payment_method_id']) {
        $checkPm = $pdo->prepare("SELECT id FROM payment_methods WHERE id = ? AND user_id = ?");
        $checkPm->execute([$paymentMethodId, $userId]);
        if ($checkPm->rowCount() === 0) {
            $paymentMethodId = null;
        }
    }
    if ($locationId !== null && $locationId !== (int)$sub['location_id']) {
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
        $payerUserId = (int)($sub['payer_user_id'] ?: $sub['user_id']);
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
    $status = secenekDogrula($_POST['status'] ?? '', ['active', 'paused', 'canceled'], $sub['status']);
    $nextPaymentDate = !empty($_POST['next_payment_date']) ? $_POST['next_payment_date'] : null;
    $isTrial = !empty($_POST['is_trial']) ? 1 : 0;
    $trialEndDate = ($isTrial && !empty($_POST['trial_end_date'])) ? $_POST['trial_end_date'] : null;
    $isAutoPay = !empty($_POST['is_auto_pay']) ? 1 : 0;
    $autoPayType = $isAutoPay ? secenekDogrula($_POST['auto_pay_type'] ?? '', ['credit_card', 'bank_account', 'other'], 'credit_card') : null;
    $notes = trim($_POST['notes'] ?? '');

    // Belge / Poliçe / Sözleşme Dosya İşlemleri (eski dosya ancak kayıt güncellendikten sonra silinir)
    $attachmentFile = $sub['attachment_file'];
    $attachmentName = $sub['attachment_name'];
    if (!empty($_POST['remove_document'])) {
        $attachmentFile = null;
        $attachmentName = null;
    }

    $yeniBelge = null;
    if (empty($error) && !empty($title)) {
        try {
            $yeniBelge = belgeYukle($_FILES['document'] ?? null);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }
    if ($yeniBelge) {
        $attachmentFile = $yeniBelge['file'];
        $attachmentName = $yeniBelge['name'];
    }

    if (empty($title)) {
        $error = 'Abonelik başlığı boş bırakılamaz.';
    } elseif (empty($error)) {
        try {
            $pdo->beginTransaction();

            // Kategori tipini kontrol et
            $stmtCatType = $pdo->prepare("SELECT type FROM categories WHERE id = ?");
            $stmtCatType->execute([$categoryId]);
            $catType = $stmtCatType->fetchColumn() ?: 'general';

            // Sigorta taksitli ödeme tutar ve döngü senkronizasyonu
            $insPayType = $_POST['ins_payment_type'] ?? 'single';
            if ($catType === 'insurance' && $insPayType === 'installment') {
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

            // 1. Ana Abonelik Güncellemesi (Yetki Korumalı ve Belge Eki ile)
            if ($isAdmin) {
                $stmtUpd = $pdo->prepare("
                    UPDATE subscriptions SET
                        payer_user_id = ?, location_id = ?, category_id = ?, payment_method_id = ?, credit_card_id = ?, is_auto_pay = ?, auto_pay_type = ?, title = ?, plan_tier = ?, price = ?, cashback_amount = ?, 
                        currency = ?, billing_cycle = ?, status = ?, next_payment_date = ?, 
                        is_trial = ?, trial_end_date = ?, notes = ?, attachment_file = ?, attachment_name = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmtUpd->execute([
                    $payerUserId, $locationId, $categoryId, $paymentMethodId, $creditCardId, $isAutoPay, $autoPayType, $title, $planTier, $price, $cashbackAmount,
                    $currency, $billingCycle, $status, $nextPaymentDate,
                    $isTrial, $trialEndDate, $notes, $attachmentFile, $attachmentName,
                    $id
                ]);
            } else {
                $stmtUpd = $pdo->prepare("
                    UPDATE subscriptions SET
                        payer_user_id = ?, location_id = ?, category_id = ?, payment_method_id = ?, credit_card_id = ?, is_auto_pay = ?, auto_pay_type = ?, title = ?, plan_tier = ?, price = ?, cashback_amount = ?, 
                        currency = ?, billing_cycle = ?, status = ?, next_payment_date = ?, 
                        is_trial = ?, trial_end_date = ?, notes = ?, attachment_file = ?, attachment_name = ?, updated_at = NOW()
                    WHERE id = ? AND (user_id = ? OR payer_user_id = ?)
                ");
                $stmtUpd->execute([
                    $payerUserId, $locationId, $categoryId, $paymentMethodId, $creditCardId, $isAutoPay, $autoPayType, $title, $planTier, $price, $cashbackAmount,
                    $currency, $billingCycle, $status, $nextPaymentDate,
                    $isTrial, $trialEndDate, $notes, $attachmentFile, $attachmentName,
                    $id, $userId, $userId
                ]);
            }

            // Fiyat Değişikliği Tespiti ve Zam Geçmişi Kaydı
            $oldPrice = (float)$sub['price'];
            $newPrice = (float)$price;
            if ($oldPrice > 0 && abs($newPrice - $oldPrice) >= 0.01) {
                $pct = round((($newPrice - $oldPrice) / $oldPrice) * 100, 2);
                $changeNote = ($newPrice > $oldPrice) ? "Fiyat artışı" : "Fiyat indirimi";
                try {
                    $stmtHist = $pdo->prepare("
                        INSERT INTO `subscription_price_history` 
                        (`subscription_id`, `user_id`, `old_price`, `new_price`, `percentage_change`, `currency`, `notes`, `changed_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stmtHist->execute([$id, $userId, $oldPrice, $newPrice, $pct, $currency, $changeNote]);
                } catch (Exception $e) {
                    sistemLogla("Fiyat geçmişi kaydı hatası: " . $e->getMessage(), 'WARNING');
                }
            }

            // 2. Alt Tabloları Güncelle
            if ($catType === 'digital') {
                $accUsername = trim($_POST['account_username'] ?? '');
                $websiteUrl  = guvenliUrl($_POST['website_url'] ?? '');
                $profileCount = (int)($_POST['profile_count'] ?? 1);
                $newPass = $_POST['account_password'] ?? '';

                if (!empty($newPass)) {
                    $enc = sifrele($newPass);
                    $stmtDig = $pdo->prepare("
                        INSERT INTO subscription_digital_details (subscription_id, account_username, account_password_encrypted, encryption_iv, website_url, profile_count)
                        VALUES (?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE account_username = ?, account_password_encrypted = ?, encryption_iv = ?, website_url = ?, profile_count = ?
                    ");
                    $stmtDig->execute([
                        $id, $accUsername, $enc['encrypted'], $enc['iv'], $websiteUrl, $profileCount,
                        $accUsername, $enc['encrypted'], $enc['iv'], $websiteUrl, $profileCount
                    ]);
                } else {
                    $stmtDig = $pdo->prepare("
                        INSERT INTO subscription_digital_details (subscription_id, account_username, website_url, profile_count)
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE account_username = ?, website_url = ?, profile_count = ?
                    ");
                    $stmtDig->execute([
                        $id, $accUsername, $websiteUrl, $profileCount,
                        $accUsername, $websiteUrl, $profileCount
                    ]);
                }
            } elseif ($catType === 'utility') {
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
                    INSERT INTO subscription_utility_details (subscription_id, company_name, subscriber_no, meter_no, installation_no, billing_cut_day, due_day, is_auto_pay, auto_pay_type, auto_pay_bank, auto_pay_source_title)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE company_name = ?, subscriber_no = ?, meter_no = ?, installation_no = ?, billing_cut_day = ?, due_day = ?, is_auto_pay = ?, auto_pay_type = ?, auto_pay_bank = ?, auto_pay_source_title = ?
                ");
                $stmtUtil->execute([
                    $id, $companyName, $subscriberNo, $meterNo, $installationNo, $billingCutDay, $dueDay, $isUtilAutoPay, $utilAutoPayType, $utilAutoPayBank, $utilAutoPaySourceTitle,
                    $companyName, $subscriberNo, $meterNo, $installationNo, $billingCutDay, $dueDay, $isUtilAutoPay, $utilAutoPayType, $utilAutoPayBank, $utilAutoPaySourceTitle
                ]);
            } elseif ($catType === 'telecom') {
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
                    INSERT INTO subscription_telecom_details (subscription_id, operator_name, service_type, phone_or_line_no, speed_or_quota, commitment_start, commitment_end, post_commitment_price, device_rental_fee, is_auto_pay, auto_pay_type, auto_pay_bank, auto_pay_source_title)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE operator_name = ?, service_type = ?, phone_or_line_no = ?, speed_or_quota = ?, commitment_start = ?, commitment_end = ?, post_commitment_price = ?, device_rental_fee = ?, is_auto_pay = ?, auto_pay_type = ?, auto_pay_bank = ?, auto_pay_source_title = ?
                ");
                $stmtTel->execute([
                    $id, $operatorName, $serviceType, $phoneOrLine, $speedQuota, $commStart, $commEnd, $postPrice, $deviceFee, $isTelAutoPay, $telAutoPayType, $telAutoPayBank, $telAutoPaySourceTitle,
                    $operatorName, $serviceType, $phoneOrLine, $speedQuota, $commStart, $commEnd, $postPrice, $deviceFee, $isTelAutoPay, $telAutoPayType, $telAutoPayBank, $telAutoPaySourceTitle
                ]);
            } elseif ($catType === 'insurance') {
                $insType = !empty($_POST['ins_type']) ? $_POST['ins_type'] : ($sub['ins_type'] ?? 'insurance');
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
                    ON DUPLICATE KEY UPDATE 
                        insurance_type = ?, company_name = ?, policy_no = ?, insured_item = ?, agency_name = ?, agency_phone = ?, 
                        policy_start_date = ?, policy_end_date = ?, payment_type = ?, installment_count = ?, installment_amount = ?
                ");
                $stmtIns->execute([
                    $id, $insType, $insCompany, $insPolicyNo, $insItem, $insAgencyName, $insAgencyPhone, $insStart, $insEnd, $insPayType, $insInstallCount, $insInstallAmount,
                    $insType, $insCompany, $insPolicyNo, $insItem, $insAgencyName, $insAgencyPhone, $insStart, $insEnd, $insPayType, $insInstallCount, $insInstallAmount
                ]);
            } elseif ($catType === 'bes') {
                $besCompany = trim($_POST['bes_company'] ?? '');
                $besContractNo = trim($_POST['bes_contract_no'] ?? '');
                $besPaymentDay = !empty($_POST['bes_payment_day']) ? (int)$_POST['bes_payment_day'] : null;
                $besOwnerRelation = trim($_POST['bes_owner_relation'] ?? 'Kendim');
                $besAutoPaySource = trim($_POST['bes_auto_pay_source'] ?? '');

                $stmtBes = $pdo->prepare("
                    INSERT INTO subscription_bes_details
                    (subscription_id, company_name, contract_no, payment_day, owner_relation, auto_pay_source)
                    VALUES (?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        company_name = ?, contract_no = ?, payment_day = ?, owner_relation = ?, auto_pay_source = ?
                ");
                $stmtBes->execute([
                    $id, $besCompany, $besContractNo, $besPaymentDay, $besOwnerRelation, $besAutoPaySource,
                    $besCompany, $besContractNo, $besPaymentDay, $besOwnerRelation, $besAutoPaySource
                ]);
            }

            // Bilgileri görüntüleme / şifre yetkilerini güncelle (Tüm kategoriler için)
            $pdo->prepare("DELETE FROM subscription_access WHERE subscription_id = ?")->execute([$id]);
            if (!empty($_POST['allowed_users']) && is_array($_POST['allowed_users'])) {
                $stmtInsAcc = $pdo->prepare("INSERT IGNORE INTO subscription_access (subscription_id, user_id, can_view_credentials) VALUES (?, ?, 1)");
                foreach ($_POST['allowed_users'] as $allowedUid) {
                    $allowedUid = (int)$allowedUid;
                    if ($allowedUid > 0 && $allowedUid != $sub['user_id']) {
                        $stmtInsAcc->execute([$id, $allowedUid]);
                    }
                }
            }

            $pdo->commit();
            if ($sub['attachment_file'] !== $attachmentFile) {
                belgeSil($sub['attachment_file']);
            }
            sistemLogla("Abonelik Güncellendi: {$title} (ID: {$id})", 'INFO');

            header("Location: abonelik-detay.php?id={$id}&msg=updated");
            exit;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($yeniBelge) {
                belgeSil($yeniBelge['file']); // kayıt geri alındı, yüklenen dosya ortada kalmasın
            }
            sistemLogla("Abonelik güncelleme hatası: " . $e->getMessage(), 'ERROR');
            $error = 'Güncelleme sırasında bir hata oluştu. Lütfen bilgileri kontrol edip tekrar deneyin.';
        }
    }
}

$pageTitle = "Aboneliği düzenle - Abonelik Takip";
require_once __DIR__ . '/header.php';
?>

<div class="max-w-3xl mx-auto">
    <div class="flex items-center justify-between mb-6 pb-4 border-b border-slate-200 dark:border-slate-800">
        <div>
            <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Aboneliği düzenle</h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5"><?= htmlspecialchars($sub['title']) ?> kaydını güncelleyin.</p>
        </div>
        <a href="abonelik-detay.php?id=<?= $sub['id'] ?>" class="px-3.5 py-1.5 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-slate-700 text-xs font-semibold rounded-xl transition shadow-sm">
            ← Detaya Dön
        </a>
    </div>

    <?php if ($error): ?>
        <div class="mb-6 p-4 bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/20 rounded-2xl text-rose-600 dark:text-rose-400 text-sm">
            <?= htmlspecialchars($error) ?>
        </div>
    <?php endif; ?>

    <?php require __DIR__ . '/components/abonelik-formu.php'; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
