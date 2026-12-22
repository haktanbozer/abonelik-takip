# 💳 Abonelik ve Fatura Takip Sistemi (Subscription & Recurring Bill Tracker)

[![PHP Version](https://img.shields.io/badge/PHP-7.3%20→%208.5-blue.svg)](https://www.php.net/)
[![Database](https://img.shields.io/badge/Database-MySQL%20%7C%20MariaDB-orange.svg)](https://mariadb.org/)
[![Styling](https://img.shields.io/badge/UI-Tailwind%20CSS%204-38bdf8.svg)](https://tailwindcss.com/)
[![Encryption](https://img.shields.io/badge/Security-AES--256--GCM%20%7C%20CSP-emerald.svg)](https://owasp.org/)
[![PWA](https://img.shields.io/badge/PWA-Ready-purple.svg)](https://web.dev/progressive-web-apps/)
[![License](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

Modern, güvenli, çoklu para birimi destekli, **kademeli otomatik e-posta bildirim motoruna** sahip açık kaynaklı kişisel ve aile/ekip finans & abonelik yönetim sistemi.

Hem dijital platformlarınızı (Netflix, Spotify, ChatGPT vb.), hem ev faturalarınızı (Elektrik, Su, Doğalgaz, Aidat), hem taahhütlü telekomünikasyon sözleşmelerinizi (Ev İnterneti, TV, Mobil Hat), hem sigorta poliçelerinizi (Kasko, Trafik, TSS), hem de Bireysel Emeklilik (BES) birikimlerinizi tek merkezden takip edin.

---

## 🌟 Öne Çıkan Özellikler

### 1. ⚡ Ev & Fiziksel Faturalar
* Elektrik, Su, Doğalgaz, Apartman / Site Aidatı gibi tüm konut faturalarını yönetin.
* **Abone No, Sayaç No, Tesisat No** kayıtları ve tek tıkla panoya kopyalama.
* Aidat seçildiğinde sayaç/tesisat gibi gereksiz alanların dinamik gizlenmesi.
* Fatura kesim günü ve son ödeme günü bazında periyodik vade takibi.

### 2. 📶 İnternet & Mobil Hat (Taahhüt & Zam Kalkanı)
* **Taahhüt Bitiş Takvimi:** Taahhüdünüzün bitmesine 30 gün, 15 gün ve 3 gün kala otomatik e-posta uyarısı.
* **Taahhüt Sonrası Zam Alarmı:** Taahhüt bittiğinde paket fiyatının kaça katlanacağını görerek *(Örn: 350 TL'den 1.100 TL'ye fırlayacak uyarısı)* yeni tarifeye geçişinizi zamanında planlayın.
* Taahhüt dolduğunda tek tıkla yeni tarife fiyatına uyarla butonu.
* Hız, kota, operatör, servis türü (Fiber, VDSL, Mobil) ve modem kira bedeli takibi.

### 3. 💻 Dijital Platform & SaaS Kasası
* **AES-256-GCM Şifreli Kasa:** Hesap şifreleri veritabanında düz metin olarak değil, OpenSSL AES-256-GCM ile şifreli tutulur. Önceki sürümlerin AES-256-CBC kayıtları okunmaya devam eder ve ilk görüntülemede yeni biçime geçirilir.
* **Master PIN veya Parmak İzi:** Dijital şifreler ekranda maskeli görünür (`••••••••`). Master PIN, parmak izi veya Face ID ile 15 dakikalığına açılır.
* **Master PIN Kaba Kuvvet Koruması:** 5 hatalı denemede PIN 15 dakika kilitlenir, oturum kapatılır ve üyeye e-posta gider.
* **Üyeler Arası Seçici Şifre Paylaşımı:** Dijital abonelik sahibi, hesap şifresini hangi üyelerin görebileceğini tek tıkla seçebilir (`subscription_access`).
* **Ücretsiz Deneme (Free Trial) Takibi:** Deneme süresi bitmeden önce bildirim göndererek kartınızdan istenmeyen para çekilmesini önler.

### 4. 🛡️ Sigorta & Poliçe Yönetimi
* Tamamlayıcı Sağlık Sigortası (TSS), Özel Sağlık (ÖSS), Kasko, Trafik, DASK ve Konut sigortaları.
* Sigorta acentesi, acente telefonu, poliçe no ve sigortalanan araç/konut takibi.
* **Akıllı Taksitli Ödeme Mantığı:** Taksitli poliçelerde bütçe ve takvim hesaplamalarında toplam tutar yerine aylık taksit tutarı (`installment_amount`) baz alınır (örneğin 14.150 TL'lik yıllık kasko her ay bütçeye tek seferde değil, 1.179 TL taksit olarak yansır).
* **Dönemsel Ödeme Akışı & Takvim Entegrasyonu:** Taksitli poliçeler takvimde her ay taksit gününde düzenli olarak yer alır; "Ödendi" işaretlendiğinde otomatik olarak bir sonraki taksit ayına ötelenir.
* Poliçe bitiş gününden önce (30, 15, 7, 3, 1 gün kala) acente teklif alma ve poliçe yenileme alarmları.

### 5. 📈 Bireysel Emeklilik Sistemi (BES)
* Şirket adı, sözleşme no, aylık katkı payı tutarı ve tahsilat günü takibi.
* Hak sahibi bağı (Kendim, Eşim, Çocuğum).

### 6. 💳 Kredi Kartı & Banka Hesapları Yönetimi
* Kart adı, son 4 hane, kart ağı (Mastercard, Visa, Troy, Amex), kart limiti ve renk teması.
* Hesap kesim günü ve son ödeme günü takibi.
* Aboneliklerin hangi kart veya hesaptan çekileceğini bağlama (Otomatik / Manuel ödeme takibi).

### 7. 🎁 Nakit İade (Cashback) & Paylaşımlı Masraf Gelirleri (Net Bütçe)
* **Cashback / İndirim Desteği:** Kredi kartı nakit iadelerini (Papara, Nays, Enpara, Axess vb.) veya kampanya indirimlerini doğrudan abonelik bazında kaydedebilme.
* **Net Aylık Gider Analizi:** Paylaşımlı aboneliklerden tahsil edilen ortak paylarını (`is_paid = 1`) ve cashback indirimlerini brüt tutardan düşerek gerçek **"Net Aylık Gider"** ve **"Tasarruf / Bütçe Katkısı"** hesaplama.
* **Ortak Kullanım & Masraf Bölüşümü:** Spotify Aile, Netflix, YouTube Premium vb. ortak hesaplarda kişi başı hisse ve kimin ödeyip ödemediğinin takibi.
* **Ödeme Sorumlusu Atama:** Her aboneliğe sorumlu üye atanabilir (`payer_user_id`).
* **Kişisel Bütçe Dağılımı:** Ana sayfada kimin ne kadar aylık sabit gider üstlendiği (tutar, yüzde ve abonelik adedi) grafiksel olarak raporlanır.
* **Kişiye Özel Bildirimler:** Fatura ve vade uyarıları doğrudan ödemeyi üstlenen üyeye gönderilir.

### 8. 🎯 Aylık Bütçe Limiti & Harcama Uyarı Çubuğu
* Profil sayfasından belirlenebilen kişisel **"Aylık Hedef Bütçe Limiti"** (`monthly_budget`).
* Ana sayfada gerçek net harcamanızın bütçenize oranını canlı hesaplayan dinamik renkli ilerleme çubuğu:
  * 🟢 **Normal (%0 - %75):** Güvenli harcama bandı (Zümrüt yeşili).
  * 🟡 **Dikkat (%75 - %99):** Bütçe sınırına yaklaşma uyarısı (Amber sarısı).
  * 🔴 **Limit Aşımı (%100+):** Bütçe aşım alarmı (Canlı kırmızı).

### 9. 📈 Son 1 Yıldaki Fiyat Değişimi & Dinamik Zam Rozetleri
* Her abonelik düzenlendiğinde veya fiyatı güncellendiğinde otomatik olarak `subscription_price_history` tablosuna tarihçeli kayıt düşülür.
* Abonelik kartlarında ve detay sayfasında son 12 aydaki kümülatif fiyat değişimini gösteren dinamik rozetler:
  * `+%25` Kırmızı rozet: Son 1 yılda fiyat artışı.
  * `-%10` Yeşil rozet: İndirim veya paket düşürme.
* Detay sayfasında eski fiyat, yeni fiyat, değişim oranı ve güncellenme tarihini içeren detaylı zam tablosu.

### 10. 👥 Evrensel Erişim & Aile Yetkilendirmesi
* Yalnızca dijital platformlar değil; elektrik, su, doğalgaz, internet, sigorta ve diğer tüm kategorilerdeki abonelikler için aile üyelerine görüntüleme izni (`subscription_access`).
* İzni olan kullanıcılar abonelik detaylarını inceleyebilir ve yüklenmiş fatura/poliçe eklerini güvenli biçimde indirebilir.
* IDOR ve yetki denetimi sayesinde izni olmayan kullanıcılar diğer üyelerin fatura detaylarına veya eklerine erişemez.

### 11. 📍 Mekanlar (Locations)
* Evim, Ofis, Yazlık veya Kişisel & Dijital gibi mekanlar tanımlayabilme (`mekan-yonetimi.php`).
* Kullanıcı bazlı mekan yetkilendirmesi (`location_access`).
* Mekan seçildiğinde yalnızca o mekana uygun kategorilerin dinamik listelenmesi (Türkçe harf ve büyük/küçük harf duyarlı akıllı eşleşme).

### 12. 📅 İnteraktif Nakit Akışı & Fatura Takvimi
* Ay boyunca hangi gün ne kadar para çıkacağını gösteren interaktif takvim ızgarası.
* Fatura kesim günleri ve son ödeme günleri farklı renklerde görselleştirilir.

### 12.1 🧾 Ödeme Geçmişi (`odeme-gecmisi.php`)
* "Ödendi" işaretlenirken gerçek tutar, ödeme tarihi ve isteğe bağlı dekont kaydedilir; yanlış işaretleme geri alınabilir.
* Aylık toplam, önceki ayla karşılaştırma ve kategori dağılımı gösterilir. Eski ödemeler elle eklenebilir.
* Ortak masraflarda kimin hangi dönem payını ödediği ayrı ayrı tutulur.
* **Raporlar (`raporlar.php`):** Aylık harcama grafiği ve geçen yılla karşılaştırma, bu ay beklenen/ödenen, kategori ve kişi dağılımı, olağan dışı faturalar ve önümüzdeki 12 ayın beklenen ödemeleri.

### 13. 🤖 Otomatik Bildirim Motoru (`cron-mail.php`)
* cPanel veya Linux crontab üzerinden her sabah arka planda otomatik çalışır.
* Fatura, taahhüt ve deneme sürümü uyarılarını doğrudan ilgili üyeye HTML e-posta olarak iletir.
* Gömülü **PHPMailer (v7)** ile Composer veya harici kütüphane gerektirmez.

### 14. 📱 PWA (Progressive Web App) Desteği
* Android, iOS ve masaüstünde yerel uygulama gibi kurulabilir.
* Service Worker ve `manifest.json` önbellek altyapısı ile çevrimdışı fallback (`offline.html`) sayfası sunar.
* **Telefona göre arayüz:** Menü ekranın altındadır, abonelikler tarihe göre gruplu kısa liste olarak görünür, sayı alanlarında sayı klavyesi açılır.
* Açık/koyu tema seçilmediyse cihazın ayarı izlenir.

### 15. 🔑 Giriş Güvenliği (`hesap-guvenligi.php`)
* **İki adımlı giriş:** Google Authenticator gibi uygulamalarla çalışır, 10 tek kullanımlık kurtarma kodu verir. **Yöneticiler için zorunludur**; `.env` içine `YONETICI_IKI_ADIM=false` yazılarak zorunluluk kaldırılabilir.
* **Parmak izi / Face ID (passkey):** Şifre ve kod yazmadan giriş. HTTPS gerekir; alan adı değişirse yeniden eklenmelidir.
* **Otomatik kilit:** Seçilen süre dokunulmazsa uygulama kilitlenir, yarım kalan form korunur.
* **Açık oturumlar:** Cihazlar listelenir, tek tek veya topluca uzaktan kapatılır.
* **Giriş geçmişi (`giris-gecmisi.php`):** Başarılı ve hatalı denemeler cihaz, IP ve zamanla 90 gün görünür.
* **E-posta uyarıları:** Yeni cihazdan girişte ve şifre, PIN, e-posta, iki adımlı giriş veya passkey değişince gönderilir. E-posta değişirse eski adrese de haber gider.

---

## 🛡️ Güvenlik ve Mimari

* **Zero-Dependency Altyapı:** Composer zorunluluğu yoktur; standart paylaşımlı hosting ve cPanel üzerinde tak-çalıştır çalışır.
* **SQL Injection Koruması:** Tüm sorgular PDO `prepare()` ve `execute()` ile parametrik bağlanır.
* **IDOR (Veri İzolasyonu):** Kullanıcılar sadece yetkili oldukları abonelikleri, mekanları ve kartları düzenleyebilir/görüntüleyebilir.
* **CSRF Token Kalkanı:** Tüm formlar ve AJAX uç noktaları kriptografik token ile korunur.
* **XSS & Katı CSP Politikası:** Çıktılar `htmlspecialchars` ile temizlenir; sayfalarda dinamik `nonce` tabanlı Content-Security-Policy (CSP) başlıkları uygulanır.
* **Brute-Force Koruması:** Giriş sayfasında 5 hatalı denemede IP 15 dakika, aynı hesaba 20 hatalı denemede hesap 5 dakika kilitlenir; Doğrulama kodunda 10 hatalı deneme kod girişini 30 dakika, Master PIN'de 5 hatalı deneme PIN'i 15 dakika kilitler.
* **Path Traversal Koruması:** Yüklenen belgeler web erişimine kapalıdır, yalnızca yetki kontrolü yapan `belge-indir.php` üzerinden `realpath()` doğrulaması ile indirilebilir.

---

## 🧩 Gereksinimler

* **PHP 7.3 – 8.5** (her sürüm otomatik test edilir)
* PHP eklentileri: `pdo_mysql`, `openssl`, `mbstring`, `fileinfo`
* MySQL veya MariaDB
* Apache/LiteSpeed (`.htaccess` için `AllowOverride All`) ya da `nginx.conf.example` kuralları eklenmiş Nginx

---

## 🚀 Kolay Kurulum (3 Adımda)

Sistemi paylaşımlı hosting (cPanel, Plesk), yerel sunucu (XAMPP, Laragon) veya VPS üzerinde 3 basit adımda kurabilirsiniz:

1. **Dosyaları Yükleyin:** Proje dosyalarını web sunucunuzun ana dizinine (`public_html/` veya `htdocs/`) yükleyin.
2. **Veritabanı Oluşturun:** Hosting panelinizden (cPanel -> MySQL Veritabanları) boş bir veritabanı ve kullanıcı oluşturup kullanıcıya tüm yetkileri verin.
3. **Kurulum Sihirbazını Çalıştırın (`install.php`):** Tarayıcınızdan kurulum sihirbazını açın:
   ```
   http://alanadiniz.com/install.php
   ```
   Formda veritabanı bilgilerinizi, dilediğiniz yönetici kullanıcı adı, güçlü parola, Master PIN ve SMTP bilgilerinizi girip **"Kurulumu Başlat"** butonuna tıklayın. Sihirbaz tüm tabloları, varsayılan kategorileri, şifreleme anahtarlarını ve `.env` yapılandırmasını otomatik oluşturacaktır.

> [!IMPORTANT]
> **🔒 Kritik Güvenlik Uyarısı:** Kurulum sihirbazı başarıyla tamamlandıktan sonra, sunucunuzdaki **`install.php`** dosyasını **mutlaka silin**. Sistem kurulu olduğu sürece `install.php` kendisini erişime kilitlese de, dosyanın sunucudan tamamen silinmesi en güvenli uygulamadır.

---

### 🔐 Kurulumdan sonra kontrol edin

* Tarayıcıda `https://alanadiniz.com/.env` ve `https://alanadiniz.com/logs/` adreslerini açın; **403 veya 404** görmelisiniz. İçerik görünüyorsa sunucunuz `.htaccess` okumuyordur. Nginx kullanıyorsanız `nginx.conf.example` içindeki kuralları ekleyin.
* Daha güvenlisi hassas verileri web kökünün dışında tutmaktır:
  * `.env` için sunucuda `ABONELIK_ENV_PATH=/home/kullanici/abonelik.env` ortam değişkenini tanımlayın. Komut satırından çalışan cron görevinde de aynı değişken bulunmalıdır.
  * Oturum ve loglar için `.env` içine `STORAGE_PATH="/home/kullanici/abonelik-veri"` yazın.

### ⬆️ Eski sürümden yükseltme

Önce veritabanını, `.env` dosyasını ve `uploads` klasörünü yedekleyin, sonra yeni dosyaları eskilerin üzerine yükleyin. Sunucudaki `.env`, `uploads`, `logs` ve `sessions` içeriğini silmeyin; kendinize göre düzenlediğiniz `.htaccess` dosyasının üzerine yazmayın ve `install.php` dosyasını silin. İlk istekte veritabanı güncellenir ve eksik koruma dosyaları oluşturulur.

* `.env` daha önce dışarıya açıktıysa veritabanı, SMTP ve cron şifrelerini değiştirin. `APP_SECRET_KEY` ile `MASTER_SALT` değerlerini değiştirmeyin; kayıtlı dijital şifreler açılamaz hale gelir.
* Yükseltmeden sonra yöneticiden iki adımlı girişi kurması istenir; telefonunuzda bir doğrulama uygulaması hazır olsun. Erişimi kaybederseniz [SECURITY.md](SECURITY.md) içindeki adımları izleyin.
* Saat dilimi varsayılan olarak `Europe/Istanbul` kabul edilir. Farklıysa `.env` içine `APP_TIMEZONE` ekleyin.

---

## ⏰ Otomatik E-Posta Cron Görevi Kurulumu

Her sabah saat 09:00'da vadesi yaklaşan faturaları, biten taahhütleri ve deneme sürümlerini tarayıp e-posta göndermesi için sunucunuza şu crontab satırını ekleyin:

### cPanel Üzerinden:
* **Dakika:** `0`
* **Saat:** `9`
* **Gün:** `*` | **Ay:** `*` | **Haftanın Günü:** `*`
* **Komut:**
  ```bash
  php /home/KULLANICI_ADINIZ/public_html/cron-mail.php >/dev/null 2>&1
  ```

Aylık özeti ayın 1'ini beklemeden denemek için: `php cron-mail.php --ozet`

### HTTP / Webhook Üzerinden:
Sunucunuzda crontab CLI desteği yoksa, harici bir cron servisi (cron-job.org vb.) ile tetikleyebilirsiniz:
```
GET https://alanadiniz.com/cron-mail.php?token=CRON_SECRET_DEGERINIZ
```
Servis özel başlık destekliyorsa anahtarı adres yerine `Authorization: Bearer CRON_SECRET_DEGERINIZ` başlığıyla gönderin; adresler sunucu loglarına yazılır.

---

## 📂 Dizin Yapısı

```
abonelik-takip/
├── assets/                 # Ortak JavaScript, SweetAlert2 ve karekod kütüphanesi
├── components/             # Ortak abonelik formu, grafikler ve ödeme satırları
├── icons/                  # PWA ve favicon uygulama ikonları
├── logs/                   # Sistem ve güvenlik logları (.htaccess ile korumalı)
├── PHPMailer/              # Gömülü PHPMailer v7 kütüphanesi
├── sessions/               # Güvenli PHP oturum dosyaları (.htaccess ile korumalı)
├── uploads/                # Yüklenen poliçe ve fatura belgeleri (.htaccess ile korumalı)
│   └── documents/
├── .env.example            # Çevre değişkenleri yapılandırma şablonu
├── .gitignore              # Hassas verileri koruyan Git kuralları
├── .htaccess               # Apache güvenlik ve yönlendirme kuralları
├── build-css.bat           # Tailwind CSS derleme betiği
├── .github/workflows/      # Her değişiklikte çalışan otomatik testler
├── CONTRIBUTING.md         # Katkıda bulunma ilkeleri ve PR rehberi
├── LICENSE                 # MIT Açık Kaynak Lisansı
├── README.md               # Detaylı sistem dokümantasyonu
├── SECURITY.md             # Güvenlik politikası ve açık bildirim yönergeleri
├── database.sql            # Temel şema; kalan tabloları migrations.php ilk istekte ekler
├── nginx.conf.example      # Nginx için eşdeğer erişim kuralları
├── guvenlik.php            # Güvenlik başlıkları (CSP), PHP uyumluluğu ve koruma dosyaları
├── giris-gecmisi.php       # Başarılı ve hatalı giriş denemeleri
├── hesap-guvenligi.php     # İki adımlı giriş, passkey, otomatik kilit ve açık oturumlar sayfası
├── kilit.php               # Hareketsizlik kilidi ekranı
├── kimlik.php              # Giriş güvenliği işlevleri (TOTP, WebAuthn, oturum ve cihaz kayıtları)
├── passkey.php             # Passkey kayıt ve giriş uçları
├── db.php                  # Veritabanı bağlantısı ve çekirdek fonksiyonlar
├── migrations.php          # Otomatik versiyon ve şema göç yöneticisi (v1..v27)
├── header.php              # Navigasyon, acil bildirimler ve CSP başlıkları
├── footer.php              # Sayfa altlığı ve ortak scriptler
├── sidebar.php             # Yönetim yan menüsü
├── index.php               # Özet sayfası, bütçe limiti ve dağılım
├── abonelikler.php         # Abonelik ve fatura listeleme / filtreleme
├── abonelik-ekle.php       # Yeni abonelik / fatura ekleme formu
├── abonelik-duzenle.php    # Abonelik güncelleme formu
├── abonelik-detay.php      # Abonelik detay sayfası ve Master PIN çözücü
├── odeme.php               # Ödeme kaydetme, vade hesaplama ve geri alma fonksiyonları
├── odeme-gecmisi.php       # Aylık ödeme geçmişi
├── raporlar.php            # Harcama raporları ve 12 aylık öngörü
├── fatura-takvimi.php      # İnteraktif aylık nakit akışı takvimi
├── kredi-kartlari.php      # Kredi kartları ve banka hesapları yönetimi
├── secim.php               # Mekan veya kart seçme ekranı
├── mekan-yonetimi.php      # Mekan yönetimi (Ekle / Düzenle / Sil)
├── kategoriler.php         # Kategori ve tür yönetimi (Admin)
├── admin.php               # Kullanıcı ve mekan yetkilendirme paneli (Admin)
├── profil.php              # Kullanıcı profili, bütçe limiti, parola ve Master PIN
├── bildirim-ayarlari.php   # Bildirim eşikleri ve SMTP ayarları
├── bildirim-gecmisi.php    # Gönderilen e-posta günlükleri
├── log-goruntule.php       # Sistem logları denetim ekranı (Admin)
├── cron-mail.php           # Otomatik e-posta bildirim motoru
├── ajax.php                # Güvenli merkezi AJAX işleyicisi
├── belge-indir.php         # Path-traversal ve yetki kontrollü belge indirme
├── excel-export.php        # Abonelik listesini Excel formatında dışa aktarma
├── tests/                  # Uçtan uca testler (canlı sunucuya yüklemeyin)
├── tailwind.config.js      # Tailwind CSS yapılandırması
├── sw.js                   # PWA Service Worker
├── manifest.json           # PWA Web Uygulama Manifesti
├── offline.html            # Çevrimdışı durum bilgilendirme sayfası
└── install.php             # Otomatik kurulum sihirbazı
```

---

## 📄 Lisans

Bu proje [MIT Lisansı](LICENSE) kapsamında lisanslanmıştır. Dilediğiniz gibi kullanabilir, değiştirebilir ve geliştirebilirsiniz.
