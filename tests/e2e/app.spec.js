// Tes antarmuka FamiliaGraph: alur utama dari pemasangan sampai pengelolaan akun, di browser sungguhan.
// Tes berjalan BERURUTAN dalam satu sesi browser dan membutuhkan database kosong (lihat tests/e2e/README.md).
const { test, expect } = require('@playwright/test');

const ADMIN = { user: 'admin', pass: 'Uji-Admin-2026', passBaru: 'Uji-Admin-2027' };
const KEDUA = { user: 'kedua', pass: 'Uji-Kedua-2026', passBaru: 'Uji-Kedua-2027' };

test.describe.configure({ mode: 'serial' });

/** @type {import('@playwright/test').Page} */
let page;
let context;
const masalah = []; // galat JavaScript & pelanggaran Content-Security-Policy dari semua halaman

function pantau(p, label) {
    p.on('pageerror', (err) => masalah.push(`[${label}] galat JS: ${err.message}`));
    p.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        // Penolakan yang memang diuji (sandi salah, sesi berakhir, validasi) dicatat Chrome sebagai "Failed to load resource"
        if (/Failed to load resource: the server responded with a status of (401|403|409|422|429)/.test(msg.text())) return;
        masalah.push(`[${label}] console: ${msg.text()}`);
    });
}

/** Pindah halaman di dalam aplikasi (rute berbasis #hash). */
async function buka(p, hash) {
    await p.evaluate((h) => { location.hash = h; }, hash);
}

async function masuk(p, user, pass) {
    await p.locator('header .guest-only[data-action="open-login"]').click();
    await expect(p.locator('#modal-login')).toHaveClass(/open/);
    await p.fill('#l-user', user);
    await p.fill('#l-pass', pass);
    await p.click('#btn-login');
    await expect(p.locator('#modal-login')).not.toHaveClass(/open/);
    await expect(p.locator('#user-name')).toHaveText(user);
}

async function keluar(p) {
    await p.locator('header [data-action="logout"]').click();
    await expect(p.locator('header .guest-only[data-action="open-login"]')).toBeVisible();
}

test.beforeAll(async ({ browser }) => {
    context = await browser.newContext();
    page = await context.newPage();
    pantau(page, 'admin');
});

test.afterAll(async () => {
    await context.close();
});

test('pemasangan: wizard membuat akun admin dan contoh keluarga', async () => {
    await page.goto('./');
    await expect(page).toHaveURL(/install\.php$/);
    await expect(page.locator('ul.checks .no')).toHaveCount(0); // semua pemeriksaan sistem lulus

    await page.fill('#username', ADMIN.user);
    await page.fill('#password', ADMIN.pass);
    await page.fill('#confirm', ADMIN.pass);
    await page.fill('#nama_dokumen', 'Keluarga Uji');
    await expect(page.locator('input[name="demo"]')).toBeChecked();
    await page.getByRole('button', { name: 'Pasang sekarang' }).click();
    await expect(page.locator('.alert.okk')).toContainText('Pemasangan berhasil');
    await expect(page.locator('.alert.okk')).toContainText('contoh keluarga telah dimuat');

    // Setelah terpasang, wizard terkunci
    await page.goto('install.php');
    await expect(page.getByRole('heading', { name: 'Sudah terpasang' })).toBeVisible();
});

test('header keamanan terkirim pada halaman dan API', async () => {
    const res = await page.goto('index.php');
    const csp = res.headers()['content-security-policy'] || '';
    expect(csp).toContain("script-src 'self'");
    expect(res.headers()['x-content-type-options']).toBe('nosniff');

    const api = await page.request.get('api/auth.php?action=status');
    expect(api.ok()).toBeTruthy();
    expect(api.headers()['content-security-policy']).toContain("default-src 'none'");

    const lama = await page.request.get('api/tree.php');
    expect(lama.status()).toBe(404); // endpoint lama yang rusak sudah dihapus
});

test('pengunjung yang belum masuk tidak melihat data keluarga apa pun', async () => {
    await page.goto('index.php#/beranda');
    await expect(page.locator('#lock-screen')).toBeVisible();
    await expect(page.locator('body')).not.toContainText('Suparman');
    await expect(page.locator('#dok-btn')).toBeHidden();
    const api = await page.request.get('api/graph.php');
    expect(api.status()).toBe(401);
});

test('login yang salah ditolak dengan pesan yang jelas', async () => {
    await page.locator('header .guest-only[data-action="open-login"]').click();
    await page.fill('#l-user', ADMIN.user);
    await page.fill('#l-pass', 'bukan-sandinya');
    await page.click('#btn-login');
    await expect(page.locator('#form-login-error')).toContainText('salah');
    await page.locator('#modal-login [data-close]').first().click();
    await expect(page.locator('#modal-login')).not.toHaveClass(/open/);
});

test('admin masuk dan langsung membuka dokumen pertamanya', async () => {
    await masuk(page, ADMIN.user, ADMIN.pass);
    await expect(page.locator('header [data-action="logout"]')).toBeVisible();
    await expect(page.locator('#dok-name')).toHaveText('Keluarga Uji');
    await expect(page.locator('#lock-screen')).toBeHidden();
    await expect(page.locator('#home-content')).toContainText('Keluarga Anda dalam 4 generasi');
    await expect(page.locator('.stat-grid .stat').first()).toContainText('18');
});

test('bagan silsilah menampilkan seluruh keluarga', async () => {
    await buka(page, '#/silsilah');
    await expect(page.locator('#view-silsilah')).toHaveClass(/active/);
    await expect(page.locator('#tree-canvas .person-card').first()).toBeVisible();
    await expect(page.locator('#tree-canvas')).toContainText('Kenzo Pratama'); // generasi ke-4
    await expect(page.locator('#tree-canvas')).toContainText('Suparman Wijaya'); // generasi ke-1
    expect(await page.locator('#tree-canvas .person-card').count()).toBeGreaterThanOrEqual(10);
});

test('cek hubungan: Andi dan Nadia adalah sepupu', async () => {
    await buka(page, '#/hubungan?a=12&b=14');
    await expect(page.locator('#rel-result .rel-term')).toHaveText('sepupu');
    await expect(page.locator('#rel-result .rel-sentence')).toHaveText('Andi Pratama adalah sepupu dari Nadia Kusuma.');
    // sebutan daerah: ayah Andi (Budi, 1966) lebih tua dari ibu Nadia (Dewi, 1969)
    await expect(page.locator('#rel-result .rel-daerah')).toContainText('sedulur misanan');
    await expect(page.locator('#rel-result .rel-daerah')).toContainText('dulur misan (kapilanceuk)');
});

test('tambah anggota baru lewat formulir', async () => {
    await buka(page, '#/anggota');
    await page.locator('#view-anggota [data-action="add-person"]').click();
    await expect(page.locator('#modal-orang')).toHaveClass(/open/);
    await page.fill('#f-nama-lengkap', 'Uji Otomatis');
    await page.locator('#modal-orang label.radio', { hasText: 'Laki-laki' }).click();
    await page.fill('#f-hari-lahir', '5');
    await page.selectOption('#f-bulan-lahir', '3');
    await page.fill('#f-tahun-lahir', '2001');
    await page.fill('#f-tempat-lahir', 'Medan');
    await page.click('#btn-save-orang');
    await expect(page.locator('#modal-orang')).not.toHaveClass(/open/);
    await expect(page.locator('#toast')).toContainText('berhasil ditambahkan');

    await page.fill('#search-orang', 'Uji Otomatis');
    await expect(page.locator('#tbody-orang tr')).toHaveCount(1);
    await expect(page.locator('#tbody-orang')).toContainText('Uji Otomatis');

    // Detail menampilkan tanggal & tempat lahir lengkap
    await page.locator('#tbody-orang tr', { hasText: 'Uji Otomatis' }).click();
    await expect(page.locator('#modal-detail')).toHaveClass(/open/);
    await expect(page.locator('#detail-content')).toContainText('5 Maret 2001 di Medan');
    await page.locator('#modal-detail [data-close]').first().click();
});

test('formulir menolak tanggal yang tidak ada di kalender', async () => {
    await page.locator('#view-anggota [data-action="add-person"]').click();
    await page.fill('#f-nama-lengkap', 'Tanggal Salah');
    await page.locator('#modal-orang label.radio', { hasText: 'Perempuan' }).click();
    await page.fill('#f-hari-lahir', '31');
    await page.selectOption('#f-bulan-lahir', '4');
    await page.fill('#f-tahun-lahir', '2001');
    await page.click('#btn-save-orang');
    await expect(page.locator('#form-orang-error')).toContainText('tidak ada di kalender');
    await page.locator('#modal-orang [data-close]').first().click();
    await expect(page.locator('#modal-orang')).not.toHaveClass(/open/);
});

test('riwayat: perubahan tercatat dan dapat diurungkan', async () => {
    await buka(page, '#/riwayat');
    await expect(page.locator('#history-list')).toContainText('Menambah Uji Otomatis');
    await page.locator('#history-list [data-action="history-undo"]').first().click();
    await expect(page.locator('#modal-confirm')).toHaveClass(/open/);
    await page.click('#confirm-yes');
    await expect(page.locator('#toast')).toContainText('diurungkan');

    await buka(page, '#/anggota');
    await page.fill('#search-orang', 'Uji Otomatis');
    await expect(page.locator('#tbody-orang')).not.toContainText('Uji Otomatis');
});

test('riwayat: peringatan bila folder cadangan dapat dibuka dari web', async () => {
    // Server bawaan PHP (php -S) tidak membaca .htaccess, jadi folder backups/ memang terbuka: peringatan HARUS tampil.
    // Di Apache, set E2E_EXPECT_BACKUP_EXPOSED=0 karena .htaccess melindunginya.
    const terbuka = process.env.E2E_EXPECT_BACKUP_EXPOSED !== '0';
    await buka(page, '#/riwayat');
    await expect(page.locator('#backup-list')).not.toContainText('Memuat');
    if (terbuka) await expect(page.locator('#backup-exposed')).toBeVisible();
    else await expect(page.locator('#backup-exposed')).toBeHidden();
});

test('GEDCOM: unduh berkas, lalu pratinjau impornya', async () => {
    await buka(page, '#/riwayat');
    const [unduhan] = await Promise.all([
        page.waitForEvent('download'),
        page.locator('#riwayat-body a[data-export="gedcom"]').click(),
    ]);
    expect(unduhan.suggestedFilename()).toMatch(/\.ged$/);
    const berkas = await unduhan.path();

    await page.locator('[data-action="open-import"]').click();
    await expect(page.locator('#modal-impor')).toHaveClass(/open/);
    await page.setInputFiles('#imp-file', berkas);
    await expect(page.locator('#imp-preview')).toContainText(/18\s*orang dan 7\s*pernikahan/);
    await expect(page.locator('#imp-preview')).toContainText(/18\s*orang tampak sudah ada/);
    await expect(page.locator('#btn-impor')).toBeEnabled();
    await page.locator('#modal-impor [data-close]').first().click();
    await expect(page.locator('#modal-impor')).not.toHaveClass(/open/);
});

test('akun: tambah admin kedua', async () => {
    await page.click('#user-name');
    await expect(page.locator('#modal-akun')).toHaveClass(/open/);
    await expect(page.locator('#akun-list')).toContainText(ADMIN.user);
    await expect(page.locator('#akun-list')).toContainText('Anda');

    await page.locator('#akun-baru-wrap > summary').click();
    await page.fill('#a-username', KEDUA.user);
    await page.fill('#a-baru', KEDUA.pass);
    await page.fill('#a-ulang', KEDUA.pass);
    await page.fill('#a-saya', 'sandi-yang-salah');
    await page.click('#btn-akun-baru');
    await expect(page.locator('#form-akun-baru-error')).toContainText('Kata sandi Anda salah');

    await page.fill('#a-saya', ADMIN.pass);
    await page.click('#btn-akun-baru');
    await expect(page.locator('#toast')).toContainText('berhasil dibuat');
    await expect(page.locator('#akun-list')).toContainText(KEDUA.user);
});

test('akun: atur ulang sandi mengeluarkan sesi akun itu di perangkat lain', async ({ browser }) => {
    // "Perangkat lain": konteks browser terpisah yang masuk sebagai akun kedua
    const ctx2 = await browser.newContext();
    const p2 = await ctx2.newPage();
    pantau(p2, 'kedua');
    await p2.goto('index.php');
    await masuk(p2, KEDUA.user, KEDUA.pass);

    await page.locator('#akun-list li', { hasText: KEDUA.user }).locator('[data-action="akun-reset"]').click();
    await expect(page.locator('#modal-akun-aksi')).toHaveClass(/open/);
    await page.fill('#x-baru', KEDUA.passBaru);
    await page.fill('#x-ulang', KEDUA.passBaru);
    await page.fill('#x-saya', ADMIN.pass);
    await page.click('#btn-akun-aksi');
    await expect(page.locator('#modal-akun-aksi')).not.toHaveClass(/open/);
    await expect(page.locator('#toast')).toContainText('diatur ulang');

    await p2.reload();
    await expect(p2.locator('header .guest-only[data-action="open-login"]')).toBeVisible(); // sudah keluar
    await masuk(p2, KEDUA.user, KEDUA.passBaru);
    await ctx2.close();
});

test('akun: ganti kata sandi sendiri, lalu masuk dengan sandi baru', async () => {
    await page.fill('#s-lama', ADMIN.pass);
    await page.fill('#s-baru', ADMIN.passBaru);
    await page.fill('#s-ulang', ADMIN.passBaru + 'x');
    await page.click('#btn-sandi');
    await expect(page.locator('#form-sandi-error')).toContainText('tidak sama');

    await page.fill('#s-ulang', ADMIN.passBaru);
    await page.click('#btn-sandi');
    await expect(page.locator('#toast')).toContainText('berhasil diganti');
    await page.locator('#modal-akun [data-close]').first().click();

    // Perangkat ini tetap masuk setelah ganti sandi
    await page.reload();
    await expect(page.locator('#user-name')).toHaveText(ADMIN.user);

    await keluar(page);
    await masuk(page, ADMIN.user, ADMIN.passBaru);
});

test('dokumen: buat dokumen baru yang terpisah dan mengisinya', async () => {
    await page.click('#dok-btn');
    await expect(page.locator('#modal-dokumen')).toHaveClass(/open/);
    await expect(page.locator('#dok-current')).toContainText('Keluarga Uji');
    await page.locator('#modal-dokumen [data-action="open-dokumen-baru"]').click();
    await page.fill('#d-nama', 'Keluarga Kedua');
    await page.click('#btn-dok');
    await expect(page.locator('#dok-name')).toHaveText('Keluarga Kedua');
    await expect(page.locator('#home-content')).toContainText('Belum ada anggota keluarga');

    await page.locator('#home-content [data-action="add-person"]').click();
    await page.fill('#f-nama-lengkap', 'Orang Kedua');
    await page.locator('#modal-orang label.radio', { hasText: 'Perempuan' }).click();
    await page.click('#btn-save-orang');
    await expect(page.locator('#toast')).toContainText('berhasil ditambahkan');
    await buka(page, '#/anggota');
    await expect(page.locator('#tbody-orang tr')).toHaveCount(1);
    await expect(page.locator('#tbody-orang')).toContainText('Orang Kedua');
    await expect(page.locator('#tbody-orang')).not.toContainText('Suparman');
});

test('dokumen: berpindah dokumen tanpa data tercampur, ekspor mengikuti dokumen', async () => {
    await page.click('#dok-btn');
    await page.locator('#dok-list li', { hasText: 'Keluarga Uji' }).locator('[data-action="dok-pilih"]').click();
    await expect(page.locator('#dok-name')).toHaveText('Keluarga Uji');
    await buka(page, '#/anggota');
    await page.fill('#search-orang', 'Orang Kedua');
    await expect(page.locator('#tbody-orang')).not.toContainText('Orang Kedua');
    await page.fill('#search-orang', '');

    await buka(page, '#/riwayat');
    const href = await page.locator('#riwayat-body a[data-export="json"]').getAttribute('href');
    const idUji = /dok=(\d+)/.exec(href)[1];
    const ekspor = await (await page.request.get(href)).json();
    expect(ekspor.orang).toHaveLength(18);
    expect(ekspor.dokumen[0].nama).toBe('Keluarga Uji');
    expect(ekspor.orang.map((o) => o.nama_lengkap)).not.toContain('Orang Kedua');
    expect(Number(idUji)).toBeGreaterThan(0);

    // kembali ke dokumen kedua untuk tes berikutnya
    await page.click('#dok-btn');
    await page.locator('#dok-list li', { hasText: 'Keluarga Kedua' }).locator('[data-action="dok-pilih"]').click();
    await expect(page.locator('#dok-name')).toHaveText('Keluarga Kedua');
});

test('dokumen: ganti nama dan bagikan sebagai pembaca', async ({ browser }) => {
    await page.click('#dok-btn');
    await page.locator('#modal-dokumen [data-action="dok-ubah"]').click();
    await page.fill('#d-nama', 'Keluarga Kedua (ibu)');
    await page.click('#btn-dok');
    await expect(page.locator('#dok-current')).toContainText('Keluarga Kedua (ibu)');
    await expect(page.locator('#dok-name')).toHaveText('Keluarga Kedua (ibu)');

    await page.locator('#modal-dokumen [data-action="dok-bagikan"]').click();
    await expect(page.locator('#modal-dok-bagikan')).toHaveClass(/open/);
    await page.fill('#b-username', KEDUA.user);
    await page.selectOption('#b-peran', 'pembaca');
    await page.click('#btn-dok-bagikan');
    await expect(page.locator('#dok-akses-list')).toContainText(KEDUA.user);
    await expect(page.locator('#dok-akses-list')).toContainText('Pembaca');
    await page.locator('#modal-dok-bagikan [data-close]').first().click();
    await page.locator('#modal-dokumen [data-close]').first().click();

    // Perangkat lain: akun kedua hanya dapat melihat dokumen yang dibagikan, tanpa tombol ubah
    const ctx2 = await browser.newContext();
    const p2 = await ctx2.newPage();
    pantau(p2, 'kedua');
    await p2.goto('index.php');
    await masuk(p2, KEDUA.user, KEDUA.passBaru);
    await expect(p2.locator('#dok-name')).toHaveText('Keluarga Kedua (ibu)');
    await buka(p2, '#/anggota');
    await expect(p2.locator('#tbody-orang')).toContainText('Orang Kedua');
    await expect(p2.locator('#view-anggota [data-action="add-person"]')).toBeHidden();
    await p2.click('#dok-btn');
    await expect(p2.locator('#dok-list li')).toHaveCount(1); // dokumen "Keluarga Uji" milik admin tidak terlihat
    await expect(p2.locator('#dok-current')).toContainText('Pembaca');
    await ctx2.close();
});

test('dokumen: hapus dokumen (dengan konfirmasi nama & kata sandi)', async () => {
    await page.click('#dok-btn');
    await page.locator('#modal-dokumen [data-action="dok-hapus"]').click();
    await expect(page.locator('#modal-dok-hapus')).toHaveClass(/open/);
    await page.fill('#h-konfirmasi', 'Keluarga Kedua');
    await page.fill('#h-sandi', ADMIN.passBaru);
    await page.click('#btn-dok-hapus');
    await expect(page.locator('#form-dok-hapus-error')).toContainText('belum sama');
    await page.fill('#h-konfirmasi', 'Keluarga Kedua (ibu)');
    await page.click('#btn-dok-hapus');
    await expect(page.locator('#modal-confirm')).toHaveClass(/open/);
    await expect(page.locator('#modal-confirm')).toContainText('Cadangannya tersimpan');
    await page.click('#confirm-yes');
    await expect(page.locator('#dok-name')).toHaveText('Keluarga Uji');
    await expect(page.locator('.stat-grid .stat').first()).toContainText('18');
});

test('akun: hapus admin kedua', async () => {
    await page.click('#user-name');
    await page.locator('#akun-list li', { hasText: KEDUA.user }).locator('[data-action="akun-hapus"]').click();
    await page.fill('#x-saya', ADMIN.passBaru);
    await page.click('#btn-akun-aksi');
    await expect(page.locator('#toast')).toContainText('dihapus');
    await expect(page.locator('#akun-list')).not.toContainText(KEDUA.user);
    // Akun sendiri tidak punya tombol hapus
    await expect(page.locator('#akun-list [data-action="akun-hapus"]')).toHaveCount(0);
});

test('bagan: gaya poster berwarna per cabang, bisa diganti ke klasik dan diingat', async () => {
    await page.evaluate(() => { location.hash = '#/silsilah'; });
    await expect(page.locator('#tree-canvas .person-card').first()).toBeVisible();
    await expect(page.locator('html')).toHaveAttribute('data-chart', 'poster');
    await expect(page.locator('#tree-canvas')).toHaveClass(/color-branch/);
    await expect(page.locator('#tree-canvas .house-pill')).toHaveText('Keluarga Uji');
    // generasi kedua membuka cabang berwarna sendiri; pasangan yang menikah masuk netral
    const warna = await page.locator('#tree-canvas .person-card[data-host]').evaluateAll((els) => [...new Set(els.map((e) => e.dataset.b))]);
    expect(warna.length).toBeGreaterThanOrEqual(3);
    expect(await page.locator('#tree-canvas .person-card.guest[data-b="neutral"]').count()).toBeGreaterThan(0);
    await page.selectOption('#tree-color', 'gender');
    await expect(page.locator('#tree-canvas')).not.toHaveClass(/color-branch/);
    await page.selectOption('#tree-style', 'klasik');
    await expect(page.locator('html')).toHaveAttribute('data-chart', 'klasik');
    await expect(page.locator('#tree-color')).toBeDisabled();
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-chart', 'klasik');
    await page.selectOption('#tree-style', 'poster');
    await page.selectOption('#tree-color', 'cabang');
});

test('bagan: layar penuh, kartu detail tetap bisa dibuka, lalu kembali normal', async () => {
    await page.evaluate(() => { location.hash = '#/silsilah'; });
    await expect(page.locator('#tree-canvas .person-card').first()).toBeVisible();
    const tinggiAwal = await page.locator('#tree-viewport').evaluate((el) => el.offsetHeight);
    await page.click('#btn-fullscreen');
    await expect(page.locator('html')).toHaveClass(/tree-fs/);
    await expect(page.locator('#btn-fullscreen')).toHaveAttribute('aria-pressed', 'true');
    const tinggiPenuh = await page.locator('#tree-viewport').evaluate((el) => el.offsetHeight);
    expect(tinggiPenuh).toBeGreaterThan(tinggiAwal);
    // kartu detail tampil di atas bagan layar penuh
    await page.locator('#tree-canvas .person-card').first().click();
    await expect(page.locator('#modal-detail')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('#modal-detail')).toBeHidden();
    // keluar: tombol yang sama, atau pindah halaman
    if (await page.locator('html').evaluate((el) => el.classList.contains('tree-fs'))) await page.click('#btn-fullscreen');
    await expect(page.locator('html')).not.toHaveClass(/tree-fs/);
    await page.keyboard.press('f');
    await expect(page.locator('html')).toHaveClass(/tree-fs/);
    await page.evaluate(() => { location.hash = '#/anggota'; });
    await expect(page.locator('html')).not.toHaveClass(/tree-fs/);
});

test('ikon: semua SVG menunjuk simbol yang ada dan tidak ada emoji di antarmuka', async () => {
    for (const r of ['beranda', 'silsilah', 'anggota', 'pernikahan', 'suksesi', 'riwayat']) {
        await page.evaluate((h) => { location.hash = '#/' + h; }, r);
        await page.waitForTimeout(300);
        const hasil = await page.evaluate(() => {
            const hilang = [...document.querySelectorAll('svg use')]
                .map((u) => u.getAttribute('href'))
                .filter((h) => !document.querySelector(h));
            const emoji = (document.body.innerText.match(/[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}\u{2B00}-\u{2BFF}\u{2300}-\u{23FF}]/gu) || []);
            return { hilang, emoji };
        });
        expect(hasil.hilang, `ikon tanpa simbol di #/${r}`).toEqual([]);
        expect(hasil.emoji, `emoji di #/${r}`).toEqual([]);
    }
});

test('tidak ada galat JavaScript maupun pelanggaran Content-Security-Policy', async () => {
    expect(masalah, masalah.join('\n')).toEqual([]);
});
