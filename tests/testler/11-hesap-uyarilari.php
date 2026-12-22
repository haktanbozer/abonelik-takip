<?php
/** @var Ortam $ortam */
$ortam->postaSunucusu();
$uye = yeniUye();
$ad = deger('SELECT username FROM users WHERE id = ?', [$uye->uyeId]);
usleep(300000);
$ortam->postalar();
// Bekleyen postaları [alıcı => konu metni] olarak toplar
$topla = function ($adet) use ($ortam) {
    $hepsi = [];
    for ($i = 0; $i < 30 && count($hepsi) < $adet; $i++) {
        $hepsi = array_merge($hepsi, $ortam->postalar());
        usleep(100000);
    }
    return $hepsi;
};
$kime = function ($postalar, $adres) {
    return implode('', array_column(array_filter($postalar, function ($p) use ($adres) { return strpos($p['kime'], $adres) !== false; }), 'metin'));
};

// --- E-posta, şifre ve PIN değişince haber ---
$uye->post('profil.php', ['form_type' => 'profil', 'full_name' => 'Yeni Ad', 'email' => "{$ad}@example.com", 'current_password' => SIFRE]);
usleep(400000);
esit('yalnızca ad değişince e-posta gitmez', 0, count($ortam->postalar()));
$uye->post('profil.php', ['form_type' => 'profil', 'full_name' => 'Yeni Ad', 'email' => "yeni-{$ad}@example.com", 'current_password' => 'yanlis']);
esit('e-posta yanlış şifreyle değişmez', "{$ad}@example.com", deger('SELECT email FROM users WHERE id = ?', [$uye->uyeId]));
$uye->post('profil.php', ['form_type' => 'profil', 'full_name' => 'Yeni Ad', 'email' => "yeni-{$ad}@example.com", 'current_password' => SIFRE]);
$p = $topla(2);
kontrol('e-posta değişikliği eski adrese bildirilir, yeni adres maskelenir', strpos($kime($p, "<{$ad}@") . $kime($p, " {$ad}@") , 'y***@example.com') !== false, $p);
kontrol('yeni adrese de haber gider', strpos($kime($p, "yeni-{$ad}@"), 'artık Abonelik Takip hesabınızda') !== false, $p);
$uye->post('profil.php', ['form_type' => 'pin', 'old_pin' => '1111', 'new_pin' => '2222']);
kontrol('PIN değişikliği bildirilir', strpos($kime($topla(1), "yeni-{$ad}@"), 'Master PIN değiştirildi') !== false);
$uye->post('profil.php', ['form_type' => 'sifre', 'old_password' => SIFRE, 'new_password' => SIFRE . 'y', 'new_password_confirm' => SIFRE . 'y']);
kontrol('şifre değişikliği bildirilir', strpos($kime($topla(1), "yeni-{$ad}@"), 'Giriş şifreniz değiştirildi') !== false);
yonetici()->post('admin.php', ['kullanici_guncelle' => 1, 'user_id' => $uye->uyeId, 'username' => $ad, 'email' => "{$ad}@example.com", 'role' => 'USER', 'status' => 1, 'full_name' => 'X', 'password' => SIFRE, 'master_pin' => '']);
$p = $topla(3);
kontrol('yönetici değişikliği üyeye bildirilir', strpos($kime($p, "yeni-{$ad}@"), 'Yöneticiniz tarafından') !== false && strpos($kime($p, "{$ad}@"), 'Yöneticiniz hesabınızın giriş şifresini') !== false, $p);

// --- Master PIN denemeleri ---
$u = yeniUye();
$ua = deger('SELECT username FROM users WHERE id = ?', [$u->uyeId]);
$id = abonelik($u, ['account_password' => 'gizli'], 'digital');
$pin = function (Tarayici $t, $p) use ($id) { return $t->ajax('sifre_getir', ['id' => $id, 'pin' => $p]); };
$ortam->postalar();
$pin($u, '0000');
$pin($u, '0001');
esit('doğru PIN sayacı sıfırlar', ['gizli', null], [$pin($u, '1111')['password'] ?? null, deger('SELECT attempts FROM pin_attempts WHERE user_id = ?', [$u->uyeId])]);
$u->get('kilit.php?kilitle=1');
$u->post('kilit.php', ['sifre' => SIFRE]);
for ($i = 0; $i < 3; $i++) $pin($u, '000' . $i);
sql('UPDATE pin_attempts SET last_attempt = ? WHERE user_id = ?', [date('Y-m-d H:i:s', time() - 7200), $u->uyeId]);
$r = $pin($u, '0004');
kontrol('hatalar aradan saatler geçse de toplanır', strpos($r['message'], 'Kalan deneme: 1') !== false, $r);
$r = $pin($u, '0005');
kontrol('5. hatada oturum kapanır', !empty($r['cikis']) && $u->get('index.php')->kod === 302, $r);
kontrol('hatalı PIN denemeleri e-postayla bildirilir', strpos($kime($topla(1), "{$ua}@"), 'Master PIN 5 kez hatalı') !== false);
$u = new Tarayici();
$u->giris($ua);
kontrol('yeniden girince PIN bir süre kilitli kalır', strpos($pin($u, '1111')['message'], 'sonra tekrar deneyin') !== false);
$y = $u->post('profil.php', ['form_type' => 'pin', 'old_pin' => '1111', 'new_pin' => '3333']);
kontrol('PIN değiştirme de aynı kilide bağlı', $y->iceriyor('sonra tekrar deneyin'));
sql('DELETE FROM pin_attempts');
for ($i = 0; $i < 5; $i++) $y = $u->post('profil.php', ['form_type' => 'pin', 'old_pin' => '000' . $i, 'new_pin' => '3333']);
esit('PIN değiştirme ekranında da 5 hatada oturum kapanır', 'login.php?msg=pin', $y->baslik('Location'));

// --- Bozuk istekler ---
$b = yeniUye();
$id = abonelik($b, [], 'digital');
$bozuk = [['ajax.php', ['action' => ['x']]], ['ajax.php', ['action' => 'sifre_getir', 'id' => $id, 'pin' => ['1']]], ['abonelikler.php?q[]=1&type[]=1&status[]=2&payer[]=3', null], ['abonelik-detay.php?id[]=1', null],
    ['fatura-takvimi.php?ay[]=1', null], ['fatura-takvimi.php?ay=99&yil=-5', null], ['odeme-gecmisi.php?ay=2024-99', null], ['giris-gecmisi.php?sayfa=-5&uye[]=2', null], ['secim.php?sec[]=1', null], ['excel-export.php?location_id[]=1', null],
    ['kredi-kartlari.php', ['action' => 'add_card', 'bank_name' => ['x']]], ['kredi-kartlari.php?tab[]=1&msg[]=2', null], ['hesap-guvenligi.php', ['islem' => 'totp_onayla', 'kod' => ['1']]],
    ['profil.php', ['form_type' => 'sifre', 'old_password' => ['a'], 'new_password' => ['b'], 'new_password_confirm' => ['b']]], ['profil.php', ['form_type' => 'pin', 'old_pin' => ['a'], 'new_pin' => ['b']]],
    ['abonelik-ekle.php', ['title' => ['x'], 'price' => ['1'], 'category_id' => ['2']]], ['abonelik-ekle.php', ['title' => 'x', 'price' => '1', 'category_id' => kategori('general'), 'allowed_users' => 'x']],
    ["abonelik-duzenle.php?id={$id}", ['title' => ['x'], 'allowed_users' => [['1']]]], ['login.php?msg[]=x', null], ['belge-indir.php?id[]=1', null]];
$dusen = [];
foreach ($bozuk as list($adres, $veri)) {
    $y = $veri === null ? $b->get($adres) : $b->post($adres, $veri);
    if ($y->kod >= 500) $dusen[] = $adres . ' ' . json_encode($veri);
}
kontrol('bozuk istekler sayfaları düşürmez', !$dusen, $dusen);
$dusen = [];
foreach (['admin.php' => ['kullanici_ekle' => 1, 'username' => ['a'], 'password' => ['b'], 'location_ids' => 'x'], 'mekan-yonetimi.php' => ['name' => ['x'], 'selected_users' => '1'], 'kategoriler.php' => ['kategori_ekle' => 1, 'name' => ['x']],
    'kategoriler.php?edit_tur[]=1' => null, 'bildirim-ayarlari.php' => ['kategori' => ['x'], 'gun' => ['1']], 'log-goruntule.php?dosya[]=x' => null] as $adres => $veri) {
    $y = $veri === null ? yonetici()->get($adres) : yonetici()->post($adres, $veri);
    if ($y->kod >= 500) $dusen[] = $adres;
}
kontrol('yönetim sayfaları da düşmez', !$dusen, $dusen);
