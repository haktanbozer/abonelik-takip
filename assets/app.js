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
        'toggleBudgetEdit', 'odemeEkle', 'odemeDuzenle', 'odemeSil', 'odemeOrtakDurum'
    ];

    function temaliSwal(ayar) {
        var koyu = document.documentElement.classList.contains('dark');
        ayar.background = koyu ? '#0f172a' : '#ffffff';
        ayar.color = koyu ? '#f8fafc' : '#0f172a';
        return window.Swal.fire(ayar);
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
            confirmButtonColor: '#047857',
            cancelButtonColor: '#64748b',
            confirmButtonText: ayar.dugme,
            cancelButtonText: 'Vazgeç',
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
                        confirmButtonText: 'Tamam', confirmButtonColor: '#047857',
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
        temaliSwal({
            icon: 'warning', titleText: 'Ödeme kaydı silinsin mi?',
            text: 'Bu, aboneliğin son ödemesiyse vade tarihi de önceki haline döner. Ekli dekont silinir.',
            showCancelButton: true, confirmButtonText: 'Sil', cancelButtonText: 'Vazgeç',
            confirmButtonColor: '#be123c', cancelButtonColor: '#64748b'
        }).then(function (s) {
            if (s.isConfirmed) ajaxGonder('odeme_sil', { payment_id: odemeId }).then(sonucGoster);
        });
    };

    window.odemeOrtakDurum = function (payId, durum) {
        ajaxGonder('odeme_ortak_durum', { payment_share_id: payId, status: durum }).then(function (data) {
            if (data.success) yenile(); else hataGoster(data.message);
        });
    };

    window.silOnay = function (id, baslik) {
        temaliSwal({
            icon: 'warning', titleText: 'Abonelik silinsin mi?',
            text: '"' + baslik + '" silinecek. Bu işlem geri alınamaz; ödemeleri geçmişte kalır.',
            showCancelButton: true, confirmButtonText: 'Sil', cancelButtonText: 'Vazgeç',
            confirmButtonColor: '#be123c', cancelButtonColor: '#64748b'
        }).then(function (s) {
            if (!s.isConfirmed) return;
            ajaxGonder('sil_abonelik', { id: id }).then(function (data) {
                if (!data.success) return hataGoster(data.message);
                if (document.querySelector('[data-silince-git]')) window.location.replace('abonelikler.php'); else yenile();
            });
        });
    };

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
            navigator.clipboard.writeText(el.getAttribute('data-kopyala')).then(function () {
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
        var soru = e.target.getAttribute('data-onay');
        if (soru && !window.confirm(soru)) {
            e.preventDefault();
        } else if (e.target.hasAttribute('data-butce-formu')) {
            window.saveBudgetAjax(e);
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
