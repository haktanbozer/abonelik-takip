<?php
/** @var Ortam $ortam */
$z = new Tarayici();
$form = ['kurulum_yap' => 1, 'db_host' => $ortam->db['host'], 'db_port' => $ortam->db['port'], 'db_name' => $ortam->db['name'],
    'db_user' => $ortam->db['user'], 'db_pass' => $ortam->db['pass'], 'admin_user' => 'yonetici', 'admin_email' => 'yonetici@example.com',
    'admin_pass' => SIFRE, 'admin_pin' => '1234', 'cron_secret' => CRON_ANAHTARI];

$y = $z->istek('install.php', ['admin_pass' => 'kisa'] + $form);
kontrol('kısa yönetici şifresi reddedilir', $y->iceriyor('en az 8 karakter') && !file_exists(Ortam::$kok . '/.env'));
$y = $z->istek('install.php', $form);
kontrol('kurulum tamamlanır', $y->iceriyor('Kurulum Başarıyla'), strip_tags($y->govde));
if (!file_exists(Ortam::$kok . '/.env')) {
    throw new RuntimeException('Kurulum tamamlanmadan diğer testler çalışamaz.');
}
esit('.env yalnızca sahibi tarafından okunur', '0600', substr(sprintf('%o', fileperms(Ortam::$kok . '/.env')), -4));
$ortam->envYaz(['YONETICI_IKI_ADIM' => 'false']); // zorunluluk 10 numaralı testte denenir
esit('kurulu sistemde sihirbaz kapalı', 403, $z->get('install.php')->kod);
esit('örnek kart veya hesap eklenmez', '0', deger('SELECT (SELECT COUNT(*) FROM credit_cards) + (SELECT COUNT(*) FROM payment_methods)'));

esit('yönetici giriş yapar', 'secim.php', (new Tarayici())->giris('yonetici')->baslik('Location'));
preg_match("/SEMA_SON_SURUM = '(\w+)'/", file_get_contents(Ortam::$kok . '/migrations.php'), $m);
esit('son migration uygulanır', '1', deger('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$m[1]]));

// Eski sürümden gelen kurulum: yeni tablolar ve koruma dosyaları yokken ilk istek hepsini tamamlar
sql('DROP TABLE payments, payment_shares, remember_tokens, account_login_attempts, user_sessions, known_devices, recovery_codes, passkeys, login_history');
sql('ALTER TABLE users DROP COLUMN totp_secret, DROP COLUMN totp_iv, DROP COLUMN totp_enabled_at, DROP COLUMN totp_last_step, DROP COLUMN lock_minutes');
sql("DELETE FROM schema_migrations WHERE version REGEXP '^v(1[89]|[2-9][0-9])_'");
foreach (['', 'logs/', 'sessions/', 'uploads/documents/'] as $klasor) {
    @unlink(Ortam::$kok . "/{$klasor}.htaccess");
}
(new Tarayici())->get('login.php');
esit('yükseltmede eksik migrationlar çalışır', '1', deger('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$m[1]]));
kontrol('yükseltmede tablolar oluşur', deger("SHOW TABLES LIKE 'payment_shares'") !== null && deger("SHOW COLUMNS FROM payments LIKE 'expected_amount'") !== null);
foreach (['', 'logs/', 'sessions/', 'uploads/documents/'] as $klasor) {
    $depo = @file_get_contents(dirname(__DIR__, 2) . "/{$klasor}.htaccess");
    kontrol("{$klasor}.htaccess yeniden oluşur ve depodakiyle aynıdır", $depo && @file_get_contents(Ortam::$kok . "/{$klasor}.htaccess") === $depo);
}
