<?php
$uye = yeniUye();
$id = abonelik($uye, ['title' => '<img src=x onerror=alert(1)>', 'account_password' => 'x'], 'digital');
$tel = abonelik($uye, ['title' => 'Hat', 'operator_name' => '<b>Op</b>', 'commitment_end' => gun(10), 'post_commitment_price' => '250'], 'telecom');
abonelik($uye, ['title' => 'Fatura', 'due_day' => 31, 'billing_cut_day' => 5], 'utility');
abonelik($uye, ['title' => 'Poliçe', 'price' => '1200', 'ins_payment_type' => 'installment', 'ins_installment_count' => 12, 'ins_end_date' => gun(20)], 'insurance');
abonelik($uye, ['title' => 'Emeklilik'], 'bes');
abonelik($uye, ['title' => 'Bulut', 'price' => '20', 'currency' => 'USD', 'is_trial' => 1, 'trial_end_date' => gun(2)], 'digital');

$ortak = ['index.php', 'abonelikler.php', 'abonelikler.php?q=Hat&status=active', 'fatura-takvimi.php', 'kredi-kartlari.php', 'secim.php', 'profil.php', 'hesap-guvenligi.php', 'giris-gecmisi.php',
    'odeme-gecmisi.php', 'odeme-gecmisi.php?ay=2024-01', 'raporlar.php', 'raporlar.php?donem=2024&birim=USD', 'raporlar.php?donem[]=x&birim[]=y',
    'bildirim-gecmisi.php', 'abonelik-ekle.php', "abonelik-detay.php?id={$id}", "abonelik-detay.php?id={$tel}", "abonelik-duzenle.php?id={$id}", "abonelik-duzenle.php?id={$tel}"];
$yoneticiye = ['admin.php', "admin.php?edit_user={$uye->uyeId}", 'mekan-yonetimi.php', 'mekan-yonetimi.php?duzenle=1', 'kategoriler.php',
    'kategoriler.php?tab=turler', 'bildirim-ayarlari.php', 'log-goruntule.php'];

$denetle = function (Tarayici $t, $kim, $sayfa) {
    $y = $t->get($sayfa);
    $sorunlar = [];
    if ($y->kod !== 200) $sorunlar[] = "HTTP {$y->kod}";
    if (!$y->iceriyor('</html>')) $sorunlar[] = 'sayfa yarıda kalmış';
    if (preg_match('/\b(Warning|Notice|Deprecated|Fatal error)\b: /', $y->govde, $m)) $sorunlar[] = $m[0];
    if ($y->iceriyor('<img src=x') || $y->iceriyor('<b>Op</b>')) $sorunlar[] = 'kullanıcı verisi HTML olarak basılmış';
    // CSP: her betik nonce taşır veya dosyadan gelir, satır içi olay yoktur
    if (!preg_match("/script-src 'self' 'nonce-(\w+)'/", $y->baslik('Content-Security-Policy'), $n)) {
        $sorunlar[] = 'CSP başlığı yok';
    } else {
        preg_match_all('/<script\b[^>]*>/', $y->govde, $betikler);
        foreach ($betikler[0] as $b) {
            if (strpos($b, $n[1]) === false && strpos($b, ' src="assets/') === false) $sorunlar[] = "CSP engeller: {$b}";
        }
    }
    $degersiz = preg_replace('/"[^"]*"/', '""', $y->govde); // öznitelik değerlerinin içindeki metin sayılmaz
    if (preg_match('/<[^>]+\son(click|change|submit|load|error)=/i', $degersiz, $m)) $sorunlar[] = 'satır içi olay: ' . $m[0];
    kontrol("{$kim} {$sayfa}", !$sorunlar, implode('; ', $sorunlar));
};
foreach ($ortak as $s) $denetle($uye, 'üye', $s);
foreach (array_merge($ortak, $yoneticiye) as $s) $denetle(yonetici(), 'yönetici', $s);

$csv = $uye->get('excel-export.php');
kontrol('Excel çıktısı', $csv->kod === 200 && $csv->iceriyor('Hat') && strpos($csv->baslik('Content-Type'), 'text/csv') === 0);

// Para birimleri karıştırılmaz
$mekan = deger("SELECT id FROM locations WHERE name = 'Yazlık'");
abonelik(yonetici(), ['price' => '70', 'location_id' => $mekan]);
abonelik(yonetici(), ['price' => '20', 'currency' => 'USD', 'location_id' => $mekan]);
foreach (['secim.php', 'mekan-yonetimi.php'] as $s) {
    kontrol("{$s} toplamı para birimlerini ayırır", yonetici()->get($s)->iceriyor('70,00 ₺ + 20,00 $'));
}

// Bütçe
esit('Türkçe biçimli bütçe okunur', 5000.5, $uye->ajax('butce_guncelle', ['monthly_budget' => '5.000,50'])['monthly_budget'] ?? null);
$y = $uye->ajax('durum_degistir', ['subscription_id' => $id, 'status' => 'paused']);
kontrol('durum değişikliği başarılı döner', $y['success'] === true && strpos($y['message'], 'Donduruldu') !== false, $y);
esit('abonelik dondurmak bütçeyi sıfırlamaz', ['paused', '5000.50'], [alan($id, 'status'), deger('SELECT monthly_budget FROM users WHERE id = ?', [$uye->uyeId])]);

// Tarihi geçen ödeme
$gec = abonelik($uye, ['title' => 'Gecikmiş', 'next_payment_date' => gun(-3)]);
kontrol('tarihi geçen ödeme ana sayfada ve listede', $uye->get('index.php')->iceriyor('Tarihi geçen ödemeler') && $uye->get('abonelikler.php')->iceriyor('3 gün geçti'));
kontrol('başka üyenin gecikmesi görünmez', !yeniUye()->get('index.php')->iceriyor('Gecikmiş'));

esit('taahhüt sonrası fiyat uygulanır', 250, (int)($uye->ajax('apply_post_commitment_price', ['subscription_id' => $tel])['new_price'] ?? 0));
$evim = deger("SELECT id FROM locations WHERE name = 'Evim'");
kontrol('mekana göre kategori listesi', !empty(yonetici()->ajax('kategorileri_getir', ['location_id' => $evim])['categories']));

// Telefon görünümü
$y = $uye->get('abonelikler.php');
kontrol('telefon listesi tarihe göre gruplanır', $y->iceriyor('Tarihi geçenler (1)') && $y->iceriyor('Dondurulanlar (1)') && $y->iceriyor('aria-label="Gecikmiş ödendi"'));
kontrol('alt menü ve menü penceresi', $y->iceriyor('data-menu-ac') && $y->iceriyor('class="menu-satiri "') && $y->iceriyor('viewport-fit=cover'));
kontrol('yönetim bağlantısı yalnızca yöneticide', !$y->iceriyor('href="admin.php"') && yonetici()->get('index.php')->iceriyor('href="admin.php" class="menu-satiri'));
$izleyen = yeniUye();
abonelik($uye, ['title' => 'Paylaşılan', 'next_payment_date' => gun(1), 'allowed_users' => [$izleyen->uyeId]]);
$y = $izleyen->get('abonelikler.php');
kontrol('yalnızca görme izni olanda ödendi düğmesi yok', $y->iceriyor('Paylaşılan') && !$y->iceriyor('data-islem="odendiIsaretle"') && !$y->iceriyor('data-islem="silOnay"'));
