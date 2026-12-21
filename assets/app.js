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
        'toggleBudgetEdit'
    ];

    function temaliSwal(ayar) {
        var koyu = document.documentElement.classList.contains('dark');
        ayar.background = koyu ? '#0f172a' : '#ffffff';
        ayar.color = koyu ? '#f8fafc' : '#0f172a';
        return window.Swal.fire(ayar);
    }

    // Aboneliği ödendi olarak işaretler ve vadeyi bir sonraki döneme öteler
    window.odendiIsaretle = function (id, baslik) {
        temaliSwal({
            titleText: 'Ödendi Olarak İşaretle',
            text: '"' + baslik + '" için ödeme yapıldı olarak işaretlensin ve vade tarihi bir sonraki döneme ötelensin mi?',
            icon: 'question',
            showCancelButton: true,
            confirmButtonColor: '#10b981',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Evet, Ödendi',
            cancelButtonText: 'Vazgeç'
        }).then(function (sonuc) {
            if (!sonuc.isConfirmed) return;
            var form = new FormData();
            form.append('action', 'odendi_isaretle');
            form.append('subscription_id', id);
            form.append('csrf_token', document.querySelector('meta[name="csrf-token"]').content);
            fetch('ajax.php', { method: 'POST', body: form })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!data.success) {
                        temaliSwal({ icon: 'error', titleText: 'Hata', text: data.message || 'İşlem gerçekleştirilemedi.' });
                        return;
                    }
                    temaliSwal({ icon: 'success', titleText: 'Başarılı!', text: data.message, showConfirmButton: false, timer: 1500 })
                        .then(function () { window.location.reload(); });
                })
                .catch(function () {
                    temaliSwal({ icon: 'error', titleText: 'Hata', text: 'Sunucu ile bağlantı kurulamadı.' });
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
})();
