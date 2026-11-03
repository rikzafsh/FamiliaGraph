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
     * Bangun pohon keturunan.
     * - Setiap pernikahan punya satu "tuan rumah" (keluarga tempat pasangan itu ditampilkan):
     *   pihak yang punya orang tua tercatat; jika keduanya punya/tidak punya, suami.
     * - Anak ditempatkan di bawah keluarga tuan rumah pernikahan orang tuanya, sehingga
     *   anak tidak pernah "hilang" dan tidak tampil ganda.
     * Mengembalikan { roots: [node], focusId }.
     */
    function buildDescendantTree(idx, rootId) {
        const people = idx.people;
        const hasParents = (id) => { const p = people.get(id); return !!(p.id_ayah || p.id_ibu); };

        const hostMarriages = new Map(); // hostId  -> [{guestId, marriage}]
        const guestOf = new Map();       // guestId -> [{hostId, marriage}]
        const pairHost = new Map();      // "suami-istri" -> hostId
        idx.marriages.forEach((m) => {
            const hf = hasParents(m.suami);
            const wf = hasParents(m.istri);
            const host = wf && !hf ? m.istri : m.suami;
            const guest = host === m.suami ? m.istri : m.suami;
            push(hostMarriages, host, { guestId: guest, marriage: m });
            push(guestOf, guest, { hostId: host, marriage: m });
            pairHost.set(m.suami + '-' + m.istri, host);
        });

        // "node" = orang yang punya kotak keluarga sendiri di bagan
        const isNode = (id) => hasParents(id) || hostMarriages.has(id) || !idx.spouses.has(id);
        const attachPoint = (id) => {
            if (isNode(id)) return id;
            const g = guestOf.get(id);
            return g ? g[0].hostId : id;
        };

        const kids = new Map(); // nodeId -> [{id, via}]
        people.forEach((c) => {
            const f = c.id_ayah;
            const m = c.id_ibu;
            if (!f && !m) return;
            let target;
            let via = null;
            if (f && m) {
                const h = pairHost.get(f + '-' + m);
                if (h) { target = h; via = h === f ? m : f; }
                else { target = attachPoint(f); via = target === f ? m : f; }
            } else {
                target = attachPoint(f || m);
                via = null;
            }
            push(kids, target, { id: c.id, via });
        });
        kids.forEach((list) => list.sort((x, y) => byBirth(people.get(x.id), people.get(y.id))));

        const visited = new Set();
        const shown = new Set();

        function buildNode(id) {
            if (visited.has(id)) return null;
            visited.add(id);
            shown.add(id);
            const spousesArr = (hostMarriages.get(id) || []).map((h) => {
                shown.add(h.guestId);
                return { person: people.get(h.guestId), tahun_menikah: h.marriage.tahun, marriageId: h.marriage.id };
            });
            // tampilkan penanda jika orang ini menikah ke keluarga lain (ditampilkan di sana)
            const links = (guestOf.get(id) || [])
                .filter((g) => g.hostId !== id)
                .map((g) => ({ hostId: g.hostId, tahun: g.marriage.tahun }));
            const node = { id, person: people.get(id), spouses: spousesArr, links, children: [], via: null };
            (kids.get(id) || []).forEach((k) => {
                const child = buildNode(k.id);
                if (child) { child.via = k.via; node.children.push(child); }
            });
            return node;
        }

        if (rootId != null && people.has(Number(rootId))) {
            const rid = Number(rootId);
            // Jika pernikahan orang ini ditampilkan di keluarga pasangannya, tampilkan keluarga itu
            // (lengkap dengan anak-anaknya) dan sorot orang yang dipilih.
            const target = hostMarriages.has(rid) || !guestOf.has(rid) ? rid : guestOf.get(rid)[0].hostId;
            const node = buildNode(target);
            return { roots: node ? [node] : [], focusId: rid };
        }

        const roots = [];
        const rootPeople = Array.from(people.values())
            .filter((p) => isNode(p.id) && !hasParents(p.id))
            .sort((a, b) => (a.tahun_lahir != null ? a.tahun_lahir : 9999) - (b.tahun_lahir != null ? b.tahun_lahir : 9999) || a.id - b.id);
        rootPeople.forEach((p) => {
            const n = buildNode(p.id);
            if (n) roots.push(n);
        });
        // Jaring pengaman: data janggal (mis. siklus) tidak boleh membuat orang menghilang
        people.forEach((p) => {
            if (!shown.has(p.id) && isNode(p.id)) { const n = buildNode(p.id); if (n) roots.push(n); }
        });
        people.forEach((p) => {
            if (!shown.has(p.id)) { const n = buildNode(p.id); if (n) roots.push(n); }
        });
        return { roots, focusId: null };
    }


    /* ---------------- Bagan leluhur (dari atas ke bawah) ---------------- */
    /**
     * Jalur leluhur seseorang, digambar seperti bagan keturunan: leluhur tertua di atas,
     * turun ke generasi berikutnya sampai orang yang dipilih di bawah.
     * Hanya cabang yang menuju orang itu (dan pasangan yang merupakan leluhurnya) yang ditampilkan.
     */
    function buildAncestorChart(idx, id) {
        const rid = Number(id);
        if (!idx.people.has(rid)) return { roots: [], focusId: null };

        const A = new Set([rid]);
        const stack = [rid];
        while (stack.length) {
            const p = idx.people.get(stack.pop());
            [p.id_ayah, p.id_ibu].forEach((x) => { if (x && !A.has(x)) { A.add(x); stack.push(x); } });
        }

        function prune(node) {
            const kids = node.children.map(prune).filter(Boolean);
            if (!A.has(node.id) && kids.length === 0) return null;
            node.children = kids;
            node.spouses = node.spouses.filter((sp) => A.has(sp.person.id));
            return node;
        }
        const roots = buildDescendantTree(idx, null).roots.map(prune).filter(Boolean);

        const shown = new Set();
        (function walk(list) {
            list.forEach((n) => { shown.add(n.id); n.spouses.forEach((sp) => shown.add(sp.person.id)); walk(n.children); });
        })(roots);
        // penanda "menikah ke keluarga lain" hanya jika keluarga itu ikut tampil
        (function fixLinks(list) {
            list.forEach((n) => { n.links = n.links.filter((l) => shown.has(l.hostId)); fixLinks(n.children); });
        })(roots);
        // jaring pengaman: semua leluhur (dan orang yang dipilih) harus tampil
        A.forEach((pid) => {
            if (!shown.has(pid)) {
                roots.push({ id: pid, person: idx.people.get(pid), spouses: [], links: [], children: [], via: null });
                shown.add(pid);
            }
        });
        return { roots, focusId: rid };
    }

    /* ---------------- Pohon leluhur ---------------- */
    function buildAncestorTree(idx, id, maxDepth) {
        const limit = maxDepth || 12;
        const seen = new Set();
        function rec(pid, depth) {
            const p = idx.people.get(pid);
            if (!p) return null;
            const node = { id: pid, person: p, parents: [], repeat: false };
            if (seen.has(pid)) { node.repeat = true; return node; }
            seen.add(pid);
            if (depth < limit) {
                [p.id_ayah, p.id_ibu].forEach((par) => {
                    if (par) { const n = rec(par, depth + 1); if (n) node.parents.push(n); }
                });
            }
            return node;
        }
        return rec(Number(id), 0);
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
            return { kind: 'inlaw', term, text: say(term, ' (melalui ' + S.nama_lengkap + ')') };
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
            return { kind: 'inlaw', term, text: say(term, ' (melalui ' + S.nama_lengkap + ')') };
        }

        return {
            kind: 'none', term: null,
            text: 'Belum ditemukan hubungan kekerabatan antara ' + A.nama_lengkap + ' dan ' + B.nama_lengkap + ' pada data yang tercatat.',
        };
    }

    return {
        buildIndex, displayName, ageOf, yearsLabel, personLabel,
        parentsOf, siblingsOf, getRelatives, descendantIds, suggestAnakKe,
        buildDescendantTree, buildAncestorTree, buildAncestorChart,
        computeStats, dataQuality, searchPeople, describeRelation, fold,
    };
});
