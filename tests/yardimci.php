<?php
/** Test altyapısı: geçici kurulum, HTTP istemcisi ve kısa yardımcılar. */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

const SIFRE = 'test-sifre-123';
const CRON_ANAHTARI = 'test-cron-anahtari-0123456789';

final class Sonuc
{
    private static $dosya = '';
    private static $gecen = 0;
    private static $kalan = [];

    public static function dosya($ad)
    {
        self::$dosya = $ad;
        echo "\n{$ad}\n";
    }

    public static function kontrol($ad, $tamam, $ayrinti = null)
    {
        if ($tamam) {
            self::$gecen++;
            echo "  ✓ {$ad}\n";
            return;
        }
        if ($ayrinti !== null && !is_string($ayrinti)) {
            $ayrinti = json_encode($ayrinti, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        self::$kalan[] = self::$dosya . ': ' . $ad;
        echo "  ✗ {$ad}" . ($ayrinti !== null ? "\n      " . mb_substr($ayrinti, 0, 600) : '') . "\n";
    }

    public static function hata(Throwable $e)
    {
        self::kontrol('test yarıda kaldı', false, get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }

    public static function ozet()
    {
        echo "\n" . self::$gecen . ' geçti, ' . count(self::$kalan) . " kaldı\n";
        foreach (self::$kalan as $k) {
            echo "  ✗ {$k}\n";
        }
        return self::$gecen > 0 && !self::$kalan;
    }
}

function kontrol($ad, $tamam, $ayrinti = null)
{
    Sonuc::kontrol($ad, (bool)$tamam, $ayrinti);
}

function esit($ad, $beklenen, $gelen)
{
    Sonuc::kontrol($ad, $beklenen === $gelen, ['beklenen' => $beklenen, 'gelen' => $gelen]);
}

final class Yanit
{
    public $kod;
    public $govde;
    private $basliklar;

    public function __construct($kod, array $basliklar, $govde)
    {
        $this->kod = $kod;
        $this->basliklar = $basliklar;
        $this->govde = $govde;
    }

    public function baslik($ad)
    {
        return $this->basliklar[strtolower($ad)] ?? '';
    }

    public function iceriyor($metin)
    {
        return strpos($this->govde, $metin) !== false;
    }
}

/** Çerezlerini hatırlayan tarayıcı. Yönlendirmeleri kendiliğinden izlemez. */
final class Tarayici
{
    public $uyeId;
    public $cerezler = [];
    private $jeton;

    public function istek($adres, $veri = null, array $basliklar = [])
    {
        $gelen = [];
        $c = curl_init(Ortam::$adres . $adres);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $basliklar,
            CURLOPT_COOKIE => implode('; ', array_map(function ($k, $v) { return "{$k}={$v}"; }, array_keys($this->cerezler), $this->cerezler)),
            CURLOPT_HEADERFUNCTION => function ($c, $satir) use (&$gelen) {
                if (strpos($satir, ':') !== false) {
                    list($ad, $deger) = array_map('trim', explode(':', $satir, 2));
                    if (strtolower($ad) === 'set-cookie') {
                        list($cAd, $cDeger) = explode('=', explode(';', $deger)[0], 2);
                        if ($cDeger === '' || $cDeger === 'deleted') {
                            unset($this->cerezler[$cAd]);
                        } else {
                            $this->cerezler[$cAd] = $cDeger;
                        }
                    }
                    $gelen[strtolower($ad)] = $deger;
                }
                return strlen($satir);
            },
        ]);
        if ($veri !== null) {
            $dosyali = (bool)array_filter($veri, function ($v) { return $v instanceof CURLFile; });
            curl_setopt($c, CURLOPT_POSTFIELDS, $dosyali ? $veri : http_build_query($veri));
        }
        $govde = curl_exec($c);
        if ($govde === false) {
            throw new RuntimeException("{$adres}: " . curl_error($c));
        }
        return new Yanit(curl_getinfo($c, CURLINFO_RESPONSE_CODE), $gelen, $govde);
    }

    public function get($adres)
    {
        return $this->istek($adres);
    }

    /** CSRF anahtarını kendisi ekler */
    public function post($adres, array $veri)
    {
        return $this->istek($adres, $veri + ['csrf_token' => $this->jeton()]);
    }

    public function ajax($islem, array $veri = [])
    {
        $yanit = $this->post('ajax.php', ['action' => $islem] + $veri);
        $json = json_decode($yanit->govde, true);
        return is_array($json) ? $json : ['success' => null, 'ham' => mb_substr($yanit->govde, 0, 300)];
    }

    public function jeton()
    {
        if (!$this->jeton) {
            $sayfa = $this->get($this->uyeId ? 'profil.php' : 'login.php');
            if (!preg_match('/name="csrf_token" value="(\w+)"/', $sayfa->govde, $m)) {
                throw new RuntimeException('CSRF anahtarı bulunamadı, HTTP ' . $sayfa->kod);
            }
            $this->jeton = $m[1];
        }
        return $this->jeton;
    }

    public function giris($kullanici, $sifre = SIFRE, array $ek = [])
    {
        $yanit = $this->post('login.php', ['username' => $kullanici, 'password' => $sifre] + $ek);
        if ($yanit->baslik('Location') === 'secim.php') {
            $this->jeton = null; // girişte yenilenir
            $this->uyeId = (int)deger('SELECT id FROM users WHERE username = ? OR email = ?', [$kullanici, $kullanici]);
        }
        return $yanit;
    }
}

final class Ortam
{
    public static $adres;
    public static $kok;
    /** @var PDO */
    public static $pdo;
    public $db;
    private $gecici;
    private $surecler = [];
    private $php;

    public function hazirla()
    {
        foreach (['curl', 'pdo_mysql', 'mbstring', 'openssl'] as $eklenti) {
            if (!extension_loaded($eklenti)) {
                throw new RuntimeException("Testler için PHP {$eklenti} eklentisi gerekli.");
            }
        }
        $this->php = getenv('PHP_IKILI') ?: PHP_BINARY;
        $this->db = [
            'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('TEST_DB_PORT') ?: '3306',
            'user' => getenv('TEST_DB_USER') ?: 'root',
            'pass' => (string)getenv('TEST_DB_PASS'),
            'name' => getenv('TEST_DB_NAME') ?: 'abonelik_test',
        ];
        if (stripos($this->db['name'], 'test') === false) {
            throw new RuntimeException('TEST_DB_NAME içinde "test" geçmeli: bu veritabanı silinip yeniden oluşturulur.');
        }
        self::$pdo = new PDO("mysql:host={$this->db['host']};port={$this->db['port']};charset=utf8mb4", $this->db['user'], $this->db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        self::$pdo->exec("DROP DATABASE IF EXISTS `{$this->db['name']}`");
        self::$pdo->exec("CREATE DATABASE `{$this->db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        self::$pdo->exec("USE `{$this->db['name']}`");
        self::$pdo->exec("SET time_zone = '" . date('P') . "'");

        $this->gecici = sys_get_temp_dir() . '/abonelik-test-' . bin2hex(random_bytes(6));
        self::$kok = $this->gecici . '/uygulama';
        mkdir(self::$kok, 0700, true);
        mkdir($this->gecici . '/postalar');
        $this->kopyala(dirname(__DIR__), self::$kok);

        $kapi = $this->bosKapi();
        self::$adres = "http://127.0.0.1:{$kapi}/";
        $this->baslat($this->php, ['-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'error_reporting=-1',
            '-d', 'error_log=' . $this->gecici . '/php.log', '-S', "127.0.0.1:{$kapi}", '-t', self::$kok]);
        $this->bekle($kapi);
    }

    /** Yerel .env, oturum, log ve yüklenen belgeler kopyaya girmez */
    private function kopyala($kaynak, $hedef, $yol = '')
    {
        foreach (scandir($kaynak) as $ad) {
            $goreli = ltrim("{$yol}/{$ad}", '/');
            if ($ad === '.' || $ad === '..' || in_array($goreli, ['.git', '.github', '.env', 'tests', 'tools', 'node_modules'], true)
                || preg_match('#^(logs|sessions|uploads/documents)/(?!\.htaccess$|index\.)#', $goreli)) {
                continue;
            }
            if (is_dir("{$kaynak}/{$ad}")) {
                mkdir("{$hedef}/{$ad}", 0700);
                $this->kopyala("{$kaynak}/{$ad}", "{$hedef}/{$ad}", $goreli);
            } else {
                copy("{$kaynak}/{$ad}", "{$hedef}/{$ad}");
            }
        }
    }

    private function bosKapi()
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $kapi = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $kapi;
    }

    private function baslat($ikili, array $parametreler)
    {
        $komut = 'exec ' . escapeshellarg($ikili) . ' ' . implode(' ', array_map('escapeshellarg', $parametreler));
        $surec = proc_open($komut, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $borular);
        $this->surecler[] = $surec;
    }

    private function bekle($kapi)
    {
        for ($i = 0; $i < 100; $i++) {
            $s = @fsockopen('127.0.0.1', $kapi, $no, $hata, 1);
            if ($s) {
                fclose($s);
                return;
            }
            usleep(100000);
        }
        throw new RuntimeException("Sunucu {$kapi} kapısında açılmadı.");
    }

    /** Sahte SMTP sunucusunu başlatır ve uygulamanın .env dosyasını ona yönlendirir */
    public function postaSunucusu()
    {
        $kapi = $this->bosKapi();
        $this->baslat(PHP_BINARY, [__DIR__ . '/sahte-smtp.php', (string)$kapi, $this->gecici . '/postalar']);
        $this->bekle($kapi);
        $this->envYaz(['SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => $kapi, 'SMTP_USER' => 'gonderen@example.com', 'SMTP_PASS' => 'x',
            'SMTP_SECURE' => 'none', 'MAIL_FROM_ADDRESS' => 'gonderen@example.com']);
    }

    /** Biriken postaları [['kime' => .., 'metin' => ..], ...] olarak verir ve temizler */
    public function postalar()
    {
        $sonuc = [];
        foreach (glob($this->gecici . '/postalar/*.eml') as $dosya) {
            list($basliklar, $govde) = explode("\r\n\r\n", file_get_contents($dosya), 2);
            preg_match('/^To: (.*)$/mi', $basliklar, $m);
            if (stripos($basliklar, 'base64') !== false) {
                $govde = base64_decode($govde);
            } elseif (stripos($basliklar, 'quoted-printable') !== false) {
                $govde = quoted_printable_decode($govde);
            }
            $sonuc[] = ['kime' => trim($m[1] ?? ''), 'metin' => $govde];
            unlink($dosya);
        }
        return $sonuc;
    }

    public function envYaz(array $degerler)
    {
        $env = file_get_contents(self::$kok . '/.env');
        foreach ($degerler as $ad => $deger) {
            $env = preg_replace("/^{$ad}=.*$/m", $ad . '="' . $deger . '"', $env, 1, $adet);
            if (!$adet) {
                $env = rtrim($env) . "\n{$ad}=\"{$deger}\"\n";
            }
        }
        file_put_contents(self::$kok . '/.env', $env);
    }

    public function env($ad)
    {
        return preg_match("/^{$ad}=\"?(.*?)\"?$/m", file_get_contents(self::$kok . '/.env'), $m) ? $m[1] : null;
    }

    /** Uygulama kopyasında komut satırından PHP çalıştırır */
    public function komut($dosya, $parametre = '')
    {
        exec(escapeshellarg($this->php) . ' ' . escapeshellarg(self::$kok . '/' . $dosya) . ' ' . $parametre . ' 2>&1', $cikti, $kod);
        return [$kod, implode("\n", $cikti)];
    }

    public function loglariDenetle()
    {
        $php = array_unique(preg_replace('/^\[.*?\] /', '', preg_grep('/PHP /', @file($this->gecici . '/php.log') ?: [])));
        kontrol('PHP uyarı, hata veya kullanımdan kalkma bildirimi yok', !$php, implode('', $php));
        $uygulama = [];
        foreach (glob(self::$kok . '/logs/app-*.log') as $dosya) {
            $uygulama = array_merge($uygulama, preg_grep('/\[(ERROR|CRITICAL)\]/', file($dosya)));
        }
        // SMTP'nin kapalı olduğu durum bilerek denenir
        $uygulama = preg_grep('/Mail gönderme hatası|Aylık özet gönderilemedi/', $uygulama, PREG_GREP_INVERT);
        kontrol('uygulama loglarında beklenmeyen hata yok', !$uygulama, implode('', $uygulama));
    }

    public function kapat()
    {
        foreach ($this->surecler as $surec) {
            proc_terminate($surec);
            proc_close($surec);
        }
        $this->surecler = [];
        if (self::$pdo && $this->db) {
            self::$pdo->exec("DROP DATABASE IF EXISTS `{$this->db['name']}`");
        }
        if ($this->gecici && is_dir($this->gecici)) {
            $dosyalar = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->gecici, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($dosyalar as $d) {
                $d->isDir() ? rmdir($d->getPathname()) : unlink($d->getPathname());
            }
            rmdir($this->gecici);
        }
    }
}

// --- Kısa yardımcılar ---

/** Sorgunun ilk sütunu; sayılar da metin olarak döner */
function deger($sql, array $parametreler = [])
{
    $s = Ortam::$pdo->prepare($sql);
    $s->execute($parametreler);
    $d = $s->fetchColumn();
    return ($d === false || $d === null) ? null : (string)$d;
}

function satir($sql, array $parametreler = [])
{
    $s = Ortam::$pdo->prepare($sql);
    $s->execute($parametreler);
    return $s->fetch() ?: [];
}

function sql($sql, array $parametreler = [])
{
    Ortam::$pdo->prepare($sql)->execute($parametreler);
}

function gun($fark)
{
    return date('Y-m-d', strtotime("{$fark} days"));
}

function yonetici()
{
    static $t = null;
    if (!$t) {
        $t = new Tarayici();
        $t->giris('yonetici');
    }
    return $t;
}

/** Yeni bir üye oluşturur ve oturum açar; her test kendi üyeleriyle çalışır */
function yeniUye($rol = 'USER')
{
    static $sira = 0;
    $ad = 'uye' . (++$sira);
    yonetici()->post('admin.php', ['kullanici_ekle' => 1, 'username' => $ad, 'email' => "{$ad}@example.com", 'password' => SIFRE,
        'master_pin' => '1111', 'role' => $rol, 'status' => 1, 'full_name' => 'Üye ' . $sira]);
    $t = new Tarayici();
    $yanit = $t->giris($ad);
    if (!$t->uyeId) {
        throw new RuntimeException("{$ad} giriş yapamadı: HTTP {$yanit->kod}");
    }
    return $t;
}

function kategori($tur)
{
    return deger('SELECT id FROM categories WHERE type = ? ORDER BY id LIMIT 1', [$tur]);
}

function abonelikIstegi(Tarayici $t, array $alanlar = [], $tur = 'general')
{
    return $t->post('abonelik-ekle.php', $alanlar + ['title' => 'Deneme aboneliği', 'category_id' => kategori($tur), 'price' => '100',
        'currency' => 'TRY', 'billing_cycle' => 'monthly', 'next_payment_date' => gun(5)]);
}

/** Aboneliği formdan ekler, kimliğini döner */
function abonelik(Tarayici $t, array $alanlar = [], $tur = 'general')
{
    $onceki = (int)deger('SELECT MAX(id) FROM subscriptions');
    $yanit = abonelikIstegi($t, $alanlar, $tur);
    $id = (int)deger('SELECT MAX(id) FROM subscriptions');
    if ($id <= $onceki) {
        throw new RuntimeException('Abonelik eklenemedi, HTTP ' . $yanit->kod . ': ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($yanit->govde))), 0, 300));
    }
    return $id;
}

/** Aboneliği düzenleme formundan günceller; verilmeyen temel alanlar kayıtlı değerleriyle gider */
function duzenle(Tarayici $t, $id, array $alanlar)
{
    $k = satir('SELECT title, category_id, price, currency, billing_cycle, status, next_payment_date, payer_user_id FROM subscriptions WHERE id = ?', [$id]);
    return $t->post("abonelik-duzenle.php?id={$id}", $alanlar + array_map('strval', $k));
}

function alan($id, $kolon)
{
    return deger("SELECT {$kolon} FROM subscriptions WHERE id = ?", [$id]);
}

function pngDosyasi($ad = 'belge.png')
{
    $yol = sys_get_temp_dir() . '/abonelik-test-' . getmypid() . '.png';
    file_put_contents($yol, pngIcerigi());
    return new CURLFile($yol, 'image/png', $ad);
}

function pngIcerigi()
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
}

function phpDosyasi()
{
    $yol = sys_get_temp_dir() . '/abonelik-test-' . getmypid() . '.php.txt';
    file_put_contents($yol, '<?php echo 1;');
    return new CURLFile($yol, 'image/png', 'zararli.php');
}

register_shutdown_function(function () {
    array_map('unlink', glob(sys_get_temp_dir() . '/abonelik-test-' . getmypid() . '.*'));
});
