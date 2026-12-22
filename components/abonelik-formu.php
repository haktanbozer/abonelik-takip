<?php
/**
 * Abonelik formu: abonelik-ekle.php ve abonelik-duzenle.php ortak kullanır.
 * Sık gereken alanlar üstte, kalanlar açılır bölümlerdedir. Davranışlar: assets/abonelik-formu.js
 *
 * Beklenen: $categories, $locations, $paymentMethods, $creditCards, $allUsers, $userId;
 * düzenlemede ayrıca $sub ve $currentAllowedUsers.
 */
if (!isset($pdo, $categories)) {
    http_response_code(403);
    die('Doğrudan erişim engellendi.');
}

$duzenle = isset($sub);
$gonderildi = $_SERVER['REQUEST_METHOD'] === 'POST'; // hata sonrası girilenler korunur

/** Alanın değeri: gönderilen → kayıtlı → varsayılan */
$deger = function ($ad, $varsayilan = '', $kayitli = null) use ($duzenle, $gonderildi) {
    global $sub;
    if ($gonderildi && isset($_POST[$ad]) && is_scalar($_POST[$ad])) {
        return (string)$_POST[$ad];
    }
    return (string)($duzenle ? ($sub[$kayitli ?: $ad] ?? '') : $varsayilan);
};
/** Kayıtlı 1250.50 → "1250,50"; sıfır boş gösterilir. Kullanıcının yazdığına dokunulmaz. */
$tutarDegeri = function ($ad) use ($deger, $gonderildi) {
    $d = $deger($ad);
    if ($gonderildi && isset($_POST[$ad])) {
        return $d;
    }
    return (float)$d > 0 ? number_format((float)$d, 2, ',', '') : ($ad === 'price' && $d !== '' ? '0' : '');
};
$isaretli = function ($ad) use ($duzenle, $gonderildi) {
    global $sub;
    return $gonderildi ? !empty($_POST[$ad]) : ($duzenle && !empty($sub[$ad]));
};
/** Alanlardan biri doluysa bölüm açık gelir */
$dolu = function (array $degerler) {
    foreach ($degerler as $d) {
        if ($d !== '') {
            return true;
        }
    }
    return false;
};

$girdiSinifi = 'w-full p-3 bg-slate-50 dark:bg-slate-950 border border-slate-300 dark:border-slate-700 rounded-xl text-slate-900 dark:text-white text-sm focus:ring-2 focus:ring-blue-500 outline-none';
$etiketSinifi = 'block text-sm font-semibold text-slate-700 dark:text-slate-300 mb-1.5';
$ipucuSinifi = 'text-xs text-slate-600 dark:text-slate-400 mt-1';
$kutuSinifi = 'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-2xl shadow-sm';

/** Etiketi alana bağlı giriş. $ek: tur, ipucu, zorunlu, ornek, oz (ek öznitelikler, güvenli HTML) */
$alan = function ($ad, $etiket, $icerik, array $ek = []) use ($girdiSinifi, $etiketSinifi, $ipucuSinifi) {
    $ipucu = $ek['ipucu'] ?? '';
    echo '<div id="' . $ad . '_kutu"><label for="' . $ad . '" id="' . $ad . '_etiket" class="' . $etiketSinifi . '">' . htmlspecialchars($etiket) . '</label>'
        . '<input type="' . ($ek['tur'] ?? 'text') . '" name="' . $ad . '" id="' . $ad . '" value="' . htmlspecialchars($icerik) . '"'
        . (isset($ek['ornek']) ? ' placeholder="' . htmlspecialchars($ek['ornek']) . '"' : '')
        . (!empty($ek['zorunlu']) ? ' required' : '') . ($ipucu !== '' ? ' aria-describedby="' . $ad . '_ipucu"' : '')
        . ' ' . ($ek['oz'] ?? '') . ' class="' . $girdiSinifi . '">'
        . ($ipucu !== '' ? '<p id="' . $ad . '_ipucu" class="' . $ipucuSinifi . '">' . htmlspecialchars($ipucu) . '</p>' : '') . '</div>';
};
$secim = function ($ad, $etiket, $icerik, array $secenekler, $ipucu = '') use ($girdiSinifi, $etiketSinifi, $ipucuSinifi) {
    echo '<div id="' . $ad . '_kutu"><label for="' . $ad . '" class="' . $etiketSinifi . '">' . htmlspecialchars($etiket) . '</label>'
        . '<select name="' . $ad . '" id="' . $ad . '" class="' . $girdiSinifi . '">';
    foreach ($secenekler as $k => $v) {
        echo '<option value="' . htmlspecialchars((string)$k) . '"' . ((string)$k === $icerik ? ' selected' : '') . '>' . htmlspecialchars($v) . '</option>';
    }
    echo '</select>' . ($ipucu !== '' ? '<p class="' . $ipucuSinifi . '">' . htmlspecialchars($ipucu) . '</p>' : '') . '</div>';
};
$ayGunu = 'min="1" max="31" inputmode="numeric"';
$para = 'inputmode="decimal" autocomplete="off"';

/** Açılır bölümün başlığı */
$bolumBasligi = function ($ad, $aciklama) {
    echo '<summary class="flex items-center justify-between gap-3 p-5 cursor-pointer list-none rounded-2xl hover:bg-slate-50 dark:hover:bg-slate-800/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">'
        . '<span><span class="block text-sm font-bold text-slate-900 dark:text-white">' . htmlspecialchars($ad) . '</span>'
        . '<span class="block text-xs text-slate-600 dark:text-slate-400 mt-0.5">' . htmlspecialchars($aciklama) . '</span></span>'
        . '<svg class="w-5 h-5 flex-shrink-0 text-slate-500 transition-transform group-open:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg></summary>';
};

// --- Kategoriler (türe göre gruplu) ---
$turAdlari = [];
try {
    foreach ($pdo->query("SELECT type_key, name, icon FROM category_types ORDER BY sort_order ASC") as $tur) {
        $turAdlari[$tur['type_key']] = trim($tur['icon'] . ' ' . $tur['name']);
    }
} catch (Exception $e) {
    sistemLogla("Kategori türleri okunamadı: " . $e->getMessage(), 'ERROR');
}
$gruplar = array_fill_keys(array_keys($turAdlari), []);
foreach ($categories as $kat) {
    $gruplar[kategoriTuru($kat)][] = $kat;
}
$seciliKategori = $deger('category_id');

// --- Mekan: yeni kayıtta üst menüde seçili olan mekan önerilir ---
$seciliMekan = $deger('location_id', (string)($_SESSION['aktif_konum_id'] ?? ''));
$mekanlar = ['' => 'Genel (mekansız)'];
$mekanTurleri = [];
foreach ($locations as $m) {
    $mekanlar[$m['id']] = $m['name'];
    $mekanTurleri[$m['id']] = mekanKategoriTurleri($m);
}
if ($seciliMekan !== '' && !isset($mekanlar[$seciliMekan])) {
    if ($duzenle) {
        $mekanlar[$seciliMekan] = 'Kayıtlı mekan (erişiminiz yok)';
    } else {
        $seciliMekan = '';
    }
}

// --- Ödeme araçları ---
$kartlar = ['' => 'Seçin'];
foreach ($creditCards as $cc) {
    $kartlar[$cc['id']] = $cc['bank_name'] . ' - ' . $cc['card_name'] . ($cc['card_last_4'] ? " (•••• {$cc['card_last_4']})" : '');
}
$hesaplar = ['' => 'Seçin'];
foreach ($paymentMethods as $pm) {
    $hesaplar[$pm['id']] = $pm['title'] . ($pm['bank_name'] ? " ({$pm['bank_name']})" : '');
}
$seciliKart = $deger('credit_card_id');
$seciliHesap = $deger('payment_method_id');
// Aboneliği düzenleyen kişi kartın sahibi olmayabilir; kayıtlı seçim kaybolmasın
if ($seciliKart !== '' && !isset($kartlar[$seciliKart])) $kartlar[$seciliKart] = 'Kayıtlı kart (başka üyeye ait)';
if ($seciliHesap !== '' && !isset($hesaplar[$seciliHesap])) $hesaplar[$seciliHesap] = 'Kayıtlı hesap (başka üyeye ait)';
$aracTuru = $deger('auto_pay_type', 'credit_card') === 'bank_account' || ($seciliHesap !== '' && $seciliKart === '') ? 'bank_account' : 'credit_card';
$otomatik = $isaretli('is_auto_pay') || (!$gonderildi && ($seciliKart !== '' || $seciliHesap !== ''));

$uyeAdi = function ($u) { return $u['full_name'] ?: $u['username']; };
$sahipId = $duzenle ? (int)$sub['user_id'] : $userId;
$digerUyeler = array_filter($allUsers, function ($u) use ($sahipId) { return (int)$u['id'] !== $sahipId; });
$izinliler = $gonderildi ? array_map('intval', (array)($_POST['allowed_users'] ?? [])) : array_map('intval', $currentAllowedUsers ?? []);
$odeyen = $deger('payer_user_id', (string)$userId);
if ($odeyen === '') $odeyen = (string)$sahipId;

// Bilinen servisler: ad seçilince boş kategori ve giriş adresi doldurulur
$servisler = [
    'Netflix' => ['dijital-dizi-film', 'https://www.netflix.com'], 'Disney+' => ['dijital-dizi-film', 'https://www.disneyplus.com'],
    'Amazon Prime' => ['e-ticaret-alisveris', 'https://www.amazon.com.tr'], 'HBO Max' => ['dijital-dizi-film', 'https://www.hbomax.com'],
    'YouTube Premium' => ['dijital-dizi-film', 'https://www.youtube.com'], 'TOD' => ['dijital-dizi-film', 'https://www.todtv.com.tr'],
    'Spotify' => ['muzik-ses', 'https://www.spotify.com'], 'Apple Music' => ['muzik-ses', 'https://music.apple.com'],
    'iCloud+' => ['bulut-depolama', 'https://www.icloud.com'], 'Google One' => ['bulut-depolama', 'https://one.google.com'],
    'Microsoft 365' => ['yazilim-saas', 'https://www.microsoft365.com'], 'ChatGPT Plus' => ['yazilim-saas', 'https://chatgpt.com'],
    'Claude Pro' => ['yazilim-saas', 'https://claude.ai'], 'Adobe Creative Cloud' => ['yazilim-saas', 'https://www.adobe.com'],
    'Canva Pro' => ['yazilim-saas', 'https://www.canva.com'], 'PlayStation Plus' => ['oyun-servisleri', 'https://www.playstation.com'],
    'Xbox Game Pass' => ['oyun-servisleri', 'https://www.xbox.com'], 'Elektrik' => ['ev-faturalari', ''], 'Su' => ['ev-faturalari', ''],
    'Doğalgaz' => ['ev-faturalari', ''], 'Aidat' => ['apartman-aidati', ''], 'Ev İnterneti' => ['ev-interneti', ''],
    'Mobil Hat' => ['mobil-hat', ''], 'Kasko' => ['kasko-trafik-sigortasi', ''], 'Trafik Sigortası' => ['kasko-trafik-sigortasi', ''],
];
$slugKimlik = array_column($categories, 'id', 'slug');
$oneriler = [];
foreach ($servisler as $ad => $s) {
    $oneriler[$ad] = ['kategori' => (string)($slugKimlik[$s[0]] ?? ''), 'adres' => $s[1]];
}
?>
<form method="POST" enctype="multipart/form-data" class="space-y-4" id="abonelik_formu">
    <?= csrfAlaniniEkle() ?>
    <script type="application/json" id="abonelik_formu_verisi" nonce="<?= cspNonce() ?>"><?= json_encode(['mekanTurleri' => (object)$mekanTurleri, 'servisler' => $duzenle ? (object)[] : $oneriler, 'duzenle' => $duzenle], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>

    <p class="text-xs text-slate-600 dark:text-slate-400">* işaretli alanlar zorunludur.</p>

    <!-- Temel bilgiler -->
    <div class="<?= $kutuSinifi ?> p-5 space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php $alan('title', 'Abonelik adı *', $deger('title'), ['zorunlu' => true, 'ornek' => 'Örn: Netflix, Elektrik, Kasko', 'oz' => 'list="servis_listesi" maxlength="150" autocomplete="off"']); ?>
            <datalist id="servis_listesi">
                <?php foreach (array_keys($oneriler) as $ad): ?><option value="<?= htmlspecialchars($ad) ?>"></option><?php endforeach; ?>
            </datalist>
            <div>
                <label for="category_id" class="<?= $etiketSinifi ?>">Kategori *</label>
                <select name="category_id" id="category_id" required class="<?= $girdiSinifi ?>">
                    <option value="">Seçin</option>
                    <?php foreach ($gruplar as $tur => $katlar): if (!$katlar) continue; ?>
                        <optgroup label="<?= htmlspecialchars($turAdlari[$tur] ?? 'Diğer') ?>" data-tur="<?= htmlspecialchars($tur) ?>">
                            <?php foreach ($katlar as $kat): ?>
                                <option value="<?= (int)$kat['id'] ?>" data-slug="<?= htmlspecialchars($kat['slug']) ?>" <?= (string)$kat['id'] === $seciliKategori ? 'selected' : '' ?>><?= htmlspecialchars($kat['name']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <p id="kategori_mekan_notu" class="<?= $ipucuSinifi ?> hidden">
                    Yalnızca <b id="kategori_mekan_adi"></b> için uygun kategoriler.
                    <button type="button" id="tum_kategoriler" class="font-bold text-blue-700 dark:text-blue-300 underline">Mekanı kaldır</button>
                </p>
            </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
                <label for="price" id="price_etiket" class="<?= $etiketSinifi ?>">Tutar *</label>
                <div class="flex gap-2">
                    <input type="text" name="price" id="price" value="<?= htmlspecialchars($tutarDegeri('price')) ?>" required placeholder="0,00" <?= $para ?> class="<?= $girdiSinifi ?>">
                    <select name="currency" id="currency" aria-label="Para birimi" class="p-3 bg-slate-50 dark:bg-slate-950 border border-slate-300 dark:border-slate-700 rounded-xl text-slate-900 dark:text-white text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <?php foreach (['TRY' => '₺', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'] as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $deger('currency', 'TRY') === $k ? 'selected' : '' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <?php
            $secim('billing_cycle', 'Ne sıklıkla?', $deger('billing_cycle', 'monthly'), ['monthly' => 'Her ay', 'quarterly' => '3 ayda bir', 'semi_annual' => '6 ayda bir', 'annual' => 'Yılda bir', 'one_time' => 'Tek seferlik']);
            $alan('next_payment_date', $duzenle ? 'Sonraki ödeme tarihi' : 'Sonraki ödeme tarihi *', $deger('next_payment_date'), ['tur' => 'date', 'zorunlu' => !$duzenle]);
            ?>
        </div>
        <?php if ($duzenle): ?><div class="sm:w-1/2 sm:pr-2"><?php
            $secim('status', 'Durum', $deger('status', 'active'), ['active' => 'Aktif', 'paused' => 'Donduruldu', 'canceled' => 'İptal edildi']);
        ?></div><?php endif; ?>
        <div id="deneme_kutusu" class="hidden">
            <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 cursor-pointer">
                <input type="checkbox" name="is_trial" id="is_trial" value="1" <?= $isaretli('is_trial') ? 'checked' : '' ?> class="w-4 h-4">
                Şu an ücretsiz deneme süresindeyim
            </label>
            <div id="deneme_tarihi" class="mt-3 sm:w-1/2 hidden">
                <?php $alan('trial_end_date', 'Deneme bitiş tarihi', $deger('trial_end_date'), ['tur' => 'date', 'ipucu' => 'Bitmeden önce e-postayla hatırlatılır.']); ?>
            </div>
        </div>
    </div>

    <!-- Kategoriye özel bölümler: yalnızca seçili türünki görünür ve gönderilir -->
    <?php $v = [$deger('account_username'), $deger('website_url')]; ?>
    <fieldset data-bolum="digital" class="hidden min-w-0"><details class="group <?= $kutuSinifi ?>" <?= $dolu($v) ? 'open' : '' ?>>
        <?php $bolumBasligi('Hesap ve giriş bilgileri', 'Kullanıcı adı, şifre ve giriş adresi'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php
            $alan('account_username', 'Kullanıcı adı veya e-posta', $v[0], ['oz' => 'autocomplete="off"']);
            $alan('account_password', $duzenle ? 'Yeni şifre' : 'Hesap şifresi', '', ['tur' => 'password', 'oz' => 'autocomplete="new-password"', 'ipucu' => $duzenle ? 'Değişmeyecekse boş bırakın.' : 'Şifrelenerek saklanır, Master PIN ile görüntülenir.']);
            $alan('website_url', 'Giriş adresi', $v[1], ['ornek' => 'https://netflix.com', 'oz' => 'inputmode="url"']);
            $alan('profile_count', 'Profil sayısı', $deger('profile_count', '1'), ['tur' => 'number', 'oz' => 'min="1" max="50"']);
            ?>
        </div>
    </details></fieldset>

    <?php $v = [$deger('company_name'), $deger('subscriber_no'), $deger('meter_no'), $deger('installation_no'), $deger('billing_cut_day'), $deger('due_day')]; ?>
    <fieldset data-bolum="utility" class="hidden min-w-0"><details class="group <?= $kutuSinifi ?>" <?= $dolu($v) ? 'open' : '' ?>>
        <?php $bolumBasligi('Fatura bilgileri', 'Kurum, abone numarası, kesim ve son ödeme günü'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php
            $alan('company_name', 'Kurum adı', $v[0], ['ornek' => 'Örn: İSKİ, İGDAŞ, BEDAŞ']);
            $alan('subscriber_no', 'Abone veya sözleşme no', $v[1]);
            $alan('meter_no', 'Sayaç no', $v[2]);
            $alan('installation_no', 'Tesisat no', $v[3]);
            $alan('billing_cut_day', 'Fatura kesim günü', $v[4], ['tur' => 'number', 'oz' => $ayGunu, 'ipucu' => 'Ayın kaçında kesiliyor? 1-31']);
            $alan('due_day', 'Son ödeme günü', $v[5], ['tur' => 'number', 'oz' => $ayGunu, 'ipucu' => 'Boş bırakırsanız ödeme tarihinin günü kullanılır.']);
            ?>
        </div>
    </details></fieldset>

    <fieldset data-bolum="telecom" class="hidden min-w-0"><details class="group <?= $kutuSinifi ?>" open>
        <?php $bolumBasligi('Hat ve taahhüt', 'Taahhüt bitişini yazarsanız zamdan önce uyarırız'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php
            $alan('commitment_end', 'Taahhüt bitiş tarihi', $deger('commitment_end'), ['tur' => 'date']);
            $alan('post_commitment_price', 'Taahhüt sonrası fiyat', $tutarDegeri('post_commitment_price'), ['ornek' => '0,00', 'oz' => $para]);
            $alan('operator_name', 'Operatör', $deger('operator_name'), ['ornek' => 'Örn: Türk Telekom, Turkcell']);
            $secim('service_type', 'Hizmet türü', $deger('service_type', 'fiber'), ['fiber' => 'Fiber internet', 'vdsl' => 'VDSL internet', 'adsl' => 'ADSL internet', 'mobile' => 'Mobil hat', 'fixed_phone' => 'Sabit telefon', 'tv_box' => 'TV platformu']);
            $alan('phone_or_line_no', 'Hat veya hizmet numarası', $deger('phone_or_line_no'));
            $alan('speed_or_quota', 'Hız veya kota', $deger('speed_or_quota'), ['ornek' => 'Örn: 1000 Mbps, 30 GB']);
            $alan('commitment_start', 'Taahhüt başlangıcı', $deger('commitment_start'), ['tur' => 'date']);
            $alan('device_rental_fee', 'Modem veya cihaz kirası', $tutarDegeri('device_rental_fee'), ['ornek' => '0,00', 'oz' => $para]);
            ?>
        </div>
    </details></fieldset>

    <fieldset data-bolum="insurance" class="hidden min-w-0"><details class="group <?= $kutuSinifi ?>" open>
        <?php $bolumBasligi('Poliçe bilgileri', 'Bitiş tarihini yazarsanız yenilemeden önce uyarırız'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php
            $alan('ins_start_date', 'Poliçe başlangıcı', $deger('ins_start_date', date('Y-m-d')), ['tur' => 'date']);
            $alan('ins_end_date', 'Poliçe bitişi', $deger('ins_end_date', date('Y-m-d', strtotime('+1 year'))), ['tur' => 'date']);
            $secim('ins_payment_type', 'Ödeme şekli', $deger('ins_payment_type', 'single') ?: 'single', ['single' => 'Peşin', 'installment' => 'Taksitli']);
            ?>
            <div id="taksit_alanlari" class="grid grid-cols-2 gap-4 hidden">
                <?php
                $alan('ins_installment_count', 'Taksit sayısı', $deger('ins_installment_count', '3'), ['tur' => 'number', 'oz' => 'min="1" max="36"']);
                $alan('ins_installment_amount', 'Aylık taksit', $tutarDegeri('ins_installment_amount'), ['ornek' => '0,00', 'oz' => $para]);
                ?>
            </div>
            <?php
            $alan('ins_company', 'Sigorta şirketi', $deger('ins_company'), ['ornek' => 'Örn: Allianz, Axa']);
            $alan('ins_policy_no', 'Poliçe no', $deger('ins_policy_no'));
            $alan('ins_item', 'Sigortalanan', $deger('ins_item'), ['ornek' => 'Örn: 34 ABC 123, Kadıköy daire']);
            $alan('ins_agency_name', 'Acente', $deger('ins_agency_name'));
            $alan('ins_agency_phone', 'Acente telefonu', $deger('ins_agency_phone'), ['tur' => 'tel']);
            ?>
        </div>
    </details></fieldset>

    <?php $v = [$deger('bes_company'), $deger('bes_contract_no'), $deger('bes_payment_day'), $deger('bes_auto_pay_source')]; ?>
    <fieldset data-bolum="bes" class="hidden min-w-0"><details class="group <?= $kutuSinifi ?>" <?= $dolu($v) ? 'open' : '' ?>>
        <?php $bolumBasligi('Sözleşme bilgileri', 'Şirket, sözleşme no ve çekim günü'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <?php
            $alan('bes_company', 'Emeklilik şirketi', $v[0]);
            $alan('bes_contract_no', 'Sözleşme veya sertifika no', $v[1]);
            $alan('bes_payment_day', 'Çekim günü', $v[2], ['tur' => 'number', 'oz' => $ayGunu, 'ipucu' => 'Boş bırakırsanız ödeme tarihinin günü kullanılır.']);
            $secim('bes_owner_relation', 'Kime ait?', $deger('bes_owner_relation', 'Kendim') ?: 'Kendim', ['Kendim' => 'Kendim', 'Eşim' => 'Eşim', 'Çocuğum' => 'Çocuğum', 'Anne / Baba' => 'Anne / Baba', 'Diğer' => 'Diğer']);
            $alan('bes_auto_pay_source', 'Tahsilat kaynağı', $v[3], ['ornek' => 'Örn: Bonus kartım']);
            ?>
        </div>
    </details></fieldset>

    <!-- Ödeme ayrıntıları -->
    <details class="group <?= $kutuSinifi ?>" <?= ($otomatik || $odeyen !== (string)$sahipId || $dolu([$tutarDegeri('cashback_amount'), $deger('plan_tier')])) ? 'open' : '' ?> id="odeme_ayrintilari">
        <?php $bolumBasligi('Ödeme ayrıntıları', 'Otomatik ödeme, ' . (count($allUsers) > 1 ? 'ödeyen kişi, ' : '') . 'mekan, paket ve nakit iade'); ?>
        <div class="px-5 pb-5 space-y-4">
            <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 cursor-pointer">
                <input type="checkbox" name="is_auto_pay" id="is_auto_pay" value="1" <?= $otomatik ? 'checked' : '' ?> class="w-4 h-4">
                Otomatik ödeniyor
            </label>
            <div id="otomatik_alanlari" class="grid grid-cols-1 sm:grid-cols-2 gap-4 <?= $otomatik ? '' : 'hidden' ?>">
                <?php $secim('auto_pay_type', 'Nereden çekiliyor?', $aracTuru, ['credit_card' => 'Kredi kartı', 'bank_account' => 'Banka hesabı']); ?>
                <?php foreach ([['credit_card_id', 'Kredi kartı', $kartlar, $seciliKart, 'card', 'kredi-kartlari.php?action=new_card', 'credit_card'], ['payment_method_id', 'Banka hesabı', $hesaplar, $seciliHesap, 'bank', 'kredi-kartlari.php?tab=bank&action=new_bank', 'bank_account']] as $a): ?>
                    <div data-arac="<?= $a[6] ?>" class="<?= $aracTuru === $a[6] ? '' : 'hidden' ?>">
                        <?php $secim($a[0], $a[1], $a[3], $a[2]); ?>
                        <p class="<?= $ipucuSinifi ?>">
                            <a href="<?= htmlspecialchars($a[5]) ?>" target="_blank" rel="noopener" class="font-bold text-blue-700 dark:text-blue-300 underline">Yeni ekle</a>
                            &bull; <button type="button" <?= jsIslem('kartListesiniYenile', [$a[4]]) ?> class="font-bold text-blue-700 dark:text-blue-300 underline">Listeyi yenile</button>
                        </p>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <?php
                if (count($allUsers) > 1) {
                    $uyeSecenekleri = [];
                    foreach ($allUsers as $u) {
                        $uyeSecenekleri[$u['id']] = $uyeAdi($u) . ((int)$u['id'] === $userId ? ' (Ben)' : '');
                    }
                    if (!isset($uyeSecenekleri[$odeyen])) $uyeSecenekleri[$odeyen] = 'Kayıtlı ödeyen (pasif üye)';
                    $secim('payer_user_id', 'Kim ödüyor?', $odeyen, $uyeSecenekleri, 'Bu kişi aboneliği düzenleyebilir ve hatırlatmaları alır.');
                } else {
                    echo '<input type="hidden" name="payer_user_id" value="' . (int)$odeyen . '">';
                }
                $secim('location_id', 'Mekan', $seciliMekan, $mekanlar);
                $alan('plan_tier', 'Paket veya plan', $deger('plan_tier'), ['ornek' => 'Örn: Aile paketi']);
                $alan('cashback_amount', 'Nakit iade veya indirim', $tutarDegeri('cashback_amount'), ['ornek' => '0,00', 'oz' => $para, 'ipucu' => 'Net giderinizden düşülür.']);
                ?>
            </div>
        </div>
    </details>

    <?php if ($digerUyeler): ?>
    <details class="group <?= $kutuSinifi ?>" <?= $izinliler ? 'open' : '' ?>>
        <?php $bolumBasligi('Kimler görebilir?', 'Seçtikleriniz ayrıntıları, belgeyi ve kayıtlı şifreyi görür. Yöneticiler her zaman görür.'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-2">
            <?php foreach ($digerUyeler as $u): ?>
                <label class="flex items-center gap-2.5 p-3 border border-slate-200 dark:border-slate-800 rounded-xl cursor-pointer text-sm text-slate-800 dark:text-slate-200">
                    <input type="checkbox" name="allowed_users[]" value="<?= (int)$u['id'] ?>" <?= in_array((int)$u['id'], $izinliler, true) ? 'checked' : '' ?> class="w-4 h-4">
                    <?= htmlspecialchars($uyeAdi($u)) ?>
                </label>
            <?php endforeach; ?>
        </div>
    </details>
    <?php endif; ?>

    <?php $kayitliBelge = $duzenle && !empty($sub['attachment_file']); ?>
    <details class="group <?= $kutuSinifi ?>" <?= ($kayitliBelge || $deger('notes') !== '') ? 'open' : '' ?>>
        <?php $bolumBasligi('Belge ve not', 'Poliçe, sözleşme veya fatura ekleyin'); ?>
        <div class="px-5 pb-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <?php if ($kayitliBelge): ?>
                    <p class="text-sm text-slate-700 dark:text-slate-300 mb-2">
                        <a href="belge-indir.php?id=<?= (int)$sub['id'] ?>&amp;view=1" target="_blank" rel="noopener" class="font-bold text-blue-700 dark:text-blue-300 underline"><?= htmlspecialchars($sub['attachment_name'] ?: 'Kayıtlı belge') ?></a>
                    </p>
                    <label class="flex items-center gap-2 text-sm text-rose-700 dark:text-rose-300 mb-3"><input type="checkbox" name="remove_document" value="1" class="w-4 h-4"> Bu belgeyi kaldır</label>
                <?php endif; ?>
                <?php $alan('document', $kayitliBelge ? 'Yeni belgeyle değiştir' : 'Belge', '', ['tur' => 'file', 'oz' => 'accept=".pdf,.jpg,.jpeg,.png,.webp"', 'ipucu' => 'PDF, JPG, PNG veya WEBP; en fazla 10 MB']); ?>
            </div>
            <div>
                <label for="notes" class="<?= $etiketSinifi ?>">Not</label>
                <textarea name="notes" id="notes" rows="4" class="<?= $girdiSinifi ?>"><?= htmlspecialchars($deger('notes')) ?></textarea>
            </div>
        </div>
    </details>

    <div class="flex flex-col sm:flex-row gap-3">
        <button type="submit" class="flex-1 py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-bold text-sm transition"><?= $duzenle ? 'Değişiklikleri kaydet' : 'Kaydet' ?></button>
        <?php if (!$duzenle): ?>
            <button type="submit" name="yeni_ekle" value="1" class="py-3.5 px-6 bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-200 rounded-xl font-bold text-sm transition">Kaydet ve yeni ekle</button>
        <?php endif; ?>
    </div>
</form>
<script src="assets/abonelik-formu.js?v=<?= filemtime(__DIR__ . '/../assets/abonelik-formu.js') ?>"></script>
