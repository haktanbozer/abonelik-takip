/** Passkey ile giriş/kayıt, iki adımlı giriş kurulumu */
(function () {
    'use strict';

    function coz(metin) {
        var ham = atob(metin.replace(/-/g, '+').replace(/_/g, '/'));
        return Uint8Array.from(ham, function (c) { return c.charCodeAt(0); });
    }
    function kodla(tampon) {
        return btoa(String.fromCharCode.apply(null, new Uint8Array(tampon))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function gonder(alanlar) {
        var form = new FormData();
        form.append('csrf_token', (document.querySelector('[name="csrf_token"]') || {}).value || document.querySelector('meta[name="csrf-token"]').content);
        Object.keys(alanlar).forEach(function (k) { form.append(k, alanlar[k]); });
        return fetch('passkey.php', { method: 'POST', body: form })
            .then(function (r) {
                return r.json().catch(function () { throw new Error('Sayfanın süresi dolmuş. Yenileyip tekrar deneyin.'); });
            })
            .then(function (v) {
                if (!v.success) throw new Error(v.message);
                return v;
            });
    }
    // Vazgeçme ve zaman aşımı aynı hatayla gelir
    function hataMetni(e) {
        if (e.name === 'NotAllowedError' || e.name === 'AbortError') return 'İşlem tamamlanmadı. Tekrar deneyebilirsiniz.';
        if (e.name === 'InvalidStateError') return 'Bu cihazda zaten kayıtlı bir passkey var.';
        if (e.name === 'SecurityError') return 'Passkey yalnızca HTTPS ile açılan sitede çalışır.';
        if (e.name === 'NotSupportedError') return 'Bu cihaz passkey desteklemiyor.';
        return e.message || 'İşlem tamamlanamadı.';
    }
    function calistir(dugme, hata, is) {
        hata.hidden = true;
        dugme.disabled = true;
        is().catch(function (e) {
            hata.textContent = hataMetni(e);
            hata.hidden = false;
            dugme.disabled = false;
        });
    }
    var destekli = !!(window.PublicKeyCredential && window.isSecureContext);

    // Kayıtlı passkey ile doğrular. islem: 'giris', 'kilit' veya 'kasa'
    function passkeyIste(islem, ek) {
        return gonder({ islem: islem + '_secenek' }).then(function (v) {
            v.secenek.challenge = coz(v.secenek.challenge);
            v.secenek.allowCredentials = v.secenek.allowCredentials.map(function (id) { return { type: 'public-key', id: coz(id) }; });
            return navigator.credentials.get({ publicKey: v.secenek });
        }).then(function (k) {
            var alanlar = {
                islem: islem, id: kodla(k.rawId), istemci: kodla(k.response.clientDataJSON),
                dogrulayici: kodla(k.response.authenticatorData), imza: kodla(k.response.signature),
                kullanici: k.response.userHandle ? kodla(k.response.userHandle) : ''
            };
            Object.keys(ek || {}).forEach(function (a) { alanlar[a] = ek[a]; });
            return gonder(alanlar);
        });
    }
    window.passkey = { destekli: destekli, iste: passkeyIste, hataMetni: hataMetni };

    // Kilit ekranı: sayfanın üzerindeki pencerede veya tek başına açılmış olabilir
    var kilit = document.getElementById('passkey-kilit');
    if (kilit && destekli) {
        kilit.hidden = false;
        kilit.addEventListener('click', function () {
            calistir(kilit, document.getElementById('passkey-hata'), function () {
                return passkeyIste('kilit').then(function () {
                    if (window.parent !== window) window.parent.postMessage('kilit-acildi', window.location.origin);
                    else window.location.replace(kilit.getAttribute('data-don'));
                });
            });
        });
    }

    var giris = document.getElementById('passkey-giris');
    if (giris && destekli) {
        giris.hidden = false;
        giris.addEventListener('click', function () {
            calistir(giris, document.getElementById('passkey-hata'), function () {
                var hatirla = document.querySelector('[name="remember_me"]');
                return passkeyIste('giris', hatirla && hatirla.checked ? { remember_me: '1' } : {}).then(function (v) { window.location.replace(v.adres); });
            });
        });
    }

    var kayit = document.getElementById('passkey-kayit');
    if (kayit) {
        if (!destekli) {
            document.getElementById('passkey-destek-yok').hidden = false;
            kayit.hidden = true;
        }
        kayit.addEventListener('submit', function (e) {
            e.preventDefault();
            calistir(kayit.querySelector('button'), document.getElementById('passkey-hata'), function () {
                return gonder({ islem: 'kayit_secenek', sifre: kayit.elements.sifre.value }).then(function (v) {
                    var s = v.secenek;
                    s.challenge = coz(s.challenge);
                    s.user.id = coz(s.user.id);
                    s.excludeCredentials = s.excludeCredentials.map(function (id) { return { type: 'public-key', id: coz(id) }; });
                    return navigator.credentials.create({ publicKey: s });
                }).then(function (k) {
                    var anahtar = k.response.getPublicKey && k.response.getPublicKey();
                    if (!anahtar) throw new Error('Tarayıcınız bu özellik için eski. Güncelleyip tekrar deneyin.');
                    return gonder({
                        islem: 'kayit', ad: kayit.elements.ad.value, id: kodla(k.rawId), istemci: kodla(k.response.clientDataJSON),
                        dogrulayici: kodla(k.response.getAuthenticatorData()), anahtar: kodla(anahtar)
                    });
                }).then(function () { window.location.href = 'hesap-guvenligi.php?msg=passkey'; });
            });
        });
    }

    var karekod = document.getElementById('karekod');
    if (karekod && window.qrcode) {
        var qr = window.qrcode(0, 'M');
        qr.addData(karekod.getAttribute('data-adres'));
        qr.make();
        karekod.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 20, scalable: true });
    }

    var kurtarma = document.getElementById('kurtarma-ac');
    if (kurtarma) {
        kurtarma.addEventListener('click', function () {
            var alan = document.getElementById('kod');
            alan.inputMode = 'text';
            alan.autocomplete = 'off';
            alan.value = '';
            document.getElementById('kod-aciklama').textContent = 'Kurulumda kaydettiğiniz kurtarma kodlarından birini girin. Örnek: ABCD-EFGH-JKLM';
            kurtarma.hidden = true;
            alan.focus();
        });
    }

    var indir = document.getElementById('kodlari-indir');
    if (indir) {
        indir.addEventListener('click', function () {
            var a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob([indir.getAttribute('data-kodlar')], { type: 'text/plain' }));
            a.download = 'abonelik-takip-kurtarma-kodlari.txt';
            a.click();
            URL.revokeObjectURL(a.href);
        });
    }
})();
