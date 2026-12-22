/** Açık/koyu tema: üye seçtiyse seçimi, seçmediyse telefonun ayarı geçerlidir. Sayfa çizilmeden önce çalışır. */
(function () {
    'use strict';
    var kok = document.documentElement;
    var cihaz = window.matchMedia('(prefers-color-scheme: dark)');

    function uygula() {
        var secim = null;
        try { secim = localStorage.getItem('color-theme'); } catch (e) { /* depolama kapalı */ }
        kok.classList.toggle('dark', secim ? secim === 'dark' : cihaz.matches);
    }
    uygula();
    if (cihaz.addEventListener) cihaz.addEventListener('change', uygula);
    window.addEventListener('storage', function (e) { if (e.key === 'color-theme') uygula(); });

    document.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('[data-tema]')) return;
        try { localStorage.setItem('color-theme', kok.classList.contains('dark') ? 'light' : 'dark'); } catch (h) { /* depolama kapalı */ }
        uygula();
    });
})();
