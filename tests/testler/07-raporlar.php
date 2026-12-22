<?php
$uye = yeniUye();
$ay = function ($n) { return date('Y-m-01', strtotime("{$n} months", strtotime(date('Y-m-01')))); };
$g = abonelik($uye, ['title' => 'Doğalgaz <b>', 'price' => '500', 'next_payment_date' => date('Y-m-d')], 'utility');
foreach ([-14 => 300, -13 => 300, -3 => 400, -2 => 500, -1 => 600] as $n => $tutar) {
    $uye->ajax('odeme_ekle', ['subscription_id' => $g, 'amount' => (string)$tutar, 'paid_at' => $ay($n)]);
}
$o = $uye->ajax('odendi_isaretle', ['subscription_id' => $g, 'amount' => '900']);
kontrol('ödeme kaydedilirken olağan dışı tutar bildirilir', strpos($o['message'], '%114 yüksek') !== false, $o);

$y = $uye->get('raporlar.php');
kontrol('olağan dışı fatura listelenir', $y->iceriyor('%114 yüksek') && $y->iceriyor('Doğalgaz &lt;b&gt;') && !$y->iceriyor('Doğalgaz <b>'));
kontrol('beklenen ve ödenen farkı', $y->iceriyor('400,00 ₺ fazla') && $y->iceriyor('500,00 ₺ → <b>900,00 ₺'));
kontrol('yıl karşılaştırması yalnızca kaydı olan tamamlanmış ayları sayar', $y->iceriyor('Tamamlanan 2 ay: 600,00 ₺ → 1.100,00 ₺'));
kontrol('ortalama bitmemiş ayı saymaz', $y->iceriyor('500,00 ₺</div>') && $y->iceriyor('Tamamlanan 3 aya göre'));
kontrol('12 aylık öngörü', $y->iceriyor('beklenen toplam: <b>6.000,00 ₺'));
kontrol('üyede üye filtresi yok', !$y->iceriyor('name="uye"'));

$diger = yeniUye();
kontrol('başka üyenin raporu boş', !$diger->get('raporlar.php')->iceriyor('Doğalgaz'));
kontrol('yönetici üyeye göre süzer', yonetici()->get("raporlar.php?uye={$uye->uyeId}")->iceriyor('Doğalgaz')
    && !yonetici()->get("raporlar.php?uye={$diger->uyeId}")->iceriyor('Doğalgaz'));
kontrol('ana sayfada bu ay ödenen', $uye->get('index.php')->iceriyor('Bu ay ödenen: <b>900,00 ₺'));
