<?php
$sifirla = function () { sql('DELETE FROM login_attempts'); };
$uye = yeniUye();
$ad = deger('SELECT username FROM users WHERE id = ?', [$uye->uyeId]);

esit('e-postayla giriş yapılır', 'secim.php', (new Tarayici())->giris("{$ad}@example.com")->baslik('Location'));
esit('girişten hemen sonra oturum düşmez', 200, $uye->get('index.php')->kod);
esit('oturumsuz sayfa girişe yönlenir', 'login.php', (new Tarayici())->get('index.php')->baslik('Location'));

for ($i = 0; $i < 5; $i++) {
    $y = (new Tarayici())->giris($ad, 'yanlis');
}
kontrol('5 hatada giriş kilitlenir', $y->iceriyor('kilitlendi'));
esit('kilitliyken doğru şifre de kabul edilmez', 200, (new Tarayici())->get('login.php')->kod);
kontrol('kilitliyken form gösterilmez', !(new Tarayici())->get('login.php')->iceriyor('name="password"'));
sql('UPDATE login_attempts SET locked_until = ?', [date('Y-m-d H:i:s', time() - 60)]);
esit('süre dolunca kilit açılır', 'secim.php', (new Tarayici())->giris($ad)->baslik('Location'));

for ($i = 0; $i < 20; $i++) {
    $sifirla(); // her deneme farklı IP'den gelmiş gibi
    (new Tarayici())->giris($ad, 'yanlis');
}
$sifirla();
kontrol('20 hatada hesap kilitlenir', (new Tarayici())->giris("{$ad}@example.com")->iceriyor('Bu hesaba çok fazla'));
sql('UPDATE account_login_attempts SET locked_until = ?', [date('Y-m-d H:i:s', time() - 60)]);
esit('hesap kilidi süresi dolunca açılır', 'secim.php', (new Tarayici())->giris($ad)->baslik('Location'));

// Beni hatırla
$hatirla = function () use ($ad) {
    $t = new Tarayici();
    $t->giris($ad, SIFRE, ['remember_me' => 'on']);
    return $t->cerezler['ABONELIK_HATIRLA'] ?? '';
};
$dene = function ($cerez) {
    $t = new Tarayici();
    $t->cerezler['ABONELIK_HATIRLA'] = $cerez;
    return $t->get('index.php')->kod;
};
$cerez = $hatirla();
kontrol('hatırla çerezi oluşur, anahtar veritabanında açık tutulmaz', strlen(urldecode($cerez)) === 89
    && deger('SELECT COUNT(*) FROM remember_tokens WHERE token_hash = ?', [substr(urldecode($cerez), 25)]) === '0');
kontrol('işaretlenmezse çerez verilmez', !isset($uye->cerezler['ABONELIK_HATIRLA']));
esit('çerezle oturum açılır', 200, $dene($cerez));
esit('bozuk çerez reddedilir', 302, $dene(substr($cerez, 0, -1) . (substr($cerez, -1) === '0' ? '1' : '0')));
esit('bozuk deneme kaydı iptal eder', 302, $dene($cerez));

$t = new Tarayici();
$t->giris($ad, SIFRE, ['remember_me' => 'on']);
$cerez = $t->cerezler['ABONELIK_HATIRLA'];
$t->get('cikis.php');
esit('başka siteden gelen çıkış bağlantısı oturumu kapatmaz', 200, $t->get('index.php')->kod);
$t->get('cikis.php?csrf_token=' . $t->jeton());
esit('çıkış hatırlama kaydını siler', 302, $dene($cerez));

// Şifre değişimi
$cerez = $hatirla();
$eski = new Tarayici();
$eski->giris($ad);
$eski->jeton();
sleep(2); // karşılaştırma saniye hassasiyetinde
$uye->post('profil.php', ['form_type' => 'sifre', 'old_password' => SIFRE, 'new_password' => SIFRE . 'x', 'new_password_confirm' => SIFRE . 'x']);
esit('şifre değiştiren oturum açık kalır', 200, $uye->get('index.php')->kod);
esit('diğer oturum sayfada düşer', 'login.php?msg=session_expired', $eski->get('index.php')->baslik('Location'));
esit('hatırlama kaydı geçersiz olur', 302, $dene($cerez));

$y2 = yeniUye('ADMIN');
$y2->jeton();
$hedef = abonelik(yeniUye());
sql("UPDATE users SET role = 'USER' WHERE id = ?", [$y2->uyeId]);
$y2->ajax('sil_abonelik', ['id' => $hedef]);
esit('yetkisi alınan yönetici AJAX ile silemez', '1', deger('SELECT COUNT(*) FROM subscriptions WHERE id = ?', [$hedef]));

$eskiAjax = yeniUye();
$eskiAjax->jeton();
sql('UPDATE users SET password_changed_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + 5), $eskiAjax->uyeId]);
esit('şifre değişince AJAX oturumu da düşer', 401, $eskiAjax->post('ajax.php', ['action' => 'butce_guncelle', 'monthly_budget' => '5'])->kod);
