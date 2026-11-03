/* Jalankan:  node tests/graph.test.js   (tanpa dependensi) */
const assert = require('assert');
const FG = require('../assets/js/graph.js');

let passed = 0;
function test(name, fn) {
    try { fn(); passed++; console.log('  ✓ ' + name); }
    catch (e) { console.error('  ✗ ' + name + '\n    ' + e.message); process.exitCode = 1; }
}

/* ---- Data contoh (sama dengan includes/seed.php; id mengikuti urutan penyisipan) ---- */
const P = (id, nama, jk, lahir, wafat, ayah, ibu, anak_ke) => ({
    id, nama_lengkap: nama, jenis_kelamin: jk, tahun_lahir: lahir, tahun_wafat: wafat || null,
    masih_hidup: !wafat, id_ayah: ayah || null, id_ibu: ibu || null, anak_ke: anak_ke || null,
});
const orang = [
    P(1, 'Suparman Wijaya', 'L', 1940, 2012), P(2, 'Siti Aminah', 'P', 1944, 2020),
    P(3, 'Kusuma Hadi', 'L', 1938, 2009), P(4, 'Sri Wahyuni', 'P', 1942),
    P(5, 'Budi Santoso Wijaya', 'L', 1966, 0, 1, 2, 1), P(6, 'Dewi Lestari Wijaya', 'P', 1969, 0, 1, 2, 2),
    P(7, 'Agus Wijaya', 'L', 1972, 0, 1, 2, 3), P(8, 'Hendra Kusuma', 'L', 1965, 0, 3, 4, 1),
    P(9, 'Rina Marlina', 'P', 1968), P(10, 'Lina Kartika', 'P', 1974), P(11, 'Maya Anggraini', 'P', 1980),
    P(12, 'Andi Pratama', 'L', 1994, 0, 5, 9, 1), P(13, 'Putri Maharani', 'P', 1997, 0, 5, 9, 2),
    P(14, 'Nadia Kusuma', 'P', 1996, 0, 8, 6, 1), P(15, 'Raka Wijaya', 'L', 1999, 0, 7, 10, 1),
    P(16, 'Salsa Wijaya', 'P', 2010, 0, 7, 11, 2), P(17, 'Citra Dewi', 'P', 1995),
    P(18, 'Kenzo Pratama', 'L', 2023, 0, 12, 17, 1),
];
const nikah = [
    { id: 1, id_suami: 1, id_istri: 2, tahun_menikah: 1965 }, { id: 2, id_suami: 3, id_istri: 4, tahun_menikah: 1962 },
    { id: 3, id_suami: 5, id_istri: 9, tahun_menikah: 1992 }, { id: 4, id_suami: 8, id_istri: 6, tahun_menikah: 1993 },
    { id: 5, id_suami: 7, id_istri: 10, tahun_menikah: 1998 }, { id: 6, id_suami: 7, id_istri: 11, tahun_menikah: 2008 },
    { id: 7, id_suami: 12, id_istri: 17, tahun_menikah: 2021 },
];
const idx = FG.buildIndex(orang, nikah);
const name = (id) => idx.people.get(id).nama_lengkap;

/** Kumpulkan semua id yang tampil (node + kartu pasangan) */
function collectShown(roots) {
    const all = [];
    (function walk(n) { all.push(n.id); n.spouses.forEach((s) => all.push(s.person.id)); n.children.forEach(walk); })({ id: -1, spouses: [], children: roots });
    return all.filter((x) => x !== -1);
}
const find = (roots, id) => { let r = null; (function w(n) { if (n.id === id) r = n; n.children.forEach(w); })({ id: -1, children: roots }); return r; };

console.log('Pohon keturunan');
test('menampilkan 2 keluarga besar sebagai akar (urut tahun lahir)', () => {
    const { roots } = FG.buildDescendantTree(idx);
    assert.deepStrictEqual(roots.map((r) => name(r.id)), ['Kusuma Hadi', 'Suparman Wijaya']);
});
test('semua 18 orang tampil dan tidak ada yang hilang', () => {
    const shown = new Set(collectShown(FG.buildDescendantTree(idx).roots));
    assert.strictEqual(shown.size, 18);
});
test('anak tampil di bawah keluarga pernikahan orang tuanya, urut anak_ke', () => {
    const { roots } = FG.buildDescendantTree(idx);
    const sup = roots.find((r) => r.id === 1);
    assert.deepStrictEqual(sup.children.map((c) => name(c.id)), ['Budi Santoso Wijaya', 'Dewi Lestari Wijaya', 'Agus Wijaya']);
});
test('menantu tanpa orang tua tampil sebagai kartu pasangan, bukan akar', () => {
    const { roots } = FG.buildDescendantTree(idx);
    assert.ok(!roots.some((r) => r.id === 9), 'Rina tidak boleh jadi akar');
    assert.deepStrictEqual(find(roots, 5).spouses.map((s) => name(s.person.id)), ['Rina Marlina']);
});
test('dua pasangan sama-sama punya orang tua: ditampilkan di keluarga suami, anak tidak ganda', () => {
    const { roots } = FG.buildDescendantTree(idx);
    const hendra = find(roots, 8);
    assert.deepStrictEqual(hendra.spouses.map((s) => name(s.person.id)), ['Dewi Lestari Wijaya']);
    assert.deepStrictEqual(hendra.children.map((c) => name(c.id)), ['Nadia Kusuma']);
    const dewi = find(roots, 6);
    assert.strictEqual(dewi.children.length, 0, 'Nadia tidak boleh muncul dua kali');
    assert.strictEqual(dewi.links[0].hostId, 8, 'Dewi diberi penanda menikah ke keluarga Hendra');
});
test('pernikahan kedua: kedua istri tampil, anak diberi penanda ibu masing-masing', () => {
    const agus = find(FG.buildDescendantTree(idx).roots, 7);
    assert.deepStrictEqual(agus.spouses.map((s) => name(s.person.id)), ['Lina Kartika', 'Maya Anggraini']);
    assert.deepStrictEqual(agus.children.map((c) => [name(c.id), c.via]), [['Raka Wijaya', 10], ['Salsa Wijaya', 11]]);
});
test('empat generasi sampai Kenzo', () => {
    const { roots } = FG.buildDescendantTree(idx);
    assert.ok(find(roots, 18));
    assert.strictEqual(FG.computeStats(idx).generasi, 4);
});
test('"mulai dari" Dewi menampilkan keluarga suaminya (bukan Dewi sendirian) dan menyorot Dewi', () => {
    const t = FG.buildDescendantTree(idx, 6);
    assert.strictEqual(t.focusId, 6);
    assert.strictEqual(t.roots[0].id, 8);
    assert.strictEqual(t.roots[0].children[0].id, 14);
});
test('"mulai dari" menantu (Rina) menampilkan keluarga Budi', () => {
    const t = FG.buildDescendantTree(idx, 9);
    assert.strictEqual(t.roots[0].id, 5);
    assert.strictEqual(t.roots[0].children.length, 2);
});

console.log('Kasus tepi (bug lama)');
test('anak yang hanya tercatat punya ibu (ibu hanya kartu pasangan) TIDAK hilang', () => {
    const o2 = orang.concat([P(19, 'Tono', 'L', 1999, 0, null, 9, 3)]);
    const t = FG.buildDescendantTree(FG.buildIndex(o2, nikah));
    const budi = find(t.roots, 5);
    assert.ok(budi.children.some((c) => c.id === 19), 'Tono harus tampil di bawah keluarga Budi & Rina');
});
test('data siklus (A ayah B, B ayah A) tidak membuat loop tak hingga dan tidak menghilangkan orang', () => {
    const bad = [P(1, 'A', 'L', 1950, 0, 2), P(2, 'B', 'L', 1980, 0, 1)];
    const i2 = FG.buildIndex(bad, []);
    const shown = new Set(collectShown(FG.buildDescendantTree(i2).roots));
    assert.strictEqual(shown.size, 2);
    assert.ok(FG.buildAncestorTree(i2, 1));
});
test('orang tua yang tidak ada di data dianggap tidak diketahui', () => {
    const i2 = FG.buildIndex([P(1, 'X', 'L', 1990, 0, 999)], []);
    assert.strictEqual(i2.people.get(1).id_ayah, null);
});
test('data kosong tidak error', () => {
    const i0 = FG.buildIndex([], []);
    assert.deepStrictEqual(FG.buildDescendantTree(i0).roots, []);
    assert.strictEqual(FG.computeStats(i0).total, 0);
});

console.log('Pohon leluhur');
test('leluhur Nadia: Hendra (Kusuma, Wahyuni) dan Dewi (Suparman, Aminah)', () => {
    const t = FG.buildAncestorTree(idx, 14);
    assert.deepStrictEqual(t.parents.map((p) => name(p.id)), ['Hendra Kusuma', 'Dewi Lestari Wijaya']);
    assert.deepStrictEqual(t.parents[0].parents.map((p) => name(p.id)), ['Kusuma Hadi', 'Sri Wahyuni']);
});

console.log('Bagan leluhur (atas -> bawah)');
const allIn = (roots) => { const a = []; (function w(n) { a.push(n.id); n.spouses.forEach((s) => a.push(s.person.id)); n.children.forEach(w); })({ id: -1, spouses: [], children: roots }); return a.filter((v) => v !== -1); };
test('leluhur Nadia: dua garis keluarga, leluhur tertua di akar, Nadia di bawah', () => {
    const c = FG.buildAncestorChart(idx, 14);
    assert.strictEqual(c.focusId, 14);
    assert.deepStrictEqual(c.roots.map((r) => name(r.id)), ['Kusuma Hadi', 'Suparman Wijaya']);
    const hendra = find(c.roots, 8);
    assert.deepStrictEqual(hendra.spouses.map((s) => name(s.person.id)), ['Dewi Lestari Wijaya']);
    assert.deepStrictEqual(hendra.children.map((x) => name(x.id)), ['Nadia Kusuma']);
});
test('cabang yang bukan leluhur disembunyikan (Budi, Agus, Raka tidak tampil)', () => {
    const shown = new Set(allIn(FG.buildAncestorChart(idx, 14).roots));
    [5, 7, 15, 12, 18].forEach((id) => assert.ok(!shown.has(id), name(id) + ' seharusnya tidak tampil'));
    [1, 2, 3, 4, 6, 8, 14].forEach((id) => assert.ok(shown.has(id), name(id) + ' seharusnya tampil'));
});
test('Dewi tampil sebagai anak Suparman dengan penanda ke keluarga Hendra', () => {
    const dewi = find(FG.buildAncestorChart(idx, 14).roots, 6);
    assert.strictEqual(dewi.links[0].hostId, 8);
});
test('leluhur Andi: Suparman → Budi (+Rina) → Andi, istri Andi tidak ikut', () => {
    const c = FG.buildAncestorChart(idx, 12);
    assert.deepStrictEqual(c.roots.map((r) => name(r.id)), ['Suparman Wijaya']);
    const budi = find(c.roots, 5);
    assert.deepStrictEqual(budi.spouses.map((s) => name(s.person.id)), ['Rina Marlina']);
    assert.deepStrictEqual(find(c.roots, 12).spouses, []);
});
test('leluhur Kenzo menyertakan ibunya, Citra (menantu tanpa orang tua)', () => {
    assert.ok(allIn(FG.buildAncestorChart(idx, 18).roots).includes(17));
});
test('orang yang hanya menantu (Rina) tetap tampil sendiri', () => {
    assert.deepStrictEqual(allIn(FG.buildAncestorChart(idx, 9).roots), [9]);
});
test('data siklus tidak membuat loop', () => {
    const bad = FG.buildIndex([P(1, 'A', 'L', 1950, 0, 2), P(2, 'B', 'L', 1980, 0, 1)], []);
    assert.ok(allIn(FG.buildAncestorChart(bad, 1).roots).includes(1));
});

console.log('Hubungan kekerabatan');
const rel = (a, b) => FG.describeRelation(idx, a, b).term;
const cases = [
    [12, 13, 'kakak laki-laki'], [13, 12, 'adik perempuan'], [12, 14, 'sepupu'], [5, 12, 'ayah'], [12, 5, 'anak laki-laki'],
    [1, 18, 'kakek buyut'], [18, 1, 'cicit'], [9, 12, 'ibu'], [9, 5, 'istri'], [5, 9, 'suami'],
    [9, 6, 'ipar'], [8, 1, 'menantu'], [1, 8, 'mertua'], [15, 16, 'kakak laki-laki tiri (seayah)'],
    [10, 16, 'ibu tiri'], [6, 13, 'bibi'], [13, 6, 'keponakan'], [7, 6, 'adik laki-laki'],
    [3, 14, 'kakek'], [2, 18, 'nenek buyut'],
];
cases.forEach(([a, b, expected]) => test(name(a) + ' → ' + name(b) + ' = ' + expected, () => assert.strictEqual(rel(a, b), expected)));
test('besan (tidak ada hubungan sedarah/ipar) → tidak ditemukan', () => assert.strictEqual(FG.describeRelation(idx, 3, 1).kind, 'none'));
test('kalimat hasil terbaca natural', () => assert.strictEqual(FG.describeRelation(idx, 12, 14).text, 'Andi Pratama adalah sepupu dari Nadia Kusuma.'));
test('orang yang sama', () => assert.strictEqual(FG.describeRelation(idx, 5, 5).kind, 'self'));

console.log('Statistik, pencarian, validasi bantu');
test('statistik', () => {
    const s = FG.computeStats(idx, 2026);
    assert.deepStrictEqual([s.total, s.hidup, s.wafat, s.laki, s.perempuan, s.pernikahan], [18, 15, 3, 8, 10, 7]);
});
test('pencarian tidak peka huruf besar/kecil & dahulukan awalan', () => {
    const r = FG.searchPeople(idx, 'dew').map((p) => p.nama_lengkap);
    assert.strictEqual(r[0], 'Dewi Lestari Wijaya');
    assert.ok(r.includes('Citra Dewi'));
});
test('pencarian lewat nama panggilan kosong → []', () => assert.deepStrictEqual(FG.searchPeople(idx, '  '), []));
test('keturunan Suparman tidak boleh dipilih sebagai orang tuanya', () => {
    const d = FG.descendantIds(idx, 1);
    assert.ok(d.has(18) && d.has(12) && !d.has(8) && !d.has(1));
});
test('saran "anak ke-" untuk anak baru Suparman & Aminah = 4', () => assert.strictEqual(FG.suggestAnakKe(idx, 1, 2, null), 4));
test('saran "anak ke-" tidak menghitung diri sendiri saat edit', () => assert.strictEqual(FG.suggestAnakKe(idx, 1, 2, 7), 3));
test('kualitas data: orang terisolasi terdeteksi', () => {
    const i2 = FG.buildIndex(orang.concat([P(20, 'Sendiri', 'L', null)]), nikah);
    const q = FG.dataQuality(i2);
    assert.deepStrictEqual(q.terisolasi, [20]);
    assert.deepStrictEqual(q.tanpaTahunLahir, [20]);
});
test('saudara: kandung vs tiri', () => {
    const s = FG.siblingsOf(idx, 15).map((x) => [x.person.nama_lengkap, x.tiri]);
    assert.deepStrictEqual(s, [['Salsa Wijaya', true]]);
});
test('usia & label tahun', () => {
    assert.strictEqual(FG.ageOf(idx.people.get(1)), 72);
    assert.strictEqual(FG.ageOf(idx.people.get(5), 2026), 60);
    assert.strictEqual(FG.yearsLabel(idx.people.get(1)), '1940 – 2012');
});

console.log('\n' + passed + ' tes lulus' + (process.exitCode ? ' — ADA YANG GAGAL' : ''));
