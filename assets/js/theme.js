// Terapkan tema tersimpan sebelum halaman tampil agar tidak berkedip.
// Dimuat di <head> sebagai berkas terpisah karena Content-Security-Policy tidak mengizinkan skrip inline.
(function () {
    try {
        var t = localStorage.getItem('fg-theme');
        if (!t) t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', t);
    } catch (e) { document.documentElement.setAttribute('data-theme', 'light'); }
})();
