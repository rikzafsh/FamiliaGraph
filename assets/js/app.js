/* ============================================================
   Sistem Silsilah Keluarga — app.js
   Semua komunikasi ke server melalui fetch() ke folder /api/
   ============================================================ */

const API_ORANG = 'api/orang.php';
const API_PERNIKAHAN = 'api/pernikahan.php';
const API_TREE = 'api/tree.php';

let listOrangCache = [];   // untuk lookup nama cepat & isi dropdown
let currentDetailPersonId = null;

document.addEventListener('DOMContentLoaded', () => {
    initTabs();
    initModalClosers();
    initFormOrang();
    initFormPernikahan();

    loadOrang();
    loadPernikahan();
    loadTreeRootOptions();
    loadTree();

    document.getElementById('search-orang').addEventListener('input', debounce((e) => {
        loadOrang(e.target.value);
    }, 300));

    document.getElementById('btn-tambah-orang').addEventListener('click', () => openFormOrang());
    document.getElementById('btn-tambah-pernikahan').addEventListener('click', () => openFormPernikahan());
    document.getElementById('btn-refresh-tree').addEventListener('click', loadTree);
    document.getElementById('select-root').addEventListener('change', loadTree);

    document.getElementById('f-masih-hidup').addEventListener('change', (e) => {
        document.getElementById('wrap-tahun-wafat').style.display = e.target.checked ? 'none' : 'block';
    });

    document.getElementById('btn-hapus-foto').addEventListener('click', () => {
        document.getElementById('f-hapus-foto').value = '1';
        document.getElementById('foto-preview-wrap').style.display = 'none';
        document.getElementById('f-foto').value = '';
        showToast('Foto akan dihapus setelah disimpan');
    });

    document.getElementById('btn-edit-dari-detail').addEventListener('click', () => {
        closeModal('modal-detail');
        if (currentDetailPersonId) openFormOrang(currentDetailPersonId);
    });
});

/* ---------------------------------------------------------- */
/* Utilitas umum                                                */
/* ---------------------------------------------------------- */
function debounce(fn, delay) {
    let t;
    return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), delay); };
}

function showToast(message, isError = false) {
    const toast = document.getElementById('toast');
    toast.textContent = message;
    toast.className = 'toast show' + (isError ? ' error' : '');
    setTimeout(() => { toast.className = 'toast'; }, 3000);
}

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str).replace(/[&<>"']/g, (m) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[m]));
}

function formatNamaLengkap(p) {
    const parts = [];
    if (p.gelar_depan) parts.push(p.gelar_depan);
    parts.push(p.nama_lengkap);
    let nama = parts.join(' ');
    if (p.gelar_belakang) nama += ', ' + p.gelar_belakang;
    return nama;
}

function formatTahun(p) {
    const lahir = p.tahun_lahir || '?';
    const wafat = (p.masih_hidup == 1 || p.masih_hidup === true) ? 'sekarang' : (p.tahun_wafat || '?');
    return `${lahir} – ${wafat}`;
}

async function apiFetch(url, options = {}) {
    const res = await fetch(url, options);
    let json;
    try {
        json = await res.json();
    } catch (e) {
        throw new Error('Respons server tidak valid');
    }
    if (!res.ok || json.success === false) {
        throw new Error(json.message || 'Terjadi kesalahan');
    }
    return json;
}

/* ---------------------------------------------------------- */
/* Tabs                                                        */
/* ---------------------------------------------------------- */
function initTabs() {
    document.querySelectorAll('.tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.tab-btn').forEach((b) => b.classList.remove('active'));
            document.querySelectorAll('.tab-panel').forEach((p) => p.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById(btn.dataset.tab).classList.add('active');
        });
    });
}

/* ---------------------------------------------------------- */
/* Modal helpers                                                */
/* ---------------------------------------------------------- */
function openModal(id) { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

function initModalClosers() {
    document.querySelectorAll('[data-close]').forEach((el) => {
        el.addEventListener('click', () => closeModal(el.dataset.close));
    });
    document.querySelectorAll('.modal-overlay').forEach((overlay) => {
        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) closeModal(overlay.id);
        });
    });
}

/* ============================================================
   DATA ORANG
   ============================================================ */
async function loadOrang(q = '') {
    const tbody = document.getElementById('tbody-orang');
    try {
        const url = API_ORANG + '?action=list' + (q ? '&q=' + encodeURIComponent(q) : '');
        const { data } = await apiFetch(url);
        listOrangCache = data;

        if (!data.length) {
            tbody.innerHTML = '<tr><td colspan="9" class="empty-row">Belum ada data. Silakan tambah data orang.</td></tr>';
            return;
        }

        tbody.innerHTML = data.map((p) => `
            <tr>
                <td>${p.foto_url
                    ? `<img class="avatar-sm" src="${escapeHtml(p.foto_url)}" alt="">`
                    : `<div class="avatar-sm-placeholder">${escapeHtml((p.nama_lengkap || '?').charAt(0))}</div>`}
                </td>
                <td><strong>${escapeHtml(formatNamaLengkap(p))}</strong>${p.nama_panggilan ? `<br><small>(${escapeHtml(p.nama_panggilan)})</small>` : ''}</td>
                <td><span class="badge ${p.jenis_kelamin === 'P' ? 'badge-p' : 'badge-l'}">${p.jenis_kelamin === 'P' ? 'P' : 'L'}</span></td>
                <td>${escapeHtml(p.tahun_lahir || '-')}</td>
                <td>${p.masih_hidup == 1 ? '-' : escapeHtml(p.tahun_wafat || '?')}</td>
                <td>${escapeHtml(p.nama_ayah || '-')}</td>
                <td>${escapeHtml(p.nama_ibu || '-')}</td>
                <td>${escapeHtml(p.anak_ke || '-')}</td>
                <td class="action-cell">
                    <button class="btn btn-secondary btn-sm" onclick="openFormOrang(${p.id})">Edit</button>
                    <button class="btn btn-danger btn-sm" onclick="hapusOrang(${p.id}, '${escapeHtml(p.nama_lengkap).replace(/'/g, "\\'")}')">Hapus</button>
                </td>
            </tr>
        `).join('');
    } catch (err) {
        tbody.innerHTML = `<tr><td colspan="9" class="empty-row">Gagal memuat data: ${escapeHtml(err.message)}</td></tr>`;
    }
}

async function populateOrangDropdowns(excludeId = 0) {
    const { data } = await apiFetch(API_ORANG + '?action=options&exclude=' + excludeId);

    const ayahOptions = data.filter((o) => o.jenis_kelamin === 'L');
    const ibuOptions = data.filter((o) => o.jenis_kelamin === 'P');

    const selAyah = document.getElementById('f-id-ayah');
    const selIbu = document.getElementById('f-id-ibu');
    selAyah.innerHTML = '<option value="">-- Tidak diketahui / tidak ada dalam data --</option>' +
        ayahOptions.map((o) => `<option value="${o.id}">${escapeHtml(o.nama_lengkap)}</option>`).join('');
    selIbu.innerHTML = '<option value="">-- Tidak diketahui / tidak ada dalam data --</option>' +
        ibuOptions.map((o) => `<option value="${o.id}">${escapeHtml(o.nama_lengkap)}</option>`).join('');

    return data;
}

function resetFormOrang() {
    const form = document.getElementById('form-orang');
    form.reset();
    document.getElementById('f-id').value = '';
    document.getElementById('f-hapus-foto').value = '0';
    document.getElementById('foto-preview-wrap').style.display = 'none';
    document.getElementById('wrap-tahun-wafat').style.display = 'none';
    document.getElementById('f-masih-hidup').checked = true;
    document.getElementById('form-orang-error').classList.remove('show');
}

async function openFormOrang(id = null) {
    resetFormOrang();
    await populateOrangDropdowns(id || 0);

    if (id) {
        document.getElementById('modal-orang-title').textContent = 'Edit Data Orang';
        try {
            const { data: p } = await apiFetch(API_ORANG + '?action=get&id=' + id);
            document.getElementById('f-id').value = p.id;
            document.getElementById('f-gelar-depan').value = p.gelar_depan || '';
            document.getElementById('f-gelar-belakang').value = p.gelar_belakang || '';
            document.getElementById('f-nama-lengkap').value = p.nama_lengkap || '';
            document.getElementById('f-nama-panggilan').value = p.nama_panggilan || '';
            document.getElementById('f-jenis-kelamin').value = p.jenis_kelamin || 'L';
            document.getElementById('f-tahun-lahir').value = p.tahun_lahir || '';
            document.getElementById('f-anak-ke').value = p.anak_ke || '';
            document.getElementById('f-masih-hidup').checked = p.masih_hidup == 1;
            document.getElementById('wrap-tahun-wafat').style.display = p.masih_hidup == 1 ? 'none' : 'block';
            document.getElementById('f-tahun-wafat').value = p.tahun_wafat || '';
            document.getElementById('f-id-ayah').value = p.id_ayah || '';
            document.getElementById('f-id-ibu').value = p.id_ibu || '';
            document.getElementById('f-alamat').value = p.alamat || '';
            document.getElementById('f-catatan').value = p.catatan || '';

            if (p.foto_url) {
                document.getElementById('foto-preview').src = p.foto_url;
                document.getElementById('foto-preview-wrap').style.display = 'flex';
            }
        } catch (err) {
            showToast(err.message, true);
            return;
        }
    } else {
        document.getElementById('modal-orang-title').textContent = 'Tambah Orang';
    }

    openModal('modal-orang');
}

function initFormOrang() {
    document.getElementById('form-orang').addEventListener('submit', async (e) => {
        e.preventDefault();
        const errBox = document.getElementById('form-orang-error');
        errBox.classList.remove('show');

        const formData = new FormData(e.target);
        // checkbox unchecked tidak terkirim otomatis; pastikan nilainya eksplisit
        formData.set('masih_hidup', document.getElementById('f-masih-hidup').checked ? '1' : '0');

        try {
            await apiFetch(API_ORANG + '?action=save', { method: 'POST', body: formData });
            closeModal('modal-orang');
            showToast('Data orang berhasil disimpan');
            loadOrang();
            loadTreeRootOptions();
            loadTree();
        } catch (err) {
            errBox.textContent = err.message;
            errBox.classList.add('show');
        }
    });
}

async function hapusOrang(id, nama) {
    if (!confirm(`Yakin ingin menghapus data "${nama}"? Tindakan ini tidak dapat dibatalkan.`)) return;
    try {
        const fd = new FormData();
        fd.append('id', id);
        await apiFetch(API_ORANG + '?action=delete', { method: 'POST', body: fd });
        showToast('Data berhasil dihapus');
        loadOrang();
        loadTreeRootOptions();
        loadTree();
    } catch (err) {
        showToast(err.message, true);
    }
}

/* ============================================================
   DATA PERNIKAHAN
   ============================================================ */
async function loadPernikahan() {
    const tbody = document.getElementById('tbody-pernikahan');
    try {
        const { data } = await apiFetch(API_PERNIKAHAN + '?action=list');
        if (!data.length) {
            tbody.innerHTML = '<tr><td colspan="5" class="empty-row">Belum ada data pernikahan.</td></tr>';
            return;
        }
        tbody.innerHTML = data.map((p) => `
            <tr>
                <td>${escapeHtml(p.nama_suami)}</td>
                <td>${escapeHtml(p.nama_istri)}</td>
                <td>${escapeHtml(p.tahun_menikah || '-')}</td>
                <td>${escapeHtml(p.catatan || '-')}</td>
                <td class="action-cell">
                    <button class="btn btn-secondary btn-sm" onclick="openFormPernikahan(${p.id})">Edit</button>
                    <button class="btn btn-danger btn-sm" onclick="hapusPernikahan(${p.id})">Hapus</button>
                </td>
            </tr>
        `).join('');
    } catch (err) {
        tbody.innerHTML = `<tr><td colspan="5" class="empty-row">Gagal memuat data: ${escapeHtml(err.message)}</td></tr>`;
    }
}

async function populatePernikahanDropdowns() {
    const { data } = await apiFetch(API_ORANG + '?action=options');
    const suami = data.filter((o) => o.jenis_kelamin === 'L');
    const istri = data.filter((o) => o.jenis_kelamin === 'P');

    document.getElementById('p-id-suami').innerHTML = '<option value="">-- Pilih --</option>' +
        suami.map((o) => `<option value="${o.id}">${escapeHtml(o.nama_lengkap)}</option>`).join('');
    document.getElementById('p-id-istri').innerHTML = '<option value="">-- Pilih --</option>' +
        istri.map((o) => `<option value="${o.id}">${escapeHtml(o.nama_lengkap)}</option>`).join('');
}

function resetFormPernikahan() {
    document.getElementById('form-pernikahan').reset();
    document.getElementById('p-id').value = '';
    document.getElementById('form-pernikahan-error').classList.remove('show');
}

async function openFormPernikahan(id = null) {
    resetFormPernikahan();
    await populatePernikahanDropdowns();

    if (id) {
        document.getElementById('modal-pernikahan-title').textContent = 'Edit Pernikahan';
        try {
            const { data: p } = await apiFetch(API_PERNIKAHAN + '?action=get&id=' + id);
            document.getElementById('p-id').value = p.id;
            document.getElementById('p-id-suami').value = p.id_suami;
            document.getElementById('p-id-istri').value = p.id_istri;
            document.getElementById('p-tahun-menikah').value = p.tahun_menikah || '';
            document.getElementById('p-catatan').value = p.catatan || '';
        } catch (err) {
            showToast(err.message, true);
            return;
        }
    } else {
        document.getElementById('modal-pernikahan-title').textContent = 'Tambah Pernikahan';
    }

    openModal('modal-pernikahan');
}

function initFormPernikahan() {
    document.getElementById('form-pernikahan').addEventListener('submit', async (e) => {
        e.preventDefault();
        const errBox = document.getElementById('form-pernikahan-error');
        errBox.classList.remove('show');

        const formData = new FormData(e.target);
        try {
            await apiFetch(API_PERNIKAHAN + '?action=save', { method: 'POST', body: formData });
            closeModal('modal-pernikahan');
            showToast('Data pernikahan berhasil disimpan');
            loadPernikahan();
            loadTree();
        } catch (err) {
            errBox.textContent = err.message;
            errBox.classList.add('show');
        }
    });
}

async function hapusPernikahan(id) {
    if (!confirm('Yakin ingin menghapus data pernikahan ini?')) return;
    try {
        const fd = new FormData();
        fd.append('id', id);
        await apiFetch(API_PERNIKAHAN + '?action=delete', { method: 'POST', body: fd });
        showToast('Data pernikahan berhasil dihapus');
        loadPernikahan();
        loadTree();
    } catch (err) {
        showToast(err.message, true);
    }
}

/* ============================================================
   BAGAN SILSILAH
   ============================================================ */
async function loadTreeRootOptions() {
    try {
        const { data } = await apiFetch(API_ORANG + '?action=list');
        const sel = document.getElementById('select-root');
        const currentValue = sel.value;
        sel.innerHTML = '<option value="">-- Tampilkan semua garis keturunan (leluhur teratas) --</option>' +
            data.map((o) => `<option value="${o.id}">${escapeHtml(formatNamaLengkap(o))}</option>`).join('');
        sel.value = currentValue;
    } catch (err) {
        // diamkan; dropdown root bukan bagian kritikal
    }
}

async function loadTree() {
    const container = document.getElementById('tree-container');
    const rootId = document.getElementById('select-root').value;
    container.innerHTML = '<p class="empty-row">Memuat bagan...</p>';

    try {
        const url = API_TREE + (rootId ? '?root=' + rootId : '');
        const { data } = await apiFetch(url);

        if (!data.length) {
            container.innerHTML = '<p class="empty-row">Belum ada data untuk ditampilkan. Tambahkan data orang terlebih dahulu.</p>';
            return;
        }

        container.innerHTML = '';

        const legend = document.createElement('div');
        legend.className = 'tree-legend';
        legend.innerHTML = `
            <span><span class="legend-dot" style="background:#3b6ea5"></span> Laki-laki</span>
            <span><span class="legend-dot" style="background:#b5548a"></span> Perempuan</span>
            <span>⚭ = tahun menikah</span>
            <span>Klik kartu untuk melihat detail</span>
        `;
        container.appendChild(legend);

        const ul = document.createElement('ul');
        ul.className = 'tree-root';
        data.forEach((node) => ul.appendChild(renderTreeNode(node)));
        container.appendChild(ul);
    } catch (err) {
        container.innerHTML = `<p class="empty-row">Gagal memuat bagan: ${escapeHtml(err.message)}</p>`;
    }
}

function renderTreeNode(node) {
    const li = document.createElement('li');

    const coupleDiv = document.createElement('div');
    coupleDiv.className = 'couple';
    coupleDiv.appendChild(renderPersonCard(node));

    (node.pasangan || []).forEach((pasangan) => {
        if (!pasangan) return;
        const badge = document.createElement('span');
        badge.className = 'married-connector';
        badge.textContent = pasangan.tahun_menikah ? `⚭ ${pasangan.tahun_menikah}` : '⚭';
        coupleDiv.appendChild(badge);
        coupleDiv.appendChild(renderPersonCard(pasangan));
    });

    li.appendChild(coupleDiv);

    if (node.anak && node.anak.length) {
        const ul = document.createElement('ul');
        node.anak.forEach((child) => ul.appendChild(renderTreeNode(child)));
        li.appendChild(ul);
    }

    return li;
}

function renderPersonCard(p) {
    const div = document.createElement('div');
    div.className = 'person-card ' + (p.jenis_kelamin === 'P' ? 'female' : 'male') + (p.masih_hidup ? '' : ' deceased');

    const initials = (p.nama_lengkap || '?').trim().split(/\s+/).slice(0, 2).map((w) => w.charAt(0)).join('').toUpperCase();

    div.innerHTML = `
        ${p.foto
            ? `<img src="${escapeHtml(p.foto)}" alt="${escapeHtml(p.nama_lengkap)}">`
            : `<div class="no-photo">${escapeHtml(initials)}</div>`}
        <div class="person-name">${escapeHtml(formatNamaLengkap(p))}</div>
        <div class="person-years">${escapeHtml(formatTahun(p))}${!p.masih_hidup ? ' <span class="person-wafat-mark">†</span>' : ''}</div>
    `;

    div.addEventListener('click', () => showDetail(p.id));
    return div;
}

async function showDetail(id) {
    currentDetailPersonId = id;
    const content = document.getElementById('detail-content');
    content.innerHTML = '<p>Memuat...</p>';
    openModal('modal-detail');

    try {
        const { data: p } = await apiFetch(API_ORANG + '?action=get&id=' + id);
        content.innerHTML = `
            ${p.foto_url ? `<img src="${escapeHtml(p.foto_url)}" alt="">` : ''}
            <dl>
                <dt>Nama Lengkap</dt><dd>${escapeHtml(formatNamaLengkap(p))}</dd>
                ${p.nama_panggilan ? `<dt>Nama Panggilan</dt><dd>${escapeHtml(p.nama_panggilan)}</dd>` : ''}
                <dt>Jenis Kelamin</dt><dd>${p.jenis_kelamin === 'P' ? 'Perempuan' : 'Laki-laki'}</dd>
                <dt>Tahun</dt><dd>${escapeHtml(formatTahun(p))}</dd>
                ${p.anak_ke ? `<dt>Anak ke-</dt><dd>${escapeHtml(p.anak_ke)}</dd>` : ''}
                ${p.alamat ? `<dt>Alamat</dt><dd>${escapeHtml(p.alamat)}</dd>` : ''}
                ${p.catatan ? `<dt>Catatan</dt><dd>${escapeHtml(p.catatan)}</dd>` : ''}
            </dl>
        `;
    } catch (err) {
        content.innerHTML = `<p>Gagal memuat detail: ${escapeHtml(err.message)}</p>`;
    }
}
