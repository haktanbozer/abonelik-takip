/** Abonelik ekleme/düzenleme formu (components/abonelik-formu.php) */
(function () {
    'use strict';

    var form = document.getElementById('abonelik_formu');
    var veri = JSON.parse(document.getElementById('abonelik_formu_verisi').textContent);
    var al = function (id) { return document.getElementById(id); };
    var goster = function (el, acik) { if (el) el.classList.toggle('hidden', !acik); };

    var kategori = al('category_id'), mekan = al('location_id'), tutar = al('price');
    var periyot = al('billing_cycle'), vade = al('next_payment_date');

    // Mekana göre daraltmak için tüm seçenekler baştan saklanır
    var gruplar = Array.prototype.slice.call(kategori.querySelectorAll('optgroup'));

    // "1.250,50", "1250.50" ve "1.250" biçimlerini okur (sunucudaki tutarOku ile aynı kural)
    function sayi(metin) {
        metin = String(metin || '').replace(/\s/g, '');
        if (metin.indexOf(',') !== -1) metin = metin.replace(/\./g, '').replace(',', '.');
        else if (/^[1-9]\d{0,2}(\.\d{3})+$/.test(metin)) metin = metin.replace(/\./g, '');
        return /^\d+(\.\d+)?$/.test(metin) ? parseFloat(metin) : 0;
    }
    function yaz(alan, deger) { alan.value = deger.toFixed(2).replace('.', ','); }

    function secili() { return kategori.options[kategori.selectedIndex]; }
    function tur() {
        var s = secili();
        return s && s.parentNode.tagName === 'OPTGROUP' ? s.parentNode.getAttribute('data-tur') : '';
    }

    function kategorileriSuz() {
        var izinli = mekan.value ? veri.mekanTurleri[mekan.value] : null;
        var onceki = kategori.value;
        gruplar.forEach(function (g) {
            var uygun = !izinli || izinli.indexOf(g.getAttribute('data-tur')) !== -1
                || !!(onceki && g.querySelector('option[value="' + onceki + '"]')); // seçilmiş kategori kaybolmaz
            if (uygun) kategori.appendChild(g); else g.remove();
        });
        kategori.value = onceki;
        var daraldi = kategori.querySelectorAll('optgroup').length < gruplar.length;
        goster(al('kategori_mekan_notu'), daraldi);
        if (daraldi) al('kategori_mekan_adi').textContent = mekan.options[mekan.selectedIndex].text;
    }

    function etiket(id, metin) { var e = al(id + '_etiket'); if (e) e.textContent = metin; }

    function guncelle() {
        var t = tur();
        // Gizli bölümler gönderilmez ve doğrulamaya takılmaz
        form.querySelectorAll('[data-bolum]').forEach(function (b) {
            var acik = b.getAttribute('data-bolum') === t;
            goster(b, acik);
            b.disabled = !acik;
        });

        goster(al('deneme_kutusu'), t === 'digital');
        if (t !== 'digital') al('is_trial').checked = false;
        goster(al('deneme_tarihi'), al('is_trial').checked);
        al('trial_end_date').required = al('is_trial').checked;

        var aidat = t === 'utility' && /aidat/i.test(secili().getAttribute('data-slug') + secili().text);
        etiket('company_name', aidat ? 'Apartman veya site adı' : 'Kurum adı');
        etiket('subscriber_no', aidat ? 'Daire no' : 'Abone veya sözleşme no');
        ['meter_no', 'installation_no', 'billing_cut_day'].forEach(function (a) { goster(al(a + '_kutu'), !aidat); });

        var taksitli = t === 'insurance' && al('ins_payment_type').value === 'installment';
        goster(al('taksit_alanlari'), taksitli);
        etiket('price', t === 'insurance' ? 'Toplam prim *' : 'Tutar *');
        goster(al('billing_cycle_kutu'), !taksitli); // taksitli poliçe her ay ödenir
        var ad = taksitli ? 'Sonraki taksit tarihi' : 'Sonraki ödeme tarihi';
        etiket('next_payment_date', ad + (vade.required ? ' *' : ''));

        goster(al('device_rental_fee_kutu'), al('service_type').value !== 'mobile');
    }

    function taksitHesapla() {
        var adet = parseInt(al('ins_installment_count').value, 10) || 0;
        if (sayi(tutar.value) > 0 && adet > 0) yaz(al('ins_installment_amount'), sayi(tutar.value) / adet);
    }

    function aracGuncelle() {
        var acik = al('is_auto_pay').checked;
        goster(al('otomatik_alanlari'), acik);
        form.querySelectorAll('[data-arac]').forEach(function (k) {
            var bu = acik && k.getAttribute('data-arac') === al('auto_pay_type').value;
            goster(k, bu);
            if (!bu) k.querySelector('select').value = '';
        });
    }

    // Bilinen bir servis yazılınca yalnızca boş alanlar doldurulur
    var otomatikKategori = '';
    al('title').addEventListener('input', function () {
        var aranan = this.value.trim().toLocaleLowerCase('tr');
        var ad = Object.keys(veri.servisler).filter(function (s) { return s.toLocaleLowerCase('tr') === aranan; })[0];
        if (!ad) return;
        var s = veri.servisler[ad];
        if (s.kategori && (!kategori.value || kategori.value === otomatikKategori) && kategori.querySelector('option[value="' + s.kategori + '"]')) {
            kategori.value = otomatikKategori = s.kategori;
            // Fatura ve kaskoda dönem ve bölümler türe göre değişir
            kategori.dispatchEvent(new Event('change'));
        }
        if (s.adres && !al('website_url').value) al('website_url').value = s.adres;
    });

    kategori.addEventListener('change', function () {
        if (!veri.duzenle && periyot.value === 'monthly' && tur() === 'insurance') periyot.value = 'annual';
        else if (!veri.duzenle && periyot.value === 'annual' && tur() !== 'insurance' && !periyotSecildi) periyot.value = 'monthly';
        guncelle();
    });
    var periyotSecildi = false;
    periyot.addEventListener('change', function () { periyotSecildi = true; });

    mekan.addEventListener('change', kategorileriSuz);
    al('tum_kategoriler').addEventListener('click', function () {
        mekan.value = '';
        kategorileriSuz();
        kategori.focus();
    });

    ['is_trial', 'service_type', 'ins_payment_type'].forEach(function (id) { al(id).addEventListener('change', guncelle); });
    al('is_auto_pay').addEventListener('change', aracGuncelle);
    al('auto_pay_type').addEventListener('change', aracGuncelle);

    al('ins_payment_type').addEventListener('change', function () {
        if (this.value === 'installment' && !al('ins_installment_amount').value) taksitHesapla();
    });
    al('ins_installment_count').addEventListener('input', taksitHesapla);
    tutar.addEventListener('change', function () {
        if (tur() === 'insurance' && al('ins_payment_type').value === 'installment') taksitHesapla();
    });

    // Kapalı bölümde hatalı alan varsa tarayıcı uyarıyı gösteremez; bölümü aç
    form.addEventListener('invalid', function (e) {
        var d = e.target.closest('details');
        if (d) d.open = true;
    }, true);

    // Çift tıklamayla iki kayıt oluşmasın
    var gonderiliyor = false;
    form.addEventListener('submit', function (e) {
        if (gonderiliyor) e.preventDefault();
        gonderiliyor = true;
    });
    window.addEventListener('pageshow', function () { gonderiliyor = false; });

    // Başka sekmede eklenen kart/hesabı listeye alır
    window.kartListesiniYenile = function (tip) {
        fetch('kredi-kartlari.php?format=json')
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.status !== 'success') throw new Error();
                var kart = tip === 'card';
                var liste = al(kart ? 'credit_card_id' : 'payment_method_id');
                (kart ? d.cards : d.accounts).forEach(function (a) {
                    if (liste.querySelector('option[value="' + a.id + '"]')) return;
                    var ad = kart ? a.bank_name + ' - ' + a.card_name : a.title + (a.bank_name ? ' (' + a.bank_name + ')' : '');
                    liste.appendChild(new Option(ad + (kart && a.card_last_4 ? ' (•••• ' + a.card_last_4 + ')' : ''), a.id));
                });
                window.toastBildirim('Ödeme araçları güncellendi');
            })
            .catch(function () { window.toastBildirim('Liste alınamadı', 'error'); });
    };

    kategorileriSuz();
    guncelle();
    aracGuncelle();
})();
