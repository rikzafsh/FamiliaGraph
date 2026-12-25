/* ============================================================
   FamiliaGraph — app.js
   Semua data dimuat sekali dari api/graph.php, lalu seluruh tampilan
   (tabel, bagan, statistik, hubungan) dihitung di browser via graph.js (FG).
   ============================================================ */
(function () {
    'use strict';

    const API = {
        auth: 'api/auth.php', graph: 'api/graph.php', orang: 'api/orang.php',
        nikah: 'api/pernikahan.php', seed: 'api/seed.php',
        riwayat: 'api/riwayat.php', backup: 'api/backup.php', impor: 'api/import.php',
        pengguna: 'api/pengguna.php', dok: 'api/dokumen.php', ekspor: 'api/export.php',
    };
    // Endpoint yang bekerja pada satu dokumen: parameter dok ditambahkan otomatis oleh api()
    const DOC_APIS = [API.graph, API.orang, API.nikah, API.seed, API.riwayat, API.impor, API.ekspor];

    const S = {
        auth: { logged_in: false, csrf: '', username: null, public_read: false, pengelola: false },
        dok: null, doks: [],  // dokumen aktif {id, nama, peran, ...} & semua dokumen yang dapat diakses
        orang: [], nikah: [], idx: null, loaded: false,
        route: 'beranda', params: {},
        people: { q: '', status: 'all', gender: 'all', sort: 'nama', limit: 50 },
        suk: { holder: '', rule: 'prim-abs', view: 'list', excl: false, limit: 25, adopt: true, step: false },
        hist: { items: [], total: 0 },
        tree: { rootId: null, opts: { anc: false, desc: true, sib: false, sp: false }, collapsed: new Set(), scale: 1, x: 0, y: 0, dirty: true, focusId: null, hidePhotos: false, style: 'poster', colorBy: 'cabang' },
    };

    /* ---------------- Utilitas ---------------- */
    const $ = (sel, el) => (el || document).querySelector(sel);
    const $$ = (sel, el) => Array.from((el || document).querySelectorAll(sel));
    // Ikon SVG dari sprite di index.php (includes/icons.php). Dekoratif: teks/aria-label ada di elemen induknya.
    const ic = (name, cls) => `<svg class="ic${cls ? ' ' + cls : ''}" aria-hidden="true" focusable="false"><use href="#i-${name}"></use></svg>`;
    const esc = (v) => (v === null || v === undefined ? '' : String(v).replace(/[&<>"']/g, (m) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m])));
    const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
    const person = (id) => S.idx.people.get(Number(id));
    const initials = (p) => (p.nama_lengkap || '?').trim().split(/\s+/).slice(0, 2).map((w) => w.charAt(0)).join('').toUpperCase();
    // "Admin" = boleh mengubah dokumen aktif (pemilik atau editor). Pembaca hanya melihat.
    const isAdmin = () => S.auth.logged_in && !!S.dok && S.dok.peran !== 'pembaca';
    const isOwner = () => S.auth.logged_in && !!S.dok && S.dok.peran === 'pemilik';
    const PERAN_LABEL = { pemilik: 'Pemilik', editor: 'Editor', pembaca: 'Pembaca' };

    function withDok(url) {
        if (!S.dok) return url;
        const base = url.split('?')[0];
        if (!DOC_APIS.includes(base) || /[?&]dok=/.test(url)) return url;
        return url + (url.includes('?') ? '&' : '?') + 'dok=' + encodeURIComponent(S.dok.id);
    }

    function safeStore(key, val) { try { localStorage.setItem(key, val); } catch (e) { /* abaikan */ } }

    let toastTimer;
    const BULAN_PANJANG = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

    // "± 12 Maret 1966 di Bandung" dari tanggal sebagian (tahun / bulan+tahun / lengkap) dan tempat
    // Sebutan dalam bahasa daerah di bawah sebutan baku, mis. "Jawa: pakdhe · Sunda: ua"
    function regionalHtml(list) {
        if (!list || !list.length) return '';
        return `<div class="rel-daerah" aria-label="Sebutan dalam bahasa daerah">${list.map((d) => `<div><span class="muted">${esc(d.bahasa)}:</span>
            <strong>${esc(d.istilah)}</strong>${d.catatan ? `<div class="muted small">${esc(d.catatan)}</div>` : ''}</div>`).join('')}</div>`;
    }

    function eventText(p, ev) {
        const y = p['tahun_' + ev], b = p['bulan_' + ev], h = p['hari_' + ev], tempat = p['tempat_' + ev];
        let d = '';
        if (y != null) d = (b ? (h ? h + ' ' : '') + BULAN_PANJANG[b - 1] + ' ' : '') + y;
        if (d && p[ev + '_kira']) d = '± ' + d;
        if (tempat) d = d ? d + ' di ' + tempat : tempat;
        return d;
    }

    function toast(msg, isError) {
        const t = $('#toast');
        t.textContent = msg;
        t.className = 'toast show' + (isError ? ' error' : '');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => { t.className = 'toast'; }, isError ? 5000 : 2800);
    }

    function avatar(p, cls) {
        const c = 'avatar g-' + p.jenis_kelamin + (cls ? ' ' + cls : '');
        if (p.foto_url) return `<img class="${c}" src="${esc(p.foto_url)}" alt="" loading="lazy" data-initials="${esc(initials(p))}">`;
        return `<span class="${c}" aria-hidden="true">${esc(initials(p))}</span>`;
    }
    // Foto gagal dimuat -> tampilkan inisial
    document.addEventListener('error', (e) => {
        const img = e.target;
        if (img && img.tagName === 'IMG' && img.dataset.initials !== undefined) {
            const span = document.createElement('span');
            span.className = img.className;
            span.textContent = img.dataset.initials;
            img.replaceWith(span);
        }
    }, true);

    /* ---------------- API ---------------- */
    // Id kelompok perubahan: beberapa request dari satu aksi pengguna diurungkan bersamaan di Riwayat
    function newBatchId() { return 'b' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8); }

    class ApiError extends Error {
        constructor(message, status, code) { super(message); this.status = status; this.code = code; }
    }

    async function api(url, opts) {
        url = withDok(url);
        const o = Object.assign({ method: 'GET', body: null, retried: false }, opts || {});
        const init = { method: o.method, credentials: 'same-origin', headers: {} };
        if (o.method === 'POST') { init.body = o.body; init.headers['X-CSRF-Token'] = S.auth.csrf; if (S.batch) init.headers['X-Batch-Id'] = S.batch; }
        let res;
        try { res = await fetch(url, init); }
        catch (e) { throw new ApiError('Tidak dapat terhubung ke server. Periksa koneksi atau pastikan server berjalan.', 0); }
        let json = null;
        try { json = await res.json(); } catch (e) { /* bukan JSON */ }
        if (!json) throw new ApiError('Server memberi respons yang tidak terduga (kode ' + res.status + '). Pastikan PHP dan database berjalan.', res.status);
        if (res.status === 419 && !o.retried) { // token kedaluwarsa: ambil yang baru dan ulangi sekali
            await loadAuth();
            return api(url, Object.assign({}, o, { retried: true }));
        }
        if ((json.code === 'dokumen' || json.code === 'no_dokumen') && S.dok && !/[?&]action=list\b/.test(url) && !url.startsWith(API.dok)) {
            setTimeout(onDokGone, 0); // dokumen dihapus atau aksesnya dicabut di perangkat/akun lain
        }
        if (res.status === 401 && json.code === 'auth' && S.auth.logged_in) {
            // Sesi berakhir di server (mis. kata sandi diganti di perangkat lain): tampilkan sebagai pengunjung lagi
            loadAuth().catch(() => { /* abaikan */ });
        }
        if (!res.ok || json.success === false) throw new ApiError(json.message || 'Terjadi kesalahan', res.status, json.code);
        return json;
    }

    function setAuth(j) {
        S.auth = { logged_in: !!j.logged_in, csrf: j.csrf, username: j.username || null, public_read: false, pengelola: !!j.pengelola };
    }

    async function loadAuth() {
        const j = await api(API.auth + '?action=status');
        setAuth(j);
        applyAuthUi();
    }

    function applyAuthUi() {
        const b = document.body.classList;
        b.toggle('is-logged', S.auth.logged_in);
        b.toggle('is-admin', isAdmin());
        b.toggle('is-owner', isOwner());
        b.toggle('is-pengelola', S.auth.logged_in && S.auth.pengelola);
        $('#user-name-text').textContent = S.auth.username || '';
        $('#dok-name').textContent = S.dok ? S.dok.nama : 'Dokumen';
        $('#dok-btn').title = S.dok ? `Dokumen: ${S.dok.nama} (${PERAN_LABEL[S.dok.peran] || ''}) — klik untuk berpindah atau mengelola` : 'Pilih atau buat dokumen';
        $$('.dok-label').forEach((el) => { el.textContent = S.dok ? S.dok.nama : ''; });
        $$('a[data-export]').forEach((a) => {
            a.href = S.dok ? `${API.ekspor}?format=${a.dataset.export}&dok=${S.dok.id}` : '#';
        });
    }

    /* ---------------- Dokumen ---------------- */
    const dokKey = () => 'fg-dok-' + (S.auth.username || '');

    // Muat daftar dokumen dan tentukan dokumen aktif (pilihan terakhir di browser ini, lalu yang diingat server).
    async function loadDokumen(preferId) {
        const j = await api(API.dok + '?action=list');
        S.doks = j.items || [];
        let stored = null;
        try { stored = Number(localStorage.getItem(dokKey())) || null; } catch (e) { /* abaikan */ }
        const want = [preferId, S.dok && S.dok.id, stored, j.aktif].find((id) => id && S.doks.some((d) => d.id === id));
        S.dok = want ? S.doks.find((d) => d.id === want) : (S.doks[0] || null);
        if (S.dok) safeStore(dokKey(), String(S.dok.id));
        applyAuthUi();
        return S.dok;
    }

    function clearFamilyData() {
        S.orang = []; S.nikah = []; S.idx = FG.buildIndex([], []); S.loaded = false;
        S.tree.rootId = null; S.tree.collapsed = new Set(); S.tree.focusId = null; S.tree.dirty = true;
        S.people.q = ''; S.people.limit = 50; S.hist = { items: [], total: 0 };
        const q = $('#search-orang'); if (q) q.value = '';
    }

    // Tampilkan data sesuai status masuk & dokumen: layar kunci, layar "belum ada dokumen", atau silsilah.
    async function loadData() {
        $('#lock-screen').hidden = true; $('#nodoc-screen').hidden = true;
        if (!S.auth.logged_in) { clearFamilyData(); $('#lock-screen').hidden = false; applyAuthUi(); return; }
        await loadDokumen();
        if (!S.dok) { clearFamilyData(); $('#nodoc-screen').hidden = false; return; }
        await loadGraph();
    }

    async function switchDok(id) {
        const d = S.doks.find((x) => x.id === Number(id));
        if (!d) return;
        S.dok = d;
        safeStore(dokKey(), String(d.id));
        clearFamilyData();
        applyAuthUi();
        closeAllModals();
        try { await loadGraph(); } catch (e) { toast(e.message, true); }
        toast('Membuka dokumen "' + d.nama + '"');
        go(S.route === 'riwayat' ? 'riwayat' : 'beranda');
    }

    // Dokumen aktif tidak ada lagi / akses dicabut: pindah ke dokumen lain yang masih dapat diakses
    async function onDokGone() {
        S.dok = null;
        try { await loadData(); applyRoute(); } catch (e) { showAppError(e.message); }
    }

    async function loadGraph() {
        const j = await api(API.graph);
        if (j.dokumen && S.dok && j.dokumen.id === S.dok.id) { // peran bisa berubah (mis. dibagikan ulang sebagai pembaca)
            S.dok.peran = j.dokumen.peran; S.dok.nama = j.dokumen.nama;
            applyAuthUi();
        }
        S.orang = j.orang; S.nikah = j.pernikahan;
        S.idx = FG.buildIndex(S.orang, S.nikah);
        S.loaded = true;
        S.tree.dirty = true;
        $('#app-error').hidden = true;
        $('#lock-screen').hidden = true;
        $('#nodoc-screen').hidden = true;
        renderAll();
    }

    async function boot() {
        try {
            await loadAuth();
            await loadData();
        } catch (e) {
            if (e.status === 401 && e.code === 'auth') {
                $('#lock-screen').hidden = false;
            } else {
                showAppError(e.message);
            }
        }
        applyRoute();
    }

    function showAppError(msg) {
        const b = $('#app-error');
        b.innerHTML = `<span><strong>Gagal memuat data.</strong> ${esc(msg)}</span>
            <span><button class="btn btn-light btn-sm" data-action="retry">Coba lagi</button>
            <a class="btn btn-light btn-sm" href="install.php">Buka pemasangan</a></span>`;
        b.hidden = false;
        $('#home-content').innerHTML = '';
    }

    async function refresh() {
        S.tree.keepView = true; // setelah menyimpan, jangan ubah posisi/zoom bagan
        try { await loadGraph(); } catch (e) { toast(e.message, true); }
        S.tree.keepView = false;
    }

    /* ---------------- Router ---------------- */
    const ROUTES = ['beranda', 'silsilah', 'anggota', 'pernikahan', 'hubungan', 'suksesi', 'riwayat'];
    const TITLES = { beranda: 'Beranda', silsilah: 'Bagan silsilah', anggota: 'Anggota', pernikahan: 'Pernikahan', hubungan: 'Hubungan', suksesi: 'Garis suksesi', riwayat: 'Riwayat & cadangan' };

    function parseHash() {
        const raw = (location.hash || '').replace(/^#\/?/, '');
        const [path, query] = raw.split('?');
        const route = ROUTES.includes(path) ? path : 'beranda';
        return { route, params: Object.fromEntries(new URLSearchParams(query || '')) };
    }

    function go(route, params) {
        const q = params ? '?' + new URLSearchParams(params).toString() : '';
        const target = '#/' + route + q;
        if (location.hash === target) applyRoute(); else location.hash = target;
    }

    function applyRoute() {
        const { route, params } = parseHash();
        const routeChanged = route !== S.route;
        S.route = route; S.params = params;
        if (route !== 'silsilah') setTreeFullscreen(false);
        $$('.view').forEach((v) => v.classList.toggle('active', v.id === 'view-' + route));
        $$('.tabs a').forEach((a) => {
            if (a.dataset.route === route) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
        });
        document.title = TITLES[route] + ' · ' + ($('.brand-name').textContent || 'FamiliaGraph');

        if (route === 'silsilah' && S.loaded) {
            if (params.root !== undefined) {
                const nr = params.root ? Number(params.root) : null;
                if (nr !== S.tree.rootId) { S.tree.rootId = nr; S.tree.dirty = true; S.tree.collapsed.clear(); }
            }
            const optsBefore = JSON.stringify(S.tree.opts);
            applyOptParams(params);
            if (JSON.stringify(S.tree.opts) !== optsBefore) S.tree.dirty = true;
            if (routeChanged) S.tree.dirty = true; // tampilan baru terlihat: ukur ulang
            syncTreeControls();
            if (S.tree.dirty || params.focus) {
                renderTree();
                requestAnimationFrame(() => {
                    fitTree();
                    if (params.focus) focusPerson(Number(params.focus));
                });
            }
        }
        if (route === 'riwayat') enterRiwayat();
        if (route === 'suksesi' && S.loaded) {
            applySukParams(params);
            syncSukControls();
            renderSuccession();
        }
        if (route === 'hubungan' && S.loaded) {
            if (params.a) $('#rel-a').value = params.a;
            if (params.b) $('#rel-b').value = params.b;
            syncCombos();
            renderRelation();
        }
        if (routeChanged) window.scrollTo(0, 0);
    }

    /* ---------------- Render semua ---------------- */
    function renderAll() {
        renderHome();
        renderPeople();
        renderMarriages();
        fillSelects();
        renderRelation();
        if (S.route === 'suksesi' && $('#view-suksesi').classList.contains('active')) { syncSukControls(); renderSuccession(); }
        // Hanya render bagan jika sedang terlihat (ukuran kanvas baru bisa diukur saat tampil)
        if (S.route === 'silsilah' && $('#view-silsilah').classList.contains('active')) {
            syncTreeControls();
            renderTree();
            if (!S.tree.keepView) requestAnimationFrame(() => fitTree());
        }
    }

    /* ---------------- Beranda ---------------- */
    function renderHome() {
        const box = $('#home-content');
        const idx = S.idx;
        if (idx.people.size === 0) {
            box.innerHTML = isAdmin() ? `
                <div class="card onboard">
                    <div class="big">${ic('sprout')}</div>
                    <h1>Selamat datang di ${esc($('.brand-name').textContent)}</h1>
                    <p class="muted">Belum ada anggota keluarga. Mulailah dari diri Anda atau leluhur tertua yang Anda ketahui,
                        lalu tambahkan anak, pasangan, dan keluarga lainnya.</p>
                    <div class="actions">
                        <button class="btn btn-primary" data-action="add-person">+ Tambah anggota pertama</button>
                        <button class="btn btn-light" data-action="seed">Coba dengan contoh keluarga</button>
                    </div>
                </div>` : `
                <div class="card onboard"><div class="big">${ic('sprout')}</div>
                    <h1>Belum ada data</h1>
                    <p class="muted">Silsilah ini masih kosong. Masuk sebagai admin untuk mulai menambah anggota keluarga.</p>
                    <div class="actions"><button class="btn btn-primary" data-action="open-login">Masuk</button></div></div>`;
            return;
        }

        const st = FG.computeStats(idx);
        const q = FG.dataQuality(idx);
        const chips = (ids, max) => ids.slice(0, max).map((id) => {
            const p = person(id);
            return `<button class="chip" data-action="detail" data-id="${p.id}">${avatar(p, 'avatar-sm')}${esc(p.nama_lengkap)}</button>`;
        }).join('') + (ids.length > max ? `<span class="muted small">+${ids.length - max} lainnya</span>` : '');

        const latest = Array.from(idx.people.values()).sort((a, b) => b.id - a.id).slice(0, 6);
        const todo = [];
        if (q.terisolasi.length) todo.push(`<li><strong>${q.terisolasi.length} orang belum terhubung</strong> ke siapa pun (tanpa orang tua, anak, atau pasangan):
            <div class="chip-list" style="margin-top:6px">${chips(q.terisolasi, 6)}</div></li>`);
        if (q.tanpaTahunLahir.length) todo.push(`<li><strong>${q.tanpaTahunLahir.length} orang belum memiliki tahun lahir</strong>:
            <div class="chip-list" style="margin-top:6px">${chips(q.tanpaTahunLahir, 6)}</div></li>`);

        box.innerHTML = `
            <div class="hero">
                <h1>Keluarga Anda dalam ${st.generasi} generasi</h1>
                <p class="muted">${st.total} anggota tercatat${st.umurRata !== null ? ` · rata-rata usia yang masih hidup ${st.umurRata} tahun` : ''}.</p>
            </div>
            <div class="stat-grid">
                <div class="stat"><div class="num">${st.total}</div><div class="lbl">Anggota keluarga</div></div>
                <div class="stat"><div class="num">${st.hidup}</div><div class="lbl">Masih hidup</div></div>
                <div class="stat"><div class="num">${st.wafat}</div><div class="lbl">Sudah wafat</div></div>
                <div class="stat"><div class="num">${st.laki} / ${st.perempuan}</div><div class="lbl">Laki-laki / Perempuan</div></div>
                <div class="stat"><div class="num">${st.pernikahan}</div><div class="lbl">Pernikahan</div></div>
                <div class="stat"><div class="num">${st.generasi}</div><div class="lbl">Generasi</div></div>
            </div>
            <div class="home-grid">
                <div class="card"><h2>Anggota terbaru</h2><div class="chip-list">${chips(latest.map((p) => p.id), 6)}</div>
                    <div class="quick-actions">
                        <a class="btn btn-primary" href="#/silsilah">Lihat bagan silsilah</a>
                        <a class="btn btn-light" href="#/hubungan">Cek hubungan</a>
                        ${isAdmin() ? '<button class="btn btn-light" data-action="add-person">+ Tambah anggota</button>' : ''}
                    </div></div>
                <div class="card"><h2>${todo.length ? 'Perlu dilengkapi' : `<span class="title-ic ok">${ic('check-circle')}</span>Data Anda sudah rapi`}</h2>
                    ${todo.length ? `<ul class="checklist">${todo.join('')}</ul>` : '<p class="muted">Semua anggota sudah terhubung dan memiliki tahun lahir.</p>'}
                    <div class="quick-actions">
                        <a class="btn btn-light btn-sm" href="${API.ekspor}?format=json&dok=${S.dok ? S.dok.id : ''}">${ic('download')}Ekspor (JSON)</a>
                        <a class="btn btn-light btn-sm" href="${API.ekspor}?format=csv&dok=${S.dok ? S.dok.id : ''}">${ic('download')}Daftar anggota (CSV)</a>
                        ${isAdmin() ? `<a class="btn btn-light btn-sm" href="#/riwayat">${ic('upload')}Impor &amp; riwayat</a>` : ''}
                    </div></div>
            </div>`;
    }

    /* ---------------- Daftar anggota ---------------- */
    function filteredPeople() {
        const f = S.people;
        let list = Array.from(S.idx.people.values());
        const q = FG.fold(f.q).trim();
        if (q) list = list.filter((p) => FG.fold(p.nama_lengkap).includes(q) || FG.fold(p.nama_panggilan).includes(q));
        if (f.status === 'hidup') list = list.filter((p) => p.masih_hidup);
        if (f.status === 'wafat') list = list.filter((p) => !p.masih_hidup);
        if (f.gender !== 'all') list = list.filter((p) => p.jenis_kelamin === f.gender);
        const yr = (p, d) => (p.tahun_lahir != null ? p.tahun_lahir : d);
        const sorters = {
            nama: (a, b) => a.nama_lengkap.localeCompare(b.nama_lengkap, 'id'),
            tertua: (a, b) => yr(a, 9999) - yr(b, 9999),
            termuda: (a, b) => yr(b, -1) - yr(a, -1),
            terbaru: (a, b) => b.id - a.id,
        };
        return list.sort(sorters[f.sort] || sorters.nama);
    }

    function renderPeople() {
        const tbody = $('#tbody-orang');
        const all = S.idx.people.size;
        const list = filteredPeople();
        $('#orang-count').textContent = all ? `Menampilkan ${Math.min(list.length, S.people.limit)} dari ${list.length} anggota` + (list.length !== all ? ` (total ${all})` : '') : '';
        $('#btn-more').hidden = list.length <= S.people.limit;

        if (!list.length) {
            tbody.innerHTML = `<tr><td colspan="6" class="empty-cell">${all
                ? 'Tidak ada anggota yang cocok dengan pencarian/filter.'
                : 'Belum ada anggota. ' + (isAdmin() ? 'Klik “+ Tambah anggota” untuk memulai.' : '')}</td></tr>`;
            return;
        }
        tbody.innerHTML = list.slice(0, S.people.limit).map((p) => {
            const rel = FG.getRelatives(S.idx, p.id);
            const ortu = [rel.ayah, rel.ibu].filter(Boolean).map((o) => esc(o.nama_lengkap)).join(' & ') || '<span class="muted">—</span>';
            const pasangan = rel.pasangan.map((s) => esc(s.person.nama_lengkap)).join(', ') || '<span class="muted">—</span>';
            const age = FG.ageOf(p);
            const tahun = p.tahun_lahir != null || !p.masih_hidup ? `${esc(FG.yearsLabel(p))}${age !== null ? ` <span class="muted">· ${age} th</span>` : ''}` : '<span class="muted">—</span>';
            return `<tr data-action="detail" data-id="${p.id}">
                <td class="cell-main"><div class="cell-person">${avatar(p)}<div><strong>${esc(FG.displayName(p))}</strong>${p.nama_panggilan ? `<small>“${esc(p.nama_panggilan)}”</small>` : ''}</div></div></td>
                <td data-label="Jenis kelamin"><span class="badge badge-${p.jenis_kelamin}">${p.jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan'}</span></td>
                <td data-label="Tahun"><span>${tahun}</span></td>
                <td data-label="Orang tua">${ortu}</td>
                <td data-label="Pasangan">${pasangan}</td>
                <td class="actions-cell admin-only">
                    <button class="btn btn-light btn-sm" data-action="edit-person" data-id="${p.id}">Ubah</button>
                    <button class="btn btn-ghost btn-sm" data-action="delete-person" data-id="${p.id}">Hapus</button>
                </td></tr>`;
        }).join('');
    }

    /* ---------------- Pernikahan ---------------- */
    function marriageStatusHtml(m) {
        if (m.status === 'cerai') return `<span class="badge badge-dead">Bercerai${m.tahunCerai != null ? ' ' + m.tahunCerai : ''}</span>`;
        return '<span class="badge badge-alive">Menikah</span>';
    }

    function renderMarriages() {
        const tbody = $('#tbody-pernikahan');
        // judul kolom: "Suami/Istri" jika semua pasangan laki-laki + perempuan, selain itu "Pasangan 1/2"
        const allMixed = S.idx.marriages.every((m) => person(m.suami).jenis_kelamin !== person(m.istri).jenis_kelamin);
        $('#th-p1').textContent = allMixed ? 'Suami' : 'Pasangan 1';
        $('#th-p2').textContent = allMixed ? 'Istri' : 'Pasangan 2';
        if (!S.idx.marriages.length) {
            tbody.innerHTML = `<tr><td colspan="6" class="empty-cell">Belum ada data pernikahan.${isAdmin() ? ' Klik “+ Tambah pernikahan”.' : ''}</td></tr>`;
            return;
        }
        const link = (p) => `<button class="link" data-action="detail" data-id="${p.id}">${esc(FG.displayName(p))}</button>`;
        tbody.innerHTML = S.idx.marriages.map((m) => `<tr>
            <td data-label="${allMixed ? 'Suami' : 'Pasangan 1'}">${link(person(m.suami))}</td>
            <td data-label="${allMixed ? 'Istri' : 'Pasangan 2'}">${link(person(m.istri))}</td>
            <td data-label="Tahun menikah">${m.tahun != null ? m.tahun : '<span class="muted">—</span>'}</td>
            <td data-label="Status">${marriageStatusHtml(m)}</td>
            <td data-label="Catatan">${m.catatan ? esc(m.catatan) : '<span class="muted">—</span>'}</td>
            <td class="actions-cell admin-only">
                <button class="btn btn-light btn-sm" data-action="edit-marriage" data-id="${m.id}">Ubah</button>
                <button class="btn btn-ghost btn-sm" data-action="delete-marriage" data-id="${m.id}">Hapus</button>
            </td></tr>`).join('');
    }

    /* ---------------- Select (bagan & hubungan) ---------------- */
    function sortedPeople() {
        return Array.from(S.idx.people.values()).sort((a, b) => a.nama_lengkap.localeCompare(b.nama_lengkap, 'id'));
    }
    function optionsHtml(list, placeholder) {
        return (placeholder ? `<option value="">${esc(placeholder)}</option>` : '') +
            list.map((p) => `<option value="${p.id}" data-s="${esc(FG.fold(FG.personLabel(p) + ' ' + (p.nama_panggilan || '')))}">${esc(FG.personLabel(p))}</option>`).join('');
    }
    function fillSelects() {
        const list = sortedPeople();
        const root = $('#select-root');
        root.innerHTML = optionsHtml(list, 'Semua keluarga (dari leluhur tertua)');
        root.value = S.tree.rootId || '';
        ['rel-a', 'rel-b', 'suk-person'].forEach((id) => {
            const el = $('#' + id);
            const cur = el.value;
            el.innerHTML = optionsHtml(list, '— pilih orang —');
            if (cur && S.idx.people.has(Number(cur))) el.value = cur;
        });
        syncCombos();
    }

    /* ---------------- Kotak pilih-orang dengan pencarian langsung ---------------- */
    /**
     * Mengubah <select> menjadi kotak pencarian: ketik bagian nama mana pun (tidak harus dari awal),
     * beberapa kata boleh urutan bebas ("santoso budi"). <select> asli tetap ada (tersembunyi) sebagai
     * sumber data & nilai, sehingga kode lain tetap memakai .value dan event "change".
     */
    function enhanceCombo(sel, opts) {
        if (sel._combo) return sel._combo;
        const o = Object.assign({ placeholder: 'Ketik nama untuk mencari…', showEmpty: false }, opts || {});
        const wrap = document.createElement('div');
        wrap.className = 'combo';
        const input = document.createElement('input');
        input.type = 'text';
        input.id = sel.id + '-combo';
        input.className = 'combo-input';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.placeholder = o.placeholder;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.setAttribute('aria-label', sel.getAttribute('aria-label') || (sel.closest('label') ? sel.closest('label').textContent.trim() : 'Pilih orang'));
        const clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'combo-clear';
        clear.setAttribute('aria-label', 'Kosongkan pilihan');
        clear.textContent = '×';
        clear.hidden = true;
        const list = document.createElement('ul');
        list.className = 'combo-list';
        list.id = sel.id + '-list';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        input.setAttribute('aria-controls', list.id);

        sel.classList.add('combo-native');
        sel.tabIndex = -1;
        sel.setAttribute('aria-hidden', 'true');
        sel.parentNode.insertBefore(wrap, sel.nextSibling);
        wrap.append(input, clear, list);
        const lbl = sel.closest('label');
        if (lbl) lbl.htmlFor = input.id; // klik pada teks label memfokuskan kotak pencarian

        let items = [];
        let active = -1;
        let isOpen = false;
        const MAX = 80;

        const optionsOf = () => Array.from(sel.options).map((x) => ({ value: x.value, text: x.text, key: x.dataset.s || FG.fold(x.text) }));
        const tokens = (q) => FG.fold(q).trim().split(/\s+/).filter(Boolean);

        function filter(q) {
            const all = optionsOf();
            const toks = tokens(q);
            if (!toks.length) return o.showEmpty ? all : all.filter((x) => x.value !== '');
            const hits = [];
            all.forEach((x) => {
                if (x.value === '') return;
                if (!toks.every((t) => x.key.indexOf(t) >= 0)) return;
                const words = x.key.split(/[\s().,-]+/);
                // kata yang diawali kata kunci diutamakan, lalu yang sekadar mengandung
                hits.push({ x, score: toks.every((t) => words.some((w) => w.indexOf(t) === 0)) ? 0 : 1 });
            });
            hits.sort((a, b) => a.score - b.score);
            return hits.map((h) => h.x);
        }

        function highlight(text, toks) {
            const f = FG.fold(text);
            if (!toks.length || f.length !== text.length) return esc(text);
            const m = new Array(text.length).fill(false);
            toks.forEach((t) => {
                let i = f.indexOf(t);
                while (i >= 0) { for (let k = i; k < i + t.length; k++) m[k] = true; i = f.indexOf(t, i + t.length); }
            });
            let out = '';
            let on = false;
            for (let k = 0; k < text.length; k++) {
                if (m[k] && !on) { out += '<mark>'; on = true; }
                if (!m[k] && on) { out += '</mark>'; on = false; }
                out += esc(text.charAt(k));
            }
            return on ? out + '</mark>' : out;
        }

        function displayText() {
            const x = sel.options[sel.selectedIndex];
            if (!x) return '';
            return x.value === '' && !o.showEmpty ? '' : x.text;
        }

        function paint(q) {
            const found = filter(q);
            const toks = tokens(q);
            items = found.slice(0, MAX);
            if (!items.length) {
                list.innerHTML = '<li class="combo-none" role="presentation">Tidak ditemukan — coba kata lain dari nama</li>';
                active = -1;
                return;
            }
            list.innerHTML = items.map((x, i) =>
                `<li role="option" id="${list.id}-${i}" data-v="${esc(x.value)}" aria-selected="${x.value === sel.value}">${highlight(x.text, toks)}</li>`
            ).join('') + (found.length > MAX ? `<li class="combo-none" role="presentation">+${found.length - MAX} lainnya — ketik lebih spesifik</li>` : '');
            const cur = items.findIndex((x) => x.value === sel.value);
            setActive(toks.length ? 0 : Math.max(cur, 0));
        }

        function setActive(i) {
            active = i;
            $$('li[role=option]', list).forEach((li, k) => li.classList.toggle('active', k === i));
            if (i >= 0) {
                input.setAttribute('aria-activedescendant', `${list.id}-${i}`);
                const li = list.children[i];
                if (li && li.scrollIntoView) li.scrollIntoView({ block: 'nearest' });
            } else input.removeAttribute('aria-activedescendant');
        }

        function openList(q) {
            paint(q);
            list.hidden = false;
            isOpen = true;
            input.setAttribute('aria-expanded', 'true');
        }
        function closeList(revert) {
            list.hidden = true;
            isOpen = false;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            if (revert) input.value = displayText();
        }
        function pick(value) {
            const changed = sel.value !== value;
            sel.value = value;
            sync();
            closeList(false);
            if (changed) sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
        function sync() {
            input.value = displayText();
            clear.hidden = sel.value === '' || sel.options.length === 0;
        }

        // Blok seluruh teks pilihan agar langsung bisa diganti dengan mengetik (juga saat kotak sudah terfokus)
        const selectIfUntouched = () => { if (input.value === displayText()) input.select(); };
        input.addEventListener('focus', () => { selectIfUntouched(); openList(''); });
        input.addEventListener('click', () => { if (!isOpen) openList(''); selectIfUntouched(); });
        input.addEventListener('input', () => openList(input.value));
        input.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!isOpen) { openList(''); return; }
                if (items.length) setActive((active + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length);
            } else if (e.key === 'Enter') {
                if (isOpen && items[active]) { e.preventDefault(); pick(items[active].value); }
            } else if (e.key === 'Escape') {
                if (isOpen) { e.preventDefault(); e.stopPropagation(); closeList(true); }
            } else if (e.key === 'Tab') {
                closeList(true);
            }
        });
        input.addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== input) closeList(true); }, 120));
        list.addEventListener('mousedown', (e) => {
            const li = e.target.closest('li[role=option]');
            if (!li) return;
            e.preventDefault(); // jangan kehilangan fokus sebelum memilih
            pick(li.dataset.v);
        });
        clear.addEventListener('click', () => { pick(''); });

        sel._combo = { sync };
        sync();
        return sel._combo;
    }

    function syncCombos() {
        $$('select.combo-native').forEach((x) => { if (x._combo) x._combo.sync(); });
    }

    /* ---------------- Hubungan ---------------- */
    function renderRelation() {
        const box = $('#rel-result');
        const a = $('#rel-a').value;
        const b = $('#rel-b').value;
        if (!a || !b) {
            box.innerHTML = `<div class="card muted" style="text-align:center">Pilih dua orang di atas untuk melihat hubungan mereka.</div>`;
            return;
        }
        const r = FG.describeRelation(S.idx, Number(a), Number(b));
        const A = person(a), B = person(b);
        const pbox = (p) => `<div class="rel-person">${avatar(p, 'avatar-lg')}<span>${esc(p.nama_lengkap)}</span></div>`;
        box.innerHTML = `<div class="card">
            <div class="rel-line">${pbox(A)}
                ${r.term ? `<span class="rel-arrow">${ic('arrow')}</span><span class="rel-term">${esc(r.term)}</span><span class="rel-arrow">${ic('arrow')}</span>` : '<span class="rel-arrow">⋯</span>'}
                ${pbox(B)}</div>
            <p class="rel-sentence">${esc(r.text)}</p>${regionalHtml(r.daerah)}</div>${meetingChartHtml(Number(a), Number(b))}`;
        layoutConnectors($('.rel-tree-wrap', box)); // garis dihitung setelah kartu terpasang & terlihat
    }

    // Silsilah pertemuan: leluhur bersama di atas -> orang tua masing-masing -> kedua orang
    function meetingChartHtml(aId, bId) {
        const m = FG.buildMeetingChart(S.idx, aId, bId);
        if (!m) return '';

        const label = (p, branch) => {
            if (p.id === aId) return 'Orang pertama';
            if (p.id === bId) return 'Orang kedua';
            if (branch === 'both') {
                if (m.kind !== 'blood') return 'leluhur bersama';
                const t = (FG.describeRelation(S.idx, p.id, aId).term || '').replace(/^anak (laki-laki|perempuan)$/, 'anak');
                return t ? t + ' bersama' : 'leluhur bersama';
            }
            const t = FG.describeRelation(S.idx, p.id, branch === 'b' ? bId : aId).term || '';
            return /^anak (laki-laki|perempuan)$/.test(t) ? 'anak' : t;
        };
        const card = (p, branch, opts) => cardHtml(p, Object.assign({ via: label(p, branch), focus: p.id === aId || p.id === bId }, opts));

        function nodeHtml(n) {
            const isEnd = n.id === aId || n.id === bId;
            const guests = n.guests.map((g) =>
                marriageMarkHtml(g.status, g.tahun, null) +
                card(g.person, g.branch, { guest: true }));
            return `<li><div class="couple">${card(n.person, n.branch, { host: true })}${guests.join('')}</div>
                ${n.children.length ? `<ul class="dn">${n.children.map(nodeHtml).join('')}</ul>` : ''}</li>`;
        }

        const commons = m.commonIds.map((id) => esc(person(id).nama_lengkap));
        const intro = m.kind === 'blood'
            ? `Keduanya bertemu pada leluhur bersama: <strong>${commons.join(' &amp; ')}</strong>.`
            : 'Hubungan ini melalui kerabat sedarah berikut; pasangannya diletakkan di sampingnya.';
        return `<div class="card rel-meet">
            <h2>Silsilah pertemuan</h2>
            <p class="muted small">${intro}</p>
            <div class="rel-tree-wrap${T.hidePhotos ? ' no-photos' : ''}"><div class="tree forest-item"><ul>${nodeHtml(m.root)}</ul></div></div>
        </div>`;
    }

    /* ============================================================
       SUKSESI — garis penerus dari seorang pemegang
       ============================================================ */
    const SK = S.suk;

    function sukParams(over) {
        return Object.assign({ p: SK.holder || '', r: SK.rule, v: SK.view, x: SK.excl ? '1' : '0', n: String(SK.limit), ad: SK.adopt ? '1' : '0', st: SK.step ? '1' : '0' }, over || {});
    }
    function applySukParams(params) {
        if (params.p !== undefined) SK.holder = params.p;
        if (params.r && FG.successionRules().some((r) => r.id === params.r)) SK.rule = params.r;
        if (params.v) SK.view = params.v === 'tree' ? 'tree' : 'list';
        if (params.x !== undefined) SK.excl = params.x === '1';
        if (params.n !== undefined && !isNaN(Number(params.n))) SK.limit = Number(params.n);
        if (params.ad !== undefined) SK.adopt = params.ad === '1';
        if (params.st !== undefined) SK.step = params.st === '1';
    }

    const sukOpts = () => ({ includeAdopted: SK.adopt, includeStep: SK.step });

    function fillRuleSelect() {
        const sel = $('#suk-rule');
        const groups = [];
        FG.successionRules().forEach((r) => {
            let g = groups.find((x) => x.name === r.group);
            if (!g) { g = { name: r.group, items: [] }; groups.push(g); }
            g.items.push(r);
        });
        sel.innerHTML = groups.map((g) => `<optgroup label="${esc(g.name)}">${g.items.map((r) => `<option value="${r.id}">${esc(r.label)}</option>`).join('')}</optgroup>`).join('');
    }

    function syncSukControls() {
        $('#suk-person').value = SK.holder || '';
        syncCombos();
        $('#suk-rule').value = SK.rule;
        $('#suk-limit').value = String(SK.limit);
        $('#suk-excl').checked = SK.excl;
        $('#suk-adopt').checked = SK.adopt;
        $('#suk-step').checked = SK.step;
        $('#suk-v-list').setAttribute('aria-pressed', String(SK.view === 'list'));
        $('#suk-v-tree').setAttribute('aria-pressed', String(SK.view === 'tree'));
        const rule = FG.successionRules().find((r) => r.id === SK.rule);
        $('#suk-rule-desc').textContent = rule ? rule.desc : '';
    }

    function relShort(pid, rootId) {
        const t = FG.describeRelation(S.idx, pid, rootId).term || '';
        return /^anak (laki-laki|perempuan)$/.test(t) ? 'anak' : t;
    }

    function renderSuccession() {
        const box = $('#suk-result');
        const holder = SK.holder ? person(SK.holder) : null;
        if (!holder) {
            // saran: pendiri dengan keturunan terbanyak
            const founders = Array.from(S.idx.people.values())
                .filter((p) => !p.id_ayah && !p.id_ibu && S.idx.children.has(p.id))
                .map((p) => ({ p, n: FG.descendantIds(S.idx, p.id).size }))
                .sort((a, b) => b.n - a.n).slice(0, 5);
            box.innerHTML = `<div class="card onboard"><div class="big">${ic('crown')}</div>
                <p class="muted">Pilih orang pemegang takhta, gelar, atau warisan di atas${founders.length ? ', atau coba salah satu pendiri keluarga:' : '.'}</p>
                <div class="chip-list" style="justify-content:center">${founders.map((f) =>
                    `<button type="button" class="chip" data-action="suk-pick" data-id="${f.p.id}">${avatar(f.p, 'avatar-sm')}${esc(f.p.nama_lengkap)} <small>${f.n} keturunan</small></button>`).join('')}</div></div>`;
            return;
        }

        const res = FG.computeSuccession(S.idx, holder.id, SK.rule, sukOpts());
        const rule = res.rule;
        const total = res.line.length;
        const first = res.line[0];
        const hasKids = S.idx.children.has(holder.id);

        const summary = `<div class="card suk-summary">
            <div class="suk-holder">${avatar(holder, 'avatar-lg')}
                <div><div class="muted small">Pemegang</div><h2>${esc(FG.displayName(holder))}</h2>
                    <div class="badges"><span class="badge ${holder.masih_hidup ? 'badge-alive' : 'badge-dead'}">${holder.masih_hidup ? 'Masih hidup' : 'Sudah wafat'}</span>
                        <span class="badge badge-P" style="background:var(--brand-soft);color:var(--brand)">${esc(rule.label)}</span></div></div></div>
            <div class="suk-stats">
                <div><strong>${total}</strong><span>pewaris berhak</span></div>
                <div><strong>${first ? esc(first.person.nama_lengkap.split(' ').slice(0, 2).join(' ')) : '—'}</strong><span>pewaris pertama</span></div>
                ${res.excluded.length ? `<div><strong>${res.excluded.length}</strong><span>keturunan tidak berhak</span></div>` : ''}
            </div>
            ${holder.masih_hidup ? '' : '<p class="muted small suk-note">Pemegang sudah wafat, sehingga daftar ini menunjukkan para penerusnya.</p>'}
        </div>`;

        let body = '';
        if (!hasKids) {
            body = `<div class="card muted" style="text-align:center">${esc(holder.nama_lengkap)} belum memiliki keturunan tercatat.${isAdmin() ? ` <button type="button" class="btn btn-light btn-sm" data-action="add-child" data-id="${holder.id}">+ Tambah anak</button>` : ''}</div>`;
        } else if (SK.view === 'tree') {
            body = successionTreeHtml(holder);
        } else {
            body = successionListHtml(res, holder);
        }
        box.innerHTML = summary + body +
            `<p class="muted small suk-foot">Dihitung dari keturunan yang tercatat. Yang sudah wafat tidak mewarisi, tetapi keturunannya menggantikan tempatnya (hak representasi). Data yang belum lengkap (tahun lahir, anak ke-) dapat memengaruhi urutan.</p>`;
        if (SK.view === 'tree' && hasKids) layoutConnectors($('.suk-tree-wrap', box));
    }

    function pathText(e, holderId) {
        const mid = e.path.slice(0, -1).filter((id) => id !== holderId).map((id) => {
            const q = person(id);
            return esc(q.nama_lengkap.split(' ').slice(0, 2).join(' ')) + (q.masih_hidup ? '' : ' <em>(wafat)</em>');
        });
        return mid.length ? 'melalui ' + mid.join(' › ') : '';
    }

    function successionListHtml(res, holder) {
        const shown = SK.limit > 0 ? res.line.slice(0, SK.limit) : res.line;
        let html = '';
        if (!res.line.length) {
            html += `<div class="card muted" style="text-align:center">Tidak ada pewaris yang berhak menurut aturan <strong>${esc(res.rule.label)}</strong>. Coba aturan lain di atas.</div>`;
        } else {
            html += `<ol class="suc-list">${shown.map((e) => {
                const p = e.person;
                const age = FG.ageOf(p);
                const via = pathText(e, holder.id);
                return `<li class="suc-item${e.position === 1 ? ' first' : ''}" data-action="detail" data-id="${p.id}" tabindex="0">
                    <span class="suc-rank" aria-label="Urutan ke-${e.position}">${e.position === 1 ? ic('crown') : e.position}</span>
                    ${avatar(p)}
                    <div class="suc-main"><div class="suc-name"><strong>${esc(FG.displayName(p))}</strong>
                        <span class="badge badge-${p.jenis_kelamin}">${esc(relShort(p.id, holder.id))}</span></div>
                        <div class="muted small">${esc(FG.yearsLabel(p) || 'tahun lahir belum dicatat')}${age !== null ? ' · ' + age + ' th' : ''}${via ? ' · ' + via : ''}</div></div>
                    <span class="suc-pos muted small">ke-${e.position}</span></li>`;
            }).join('')}</ol>`;
            if (shown.length < res.line.length) html += `<p class="muted small" style="margin:6px 0 0">+${res.line.length - shown.length} pewaris lainnya — ubah “Tampilkan” menjadi Semua.</p>`;
        }
        if (res.excluded.length && (SK.excl || !res.line.length)) {
            html += `<h3 class="suc-h">Tidak berhak menurut aturan ini</h3><ul class="suc-excl">${res.excluded.map((e) => `<li data-action="detail" data-id="${e.person.id}" tabindex="0">
                ${avatar(e.person, 'avatar-sm')}<div><strong>${esc(FG.displayName(e.person))}</strong><div class="muted small">${esc(e.reason)}</div></div></li>`).join('')}</ul>`;
        }
        return html;
    }

    function successionTreeHtml(holder) {
        const t = FG.buildSuccessionTree(S.idx, holder.id, SK.rule, SK.excl, sukOpts());
        const limit = SK.limit > 0 ? SK.limit : Infinity;
        function nodeHtml(n) {
            const p = n.person;
            const dim = !n.rank && !n.dead && !!n.reason;
            const via = n.id === holder.id ? 'pemegang' : relShort(p.id, holder.id);
            const showRank = n.rank && n.rank <= limit ? n.rank : null;
            const title = n.reason ? ` title="${esc(n.reason)}"` : '';
            return `<li${title}><div class="couple">${cardHtml(p, { host: true, via, rank: showRank, dim })}</div>
                ${n.children.length ? `<ul class="dn">${n.children.map(nodeHtml).join('')}</ul>` : ''}</li>`;
        }
        return `<div class="card suk-tree-card"><p class="muted small" style="margin:0 0 6px">Angka pada kartu = urutan suksesi. Kartu putus-putus = sudah wafat (hanya sebagai penghubung)${SK.excl ? '; kartu redup = tidak berhak' : ''}.</p>
            <div class="rel-tree-wrap suk-tree-wrap${T.hidePhotos ? ' no-photos' : ''}"><div class="tree forest-item"><ul>${nodeHtml(t.root)}</ul></div></div></div>`;
    }

    /* ============================================================
       BAGAN SILSILAH
       ============================================================ */
    const T = S.tree;

    const OPT_IDS = { anc: 'opt-anc', desc: 'opt-desc', sib: 'opt-sib', sp: 'opt-sp' };
    const b01 = (v) => (v ? '1' : '0');

    // Opsi isi bagan dibawa di URL (#/silsilah?root=5&anc=1&desc=1&sib=0&sp=0) sehingga bisa dibagikan
    function treeParams(rootOverride) {
        const root = rootOverride !== undefined ? rootOverride : T.rootId;
        return { root: root || '', anc: b01(T.opts.anc), desc: b01(T.opts.desc), sib: b01(T.opts.sib), sp: b01(T.opts.sp) };
    }
    function applyOptParams(params) {
        if (params.mode && params.anc === undefined && params.desc === undefined) { // tautan lama
            T.opts.anc = params.mode === 'anc';
            T.opts.desc = params.mode !== 'anc';
        }
        Object.keys(OPT_IDS).forEach((k) => { if (params[k] !== undefined) T.opts[k] = params[k] === '1'; });
    }

    function syncTreeControls() {
        $('#select-root').value = T.rootId || '';
        syncCombos();
        const hasRoot = !!T.rootId;
        Object.keys(OPT_IDS).forEach((k) => {
            const b = $('#' + OPT_IDS[k]);
            b.setAttribute('aria-pressed', String(!!T.opts[k]));
            b.disabled = !hasRoot;
            b.title = hasRoot ? '' : 'Pilih orang pada “Mulai dari” untuk memakai opsi ini';
        });
    }

    function cardHtml(p, opts) {
        const o = opts || {};
        const cls = ['person-card', 'g-' + p.jenis_kelamin];
        if (!p.masih_hidup) cls.push('deceased');
        if (o.guest) cls.push('guest');
        if (o.focus) cls.push('focus');
        if (o.dim) cls.push('dim');
        if (p.foto_url) cls.push('has-photo');
        const years = FG.yearsLabel(p);
        const age = p.masih_hidup ? FG.ageOf(p) : null;
        const gelar = [p.gelar_depan, p.gelar_belakang].filter(Boolean).join(' · ');
        const band = (o.via ? `<span class="via">${esc(o.via)}</span>` : '') + (o.links || '');
        // Kartu: [foto] [gelar / nama / tahun] lalu pita keterangan di bawah. data-b = warna cabang (gaya poster)
        return `<button type="button" class="${cls.join(' ')}" data-action="detail" data-id="${p.id}" data-pid="${p.id}"${o.host ? ' data-host="1"' : ''}${o.branch ? ` data-b="${o.branch}"` : ''}
                aria-label="${esc(FG.displayName(p))}${years ? ', ' + esc(years) : ''}">
            ${o.rank ? `<span class="rank${o.rank === 1 ? ' first' : ''}" title="Urutan suksesi ke-${o.rank}">${o.rank}</span>` : ''}
            ${avatar(p)}
            <span class="pbody">
                ${gelar ? `<span class="ptitle">${esc(gelar)}</span>` : ''}
                <span class="pname">${esc(p.nama_lengkap)}</span>
                <span class="pyears">${esc(years)}${age !== null ? ' · ' + age + ' th' : ''}${p.masih_hidup ? '' : ' †'}</span>
            </span>
            ${band ? `<span class="pband">${band}</span>` : ''}
        </button>`;
    }

    function countDesc(n) { return n.children.reduce((s, c) => s + 1 + countDesc(c), 0); }
    function countAnc(n) { return n.parents.reduce((s, c) => s + 1 + countAnc(c), 0); }

    let chartNodeIds = new Set(); // orang yang punya "kotak keluarga" sendiri pada bagan yang sedang tampil
    let labelRoot = null;         // orang yang dipilih pada "Mulai dari": label kartu dihitung relatif terhadapnya
    const labelCache = new Map();

    // "kakek", "kakek buyut", "adik perempuan", "anak", "cucu", ... relatif terhadap orang yang dipilih
    function relLabel(pid) {
        if (!labelRoot || pid === labelRoot) return '';
        if (labelCache.has(pid)) return labelCache.get(pid);
        const r = FG.describeRelation(S.idx, pid, labelRoot);
        let t = r.term || '';
        if (/^anak (laki-laki|perempuan)$/.test(t)) t = 'anak'; // "anak laki-laki" -> "anak"
        labelCache.set(pid, t);
        return t;
    }

    // Pendamping yang juga punya kotak keluarga sendiri di bagan ini: beri tautan untuk melompat ke sana
    function guestOriginLink(p) {
        if (!chartNodeIds.has(p.id)) return '';
        const label = p.id_ayah || p.id_ibu ? 'keluarga asal' : 'keluarga lain';
        return `<span class="lnk" data-action="jump-person" data-id="${p.id}" title="Orang ini juga tampil di kotak keluarganya sendiri — klik untuk melompat">${ic('jump')}${label}</span>`;
    }

    // Ikon cincin bertaut = menikah, cincin terpisah = bercerai (dengan tahun)
    function marriageMarkHtml(status, tahun, tahunCerai) {
        if (status === 'cerai') {
            const t = (tahun != null || tahunCerai != null) ? `${tahun != null ? tahun : '?'}–${tahunCerai != null ? tahunCerai : '?'}` : '';
            return `<span class="marriage-mark divorced" title="Bercerai${tahunCerai != null ? ' tahun ' + tahunCerai : ''}">${ic('rings-broken')}${t ? `<small>${t}</small>` : ''}</span>`;
        }
        return `<span class="marriage-mark" title="Menikah${tahun ? ' tahun ' + tahun : ''}">${ic('rings')}${tahun ? `<small>${tahun}</small>` : ''}</span>`;
    }

    // Warna cabang (gaya poster): baris teratas memakai warna akar, tiap anaknya membuka cabang berwarna
    // sendiri yang diwarisi seluruh keturunannya. Pasangan yang menikah masuk berwarna netral.
    const BRANCHES = ['blue', 'yellow', 'green', 'orange', 'purple', 'pink', 'red'];
    function childBranch(i, own) {
        const pool = BRANCHES.filter((b) => b !== own);
        return pool[i % pool.length];
    }

    function descNodeHtml(node, parent, branch, depth) {
        const host = node.person;
        const b = branch || 'blue';
        const d = depth || 0;
        let viaText = '';
        if (labelRoot) {
            viaText = relLabel(node.id);
        } else if (parent && node.via) {
            const needed = parent.spouses.length > 1 || !parent.spouses.some((s) => s.person.id === node.via);
            const vp = person(node.via);
            if (needed && vp) viaText = 'anak dari ' + (vp.nama_panggilan || vp.nama_lengkap.split(' ')[0]);
        }
        // anak yang sudah tampil di cabang lain pada bagan ini (mis. kerabat menikah satu sama lain)
        const skipped = node.skipped.length
            ? `<span class="lnk" data-action="jump-person" data-id="${node.skipped[0]}" title="Anak-anak pasangan ini sudah tampil di cabang lain — klik untuk melompat">${ic('jump')}${node.skipped.length} anak di cabang lain</span>` : '';

        if (!labelRoot && parent) { // mode semua keluarga: tandai anak angkat / tiri
            const lt = FG.linkType(host, parent.id);
            if (lt !== 'kandung') viaText = [viaText, lt].filter(Boolean).join(' · ');
        }
        const hostCard = cardHtml(host, { host: true, via: viaText, links: skipped, branch: b });
        const guests = node.spouses.map((s) => ({
            mark: marriageMarkHtml(s.status, s.tahun_menikah, s.tahun_cerai),
            card: cardHtml(s.person, { guest: true, via: labelRoot ? relLabel(s.person.id) : '', links: guestOriginLink(s.person), branch: 'neutral' }),
            gender: s.person.jenis_kelamin,
        }));
        let couple;
        if (host.jenis_kelamin === 'P' && guests.length === 1 && guests[0].gender === 'L') {
            couple = guests[0].card + guests[0].mark + hostCard; // suami di kiri, istri di kanan
        } else {
            couple = hostCard + guests.map((g) => g.mark + g.card).join('');
        }

        const collapsed = T.collapsed.has(node.id);
        const hasKids = node.children.length > 0;
        // anak angkat / tiri: garis ke induk putus-putus
        const notBlood = parent && FG.linkType(host, parent.id) !== 'kandung';
        const liCls = [collapsed && hasKids ? 'collapsed' : '', notBlood ? 'adopt' : ''].filter(Boolean).join(' ');
        return `<li data-node="${node.id}" data-b="${b}"${liCls ? ` class="${liCls}"` : ''}>
            <div class="couple">${couple}</div>
            ${hasKids ? `<button type="button" class="branch-toggle" data-action="toggle-branch" data-id="${node.id}" aria-expanded="${!collapsed}" aria-label="Buka/tutup ${node.children.length} anak">
                <span class="chev">${ic('chevron')}</span>${countDesc(node)}</button>
            <ul class="dn">${node.children.map((c, i) => descNodeHtml(c, node, d === 0 ? childBranch(i, b) : b, d + 1)).join('')}</ul>` : ''}
        </li>`;
    }

    // Leluhur: tiap orang di atas anaknya; ayah & ibu sejajar di baris yang sama
    function pedNodeHtml(node, branch) {
        const b = branch || (node.person.jenis_kelamin === 'P' ? 'purple' : 'green'); // garis ayah hijau, garis ibu ungu
        const via = [relLabel(node.id), node.repeat ? 'sudah tampil di tempat lain' : ''].filter(Boolean).join(' · ');
        const again = node.repeat
            ? `<span class="lnk" data-action="jump-person" data-id="${node.id}" title="Orang ini sudah tampil di jalur lain — klik untuk melompat">${ic('jump')}lihat</span>` : '';
        const has = node.parents.length > 0;
        const collapsed = !node.repeat && T.collapsed.has(node.id);
        return `<li${node.repeat ? '' : ` data-node="${node.id}"`} data-b="${b}" class="pl${collapsed && has ? ' collapsed' : ''}">
            <div class="couple">${cardHtml(node.person, { host: true, via, links: again, branch: b })}</div>
            ${has ? `<button type="button" class="branch-toggle" data-action="toggle-branch" data-id="${node.id}" aria-expanded="${!collapsed}" aria-label="Buka/tutup leluhur">
                <span class="chev">${ic('chevron')}</span>${countAnc(node)}</button>
            <ul class="up">${node.parents.map((c) => pedNodeHtml(c, b)).join('')}${wedPill(node)}</ul>` : ''}
        </li>`;
    }
    function wedPill(node) {
        return node.wed ? `<span class="wed" title="${node.wed.status === 'cerai' ? 'Kedua orang tua bercerai' : 'Pernikahan kedua orang tua'}">${ic(node.wed.status === 'cerai' ? 'rings-broken' : 'rings')}${node.wed.tahun ? ' ' + node.wed.tahun : ''}</span>` : '';
    }

    function renderTree() {
        const canvas = $('#tree-canvas');
        T.dirty = false;
        if (!S.idx.people.size) {
            canvas.innerHTML = `<div class="onboard" style="width:420px"><div class="big">${ic('sprout')}</div><p class="muted">Belum ada data untuk ditampilkan.</p>
                ${isAdmin() ? '<button class="btn btn-primary" data-action="add-person">+ Tambah anggota pertama</button>' : ''}</div>`;
            return;
        }
        labelCache.clear();
        const rid = T.rootId && person(T.rootId) ? T.rootId : null;
        labelRoot = rid;
        if (rid) {
            // Orang dipilih: leluhur / keturunan / saudara / pasangan dapat dihidupkan bersamaan
            const o = T.opts;
            const chart = FG.buildFocalChart(S.idx, rid, { ancestors: o.anc, descendants: o.desc, siblings: o.sib, spouses: o.sp });
            T.focusId = chart.focusId;
            chartNodeIds = chart.nodeIds;
            const up = chart.up
                ? `<ul class="up">${chart.up.parents.map((n) => pedNodeHtml(n)).join('')}${wedPill(chart.up)}</ul>` : '';
            canvas.innerHTML = `<div class="forest"><div class="tree focal forest-item">${up}
                <ul class="dn kids${chart.up ? '' : ' nolink'}">${chart.kids.map((k) => descNodeHtml(k, null, 'blue', 0)).join('')}</ul></div></div>`;
        } else {
            const t = FG.buildDescendantTree(S.idx, null);
            T.focusId = null;
            chartNodeIds = t.nodeIds;
            // Pita nama keluarga (nama dokumen) di puncak bagan; tersambung ke akar bila hanya ada satu pohon
            const one = t.roots.length === 1;
            const house = S.dok ? `<div class="house${one ? ' linked' : ''}"><span class="house-pill">${esc(S.dok.nama)}</span></div>` : '';
            canvas.innerHTML = `${one ? '' : house}<div class="forest">${t.roots.map((r, i) =>
                `<div class="tree forest-item">${one ? house : ''}<ul>${descNodeHtml(r, null, BRANCHES[i % BRANCHES.length], 0)}</ul></div>`).join('')}</div>`;
        }
        canvas.classList.toggle('no-photos', !!T.hidePhotos);
        canvas.classList.toggle('color-branch', T.colorBy === 'cabang');
        if (T.focusId) $$(`.person-card[data-pid="${T.focusId}"]`, canvas).forEach((c) => c.classList.add('focus'));
        layoutConnectors();
    }

    /* Hitung posisi konektor: garis turun ke anak harus tepat di tengah KARTU anak itu
       (bukan di tengah pasangannya). Diukur dari tata letak sebenarnya. */
    function layoutConnectors(container) {
        const canvas = container && container.nodeType === 1 ? container : $('#tree-canvas');
        if (!canvas || !canvas.offsetWidth) return;
        $$('li', canvas).forEach((li) => {
            const host = $(':scope > .couple > .person-card[data-host]', li);
            if (!host || !li.offsetWidth) return;
            const a = host.offsetLeft + host.offsetWidth / 2 - li.offsetWidth / 2;
            li.style.setProperty('--a', a.toFixed(1) + 'px');
        });
        // Garis dari pita nama keluarga turun tepat ke kartu akar
        $$('.house.linked', canvas).forEach((h) => {
            const li = h.parentElement && $(':scope > ul > li', h.parentElement);
            if (li) h.style.setProperty('--a', li.style.getPropertyValue('--a') || '0px');
        });
        $$('ul.dn, ul.up', canvas).forEach((ul) => {
            if (!ul.offsetWidth) return; // cabang sedang diringkas
            const stem = ul.offsetWidth / 2;
            let l = stem, r = stem;
            Array.from(ul.children).filter((c) => c.tagName === 'LI').forEach((c) => {
                const a = parseFloat(c.style.getPropertyValue('--a')) || 0;
                const x = c.offsetLeft + c.offsetWidth / 2 + a;
                l = Math.min(l, x); r = Math.max(r, x);
            });
            ul.style.setProperty('--bl', l.toFixed(1) + 'px');
            ul.style.setProperty('--bw', (r - l).toFixed(1) + 'px');
        });
    }

    /* ---- layar penuh ----
       Bagan (beserta bilah alat & legenda) menutupi seluruh jendela lewat kelas html.tree-fs, lalu browser diminta
       masuk mode layar penuh untuk seluruh halaman. Yang dibuat layar penuh adalah dokumen, bukan bagannya saja,
       supaya kartu detail & dialog tetap tampil di atasnya. Browser tanpa Fullscreen API (mis. Safari iPhone)
       tetap mendapat tampilan memenuhi jendela. */
    function setTreeFullscreen(on) {
        const root = document.documentElement;
        if (on === root.classList.contains('tree-fs')) return;
        root.classList.toggle('tree-fs', on);
        const btn = $('#btn-fullscreen');
        btn.setAttribute('aria-pressed', String(on));
        btn.setAttribute('aria-label', on ? 'Keluar dari layar penuh' : 'Layar penuh');
        btn.title = on ? 'Keluar dari layar penuh (F / Esc)' : 'Layar penuh (F)';
        const fsEl = document.fullscreenElement || document.webkitFullscreenElement;
        if (on && !fsEl) {
            const req = root.requestFullscreen || root.webkitRequestFullscreen;
            if (req) { try { const r = req.call(root); if (r && r.catch) r.catch(() => {}); } catch (e) { /* cukup memenuhi jendela */ } }
        } else if (!on && fsEl) {
            const exit = document.exitFullscreen || document.webkitExitFullscreen;
            if (exit) { try { const r = exit.call(document); if (r && r.catch) r.catch(() => {}); } catch (e) { /* abaikan */ } }
        }
        // ukuran area bagan berubah: tunggu tata letak baru, lalu sesuaikan
        requestAnimationFrame(() => requestAnimationFrame(() => { layoutConnectors(); fitTree(); }));
    }
    function setupTreeFullscreen() {
        const sync = () => { // keluar lewat Esc/tombol browser -> kembalikan tampilan biasa
            if (!(document.fullscreenElement || document.webkitFullscreenElement)) setTreeFullscreen(false);
        };
        document.addEventListener('fullscreenchange', sync);
        document.addEventListener('webkitfullscreenchange', sync);
        document.addEventListener('keydown', (e) => {
            if (S.route !== 'silsilah' || topModal() || e.ctrlKey || e.metaKey || e.altKey) return;
            const t = e.target;
            if (t && (t.isContentEditable || /^(INPUT|SELECT|TEXTAREA)$/.test(t.tagName))) return;
            const on = document.documentElement.classList.contains('tree-fs');
            if (e.key === 'f' || e.key === 'F') { e.preventDefault(); setTreeFullscreen(!on); }
            else if (e.key === 'Escape' && on) { e.preventDefault(); setTreeFullscreen(false); } // tanpa Fullscreen API
        });
    }

    /* ---- pan & zoom ---- */
    const vp = () => $('#tree-viewport');
    const canvasEl = () => $('#tree-canvas');
    const clamp = (v, a, b) => Math.min(b, Math.max(a, v));

    function applyTransform(animate) {
        const c = canvasEl();
        c.classList.toggle('animating', !!animate);
        c.style.transform = `translate(${T.x}px, ${T.y}px) scale(${T.scale})`;
        $('#zoom-label').textContent = Math.round(T.scale * 100) + '%';
        if (animate) setTimeout(() => c.classList.remove('animating'), 400);
    }

    // full=true: muat seluruh bagan (tombol "Sesuaikan"); selain itu jaga agar kartu tetap terbaca di layar sempit
    function fitTree(full) {
        const v = vp(), c = canvasEl();
        const vw = v.clientWidth, vh = v.clientHeight;
        const cw = c.offsetWidth, ch = c.offsetHeight;
        if (!cw || !vw) return;
        let s = Math.min(vw / cw, vh / ch, 1); // muat lebar DAN tinggi (bagan leluhur bisa tinggi)
        const floor = full === true ? 0.15 : (vw < 600 ? 0.55 : 0.3);
        s = Math.max(s, floor);
        T.scale = s;
        T.x = Math.max(0, (vw - cw * s) / 2);
        T.y = ch * s < vh ? Math.max(0, (vh - ch * s) / 3) : 0;
        applyTransform(false);
    }

    function zoomAt(factor, clientX, clientY) {
        const r = vp().getBoundingClientRect();
        const px = (clientX === undefined ? r.left + r.width / 2 : clientX) - r.left;
        const py = (clientY === undefined ? r.top + r.height / 2 : clientY) - r.top;
        const ns = clamp(T.scale * factor, 0.2, 2.5);
        const k = ns / T.scale;
        T.x = px - (px - T.x) * k;
        T.y = py - (py - T.y) * k;
        T.scale = ns;
        applyTransform(false);
    }

    function focusPerson(id, preferCard) {
        const canvas = canvasEl();
        let cards = $$(`.person-card[data-pid="${id}"]`, canvas);
        if (!cards.length) return false;
        // buka cabang yang menutupi kartu ini
        cards.forEach((card) => {
            let li = card.closest('li');
            while (li) {
                if (li.classList.contains('collapsed')) { li.classList.remove('collapsed'); T.collapsed.delete(Number(li.dataset.node)); }
                li = li.parentElement ? li.parentElement.closest('li') : null;
            }
        });
        $$('.person-card.focus', canvas).forEach((c) => c.classList.remove('focus'));
        cards.forEach((c) => c.classList.add('focus'));
        layoutConnectors();
        const target = preferCard && cards.includes(preferCard) ? preferCard : cards[0];
        const v = vp().getBoundingClientRect();
        const r = target.getBoundingClientRect();
        T.x += v.left + v.width / 2 - (r.left + r.width / 2);
        T.y += v.top + v.height / 2 - (r.top + r.height / 2);
        applyTransform(true);
        return true;
    }

    function goToPerson(id) {
        if (S.route !== 'silsilah') { go('silsilah', { focus: id }); return; }
        if (!$(`.person-card[data-pid="${id}"]`, canvasEl())) {
            T.rootId = null;
            syncTreeControls(); renderTree(); fitTree();
        }
        focusPerson(id);
    }

    function setupTreeInteractions() {
        const v = vp();
        const pointers = new Map();
        let drag = null, pinch = null, suppress = false;

        v.addEventListener('pointerdown', (e) => {
            if (e.pointerType === 'mouse' && e.button !== 0) return;
            pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (pointers.size === 1) drag = { sx: e.clientX, sy: e.clientY, ox: T.x, oy: T.y, moved: false };
            if (pointers.size === 2) {
                const [a, b] = Array.from(pointers.values());
                pinch = { d: Math.hypot(a.x - b.x, a.y - b.y) };
                if (drag) drag.moved = true;
            }
        });
        v.addEventListener('pointermove', (e) => {
            if (!pointers.has(e.pointerId)) return;
            pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (pointers.size === 2 && pinch) {
                const [a, b] = Array.from(pointers.values());
                const d = Math.hypot(a.x - b.x, a.y - b.y);
                if (pinch.d > 0) zoomAt(d / pinch.d, (a.x + b.x) / 2, (a.y + b.y) / 2);
                pinch.d = d;
                return;
            }
            if (!drag) return;
            const dx = e.clientX - drag.sx, dy = e.clientY - drag.sy;
            if (!drag.moved && Math.hypot(dx, dy) > 6) {
                drag.moved = true;
                v.classList.add('dragging');
                try { v.setPointerCapture(e.pointerId); } catch (err) { /* abaikan */ }
            }
            if (drag.moved && pointers.size === 1) { T.x = drag.ox + dx; T.y = drag.oy + dy; applyTransform(false); }
        });
        const end = (e) => {
            pointers.delete(e.pointerId);
            if (drag && drag.moved) { suppress = true; setTimeout(() => { suppress = false; }, 0); }
            if (pointers.size < 2) pinch = null;
            if (pointers.size === 0) { drag = null; v.classList.remove('dragging'); }
        };
        v.addEventListener('pointerup', end);
        v.addEventListener('pointercancel', end);
        // klik yang berasal dari geseran tidak boleh membuka detail
        v.addEventListener('click', (e) => { if (suppress) { e.stopPropagation(); e.preventDefault(); } }, true);

        v.addEventListener('wheel', (e) => {
            e.preventDefault();
            if (e.ctrlKey || e.metaKey) zoomAt(e.deltaY < 0 ? 1.1 : 0.9, e.clientX, e.clientY);
            else { T.x -= e.deltaX; T.y -= e.deltaY; applyTransform(false); }
        }, { passive: false });

        v.addEventListener('keydown', (e) => {
            const step = 60;
            const keys = { ArrowLeft: () => { T.x += step; }, ArrowRight: () => { T.x -= step; }, ArrowUp: () => { T.y += step; }, ArrowDown: () => { T.y -= step; } };
            if (keys[e.key]) { e.preventDefault(); keys[e.key](); applyTransform(false); }
            else if (e.key === '+' || e.key === '=') zoomAt(1.15);
            else if (e.key === '-') zoomAt(0.87);
            else if (e.key === '0') fitTree(true);
        });

        // Arahkan kursor ke satu kartu -> kartu orang yang sama di keluarga lain ikut disorot
        const canvas = canvasEl();
        let echoOf = null;
        const clearEcho = () => { $$('.person-card.echo', canvas).forEach((c) => c.classList.remove('echo')); echoOf = null; };
        canvas.addEventListener('mouseover', (e) => {
            const card = e.target.closest('.person-card');
            if (!card || card === echoOf) return;
            clearEcho();
            echoOf = card;
            $$(`.person-card[data-pid="${card.dataset.pid}"]`, canvas).forEach((c) => { if (c !== card) c.classList.add('echo'); });
        });
        canvas.addEventListener('mouseleave', clearEcho);

        // Cetak: sesuaikan skala agar muat satu halaman lebar
        let saved = null;
        window.addEventListener('beforeprint', () => {
            if (S.route !== 'silsilah') return;
            const c = canvasEl();
            saved = c.style.transform;
            const s = Math.min(1, 1000 / Math.max(1, c.offsetWidth));
            c.style.transform = `scale(${s})`;
            c.style.transformOrigin = '0 0';
        });
        window.addEventListener('afterprint', () => { if (saved !== null) { canvasEl().style.transform = saved; saved = null; } });
        window.addEventListener('resize', debounce(() => { if (S.route === 'silsilah') fitTree(); }, 250));
    }

    function toggleBranch(id) {
        const lis = $$(`#tree-canvas li[data-node="${id}"]`);
        if (!lis.length) return;
        const nowCollapsed = !lis[0].classList.contains('collapsed');
        lis.forEach((li) => { // orang yang sama bisa tampil di beberapa pohon: ringkas/buka bersamaan
            li.classList.toggle('collapsed', nowCollapsed);
            const btn = $(':scope > .branch-toggle', li);
            if (btn) btn.setAttribute('aria-expanded', String(!nowCollapsed));
        });
        if (nowCollapsed) T.collapsed.add(Number(id)); else T.collapsed.delete(Number(id));
        layoutConnectors();
    }

    function setAllBranches(collapse) {
        T.collapsed.clear();
        $$('#tree-canvas li').forEach((li) => {
            const hasKids = !!$(':scope > ul', li);
            const isRoot = !li.parentElement.closest('li');
            const doCollapse = collapse && hasKids && !isRoot;
            li.classList.toggle('collapsed', doCollapse);
            if (doCollapse) T.collapsed.add(Number(li.dataset.node));
            const btn = $(':scope > .branch-toggle', li);
            if (btn) btn.setAttribute('aria-expanded', String(!doCollapse));
        });
        layoutConnectors();
    }

    /* ---- pencarian di bagan ---- */
    function setupTreeSearch() {
        const input = $('#tree-search'), list = $('#tree-suggest');
        let items = [], active = -1;
        const close = () => { list.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; };
        const choose = (id) => { close(); input.value = ''; goToPerson(id); };
        const paint = () => {
            $$('li', list).forEach((li, i) => li.setAttribute('aria-selected', String(i === active)));
        };
        input.addEventListener('input', () => {
            items = FG.searchPeople(S.idx, input.value, 8);
            if (!input.value.trim()) { close(); return; }
            list.innerHTML = items.length ? items.map((p, i) => `<li role="option" data-id="${p.id}" id="sg-${i}" aria-selected="false">${avatar(p, 'avatar-sm')}<span>${esc(FG.personLabel(p))}</span></li>`).join('')
                : '<li class="none">Tidak ditemukan</li>';
            list.hidden = false; input.setAttribute('aria-expanded', 'true'); active = items.length ? 0 : -1; paint();
        });
        input.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown' && items.length) { e.preventDefault(); active = (active + 1) % items.length; paint(); }
            else if (e.key === 'ArrowUp' && items.length) { e.preventDefault(); active = (active - 1 + items.length) % items.length; paint(); }
            else if (e.key === 'Enter' && items[active]) { e.preventDefault(); choose(items[active].id); }
            else if (e.key === 'Escape') close();
        });
        list.addEventListener('mousedown', (e) => {
            const li = e.target.closest('li[data-id]');
            if (li) { e.preventDefault(); choose(Number(li.dataset.id)); }
        });
        input.addEventListener('blur', () => setTimeout(close, 120));
    }

    /* ============================================================
       MODAL
       ============================================================ */
    const modalStack = [];
    function openModal(id) {
        const m = $('#' + id);
        modalStack.push({ id, opener: document.activeElement });
        m.classList.add('open');
        m.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
        const first = $('[data-autofocus]', m) || $('input, select, button', m);
        setTimeout(() => first && first.focus(), 30);
    }
    function closeModal(id) {
        const m = $('#' + id);
        m.classList.remove('open');
        m.setAttribute('aria-hidden', 'true');
        const i = modalStack.map((s) => s.id).lastIndexOf(id);
        if (i >= 0) {
            const [{ opener }] = modalStack.splice(i, 1);
            if (opener && document.contains(opener) && !modalStack.length) { try { opener.focus(); } catch (e) { /* abaikan */ } }
        }
        if (!modalStack.length) document.body.classList.remove('modal-open');
    }
    function topModal() { return modalStack.length ? modalStack[modalStack.length - 1].id : null; }

    function setupModals() {
        document.addEventListener('keydown', (e) => {
            const id = topModal();
            if (!id) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                if (id === 'modal-confirm') $('#confirm-no').click(); else closeModal(id);
            } else if (e.key === 'Tab') { // jebakan fokus
                const m = $('#' + id);
                const f = $$('a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled])', m).filter((el) => el.offsetParent !== null);
                if (!f.length) return;
                const first = f[0], last = f[f.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        });
        $$('.modal').forEach((m) => {
            m.addEventListener('mousedown', (e) => {
                if (e.target === m && !m.hasAttribute('data-static')) closeModal(m.id);
            });
        });
        $$('[data-close]').forEach((b) => b.addEventListener('click', () => closeModal(b.closest('.modal').id)));
    }

    function confirmDialog(opts) {
        return new Promise((resolve) => {
            $('#confirm-title').textContent = opts.title;
            $('#confirm-body').innerHTML = opts.html;
            const yes = $('#confirm-yes'), no = $('#confirm-no');
            yes.textContent = opts.confirmText || 'Ya';
            no.hidden = !!opts.single; // dialog informasi: hanya tombol OK
            yes.className = 'btn ' + (opts.danger === false ? 'btn-primary' : 'btn-danger');
            const done = (v) => { yes.onclick = no.onclick = null; closeModal('modal-confirm'); resolve(v); };
            yes.onclick = () => done(true);
            no.onclick = () => done(false);
            openModal('modal-confirm');
        });
    }

    /* ============================================================
       FORM ORANG
       ============================================================ */
    const fo = {}; // cache elemen form
    function cacheFormEls() {
        ['id', 'gelar-depan', 'gelar-belakang', 'nama-lengkap', 'nama-panggilan', 'tahun-lahir', 'anak-ke', 'masih-hidup', 'tahun-wafat',
            'id-ayah', 'id-ibu', 'hub-ayah', 'hub-ibu', 'parent-any', 'alamat', 'catatan', 'foto', 'foto-preview',
            'hari-lahir', 'bulan-lahir', 'tempat-lahir', 'lahir-kira', 'hari-wafat', 'bulan-wafat', 'tempat-wafat', 'wafat-kira'].forEach((k) => { fo[k] = $('#f-' + k); });
        fo.preview = $('#foto-preview');
    }

    let formState = { hapusFoto: false, anakAuto: false, editing: null };

    function showFormError(boxId, msg) {
        const b = $('#' + boxId);
        if (!msg) { b.hidden = true; return; }
        b.textContent = msg; b.hidden = false;
        b.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    function setPreview(p, objectUrl) {
        const pv = fo.preview;
        const url = objectUrl || (p && p.foto_url && !formState.hapusFoto ? p.foto_url : null);
        pv.className = 'avatar avatar-lg photo-preview' + (p ? ' g-' + (selectedJk() || p.jenis_kelamin) : '');
        pv.style.cssText = url ? `background:url("${url.replace(/"/g, '%22')}") center/cover;color:transparent` : '';
        pv.textContent = url ? '' : (p ? initials(p) : '?');
        $('#btn-hapus-foto').hidden = !url;
    }

    const selectedJk = () => { const r = $('input[name="jk"]:checked'); return r ? r.value : ''; };

    function parentOptions(excludeIds, gender, selected, any) {
        const list = sortedPeople().filter((p) => (any || p.jenis_kelamin === gender) && !excludeIds.has(p.id));
        return `<option value="">— tidak diketahui / belum ada —</option>` +
            list.map((p) => `<option value="${p.id}"${p.id === selected ? ' selected' : ''}>${esc(FG.personLabel(p))}</option>`).join('');
    }

    function buildParentLists(selAyah, selIbu) {
        const exclude = new Set();
        const pid = formState.editing;
        if (pid) { exclude.add(pid); FG.descendantIds(S.idx, pid).forEach((d) => exclude.add(d)); }
        const any = fo['parent-any'].checked;
        fo['id-ayah'].innerHTML = parentOptions(exclude, 'L', selAyah, any);
        fo['id-ibu'].innerHTML = parentOptions(exclude, 'P', selIbu, any);
    }
    // pilihan "kandung/angkat/tiri" hanya muncul bila orang tuanya dipilih
    function syncHubSelects() {
        fo['hub-ayah'].hidden = !fo['id-ayah'].value;
        fo['hub-ibu'].hidden = !fo['id-ibu'].value;
    }

    function updateAnakHint() {
        const a = fo['id-ayah'].value, i = fo['id-ibu'].value;
        const hint = $('#anak-hint');
        if (!a && !i) { hint.hidden = true; return; }
        const sug = FG.suggestAnakKe(S.idx, a ? Number(a) : null, i ? Number(i) : null, formState.editing);
        if (sug) {
            hint.textContent = `Disarankan: anak ke-${sug} (berdasarkan saudara yang sudah tercatat)`;
            hint.hidden = false;
            if (!fo['anak-ke'].value || formState.anakAuto) { fo['anak-ke'].value = sug; formState.anakAuto = true; }
        }
    }

    function openPersonForm(id, prefill) {
        if (!isAdmin()) { openLogin(); return; }
        cacheFormEls();
        const p = id ? person(id) : null;
        formState = { hapusFoto: false, anakAuto: false, editing: id || null };
        showFormError('form-orang-error', '');
        $('#form-orang').reset();
        const pre = prefill || {};

        $('#modal-orang-title').textContent = p ? 'Ubah data anggota' : 'Tambah anggota';
        fo.id.value = p ? p.id : '';
        fo['gelar-depan'].value = p ? p.gelar_depan || '' : '';
        fo['gelar-belakang'].value = p ? p.gelar_belakang || '' : '';
        fo['nama-lengkap'].value = p ? p.nama_lengkap : '';
        fo['nama-panggilan'].value = p ? p.nama_panggilan || '' : '';
        fo['tahun-lahir'].value = p && p.tahun_lahir != null ? p.tahun_lahir : '';
        fo['anak-ke'].value = p && p.anak_ke != null ? p.anak_ke : '';
        fo['masih-hidup'].checked = p ? p.masih_hidup : true;
        fo['tahun-wafat'].value = p && p.tahun_wafat != null ? p.tahun_wafat : '';
        ['lahir', 'wafat'].forEach((ev) => {
            fo['hari-' + ev].value = p && p['hari_' + ev] != null ? p['hari_' + ev] : '';
            fo['bulan-' + ev].value = p && p['bulan_' + ev] != null ? String(p['bulan_' + ev]) : '';
            fo['tempat-' + ev].value = p ? p['tempat_' + ev] || '' : '';
            fo[ev + '-kira'].checked = !!(p && p[ev + '_kira']);
        });
        $('#wrap-wafat').hidden = fo['masih-hidup'].checked;
        fo.alamat.value = p ? p.alamat || '' : '';
        fo.catatan.value = p ? p.catatan || '' : '';
        $$('input[name="jk"]').forEach((r) => { r.checked = !!p && r.value === p.jenis_kelamin; r.disabled = false; });

        // Jenis kelamin dikunci jika sudah menjadi orang tua/pasangan (konsisten dengan aturan server)
        const jkHint = $('#jk-hint');
        const locked = !!p && (S.idx.children.has(p.id) || S.idx.spouses.has(p.id));
        $$('input[name="jk"]').forEach((r) => { r.disabled = locked; });
        jkHint.hidden = !locked;
        jkHint.textContent = locked ? 'Tidak dapat diubah karena orang ini sudah tercatat sebagai orang tua atau pasangan.' : '';
        if (!p && pre.jk) $$('input[name="jk"]').forEach((r) => { r.checked = r.value === pre.jk; });

        // Orang tua sesama jenis: bila orang tua terpilih tidak cocok dengan jenis kelamin slotnya, tampilkan semua jenis kelamin
        const selAyah = p ? p.id_ayah : pre.ayah, selIbu = p ? p.id_ibu : pre.ibu;
        const mismatch = (selAyah && person(selAyah) && person(selAyah).jenis_kelamin !== 'L') || (selIbu && person(selIbu) && person(selIbu).jenis_kelamin !== 'P');
        fo['parent-any'].checked = !!mismatch;
        buildParentLists(selAyah, selIbu);
        fo['hub-ayah'].value = p ? p.hubungan_ayah : (pre.hub_ayah || 'kandung');
        fo['hub-ibu'].value = p ? p.hubungan_ibu : (pre.hub_ibu || 'kandung');
        syncHubSelects();
        $('#anak-hint').hidden = true;
        if (!p && (pre.ayah || pre.ibu)) updateAnakHint();

        setPreview(p, null);
        openModal('modal-orang');
    }

    function validatePerson(v) {
        const errs = [];
        if (!v.nama_lengkap) errs.push('Nama lengkap wajib diisi');
        if (!v.jenis_kelamin) errs.push('Jenis kelamin wajib dipilih');
        const lahir = v.tahun_lahir === '' ? null : Number(v.tahun_lahir);
        const wafat = v.tahun_wafat === '' ? null : Number(v.tahun_wafat);
        [['lahir', lahir], ['wafat', wafat]].forEach(([n, y]) => {
            if (y !== null && (!Number.isInteger(y) || y < 1000 || y > 2100)) errs.push('Tahun ' + n + ' harus antara 1000 dan 2100');
        });
        if (lahir !== null && wafat !== null && wafat < lahir) errs.push('Tahun wafat tidak boleh sebelum tahun lahir');
        [['lahir', lahir, v.bulan_lahir, v.hari_lahir], ['wafat', wafat, v.bulan_wafat, v.hari_wafat]].forEach(([n, y, b, h]) => {
            const bl = b === '' ? null : Number(b), hr = h === '' ? null : Number(h);
            if (hr !== null && (!Number.isInteger(hr) || hr < 1 || hr > 31)) errs.push('Tanggal ' + n + ' harus antara 1 dan 31');
            else if (hr !== null && bl === null) errs.push('Pilih bulan ' + n + ' bila tanggalnya diisi');
            else if (bl !== null && y === null) errs.push('Isi tahun ' + n + ' bila bulannya diisi');
            else if (hr !== null && y !== null && new Date(y, bl - 1, hr).getDate() !== hr) errs.push(`Tanggal ${n} ${hr} ${BULAN_PANJANG[bl - 1]} ${y} tidak ada di kalender`);
        });
        if (lahir !== null && wafat !== null && wafat === lahir && v.bulan_lahir && v.bulan_wafat) {
            const a = [Number(v.bulan_lahir), Number(v.hari_lahir || 0)], b = [Number(v.bulan_wafat), Number(v.hari_wafat || 0)];
            if (b[0] < a[0] || (b[0] === a[0] && a[1] && b[1] && b[1] < a[1])) errs.push('Tanggal wafat tidak boleh sebelum tanggal lahir');
        }
        [['Ayah', v.id_ayah], ['Ibu', v.id_ibu]].forEach(([lbl, pid]) => {
            const par = pid ? person(pid) : null;
            if (par && par.tahun_lahir != null && lahir !== null && par.tahun_lahir >= lahir) {
                errs.push(`Tahun lahir ${lbl} (${par.tahun_lahir}) harus lebih awal dari tahun lahir anaknya`);
            }
        });
        if (formState.editing && lahir !== null) {
            (S.idx.children.get(formState.editing) || []).forEach((cid) => {
                const c = person(cid);
                if (c.tahun_lahir != null && c.tahun_lahir <= lahir) errs.push(`Anaknya, ${c.nama_lengkap}, lahir tahun ${c.tahun_lahir} — tahun lahir ini tidak masuk akal`);
            });
        }
        return errs;
    }

    async function submitPerson(e) {
        e.preventDefault();
        showFormError('form-orang-error', '');
        const v = {
            nama_lengkap: fo['nama-lengkap'].value.trim(),
            jenis_kelamin: selectedJk() || ($$('input[name="jk"]').find((r) => r.disabled && r.checked) || {}).value || '',
            tahun_lahir: fo['tahun-lahir'].value.trim(),
            tahun_wafat: fo['masih-hidup'].checked ? '' : fo['tahun-wafat'].value.trim(),
            id_ayah: fo['id-ayah'].value, id_ibu: fo['id-ibu'].value,
            bulan_lahir: fo['bulan-lahir'].value, hari_lahir: fo['hari-lahir'].value.trim(),
            bulan_wafat: fo['masih-hidup'].checked ? '' : fo['bulan-wafat'].value,
            hari_wafat: fo['masih-hidup'].checked ? '' : fo['hari-wafat'].value.trim(),
        };
        const errs = validatePerson(v);
        if (errs.length) { showFormError('form-orang-error', errs.join('. ') + '.'); if (!v.nama_lengkap) fo['nama-lengkap'].focus(); return; }

        const fd = new FormData();
        fd.set('id', fo.id.value);
        fd.set('gelar_depan', fo['gelar-depan'].value.trim());
        fd.set('gelar_belakang', fo['gelar-belakang'].value.trim());
        fd.set('nama_lengkap', v.nama_lengkap);
        fd.set('nama_panggilan', fo['nama-panggilan'].value.trim());
        fd.set('jenis_kelamin', v.jenis_kelamin);
        fd.set('tahun_lahir', v.tahun_lahir);
        fd.set('anak_ke', fo['anak-ke'].value.trim());
        fd.set('masih_hidup', fo['masih-hidup'].checked ? '1' : '0');
        fd.set('tahun_wafat', v.tahun_wafat);
        fd.set('bulan_lahir', v.bulan_lahir);
        fd.set('hari_lahir', v.hari_lahir);
        fd.set('tempat_lahir', fo['tempat-lahir'].value.trim());
        fd.set('lahir_kira', fo['lahir-kira'].checked ? '1' : '0');
        fd.set('bulan_wafat', v.bulan_wafat);
        fd.set('hari_wafat', v.hari_wafat);
        fd.set('tempat_wafat', fo['masih-hidup'].checked ? '' : fo['tempat-wafat'].value.trim());
        fd.set('wafat_kira', !fo['masih-hidup'].checked && fo['wafat-kira'].checked ? '1' : '0');
        fd.set('id_ayah', v.id_ayah);
        fd.set('id_ibu', v.id_ibu);
        fd.set('hubungan_ayah', v.id_ayah ? fo['hub-ayah'].value : 'kandung');
        fd.set('hubungan_ibu', v.id_ibu ? fo['hub-ibu'].value : 'kandung');
        fd.set('alamat', fo.alamat.value.trim());
        fd.set('catatan', fo.catatan.value.trim());
        fd.set('hapus_foto', formState.hapusFoto ? '1' : '0');
        if (fo.foto.files[0]) fd.set('foto', fo.foto.files[0]);

        const btn = $('#btn-save-orang');
        btn.disabled = true; btn.textContent = 'Menyimpan…';
        try {
            const j = await api(API.orang + '?action=save', { method: 'POST', body: fd });
            closeModal('modal-orang');
            toast(j.message || 'Tersimpan');
            await refresh();
        } catch (err) {
            if (err.code === 'auth') { closeModal('modal-orang'); await loadAuth(); openLogin('Sesi Anda berakhir. Silakan masuk kembali.'); }
            else showFormError('form-orang-error', err.message);
        } finally {
            btn.disabled = false; btn.textContent = 'Simpan';
        }
    }

    function setupPersonForm() {
        cacheFormEls();
        $('#form-orang').addEventListener('submit', submitPerson);
        fo['masih-hidup'].addEventListener('change', () => {
            $('#wrap-wafat').hidden = fo['masih-hidup'].checked;
            if (!fo['masih-hidup'].checked) fo['tahun-wafat'].focus();
        });
        fo['anak-ke'].addEventListener('input', () => { formState.anakAuto = false; });
        fo['id-ayah'].addEventListener('change', () => { updateAnakHint(); syncHubSelects(); });
        fo['id-ibu'].addEventListener('change', () => { updateAnakHint(); syncHubSelects(); });
        fo['parent-any'].addEventListener('change', () => { buildParentLists(Number(fo['id-ayah'].value) || null, Number(fo['id-ibu'].value) || null); syncHubSelects(); });
        $$('input[name="jk"]').forEach((r) => r.addEventListener('change', () => { if (!fo.foto.files[0] && !formState.editing) setPreview(null); }));
        fo.foto.addEventListener('change', () => {
            const f = fo.foto.files[0];
            if (!f) { setPreview(formState.editing ? person(formState.editing) : null); return; }
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(f.type)) { toast('Format foto harus JPG, PNG, atau WEBP', true); fo.foto.value = ''; return; }
            if (f.size > 2 * 1024 * 1024) { toast('Ukuran foto maksimal 2 MB', true); fo.foto.value = ''; return; }
            formState.hapusFoto = false;
            setPreview(null, URL.createObjectURL(f));
        });
        $('#btn-hapus-foto').addEventListener('click', () => {
            formState.hapusFoto = true; fo.foto.value = '';
            setPreview(formState.editing ? person(formState.editing) : null);
            toast('Foto akan dihapus setelah disimpan');
        });
    }

    /* ============================================================
       FORM PERNIKAHAN
       ============================================================ */
    function openMarriageForm(id, prefill) {
        if (!isAdmin()) { openLogin(); return; }
        const m = id ? S.idx.marriages.find((x) => x.id === Number(id)) : null;
        const pre = prefill || {};
        showFormError('form-pernikahan-error', '');
        const list = sortedPeople();
        const opt = (sel) => `<option value="">— pilih —</option>` + list
            .map((p) => `<option value="${p.id}"${p.id === sel ? ' selected' : ''}>${esc(FG.personLabel(p))}</option>`).join('');
        $('#p-suami').innerHTML = opt(m ? m.suami : (pre.a !== undefined ? pre.a : pre.suami));
        $('#p-istri').innerHTML = opt(m ? m.istri : (pre.b !== undefined ? pre.b : pre.istri));
        $('#p-id').value = m ? m.id : '';
        $('#p-tahun').value = m && m.tahun != null ? m.tahun : '';
        $('#p-status').value = m ? m.status : 'menikah';
        $('#p-cerai').value = m && m.tahunCerai != null ? m.tahunCerai : '';
        $('#p-cerai-wrap').hidden = $('#p-status').value !== 'cerai';
        $('#p-catatan').value = m ? m.catatan || '' : '';
        $('#modal-pernikahan-title').textContent = m ? 'Ubah pernikahan' : 'Tambah pernikahan';
        openModal('modal-pernikahan');
    }

    function validateMarriage(v, editingId) {
        const errs = [];
        const A = v.a ? person(v.a) : null, B = v.b ? person(v.b) : null;
        if (!A || !B) return ['Kedua pasangan wajib dipilih'];
        if (A.id === B.id) errs.push('Kedua pasangan tidak boleh orang yang sama');
        if (A.id_ayah === B.id || A.id_ibu === B.id || B.id_ayah === A.id || B.id_ibu === A.id) errs.push('Pernikahan tidak dapat dicatat antara orang tua dan anaknya');
        if (S.idx.marriages.some((m) => m.id !== editingId && ((m.suami === A.id && m.istri === B.id) || (m.suami === B.id && m.istri === A.id)))) {
            errs.push('Pernikahan pasangan ini sudah tercatat sebelumnya');
        }
        const t = v.tahun === '' ? null : Number(v.tahun);
        const c = v.cerai === '' ? null : Number(v.cerai);
        [['menikah', t], ['cerai', c]].forEach(([n, y]) => { if (y !== null && (!Number.isInteger(y) || y < 1000 || y > 2100)) errs.push('Tahun ' + n + ' harus antara 1000 dan 2100'); });
        [A, B].forEach((p) => { if (t !== null && p.tahun_lahir != null && t < p.tahun_lahir) errs.push(`Tahun menikah tidak boleh sebelum tahun lahir ${p.nama_lengkap} (${p.tahun_lahir})`); });
        if (t !== null && c !== null && c < t) errs.push('Tahun cerai tidak boleh sebelum tahun menikah');
        return errs;
    }

    async function submitMarriage(e) {
        e.preventDefault();
        showFormError('form-pernikahan-error', '');
        const v = { a: Number($('#p-suami').value) || 0, b: Number($('#p-istri').value) || 0, tahun: $('#p-tahun').value.trim(),
            status: $('#p-status').value, cerai: $('#p-status').value === 'cerai' ? $('#p-cerai').value.trim() : '' };
        const editing = Number($('#p-id').value) || 0;
        const errs = validateMarriage(v, editing);
        if (errs.length) { showFormError('form-pernikahan-error', errs.join('. ') + '.'); return; }
        const fd = new FormData();
        fd.set('id', $('#p-id').value); fd.set('id_suami', v.a); fd.set('id_istri', v.b);
        fd.set('tahun_menikah', v.tahun); fd.set('catatan', $('#p-catatan').value.trim());
        fd.set('status', v.status); fd.set('tahun_cerai', v.cerai);
        const btn = $('#btn-save-nikah');
        btn.disabled = true; btn.textContent = 'Menyimpan…';
        try {
            const j = await api(API.nikah + '?action=save', { method: 'POST', body: fd });
            closeModal('modal-pernikahan');
            toast(j.message || 'Tersimpan');
            await refresh();
        } catch (err) {
            if (err.code === 'auth') { closeModal('modal-pernikahan'); await loadAuth(); openLogin('Sesi Anda berakhir. Silakan masuk kembali.'); }
            else showFormError('form-pernikahan-error', err.message);
        } finally { btn.disabled = false; btn.textContent = 'Simpan'; }
    }

    /* ============================================================
       DETAIL, HAPUS
       ============================================================ */
    function chip(p, extra) {
        return `<button type="button" class="chip" data-action="detail" data-id="${p.id}">${avatar(p, 'avatar-sm')}${esc(p.nama_lengkap)}${extra ? ` <small>${extra}</small>` : ''}</button>`;
    }

    function showDetail(id) {
        const p = person(id);
        if (!p) return;
        const rel = FG.getRelatives(S.idx, p.id);
        const age = FG.ageOf(p);
        const admin = isAdmin();
        const addBtn = (action, kind, label) => admin
            ? `<button type="button" class="chip add" data-action="${action}" data-kind="${kind}" data-id="${p.id}">＋ ${label}</button>` : '';
        const sect = (title, html, add) => (html || add)
            ? `<div class="rel-section"><h4>${title}</h4><div class="chip-list">${html}${add || ''}</div></div>` : '';
        const parentLabel = (slot, q) => ((slot === 'ayah' && q.jenis_kelamin === 'L') ? 'ayah' : (slot === 'ibu' && q.jenis_kelamin === 'P') ? 'ibu' : 'orang tua');
        const hubTag = (t) => (t && t !== 'kandung' ? ' · ' + t : '');
        const spouseChipTag = (sp) => (sp.status === 'cerai'
            ? ic('rings-broken', 'ic-tag') + (sp.tahun ? sp.tahun + '–' : '') + (sp.tahunCerai != null ? sp.tahunCerai : 'cerai')
            : ic('rings', 'ic-tag') + (sp.tahun ? sp.tahun : ''));

        const lahirTxt = eventText(p, 'lahir');
        const wafatTxt = eventText(p, 'wafat');
        $('#detail-title').textContent = 'Detail anggota';
        $('#detail-content').innerHTML = `
            <div class="detail-head">${avatar(p, 'avatar-lg')}
                <div><h3>${esc(FG.displayName(p))}</h3>
                    ${p.nama_panggilan ? `<div class="muted">“${esc(p.nama_panggilan)}”</div>` : ''}
                    <div class="badges"><span class="badge badge-${p.jenis_kelamin}">${p.jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan'}</span>
                        <span class="badge ${p.masih_hidup ? 'badge-alive' : 'badge-dead'}">${p.masih_hidup ? 'Masih hidup' : 'Sudah wafat'}</span>
                        ${age !== null ? `<span class="badge badge-dead">${age} tahun${p.masih_hidup ? '' : ' (saat wafat)'}</span>` : ''}</div></div></div>
            <dl class="facts">
                ${lahirTxt ? `<dt>Lahir</dt><dd>${esc(lahirTxt)}</dd>` : ''}
                ${!p.masih_hidup ? `<dt>Wafat</dt><dd>${esc(wafatTxt || 'tanggal tidak diketahui')}</dd>` : ''}
                ${!lahirTxt && p.masih_hidup ? `<dt>Tahun</dt><dd>—</dd>` : ''}
                ${p.anak_ke ? `<dt>Anak ke-</dt><dd>${p.anak_ke}</dd>` : ''}
                ${p.alamat ? `<dt>Alamat</dt><dd>${esc(p.alamat)}</dd>` : ''}
                ${p.catatan ? `<dt>Catatan</dt><dd>${esc(p.catatan)}</dd>` : ''}
            </dl>
            ${sect('Orang tua', [['ayah', rel.ayah, p.hubungan_ayah], ['ibu', rel.ibu, p.hubungan_ibu]].filter((x) => x[1])
                .map((x) => chip(x[1], parentLabel(x[0], x[1]) + hubTag(x[2]))).join(''),
                (!rel.ayah ? addBtn('add-relative', 'ayah', 'Tambah ayah') : '') + (!rel.ibu ? addBtn('add-relative', 'ibu', 'Tambah ibu') : ''))}
            ${sect('Pasangan', rel.pasangan.map((s) => chip(s.person, spouseChipTag(s))).join(''), addBtn('add-relative', 'pasangan', 'Tambah pasangan'))}
            ${sect('Anak', rel.anak.map((c) => chip(c, (c.tahun_lahir != null ? c.tahun_lahir : '') + hubTag(FG.linkType(c, p.id)))).join(''), addBtn('add-child', 'anak', 'Tambah anak'))}
            ${sect('Saudara', rel.saudara.map((s) => chip(s.person, s.tiri ? 'tiri' : '')).join(''))}`;

        $('#detail-actions').innerHTML = `
            ${admin ? `<button class="btn btn-ghost" data-action="delete-person" data-id="${p.id}" style="margin-right:auto">Hapus</button>` : ''}
            <button class="btn btn-light" data-action="view-in-tree" data-id="${p.id}">${ic('tree')}Lihat di bagan</button>
            <button class="btn btn-light" data-action="rel-from" data-id="${p.id}">${ic('link')}Cek hubungan</button>
            <button class="btn btn-light" data-action="suk-from" data-id="${p.id}">${ic('crown')}Garis suksesi</button>
            ${admin ? `<button class="btn btn-primary" data-action="edit-person" data-id="${p.id}">Ubah</button>` : ''}`;
        if (topModal() !== 'modal-detail') openModal('modal-detail');
        $('#modal-detail .modal-box').scrollTop = 0;
    }

    function closeAllModals() { modalStack.slice().forEach((m) => closeModal(m.id)); }

    async function deletePerson(id) {
        const p = person(id);
        if (!p) return;
        const kids = (S.idx.children.get(p.id) || []).length;
        const nik = (S.idx.spouses.get(p.id) || []).length;
        const notes = [];
        if (kids) notes.push(`<li><strong>${kids} anak</strong> tidak ikut dihapus, tetapi tidak lagi terhubung ke ${p.nama_lengkap.split(' ')[0]} sebagai orang tua.</li>`);
        if (nik) notes.push(`<li><strong>${nik} data pernikahan</strong> yang melibatkannya akan ikut dihapus.</li>`);
        const ok = await confirmDialog({
            title: 'Hapus anggota?',
            html: `<p>Anda akan menghapus <strong>${esc(FG.displayName(p))}</strong>. Tindakan ini tidak dapat dibatalkan.</p>
                ${notes.length ? `<ul class="checklist">${notes.join('')}</ul>` : ''}`,
            confirmText: 'Ya, hapus',
        });
        if (!ok) return;
        try {
            const fd = new FormData(); fd.set('id', p.id);
            const j = await api(API.orang + '?action=delete', { method: 'POST', body: fd });
            closeAllModals();
            toast(j.message);
            await refresh();
        } catch (err) { toast(err.message, true); }
    }

    async function deleteMarriage(id) {
        const m = S.idx.marriages.find((x) => x.id === Number(id));
        if (!m) return;
        const ok = await confirmDialog({
            title: 'Hapus data pernikahan?',
            html: `<p>Pernikahan <strong>${esc(person(m.suami).nama_lengkap)}</strong> &amp; <strong>${esc(person(m.istri).nama_lengkap)}</strong> akan dihapus.
                Data kedua orang tersebut dan anak-anak mereka tetap ada.</p>`,
            confirmText: 'Ya, hapus',
        });
        if (!ok) return;
        try {
            const fd = new FormData(); fd.set('id', m.id);
            const j = await api(API.nikah + '?action=delete', { method: 'POST', body: fd });
            toast(j.message);
            await refresh();
        } catch (err) { toast(err.message, true); }
    }

    /* ============================================================
       TAMBAH KERABAT (ayah / ibu / pasangan) — boleh membuat orang baru
       ============================================================ */
    const R = { id: null, kind: null, tab: 'baru' };
    const REL_LABEL = (me, kind) => (kind === 'ayah' ? 'ayah' : kind === 'ibu' ? 'ibu' : 'pasangan');
    // jenis kelamin yang disarankan; pengguna boleh mengubahnya (orang tua / pasangan sesama jenis)
    const REL_GENDER = (me, kind) => (kind === 'ayah' ? 'L' : kind === 'ibu' ? 'P' : (me.jenis_kelamin === 'L' ? 'P' : 'L'));
    const chosenGender = () => { const r = $('input[name="rjk"]:checked'); return r ? r.value : ''; };

    function eligibleRelatives(me, kind, anyGender) {
        const desc = FG.descendantIds(S.idx, me.id);
        const spouseIds = new Set((S.idx.spouses.get(me.id) || []).map((x) => x.id));
        const gender = REL_GENDER(me, kind);
        return sortedPeople().filter((q) => {
            if (q.id === me.id || (!anyGender && q.jenis_kelamin !== gender)) return false;
            if (kind === 'pasangan') {
                if (spouseIds.has(q.id)) return false;
                if (me.id_ayah === q.id || me.id_ibu === q.id || q.id_ayah === me.id || q.id_ibu === me.id) return false;
                return true;
            }
            if (desc.has(q.id)) return false; // keturunan sendiri tidak boleh jadi orang tua
            if (q.tahun_lahir != null && me.tahun_lahir != null && q.tahun_lahir >= me.tahun_lahir) return false;
            return true;
        });
    }

    function fillExisting() {
        const me = person(R.id);
        if (!me) return;
        const label = REL_LABEL(me, R.kind);
        const opts = eligibleRelatives(me, R.kind, $('#r-allgender').checked);
        $('#r-existing').innerHTML = opts.length
            ? `<option value="">— pilih —</option>` + opts.map((q) => `<option value="${q.id}">${esc(FG.personLabel(q))}</option>`).join('')
            : `<option value="">(belum ada ${label} yang cocok di data)</option>`;
        $('#rtab-ada').disabled = !opts.length && !$('#r-allgender').checked;
    }

    // Anak orang ini yang salah satu orang tuanya belum tercatat -> kandidat untuk otomatis ditautkan ke pasangan baru.
    // role = slot yang akan diisi pasangan baru ('ibu' bila orang ini di slot ayah, dan sebaliknya).
    function kidsNeedingParent(me) {
        const out = [];
        (S.idx.children.get(me.id) || []).forEach((id) => {
            const c = person(id);
            if (!c) return;
            if (c.id_ayah === me.id && !c.id_ibu) out.push({ c, role: 'ibu' });
            else if (c.id_ibu === me.id && !c.id_ayah) out.push({ c, role: 'ayah' });
        });
        return out;
    }

    function renderKidsPick() {
        const wrap = $('#r-kids-wrap');
        const me = person(R.id);
        if (!me || R.kind !== 'pasangan') { wrap.hidden = true; return; }
        let kids = kidsNeedingParent(me);
        if (R.tab === 'ada') { // pasangan terdaftar: sembunyikan anak yang lahir lebih awal dari pasangan itu
            const sp = person(Number($('#r-existing').value));
            if (sp && sp.tahun_lahir != null) kids = kids.filter((k) => k.c.tahun_lahir == null || sp.tahun_lahir < k.c.tahun_lahir);
        }
        if (!kids.length) { wrap.hidden = true; $('#r-kids-list').innerHTML = ''; return; }
        const roles = Array.from(new Set(kids.map((k) => k.role)));
        const word = roles.length === 1 ? roles[0] : 'orang tua';
        $('#r-kids-title').textContent = `Jadikan pasangan ini sebagai ${word} dari anak-anak berikut (${roles.length === 1 ? word + 'nya' : 'orang tua keduanya'} belum tercatat):`;
        $('#r-kids-list').innerHTML = kids.map((k) =>
            `<label class="check"><input type="checkbox" data-kid="${k.c.id}" data-role="${k.role}" checked><span>${esc(k.c.nama_lengkap)}${k.c.tahun_lahir != null ? ' (' + k.c.tahun_lahir + ')' : ''}</span></label>`).join('');
        wrap.hidden = false;
    }

    function setRelativeTab(tab) {
        R.tab = tab;
        $('#rtab-baru').setAttribute('aria-pressed', String(tab === 'baru'));
        $('#rtab-ada').setAttribute('aria-pressed', String(tab === 'ada'));
        $('#relatif-baru').hidden = tab !== 'baru';
        $('#relatif-ada').hidden = tab !== 'ada';
        updateWedOption();
        renderKidsPick();
        const f = tab === 'baru' ? $('#r-nama') : $('#r-existing');
        if (f) setTimeout(() => f.focus(), 20);
    }

    // Jika orang tua lainnya sudah ada, tawarkan sekaligus mencatat pernikahan keduanya
    function updateWedOption() {
        const me = person(R.id);
        const wrap = $('#r-wed-wrap');
        if (!me || (R.kind !== 'ayah' && R.kind !== 'ibu')) { wrap.hidden = true; return; }
        const otherId = R.kind === 'ayah' ? me.id_ibu : me.id_ayah;
        if (!otherId) { wrap.hidden = true; return; }
        if (R.tab === 'ada') {
            const sel = Number($('#r-existing').value);
            if (!sel || (S.idx.spouses.get(sel) || []).some((x) => x.id === otherId)) { wrap.hidden = true; return; }
        }
        $('#r-wed-label').textContent = 'Catat juga pernikahannya dengan ' + person(otherId).nama_lengkap;
        wrap.hidden = false;
    }

    function openRelative(personId, kind) {
        if (!isAdmin()) { openLogin(); return; }
        const me = person(personId);
        if (!me) return;
        R.id = me.id; R.kind = kind; R.tab = 'baru';
        const label = REL_LABEL(me, kind);
        $('#relatif-title').textContent = 'Tambah ' + label;
        $('#relatif-intro').innerHTML = `Menambahkan <strong>${label}</strong> untuk <strong>${esc(me.nama_lengkap)}</strong>.`;
        $('#form-relatif').reset();
        const g = REL_GENDER(me, kind);
        $$('input[name="rjk"]').forEach((r) => { r.checked = r.value === g; });
        $('#r-jk-hint').textContent = kind === 'pasangan' ? 'Disarankan lawan jenis; ubah untuk pasangan sesama jenis.'
            : `${label.charAt(0).toUpperCase() + label.slice(1)} umumnya ${g === 'L' ? 'laki-laki' : 'perempuan'}; ubah bila orang tuanya sesama jenis.`;
        $('#r-wafat-wrap').hidden = true;
        $('#r-tahun-wrap').hidden = kind !== 'pasangan';
        $('#r-hub-wrap').hidden = kind === 'pasangan';
        $('#r-hub-for').textContent = me.nama_lengkap.split(' ')[0];
        fillExisting();
        showFormError('form-relatif-error', '');
        setRelativeTab('baru');
        openModal('modal-relatif');
    }

    function validateNewRelative(me, kind) {
        const errs = [];
        const nama = $('#r-nama').value.trim();
        const lahirRaw = $('#r-lahir').value.trim();
        const lahir = lahirRaw === '' ? null : Number(lahirRaw);
        const wafatRaw = $('#r-hidup').checked ? '' : $('#r-wafat').value.trim();
        const wafat = wafatRaw === '' ? null : Number(wafatRaw);
        const tahunRaw = kind === 'pasangan' ? $('#r-tahun').value.trim() : '';
        const tahun = tahunRaw === '' ? null : Number(tahunRaw);
        if (!nama) errs.push('Nama lengkap wajib diisi');
        if (!chosenGender()) errs.push('Jenis kelamin wajib dipilih');
        [['lahir', lahir], ['wafat', wafat], ['menikah', tahun]].forEach(([n, y]) => {
            if (y !== null && (!Number.isInteger(y) || y < 1000 || y > 2100)) errs.push('Tahun ' + n + ' harus antara 1000 dan 2100');
        });
        if (lahir !== null && wafat !== null && wafat < lahir) errs.push('Tahun wafat tidak boleh sebelum tahun lahir');
        [['lahir', lahir, v.bulan_lahir, v.hari_lahir], ['wafat', wafat, v.bulan_wafat, v.hari_wafat]].forEach(([n, y, b, h]) => {
            const bl = b === '' ? null : Number(b), hr = h === '' ? null : Number(h);
            if (hr !== null && (!Number.isInteger(hr) || hr < 1 || hr > 31)) errs.push('Tanggal ' + n + ' harus antara 1 dan 31');
            else if (hr !== null && bl === null) errs.push('Pilih bulan ' + n + ' bila tanggalnya diisi');
            else if (bl !== null && y === null) errs.push('Isi tahun ' + n + ' bila bulannya diisi');
            else if (hr !== null && y !== null && new Date(y, bl - 1, hr).getDate() !== hr) errs.push(`Tanggal ${n} ${hr} ${BULAN_PANJANG[bl - 1]} ${y} tidak ada di kalender`);
        });
        if (lahir !== null && wafat !== null && wafat === lahir && v.bulan_lahir && v.bulan_wafat) {
            const a = [Number(v.bulan_lahir), Number(v.hari_lahir || 0)], b = [Number(v.bulan_wafat), Number(v.hari_wafat || 0)];
            if (b[0] < a[0] || (b[0] === a[0] && a[1] && b[1] && b[1] < a[1])) errs.push('Tanggal wafat tidak boleh sebelum tanggal lahir');
        }
        if ((kind === 'ayah' || kind === 'ibu') && lahir !== null && me.tahun_lahir != null && lahir >= me.tahun_lahir) {
            errs.push(`Tahun lahir ${kind} (${lahir}) harus lebih awal dari tahun lahir ${me.nama_lengkap.split(' ')[0]} (${me.tahun_lahir})`);
        }
        if (kind === 'pasangan' && lahir !== null) {
            $$('#r-kids-list input[data-kid]:checked').forEach((i) => {
                const c = person(Number(i.dataset.kid));
                if (c && c.tahun_lahir != null && lahir >= c.tahun_lahir) {
                    errs.push(`Tahun lahir pasangan (${lahir}) harus lebih awal dari ${c.nama_lengkap} (${c.tahun_lahir}); hilangkan centang anak tersebut atau perbaiki tahunnya`);
                }
            });
        }
        if (tahun !== null) {
            if (lahir !== null && tahun < lahir) errs.push('Tahun menikah tidak boleh sebelum tahun lahir pasangan');
            if (me.tahun_lahir != null && tahun < me.tahun_lahir) errs.push('Tahun menikah tidak boleh sebelum tahun lahir ' + me.nama_lengkap.split(' ')[0]);
        }
        return { errs, nama, lahir: lahirRaw, wafat: wafatRaw, tahun: tahunRaw };
    }

    async function submitRelative(e) {
        e.preventDefault();
        showFormError('form-relatif-error', '');
        const me = person(R.id);
        const kind = R.kind;
        if (!me) return;
        const useExisting = R.tab === 'ada';
        let existingId = null;
        let v = null;

        if (useExisting) {
            existingId = Number($('#r-existing').value) || null;
            if (!existingId) { showFormError('form-relatif-error', 'Pilih orang dari daftar, atau pindah ke “Orang baru”.'); return; }
        } else {
            v = validateNewRelative(me, kind);
            if (v.errs.length) { showFormError('form-relatif-error', v.errs.join('. ') + '.'); return; }
        }
        const tahunMenikah = kind === 'pasangan' ? $('#r-tahun').value.trim() : '';

        const btn = $('#btn-save-relatif');
        btn.disabled = true; btn.textContent = 'Menyimpan…';
        S.batch = newBatchId(); // semua perubahan pada aksi ini menjadi satu kelompok di Riwayat (diurungkan sekaligus)
        let createdId = null; // orang baru yang dibuat (untuk dibatalkan bila penautan gagal)
        let linked = false;
        let warn = '';
        let name = '';
        let kidsLinked = 0;
        try {
            let otherId = existingId;
            if (useExisting) {
                name = person(existingId).nama_lengkap;
            } else {
                const fd = new FormData();
                fd.set('id', '');
                fd.set('nama_lengkap', v.nama);
                fd.set('nama_panggilan', $('#r-panggilan').value.trim());
                fd.set('jenis_kelamin', chosenGender());
                fd.set('tahun_lahir', v.lahir);
                fd.set('masih_hidup', $('#r-hidup').checked ? '1' : '0');
                fd.set('tahun_wafat', v.wafat);
                const j = await api(API.orang + '?action=save', { method: 'POST', body: fd });
                createdId = j.id; otherId = j.id; name = v.nama;
            }

            if (kind === 'ayah' || kind === 'ibu') {
                const f2 = new FormData();
                f2.set('id', me.id); f2.set('role', kind); f2.set('parent_id', otherId); f2.set('hubungan', $('#r-hub').value);
                await api(API.orang + '?action=set_parent', { method: 'POST', body: f2 });
                linked = true;

                // pernikahan dengan orang tua lainnya (opsional; kegagalannya tidak membatalkan penautan)
                const other = kind === 'ayah' ? me.id_ibu : me.id_ayah;
                if (other && !$('#r-wed-wrap').hidden && $('#r-wed').checked) {
                    try {
                        const f3 = new FormData();
                        f3.set('id', ''); f3.set('tahun_menikah', ''); f3.set('catatan', '');
                        f3.set('id_suami', otherId); f3.set('id_istri', other); // urutan L+P dirapikan oleh server
                        await api(API.nikah + '?action=save', { method: 'POST', body: f3 });
                    } catch (werr) { warn = ' (pernikahan belum tercatat: ' + werr.message + ')'; }
                }
            } else {
                const f2 = new FormData();
                f2.set('id', '');
                f2.set('id_suami', me.id); f2.set('id_istri', otherId); // urutan L+P dirapikan oleh server; sesama jenis diperbolehkan
                f2.set('tahun_menikah', tahunMenikah); f2.set('catatan', '');
                await api(API.nikah + '?action=save', { method: 'POST', body: f2 });
                linked = true;

                // anak yang dicentang otomatis mendapat pasangan ini sebagai ayah/ibunya (kegagalan tidak membatalkan pernikahan)
                const picked = $$('#r-kids-list input[data-kid]:checked').map((i) => ({ id: Number(i.dataset.kid), role: i.dataset.role }));
                const failed = [];
                for (const kid of picked) {
                    try {
                        const f4 = new FormData();
                        f4.set('id', kid.id); f4.set('role', kid.role); f4.set('parent_id', otherId); f4.set('hubungan', $('#r-kids-hub').value);
                        await api(API.orang + '?action=set_parent', { method: 'POST', body: f4 });
                        kidsLinked++;
                    } catch (kerr) { failed.push(person(kid.id).nama_lengkap); }
                }
                if (failed.length) warn += ' (belum tertaut ke: ' + failed.join(', ') + ')';
            }
        } catch (err) {
            if (createdId && !linked) { // batalkan orang baru agar tidak tersisa data yatim
                try { const d = new FormData(); d.set('id', createdId); await api(API.orang + '?action=delete', { method: 'POST', body: d }); } catch (x) { /* abaikan */ }
            }
            S.batch = null;
            if (err.code === 'auth') { closeModal('modal-relatif'); await loadAuth(); openLogin('Sesi Anda berakhir. Silakan masuk kembali.'); }
            else showFormError('form-relatif-error', err.message);
            btn.disabled = false; btn.textContent = 'Simpan';
            return;
        }
        S.batch = null;
        btn.disabled = false; btn.textContent = 'Simpan';

        closeModal('modal-relatif');
        toast(`${REL_LABEL(me, kind).charAt(0).toUpperCase() + REL_LABEL(me, kind).slice(1)} ditambahkan: ${name}${kidsLinked ? ` · ${kidsLinked} anak ditautkan` : ''}${warn}`, !!warn);
        await refresh();
        showDetail(me.id); // tetap di orang yang sama agar bisa langsung menambah kerabat berikutnya
        if (S.route === 'silsilah') requestAnimationFrame(() => requestAnimationFrame(() => focusPerson(me.id)));
    }

    /* ============================================================
       RIWAYAT, CADANGAN, IMPOR
       ============================================================ */
    const AKSI_LABEL = { tambah: 'Tambah', ubah: 'Ubah', hapus: 'Hapus', impor: 'Sistem', urungkan: 'Urungkan', akun: 'Akun' };
    const FIELD_LABEL = {
        nama_lengkap: 'Nama lengkap', nama_panggilan: 'Nama panggilan', tahun_lahir: 'Tahun lahir', tahun_wafat: 'Tahun wafat',
        masih_hidup: 'Masih hidup', gelar_depan: 'Gelar depan', gelar_belakang: 'Gelar belakang', alamat: 'Alamat',
        id_ayah: 'Ayah', id_ibu: 'Ibu', hubungan_ayah: 'Hubungan dengan ayah', hubungan_ibu: 'Hubungan dengan ibu', foto: 'Foto',
        hari_lahir: 'Tanggal lahir', bulan_lahir: 'Bulan lahir', tempat_lahir: 'Tempat lahir', lahir_kira: 'Lahir (perkiraan)',
        hari_wafat: 'Tanggal wafat', bulan_wafat: 'Bulan wafat', tempat_wafat: 'Tempat wafat', wafat_kira: 'Wafat (perkiraan)',
        catatan: 'Catatan', anak_ke: 'Anak ke-', jenis_kelamin: 'Jenis kelamin', id_suami: 'Pasangan 1', id_istri: 'Pasangan 2',
        tahun_menikah: 'Tahun menikah', status: 'Status', tahun_cerai: 'Tahun cerai',
    };
    const BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    function fmtTime(str) {
        const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(str || '');
        return m ? `${Number(m[3])} ${BULAN[Number(m[2]) - 1]} ${m[1]} ${m[4]}:${m[5]}` : (str || '');
    }
    function fmtSize(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }

    function enterRiwayat() {
        const ok = S.auth.logged_in && !!S.dok;
        $('#riwayat-locked').hidden = ok;
        $('#riwayat-body').hidden = !ok;
        if (!ok) return;
        if (S.auth.pengelola) loadBackups(); // cadangan seluruh database: hanya pengelola akun
        loadHistory(true);
    }

    async function loadBackups() {
        try {
            const j = await api(API.backup + '?action=list');
            const list = $('#backup-list');
            list.innerHTML = j.files.length ? j.files.map((f) => `<li><div><strong>${esc(f.name)}</strong>
                <div class="muted small">${esc(fmtTime(f.waktu.replace('T', ' ')))} · ${fmtSize(f.size)}</div></div>
                <a class="btn btn-light btn-sm" href="${API.backup}?action=download&file=${encodeURIComponent(f.name)}">${ic('download')}Unduh</a></li>`).join('')
                : '<li class="muted">Belum ada cadangan di server.</li>';
            checkBackupExposure(!!j.folder_bawaan);
        } catch (err) { $('#backup-list').innerHTML = `<li class="muted">${esc(err.message)}</li>`; }
    }

    // Cadangan berisi seluruh data. .htaccess hanya berlaku di Apache, jadi uji apakah folder cadangan bawaan
    // ternyata dapat dibuka langsung dari browser (mis. di Nginx) dan beri tahu admin bila demikian.
    async function checkBackupExposure(isDefaultDir) {
        const box = $('#backup-exposed');
        if (!box) return;
        box.hidden = true;
        if (!isDefaultDir) return;
        try {
            const res = await fetch('backups/akses-uji.txt?_=' + Date.now(), { credentials: 'omit', cache: 'no-store' });
            const text = res.ok ? await res.text() : '';
            box.hidden = text.indexOf('familiagraph-uji-akses') === -1;
        } catch (e) { /* tidak dapat diuji: anggap aman */ }
    }

    async function loadHistory(reset) {
        if (reset) S.hist.items = [];
        try {
            const j = await api(`${API.riwayat}?action=list&limit=50&offset=${S.hist.items.length}`);
            S.hist.items = S.hist.items.concat(j.items);
            S.hist.total = j.total;
            renderHistory();
        } catch (err) { $('#history-list').innerHTML = `<p class="muted">${esc(err.message)}</p>`; }
    }

    function renderHistory() {
        const items = S.hist.items;
        const box = $('#history-list');
        $('#history-more').hidden = items.length >= S.hist.total;
        if (!items.length) { box.innerHTML = '<p class="muted" style="text-align:center;padding:18px 0">Belum ada perubahan yang tercatat.</p>'; return; }
        const groups = [];
        items.forEach((it) => {
            const g = groups[groups.length - 1];
            if (g && g.kelompok === it.kelompok) g.items.push(it); else groups.push({ kelompok: it.kelompok, items: [it] });
        });
        box.innerHTML = groups.map((g) => {
            const first = g.items[0];
            const open = g.items.filter((i) => i.bisa_urung !== false && i.diurungkan === 0 && i.aksi !== 'urungkan');
            const allUndone = g.items.every((i) => i.diurungkan === 1);
            const allExpired = g.items.every((i) => i.diurungkan === 2);
            const badge = allUndone ? '<span class="badge badge-dead">Sudah diurungkan</span>'
                : allExpired ? '<span class="badge badge-dead">Kedaluwarsa</span>'
                : first.aksi === 'urungkan' ? '<span class="badge badge-alive">Pengurungan</span>' : '';
            const lines = g.items.map((i) => `<li><span class="hist-act act-${esc(i.aksi)}">${esc(AKSI_LABEL[i.aksi] || i.aksi)}</span>
                <span class="${i.diurungkan ? 'hist-done' : ''}">${esc(i.ringkasan)}</span>
                ${i.aksi !== 'urungkan' ? `<button type="button" class="link small" data-action="history-view" data-id="${i.id}">rincian</button>` : ''}</li>`).join('');
            return `<div class="hist-group${open.length ? '' : ' dim'}">
                <div class="hist-head"><span class="hist-time">${esc(fmtTime(first.waktu))}</span>
                    <span class="muted small">${first.pengguna ? 'oleh ' + esc(first.pengguna) : ''}</span> ${badge}</div>
                <ul class="hist-items">${lines}</ul>
                ${open.length && isAdmin() ? `<div class="hist-actions"><button type="button" class="btn btn-light btn-sm" data-action="history-undo" data-kelompok="${esc(g.kelompok)}" data-count="${open.length}">${ic('undo')}${open.length > 1 ? 'Urungkan semua (' + open.length + ')' : 'Urungkan'}</button></div>` : ''}
            </div>`;
        }).join('');
    }

    async function undoHistory(kelompok, count) {
        const ok = await confirmDialog({
            title: 'Urungkan perubahan?',
            html: `<p>${count > 1 ? count + ' perubahan dalam satu aksi akan diurungkan sekaligus.' : 'Perubahan ini akan diurungkan.'}
                Jika data sudah diubah lagi setelahnya, pengurungan dibatalkan dan tidak ada yang berubah.</p>`,
            confirmText: 'Ya, urungkan', danger: false,
        });
        if (!ok) return;
        const fd = new FormData();
        fd.set('kelompok', kelompok);
        try {
            const j = await api(API.riwayat + '?action=undo', { method: 'POST', body: fd });
            toast(j.message);
            if (j.peringatan && j.peringatan.length) {
                await confirmDialog({ title: 'Perhatian', html: `<ul class="checklist">${j.peringatan.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>`, confirmText: 'Mengerti', single: true, danger: false });
            }
            await refresh();
            await loadHistory(true);
        } catch (err) {
            await confirmDialog({ title: 'Tidak dapat diurungkan', html: `<p>${esc(err.message)}</p>`, confirmText: 'Mengerti', single: true, danger: false });
            await loadHistory(true);
        }
    }

    function fmtField(key, v) {
        if (v === null || v === undefined || v === '') return '—';
        if (key === 'id_ayah' || key === 'id_ibu' || key === 'id_suami' || key === 'id_istri') { const q = person(Number(v)); return q ? q.nama_lengkap : '#' + v; }
        if (key === 'masih_hidup' || key === 'lahir_kira' || key === 'wafat_kira') return v === '1' ? 'Ya' : 'Tidak';
        if ((key === 'bulan_lahir' || key === 'bulan_wafat') && BULAN_PANJANG[Number(v) - 1]) return BULAN_PANJANG[Number(v) - 1];
        if (key === 'jenis_kelamin') return v === 'L' ? 'Laki-laki' : 'Perempuan';
        return String(v);
    }

    async function showHistoryDetail(id) {
        try {
            const j = await api(`${API.riwayat}?action=get&id=${id}`);
            const d = j.data;
            let html = `<p class="muted small">${esc(fmtTime(d.waktu))}${d.pengguna ? ' · oleh ' + esc(d.pengguna) : ''}</p><p><strong>${esc(d.ringkasan)}</strong></p>`;
            const table = (rows) => `<table class="data-table diff"><thead><tr><th>Data</th><th>Sebelum</th><th>Sesudah</th></tr></thead><tbody>${rows.join('')}</tbody></table>`;
            if (d.aksi === 'ubah' && d.sebelum && d.sesudah) {
                const rows = Object.keys(d.sesudah).filter((k) => d.sebelum[k] !== d.sesudah[k])
                    .map((k) => `<tr><td>${esc(FIELD_LABEL[k] || k)}</td><td class="old">${esc(fmtField(k, d.sebelum[k]))}</td><td class="new">${esc(fmtField(k, d.sesudah[k]))}</td></tr>`);
                html += rows.length ? table(rows) : '<p class="muted">Tidak ada perbedaan pada kolom yang dicatat.</p>';
            } else if (d.aksi === 'tambah' && d.sesudah) {
                html += `<dl class="facts">${Object.keys(d.sesudah).filter((k) => d.sesudah[k] !== null && d.sesudah[k] !== '')
                    .map((k) => `<dt>${esc(FIELD_LABEL[k] || k)}</dt><dd>${esc(fmtField(k, d.sesudah[k]))}</dd>`).join('')}</dl>`;
            } else if (d.aksi === 'hapus' && d.sebelum) {
                const snap = d.sebelum.orang || d.sebelum;
                html += `<dl class="facts">${Object.keys(snap).filter((k) => snap[k] !== null && snap[k] !== '')
                    .map((k) => `<dt>${esc(FIELD_LABEL[k] || k)}</dt><dd>${esc(fmtField(k, snap[k]))}</dd>`).join('')}</dl>`;
                if (d.sebelum.orang) {
                    const nAnak = new Set((d.sebelum.anak_ayah || []).concat(d.sebelum.anak_ibu || [])).size;
                    const nNikah = (d.sebelum.pernikahan || []).length;
                    if (nAnak || nNikah) html += `<p class="muted small">Ikut terlepas saat dihapus: ${nAnak} anak dilepas dari orang tua ini, ${nNikah} pernikahan dihapus. Semuanya dipulihkan oleh Urungkan.</p>`;
                }
            } else if (d.sesudah && d.sesudah.mode) {
                html += `<p class="muted">Mode: <strong>${esc(d.sesudah.mode)}</strong>${d.sesudah.cadangan ? ' · cadangan: ' + esc(d.sesudah.cadangan) : ''}</p>`;
            }
            $('#riwayat-detail').innerHTML = html;
            openModal('modal-riwayat');
        } catch (err) { toast(err.message, true); }
    }

    async function purgeHistory() {
        const hari = Number($('#purge-days').value);
        const ok = await confirmDialog({
            title: 'Bersihkan riwayat?',
            html: `<p>${hari ? 'Catatan riwayat yang lebih lama dari ' + hari + ' hari' : '<strong>Seluruh</strong> catatan riwayat'} akan dihapus, dan foto yang tidak dipakai lagi ikut dibersihkan.
                Perubahan yang catatannya dihapus tidak dapat diurungkan lagi. Data keluarga Anda tidak berubah.</p>`,
            confirmText: 'Ya, bersihkan',
        });
        if (!ok) return;
        try {
            const fd = new FormData(); fd.set('hari', String(hari));
            const j = await api(API.riwayat + '?action=purge', { method: 'POST', body: fd });
            toast(j.message);
            loadHistory(true);
        } catch (err) { toast(err.message, true); }
    }

    /* ---- impor ---- */
    const IMP = { text: '', valid: false };

    function dupKey(nama, tahun, jk) { return FG.fold(nama).replace(/\s+/g, ' ').trim() + '|' + (tahun == null || tahun === '' ? '' : String(tahun)) + '|' + jk; }

    function openImport() {
        if (!isAdmin()) { openLogin(); return; }
        IMP.text = ''; IMP.valid = false; IMP.sumber = null; IMP.docIds = []; IMP.data = null; IMP.gedNotes = [];
        $('#form-impor').reset();
        $('#imp-preview').hidden = true; $('#imp-modes').hidden = true; $('#imp-confirm-wrap').hidden = true;
        $('#btn-impor').disabled = true;
        showFormError('form-impor-error', '');
        openModal('modal-impor');
    }

    async function onImportFile() {
        const f = $('#imp-file').files[0];
        IMP.valid = false; IMP.text = '';
        $('#btn-impor').disabled = true; $('#imp-preview').hidden = true; $('#imp-modes').hidden = true;
        showFormError('form-impor-error', '');
        if (!f) return;
        if (f.size > 16 * 1024 * 1024) { showFormError('form-impor-error', 'Berkas terlalu besar (maksimal 16 MB).'); return; }
        let data;
        let gedNotes = [];
        const head = await f.slice(0, 64).text();
        if (/\.ged(com)?$/i.test(f.name) || /^[\uFEFF\s]*0\s+HEAD/.test(head) || /^[\uFFFD\s]*0\u0000/.test(head)) {
            // GEDCOM: diubah di server (berkas dikirim apa adanya agar pengodean ANSI/UTF-16 terbaca benar)
            const fd = new FormData();
            fd.set('berkas', f);
            $('#imp-preview').innerHTML = '<p class="muted" style="margin:0">Membaca berkas GEDCOM…</p>';
            $('#imp-preview').hidden = false;
            try {
                const j = await api(API.impor + '?action=gedcom', { method: 'POST', body: fd });
                data = j.data; gedNotes = j.catatan || [];
                IMP.text = JSON.stringify(data);
            } catch (err) { $('#imp-preview').hidden = true; showFormError('form-impor-error', err.message); return; }
        } else {
            try { IMP.text = await f.text(); data = JSON.parse(IMP.text); }
            catch (e) { showFormError('form-impor-error', 'Berkas bukan cadangan JSON FamiliaGraph maupun GEDCOM yang valid.'); return; }
        }
        if (!data || !Array.isArray(data.orang)) { showFormError('form-impor-error', 'Berkas ini bukan cadangan FamiliaGraph (bagian "orang" tidak ditemukan).'); return; }
        // Cadangan seluruh database berisi beberapa dokumen: pengguna memilih satu yang akan diimpor
        const docIds = Array.from(new Set(data.orang.map((o) => o && o.id_dokumen).filter((v) => v !== null && v !== undefined).map(Number)));
        IMP.data = data; IMP.gedNotes = gedNotes;
        IMP.sumber = docIds.length > 1 ? docIds[0] : null;
        IMP.docIds = docIds;
        renderImportPreview();
        $('#imp-modes').hidden = false;
        IMP.valid = true;
        updateImportState();
    }

    function renderImportPreview() {
        const data = IMP.data;
        const pick = (arr) => (IMP.sumber === null ? arr : arr.filter((r) => r && Number(r.id_dokumen) === IMP.sumber));
        const orang = pick(data.orang);
        const nikah = pick(Array.isArray(data.pernikahan) ? data.pernikahan : []).length;
        const existing = new Set(Array.from(S.idx.people.values()).map((p) => dupKey(p.nama_lengkap, p.tahun_lahir, p.jenis_kelamin)));
        const dup = orang.filter((o) => existing.has(dupKey(o.nama_lengkap || '', o.tahun_lahir, o.jenis_kelamin))).length;
        const names = {};
        (Array.isArray(data.dokumen) ? data.dokumen : []).forEach((d) => { if (d && d.id != null) names[Number(d.id)] = d.nama; });
        const picker = IMP.sumber === null ? '' : `
            <label class="field" style="margin:0 0 8px"><span>Berkas ini adalah cadangan seluruh database berisi ${IMP.docIds.length} dokumen. Pilih yang akan diimpor ke <strong>${esc(S.dok ? S.dok.nama : '')}</strong>:</span>
                <select id="imp-sumber">${IMP.docIds.map((id) => `<option value="${id}" ${id === IMP.sumber ? 'selected' : ''}>${esc(names[id] || 'Dokumen #' + id)} (${data.orang.filter((o) => Number(o.id_dokumen) === id).length} orang)</option>`).join('')}</select></label>`;
        $('#imp-preview').innerHTML = `${picker}<p style="margin:0"><strong>${orang.length}</strong> orang dan <strong>${nikah}</strong> pernikahan dalam berkas.
            ${dup ? `<strong>${dup}</strong> orang tampak sudah ada di dokumen ini.` : 'Tidak ada yang tampak sama dengan isi dokumen ini.'}
            ${data.diekspor_pada ? `<span class="muted small"> Diekspor ${esc(fmtTime(String(data.diekspor_pada).replace('T', ' ')))}.</span>` : ''}</p>
            ${IMP.gedNotes.length ? `<ul class="checklist small" style="margin:8px 0 0">${IMP.gedNotes.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>` : ''}`;
        $('#imp-preview').hidden = false;
        const sel = $('#imp-sumber');
        if (sel) sel.addEventListener('change', () => { IMP.sumber = Number(sel.value); renderImportPreview(); });
    }

    function updateImportState() {
        const mode = ($('input[name="imode"]:checked') || {}).value;
        $('#imp-skip-wrap').hidden = mode !== 'tambah';
        $('#imp-confirm-wrap').hidden = mode !== 'ganti';
        $('#btn-impor').disabled = !(IMP.valid && (mode !== 'ganti' || $('#imp-confirm').value.trim() === 'GANTI'));
        $('#btn-impor').className = 'btn ' + (mode === 'ganti' ? 'btn-danger' : 'btn-primary');
        $('#btn-impor').textContent = mode === 'ganti' ? 'Ganti seluruh isi dokumen' : 'Impor';
    }

    async function submitImport(e) {
        e.preventDefault();
        showFormError('form-impor-error', '');
        const mode = $('input[name="imode"]:checked').value;
        const fd = new FormData();
        fd.set('payload', IMP.text); fd.set('mode', mode);
        fd.set('skip_duplicates', $('#imp-skip').checked ? '1' : '0');
        if (mode === 'ganti') fd.set('confirm', $('#imp-confirm').value.trim());
        if (IMP.sumber !== null && IMP.sumber !== undefined) fd.set('sumber_dok', IMP.sumber);
        const btn = $('#btn-impor');
        btn.disabled = true; btn.textContent = 'Mengimpor…';
        try {
            const j = await api(API.impor, { method: 'POST', body: fd });
            closeModal('modal-impor');
            toast(j.message);
            if (j.catatan && j.catatan.length) {
                await confirmDialog({ title: 'Impor selesai dengan catatan', html: `<ul class="checklist">${j.catatan.map((w) => `<li>${esc(w)}</li>`).join('')}</ul>`, confirmText: 'Mengerti', single: true, danger: false });
            }
            await refresh();
            if (S.route === 'riwayat') { loadHistory(true); loadBackups(); }
        } catch (err) {
            showFormError('form-impor-error', err.message);
            updateImportState();
        }
    }

    /* ============================================================
       LOGIN
       ============================================================ */
    function openLogin(note) {
        showFormError('form-login-error', '');
        $('#login-note').textContent = note || 'Masuk untuk menambah atau mengubah data keluarga.';
        $('#l-pass').value = '';
        openModal('modal-login');
    }

    async function submitLogin(e) {
        e.preventDefault();
        showFormError('form-login-error', '');
        const fd = new FormData();
        fd.set('username', $('#l-user').value.trim());
        fd.set('password', $('#l-pass').value);
        const btn = $('#btn-login');
        btn.disabled = true; btn.textContent = 'Memeriksa…';
        try {
            const j = await api(API.auth + '?action=login', { method: 'POST', body: fd });
            setAuth(j);
            S.dok = null;
            applyAuthUi();
            closeModal('modal-login');
            toast('Selamat datang, ' + j.username + '!');
            await loadData();
            applyRoute();
        } catch (err) {
            showFormError('form-login-error', err.message);
            $('#l-pass').select();
        } finally { btn.disabled = false; btn.textContent = 'Masuk'; }
    }

    /* ============================================================
       AKUN (ganti kata sandi, kelola akun admin)
       ============================================================ */
    const AK = { kind: null, id: null, name: '' };

    function openAkun() {
        if (!isAdmin()) { openLogin(); return; }
        $('#form-sandi').reset();
        $('#form-akun-baru').reset();
        $('#akun-baru-wrap').open = false;
        showFormError('form-sandi-error', '');
        showFormError('form-akun-baru-error', '');
        $('#s-username').value = S.auth.username || '';
        $('#akun-list').innerHTML = '<li class="muted">Memuat…</li>';
        openModal('modal-akun');
        loadAkun();
    }

    async function loadAkun() {
        const list = $('#akun-list');
        try {
            const j = await api(API.pengguna + '?action=list');
            list.innerHTML = j.items.map((u) => `<li><div><strong>${esc(u.username)}</strong>${u.saya ? ' <span class="badge badge-alive">Anda</span>' : ''}${u.pengelola ? '<span class="badge-peran">Pengelola akun</span>' : ''}
                ${j.saya_pengelola ? `<div class="muted small">${u.terakhir_masuk ? 'Terakhir masuk ' + esc(fmtTime(u.terakhir_masuk)) : 'Belum pernah masuk'}</div>` : ''}</div>
                ${u.saya || !j.saya_pengelola ? '' : `<div class="akun-actions">
                    <button type="button" class="btn btn-light btn-sm" data-action="akun-reset" data-id="${u.id}" data-name="${esc(u.username)}">Atur ulang sandi</button>
                    <button type="button" class="btn btn-light btn-sm" data-action="akun-hapus" data-id="${u.id}" data-name="${esc(u.username)}">Hapus</button></div>`}</li>`).join('');
        } catch (err) {
            if (err.status === 401) { closeAllModals(); openLogin('Sesi Anda sudah berakhir. Silakan masuk kembali.'); return; }
            list.innerHTML = `<li class="muted">${esc(err.message)}</li>`;
        }
    }

    // Pemeriksaan cepat di browser; aturan lengkap tetap diperiksa server (includes/akun.php)
    function checkNewPassword(pw, again) {
        if (pw.length < 8) return 'Kata sandi minimal 8 karakter.';
        if (new TextEncoder().encode(pw).length > 72) return 'Kata sandi terlalu panjang (maksimal 72 byte).';
        if (pw !== again) return 'Konfirmasi kata sandi tidak sama.';
        return '';
    }

    async function akunPost(action, fd, errBox, btn, url) {
        showFormError(errBox, '');
        const label = btn.textContent;
        btn.disabled = true; btn.textContent = 'Memproses…';
        try {
            return await api(url || API.pengguna + '?action=' + action, { method: 'POST', body: fd });
        } catch (err) {
            if (err.status === 401) { closeAllModals(); openLogin('Sesi Anda sudah berakhir. Silakan masuk kembali.'); return null; }
            showFormError(errBox, err.message);
            return null;
        } finally { btn.disabled = false; btn.textContent = label; }
    }

    async function submitSandi(e) {
        e.preventDefault();
        const lama = $('#s-lama').value, baru = $('#s-baru').value, ulang = $('#s-ulang').value;
        if (!lama) { showFormError('form-sandi-error', 'Isi kata sandi lama Anda.'); $('#s-lama').focus(); return; }
        const problem = checkNewPassword(baru, ulang);
        if (problem) { showFormError('form-sandi-error', problem); $('#s-baru').focus(); return; }
        const fd = new FormData();
        fd.set('sandi_lama', lama); fd.set('password', baru); fd.set('confirm', ulang);
        const j = await akunPost('sandi', fd, 'form-sandi-error', $('#btn-sandi'));
        if (!j) return;
        $('#form-sandi').reset();
        $('#s-username').value = S.auth.username || '';
        toast(j.message);
    }

    async function akunKeluarLain() {
        const ok = await confirmDialog({
            title: 'Keluarkan perangkat lain?',
            html: '<p>Semua perangkat lain yang sedang masuk dengan akun ini akan dikeluarkan. Perangkat ini tetap masuk.</p>',
            confirmText: 'Ya, keluarkan', danger: false,
        });
        if (!ok) return;
        try {
            const j = await api(API.pengguna + '?action=keluar_lain', { method: 'POST', body: new FormData() });
            toast(j.message);
        } catch (err) { toast(err.message, true); }
    }

    async function submitAkunBaru(e) {
        e.preventDefault();
        const username = $('#a-username').value.trim();
        if (!/^[A-Za-z0-9_.-]{3,50}$/.test(username)) {
            showFormError('form-akun-baru-error', 'Nama pengguna 3–50 karakter: huruf, angka, titik, garis bawah, atau strip.');
            $('#a-username').focus(); return;
        }
        const problem = checkNewPassword($('#a-baru').value, $('#a-ulang').value);
        if (problem) { showFormError('form-akun-baru-error', problem); $('#a-baru').focus(); return; }
        if (!$('#a-saya').value) { showFormError('form-akun-baru-error', 'Isi kata sandi Anda untuk konfirmasi.'); $('#a-saya').focus(); return; }
        const fd = new FormData();
        fd.set('username', username); fd.set('password', $('#a-baru').value);
        fd.set('confirm', $('#a-ulang').value); fd.set('sandi_saya', $('#a-saya').value);
        fd.set('pengelola', $('#a-pengelola').checked ? '1' : '0');
        const j = await akunPost('tambah', fd, 'form-akun-baru-error', $('#btn-akun-baru'));
        if (!j) return;
        $('#form-akun-baru').reset();
        $('#akun-baru-wrap').open = false;
        toast(j.message);
        loadAkun();
    }

    function openAkunAksi(kind, id, name) {
        AK.kind = kind; AK.id = id; AK.name = name;
        $('#form-akun-aksi').reset();
        showFormError('form-akun-aksi-error', '');
        const reset = kind === 'reset';
        $('#akun-aksi-title').textContent = reset ? 'Atur ulang kata sandi' : 'Hapus akun';
        $('#akun-aksi-intro').innerHTML = reset
            ? `Buat kata sandi baru untuk <strong>${esc(name)}</strong>, lalu sampaikan kepadanya secara langsung. Sesi yang sedang terbuka pada akun itu akan otomatis keluar.`
            : `Akun <strong>${esc(name)}</strong> akan dihapus dan langsung keluar dari semua perangkat. Data keluarga dan riwayat perubahan tidak ikut terhapus.`;
        $('#akun-aksi-sandi').hidden = !reset;
        const btn = $('#btn-akun-aksi');
        btn.textContent = reset ? 'Atur ulang' : 'Ya, hapus akun';
        btn.className = 'btn ' + (reset ? 'btn-primary' : 'btn-danger');
        openModal('modal-akun-aksi');
        setTimeout(() => (reset ? $('#x-baru') : $('#x-saya')).focus(), 40);
    }

    async function submitAkunAksi(e) {
        e.preventDefault();
        const reset = AK.kind === 'reset';
        const fd = new FormData();
        fd.set('id', AK.id);
        if (reset) {
            const problem = checkNewPassword($('#x-baru').value, $('#x-ulang').value);
            if (problem) { showFormError('form-akun-aksi-error', problem); $('#x-baru').focus(); return; }
            fd.set('password', $('#x-baru').value); fd.set('confirm', $('#x-ulang').value);
        }
        if (!$('#x-saya').value) { showFormError('form-akun-aksi-error', 'Isi kata sandi Anda untuk konfirmasi.'); $('#x-saya').focus(); return; }
        fd.set('sandi_saya', $('#x-saya').value);
        const j = await akunPost(reset ? 'reset' : 'hapus', fd, 'form-akun-aksi-error', $('#btn-akun-aksi'));
        if (!j) return;
        closeModal('modal-akun-aksi');
        toast(j.message);
        loadAkun();
    }

    /* ============================================================
       DOKUMEN (pilih, buat, ubah nama, bagikan, hapus)
       ============================================================ */
    const DK = { mode: 'buat' };

    async function openDokumen() {
        if (!S.auth.logged_in) { openLogin(); return; }
        try { await loadDokumen(); } catch (err) { toast(err.message, true); return; }
        renderDokumen();
        openModal('modal-dokumen');
    }

    function renderDokumen() {
        const cur = S.dok;
        const fmtCount = (n) => n + ' orang';
        $('#dok-current').innerHTML = cur ? `
            <div class="muted small">Dokumen yang sedang dibuka</div>
            <h3>${esc(cur.nama)} <span class="badge-peran">${esc(PERAN_LABEL[cur.peran] || '')}</span></h3>
            ${cur.deskripsi ? `<p class="muted small" style="margin:2px 0 6px">${esc(cur.deskripsi)}</p>` : ''}
            <div class="muted small">${fmtCount(cur.jumlah_orang)}${cur.peran !== 'pemilik' && cur.pemilik ? ' · milik ' + esc(cur.pemilik) : ''}</div>
            <div class="quick-actions" style="margin-top:10px">
                <a class="btn btn-light btn-sm" href="${API.ekspor}?format=json&dok=${cur.id}">${ic('download')}JSON</a>
                <a class="btn btn-light btn-sm" href="${API.ekspor}?format=gedcom&dok=${cur.id}">${ic('download')}GEDCOM</a>
                <a class="btn btn-light btn-sm" href="${API.ekspor}?format=csv&dok=${cur.id}">${ic('download')}CSV</a>
                ${cur.peran === 'pemilik' ? `
                    <button type="button" class="btn btn-light btn-sm" data-action="dok-ubah">${ic('pencil')}Ubah nama</button>
                    <button type="button" class="btn btn-light btn-sm" data-action="dok-bagikan">${ic('share')}Bagikan</button>
                    <button type="button" class="btn btn-ghost btn-sm" data-action="dok-hapus">Hapus dokumen…</button>`
                : `<button type="button" class="btn btn-ghost btn-sm" data-action="dok-keluar">Berhenti mengakses</button>`}
            </div>` : '<p class="muted" style="margin:0">Belum ada dokumen yang dibuka.</p>';
        $('#dok-list').innerHTML = S.doks.length ? S.doks.map((d) => `
            <li class="${cur && d.id === cur.id ? 'aktif' : ''}">
                <div><strong>${esc(d.nama)}</strong><span class="badge-peran">${esc(PERAN_LABEL[d.peran] || '')}</span>
                    <div class="muted small">${fmtCount(d.jumlah_orang)}${d.peran !== 'pemilik' && d.pemilik ? ' · milik ' + esc(d.pemilik) : ''}</div></div>
                ${cur && d.id === cur.id ? '<span class="muted small">Sedang dibuka</span>'
                    : `<button type="button" class="btn btn-light btn-sm" data-action="dok-pilih" data-id="${d.id}">Buka</button>`}
            </li>`).join('') : '<li class="muted">Belum ada dokumen.</li>';
    }

    function openDokForm(mode) {
        if (!S.auth.logged_in) { openLogin(); return; }
        DK.mode = mode;
        $('#form-dok').reset();
        showFormError('form-dok-error', '');
        const ubah = mode === 'ubah' && S.dok;
        $('#dok-form-title').textContent = ubah ? 'Ubah dokumen' : 'Dokumen baru';
        $('#btn-dok').textContent = ubah ? 'Simpan' : 'Buat dokumen';
        $('#d-contoh-wrap').hidden = !!ubah;
        $('#d-nama').value = ubah ? S.dok.nama : '';
        $('#d-deskripsi').value = ubah ? (S.dok.deskripsi || '') : '';
        openModal('modal-dok-form');
    }

    async function submitDok(e) {
        e.preventDefault();
        const nama = $('#d-nama').value.trim();
        if (!nama) { showFormError('form-dok-error', 'Nama dokumen wajib diisi.'); $('#d-nama').focus(); return; }
        const fd = new FormData();
        fd.set('nama', nama); fd.set('deskripsi', $('#d-deskripsi').value.trim());
        const ubah = DK.mode === 'ubah';
        if (ubah) fd.set('dok', S.dok.id); else fd.set('contoh', $('#d-contoh').checked ? '1' : '0');
        const j = await akunPost(null, fd, 'form-dok-error', $('#btn-dok'), API.dok + '?action=' + (ubah ? 'ubah' : 'buat'));
        if (!j) return;
        closeModal('modal-dok-form');
        toast(j.message);
        if (ubah) {
            await loadDokumen(S.dok.id);
            if (topModal() === 'modal-dokumen') renderDokumen();
        } else {
            await loadDokumen(j.dokumen.id);
            clearFamilyData();
            closeAllModals();
            await loadData();
            go('beranda');
        }
    }

    async function openBagikan() {
        if (!isOwner()) return;
        $('#form-dok-bagikan').reset();
        showFormError('form-dok-bagikan-error', '');
        $('#dok-bagikan-title').textContent = 'Bagikan "' + S.dok.nama + '"';
        openModal('modal-dok-bagikan');
        loadAkses();
        try { // saran nama pengguna
            const j = await api(API.pengguna + '?action=list');
            $('#b-username-list').innerHTML = j.items.filter((u) => !u.saya).map((u) => `<option value="${esc(u.username)}">`).join('');
        } catch (e) { /* tidak wajib */ }
    }

    async function loadAkses() {
        const list = $('#dok-akses-list');
        list.innerHTML = '<li class="muted">Memuat…</li>';
        try {
            const j = await api(`${API.dok}?action=akses&dok=${S.dok.id}`);
            list.innerHTML = j.items.length ? j.items.map((a) => `<li><div><strong>${esc(a.username)}</strong><span class="badge-peran">${esc(PERAN_LABEL[a.peran])}</span></div>
                <button type="button" class="btn btn-light btn-sm" data-action="dok-cabut" data-id="${a.id_pengguna}" data-name="${esc(a.username)}">Cabut akses</button></li>`).join('')
                : '<li class="muted">Belum dibagikan kepada siapa pun. Hanya Anda yang dapat membuka dokumen ini.</li>';
        } catch (err) { list.innerHTML = `<li class="muted">${esc(err.message)}</li>`; }
    }

    async function submitBagikan(e) {
        e.preventDefault();
        const username = $('#b-username').value.trim();
        if (!username) { showFormError('form-dok-bagikan-error', 'Isi nama pengguna yang akan diberi akses.'); return; }
        const fd = new FormData();
        fd.set('dok', S.dok.id); fd.set('username', username); fd.set('peran', $('#b-peran').value);
        const j = await akunPost(null, fd, 'form-dok-bagikan-error', $('#btn-dok-bagikan'), API.dok + '?action=bagikan');
        if (!j) return;
        $('#b-username').value = '';
        toast(j.message);
        loadAkses();
    }

    async function cabutAkses(id, name) {
        const ok = await confirmDialog({ title: 'Cabut akses?', html: `<p><strong>${esc(name)}</strong> tidak akan dapat membuka dokumen ini lagi.</p>`, confirmText: 'Cabut akses', danger: true });
        if (!ok) return;
        const fd = new FormData(); fd.set('dok', S.dok.id); fd.set('id_pengguna', id);
        try { const j = await api(API.dok + '?action=cabut', { method: 'POST', body: fd }); toast(j.message); loadAkses(); }
        catch (err) { toast(err.message, true); }
    }

    async function keluarDok() {
        const d = S.dok;
        const ok = await confirmDialog({ title: 'Berhenti mengakses dokumen?', html: `<p>Anda tidak akan dapat membuka <strong>${esc(d.nama)}</strong> lagi, kecuali pemiliknya membagikannya kembali. Datanya tidak terhapus.</p>`, confirmText: 'Berhenti mengakses', danger: true });
        if (!ok) return;
        const fd = new FormData(); fd.set('dok', d.id);
        try {
            const j = await api(API.dok + '?action=keluar', { method: 'POST', body: fd });
            toast(j.message);
            S.dok = null; try { localStorage.removeItem(dokKey()); } catch (e) { /* abaikan */ }
            closeAllModals();
            await loadData(); go('beranda');
        } catch (err) { toast(err.message, true); }
    }

    function openHapusDok() {
        if (!isOwner()) return;
        $('#form-dok-hapus').reset();
        showFormError('form-dok-hapus-error', '');
        $('#dok-hapus-nama').textContent = S.dok.nama;
        $('#dok-hapus-intro').innerHTML = `Dokumen <strong>${esc(S.dok.nama)}</strong> beserta <strong>${S.dok.jumlah_orang} orang</strong>, seluruh pernikahan,
            dan riwayatnya akan dihapus, juga bagi orang yang menerima bagiannya. Dokumen lain tidak tersentuh.
            Cadangan seluruh database dibuat otomatis lebih dulu, tetapi sebaiknya <a href="${API.ekspor}?format=json&dok=${S.dok.id}">unduh ekspor JSON dokumen ini</a> sebelum melanjutkan.`;
        openModal('modal-dok-hapus');
    }

    async function submitHapusDok(e) {
        e.preventDefault();
        if ($('#h-konfirmasi').value.trim() !== S.dok.nama) { showFormError('form-dok-hapus-error', 'Nama yang diketik belum sama persis dengan nama dokumen.'); $('#h-konfirmasi').focus(); return; }
        if (!$('#h-sandi').value) { showFormError('form-dok-hapus-error', 'Isi kata sandi Anda.'); $('#h-sandi').focus(); return; }
        const fd = new FormData();
        fd.set('dok', S.dok.id); fd.set('konfirmasi', $('#h-konfirmasi').value.trim()); fd.set('sandi_saya', $('#h-sandi').value);
        const j = await akunPost(null, fd, 'form-dok-hapus-error', $('#btn-dok-hapus'), API.dok + '?action=hapus');
        if (!j) return;
        S.dok = null; try { localStorage.removeItem(dokKey()); } catch (err) { /* abaikan */ }
        closeAllModals();
        await confirmDialog({ title: 'Dokumen dihapus', html: `<p>${esc(j.message)}</p>`, confirmText: 'Mengerti', single: true, danger: false });
        await loadData(); go('beranda');
    }

    async function logout() {
        try {
            const j = await api(API.auth + '?action=logout', { method: 'POST', body: new FormData() });
            setAuth(j);
            S.dok = null; S.doks = [];
            closeAllModals();
            toast('Anda telah keluar');
            await loadData(); // data keluarga dihapus dari memori halaman; layar kunci tampil
            applyRoute();
        } catch (err) { toast(err.message, true); }
    }

    /* ============================================================
       AKSI (delegasi klik)
       ============================================================ */
    const actions = {
        'detail': (d) => showDetail(Number(d.id)),
        'retry': () => boot(),
        'open-login': () => openLogin(),
        'open-akun': () => openAkun(),
        'open-dokumen': () => openDokumen(),
        'open-dokumen-baru': () => openDokForm('buat'),
        'dok-pilih': (d) => switchDok(Number(d.id)),
        'dok-ubah': () => openDokForm('ubah'),
        'dok-bagikan': () => openBagikan(),
        'dok-cabut': (d) => cabutAkses(Number(d.id), d.name),
        'dok-keluar': () => keluarDok(),
        'dok-hapus': () => openHapusDok(),
        'akun-keluar-lain': () => akunKeluarLain(),
        'akun-reset': (d) => openAkunAksi('reset', Number(d.id), d.name),
        'akun-hapus': (d) => openAkunAksi('hapus', Number(d.id), d.name),
        'logout': () => logout(),
        'toggle-theme': () => {
            const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            document.documentElement.setAttribute('data-theme', next);
            safeStore('fg-theme', next);
        },
        'add-person': () => { closeAllModals(); openPersonForm(null); },
        'edit-person': (d) => { closeModal('modal-detail'); openPersonForm(Number(d.id)); },
        'delete-person': (d) => deletePerson(Number(d.id)),
        'add-marriage': () => openMarriageForm(null),
        'edit-marriage': (d) => openMarriageForm(Number(d.id)),
        'delete-marriage': (d) => deleteMarriage(Number(d.id)),
        'add-child': (d) => {
            const p = person(d.id);
            const sp = S.idx.spouses.get(p.id) || [];
            const partner = sp.length === 1 ? person(sp[0].id) : null;
            const pre = {};
            // slot ayah/ibu menurut jenis kelamin; pasangan sesama jenis: pemilik data di slot ayah, pasangannya di slot ibu
            const meAyah = partner && partner.jenis_kelamin === p.jenis_kelamin ? true : p.jenis_kelamin === 'L';
            if (meAyah) pre.ayah = p.id; else pre.ibu = p.id;
            if (partner) { if (meAyah) pre.ibu = partner.id; else pre.ayah = partner.id; }
            closeModal('modal-detail'); openPersonForm(null, pre);
        },
        'add-spouse': (d) => {
            const p = person(d.id);
            closeModal('modal-detail');
            openMarriageForm(null, { a: p.id });
        },
        'view-in-tree': (d) => { closeAllModals(); go('silsilah', treeParams(Number(d.id))); },
        'rel-from': (d) => { closeAllModals(); go('hubungan', { a: d.id }); },
        'backup-create': async () => {
            try { const j = await api(API.backup + '?action=create', { method: 'POST', body: new FormData() }); toast(j.message); loadBackups(); }
            catch (err) { toast(err.message, true); }
        },
        'open-import': () => openImport(),
        'history-more': () => loadHistory(false),
        'history-undo': (d) => undoHistory(d.kelompok, Number(d.count)),
        'history-view': (d) => showHistoryDetail(Number(d.id)),
        'history-purge': () => purgeHistory(),
        'suk-from': (d) => { closeAllModals(); go('suksesi', sukParams({ p: d.id })); },
        'suk-pick': (d) => { SK.holder = d.id; go('suksesi', sukParams()); },
        'suk-view': (d) => { SK.view = d.view === 'tree' ? 'tree' : 'list'; go('suksesi', sukParams()); },
        'rel-swap': () => { const a = $('#rel-a'), b = $('#rel-b'); const t = a.value; a.value = b.value; b.value = t; syncCombos(); renderRelation(); },
        'seed': async () => {
            try { const j = await api(API.seed, { method: 'POST', body: new FormData() }); toast(j.message); await refresh(); }
            catch (err) { toast(err.message, true); }
        },
        'more-people': () => { S.people.limit += 50; renderPeople(); },
        'zoom-in': () => zoomAt(1.2),
        'zoom-out': () => zoomAt(1 / 1.2),
        'zoom-fit': () => fitTree(true),
        'tree-expand': () => setAllBranches(false),
        'tree-collapse': () => setAllBranches(true),
        'tree-print': () => window.print(),
        'tree-fullscreen': () => setTreeFullscreen(!document.documentElement.classList.contains('tree-fs')),
        'add-relative': (d) => { closeModal('modal-detail'); openRelative(Number(d.id), d.kind); },
        'relatif-tab': (d) => setRelativeTab(d.tab),
        'toggle-branch': (d) => toggleBranch(d.id),
        'jump-person': (d) => {
            const li = $(`#tree-canvas li[data-node="${d.id}"]`);
            const hostCard = li ? $(':scope > .couple > .person-card[data-host]', li) : null;
            if (!focusPerson(Number(d.id), hostCard)) toast('Orang ini tidak tampil pada bagan saat ini', true);
        },
        'tree-opt': (d) => {
            if (!T.rootId) return;
            T.opts[d.opt] = !T.opts[d.opt];
            go('silsilah', treeParams());
            T.dirty = true; applyRoute();
        },
    };

    document.addEventListener('click', (e) => {
        const el = e.target.closest('[data-action]');
        if (!el || el.disabled) return;
        const fn = actions[el.dataset.action];
        if (fn) { e.preventDefault(); fn(el.dataset); }
    });

    /* ---------------- Inisialisasi ---------------- */
    document.addEventListener('DOMContentLoaded', () => {
        setupModals();
        setupTreeFullscreen();
        setupPersonForm();
        setupTreeInteractions();
        setupTreeSearch();
        enhanceCombo($('#select-root'), { showEmpty: true, placeholder: 'Ketik nama untuk mencari…' });
        enhanceCombo($('#rel-a'), { placeholder: 'Ketik nama untuk mencari…' });
        enhanceCombo($('#rel-b'), { placeholder: 'Ketik nama untuk mencari…' });
        enhanceCombo($('#suk-person'), { placeholder: 'Ketik nama pemegang takhta/gelar…' });
        fillRuleSelect();
        $('#suk-person').addEventListener('change', (e) => { SK.holder = e.target.value; go('suksesi', sukParams()); });
        $('#suk-rule').addEventListener('change', (e) => { SK.rule = e.target.value; go('suksesi', sukParams()); });
        $('#suk-limit').addEventListener('change', (e) => { SK.limit = Number(e.target.value); go('suksesi', sukParams()); });
        $('#suk-excl').addEventListener('change', (e) => { SK.excl = e.target.checked; go('suksesi', sukParams()); });
        $('#suk-adopt').addEventListener('change', (e) => { SK.adopt = e.target.checked; go('suksesi', sukParams()); });
        $('#suk-step').addEventListener('change', (e) => { SK.step = e.target.checked; go('suksesi', sukParams()); });
        $('#form-pernikahan').addEventListener('submit', submitMarriage);
        $('#p-status').addEventListener('change', (e) => { $('#p-cerai-wrap').hidden = e.target.value !== 'cerai'; });
        $('#form-login').addEventListener('submit', submitLogin);
        $('#form-sandi').addEventListener('submit', submitSandi);
        $('#form-akun-baru').addEventListener('submit', submitAkunBaru);
        $('#form-akun-aksi').addEventListener('submit', submitAkunAksi);
        $('#form-dok').addEventListener('submit', submitDok);
        $('#form-dok-bagikan').addEventListener('submit', submitBagikan);
        $('#form-dok-hapus').addEventListener('submit', submitHapusDok);
        $('#form-relatif').addEventListener('submit', submitRelative);
        $('#form-impor').addEventListener('submit', submitImport);
        $('#imp-file').addEventListener('change', onImportFile);
        $$('input[name="imode"]').forEach((r) => r.addEventListener('change', updateImportState));
        $('#imp-confirm').addEventListener('input', updateImportState);
        $('#r-hidup').addEventListener('change', (e) => { $('#r-wafat-wrap').hidden = e.target.checked; if (!e.target.checked) $('#r-wafat').focus(); });
        $('#r-existing').addEventListener('change', () => { updateWedOption(); renderKidsPick(); });
        $('#r-allgender').addEventListener('change', () => { fillExisting(); updateWedOption(); renderKidsPick(); });

        $('#search-orang').addEventListener('input', debounce((e) => { S.people.q = e.target.value; S.people.limit = 50; renderPeople(); }, 150));
        $('#filter-status').addEventListener('change', (e) => { S.people.status = e.target.value; S.people.limit = 50; renderPeople(); });
        $('#filter-gender').addEventListener('change', (e) => { S.people.gender = e.target.value; S.people.limit = 50; renderPeople(); });
        $('#sort-orang').addEventListener('change', (e) => { S.people.sort = e.target.value; renderPeople(); });
        $('#select-root').addEventListener('change', (e) => {
            T.rootId = e.target.value ? Number(e.target.value) : null;
            T.collapsed.clear();
            go('silsilah', treeParams());
            T.dirty = true; applyRoute();
        });
        // Opsi sembunyikan foto profil pada bagan (diingat di browser)
        try { T.hidePhotos = localStorage.getItem('fg-hide-photos') === '1'; } catch (e) { T.hidePhotos = false; }
        $('#tree-photos').checked = !T.hidePhotos;
        $('#tree-photos').addEventListener('change', (e) => {
            T.hidePhotos = !e.target.checked;
            safeStore('fg-hide-photos', T.hidePhotos ? '1' : '0');
            $('#tree-canvas').classList.toggle('no-photos', T.hidePhotos);
            layoutConnectors(); // ukuran kartu berubah -> posisi garis dihitung ulang
        });
        // Gaya bagan (poster / klasik) & pewarnaan (per cabang / jenis kelamin), diingat di browser
        const applyChartPrefs = () => {
            document.documentElement.dataset.chart = T.style;
            $('#tree-style').value = T.style;
            $('#tree-color').value = T.colorBy;
            $('#tree-color').disabled = T.style !== 'poster';
            $('#tree-color').title = T.style === 'poster' ? '' : 'Pewarnaan cabang hanya tersedia pada gaya Poster';
            $('#view-silsilah').dataset.color = T.style === 'poster' ? T.colorBy : 'gender';
            const c = $('#tree-canvas');
            if (c) c.classList.toggle('color-branch', T.colorBy === 'cabang');
            layoutConnectors(); // ukuran kartu berubah -> posisi garis dihitung ulang
        };
        try {
            T.style = localStorage.getItem('fg-chart-style') === 'klasik' ? 'klasik' : 'poster';
            T.colorBy = localStorage.getItem('fg-chart-color') === 'gender' ? 'gender' : 'cabang';
        } catch (e) { /* bawaan: poster, per cabang */ }
        applyChartPrefs();
        $('#tree-style').addEventListener('change', (e) => {
            T.style = e.target.value === 'klasik' ? 'klasik' : 'poster';
            safeStore('fg-chart-style', T.style);
            applyChartPrefs();
        });
        $('#tree-color').addEventListener('change', (e) => {
            T.colorBy = e.target.value === 'gender' ? 'gender' : 'cabang';
            safeStore('fg-chart-color', T.colorBy);
            applyChartPrefs();
        });
        $('#rel-a').addEventListener('change', renderRelation);
        $('#rel-b').addEventListener('change', renderRelation);

        window.addEventListener('hashchange', applyRoute);
        boot();
    });
})();
