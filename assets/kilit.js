/** Hareketsizlik kilidi: süre dolunca sayfanın üzerine kilit penceresi açar; yarım kalan form silinmez. */
(function () {
    'use strict';
    var sure = Number(document.currentScript.getAttribute('data-dakika')) * 60000;
    var ANAHTAR = 'son-hareket', ACILDI = 'kilit-acildi';
    var perde = null, sonBildirim = Date.now(), sonYazim = 0;

    function oku() { return Number(localStorage.getItem(ANAHTAR)) || Date.now(); }
    function yaz() { sonYazim = Date.now(); localStorage.setItem(ANAHTAR, sonYazim); } // açık sekmeler ortak sayar

    function kilitle() {
        if (perde) return;
        document.dispatchEvent(new Event('uygulama-kilitlendi'));
        // Modal pencereler her şeyin üstünde kalır; kilidin altında açık kalmasın
        document.querySelectorAll('dialog[open]').forEach(function (d) { d.close(); });
        perde = document.createElement('iframe');
        perde.src = 'kilit.php?pencere=1&kilitle=1';
        perde.title = 'Uygulama kilitli';
        perde.className = 'fixed inset-0 w-full h-full border-0 bg-slate-50 dark:bg-slate-950';
        perde.style.zIndex = 2147483647;
        Array.prototype.forEach.call(document.body.children, function (e) { e.inert = true; });
        document.body.style.overflow = 'hidden';
        document.body.appendChild(perde);
        perde.focus();
    }
    function ac() {
        if (!perde) return;
        perde.remove();
        perde = null;
        Array.prototype.forEach.call(document.body.children, function (e) { e.inert = false; });
        document.body.style.overflow = '';
        sonBildirim = Date.now();
    }
    function denetle() {
        if (perde) return;
        var simdi = Date.now();
        if (simdi - oku() >= sure) return kilitle();
        // Sayfada gezinirken sunucudaki süre dolmasın
        if (oku() > sonBildirim && simdi - sonBildirim >= 55000) {
            sonBildirim = simdi;
            var form = new FormData();
            form.append('islem', 'canli');
            form.append('csrf_token', document.querySelector('meta[name="csrf-token"]').content);
            fetch('passkey.php', { method: 'POST', body: form }).then(function (r) {
                if (r.status === 423) kilitle();
            }).catch(function () {});
        }
    }
    function hareket() {
        // Süre dolduysa ilk dokunuş kilidi açık tutmasın
        if (!perde && Date.now() - sonYazim > 1000) {
            if (Date.now() - oku() >= sure) kilitle(); else yaz();
        }
    }

    yaz(); // sunucu sayfayı açtığına göre kilitli değil
    ['pointerdown', 'keydown', 'scroll', 'touchstart'].forEach(function (olay) {
        window.addEventListener(olay, hareket, { passive: true, capture: true });
    });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) denetle(); });
    window.addEventListener('pageshow', denetle);
    setInterval(denetle, 5000);
    window.addEventListener('message', function (e) {
        if (!perde || e.origin !== window.location.origin || e.source !== perde.contentWindow) return;
        if (e.data === 'kilit-acildi') {
            yaz();
            localStorage.setItem(ACILDI, Date.now());
            ac();
        } else if (e.data === 'giris-gerekli') {
            window.location.href = 'login.php';
        }
    });
    window.addEventListener('storage', function (e) { if (e.key === ACILDI) ac(); });
})();
