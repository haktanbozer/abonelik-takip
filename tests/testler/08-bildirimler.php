<?php
/** @var Ortam $ortam */
$uye = yeniUye();
$ad = deger('SELECT username FROM users WHERE id = ?', [$uye->uyeId]);
$t = abonelik($uye, ['title' => 'Hat', 'price' => '200', 'next_payment_date' => gun(3), 'operator_name' => '<b>Op</b>', 'commitment_end' => gun(3), 'post_commitment_price' => '250'], 'telecom');
sql('INSERT INTO subscription_price_history (subscription_id, user_id, old_price, new_price, currency, changed_at) VALUES (?, ?, 150, 200, ?, ?)',
    [$t, $uye->uyeId, 'TRY', date('Y-m-10', strtotime('first day of last month'))]);
$uye->ajax('butce_guncelle', ['monthly_budget' => '1000']);

$cron = function () { return (new Tarayici())->istek('cron-mail.php', null, ['Authorization: Bearer ' . CRON_ANAHTARI]); };
$bana = function (array $postalar) use ($ad) {
    return array_values(array_filter($postalar, function ($p) use ($ad) { return strpos($p['kime'], "{$ad}@example.com") !== false; }));
};
$durum = function ($d) use ($uye) { return (int)deger('SELECT COUNT(*) FROM notification_logs WHERE user_id = ? AND status = ?', [$uye->uyeId, $d]); };

esit('yanlış cron anahtarı reddedilir', 403, (new Tarayici())->get('cron-mail.php?token=yanlis')->kod);

$ortam->envYaz(['SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => 1, 'SMTP_USER' => 'x', 'SMTP_PASS' => 'x', 'SMTP_SECURE' => 'none', 'MAIL_FROM_ADDRESS' => 'x@example.com']);
$cron();
kontrol('gönderilemeyen bildirim gönderilmiş sayılmaz', $durum('failed') > 0 && $durum('sent') === 0);

$ortam->postaSunucusu();
$cron();
$gelen = $bana($ortam->postalar());
$metin = implode('', array_column($gelen, 'metin'));
kontrol('sunucu açılınca bildirim gider', strpos($metin, 'Taahhüt Bitiş Uyarısı') !== false && strpos($metin, 'Ödeme Hatırlatması') !== false, $metin);
kontrol('operatör adı HTML olarak basılmaz', strpos($metin, '&lt;b&gt;Op') !== false && strpos($metin, '<b>Op') === false);
$cron();
esit('aynı gün ikinci kez gitmez', 0, count($bana($ortam->postalar())));

sql("DELETE FROM notification_logs WHERE notification_type = 'monthly_summary'");
list($kod, $cikti) = $ortam->komut('cron-mail.php', '--ozet');
$ozet = $bana($ortam->postalar());
$metin = $ozet[0]['metin'] ?? '';
kontrol('aylık özet: toplam, zam ve bütçe', $kod === 0 && count($ozet) === 1 && strpos($metin, 'Aylık gider özetiniz') !== false
    && strpos($metin, '150,00 ₺ → 200,00 ₺') !== false && strpos($metin, '%20') !== false, [$kod, $cikti, $metin]);
$ortam->komut('cron-mail.php', '--ozet');
esit('aylık özet ayda bir kez gider', 0, count($bana($ortam->postalar())));
