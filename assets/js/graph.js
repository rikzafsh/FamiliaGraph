/* ============================================================
   FamiliaGraph — graph.js
   Logika silsilah murni (tanpa DOM) sehingga mudah diuji.
   Dipakai di browser (global FG) dan di Node (module.exports).
   ============================================================ */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.FG = factory();
})(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    /* ---------------- Utilitas kecil ---------------- */
    function push(map, key, val) {
        if (!map.has(key)) map.set(key, []);
        map.get(key).push(val);
    }
    const numOrNull = (v) => (v === null || v === undefined || v === '' ? null : Number(v));

    function byBirth(a, b) {
        const ak = a.anak_ke != null ? a.anak_ke : 999;
        const bk = b.anak_ke != null ? b.anak_ke : 999;
        if (ak !== bk) return ak - bk;
        const ay = a.tahun_lahir != null ? a.tahun_lahir : 9999;
        const by = b.tahun_lahir != null ? b.tahun_lahir : 9999;
        if (ay !== by) return ay - by;
        return a.id - b.id;
    }

    /* ---------------- Indeks data ---------------- */
    function normPerson(r) {
        return Object.assign({}, r, {
            id: Number(r.id),
            id_ayah: numOrNull(r.id_ayah),
            id_ibu: numOrNull(r.id_ibu),
            tahun_lahir: numOrNull(r.tahun_lahir),
            tahun_wafat: numOrNull(r.tahun_wafat),
            anak_ke: numOrNull(r.anak_ke),
            masih_hidup: r.masih_hidup === true || r.masih_hidup === 1 || r.masih_hidup === '1',
        });
    }

    /** Bangun indeks cepat dari daftar orang & pernikahan mentah. */
    function buildIndex(orang, nikah) {
        const people = new Map();
        (orang || []).forEach((r) => people.set(Number(r.id), normPerson(r)));

        // orang tua yang tidak ada di data dianggap tidak diketahui
        people.forEach((p) => {
            if (p.id_ayah && !people.has(p.id_ayah)) p.id_ayah = null;
            if (p.id_ibu && !people.has(p.id_ibu)) p.id_ibu = null;
        });

        const children = new Map();
        people.forEach((p) => {
            [p.id_ayah, p.id_ibu].forEach((pid) => {
                if (pid) push(children, pid, p.id);
            });
        });
        children.forEach((list, pid) => {
            list.sort((x, y) => byBirth(people.get(x), people.get(y)));
        });

        const marriages = [];
        const spouses = new Map();
        (nikah || []).forEach((m) => {
            const s = Number(m.id_suami);
            const i = Number(m.id_istri);
            if (!people.has(s) || !people.has(i)) return;
            marriages.push({
                id: Number(m.id), suami: s, istri: i,
                tahun: numOrNull(m.tahun_menikah), catatan: m.catatan || null,
            });
        });
        marriages.sort((a, b) => {
            const ay = a.tahun != null ? a.tahun : 9999;
            const by = b.tahun != null ? b.tahun : 9999;
            return ay - by || a.id - b.id;
        });
        marriages.forEach((m) => {
            push(spouses, m.suami, { id: m.istri, marriage: m });
            push(spouses, m.istri, { id: m.suami, marriage: m });
        });

        return { people, children, marriages, spouses };
    }

    /* ---------------- Nama & format ---------------- */
    function displayName(p) {
        if (!p) return '';
        let n = (p.gelar_depan ? p.gelar_depan + ' ' : '') + p.nama_lengkap;
        if (p.gelar_belakang) n += ', ' + p.gelar_belakang;
        return n;
    }

    function ageOf(p, nowYear) {
        if (!p || p.tahun_lahir == null) return null;
        const end = p.masih_hidup ? (nowYear || new Date().getFullYear()) : p.tahun_wafat;
        if (end == null) return null;
        return Math.max(0, end - p.tahun_lahir);
    }

    function yearsLabel(p) {
        const lahir = p.tahun_lahir != null ? p.tahun_lahir : '?';
        if (p.masih_hidup) return p.tahun_lahir != null ? 'lahir ' + lahir : '';
        return lahir + ' – ' + (p.tahun_wafat != null ? p.tahun_wafat : '?');
    }

    function personLabel(p) {
        return displayName(p) + (p.tahun_lahir != null ? ' (' + p.tahun_lahir + ')' : '');
    }

    /* ---------------- Relasi dasar ---------------- */
    function parentsOf(idx, id) {
        const p = idx.people.get(id);
        if (!p) return { ayah: null, ibu: null };
        return {
            ayah: p.id_ayah ? idx.people.get(p.id_ayah) : null,
            ibu: p.id_ibu ? idx.people.get(p.id_ibu) : null,
        };
    }

    function siblingsOf(idx, id) {
        const p = idx.people.get(id);
        if (!p) return [];
        const found = new Map();
        [p.id_ayah, p.id_ibu].forEach((pid) => {
            (idx.children.get(pid) || []).forEach((cid) => {
                if (cid !== id) found.set(cid, idx.people.get(cid));
            });
        });
        return Array.from(found.values()).sort(byBirth).map((s) => {
            const sama = [p.id_ayah, p.id_ibu].filter((x) => x && (x === s.id_ayah || x === s.id_ibu)).length;
            return { person: s, tiri: sama < 2 };
        });
    }

    function getRelatives(idx, id) {
        const { ayah, ibu } = parentsOf(idx, id);
        return {
            ayah, ibu,
            pasangan: (idx.spouses.get(id) || []).map((s) => ({
                person: idx.people.get(s.id), tahun: s.marriage.tahun, marriageId: s.marriage.id,
            })),
            anak: (idx.children.get(id) || []).map((c) => idx.people.get(c)),
            saudara: siblingsOf(idx, id),
        };
    }

    /** Semua keturunan seseorang (untuk mencegah memilih keturunan sebagai orang tua). */
    function descendantIds(idx, id) {
        const seen = new Set();
        const stack = [id];
        while (stack.length) {
            const cur = stack.pop();
            (idx.children.get(cur) || []).forEach((c) => {
                if (!seen.has(c)) { seen.add(c); stack.push(c); }
            });
        }
        return seen;
    }

    /** Saran nomor "anak ke-" berdasarkan saudara yang sudah ada. */
    function suggestAnakKe(idx, idAyah, idIbu, excludeId) {
        const sib = new Set();
        [idAyah, idIbu].forEach((pid) => {
            (idx.children.get(pid) || []).forEach((c) => { if (c !== excludeId) sib.add(c); });
        });
        if (sib.size === 0) return idAyah || idIbu ? 1 : null;
        let max = 0;
        sib.forEach((c) => { max = Math.max(max, idx.people.get(c).anak_ke || 0); });
        return Math.max(max, sib.size) + 1;
    }

    /* ---------------- Pohon keturunan ---------------- */
    /**
     * Pohon keturunan "inklusif": setiap anggota keluarga ditampilkan bersama SEMUA pasangannya
     * dan SELURUH keturunannya. Leluhur pasangan tidak pernah ditampilkan di pohon ini
     * (pasangan hanya menjadi kartu pendamping). Di dalam satu pohon, tiap orang menjadi anggota satu kali.
     *
     * Mengembalikan { roots, focusId, nodeIds }. Node: { id, person, spouses, skipped, children, via }.
     */
    function buildDescendantTree(idx, rootId, opts) {
        const o = Object.assign({ spouses: true, descendants: true }, opts || {});
        const people = idx.people;
        const hasParents = (id) => { const p = people.get(id); return !!(p.id_ayah || p.id_ibu); };
        const spousesOf = (id) => idx.spouses.get(id) || [];

        // Anak yang tampil di bawah seseorang: anaknya + anak pasangannya yang ayah/ibu lainnya tidak diketahui
        function childList(id) {
            if (!o.descendants) return [];
            const out = new Set(idx.children.get(id) || []);
            if (o.spouses) spousesOf(id).forEach((sp) => {
                (idx.children.get(sp.id) || []).forEach((cid) => {
                    const c = people.get(cid);
                    const other = c.id_ayah === sp.id ? c.id_ibu : c.id_ayah;
                    if (!other) out.add(cid);
                });
            });
            return Array.from(out).sort((x, y) => byBirth(people.get(x), people.get(y)));
        }

        const nodeIds = new Set(); // semua orang yang punya "kotak keluarga" di bagan
        const placed = new Set();  // semua orang yang tampil (anggota atau pendamping)

        function buildTree(rid) {
            const visited = new Set();
            function build(id) {
                if (visited.has(id)) return null;
                visited.add(id); nodeIds.add(id); placed.add(id);
                const spouses = (o.spouses ? spousesOf(id) : []).map((sp) => {
                    placed.add(sp.id);
                    return { person: people.get(sp.id), tahun_menikah: sp.marriage.tahun, marriageId: sp.marriage.id };
                });
                const node = { id, person: people.get(id), spouses, skipped: [], children: [], via: null };
                childList(id).forEach((cid) => {
                    const child = build(cid);
                    if (child) {
                        const c = people.get(cid);
                        child.via = c.id_ayah === id ? c.id_ibu : (c.id_ibu === id ? c.id_ayah : (c.id_ayah || c.id_ibu));
                        node.children.push(child);
                    } else {
                        node.skipped.push(cid); // sudah tampil di cabang lain pada pohon ini
                    }
                });
                return node;
            }
            return build(rid);
        }

        if (rootId != null && people.has(Number(rootId))) {
            const rid = Number(rootId);
            const node = buildTree(rid);
            return { roots: node ? [node] : [], focusId: rid, nodeIds };
        }

        // Akar = orang tanpa orang tua tercatat yang memulai garis keluarga.
        // Menantu yang masuk ke keluarga lain hanya tampil sebagai pendamping.
        const isRoot = (p) => {
            if (hasParents(p.id)) return false;
            const sp = spousesOf(p.id);
            if (sp.length === 0) return true;
            return p.jenis_kelamin === 'L' && sp.some((x) => !hasParents(x.id));
        };
        const rootPeople = Array.from(people.values()).filter(isRoot)
            .sort((a, b) => (a.tahun_lahir != null ? a.tahun_lahir : 9999) - (b.tahun_lahir != null ? b.tahun_lahir : 9999) || a.id - b.id);

        const roots = [];
        rootPeople.forEach((p) => { const n = buildTree(p.id); if (n) roots.push(n); });
        // Jaring pengaman: data janggal (mis. siklus) tidak boleh membuat orang menghilang
        people.forEach((p) => { if (!placed.has(p.id)) { const n = buildTree(p.id); if (n) roots.push(n); } });
        return { roots, focusId: null, nodeIds };
    }

    /* ---------------- Pohon leluhur (pedigree) ---------------- */
    /**
     * Satu bagan tersambung untuk leluhur seseorang: orang yang dipilih di bawah, ayah & ibunya
     * di atasnya, lalu orang tua masing-masing, dan seterusnya. Setiap orang hanya muncul sekali
     * (jika leluhur yang sama dicapai lewat dua jalur, kemunculan kedua ditandai repeat:true).
     * Node: { id, person, parents: [ayah, ibu], repeat, wed: {tahun}|null }
     */
    function buildAncestorTree(idx, id, maxDepth) {
        const limit = maxDepth || 14;
        const seen = new Set();
        const marriageOf = (a, b) => {
            const m = (idx.spouses.get(a) || []).find((x) => x.id === b);
            return m ? { tahun: m.marriage.tahun } : null;
        };
        function rec(pid, depth) {
            const p = idx.people.get(pid);
            if (!p) return null;
            const node = { id: pid, person: p, parents: [], repeat: false, wed: null };
            if (seen.has(pid)) { node.repeat = true; return node; }
            seen.add(pid);
            if (depth < limit) {
                [p.id_ayah, p.id_ibu].forEach((par) => {
                    if (par) { const n = rec(par, depth + 1); if (n) node.parents.push(n); }
                });
                if (p.id_ayah && p.id_ibu) node.wed = marriageOf(p.id_ayah, p.id_ibu);
            }
            return node;
        }
        return rec(Number(id), 0);
    }


    /* ---------------- Saudara kandung ---------------- */
    /** Saudara kandung = ayah DAN ibunya sama persis (saudara tiri tidak ikut). */
    function fullSiblings(idx, id) {
        const p = idx.people.get(Number(id));
        if (!p || (!p.id_ayah && !p.id_ibu)) return [];
        const seen = new Set();
        const out = [];
        [p.id_ayah, p.id_ibu].forEach((par) => {
            (par ? idx.children.get(par) || [] : []).forEach((cid) => {
                if (cid === p.id || seen.has(cid)) return;
                seen.add(cid);
                const sb = idx.people.get(cid);
                if (sb.id_ayah === p.id_ayah && sb.id_ibu === p.id_ibu) out.push(sb);
            });
        });
        return out.sort(byBirth);
    }

    /* ---------------- Bagan terpadu untuk satu orang ---------------- */
    /**
     * Gabungan yang bisa dihidupkan bersamaan:
     *   ancestors   - garis leluhur lurus ke atas (tanpa paman/bibi)
     *   descendants - keturunan saja (tanpa pasangan keturunan, kecuali spouses = true)
     *   siblings    - saudara kandung, sejajar dengan orang yang dipilih
     *   spouses     - tampilkan pasangan (orang yang dipilih dan keturunannya)
     * Hasil: { focusId, up: {parents, wed}|null, kids: [node], nodeIds }
     */
    function buildFocalChart(idx, rootId, opts) {
        const o = Object.assign({ ancestors: false, descendants: true, siblings: false, spouses: false }, opts || {});
        const rid = Number(rootId);
        const root = idx.people.get(rid);
        if (!root) return null;

        const nodeIds = new Set();
        let up = null;
        if (o.ancestors) {
            const ped = buildAncestorTree(idx, rid);
            if (ped.parents.length) {
                up = { parents: ped.parents, wed: ped.wed };
                (function walk(n) { nodeIds.add(n.id); n.parents.forEach(walk); })({ id: -1, parents: ped.parents });
                nodeIds.delete(-1);
            }
        }

        const dt = buildDescendantTree(idx, rid, { spouses: o.spouses, descendants: o.descendants });
        const rootNode = dt.roots[0];
        dt.nodeIds.forEach((x) => nodeIds.add(x));

        const kids = [rootNode];
        if (o.siblings) {
            fullSiblings(idx, rid).forEach((sb) => {
                nodeIds.add(sb.id);
                kids.push({ id: sb.id, person: sb, spouses: [], skipped: [], children: [], via: null, sibling: true });
            });
        }
        kids.sort((a, b) => byBirth(a.person, b.person));
        return { focusId: rid, up, kids, nodeIds };
    }

    /* ---------------- Statistik & kualitas data ---------------- */
    function computeStats(idx, nowYear) {
        const year = nowYear || new Date().getFullYear();
        let hidup = 0, laki = 0, perempuan = 0, umurTotal = 0, umurN = 0;
        idx.people.forEach((p) => {
            if (p.masih_hidup) hidup++;
            if (p.jenis_kelamin === 'L') laki++; else perempuan++;
            if (p.masih_hidup && p.tahun_lahir != null) { umurTotal += year - p.tahun_lahir; umurN++; }
        });

        const memo = new Map();
        const stack = new Set();
        function gen(id) {
            if (memo.has(id)) return memo.get(id);
            if (stack.has(id)) return 1;
            stack.add(id);
            const p = idx.people.get(id);
            let g = 1;
            [p.id_ayah, p.id_ibu].forEach((pid) => { if (pid) g = Math.max(g, 1 + gen(pid)); });
            stack.delete(id);
            memo.set(id, g);
            return g;
        }
        let generasi = 0;
        idx.people.forEach((p) => { generasi = Math.max(generasi, gen(p.id)); });

        return {
            total: idx.people.size,
            hidup,
            wafat: idx.people.size - hidup,
            laki,
            perempuan,
            pernikahan: idx.marriages.length,
            generasi,
            umurRata: umurN ? Math.round(umurTotal / umurN) : null,
        };
    }

    /** Data yang sebaiknya dilengkapi pengguna. */
    function dataQuality(idx) {
        const tanpaTahunLahir = [];
        const terisolasi = [];
        idx.people.forEach((p) => {
            if (p.tahun_lahir == null) tanpaTahunLahir.push(p.id);
            const punyaRelasi = p.id_ayah || p.id_ibu || idx.children.has(p.id) || idx.spouses.has(p.id);
            if (!punyaRelasi && idx.people.size > 1) terisolasi.push(p.id);
        });
        return { tanpaTahunLahir, terisolasi };
    }

    /* ---------------- Pencarian ---------------- */
    function fold(s) {
        return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function searchPeople(idx, query, limit) {
        const q = fold(query).trim();
        if (!q) return [];
        const out = [];
        idx.people.forEach((p) => {
            const nama = fold(p.nama_lengkap);
            const pang = fold(p.nama_panggilan);
            let score = -1;
            if (nama.startsWith(q) || pang.startsWith(q)) score = 0;
            else if (nama.split(/\s+/).some((w) => w.startsWith(q))) score = 1;
            else if (nama.includes(q) || pang.includes(q)) score = 2;
            if (score >= 0) out.push({ p, score });
        });
        out.sort((a, b) => a.score - b.score || a.p.nama_lengkap.localeCompare(b.p.nama_lengkap));
        return out.slice(0, limit || 8).map((o) => o.p);
    }

    /* ---------------- Hubungan kekerabatan ---------------- */
    function ancestorDepths(idx, id) {
        const depth = new Map([[id, 0]]);
        let frontier = [id];
        let d = 0;
        while (frontier.length && d < 30) {
            d++;
            const next = [];
            frontier.forEach((cur) => {
                const p = idx.people.get(cur);
                [p.id_ayah, p.id_ibu].forEach((par) => {
                    if (par && !depth.has(par)) { depth.set(par, d); next.push(par); }
                });
            });
            frontier = next;
        }
        return depth;
    }

    /** Leluhur bersama terdekat. a = jarak A ke leluhur, b = jarak B ke leluhur. */
    function bloodRelation(idx, aId, bId) {
        const A = ancestorDepths(idx, aId);
        const B = ancestorDepths(idx, bId);
        let best = null;
        A.forEach((da, c) => {
            if (!B.has(c)) return;
            const db = B.get(c);
            if (!best || da + db < best.a + best.b) best = { ancestor: c, a: da, b: db };
        });
        return best;
    }

    function siblingTerm(A, B) {
        const sama = [A.id_ayah, A.id_ibu].filter((x) => x && (x === B.id_ayah || x === B.id_ibu));
        let base = 'saudara';
        if (A.tahun_lahir != null && B.tahun_lahir != null && A.tahun_lahir !== B.tahun_lahir) {
            base = A.tahun_lahir < B.tahun_lahir ? 'kakak' : 'adik';
        }
        base += A.jenis_kelamin === 'L' ? ' laki-laki' : ' perempuan';
        if (sama.length < 2) base += sama[0] && sama[0] === A.id_ayah ? ' tiri (seayah)' : ' tiri (seibu)';
        return base;
    }

    /** Sebutan A terhadap B untuk hubungan sedarah dengan jarak (a, b). */
    function bloodTerm(rel, A, B) {
        const a = rel.a;
        const b = rel.b;
        const L = A.jenis_kelamin === 'L';
        if (b === 0) { // A keturunan B
            if (a === 1) return L ? 'anak laki-laki' : 'anak perempuan';
            if (a === 2) return 'cucu';
            if (a === 3) return 'cicit';
            if (a === 4) return 'canggah';
            return 'keturunan (' + a + ' generasi di bawah)';
        }
        if (a === 0) { // A leluhur B
            if (b === 1) return L ? 'ayah' : 'ibu';
            if (b === 2) return L ? 'kakek' : 'nenek';
            if (b === 3) return L ? 'kakek buyut' : 'nenek buyut';
            if (b === 4) return L ? 'kakek canggah' : 'nenek canggah';
            return 'leluhur (' + b + ' generasi di atas)';
        }
        if (a === 1 && b === 1) return siblingTerm(A, B);
        if (a === 1) {
            if (b === 2) return L ? 'paman' : 'bibi';
            if (b === 3) return 'saudara ' + (L ? 'laki-laki' : 'perempuan') + ' dari kakek/nenek';
            return 'saudara dari leluhur (' + (b - 1) + ' generasi di atas)';
        }
        if (b === 1) {
            if (a === 2) return 'keponakan';
            if (a === 3) return 'cucu keponakan';
            return 'keponakan jauh';
        }
        if (a === b) {
            if (a === 2) return 'sepupu';
            if (a === 3) return 'sepupu dua kali';
            return 'sepupu jauh';
        }
        if (a === b - 1) return 'sepupu dari orang tua';
        if (a === b + 1) return 'anak dari sepupu';
        return 'kerabat sedarah jauh';
    }

    /**
     * "A adalah <sebutan> dari B". Mengembalikan { kind, term, text }.
     * kind: self | blood | spouse | inlaw | none
     */
    function describeRelation(idx, aId, bId) {
        const A = idx.people.get(aId);
        const B = idx.people.get(bId);
        if (!A || !B) return { kind: 'none', term: null, text: 'Data tidak ditemukan.' };
        if (aId === bId) return { kind: 'self', term: null, text: 'Ini adalah orang yang sama.' };

        const say = (term, extra) => A.nama_lengkap + ' adalah ' + term + ' dari ' + B.nama_lengkap + (extra || '') + '.';

        // 1. Sedarah
        const rel = bloodRelation(idx, aId, bId);
        if (rel) {
            const term = bloodTerm(rel, A, B);
            return { kind: 'blood', term, text: say(term) };
        }

        // 2. Suami / istri
        if ((idx.spouses.get(aId) || []).some((s) => s.id === bId)) {
            const term = A.jenis_kelamin === 'L' ? 'suami' : 'istri';
            return { kind: 'spouse', term, text: say(term) };
        }

        // 3. A kerabat sedarah dari pasangan B
        for (const s of idx.spouses.get(bId) || []) {
            const S = idx.people.get(s.id);
            const r = bloodRelation(idx, aId, s.id);
            if (!r) continue;
            let term;
            if (r.a === 0 && r.b === 1) term = 'mertua';
            else if (r.a === 1 && r.b === 1) term = 'ipar';
            else if (r.a === 1 && r.b === 0) term = 'anak tiri';
            else term = bloodTerm(r, A, S) + ' dari pasangannya';
            return { kind: 'inlaw', term, text: say(term, ' (melalui ' + S.nama_lengkap + ')'), pair: [aId, S.id], extra: { id: bId, beside: S.id } };
        }

        // 4. A pasangan dari kerabat sedarah B
        for (const s of idx.spouses.get(aId) || []) {
            const S = idx.people.get(s.id);
            const r = bloodRelation(idx, s.id, bId);
            if (!r) continue;
            let term;
            if (r.a === 1 && r.b === 0) term = 'menantu';
            else if (r.a === 1 && r.b === 1) term = 'ipar';
            else if (r.a === 0 && r.b === 1) term = A.jenis_kelamin === 'L' ? 'ayah tiri' : 'ibu tiri';
            else term = (A.jenis_kelamin === 'L' ? 'suami' : 'istri') + ' dari ' + bloodTerm(r, S, B);
            return { kind: 'inlaw', term, text: say(term, ' (melalui ' + S.nama_lengkap + ')'), pair: [S.id, bId], extra: { id: aId, beside: S.id } };
        }

        return {
            kind: 'none', term: null,
            text: 'Belum ditemukan hubungan kekerabatan antara ' + A.nama_lengkap + ' dan ' + B.nama_lengkap + ' pada data yang tercatat.',
        };
    }


    /* ---------------- Silsilah pertemuan dua orang ---------------- */
    /**
     * Bagan titik temu: leluhur bersama di atas, turun lewat orang tua masing-masing sampai kedua orang.
     * Untuk ipar/mertua/menantu, yang digambar adalah hubungan sedarah yang mendasarinya,
     * dengan pasangannya diletakkan di samping.
     * Node: { id, person, guests: [{person, tahun, branch}], children, branch: 'a'|'b'|'both' }
     * Mengembalikan { root, kind, commonIds } atau null jika tidak ada hubungan sedarah.
     */
    function buildMeetingChart(idx, aId, bId) {
        const r = describeRelation(idx, aId, bId);
        let pair;
        let extra = null;
        if (r.kind === 'blood') pair = [aId, bId];
        else if (r.kind === 'inlaw' && r.pair) { pair = r.pair; extra = r.extra; }
        else return null;

        const x = pair[0];
        const y = pair[1];
        const rel = bloodRelation(idx, x, y);
        if (!rel) return null;
        const c = rel.ancestor;
        const people = idx.people;
        const dx = ancestorDepths(idx, x);
        const dy = ancestorDepths(idx, y);

        // jalur dari leluhur c turun ke orang 'from'
        function pathDown(from) {
            const chain = [from];
            let cur = from;
            while (cur !== c) {
                const need = ancestorDepths(idx, cur).get(c) - 1;
                const pp = people.get(cur);
                const next = [pp.id_ayah, pp.id_ibu].filter(Boolean).find((par) => ancestorDepths(idx, par).get(c) === need);
                if (next === undefined) break;
                chain.push(next);
                cur = next;
            }
            return chain.reverse();
        }

        const nodes = new Map();
        const getNode = (id) => {
            if (!nodes.has(id)) nodes.set(id, { id, person: people.get(id), guests: [], children: [], branch: null });
            return nodes.get(id);
        };
        const addGuest = (node, gid, branch) => {
            if (gid === node.id || node.guests.some((g) => g.person.id === gid)) return;
            const sp = (idx.spouses.get(node.id) || []).find((z) => z.id === gid);
            node.guests.push({ person: people.get(gid), tahun: sp ? sp.marriage.tahun : null, branch });
        };

        const root = getNode(c);
        root.branch = 'both';
        // leluhur bersama lain yang merupakan pasangan c (mis. kakek & nenek) ikut ditampilkan
        const commonIds = [c];
        const spouseIds = new Set((idx.spouses.get(c) || []).map((z) => z.id));
        dx.forEach((d, id) => {
            if (id !== c && dy.has(id) && d === rel.a && dy.get(id) === rel.b && spouseIds.has(id)) {
                addGuest(root, id, 'both');
                commonIds.push(id);
            }
        });

        [[x, 'a'], [y, 'b']].forEach((pr) => {
            const chain = pathDown(pr[0]);
            chain.forEach((id, i) => {
                const n = getNode(id);
                if (!n.branch) n.branch = pr[1];
                if (i + 1 < chain.length) {
                    const child = getNode(chain[i + 1]);
                    if (n.children.indexOf(child) < 0) n.children.push(child);
                    const ch = people.get(chain[i + 1]);
                    const other = ch.id_ayah === id ? ch.id_ibu : ch.id_ayah; // orang tua satunya
                    if (other) addGuest(n, other, pr[1]);
                }
            });
        });
        if (extra) addGuest(getNode(extra.beside), extra.id, getNode(extra.beside).branch);

        nodes.forEach((n) => n.children.sort((p, q) => byBirth(p.person, q.person)));
        return { root, kind: r.kind, commonIds };
    }

    return {
        buildIndex, displayName, ageOf, yearsLabel, personLabel,
        parentsOf, siblingsOf, getRelatives, descendantIds, suggestAnakKe,
        buildDescendantTree, buildAncestorTree, buildFocalChart, fullSiblings,
        computeStats, dataQuality, searchPeople, describeRelation, buildMeetingChart, fold,
    };
});