/**
 * Ortak arayüz olayları. CSP satır içi onclick/onsubmit kullanımını engellediği için
 * düğmeler data-* öznitelikleriyle tanımlanır (PHP tarafı: jsIslem()).
 */
(function () {
    'use strict';

    // Yalnızca bu listedeki sayfa fonksiyonları data-islem ile çağrılabilir
    var IZINLI = [
        'normalAboneligeCevir', 'abonelikIptalEt', 'odendiIsaretle', 'tarifeyeUyarla', 'gizleSifre',
        'ortakEkleModal', 'toggleSharePaid', 'silShare', 'kartListesiniYenile', 'silOnay', 'hapTiklandi',
        'toggleBudgetEdit', 'odemeEkle', 'odemeDuzenle', 'odemeSil', 'odemeOrtakDurum', 'sifreyiAc'
    ];

    // Düğme renkleri: mavi olağan işlem, yeşil ödeme, kırmızı geri alınamayan işlem
    var MAVI = '#1d4ed8', YESIL = '#047857', KIRMIZI = '#be123c';

    function temaliSwal(ayar) {
        var koyu = document.documentElement.classList.contains('dark');
        return window.Swal.fire(Object.assign({
            background: koyu ? '#0f172a' : '#ffffff',
            color: koyu ? '#f8fafc' : '#0f172a',
            confirmButtonColor: MAVI,
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Tamam',
            cancelButtonText: 'Vazgeç'
        }, ayar));
    }

    function ajaxGonder(islem, alanlar) {
        var form = new FormData();
        form.append('action', islem);
        form.append('csrf_token', document.querySelector('meta[name="csrf-token"]').content);
        Object.keys(alanlar).forEach(function (k) {
            if (alanlar[k] !== null && alanlar[k] !== undefined) form.append(k, alanlar[k]);
        });
        return fetch('ajax.php', { method: 'POST', body: form })
            .then(function (r) { return r.json(); })
            .catch(function () { return { success: false, message: 'Sunucu ile bağlantı kurulamadı.' }; });
    }

    function hataGoster(mesaj) {
        return temaliSwal({ icon: 'error', titleText: 'Hata', text: mesaj || 'İşlem gerçekleştirilemedi.' });
    }

    function yenile() { window.location.reload(); }

    // Sonucu gösterip sayfayı yeniler
    function sonucGoster(data) {
        if (!data.success) return hataGoster(data.message);
        return temaliSwal({ icon: 'success', titleText: 'Başarılı!', text: data.message, showConfirmButton: false, timer: 1500 }).then(yenile);
    }

    // Onay sorar; onaylanırsa isteği gönderip sonucu gösterir
    function sorVeGonder(ayar, islem, alanlar) {
        return temaliSwal({
            icon: ayar.tehlikeli ? 'warning' : 'question', titleText: ayar.baslik, text: ayar.metin,
            showCancelButton: true, confirmButtonText: ayar.dugme, confirmButtonColor: ayar.tehlikeli ? KIRMIZI : MAVI
        }).then(function (s) {
            if (s.isConfirmed) return ajaxGonder(islem, alanlar).then(ayar.sonra || sonucGoster);
        });
    }

    function bugun() {
        var t = new Date();
        return new Date(t.getTime() - t.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    }

    // Tutar, tarih ve isteğe bağlı dekont soran pencere; vazgeçilirse null döner
    function odemePenceresi(ayar) {
        var alan = 'w-full p-3 mt-1 bg-white dark:bg-slate-950 border border-slate-300 dark:border-slate-700 rounded-xl text-base font-normal text-slate-900 dark:text-white';
        return temaliSwal({
            titleText: ayar.baslik,
            html: '<p id="odeme_aciklama" class="text-sm mb-3"></p>'
                + '<div class="space-y-3 text-left text-sm">'
                + '<label class="block font-bold">Ödenen tutar (<span id="odeme_birim"></span>)<input id="odeme_tutar" type="number" inputmode="decimal" step="0.01" min="0" class="' + alan + '"></label>'
                + '<label class="block font-bold">Ödeme tarihi<input id="odeme_tarih" type="date" class="' + alan + '"></label>'
                + (ayar.dekont ? '<label class="block font-bold">Dekont (isteğe bağlı)<input id="odeme_dekont" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="' + alan + '"></label>' : '')
                + '</div>',
            showCancelButton: true,
            confirmButtonColor: YESIL,
            confirmButtonText: ayar.dugme,
            didOpen: function () {
                document.getElementById('odeme_aciklama').textContent = ayar.aciklama || '';
                document.getElementById('odeme_birim').textContent = ayar.birim === 'TRY' ? 'TL' : ayar.birim;
                document.getElementById('odeme_tutar').value = Number(ayar.tutar).toFixed(2);
                var tarih = document.getElementById('odeme_tarih');
                tarih.max = bugun();
                tarih.value = ayar.tarih || bugun();
            },
            preConfirm: function () {
                var tutar = document.getElementById('odeme_tutar').value;
                var tarih = document.getElementById('odeme_tarih').value;
                var dekont = document.getElementById('odeme_dekont');
                if (tutar === '' || Number(tutar) < 0) {
                    window.Swal.showValidationMessage('Geçerli bir tutar girin');
                    return false;
                }
                if (!tarih || tarih > bugun()) {
                    window.Swal.showValidationMessage('Ödeme tarihi bugün veya daha önce olmalı');
                    return false;
                }
                return { amount: tutar, paid_at: tarih, receipt: dekont && dekont.files[0] ? dekont.files[0] : null };
            }
        }).then(function (s) { return s.isConfirmed ? s.value : null; });
    }

    // Ödemeyi kaydeder ve vadeyi bir sonraki döneme öteler
    window.odendiIsaretle = function (id) {
        ajaxGonder('odeme_bilgisi', { subscription_id: id }).then(function (b) {
            if (!b.success) return hataGoster(b.message);
            return odemePenceresi({
                baslik: b.title, aciklama: b.due_date ? 'Vadesi: ' + b.due_date_formatted : '', dugme: 'Ödendi',
                tutar: b.amount, birim: b.currency, dekont: true
            }).then(function (deger) {
                if (!deger) return;
                deger.subscription_id = id;
                deger.due_date = b.due_date || '';
                return ajaxGonder('odendi_isaretle', deger).then(function (data) {
                    if (!data.success) return hataGoster(data.message);
                    return temaliSwal({
                        icon: 'success', titleText: 'Ödeme kaydedildi', text: data.message,
                        showDenyButton: true, denyButtonText: 'Geri al', denyButtonColor: '#64748b',
                        timer: 8000, timerProgressBar: true
                    }).then(function (s) {
                        if (!s.isDenied) return yenile();
                        return ajaxGonder('odeme_sil', { payment_id: data.payment_id }).then(sonucGoster);
                    });
                });
            });
        });
    };

    // Uygulamadan önce yapılmış bir ödemeyi ekler; vade değişmez
    window.odemeEkle = function (id) {
        ajaxGonder('odeme_bilgisi', { subscription_id: id }).then(function (b) {
            if (!b.success) return hataGoster(b.message);
            return odemePenceresi({
                baslik: 'Geçmiş ödeme ekle', aciklama: 'Sonraki vade tarihi değişmez.', dugme: 'Ekle',
                tutar: b.amount, birim: b.currency, dekont: true
            }).then(function (deger) {
                if (!deger) return;
                deger.subscription_id = id;
                return ajaxGonder('odeme_ekle', deger).then(sonucGoster);
            });
        });
    };

    window.odemeDuzenle = function (odemeId, tutar, tarih, birim) {
        odemePenceresi({ baslik: 'Ödemeyi düzelt', dugme: 'Kaydet', tutar: tutar, tarih: tarih, birim: birim }).then(function (deger) {
            if (!deger) return;
            deger.payment_id = odemeId;
            return ajaxGonder('odeme_duzenle', deger).then(sonucGoster);
        });
    };

    window.odemeSil = function (odemeId) {
        sorVeGonder({
            baslik: 'Ödeme kaydı silinsin mi?', dugme: 'Sil', tehlikeli: true,
            metin: 'Bu, aboneliğin son ödemesiyse vade tarihi de önceki haline döner. Ekli dekont silinir.'
        }, 'odeme_sil', { payment_id: odemeId });
    };

    window.odemeOrtakDurum = function (payId, durum) {
        ajaxGonder('odeme_ortak_durum', { payment_share_id: payId, status: durum }).then(function (data) {
            if (data.success) yenile(); else hataGoster(data.message);
        });
    };

    window.silOnay = function (id, baslik) {
        sorVeGonder({
            baslik: 'Abonelik silinsin mi?', dugme: 'Sil', tehlikeli: true,
            metin: '"' + baslik + '" silinecek. Bu işlem geri alınamaz; ödemeleri geçmişte kalır.',
            sonra: function (data) {
                if (!data.success) return hataGoster(data.message);
                if (document.querySelector('[data-silince-git]')) window.location.replace('abonelikler.php'); else yenile();
            }
        }, 'sil_abonelik', { id: id });
    };

    window.normalAboneligeCevir = function (id, baslik) {
        sorVeGonder({
            baslik: 'Normal aboneliğe çevrilsin mi?', dugme: 'Çevir',
            metin: '"' + baslik + '" artık deneme değil, ücretli abonelik olarak takip edilecek.'
        }, 'trial_to_normal', { subscription_id: id });
    };

    window.tarifeyeUyarla = function (id, baslik, tutar) {
        sorVeGonder({
            baslik: 'Fiyat güncellensin mi?', dugme: 'Güncelle',
            metin: '"' + baslik + '" için taahhüt bitti. Yeni fiyat ' + tutar + ' olarak kaydedilecek.'
        }, 'apply_post_commitment_price', { subscription_id: id });
    };

    window.abonelikIptalEt = function (id, baslik) {
        sorVeGonder({
            baslik: 'Abonelik iptal edildi mi?', dugme: 'İptal edildi', tehlikeli: true,
            metin: '"' + baslik + '" iptal edildi olarak işaretlenecek. Hizmeti sağlayıcıdan ayrıca iptal etmeniz gerekir.'
        }, 'durum_degistir', { subscription_id: id, status: 'canceled' });
    };

    // Takvimde bir ödemeye dokununca
    window.hapTiklandi = function (id, baslik, tutar, tur) {
        temaliSwal({
            titleText: baslik, text: tutar + ' • ' + tur,
            showCancelButton: true, showDenyButton: true, reverseButtons: false,
            confirmButtonText: 'Ödendi', confirmButtonColor: YESIL,
            denyButtonText: 'Ayrıntıyı aç', denyButtonColor: MAVI
        }).then(function (s) {
            if (s.isConfirmed) window.odendiIsaretle(id);
            else if (s.isDenied) window.location.href = 'abonelik-detay.php?id=' + id;
        });
    };

    // --- Ortak masraf ---
    window.ortakEkleModal = function (id, uyeler) {
        var alan = 'w-full p-3 mt-1 bg-white dark:bg-slate-950 border border-slate-300 dark:border-slate-700 rounded-xl text-base font-normal text-slate-900 dark:text-white';
        temaliSwal({
            titleText: 'Ortak ekle',
            html: '<div class="space-y-3 text-left text-sm">'
                + '<label class="block font-bold">Kişi adı<input id="ortak_ad" type="text" maxlength="100" class="' + alan + '"></label>'
                + '<label class="block font-bold">Site üyesi (isteğe bağlı)<select id="ortak_uye" class="' + alan + '"><option value="">Üye değil</option></select></label>'
                + '<p class="text-xs">Seçilen üye bu aboneliğin ayrıntılarını ve ekli belgesini görebilir.</p>'
                + '<label class="block font-bold">Payı (TL)<input id="ortak_tutar" type="text" inputmode="decimal" class="' + alan + '"></label></div>',
            showCancelButton: true, confirmButtonText: 'Ekle',
            didOpen: function () {
                var liste = document.getElementById('ortak_uye');
                uyeler.forEach(function (u) { liste.add(new Option(u[1], u[0])); });
                liste.addEventListener('change', function () {
                    var ad = document.getElementById('ortak_ad');
                    if (liste.value && !ad.value) ad.value = liste.options[liste.selectedIndex].text;
                });
            },
            preConfirm: function () {
                var ad = document.getElementById('ortak_ad').value.trim(), tutar = document.getElementById('ortak_tutar').value.trim();
                if (!ad || !tutar) {
                    window.Swal.showValidationMessage('Kişi adını ve payını girin');
                    return false;
                }
                return { subscription_id: id, name: ad, amount: tutar, user_id: document.getElementById('ortak_uye').value };
            }
        }).then(function (s) {
            if (s.isConfirmed) ajaxGonder('ortak_ekle', s.value).then(yenileVeyaHata);
        });
    };

    function yenileVeyaHata(data) { if (data.success) yenile(); else hataGoster(data.message); }

    window.toggleSharePaid = function (payId, durum) {
        ajaxGonder('ortak_durum', { share_id: payId, status: durum }).then(yenileVeyaHata);
    };

    window.silShare = function (payId) {
        sorVeGonder({ baslik: 'Ortak silinsin mi?', metin: 'Geçmiş ödemelerdeki payı silinmez.', dugme: 'Sil', tehlikeli: true, sonra: yenileVeyaHata },
            'ortak_sil', { share_id: payId });
    };

    // --- Kayıtlı abonelik şifresi (abonelik ayrıntısı) ---
    var sifreMetni = '';

    function sifreGoster(sifre) {
        sifreMetni = sifre;
        document.getElementById('password_display').textContent = sifre;
        document.getElementById('password_display').classList.remove('tracking-widest');
        document.getElementById('show_password_btn').classList.add('hidden');
        document.getElementById('hide_password_btn').classList.remove('hidden');
        document.getElementById('copy_password_btn').classList.remove('hidden');
    }

    window.gizleSifre = function () {
        sifreMetni = '';
        var alan = document.getElementById('password_display');
        if (!alan) return;
        alan.textContent = '••••••••••••';
        alan.classList.add('tracking-widest');
        document.getElementById('show_password_btn').classList.remove('hidden');
        document.getElementById('hide_password_btn').classList.add('hidden');
        document.getElementById('copy_password_btn').classList.add('hidden');
    };
    document.addEventListener('uygulama-kilitlendi', window.gizleSifre);

    window.sifreyiAc = function (id, pin) {
        var dugme = document.getElementById('show_password_btn');
        dugme.disabled = true;
        ajaxGonder('sifre_getir', { id: id, pin: pin }).then(function (data) {
            dugme.disabled = false;
            if (data.success) return sifreGoster(data.password);
            if (!data.require_pin) {
                return hataGoster(data.message).then(function () { if (data.cikis) window.location.href = 'login.php'; });
            }
            var ad = data.has_pin ? 'Master PIN' : 'Giriş şifreniz';
            return temaliSwal({
                titleText: 'Şifreyi göster', text: data.has_pin ? 'Master PIN kodunuzu girin.' : 'Master PIN tanımlı değil. Giriş şifrenizi girin.',
                input: 'password', inputAttributes: { maxlength: 100, autocomplete: 'off', placeholder: ad, 'aria-label': ad },
                showCancelButton: true, confirmButtonText: 'Göster',
                showDenyButton: !!(data.has_passkey && window.passkey && window.passkey.destekli),
                denyButtonText: 'Parmak izi / Face ID', denyButtonColor: MAVI
            }).then(function (s) {
                if (s.isDenied) {
                    return window.passkey.iste('kasa').then(function () { window.sifreyiAc(id); }, function (e) { hataGoster(window.passkey.hataMetni(e)); });
                }
                if (s.isConfirmed && s.value) window.sifreyiAc(id, s.value);
            });
        });
    };

    // --- Aylık bütçe ---
    window.toggleBudgetEdit = function () {
        document.getElementById('budget-edit-box').classList.toggle('hidden');
        var alan = document.getElementById('input_monthly_budget');
        if (alan.offsetParent) alan.select();
    };

    function butceKaydet(form) {
        var dugme = form.querySelector('[type="submit"]');
        dugme.disabled = true;
        ajaxGonder('butce_guncelle', { monthly_budget: form.elements.monthly_budget.value }).then(function (data) {
            dugme.disabled = false;
            sonucGoster(data);
        });
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest) return;
        var el = e.target.closest('[data-islem], [data-kopyala], [data-yenile], [data-deger-hedef]');
        if (!el) return;

        if (el.hasAttribute('data-yenile')) {
            window.location.reload();
        } else if (el.hasAttribute('data-kopyala')) {
            var mesaj = el.getAttribute('data-kopya-mesaj') || 'Kopyalandı';
            if (!navigator.clipboard) {
                window.toastBildirim('Kopyalama yalnızca HTTPS bağlantısında çalışır', 'error');
                return;
            }
            navigator.clipboard.writeText(el.id === 'copy_password_btn' ? sifreMetni : el.getAttribute('data-kopyala')).then(function () {
                window.toastBildirim(mesaj);
            });
        } else if (el.hasAttribute('data-deger-hedef')) {
            var hedef = document.getElementById(el.getAttribute('data-deger-hedef'));
            if (hedef) hedef.value = el.getAttribute('data-deger');
        } else {
            var ad = el.getAttribute('data-islem');
            if (IZINLI.indexOf(ad) !== -1 && typeof window[ad] === 'function') {
                window[ad].apply(null, JSON.parse(el.getAttribute('data-parametre') || '[]'));
            }
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target, soru = form.getAttribute('data-onay');
        if (soru) {
            e.preventDefault();
            var gonderen = e.submitter;
            temaliSwal({
                icon: 'warning', titleText: 'Emin misiniz?', text: soru,
                showCancelButton: true, confirmButtonText: form.getAttribute('data-onay-dugme') || 'Sil', confirmButtonColor: KIRMIZI
            }).then(function (s) {
                if (!s.isConfirmed) return;
                if (gonderen && gonderen.name) {
                    // form.submit() basılan düğmenin adını göndermez
                    var alan = document.createElement('input');
                    alan.type = 'hidden';
                    alan.name = gonderen.name;
                    alan.value = gonderen.value;
                    form.appendChild(alan);
                }
                form.submit();
            });
        } else if (form.hasAttribute('data-butce-formu')) {
            e.preventDefault();
            butceKaydet(form);
        }
    });

    document.addEventListener('change', function (e) {
        if (e.target.hasAttribute('data-otomatik-gonder')) {
            e.target.form.submit();
        } else if (e.target.hasAttribute('data-kart-turu')) {
            window.toggleCardInputs(e.target.value);
        }
    });

    // Grafik ipuçları: data-ipucu = {baslik, satirlar: [[renk sınıfı, ad, değer], ...]}
    var ipucu = null;
    function ipucuGoster(el) {
        var veri = JSON.parse(el.getAttribute('data-ipucu'));
        if (!ipucu) {
            ipucu = document.createElement('div');
            ipucu.setAttribute('role', 'tooltip');
            ipucu.className = 'fixed z-50 pointer-events-none px-3 py-2 rounded-xl text-xs shadow-lg bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300';
            document.body.appendChild(ipucu);
        }
        ipucu.textContent = '';
        var baslik = document.createElement('div');
        baslik.textContent = veri.baslik;
        ipucu.appendChild(baslik);
        veri.satirlar.forEach(function (s) {
            var satir = document.createElement('div');
            satir.className = 'flex items-center gap-2 mt-1';
            var renk = document.createElement('span');
            renk.className = 'inline-block w-3 h-0.5 ' + s[0];
            var deger = document.createElement('b');
            deger.className = 'text-slate-900 dark:text-white';
            deger.textContent = s[2];
            var ad = document.createElement('span');
            ad.textContent = s[1];
            satir.append(renk, deger, ad);
            ipucu.appendChild(satir);
        });
        ipucu.style.display = 'block';
        var k = el.getBoundingClientRect(), g = ipucu.offsetWidth, y = ipucu.offsetHeight;
        ipucu.style.left = Math.max(8, Math.min(window.innerWidth - g - 8, k.left + k.width / 2 - g / 2)) + 'px';
        ipucu.style.top = Math.max(8, k.top - y - 6) + 'px';
    }
    function ipucuGizle() { if (ipucu) ipucu.style.display = 'none'; }
    ['pointerover', 'focusin'].forEach(function (olay) {
        document.addEventListener(olay, function (e) {
            var el = e.target.closest && e.target.closest('[data-ipucu]');
            if (el) ipucuGoster(el); else ipucuGizle();
        });
    });
    document.addEventListener('focusout', ipucuGizle);
    window.addEventListener('scroll', ipucuGizle, { passive: true });
})();
