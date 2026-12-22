<?php
$pageTitle = 'Giriş güvenliği - Abonelik Takip';
require_once __DIR__ . '/db.php';
girisKontrol();

$userId = (int)$_SESSION['user_id'];
$hata = '';
$bilgi = ($_GET['msg'] ?? '') === 'passkey' ? 'Passkey eklendi. Bir sonraki girişinizde kullanabilirsiniz.' : '';
$yeniKodlar = [];

// Yarım kalan kurulum 10 dakika sonra unutulur
if (isset($_SESSION['totp_kurulum']) && $_SESSION['totp_kurulum']['zaman'] < time() - 600) {
    unset($_SESSION['totp_kurulum']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfKontrol($_POST['csrf_token'] ?? '');
    $islem = is_string($_POST['islem'] ?? null) ? $_POST['islem'] : '';
    $stmt = $pdo->prepare("SELECT 1 FROM users WHERE id = ? AND totp_enabled_at IS NOT NULL");
    $stmt->execute([$userId]);
    if ($stmt->fetchColumn() && in_array($islem, ['totp_basla', 'totp_onayla'], true)) {
        $islem = ''; // açık olan korumanın üzerine, kod sorulmadan yenisi kurulamaz
    }
    // Kod isteyen işlemlerde de önce şifre doğrulanır
    if (in_array($islem, ['totp_basla', 'totp_kapat', 'kodlari_yenile', 'passkey_sil', 'kilit_ayari'], true)) {
        $hata = sifreOnayi($userId, $_POST['sifre'] ?? '');
    }
    if ($hata === '' && in_array($islem, ['totp_kapat', 'kodlari_yenile'], true)) {
        $sonuc = ikinciAdimDogrula($userId, $_POST['kod'] ?? '');
        if ($sonuc !== '') {
            $hata = $sonuc === 'kilitli' ? 'Çok fazla hatalı kod girildi. 30 dakika sonra tekrar deneyin.' : 'Kod hatalı veya daha önce kullanıldı.';
        }
    }

    try {
        if ($hata !== '') {
            sistemLogla("Giriş güvenliği işlemi reddedildi ({$islem}): {$_SESSION['username']}", 'SECURITY');
        } elseif ($islem === 'totp_basla') {
            sifrele('deneme'); // anahtar eksikse kurulum başlamadan anlaşılsın
            $_SESSION['totp_kurulum'] = ['gizli' => rastgeleBase32(32), 'zaman' => time()];
        } elseif ($islem === 'totp_vazgec') {
            unset($_SESSION['totp_kurulum']);
        } elseif ($islem === 'totp_onayla' && isset($_SESSION['totp_kurulum'])) {
            $gizli = $_SESSION['totp_kurulum']['gizli'];
            $kod = is_string($_POST['kod'] ?? null) ? preg_replace('/\s+/', '', $_POST['kod']) : '';
            $adim = totpAdimi($gizli, $kod);
            if ($adim === null) {
                $hata = 'Kod uyuşmadı. Telefonunuzun saatinin otomatik ayarlı olduğunu kontrol edip yeni kodu girin.';
            } else {
                $s = sifrele($gizli);
                $pdo->prepare("UPDATE users SET totp_secret = ?, totp_iv = ?, totp_enabled_at = ?, totp_last_step = ? WHERE id = ?")
                    ->execute([$s['encrypted'], $s['iv'], tarihSaat(), $adim, $userId]);
                $yeniKodlar = kurtarmaKodlariUret($userId);
                unset($_SESSION['totp_kurulum']);
                $bilgi = 'İki adımlı giriş açıldı.';
                sistemLogla("İki adımlı giriş açıldı: {$_SESSION['username']}", 'AUTH');
                guvenlikPostasi($userId, 'İki adımlı giriş açıldı', 'Hesabınıza şifreyle girişte artık doğrulama uygulamanızdaki kod da istenecek.');
            }
        } elseif ($islem === 'totp_kapat') {
            ikiAdimiKapat($userId);
            $bilgi = 'İki adımlı giriş kapatıldı.';
            sistemLogla("İki adımlı giriş kapatıldı: {$_SESSION['username']}", 'SECURITY');
            guvenlikPostasi($userId, 'İki adımlı giriş kapatıldı', 'Hesabınıza artık yalnızca şifreyle girilebilir.');
        } elseif ($islem === 'kodlari_yenile') {
            $yeniKodlar = kurtarmaKodlariUret($userId);
            $bilgi = 'Yeni kurtarma kodları oluşturuldu. Eskileri artık geçersiz.';
        } elseif ($islem === 'passkey_sil') {
            $stmt = $pdo->prepare("DELETE FROM passkeys WHERE id = ? AND user_id = ?");
            $stmt->execute([(int)($_POST['id'] ?? 0), $userId]);
            if ($stmt->rowCount()) {
                $bilgi = 'Passkey silindi. Telefonunuzun şifre yöneticisinde kalan kaydı da silebilirsiniz.';
                guvenlikPostasi($userId, 'Passkey silindi', 'Hesabınızdaki kayıtlı bir passkey silindi.');
            }
        } elseif ($islem === 'kilit_ayari' && in_array((int)($_POST['dakika'] ?? -1), KILIT_SURELERI, true)) {
            $pdo->prepare("UPDATE users SET lock_minutes = ? WHERE id = ?")->execute([(int)$_POST['dakika'], $userId]);
            $_SESSION['user_data']['lock_minutes'] = (int)$_POST['dakika'];
            $bilgi = $_POST['dakika'] > 0 ? 'Otomatik kilit açıldı.' : 'Otomatik kilit kapatıldı.';
        } elseif ($islem === 'oturum_kapat' && is_string($_POST['id'] ?? null) && $_POST['id'] !== ($_SESSION['oturum_id'] ?? '')) {
            oturumlariKapat($userId, $_POST['id']);
            $bilgi = 'Oturum kapatıldı.';
        } elseif ($islem === 'digerlerini_kapat') {
            $adet = oturumlariKapat($userId, null, $_SESSION['oturum_id'] ?? '');
            $bilgi = $adet ? "{$adet} oturum kapatıldı." : 'Kapatılacak başka oturum yok.';
        }
    } catch (Exception $e) {
        sistemLogla("Giriş güvenliği hatası: " . $e->getMessage(), 'ERROR');
        $hata = $hata ?: 'İşlem tamamlanamadı. Lütfen tekrar deneyin.';
    }
}

$stmt = $pdo->prepare("SELECT username, totp_enabled_at, lock_minutes FROM users WHERE id = ?");
$stmt->execute([$userId]);
$ben = $stmt->fetch();
$acik = (bool)$ben['totp_enabled_at'];
$ben['yonetici'] = $_SESSION['role'] === 'ADMIN';
$_SESSION['user_data']['totp_enabled_at'] = $ben['totp_enabled_at']; // bu istekte değişmiş olabilir
$zorunlu = ikiAdimGerekliMi();
$kurulum = !$acik ? ($_SESSION['totp_kurulum']['gizli'] ?? null) : null;
$stmt = $pdo->prepare("SELECT id, name, created_at, last_used_at FROM passkeys WHERE user_id = ? ORDER BY id");
$stmt->execute([$userId]);
$passkeyler = $stmt->fetchAll();
$oturumlar = acikOturumlar($userId);

$zaman = function ($t) {
    $fark = time() - strtotime($t);
    if ($fark < 600) return 'şimdi';
    if ($fark < 3600) return floor($fark / 60) . ' dakika önce';
    return date(date('Y-m-d', strtotime($t)) === date('Y-m-d') ? '\b\u\g\ü\n H:i' : 'd.m.Y H:i', strtotime($t));
};

$kart = 'bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-3xl p-5 sm:p-6 shadow-sm space-y-4';
$girdi = 'w-full p-3 mt-1 bg-slate-50 dark:bg-slate-950 border border-slate-300 dark:border-slate-700 rounded-xl text-base font-normal text-slate-900 dark:text-white focus:ring-2 focus:ring-blue-500 outline-none';
$etiket = 'block text-sm font-bold text-slate-700 dark:text-slate-300';
$ana = 'w-full sm:w-auto px-5 py-3 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-bold text-sm transition';
$ikincil = 'px-4 py-3 bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-200 rounded-xl font-bold text-sm transition';
$tehlikeli = 'px-4 py-3 bg-rose-50 hover:bg-rose-100 dark:bg-rose-900/30 text-rose-700 dark:text-rose-300 rounded-xl font-bold text-sm transition';
$metin = 'text-sm text-slate-600 dark:text-slate-400';

$form = function ($islem) {
    return '<form method="POST" action="hesap-guvenligi.php" class="space-y-4">' . csrfAlaniniEkle() . '<input type="hidden" name="islem" value="' . $islem . '">';
};
$sifreAlani = '<label class="' . $etiket . '">Giriş şifreniz<input type="password" name="sifre" required autocomplete="current-password" class="' . $girdi . '"></label>';
$kodAlani = '<label class="' . $etiket . '">Doğrulama veya kurtarma kodu<input type="text" name="kod" required autocomplete="one-time-code" maxlength="20" class="' . $girdi . '"></label>';

require_once __DIR__ . '/header.php';
?>
<div class="max-w-2xl mx-auto space-y-6">
    <div>
        <a href="profil.php" class="inline-block py-2 text-sm font-semibold text-blue-600 dark:text-blue-400">&larr; Profil</a>
        <h1 class="text-2xl font-bold text-slate-900 dark:text-white tracking-tight">Giriş güvenliği</h1>
    </div>

    <?php if ($hata !== ''): ?>
        <div role="alert" class="p-4 bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/20 rounded-2xl text-rose-700 dark:text-rose-400 text-sm font-bold"><?= htmlspecialchars($hata) ?></div>
    <?php elseif ($bilgi !== ''): ?>
        <div role="status" class="p-4 bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/20 rounded-2xl text-emerald-700 dark:text-emerald-400 text-sm font-bold"><?= htmlspecialchars($bilgi) ?></div>
    <?php endif; ?>

    <?php if ($zorunlu): ?>
        <div class="p-4 bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 rounded-2xl text-amber-800 dark:text-amber-300 text-sm"><b>Yönetici hesaplarında iki adımlı giriş zorunludur.</b> Devam etmek için aşağıdan kurun.</div>
    <?php endif; ?>

    <?php if ($yeniKodlar): ?>
    <section class="<?= $kart ?>">
        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Kurtarma kodlarınızı şimdi kaydedin</h2>
        <p class="<?= $metin ?>">Telefonunuzu kaybederseniz bu kodlarla girersiniz. Her biri bir kez çalışır ve <b>bir daha gösterilmez</b>. Telefonunuzun dışında bir yerde saklayın.</p>
        <div class="grid grid-cols-2 gap-2 font-mono text-sm text-center text-slate-900 dark:text-white">
            <?php foreach ($yeniKodlar as $k): ?><code class="py-2 bg-slate-100 dark:bg-slate-800 rounded-lg"><?= $k ?></code><?php endforeach; ?>
        </div>
        <div class="flex flex-wrap gap-3">
            <button type="button" id="kodlari-indir" data-kodlar="<?= implode("\n", $yeniKodlar) ?>" class="<?= $ana ?>">Dosya olarak indir</button>
            <button type="button" data-kopyala="<?= implode("\n", $yeniKodlar) ?>" class="<?= $ikincil ?>">Kopyala</button>
        </div>
    </section>
    <?php endif; ?>

    <section class="<?= $kart ?>">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-lg font-bold text-slate-900 dark:text-white">İki adımlı giriş</h2>
            <span class="px-3 py-1 rounded-full text-xs font-bold <?= $acik ? 'bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-400' : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300' ?>"><?= $acik ? 'Açık' : 'Kapalı' ?></span>
        </div>
        <?php if ($kurulum): ?>
            <?php $adres = 'otpauth://totp/' . rawurlencode('Abonelik Takip:' . $ben['username']) . '?secret=' . $kurulum . '&issuer=' . rawurlencode('Abonelik Takip'); ?>
            <p class="<?= $metin ?>"><b>1.</b> Telefonunuza bir doğrulama uygulaması kurun (Google Authenticator, Microsoft Authenticator gibi).</p>
            <p class="<?= $metin ?>"><b>2.</b> Siteyi telefondan açtıysanız düğmeye dokunun, bilgisayardaysanız karekodu okutun.</p>
            <a href="<?= htmlspecialchars($adres) ?>" class="<?= $ikincil ?> block text-center sm:hidden">Doğrulama uygulamasında aç</a>
            <div id="karekod" data-adres="<?= htmlspecialchars($adres) ?>" role="img" aria-label="Kurulum karekodu" class="w-48 mx-auto rounded-xl overflow-hidden bg-white"></div>
            <div class="<?= $metin ?>">Olmazsa bu anahtarı uygulamaya elle girin:
                <div class="flex items-center gap-2 mt-2">
                    <code class="flex-1 min-w-0 p-3 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-900 dark:text-white break-all"><?= implode(' ', str_split($kurulum, 4)) ?></code>
                    <button type="button" data-kopyala="<?= $kurulum ?>" class="<?= $ikincil ?>">Kopyala</button>
                </div>
            </div>
            <?= $form('totp_onayla') ?>
                <label class="<?= $etiket ?>">3. Uygulamadaki 6 haneli kod
                    <input type="text" name="kod" required inputmode="numeric" autocomplete="one-time-code" maxlength="7" class="<?= $girdi ?>"></label>
                <button type="submit" class="<?= $ana ?>">Doğrula ve aç</button>
            </form>
            <?= $form('totp_vazgec') ?><button type="submit" class="<?= $ikincil ?>">Vazgeç</button></form>
        <?php elseif ($acik): ?>
            <p class="<?= $metin ?>">Şifreyle girişte doğrulama uygulamanızdaki kod da istenir. Kalan kurtarma kodu: <b><?= kurtarmaKoduSayisi($userId) ?></b></p>
            <details><summary class="py-3 cursor-pointer text-sm font-bold text-blue-600 dark:text-blue-400">Yeni kurtarma kodları oluştur</summary>
                <?= $form('kodlari_yenile') . $sifreAlani . $kodAlani ?><button type="submit" class="<?= $ana ?>">Yeni kodlar oluştur</button></form></details>
            <details><summary class="py-3 cursor-pointer text-sm font-bold text-rose-700 dark:text-rose-400"><?= $ben['yonetici'] ? 'Telefon değiştirdim, yeniden kur' : 'İki adımlı girişi kapat' ?></summary>
                <?= $form('totp_kapat') . $sifreAlani . $kodAlani ?><button type="submit" class="<?= $tehlikeli ?>"><?= $ben['yonetici'] ? 'Eskisini kapat ve yeniden kur' : 'Kapat' ?></button></form></details>
        <?php else: ?>
            <p class="<?= $metin ?>">Şifreniz ele geçirilse bile telefonunuzdaki kod olmadan girilemez.</p>
            <details <?= $zorunlu ? 'open' : '' ?>><summary class="py-3 cursor-pointer text-sm font-bold text-blue-600 dark:text-blue-400">Kuruluma başla</summary>
                <?= $form('totp_basla') . $sifreAlani ?><button type="submit" class="<?= $ana ?>">Devam et</button></form></details>
        <?php endif; ?>
    </section>

    <section class="<?= $kart ?>">
        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Parmak izi veya Face ID ile giriş</h2>
        <p class="<?= $metin ?>">Bu cihaz için bir passkey oluşturun; şifre ve kod yazmadan girin. Kilidi ve kayıtlı abonelik şifrelerini de bununla açabilirsiniz. Parmak iziniz veya yüzünüz telefonunuzdan çıkmaz.</p>
        <?php foreach ($passkeyler as $p): ?>
        <details class="border-t border-slate-100 dark:border-slate-800 pt-2">
            <summary class="py-2 cursor-pointer text-sm text-slate-600 dark:text-slate-400"><b class="text-slate-900 dark:text-white"><?= htmlspecialchars($p['name']) ?></b>
                <span class="block sm:inline"><?= $p['last_used_at'] ? 'Son kullanım: ' . $zaman($p['last_used_at']) : 'Eklendi: ' . $zaman($p['created_at']) ?></span></summary>
            <div class="py-2"><?= $form('passkey_sil') ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><?= $sifreAlani ?><button type="submit" class="<?= $tehlikeli ?>">Passkey'i sil</button></form></div>
        </details>
        <?php endforeach; ?>
        <p id="passkey-destek-yok" class="<?= $metin ?>" hidden><b>Bu tarayıcıda kullanılamıyor.</b> Siteyi HTTPS ile ve güncel bir tarayıcıda açın.</p>
        <form id="passkey-kayit" class="space-y-4 border-t border-slate-100 dark:border-slate-800 pt-4">
            <?= csrfAlaniniEkle() ?>
            <label class="<?= $etiket ?>">Cihaz adı<input type="text" name="ad" maxlength="60" value="<?= htmlspecialchars(cihazAdi($_SERVER['HTTP_USER_AGENT'] ?? '')) ?>" class="<?= $girdi ?>"></label>
            <?= $sifreAlani ?>
            <button type="submit" class="<?= $ana ?>">Bu cihazı ekle</button>
            <p id="passkey-hata" role="alert" class="text-sm font-semibold text-rose-700 dark:text-rose-400" hidden></p>
        </form>
    </section>

    <section class="<?= $kart ?>">
        <h2 class="text-lg font-bold text-slate-900 dark:text-white">Otomatik kilit</h2>
        <p class="<?= $metin ?>">Seçtiğiniz süre boyunca dokunulmazsa uygulama kilitlenir; <?= $passkeyler ? 'parmak iziniz, Face ID veya' : '' ?> giriş şifrenizle açılır.<?= $passkeyler ? '' : ' Parmak izi veya Face ID ile açmak için yukarıdan bu cihazı ekleyin.' ?> Tüm cihazlarınızda geçerlidir.</p>
        <?= $form('kilit_ayari') ?>
            <label class="<?= $etiket ?>">Ne zaman kilitlensin?
                <select name="dakika" class="<?= $girdi ?>">
                    <?php foreach (KILIT_SURELERI as $d): ?><option value="<?= $d ?>" <?= $d === (int)$ben['lock_minutes'] ? 'selected' : '' ?>><?= $d === 0 ? 'Kapalı' : ($d === 60 ? '1 saat sonra' : "{$d} dakika sonra") ?></option><?php endforeach; ?>
                </select></label>
            <?= $sifreAlani ?>
            <button type="submit" class="<?= $ana ?>">Kaydet</button>
        </form>
    </section>

    <section class="<?= $kart ?>">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-lg font-bold text-slate-900 dark:text-white">Açık oturumlar</h2>
            <a href="giris-gecmisi.php" class="py-2 text-sm font-semibold text-blue-600 dark:text-blue-400">Giriş geçmişi &rarr;</a>
        </div>
        <ul class="divide-y divide-slate-100 dark:divide-slate-800">
            <?php foreach ($oturumlar as $o): $bu = $o['id'] === ($_SESSION['oturum_id'] ?? ''); ?>
            <li class="flex items-center justify-between gap-3 py-3">
                <div class="min-w-0">
                    <div class="text-sm font-bold text-slate-900 dark:text-white"><?= htmlspecialchars($o['device_name']) ?></div>
                    <div class="<?= $metin ?>"><?= $bu ? 'Bu cihaz' : 'Son işlem: ' . $zaman($o['last_seen']) ?> • <?= htmlspecialchars($o['ip_address']) ?></div>
                </div>
                <?php if (!$bu): ?>
                <?= $form('oturum_kapat') ?><input type="hidden" name="id" value="<?= $o['id'] ?>"><button type="submit" class="<?= $tehlikeli ?>">Kapat</button></form>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php if (count($oturumlar) > 1): ?>
        <?= $form('digerlerini_kapat') ?><button type="submit" class="<?= $tehlikeli ?> w-full">Diğer tüm oturumları kapat</button></form>
        <?php endif; ?>
        <p class="<?= $metin ?>"><?= epostaAyarliMi() ? 'Yeni bir cihazdan girilirse e-posta alırsınız. Tanımadığınız bir oturum görürseniz kapatın ve şifrenizi değiştirin.'
            : 'E-posta (SMTP) ayarı yapılmadığı için yeni cihaz uyarıları gönderilemiyor.' ?></p>
    </section>
</div>
<?php if ($kurulum): ?><script src="assets/vendor/qrcode.js?v=2.0.4"></script><?php endif; ?>
<script src="assets/kimlik.js?v=<?= filemtime(__DIR__ . '/assets/kimlik.js') ?>"></script>
<?php require_once __DIR__ . '/footer.php'; ?>
