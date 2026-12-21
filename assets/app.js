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
