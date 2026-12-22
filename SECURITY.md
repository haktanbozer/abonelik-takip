# 🔒 Güvenlik Politikası (Security Policy)

Bu proje, kişisel finans ve abonelik verilerinin güvenliğini en üst düzeyde tutmak amacıyla tasarlanmıştır.

---

## 🛡️ Desteklenen Sürümler

| Sürüm | Destek Durumu |
| :--- | :--- |
| **v1.0.x (Güncel)** | :white_check_mark: Destekleniyor |
| < v1.0.0 | :x: Desteklenmiyor |

---

## 🚨 Güvenlik Açığı Bildirimi

Bir güvenlik açığı keşfederseniz lütfen herkese açık bir GitHub Issue (Hata Kaydı) **açmayınız**. 

Bunun yerine:
1. GitHub deposunun **"Security" > "Advisories" > "Report a vulnerability"** bölümünden özel bildirim oluşturun.
2. Veya doğrudan e-posta yoluyla sistem yöneticisine bildirin: `security@example.com`

Lütfen bildiriminizde şu ayrıntılara yer verin:
- Güvenlik açığının türü (Örn: XSS, SQLi, CSRF, Yetki Aşımı vb.)
- Adım adım yeniden oluşturma (reproduce) yönergeleri
- Varsa ekran görüntüsü, PoC kodu veya HTTP istek/yanıt dökümü

Bildiriminiz en geç 48 saat içinde incelenecek ve gerekli yama yayınlanacaktır.

---

## 🔐 Uygulanan Temel Güvenlik Önlemleri

- **SQL Injection Koruması:** Tüm veritabanı etkileşimleri native PDO Prepared Statements (`prepare` + `execute`) ile parametrik çalışır.
- **XSS Koruması & CSP:** Ekrana basılan tüm kullanıcı girdileri `htmlspecialchars` süzgecinden geçirilir; her yanıtta yenilenen `nonce` tabanlı Content-Security-Policy başlığı satır içi ve harici betikleri engeller.
- **Kriptografik Kasa (AES-256-GCM):** Dijital abonelik şifreleri OpenSSL AES-256-GCM ile, her kayıtta rastgele Initialization Vector (IV) kullanılarak şifrelenir; değiştirilmiş veri çözülmez.
- **Kaba Kuvvet (Brute-Force) Kalkanı:** Giriş ekranında IP ve hesap bazlı, Master PIN doğrulamalarında üye bazlı kilit bulunur; 5 hatalı PIN oturumu da kapatır. Şifre, PIN veya e-posta değişince üyeye (e-postada eski adrese de) haber gider.
- **İki Adımlı Giriş (TOTP):** Kodlar bir kez kullanılabilir, gizli anahtar AES-256-GCM ile şifreli, kurtarma kodları özetlenmiş saklanır.
- **Passkey (WebAuthn):** Parmak izi, Face ID veya cihaz kilidiyle giriş; kullanıcı doğrulaması zorunludur ve sunucuda yalnızca açık anahtar tutulur. HTTPS gerekir; site adresi değişirse passkey'ler yeniden eklenmelidir.
- **Oturum Denetimi:** Açık oturumlar listelenir ve uzaktan kapatılır; tanınmayan cihazdan girişte e-posta gönderilir.
- **Yönetici Zorunluluğu:** Yöneticiler iki adımlı girişi açmadan siteyi kullanamaz (`.env` içinde `YONETICI_IKI_ADIM=false` ile kaldırılabilir).
- **Hareketsizlik Kilidi:** Üyenin seçtiği süre sonunda sayfalar ve AJAX sunucuda da kilitlenir; passkey veya giriş şifresiyle açılır.
- **Giriş Geçmişi:** Başarılı ve hatalı denemeler 90 gün saklanır.
- **CSRF Token Koruması:** Tüm HTTP POST formları ve AJAX istekleri oturum bazlı kriptografik token ile doğrulanır.
- **Path Traversal Önlemi:** Yüklenen ekler web kök dizini erişimine kapalı tutulur; yalnızca `belge-indir.php` üzerinden `realpath` yetki doğrulamasıyla indirilebilir.

### Yönetici iki adımlı girişe erişimini kaybederse
Üyeleri yönetici, Kullanıcı Yönetimi sayfasından sıfırlayabilir. Tek yönetici telefonunu ve kurtarma kodlarını kaybettiyse veritabanında kendi `id` değeriyle:

```sql
UPDATE users SET totp_enabled_at = NULL, totp_secret = NULL, totp_iv = NULL WHERE id = 1;
```
