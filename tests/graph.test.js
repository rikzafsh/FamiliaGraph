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

console.log('Pohon keturunan (inklusif: pasangan + keturunan, tanpa leluhur pasangan)');
const allIn = (roots) => { const a = []; (function w(n) { a.push(n.id); n.spouses.forEach((s) => a.push(s.person.id)); n.children.forEach(w); })({ id: -1, spouses: [], children: roots }); return a.filter((v) => v !== -1); };
const countOf = (roots, id) => allIn(roots).filter((v) => v === id).length;
const nodeCount = (roots, id) => { let n = 0; (function w(x) { if (x.id === id) n++; x.children.forEach(w); })({ id: -1, children: roots }); return n; };

test('akar = 2 keluarga besar (urut tahun lahir); menantu bukan akar', () => {
    const { roots } = FG.buildDescendantTree(idx);
    assert.deepStrictEqual(roots.map((r) => name(r.id)), ['Kusuma Hadi', 'Suparman Wijaya']);
});
test('semua 18 orang tampil dan tidak ada yang hilang', () => {
    assert.strictEqual(new Set(allIn(FG.buildDescendantTree(idx).roots)).size, 18);
});
test('anak urut anak_ke di bawah orang tuanya', () => {
    const sup = FG.buildDescendantTree(idx).roots.find((r) => r.id === 1);
    assert.deepStrictEqual(sup.children.map((c) => name(c.id)), ['Budi Santoso Wijaya', 'Dewi Lestari Wijaya', 'Agus Wijaya']);
});
test('menantu tanpa orang tua tampil sebagai kartu pasangan', () => {
    const budi = find(FG.buildDescendantTree(idx).roots, 5);
    assert.deepStrictEqual(budi.spouses.map((s) => name(s.person.id)), ['Rina Marlina']);
});
test('KASUS GAMBAR: Dewi (anak Suparman) menikah dengan Hendra (anak Kusuma) → di keluarga Dewi tampil suami DAN anaknya', () => {
    const dewi = find(FG.buildDescendantTree(idx).roots.filter((r) => r.id === 1), 6);
    assert.deepStrictEqual(dewi.spouses.map((s) => name(s.person.id)), ['Hendra Kusuma']);
    assert.deepStrictEqual(dewi.children.map((c) => name(c.id)), ['Nadia Kusuma']);
});
test('leluhur pasangan TIDAK ditampilkan di pohon keluarga yang diikuti (Kusuma tidak muncul di pohon Suparman)', () => {
    const sup = FG.buildDescendantTree(idx).roots.filter((r) => r.id === 1);
    const shown = allIn(sup);
    assert.ok(!shown.includes(3) && !shown.includes(4), 'orang tua Hendra tidak boleh tampil');
    assert.ok(shown.includes(8), 'Hendra tampil sebagai pendamping');
});
test('sisi sebaliknya juga lengkap: di pohon Kusuma, Hendra tampil dengan Dewi & Nadia (tanpa orang tua Dewi)', () => {
    const kus = FG.buildDescendantTree(idx).roots.filter((r) => r.id === 3);
    const hendra = find(kus, 8);
    assert.deepStrictEqual(hendra.spouses.map((s) => name(s.person.id)), ['Dewi Lestari Wijaya']);
    assert.deepStrictEqual(hendra.children.map((c) => name(c.id)), ['Nadia Kusuma']);
    assert.ok(!allIn(kus).includes(1), 'Suparman tidak boleh tampil di pohon Kusuma');
});
test('di dalam SATU pohon, tiap orang menjadi anggota sekali', () => {
    FG.buildDescendantTree(idx).roots.forEach((r) => {
        const ids = []; (function w(n) { ids.push(n.id); n.children.forEach(w); })(r);
        assert.strictEqual(new Set(ids).size, ids.length);
    });
});
test('pernikahan kedua: kedua istri tampil, anak diberi penanda ibu masing-masing', () => {
    const agus = find(FG.buildDescendantTree(idx).roots, 7);
    assert.deepStrictEqual(agus.spouses.map((s) => name(s.person.id)), ['Lina Kartika', 'Maya Anggraini']);
    assert.deepStrictEqual(agus.children.map((c) => [name(c.id), c.via]), [['Raka Wijaya', 10], ['Salsa Wijaya', 11]]);
});
test('empat generasi sampai Kenzo', () => {
    assert.ok(find(FG.buildDescendantTree(idx).roots, 18));
    assert.strictEqual(FG.computeStats(idx).generasi, 4);
});
test('"mulai dari" Dewi: Dewi + suaminya + anaknya (tanpa leluhur siapa pun)', () => {
    const t = FG.buildDescendantTree(idx, 6);
    assert.strictEqual(t.focusId, 6);
    assert.deepStrictEqual(allIn(t.roots).sort((a, b) => a - b), [6, 8, 14]);
});
test('"mulai dari" menantu (Rina): Rina + Budi + anak-anaknya', () => {
    const t = FG.buildDescendantTree(idx, 9);
    assert.deepStrictEqual(t.roots[0].children.map((c) => c.id), [12, 13]);
    assert.deepStrictEqual(t.roots[0].spouses.map((s) => s.person.id), [5]);
});
test('nodeIds: Hendra & Dewi punya kotak keluarga, Rina tidak', () => {
    const { nodeIds } = FG.buildDescendantTree(idx);
    assert.ok(nodeIds.has(8) && nodeIds.has(6) && !nodeIds.has(9));
});

console.log('Kasus tepi');
test('anak yang hanya tercatat punya ibu (ibu hanya pendamping) TIDAK hilang', () => {
    const o2 = orang.concat([P(19, 'Tono', 'L', 1999, 0, null, 9, 3)]);
    const t = FG.buildDescendantTree(FG.buildIndex(o2, nikah));
    assert.ok(find(t.roots, 5).children.some((c) => c.id === 19), 'Tono harus tampil di bawah Budi & Rina');
});
test('kerabat menikah satu sama lain (sepupu) dalam satu pohon: anak tidak ganda, ada penanda skipped', () => {
    // A -> B, C ; B & C menikah ; anak D
    const o = [P(1, 'A', 'L', 1900), P(2, 'B', 'L', 1930, 0, 1), P(3, 'C', 'P', 1932, 0, 1), P(4, 'D', 'L', 1960, 0, 2, 3)];
    const t = FG.buildDescendantTree(FG.buildIndex(o, [{ id: 1, id_suami: 2, id_istri: 3, tahun_menikah: 1955 }]), 1);
    assert.strictEqual(nodeCount(t.roots, 4), 1);
});
test('data siklus tidak membuat loop dan tidak menghilangkan orang', () => {
    const bad = FG.buildIndex([P(1, 'A', 'L', 1950, 0, 2), P(2, 'B', 'L', 1980, 0, 1)], []);
    assert.strictEqual(new Set(allIn(FG.buildDescendantTree(bad).roots)).size, 2);
    assert.ok(FG.buildAncestorTree(bad, 1));
});
test('orang tua yang tidak ada di data dianggap tidak diketahui', () => {
    assert.strictEqual(FG.buildIndex([P(1, 'X', 'L', 1990, 0, 999)], []).people.get(1).id_ayah, null);
});
test('data kosong tidak error', () => {
    const i0 = FG.buildIndex([], []);
    assert.deepStrictEqual(FG.buildDescendantTree(i0).roots, []);
    assert.strictEqual(FG.computeStats(i0).total, 0);
});

console.log('Pedigree leluhur (satu bagan tersambung, tanpa nama ganda)');
const flat = (n, out) => { out = out || []; out.push(n); n.parents.forEach((p) => flat(p, out)); return out; };
test('leluhur Nadia: ayah Hendra (Kusuma, Wahyuni) dan ibu Dewi (Suparman, Aminah) dalam satu pohon', () => {
    const t = FG.buildAncestorTree(idx, 14);
    assert.deepStrictEqual(t.parents.map((p) => name(p.id)), ['Hendra Kusuma', 'Dewi Lestari Wijaya']);
    assert.deepStrictEqual(t.parents[0].parents.map((p) => name(p.id)), ['Kusuma Hadi', 'Sri Wahyuni']);
    assert.deepStrictEqual(t.parents[1].parents.map((p) => name(p.id)), ['Suparman Wijaya', 'Siti Aminah']);
});
test('tiap orang muncul tepat sekali (tidak ada nama ganda)', () => {
    const ids = flat(FG.buildAncestorTree(idx, 14)).map((n) => n.id);
    assert.strictEqual(new Set(ids).size, ids.length);
    assert.strictEqual(ids.length, 7);
});
test('pernikahan orang tua dicatat pada node (untuk label ⚭ tahun)', () => {
    const t = FG.buildAncestorTree(idx, 14);
    assert.strictEqual(t.wed.tahun, 1993);
});
test('leluhur Kenzo: ibu Citra (tanpa orang tua) berhenti, jalur Suparman tetap ada', () => {
    const ids = flat(FG.buildAncestorTree(idx, 18)).map((n) => n.id);
    assert.ok(ids.includes(17) && ids.includes(1) && ids.includes(2));
});
test('leluhur yang sama lewat dua jalur (sepupu menikah): kemunculan kedua ditandai repeat', () => {
    const o = [P(1, 'A', 'L', 1900), P(2, 'B', 'L', 1930, 0, 1), P(3, 'C', 'P', 1932, 0, 1), P(4, 'D', 'L', 1960, 0, 2, 3)];
    const nodes = flat(FG.buildAncestorTree(FG.buildIndex(o, []), 4));
    assert.strictEqual(nodes.filter((n) => n.id === 1 && !n.repeat).length, 1);
    assert.strictEqual(nodes.filter((n) => n.id === 1 && n.repeat).length, 1);
});
test('orang tanpa orang tua: hanya dirinya', () => {
    assert.strictEqual(FG.buildAncestorTree(idx, 9).parents.length, 0);
});

console.log('Bagan terpadu: leluhur + keturunan + saudara (bisa aktif bersamaan)');
const ids = (roots) => allIn(roots);
test('keturunan tanpa pasangan: hanya darah daging (Citra, istri Andi, tidak tampil)', () => {
    const t = FG.buildDescendantTree(idx, 5, { spouses: false });
    const shown = ids(t.roots);
    assert.ok(shown.includes(12) && shown.includes(13) && shown.includes(18));
    assert.ok(!shown.includes(9) && !shown.includes(17), 'Rina & Citra (pasangan) tidak boleh tampil');
});
test('opsi descendants:false → hanya orangnya sendiri', () => {
    assert.deepStrictEqual(ids(FG.buildDescendantTree(idx, 5, { spouses: false, descendants: false }).roots), [5]);
});
test('saudara kandung: Putri → [Andi]; Budi → [Dewi, Agus]', () => {
    assert.deepStrictEqual(FG.fullSiblings(idx, 13).map((s) => s.id), [12]);
    assert.deepStrictEqual(FG.fullSiblings(idx, 5).map((s) => s.id), [6, 7]);
});
test('saudara tiri TIDAK termasuk (Raka & Salsa beda ibu)', () => {
    assert.deepStrictEqual(FG.fullSiblings(idx, 15), []);
});
test('orang tanpa orang tua tidak punya saudara', () => assert.deepStrictEqual(FG.fullSiblings(idx, 1), []));
test('gabungan untuk Andi: leluhur Budi+Rina, kids [Andi, Putri], keturunan Kenzo', () => {
    const c = FG.buildFocalChart(idx, 12, { ancestors: true, descendants: true, siblings: true });
    assert.deepStrictEqual(c.up.parents.map((p) => p.id), [5, 9]);
    assert.strictEqual(c.up.wed.tahun, 1992);
    assert.deepStrictEqual(c.kids.map((k) => k.id), [12, 13]);
    assert.deepStrictEqual(c.kids[0].children.map((k) => k.id), [18]);
    assert.deepStrictEqual(c.kids[0].spouses, [], 'pasangan Andi tidak ditampilkan');
});
test('garis leluhur lurus: tanpa paman/bibi/saudara (Dewi & Agus tidak muncul untuk Andi)', () => {
    const c = FG.buildFocalChart(idx, 12, { ancestors: true, descendants: false, siblings: false });
    const all = []; (function w(n) { all.push(n.id); n.parents.forEach(w); })({ id: -1, parents: c.up.parents });
    assert.ok(!all.includes(6) && !all.includes(7) && !all.includes(13), all);
    assert.ok(all.includes(1) && all.includes(2));
    assert.deepStrictEqual(c.kids.map((k) => k.id), [12]);
});
test('opsi pasangan dinyalakan: pasangan Andi (Citra) ikut tampil', () => {
    const c = FG.buildFocalChart(idx, 12, { descendants: true, spouses: true });
    assert.deepStrictEqual(c.kids[0].spouses.map((s) => s.person.id), [17]);
});
test('tanpa leluhur → up null; orang tidak dikenal → null', () => {
    assert.strictEqual(FG.buildFocalChart(idx, 12, { ancestors: false }).up, null);
    assert.strictEqual(FG.buildFocalChart(idx, 9999, {}), null);
});
test('saudara diurut anak_ke bersama orang yang dipilih', () => {
    const c = FG.buildFocalChart(idx, 6, { siblings: true });
    assert.deepStrictEqual(c.kids.map((k) => k.id), [5, 6, 7]);
});

console.log('Garis suksesi');
const suc = (holder, rule, index) => FG.computeSuccession(index || idx, holder, rule);
const order = (holder, rule, index) => suc(holder, rule, index).line.map((e) => e.person.nama_lengkap.split(' ')[0]).join(' > ');
// Keluarga Suparman: Budi(1966 L) → Andi(1994 L) → Kenzo(2023 L), Putri(1997 P); Dewi(1969 P) → Nadia(1996 P); Agus(1972 L) → Raka(1999 L), Salsa(2010 P)
test('primogeniture absolut: anak tertua dulu, tiap anak diikuti keturunannya', () =>
    assert.strictEqual(order(1, 'prim-abs'), 'Budi > Andi > Kenzo > Putri > Dewi > Nadia > Agus > Raka > Salsa'));
test('primogeniture preferensi laki-laki: putra (+keturunannya) mendahului putri', () =>
    assert.strictEqual(order(1, 'prim-pref'), 'Budi > Andi > Kenzo > Putri > Agus > Raka > Salsa > Dewi > Nadia'));
test('primogeniture laki-laki saja (agnatik): hanya laki-laki lewat garis laki-laki', () =>
    assert.strictEqual(order(1, 'prim-male'), 'Budi > Andi > Kenzo > Agus > Raka'));
test('semi-Salic: seluruh garis laki-laki dulu, baru perempuan', () =>
    assert.strictEqual(order(1, 'semi-salic'), 'Budi > Andi > Kenzo > Agus > Raka > Putri > Salsa > Dewi > Nadia'));
test('ultimogeniture absolut: anak bungsu dulu', () =>
    assert.strictEqual(order(1, 'ult-abs'), 'Agus > Salsa > Raka > Dewi > Nadia > Budi > Putri > Andi > Kenzo'));
test('ultimogeniture laki-laki saja', () =>
    assert.strictEqual(order(1, 'ult-male'), 'Agus > Raka > Budi > Andi > Kenzo'));
test('ultimogeniture preferensi laki-laki: putra (bungsu dulu), lalu putri', () =>
    assert.strictEqual(order(1, 'ult-pref'), 'Agus > Raka > Salsa > Budi > Andi > Kenzo > Putri > Dewi > Nadia'));
test('senioritas agnatik: laki-laki tertua dari seluruh garis laki-laki, lintas generasi', () =>
    assert.strictEqual(order(1, 'sen-agn'), 'Budi > Agus > Andi > Raka > Kenzo'));
test('senioritas kognatik: semua keturunan menurut usia', () =>
    assert.strictEqual(order(1, 'sen-cog'), 'Budi > Dewi > Agus > Andi > Nadia > Putri > Raka > Salsa > Kenzo'));
test('matrilineal dari Aminah: semua anaknya, tetapi hanya anak perempuan meneruskan garis', () =>
    assert.strictEqual(order(2, 'matri'), 'Budi > Dewi > Nadia > Agus'));
test('nomor urut berurutan dari 1', () => {
    const l = suc(1, 'prim-abs').line;
    assert.deepStrictEqual(l.map((e) => e.position), l.map((_, i) => i + 1));
});
test('aturan tidak dikenal → memakai aturan pertama (tanpa error)', () =>
    assert.ok(suc(1, 'xyz').line.length > 0));

test('alasan pengecualian (laki-laki saja): perempuan & garis melalui perempuan', () => {
    const ex = suc(1, 'prim-male').excluded;
    const by = (n) => ex.find((e) => e.person.nama_lengkap.startsWith(n)).reason;
    assert.ok(/perempuan — tidak berhak/.test(by('Dewi')));
    assert.ok(/perempuan — tidak berhak/.test(by('Putri')));
    assert.ok(/melalui Dewi Lestari Wijaya \(perempuan\)/.test(by('Nadia')), by('Nadia'));
    assert.strictEqual(ex.length, 4, 'Putri, Dewi, Nadia, Salsa');
});
test('alasan pengecualian (matrilineal): garis melalui laki-laki', () => {
    const ex = suc(2, 'matri').excluded;
    const kenzo = ex.find((e) => e.person.nama_nama === undefined && e.person.nama_lengkap.startsWith('Kenzo'));
    assert.ok(/melalui Ir\. ?Budi|melalui Budi/.test(kenzo.reason), kenzo.reason);
});
test('aturan setara tidak mengecualikan siapa pun', () => assert.strictEqual(suc(1, 'prim-abs').excluded.length, 0));

console.log('Garis suksesi: hak representasi & kasus tepi');
const withDead = (...deadIds) => FG.buildIndex(orang.map((o) => (deadIds.includes(o.id) ? Object.assign({}, o, { masih_hidup: false, tahun_wafat: 2020 }) : o)), nikah);
test('anak sulung wafat: keturunannya menggantikan tempatnya (bukan melompat ke adik)', () =>
    assert.strictEqual(order(1, 'prim-abs', withDead(5)), 'Andi > Kenzo > Putri > Dewi > Nadia > Agus > Raka > Salsa'));
test('yang wafat tidak pernah masuk daftar, meski keturunannya ada', () => {
    const names = suc(1, 'prim-abs', withDead(5, 12)).line.map((e) => e.person.id);
    assert.ok(!names.includes(5) && !names.includes(12) && names.includes(18));
});
test('jalur melalui yang wafat tercatat pada path (untuk keterangan "melalui")', () => {
    const e = suc(1, 'prim-abs', withDead(5)).line.find((x) => x.person.id === 12);
    assert.deepStrictEqual(e.path, [5, 12]);
});
test('pemegang yang sudah wafat tetap menghasilkan garis (Suparman wafat 2012)', () => assert.ok(suc(1, 'prim-abs').line.length === 9));
test('pemegang tanpa keturunan → daftar kosong', () => assert.deepStrictEqual(suc(18, 'prim-abs').line, []));
test('pemegang tidak dikenal → null', () => assert.strictEqual(suc(9999, 'prim-abs'), null));
test('tahun lahir tidak diketahui: anak_ke dipakai sebagai urutan kelahiran', () => {
    const o = [P(1, 'Raja', 'L', 1900, 1960), P(2, 'B', 'L', null, 0, 1, 0, 2), P(3, 'A', 'L', null, 0, 1, 0, 1), P(4, 'C', 'L', 1930, 0, 1, 0, 3)];
    assert.strictEqual(order(1, 'prim-abs', FG.buildIndex(o, [])), 'A > B > C');
});
test('tanpa tahun lahir dan tanpa anak_ke: yang tak diketahui di belakang', () => {
    const o = [P(1, 'Raja', 'L', 1900, 1960), P(2, 'Tak', 'L', null, 0, 1), P(3, 'Tahu', 'L', 1930, 0, 1)];
    assert.strictEqual(order(1, 'prim-abs', FG.buildIndex(o, [])), 'Tahu > Tak');
});
test('anak kembar (tahun sama): diurut anak_ke', () => {
    const o = [P(1, 'Raja', 'L', 1900, 1960), P(2, 'Kedua', 'L', 1930, 0, 1, 0, 2), P(3, 'Pertama', 'L', 1930, 0, 1, 0, 1)];
    assert.strictEqual(order(1, 'prim-abs', FG.buildIndex(o, [])), 'Pertama > Kedua');
});
test('data siklus tidak membuat loop', () => {
    const bad = FG.buildIndex([P(1, 'A', 'L', 1950, 0, 2), P(2, 'B', 'L', 1980, 0, 1)], []);
    assert.ok(FG.computeSuccession(bad, 1, 'prim-abs').line.length <= 1);
});
test('anak dari dua istri: semua anak pemegang dihitung, urut usia', () => {
    assert.strictEqual(order(7, 'prim-abs'), 'Raka > Salsa');
});
test('daftar aturan: 10 aturan, id unik, ada deskripsi', () => {
    const r = FG.successionRules();
    assert.strictEqual(r.length, 10);
    assert.strictEqual(new Set(r.map((x) => x.id)).size, 10);
    assert.ok(r.every((x) => x.label && x.desc && x.group));
});

console.log('Bagan suksesi (pohon)');
const flatT = (n, out) => { out = out || []; out.push(n); n.children.forEach((c) => flatT(c, out)); return out; };
test('pohon: nomor urut sama dengan daftar; cabang tidak berhak disembunyikan', () => {
    const t = FG.buildSuccessionTree(idx, 1, 'prim-male', false);
    const ranks = flatT(t.root).filter((n) => n.rank).map((n) => [n.person.nama_lengkap.split(' ')[0], n.rank]);
    assert.deepStrictEqual(ranks, [['Budi', 1], ['Andi', 2], ['Kenzo', 3], ['Agus', 4], ['Raka', 5]]);
    assert.ok(!flatT(t.root).some((n) => n.person.nama_lengkap.startsWith('Dewi')));
});
test('pohon dengan includeExcluded: yang tidak berhak tampil beserta alasan, tanpa nomor', () => {
    const t = FG.buildSuccessionTree(idx, 1, 'prim-male', true);
    const dewi = flatT(t.root).find((n) => n.person.nama_lengkap.startsWith('Dewi'));
    assert.ok(dewi && dewi.rank === null && /tidak berhak/.test(dewi.reason));
});
test('pohon: orang tua wafat tetap tampil sebagai penghubung (ditandai dead)', () => {
    const t = FG.buildSuccessionTree(withDead(5), 1, 'prim-abs', false);
    const budi = flatT(t.root).find((n) => n.id === 5);
    assert.ok(budi && budi.dead && budi.rank === null && budi.children.length === 2);
});

console.log('Model data baru: cerai, sesama jenis, anak angkat/tiri');
const withMeta = (orangX, nikahX) => FG.buildIndex(orangX, nikahX);
const Pn = (id, nama, jk, lahir, ayah, ibu, extra) => Object.assign(P(id, nama, jk, lahir, 0, ayah, ibu), extra || {});

test('status cerai & tahun cerai terbaca; data lama tanpa kolom baru = menikah', () => {
    const i1 = withMeta(orang, [{ id: 9, id_suami: 5, id_istri: 9, tahun_menikah: 1992, status: 'cerai', tahun_cerai: 2000 }]);
    const m = i1.marriages[0];
    assert.strictEqual(m.status, 'cerai');
    assert.strictEqual(m.tahunCerai, 2000);
    assert.strictEqual(idx.marriages[0].status, 'menikah', 'data lama tanpa kolom status → menikah');
});
test('istilah: mantan suami/istri untuk pernikahan yang berakhir cerai', () => {
    const i1 = withMeta(orang, nikah.map((m) => (m.id === 3 ? Object.assign({}, m, { status: 'cerai', tahun_cerai: 2000 }) : m)));
    assert.strictEqual(FG.describeRelation(i1, 9, 5).term, 'mantan istri');
    assert.strictEqual(FG.describeRelation(i1, 5, 9).term, 'mantan suami');
    assert.strictEqual(FG.describeRelation(i1, 9, 12).term, 'ibu', 'hubungan darah tidak berubah karena cerai');
});
test('ipar/mertua dari pernikahan yang bercerai diberi awalan "mantan"', () => {
    const i1 = withMeta(orang, nikah.map((m) => (m.id === 4 ? Object.assign({}, m, { status: 'cerai' }) : m)));
    assert.strictEqual(FG.describeRelation(i1, 8, 1).term, 'mantan menantu');
    assert.strictEqual(FG.describeRelation(i1, 1, 8).term, 'mantan mertua');
});
test('pohon keturunan menyertakan status cerai pada kartu pasangan', () => {
    const i1 = withMeta(orang, nikah.map((m) => (m.id === 3 ? Object.assign({}, m, { status: 'cerai', tahun_cerai: 2000 }) : m)));
    const budi = find(FG.buildDescendantTree(i1).roots, 5);
    assert.strictEqual(budi.spouses[0].status, 'cerai');
    assert.strictEqual(budi.spouses[0].tahun_cerai, 2000);
});
test('pasangan sesama jenis: istilah "pasangan" & keduanya tanpa orang tua → satu akar saja', () => {
    const o = [Pn(1, 'Ani', 'P', 1980), Pn(2, 'Ina', 'P', 1982), Pn(3, 'Anak', 'L', 2010, 0, 1)];
    const i1 = withMeta(o, [{ id: 1, id_suami: 1, id_istri: 2, tahun_menikah: 2005 }]);
    assert.strictEqual(FG.describeRelation(i1, 1, 2).term, 'pasangan');
    const roots = FG.buildDescendantTree(i1).roots;
    assert.deepStrictEqual(roots.map((r) => r.id), [1], 'pasangan pertama menjadi akar, yang kedua pendamping');
    assert.deepStrictEqual(roots[0].spouses.map((s) => s.person.id), [2]);
    assert.ok(find(roots, 3), 'anak (ibu = Ani) tetap tampil');
    assert.strictEqual(new Set(allIn(roots)).size, 3, 'tak ada yang hilang');
});
test('orang tua sesama jenis (dua ibu pada slot ayah/ibu): hubungan & bagan tetap benar', () => {
    const o = [Pn(1, 'Ani', 'P', 1980), Pn(2, 'Ina', 'P', 1982), Pn(3, 'Anak', 'L', 2010, 1, 2)];
    const i1 = withMeta(o, [{ id: 1, id_suami: 1, id_istri: 2 }]);
    assert.strictEqual(FG.describeRelation(i1, 1, 3).term, 'ibu');
    assert.strictEqual(FG.describeRelation(i1, 2, 3).term, 'ibu');
    const t = FG.buildAncestorTree(i1, 3);
    assert.deepStrictEqual(t.parents.map((p) => p.id), [1, 2]);
});
test('anak angkat: istilah "anak angkat" & "ayah angkat"', () => {
    const o = [Pn(1, 'Ayah', 'L', 1950), Pn(2, 'Anak', 'L', 1980, 1, 0, { hubungan_ayah: 'angkat' })];
    const i1 = withMeta(o, []);
    assert.strictEqual(FG.describeRelation(i1, 2, 1).term, 'anak angkat');
    assert.strictEqual(FG.describeRelation(i1, 1, 2).term, 'ayah angkat');
});
test('anak tiri: istilah "anak tiri" & "ibu tiri"', () => {
    const o = [Pn(1, 'Ibu', 'P', 1950), Pn(2, 'Anak', 'L', 1980, 0, 1, { hubungan_ibu: 'tiri' })];
    const i1 = withMeta(o, []);
    assert.strictEqual(FG.describeRelation(i1, 2, 1).term, 'anak tiri');
    assert.strictEqual(FG.describeRelation(i1, 1, 2).term, 'ibu tiri');
});
test('linkType: kandung bila tidak ada hubungan tercatat', () => {
    assert.strictEqual(FG.linkType(idx.people.get(12), 5), 'kandung');
    assert.strictEqual(FG.linkType(idx.people.get(12), 999), 'kandung');
});
const sucFam = (...extra) => withMeta([Pn(1, 'Raja', 'L', 1900), Pn(2, 'Kandung', 'L', 1930, 1), Pn(3, 'Angkat', 'L', 1932, 1, 0, { hubungan_ayah: 'angkat' }),
    Pn(4, 'Tiri', 'L', 1934, 1, 0, { hubungan_ayah: 'tiri' })].concat(extra), []);
test('suksesi: anak angkat dihitung secara bawaan, anak tiri tidak', () => {
    assert.strictEqual(order(1, 'prim-abs', sucFam()), 'Kandung > Angkat');
});
test('suksesi: opsi anak tiri dinyalakan / anak angkat dimatikan', () => {
    const f = sucFam();
    const names = (opts) => FG.computeSuccession(f, 1, 'prim-abs', opts).line.map((e) => e.person.nama_lengkap).join(' > ');
    assert.strictEqual(names({ includeStep: true }), 'Kandung > Angkat > Tiri');
    assert.strictEqual(names({ includeAdopted: false }), 'Kandung');
    assert.strictEqual(names({ includeAdopted: false, includeStep: true }), 'Kandung > Tiri');
});
test('suksesi: alasan pengecualian anak tiri & keturunannya', () => {
    const f = sucFam(Pn(5, 'Cucu Tiri', 'L', 1960, 4));
    const ex = FG.computeSuccession(f, 1, 'prim-abs').excluded;
    const by = (n) => ex.find((e) => e.person.nama_lengkap === n).reason;
    assert.ok(/Anak tiri — tidak dihitung/.test(by('Tiri')), by('Tiri'));
    assert.ok(/melalui Tiri \(anak tiri/.test(by('Cucu Tiri')), by('Cucu Tiri'));
});
test('statistik mencatat jumlah pernikahan yang bercerai', () => {
    const i1 = withMeta(orang, nikah.map((m) => (m.id === 3 ? Object.assign({}, m, { status: 'cerai' }) : m)));
    assert.strictEqual(FG.computeStats(i1).cerai, 1);
    assert.strictEqual(FG.computeStats(idx).cerai, 0);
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

console.log('Silsilah pertemuan (menu Hubungan)');
const meet = (a, b) => FG.buildMeetingChart(idx, a, b);
const gnames = (n) => n.guests.map((g) => g.person.id);
test('sepupu Andi–Nadia: kakek & nenek bersama di atas, orang tua masing-masing, lalu keduanya', () => {
    const m = meet(12, 14);
    assert.strictEqual(m.root.id, 1);
    assert.deepStrictEqual(gnames(m.root), [2], 'Aminah (nenek bersama) di samping Suparman');
    assert.deepStrictEqual(m.root.children.map((c) => c.id), [5, 6], 'Budi & Dewi (anak kakek-nenek)');
    const budi = m.root.children[0], dewi = m.root.children[1];
    assert.deepStrictEqual(gnames(budi), [9], 'Rina = ibu Andi');
    assert.deepStrictEqual(gnames(dewi), [8], 'Hendra = ayah Nadia');
    assert.deepStrictEqual(budi.children.map((c) => c.id), [12]);
    assert.deepStrictEqual(dewi.children.map((c) => c.id), [14]);
});
test('cabang diberi tanda a/b; leluhur bersama "both"', () => {
    const m = meet(12, 14);
    assert.strictEqual(m.root.branch, 'both');
    assert.strictEqual(m.root.children[0].branch, 'a');
    assert.strictEqual(m.root.children[1].branch, 'b');
});
test('tidak ada orang tak relevan (Agus, Raka, Putri, Kenzo) di bagan', () => {
    const all = []; (function w(n) { all.push(n.id); n.guests.forEach((g) => all.push(g.person.id)); n.children.forEach(w); })(meet(12, 14).root);
    [7, 10, 11, 13, 15, 16, 17, 18, 3, 4].forEach((id) => assert.ok(!all.includes(id), name(id) + ' tidak boleh tampil'));
    assert.strictEqual(new Set(all).size, all.length, 'tak ada nama ganda');
});
test('saudara Andi–Putri: orang tua (Budi + Rina) di atas, keduanya di bawah', () => {
    const m = meet(12, 13);
    assert.strictEqual(m.root.id, 5);
    assert.deepStrictEqual(gnames(m.root), [9]);
    assert.deepStrictEqual(m.root.children.map((c) => c.id), [12, 13]);
});
test('kakek–cicit Suparman–Kenzo: satu garis lurus, orang tua satunya ikut', () => {
    const m = meet(1, 18);
    assert.strictEqual(m.root.id, 1);
    let n = m.root, chain = [n.id];
    while (n.children.length) { n = n.children[0]; chain.push(n.id); }
    assert.deepStrictEqual(chain, [1, 5, 12, 18]);
    assert.deepStrictEqual(gnames(m.root), [2]);
    assert.deepStrictEqual(gnames(m.root.children[0]), [9]);
});
test('ipar Rina–Dewi: digambar sebagai saudara Budi–Dewi, Rina di samping Budi', () => {
    const m = meet(9, 6);
    assert.strictEqual(m.kind, 'inlaw');
    assert.strictEqual(m.root.id, 1);
    const budi = m.root.children.find((c) => c.id === 5);
    assert.ok(gnames(budi).includes(9), 'Rina di samping Budi');
    assert.ok(m.root.children.some((c) => c.id === 6));
});
test('mertua Suparman–Hendra: Hendra di samping Dewi', () => {
    const m = meet(1, 8);
    const dewi = m.root.children.find((c) => c.id === 6);
    assert.ok(dewi && gnames(dewi).includes(8));
});
test('tanpa hubungan sedarah / suami-istri / orang yang sama → null', () => {
    assert.strictEqual(meet(3, 1), null);
    assert.strictEqual(meet(5, 9), null);
    assert.strictEqual(meet(5, 5), null);
});
test('leluhur bersama hanya satu orang (saudara tiri): tidak ada tamu bersama', () => {
    const m = meet(15, 16);
    assert.strictEqual(m.root.id, 7);
    assert.deepStrictEqual(m.commonIds, [7]);
    assert.deepStrictEqual(m.root.guests.map((g) => g.person.id).sort(), [10, 11]);
});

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


/* ---- Istilah kekerabatan daerah (Jawa & Sunda) ---- */
const daerah = (ix, a, b) => {
    const out = {};
    (FG.describeRelation(ix, a, b).daerah || []).forEach((d) => { out[d.bahasa] = d.istilah; });
    return out;
};
test('istilah daerah: orang tua, kakek, buyut (ke atas dan ke bawah)', () => {
    assert.deepStrictEqual(daerah(idx, 5, 12), { Jawa: 'bapak', Sunda: 'bapa' });          // Budi -> Andi
    assert.deepStrictEqual(daerah(idx, 9, 12), { Jawa: 'ibu (simbok)', Sunda: 'indung' });
    assert.deepStrictEqual(daerah(idx, 1, 12), { Jawa: 'mbah kakung', Sunda: 'aki' });       // Suparman -> Andi
    assert.deepStrictEqual(daerah(idx, 2, 12), { Jawa: 'mbah putri', Sunda: 'nini' });
    assert.deepStrictEqual(daerah(idx, 12, 1), { Jawa: 'putu', Sunda: 'incu' });             // Andi -> Suparman
    assert.deepStrictEqual(daerah(idx, 1, 18), { Jawa: 'mbah buyut', Sunda: 'buyut' });      // Suparman -> Kenzo
    assert.deepStrictEqual(daerah(idx, 18, 1), { Jawa: 'buyut', Sunda: 'buyut' });
});
test('istilah daerah: kakak/adik menurut usia', () => {
    assert.deepStrictEqual(daerah(idx, 12, 13), { Jawa: 'mas (kangmas)', Sunda: 'lanceuk' }); // Andi (1994) -> Putri (1997)
    assert.deepStrictEqual(daerah(idx, 6, 7), { Jawa: 'mbak (mbakyu)', Sunda: 'lanceuk' });  // Dewi -> Agus
    assert.deepStrictEqual(daerah(idx, 13, 12), { Jawa: 'adhi', Sunda: 'adi' });
});
test('istilah daerah: pakdhe/paklik & ua/emang dibandingkan dengan orang tua yang menghubungkan', () => {
    assert.deepStrictEqual(daerah(idx, 7, 12), { Jawa: 'paklik', Sunda: 'emang' });   // Agus (1972) lebih muda dari Budi (1966), ayah Andi
    assert.deepStrictEqual(daerah(idx, 5, 15), { Jawa: 'pakdhe', Sunda: 'ua' });      // Budi lebih tua dari Agus, ayah Raka
    assert.deepStrictEqual(daerah(idx, 6, 15), { Jawa: 'budhe', Sunda: 'ua' });       // Dewi (1969) lebih tua dari Agus
    assert.deepStrictEqual(daerah(idx, 6, 12), { Jawa: 'bulik', Sunda: 'bibi' });     // Dewi lebih muda dari Budi
    assert.deepStrictEqual(daerah(idx, 5, 14), { Jawa: 'pakdhe', Sunda: 'ua' });      // Budi lebih tua dari Dewi, IBU Nadia
});
test('istilah daerah: usia tidak diketahui -> "anak ke-", lalu kedua kemungkinan beserta catatan', () => {
    const tanpaTahun = orang.map((p) => (p.id === 5 || p.id === 7 ? Object.assign({}, p, { tahun_lahir: null }) : p));
    const ix2 = FG.buildIndex(tanpaTahun, nikah);
    assert.deepStrictEqual(daerah(ix2, 7, 12), { Jawa: 'paklik', Sunda: 'emang' }, 'anak ke-3 lebih muda dari anak ke-1');
    const tanpaUrutan = tanpaTahun.map((p) => (p.id === 5 || p.id === 7 ? Object.assign({}, p, { anak_ke: null }) : p));
    const r = FG.describeRelation(FG.buildIndex(tanpaUrutan, nikah), 7, 12);
    assert.strictEqual(r.term, 'paman');
    assert.strictEqual(r.daerah[0].istilah, 'pakdhe / paklik');
    assert.ok(/lebih tua dari ayah/.test(r.daerah[0].catatan), r.daerah[0].catatan);
    assert.strictEqual(r.daerah[1].istilah, 'ua / emang');
});
test('istilah daerah: sepupu (Sunda: kapilanceuk/kapiadi), keponakan, cucu keponakan', () => {
    assert.deepStrictEqual(daerah(idx, 12, 15), { Jawa: 'sedulur misanan', Sunda: 'dulur misan (kapilanceuk)' }); // ayah Andi lebih tua
    assert.deepStrictEqual(daerah(idx, 15, 12), { Jawa: 'sedulur misanan', Sunda: 'dulur misan (kapiadi)' });
    assert.deepStrictEqual(daerah(idx, 12, 7), { Jawa: 'ponakan (keponakan)', Sunda: 'alo' });
    assert.deepStrictEqual(daerah(idx, 18, 6), { Sunda: 'incu ti gigir' }, 'tidak ada istilah Jawa yang tercatat: tidak ditampilkan');
});
test('istilah daerah: mertua/menantu (Jawa), dan tidak ada untuk anak angkat atau mantan', () => {
    assert.deepStrictEqual(daerah(idx, 1, 9), { Jawa: 'maratuwa' });                 // Suparman -> Rina
    assert.deepStrictEqual(daerah(idx, 9, 1), { Jawa: 'mantu (anak mantu)' });
    const angkat = orang.map((p) => (p.id === 13 ? Object.assign({}, p, { hubungan_ayah: 'angkat' }) : p));
    assert.deepStrictEqual(daerah(FG.buildIndex(angkat, nikah), 5, 13), {});
    const cerai = nikah.map((m) => (m.id === 3 ? Object.assign({}, m, { status: 'cerai' }) : m));
    assert.deepStrictEqual(daerah(FG.buildIndex(orang, cerai), 1, 9), {});
});

console.log('\n' + passed + ' tes lulus' + (process.exitCode ? ' — ADA YANG GAGAL' : ''));
