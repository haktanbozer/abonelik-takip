<?php
/**
 * Uçtan uca testler. Uygulamanın geçici bir kopyasını kurar, gerçek HTTP istekleriyle dener ve siler.
 *
 *   php tests/calistir.php            tüm testler
 *   php tests/calistir.php odeme      adında "odeme" geçen test dosyaları
 *
 * Ortam değişkenleri: TEST_DB_HOST, TEST_DB_PORT, TEST_DB_USER, TEST_DB_PASS, TEST_DB_NAME
 * (veritabanı her çalıştırmada SİLİNİP yeniden oluşturulur; adında "test" geçmelidir)
 * PHP_IKILI: uygulamayı çalıştıracak PHP; farklı bir sürümü denemek için.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
date_default_timezone_set('Europe/Istanbul');
require __DIR__ . '/yardimci.php';

$ortam = new Ortam();
register_shutdown_function([$ortam, 'kapat']);
$ortam->hazirla();

$suzgec = $argv[1] ?? '';
foreach (glob(__DIR__ . '/testler/*.php') as $dosya) {
    $ad = basename($dosya, '.php');
    // Kurulum diğer testlerin ön koşuludur
    if ($suzgec !== '' && strpos($ad, '01-') !== 0 && strpos($ad, $suzgec) === false) {
        continue;
    }
    Sonuc::dosya($ad);
    try {
        (function () use ($dosya, $ortam) {
            require $dosya;
        })();
    } catch (Throwable $e) {
        Sonuc::hata($e);
        if (strpos($ad, '01-') === 0) {
            break;
        }
    }
}
Sonuc::dosya('loglar');
$ortam->loglariDenetle();
exit(Sonuc::ozet() ? 0 : 1);
