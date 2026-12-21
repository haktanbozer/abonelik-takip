<?php
/**
 * Abonelik ve Fatura Takip Sistemi - Ödeme geçmişi
 *
 * payments: her gerçekleşen ödeme. Abonelik silinse de harcama geçmişi kalsın diye başlık,
 * kategori ve ödeme aracı kayıt anındaki haliyle saklanır.
 * payment_shares: ortak masraflarda o dönem kimin payını ödediği.
 */
if (!isset($pdo)) {
    http_response_code(403);
    die('Doğrudan erişim engellendi.');
}

/** "1.250,50" ve "1250.50" biçimlerini okur; geçersizse null döner. */
function tutarOku($deger) {
    $deger = str_replace([' ', "\xC2\xA0"], '', is_scalar($deger) ? (string)$deger : '');
    if (strpos($deger, ',') !== false) {
        $deger = str_replace(',', '.', str_replace('.', '', $deger));
    }
    return preg_match('/^\d{1,8}(\.\d+)?$/', $deger) ? round((float)$deger, 2) : null;
}

/** Bugünden ileri olmayan geçerli bir Y-m-d tarihi döner, değilse null. */
function odemeTarihiOku($deger) {
    $deger = is_string($deger) ? $deger : '';
    $tarih = DateTime::createFromFormat('!Y-m-d', $deger);
    return ($tarih && $tarih->format('Y-m-d') === $deger && $deger >= '2000-01-01' && $deger <= date('Y-m-d')) ? $deger : null;
}

/** Ödeme hesaplarında gereken alanlarla abonelikleri getirir. $kosul: "s.id = ?" gibi SQL koşulu. */
function odemeAbonelikleri($kosul, array $parametreler, $kilitle = false) {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT s.id, s.title, s.price, s.currency, s.billing_cycle, s.next_payment_date,
               COALESCE(s.payer_user_id, s.user_id) as payer_user_id,
               u.due_day as util_due_day, bes.payment_day as bes_due_day,
               c.name as category_name, c.type as category_type,
               ins.payment_type as ins_payment_type, ins.installment_amount as ins_installment_amount,
               ins.policy_start_date as ins_start_date, ins.policy_end_date as ins_end_date,
               cc.bank_name as cc_bank_name, cc.card_name as cc_card_name, cc.card_last_4 as cc_card_last_4,
               pm.title as pm_title
        FROM subscriptions s
        LEFT JOIN categories c ON s.category_id = c.id
        LEFT JOIN subscription_utility_details u ON s.id = u.subscription_id
        LEFT JOIN subscription_bes_details bes ON s.id = bes.subscription_id
        LEFT JOIN subscription_insurance_details ins ON s.id = ins.subscription_id
        LEFT JOIN credit_cards cc ON s.credit_card_id = cc.id
        LEFT JOIN payment_methods pm ON s.payment_method_id = pm.id
        WHERE {$kosul}" . ($kilitle ? ' FOR UPDATE' : ''));
    $stmt->execute($parametreler);
    $abonelikler = $stmt->fetchAll();
    foreach ($abonelikler as &$sub) {
        $sub['taksitli'] = $sub['category_type'] === 'insurance' && $sub['ins_payment_type'] === 'installment';
        $sub['tek_seferlik'] = !$sub['taksitli'] && $sub['billing_cycle'] === 'one_time';
        $sub['tutar'] = ($sub['taksitli'] && $sub['ins_installment_amount'] > 0) ? (float)$sub['ins_installment_amount'] : (float)$sub['price'];
    }
    return $abonelikler;
}

/** Kullanıcının ödeme işleyebileceği aboneliği (sahibi, ödeyeni veya yönetici) getirir. */
function odemeAboneligi($subId, $userId, $isAdmin, $kilitle = false) {
    $sonuc = $isAdmin
        ? odemeAbonelikleri('s.id = ?', [$subId], $kilitle)
        : odemeAbonelikleri('s.id = ? AND (s.user_id = ? OR s.payer_user_id = ?)', [$subId, $userId, $userId], $kilitle);
    return $sonuc[0] ?? null;
}

/** Ödenen dönemden sonraki vade; tek seferlik ödemede null. */
function sonrakiVade(array $sub) {
    if ($sub['tek_seferlik']) {
        return null;
    }
    $ts = strtotime($sub['next_payment_date'] ?: date('Y-m-d'));

    // Asıl ödeme günü korunur: 31'i olmayan ayda ayın son gününe düşer, sonraki ay yine 31 olur
    $gun = (int)date('j', $ts);
    if ($sub['util_due_day'] >= 1 && $sub['util_due_day'] <= 31) {
        $gun = (int)$sub['util_due_day'];
    } elseif ($sub['bes_due_day'] >= 1 && $sub['bes_due_day'] <= 31) {
        $gun = (int)$sub['bes_due_day'];
    } elseif ($sub['taksitli'] && !empty($sub['ins_start_date'])) {
        $gun = (int)date('j', strtotime($sub['ins_start_date']));
    }

    $aylar = ['annual' => 12, 'semi_annual' => 6, 'quarterly' => 3];
    $ekle = $sub['taksitli'] ? 1 : ($aylar[$sub['billing_cycle']] ?? 1);
    $ayBasi = strtotime("+{$ekle} months", strtotime(date('Y-m-01', $ts)));
    return date('Y-m-', $ayBasi) . sprintf('%02d', min($gun, (int)date('t', $ayBasi)));
}

/**
 * Ödemeyi geçmişe yazar.
 * $donemiKapat true ise vade ilerletilir ve ortakların o dönemki durumu kaydedilip yeni dönem için sıfırlanır.
 * Çağıran, işlemi (transaction) kendisi yönetir.
 */
function odemeKaydet(array $sub, $userId, $tutar, $tarih, $belge, $donemiKapat) {
    global $pdo;
    $kaynak = null;
    if (!empty($sub['cc_bank_name'])) {
        $kaynak = $sub['cc_bank_name'] . ' ' . $sub['cc_card_name'] . (!empty($sub['cc_card_last_4']) ? " •••• {$sub['cc_card_last_4']}" : '');
    } elseif (!empty($sub['pm_title'])) {
        $kaynak = $sub['pm_title'];
    }
    $yeniVade = $donemiKapat ? sonrakiVade($sub) : null;

    $pdo->prepare("
        INSERT INTO payments (subscription_id, title, category_name, payer_user_id, created_by, amount, expected_amount, currency, paid_at,
                              closes_period, due_date, next_due_date, payment_source, receipt_file, receipt_name)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        $sub['id'], $sub['title'], $sub['category_name'], $sub['payer_user_id'], $userId, $tutar, $sub['tutar'], $sub['currency'], $tarih,
        $donemiKapat ? 1 : 0, $donemiKapat ? $sub['next_payment_date'] : null, $yeniVade,
        $kaynak, $belge['file'] ?? null, $belge['name'] ?? null
    ]);
    $odemeId = (int)$pdo->lastInsertId();

    if ($donemiKapat) {
        $pdo->prepare("
            INSERT INTO payment_shares (payment_id, share_id, person_name, amount, is_paid)
            SELECT ?, id, person_name, share_amount, COALESCE(is_paid, 0) FROM subscription_shares WHERE subscription_id = ?
        ")->execute([$odemeId, $sub['id']]);
        if (!$sub['tek_seferlik']) {
            $pdo->prepare("UPDATE subscription_shares SET is_paid = 0, last_paid_date = NULL WHERE subscription_id = ?")->execute([$sub['id']]);
        }
        $pdo->prepare("UPDATE subscriptions SET next_payment_date = ?, billing_cycle = ? WHERE id = ?")
            ->execute([$yeniVade, $sub['taksitli'] ? 'monthly' : $sub['billing_cycle'], $sub['id']]);
    }
    return ['id' => $odemeId, 'yeni_vade' => $yeniVade];
}

/**
 * Kullanıcının düzeltebileceği ödeme kaydı. Aboneliği duran kayıtlarda aboneliği düzenleyebilenler,
 * aboneliği silinmiş kayıtlarda ödeyen kişi yetkilidir.
 */
function odemeGetir($odemeId, $userId, $isAdmin, $kilitle = false) {
    global $pdo;
    $stmt = $pdo->prepare("
        SELECT p.*, s.id as abonelik_var, s.next_payment_date
        FROM payments p LEFT JOIN subscriptions s ON s.id = p.subscription_id
        WHERE p.id = ?" . ($isAdmin ? '' : ' AND (s.user_id = ? OR s.payer_user_id = ? OR (s.id IS NULL AND p.payer_user_id = ?))')
        . ($kilitle ? ' FOR UPDATE' : ''));
    $stmt->execute($isAdmin ? [$odemeId] : [$odemeId, $userId, $userId, $userId]);
    return $stmt->fetch() ?: null;
}

/**
 * Ödemeyi siler. Abonelik hâlâ bu ödemenin açtığı dönemdeyse vade ve ortak durumları da geri alınır.
 * @return bool Vade geri alındıysa true
 */
function odemeGeriAl(array $odeme) {
    global $pdo;
    $geriAl = false;
    if ($odeme['abonelik_var'] && $odeme['closes_period'] && $odeme['next_payment_date'] === $odeme['next_due_date']) {
        $stmt = $pdo->prepare("SELECT MAX(id) FROM payments WHERE subscription_id = ? AND closes_period = 1");
        $stmt->execute([$odeme['subscription_id']]);
        $geriAl = (int)$stmt->fetchColumn() === (int)$odeme['id'];
    }
    if ($geriAl) {
        $pdo->prepare("UPDATE subscriptions SET next_payment_date = ? WHERE id = ?")->execute([$odeme['due_date'], $odeme['subscription_id']]);
        $pdo->prepare("
            UPDATE subscription_shares sh JOIN payment_shares ps ON ps.share_id = sh.id
            SET sh.last_paid_date = IF(ps.is_paid = 1, ?, NULL), sh.is_paid = ps.is_paid
            WHERE ps.payment_id = ? AND sh.subscription_id = ?
        ")->execute([$odeme['paid_at'], $odeme['id'], $odeme['subscription_id']]);
    }
    $pdo->prepare("DELETE FROM payment_shares WHERE payment_id = ?")->execute([$odeme['id']]);
    $pdo->prepare("DELETE FROM payments WHERE id = ?")->execute([$odeme['id']]);
    return $geriAl;
}

/** Ödeme satırlarına ortak paylarını ekler (tek sorgu). */
function odemeOrtaklariniEkle(array $odemeler) {
    global $pdo;
    $harita = [];
    foreach (array_chunk(array_column($odemeler, 'id'), 500) as $grup) {
        $stmt = $pdo->prepare("SELECT id, payment_id, person_name, amount, is_paid FROM payment_shares WHERE payment_id IN ("
            . implode(',', array_fill(0, count($grup), '?')) . ") ORDER BY id ASC");
        $stmt->execute($grup);
        foreach ($stmt->fetchAll() as $pay) {
            $harita[$pay['payment_id']][] = $pay;
        }
    }
    foreach ($odemeler as &$o) {
        $o['ortaklar'] = $harita[$o['id']] ?? [];
    }
    return $odemeler;
}

/** Bir faturanın olağan dışı sayılması için önceki ödemelerin ortalamasından en az bu kadar (%) sapması gerekir. */
const OLAGAN_DISI_YUZDE = 25;

/**
 * Ödemeyi, aynı aboneliğin ondan önceki en çok 6 ödemesinin ortalamasıyla karşılaştırır.
 * $gecmis: yeniden eskiye sıralı tutarlar. En az 3 önceki ödeme yoksa veya fark küçükse null döner.
 */
function olaganDisiFark($tutar, array $gecmis) {
    $gecmis = array_slice(array_map('floatval', $gecmis), 0, 6);
    if (count($gecmis) < 3) {
        return null;
    }
    $ortalama = array_sum($gecmis) / count($gecmis);
    if ($ortalama <= 0) {
        return null;
    }
    $yuzde = (int)round((($tutar - $ortalama) / $ortalama) * 100);
    return abs($yuzde) >= OLAGAN_DISI_YUZDE
        ? ['yuzde' => $yuzde, 'ortalama' => $ortalama, 'adet' => count($gecmis)]
        : null;
}

/** Yeni kaydedilen ödeme olağan dışıysa kullanıcıya gösterilecek cümle, değilse ''. */
function olaganDisiUyarisi($subId, $odemeId, $tutar, $birim, $tarih) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT amount FROM payments WHERE subscription_id = ? AND currency = ? AND id != ? AND paid_at <= ? ORDER BY paid_at DESC, id DESC LIMIT 6");
    $stmt->execute([$subId, $birim, $odemeId, $tarih]);
    $fark = olaganDisiFark($tutar, $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (!$fark) {
        return '';
    }
    return "Bu tutar, önceki {$fark['adet']} ödemenin ortalamasından (" . paraFormat($fark['ortalama'], $birim) . ') %' . abs($fark['yuzde'])
        . ($fark['yuzde'] > 0 ? ' yüksek.' : ' düşük.');
}

/**
 * Aboneliklerin verilen aylardaki beklenen ödemeleri.
 * @param string[] $aylar Y-m listesi, eskiden yeniye
 * @return array [ay => [['title' => .., 'tutar' => ..], ...]]
 */
function beklenenOdemeler(array $abonelikler, array $aylar) {
    $sonuc = array_fill_keys($aylar, []);
    $sonAy = end($aylar);
    foreach ($abonelikler as $sub) {
        for ($i = 0; $i < 600 && !empty($sub['next_payment_date']); $i++) {
            $ay = substr($sub['next_payment_date'], 0, 7);
            if ($ay > $sonAy || ($sub['taksitli'] && !empty($sub['ins_end_date']) && $sub['next_payment_date'] > $sub['ins_end_date'])) {
                break;
            }
            if (isset($sonuc[$ay])) {
                $sonuc[$ay][] = ['title' => $sub['title'], 'tutar' => $sub['tutar']];
            }
            $sub['next_payment_date'] = sonrakiVade($sub);
        }
    }
    return $sonuc;
}
