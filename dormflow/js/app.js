/* ============================================================
   DormFlow v19 — Frontend Logic
   Auto-logout REMOVED · Per-user failed login tracking
   ============================================================ */

const API = 'php/index.php';

const CONFIG = {
    MAX_IMAGE_SIZE: 5 * 1024 * 1024,
    IMAGE_MAX_DIM: 800,
    IMAGE_QUALITY: 0.75,
    DUE_SOON_DAYS: 10,
    DUE_WARN_DAYS: 5,
    RETRY_ATTEMPTS: 3,
    RETRY_DELAY: 600,
    SEARCH_DEBOUNCE: 220,
    REQUEST_TIMEOUT: 15000,
    ISLAND_DURATION: 10000,
    MAX_BEDS: 8,
    MIN_BEDS: 1,
};

const $ = (id) => document.getElementById(id);

const ROLE_LABELS = {
    tenant: 'Tenant', repairman: 'Repairman', dorm_admin: 'Dorm Admin',
    system_admin: 'System Admin', superadmin: 'Super Admin'
};

const APPROVAL_MATRIX_TEXT = {
    superadmin: 'tenant, repairman, dorm admin, and system admin accounts',
    system_admin: 'repairman and dorm admin accounts',
    dorm_admin: 'tenant accounts only'
};

const PAYMENT_TYPE_LABELS = {
    rent: 'Monthly Rent', deposit: 'Security Deposit',
    deposit_used: 'Deposit Applied', advance: 'Advance Payment', other: 'Other Payment'
};

const LAYOUT_GUIDES = {
    standard: { desc: '<strong>2 columns × 2-3 rows</strong> — Best for 4-6 beds.', preview: 4 },
    wide: { desc: '<strong>3 columns × 2 rows</strong> — Best for 6-8 beds.', preview: 6 },
    bunk: { desc: '<strong>2×2 stacked beds</strong> — Best for 4 beds.', preview: 4 },
    solo: { desc: '<strong>1 private bed centered</strong> — Premium private room.', preview: 1 },
    'cols-3': { desc: '<strong>3 columns × 2+ rows</strong> — Great for larger rooms.', preview: 6 },
    studio: { desc: '<strong>Open layout</strong> — Best for 2-4 beds.', preview: 4 }
};

/* ---- Room class type (the room "layout": standard, wide, bunk, solo, cols-3, studio) ---- */
const ROOM_LAYOUT_LABELS = { standard: 'Standard', wide: 'Wide', bunk: 'Bunk', solo: 'Solo', 'cols-3': 'Cols (3 columns)', studio: 'Studio' };
function roomLayoutKey(r) { return String((r && r.layout) || 'standard').toLowerCase(); }
function roomLayoutLabel(r) { const k = roomLayoutKey(r); return ROOM_LAYOUT_LABELS[k] || k; }
function roomLayoutChip(r) { const k = roomLayoutKey(r); return `<span class="layout-chip layout-${escapeHtml(k)}">${escapeHtml(roomLayoutLabel(r))}</span>`; }
let _rlmSrc = null, _rlmLen = -1, _rlm = new Map();
/** Class type of a room id (cached; rebuilt when the room list changes). */
function roomLayoutOf(id) {
    const rooms = State.rooms || [];
    if (_rlmSrc !== rooms || _rlmLen !== rooms.length) { _rlmSrc = rooms; _rlmLen = rooms.length; _rlm = new Map(rooms.map(r => [String(r.id), roomLayoutKey(r)])); }
    return _rlm.get(String(id)) || '';
}
/** true when nothing is ticked, or when the room (object or id) has one of the ticked class types. */
function roomLayoutMatch(roomOrId, sel) {
    if (!sel || !sel.length) return true;
    const key = (roomOrId && typeof roomOrId === 'object') ? roomLayoutKey(roomOrId) : roomLayoutOf(roomOrId);
    return sel.includes(key);
}

/** Bed filters: capacity (how many beds = most possible roommates) and how many beds are taken now. */
function roomBedsMatch(r, capSel, takenSel) {
    return (!capSel.length || capSel.includes(String(Number(r.capacity))))
        && (!takenSel.length || takenSel.includes(String(Number(r.occupied) || 0)));
}
const PWD_STRENGTH_CONFIG = {
    minLength: 8,
    weakMax: 12,
    fairMax: 16,
};

const State = {
    currentUser: null,
    csrf: null,            // session-bound CSRF token, sent as X-CSRF-Token on every request
    flDraft: null,

    rooms: [], applications: [], bills: [], repairs: [], payments: [],
    audit: [], profitability: [], landing: {}, deposits: {},
    pendingPayments: [], notifications: [], staffList: [], disabledUsers: [],
    myOpenTickets: 0,

    activeDetailRoom: null,
    selectedBedIndex: null,
    activeChatId: null,
    activeChatName: null,
    staffOnline: [], staffOffline: [], mostActive: null,
    viewingUserId: null, selectedAppId: null, activeTab: 'dashboard',

    pendingImageData: null, _pendingAvatar: null,

    _islandTimer: null, _notifRanAt: 0,
    _refreshInProgress: false, _syncFailedCount: 0,
    _approvalPollBusy: false,
    _cache: { rooms: {} }
};

/* ---- Utilities ---- */
const escapeHtml = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
}[c]));

const peso = (n) => `₱${Number(n || 0).toLocaleString(undefined, {
    minimumFractionDigits: 2, maximumFractionDigits: 2
})}`;

const todayISO = () => new Date().toISOString().split('T')[0];
const nowStamp = () => {
    const d = new Date();
    return `${d.toISOString().split('T')[0]} ${d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`;
};
const daysBetween = (a, b) => Math.floor((new Date(a) - new Date(b)) / 86400000);
const fmtDate = (dt) => dt ? String(dt).replace('T', ' ').slice(0, 16) : '';
const roleLabel = (r) => ROLE_LABELS[r] || r;
const paymentTypeLabel = (t) => PAYMENT_TYPE_LABELS[t] || 'Payment';

/* ---- Tiny PDF writer (no libraries): A4 pages, Helvetica, text / lines / rectangles. Used for receipts. ---- */
const PDF_WIDTHS = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,
    1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,
    333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
function pdfClean(s) {
    return String(s == null ? '' : s).replace(/[\r\n\t]+/g, ' ').replace(/[^\x20-\x7E\xA0-\xFF]/g, c =>
        c === '\u20B1' ? 'PHP ' : /[\u2013\u2014\u2212]/.test(c) ? '-' : /[\u2018\u2019]/.test(c) ? "'" : /[\u201C\u201D]/.test(c) ? '"' : c === '\u2022' ? '-' : '?');
}
function pdfTextWidth(s, size, bold) {
    let w = 0;
    for (const ch of pdfClean(s)) { const c = ch.charCodeAt(0); w += (c >= 32 && c <= 126 ? PDF_WIDTHS[c - 32] : 556); }
    return w * size / 1000 * (bold ? 1.07 : 1);
}
function pdfMoney(n) { return 'PHP ' + (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
const pdfHex = (h) => { const n = parseInt(h.slice(1), 16); return [(n >> 16 & 255) / 255, (n >> 8 & 255) / 255, (n & 255) / 255].map(v => v.toFixed(3)).join(' '); };

function pdfNew(title) {
    const W = 595, H = 842, pages = [];
    const doc = {
        W, H,
        addPage(landscape) {
            const ops = [], PW = landscape ? H : W, PH = landscape ? W : H;
            pages.push({ ops, PW, PH });
            const Y = (y) => (PH - y).toFixed(2);
            return {
                W: PW, H: PH,
                rect(x, y, w, h, fill, stroke) {            // y = top edge, measured from the top of the page
                    if (fill) ops.push(`${pdfHex(fill)} rg ${x} ${Y(y + h)} ${w} ${h} re f`);
                    if (stroke) ops.push(`${pdfHex(stroke)} RG 0.8 w ${x} ${Y(y + h)} ${w} ${h} re S`);
                },
                line(x1, y1, x2, y2, color, width, dash) {
                    ops.push(`${pdfHex(color || '#C9D3EA')} RG ${width || 0.6} w ${dash ? '[3 3] 0 d' : '[] 0 d'} ${x1} ${Y(y1)} m ${x2} ${Y(y2)} l S`);
                },
                text(str, x, y, o) {                          // y = baseline, measured from the top
                    o = o || {};
                    const size = o.size || 11, bold = !!o.bold, t = pdfClean(str);
                    const w = pdfTextWidth(t, size, bold);
                    const px = o.align === 'right' ? x - w : o.align === 'center' ? x - w / 2 : x;
                    ops.push(`BT ${pdfHex(o.color || '#1B2B4B')} rg /${bold ? 'F2' : 'F1'} ${size} Tf ${px.toFixed(2)} ${Y(y)} Td (${t.replace(/[\\()]/g, '\\$&')}) Tj ET`);
                },
                width: (s, size, bold) => pdfTextWidth(s, size, bold)
            };
        },
        build() {
            const objs = [];
            const add = (s) => { objs.push(s); return objs.length; };
            add('<< /Type /Catalog /Pages 2 0 R >>'); add('');
            add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
            add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
            const kids = [];
            pages.forEach(({ ops, PW, PH }) => {
                const body = ops.join('\n');
                const cid = add(`<< /Length ${body.length} >>\nstream\n${body}\nendstream`);
                kids.push(add(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${PW} ${PH}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ${cid} 0 R >>`) + ' 0 R');
            });
            objs[1] = `<< /Type /Pages /Kids [${kids.join(' ')}] /Count ${kids.length} >>`;
            let out = '%PDF-1.4\n'; const offs = [];
            objs.forEach((o, i) => { offs.push(out.length); out += `${i + 1} 0 obj\n${o}\nendobj\n`; });
            const xref = out.length;
            out += `xref\n0 ${objs.length + 1}\n0000000000 65535 f \n` + offs.map(o => String(o).padStart(10, '0') + ' 00000 n \n').join('');
            out += `trailer\n<< /Size ${objs.length + 1} /Root 1 0 R /Info << /Title (${pdfClean(title || 'DormFlow')}) /Producer (DormFlow) >> >>\nstartxref\n${xref}\n%%EOF`;
            const bytes = new Uint8Array(out.length);
            for (let i = 0; i < out.length; i++) bytes[i] = out.charCodeAt(i) & 255;
            return bytes;
        }
    };
    return doc;
}
function downloadPdfBytes(filename, bytes) {
    const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
    const a = document.createElement('a');
    a.href = url; a.download = filename;
    document.body.appendChild(a); a.click();
    setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(url); }, 1000);
}
function printPdfBytes(bytes) {
    const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
    const f = document.createElement('iframe');
    f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;';
    f.src = url;
    f.onload = () => {
        try { f.contentWindow.focus(); f.contentWindow.print(); }
        catch (e) { window.open(url, '_blank'); }
        setTimeout(() => { if (f.parentNode) f.parentNode.removeChild(f); URL.revokeObjectURL(url); }, 60000);
    };
    document.body.appendChild(f);
}

/* ---- Print-ready PDF reports: a titled table that wraps long text, repeats its header on every page and numbers the pages ---- */
function pdfWrap(text, maxW, size, bold, maxLines) {
    const out = [];
    String(text == null ? '' : text).split(/\r?\n/).forEach(par => {
        let line = '';
        par.split(/\s+/).filter(w => w !== '').forEach(word => {
            while (pdfTextWidth(word, size, bold) > maxW && word.length > 1) {   // a single very long word is cut to fit
                let k = word.length; while (k > 1 && pdfTextWidth(word.slice(0, k), size, bold) > maxW) k--;
                if (line) { out.push(line); line = ''; }
                out.push(word.slice(0, k)); word = word.slice(k);
            }
            const t = line ? line + ' ' + word : word;
            if (pdfTextWidth(t, size, bold) <= maxW) line = t; else { out.push(line); line = word; }
        });
        out.push(line);
    });
    if (maxLines && out.length > maxLines) { out.length = maxLines; out[maxLines - 1] = out[maxLines - 1].replace(/.{0,3}$/, '...'); }
    return out;
}
function pdfFooters(doc, pgs) {
    pgs.forEach((pg, i) => {
        pg.line(36, pg.H - 34, pg.W - 36, pg.H - 34, '#C9D3EA', 0.6);
        pg.text('DormFlow  |  Generated ' + nowStamp(), 36, pg.H - 20, { size: 8, color: '#5B6E94' });
        pg.text(`Page ${i + 1} of ${pgs.length}`, pg.W - 36, pg.H - 20, { size: 8, color: '#5B6E94', align: 'right' });
    });
}
/** o = { title, subtitle, summary:[[label,value]], columns:[{h, w, align}], rows:[[cell,...]], landscape } */
function pdfReportBytes(o) {
    const ACC = '#2F5FD0', INK = '#1B2B4B', MUTED = '#5B6E94', M = 36;
    const land = !!o.landscape, PW = land ? 842 : 595, PH = land ? 595 : 842, CW = PW - 2 * M;
    const doc = pdfNew(o.title), pgs = []; let pg, y;
    const size = o.size || 8.5, lh = size + 3.2, pad = 4;
    const wsum = o.columns.reduce((s, c) => s + (c.w || 1), 0);
    const cols = o.columns.map(c => Object.assign({}, c, { width: CW * (c.w || 1) / wsum }));
    const tx = (c, x) => c.align === 'right' ? x + c.width - pad : x + pad;
    const drawHead = () => {
        pg.rect(M, y, CW, 20, '#E3EBFA');
        let x = M; cols.forEach(c => { pg.text(c.h, tx(c, x), y + 13.5, { size, bold: true, color: INK, align: c.align === 'right' ? 'right' : 'left' }); x += c.width; });
        y += 20;
    };
    const newPage = () => {
        pg = doc.addPage(land); pgs.push(pg);
        pg.rect(0, 0, PW, 48, ACC);
        pg.text('DormFlow', M, 31, { size: 17, bold: true, color: '#FFFFFF' });
        pg.text(o.title, PW - M, 30, { size: 11, bold: true, color: '#FFFFFF', align: 'right' });
        y = 72;
    };
    newPage();
    if (o.subtitle) { pg.text(o.subtitle, M, y, { size: 11, bold: true, color: INK }); y += 15; }
    pg.text('Generated ' + nowStamp(), M, y, { size: 9, color: MUTED }); y += 18;
    if (o.summary && o.summary.length) {
        const per = Math.min(o.summary.length, land ? 5 : 4), gap = 10, cw = (CW - gap * (per - 1)) / per;
        o.summary.forEach(([k, v], i) => {
            const cx = M + (i % per) * (cw + gap), cy = y + Math.floor(i / per) * 50;
            pg.rect(cx, cy, cw, 42, '#EEF3FD', '#C9D6F2');
            pg.text(k, cx + 10, cy + 15, { size: 8, color: MUTED });
            let vs = 14; while (vs > 8 && pg.width(v, vs, true) > cw - 20) vs--;
            pg.text(v, cx + 10, cy + 34, { size: vs, bold: true, color: ACC });
        });
        y += Math.ceil(o.summary.length / per) * 50 + 8;
    }
    drawHead();
    o.rows.forEach((r, i) => {
        const cells = cols.map((c, j) => pdfWrap(r[j], c.width - 2 * pad, size, false, 8));
        const h = Math.max.apply(null, cells.map(c => c.length)) * lh + 2 * pad - 1;
        if (y + h > PH - 46) { newPage(); drawHead(); }
        if (i % 2) pg.rect(M, y, CW, h, '#F4F7FD');
        let x = M;
        cols.forEach((c, j) => { cells[j].forEach((ln, k) => pg.text(ln, tx(c, x), y + pad + size + k * lh - 1, { size, color: INK, align: c.align === 'right' ? 'right' : 'left' })); x += c.width; });
        pg.line(M, y + h, M + CW, y + h, '#E1E8F6', 0.4);
        y += h;
    });
    pdfFooters(doc, pgs);
    return doc.build();
}
/** One-page document of labelled rows. o = { title, heading, meta, groups:[{title, rows:[[label, value, highlight?]]}], notes:[text] } */
function pdfFormBytes(o) {
    const ACC = '#2F5FD0', INK = '#1B2B4B', MUTED = '#5B6E94', L = 50;
    const doc = pdfNew(o.title), pg = doc.addPage(), R = doc.W - 50;
    pg.rect(0, 0, doc.W, 120, ACC);
    pg.text('DormFlow', L, 56, { size: 28, bold: true, color: '#FFFFFF' });
    pg.text(String(o.heading || '').toUpperCase(), L, 82, { size: 12, bold: true, color: '#DCE7FF' });
    if (o.meta) pg.text(o.meta, R, 82, { size: 9, color: '#DCE7FF', align: 'right' });
    let y = 165;
    (o.groups || []).forEach(g => {
        if (g.title) { pg.text(String(g.title).toUpperCase(), L, y, { size: 9, bold: true, color: ACC }); y += 8; pg.line(L, y, R, y, ACC, 1); y += 24; }
        g.rows.forEach(([k, v, hl]) => {
            if (hl) pg.rect(L - 8, y - 22, R - L + 16, 40, '#EEF3FD', '#C9D6F2');
            pg.text(k, L, y, { size: 9, bold: true, color: MUTED });
            let size = hl ? 17 : 13; while (size > 8 && pg.width(v, size, true) > R - L - 170) size -= 1;
            pg.text(v, L + 170, y, { size, bold: true, color: hl ? ACC : INK });
            if (!hl) pg.line(L, y + 13, R, y + 13, '#D5DEF0', 0.6);
            y += hl ? 46 : 32;
        });
        y += 10;
    });
    (o.notes || []).forEach(n => pdfWrap(n, R - L, 10, false).forEach(ln => { pg.text(ln, L, y, { size: 10, color: MUTED }); y += 15; }));
    pg.line(L, doc.H - 70, R, doc.H - 70, '#C9D3EA', 0.6, true);
    pg.text('DormFlow  |  Generated ' + nowStamp(), doc.W / 2, doc.H - 42, { size: 8, color: MUTED, align: 'center' });
    return doc.build();
}
function pdfSave(filename, bytes, msg) { downloadPdfBytes(filename, bytes); if (msg) showToast(msg, 'success'); }

/* One receipt per page: blue header band, detail rows, signature lines, footer. */
function pdfReceiptPage(doc, a) {
    const pg = doc.addPage(), L = 50, R = doc.W - 50, ACC = '#2F5FD0', INK = '#1B2B4B', MUTED = '#5B6E94';
    pg.rect(0, 0, doc.W, 120, ACC);
    pg.text('DormFlow', L, 56, { size: 28, bold: true, color: '#FFFFFF' });
    pg.text('OFFICIAL RECEIPT', L, 82, { size: 12, bold: true, color: '#DCE7FF' });
    pg.text('Receipt No.', R, 50, { size: 9, color: '#DCE7FF', align: 'right' });
    pg.text('RCP-' + a.id, R, 70, { size: 16, bold: true, color: '#FFFFFF', align: 'right' });
    pg.text('Issued ' + nowStamp(), R, 92, { size: 9, color: '#DCE7FF', align: 'right' });

    const room = (State.rooms || []).find(r => String(r.id) === String(a.room_id));
    const rows = [
        ['TENANT', a.student_name || '-'],
        ['SYSTEM ID', a.student_code || String(a.student_id || '-')],
        ['ROOM & BED', `Room ${a.room_id}${a.selected_bed ? '  -  ' + a.selected_bed : ''}`],
        ['MONTHLY RATE', pdfMoney(a.monthly_rate)],
        ['SECURITY DEPOSIT', pdfMoney(a.deposit_amount)],
        ['DUE DATE', a.due_date || 'Pending'],
        ['STATUS', a.status === 'APPROVED' ? 'APPROVED' : String(a.status || '-')]
    ];
    let y = 170;
    rows.forEach(([k, v], i) => {
        pg.text(k, L, y, { size: 9, bold: true, color: MUTED });
        let size = 14; while (size > 9 && pg.width(v, size, true) > R - L - 150) size -= 1;
        pg.text(v, L + 150, y, { size, bold: true, color: i === 3 || i === 4 ? '#1E7A46' : INK });
        pg.line(L, y + 14, R, y + 14, '#D5DEF0', 0.6);
        y += 40;
    });
    pg.rect(L, y + 6, R - L, 54, '#EEF3FD', '#C9D6F2');
    pg.text('Total of monthly rate and deposit', L + 16, y + 28, { size: 10, color: MUTED });
    pg.text(pdfMoney((Number(a.monthly_rate) || 0) + (Number(a.deposit_amount) || 0)), R - 16, y + 46, { size: 16, bold: true, color: ACC, align: 'right' });

    const sy = y + 150;
    pg.line(L, sy, L + 190, sy, INK, 0.8); pg.text('Received by (tenant)', L, sy + 14, { size: 9, color: MUTED });
    pg.line(R - 190, sy, R, sy, INK, 0.8); pg.text('Authorized by (dorm staff)', R - 190, sy + 14, { size: 9, color: MUTED });

    pg.line(L, doc.H - 70, R, doc.H - 70, '#C9D3EA', 0.6, true);
    pg.text('This is a system-generated receipt. Keep it for your records.', doc.W / 2, doc.H - 52, { size: 9, color: MUTED, align: 'center' });
    pg.text('DormFlow  |  Generated ' + nowStamp(), doc.W / 2, doc.H - 38, { size: 8, color: MUTED, align: 'center' });
}
function receiptsPdfBytes(apps) {
    const doc = pdfNew('DormFlow Receipts');
    apps.forEach(a => pdfReceiptPage(doc, a));
    return doc.build();
}
function downloadReceiptPDF(appId) {
    const a = State.applications.find(x => x.id == appId); if (!a) return;
    downloadPdfBytes(`DormFlow_Receipt_RCP-${a.id}.pdf`, receiptsPdfBytes([a]));
    showToast('Receipt PDF downloaded', 'success');
}
function printReceipt(appId) {
    const a = State.applications.find(x => x.id == appId); if (!a) return;
    printPdfBytes(receiptsPdfBytes([a]));
}
function exportReceiptsPDF() {
    const list = receiptList().list;                    // exactly what the filters currently show
    if (!list.length) { showToast('No receipts match the filters', 'warning'); return; }
    downloadPdfBytes(`DormFlow_Receipts_${todayISO()}.pdf`, receiptsPdfBytes(list));
    showToast(`${list.length} receipt${list.length === 1 ? '' : 's'} saved as one PDF`, 'success');
}
function printReceipts() {
    const list = receiptList().list;
    if (!list.length) { showToast('No receipts match the filters', 'warning'); return; }
    printPdfBytes(receiptsPdfBytes(list));
}

function debounce(fn, wait = CONFIG.SEARCH_DEBOUNCE) {
    let t;
    return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), wait); };
}

/* ---- Room price categories + budget filter (shared by landing, tenant catalog, admin table) ---- */
const ROOM_PRICE_TIERS = [
    { key: 'budget',  label: 'Budget-Friendly',     short: 'Budget',  range: '₱0–₱2,999',      color: 'green',
      desc: 'Affordable rooms for students with limited budgets.' },
    { key: 'mid',     label: 'Mid-Range',           short: 'Mid',     range: '₱3,000–₱5,999',  color: 'orange',
      desc: 'Comfortable rooms with standard student amenities.' },
    { key: 'premium', label: 'Expensive / Premium', short: 'Premium', range: '₱6,000 and above', color: 'purple',
      desc: 'Higher-end rooms for tenants who want more space and comfort.' },
];
function roomTier(price) {
    const n = Number(price) || 0;
    return n < 3000 ? ROOM_PRICE_TIERS[0] : (n < 6000 ? ROOM_PRICE_TIERS[1] : ROOM_PRICE_TIERS[2]);
}
function roomTierBadge(price) {
    const t = roomTier(price);
    return `<span class="price-tier tier-${t.color}" title="${escapeHtml(t.range)}">${escapeHtml(t.label)}</span>`;
}
/** Category + optional min/max budget. Empty or invalid min/max means "no limit". */
function roomPriceMatch(room, prefix) {
    const f = readRoomPriceFilter(prefix);
    const price = Number(room.price) || 0;
    if (f.tier !== 'all' && roomTier(price).key !== f.tier) return false;
    if (f.min !== null && price < f.min) return false;
    if (f.max !== null && price > f.max) return false;
    return true;
}
function readRoomPriceFilter(prefix) {
    const num = (id) => {
        const v = ($(id)?.value ?? '').toString().trim();
        if (v === '') return null;
        const n = Number(v);
        return Number.isFinite(n) && n >= 0 ? n : null;
    };
    return { tier: $(prefix + 'Tier')?.value || 'all', min: num(prefix + 'Min'), max: num(prefix + 'Max') };
}
const ROOM_PRICE_RENDERERS = {
    landing: () => renderLanding(),
    appRoom: () => renderAppRoomCatalog(),
    adminRoom: () => renderAdminRoomsTable(),
};
const debouncedRoomPrice = {};
function roomPriceChanged(prefix) {
    (debouncedRoomPrice[prefix] = debouncedRoomPrice[prefix] || debounce(() => ROOM_PRICE_RENDERERS[prefix]()))();
}
function setRoomPriceTier(prefix, key) {
    const sel = $(prefix + 'Tier');
    if (sel) sel.value = key;
    syncRoomPriceChips(prefix);
    ROOM_PRICE_RENDERERS[prefix]();
}
function resetRoomPriceFilter(prefix) {
    ['Tier', 'Min', 'Max'].forEach(s => { const el = $(prefix + s); if (el) el.value = s === 'Tier' ? 'all' : ''; });
    syncRoomPriceChips(prefix);
    ROOM_PRICE_RENDERERS[prefix]();
}
function syncRoomPriceChips(prefix) {
    const cur = $(prefix + 'Tier')?.value || 'all';
    document.querySelectorAll(`#${prefix}PriceFilter .tier-chip`).forEach(c => {
        c.classList.toggle('active', c.dataset.tier === cur);
        c.setAttribute('aria-pressed', c.dataset.tier === cur ? 'true' : 'false');
    });
}
/** Builds the filter bar once per container; later renders leave it alone so typing keeps focus. */
function ensureRoomPriceFilter(prefix) {
    const box = $(prefix + 'PriceFilter');
    if (!box || box.dataset.ready) return;
    box.dataset.ready = '1';
    const chips = [{ key: 'all', label: 'All prices', range: '', color: 'all' }].concat(ROOM_PRICE_TIERS).map(t => `
        <button type="button" class="tier-chip tier-${t.color}${t.key === 'all' ? ' active' : ''}" data-tier="${t.key}"
                aria-pressed="${t.key === 'all'}" onclick="setRoomPriceTier('${prefix}','${t.key}')"
                ${t.desc ? `title="${escapeHtml(t.desc)}"` : ''}>
            <span class="tier-chip-name">${escapeHtml(t.label)}</span>
            ${t.range ? `<span class="tier-chip-range">${escapeHtml(t.range)}</span>` : ''}
        </button>`).join('');
    box.innerHTML = `
        <input type="hidden" id="${prefix}Tier" value="all">
        <div class="tier-chips" role="group" aria-label="Recommended room price categories">${chips}</div>
        <div class="budget-range">
            <span class="budget-label">My budget (₱ / month)</span>
            <input type="number" id="${prefix}Min" min="0" step="100" inputmode="numeric" placeholder="Min" oninput="roomPriceChanged('${prefix}')" aria-label="Minimum monthly price">
            <span class="budget-dash">–</span>
            <input type="number" id="${prefix}Max" min="0" step="100" inputmode="numeric" placeholder="Max" oninput="roomPriceChanged('${prefix}')" aria-label="Maximum monthly price">
            <button type="button" class="glass-btn budget-reset" onclick="resetRoomPriceFilter('${prefix}')"><span>Reset</span></button>
        </div>`;
}

const debouncedRenderLanding = debounce(() => renderLanding());
const debouncedRenderAppRoomCatalog = debounce(() => renderAppRoomCatalog());
const debouncedDashboard = debounce(() => renderDashboardCategories());
const debouncedRenderApplications = debounce(() => renderApplications());
const debouncedRenderBills = debounce(() => renderBills());
const debouncedRenderRepairs = debounce(() => renderRepairs());
const debouncedRenderHistory = debounce(() => renderHistory());
const debouncedRenderAudit = debounce(() => renderAudit());

function isAdminLike() {
    return ['superadmin', 'system_admin', 'dorm_admin'].includes(State.currentUser?.role);
}

// Keep these frontend helpers aligned with the server's role checks.
// The backend remains authoritative; these helpers only control the UI.
function canManageRooms() {
    return ['system_admin', 'superadmin'].includes(State.currentUser?.role);
}

function canApproveApplications() {
    return ['dorm_admin', 'superadmin'].includes(State.currentUser?.role);
}

function isStaffRole() {
    return ['superadmin', 'system_admin', 'dorm_admin', 'repairman'].includes(State.currentUser?.role);
}

/* ---- Toast / Dynamic Island ---- */
function showToast(msg, type = 'success', title = null, linkTo = null) {
    const island = $('dynamicIsland');
    if (!island) return;

    const icons = { success: 'circle-check', danger: 'circle-xmark', warning: 'triangle-exclamation', info: 'circle-info', purple: 'bell' };
    const titles = { success: 'Success', danger: 'Error', warning: 'Warning', info: 'Info', purple: 'Notification' };

    island.className = 'dynamic-island ' + type;
    island.innerHTML = `
        <div class="island-content">
            <div class="island-icon">
                <svg class="icon" style="width:15px;height:15px;"><use href="#i-${icons[type] || 'circle-info'}"></use></svg>
            </div>
            <div class="island-text">
                <div class="island-title">${escapeHtml(title || titles[type] || 'Notification')}</div>
                <div class="island-subtitle">${escapeHtml(msg)}</div>
            </div>
            ${linkTo ? `<button class="island-action" onclick="islandAction('${linkTo}')">View</button>` : ''}
        </div>`;
    // "See more" link goes under the message; it only appears when the text is cut off.
    const textBox = island.querySelector('.island-text');
    if (textBox) textBox.insertAdjacentHTML('beforeend', '<button type="button" class="island-more" onclick="toggleIslandMore()">See more</button>');

    requestAnimationFrame(() => island.classList.add('show'));
    setTimeout(() => {
        const sub = island.querySelector('.island-subtitle');
        if (sub && sub.scrollWidth > sub.clientWidth + 1) island.classList.add('truncated');
    }, 120);

    armIslandTimer(type === 'danger' ? Math.max(CONFIG.ISLAND_DURATION, 9000) : CONFIG.ISLAND_DURATION);
}

function armIslandTimer(ms) {
    const island = $('dynamicIsland');
    if (!island) return;
    clearTimeout(State._islandTimer);
    State._islandTimer = setTimeout(() => {
        island.classList.remove('show', 'expanded', 'truncated');
        setTimeout(() => {
            if (!island.classList.contains('show')) island.innerHTML = '';
        }, 500);
    }, ms);
}

/* Show the whole message; the pop-up then stays for another full 10 seconds. */
function toggleIslandMore() {
    const island = $('dynamicIsland');
    if (!island) return;
    const open = island.classList.toggle('expanded');
    const btn = island.querySelector('.island-more');
    if (btn) btn.textContent = open ? 'See less' : 'See more';
    armIslandTimer(CONFIG.ISLAND_DURATION);
}

// Hovering the pop-up pauses the countdown so it can be read; leaving restarts a short one.
(function bindIslandHover() {
    const island = document.getElementById('dynamicIsland');
    if (!island) return;
    island.addEventListener('mouseenter', () => clearTimeout(State._islandTimer));
    island.addEventListener('mouseleave', () => { if (island.classList.contains('show')) armIslandTimer(4000); });
})();

function islandAction(tab) {
    const island = $('dynamicIsland');
    if (island) island.classList.remove('show');
    if (tab) switchTab(tab);
}

function showNotificationIsland(notif) {
    const typeMap = {
        due_soon: 'warning', due_today: 'warning', overdue: 'danger',
        auto_deposit: 'purple', payment: 'success', approval: 'success',
        rejected: 'danger', system: 'info'
    };
    showToast(notif.message, typeMap[notif.type] || 'info', notif.title, notif.link_to);
}

function setBtnLoading(btn, loading, loadingText = 'Please wait...') {
    if (!btn) return;
    if (loading) {
        if (!btn.dataset.originalText) btn.dataset.originalText = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = `<svg class="icon" style="width:14px;height:14px;"><use href="#i-circle-notch"></use></svg> <span>${escapeHtml(loadingText)}</span>`;
        const svg = btn.querySelector('svg');
        if (svg) svg.style.animation = 'spin 0.8s linear infinite';
    } else {
        btn.disabled = false;
        if (btn.dataset.originalText) {
            btn.innerHTML = btn.dataset.originalText;
            delete btn.dataset.originalText;
        }
    }
}

const styleSheet = document.createElement('style');
styleSheet.textContent = '@keyframes spin { to { transform: rotate(360deg); } }';
document.head.appendChild(styleSheet);

function updateSupportBadge(count) {
    const badge = $('supportBadge');
    if (!badge) return;
    if (count > 0) { badge.textContent = count > 99 ? '99+' : count; badge.style.display = 'inline-block'; }
    else badge.style.display = 'none';
}
function updatePaymentBadge(count) {
    const badge = $('paymentBadge');
    if (!badge) return;
    if (count > 0) { badge.textContent = count > 99 ? '99+' : count; badge.style.display = 'inline-block'; }
    else badge.style.display = 'none';
}
function updateApprovalBadge(count) {
    const badge = $('approvalBadge');
    if (!badge) return;
    if (count > 0) { badge.textContent = count > 99 ? '99+' : count; badge.style.display = 'inline-block'; }
    else badge.style.display = 'none';
}
function updateAppBadge(count) {
    const badge = $('appBadge');
    if (!badge) return;
    if (count > 0) { badge.textContent = count > 99 ? '99+' : count; badge.style.display = 'inline-block'; }
    else badge.style.display = 'none';
}
function updateRepairsBadge(count) {
    const badge = $('repairsBadge');
    if (!badge) return;
    if (count > 0) { badge.textContent = count > 99 ? '99+' : count; badge.style.display = 'inline-block'; }
    else badge.style.display = 'none';
}

function setSyncStatus(status, time = null) {
    const ind = $('syncIndicator');
    const txt = $('syncText');
    const tm = $('syncTime');
    if (!ind || !txt) return;

    ind.classList.remove('error', 'syncing');
    if (status === 'error') {
        ind.classList.add('error');
        // "Disconnected" only for real network problems; otherwise show that the server answered with an error.
        txt.textContent = (time && time.network === false) ? 'Server error' : 'Disconnected';
        ind.title = (time && time.message) ? time.message : '';
        if (tm) tm.textContent = '';
        time = null;
    } else if (status === 'syncing') {
        ind.classList.add('syncing');
        txt.textContent = 'Refreshing...';
        if (tm) tm.textContent = '';
    } else {
        txt.textContent = 'Up to date';
        if (tm) tm.textContent = time || new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
}

function resizeImage(file) {
    return new Promise((resolve, reject) => {
        if (!file) { reject(new Error('No file selected')); return; }
        if (!file.type.startsWith('image/')) { reject(new Error('Please select an image file')); return; }
        if (file.size > CONFIG.MAX_IMAGE_SIZE) { reject(new Error('Image too large (max 5MB)')); return; }

        const reader = new FileReader();
        reader.onload = (e) => {
            const img = new Image();
            img.onload = () => {
                const canvas = document.createElement('canvas');
                let { width, height } = img;
                const max = CONFIG.IMAGE_MAX_DIM;
                if (width > max || height > max) {
                    if (width > height) { height = Math.round((height * max) / width); width = max; }
                    else { width = Math.round((width * max) / height); height = max; }
                }
                canvas.width = width;
                canvas.height = height;
                const ctx = canvas.getContext('2d');
                ctx.fillStyle = '#1a243a';
                ctx.fillRect(0, 0, width, height);
                ctx.drawImage(img, 0, 0, width, height);
                resolve(canvas.toDataURL('image/jpeg', CONFIG.IMAGE_QUALITY));
            };
            img.onerror = () => reject(new Error('Invalid image file'));
            img.src = e.target.result;
        };
        reader.onerror = () => reject(new Error('Failed to read file'));
        reader.readAsDataURL(file);
    });
}

function downloadCSV(filename, headers, rows) {
    const escapeCSV = (v) => {
        const s = String(v == null ? '' : v);
        if (s.includes(',') || s.includes('"') || s.includes('\n')) return `"${s.replace(/"/g, '""')}"`;
        return s;
    };
    const csv = [headers.map(escapeCSV).join(','), ...rows.map(r => r.map(escapeCSV).join(','))].join('\n');
    const blob = new Blob(['\ufeff' + csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url; a.download = filename;
    document.body.appendChild(a); a.click();
    setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(url); }, 100);
}

function scrollToSection(id) {
    const el = $(id);
    if (!el || el.style.display === 'none') { showToast('This section is not available yet', 'warning'); return; }
    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function emptyState(icon, title, hint = '', actionHTML = '') {
    return `<div class="empty-state">
        <svg class="icon"><use href="#i-${icon}"></use></svg>
        <div class="empty-title">${escapeHtml(title)}</div>
        ${hint ? `<div class="empty-hint">${escapeHtml(hint)}</div>` : ''}
        ${actionHTML ? `<div class="empty-action">${actionHTML}</div>` : ''}
    </div>`;
}

/* ---- API Layer: PHP session cookie is the authentication credential ---- */
function handleSessionSwitched() {
    if (State._sessionSwitched) return;
    State._sessionSwitched = true;
    showToast('Another account signed in from this browser, so this tab is out of date. Reloading...', 'warning', 'Session Changed');
    setTimeout(() => location.reload(), 2000);
}

async function apiOnce(action, data, method) {
    const _parts = String(action).split('&');
    const url = `${API}?action=${encodeURIComponent(_parts[0])}` + (_parts.length > 1 ? '&' + _parts.slice(1).join('&') : '');
    const opts = {
        method,
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        cache: 'no-store'
    };
    // Deliberately do not send X-User-Id. PHP resolves identity from this tab's session token.
    try {
        const tok = sessionStorage.getItem('dormflow_token');
        if (tok) opts.headers['X-Session-Token'] = tok;
    } catch (e) { /* storage unavailable */ }
    if (!State.csrf) { try { State.csrf = sessionStorage.getItem('dormflow_csrf'); } catch (e) { /* storage unavailable */ } }
    if (State.csrf) opts.headers['X-CSRF-Token'] = State.csrf;
    if (data && method === 'POST') opts.body = JSON.stringify(data);

    const controller = new AbortController();
    const timeoutId = setTimeout(() => controller.abort(), CONFIG.REQUEST_TIMEOUT);
    opts.signal = controller.signal;

    try {
        const res = await fetch(url, opts);
        clearTimeout(timeoutId);
        const text = await res.text();
        let json;
        try { json = JSON.parse(text); }
        catch (e) {
            console.error('Invalid JSON:', text.slice(0, 200));
            // Show the first line of what PHP really printed (e.g. a missing file) so the cause is visible.
            const hint = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 140);
            return { success: false, error: 'Invalid server response' + (hint ? ' — ' + hint : ' (empty reply; check php/ files and the PHP error log)'), _parseError: true };
        }
        // Keep this tab's own session token (so other tabs/accounts never interfere).
        try {
            if (action === 'auth_login' && json && json.success && json.session_token) {
                sessionStorage.setItem('dormflow_token', json.session_token);
            } else if (action === 'auth_logout' || (res.status === 401 && action !== 'auth_login')) {
                sessionStorage.removeItem('dormflow_token');
                sessionStorage.removeItem('dormflow_csrf');
                State.csrf = null;
            }
            if ((action === 'auth_login' || action === 'auth_me') && json && json.success && json.csrf_token) {
                State.csrf = json.csrf_token;
                sessionStorage.setItem('dormflow_csrf', json.csrf_token);
            }
        } catch (e) { /* storage unavailable */ }
        // Safety net: if the server ever answers for a different account than this screen shows, If another tab logged
        // reload instead of silently acting as the wrong user.
        if (json && typeof json._uid === 'number' && State.currentUser
            && Number(State.currentUser.id) !== json._uid
            && action !== 'auth_login' && action !== 'auth_logout') {
            handleSessionSwitched();
            return { success: false, error: 'Your session changed to another account.', _sessionSwitched: true };
        }
        // The server refuses everything except changing the password while a temporary one is active.
        if (json && json.must_change_password === true && json.success === false && action !== 'auth_login' && State.currentUser) {
            openFirstLogin('');
        }
        return json;
    } catch (e) {
        clearTimeout(timeoutId);
        if (e.name === 'AbortError') return { success: false, error: 'Request timed out', _networkError: true };
        return { success: false, error: 'Network error', _networkError: true };
    }
}

async function api(action, data = null, method = 'GET') {
    const maxRetries = method === 'GET' ? CONFIG.RETRY_ATTEMPTS : 0;
    let lastErr = null;
    for (let i = 0; i <= maxRetries; i++) {
        const r = await apiOnce(action, data, method);
        if (r.success !== false || (!r._networkError && !r._parseError)) return r;
        lastErr = r;
        if (i < maxRetries) await new Promise(res => setTimeout(res, CONFIG.RETRY_DELAY * (i + 1)));
    }
    return lastErr || { success: false };
}

// Destructive actions request a session-bound CSRF token immediately before submission.
async function getCsrfToken() {
    if (State.csrf) return State.csrf;
    const result = await api('csrf_token');
    if (!result || !result.success || !result.token) {
        throw new Error('Could not obtain a security token. Refresh the page and try again.');
    }
    State.csrf = result.token;
    try { sessionStorage.setItem('dormflow_csrf', result.token); } catch (e) { /* storage unavailable */ }
    return result.token;
}

/* ---- Theme ---- */
function toggleTheme() {
    const root = document.documentElement;
    const cur = root.getAttribute('data-theme');
    const next = cur === 'dark' ? 'light' : 'dark';
    // Fade every surface between themes instead of snapping (see .theme-anim in style.css)
    root.classList.add('theme-anim');
    clearTimeout(toggleTheme._t);
    toggleTheme._t = setTimeout(() => root.classList.remove('theme-anim'), 450);
    root.setAttribute('data-theme', next);
    localStorage.setItem('df_theme', next);
    updateThemeIcons();
    updateThemeColorMeta();
}

/* Keep the browser/status-bar colour in sync with the blue theme */
function updateThemeColorMeta() {
    const meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', document.documentElement.getAttribute('data-theme') === 'light' ? '#E2E8C8' : '#061532');
}

function updateThemeIcons() {
    const cur = document.documentElement.getAttribute('data-theme');
    document.querySelectorAll('.theme-icon').forEach(el => {
        const newIcon = cur === 'dark' ? '#i-sun' : '#i-moon';
        if (el.tagName === 'use') el.setAttribute('href', newIcon);
        else if (el.querySelector('use')) el.querySelector('use').setAttribute('href', newIcon);
    });
}

(function initTheme() {
    document.documentElement.setAttribute('data-theme', localStorage.getItem('df_theme') || 'dark');
    updateThemeColorMeta();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', updateThemeIcons);
    else updateThemeIcons();
})();

/* ---- Mobile Nav ---- */
function toggleMobileNav() {
    const sb = $('sidebar');
    if (!sb) return;
    sb.classList.toggle('expanded');
    const iconUse = $('mobileNavToggle')?.querySelector('use');
    if (iconUse) iconUse.setAttribute('href', sb.classList.contains('expanded') ? '#i-xmark' : '#i-bars');
}

function closeMobileNav() {
    const sb = $('sidebar');
    if (sb && sb.classList.contains('expanded')) {
        sb.classList.remove('expanded');
        const iconUse = $('mobileNavToggle')?.querySelector('use');
        if (iconUse) iconUse.setAttribute('href', '#i-bars');
    }
}

/* ---- Landing ---- */
async function loadLanding() {
    const r = await api('landing_get');
    if (r.success) State.landing = r.landing || {};
}

/* Landing page helpers: highlight the last words of the hero title and drive the nav/back-to-top. */
function setLandingHeroTitle(el, text) {
    const words = String(text).trim().split(/\s+/);
    const tail = words.length > 3 ? words.splice(-2).join(' ') : '';
    el.innerHTML = escapeHtml(words.join(' ')) + (tail ? ` <em>${escapeHtml(tail)}</em>` : '');
}

function lpCloseDrawer() { const c = $('lpNavToggle'); if (c) c.checked = false; }
function lpGo(id) { lpCloseDrawer(); scrollToSection(id); }
function lpTop() { lpCloseDrawer(); window.scrollTo({ top: 0, behavior: 'smooth' }); }

function initLandingScrollFX() {
    const nav = $('lpNav');
    const top = $('lpBackTop');
    const onScroll = () => {
        const y = window.scrollY || document.documentElement.scrollTop || 0;
        if (nav) nav.classList.toggle('scrolled', y > 8);
        if (top) top.classList.toggle('show', y > 600);
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
}

async function renderLanding() {
    if (!State.landing.hero_title) await loadLanding();

    const t = $('landingHeroTitle');
    const s = $('landingHeroSub');
    if (t) setLandingHeroTitle(t, State.landing.hero_title || 'Student Housing & Maintenance Portal');
    if (s) s.textContent = State.landing.hero_sub || '';

    const aboutSection = $('aboutUsSection');
    const aboutContent = $('aboutUsContent');
    if (aboutSection && aboutContent) {
        aboutContent.textContent = State.landing.about_us && State.landing.about_us.trim()
            ? State.landing.about_us
            : 'DormFlow unifies room assignments, utility billing, maintenance requests, and payment tracking into a single, beautifully simple platform.';
        aboutSection.style.display = 'block';
    }

    const contactSection = $('contactSection');
    if (contactSection) {
        let hasAnyContact = false;
        const setContact = (cardId, valueId, value, isLink = false, prefix = '') => {
            const card = $(cardId);
            const valEl = $(valueId);
            if (!card || !valEl) return;
            if (value && String(value).trim()) {
                if (isLink) {
                    valEl.href = prefix + value;
                    if (!valEl.textContent.trim() || valEl.textContent === 'Visit Page' || valEl.textContent === 'Visit Profile') {
                        valEl.textContent = value.replace(/^https?:\/\//, '');
                    }
                } else valEl.textContent = value;
                card.style.display = 'flex';
                hasAnyContact = true;
            } else card.style.display = 'none';
        };
        setContact('contactEmailCard', 'contactEmailValue', State.landing.contact_email, true, 'mailto:');
        setContact('contactPhoneCard', 'contactPhoneValue', State.landing.contact_phone, true, 'tel:');
        setContact('contactAddressCard', 'contactAddressValue', State.landing.contact_address);
        setContact('contactHoursCard', 'contactHoursValue', State.landing.contact_hours);
        setContact('contactFacebookCard', 'contactFacebookValue', State.landing.contact_facebook, true);
        setContact('contactInstagramCard', 'contactInstagramValue', State.landing.contact_instagram, true);
        contactSection.style.display = hasAnyContact ? 'block' : 'none';
    }

    const fy = $('footerYear');
    if (fy) fy.textContent = new Date().getFullYear();

    const r = await api('rooms_list');
    State.rooms = r.rooms || [];
    State._cache.rooms = {};
    State.rooms.forEach(rm => State._cache.rooms[rm.id] = rm);

    const totalRooms = State.rooms.length;
    const totalBeds = State.rooms.reduce((sum, r) => sum + Number(r.capacity), 0);
    if ($('heroStatRooms')) $('heroStatRooms').textContent = totalRooms;
    if ($('heroStatBeds')) $('heroStatBeds').textContent = totalBeds;

    const grid = $('landingRoomCatalogGrid');
    if (!grid) return;

    ensureRoomPriceFilter('landing');
    const search = ($('landingSearch')?.value || '').toLowerCase().trim();
    const filter = mselGet('landingFilter'), lay = mselGet('landingLayout'), lbd = mselGet('landingBeds'), ltk = mselGet('landingTaken');

    const filtered = State.rooms.filter(rm => {
        const m = !search || rm.type.toLowerCase().includes(search) || rm.id.toLowerCase().includes(search);
        const avail = rm.capacity - rm.occupied;
        const f = !filter.length || filter.includes(rm.status === 'maintenance' ? 'maintenance' : (avail > 0 ? 'available' : 'full'));
        return m && f && roomLayoutMatch(rm, lay) && roomBedsMatch(rm, lbd, ltk) && roomPriceMatch(rm, 'landing');
    });

    if (!filtered.length) {
        grid.innerHTML = emptyState('magnifying-glass', 'No rooms found', 'Try adjusting your search, price range or filter.');
        return;
    }

    const frag = document.createDocumentFragment();
    filtered.forEach((rm, idx) => {
        const avail = rm.capacity - rm.occupied;
        const isM = rm.status === 'maintenance';
        const card = document.createElement('div');
        card.className = 'catalog-card';
        card.style.animationDelay = Math.min(idx * 50, 400) + 'ms';
        card.onclick = () => openRoomDetail(rm.id);
        card.innerHTML = `
            ${rm.image
                ? `<img src="${escapeHtml(rm.image)}" class="catalog-card-img" loading="lazy" alt="${escapeHtml(rm.type)}">`
                : `<div class="catalog-card-img" style="display:flex;align-items:center;justify-content:center;color:var(--text-muted);flex-direction:column;gap:6px;">
                     <svg class="icon" style="width:32px;height:32px;opacity:0.4;"><use href="#i-image"></use></svg>
                     <span style="font-size:11px;">No image</span>
                   </div>`}
            <div class="catalog-card-body">
                <div>
                    <span class="badge ${isM ? 'badge-warning' : (avail > 0 ? 'badge-approved' : 'badge-danger')}" style="float:right;">
                        ${isM ? 'MAINTENANCE' : (avail > 0 ? avail + ' Bed' + (avail > 1 ? 's' : '') : 'FULL')}
                    </span>
                    <h3>${escapeHtml(rm.type)}</h3>
                    <p style="font-size:12px;color:var(--text-secondary);margin:6px 0 10px;">
                        Room #${escapeHtml(rm.id)} • ${rm.capacity} Beds • ${rm.occupied} occupied • ${roomLayoutChip(rm)}
                    </p>
                    <div class="price">${peso(rm.price)} <span style="font-size:12px;color:var(--text-muted);font-weight:500;">/ month</span></div>
                    <div style="margin-top:6px;">${roomTierBadge(rm.price)}</div>
                    <div style="font-size:11px;color:var(--warning);font-weight:600;margin-top:6px;">
                        Deposit: ${peso(rm.deposit || (rm.price * 2))}
                    </div>
                </div>
                <button class="glass-btn" style="width:100%;justify-content:center;">
                    <svg class="icon"><use href="#i-eye"></use></svg> <span>View & Pick Bed</span>
                </button>
            </div>`;
        frag.appendChild(card);
    });
    grid.innerHTML = '';
    grid.appendChild(frag);
}

/* ---- Auth ---- */
function showLandingPage() {
    renderLanding();
    $('landingModule').style.display = 'block';
    $('authModule').style.display = 'none';
    $('appLayout').style.display = 'none';
}

/* ---- Dorm rules pop-up: read to the bottom -> tick the box -> create the account ---- */
function resetRulesGate() {
    State.rulesAccepted = false;
    closeRulesModal();
}

function openRulesModal() {
    const box = $('rulesScroll');
    const cb = $('regAgreeRules');
    cb.checked = false;
    cb.disabled = true;
    $('rulesAgreeRow').classList.add('agree-locked');
    $('rulesConfirmBtn').disabled = true;
    $('rulesScrollHint').textContent = 'Scroll all the way to the bottom to unlock the agreement box.';
    $('rulesProgressFill').style.width = '0%';
    $('rulesProgressFill').parentElement.classList.remove('done');
    $('rulesModal').classList.add('open');
    box.scrollTop = 0;
    setTimeout(onRulesScroll, 50);   // handles a screen tall enough to show everything at once
}

function closeRulesModal() {
    const m = $('rulesModal');
    if (m) m.classList.remove('open');
}

function onRulesScroll() {
    const box = $('rulesScroll');
    if (!box || !$('rulesModal').classList.contains('open')) return;
    const max = box.scrollHeight - box.clientHeight;
    const pct = max <= 0 ? 100 : Math.min(100, Math.round((box.scrollTop / max) * 100));
    $('rulesProgressFill').style.width = pct + '%';
    if (max <= 0 || box.scrollTop >= max - 4) {
        // Reached the bottom: unlock the checkbox (stays unlocked once reached).
        const cb = $('regAgreeRules');
        if (cb.disabled) {
            cb.disabled = false;
            $('rulesAgreeRow').classList.remove('agree-locked');
            $('rulesProgressFill').parentElement.classList.add('done');
            $('rulesScrollHint').textContent = 'Thanks for reading. Tick the box to continue.';
        }
    }
}

function onRulesAgreeChange() {
    $('rulesConfirmBtn').disabled = !$('regAgreeRules').checked;
}

function confirmRulesAndContinue() {
    if ($('regAgreeRules').disabled || !$('regAgreeRules').checked) return;   // safety net
    State.rulesAccepted = true;
    closeRulesModal();
    finishFirstLogin();
}

/* ---- Login: ONE shared form (System ID + password). The role is never chosen here; the server reads it from the database. ---- */
const SYSTEM_ID_RE = /^(TENT|REPAIR|DORMADM|SYSTEMADM|SUPERADMIN)-\d{5,9}$/;

function applyLoginMode() {
    resetRulesGate();
    const u = $('authUsername');
    u.value = '';
    $('authPassword').value = '';
    $('authPassword').type = 'password';
    const fr = $('forgotRow');
    if (fr) fr.style.display = '';
}

/* There is no registration screen any more; any old call just opens the login form. */
function openAuthModule() {
    $('landingModule').style.display = 'none';
    $('authModule').style.display = 'flex';
    applyLoginMode();
}

const SPECIALTY_LABELS = { electrical: 'Electrical', plumbing: 'Plumbing', air_conditioning: 'Air Conditioning', carpentry: 'Carpentry', other: 'Other' };
const specialtyLabel = (s) => SPECIALTY_LABELS[s] || '';
/* "Repairman (Plumbing)" for repairmen; plain role label for everyone else. */
const roleWithSpecialty = (role, specialty) => (role === 'repairman' && specialtyLabel(specialty)) ? `${roleLabel(role)} (${specialtyLabel(specialty)})` : roleLabel(role);

function validateName(name) {
    const trimmed = name.trim();
    if (trimmed.length < 2) return 'Name must be at least 2 characters.';
    if (trimmed.length > 120) return 'Name is too long (max 120 characters).';
    if (!/^[A-Za-zÀ-ÿñÑ ]+$/.test(trimmed)) return 'Name can only contain letters and spaces.';
    if (/\s{2,}/.test(trimmed)) return 'Name cannot contain consecutive spaces.';
    return null;
}

function togglePasswordVisibility(inputId, btn) {
    const input = $(inputId);
    if (!input) return;
    const isPassword = input.type === 'password';
    input.type = isPassword ? 'text' : 'password';
    const use = btn.querySelector('use');
    if (use) use.setAttribute('href', isPassword ? '#i-eye-slash' : '#i-eye');
}

async function handleAuthSubmit(e) {
    e.preventDefault();
    const btn = $('authSubmitBtn');
    const id = $('authUsername').value.trim().toUpperCase();
    const password = $('authPassword').value;

    if (!id) { showToast('Please enter your System ID.', 'danger', 'Missing ID'); return; }
    if (/^\d+$/.test(id)) {
        showToast('Numeric IDs are no longer accepted. Use your System ID, e.g. TENT-00001.', 'danger', 'Invalid System ID');
        return;
    }
    if (!SYSTEM_ID_RE.test(id)) {
        showToast('Enter your System ID in the form TENT-00001.', 'danger', 'Invalid System ID');
        return;
    }
    if (!password) { showToast('Please enter your password.', 'danger', 'Missing Password'); return; }

    setBtnLoading(btn, true, 'Signing in...');
    try {
        // No role is sent: the server decides it from the account.
        const r = await api('auth_login', { id, password }, 'POST');
        if (!r.success) {
            if (r.status === 'pending_approval') {
                const approver = r.approver_label || roleLabel(r.approver_role);
                showToast(
                    `Your account is awaiting approval from ${approver}. You can sign in after it is approved.`,
                    'warning',
                    'Account Pending'
                );
            } else if (r.error && r.error.toLowerCase().includes('disabled')) {
                showToast(r.error, 'danger', 'Account Disabled');
            } else {
                showToast(r.error || 'Login failed', 'danger', 'Sign In Failed');
            }
            return;
        }
        State.currentUser = r.user;
        $('authPassword').value = '';
        if (r.user && r.user.must_change_password) { openFirstLogin(password); return; }
        enterDashboard();
    } finally {
        setBtnLoading(btn, false);
    }
}

/* ---- Password strength meter (advisory; the server only enforces the minimum length) ---- */
function scorePassword(pw) {
    pw = String(pw || '');
    if (!pw) return { level: '', label: '', hint: 'Minimum 8 characters.' };
    const hasLower = /[a-z]/.test(pw), hasUpper = /[A-Z]/.test(pw);
    const hasDigit = /[0-9]/.test(pw), hasSymbol = /[^A-Za-z0-9]/.test(pw);
    const variety = [hasLower, hasUpper, hasDigit, hasSymbol].filter(Boolean).length;
    if (pw.length < PWD_STRENGTH_CONFIG.minLength) {
        return { level: 'weak', label: 'Weak', hint: `Too short: use at least ${PWD_STRENGTH_CONFIG.minLength} characters.` };
    }
    if (/^(.)\1+$/.test(pw)) return { level: 'weak', label: 'Weak', hint: 'Avoid repeating a single character.' };
    const points = variety + (pw.length >= PWD_STRENGTH_CONFIG.weakMax ? 1 : 0) + (pw.length >= PWD_STRENGTH_CONFIG.fairMax ? 1 : 0);
    const tips = [];
    if (!hasUpper || !hasLower) tips.push('mix upper and lowercase');
    if (!hasDigit) tips.push('add a number');
    if (!hasSymbol) tips.push('add a symbol');
    if (pw.length < PWD_STRENGTH_CONFIG.weakMax) tips.push('make it longer');
    if (points <= 2) return { level: 'weak', label: 'Weak', hint: 'Try to ' + tips.slice(0, 2).join(' and ') + '.' };
    if (points <= 4) return { level: 'fair', label: 'Fair', hint: tips.length ? 'Stronger if you ' + tips.slice(0, 2).join(' and ') + '.' : 'Good. A longer password is even better.' };
    return { level: 'strong', label: 'Strong', hint: 'Strong password.' };
}

function updatePasswordStrength(inputId, meterId) {
    const input = $(inputId), meter = $(meterId);
    if (!input || !meter) return;
    const r = scorePassword(input.value);
    const fill = meter.querySelector('.password-strength-fill');
    const label = meter.querySelector('.password-strength-label');
    fill.className = 'password-strength-fill' + (r.level ? ' ' + r.level : '');
    label.className = 'password-strength-label' + (r.level ? ' ' + r.level : '');
    label.textContent = r.label;
    meter.style.visibility = r.level ? 'visible' : 'hidden';
    const hint = $(meterId + 'Hint');
    if (hint) hint.textContent = r.hint;
}

/* ---- First sign-in: replace the temporary password, then agree to the dorm rules ---- */
function openFirstLogin(currentPassword) {
    // Already showing: a background request being refused must not wipe what the user is typing.
    if ($('firstLoginModal').classList.contains('open')) return;
    $('landingModule').style.display = 'none';
    $('appLayout').style.display = 'none';
    $('authModule').style.display = 'flex';
    $('flCurrent').value = currentPassword || '';
    // The temporary password was just typed on the sign-in form, so only ask for it again
    // if the page was reloaded mid-way and we no longer have it.
    $('flCurrentGroup').style.display = currentPassword ? 'none' : '';
    $('flNew').value = '';
    $('flNew2').value = '';
    // Start hidden every time: both boxes back to dots with the closed-eye icon.
    ['flNew', 'flNew2'].forEach(id => {
        $(id).type = 'password';
        const u = $(id).parentElement.querySelector('.password-toggle use'); if (u) u.setAttribute('href', '#i-eye');
    });
    updatePasswordStrength('flNew', 'flStrength');
    State.flDraft = null;
    $('firstLoginModal').classList.add('open');
    setTimeout(() => { ($('flCurrent').value ? $('flNew') : $('flCurrent')).focus(); }, 50);
}

function submitFirstLogin(btn) {
    const current = $('flCurrent').value;
    const next = $('flNew').value;
    const again = $('flNew2').value;
    if (!current) { showToast('Enter the temporary password you were given.', 'danger', 'Missing Password'); return; }
    if (next.length < 8) { showToast('The new password must be at least 8 characters.', 'danger', 'Weak Password'); return; }
    if (next !== again) { showToast('The two new passwords do not match.', 'danger', 'Passwords Differ'); return; }
    if (next === current) { showToast('Choose a password different from the temporary one.', 'danger', 'Same Password'); return; }
    State.flDraft = { current, next };
    State.rulesAccepted = false;
    openRulesModal();          // must scroll to the bottom and tick the box
}

async function finishFirstLogin() {
    const d = State.flDraft;
    if (!d) return;
    const btn = $('flBtn');
    setBtnLoading(btn, true, 'Saving...');
    try {
        const r = await api('auth_change_password', { current_password: d.current, new_password: d.next, accept_rules: 1 }, 'POST');
        if (!r.success) { showToast(r.error || 'Could not update the password', 'danger', 'Password Not Changed'); return; }
        State.flDraft = null;
        ['flCurrent', 'flNew', 'flNew2'].forEach(id => { $(id).value = ''; });
        updatePasswordStrength('flNew', 'flStrength');
        $('firstLoginModal').classList.remove('open');
        if (State.currentUser) State.currentUser.must_change_password = false;
        showToast('Your password was updated.', 'success', 'Welcome!');
        enterDashboard();
    } finally { setBtnLoading(btn, false); }
}

async function cancelFirstLogin() {
    $('firstLoginModal').classList.remove('open');
    State.flDraft = null;
    ['flCurrent', 'flNew', 'flNew2'].forEach(id => { $(id).value = ''; });
    await handleLogout();
}

/* ---- Administrator: sign-in slip shown after creating an account or resetting a password ---- */
const PW_MASK = '••••••••';

function showCredentials(o) {
    State._credSlip = o;
    State._credPassword = o.password || null;
    $('credTitle').textContent = o.title || 'Account Created!';
    $('modalCredName').textContent = o.name || '';
    $('modalCredCode').textContent = o.code;
    $('modalCredRole').textContent = o.role ? roleLabel(o.role) : '';
    const sb = $('modalCredStatus');
    if (o.status === 'approved') { sb.textContent = 'APPROVED & ACTIVE'; sb.className = 'badge badge-approved'; }
    else if (o.status) { sb.textContent = `PENDING ${(o.approverLabel || '').toUpperCase()} APPROVAL`.trim(); sb.className = 'badge badge-pending'; }
    else { sb.textContent = ''; }
    $('modalCredPassBlock').style.display = o.password ? '' : 'none';
    resetCredPassword();
    $('credentialsModal').classList.add('open');
}

function resetCredPassword() {
    const el = $('modalCredPass');
    if (el) { el.textContent = PW_MASK; el.dataset.shown = '0'; }
    const btn = $('credPassToggle');
    const use = btn && btn.querySelector('use');
    if (use) use.setAttribute('href', '#i-eye');
    if (btn) btn.setAttribute('aria-label', 'Show password');
}

/* The temporary password stays hidden until the administrator deliberately reveals it. */
function toggleCredPassword(btn) {
    const el = $('modalCredPass');
    if (!el) return;
    const show = el.dataset.shown !== '1' && !!State._credPassword;
    el.textContent = show ? State._credPassword : PW_MASK;
    el.dataset.shown = show ? '1' : '0';
    const use = btn.querySelector('use');
    if (use) use.setAttribute('href', show ? '#i-eye-slash' : '#i-eye');
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
}

function closeCredentialsModal() {
    $('credentialsModal').classList.remove('open');
    resetCredPassword();
    State._credPassword = null;   // do not keep the plaintext around
    State._credSlip = null;
}

function downloadCredentialsPDF() {
    const u = State._credSlip;
    if (!u) { showToast('No credentials to download.', 'danger'); return; }
    const rows = [['FULL NAME', u.name], ['SYSTEM ID', u.code]];
    if (u.role) rows.push(['ROLE', roleLabel(u.role)]);
    if (u.status) rows.push(['STATUS', u.status === 'approved' ? 'ACTIVE' : 'PENDING APPROVAL']);
    const groups = [{ title: 'Account', rows }];
    if (u.password) groups.push({ title: 'Temporary password', rows: [['PASSWORD', u.password, true]] });
    const bytes = pdfFormBytes({
        title: 'DormFlow Sign-in Slip', heading: 'Sign-in details', meta: 'Issued ' + nowStamp(), groups,
        notes: ['Sign in with your System ID. You will be asked to choose a new password the first time you sign in.', '', 'Hand this slip over privately, then destroy or delete it.']
    });
    pdfSave(`DormFlow_SignIn_${u.code}.pdf`, bytes, 'Sign-in slip downloaded');
}

/* ---- Administrator: Accounts panel ---- */
State.acct = State.acct || { page: 1, total: 0, pageSize: 25, creatable: [], loaded: false };

const ACCT_STATUS = {
    pending_approval: ['Pending approval', 'badge-pending'], approved: ['Active', 'badge-approved'],
    suspended: ['Suspended', 'badge-danger'], rejected: ['Rejected', 'badge-danger'],
    expired: ['Expired', 'badge-warning'], voided: ['Voided', 'badge-danger']
};

async function loadAccounts(resetPage) {
    if (!State.currentUser || !['dorm_admin', 'system_admin', 'superadmin'].includes(State.currentUser.role)) return;
    if (resetPage === true) State.acct.page = 1;
    const q = ($('acctSearch').value || '').trim();
    const role = mselGet('acctRoleFilter').join(',');
    const status = mselGet('acctStatusFilter').join(',');
    const qs = `accounts_list&q=${encodeURIComponent(q)}&role=${encodeURIComponent(role)}&status=${encodeURIComponent(status)}&page=${State.acct.page}`;
    const r = await api(qs);
    const body = $('acctTableBody');
    if (!r.success) { body.innerHTML = `<tr><td colspan="6">${emptyState('circle-xmark', r.error || 'Could not load accounts')}</td></tr>`; return; }

    State.acct.total = r.total; State.acct.pageSize = r.page_size; State.acct.creatable = r.creatable_roles || [];
    if (!State.acct.loaded) {
        mselSetOptions('acctRoleFilter', State.acct.creatable.map(x => [x, roleLabel(x)]));
        State.acct.loaded = true;
    }

    if (!r.accounts.length) {
        body.innerHTML = `<tr><td colspan="6">${emptyState('user-shield', 'No accounts match', 'Try a different search, or create a new account.')}</td></tr>`;
    } else {
        body.innerHTML = r.accounts.map(a => {
            const [label, cls] = ACCT_STATUS[a.status] || [a.status, 'badge-info'];
            const flags = [a.locked ? '<span class="badge badge-warning">Locked</span>' : '', a.must_change_password ? '<span class="badge badge-info">Temp password</span>' : ''].join(' ');
            const acts = [];
            if (a.can_approve) acts.push(`<button class="btn btn-success btn-sm" onclick="acctApprove(${a.id}, this)">Approve</button>`);
            if (a.can_unlock) acts.push(`<button class="glass-btn btn-sm" onclick="unlockAccountThenReload(${a.id}, this)">Unlock</button>`);
            if (a.can_reset) acts.push(`<button class="glass-btn btn-sm" onclick="acctResetPassword(${a.id}, this)">Reset password</button>`);
            acts.push(`<button class="glass-btn btn-sm" onclick="openAccountHistory(${a.id})">History</button>`);
            acts.push(`<button class="glass-btn btn-sm" onclick="openUserProfile(${a.id})">Profile</button>`);
            return `<tr>
                <td><b>${escapeHtml(a.code)}</b></td>
                <td>${escapeHtml(a.name)}</td>
                <td>${escapeHtml(roleWithSpecialty(a.role, a.specialty))}</td>
                <td><span class="badge ${cls}">${escapeHtml(label)}</span> ${flags}</td>
                <td>${escapeHtml(fmtDate(a.created_at))}${a.created_by ? `<br><small>by ${escapeHtml(a.created_by)}</small>` : '<br><small>setup / earlier</small>'}</td>
                <td><div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end;">${acts.join('')}</div></td>
            </tr>`;
        }).join('');
    }

    const pages = Math.max(1, Math.ceil(r.total / r.page_size));
    $('acctPager').innerHTML = `<small>${r.total} account${r.total === 1 ? '' : 's'}</small>
        <button class="glass-btn btn-sm" ${State.acct.page <= 1 ? 'disabled' : ''} onclick="acctPage(-1)">Prev</button>
        <small>Page ${State.acct.page} / ${pages}</small>
        <button class="glass-btn btn-sm" ${State.acct.page >= pages ? 'disabled' : ''} onclick="acctPage(1)">Next</button>`;
}
const debouncedAccounts = debounce(() => loadAccounts(true));
function acctPage(d) { State.acct.page = Math.max(1, State.acct.page + d); loadAccounts(); }

async function acctApprove(id, btn) {
    setBtnLoading(btn, true, '');
    try {
        const r = await api('auth_approve', { id }, 'POST');
        if (r.success) { showToast('Account approved', 'success'); await loadAccounts(); refreshAll({ silent: true }); }
        else showToast(r.error || 'Could not approve', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function unlockAccountThenReload(id, btn) {
    await unlockAccount(id, btn);
    loadAccounts();
}

async function acctResetPassword(id, btn) {
    if (!confirm('Issue a new temporary password for this account? The current password stops working and the user must choose a new one at next sign-in.')) return;
    setBtnLoading(btn, true, '');
    try {
        const r = await api('accounts_reset_password', { id }, 'POST');
        if (!r.success) { showToast(r.error || 'Could not reset the password', 'danger'); return; }
        showCredentials({ title: 'Password Reset', name: r.name, code: r.code, password: r.initial_password });
        loadAccounts();
    } finally { setBtnLoading(btn, false); }
}

async function openAccountHistory(id) {
    $('accountHistoryBody').innerHTML = '<p>Loading...</p>';
    $('accountHistoryModal').classList.add('open');
    const r = await api('accounts_history&id=' + encodeURIComponent(id));
    if (!r.success) { $('accountHistoryBody').innerHTML = emptyState('circle-xmark', r.error || 'Could not load history'); return; }
    const a = r.account;
    const rows = [
        ['System ID', a.code], ['Name', a.name], ['Type', roleLabel(a.role)], ['Status', (ACCT_STATUS[a.status] || [a.status])[0]],
        ['Created', fmtDate(a.created_at) + (a.created_by ? ' by ' + a.created_by : '')],
        ['Approved', a.approved_at ? fmtDate(a.approved_at) + (a.approved_by ? ' by ' + a.approved_by : '') : '—'],
        ['Agreed to dorm rules', a.rules_accepted_at ? fmtDate(a.rules_accepted_at) : '—'],
        ['Password last set by user', a.password_changed_at ? fmtDate(a.password_changed_at) : '—']
    ];
    $('accountHistoryBody').innerHTML = `<div class="credentials-box">${rows.map(([k, v]) => `<p class="cred-line"><b>${escapeHtml(k)}:</b> ${escapeHtml(v)}</p>`).join('')}</div>
        <h3 class="card-title" style="margin-top:14px;">Recent activity</h3>
        ${r.events.length ? `<div style="max-height:240px;overflow:auto;display:flex;flex-direction:column;gap:6px;">${r.events.map(e => `<div class="cred-line"><b>${escapeHtml(e.action)}</b> — ${escapeHtml(e.details || '')}<br><small>${escapeHtml(fmtDate(e.at))}${e.actor_name ? ' · ' + escapeHtml(e.actor_name) : ''}</small></div>`).join('')}</div>` : '<p>No activity recorded.</p>'}`;
}

function openCreateAccountModal() {
    const roles = State.acct.creatable.length ? State.acct.creatable : creatableRolesFor(State.currentUser.role);
    $('caRole').innerHTML = roles.map(x => `<option value="${x}">${escapeHtml(roleLabel(x))}</option>`).join('');
    $('caName').value = ''; $('caPassword').value = ''; $('caPassword').type = 'password';
    $('caSpecialty').value = ''; $('caApproveNow').checked = false;
    onCreateRoleChange();
    $('createAccountModal').classList.add('open');
    setTimeout(() => $('caName').focus(), 50);
}
function closeCreateAccountModal() { $('createAccountModal').classList.remove('open'); }

/* Mirrors the server rule only to build the dropdown; the server enforces it regardless. */
function creatableRolesFor(role) {
    return ({ dorm_admin: ['tenant'], system_admin: ['repairman', 'dorm_admin'], superadmin: ['tenant', 'repairman', 'dorm_admin', 'system_admin', 'superadmin'] })[role] || [];
}

function onCreateRoleChange() {
    const role = $('caRole').value;
    $('caSpecialtyGroup').style.display = role === 'repairman' ? 'block' : 'none';
    const approver = { tenant: 'a Dorm Admin or Super Admin', repairman: 'a System Admin or Super Admin', dorm_admin: 'a System Admin or Super Admin', system_admin: 'a Super Admin', superadmin: 'a Super Admin' }[role];
    $('caRoleHint').textContent = approver ? `Approval comes from ${approver}.` : '';
}

async function submitCreateAccount(btn) {
    const role = $('caRole').value;
    const name = $('caName').value.trim();
    const password = $('caPassword').value;
    const err = validateName(name);
    if (err) { showToast(err, 'danger', 'Invalid Name'); return; }
    if (role === 'repairman' && !$('caSpecialty').value) { showToast('Please choose the specialty.', 'danger', 'Specialty Required'); return; }
    if (password && password.length < 8) { showToast('The password must be at least 8 characters, or leave it empty to generate one.', 'danger', 'Weak Password'); return; }

    setBtnLoading(btn, true, 'Creating...');
    try {
        const r = await api('accounts_create', {
            role, name, password,
            specialty: role === 'repairman' ? $('caSpecialty').value : '',
            approve_now: $('caApproveNow').checked ? 1 : 0
        }, 'POST');
        if (!r.success) { showToast(r.error || 'Could not create the account', 'danger', 'Account Not Created'); return; }
        closeCreateAccountModal();
        const a = r.account;
        showCredentials({ title: 'Account Created!', name: a.name, code: a.code, role: a.role, status: a.status, approverLabel: a.approver_label, password: r.initial_password || password });
        showToast('Account created', 'success', 'Done');
        loadAccounts(true);
        refreshAll({ silent: true });
    } finally { setBtnLoading(btn, false); }
}

async function handleLogout() {
    try { await api('auth_logout', {}, 'POST'); } catch (e) {}
    State.currentUser = null;
    State.csrf = null;
    try { sessionStorage.removeItem('dormflow_csrf'); } catch (e) { /* storage unavailable */ }
    showToast('Signed out successfully', 'success');
    showLandingPage();
}

async function deleteMyAccount() {
    const user = State.currentUser;
    if (!user) {
        showToast('Please sign in first.', 'warning');
        return;
    }

    const confirmed = confirm(
        'Delete your DormFlow account? This will sign you out. If your account has approved occupancy or financial records, your profile will be anonymized and the required records retained.'
    );
    if (!confirmed) return;

    const typed = prompt(`Type DELETE to confirm account deletion for ${user.code || user.id}.`);
    if (typed !== 'DELETE') {
        showToast('Account deletion cancelled. Type DELETE exactly to confirm.', 'info');
        return;
    }

    try {
        const csrf_token = await getCsrfToken();
        const result = await api('delete_account', { csrf_token }, 'POST');
        if (!result || !result.success) {
            showToast(result?.error || 'Account deletion failed.', 'danger');
            return;
        }
        State.currentUser = null;
        State._credSlip = null;
        State._credPassword = null;
        showLandingPage();
        showToast(result.message || 'Account deletion completed.', 'success', 'Account Updated');
    } catch (error) {
        showToast(error.message || 'Account deletion failed.', 'danger');
    }
}

/* Top-left profile chip (avatar + name). Always visible on phones/tablets where the sidebar is a bottom sheet. */
function syncProfileChip() {
    const u = State.currentUser;
    const chip = $('topProfileChip');
    if (!u || !chip) return;
    $('topProfileName').textContent = u.name || 'User';
    $('topProfileRole').textContent = roleWithSpecialty(u.role, u.specialty);
    $('topProfileAvatar').src = u.avatar || '';
    chip.classList.toggle('has-photo', !!u.avatar);
}

/* Database IDs are plain auto-increment integers; these only format them for display. */
function billCode(id) { return 'BILL-' + String(id).padStart(5, '0'); }
function ticketCode(id) { return 'TK-' + String(id).padStart(4, '0'); }

function enterDashboard() {
    $('authModule').style.display = 'none';
    $('appLayout').style.display = 'flex';
    applySavedSidebarState();
    $('displayUser').textContent = State.currentUser.name;
    $('displayRole').textContent = `${roleWithSpecialty(State.currentUser.role, State.currentUser.specialty)} • ${State.currentUser.code || State.currentUser.id}`;

    const av = $('sideAvatar');
    if (State.currentUser.avatar) { av.src = State.currentUser.avatar; av.style.display = ''; }
    else { av.src = ''; av.style.display = 'none'; }
    syncProfileChip();

    const greet = $('dashGreetingName');
    if (greet) greet.textContent = State.currentUser.name.split(' ')[0];

    showToast(`Welcome back, ${State.currentUser.name}!`, 'success', 'Hello 👋');
    setupDashboard();
}

async function setupDashboard() {
    const role = State.currentUser.role;
    const isSuper = role === 'superadmin';
    const isSysAdmin = role === 'system_admin';
    const isDormAdmin = role === 'dorm_admin';
    const isTenantRole = role === 'tenant';
    const isRepairman = role === 'repairman';
    const isAdmin = isSuper || isSysAdmin || isDormAdmin;

    // Role marker: style.css hides admin-only filters and buttons for tenants (survives dropdown rebuilds).
    document.body.dataset.role = role;
    const ph = (id, text) => { const el = $(id); if (el && isTenantRole) el.placeholder = text; };
    ph('appRoomSearch', 'Search rooms...'); ph('dashAppSearch', 'Search by room...'); ph('rcSearch', 'Search receipt no or room...');
    $('superAdminBadge').style.display = isSuper ? 'inline-block' : 'none';
    $('nav-approvals').style.display = isAdmin ? 'flex' : 'none';
    $('nav-accounts').style.display = isAdmin ? 'flex' : 'none';
    $('nav-suspensions').style.display = isSuper ? 'flex' : 'none';
    $('nav-apply').style.display = (isTenantRole || isAdmin) ? 'flex' : 'none';
    $('nav-billing').style.display = (isAdmin || State.currentUser.role === 'tenant') ? 'flex' : 'none';
    // Financials (Billing, Payments, Receipts, Summary) are not for repairmen: hide the whole group.
    const showFinancials = !isRepairman && (isAdmin || isTenantRole);
    ['nav-billing', 'nav-history', 'nav-receipts'].forEach(id => { const el = $(id); if (el) el.style.display = showFinancials ? 'flex' : 'none'; });
    const finGroupLabel = $('nav-group-financials');
    if (finGroupLabel) finGroupLabel.style.display = showFinancials ? 'block' : 'none';
    $('nav-landing-editor').style.display = (isSuper || isSysAdmin) ? 'flex' : 'none';
    $('nav-audit').style.display = (isSuper || isSysAdmin) ? 'flex' : 'none';
    $('nav-summary').style.display = isAdmin ? 'flex' : 'none';
    $('nav-occupancy').style.display = (isAdmin || isRepairman) ? 'flex' : 'none';
    $('nav-reports').style.display = isAdmin ? 'flex' : 'none';
    $('nav-ledger').style.display = isAdmin ? 'flex' : 'none';
    $('nav-moveouts').style.display = isAdmin ? 'flex' : 'none';
    $('studentApplyPanel').style.display = (isTenantRole || isAdmin) ? 'block' : 'none';
    $('studentRepairPanel').style.display = (isTenantRole || isStaffRole()) ? 'block' : 'none';
    $('mhPanel').style.display = isStaffRole() ? 'block' : 'none';
    $('inspPanel').style.display = isStaffRole() ? 'block' : 'none';
    $('recordPaymentBtn').style.display = (isAdmin || isTenantRole) ? 'inline-flex' : 'none';
    $('generateBillBtn').style.display = isAdmin ? 'inline-flex' : 'none';

    const recBtn = $('recordPaymentBtn');
    if (recBtn) {
        if (isTenantRole) {
            recBtn.innerHTML = '<svg class="icon"><use href="#i-paper-plane"></use></svg> <span>Submit</span>';
            recBtn.className = 'btn btn-purple btn-sm';
        } else {
            recBtn.innerHTML = '<svg class="icon"><use href="#i-plus"></use></svg> <span>Record</span>';
            recBtn.className = 'btn btn-success btn-sm';
        }
    }

    const assignFilter = $('repairAssignmentFilter');
    if (assignFilter) assignFilter.style.display = (!isAdmin && !isRepairman) ? 'none' : '';

    const adminGroupLabel = $('nav-group-admin');
    if (adminGroupLabel) adminGroupLabel.style.display = isAdmin ? 'block' : 'none';

    switchTab('dashboard', $('nav-dashboard'));

    $('profileName').value = State.currentUser.name;
    setProfilePhoto(State.currentUser.avatar || '');
    $('profileEmergency').value = State.currentUser.emergency || '';

    await refreshAll();
    await runNotifications();
}

async function refreshAll(opts) {
    const silent = !!(opts && opts.silent);
    if (State._refreshInProgress) return;
    State._refreshInProgress = true;
    if (!silent) setSyncStatus('syncing');

    try {
        const r = await api('refresh_all');
        if (!r.success) {
            State._syncFailedCount++;
            console.error('refresh_all failed:', r.error);
            if (State._syncFailedCount >= 2) setSyncStatus('error', { network: !!r._networkError, message: r.error || '' });
            return;
        }
        State._syncFailedCount = 0;

        // Move-out requests (tenant: my requests, admin: pending count). A decision changes nothing in refresh_all,
        // so it is checked separately and forces a redraw when it changed.
        let moChanged = false;
        try { if (typeof moSync === 'function') moChanged = await moSync(); } catch (e) { console.warn('DormFlow move-out sync failed:', e); }

        // Realtime: background syncs skip all rendering when nothing changed on the server.
        const { server_time: _ignored, ...syncData } = r;
        const sig = JSON.stringify(syncData);
        if (silent && sig === State._lastSyncSig && !moChanged) return;
        State._lastSyncSig = sig;

        State.rooms = r.rooms || [];
        State.applications = r.applications || [];
        State.bills = r.bills || [];
        State.repairs = r.repairs || [];
        State.payments = r.payments || [];
        State.landing = r.landing || {};
        State.audit = r.audit || [];
        State.deposits = r.deposits || {};
        State.pendingPayments = r.pending_payments || [];
        State.staffList = r.staff_list || [];
        State.disabledUsers = r.disabled_users || [];
        State.myOpenTickets = r.my_open_tickets || 0;

        State._cache.rooms = {};
        State.rooms.forEach(rm => State._cache.rooms[rm.id] = rm);

        if (typeof r.unread === 'number') updateSupportBadge(r.unread);
        if (typeof r.my_open_tickets === 'number') updateRepairsBadge(r.my_open_tickets);

        renderDashboardStats();
        renderPaymentNotices();
        renderOccupancyGrid();
        renderAppRoomCatalog();
        renderDashboardCategories();
        await renderApprovalsTable();
        renderApplications();
        renderBills();
        renderRepairs();
        renderReceipts();
        renderHistory();
        renderAudit();
        renderAdminRoomsTable();
        renderMyApplication();

        if (isAdminLike()) {
            renderSummary();
            renderProfitability();
            setTimeout(() => renderCharts(), 100);
        }

        updatePaymentBadge(State.pendingPayments.length);

        if (isAdminLike()) {
            try {
                const pr = await api('auth_pending');
                updateApprovalBadge((pr.pending || []).length);
            } catch (e) {}
        }

        const ts = $('lastRefreshTime');
        if (ts) ts.textContent = new Date().toLocaleTimeString();

        setSyncStatus('live');
    } finally {
        State._refreshInProgress = false;
    }
}

async function manualRefresh(btn) {
    if (btn) setBtnLoading(btn, true, '');
    try {
        await refreshAll();
        await runNotifications();
        if ($('tab-messages')?.classList.contains('active')) {
            await loadSupportStaff();
            renderContacts();
            if (State.activeChatId) {
                const conv = await api('support_conversation&other_id=' + encodeURIComponent(State.activeChatId));
                renderChatMessages(conv.messages || []);
            }
        }
        showToast('Data refreshed', 'success', 'Up to date');
    } catch (e) {
        showToast('Refresh failed', 'danger');
    } finally {
        if (btn) setBtnLoading(btn, false);
    }
}

async function runNotifications() {
    if (!State.currentUser) return;
    State._notifRanAt = Date.now();

    // Run generators first, but always read stored notifications afterward.
    // Approval notices are created during registration and therefore may exist
    // even when this scheduled-notification job creates zero new records.
    await api('notifications_run');

    const nr = await api('notifications_list');
    if (!nr.success || !Array.isArray(nr.notifications)) return;

    State.notifications = nr.notifications;
    const unread = nr.notifications.filter(n => Number(n.is_read) !== 1);
    if (!unread.length) return;

    // Notifications are surfaced as toasts in the current UI (there is no separate
    // notification inbox). Mark the one displayed as read to prevent it reappearing
    // every time the dashboard refreshes. The remaining unread notices stay queued.
    const nextNotice = unread[0];
    showNotificationIsland(nextNotice);
    await api('notifications_mark_read', { id: Number(nextNotice.id) }, 'POST');
}

/* ---- Live approval updates for administrators ----
 * Registration notifications are stored server-side. Polling the pending list
 * also backfills notices for older pending accounts, so an admin who leaves the
 * dashboard open does not need to refresh the browser manually.
 */
async function pollApprovalUpdates() {
    if (!State.currentUser || State._approvalPollBusy) return;
    State._approvalPollBusy = true;
    try {
        if (isAdminLike()) {
            // auth_pending applies the server-side approval matrix and backfills a
            // missing Account Approval Required notification for existing accounts.
            const pendingResult = await api('auth_pending');
            if (pendingResult && pendingResult.success !== false && Array.isArray(pendingResult.pending)) {
                updateApprovalBadge(pendingResult.pending.length);
                if (State.activeTab === 'approvals') {
                    await renderApprovalsTable(pendingResult);
                }
            }
        }

        const nr = await api('notifications_list');
        if (!nr || nr.success === false || !Array.isArray(nr.notifications)) return;
        State.notifications = nr.notifications;
        const unread = nr.notifications.filter(n => Number(n.is_read) !== 1);
        if (!unread.length) return;

        const nextNotice = unread[0];
        showNotificationIsland(nextNotice);
        await api('notifications_mark_read', { id: Number(nextNotice.id) }, 'POST');
    } catch (error) {
        console.warn('DormFlow approval notification polling failed:', error);
    } finally {
        State._approvalPollBusy = false;
    }
}

/** Which roles may open which tab (the server enforces the same rules; this just keeps the screen honest). */
const TAB_ROLES = {
    occupancy: ['superadmin', 'system_admin', 'dorm_admin', 'repairman'],
    approvals: ['superadmin', 'system_admin', 'dorm_admin'], accounts: ['superadmin', 'system_admin', 'dorm_admin'],
    summary: ['superadmin', 'system_admin', 'dorm_admin'], reports: ['superadmin', 'system_admin', 'dorm_admin'], ledger: ['superadmin', 'system_admin', 'dorm_admin'],
    moveouts: ['superadmin', 'system_admin', 'dorm_admin'],
    audit: ['superadmin', 'system_admin'], 'landing-editor': ['superadmin', 'system_admin'], suspensions: ['superadmin']
};
function switchTab(name, el) {
    if (State.currentUser && TAB_ROLES[name] && !TAB_ROLES[name].includes(State.currentUser.role)) {
        name = 'dashboard'; el = $('nav-dashboard');
    }
    // Repairmen have no financial pages; send them to the dashboard if one is requested.
    if (State.currentUser?.role === 'repairman' && ['billing', 'history', 'receipts', 'summary'].includes(name)) {
        name = 'dashboard'; el = $('nav-dashboard');
    }
    State.activeTab = name;

    document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
    const target = $('tab-' + name);
    if (target) target.classList.add('active');

    document.querySelectorAll('.nav-item').forEach(n => n.classList.remove('active'));
    if (el) el.classList.add('active');
    else { const nav = $('nav-' + name); if (nav) nav.classList.add('active'); }

    closeMobileNav();

    if (name === 'dashboard') { renderDashboardStats(); renderDashboardCategories(); renderPaymentNotices(); renderMyApplication(); }
    else if (name === 'occupancy') { renderOccupancyGrid(); }
    else if (name === 'apply') { renderAppRoomCatalog(); renderApplications(); renderMyApplication(); }
    else if (name === 'approvals') { renderApprovalsTable(); }
    else if (name === 'accounts') { State.acct.loaded = false; loadAccounts(true); }
    else if (name === 'billing') { renderBills(); }
    else if (name === 'maintenance') { renderRepairs(); if (isStaffRole()) { loadMhDashboard(); loadInspections(); } }
    else if (name === 'messages') { loadSupportStaff().then(() => renderContacts()); }
    else if (name === 'receipts') { renderReceipts(); }
    else if (name === 'history') { renderHistory(); }
    else if (name === 'summary') { renderSummary(); setTimeout(() => renderCharts(), 100); }
    else if (name === 'reports') { renderProfitability(); repOpen(); }
    else if (name === 'ledger') { if (typeof ledgerOpen === 'function') ledgerOpen(); }
    else if (name === 'moveouts') { if (typeof moOpen === 'function') moOpen(); }
    else if (name === 'audit') { renderAudit(); }
    else if (name === 'suspensions') { if (State.currentUser && State.currentUser.role === 'superadmin') loadSuspensions(); }
    else if (name === 'landing-editor') { loadLandingEditor(); renderAdminRoomsTable(); }
    else if (name === 'profile') {
        $('profileName').value = State.currentUser?.name || '';
        State._pendingAvatar = null; // discard unsaved photo changes when re-entering the tab
        setProfilePhoto(State.currentUser?.avatar || '');
        $('profileEmergency').value = State.currentUser?.emergency || '';
        loadMyWarnings();
    }
}

/* My Profile: my warning count, history and a re-readable copy of the dorm rules. */
async function loadMyWarnings() {
    const card = $('myWarningsCard');
    const me = State.currentUser;
    if (!card || !me) return;
    if (me.role === 'superadmin') { card.style.display = 'none'; return; }
    const r = await api('user_profile&id=' + encodeURIComponent(me.id ?? me.user_id));
    if (!r.success) { card.style.display = 'none'; return; }
    const board = $('rulesScroll');
    card.innerHTML = `<h3 class="card-title">Dorm rules &amp; warnings</h3>
        ${renderWarningsBlock({ ...r, can_suspend: false })}
        ${board ? `<details style="margin-top:14px;"><summary style="cursor:pointer;font-weight:600;">Read the dorm rules</summary><div class="rules-board" style="margin-top:8px;max-height:none;">${board.innerHTML}</div></details>` : ''}`;
    card.style.display = '';
}

/* ---- User Profile Modal ---- */
async function openUserProfile(userId) {
    State.viewingUserId = userId;
    $('userProfileContent').innerHTML = `<div class="empty-state">
        <svg class="icon" style="animation:spin 1s linear infinite;"><use href="#i-circle-notch"></use></svg>
        <p>Loading profile...</p>
    </div>`;
    $('userProfileModal').classList.add('open');

    const r = await api('user_profile&id=' + encodeURIComponent(userId));
    if (!r.success) {
        $('userProfileContent').innerHTML = emptyState('circle-xmark', r.error || 'Could not load profile');
        return;
    }
    const u = r.user;

    const avatar = u.avatar
        ? `<img src="${escapeHtml(u.avatar)}" class="user-profile-avatar" alt="${escapeHtml(u.full_name)}">`
        : `<div class="user-profile-avatar" style="display:flex;align-items:center;justify-content:center;background:var(--bg-input-solid);">
             <svg class="icon" style="width:28px;height:28px;color:var(--text-muted);"><use href="#i-user"></use></svg>
           </div>`;

    let html = `
        <div class="user-profile-header">
            ${avatar}
            <div class="user-profile-info">
                <div class="user-profile-name">${escapeHtml(u.full_name)}</div>
                <div class="user-profile-id">${escapeHtml(u.user_code)} • ID: ${u.user_id}</div>
                <span class="badge ${u.is_online ? 'badge-approved' : 'badge-info'}">${u.is_online ? 'ONLINE' : 'OFFLINE'}</span>
                <span class="badge badge-purple" style="margin-left:4px;">${roleLabel(u.role)}</span>
                ${u.role === 'repairman' && specialtyLabel(u.specialty) ? `<span class="badge badge-warning" style="margin-left:4px;">${escapeHtml(specialtyLabel(u.specialty))}</span>` : ''}
            </div>
        </div>`;

    // Disabled warning
    if (r.is_disabled) {
        const remaining = Math.ceil((new Date(u.disabled_until) - new Date()) / 3600000);
        html += `
            <div style="background:var(--danger-soft);border:1px solid var(--danger);
                        border-radius:12px;padding:12px 16px;margin-bottom:16px;">
                <div style="display:flex;align-items:center;gap:8px;font-weight:700;color:var(--danger);">
                    <svg class="icon" style="width:16px;height:16px;"><use href="#i-triangle-exclamation"></use></svg>
                    Account Disabled
                </div>
                <div style="font-size:12px;color:var(--text-secondary);margin-top:6px;">
                    Disabled for ~${remaining} more hour(s) due to
                    <b>${u.failed_login_count}</b> failed login attempts.
                </div>
                ${r.can_unlock ? `
                    <button class="btn btn-warning btn-sm" style="margin-top:10px;"
                            onclick="unlockAccount(${u.user_id}, this)">
                        <svg class="icon"><use href="#i-unlock"></use></svg>
                        <span>Unlock Account</span>
                    </button>
                ` : `
                    <div style="font-size:11px;color:var(--text-muted);margin-top:8px;">
                        Only a higher-level admin can unlock this account.
                    </div>
                `}
            </div>`;
    } else if (u.failed_login_count > 0) {
        html += `
            <div style="background:var(--warning-soft);border:1px solid var(--warning);
                        border-radius:12px;padding:10px 14px;margin-bottom:16px;font-size:12px;">
                <b style="color:var(--warning);">${u.failed_login_count}</b>
                failed login attempt(s) — not yet disabled.
            </div>`;
    }

    html += `
        <div class="user-profile-details">
            <div class="user-detail-item"><div class="user-detail-label">Role</div><div class="user-detail-value">${roleLabel(u.role)}</div></div>
            ${u.role === 'repairman' ? `<div class="user-detail-item" style="grid-column:1/-1;"><div class="user-detail-label">Specialty</div><div class="user-detail-value">${
                r.can_set_specialty
                  ? `<select class="glass-select" onchange="setRepairmanSpecialty(${u.user_id}, this.value)" style="min-width:auto;">
                        <option value="" ${!u.specialty ? 'selected' : ''} disabled>— Not set —</option>
                        ${Object.entries(SPECIALTY_LABELS).map(([k, v]) => `<option value="${k}" ${u.specialty === k ? 'selected' : ''}>${v}</option>`).join('')}
                     </select>`
                  : escapeHtml(specialtyLabel(u.specialty) || '— Not set —')}</div></div>` : ''}
            <div class="user-detail-item"><div class="user-detail-label">Registered</div><div class="user-detail-value">${fmtDate(u.registered_at)}</div></div>
            <div class="user-detail-item" style="grid-column:1/-1;"><div class="user-detail-label">Emergency Contact</div><div class="user-detail-value">${escapeHtml(u.emergency_contact || '— Not provided —')}</div></div>
            <div class="user-detail-item"><div class="user-detail-label">Deposit Balance</div><div class="user-detail-value" style="color:var(--warning);">${peso(r.deposit)}</div></div>
            <div class="user-detail-item"><div class="user-detail-label">Last Seen</div><div class="user-detail-value">${u.last_seen ? fmtDate(u.last_seen) : 'Never'}</div></div>
        </div>`;

    if (r.room) {
        html += `
            <h4 class="form-section-title" style="margin-top:16px;">
                <svg class="icon"><use href="#i-bed"></use></svg> Room Assignment
            </h4>
            <div class="user-profile-details">
                <div class="user-detail-item"><div class="user-detail-label">Room</div><div class="user-detail-value">${escapeHtml(r.room.room_id)} • ${escapeHtml(r.room.selected_bed || '')}</div></div>
                <div class="user-detail-item"><div class="user-detail-label">Monthly Rate</div><div class="user-detail-value">${peso(r.room.monthly_rate)}</div></div>
                <div class="user-detail-item"><div class="user-detail-label">Due Date</div><div class="user-detail-value">${r.room.due_date || 'N/A'}</div></div>
                <div class="user-detail-item"><div class="user-detail-label">Status</div><div class="user-detail-value"><span class="badge badge-approved">${escapeHtml(r.room.status)}</span></div></div>
            </div>`;
    }

    if (r.payments && r.payments.length) {
        html += `<h4 class="form-section-title" style="margin-top:16px;">
                    <svg class="icon"><use href="#i-credit-card"></use></svg> Recent Payments
                 </h4>
                 <div style="display:flex;flex-direction:column;gap:6px;">`;
        r.payments.forEach(p => {
            const bc = p.status === 'PAID' ? 'badge-approved' : p.status === 'PENDING' ? 'badge-warning' : 'badge-danger';
            html += `<div style="display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:var(--bg-input);border-radius:8px;font-size:12px;">
                <span><b>${peso(p.amount)}</b> • ${paymentTypeLabel(p.payment_type)}</span>
                <span class="badge ${bc}">${p.status}</span>
            </div>`;
        });
        html += `</div>`;
    }

    // Warnings (three strikes). Visible to the person themselves and to staff.
    html += renderWarningsBlock(r);

    // Suspension (Super Admin only; everyone else just sees the status)
    if (u.status === 'suspended') {
        html += `
            <div style="background:var(--danger-soft);border:1px solid var(--danger);border-radius:12px;padding:12px 16px;margin-top:16px;">
                <div style="display:flex;align-items:center;gap:8px;font-weight:700;color:var(--danger);">
                    <svg class="icon" style="width:16px;height:16px;"><use href="#i-user-slash"></use></svg> Account Suspended
                </div>
                <div style="font-size:13px;margin-top:6px;"><b>Reason:</b> ${escapeHtml(u.suspended_reason || '—')}</div>
                <div style="font-size:11px;color:var(--text-muted);margin-top:4px;">
                    ${u.suspended_by_name ? 'By ' + escapeHtml(u.suspended_by_name) + ' • ' : ''}${fmtDate(u.suspended_at)}
                </div>
                ${r.can_suspend ? `<button class="btn btn-warning btn-sm" style="margin-top:10px;" onclick="reinstateAccount(${u.user_id}, this)">
                    <svg class="icon"><use href="#i-unlock"></use></svg> <span>Reinstate Account</span></button>` : ''}
            </div>`;
    } else if (r.can_suspend) {
        const lim = r.warning_limit || 3;
        html += `
            <div style="border:1px solid var(--warning);border-radius:12px;padding:12px 16px;margin-top:16px;">
                <div style="font-weight:700;color:var(--warning);margin-bottom:6px;">Give a warning (${u.warning_count || 0} of ${lim})</div>
                <textarea id="warnReason" rows="2" maxlength="255" placeholder="What did they do? (the user will see this)"
                    style="width:100%;resize:vertical;"></textarea>
                <button class="btn btn-warning btn-sm" style="margin-top:8px;" onclick="warnAccount(${u.user_id}, this)">
                    <svg class="icon"><use href="#i-triangle-exclamation"></use></svg> <span>Issue Warning</span></button>
                <div style="font-size:11px;color:var(--text-muted);margin-top:6px;">Warning ${lim} suspends the account automatically.</div>
            </div>
            <div style="border:1px solid var(--danger);border-radius:12px;padding:12px 16px;margin-top:12px;">
                <div style="font-weight:700;color:var(--danger);margin-bottom:6px;">Suspend immediately (serious offence)</div>
                <textarea id="suspendReason" rows="3" maxlength="255" placeholder="Reason for the suspension (the user will see this)"
                    style="width:100%;resize:vertical;"></textarea>
                <button class="btn btn-danger btn-sm" style="margin-top:8px;" onclick="suspendAccount(${u.user_id}, this)">
                    <svg class="icon"><use href="#i-user-slash"></use></svg> <span>Suspend Account</span></button>
            </div>`;
    }

    if (isAdminLike() && u.role === 'tenant') {
        html += `
            <button type="button" class="btn btn-primary btn-block" style="margin-top:16px;"
                    onclick="openTenantNotes(${u.user_id}, this.dataset.name)" data-name="${escapeHtml(u.full_name)}">
                <svg class="icon"><use href="#i-pen-to-square"></use></svg>
                <span>Admin Notes</span>
            </button>`;
    }

    $('userProfileContent').innerHTML = html;
}

/* ============================================================
 * TENANT NOTES (internal, admins only)
 * The server enforces roles; this UI is only shown to admins.
 * All note text is escaped before rendering.
 * ============================================================ */
const NOTE_CATEGORIES = {
    general: 'General', conduct: 'Conduct', communication: 'Communication',
    property_care: 'Property care', follow_up: 'Follow-up'
};
const NotesUI = { tenantId: null, tenantName: '', status: 'active', notes: [], editingId: null, reasonFor: null, historyFor: null };

async function openTenantNotes(tenantId, tenantName) {
    if (!isAdminLike()) return;
    Object.assign(NotesUI, { tenantId, tenantName: tenantName || '', status: 'active', notes: [], editingId: null, reasonFor: null, historyFor: null });
    $('tenantNotesContent').innerHTML = `<div class="empty-state"><svg class="icon" style="animation:spin 1s linear infinite;"><use href="#i-circle-notch"></use></svg><p>Loading notes...</p></div>`;
    $('tenantNotesModal').classList.add('open');
    await loadTenantNotes();
}

function closeTenantNotes() {
    $('tenantNotesModal').classList.remove('open');
    NotesUI.tenantId = null;
}

async function loadTenantNotes() {
    const r = await api(`tenant_notes_list&tenant_id=${encodeURIComponent(NotesUI.tenantId)}&status=${NotesUI.status}`);
    if (!r.success) {
        $('tenantNotesContent').innerHTML = emptyState('circle-xmark', r.error || 'Could not load notes');
        return;
    }
    NotesUI.notes = r.notes || [];
    if (r.tenant && r.tenant.name) NotesUI.tenantName = r.tenant.name;
    renderTenantNotes();
}

function renderTenantNotes() {
    const catOpts = (sel) => Object.entries(NOTE_CATEGORIES)
        .map(([k, v]) => `<option value="${k}" ${k === sel ? 'selected' : ''}>${v}</option>`).join('');
    const editing = NotesUI.notes.find(n => n.id === NotesUI.editingId);

    let html = `
        <h3><svg class="icon"><use href="#i-pen-to-square"></use></svg> Notes — ${escapeHtml(NotesUI.tenantName)}</h3>
        <p class="notes-hint">Internal notes. The tenant cannot see these. Do not store passwords or PINs.</p>

        <form class="stack-form notes-form" onsubmit="saveTenantNote(event)">
            <div class="form-group">
                <label for="noteCategory">${editing ? 'Edit note' : 'New note'} — category</label>
                <select id="noteCategory">${catOpts(editing ? editing.category : 'general')}</select>
            </div>
            <div class="form-group">
                <textarea id="noteBody" rows="3" maxlength="2000" placeholder="Write a note..." required>${editing ? escapeHtml(editing.body) : ''}</textarea>
            </div>
            ${editing ? `<div class="form-group">
                <label for="noteReason">Reason for editing *</label>
                <input type="text" id="noteReason" maxlength="500" placeholder="e.g. clarified wording" required>
            </div>` : ''}
            <div class="notes-row">
                <button type="submit" class="btn btn-primary btn-sm"><svg class="icon"><use href="#i-floppy-disk"></use></svg><span>${editing ? 'Save changes' : 'Add note'}</span></button>
                ${editing ? `<button type="button" class="glass-btn btn-sm" onclick="cancelNoteEdit()">Cancel</button>` : ''}
            </div>
        </form>

        <div class="notes-row notes-filter">
            <button type="button" class="glass-btn btn-sm ${NotesUI.status === 'active' ? 'is-on' : ''}" onclick="setNotesStatus('active')">Active</button>
            <button type="button" class="glass-btn btn-sm ${NotesUI.status === 'archived' ? 'is-on' : ''}" onclick="setNotesStatus('archived')">Archived</button>
        </div>`;

    if (!NotesUI.notes.length) {
        html += `<div class="notes-empty">No ${NotesUI.status} notes yet.</div>`;
    } else {
        html += `<div class="notes-list">`;
        NotesUI.notes.forEach(n => {
            const edited = n.revision_count > 1 ? ` • ${n.revision_count - 1} change(s)` : '';
            html += `
            <div class="note-item">
                <div class="note-meta">
                    <span class="badge badge-info">${escapeHtml(NOTE_CATEGORIES[n.category] || n.category)}</span>
                    <span>${escapeHtml(n.author_name || 'Unknown')} • ${fmtDate(n.created_at)}${edited}</span>
                </div>
                <div class="note-body">${escapeHtml(n.body)}</div>
                <div class="notes-row">
                    ${n.status === 'active' && n.can_edit ? `<button type="button" class="glass-btn btn-sm" onclick="startNoteEdit(${n.id})">Edit</button>` : ''}
                    ${n.can_archive ? `<button type="button" class="glass-btn btn-sm" onclick="askNoteReason(${n.id}, '${n.status === 'active' ? 'archive' : 'restore'}')">${n.status === 'active' ? 'Archive' : 'Restore'}</button>` : ''}
                    <button type="button" class="glass-btn btn-sm" onclick="toggleNoteHistory(${n.id})">History</button>
                </div>
                ${NotesUI.reasonFor && NotesUI.reasonFor.id === n.id ? `
                <div class="notes-row note-reason">
                    <input type="text" id="noteActionReason" maxlength="500" placeholder="Reason for ${NotesUI.reasonFor.kind} *">
                    <button type="button" class="btn btn-warning btn-sm" onclick="confirmNoteAction(${n.id}, '${NotesUI.reasonFor.kind}', this)">Confirm</button>
                </div>` : ''}
                <div id="noteHistory-${n.id}" class="note-history"></div>
            </div>`;
        });
        html += `</div>`;
    }
    $('tenantNotesContent').innerHTML = html;
    if (NotesUI.historyFor) showNoteHistory(NotesUI.historyFor);
}

async function setNotesStatus(status) {
    NotesUI.status = status; NotesUI.editingId = null; NotesUI.reasonFor = null; NotesUI.historyFor = null;
    await loadTenantNotes();
}

function startNoteEdit(id) { NotesUI.editingId = id; NotesUI.reasonFor = null; renderTenantNotes(); const b = $('noteBody'); if (b) b.focus(); }
function cancelNoteEdit() { NotesUI.editingId = null; renderTenantNotes(); }
function askNoteReason(id, kind) { NotesUI.reasonFor = { id, kind }; NotesUI.editingId = null; renderTenantNotes(); const i = $('noteActionReason'); if (i) i.focus(); }

async function saveTenantNote(e) {
    e.preventDefault();
    const btn = e.submitter || e.target.querySelector('button[type="submit"]');
    const body = $('noteBody').value.trim();
    const category = $('noteCategory').value;
    setBtnLoading(btn, true, 'Saving...');
    let r;
    if (NotesUI.editingId) {
        r = await api('tenant_notes_update', { id: NotesUI.editingId, body, category, reason: $('noteReason').value.trim() }, 'POST');
    } else {
        r = await api('tenant_notes_create', { tenant_id: NotesUI.tenantId, body, category }, 'POST');
    }
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not save note', 'error'); return; }
    showToast(r.message || 'Note saved', 'success');
    NotesUI.editingId = null;
    await loadTenantNotes();
}

async function confirmNoteAction(id, kind, btn) {
    const reason = ($('noteActionReason').value || '').trim();
    if (reason.length < 3) { showToast('Please enter a reason (at least 3 characters).', 'error'); return; }
    setBtnLoading(btn, true, 'Saving...');
    const r = await api(kind === 'archive' ? 'tenant_notes_archive' : 'tenant_notes_restore', { id, reason }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Action failed', 'error'); return; }
    showToast(r.message || 'Done', 'success');
    NotesUI.reasonFor = null;
    await loadTenantNotes();
}

function toggleNoteHistory(id) {
    NotesUI.historyFor = NotesUI.historyFor === id ? null : id;
    renderTenantNotes();
}

async function showNoteHistory(id) {
    const box = $('noteHistory-' + id);
    if (!box) return;
    box.innerHTML = '<div class="notes-hint">Loading history...</div>';
    const r = await api('tenant_notes_history&id=' + encodeURIComponent(id));
    if (!r.success) { box.innerHTML = `<div class="notes-hint">${escapeHtml(r.error || 'Could not load history')}</div>`; return; }
    box.innerHTML = (r.revisions || []).map(v => `
        <div class="note-rev">
            <div class="note-meta"><b>#${v.revision_no} ${escapeHtml(v.action)}</b>
                <span>${escapeHtml(v.actor_name || 'Unknown')} • ${fmtDate(v.created_at)}</span></div>
            <div class="note-body">${escapeHtml(v.body)}</div>
            ${v.reason ? `<div class="notes-hint">Reason: ${escapeHtml(v.reason)}</div>` : ''}
        </div>`).join('');
}

/* ============================================================
 * MAINTENANCE — event-based inspections, ticket workflow, history.
 * No inspection is ever created automatically or on a schedule.
 * ============================================================ */
const mhLabel = (s) => String(s || '').replace(/_/g, ' ');
const INSP_TYPES = { pre_occupancy: 'Before occupancy', maintenance_request: 'Tenant repair request', follow_up: 'Repair follow-up', other: 'Other (reason needed)' };
const INSP_RESULTS = { pass: 'Pass', needs_attention: 'Needs attention', not_applicable: 'Not applicable' };
const INSP_RES_BADGE = { pass: 'badge-approved', needs_attention: 'badge-danger', not_applicable: 'badge-info' };
const INSP_OUT_LABEL = { passed: 'Passed', minor_issues: 'Minor issues', critical_issue: 'Critical issue' };
const INSP_OUT_BADGE = { passed: 'badge-approved', minor_issues: 'badge-warning', critical_issue: 'badge-danger' };
const INSP_STATUS_BADGE = { in_progress: 'badge-warning', completed: 'badge-approved', cancelled: 'badge-danger' };
const REPAIR_TRANSITIONS = {
    'PENDING': ['IN PROGRESS', 'RESOLVED', 'CANCELLED'],
    'IN PROGRESS': ['RESOLVED', 'CANCELLED'],
    'RESOLVED': [], 'CANCELLED': []
};
const MH = { view: 'new_requests', page: 1, pages: 1, counts: {}, inspPage: 1, inspPages: 1 };
const InspUI = { id: null, insp: null, rows: [], history: [] };
const debouncedInspections = debounce(() => inspReload());

function mhOpen(html) { $('mhContent').innerHTML = html; $('mhModal').classList.add('open'); }
function closeMhModal() { $('mhModal').classList.remove('open'); if ($('repairsTableBody')) renderRepairs(); }
function mhLoading() { return `<div class="empty-state"><svg class="icon" style="animation:spin 1s linear infinite;"><use href="#i-circle-notch"></use></svg><p>Loading...</p></div>`; }

function mhTimelineHtml(rows) {
    if (!rows || !rows.length) return '<div class="notes-hint">No events recorded.</div>';
    return rows.map(h => {
        let d = null; try { d = h.details ? JSON.parse(h.details) : null; } catch (e) { d = null; }
        const bits = [];
        if (d && d.reason) bits.push('Reason: ' + d.reason);
        if (d && d.comment) bits.push('Comment: ' + d.comment);
        if (d && d.work_performed) bits.push('Work performed: ' + d.work_performed);
        if (d && d.outcome) bits.push('Outcome: ' + (INSP_OUT_LABEL[d.outcome] || mhLabel(d.outcome)));
        if (d && d.findings) bits.push('Findings: ' + d.findings);
        if (d && d.auto) bits.push('Assigned automatically');
        return `<div class="note-rev">
            <div class="note-meta"><b>${escapeHtml(mhLabel(h.action))}</b>
                ${(h.from_status || h.to_status) ? `<span>${escapeHtml(h.from_status || '—')} → ${escapeHtml(h.to_status || '—')}</span>` : ''}
                <span>${escapeHtml(h.actor_name || 'System')} • ${fmtDate(h.created_at)}</span></div>
            ${bits.map(b => `<div class="notes-hint">${escapeHtml(b)}</div>`).join('')}
        </div>`;
    }).join('');
}

/* ---- Overview (counts + lists) ---- */
async function loadMhDashboard() {
    if (!isStaffRole() || !$('mhTiles')) return;
    const r = await api(`maintenance_dashboard&view=${encodeURIComponent(MH.view === 'ratings' ? 'new_requests' : MH.view)}&page=${MH.page}`);
    if (!r.success) { $('mhListBody').innerHTML = `<tr><td colspan="7">${emptyState('circle-xmark', r.error || 'Could not load overview')}</td></tr>`; return; }
    MH.counts = r.counts || {}; MH.pages = r.pages || 1; MH.page = r.page || 1;
    const admin = isAdminLike();
    const tiles = [['new_requests', 'New requests'], ['awaiting_assignment', 'Awaiting assignment'], ['repairs_in_progress', 'In progress'],
        ['overdue', 'Overdue'], ['resolved', 'Resolved'], ['inspections_in_progress', 'Inspections in progress']];
    if (admin) tiles.push(['rooms_awaiting_inspection', 'Rooms awaiting inspection'], ['rooms_with_issues', 'Rooms with issues']);
    tiles.push(['ratings', admin ? 'Repairman ratings' : 'My ratings']);
    $('mhTiles').innerHTML = tiles.map(([k, label]) => {
        const n = k === 'ratings' ? '★' : (MH.counts[k] ?? 0);
        return `<button type="button" class="mh-tile ${MH.view === k ? 'is-on' : ''} ${(k === 'overdue' || k === 'rooms_with_issues') && Number(n) > 0 ? 'is-alert' : ''}" onclick="setMhView('${k}')"><span class="mh-tile-n">${n}</span><span class="mh-tile-l">${label}</span></button>`;
    }).join('');

    const head = $('mhListHead'), body = $('mhListBody');
    const items = r.items || [];
    const empty = (cols) => `<tr><td colspan="${cols}">${emptyState('circle-check', 'Nothing here', 'No items in this list.')}</td></tr>`;
    const canRelease = ['superadmin', 'system_admin'].includes(State.currentUser.role);

    if (MH.view === 'ratings') {
        const rr = await api('repairman_ratings');
        head.innerHTML = '<tr><th>Repairman</th><th>Average</th><th>Ratings</th><th>Resolved tickets</th></tr>';
        if (!rr.success) { body.innerHTML = `<tr><td colspan="4">${emptyState('circle-xmark', rr.error || 'Could not load ratings')}</td></tr>`; $('mhPager').innerHTML = ''; return; }
        body.innerHTML = (rr.items || []).map(x => `<tr><td><b>${escapeHtml(x.full_name)}</b><div class="notes-hint" style="margin:2px 0 0;">${escapeHtml(x.user_code || '')}</div></td>
            <td>${Number(x.rating_count) ? `<span class="rating-stars">${starsText(Math.round(Number(x.avg_rating)))}</span> <b>${Number(x.avg_rating).toFixed(1)}</b>/5` : '<span class="notes-hint" style="margin:0;">No ratings yet</span>'}</td>
            <td>${Number(x.rating_count)}</td><td>${Number(x.resolved_count)}</td></tr>`).join('') || `<tr><td colspan="4">${emptyState('star', 'No repairmen yet', 'Ratings appear here after tenants rate resolved tickets.')}</td></tr>`;
        if ((rr.recent || []).length) {
            body.innerHTML += `<tr class="appr-extra"><td colspan="4"><b>Recent feedback</b>` + rr.recent.map(f => `<div class="note-rev"><div class="note-meta"><span class="rating-stars">${starsText(f.rating)}</span>
                <span>${ticketCode(f.ticket_id)}${f.tenant_name ? ' • ' + escapeHtml(f.tenant_name) : ''} → ${escapeHtml(f.repairman_name)} • ${fmtDate(f.created_at)}</span></div>
                ${f.comment ? `<div class="notes-hint">${escapeHtml(f.comment)}</div>` : ''}</div>`).join('') + `</td></tr>`;
        }
        $('mhPager').innerHTML = '';
        return;
    }
    if (MH.view === 'inspections_in_progress') {
        head.innerHTML = '<tr><th>Inspection</th><th>Room</th><th>Type</th><th>Inspector</th><th>Started</th><th>Action</th></tr>';
        body.innerHTML = items.length ? items.map(x => `<tr><td><b>#${x.inspection_id}</b></td><td>Room ${escapeHtml(x.room_id)}</td><td>${escapeHtml(INSP_TYPES[x.inspection_type] || x.inspection_type)}</td><td>${escapeHtml(x.inspector_name || '—')}</td><td>${fmtDate(x.started_at)}</td><td><button type="button" class="btn btn-primary btn-sm" onclick="openInspection(${x.inspection_id})">Open</button></td></tr>`).join('') : empty(6);
    } else if (MH.view === 'rooms_awaiting_inspection') {
        head.innerHTML = '<tr><th>Room</th><th>Type</th><th>Waiting since</th><th>Action</th></tr>';
        body.innerHTML = items.length ? items.map(x => `<tr><td><b>Room ${escapeHtml(x.room_id)}</b></td><td>${escapeHtml(x.room_type || '')}</td><td>${fmtDate(x.waiting_since)}</td><td><button type="button" class="btn btn-primary btn-sm" onclick="openInspectionStart('pre_occupancy', this.dataset.room)" data-room="${escapeHtml(x.room_id)}">Start inspection</button></td></tr>`).join('') : empty(4);
    } else if (MH.view === 'rooms_with_issues') {
        head.innerHTML = '<tr><th>Room</th><th>Status</th><th>Open high-priority</th><th>Last inspected</th><th>Action</th></tr>';
        body.innerHTML = items.length ? items.map(x => `<tr><td><b>Room ${escapeHtml(x.room_id)}</b></td>
            <td>${Number(x.inspection_hold) ? `<span class="badge badge-danger">ON HOLD</span><div class="notes-hint" style="margin:4px 0 0;">${escapeHtml(x.hold_reason || '')}</div>` : '<span class="badge badge-warning">Open urgent ticket</span>'}</td>
            <td>${Number(x.open_high_priority_tickets) || 0}</td><td>${x.last_inspected_at ? fmtDate(x.last_inspected_at) : 'Never inspected'}</td>
            <td><button type="button" class="glass-btn btn-sm" onclick="openRoomHistory(this.dataset.room)" data-room="${escapeHtml(x.room_id)}">Room history</button></td></tr>`).join('') : empty(5);
    } else {
        head.innerHTML = '<tr><th>Ticket</th><th>Room</th><th>Issue</th><th>Urgency</th><th>Assigned</th><th>Open for</th><th>Action</th></tr>';
        const uc = { Low: 'urgency-low', Medium: 'urgency-medium', High: 'urgency-high' };
        body.innerHTML = items.length ? items.map(x => `<tr><td><b>${ticketCode(x.ticket_id)}</b></td>
            <td>Room ${escapeHtml(x.room_id)}</td>
            <td class="wrap">${escapeHtml(x.description)}</td><td><span class="badge ${uc[x.urgency] || 'badge-info'}">${escapeHtml(x.urgency)}</span></td>
            <td>${escapeHtml(x.assigned_to_name || 'Unassigned')}</td>
            <td>${Number(x.hours_open)}h <span class="notes-hint" style="margin:0;">/ target ${Number(x.service_target_hours)}h</span> ${Number(x.is_overdue) ? '<span class="badge badge-danger">OVERDUE</span>' : ''}</td>
            <td><button type="button" class="glass-btn btn-sm" onclick="openTicketHistory(${x.ticket_id})">History</button></td></tr>`).join('') : empty(7);
    }
    $('mhPager').innerHTML = mhPager(MH.page, MH.pages, 'mhGo');
}
function setMhView(v) { MH.view = v; MH.page = 1; loadMhDashboard(); }
function mhGo(p) { MH.page = p; loadMhDashboard(); }

/* ---- Inspections list ---- */
function inspReload() { MH.inspPage = 1; loadInspections(); }
function inspGo(p) { MH.inspPage = p; loadInspections(); }
async function loadInspections() {
    const tbody = $('inspTableBody');
    if (!tbody || !isStaffRole()) return;
    const qs = new URLSearchParams({ page: String(MH.inspPage) });
    const room = ($('inspRoom')?.value || '').trim(); if (room) qs.set('room_id', room);
    const st = mselGet('inspStatus').join(','); if (st) qs.set('status', st);
    const ty = mselGet('inspType').join(','); if (ty) qs.set('inspection_type', ty);
    const r = await api('inspections_list&' + qs.toString());
    if (!r.success) { tbody.innerHTML = `<tr><td colspan="8">${emptyState('circle-xmark', r.error || 'Could not load inspections')}</td></tr>`; return; }
    MH.inspPages = r.pages || 1; MH.inspPage = r.page || 1;
    tbody.innerHTML = (r.items || []).length ? r.items.map(i => `<tr>
        <td><b>#${i.inspection_id}</b></td><td>Room ${escapeHtml(i.room_id)}</td>
        <td>${escapeHtml(INSP_TYPES[i.inspection_type] || i.inspection_type)}</td>
        <td><span class="badge ${INSP_STATUS_BADGE[i.status] || 'badge-info'}">${escapeHtml(mhLabel(i.status).toUpperCase())}</span></td>
        <td>${i.outcome ? `<span class="badge ${INSP_OUT_BADGE[i.outcome] || 'badge-info'}">${escapeHtml(INSP_OUT_LABEL[i.outcome] || i.outcome)}</span>` : '—'}</td>
        <td>${escapeHtml(i.inspector_name || '—')}</td><td>${fmtDate(i.started_at)}</td>
        <td><button type="button" class="glass-btn btn-sm" onclick="openInspection(${i.inspection_id})">Open</button></td></tr>`).join('')
        : `<tr><td colspan="8">${emptyState('list-check', 'No inspections yet', 'Inspections appear here only after someone starts one.')}</td></tr>`;
    $('inspPager').innerHTML = mhPager(MH.inspPage, MH.inspPages, 'inspGo');
}

/* ---- Start an inspection ---- */
function openInspectionStart(type = '', room = '') {
    const admin = isAdminLike();
    const types = admin ? ['pre_occupancy', 'maintenance_request', 'follow_up', 'other'] : ['maintenance_request', 'follow_up', 'other'];
    mhOpen(`
        <h3><svg class="icon"><use href="#i-list-check"></use></svg> Start inspection</h3>
        <p class="notes-hint">Inspect a room only before it is used, when a tenant requested a repair, or for a follow-up. Starting twice for the same room and reason reopens the existing one.</p>
        <form class="stack-form" onsubmit="submitInspectionStart(event)">
            <div class="form-group"><label for="isRoom">Room ID *</label><input type="text" id="isRoom" required maxlength="40" value="${escapeHtml(room)}" placeholder="e.g. 101"></div>
            <div class="form-group"><label for="isType">Why is this room being inspected? *</label>
                <select id="isType">${types.map(t => `<option value="${t}" ${t === type ? 'selected' : ''}>${INSP_TYPES[t]}</option>`).join('')}</select></div>
            <div class="form-group"><label for="isRepair">Repair ticket number (needed for repair request / follow-up)</label><input type="number" id="isRepair" min="1" placeholder="e.g. 12"></div>
            <div class="form-group"><label for="isReason">Reason (needed for “Other”)</label><input type="text" id="isReason" maxlength="255"></div>
            <div class="notes-row"><button type="submit" class="btn btn-primary btn-sm">Start</button></div>
        </form>`);
}

async function submitInspectionStart(e) {
    e.preventDefault();
    const btn = e.submitter || e.target.querySelector('button[type="submit"]');
    const payload = { room_id: $('isRoom').value.trim(), inspection_type: $('isType').value, reason: $('isReason').value.trim() };
    const rid = parseInt($('isRepair').value, 10); if (rid) payload.repair_id = rid;
    setBtnLoading(btn, true, 'Starting...');
    const r = await api('inspections_create', payload, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not start inspection', 'danger'); return; }
    showToast(r.message || 'Inspection started', 'success');
    loadInspections(); loadMhDashboard();
    openInspection(r.id);
}

/* ---- Inspection screen (fill / view / correct) ---- */
async function openInspection(id) {
    mhOpen(mhLoading());
    const r = await api('inspections_get&id=' + encodeURIComponent(id));
    if (!r.success) { mhOpen(emptyState('circle-xmark', r.error || 'Could not load inspection')); return; }
    const i = r.inspection;
    let rows = r.results || [];
    if (i.status === 'in_progress') {
        const it = await api('inspection_items_list');
        rows = ((it && it.items) || []).map(x => ({ item_code: x.item_code, item_label: x.label, is_critical: x.is_critical, result: '', comment: '' }));
    }
    Object.assign(InspUI, { id: Number(id), insp: i, rows, history: r.history || [] });
    renderInspection('view');
}

function inspFormHtml(rows) {
    return `<div class="insp-list">${rows.map(r => `
        <div class="insp-row" data-code="${escapeHtml(r.item_code)}" data-label="${escapeHtml(r.item_label)}">
            <div class="insp-label">${escapeHtml(r.item_label)} ${Number(r.is_critical) ? '<span class="badge badge-danger">Critical</span>' : ''}</div>
            <select class="glass-select insp-res"><option value="">— choose —</option>
                ${Object.entries(INSP_RESULTS).map(([k, v]) => `<option value="${k}" ${r.result === k ? 'selected' : ''}>${v}</option>`).join('')}</select>
            <input type="text" class="insp-cmt" maxlength="500" placeholder="Comment (required if needs attention)" value="${escapeHtml(r.comment || '')}">
        </div>`).join('')}</div>`;
}

function renderInspection(mode) {
    const i = InspUI.insp, admin = isAdminLike();
    let html = `<h3><svg class="icon"><use href="#i-list-check"></use></svg> Inspection #${i.inspection_id} — Room ${escapeHtml(i.room_id)}</h3>
        <div class="note-meta">
            <span class="badge badge-info">${escapeHtml(INSP_TYPES[i.inspection_type] || i.inspection_type)}</span>
            <span class="badge ${INSP_STATUS_BADGE[i.status] || 'badge-info'}">${escapeHtml(mhLabel(i.status).toUpperCase())}</span>
            ${i.outcome ? `<span class="badge ${INSP_OUT_BADGE[i.outcome] || 'badge-info'}">${escapeHtml(INSP_OUT_LABEL[i.outcome] || i.outcome)}</span>` : ''}
            <span>${escapeHtml(i.inspector_name || '—')} • started ${fmtDate(i.started_at)}${i.completed_at ? ' • finished ' + fmtDate(i.completed_at) : ''}</span>
        </div>
        ${i.repair_id ? `<div class="notes-hint">Linked to repair ticket ${ticketCode(i.repair_id)}</div>` : ''}
        ${i.reason ? `<div class="notes-hint">Reason: ${escapeHtml(i.reason)}</div>` : ''}`;

    if (i.status === 'in_progress' || mode === 'correct') {
        const correcting = mode === 'correct';
        html += `<p class="notes-hint">${correcting ? 'Correcting keeps the original findings in history. A correction can place a room on hold but never releases one.' : 'Choose a result for every item.'}</p>
            ${inspFormHtml(InspUI.rows)}
            <div class="form-group" style="margin-top:12px;"><label for="inspFindings">Findings / notes</label>
                <textarea id="inspFindings" rows="3" maxlength="2000">${escapeHtml(i.findings || '')}</textarea></div>
            ${correcting ? `<div class="form-group"><label for="inspReason">Reason for correction *</label><input type="text" id="inspReason" maxlength="500"></div>` : ''}
            <div class="notes-row">
                ${correcting
                    ? `<button type="button" class="btn btn-warning btn-sm" onclick="submitInspectionCorrection(this)">Save correction</button><button type="button" class="glass-btn btn-sm" onclick="renderInspection('view')">Back</button>`
                    : `<button type="button" class="btn btn-primary btn-sm" onclick="submitInspectionComplete(this)">Complete inspection</button><button type="button" class="glass-btn btn-sm" onclick="askInspCancel()">Cancel inspection</button>`}
            </div>
            <div id="inspCancelRow" class="notes-row note-reason" style="display:none;">
                <input type="text" id="inspCancelReason" maxlength="500" placeholder="Reason for cancelling *">
                <button type="button" class="btn btn-danger btn-sm" onclick="submitInspectionCancel(this)">Confirm cancel</button>
            </div>`;
    } else if (i.status === 'completed') {
        html += `<div class="insp-list">${InspUI.rows.map(r => `<div class="insp-row view">
                <div class="insp-label">${escapeHtml(r.item_label)} ${Number(r.is_critical) ? '<span class="badge badge-danger">Critical</span>' : ''}</div>
                <span class="badge ${INSP_RES_BADGE[r.result] || 'badge-info'}">${escapeHtml(INSP_RESULTS[r.result] || r.result)}</span>
                <div class="notes-hint" style="margin:0;">${escapeHtml(r.comment || '')}</div></div>`).join('')}</div>
            ${i.findings ? `<div class="note-body" style="margin-top:10px;"><b>Findings:</b> ${escapeHtml(i.findings)}</div>` : ''}
            <div class="notes-row">
                ${admin ? `<button type="button" class="glass-btn btn-sm" onclick="renderInspection('correct')">Correct this inspection</button>` : ''}
                <button type="button" class="glass-btn btn-sm" onclick="openRoomHistory(this.dataset.room)" data-room="${escapeHtml(i.room_id)}">Room history</button>
            </div>`;
    } else {
        html += `<div class="notes-hint">This inspection was cancelled.</div>`;
    }
    html += `<h4 class="form-section-title" style="margin-top:16px;">History</h4><div class="note-history">${mhTimelineHtml(InspUI.history)}</div>`;
    $('mhContent').innerHTML = html;
    $('mhModal').classList.add('open');
}

function collectInspResults() {
    const out = []; let bad = null;
    document.querySelectorAll('#mhContent .insp-row').forEach(row => {
        const res = row.querySelector('.insp-res').value, cmt = row.querySelector('.insp-cmt').value.trim();
        if (!res) bad = bad || 'Choose a result for every checklist item.';
        else if (res === 'needs_attention' && cmt.length < 3) bad = bad || `Add a comment for “${row.dataset.label}” (needs attention).`;
        out.push({ item_code: row.dataset.code, result: res, comment: cmt });
    });
    return { out, bad };
}

async function submitInspectionComplete(btn) {
    const { out, bad } = collectInspResults();
    if (bad) { showToast(bad, 'danger'); return; }
    setBtnLoading(btn, true, 'Saving...');
    const r = await api('inspections_complete', { id: InspUI.id, results: out, findings: ($('inspFindings').value || '').trim() }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not complete inspection', 'danger'); return; }
    showToast(r.room_on_hold ? 'Critical issue found — the room is now on hold.' : 'Inspection completed', r.room_on_hold ? 'warning' : 'success');
    loadInspections(); loadMhDashboard();
    openInspection(InspUI.id);
}

function askInspCancel() { const row = $('inspCancelRow'); if (row) { row.style.display = 'flex'; $('inspCancelReason').focus(); } }
async function submitInspectionCancel(btn) {
    const reason = ($('inspCancelReason').value || '').trim();
    if (reason.length < 3) { showToast('Please enter a reason (at least 3 characters).', 'danger'); return; }
    setBtnLoading(btn, true, 'Saving...');
    const r = await api('inspections_cancel', { id: InspUI.id, reason }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not cancel', 'danger'); return; }
    showToast('Inspection cancelled', 'success');
    loadInspections(); loadMhDashboard();
    openInspection(InspUI.id);
}

async function submitInspectionCorrection(btn) {
    const { out, bad } = collectInspResults();
    if (bad) { showToast(bad, 'danger'); return; }
    const reason = ($('inspReason').value || '').trim();
    if (reason.length < 3) { showToast('Please enter a reason for the correction.', 'danger'); return; }
    setBtnLoading(btn, true, 'Saving...');
    const r = await api('inspections_correct', { id: InspUI.id, reason, results: out, findings: ($('inspFindings').value || '').trim() }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not correct', 'danger'); return; }
    showToast(r.message || 'Inspection corrected', 'success');
    loadInspections(); loadMhDashboard();
    openInspection(InspUI.id);
}

/* ---- Room history + release hold ---- */
async function openRoomHistory(roomId) {
    mhOpen(mhLoading());
    const r = await api('room_history&room_id=' + encodeURIComponent(roomId));
    if (!r.success) { mhOpen(emptyState('circle-xmark', r.error || 'Could not load room history')); return; }
    const rm = r.room;
    const canRelease = ['superadmin', 'system_admin'].includes(State.currentUser.role) && Number(rm.inspection_hold) === 1;
    let html = `<h3><svg class="icon"><use href="#i-bed"></use></svg> Room ${escapeHtml(rm.room_id)} — history</h3>
        <div class="note-meta"><span>${escapeHtml(rm.room_type || '')}</span>
            ${Number(rm.inspection_hold) === 1 ? '<span class="badge badge-danger">ON HOLD</span>' : '<span class="badge badge-approved">Ready</span>'}</div>
        ${Number(rm.inspection_hold) === 1 ? `<div class="notes-hint">${escapeHtml(rm.hold_reason || '')} • since ${fmtDate(rm.hold_set_at)}</div>` : ''}
        <div class="notes-hint">${rm.last_inspected_at ? `Last inspected ${fmtDate(rm.last_inspected_at)} (${escapeHtml(INSP_OUT_LABEL[rm.last_inspection_outcome] || rm.last_inspection_outcome || '')})` : 'Never inspected'}</div>
        <div class="notes-row"><button type="button" class="btn btn-primary btn-sm" onclick="openInspectionStart('', this.dataset.room)" data-room="${escapeHtml(rm.room_id)}">Start inspection</button></div>`;
    if (canRelease) {
        html += `<div class="notes-row note-reason"><input type="text" id="holdReason" maxlength="500" placeholder="Reason for releasing the hold *">
            <button type="button" class="btn btn-warning btn-sm" onclick="submitReleaseHold(this.dataset.room, this)" data-room="${escapeHtml(rm.room_id)}">Release hold</button></div>
            <div class="notes-hint">A release needs a newer inspection with no critical finding.</div>`;
    }
    html += `<h4 class="form-section-title" style="margin-top:14px;">Inspections</h4>` + ((r.inspections || []).map(i => `
        <div class="note-rev"><div class="note-meta"><b>#${i.inspection_id}</b><span>${escapeHtml(INSP_TYPES[i.inspection_type] || i.inspection_type)}</span>
            <span class="badge ${INSP_STATUS_BADGE[i.status] || 'badge-info'}">${escapeHtml(mhLabel(i.status))}</span>
            ${i.outcome ? `<span class="badge ${INSP_OUT_BADGE[i.outcome] || 'badge-info'}">${escapeHtml(INSP_OUT_LABEL[i.outcome] || i.outcome)}</span>` : ''}
            <span>${escapeHtml(i.inspector_name || '—')} • ${fmtDate(i.started_at)}</span>
            <button type="button" class="glass-btn btn-sm" onclick="openInspection(${i.inspection_id})">Open</button></div></div>`).join('') || '<div class="notes-hint">No inspections yet.</div>');
    html += `<h4 class="form-section-title" style="margin-top:14px;">Repair tickets</h4>` + ((r.repairs || []).map(t => `
        <div class="note-rev"><div class="note-meta"><b>${ticketCode(t.ticket_id)}</b><span>${escapeHtml(t.category || '')}</span><span>${escapeHtml(t.urgency || '')}</span>
            <span class="badge badge-info">${escapeHtml(t.status)}</span><span>${fmtDate(t.created_at)}</span>
            <button type="button" class="glass-btn btn-sm" onclick="openTicketHistory(${t.ticket_id})">History</button></div></div>`).join('') || '<div class="notes-hint">No repair tickets.</div>');
    html += `<h4 class="form-section-title" style="margin-top:14px;">Recent events</h4><div class="note-history">${mhTimelineHtml((r.events || []).map(e => ({ ...e, action: `${e.entity} ${mhLabel(e.action)}` })))}</div>`;
    mhOpen(html);
}

async function submitReleaseHold(roomId, btn) {
    const reason = ($('holdReason').value || '').trim();
    if (reason.length < 3) { showToast('Please enter a reason (at least 3 characters).', 'danger'); return; }
    setBtnLoading(btn, true, 'Saving...');
    const r = await api('rooms_release_hold', { room_id: roomId, reason }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not release hold', 'danger'); return; }
    showToast(r.message || 'Hold released', 'success');
    loadMhDashboard();
    openRoomHistory(roomId);
}

/* ---- Repair tickets: allowed steps, status modal, history ---- */
/* ---- Repairman rating (tenant, 1-5 stars, after a ticket is resolved) ---- */
const RateUI = { id: null, value: 0 };
function starsText(n) { n = Math.max(0, Math.min(5, Number(n) || 0)); return '★'.repeat(n) + '☆'.repeat(5 - n); }

function openRateModal(id) {
    const t = State.repairs.find(x => String(x.id) === String(id));
    RateUI.id = Number(id); RateUI.value = t && t.rating ? Number(t.rating) : 0;
    mhOpen(`<h3><svg class="icon"><use href="#i-wrench"></use></svg> Rate the repairman — ${ticketCode(id)}</h3>
        <p class="notes-hint">${t && t.assigned_to_name ? 'Repair done by ' + escapeHtml(t.assigned_to_name) + '. ' : ''}How was the work? 1 = poor, 5 = excellent.</p>
        <div class="star-row" id="starRow">${[1, 2, 3, 4, 5].map(n => `<button type="button" class="star-btn" data-n="${n}" aria-label="${n} star${n > 1 ? 's' : ''}" onclick="setRateStar(${n})">★</button>`).join('')}</div>
        <form class="stack-form" onsubmit="submitRating(event)">
            <div class="form-group"><label for="rateComment">Comment (optional)</label>
                <textarea id="rateComment" rows="3" maxlength="500">${escapeHtml((t && t.rating_comment) || '')}</textarea></div>
            <div class="notes-row"><button type="submit" class="btn btn-primary btn-sm">Submit rating</button></div>
        </form>`);
    setRateStar(RateUI.value);
}

function setRateStar(n) {
    RateUI.value = Number(n) || 0;
    document.querySelectorAll('#starRow .star-btn').forEach(b => b.classList.toggle('on', Number(b.dataset.n) <= RateUI.value));
}

async function submitRating(e) {
    e.preventDefault();
    if (RateUI.value < 1) { showToast('Tap a star from 1 to 5 first.', 'danger'); return; }
    const btn = e.submitter || e.target.querySelector('button[type="submit"]');
    setBtnLoading(btn, true, 'Saving...');
    const r = await api('repairs_rate', { id: RateUI.id, rating: RateUI.value, comment: ($('rateComment').value || '').trim() }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Could not save rating', 'danger'); return; }
    showToast(r.message || 'Thank you for your rating!', 'success');
    closeMhModal();
    refreshAll();
}

function allowedRepairNext(t) {
    const role = State.currentUser.role, myId = parseInt(State.currentUser.id, 10);
    const admin = isAdminLike();
    const assignee = t.assigned_to == myId, reporter = t.reported_by == myId;
    const free = role === 'repairman' && !t.assigned_to; // any repairman may take an unassigned ticket
    return (REPAIR_TRANSITIONS[t.status] || []).filter(to => {
        if (to === 'CANCELLED') return admin || (reporter && t.status === 'PENDING');
        return admin || (role === 'repairman' && (assignee || reporter || free));
    });
}

function openTicketStatusModal(id, status, need) {
    const resolve = need === 'resolve';
    mhOpen(`<h3><svg class="icon"><use href="#i-wrench"></use></svg> ${resolve ? 'Resolve' : 'Cancel'} ${ticketCode(id)}</h3>
        <form class="stack-form" onsubmit="submitTicketStatusForm(event, ${Number(id)}, this.dataset.status, '${need}')" data-status="${escapeHtml(status)}">
            <div class="form-group"><label for="tsText">${resolve ? 'What was done? (optional)' : 'Reason (optional)'}</label>
                <textarea id="tsText" rows="3" maxlength="${resolve ? 2000 : 500}"></textarea></div>
            <div class="notes-row"><button type="submit" class="btn ${resolve ? 'btn-success' : 'btn-danger'} btn-sm">${resolve ? 'Mark resolved' : 'Cancel ticket'}</button></div>
        </form>`);
    const t = $('tsText'); if (t) t.focus();
}

async function submitTicketStatusForm(e, id, status, need) {
    e.preventDefault();
    const text = ($('tsText').value || '').trim();
    const extra = need === 'resolve' ? { work_performed: text } : { comment: text };
    const btn = e.submitter || e.target.querySelector('button[type="submit"]');
    setBtnLoading(btn, true, 'Saving...');
    const ok = await submitTicketStatus(id, status, extra);
    setBtnLoading(btn, false);
    if (ok) closeMhModal();
}

async function submitTicketStatus(id, status, extra) {
    const r = await api('repairs_transition', { id: Number(id), status, ...extra }, 'POST');
    if (r.success) {
        showToast(`Ticket ${id} → ${status}`, 'success');
        await refreshAll(); loadMhDashboard();
        return true;
    }
    showToast(r.error || 'Failed', 'danger');
    renderRepairs();
    return false;
}

async function openTicketHistory(id) {
    mhOpen(mhLoading());
    const r = await api('repairs_history&id=' + encodeURIComponent(id));
    if (!r.success) { mhOpen(emptyState('circle-xmark', r.error || 'Could not load ticket history')); return; }
    const t = r.ticket;
    mhOpen(`<h3><svg class="icon"><use href="#i-wrench"></use></svg> ${ticketCode(t.id)} — Room ${escapeHtml(t.room)}</h3>
        <div class="note-meta"><span class="badge badge-info">${escapeHtml(t.status)}</span><span>${escapeHtml(t.category || '')}</span><span>${escapeHtml(t.urgency || '')} (target ${Number(t.service_target_hours)}h)</span></div>
        <div class="note-body">${escapeHtml(t.description)}</div>
        <div class="notes-hint">Reported by ${escapeHtml(t.reporter_name || '—')} • ${fmtDate(t.created_at)} • Assigned to ${escapeHtml(t.assigned_to_name || 'nobody yet')}</div>
        ${t.work_performed ? `<div class="notes-hint">Work performed: ${escapeHtml(t.work_performed)}</div>` : ''}
        ${r.rating ? `<div class="notes-hint">Tenant rating: <span class="rating-stars">${starsText(r.rating)}</span> ${escapeHtml(r.rating_comment || '')}</div>` : ''}
        <h4 class="form-section-title" style="margin-top:14px;">Timeline</h4><div class="note-history">${mhTimelineHtml(r.timeline)}</div>`);
}


function closeUserProfileModal() {
    $('userProfileModal').classList.remove('open');
    State.viewingUserId = null;
}

/* ---- Warnings (three strikes, Super Admin) ---- */
function strikePips(count, limit) {
    const n = Math.min(count || 0, limit);
    let pips = '';
    for (let i = 0; i < limit; i++) pips += `<i class="${i < n ? 'on' : ''}"></i>`;
    return `<span class="strike-pips ${n >= limit ? 'max' : ''}" aria-hidden="true">${pips}</span>`;
}

function renderWarningsBlock(r) {
    const u = r.user;
    const lim = r.warning_limit || 3;
    const list = r.warnings || [];
    if (!list.length && !(u.warning_count > 0)) {
        return `<div style="margin-top:16px;font-size:12px;color:var(--text-muted);">${strikePips(0, lim)} &nbsp;No warnings on record.</div>`;
    }
    const canEdit = !!r.can_suspend;
    const rows = list.map(w => {
        const active = w.status === 'active';
        const tag = active ? '' : `<span class="badge badge-pending" style="margin-left:6px;">${w.status === 'removed' ? 'REMOVED' : 'CLEARED'}</span>`;
        return `<div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start;padding:8px 12px;background:var(--bg-input);border-radius:8px;font-size:12px;${active ? '' : 'opacity:.6;'}">
            <span style="min-width:0;"><b style="white-space:normal;">${escapeHtml(w.reason)}</b>${tag}<br>
                <span style="color:var(--text-muted);">${fmtDate(w.issued_at)}${w.issued_by_name ? ' • by ' + escapeHtml(w.issued_by_name) : ''}</span></span>
            ${(canEdit && active) ? `<button class="btn btn-sm" onclick="removeWarning(${w.warning_id}, ${u.user_id}, this)">Remove</button>` : ''}
        </div>`;
    }).join('');
    return `<div style="margin-top:16px;">
        <div style="font-weight:700;margin-bottom:8px;">Warnings ${strikePips(u.warning_count, lim)} <span style="font-weight:400;font-size:12px;color:var(--text-muted);">${u.warning_count || 0} of ${lim}</span></div>
        <div style="display:flex;flex-direction:column;gap:6px;">${rows}</div>
    </div>`;
}

async function warnAccount(userId, btn) {
    const reason = ($('warnReason').value || '').trim();
    if (reason.length < 5) { showToast('Please state the reason (at least 5 characters)', 'warning'); return; }
    if (!confirm('Issue this warning? The person will be notified, and the third warning suspends the account automatically.')) return;
    setBtnLoading(btn, true, 'Issuing...');
    try {
        const r = await api('user_warn', { id: userId, reason }, 'POST');
        if (r.success) {
            showToast(r.message, r.suspended ? 'danger' : 'success');
            if (r.suspended) {
                closeUserProfileModal();
                if (State.activeTab === 'suspensions') loadSuspensions();
                await refreshAll();
            } else {
                await openUserProfile(userId);
            }
        } else {
            showToast(r.error || 'Failed to issue warning', 'danger');
        }
    } finally { setBtnLoading(btn, false); }
}

async function removeWarning(warningId, userId, btn) {
    if (!confirm('Remove this warning? It stays in the history but no longer counts toward suspension.')) return;
    setBtnLoading(btn, true, 'Removing...');
    try {
        const r = await api('warning_remove', { warning_id: warningId }, 'POST');
        if (r.success) {
            showToast('Warning removed', 'success');
            await openUserProfile(userId);
        } else {
            showToast(r.error || 'Failed to remove warning', 'danger');
        }
    } finally { setBtnLoading(btn, false); }
}

/* ---- Suspensions (Super Admin) ---- */
async function suspendAccount(userId, btn) {
    const reason = ($('suspendReason').value || '').trim();
    if (reason.length < 5) { showToast('Please state the reason (at least 5 characters)', 'warning'); return; }
    if (!confirm('Suspend this account? They will be signed out and cannot log in until reinstated.')) return;
    setBtnLoading(btn, true, 'Suspending...');
    try {
        const r = await api('user_suspend', { id: userId, reason }, 'POST');
        if (r.success) {
            showToast('Account suspended', 'success');
            closeUserProfileModal();
            if (State.activeTab === 'suspensions') loadSuspensions();
            await refreshAll();
        } else {
            showToast(r.error || 'Failed to suspend', 'danger');
        }
    } finally { setBtnLoading(btn, false); }
}

async function reinstateAccount(userId, btn) {
    if (!confirm('Reinstate this account? They will be able to sign in again.')) return;
    setBtnLoading(btn, true, 'Reinstating...');
    try {
        const r = await api('user_reinstate', { id: userId }, 'POST');
        if (r.success) {
            showToast('Account reinstated', 'success');
            closeUserProfileModal();
            if (State.activeTab === 'suspensions') loadSuspensions();
            await refreshAll();
        } else {
            showToast(r.error || 'Failed to reinstate', 'danger');
        }
    } finally { setBtnLoading(btn, false); }
}

async function loadSuspensions() {
    const tbody = $('suspendedTableBody');
    if (!tbody) return;
    const r = await api('suspended_list');
    if (!r.success) {
        tbody.innerHTML = `<tr><td colspan="5">${emptyState('circle-xmark', 'Could not load suspensions', r.error || '')}</td></tr>`;
        return;
    }
    State._suspended = r.suspended;
    renderSuspended();
    runSuspendSearch();
}

function renderSuspended() {
    const tbody = $('suspendedTableBody'); if (!tbody) return;
    const all = State._suspended || [];
    const roles = new Map(), by = new Set();
    all.forEach(u => { roles.set(u.role, roleLabel(u.role)); if (u.suspended_by_name) by.add(u.suspended_by_name); });
    mselSync('susRole', [...roles.entries()].sort((x, y) => x[1].localeCompare(y[1])));
    mselSync('susBy', [...by].sort().map(n => [n, n]));
    const q = ($('susSearch')?.value || '').toLowerCase().trim();
    const rs = mselGet('susRole'), bs = mselGet('susBy'), wh = mselGet('susWhen'), from = $('susFrom')?.value || '', to = $('susTo')?.value || '';
    const daysAgo = (u) => Math.floor((Date.now() - new Date(String(u.suspended_at || '').replace(' ', 'T')).getTime()) / 86400000);
    const list = all.filter(u => {
        const day = String(u.suspended_at || '').slice(0, 10);
        return (!q || [u.name, u.code, u.reason].some(v => String(v || '').toLowerCase().includes(q)))
            && (!rs.length || rs.includes(u.role)) && (!bs.length || bs.includes(u.suspended_by_name))
            && (!wh.length || wh.some(w => w === 'old' ? daysAgo(u) > 30 : daysAgo(u) <= Number(w)))
            && (!from || day >= from) && (!to || (day && day <= to));
    });
    const note = $('susCount'); if (note) note.textContent = all.length ? `Showing ${list.length} of ${all.length} suspended` : '';
    if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="5">${all.length ? emptyState('magnifying-glass', 'No suspended accounts match', 'Try clearing a filter.') : emptyState('circle-check', 'No suspended accounts', 'Everyone currently has access.')}</td></tr>`;
        return;
    }
    tbody.innerHTML = list.map(u => `
        <tr>
            <td><b>${escapeHtml(u.name)}</b><br><span style="font-size:11px;color:var(--text-muted);">${escapeHtml(u.code)}</span></td>
            <td>${escapeHtml(roleWithSpecialty(u.role, u.specialty))}</td>
            <td style="max-width:280px;white-space:normal;">${escapeHtml(u.reason || '—')}</td>
            <td>${fmtDate(u.suspended_at)}<br><span style="font-size:11px;color:var(--text-muted);">${u.suspended_by_name ? 'by ' + escapeHtml(u.suspended_by_name) : ''}</span></td>
            <td style="white-space:nowrap;">
                <button class="btn btn-sm" onclick="openUserProfile(${u.id})">View</button>
                <button class="btn btn-warning btn-sm" onclick="reinstateAccount(${u.id}, this)">Reinstate</button>
            </td>
        </tr>`).join('');
}

let _susFindSeq = 0;
async function runSuspendSearch() {
    const q = ($('suspendSearch').value || '').trim();
    const roles = mselGet('susFindRole'), warns = mselGet('susFindWarn');
    const box = $('suspendSearchResults'), note = $('susFindCount');
    if (note) note.textContent = '';
    if (q.length < 2 && !roles.length && !warns.length) {
        box.innerHTML = `<div style="font-size:12px;color:var(--text-tertiary);">Type at least 2 letters, or pick a role or warning count to browse accounts.</div>`;
        return;
    }
    const seq = ++_susFindSeq;                               // a slower, older answer must never overwrite a newer one
    const r = await api('suspend_search&q=' + encodeURIComponent(q) + '&role=' + encodeURIComponent(roles.join(',')) + '&warnings=' + encodeURIComponent(warns.join(',')));
    if (seq !== _susFindSeq) return;
    if (!r.success) { box.innerHTML = `<div style="font-size:12px;color:var(--danger);">${escapeHtml(r.error || 'Search failed')}</div>`; return; }
    if (!r.users.length) { box.innerHTML = `<div style="font-size:12px;color:var(--text-tertiary);">No matching active accounts.</div>`; return; }
    if (note) note.textContent = `Showing ${r.users.length}${r.more ? '+' : ''} account${r.users.length === 1 ? '' : 's'}${r.more ? ' (narrow the search to see the rest)' : ''}`;
    box.innerHTML = r.users.map(u => `
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;padding:8px 12px;background:var(--bg-input);border-radius:8px;font-size:13px;">
            <span><b>${escapeHtml(u.name)}</b> • ${escapeHtml(u.code)} • ${escapeHtml(roleWithSpecialty(u.role, u.specialty))}
                • ${strikePips(+u.warning_count || 0, 3)} <span style="color:var(--text-muted);">${+u.warning_count || 0}/3</span></span>
            <button class="btn btn-danger btn-sm" onclick="openUserProfile(${u.id})">Warn / Suspend…</button>
        </div>`).join('');
}
const debouncedSuspendSearch = debounce(runSuspendSearch);

async function unlockAccount(userId, btn) {
    if (!confirm('Unlock this account? They will be able to sign in again.')) return;
    setBtnLoading(btn, true, 'Unlocking...');
    try {
        const r = await api('auth_unlock_account', { id: userId }, 'POST');
        if (r.success) {
            showToast('Account unlocked successfully', 'success');
            closeUserProfileModal();
            await refreshAll();
        } else {
            showToast(r.error || 'Failed to unlock', 'danger');
        }
    } finally {
        setBtnLoading(btn, false);
    }
}

/* ---- Dashboard ---- */
function renderDashboardStats() {
    const c = $('dashStats');
    if (!c) return;

    const totalRooms = State.rooms.length;
    const totalBeds = State.rooms.reduce((sum, r) => sum + Number(r.capacity), 0);
    const occupied = State.rooms.reduce((sum, r) => sum + Number(r.occupied), 0);
    const pending = State.applications.filter(a => a.status === 'PENDING').length;
    const active = State.applications.filter(a => a.status === 'APPROVED').length;
    const open = State.repairs.filter(r => r.status !== 'RESOLVED' && r.status !== 'CANCELLED').length;
    const unpaid = State.bills.filter(b => b.status !== 'PAID').length;
    const totalDeposits = Object.values(State.deposits).reduce((sum, v) => sum + Number(v), 0);
    const pendingPays = State.pendingPayments.length;

    const isAdmin = isAdminLike();
    const isTenant = State.currentUser.role === 'tenant';
    const isRepairman = State.currentUser.role === 'repairman';

    const cards = [];

    if (isAdmin) {
        cards.push(`<div class="stat-card accent clickable" onclick="switchTab('occupancy')"><span class="stat-label">Total Rooms</span><span class="stat-value">${totalRooms}</span></div>`);
        cards.push(`<div class="stat-card success clickable" onclick="switchTab('occupancy')"><span class="stat-label">Occupied / Beds</span><span class="stat-value">${occupied}/${totalBeds}</span></div>`);
        cards.push(`<div class="stat-card warning clickable" onclick="switchTab('apply')"><span class="stat-label">Pending Apps</span><span class="stat-value">${pending}</span></div>`);
        cards.push(`<div class="stat-card purple clickable" onclick="switchTab('billing')"><span class="stat-label">Active Tenants</span><span class="stat-value">${active}</span></div>`);
        cards.push(`<div class="stat-card danger clickable" onclick="switchTab('maintenance')"><span class="stat-label">Open Repairs</span><span class="stat-value">${open}</span></div>`);
        cards.push(`<div class="stat-card clickable" onclick="switchTab('billing')"><span class="stat-label">Unpaid Bills</span><span class="stat-value">${unpaid}</span></div>`);
        cards.push(`<div class="stat-card accent clickable" onclick="switchTab('history')"><span class="stat-label">Deposits Held</span><span class="stat-value">${peso(totalDeposits)}</span></div>`);
        if (State.disabledUsers.length) {
            cards.push(`<div class="stat-card danger clickable" onclick="switchTab('approvals')"><span class="stat-label">Disabled Accounts</span><span class="stat-value">${State.disabledUsers.length}</span></div>`);
        }
        if (pendingPays > 0) {
            cards.push(`<div class="stat-card warning clickable" onclick="switchTab('history')"><span class="stat-label">Pending Payments</span><span class="stat-value">${pendingPays}</span></div>`);
        }
    } else if (isTenant) {
        const myDeposit = State.deposits[String(State.currentUser.id)] || 0;
        const myApps = State.applications.filter(a => a.student_id === State.currentUser.id);
        const myUnpaid = State.bills.filter(b => b.tenant_id === State.currentUser.id && b.status !== 'PAID').length;
        cards.push(`<div class="stat-card accent clickable" onclick="switchTab('apply')"><span class="stat-label">My Applications</span><span class="stat-value">${myApps.length}</span></div>`);
        cards.push(`<div class="stat-card warning clickable" onclick="switchTab('billing')"><span class="stat-label">Unpaid Bills</span><span class="stat-value">${myUnpaid}</span></div>`);
        cards.push(`<div class="stat-card purple clickable" onclick="switchTab('history')"><span class="stat-label">Deposit Balance</span><span class="stat-value">${peso(myDeposit)}</span></div>`);
        cards.push(`<div class="stat-card success clickable" onclick="switchTab('receipts')"><span class="stat-label">Receipts</span><span class="stat-value">${myApps.filter(a => a.status === 'APPROVED').length}</span></div>`);
    } else if (isRepairman) {
        const myTickets = State.repairs.filter(r => r.assigned_to == State.currentUser.id);
        const myOpen = myTickets.filter(r => r.status !== 'RESOLVED' && r.status !== 'CANCELLED').length;
        const myResolved = myTickets.filter(r => r.status === 'RESOLVED').length;
        cards.push(`<div class="stat-card warning clickable" onclick="switchTab('maintenance')"><span class="stat-label">My Open Tickets</span><span class="stat-value">${myOpen}</span></div>`);
        cards.push(`<div class="stat-card success clickable" onclick="switchTab('maintenance')"><span class="stat-label">Resolved by Me</span><span class="stat-value">${myResolved}</span></div>`);
        cards.push(`<div class="stat-card accent clickable" onclick="switchTab('maintenance')"><span class="stat-label">Total Assigned</span><span class="stat-value">${myTickets.length}</span></div>`);
    } else {
        cards.push(`<div class="stat-card danger clickable" onclick="switchTab('maintenance')"><span class="stat-label">Open Repairs</span><span class="stat-value">${open}</span></div>`);
        cards.push(`<div class="stat-card accent clickable" onclick="switchTab('occupancy')"><span class="stat-label">Total Rooms</span><span class="stat-value">${totalRooms}</span></div>`);
    }

    c.innerHTML = cards.join('');
}

function getPaymentNotices() {
    const notices = [];
    const isAdmin = isAdminLike();
    const list = isAdmin
        ? State.applications.filter(a => a.status === 'APPROVED')
        : State.applications.filter(a => a.status === 'APPROVED' && a.student_id === State.currentUser.id);
    const curMonth = todayISO().slice(0, 7);

    // Unpaid bills. A bill already includes the rent, so it replaces the plain rent notice for that tenant.
    const billTenants = new Set();
    State.bills.filter(b => b.status !== 'PAID' && (isAdmin || b.tenant_id === State.currentUser.id)).forEach(b => {
        billTenants.add(b.tenant_id);
        if (State.payments.some(p => String(p.bill_id) === String(b.id) && p.status === 'PENDING')) return; // waiting for approval
        if (!b.due_date) return;
        const d = daysBetween(b.due_date, todayISO());
        const who = isAdmin ? `: ${b.tenant_name}` : '';
        const sub = `${billCode(b.id)} • Room ${b.room_id} — ${peso(b.total)} due ${b.due_date}`;
        const base = { sub, link: 'billing', tenantId: b.tenant_id, payType: 'rent' };
        if (d < 0) notices.push({ ...base, type: 'overdue', title: `Bill overdue (${Math.abs(d)}d)${who}` });
        else if (d === 0) notices.push({ ...base, type: 'overdue', title: `Bill due today${who}` });
        else if (d <= CONFIG.DUE_SOON_DAYS) notices.push({ ...base, type: 'due-soon', title: `Bill due in ${d}d${who}` });
    });

    list.forEach(app => {
        // Newly approved tenant who has not paid the security deposit yet.
        const depositNeeded = Number(app.deposit_amount) > 0 && !State.payments.some(p =>
            p.tenant_id === app.student_id && p.payment_type === 'deposit' &&
            (p.status === 'PAID' || p.status === 'PENDING')
        );
        if (depositNeeded) {
            notices.push({
                type: 'overdue', title: `Payment Required: ${app.student_name}`,
                sub: `Room ${app.room_id} — ${peso(app.deposit_amount)} security deposit to secure your room`,
                link: 'history', tenantId: app.student_id, payType: 'deposit'
            });
        }

        if (billTenants.has(app.student_id)) return; // covered by the bill notice above
        if (!app.due_date) return;
        const dLeft = daysBetween(app.due_date, todayISO());

        const hasPaymentThisMonth = State.payments.some(p =>
            p.tenant_id === app.student_id &&
            p.payment_type !== 'deposit' && p.payment_type !== 'deposit_used' &&
            (p.status === 'PAID' || p.status === 'PENDING') &&
            p.payment_date?.startsWith(curMonth)
        );
        if (hasPaymentThisMonth) return;

        const hasPaidBill = State.bills.some(b =>
            b.tenant_id === app.student_id &&
            b.period === curMonth &&
            b.status === 'PAID'
        );
        if (hasPaidBill) return;

        if (dLeft < 0) notices.push({ type: 'overdue', title: `Overdue (${Math.abs(dLeft)}d): ${app.student_name}`, sub: `Room ${app.room_id} — ${peso(app.monthly_rate)} due ${app.due_date}`, link: 'history', tenantId: app.student_id, payType: 'rent' });
        else if (dLeft === 0) notices.push({ type: 'overdue', title: `Due Today: ${app.student_name}`, sub: `Room ${app.room_id} — ${peso(app.monthly_rate)} due TODAY`, link: 'history', tenantId: app.student_id, payType: 'rent' });
        else if (dLeft <= CONFIG.DUE_SOON_DAYS) notices.push({ type: 'due-soon', title: `Due in ${dLeft}d: ${app.student_name}`, sub: `Room ${app.room_id} — ${peso(app.monthly_rate)} due ${app.due_date}`, link: 'history', tenantId: app.student_id, payType: 'rent' });
    });
    return notices;
}

function renderPaymentNotices() {
    const notices = getPaymentNotices();
    const isAdmin = isAdminLike();
    const html = notices.map(n => `
        <div class="due-notice ${n.type} clickable" role="button" tabindex="0"
             onclick="payFromNotice(${Number(n.tenantId) || 0}, '${n.payType || 'rent'}')"
             onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();payFromNotice(${Number(n.tenantId) || 0}, '${n.payType || 'rent'}');}">
            <svg class="icon"><use href="#i-${n.type === 'overdue' ? 'circle-exclamation' : 'clock'}"></use></svg>
            <div class="due-notice-info">
                <div class="title">${escapeHtml(n.title)}</div>
                <div class="sub">${escapeHtml(n.sub)}</div>
            </div>
            <span class="due-pay-cta">${isAdmin ? 'Record payment' : 'Pay now'}</span>
        </div>`).join('');

    const dash = $('dueNoticesContainer');
    if (dash) dash.innerHTML = notices.length ? `<h3 class="section-heading"><svg class="icon"><use href="#i-bell"></use></svg> Payment Notifications (${notices.length})</h3>${html}` : '';

    const pay = $('paymentNoticesContainer');
    if (pay) pay.innerHTML = notices.length ? `<div style="margin-bottom:16px;">${html}</div>` : '';

    updatePaymentBadge(notices.length);
}

/* ---- Who lives where (staff only): approved applications grouped by room, plus the tenant filters built from them ---- */
function roomOccupantsMap() {
    const map = new Map();
    if (!isAdminLike()) return map;                       // tenants never see other tenants' names
    (State.applications || []).forEach(a => {
        if (a.status !== 'APPROVED') return;
        const k = String(a.room_id);
        if (!map.has(k)) map.set(k, []);
        map.get(k).push(a);
    });
    map.forEach(list => list.sort((x, y) => String(x.selected_bed || '').localeCompare(String(y.selected_bed || ''), undefined, { numeric: true })));
    return map;
}
function syncRoomTenantFilters() {
    const seen = new Map();
    if (isAdminLike()) (State.applications || []).forEach(a => {
        if (a.status === 'APPROVED' && !seen.has(String(a.student_id))) seen.set(String(a.student_id), `${a.student_name} (${a.student_code || a.student_id})`);
    });
    const opts = [...seen.entries()].sort((x, y) => x[1].localeCompare(y[1]));
    ['occTenant', 'appRoomTenant', 'adminRoomTenant'].forEach(id => { if ($(id)) mselSync(id, opts); });
}
function roomOccHtml(list, max) {
    if (!list || !list.length) return '';
    const shown = list.slice(0, max || 3).map(a => escapeHtml(a.student_name)).join(', ');
    return shown + (list.length > (max || 3) ? ` +${list.length - (max || 3)} more` : '');
}
/** Search text / tenant ticks / "with tenants or empty" tick, applied to one room. */
function roomOccMatch(room, occ, q, tenantIds, hasSel) {
    const list = occ.get(String(room.id)) || [];
    if (tenantIds.length && !list.some(a => tenantIds.includes(String(a.student_id)))) return false;
    if (hasSel.length) {
        const ok = hasSel.some(v => v === 'has' ? list.length > 0 : v === 'empty' ? list.length === 0 : v === 'full' ? room.capacity - room.occupied <= 0 : false);
        if (!ok) return false;
    }
    if (!q) return true;
    return String(room.id).toLowerCase().includes(q) || String(room.type || '').toLowerCase().includes(q)
        || list.some(a => String(a.student_name || '').toLowerCase().includes(q) || String(a.student_code || '').toLowerCase().includes(q));
}

function adminRoomClear() {
    const s = $('adminRoomSearch'); if (s) s.value = '';
    ['adminRoomTenant', 'adminRoomPick', 'adminRoomLayout', 'adminRoomBeds', 'adminRoomTaken', 'adminRoomOcc', 'adminRoomState'].forEach(mselReset);
    resetRoomPriceFilter('adminRoom');                    // also re-renders the table
}

function occClear() { const s = $('occSearch'); if (s) s.value = ''; ['occStatus', 'occRoom', 'occLayout', 'occBeds', 'occTaken', 'occTenant', 'occHas'].forEach(mselReset); renderOccupancyGrid(); }

function renderOccupancyGrid() {
    const g = $('occupancyGrid');
    if (!g) return;
    fillRoomFilters();

    if (!State.rooms.length) {
        g.innerHTML = emptyState('building-user', 'No rooms yet', 'Add rooms from the Landing editor.');
        return;
    }
    syncRoomTenantFilters();
    const occ = roomOccupantsMap();
    const q = ($('occSearch')?.value || '').toLowerCase().trim(), sts = mselGet('occStatus'), bs = mselGet('occRoom');
    const tn = mselGet('occTenant'), hs = mselGet('occHas'), ls = mselGet('occLayout'), obd = mselGet('occBeds'), otk = mselGet('occTaken');
    const rows = State.rooms.map(r => {
        const avail = r.capacity - r.occupied;
        let cls = 'available', lbl = `${avail} bed${avail !== 1 ? 's' : ''} free`;
        if (r.status === 'maintenance') { cls = 'maintenance'; lbl = 'Maintenance'; }
        else if (avail === 0) { cls = 'full'; lbl = 'Full'; }
        else if (r.occupied > 0) { cls = 'occupied'; lbl = `${r.occupied}/${r.capacity} occupied`; }
        return { r, cls, lbl };
    }).filter(x => roomOccMatch(x.r, occ, q, tn, hs)
        && (!sts.length || sts.includes(x.cls)) && (!bs.length || bs.includes(String(x.r.id))) && roomLayoutMatch(x.r, ls) && roomBedsMatch(x.r, obd, otk));

    const note = $('occCount'); if (note) note.textContent = `Showing ${rows.length} of ${State.rooms.length} rooms`;
    g.innerHTML = rows.length ? rows.map(x => `<div class="occ-card ${x.cls}" onclick="openRoomDetail('${x.r.id}')">
            <div class="room-num">#${escapeHtml(x.r.id)}</div>
            <div class="room-class-tag">${escapeHtml(roomLayoutLabel(x.r))}</div>
            <div class="room-info">${escapeHtml(x.lbl)}</div>
            ${occ.size ? `<div class="room-tenants" title="Tenants in this room">${occ.get(String(x.r.id)) ? roomOccHtml(occ.get(String(x.r.id)), 3) : '<span class="room-tenants-none">No tenants</span>'}</div>` : ''}
        </div>`).join('') : emptyState('building-user', 'No rooms match', 'Try clearing a filter.');
}

function renderAppRoomCatalog() {
    const g = $('appRoomCatalogGrid');
    if (!g) return;

    ensureRoomPriceFilter('appRoom');
    fillRoomFilters();
    syncRoomTenantFilters();
    const occ = isAdminLike() ? roomOccupantsMap() : new Map();   // tenants never see who else lives in a room
    const search = ($('appRoomSearch')?.value || '').toLowerCase().trim();
    const filter = mselGet('appRoomFilter'), bsel = mselGet('appRoomPick'), tsel = mselGet('appRoomTenant'), lsel = mselGet('appRoomLayout'), abd = mselGet('appRoomBeds'), atk = mselGet('appRoomTaken');

    const list = State.rooms.filter(r => {
        const m = roomOccMatch(r, occ, search, tsel, []);
        const avail = r.capacity - r.occupied;
        const f = !filter.length || filter.includes(avail > 0 ? 'available' : 'full');
        return m && f && (!bsel.length || bsel.includes(String(r.id))) && roomLayoutMatch(r, lsel) && roomBedsMatch(r, abd, atk) && roomPriceMatch(r, 'appRoom');
    });

    if (!list.length) {
        g.innerHTML = emptyState('magnifying-glass', 'No rooms found', 'Try changing your search, price range or filter.', '', 'grid-column:1/-1;');
        return;
    }

    g.innerHTML = list.map(r => {
        const avail = r.capacity - r.occupied;
        const img = r.image
            ? `<img src="${escapeHtml(r.image)}" class="catalog-card-img" loading="lazy">`
            : `<div class="catalog-card-img" style="display:flex;align-items:center;justify-content:center;color:var(--text-muted);flex-direction:column;gap:6px;">
                 <svg class="icon" style="width:32px;height:32px;opacity:0.4;"><use href="#i-image"></use></svg>
                 <span style="font-size:11px;">No image</span>
               </div>`;
        return `<div class="catalog-card" onclick="openRoomDetail('${r.id}')">
            ${img}
            <div class="catalog-card-body">
                <div>
                    <span class="badge ${avail > 0 ? 'badge-approved' : 'badge-danger'}" style="float:right;">${avail > 0 ? avail + ' Free' : 'FULL'}</span>
                    <h3>${escapeHtml(r.type)}</h3>
                    <p style="font-size:12px;color:var(--text-secondary);margin:6px 0 10px;">Room #${escapeHtml(r.id)} • ${r.capacity} Beds • ${r.occupied} occupied • ${roomLayoutChip(r)}</p>
                    ${occ.size ? `<div class="room-tenants" title="Tenants in this room"><svg class="icon"><use href="#i-user-check"></use></svg> ${occ.get(String(r.id)) ? roomOccHtml(occ.get(String(r.id)), 3) : '<span class="room-tenants-none">No tenants yet</span>'}</div>` : ''}
                    <div class="price">${peso(r.price)}</div>
                    <div style="margin-top:6px;">${roomTierBadge(r.price)}</div>
                </div>
                <button class="glass-btn" style="width:100%;justify-content:center;">
                    <svg class="icon"><use href="#i-bed"></use></svg> <span>Select Bed</span>
                </button>
            </div>
        </div>`;
    }).join('');
}

/** Fills every "All rooms" dropdown from the room list; keeps the current choice. */
function fillRoomFilters() {
    const rooms = State.rooms.map(r => String(r.id)).sort((x, y) => x.localeCompare(y, undefined, { numeric: true }));
    const sig = rooms.join('|');
    ['dashRoom', 'dashOccRoom', 'occRoom', 'appRoomPick', 'adminRoomPick', 'rcRoom'].forEach(id => {
        const el = $(id); if (!el || el.dataset.sig === sig) return;
        mselSetOptions(id, rooms.map(r => [r, 'Room ' + r]));
        if ($(id)) $(id).dataset.sig = sig;
    });
}

/** Rent status of an approved tenant: overdue / due soon / active. A tenant who already paid this month is active. */
function occStatusOf(a) {
    if (!a.due_date) return 'active';
    const cur = todayISO().slice(0, 7);
    const paid = State.payments.some(p => p.tenant_id === a.student_id && p.payment_type !== 'deposit' && p.payment_type !== 'deposit_used'
            && (p.status === 'PAID' || p.status === 'PENDING') && String(p.payment_date || '').startsWith(cur))
        || State.bills.some(b => b.tenant_id === a.student_id && b.period === cur && b.status === 'PAID');
    if (paid) return 'active';
    const left = daysBetween(a.due_date, todayISO());
    return left < 0 ? 'overdue' : left <= CONFIG.DUE_SOON_DAYS ? 'due_soon' : 'active';
}
const OCC_BADGE = { active: ['badge-approved', 'ACTIVE'], due_soon: ['badge-pending', 'DUE SOON'], overdue: ['badge-danger', 'OVERDUE'] };

function dashClearFilters() {
    ['dashAppSearch', 'dashDate', 'dashRepSearch', 'dashOccSearch'].forEach(id => { if ($(id)) $(id).value = ''; });
    ['dashAppStatus', 'dashRepStatus', 'dashRepUrgency', 'dashRoom', 'dashLayout', 'dashOccRoom', 'dashOccLayout', 'dashOccStatus'].forEach(mselReset);
    renderDashboardCategories();
}

function renderDashboardCategories() {
    const role = State.currentUser.role;
    const isSuper = role === 'superadmin';
    const isAdmin = isAdminLike();

    $('section-student-category').style.display = (isAdmin || role === 'tenant') ? 'block' : 'none';
    $('section-repairman-category').style.display = (isSuper || role === 'repairman' || role === 'system_admin') ? 'block' : 'none';
    $('section-admin-category').style.display = isAdmin ? 'block' : 'none';

    const stu = $('dashStudentTable');
    fillRoomFilters();
    let list = State.applications;
    if (role === 'tenant') list = list.filter(a => a.student_id === State.currentUser.id);

    const s1 = ($('dashAppSearch')?.value || '').toLowerCase();
    const st1 = mselGet('dashAppStatus');
    const b1 = mselGet('dashRoom'), l1 = mselGet('dashLayout');
    const d1 = $('dashDate')?.value || '';
    list = list.filter(a => {
        const m = !s1
            || (a.student_name || '').toLowerCase().includes(s1)
            || (a.student_code || '').toLowerCase().includes(s1)
            || String(a.room_id || '').toLowerCase().includes(s1);
        const when = String(a.target_date || '').slice(0, 10);
        return m && (!st1.length || st1.includes(a.status))
            && (!b1.length || b1.includes(String(a.room_id))) && roomLayoutMatch(a.room_id, l1)
            && (!d1 || when === d1);
    });

    if (!list.length) {
        stu.innerHTML = `<tr><td colspan="4" style="text-align:center;padding:20px;">${emptyState('magnifying-glass', 'No applications found')}</td></tr>`;
    } else {
        stu.innerHTML = list.map(a => {
            const bc = appBadgeClass(a.status);
            return `<tr>
                <td><span class="user-link" onclick="openUserProfile(${a.student_id})">
                    <span class="user-link-name">${escapeHtml(a.student_name)}</span>
                    <span class="user-link-id">${escapeHtml(a.student_code || '')}</span>
                </span></td>
                <td>Room ${escapeHtml(a.room_id)}<br><span style="font-size:11px;color:var(--text-muted)">${a.selected_bed || ''}</span></td>
                <td>${a.target_date || ''}</td>
                <td><span class="badge ${bc}">${a.status}</span></td>
            </tr>`;
        }).join('');
    }

    const rep = $('dashRepairmanTable');
    let dashRepairs = State.repairs;
    if (role === 'repairman') dashRepairs = dashRepairs.filter(r => r.assigned_to == State.currentUser.id);
    const s2 = ($('dashRepSearch')?.value || '').toLowerCase().trim();
    const st2 = mselGet('dashRepStatus'), u2 = mselGet('dashRepUrgency');
    dashRepairs = dashRepairs.filter(t => (!st2.length || st2.includes(t.status)) && (!u2.length || u2.includes(t.urgency))
        && (!s2 || [ticketCode(t.id), t.room, t.description, t.assigned_to_name].some(v => String(v || '').toLowerCase().includes(s2))));

    if (!dashRepairs.length) {
        rep.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:20px;">${emptyState('wrench', 'No repair tickets match')}</td></tr>`;
    } else {
        rep.innerHTML = (dashRepairs.length > 10 ? `<tr><td colspan="6" class="notes-hint">Showing 10 of ${dashRepairs.length}. Narrow the filters or open Repairs for the full list.</td></tr>` : '') + dashRepairs.slice(0, 10).map(t => {
            const uc = { Low: 'urgency-low', Medium: 'urgency-medium', High: 'urgency-high' }[t.urgency] || 'badge-info';
            const sc = t.status === 'RESOLVED' ? 'badge-approved' : (t.status === 'CANCELLED' ? 'badge-danger' : (t.status === 'IN PROGRESS' ? 'badge-info' : 'badge-warning'));
            return `<tr>
                <td><b>${ticketCode(t.id)}</b></td>
                <td>Room ${escapeHtml(t.room)}</td>
                <td class="wrap">${escapeHtml(t.description)}</td>
                <td><span class="badge ${uc}">${t.urgency}</span></td>
                <td>${escapeHtml(t.assigned_to_name || 'Unassigned')}</td>
                <td><span class="badge ${sc}">${t.status}</span></td>
            </tr>`;
        }).join('');
    }

    const adm = $('dashAdminTable');
    const s3 = ($('dashOccSearch')?.value || '').toLowerCase().trim(), b3 = mselGet('dashOccRoom'), ss3 = mselGet('dashOccStatus'), l3 = mselGet('dashOccLayout');
    const approved = State.applications.filter(a => a.status === 'APPROVED'
        && (!b3.length || b3.includes(String(a.room_id))) && roomLayoutMatch(a.room_id, l3)
        && (!ss3.length || ss3.includes(occStatusOf(a)))
        && (!s3 || [a.student_name, a.student_code, a.room_id].some(v => String(v || '').toLowerCase().includes(s3))));
    if (!approved.length) {
        adm.innerHTML = `<tr><td colspan="5" style="text-align:center;padding:20px;">${emptyState('user-check', 'No active records match')}</td></tr>`;
    } else {
        adm.innerHTML = approved.map(a => `
            <tr>
                <td><span class="user-link" onclick="openUserProfile(${a.student_id})">
                    <span class="user-link-name">${escapeHtml(a.student_name)}</span>
                    <span class="user-link-id">${escapeHtml(a.student_code || '')}</span>
                </span></td>
                <td>Room ${escapeHtml(a.room_id)}<br><span style="font-size:11px;color:var(--text-muted)">${a.selected_bed || ''}</span></td>
                <td><b>${peso(a.monthly_rate)}</b></td>
                <td><b style="color:var(--warning);">${a.due_date || 'N/A'}</b></td>
                <td>${(() => { const b = OCC_BADGE[occStatusOf(a)]; return `<span class="badge ${b[0]}">${b[1]}</span>`; })()}</td>
            </tr>`).join('');
    }
}

/* ---- Approvals ---- */
/* ============================================================
 * APPROVALS — pending, decided, expired and voided requests.
 * Nothing is deleted: an unanswered request becomes "expired" after
 * 48 hours and stays here (history kept) until it is reopened or voided.
 * ============================================================ */
const ApprUI = { status: 'pending', page: 1, pages: 1, items: [], counts: {}, actionFor: null, historyFor: null };
const APPR_TABS = [['pending', 'Pending'], ['approved', 'Approved'], ['rejected', 'Rejected'], ['voided', 'Voided'], ['all', 'All']];
const APPR_BADGE = { pending: 'badge-warning', approved: 'badge-approved', rejected: 'badge-danger', expired: 'badge-info', voided: 'badge-purple' };
const debouncedApprovals = debounce(() => apprReload());

function mhPager(page, pages, fn) {
    if (pages <= 1) return '';
    return `<button type="button" class="glass-btn btn-sm" ${page <= 1 ? 'disabled' : ''} onclick="${fn}(${page - 1})">Previous</button>
            <span class="notes-hint" style="margin:0;">Page ${page} of ${pages}</span>
            <button type="button" class="glass-btn btn-sm" ${page >= pages ? 'disabled' : ''} onclick="${fn}(${page + 1})">Next</button>`;
}

async function renderApprovalsTable(pendingResult = null) {
    const tbody = $('approvalsTableBody');
    if (!tbody) return;
    if (!isAdminLike()) { tbody.innerHTML = ''; updateApprovalBadge(0); return; }

    const r = pendingResult || await api('auth_pending');
    if (r && r.success !== false && Array.isArray(r.pending)) updateApprovalBadge(r.pending.length);

    const sub = $('approvalSubtitle');
    const allowedText = APPROVAL_MATRIX_TEXT[State.currentUser.role] || '—';
    if (sub) sub.textContent = `You can approve: ${allowedText}. Requests nobody approves or rejects within 2 days are voided automatically and stay here as history.`;

    if (State.activeTab === 'approvals' && !ApprUI.actionFor) await loadApprovals();
}

function apprReload() { ApprUI.page = 1; return loadApprovals(); }
function apprGo(p) { ApprUI.page = p; return loadApprovals(); }
function setApprStatus(st) { ApprUI.status = st; ApprUI.page = 1; ApprUI.actionFor = null; ApprUI.historyFor = null; return loadApprovals(); }

async function loadApprovals() {
    const tbody = $('approvalsTableBody');
    if (!tbody) return;
    const qs = new URLSearchParams({ status: ApprUI.status, page: String(ApprUI.page) });
    const q = ($('apprSearch')?.value || '').trim(); if (q) qs.set('q', q);
    const t = mselGet('apprType').join(','); if (t) qs.set('type', t);
    const f = $('apprFrom')?.value; if (f) qs.set('from', f);
    const to = $('apprTo')?.value; if (to) qs.set('to', to);
    const r = await api('approvals_list&' + qs.toString());
    if (!r.success) {
        tbody.innerHTML = `<tr><td colspan="7">${emptyState('circle-xmark', 'Could not load approvals', r.error || 'Please refresh and try again.')}</td></tr>`;
        return;
    }
    ApprUI.items = r.items || []; ApprUI.counts = r.counts || {}; ApprUI.pages = r.pages || 1; ApprUI.page = r.page || 1;
    renderApprovalsView();
}

function renderApprovalsView() {
    $('approvalTabs').innerHTML = APPR_TABS.map(([k, label]) =>
        `<button type="button" class="mh-tab ${ApprUI.status === k ? 'is-on' : ''}" onclick="setApprStatus('${k}')">${label} <span class="mh-count">${ApprUI.counts[k] ?? 0}</span></button>`).join('');

    const note = $('approvalNote');
    if (note) note.textContent = ApprUI.status === 'voided' ? 'Voided requests were not approved or rejected within 2 days. They are shown for your records only — no action can be taken on them.' : '';

    const tbody = $('approvalsTableBody');
    if (!ApprUI.items.length) {
        tbody.innerHTML = `<tr><td colspan="7">${emptyState('user-shield', 'Nothing here', ApprUI.status === 'pending' ? 'No requests are waiting for approval.' : 'No requests match this filter.')}</td></tr>`;
        $('approvalsPager').innerHTML = '';
        return;
    }

    tbody.innerHTML = ApprUI.items.map(a => {
        const stView = a.status === 'expired' ? 'voided' : a.status; // timeouts count as voided
        const typeLbl = a.type === 'account' ? `Account • ${roleWithSpecialty(a.applicant_role, a.applicant_specialty)}` : 'Room application';
        const nameCell = a.applicant_id
            ? `<span class="user-link" onclick="openUserProfile(${a.applicant_id})"><span class="user-link-name">${escapeHtml(a.applicant_name || '')}</span><span class="user-link-id">${escapeHtml(a.applicant_code || '')}</span></span>`
            : escapeHtml(a.applicant_name || '');

        let when = '—';
        if (a.status === 'pending' && a.expires_at) {
            const left = Math.max(0, Math.floor((new Date(a.expires_at.replace(' ', 'T')) - new Date()) / 3600000));
            when = `<span class="badge ${left < 12 ? 'badge-danger' : 'badge-warning'}">${left}h left</span><div class="notes-hint" style="margin:4px 0 0;">Voided automatically on ${fmtDate(a.expires_at)} if not decided</div>`;
        } else if (stView === 'voided' && !a.decided_by_name) {
            when = `<div>Voided automatically</div><div class="notes-hint" style="margin:4px 0 0;">Not decided within 2 days • ${fmtDate(a.expired_at || a.expires_at)} • history only</div>`;
        } else if (a.decided_at) {
            when = `<div>${escapeHtml(a.decided_by_name || 'Unknown')} • ${fmtDate(a.decided_at)}</div>` + (a.decision_reason ? `<div class="notes-hint" style="margin:4px 0 0;">${escapeHtml(a.decision_reason)}</div>` : '');
        }

        const btns = [];
        if (a.status === 'pending' && a.can_decide) {
            if (a.type === 'account') {
                btns.push(`<button type="button" class="btn btn-success btn-sm" onclick="apprApprove(${a.subject_id}, this)"><svg class="icon"><use href="#i-check"></use></svg></button>`);
                btns.push(`<button type="button" class="btn btn-danger btn-sm" onclick="apprAsk(${a.id}, 'reject', ${a.subject_id})"><svg class="icon"><use href="#i-xmark"></use></svg></button>`);
            } else {
                btns.push(`<button type="button" class="btn btn-success btn-sm" onclick="openApproveApp(${a.subject_id})">Review</button>`);
            }
        }
        btns.push(`<button type="button" class="glass-btn btn-sm" onclick="toggleApprHistory(${a.id})">History</button>`);

        let html = `<tr>
            <td><b>#${a.id}</b>${a.cycle > 1 ? `<div class="notes-hint" style="margin:2px 0 0;">Round ${a.cycle}</div>` : ''}</td>
            <td>${nameCell}</td>
            <td>${escapeHtml(typeLbl)}${a.detail ? `<div class="notes-hint" style="margin:2px 0 0;">${escapeHtml(a.detail)}</div>` : ''}</td>
            <td><span style="font-size:11px;color:var(--text-muted);">${fmtDate(a.submitted_at)}</span></td>
            <td>${when}</td>
            <td><span class="badge ${APPR_BADGE[stView] || 'badge-info'}">${escapeHtml(stView.toUpperCase())}</span></td>
            <td><div class="actions">${btns.join('')}</div></td>
        </tr>`;

        if (ApprUI.actionFor && ApprUI.actionFor.id === a.id) {
            html += `<tr class="appr-extra"><td colspan="7"><div class="notes-row">
                <input type="text" id="apprReason" maxlength="500" style="flex:1;min-width:200px;" placeholder="Reason for rejecting (optional)">
                <button type="button" class="btn btn-danger btn-sm" onclick="confirmApprAction(${a.id}, 'reject', ${a.subject_id}, false, this)">Confirm reject</button>
                <button type="button" class="glass-btn btn-sm" onclick="apprCancelAsk()">Cancel</button>
            </div></td></tr>`;
        }
        if (ApprUI.historyFor === a.id) {
            html += `<tr class="appr-extra"><td colspan="7"><div id="apprHist-${a.id}" class="note-history"></div></td></tr>`;
        }
        return html;
    }).join('');

    $('approvalsPager').innerHTML = mhPager(ApprUI.page, ApprUI.pages, 'apprGo');
    if (ApprUI.historyFor) showApprHistory(ApprUI.historyFor);
    const ri = $('apprReason'); if (ri) ri.focus();
}

function apprStatusLabel(s) { return !s ? '—' : (s === 'expired' ? 'voided' : s); }
function apprAsk(id, kind, subjectId) { ApprUI.actionFor = { id, kind, subjectId }; renderApprovalsView(); }
function apprCancelAsk() { ApprUI.actionFor = null; renderApprovalsView(); }
function toggleApprHistory(id) { ApprUI.historyFor = ApprUI.historyFor === id ? null : id; renderApprovalsView(); }

async function showApprHistory(id) {
    const box = $('apprHist-' + id);
    if (!box) return;
    box.innerHTML = '<div class="notes-hint">Loading history...</div>';
    const r = await api('approvals_history&id=' + encodeURIComponent(id));
    if (!r.success) { box.innerHTML = `<div class="notes-hint">${escapeHtml(r.error || 'Could not load history')}</div>`; return; }
    box.innerHTML = (r.timeline || []).map(v => `
        <div class="note-rev">
            <div class="note-meta"><b>${escapeHtml(v.action === 'expired' ? 'voided automatically' : mhLabel(v.action))}</b>
                <span>${escapeHtml(apprStatusLabel(v.from_status))} → ${escapeHtml(apprStatusLabel(v.to_status))}</span>
                <span>${escapeHtml(v.actor_name || 'System (automatic)')} • ${fmtDate(v.created_at)}</span></div>
            ${v.reason ? `<div class="notes-hint">Reason: ${escapeHtml(v.reason)}</div>` : ''}
        </div>`).join('') || '<div class="notes-hint">No events recorded.</div>';
}

async function apprApprove(subjectId, btn) {
    setBtnLoading(btn, true, '');
    try {
        const r = await api('auth_approve', { id: parseInt(subjectId, 10) }, 'POST');
        if (r.success) { showToast('Account approved', 'success'); await loadApprovals(); refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function confirmApprAction(id, kind, subjectId, required, btn) {
    if (kind !== 'reject') return; // approving/rejecting are the only manual decisions
    const reason = ($('apprReason').value || '').trim();
    setBtnLoading(btn, true, 'Saving...');
    const r = await api('auth_reject', { id: subjectId, reason }, 'POST');
    setBtnLoading(btn, false);
    if (!r.success) { showToast(r.error || 'Failed', 'danger'); return; }
    showToast(r.message || 'Done', 'success');
    ApprUI.actionFor = null;
    await loadApprovals();
    refreshAll();
}

async function approveUser(id, btn) {
    if (!id) { showToast('Invalid user ID', 'danger'); return; }
    setBtnLoading(btn, true, '');
    try {
        const r = await api('auth_approve', { id: parseInt(id, 10) }, 'POST');
        if (r.success) {
            showToast('Account approved', 'success');
            const row = btn.closest('tr'); if (row) row.remove();
            await refreshAll();
        } else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function rejectUser(id, btn) {
    if (!id) { showToast('Invalid user ID', 'danger'); return; }
    if (!confirm('Reject this account?')) return;
    setBtnLoading(btn, true, '');
    try {
        const r = await api('auth_reject', { id: parseInt(id, 10) }, 'POST');
        if (r.success) {
            showToast('Account rejected', 'warning');
            const row = btn.closest('tr'); if (row) row.remove();
            await refreshAll();
        } else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

/* ---- Room Detail ---- */
function openRoomDetail(roomId) {
    const r = State.rooms.find(x => x.id === roomId) || State._cache.rooms[roomId];
    if (!r) return;

    State.activeDetailRoom = r;
    State.selectedBedIndex = null;

    const imgEl = $('detailRoomImg');
    if (r.image) { imgEl.src = r.image; imgEl.style.display = 'block'; }
    else imgEl.style.display = 'none';

    $('detailRoomType').textContent = `Room ${r.id} — ${r.type}`;
    $('detailRoomSub').textContent = `Capacity: ${r.capacity} • Occupied: ${r.occupied} • Free beds: ${Math.max(0, r.capacity - r.occupied)} • ${roomLayoutLabel(r)} class type`;
    $('detailRoomPrice').textContent = peso(r.price);
    $('detailRoomDeposit').textContent = peso(r.deposit || (r.price * 2));

    const mIn = $('detailMoveInDate');
    mIn.min = todayISO();
    mIn.value = '';

    const avail = r.capacity - r.occupied;
    const isM = r.status === 'maintenance';
    const badge = $('detailRoomBadge');
    badge.className = isM ? 'badge badge-warning' : (avail > 0 ? 'badge badge-approved' : 'badge badge-danger');
    badge.textContent = isM ? 'MAINTENANCE' : (avail > 0 ? `${avail} Beds Free` : 'FULLY BOOKED');

    renderBedVisual(r, null);
    $('roomDetailModal').classList.add('open');
}

function renderBedVisual(r, selectedIdx) {
    const box = $('roomVisualContainer');
    if (!box) return;

    // Beds held by anyone: the server sends taken_beds for every room (tenants cannot see other tenants' applications),
    // merged with the applications this person can already see.
    const fresh = (State.rooms.find(x => String(x.id) === String(r.id)) || r);
    const taken = [...(fresh.taken_beds || r.taken_beds || []), ...State.applications
        .filter(a => String(a.room_id) === String(r.id) && (a.status === 'APPROVED' || a.status === 'PENDING'))
        .map(a => a.selected_bed)];

    const layout = (r.layout || 'standard').toLowerCase();
    const isSolo = layout === 'solo' || r.capacity === 1;
    const isWide = layout === 'wide' || layout === 'cols-3';
    const cols = isWide ? 3 : (isSolo ? 1 : 2);

    let beds = '';
    for (let i = 1; i <= r.capacity; i++) {
        const label = `Bed ${i}`;
        const occ = taken.includes(label);
        const sel = selectedIdx === i;
        const pos = describePos(i, layout);
        beds += `<div class="seat-item ${occ ? 'occupied' : ''} ${sel ? 'selected' : ''}" ${!occ ? `onclick="selectBed(${i})"` : ''}>
            <svg class="icon bed-icon"><use href="#i-bed"></use></svg>
            <span>${label}</span>
            <span class="bed-position">${occ ? 'Taken' : pos}</span>
        </div>`;
    }

    const html = isSolo
        ? `<div class="room-visual"><span class="room-visual-label">Room ${r.id}</span>
             <div class="room-layout-top">
                 <div class="room-marker window"><svg class="icon" style="width:12px;height:12px;"><use href="#i-window-maximize"></use></svg> Window</div>
                 <div class="room-marker wall"><svg class="icon" style="width:12px;height:12px;"><use href="#i-border-all"></use></svg> Wall</div>
             </div>
             <div class="bed-grid-visual" style="grid-template-columns:1fr;margin:12px 0;">${beds}</div>
             <div class="room-layout-bottom">
                 <div class="room-marker door"><svg class="icon" style="width:12px;height:12px;"><use href="#i-door-open"></use></svg> Door</div>
                 <div class="room-marker wall"><svg class="icon" style="width:12px;height:12px;"><use href="#i-toilet"></use></svg> Bath</div>
             </div>
           </div>`
        : `<div class="room-visual"><span class="room-visual-label">Room ${r.id}</span>
             <div class="room-layout-top">
                 <div class="room-marker window"><svg class="icon" style="width:12px;height:12px;"><use href="#i-window-maximize"></use></svg> Window</div>
                 <div class="room-marker wall"><svg class="icon" style="width:12px;height:12px;"><use href="#i-border-all"></use></svg> Wall</div>
                 <div class="room-marker window"><svg class="icon" style="width:12px;height:12px;"><use href="#i-window-maximize"></use></svg> Window</div>
             </div>
             <div class="room-layout-middle">
                 <div class="side-marker wall-left"><svg class="icon" style="width:10px;height:10px;"><use href="#i-border-all"></use></svg></div>
                 <div class="bed-grid-visual ${cols === 3 ? 'cols-3' : ''}">${beds}</div>
                 <div class="side-marker window-right"><svg class="icon" style="width:10px;height:10px;"><use href="#i-window-maximize"></use></svg></div>
             </div>
             <div class="room-layout-bottom">
                 <div class="room-marker wall"><svg class="icon" style="width:12px;height:12px;"><use href="#i-border-all"></use></svg> Wall</div>
                 <div class="room-marker door"><svg class="icon" style="width:12px;height:12px;"><use href="#i-door-open"></use></svg> Door</div>
                 <div class="room-marker wall"><svg class="icon" style="width:12px;height:12px;"><use href="#i-toilet"></use></svg> Bath</div>
             </div>
           </div>`;

    box.innerHTML = html;
}

function describePos(i, layout) {
    if (layout === 'solo') return 'Center';
    if (layout === 'wide' || layout === 'cols-3') {
        const row = Math.ceil(i / 3);
        const col = ((i - 1) % 3) + 1;
        return `R${row} • C${col}`;
    }
    const row = Math.ceil(i / 2);
    const side = i % 2 === 1 ? 'Left' : 'Right';
    return `Row ${row} • ${side}`;
}

function selectBed(i) {
    State.selectedBedIndex = i;
    renderBedVisual(State.activeDetailRoom, i);
}

function closeRoomDetail() { $('roomDetailModal').classList.remove('open'); }

async function confirmApply() {
    if (!State.currentUser) { closeRoomDetail(); openAuthModule('login'); showToast('Please sign in first', 'warning'); return; }
    if (State.currentUser.role !== 'tenant') { showToast('Only tenants can apply for rooms', 'warning'); return; }
    if (!State.selectedBedIndex) { showToast('Please select a bed slot', 'warning'); return; }
    const target = $('detailMoveInDate').value;
    if (!target) { showToast('Please choose a move-in date', 'danger'); return; }

    const btn = document.querySelector('#roomDetailModal .btn-primary');
    setBtnLoading(btn, true, 'Applying...');
    try {
        const r = await api('apps_create', {
            room_id: State.activeDetailRoom.id,
            selected_bed: `Bed ${State.selectedBedIndex}`,
            target_date: target
        }, 'POST');
        if (r.success) { closeRoomDetail(); showToast('Application submitted!', 'success', 'Pending Approval'); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

/* ---- Applications ---- */
/* Highlighted list of applications waiting for a Dorm Admin / Superadmin. */
function renderPendingApps() {
    const box = $('pendingAppsContainer');
    const pend = canApproveApplications() ? State.applications.filter(a => a.status === 'PENDING') : [];
    updateAppBadge(pend.length);
    if (!box) return;
    if (!pend.length) { box.innerHTML = ''; return; }

    const rows = pend.map(a => `<tr>
        <td><span class="user-link" onclick="openUserProfile(${a.student_id})">
            <span class="user-link-name">${escapeHtml(a.student_name)}</span>
            <span class="user-link-id">${escapeHtml(a.student_code || '')}</span></span></td>
        <td>Room ${escapeHtml(a.room_id)}<br><span style="font-size:11px;color:var(--text-muted)">${escapeHtml(a.selected_bed)}</span></td>
        <td>${escapeHtml(a.target_date || '')}</td>
        <td>${peso(a.monthly_rate)}</td>
        <td><div class="actions">
            <button class="btn btn-success btn-sm" onclick="openApproveApp(${a.id})" title="Approve application"><svg class="icon"><use href="#i-check"></use></svg></button>
            <button class="btn btn-danger btn-sm" onclick="rejectApp(${a.id}, this)" title="Reject application"><svg class="icon"><use href="#i-xmark"></use></svg></button>
        </div></td></tr>`).join('');

    box.innerHTML = `<div class="card" style="border-color:var(--warning);">
        <h3 class="section-heading"><svg class="icon"><use href="#i-clock"></use></svg> Applications Waiting for Approval (${pend.length})</h3>
        <div class="table-wrap"><table>
            <thead><tr><th>Tenant</th><th>Room & Bed</th><th>Move-in</th><th>Rate</th><th>Actions</th></tr></thead>
            <tbody>${rows}</tbody>
        </table></div></div>`;
}

function renderApplications() {
    const tbody = $('applicationsTableBody');
    if (!tbody) return;
    renderPendingApps();

    const isCtrl = isAdminLike();
    let list = isCtrl ? State.applications : State.applications.filter(a => a.student_id === State.currentUser.id);

    // Tenant / Room / Bed lists are built from the applications this person may see, so every choice has results.
    const numSort = (x, y) => String(x[1]).localeCompare(String(y[1]), undefined, { numeric: true });
    const tMap = new Map(), rSet = new Set(), bSet = new Set();
    list.forEach(a => {
        if (!tMap.has(String(a.student_id))) tMap.set(String(a.student_id), `${a.student_name} (${a.student_code || a.student_id})`);
        if (a.room_id) rSet.add(String(a.room_id));
        if (a.selected_bed) bSet.add(String(a.selected_bed));
    });
    if (isCtrl) mselSync('masterAppTenant', [...tMap.entries()].sort(numSort));
    mselSync('masterAppRoom', [...rSet].map(r => [r, 'Room ' + r]).sort(numSort));
    mselSync('masterAppBed', [...bSet].map(b => [b, b]).sort(numSort));

    const s = ($('masterAppSearch')?.value || '').toLowerCase();
    const st = mselGet('masterAppStatus'), tn = mselGet('masterAppTenant'), rm = mselGet('masterAppRoom'), bd = mselGet('masterAppBed'), ly = mselGet('masterAppLayout');
    list = list.filter(a => {
        const m = !s
            || (a.student_name || '').toLowerCase().includes(s)
            || (a.student_code || '').toLowerCase().includes(s)
            || (a.room_id || '').toLowerCase().includes(s)
            || (a.selected_bed || '').toLowerCase().includes(s);
        return m && (!st.length || st.includes(a.status))
            && (!tn.length || tn.includes(String(a.student_id)))
            && (!rm.length || rm.includes(String(a.room_id)))
            && roomLayoutMatch(a.room_id, ly)
            && (!bd.length || bd.includes(String(a.selected_bed)));
    });

    list = [...list].sort((x, y) => (y.status === 'PENDING') - (x.status === 'PENDING'));

    if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="5" style="text-align:center;padding:20px;">${emptyState('list-check', 'No applications')}</td></tr>`;
        return;
    }

    tbody.innerHTML = list.map(a => {
        let act = '-';
        if (canApproveApplications() && a.status === 'PENDING') {
            act = `<button class="btn btn-success btn-sm" onclick="openApproveApp(${a.id})" title="Approve application"><svg class="icon"><use href="#i-check"></use></svg></button>
                   <button class="btn btn-danger btn-sm" onclick="rejectApp(${a.id}, this)" title="Reject application"><svg class="icon"><use href="#i-xmark"></use></svg></button>`;
        }
        const bc = appBadgeClass(a.status);
        return `<tr>
            <td><span class="user-link" onclick="openUserProfile(${a.student_id})">
                <span class="user-link-name">${escapeHtml(a.student_name)}</span>
                <span class="user-link-id">${escapeHtml(a.student_code || '')}</span>
            </span></td>
            <td>Room ${escapeHtml(a.room_id)}<br><span style="font-size:11px;color:var(--text-muted)">${a.selected_bed}</span></td>
            <td>${a.target_date}</td>
            <td><span class="badge ${bc}">${appStatusLabel(a.status)}</span>${a.status === 'VACATED' && a.vacate_reason ? `<div style="font-size:11px;color:var(--text-muted);margin-top:4px;max-width:240px;">${escapeHtml(a.vacate_reason)}</div>` : ''}</td>
            <td><div class="actions">${act}</div></td>
        </tr>`;
    }).join('');
}

function openApproveApp(id) {
    if (!canApproveApplications()) {
        showToast('Only Dorm Admins and Superadmins can approve applications.', 'danger');
        return;
    }
    State.selectedAppId = id;
    const a = State.applications.find(x => x.id == id);
    const modal = $('adminApprovalModal');
    if (a) {
        $('approvePaymentAmount').value = a.monthly_rate || '';
        const room = State._cache.rooms[a.room_id] || State.rooms.find(r => r.id === a.room_id);
        const defaultDeposit = (room && room.deposit && Number(room.deposit) > 0) ? room.deposit : (a.deposit_amount || (a.monthly_rate * 2) || '');
        $('approveDepositAmount').value = defaultDeposit;
        $('approveDueDate').value = a.due_date || todayISO();
    }
    modal.classList.add('open');
}

function closeApproveModal() { $('adminApprovalModal').classList.remove('open'); }

async function confirmApprove(e) {
    e.preventDefault();
    if (!canApproveApplications()) {
        showToast('You are not allowed to approve room applications.', 'danger');
        return;
    }
    const btn = e.target.querySelector('button[type="submit"]');
    const dueDate = $('approveDueDate').value;
    const amount = parseFloat($('approvePaymentAmount').value);
    const deposit = parseFloat($('approveDepositAmount').value);

    if (!dueDate || isNaN(amount) || isNaN(deposit)) { showToast('Please check all fields', 'danger'); return; }

    setBtnLoading(btn, true, 'Approving...');
    try {
        const r = await api('approve_application', { id: State.selectedAppId, due_date: dueDate, amount, deposit }, 'POST');
        if (r.success) { showToast('Application approved', 'success'); closeApproveModal(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function rejectApp(id, btn) {
    if (!canApproveApplications()) {
        showToast('You are not allowed to reject room applications.', 'danger');
        return;
    }
    if (!confirm('Reject this application?')) return;
    setBtnLoading(btn, true, '');
    try { const r = await api('apps_reject', { id }, 'POST'); if (r.success) { showToast('Application rejected', 'warning'); await refreshAll(); } else showToast(r.error || 'Failed', 'danger'); }
    finally { setBtnLoading(btn, false); }
}

/* ---- Billing ---- */
function renderBills() {
    const tbody = $('billsTableBody');
    if (!tbody) return;

    const s = ($('billSearch')?.value || '').toLowerCase();
    const months = [...new Set(State.bills.map(b => b.period))].sort().reverse();
    if ($('billMonth') && $('billMonth').dataset.sig !== months.join('|')) {
        mselSetOptions('billMonth', months.map(p => [p, p]));
        if ($('billMonth')) $('billMonth').dataset.sig = months.join('|');
    }
    const m = mselGet('billMonth');
    fillRoomFilters();
    const bTen = new Map(), bRooms = new Set();
    State.bills.forEach(b => { if (!bTen.has(String(b.tenant_id))) bTen.set(String(b.tenant_id), b.tenant_name || ''); if (b.room_id) bRooms.add(String(b.room_id)); });
    mselSync('billFTenant', [...bTen.entries()].sort((x, y) => x[1].localeCompare(y[1])).map(([id, n]) => [id, n]));
    mselSync('billFRoom', [...bRooms].sort((x, y) => x.localeCompare(y, undefined, { numeric: true })).map(r => [r, 'Room ' + r]));
    const bSt = mselGet('billStatus'), bTn = mselGet('billFTenant'), bRm = mselGet('billFRoom'), bLy = mselGet('billFLayout'), bTy = mselGet('billType'), bFrom = $('billFrom')?.value || '', bTo = $('billTo')?.value || '';
    const billTags = (b) => {
        const unpaid = b.status !== 'PAID', tags = [unpaid ? 'unpaid' : 'paid'];
        if (unpaid && b.due_date && daysBetween(b.due_date, todayISO()) < 0) tags.push('overdue');
        if (unpaid && State.payments.some(p => String(p.bill_id) === String(b.id) && p.status === 'PENDING')) tags.push('waiting');
        return tags;
    };

    let list = State.bills.filter(b => {
        const matchSearch = !s
            || (b.tenant_name || '').toLowerCase().includes(s)
            || (b.tenant_code || '').toLowerCase().includes(s)
            || (b.room_id || '').toLowerCase().includes(s);
        return matchSearch && (!m.length || m.includes(b.period))
            && (!bSt.length || billTags(b).some(t => bSt.includes(t)))
            && (!bTn.length || bTn.includes(String(b.tenant_id)))
            && (!bRm.length || bRm.includes(String(b.room_id)))
            && roomLayoutMatch(b.room_id, bLy)
            && (!bTy.length || bTy.includes((Number(b.elec_cost) || 0) + (Number(b.water_cost) || 0) > 0 ? 'utilities' : 'rent'))
            && (!bFrom || String(b.due_date || '').slice(0, 10) >= bFrom)
            && (!bTo || (b.due_date && String(b.due_date).slice(0, 10) <= bTo));
    });

    if (!list.length) {
        const filtered = !!(s || m.length || bSt.length || bTn.length || bRm.length || bTy.length || bFrom || bTo);
        tbody.innerHTML = `<tr><td colspan="9" style="text-align:center;padding:20px;">${filtered ? emptyState('magnifying-glass', 'No bills match', 'Try clearing a filter or widening the date range.') : emptyState('file-invoice-dollar', 'No bills yet', 'Generate a bill from the button above.')}</td></tr>`;
        return;
    }

    const isAdmin = isAdminLike();
    tbody.innerHTML = list.map(b => {
        const bc = b.status === 'PAID' ? 'badge-approved' : 'badge-pending';
        const unpaid = b.status !== 'PAID';
        const overdue = unpaid && b.due_date && daysBetween(b.due_date, todayISO()) < 0;
        const waiting = unpaid && State.payments.some(p => String(p.bill_id) === String(b.id) && p.status === 'PENDING');
        let act = '-';
        if (isAdmin && unpaid) {
            act = (canEditBill(b) ? `<button class="glass-btn btn-sm" title="Correct meter readings" onclick="openBillEdit('${b.id}')"><svg class="icon"><use href="#i-pen-to-square"></use></svg></button> ` : '')
                + `<button class="btn btn-success btn-sm" title="Mark as paid" onclick="markPaid('${b.id}', this)"><svg class="icon"><use href="#i-check"></use></svg></button>
                   <button class="glass-btn btn-sm" title="Remind tenant" onclick="remindBill('${b.id}', this)"><svg class="icon"><use href="#i-bell"></use></svg></button>`;
        } else if (!isAdmin && unpaid && !waiting) {
            act = `<button class="btn btn-primary btn-sm" onclick="payFromNotice(${b.tenant_id}, 'rent')">Pay</button>`;
        }
        const statusCell = `<span class="badge ${bc}">${b.status}</span>`
            + (waiting ? ' <span class="badge badge-info">AWAITING APPROVAL</span>' : '')
            + (overdue ? ' <span class="badge badge-danger">OVERDUE</span>' : '')
            + (b.revision_count > 0 ? ` <span class="badge badge-info" style="cursor:pointer;" title="See what changed and why" onclick="openBillHistory('${b.id}')">EDITED${b.revision_count > 1 ? ' ×' + b.revision_count : ''}</span>` : '')
            + (unpaid && b.due_date ? `<div class="notes-hint" style="margin:4px 0 0;">Due ${escapeHtml(b.due_date)}</div>` : '');
        return `<tr>
            <td><b>${billCode(b.id)}</b></td>
            <td><span class="user-link" onclick="openUserProfile(${b.tenant_id})">
                <span class="user-link-name">${escapeHtml(b.tenant_name)}</span>
                <span class="user-link-id">${escapeHtml(b.tenant_code || '')}</span>
            </span></td>
            <td>Room ${escapeHtml(b.room_id)}</td>
            <td>${b.period}</td>
            <td class="right">${peso(b.base_rent)}</td>
            <td class="right">${peso(Number(b.elec_cost) + Number(b.water_cost))}</td>
            <td class="right"><b>${peso(b.total)}</b></td>
            <td>${statusCell}</td>
            <td class="actions">${act}</td>
        </tr>`;
    }).join('');
}

async function openBillModal() {
    const sel = $('billTenant');
    sel.innerHTML = '<option value="">-- Select Tenant --</option>';
    State.applications.filter(a => a.status === 'APPROVED').forEach(a => {
        sel.innerHTML += `<option value="${a.student_id}">${escapeHtml(a.student_name)} (Room ${a.room_id})</option>`;
    });

    const n = new Date();
    $('billPeriod').value = `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}`;
    ['billElecPrev', 'billElecCurr', 'billWaterPrev', 'billWaterCurr'].forEach(id => $(id).value = 0);
    $('billPreview').innerHTML = ''; $('billPreview').style.display = 'none';
    $('billModal').classList.add('open');
}

function closeBillModal() { $('billModal').classList.remove('open'); }

function updateBillPreview() {
    const tid = $('billTenant').value;
    const box = $('billPreview');
    if (!tid) { box.innerHTML = ''; box.style.display = 'none'; return; }
    const app = State.applications.find(a => a.student_id == tid && a.status === 'APPROVED');
    if (!app) { box.innerHTML = ''; box.style.display = 'none'; return; }
    const room = State._cache.rooms[app.room_id] || State.rooms.find(r => r.id === app.room_id);
    if (!room) { box.innerHTML = ''; box.style.display = 'none'; return; }

    const rent = Number(room.price);
    const eu = Math.max(0, parseFloat($('billElecCurr').value) - parseFloat($('billElecPrev').value));
    const wu = Math.max(0, parseFloat($('billWaterCurr').value) - parseFloat($('billWaterPrev').value));
    const ec = eu * 12, wc = wu * 35;
    const total = rent + ec + wc;

    box.innerHTML = `
        <div style="font-weight:700;margin-bottom:8px;">Preview:</div>
        <div style="display:flex;justify-content:space-between;"><span>Rent:</span><b>${peso(rent)}</b></div>
        <div style="display:flex;justify-content:space-between;"><span>Electric (${eu} kWh):</span><b>${peso(ec)}</b></div>
        <div style="display:flex;justify-content:space-between;"><span>Water (${wu} m³):</span><b>${peso(wc)}</b></div>
        <hr class="divider" style="margin:10px 0;">
        <div style="display:flex;justify-content:space-between;font-size:16px;"><b>TOTAL:</b><b style="color:var(--accent);">${peso(total)}</b></div>`;
    box.style.display = 'block';
}

document.addEventListener('input', e => {
    if (['billElecPrev', 'billElecCurr', 'billWaterPrev', 'billWaterCurr'].includes(e.target.id)) updateBillPreview();
});

async function generateBill(e) {
    e.preventDefault();
    const btn = e.target.querySelector('button[type="submit"]');
    setBtnLoading(btn, true, 'Generating...');
    try {
        const r = await api('bills_generate', {
            tenant_id: $('billTenant').value, period: $('billPeriod').value,
            elec_prev: $('billElecPrev').value, elec_curr: $('billElecCurr').value,
            water_prev: $('billWaterPrev').value, water_curr: $('billWaterCurr').value
        }, 'POST');
        if (r.success) { showToast(`Bill generated: ${peso(r.total)}`, 'success'); closeBillModal(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function remindBill(id, btn) {
    setBtnLoading(btn, true, '');
    try {
        const r = await api('bills_remind', { id: Number(id) }, 'POST');
        if (r.success) showToast(r.message || 'Reminder sent', 'success');
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function markPaid(id, btn) {
    if (!confirm('Mark this bill as paid?')) return;
    setBtnLoading(btn, true, '');
    try { const r = await api('bills_mark_paid', { id }, 'POST'); if (r.success) { showToast('Bill marked as paid', 'success'); await refreshAll(); } else showToast(r.error || 'Failed', 'danger'); }
    finally { setBtnLoading(btn, false); }
}

/* ---- Billing: correct meter readings of an unpaid bill (with a reason the tenant can read) ---- */
const BILL_EDIT = { id: 0, saving: false };

function canEditBill(b) {
    if (!isAdminLike() || b.status !== 'PENDING') return false;
    return !State.payments.some(p => String(p.bill_id) === String(b.id) && p.status === 'PENDING');
}

function openBillEdit(id) {
    const b = State.bills.find(x => String(x.id) === String(id));
    if (!b) return;
    if (!canEditBill(b)) { showToast('Only a bill that has not been paid yet can be edited.', 'danger'); return; }
    BILL_EDIT.id = b.id;
    $('billEditInfo').innerHTML = `<b>${billCode(b.id)}</b> · ${escapeHtml(b.tenant_name || '')} · Room ${escapeHtml(b.room_id)} · ${escapeHtml(b.period)}<br>`
        + `<span class="notes-hint">Rent stays ${peso(b.base_rent)}. Only the meter readings change; the total is recalculated.</span>`;
    $('billEditElecPrev').value = b.elec_prev; $('billEditElecCurr').value = b.elec_curr;
    $('billEditWaterPrev').value = b.water_prev; $('billEditWaterCurr').value = b.water_curr;
    $('billEditReason').value = '';
    updateBillEditPreview();
    $('billEditModal').classList.add('open');
    setTimeout(() => $('billEditElecPrev').focus(), 50);
}
function closeBillEdit() { $('billEditModal').classList.remove('open'); BILL_EDIT.id = 0; }

function updateBillEditPreview() {
    const b = State.bills.find(x => String(x.id) === String(BILL_EDIT.id));
    const box = $('billEditPreview');
    if (!b) { box.style.display = 'none'; return; }
    // Same rate the bill was issued with (falls back to the standard rates when nothing was used).
    const eRate = Number(b.elec_used) > 0 ? Number(b.elec_cost) / Number(b.elec_used) : 12;
    const wRate = Number(b.water_used) > 0 ? Number(b.water_cost) / Number(b.water_used) : 35;
    const eu = Math.max(0, (parseFloat($('billEditElecCurr').value) || 0) - (parseFloat($('billEditElecPrev').value) || 0));
    const wu = Math.max(0, (parseFloat($('billEditWaterCurr').value) || 0) - (parseFloat($('billEditWaterPrev').value) || 0));
    const total = Number(b.base_rent) + eu * eRate + wu * wRate;
    box.innerHTML = `
        <div style="display:flex;justify-content:space-between;"><span>Electric (${eu.toFixed(2)} kWh):</span><b>${peso(eu * eRate)}</b></div>
        <div style="display:flex;justify-content:space-between;"><span>Water (${wu.toFixed(2)} m³):</span><b>${peso(wu * wRate)}</b></div>
        <hr class="divider" style="margin:10px 0;">
        <div style="display:flex;justify-content:space-between;"><span>Old total:</span><b>${peso(b.total)}</b></div>
        <div style="display:flex;justify-content:space-between;font-size:16px;"><b>New total:</b><b style="color:var(--accent);">${peso(total)}</b></div>`;
    box.style.display = 'block';
}
document.addEventListener('input', e => {
    if (['billEditElecPrev', 'billEditElecCurr', 'billEditWaterPrev', 'billEditWaterCurr'].includes(e.target.id)) updateBillEditPreview();
});

async function saveBillEdit(e) {
    e.preventDefault();
    if (BILL_EDIT.saving || !BILL_EDIT.id) return;
    const reason = $('billEditReason').value.trim();
    if (reason.length < 5) { showToast('Write a short reason (at least 5 characters). The tenant will see it.', 'danger'); return; }
    if (Number($('billEditElecCurr').value) < Number($('billEditElecPrev').value) || Number($('billEditWaterCurr').value) < Number($('billEditWaterPrev').value)) {
        showToast('Current reading cannot be less than previous reading', 'danger'); return;
    }
    const btn = $('billEditSaveBtn');
    BILL_EDIT.saving = true; setBtnLoading(btn, true, 'Saving...');
    try {
        const r = await api('bills_update', {
            id: BILL_EDIT.id, reason,
            elec_prev: $('billEditElecPrev').value, elec_curr: $('billEditElecCurr').value,
            water_prev: $('billEditWaterPrev').value, water_curr: $('billEditWaterCurr').value
        }, 'POST');
        if (r.success) { showToast(`Bill updated: ${peso(r.total)}. The tenant was notified.`, 'success'); closeBillEdit(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { BILL_EDIT.saving = false; setBtnLoading(btn, false); }
}

async function openBillHistory(id) {
    $('billHistoryContent').innerHTML = '<p class="notes-hint">Loading…</p>';
    $('billHistoryModal').classList.add('open');
    const r = await api('bills_history&id=' + encodeURIComponent(id));
    if (!r || r.success === false) { $('billHistoryContent').innerHTML = `<p>${escapeHtml((r && r.error) || 'Could not load the history.')}</p>`; return; }
    if (!r.revisions.length) { $('billHistoryContent').innerHTML = '<p class="notes-hint">This bill has not been corrected.</p>'; return; }
    const n = v => Number(v).toLocaleString(undefined, { maximumFractionDigits: 2 });
    const line = (label, unit, op, oc, np, nc) => (op === np && oc === nc)
        ? `<div>${label}: ${n(np)} → ${n(nc)} ${unit} <span class="notes-hint">(unchanged)</span></div>`
        : `<div>${label}: <s>${n(op)} → ${n(oc)}</s> <b>${n(np)} → ${n(nc)}</b> ${unit}</div>`;
    $('billHistoryContent').innerHTML = `<p class="notes-hint">${billCode(id)} — newest correction first.</p>` + r.revisions.map(v => `
        <div class="payment-info-box" style="margin-bottom:10px;">
            <div><b>${escapeHtml(String(v.edited_at || '').slice(0, 16))}</b> · by ${escapeHtml(v.edited_by_name || 'a staff member')}</div>
            ${line('Electric', 'kWh', Number(v.old_elec_prev), Number(v.old_elec_curr), Number(v.new_elec_prev), Number(v.new_elec_curr))}
            ${line('Water', 'm³', Number(v.old_water_prev), Number(v.old_water_curr), Number(v.new_water_prev), Number(v.new_water_curr))}
            <div>Total: <s>${peso(v.old_total)}</s> → <b>${peso(v.new_total)}</b></div>
            <div><b>Reason:</b> ${escapeHtml(v.reason)}</div>
        </div>`).join('');
}
function closeBillHistory() { $('billHistoryModal').classList.remove('open'); }

/* ---- Repairs ---- */
async function submitRepair(e) {
    e.preventDefault();
    const btn = e.target.querySelector('button[type="submit"]');
    setBtnLoading(btn, true, 'Submitting...');
    try {
        const r = await api('repairs_create', {
            room: $('repairRoomNum').value.trim(),
            description: $('repairDesc').value.trim(),
            category: $('repairCategory').value,
            urgency: $('repairUrgency').value
        }, 'POST');
        if (r.success) {
            showToast('Repair ticket submitted!', 'success');
            $('repairRoomNum').value = ''; $('repairDesc').value = '';
            await refreshAll();
        } else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function updateRepairStatus(id, status) {
    const need = { 'RESOLVED': 'resolve', 'CANCELLED': 'cancel' }[status];
    if (need) { openTicketStatusModal(id, status, need); return; }
    await submitTicketStatus(id, status, {});
}

async function setRepairmanSpecialty(id, specialty) {
    const r = await api('repairman_set_specialty', { id, specialty }, 'POST');
    if (r.success) { showToast('Specialty updated', 'success'); await refreshAll(); }
    else showToast(r.error || 'Could not update specialty', 'danger');
}

async function assignRepair(id, assignedTo) {
    const val = parseInt(assignedTo, 10) || 0;
    const r = await api('repairs_assign', { id, assigned_to: val }, 'POST');
    if (r.success) {
        showToast(val === 0 ? `Ticket ${id} unassigned` : `Ticket ${id} assigned to ${r.assigned_to_name || 'staff'}`, 'success');
        await refreshAll();
    } else showToast(r.error || 'Failed', 'danger');
}

const REPAIR_STATUSES = ['PENDING', 'IN PROGRESS', 'RESOLVED', 'CANCELLED'];

function renderRepairs() {
    const tbody = $('repairsTableBody');
    if (!tbody) return;

    const s = ($('repairSearch')?.value || '').toLowerCase();
    const st = mselGet('repairStatus');
    const uf = mselGet('repairUrgencyFilter');
    const af = mselGet('repairAssignmentFilter');

    const isAdmin = isAdminLike();
    const isRepairman = State.currentUser.role === 'repairman';
    const myId = parseInt(State.currentUser.id, 10);

    let list = State.repairs.filter(t => {
        const m = !s
            || (ticketCode(t.id).toLowerCase().includes(s) || String(t.id).includes(s))
            || (t.room || '').toLowerCase().includes(s)
            || (t.description || '').toLowerCase().includes(s)
            || (t.reporter_name || '').toLowerCase().includes(s)
            || (t.assigned_to_name || '').toLowerCase().includes(s);

        const afOk = !af.length || af.some(v => v === 'mine' ? t.assigned_to == myId : v === 'unassigned' ? !t.assigned_to : v === 'assigned' ? !!t.assigned_to : false);

        return m && (!st.length || st.includes(t.status)) && (!uf.length || uf.includes(t.urgency)) && afOk;
    });

    if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="9" style="text-align:center;padding:20px;">${emptyState('wrench', 'No tickets found', 'Try adjusting your filters.')}</td></tr>`;
        return;
    }

    const urgOrder = { High: 1, Medium: 2, Low: 3 };
    list.sort((a, b) => (urgOrder[a.urgency] || 4) - (urgOrder[b.urgency] || 4));

    tbody.innerHTML = list.map(t => {
        let updateUI = '';
        const nextOpts = allowedRepairNext(t);
        const stepBtn = { 'IN PROGRESS': ['Start', 'btn-primary'], 'RESOLVED': ['Resolve', 'btn-success'], 'CANCELLED': ['Cancel', 'btn-danger'] };
        updateUI = nextOpts.map(st => `<button type="button" class="btn ${stepBtn[st][1]} btn-sm" onclick="updateRepairStatus('${t.id}', '${st}')">${stepBtn[st][0]}</button>`).join(' ') + ' ';
        if (t.status === 'RESOLVED' && t.assigned_to) {
            if (t.reported_by == parseInt(State.currentUser.id, 10)) {
                updateUI += `<button type="button" class="btn btn-warning btn-sm" onclick="openRateModal(${t.id})">${t.rating ? '★ ' + t.rating + '/5 · Change' : '★ Rate repairman'}</button> `;
            } else if (t.rating) {
                updateUI += `<span class="rating-stars" title="Tenant rating">${starsText(t.rating)}</span> `;
            }
        }
        updateUI += `<button type="button" class="glass-btn btn-sm" onclick="openTicketHistory(${t.id})">History</button>`;

        const bc = t.status === 'RESOLVED' ? 'badge-approved' : (t.status === 'CANCELLED' ? 'badge-danger' : (t.status === 'IN PROGRESS' ? 'badge-info' : 'badge-warning'));
        const uc = { Low: 'urgency-low', Medium: 'urgency-medium', High: 'urgency-high' }[t.urgency] || 'badge-info';

        const reporter = t.reported_by
            ? `<span class="user-link" onclick="openUserProfile(${t.reported_by})">
                 <span class="user-link-name" style="font-size:12px;">${escapeHtml(t.reporter_name || 'User #' + t.reported_by)}</span>
                 <span class="user-link-id">${escapeHtml(t.reporter_code || '')}</span>
               </span>`
            : '—';

        let assignUI = '';
        if (isAdmin) {
            const opts = State.staffList.map(u => {
                const selected = (t.assigned_to === u.id) ? 'selected' : '';
                return `<option value="${u.id}" ${selected}>${escapeHtml(u.name)} — ${u.specialty ? escapeHtml(specialtyLabel(u.specialty)) : 'No specialty set'}</option>`;
            }).join('');
            assignUI = `<select onchange="assignRepair('${t.id}', this.value)" class="glass-select" style="min-width:auto;font-size:11px;padding:6px 26px 6px 10px;">
                <option value="0" ${!t.assigned_to ? 'selected' : ''}>— Unassigned —</option>
                ${opts}
            </select>`;
        } else if (t.assigned_to && t.assigned_to_name) {
            assignUI = `<span class="user-link" onclick="openUserProfile(${t.assigned_to})">
                <span class="user-link-name" style="font-size:12px;">${escapeHtml(t.assigned_to_name)}</span>
                <span class="user-link-id">${escapeHtml(t.assigned_to_code || '')}</span>
            </span>`;
        } else {
            assignUI = `<span style="color:var(--text-muted);font-size:12px;">Unassigned</span>`;
        }

        return `<tr>
            <td><b>${ticketCode(t.id)}</b></td>
            <td>${reporter}</td>
            <td>Room ${escapeHtml(t.room)}</td>
            <td class="wrap">${escapeHtml(t.description)}</td>
            <td><span class="badge badge-info">${escapeHtml(t.category || 'Other')}</span></td>
            <td><span class="badge ${uc}">${t.urgency}</span></td>
            <td>${assignUI}</td>
            <td><span class="badge ${bc}">${t.status}</span></td>
            <td>${updateUI}</td>
        </tr>`;
    }).join('');
}

/* ---- Receipts ---- */
function receiptList() {
    fillRoomFilters();
    const base = State.applications.filter(a => a.status === 'APPROVED' && (isAdminLike() || a.student_id === State.currentUser.id));
    const seen = new Map(); base.forEach(a => { if (!seen.has(a.student_id)) seen.set(a.student_id, a); });
    mselSync('rcTenant', [...seen.values()].sort((x, y) => String(x.student_name).localeCompare(String(y.student_name)))
        .map(a => [String(a.student_id), `${a.student_name} (${a.student_code || a.student_id})`]));
    const q = ($('rcSearch')?.value || '').toLowerCase().trim(), bs = mselGet('rcRoom'), ts = mselGet('rcTenant'), rly = mselGet('rcLayout');
    const typeOf = {}; State.rooms.forEach(r => { typeOf[String(r.id)] = r.type || ''; });
    mselSync('rcType', [...new Set(base.map(a => typeOf[String(a.room_id)]).filter(Boolean))].sort().map(t => [t, t]));
    const tys = mselGet('rcType'), dFrom = $('rcFrom')?.value || '', dTo = $('rcTo')?.value || '';
    return { all: base, list: base.filter(a => {
        const due = String(a.due_date || '').slice(0, 10);
        return (!q || [`RCP-${a.id}`, a.student_name, a.student_code, a.room_id].some(v => String(v || '').toLowerCase().includes(q)))
            && (!ts.length || ts.includes(String(a.student_id)))
            && (!bs.length || bs.includes(String(a.room_id)))
            && roomLayoutMatch(a.room_id, rly)
            && (!tys.length || tys.includes(typeOf[String(a.room_id)]))
            && (!dFrom || due >= dFrom) && (!dTo || (due && due <= dTo));
    }) };
}
function rcClear() { ['rcSearch', 'rcFrom', 'rcTo'].forEach(id => { if ($(id)) $(id).value = ''; }); ['rcRoom', 'rcLayout', 'rcTenant', 'rcType'].forEach(mselReset); renderReceipts(); }

function renderReceipts() {
    const c = $('receiptContainer');
    if (!c) return;
    const { all, list } = receiptList();
    const note = $('rcCount'); if (note) note.textContent = `Showing ${list.length} of ${all.length} receipts`;

    if (!all.length) {
        c.innerHTML = `<div class="card">${emptyState('receipt', 'No receipts yet', 'Approved applications will show here.')}</div>`;
        return;
    }
    if (!list.length) {
        c.innerHTML = `<div class="card">${emptyState('receipt', 'No receipts match', 'Try clearing a filter.')}</div>`;
        return;
    }

    c.innerHTML = list.map(a => `
        <div class="receipt-card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
                <h4><svg class="icon"><use href="#i-building-user"></use></svg> OFFICIAL RECEIPT</h4>
                <span class="badge badge-approved">APPROVED</span>
            </div>
            <hr class="divider" style="margin:12px 0;">
            <p><b>Receipt No:</b> RCP-${a.id}</p>
            <p><b>Tenant:</b> ${escapeHtml(a.student_name)} (${escapeHtml(a.student_code || a.student_id)})</p>
            <p><b>Room & Bed:</b> Room ${escapeHtml(a.room_id)} (${a.selected_bed})</p>
            <p><b>Monthly Rate:</b> <span style="color:var(--success);font-weight:700;">${peso(a.monthly_rate)}</span></p>
            <p><b>Security Deposit:</b> ${peso(a.deposit_amount)}</p>
            <p><b>Due Date:</b> <span style="color:var(--warning);font-weight:600;">${a.due_date || 'Pending'}</span></p>
            <div style="margin-top:16px;">
                <button class="btn btn-purple btn-sm" onclick="downloadReceiptPDF(${a.id})">
                    <svg class="icon"><use href="#i-file-arrow-down"></use></svg> <span>Download PDF</span>
                </button>
                <button class="glass-btn btn-sm" onclick="printReceipt(${a.id})"><span>Print</span></button>
            </div>
        </div>`).join('');
}

/* ---- Payments ---- */
function renderHistory() {
    const tbody = $('historyTableBody');
    if (!tbody) return;

    const isCtrl = isAdminLike();
    const s = ($('paymentSearch')?.value || '').toLowerCase();
    const st = mselGet('paymentStatus');
    const pTn = new Map(); (State.payments || []).forEach(h => { if (!pTn.has(String(h.tenant_id))) pTn.set(String(h.tenant_id), `${h.tenant_name || 'Tenant'}${h.tenant_code ? ' (' + h.tenant_code + ')' : ''}`); });
    if (isCtrl) mselSync('payFTenant', [...pTn.entries()].sort((x, y) => x[1].localeCompare(y[1])));
    const pTen = mselGet('payFTenant'), pTyp = mselGet('payFType');
    const pFrom = $('paymentFrom')?.value || '', pTo = $('paymentTo')?.value || '';
    const aMinRaw = ($('paymentMin')?.value || '').trim(), aMaxRaw = ($('paymentMax')?.value || '').trim();
    const aMin = aMinRaw === '' ? null : Number(aMinRaw), aMax = aMaxRaw === '' ? null : Number(aMaxRaw);
    const badRange = aMin !== null && aMax !== null && aMin > aMax;

    const pendingContainer = $('pendingPaymentsContainer');
    if (pendingContainer) {
        if (isCtrl && State.pendingPayments.length > 0) {
            const pendingHtml = State.pendingPayments.map(p => `
                <tr>
                    <td>${fmtDate(p.created_at)}</td>
                    <td><span class="user-link" onclick="openUserProfile(${p.tenant_id})">
                        <span class="user-link-name">${escapeHtml(p.tenant_name)}</span>
                        <span class="user-link-id">${escapeHtml(p.tenant_code || '')}</span>
                    </span></td>
                    <td><span class="badge badge-warning">${paymentTypeLabel(p.payment_type)}</span>${p.bill_id ? '<br><span style="font-size:10px;">' + billCode(p.bill_id) + '</span>' : ''}</td>
                    <td class="right"><b>${peso(p.amount)}</b></td>
                    <td>${escapeHtml(p.method || '')}</td>
                    <td><div class="actions">
                        <button class="btn btn-success btn-sm" onclick="confirmPendingPayment(${p.id}, this)">
                            <svg class="icon"><use href="#i-check"></use></svg> <span>Approve</span>
                        </button>
                        <button class="btn btn-danger btn-sm" onclick="openRejectPaymentModal(${p.id})">
                            <svg class="icon"><use href="#i-xmark"></use></svg> <span>Reject</span>
                        </button>
                    </div></td>
                </tr>`).join('');

            pendingContainer.innerHTML = `<div class="card" style="border-color:var(--warning);">
                <h3 class="section-heading" style="color:var(--warning);">
                    <svg class="icon"><use href="#i-clock"></use></svg> Pending Payment Approvals (${State.pendingPayments.length})
                </h3>
                <div class="table-wrap"><table>
                    <thead><tr><th>Date</th><th>Tenant</th><th>Type</th><th class="right">Amount</th><th>Method</th><th>Action</th></tr></thead>
                    <tbody>${pendingHtml}</tbody>
                </table></div>
            </div>`;
        } else pendingContainer.innerHTML = '';
    }

    let list = State.payments.filter(h => {
        const m = !s
            || (h.description || '').toLowerCase().includes(s)
            || (h.tenant_name || '').toLowerCase().includes(s)
            || (h.tenant_code || '').toLowerCase().includes(s);
        const day = String(h.created_at || '').slice(0, 10);
        return m && (!st.length || st.includes(h.status))
            && (!pTen.length || pTen.includes(String(h.tenant_id)))
            && (!pTyp.length || pTyp.includes(h.payment_type))
            && (!pFrom || day >= pFrom) && (!pTo || (day && day <= pTo))
            && !badRange
            && (aMin === null || Number(h.amount) >= aMin - 0.004)
            && (aMax === null || Number(h.amount) <= aMax + 0.004);
    });

    // Admins review pending payments in the card above; they only appear here when "Pending" is ticked on purpose.
    if (isCtrl && !st.includes('PENDING')) list = list.filter(h => h.status !== 'PENDING');

    if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center;padding:20px;">${badRange ? emptyState('credit-card', 'No payments found', 'The minimum amount is higher than the maximum.') : emptyState('credit-card', 'No payments found')}</td></tr>`;
        return;
    }

    tbody.innerHTML = list.map(h => {
        const statusBadge = h.status === 'PAID' ? 'badge-approved' : h.status === 'PENDING' ? 'badge-warning' : h.status === 'REJECTED' ? 'badge-danger' : 'badge-pending';
        const typeColors = { rent: 'badge-info', deposit: 'badge-purple', deposit_used: 'badge-warning', advance: 'badge-approved', other: 'badge-info' };
        const typeBadge = typeColors[h.payment_type] || 'badge-info';

        const depositBalance = isCtrl ? (State.deposits[String(h.tenant_id)] || 0) : 0;
        let depositCell = escapeHtml(h.deposit_held || '—');
        if (isCtrl && depositBalance > 0 && h.status === 'PAID') {
            depositCell = `<div style="display:flex;flex-direction:column;gap:4px;align-items:flex-start;">
                <span style="font-size:11px;color:var(--warning);font-weight:700;">Bal: ${peso(depositBalance)}</span>
                <button class="btn btn-warning btn-sm" onclick="openUseDepositModal(${h.tenant_id}, '${escapeHtml(h.tenant_name).replace(/'/g, "\\'")}')">
                    <svg class="icon"><use href="#i-hand-holding-dollar"></use></svg>
                </button>
            </div>`;
        }

        const reason = h.status === 'REJECTED' && h.rejection_reason ? `<br><span style="font-size:10px;color:var(--danger);">${escapeHtml(h.rejection_reason)}</span>` : '';
        const autoTag = h.auto_applied ? ' <span class="badge badge-purple" style="font-size:9px;">AUTO</span>' : '';

        return `<tr>
            <td>${fmtDate(h.created_at)}</td>
            <td><span class="user-link" onclick="openUserProfile(${h.tenant_id})">
                <span class="user-link-name">${escapeHtml(h.tenant_name)}</span>
                <span class="user-link-id">${escapeHtml(h.tenant_code || '')}</span>
            </span></td>
            <td><span class="badge ${typeBadge}">${paymentTypeLabel(h.payment_type)}</span>${autoTag}</td>
            <td class="wrap">${escapeHtml(h.description)}${reason}</td>
            <td class="right"><b>${peso(h.amount)}</b></td>
            <td><span class="badge ${statusBadge}">${h.status}</span></td>
            <td>${depositCell}</td>
        </tr>`;
    }).join('');
}

async function confirmPendingPayment(id, btn) {
    setBtnLoading(btn, true, '');
    try { const r = await api('payments_confirm', { id }, 'POST'); if (r.success) { showToast('Payment approved', 'success'); await refreshAll(); } else showToast(r.error || 'Failed', 'danger'); }
    finally { setBtnLoading(btn, false); }
}

function openRejectPaymentModal(id) {
    $('rejectPaymentId').value = id; $('rejectReason').value = '';
    $('rejectPaymentModal').classList.add('open');
}

function closeRejectPaymentModal() { $('rejectPaymentModal').classList.remove('open'); }

async function confirmRejectPayment(e) {
    e.preventDefault();
    const btn = e.target.querySelector('button[type="submit"]');
    const id = $('rejectPaymentId').value;
    const reason = $('rejectReason').value.trim();
    if (!reason) { showToast('Reason is required', 'danger'); return; }
    setBtnLoading(btn, true, '');
    try {
        const r = await api('payments_reject', { id, reason }, 'POST');
        if (r.success) { showToast('Payment rejected', 'warning'); closeRejectPaymentModal(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function openPaymentModal() {
    const isAdmin = isAdminLike();
    const isTenantRole = State.currentUser.role === 'tenant';

    $('paymentModalTitle').textContent = isAdmin ? 'Record Payment' : 'Submit Payment';
    $('paymentTenantGroup').style.display = isAdmin ? 'block' : 'none';
    $('paymentAmountHint').textContent = isTenantRole ? 'Your payment will be reviewed by an admin.' : '';
    $('paymentDate').value = todayISO();
    $('paymentRef').value = ''; $('paymentNotes').value = '';
    $('paymentAmount').value = ''; $('paymentAmount').readOnly = false;
    State._payDue = null;
    $('paymentMethod').value = 'Cash';
    $('paymentType').value = 'rent';

    const tenantSel = $('paymentTenant');
    if (isAdmin) {
        tenantSel.innerHTML = '<option value="">-- Select Tenant --</option>';
        State.applications.filter(a => a.status === 'APPROVED').forEach(a => {
            tenantSel.innerHTML += `<option value="${a.student_id}">${escapeHtml(a.student_name)} (${escapeHtml(a.student_code || '')})</option>`;
        });
    } else if (isTenantRole) {
        tenantSel.innerHTML = `<option value="${State.currentUser.id}">${escapeHtml(State.currentUser.name)}</option>`;
    }

    $('paymentType').innerHTML = `
        <option value="rent">Monthly Rent</option>
        <option value="advance">Advance Payment</option>
        <option value="deposit">Add to Deposit</option>
        <option value="other">Other Payment</option>`;

    $('paymentTenantInfo').style.display = 'none';
    $('paymentModal').classList.add('open');
    if (isAdmin && tenantSel.value) await onPaymentTenantChange();
    else await loadPaymentDue();
}

/* Red payment notice -> open the payment form with the amount already filled in.
   The tenant only has to choose the payment method (Cash / GCash / Maya / Bank Transfer). */
async function payFromNotice(tenantId, payType) {
    await openPaymentModal();
    if (isAdminLike() && tenantId) {
        $('paymentTenant').value = String(tenantId);
        await onPaymentTenantChange();
    }
    $('paymentType').value = payType || 'rent';
    await loadPaymentDue();
    const m = $('paymentMethod');
    if (m) setTimeout(() => m.focus(), 150);
}

/* ---- Auto-filled payment amounts ---- */
async function loadPaymentDue() {
    const tid = isAdminLike() ? $('paymentTenant').value : State.currentUser.id;
    State._payDue = null;
    if (tid) {
        try {
            const r = await api('payments_due&tenant_id=' + encodeURIComponent(tid));
            if (r && r.success) State._payDue = r.due;
        } catch (e) { /* the server still enforces the amount */ }
    }
    applyPaymentDue();
}

function applyPaymentDue() {
    const type = $('paymentType').value;
    const amt = $('paymentAmount');
    const hint = $('paymentAmountHint');
    const due = State._payDue;
    const d = due && due[type];

    amt.readOnly = false;

    if (due && due.has_room === false && (type === 'rent' || type === 'deposit')) {
        amt.value = '';
        hint.textContent = 'No approved room yet, so there is nothing to pay.';
        return;
    }
    if (d && d.amount !== null && Number(d.amount) > 0) {
        amt.value = Number(d.amount).toFixed(2);
        amt.readOnly = !!d.locked;
        hint.textContent = d.note || (d.locked ? 'Amount is set automatically.' : 'Suggested amount.');
        return;
    }

    amt.value = '';
    if (d && d.note) hint.textContent = d.note;
    else if (type === 'other') hint.textContent = 'Enter the amount for this payment.';
    else if (State.currentUser.role === 'tenant') hint.textContent = 'Your payment will be reviewed by an admin.';
    else hint.textContent = '';
}

function closePaymentModal() { $('paymentModal').classList.remove('open'); }

async function onPaymentTenantChange() {
    const tid = $('paymentTenant').value;
    const info = $('paymentTenantInfo');
    loadPaymentDue();
    if (!tid) { info.style.display = 'none'; return; }

    const app = State.applications.find(a => a.student_id == tid && a.status === 'APPROVED');
    if (!app) { info.style.display = 'none'; return; }

    const r = await api('payments_deposit_balance&tenant_id=' + encodeURIComponent(tid));
    const bal = r.success ? Number(r.balance || 0) : 0;

    info.innerHTML = `
        <div class="info-row"><span class="label">Tenant</span><span class="value">${escapeHtml(app.student_name)}</span></div>
        <div class="info-row"><span class="label">Room</span><span class="value">${escapeHtml(app.room_id)} (${app.selected_bed})</span></div>
        <div class="info-row"><span class="label">Monthly Rate</span><span class="value accent">${peso(app.monthly_rate)}</span></div>
        <div class="info-row"><span class="label">Deposit Balance</span><span class="value ${bal > 0 ? 'warning' : ''}">${peso(bal)}</span></div>`;
    info.style.display = 'block';
}

function onPaymentTypeChange() {
    applyPaymentDue();
}

async function recordPayment(e) {
    e.preventDefault();
    const btn = $('paymentSubmitBtn');
    const isAdmin = isAdminLike();
    const isTenantRole = State.currentUser.role === 'tenant';

    const payload = {
        amount: parseFloat($('paymentAmount').value),
        payment_type: $('paymentType').value,
        method: $('paymentMethod').value,
        reference: $('paymentRef').value.trim(),
        notes: $('paymentNotes').value.trim(),
        payment_date: $('paymentDate').value
    };
    if (isAdmin) payload.tenant_id = $('paymentTenant').value;

    if (!payload.amount || payload.amount <= 0) { showToast('Please enter a valid amount', 'danger'); return; }
    if (isAdmin && !payload.tenant_id) { showToast('Please select a tenant', 'danger'); return; }

    setBtnLoading(btn, true, isTenantRole ? 'Submitting...' : 'Recording...');
    try {
        const r = await api('payments_submit', payload, 'POST');
        if (r.success) { showToast('Payment submitted for approval', 'success', 'Submitted'); closePaymentModal(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

function openUseDepositModal(tenantId, tenantName) {
    $('useDepositTenantId').value = tenantId;
    const bal = State.deposits[String(tenantId)] || 0;

    $('useDepositInfo').innerHTML = `
        <div class="info-row"><span class="label">Tenant</span><span class="value">${escapeHtml(tenantName)}</span></div>
        <div class="info-row"><span class="label">Available Balance</span><span class="value warning">${peso(bal)}</span></div>`;

    const billSel = $('useDepositBill');
    billSel.innerHTML = '<option value="">-- Select unpaid bill --</option>';
    State.bills.filter(b => b.tenant_id == tenantId && b.status !== 'PAID').forEach(b => {
        billSel.innerHTML += `<option value="${b.id}" data-total="${b.total}">${billCode(b.id)} • ${b.period} • ${peso(b.total)}</option>`;
    });

    $('useDepositAmount').value = '';
    $('useDepositModal').classList.add('open');
}

function closeUseDepositModal() { $('useDepositModal').classList.remove('open'); }

function onUseDepositBillChange() {
    const opt = $('useDepositBill').selectedOptions[0];
    if (opt && opt.dataset.total) $('useDepositAmount').value = Number(opt.dataset.total).toFixed(2);
}

async function confirmUseDeposit(e) {
    e.preventDefault();
    const btn = e.target.querySelector('button[type="submit"]');
    const tenantId = $('useDepositTenantId').value;
    const billId = $('useDepositBill').value;
    const amount = parseFloat($('useDepositAmount').value);

    if (!billId) { showToast('Please select a bill', 'danger'); return; }
    if (!amount || amount <= 0) { showToast('Please enter a valid amount', 'danger'); return; }

    const bal = State.deposits[String(tenantId)] || 0;
    if (amount > bal) { showToast(`Insufficient balance (${peso(bal)})`, 'danger'); return; }

    setBtnLoading(btn, true, 'Applying...');
    try {
        const r = await api('payments_use_deposit', { tenant_id: tenantId, amount, bill_id: billId }, 'POST');
        if (r.success) { showToast('Deposit applied', 'success'); closeUseDepositModal(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

/* ---- Summary & Charts ---- */
function ymd(d) {
    const p = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}
/** Current Summary period as {from, to, label}; from/to are '' when no period is chosen. */
function summaryRange() {
    const mode = $('summaryPeriod')?.value || 'all';
    const now = new Date();
    const monthName = (d) => d.toLocaleDateString('en-PH', { month: 'long', year: 'numeric' });
    const monthRange = (y, m) => ({ from: ymd(new Date(y, m, 1)), to: ymd(new Date(y, m + 1, 0)), label: monthName(new Date(y, m, 1)) });
    const dayAgo = (n) => { const d = new Date(now); d.setDate(d.getDate() - n); return d; };
    if (mode === 'today') return { from: ymd(now), to: ymd(now), label: 'Today' };
    if (mode === 'last_7') return { from: ymd(dayAgo(6)), to: ymd(now), label: 'Last 7 days' };
    if (mode === 'last_30') return { from: ymd(dayAgo(29)), to: ymd(now), label: 'Last 30 days' };
    if (mode === 'this_quarter') { const q = Math.floor(now.getMonth() / 3); return { from: ymd(new Date(now.getFullYear(), q * 3, 1)), to: ymd(new Date(now.getFullYear(), q * 3 + 3, 0)), label: `Q${q + 1} ${now.getFullYear()}` }; }
    if (mode === 'last_year') return { from: `${now.getFullYear() - 1}-01-01`, to: `${now.getFullYear() - 1}-12-31`, label: String(now.getFullYear() - 1) };
    if (mode === 'this_month') return monthRange(now.getFullYear(), now.getMonth());
    if (mode === 'last_month') return monthRange(now.getFullYear(), now.getMonth() - 1);
    if (mode === 'this_year') return { from: `${now.getFullYear()}-01-01`, to: `${now.getFullYear()}-12-31`, label: String(now.getFullYear()) };
    if (mode === 'month') {
        const v = $('summaryMonth')?.value || '';
        if (/^\d{4}-\d{2}$/.test(v)) return monthRange(Number(v.slice(0, 4)), Number(v.slice(5, 7)) - 1);
        return { from: '', to: '', label: '' };
    }
    if (mode === 'custom') {
        let f = $('summaryFrom')?.value || '', t = $('summaryTo')?.value || '';
        if (f && t && f > t) [f, t] = [t, f];
        const fmt = (s) => new Date(s + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
        const label = f && t ? `${fmt(f)} – ${fmt(t)}` : f ? `From ${fmt(f)}` : t ? `Up to ${fmt(t)}` : '';
        return { from: f, to: t, label };
    }
    return { from: '', to: '', label: '' };
}

function summaryQuery() {
    let q = 'summary_get';
    const t = mselGet('summaryTenant'), rm = mselGet('summaryRoom'), ly = mselGet('summaryLayout');
    if (t.length) q += '&tenant_id=' + encodeURIComponent(t.join(','));
    if (rm.length) q += '&room_id=' + encodeURIComponent(rm.join(','));
    if (ly.length) q += '&layout=' + encodeURIComponent(ly.join(','));
    const r = summaryRange();
    if (r.from) q += '&date_from=' + encodeURIComponent(r.from);
    if (r.to) q += '&date_to=' + encodeURIComponent(r.to);
    return q;
}

function onSummaryPeriodChange() {
    const mode = $('summaryPeriod').value;
    $('summaryMonthField').style.display = mode === 'month' ? '' : 'none';
    ['summaryFromField', 'summaryToField'].forEach(id => { if ($(id)) $(id).style.display = mode === 'custom' ? '' : 'none'; });
    if (mode === 'month' && !$('summaryMonth').value) $('summaryMonth').value = ymd(new Date()).slice(0, 7);
    if (mode === 'custom' && $('summaryFrom') && !$('summaryFrom').value && !$('summaryTo').value) {
        $('summaryFrom').value = ymd(new Date(new Date().getFullYear(), new Date().getMonth(), 1)); $('summaryTo').value = ymd(new Date());
    }
    document.querySelectorAll('#summaryQuick button').forEach(b => b.classList.toggle('on', b.dataset.p === mode));
    renderSummary();
}
function setSummaryPeriod(p) { const s = $('summaryPeriod'); if (!s) return; s.value = p; onSummaryPeriodChange(); }

function resetSummaryFilters() {
    ['summaryTenant', 'summaryRoom', 'summaryLayout'].forEach(mselReset);
    $('summaryPeriod').value = 'all';
    ['summaryMonth', 'summaryFrom', 'summaryTo'].forEach(id => { if ($(id)) $(id).value = ''; });
    onSummaryPeriodChange();
}

function setSelectOptions(sel, html) {
    if (!sel) return;
    const prev = sel.value;
    if (sel.dataset.sig === html) return;
    sel.innerHTML = html; sel.dataset.sig = html;
    if (prev && [...sel.options].some(o => o.value === prev)) sel.value = prev;
}

function fillSummaryPickers() {
    const seen = new Map();
    State.applications.filter(x => x.status === 'APPROVED' || x.status === 'VACATED').forEach(x => {
        const cur = seen.get(x.student_id);
        if (!cur || x.status === 'APPROVED') seen.set(x.student_id, x);
    });
    const tenants = [...seen.values()].sort((p, q) => String(p.student_name).localeCompare(String(q.student_name)));
    mselSync('summaryTenant', tenants.map(x => [String(x.student_id), `${x.student_name} (${x.student_code || x.student_id})`]));
    mselSync('summaryRoom', State.rooms.map(x => [String(x.id), 'Room ' + x.id]));
    fillRoomFilters();
}

function onSummaryScopeChange() { renderSummary(); }

async function renderSummary() {
    if (!isAdminLike()) return;
    const c = $('summaryStats');
    if (!c) return;
    fillSummaryPickers();

    const r = await api(summaryQuery());
    if (!r.success) { c.innerHTML = emptyState('chart-line', 'Unable to load summary', r.error || ''); return; }

    const scoped = r.scope && r.scope.type !== 'all';
    const per = summaryRange();
    const hasPer = !!(r.period && per.label);
    const card = (cls, label, value) => `<div class="stat-card ${cls}"><span class="stat-label">${label}</span><span class="stat-value">${value}</span></div>`;
    // Activity cards open the page that holds those records (same targets as the dashboard cards).
    const link = (cls, label, value, tab) => `<div class="stat-card ${cls} clickable" role="button" tabindex="0" title="Open ${tab === 'history' ? 'Payments' : tab === 'maintenance' ? 'Maintenance' : 'Billing'}" onclick="switchTab('${tab}')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();switchTab('${tab}')}"><span class="stat-label">${label}</span><span class="stat-value">${value}</span></div>`;
    c.innerHTML = `
        <div class="sum-group-title">Money</div>
        <div class="sum-row">
            ${hasPer
                ? card('accent', 'Earnings in Period', peso(r.period_earnings))
                : card('accent', 'Total Earnings', peso(r.total_earnings))}
            ${card('success', 'This Month', peso(r.month_earnings))}
            ${card('teal', 'This Year', peso(r.year_earnings))}
            ${card('warning', scoped ? 'Monthly Rent' : 'Monthly Bills', peso(r.monthly_bills))}
            ${card('danger', hasPer ? 'Unpaid (due in period)' : 'Amount Unpaid', peso(r.unpaid_amount))}
            ${card('accent', 'Deposits Held', peso(r.deposits_held))}
        </div>
        <div class="sum-group-title">Activity</div>
        <div class="sum-row">
            ${link('', 'Active Tenants', r.active_tenants, 'billing')}
            ${link('danger', hasPer ? 'Unpaid Bills (in period)' : 'Unpaid Bills', r.unpaid_bills, 'billing')}
            ${link(Number(r.overdue_bills) > 0 ? 'danger' : '', 'Overdue Bills', r.overdue_bills, 'billing')}
            ${link('warning', 'Payments Awaiting Approval', r.pending_payments, 'history')}
            ${link('', 'Open Repairs', r.open_repairs, 'maintenance')}
        </div>`;

    const sc = r.scope || { type: 'all' };
    const info = $('summaryScopeInfo');
    if (info) {
        const chips = [];
        chips.push(sc.type === 'tenant'
            ? `${sc.label} • ${sc.code || ''} • ${sc.room_id ? 'Room ' + sc.room_id : 'no room right now'}`
            : sc.type === 'custom'
                ? `${sc.label} • ${sc.tenants} tenant${sc.tenants === 1 ? '' : 's'} in scope`
            : sc.type === 'room'
                ? `${sc.label} • ${sc.room_type || ''} • ${sc.occupied}/${sc.capacity} beds occupied • ${(sc.occupants || []).length ? 'Tenants: ' + sc.occupants.join(', ') : 'no tenants right now'}`
                : 'Whole dorm');
        chips.push(hasPer ? 'Period: ' + per.label : 'Period: all time');
        if (hasPer) chips.push('Period applies to earnings, payments and bills by due date');
        info.innerHTML = chips.map((t, i) => `<span class="sum-chip${i === 1 && hasPer ? ' on' : ''}">${escapeHtml(t)}</span>`).join('');
    }

    State._summaryRecent = r.recent_payments || [];
    renderSummaryRecent();

    State._summary = r;
    if (State.activeTab === 'summary') renderCharts();
}

/* Summary > Recent payments: filters apply to the latest payments of the current Summary selection. */
function renderSummaryRecent() {
    const rb = $('summaryRecentBody'); if (!rb) return;
    const all = State._summaryRecent || [];
    const tn = new Map(); all.forEach(p => { if (!tn.has(String(p.tenant_id))) tn.set(String(p.tenant_id), `${p.tenant_name || 'Tenant'}${p.tenant_code ? ' (' + p.tenant_code + ')' : ''}`); });
    mselSync('sumRecentTenant', [...tn.entries()].sort((x, y) => x[1].localeCompare(y[1])));
    const q = ($('sumRecentSearch')?.value || '').toLowerCase().trim();
    const st = mselGet('sumRecentStatus'), ty = mselGet('sumRecentType'), te = mselGet('sumRecentTenant');
    const from = $('sumRecentFrom')?.value || '', to = $('sumRecentTo')?.value || '';
    const list = all.filter(p => {
        const day = String(p.payment_date || '').slice(0, 10);
        return (!q || String(p.tenant_name || '').toLowerCase().includes(q) || String(p.tenant_code || '').toLowerCase().includes(q))
            && (!st.length || st.includes(p.status)) && (!ty.length || ty.includes(p.payment_type))
            && (!te.length || te.includes(String(p.tenant_id)))
            && (!from || day >= from) && (!to || (day && day <= to));
    });
    const SHOW = 50, shown = list.slice(0, SHOW);
    const note = $('sumRecentCount'); if (note) note.textContent = all.length ? `Showing ${shown.length} of ${list.length}${list.length !== all.length ? ' matching' : ''} payments` : '';
    rb.innerHTML = shown.length ? shown.map(p => `<tr>
            <td>${escapeHtml(p.payment_date || '')}</td><td>${escapeHtml(p.tenant_name || '')}</td>
            <td>${escapeHtml(mhLabel(p.payment_type))}</td><td class="right">${peso(p.amount)}</td>
            <td><span class="badge ${p.status === 'PAID' ? 'badge-approved' : p.status === 'REJECTED' ? 'badge-danger' : 'badge-pending'}">${escapeHtml(p.status)}</span></td></tr>`).join('')
        : `<tr><td colspan="5">${all.length ? emptyState('magnifying-glass', 'No payments match', 'Try clearing a filter or widening the dates.') : emptyState('receipt', 'No payments yet', 'Payments for this selection will appear here.')}</td></tr>`;
}

function renderCharts() {
    const earnCanvas = $('chartEarnings');
    const payCanvas = $('chartPayments');
    if (!earnCanvas || !payCanvas) return;
    if (!State._summary) return;

    drawBarChart(earnCanvas, {
        labels: State._summary.period ? ['Selected period', 'This Month', 'This Year', 'Total'] : ['This Month', 'This Year', 'Total'],
        values: (State._summary.period ? [Number(State._summary.period_earnings || 0)] : []).concat([
            Number(State._summary.month_earnings || 0),
            Number(State._summary.year_earnings || 0),
            Number(State._summary.total_earnings || 0)
        ]),
        colors: State._summary.period ? ['#FBBF24', '#30D158', '#32ADE6', '#0A84FF'] : ['#30D158', '#32ADE6', '#0A84FF']
    });

    const ps = State._summary.payment_status;
    const paid = ps ? ps.PAID : State.payments.filter(p => p.status === 'PAID').length;
    const pending = ps ? ps.PENDING : State.payments.filter(p => p.status === 'PENDING').length;
    const rejected = ps ? ps.REJECTED : State.payments.filter(p => p.status === 'REJECTED').length;

    drawDonutChart(payCanvas, {
        labels: ['Paid', 'Pending', 'Rejected'],
        values: [paid, pending, rejected],
        colors: ['#30D158', '#FF9F0A', '#FF453A']
    });
}

function drawBarChart(canvas, { labels, values, colors }) {
    const dpr = window.devicePixelRatio || 1;
    const rect = canvas.getBoundingClientRect();
    canvas.width = rect.width * dpr;
    canvas.height = rect.height * dpr;
    const ctx = canvas.getContext('2d');
    ctx.scale(dpr, dpr);

    const W = rect.width, H = rect.height;
    const padding = { top: 30, right: 20, bottom: 40, left: 20 };
    const chartW = W - padding.left - padding.right;
    const chartH = H - padding.top - padding.bottom;

    const maxVal = Math.max(...values, 1);
    const barW = chartW / values.length * 0.6;
    const gap = chartW / values.length;

    ctx.clearRect(0, 0, W, H);
    ctx.font = '11px Inter, system-ui, sans-serif';
    ctx.textAlign = 'center';

    values.forEach((val, i) => {
        const barH = (val / maxVal) * chartH;
        const x = padding.left + i * gap + (gap - barW) / 2;
        const y = padding.top + chartH - barH;

        const radius = 8;
        ctx.beginPath();
        ctx.moveTo(x, y + radius);
        ctx.quadraticCurveTo(x, y, x + radius, y);
        ctx.lineTo(x + barW - radius, y);
        ctx.quadraticCurveTo(x + barW, y, x + barW, y + radius);
        ctx.lineTo(x + barW, padding.top + chartH);
        ctx.lineTo(x, padding.top + chartH);
        ctx.closePath();

        const grad = ctx.createLinearGradient(x, y, x, padding.top + chartH);
        grad.addColorStop(0, colors[i % colors.length]);
        grad.addColorStop(1, colors[i % colors.length] + '80');
        ctx.fillStyle = grad;
        ctx.fill();

        ctx.fillStyle = '#fff';
        ctx.font = 'bold 12px Inter, system-ui, sans-serif';
        ctx.fillText('₱' + Number(val).toLocaleString(), x + barW / 2, y - 8);

        ctx.fillStyle = '#8E8E93';
        ctx.font = '11px Inter, system-ui, sans-serif';
        ctx.fillText(labels[i], x + barW / 2, padding.top + chartH + 20);
    });
}

function drawDonutChart(canvas, { labels, values, colors }) {
    const dpr = window.devicePixelRatio || 1;
    const rect = canvas.getBoundingClientRect();
    canvas.width = rect.width * dpr;
    canvas.height = rect.height * dpr;
    const ctx = canvas.getContext('2d');
    ctx.scale(dpr, dpr);

    const W = rect.width, H = rect.height;
    const cx = W / 2, cy = H / 2;
    const radius = Math.min(W, H) / 2 - 20;
    const innerR = radius * 0.6;

    const total = values.reduce((s, v) => s + v, 0);
    ctx.clearRect(0, 0, W, H);

    if (total === 0) {
        ctx.fillStyle = '#8E8E93';
        ctx.font = '13px Inter, system-ui, sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText('No payment data', cx, cy);
        return;
    }

    let startAngle = -Math.PI / 2;
    values.forEach((val, i) => {
        if (val === 0) return;
        const sliceAngle = (val / total) * 2 * Math.PI;
        ctx.beginPath();
        ctx.arc(cx, cy, radius, startAngle, startAngle + sliceAngle);
        ctx.arc(cx, cy, innerR, startAngle + sliceAngle, startAngle, true);
        ctx.closePath();
        ctx.fillStyle = colors[i % colors.length];
        ctx.fill();
        startAngle += sliceAngle;
    });

    ctx.fillStyle = '#fff';
    ctx.font = 'bold 24px Inter, system-ui, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText(total, cx, cy + 4);

    ctx.fillStyle = '#8E8E93';
    ctx.font = '11px Inter, system-ui, sans-serif';
    ctx.fillText('Total', cx, cy + 24);

    const legendY = H - 10;
    let legendX = 20;
    ctx.font = '11px Inter, system-ui, sans-serif';
    ctx.textAlign = 'left';
    labels.forEach((label, i) => {
        if (values[i] === 0) return;
        ctx.fillStyle = colors[i];
        ctx.beginPath();
        ctx.arc(legendX, legendY, 5, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#8E8E93';
        ctx.fillText(`${label} (${values[i]})`, legendX + 10, legendY + 4);
        legendX += 90;
    });
}

let chartResizeTimer;
window.addEventListener('resize', () => {
    clearTimeout(chartResizeTimer);
    chartResizeTimer = setTimeout(() => {
        if (State.activeTab === 'summary' && isAdminLike()) renderCharts();
    }, 200);
});

/* ---- Profitability ---- */
async function renderProfitability() {
    if (!isAdminLike()) return;
    const tbody = $('profitabilityTableBody');
    if (!tbody) return;

    const r = await api('profitability_get');
    if (!r.success || !r.rooms.length) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center;padding:20px;">${emptyState('chart-line', 'No profitability data yet')}</td></tr>`;
        return;
    }

    State.profitability = r.rooms;
    tbody.innerHTML = r.rooms.map(rm => {
        const rateColor = rm.occupancy_rate >= 80 ? 'var(--success)' : rm.occupancy_rate >= 50 ? 'var(--warning)' : 'var(--danger)';
        return `<tr>
            <td><b>${escapeHtml(rm.id)}</b></td>
            <td>${escapeHtml(rm.type)}</td>
            <td class="center">${rm.occupied}/${rm.capacity}</td>
            <td class="right">${peso(rm.monthly_recurring)}</td>
            <td class="right">${peso(rm.total_revenue)}</td>
            <td class="center"><b style="color:${rateColor};">${rm.occupancy_rate}%</b></td>
        </tr>`;
    }).join('');
}

/* ---- Audit ---- */
function renderAudit() {
    const tbody = $('auditTableBody');
    if (!tbody) return;

    const s = ($('auditSearch')?.value || '').toLowerCase();
    const acts = [...new Set((State.audit || []).map(x => x.action).filter(Boolean))].sort();
    mselSync('auditAction', acts.map(x => [x, x.replace(/_/g, ' ').toLowerCase().replace(/^./, c => c.toUpperCase())]));
    const a = mselGet('auditAction');
    const au = new Map(); (State.audit || []).forEach(x => { if (x.user_id != null && !au.has(String(x.user_id))) au.set(String(x.user_id), `${x.user_name || 'User'}${x.user_code ? ' (' + x.user_code + ')' : ''}`); });
    mselSync('auditUser', [...au.entries()].sort((x, y) => x[1].localeCompare(y[1])));
    const u = mselGet('auditUser'), dFrom = $('auditFrom')?.value || '', dTo = $('auditTo')?.value || '';

    let list = State.audit.filter(x => {
        const m = !s
            || (x.user_name || '').toLowerCase().includes(s)
            || (x.details || '').toLowerCase().includes(s)
            || (x.user_code || '').toLowerCase().includes(s);
        const day = String(x.created_at || '').slice(0, 10);
        return m && (!a.length || a.includes(x.action)) && (!u.length || u.includes(String(x.user_id)))
            && (!dFrom || day >= dFrom) && (!dTo || (day && day <= dTo));
    });
    const note = $('auditCount'); if (note) note.textContent = `Showing ${list.length} of ${State.audit.length} records`;

    if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="4" style="text-align:center;padding:20px;">${State.audit.length ? emptyState('magnifying-glass', 'No records match', 'Try clearing a filter or widening the dates.') : emptyState('clipboard-list', 'No audit records')}</td></tr>`;
        return;
    }

    const actionColors = {
        LOGIN: 'badge-info', LOGOUT: 'badge-info', REGISTER: 'badge-purple',
        APPROVE: 'badge-approved', REJECT: 'badge-danger', UNLOCK: 'badge-approved',
        LOGIN_FAIL: 'badge-danger',
        ROOM_ADD: 'badge-approved', ROOM_EDIT: 'badge-warning', ROOM_DELETE: 'badge-danger',
        BILL: 'badge-info', PAYMENT: 'badge-approved', REPAIR: 'badge-warning',
        PROFILE_EDIT: 'badge-purple', LANDING_EDIT: 'badge-purple', APPLY: 'badge-info'
    };

    tbody.innerHTML = list.map(x => `
        <tr>
            <td><span style="font-size:11px;color:var(--text-muted)">${fmtDate(x.created_at)}</span></td>
            <td><span class="user-link" onclick="openUserProfile(${x.user_id})">
                <span class="user-link-name">${escapeHtml(x.user_name)}</span>
                <span class="user-link-id">${escapeHtml(x.user_code || '')}</span>
            </span></td>
            <td><span class="badge ${actionColors[x.action] || 'badge-info'}">${escapeHtml(x.action)}</span></td>
            <td class="wrap">${escapeHtml(x.details || '')}</td>
        </tr>`).join('');
}

/* ---- Room Management ---- */
function renderAdminRoomsTable() {
    const tbody = $('adminRoomsTableBody');
    if (!tbody) return;

    ensureRoomPriceFilter('adminRoom');
    const canManage = canManageRooms();
    // Maintenance status changes are also room edits and use the same role rule.
    const canToggleMaintenance = canManage;
    const addButton = $('addRoomBtn');
    if (addButton) addButton.style.display = canManage ? '' : 'none';

    fillRoomFilters();
    syncRoomTenantFilters();
    const occ = roomOccupantsMap();
    const note = $('adminRoomCount');

    if (!State.rooms.length) {
        const hint = canManage
            ? 'Click "Add Room" to create one.'
            : 'Ask a System Admin or Superadmin to configure rooms.';
        tbody.innerHTML = `<tr><td colspan="10" style="text-align:center;padding:20px;">${emptyState('bed', 'No rooms yet', hint)}</td></tr>`;
        if (note) note.textContent = '';
        return;
    }

    const aq = ($('adminRoomSearch')?.value || '').toLowerCase().trim();
    const at = mselGet('adminRoomTenant'), ab = mselGet('adminRoomPick'), ao = mselGet('adminRoomOcc'), ast = mselGet('adminRoomState'), al = mselGet('adminRoomLayout'), abds = mselGet('adminRoomBeds'), atks = mselGet('adminRoomTaken');
    const shownRooms = State.rooms.filter(r => roomPriceMatch(r, 'adminRoom')
        && roomOccMatch(r, occ, aq, at, ao)
        && (!ab.length || ab.includes(String(r.id)))
        && roomLayoutMatch(r, al) && roomBedsMatch(r, abds, atks)
        && (!ast.length || ast.includes(r.status === 'maintenance' ? 'maintenance' : 'active')));
    if (note) note.textContent = `Showing ${shownRooms.length} of ${State.rooms.length} rooms`;
    if (!shownRooms.length) {
        tbody.innerHTML = `<tr><td colspan="10" style="text-align:center;padding:20px;">${emptyState('magnifying-glass', 'No rooms match', 'Try clearing a filter, or choose a different price range.')}</td></tr>`;
        return;
    }

    tbody.innerHTML = shownRooms.map(r => {
        const img = r.image
            ? `<img src="${escapeHtml(r.image)}" style="width:60px;height:42px;object-fit:cover;border-radius:8px;" loading="lazy">`
            : `<div style="width:60px;height:42px;background:var(--bg-input);border-radius:8px;display:flex;align-items:center;justify-content:center;color:var(--text-muted);">
                 <svg class="icon" style="width:16px;height:16px;"><use href="#i-image"></use></svg>
               </div>`;
        const st = r.status === 'maintenance' ? '<span class="badge badge-warning">MAINT</span>' : '<span class="badge badge-approved">ACTIVE</span>';
        const actions = [];

        if (canManage) {
            actions.push(`<button class="glass-icon-btn" style="width:34px;height:34px;min-height:34px;" onclick="openRoomModal('${r.id}')" title="Edit room" aria-label="Edit room ${escapeHtml(r.id)}">
                <svg class="icon" style="width:11px;height:11px;"><use href="#i-pen-to-square"></use></svg>
            </button>`);
        }
        if (canToggleMaintenance) {
            actions.push(`<button class="glass-icon-btn" style="width:34px;height:34px;min-height:34px;" onclick="toggleRoomMaintenance('${r.id}', this)" title="Toggle maintenance" aria-label="Toggle maintenance for room ${escapeHtml(r.id)}">
                <svg class="icon" style="width:11px;height:11px;"><use href="#i-wrench"></use></svg>
            </button>`);
        }
        if (canManage) {
            actions.push(`<button class="glass-icon-btn" style="width:34px;height:34px;min-height:34px;color:var(--danger);" onclick="deleteRoom('${r.id}', this)" title="Delete room" aria-label="Delete room ${escapeHtml(r.id)}">
                <svg class="icon" style="width:11px;height:11px;"><use href="#i-xmark"></use></svg>
            </button>`);
        }

        return `<tr>
            <td>${img}</td>
            <td><b>${escapeHtml(r.id)}</b></td>
            <td>${escapeHtml(r.type)}</td>
            <td>${roomLayoutChip(r)}</td>
            <td class="center">${r.occupied}/${r.capacity}</td>
            <td class="right">${peso(r.price)}<div style="margin-top:4px;">${roomTierBadge(r.price)}</div></td>
            <td class="right">${peso(r.deposit)}</td>
            <td class="room-tenant-cell">${(occ.get(String(r.id)) || []).length
                ? (occ.get(String(r.id))).map(t => `<div><span class="user-link" onclick="openUserProfile(${Number(t.student_id)})"><span class="user-link-name">${escapeHtml(t.student_name)}</span></span>${t.selected_bed ? ` <span class="notes-hint" style="margin:0;display:inline;">${escapeHtml(t.selected_bed)}</span>` : ''}</div>`).join('')
                : '<span class="room-tenants-none">No tenants</span>'}</td>
            <td>${st}</td>
            <td><div class="actions">${actions.join('') || '<span style="color:var(--text-muted);">—</span>'}</div></td>
        </tr>`;
    }).join('');
}

function openRoomModal(id) {
    if (!canManageRooms()) {
        showToast('Only System Admins and Superadmins can create or edit rooms.', 'danger');
        return;
    }
    const modal = $('roomEditModal');
    if (id) {
        const r = State.rooms.find(x => x.id === id);
        if (!r) return;
        $('modalRoomEditId').value = id;
        $('modalRoomNumber').value = r.id;
        $('modalRoomType').value = r.type;
        $('modalRoomCapacity').value = r.capacity;
        $('modalRoomPrice').value = r.price;
        $('modalRoomDeposit').value = r.deposit;
        $('modalRoomLayout').value = r.layout || 'standard';
        State.pendingImageData = r.image || null;
        setRoomImagePreview(r.image || '');
    } else {
        $('modalRoomEditId').value = '';
        $('modalRoomNumber').value = '';
        $('modalRoomType').value = '';
        $('modalRoomCapacity').value = 1;
        $('modalRoomPrice').value = 0;
        $('modalRoomDeposit').value = 0;
        $('modalRoomLayout').value = 'standard';
        State.pendingImageData = null;
        setRoomImagePreview('');
    }
    updateLayoutGuide();
    modal.classList.add('open');
}

function updateLayoutGuide() {
    const layout = $('modalRoomLayout').value;
    const guide = LAYOUT_GUIDES[layout] || LAYOUT_GUIDES.standard;
    const content = $('layoutGuideContent');
    if (!content) return;

    const count = guide.preview;
    const cols = layout === 'solo' ? 1 : (layout === 'wide' || layout === 'cols-3') ? 3 : 2;

    let previewHtml = `<div class="layout-guide-grid" style="grid-template-columns:repeat(${cols},1fr);">`;
    for (let i = 0; i < count; i++) {
        previewHtml += `<div class="layout-guide-cell">
            <svg class="icon" style="width:18px;height:18px;"><use href="#i-bed"></use></svg>
        </div>`;
    }
    previewHtml += '</div>';
    content.innerHTML = `${guide.desc}${previewHtml}`;
}

function closeRoomModal() { $('roomEditModal').classList.remove('open'); }

async function onRoomImageSelected(e) {
    const file = e.target.files?.[0];
    if (!file) return;
    if (!file.type.startsWith('image/')) { showToast('Please select an image file', 'danger'); e.target.value = ''; return; }
    try {
        const data = await resizeImage(file);
        State.pendingImageData = data;
        setRoomImagePreview(data);
    } catch (err) { showToast(err.message || 'Image failed', 'danger'); }
    e.target.value = ''; // lets the same file be picked again after a removal
}

/* ---- Photo helpers: choose / change / remove ---- */
function setRoomImagePreview(src) {
    const has = !!src;
    const prev = $('roomImagePreview'), wrap = $('roomImageWrap'), drop = $('roomImageDrop');
    if (prev) prev.src = has ? src : '';
    if (wrap) wrap.style.display = has ? '' : 'none';
    if (drop) drop.style.display = has ? 'none' : '';
}

function removeRoomImage() {
    State.pendingImageData = null;
    const f = $('roomImageFile'); if (f) f.value = '';
    setRoomImagePreview('');
    showToast('Photo removed. Save the room to apply.', 'info');
}

function setProfilePhoto(src) {
    const has = !!src;
    const prev = $('profileAvatarPreview');
    if (prev) prev.src = has ? src : '';
    const frame = $('profileAvatarFrame'); if (frame) frame.classList.toggle('has-photo', has);
    const label = $('profilePhotoLabel'); if (label) label.textContent = has ? 'Change photo' : 'Upload photo';
    const rm = $('profilePhotoRemove'); if (rm) rm.style.display = has ? '' : 'none';
}

function removeProfilePhoto() {
    State._pendingAvatar = '';          // '' = remove (null = no change)
    const inp = $('profileImageInput'); if (inp) inp.value = '';
    setProfilePhoto('');
    showToast('Photo removed. Click "Save Profile" to apply.', 'info');
}

async function saveRoom(e) {
    e.preventDefault();
    if (!canManageRooms()) {
        showToast('You are not allowed to create or edit rooms.', 'danger');
        return;
    }
    const btn = e.target.querySelector('button[type="submit"]');
    const editId = $('modalRoomEditId').value;
    const capacity = parseInt($('modalRoomCapacity').value, 10);
    const price = parseFloat($('modalRoomPrice').value);
    const deposit = parseFloat($('modalRoomDeposit').value);

    if (capacity < CONFIG.MIN_BEDS) { showToast(`Minimum ${CONFIG.MIN_BEDS} bed`, 'danger'); return; }
    if (capacity > CONFIG.MAX_BEDS) { showToast(`Maximum ${CONFIG.MAX_BEDS} beds`, 'danger'); return; }
    if (price < 0 || price > 100000) { showToast('Price out of range', 'danger'); return; }
    if (deposit < 0 || deposit > 100000) { showToast('Deposit out of range', 'danger'); return; }

    const payload = {
        id: $('modalRoomNumber').value.trim(),
        type: $('modalRoomType').value.trim(),
        capacity, price, deposit,
        layout: $('modalRoomLayout').value.trim() || 'standard',
        image: State.pendingImageData || ''
    };
    if (!payload.id || !payload.type) { showToast('Room ID and type are required', 'danger'); return; }
    if (!/^[0-9]{1,9}$/.test(payload.id) && !(editId && payload.id === editId)) { showToast('Room ID must be numbers only (no letters or symbols).', 'danger'); return; }

    setBtnLoading(btn, true, 'Saving...');
    try {
        let r;
        if (editId) { payload.new_id = payload.id; payload.id = editId; r = await api('rooms_update', payload, 'POST'); }
        else r = await api('create_room', payload, 'POST');

        if (r.success) { showToast('Room saved', 'success'); closeRoomModal(); await refreshAll(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

async function toggleRoomMaintenance(id, btn) {
    if (!canManageRooms()) {
        showToast('Only System Admins and Superadmins can change room status.', 'danger');
        return;
    }
    setBtnLoading(btn, true, '');
    try {
        const r = await api('rooms_toggle_maintenance', { id }, 'POST');
        if (r.success) {
            showToast(`Room ${id} → ${r.status}`, 'success');
            await refreshAll();
        } else {
            showToast(r.error || 'Failed', 'danger');
        }
    } finally {
        setBtnLoading(btn, false);
    }
}

async function deleteRoom(id, btn) {
    if (!canManageRooms()) {
        showToast('You are not allowed to delete rooms.', 'danger');
        return;
    }
    if (!confirm(`Delete room ${id}? This cannot be undone.`)) return;
    setBtnLoading(btn, true, '');
    try { const r = await api('rooms_delete', { id }, 'POST'); if (r.success) { showToast('Room deleted', 'success'); await refreshAll(); } else showToast(r.error || 'Failed', 'danger'); }
    finally { setBtnLoading(btn, false); }
}

const VACATE_REASONS = [
    { code: 'noise', label: 'Noise or disturbance from other tenants' },
    { code: 'roommate', label: 'Problems with a roommate or housemate' },
    { code: 'cleanliness', label: 'Cleanliness, pests or bad smell' },
    { code: 'safety', label: 'Safety or security concerns' },
    { code: 'facilities', label: 'Broken or poor facilities (AC, water, power, Wi-Fi)' },
    { code: 'price', label: 'Rent is too expensive' },
    { code: 'room_change', label: 'Want a different room, bed or location' },
    { code: 'moving_out', label: 'Moving out of the dorm' },
    { code: 'personal', label: 'Personal or family reasons' },
    { code: 'other', label: 'Other (please explain)' }
];

function appBadgeClass(status) {
    if (status === 'APPROVED') return 'badge-approved';
    if (status === 'REJECTED') return 'badge-danger';
    if (status === 'VACATED') return 'badge-warning';
    return 'badge-pending';
}

function appStatusLabel(status) {
    return status === 'VACATED' ? 'LEFT ROOM' : status;
}

function openVacateModal(applicationId) {
    const id = Number(applicationId);
    const a = State.applications.find(x => Number(x.id) === id);
    if (!a || a.student_id !== State.currentUser?.id || a.status !== 'APPROVED') {
        showToast('Only your approved room can be left.', 'warning');
        return;
    }
    if (typeof moPendingFor === 'function' && moPendingFor(id)) {
        showToast('You already have a move-out request waiting for approval.', 'warning');
        return;
    }
    State.vacateAppId = id;
    $('vacateRoomInfo').textContent = `Room ${a.room_id} - ${a.selected_bed}. An administrator must approve your request. You keep your room until then.`;
    $('vacateReason').innerHTML = '<option value="">Select a reason...</option>'
        + VACATE_REASONS.map(r => `<option value="${r.code}">${escapeHtml(r.label)}</option>`).join('');
    $('vacateDetail').value = '';
    onVacateReasonChange();

    const dateEl = $('vacateDate');
    dateEl.min = moDateOffset(0);
    dateEl.max = moDateOffset(180);
    dateEl.value = moDateOffset(30);            // the standard notice period

    const unpaid = State.bills.filter(b => Number(b.tenant_id) === Number(State.currentUser.id) && b.status !== 'PAID').length;
    const warn = $('vacateBillWarning');
    if (unpaid > 0) {
        warn.textContent = `You have ${unpaid} unpaid bill(s). They are paid from your deposit when you leave.`;
        warn.style.display = 'block';
    } else {
        warn.style.display = 'none';
    }
    $('vacateEstimate').innerHTML = '';
    $('vacateModal').classList.add('open');
    moEstimateLoad();
}

function closeVacateModal() {
    $('vacateModal').classList.remove('open');
    State.vacateAppId = null;
}

function onVacateReasonChange() {
    const other = $('vacateReason').value === 'other';
    $('vacateDetail').required = other;
    $('vacateDetailReq').textContent = other ? '*' : '(optional)';
}

async function confirmVacate(e) {
    e.preventDefault();
    const id = State.vacateAppId;
    const code = $('vacateReason').value;
    const detail = $('vacateDetail').value.trim();
    const date = $('vacateDate').value;
    if (!id) return;
    if (!code) { showToast('Please choose a reason.', 'warning'); return; }
    if (code === 'other' && detail.length < 3) { showToast('Please tell us your reason.', 'warning'); return; }
    if (!date) { showToast('Choose the date you plan to move out.', 'warning'); return; }

    const btn = e.target.querySelector('button[type="submit"]');
    setBtnLoading(btn, true, 'Sending...');
    try {
        const r = await api('moveout_request', { id, reason_code: code, reason_detail: detail, move_out_date: date }, 'POST');
        if (r.success) {
            showToast(r.message || 'Move-out request sent.', 'success', 'Request sent');
            closeVacateModal();
            if (typeof moSync === 'function') await moSync();
            await refreshAll();
        } else {
            showToast(r.error || 'Could not send the request.', 'danger');
        }
    } finally {
        setBtnLoading(btn, false);
    }
}

/* ---- Sidebar show/hide (desktop) ---- */
function setSidebarHidden(hidden) {
    const layout = $('appLayout');
    if (!layout) return;
    layout.classList.toggle('sidebar-hidden', !!hidden);
    try { localStorage.setItem('dormflow_sidebar_hidden', hidden ? '1' : '0'); } catch (e) { /* storage unavailable */ }
}

function toggleSidebarHidden() {
    const layout = $('appLayout');
    if (layout) setSidebarHidden(!layout.classList.contains('sidebar-hidden'));
}

function applySavedSidebarState() {
    let hidden = false;
    try { hidden = localStorage.getItem('dormflow_sidebar_hidden') === '1'; } catch (e) { /* storage unavailable */ }
    setSidebarHidden(hidden);
}

function renderMyApplication() {
    const card = $('myApplicationCard');
    const content = $('myApplicationContent');
    if (!card || !content) return;

    if (State.currentUser?.role !== 'tenant') { card.style.display = 'none'; return; }
    const myApps = State.applications.filter(a => a.student_id === State.currentUser.id);
    if (!myApps.length) { card.style.display = 'none'; return; }

    card.style.display = 'block';
    content.innerHTML = myApps.map(a => {
        const bc = appBadgeClass(a.status);
        const canCancel = a.status === 'PENDING';
        return `<div style="display:flex;justify-content:space-between;align-items:center;padding:12px 14px;background:var(--bg-input);border-radius:12px;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
            <div>
                <div style="font-weight:600;">Room ${escapeHtml(a.room_id)} — ${escapeHtml(a.selected_bed)}</div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">Applied ${fmtDate(a.created_at)} • Move-in ${a.target_date}</div>
                ${a.status === 'VACATED' && a.vacate_reason ? `<div style="font-size:12px;color:var(--text-muted);margin-top:2px;">You left this room: ${escapeHtml(a.vacate_reason)}</div>` : ''}
                ${typeof moTenantNote === 'function' ? moTenantNote(a) : ''}
            </div>
            <div style="display:flex;gap:8px;align-items:center;">
                <span class="badge ${bc}">${appStatusLabel(a.status)}</span>
                ${a.status === 'APPROVED' && !(typeof moPendingFor === 'function' && moPendingFor(a.id)) ? `<button class="btn btn-danger btn-sm" onclick="openVacateModal(${Number(a.id)})">
                    <svg class="icon"><use href="#i-door-open"></use></svg> <span>Request to leave</span>
                </button>` : ''}
                ${canCancel ? `<button class="btn btn-danger btn-sm" onclick="deleteMyApplication(${Number(a.id)})">
                    <svg class="icon"><use href="#i-xmark"></use></svg> <span>Delete application</span>
                </button>` : ''}
            </div>
        </div>`;
    }).join('');
}

async function clearMyApplications() {
    if (!confirm('Cancel your pending application?')) return;
    const r = await api('apps_cancel_mine', {}, 'POST');
    if (r.success) { showToast('Application cancelled', 'success'); await refreshAll(); }
    else showToast(r.error || 'Failed', 'danger');
}

async function deleteMyApplication(applicationId) {
    const id = Number(applicationId);
    const application = State.applications.find(item => Number(item.id) === id);
    if (!Number.isInteger(id) || id < 1 || !application) {
        showToast('Application not found. Refresh your list.', 'warning');
        return;
    }
    if (application.student_id !== State.currentUser?.id || application.status !== 'PENDING') {
        showToast('Only your own pending application can be deleted.', 'danger');
        return;
    }
    if (!confirm(`Permanently delete your pending application for Room ${application.room_id}, Bed ${application.selected_bed}?`)) return;

    try {
        const csrf_token = await getCsrfToken();
        const result = await api('delete_application', { id, csrf_token }, 'POST');
        if (!result || !result.success) {
            showToast(result?.error || 'Could not delete the application.', 'danger');
            return;
        }
        showToast(result.message || 'Application deleted.', 'success');
        await refreshAll();
    } catch (error) {
        showToast(error.message || 'Could not delete the application.', 'danger');
    }
}

/* ---- Support / Chat ---- */
async function loadSupportStaff() {
    const r = await api('support_staff_online');
    if (!r.success) return;
    State.staffOnline = r.online || [];
    State.staffOffline = r.offline || [];
    State.mostActive = r.most_active || null;
    if (typeof r.unread === 'number') updateSupportBadge(r.unread);
}

function renderContacts() {
    const list = $('contactsList');
    if (!list) return;

    let html = '';
    const renderItem = (u) => `
        <div class="contact-item ${State.activeChatId === u.id ? 'active' : ''}" onclick="openChat(${u.id}, '${escapeHtml(u.name).replace(/'/g, "\\'")}')">
            <div>
                <div class="contact-name">
                    <span style="width:8px;height:8px;border-radius:50%;background:${u.is_online ? 'var(--success)' : 'var(--text-muted)'};display:inline-block;"></span>
                    ${escapeHtml(u.name)}
                </div>
                <span class="badge ${u.role === 'repairman' ? 'badge-warning' : 'badge-info'}">${roleWithSpecialty(u.role, u.specialty)}</span>
            </div>
            <div>${u.msg_count > 0 ? `${u.msg_count} messages` : 'No messages'}</div>
        </div>`;

    // Search box: every word typed must appear in the name or the role (accents ignored).
    const norm = (v) => String(v == null ? '' : v).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const toks = norm(($('contactSearch') || {}).value || '').split(/\s+/).filter(Boolean);
    const match = (u) => !toks.length || toks.every(t => norm(u.name + ' ' + roleWithSpecialty(u.role, u.specialty) + ' ' + (u.is_online ? 'online' : 'offline')).includes(t));
    const pinnedAll = (State.mostActive && State.mostActive.msg_count > 0) ? State.mostActive : null;
    const pinned = pinnedAll && match(pinnedAll) ? pinnedAll : null;
    const online = State.staffOnline.filter(u => (!pinnedAll || u.id !== pinnedAll.id) && match(u));
    const offline = State.staffOffline.filter(u => (!pinnedAll || u.id !== pinnedAll.id) && match(u));
    if (pinned) {
        html += `<div class="contact-group-label most-active">
            <svg class="icon" style="width:10px;height:10px;"><use href="#i-fire"></use></svg> Most Active
        </div>`;
        html += renderItem(pinned);
    }
    if (online.length) {
        html += `<div class="contact-group-label online">Online</div>`;
        html += online.map(u => renderItem(u)).join('');
    }
    if (offline.length) {
        html += `<div class="contact-group-label">Offline</div>`;
        html += offline.map(u => renderItem(u)).join('');
    }
    if (!html) html = toks.length ? emptyState('magnifying-glass', 'No contacts match', 'Try a different name or role.') : emptyState('user-slash', 'No contacts');
    list.innerHTML = html;
}

async function openChat(id, name) {
    State.activeChatId = id;
    State.activeChatName = name;
    $('chatHeaderName').textContent = name;
    renderContacts();
    const r = await api('support_conversation&other_id=' + encodeURIComponent(id));
    if (r.success) renderChatMessages(r.messages || []);
}

function renderChatMessages(msgs) {
    const box = $('chatBox');
    if (!box) return;

    if (!msgs.length) { box.innerHTML = emptyState('comment-dots', 'No messages yet', 'Start the conversation.'); return; }

    const myId = State.currentUser.id;
    box.innerHTML = msgs.map(m => {
        const sent = m.from_id === myId;
        return `<div class="msg-bubble ${sent ? 'msg-sent' : 'msg-received'}">
            ${escapeHtml(m.message)}
            <div class="msg-meta">${fmtDate(m.created_at)}</div>
        </div>`;
    }).join('');
    box.scrollTop = box.scrollHeight;
}

async function sendMessage(e) {
    e.preventDefault();
    const input = $('chatInput');
    const txt = input.value.trim();
    if (!txt) return;
    if (!State.activeChatId) { showToast('Select a contact first', 'warning'); return; }

    input.value = '';
    const r = await api('support_send', { to_id: State.activeChatId, message: txt }, 'POST');
    if (r.success) {
        const conv = await api('support_conversation&other_id=' + encodeURIComponent(State.activeChatId));
        if (conv.success) renderChatMessages(conv.messages || []);
    } else {
        showToast(r.error || 'Failed', 'danger');
        input.value = txt;
    }
}

/* ---- Profile ---- */
async function onProfileImageSelected(e) {
    const file = e.target.files?.[0];
    if (!file) return;
    if (!file.type.startsWith('image/')) { showToast('Please select a valid image', 'danger'); e.target.value = ''; return; }
    try {
        showToast('Processing image...', 'info');
        const data = await resizeImage(file);
        State._pendingAvatar = data;
        setProfilePhoto(data);
        showToast('Photo ready. Click "Save Profile" to apply.', 'success');
    } catch (err) {
        showToast(err.message || 'Image failed', 'danger');
    }
    e.target.value = '';
}

async function updateProfile(e) {
    e.preventDefault();
    const btn = e.target.querySelector('button[type="submit"]');
    const name = $('profileName').value.trim();
    const nameErr = validateName(name);
    if (nameErr) { showToast(nameErr, 'danger'); return; }

    const payload = { name, emergency: $('profileEmergency').value.trim() };
    const avatarChanged = State._pendingAvatar !== null && State._pendingAvatar !== undefined;
    if (avatarChanged) payload.avatar = State._pendingAvatar;

    setBtnLoading(btn, true, 'Saving...');
    try {
        const r = await api('auth_update_profile', payload, 'POST');
        if (r.success) {
            State.currentUser.name = name;
            State.currentUser.emergency = payload.emergency;
            if (avatarChanged) {
                State.currentUser.avatar = State._pendingAvatar || null;
                State._pendingAvatar = null;
                $('profileImageInput').value = '';
            }
            $('displayUser').textContent = name;
            syncProfileChip();
            const sideAv = $('sideAvatar');
            if (State.currentUser.avatar) { sideAv.src = State.currentUser.avatar; sideAv.style.display = ''; }
            else { sideAv.src = ''; sideAv.style.display = 'none'; }
            showToast('Profile saved', 'success');
        } else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

/* ---- Landing Editor ---- */
async function loadLandingEditor() {
    if (!State.landing.hero_title) await loadLanding();
    const l = State.landing || {};
    $('editHeroTitle').value = l.hero_title || '';
    $('editHeroSub').value = l.hero_sub || '';
    $('editAboutUs').value = l.about_us || '';
    $('editContactEmail').value = l.contact_email || '';
    $('editContactPhone').value = l.contact_phone || '';
    $('editContactAddress').value = l.contact_address || '';
    $('editContactHours').value = l.contact_hours || '';
    $('editContactFacebook').value = l.contact_facebook || '';
    $('editContactInstagram').value = l.contact_instagram || '';
}

async function saveLandingText(e) {
    e.preventDefault();
    const btn = $('saveLandingBtn');
    const payload = {
        hero_title: $('editHeroTitle').value.trim(),
        hero_sub: $('editHeroSub').value.trim(),
        about_us: $('editAboutUs').value.trim(),
        contact_email: $('editContactEmail').value.trim(),
        contact_phone: $('editContactPhone').value.trim(),
        contact_address: $('editContactAddress').value.trim(),
        contact_hours: $('editContactHours').value.trim(),
        contact_facebook: $('editContactFacebook').value.trim(),
        contact_instagram: $('editContactInstagram').value.trim()
    };

    if (!payload.hero_title) { showToast('Hero title is required', 'danger'); return; }

    setBtnLoading(btn, true, 'Saving...');
    try {
        const r = await api('landing_update', payload, 'POST');
        if (r.success) { State.landing = r.landing || State.landing; showToast('Landing page updated', 'success'); renderLanding(); }
        else showToast(r.error || 'Failed', 'danger');
    } finally { setBtnLoading(btn, false); }
}

/* ---- Exports ---- */
function exportApplicationsPDF() {
    if (!State.applications.length) { showToast('No applications', 'warning'); return; }
    pdfSave(`DormFlow_Applications_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Applications', subtitle: `${State.applications.length} application${State.applications.length === 1 ? '' : 's'}`,
        columns: [{ h: 'ID', w: .5 }, { h: 'System ID', w: 1.1 }, { h: 'Tenant', w: 2 }, { h: 'Room', w: .8 }, { h: 'Bed', w: .8 }, { h: 'Target date', w: 1.1 }, { h: 'Status', w: 1 }],
        rows: State.applications.map(a => [a.id, a.student_code || a.student_id, a.student_name, 'Room ' + a.room_id, a.selected_bed, a.target_date || '-', a.status])
    }), 'Applications saved as PDF');
}

function exportBillsPDF() {
    if (!State.bills.length) { showToast('No bills', 'warning'); return; }
    const total = State.bills.reduce((s, b) => s + Number(b.total || 0), 0);
    const unpaid = State.bills.filter(b => b.status !== 'PAID').reduce((s, b) => s + Number(b.total || 0), 0);
    pdfSave(`DormFlow_Bills_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Bills', landscape: true, subtitle: 'Complete billing statement',
        summary: [['Bills', String(State.bills.length)], ['Total billed', pdfMoney(total)], ['Unpaid', pdfMoney(unpaid)]],
        columns: [{ h: 'Bill No', w: 1 }, { h: 'System ID', w: 1.1 }, { h: 'Tenant', w: 1.8 }, { h: 'Room', w: .7 }, { h: 'Period', w: .9 },
            { h: 'Rent', w: 1, align: 'right' }, { h: 'Electric', w: 1, align: 'right' }, { h: 'Water', w: 1, align: 'right' }, { h: 'Total', w: 1.1, align: 'right' }, { h: 'Status', w: .8 }],
        rows: State.bills.map(b => [billCode(b.id), b.tenant_code || b.tenant_id, b.tenant_name, 'Room ' + b.room_id, b.period,
            pdfMoney(b.base_rent), pdfMoney(b.elec_cost), pdfMoney(b.water_cost), pdfMoney(b.total), b.status])
    }), 'Bills saved as PDF');
}

function exportRepairsPDF() {
    if (!State.repairs.length) { showToast('No repairs', 'warning'); return; }
    pdfSave(`DormFlow_Repairs_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Repairs', landscape: true, subtitle: `${State.repairs.length} maintenance ticket${State.repairs.length === 1 ? '' : 's'}`,
        columns: [{ h: 'Ticket', w: .9 }, { h: 'Room', w: .7 }, { h: 'Category', w: 1.1 }, { h: 'Urgency', w: .8 }, { h: 'Status', w: 1 }, { h: 'Assigned to', w: 1.3 }, { h: 'Description', w: 3.2 }],
        rows: State.repairs.map(t => [ticketCode(t.id), 'Room ' + t.room, t.category, t.urgency, t.status, t.assigned_to_name || 'Unassigned', t.description || ''])
    }), 'Repairs saved as PDF');
}

function exportPaymentsPDF() {
    if (!State.payments.length) { showToast('No payments', 'warning'); return; }
    const paid = State.payments.filter(p => p.status === 'PAID').reduce((s, p) => s + Number(p.amount || 0), 0);
    pdfSave(`DormFlow_Payments_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Payments', subtitle: 'Payment records',
        summary: [['Payments', String(State.payments.length)], ['Total paid', pdfMoney(paid)]],
        columns: [{ h: 'ID', w: .5 }, { h: 'Date', w: 1.2 }, { h: 'System ID', w: 1.1 }, { h: 'Tenant', w: 1.8 }, { h: 'Type', w: 1.4 }, { h: 'Amount', w: 1.2, align: 'right' }, { h: 'Status', w: .9 }],
        rows: State.payments.map(p => [p.id, fmtDate(p.created_at), p.tenant_code || p.tenant_id, p.tenant_name, paymentTypeLabel(p.payment_type), pdfMoney(p.amount), p.status])
    }), 'Payments saved as PDF');
}

function exportAuditPDF() {
    if (!State.audit.length) { showToast('No audit logs', 'warning'); return; }
    pdfSave(`DormFlow_Audit_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Audit Log', landscape: true, subtitle: `${State.audit.length} record${State.audit.length === 1 ? '' : 's'}`,
        columns: [{ h: 'Date & time', w: 1.4 }, { h: 'System ID', w: 1.1 }, { h: 'Name', w: 1.5 }, { h: 'Action', w: 1.2 }, { h: 'Details', w: 4 }],
        rows: State.audit.map(a => [fmtDate(a.created_at), a.user_code || a.user_id, a.user_name, a.action, a.details || ''])
    }), 'Audit log saved as PDF');
}

function exportOccupancyPDF() {
    if (!State.rooms.length) { showToast('No rooms', 'warning'); return; }
    const totalBeds = State.rooms.reduce((s, r) => s + Number(r.capacity), 0);
    const occupied = State.rooms.reduce((s, r) => s + Number(r.occupied), 0);
    pdfSave(`DormFlow_Occupancy_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Occupancy Summary', subtitle: 'Room occupancy',
        summary: [['Total rooms', String(State.rooms.length)], ['Total beds', String(totalBeds)], ['Occupied', String(occupied)], ['Vacant', String(totalBeds - occupied)]],
        columns: [{ h: 'Room', w: 1 }, { h: 'Type', w: 1.4 }, { h: 'Class type', w: 1.4 }, { h: 'Occupied', w: 1 }, { h: 'Status', w: 1.2 }],
        rows: State.rooms.map(r => [r.id, r.type, roomLayoutLabel(r), `${r.occupied}/${r.capacity}`, r.status])
    }), 'Occupancy saved as PDF');
}

function exportOverduePDF() {
    const approved = State.applications.filter(a => a.status === 'APPROVED' && a.due_date);
    const overdue = approved.filter(a => daysBetween(a.due_date, todayISO()) < 0);
    if (!overdue.length) { showToast('No overdue accounts', 'warning'); return; }
    const owed = overdue.reduce((s, a) => s + Number(a.monthly_rate || 0), 0);
    pdfSave(`DormFlow_Overdue_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Overdue Report', subtitle: 'Accounts past their due date',
        summary: [['Overdue accounts', String(overdue.length)], ['Monthly rate owed', pdfMoney(owed)]],
        columns: [{ h: 'System ID', w: 1.1 }, { h: 'Tenant', w: 2 }, { h: 'Room', w: .8 }, { h: 'Monthly rate', w: 1.2, align: 'right' }, { h: 'Due date', w: 1.1 }, { h: 'Days overdue', w: 1, align: 'right' }],
        rows: overdue.map(a => [a.student_code || a.student_id, a.student_name, 'Room ' + a.room_id, pdfMoney(a.monthly_rate), a.due_date, Math.abs(daysBetween(a.due_date, todayISO())) + ' days'])
    }), 'Overdue report saved as PDF');
}

function exportResolvedRepairsPDF() {
    const resolved = State.repairs.filter(r => r.status === 'RESOLVED');
    if (!resolved.length) { showToast('No resolved repairs', 'warning'); return; }
    pdfSave(`DormFlow_ResolvedRepairs_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Resolved Repairs', subtitle: `${resolved.length} resolved ticket${resolved.length === 1 ? '' : 's'}`,
        columns: [{ h: 'Ticket', w: 1 }, { h: 'Room', w: .8 }, { h: 'Category', w: 1.2 }, { h: 'Urgency', w: .9 }, { h: 'Assigned to', w: 1.5 }, { h: 'Resolved on', w: 1.4 }],
        rows: resolved.map(t => [ticketCode(t.id), 'Room ' + t.room, t.category, t.urgency, t.assigned_to_name || '-', fmtDate(t.updated_at)])
    }), 'Resolved repairs saved as PDF');
}

function exportProfitabilityPDF() {
    if (!State.profitability.length) { showToast('No profitability data', 'warning'); return; }
    const totalRevenue = State.profitability.reduce((s, r) => s + Number(r.total_revenue), 0);
    const monthlyRecurring = State.profitability.reduce((s, r) => s + Number(r.monthly_recurring), 0);
    pdfSave(`DormFlow_Profitability_${todayISO()}.pdf`, pdfReportBytes({
        title: 'Room Profitability', subtitle: 'Revenue per room',
        summary: [['Total rooms', String(State.profitability.length)], ['Monthly recurring', pdfMoney(monthlyRecurring)], ['Total revenue', pdfMoney(totalRevenue)]],
        columns: [{ h: 'Room', w: .9 }, { h: 'Type', w: 1.3 }, { h: 'Occupied', w: .9 }, { h: 'Occupancy', w: 1, align: 'right' }, { h: 'Monthly recurring', w: 1.5, align: 'right' }, { h: 'Total revenue', w: 1.5, align: 'right' }],
        rows: State.profitability.map(r => [r.id, r.type, `${r.occupied}/${r.capacity}`, r.occupancy_rate + '%', pdfMoney(r.monthly_recurring), pdfMoney(r.total_revenue)])
    }), 'Profitability report saved as PDF');
}

async function downloadSummaryPDF() {
    const r = await api(summaryQuery());
    if (!r.success) { showToast('Could not fetch summary', 'danger'); return; }
    const sc = r.scope || { type: 'all', label: 'Whole dorm' };
    const money = [];
    if (r.period) money.push(['EARNINGS IN PERIOD', pdfMoney(r.period_earnings)]);
    money.push(['TOTAL EARNINGS', pdfMoney(r.total_earnings)], ['THIS MONTH', pdfMoney(r.month_earnings)], ['THIS YEAR', pdfMoney(r.year_earnings)],
        ['MONTHLY BILLS', pdfMoney(r.monthly_bills)], ['UNPAID', `${pdfMoney(r.unpaid_amount)}  (${r.unpaid_bills} bills)`], ['DEPOSITS HELD', pdfMoney(r.deposits_held)]);
    const bytes = pdfFormBytes({
        title: 'DormFlow Earnings Summary', heading: 'Earnings summary', meta: 'Generated ' + nowStamp(),
        groups: [
            { title: 'Scope', rows: [['SCOPE', sc.label + (sc.code ? ' (' + sc.code + ')' : '')], ['PERIOD', r.period ? (summaryRange().label || 'Custom') : 'All time']] },
            { title: 'Money', rows: money },
            { title: 'Activity', rows: [['ACTIVE TENANTS', String(r.active_tenants)], ['OVERDUE BILLS', String(r.overdue_bills)], ['AWAITING APPROVAL', String(r.pending_payments)], ['OPEN REPAIRS', String(r.open_repairs)]] }
        ]
    });
    const tag = sc.type === 'all' ? '' : '_' + String(sc.label).replace(/[^A-Za-z0-9]+/g, '-');
    pdfSave(`DormFlow_Summary${tag}_${todayISO()}.pdf`, bytes, 'Summary saved as PDF');
}

/* ---- Session restoration ---- */
async function restoreSession() {
    try {
        const result = await api('auth_me');
        if (result && result.success && result.user) {
            State.currentUser = result.user;
            if (result.user.must_change_password) { openFirstLogin(''); return; }
            enterDashboard();
            return;
        }
    } catch (e) {
        console.warn('DormFlow session restore failed.');
    }
    State.currentUser = null;
    showLandingPage();
}

/* ---- Init ---- */
document.addEventListener('DOMContentLoaded', () => {
    // Render a usable public landing page immediately, then restore a valid session.
    initLandingScrollFX();
    showLandingPage();
    restoreSession();

    // When an admin stays logged in, keep room/account approval notifications live.
    // The function exits without making requests for tenants, repairmen, or guests.
    // Realtime-style updates: every 5 seconds (while this tab is visible) pull fresh data and
    // notifications. The screen is only re-rendered when something actually changed.
    window.setInterval(() => {
        if (!State.currentUser || document.hidden || State.currentUser.must_change_password) return;
        refreshAll({ silent: true });
        pollApprovalUpdates();
    }, 5000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && State.currentUser && !State.currentUser.must_change_password) refreshAll({ silent: true });
    });
    // Presence heartbeat: keeps "Online" accurate even when this tab is in the background.
    window.setInterval(() => {
        if (State.currentUser && !State.currentUser.must_change_password) api('presence').catch(() => {});
    }, 20000);
});


/* ============================================================
   FORGOT PASSWORD (PIN delivered via the localhost PIN inbox)
   Step 1: request PIN  ->  Step 2: authenticate PIN  ->  Step 3: new password
   ============================================================ */
const FP = { id: '', token: '', cooldownTimer: null };

function fpGo(step) {
    [1, 2, 3].forEach(n => {
        const pane = $('fpStep' + n);
        if (pane) pane.style.display = n === step ? '' : 'none';
    });
    document.querySelectorAll('.fp-dot').forEach(d => {
        d.classList.toggle('active', Number(d.dataset.dot) <= step);
    });
    const focusId = { 1: 'fpId', 2: 'fpPin', 3: 'fpNewPass' }[step];
    setTimeout(() => { const el = $(focusId); if (el) el.focus(); }, 80);
}

function openForgotModal() {
    FP.id = ''; FP.token = '';
    $('fpId').value = ($('authUsername') && $('authUsername').value.trim()) || '';
    $('fpPin').value = '';
    $('fpNewPass').value = '';
    $('fpNewPass2').value = '';
    updatePasswordStrength('fpNewPass', 'fpStrength');
    fpStopCooldown();
    $('forgotModal').classList.add('open');
    fpGo(1);
}

function closeForgotModal() {
    $('forgotModal').classList.remove('open');
    FP.token = '';
    $('fpPin').value = '';
    $('fpNewPass').value = '';
    $('fpNewPass2').value = '';
    updatePasswordStrength('fpNewPass', 'fpStrength');
    fpStopCooldown();
}

function fpStopCooldown() {
    clearInterval(FP.cooldownTimer);
    FP.cooldownTimer = null;
    const b = $('fpResendBtn');
    if (b) { b.disabled = false; b.textContent = 'Resend PIN'; }
}

function fpStartCooldown(seconds = 30) {
    fpStopCooldown();
    const b = $('fpResendBtn');
    if (!b) return;
    let left = seconds;
    b.disabled = true;
    b.textContent = `Resend PIN (${left}s)`;
    FP.cooldownTimer = setInterval(() => {
        left--;
        if (left <= 0) { fpStopCooldown(); return; }
        b.textContent = `Resend PIN (${left}s)`;
    }, 1000);
}

async function fpSendPin() {
    const id = $('fpId').value.trim();
    if (!id) { showToast('Please enter your System ID.', 'danger', 'Missing ID'); return; }
    const btn = $('fpSendBtn');
    setBtnLoading(btn, true, 'Sending...');
    try {
        const r = await api('auth_forgot_request', { id }, 'POST');
        if (!r.success) { showToast(r.error || 'Could not send PIN', 'danger', 'Request Failed'); return; }
        FP.id = id;
        $('fpWho').textContent = id;
        $('fpPin').value = '';
        showToast('PIN issued. Check the local PIN inbox.', 'success', 'PIN Sent');
        fpGo(2);
        fpStartCooldown(30);
    } finally {
        setBtnLoading(btn, false);
    }
}

async function fpResendPin() {
    if (!FP.id) { fpGo(1); return; }
    const btn = $('fpResendBtn');
    if (btn.disabled) return;
    const r = await api('auth_forgot_request', { id: FP.id }, 'POST');
    if (!r.success) { showToast(r.error || 'Could not resend PIN', 'danger', 'Request Failed'); return; }
    $('fpPin').value = '';
    showToast('A new PIN was issued. The old one no longer works.', 'success', 'PIN Resent');
    fpStartCooldown(30);
    $('fpPin').focus();
}

async function fpVerifyPin() {
    const pin = $('fpPin').value.replace(/\D/g, '');
    if (pin.length !== 6) { showToast('Enter the 6-digit PIN.', 'danger', 'Invalid PIN'); return; }
    const btn = $('fpVerifyBtn');
    if (btn.dataset.busy === '1') return;
    btn.dataset.busy = '1';
    setBtnLoading(btn, true, 'Verifying...');
    try {
        const r = await api('auth_forgot_verify', { id: FP.id, pin }, 'POST');
        if (!r.success) {
            showToast(r.error || 'PIN check failed', 'danger', 'Verification Failed');
            $('fpPin').value = '';
            $('fpPin').focus();
            return;
        }
        FP.token = r.reset_token;
        fpStopCooldown();
        showToast('PIN verified.', 'success', 'Verified');
        fpGo(3);
    } finally {
        btn.dataset.busy = '0';
        setBtnLoading(btn, false);
    }
}

async function fpResetPassword() {
    const p1 = $('fpNewPass').value;
    const p2 = $('fpNewPass2').value;
    if (p1.length < 8) { showToast('Password must be at least 8 characters.', 'danger', 'Weak Password'); return; }
    if (p1 !== p2) { showToast('Passwords do not match.', 'danger', 'Mismatch'); return; }
    const btn = $('fpResetBtn');
    setBtnLoading(btn, true, 'Updating...');
    try {
        const r = await api('auth_forgot_reset', { id: FP.id, reset_token: FP.token, password: p1 }, 'POST');
        if (!r.success) {
            showToast(r.error || 'Could not update password', 'danger', 'Reset Failed');
            if (r.error && r.error.toLowerCase().includes('expired')) fpGo(1);
            return;
        }
        const id = FP.id;
        closeForgotModal();
        if ($('authUsername')) $('authUsername').value = id;
        if ($('authPassword')) $('authPassword').value = '';
        showToast('Password updated. You can sign in with your new password.', 'success', 'Password Changed');
    } finally {
        setBtnLoading(btn, false);
    }
}

/* ---- Global Exposure ---- */

/* ============================================================
   Reports Panel (read-only). Server: php/reports.php
   ============================================================ */
const REP = { detail: false, last: null, meta: null, key: null, cat: null, sort: null, dir: null, page: 1, busy: false };
const REP_FILTER_PARAM = { tenant: 'tenant_id', room: 'room_id', repairman: 'repairman_id', user: 'user_id' };
const REP_PERIODS = [['this_month', 'This month'], ['last_month', 'Last month'], ['today', 'Today'], ['yesterday', 'Yesterday'], ['this_week', 'This week'],
    ['this_year', 'This year'], ['last_year', 'Last year'], ['month', 'Specific month…'], ['year', 'Specific year…'], ['custom', 'Custom range…'], ['all', 'All dates']];
const REP_STATUS_COLOR = {
    PAID: 'green', APPROVED: 'green', approved: 'green', RESOLVED: 'green', completed: 'green', passed: 'green', occupying: 'green', full: 'green', 'On track': 'green', 'Resolved on time': 'green', Collected: 'green',
    PENDING: 'amber', pending: 'amber', 'IN PROGRESS': 'amber', in_progress: 'amber', partial: 'amber', minor_issues: 'amber', pending_approval: 'amber', applicant: 'amber', Pending: 'amber', Medium: 'amber',
    REJECTED: 'red', rejected: 'red', OVERDUE: 'red', critical_issue: 'red', suspended: 'red', High: 'red', Overdue: 'red', 'Resolved late': 'red', Rejected: 'red',
    Deposit: 'purple', deposit: 'purple', Refund: 'amber', Expense: 'red', Profit: 'green', Active: 'green', Voided: 'gray',
    CANCELLED: 'gray', cancelled: 'gray', VACATED: 'gray', expired: 'gray', voided: 'gray', unavailable: 'gray', maintenance: 'gray', 'Not available': 'gray', no_room: 'gray', vacated: 'gray', Low: 'gray',
    vacant: 'blue', available: 'blue', Info: 'blue'
};
const repEsc = (s) => escapeHtml(s);
const repMoney = (v) => '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const repNum = (v) => Number(v).toLocaleString('en-PH', { maximumFractionDigits: 2 });
const repColor = (c) => 'rep-c-' + (c || 'blue');
function repFmt(v, unit) {
    if (v === null || v === undefined) return '—';
    if (unit === 'PHP' || unit === 'money') return repMoney(v);
    if (unit === '%' || unit === 'pct') return repNum(v) + '%';
    return repNum(v);
}
function repLabel(s) { return String(s == null ? '' : s).replace(/_/g, ' '); }

/* ---- Multi-select dropdown: tick one or more values.
        Every list has its own search box, a scrollable body, and always stays inside the screen. ---- */
const MSEL_MAX_H = 420;
const mselNorm = (s) => String(s == null ? '' : s).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
function mselHtml(id, allLabel, opts, on, checked) {
    checked = (checked || []).map(String);
    return `<details class="msel" id="${id}" data-all="${repEsc(allLabel)}" data-on="${on || ''}"${opts.length ? '' : ' hidden'}><summary>${repEsc(allLabel)}</summary>`
        + `<div class="msel-pop">`
        + `<input type="search" class="msel-find" placeholder="Search…" aria-label="Search this list" oninput="mselFind(this)" autocomplete="off" spellcheck="false">`
        + `<div class="msel-list">`
        + opts.map(o => `<label class="msel-opt" data-s="${repEsc(mselNorm(o[1]))}"><input type="checkbox" value="${repEsc(o[0])}"${checked.includes(String(o[0])) ? ' checked' : ''}><span>${repEsc(o[1])}</span></label>`).join('')
        + `</div><div class="msel-empty" hidden>No matches. Try fewer letters.</div>`
        + `<div class="msel-foot"><span class="msel-count"></span>`
        + `<span class="msel-btns"><button type="button" class="msel-tick" onclick="mselTickShown('${id}')">Tick shown</button>`
        + `<button type="button" class="msel-clear" onclick="mselClear('${id}')">Clear</button></span></div></div></details>`;
}
function mselGet(id) {
    const el = $(id);
    return el ? Array.from(el.querySelectorAll('input[type=checkbox]:checked')).map(i => i.value) : [];
}
function mselCount(d) {
    const c = d && d.querySelector('.msel-count'); if (!c) return;
    const total = d.querySelectorAll('.msel-opt').length;
    const vis = d.querySelectorAll('.msel-opt:not([hidden])').length;
    const on = d.querySelectorAll('input[type=checkbox]:checked').length;
    c.textContent = (vis === total ? total + (total === 1 ? ' option' : ' options') : vis + ' of ' + total) + (on ? ' · ' + on + ' ticked' : '');
}
function mselUpdate(el) {
    const on = Array.from(el.querySelectorAll('input[type=checkbox]:checked'));
    const names = on.map(i => i.nextElementSibling.textContent.trim());
    el.querySelector('summary').textContent = !names.length ? el.dataset.all : names.length <= 2 ? names.join(', ') : names.length + ' selected';
    el.classList.toggle('has-value', names.length > 0);
    mselCount(el);
}
function mselReset(id) {
    const el = $(id); if (!el) return;
    el.querySelectorAll('input[type=checkbox]').forEach(i => { i.checked = false; });
    const f = el.querySelector('.msel-find'); if (f && f.value) { f.value = ''; mselFind(f); }
    mselUpdate(el);
}
function mselFire(el) {
    const fn = el && el.dataset.on && window[el.dataset.on];
    if (typeof fn === 'function') fn();
    else if (el) el.dispatchEvent(new Event('change', { bubbles: true }));
}
function mselClear(id) { mselReset(id); mselFire($(id)); }
/** Tick every option the search currently shows (handy: search "Room 1", then tick all). One reload, not one per box. */
function mselTickShown(id) {
    const el = $(id); if (!el) return;
    el.querySelectorAll('.msel-opt:not([hidden]) input[type=checkbox]').forEach(i => { i.checked = true; });
    mselUpdate(el); mselFire(el);
}
function mselFind(inp) {
    const pop = inp.closest('.msel-pop'); if (!pop) return;
    const toks = mselNorm(inp.value).split(/\s+/).filter(Boolean);
    let shown = 0;
    pop.querySelectorAll('.msel-opt').forEach(l => {
        const s = l.dataset.s || '';
        const ok = toks.every(t => s.includes(t));
        l.hidden = !ok; if (ok) shown++;
    });
    const empty = pop.querySelector('.msel-empty'); if (empty) empty.hidden = shown > 0;
    const list = pop.querySelector('.msel-list'); if (list) list.scrollTop = 0;
    mselCount(pop.parentElement);
}
/** Keep the open list on screen: flip it upward near the bottom edge, cap its height to the room available, nudge it left near the right edge. */
function mselPlace(d) {
    const pop = d.querySelector('.msel-pop'), sum = d.querySelector('summary'); if (!pop || !sum) return;
    const r = sum.getBoundingClientRect();
    const vh = window.innerHeight, vw = document.documentElement.clientWidth;
    const below = vh - r.bottom - 16, above = r.top - 16;
    const up = below < 260 && above > below;
    d.classList.toggle('msel-up', up);
    pop.style.maxHeight = Math.max(200, Math.min(MSEL_MAX_H, up ? above : below)) + 'px';
    d.classList.remove('msel-right');
    const w = pop.getBoundingClientRect().width;
    if (r.left + w > vw - 8 && r.right - w >= 8) d.classList.add('msel-right');
}
/** Replace the options of a multi-select, keeping ticked values that still exist, plus an open list, its search text and focus. */
function mselSetOptions(id, opts) {
    const el = $(id); if (!el) return;
    const keep = mselGet(id).filter(v => opts.some(o => String(o[0]) === v));
    const wasOpen = el.open, f0 = el.querySelector('.msel-find');
    const q = f0 ? f0.value : '', hadFocus = !!f0 && document.activeElement === f0;
    el.outerHTML = mselHtml(id, el.dataset.all, opts, el.dataset.on, keep);
    const n = $(id); if (!n) return;
    mselUpdate(n);
    const f = n.querySelector('.msel-find');
    if (q && f) { f.value = q; mselFind(f); }
    if (wasOpen) { n.open = true; mselPlace(n); if (hadFocus && f) f.focus({ preventScroll: true }); }
}
/** Like mselSetOptions, but only rebuilds when the option list really changed (keeps an open list from closing). */
function mselSync(id, opts) {
    const el = $(id); if (!el) return;
    const sig = JSON.stringify(opts);
    if (el.dataset.sig === sig) return;
    mselSetOptions(id, opts);
    if ($(id)) $(id).dataset.sig = sig;
}
function mselInit() {
    document.querySelectorAll('.msel-slot').forEach(s => {
        // index.html writes each option as "Label|value" (e.g. "Available Only|available"); mselHtml wants [value, label].
        const opts = (s.dataset.opts || '').split(',').filter(Boolean).map(x => {
            const i = x.lastIndexOf('|');
            const label = i < 0 ? x : x.slice(0, i), value = i < 0 ? x : x.slice(i + 1);
            return [value, label];
        });
        s.outerHTML = mselHtml(s.id, s.dataset.all, opts, s.dataset.on);
    });
}
document.addEventListener('change', (e) => {
    const d = e.target.closest && e.target.closest('details.msel');
    if (!d || !e.target.matches('input[type=checkbox]')) return;
    mselUpdate(d);
    const fn = d.dataset.on && window[d.dataset.on];
    if (typeof fn === 'function') fn();
});
document.addEventListener('click', (e) => {
    document.querySelectorAll('details.msel[open]').forEach(d => { if (!d.contains(e.target)) d.open = false; });
});
// 'toggle' does not bubble, so listen in the capture phase.
document.addEventListener('toggle', (e) => {
    const d = e.target;
    if (!d || !d.matches || !d.matches('details.msel')) return;
    const f = d.querySelector('.msel-find');
    if (d.open) {
        mselPlace(d);
        if (f && window.matchMedia && window.matchMedia('(pointer: fine)').matches) f.focus({ preventScroll: true });
    } else if (f && f.value) { f.value = ''; mselFind(f); }
}, true);
window.addEventListener('resize', () => document.querySelectorAll('details.msel[open]').forEach(mselPlace));
let _mselRaf = 0;
window.addEventListener('scroll', (e) => {
    if (e.target && e.target.closest && e.target.closest('.msel-pop')) return;   // scrolling the list itself
    if (_mselRaf) return;
    _mselRaf = requestAnimationFrame(() => { _mselRaf = 0; document.querySelectorAll('details.msel[open]').forEach(mselPlace); });
}, true);
/** Keyboard: Esc closes, Down/Up walk the visible options, Enter ticks the only match. */
document.addEventListener('keydown', (e) => {
    const d = e.target.closest && e.target.closest('details.msel'); if (!d) return;
    const vis = () => Array.from(d.querySelectorAll('.msel-opt:not([hidden]) input[type=checkbox]'));
    if (e.key === 'Escape') { d.open = false; const s = d.querySelector('summary'); if (s) s.focus(); return; }
    if (e.target.matches('.msel-find')) {
        if (e.key === 'ArrowDown') { const v = vis(); if (v[0]) { e.preventDefault(); v[0].focus(); } }
        else if (e.key === 'Enter') { e.preventDefault(); const v = vis(); if (v.length === 1) v[0].click(); }
    } else if (e.target.matches('.msel-opt input') && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
        e.preventDefault();
        const v = vis(), i = v.indexOf(e.target), n = v[i + (e.key === 'ArrowDown' ? 1 : -1)];
        if (n) n.focus(); else if (e.key === 'ArrowUp') { const f = d.querySelector('.msel-find'); if (f) f.focus(); }
    }
});

/** "Clear filters" for any toolbar: un-tick every dropdown, empty search and date boxes, then reload once. */
function filtersClear(btn) {
    const bar = btn.parentElement; if (!bar) return;
    const calls = new Set();
    bar.querySelectorAll('details.msel').forEach(d => { mselReset(d.id); if (d.dataset.on) calls.add(d.dataset.on); });
    bar.querySelectorAll('input[type=text],input[type=search],input[type=date],input[type=number]').forEach(i => {
        if (i.classList.contains('msel-find')) return;
        i.value = '';
        const m = /^\s*([A-Za-z_$][\w$]*)\s*\(\s*\)/.exec(i.getAttribute('oninput') || i.getAttribute('onchange') || '');
        if (m) calls.add(m[1]);
    });
    calls.forEach(n => { const fn = window[n]; if (typeof fn === 'function') fn(); });
}
function acctReload() { return loadAccounts(true); }

const REP_CATS = [
    ['financial',   'Financial',          ['financial', 'payments', 'bills', 'ledger']],
    ['rooms',       'Rooms & Occupancy',  ['rooms', 'applications']],
    ['tenants',     'Tenants',            ['tenants']],
    ['maintenance', 'Maintenance',        ['maintenance', 'inspections']],
    ['audit',       'Approvals & Audit',  ['approvals', 'audit']]
];
const REP_SEARCH_HINT = {
    ledger: 'Entry ref, tenant, payee, description…', payments: 'Payment ref, tenant, room…', bills: 'Bill ref, tenant, room…', rooms: 'Room, type…',
    applications: 'Application ref, tenant, room…', tenants: 'Tenant ID, name, room…', maintenance: 'Ticket, room, description…',
    inspections: 'Inspection ref, room, repair…', approvals: 'Request ref, applicant…', audit: 'User, action, details…'
};

async function repOpen() {
    if (!REP.meta) {
        const r = await api('reports_meta');
        if (!r || !r.success) { $('repMsg').innerHTML = `<div class="rep-empty">${repEsc((r && r.error) || 'Could not load reports.')}</div>`; return; }
        REP.meta = r;
        if (!r.capabilities.xlsx) $('repMsg').innerHTML = '<div class="rep-empty">Excel export needs the PHP "zip" extension. Enable extension=zip in php.ini.</div>';
    }
    repLoadOverview();
    if (!REP.key) {
        const first = REP_CATS.map(c => c[2].find(k => REP.meta.reports.some(x => x.key === k))).find(Boolean) || (REP.meta.reports[0] && REP.meta.reports[0].key);
        if (first) repSelect(first);
    }
}

/** The five key figures. Loaded on its own so a slow report never blocks it. */
async function repLoadOverview() {
    const box = $('repOverview');
    box.innerHTML = '<div class="rep-loading">Loading key figures…</div>';
    const q = new URLSearchParams({ period: ($('repOvPeriod') || {}).value || 'this_month' });
    const r = await api('reports_overview&' + q.toString());
    if (!r || r.success === false) { box.innerHTML = `<div class="rep-empty rep-c-red">${repEsc((r && r.error) || 'Could not load the key figures.')}</div>`; return; }
    box.innerHTML = r.cards.map(repCardHtml).join('');
}

function repDef() { return REP.meta.reports.find(x => x.key === REP.key); }

function repCatOf(key) { const c = REP_CATS.find(x => x[2].includes(key)); return c ? c[0] : null; }

function repRenderCats() {
    const have = (k) => REP.meta.reports.some(x => x.key === k);
    $('repCats').innerHTML = REP_CATS.filter(c => c[2].some(have)).map(c =>
        `<button type="button" role="tab" class="rep-tab${c[0] === REP.cat ? ' active' : ''}" aria-selected="${c[0] === REP.cat}" onclick="repSelectCat('${c[0]}')">${repEsc(c[1])}</button>`).join('');
    const cat = REP_CATS.find(c => c[0] === REP.cat);
    const keys = cat ? cat[2].filter(have) : [];
    $('repTabs').innerHTML = keys.length > 1 ? keys.map(k => {
        const d = REP.meta.reports.find(x => x.key === k);
        return `<button type="button" role="tab" class="rep-tab${k === REP.key ? ' active' : ''}" data-key="${k}" onclick="repSelect('${k}')">${repEsc(d.label)}</button>`;
    }).join('') : '';
}

function repSelectCat(cat) {
    const c = REP_CATS.find(x => x[0] === cat);
    const k = c && c[2].find(key => REP.meta.reports.some(x => x.key === key));
    if (k) repSelect(k);
}

function repSelect(key) {
    REP.key = key; REP.cat = repCatOf(key); REP.sort = null; REP.dir = null; REP.page = 1;
    repRenderCats();
    repRenderFilters();
    repApply();
}

const REP_MULTI = new Set(['entry_type', 'ledger_category', 'status', 'payment_type', 'method', 'tenant', 'building', 'room', 'layout', 'occupancy_status', 'category', 'urgency',
    'repairman', 'outcome', 'inspection_type', 'approval_type', 'decided_by', 'audit_action', 'user']);
function repVal(elId) {
    const el = $(elId); if (!el) return '';
    return el.classList && el.classList.contains('msel') ? mselGet(elId).join(',') : el.value;
}
function repSel(id, label, opts, val = '') {
    if (REP_MULTI.has(id)) {
        const all = (opts.find(o => o[0] === '') || [0, 'Any'])[1];
        return `<div class="rep-f rep-f-multi"><span>${repEsc(label)}</span>${mselHtml('rf_' + id, all, opts.filter(o => o[0] !== ''), '', [])}</div>`;
    }
    return `<label class="rep-f"><span>${repEsc(label)}</span><select id="rf_${id}" class="glass-select" onchange="repFilterChanged('${id}')">${opts.map(o => `<option value="${repEsc(o[0])}"${String(o[0]) === String(val) ? ' selected' : ''}>${repEsc(o[1])}</option>`).join('')}</select></label>`;
}

function repRenderFilters() {
    const d = repDef(), o = REP.meta.options, f = d.filters, h = [];
    const any = (label) => [['', label]];
    if (f.includes('search')) h.push(`<label class="rep-f rep-f-search"><span>Search</span><input type="search" id="rf_search" maxlength="80" autocomplete="off" placeholder="${repEsc(REP_SEARCH_HINT[REP.key] || 'Search…')}" onkeydown="if(event.key==='Enter'){repApply();}"></label>`);
    if (f.includes('period')) {
        h.push(repSel('period', 'Period', REP_PERIODS, d.default_period));
        h.push(`<label class="rep-f" id="rfw_month" hidden><span>Month</span><input type="month" id="rf_month" value="${REP.meta.today.slice(0, 7)}"></label>`);
        h.push(`<label class="rep-f" id="rfw_year" hidden><span>Year</span><input type="number" id="rf_year" min="1900" max="2099" value="${REP.meta.today.slice(0, 4)}"></label>`);
        h.push(`<label class="rep-f" id="rfw_from" hidden><span>From</span><input type="date" id="rf_from"></label>`);
        h.push(`<label class="rep-f" id="rfw_to" hidden><span>To</span><input type="date" id="rf_to"></label>`);
    }
    if (f.includes('compare')) {
        h.push(repSel('compare', 'Compare with', [['previous', 'Previous period'], ['last_year', 'Same period last year'], ['custom', 'A specific month…'], ['none', 'No comparison']], 'previous'));
        h.push(`<label class="rep-f" id="rfw_cmp_month" hidden><span>Compare month</span><input type="month" id="rf_cmp_month"></label>`);
    }
    if (f.includes('date_basis')) h.push(repSel('date_basis', 'Date used', Object.entries(d.date_bases), d.default_basis));
    if (f.includes('status')) h.push(repSel('status', 'Status', any('All statuses').concat((d.statuses || []).map(s => [s, repLabel(s)]))));
    if (f.includes('entry_type')) h.push(repSel('entry_type', 'Entry type', any('All types').concat((o.ledger_types || []).map(s => [s[0], s[1]]))));
    if (f.includes('ledger_category')) h.push(repSel('ledger_category', 'Category', any('All categories').concat((o.ledger_categories || []).map(s => [s[0], s[1]]))));
    if (f.includes('payment_type')) h.push(repSel('payment_type', 'Payment category', any('All categories').concat(o.payment_types.map(s => [s, repLabel(s)]))));
    if (f.includes('method')) h.push(repSel('method', 'Payment method', any('All methods').concat(o.payment_methods.map(s => [s, s]))));
    if (f.includes('tenant')) h.push(repSel('tenant', REP.key === 'payments' ? 'Who paid' : 'Tenant', any(REP.key === 'payments' ? 'Everyone' : 'All tenants').concat(o.tenants.map(t => [t.user_id, `${t.full_name} (${t.user_code})`]))));
    if (f.includes('amount_range')) h.push(`<div class="rep-f rep-f-amount"><span>Amount paid (₱)</span><div class="rep-amt"><input type="number" id="rf_amount_min" class="glass-select" min="0" step="0.01" inputmode="decimal" placeholder="Min" aria-label="Minimum amount" onkeydown="if(event.key==='Enter'){repApply();}"><i>to</i><input type="number" id="rf_amount_max" class="glass-select" min="0" step="0.01" inputmode="decimal" placeholder="Max" aria-label="Maximum amount" onkeydown="if(event.key==='Enter'){repApply();}"></div></div>`);
    if (f.includes('room')) h.push(repSel('room', 'Room', any('All rooms').concat(o.rooms.map(r => [r.room_id, 'Room ' + r.room_id]))));
    if (f.includes('layout')) h.push(repSel('layout', 'Class type', any('All class types').concat((o.layouts || []).map(s => [s[0], s[1]]))));
    if (f.includes('occupancy_status')) h.push(repSel('occupancy_status', 'Occupancy', any('Any').concat((d.occupancy_statuses || []).map(s => [s, repLabel(s)]))));
    if (f.includes('inspection_hold')) h.push(repSel('inspection_hold', 'Inspection hold', [['', 'Any'], ['yes', 'On hold'], ['no', 'Not on hold']]));
    if (f.includes('room_status')) h.push(repSel('room_status', 'Room status', [['', 'Any'], ['available', 'Available'], ['maintenance', 'Maintenance']]));
    if (f.includes('category')) h.push(repSel('category', 'Maintenance category', any('All categories').concat(o.maintenance_categories.map(s => [s, s]))));
    if (f.includes('urgency')) h.push(repSel('urgency', 'Priority', any('Any').concat(d.urgencies.map(s => [s, s]))));
    if (f.includes('repairman')) h.push(repSel('repairman', 'Assigned repairman', [['', 'Anyone'], ['0', 'Unassigned']].concat(o.repairmen.map(r => [r.user_id, r.full_name]))));
    if (f.includes('outcome')) h.push(repSel('outcome', 'Outcome', any('Any').concat(d.outcomes.map(s => [s, repLabel(s)]))));
    if (f.includes('inspection_type')) h.push(repSel('inspection_type', 'Inspection type', any('Any').concat(d.inspection_types.map(s => [s, repLabel(s)]))));
    if (f.includes('approval_type')) h.push(repSel('approval_type', 'Approval type', any('Any').concat(d.approval_types.map(s => [s, s]))));
    if (f.includes('decided_by')) h.push(repSel('decided_by', 'Administrator', any('Anyone').concat(o.approval_deciders.map(u => [u.user_id, u.full_name]))));
    if (f.includes('audit_action')) h.push(repSel('audit_action', 'Action', any('All actions').concat(o.audit_actions.map(s => [s, s]))));
    if (f.includes('user')) h.push(repSel('user', 'User', any('Anyone').concat(o.audit_users.map(u => [u.user_id, u.full_name]))));
    // Everyday filters stay visible; the rest live in a collapsible "Advanced filters" section.
    const COMMON = /id="rfw?_(search|period|month|year|from|to|status|entry_type|building|room|layout|amount_min|amount_max)"/;
    const isCommon = x => COMMON.test(x) || ((REP.key === 'payments' || REP.key === 'ledger') && /id="rf_tenant"/.test(x));
    $('repFilters').innerHTML = h.filter(isCommon).join('');
    const adv = h.filter(x => !isCommon(x));
    $('repFiltersAdv').innerHTML = adv.join('');
    $('repAdv').hidden = adv.length === 0;
    $('repAdv').open = false;
    repFilterChanged('period'); repFilterChanged('compare');
    repUpdateBadges();
}

/** Counts controls that differ from their default value, so users can see which filters are active. */
function repCountChanged(sel) {
    let n = 0;
    document.querySelectorAll(sel + ' select').forEach(s => {
        const d = Array.from(s.options).find(o => o.defaultSelected);
        if (s.value !== (d ? d.value : (s.options[0] ? s.options[0].value : ''))) n++;
    });
    document.querySelectorAll(sel + ' details.msel').forEach(d => { if (d.querySelector('input:checked')) n++; });
    document.querySelectorAll(sel + ' input:not([type=checkbox]):not(.msel-find)').forEach(i => { if (!i.closest('[hidden]') && i.value !== i.defaultValue) n++; });
    return n;
}
function repUpdateBadges() {
    const adv = repCountChanged('#repFiltersAdv'), all = adv + repCountChanged('#repFilters');
    const set = (id, n) => { const e = $(id); if (!e) return; e.textContent = n; e.hidden = n === 0; };
    set('repAdvCount', adv); set('repActiveCount', all);
}
document.addEventListener('change', (e) => { if (e.target.closest && e.target.closest('#repFilters, #repFiltersAdv')) repUpdateBadges(); });
document.addEventListener('input',  (e) => { if (e.target.closest && e.target.closest('#repFilters, #repFiltersAdv')) repUpdateBadges(); });

function repFilterChanged(id) {
    const v = ($('rf_' + id) || {}).value;
    const show = (w, on) => { const e = $('rfw_' + w); if (e) e.hidden = !on; };
    if (id === 'period') { show('month', v === 'month'); show('year', v === 'year'); show('from', v === 'custom'); show('to', v === 'custom'); }
    if (id === 'compare') show('cmp_month', v === 'custom');
}

function repParams() {
    const p = new URLSearchParams({ report: REP.key });
    const d = repDef();
    d.filters.forEach(f => {
        if (f === 'period') {
            const per = $('rf_period').value; p.set('period', per);
            if (per === 'month') p.set('month', $('rf_month').value);
            if (per === 'year') p.set('year', $('rf_year').value);
            if (per === 'custom') { p.set('from', $('rf_from').value); p.set('to', $('rf_to').value); }
        } else if (f === 'compare') {
            const c = $('rf_compare').value; p.set('compare', c);
            if (c === 'custom') p.set('cmp_month', $('rf_cmp_month').value);
        } else if (f === 'amount_range') {
            ['amount_min', 'amount_max'].forEach(k => { const v = ($('rf_' + k).value || '').trim(); if (v !== '') p.set(k, v); });
        } else {
            const v = repVal('rf_' + f); if (v !== '') p.set(REP_FILTER_PARAM[f] || f, v);
        }
    });
    return p;
}

function repReset() { REP.sort = null; REP.dir = null; repRenderFilters(); repApply(); }
function repPage(n) { REP.page = n; repApply(true); }
function repSort(k) {
    if (REP.sort === k) REP.dir = REP.dir === 'asc' ? 'desc' : 'asc'; else { REP.sort = k; REP.dir = 'asc'; }
    REP.page = 1; repApply(true);
}

async function repApply(keepPage) {
    if (!REP.meta || !REP.key || REP.busy) return;
    if (keepPage !== true) REP.page = 1;
    REP.busy = true;
    $('repMsg').innerHTML = '<div class="rep-loading">Loading report…</div>';
    try {
        const p = repParams();
        if (REP.sort) { p.set('sort', REP.sort); p.set('dir', REP.dir || 'asc'); }
        p.set('page', REP.page);
        const r = await api('reports_run&' + p.toString());
        if (!r || r.success === false) {
            $('repMsg').innerHTML = `<div class="rep-empty rep-c-red">${repEsc((r && r.error) || 'Could not load the report.')}</div>`;
            $('repCards').innerHTML = $('repCharts').innerHTML = $('repBody').innerHTML = $('repHead').innerHTML = $('repPager').innerHTML = '';
            return;
        }
        $('repMsg').innerHTML = '';
        repRender(r);
    } finally { REP.busy = false; }
}

/* Simple view (default): a few key figures and columns. "Show full detail" reveals everything; Excel always has every column. */
const REP_CORE_CARDS = { financial: ['total', 'billed', 'outstanding', 'overdue', 'pending', 'refunds', 'expenses', 'net_profit'] };
const REP_SIMPLE_COLS = {
    payments: ['payment_ref', 'tenant_name', 'room_id', 'category', 'amount', 'status', 'submitted_at'],
    bills: ['bill_ref', 'tenant_name', 'room_id', 'billing_period', 'balance', 'status', 'due_date'],
    rooms: ['room_id', 'room_type', 'occupied', 'available', 'occupancy_status', 'monthly_rent'],
    applications: ['app_ref', 'tenant_name', 'room_id', 'bed', 'move_in', 'status'],
    tenants: ['tenant_code', 'tenant_name', 'account_status', 'room_id', 'occupancy', 'registered_at'],
    maintenance: ['ticket_ref', 'room_id', 'category', 'priority', 'repairman', 'status'],
    inspections: ['inspection_ref', 'room_id', 'type', 'status', 'outcome', 'inspector'],
    approvals: ['request_ref', 'type', 'applicant_name', 'status', 'decided_by'],
    audit: ['logged_at', 'user_name', 'action', 'details'],
    ledger: ['entry_ref', 'entry_date', 'type', 'category', 'tenant_name', 'amount', 'status']
};
function repToggleDetail() { REP.detail = !REP.detail; if (REP.last) repRender(REP.last); }

function repRender(r) {
    REP.last = r;
    let cards = r.cards, cols = r.columns;
    if (!REP.detail) {
        const core = REP_CORE_CARDS[r.report];
        cards = core ? r.cards.filter(c => core.includes(c.key)) : r.cards.filter(c => c.value !== null).slice(0, 4);
        const want = REP_SIMPLE_COLS[r.report];
        if (want) { const f = r.columns.filter(c => want.includes(c.key)); if (f.length >= 3) cols = f; }
    }
    const btn = $('repViewBtn');
    if (btn) { btn.textContent = REP.detail ? 'Show simple view' : 'Show full detail'; btn.hidden = !(r.cards.length > cards.length || r.columns.length > cols.length || REP.detail); }
    $('repCards').classList.toggle('rep-simple', !REP.detail);
    $('repApplied').innerHTML = r.applied.map(a => `<span class="rep-chip"><b>${repEsc(a[0])}:</b> ${repEsc(a[1])}</span>`).join('');
    $('repCards').innerHTML = cards.map(repCardHtml).join('');
    $('repLegend').innerHTML = '';
    $('repCharts').innerHTML = r.charts.map(repChart).join('');

    $('repTableTitle').textContent = r.title + (r.financial ? ' — line items' : ' — records') + (r.total ? ` (${r.total.toLocaleString()})` : '');
    $('repHead').innerHTML = '<tr>' + cols.map(c => {
        const arrow = REP.sort === c.key ? (REP.dir === 'asc' ? ' ▲' : ' ▼') : '';
        const al = ['money', 'int', 'num', 'pct'].includes(c.type) ? ' class="right"' : '';
        return c.sortable ? `<th${al}><button type="button" class="rep-th" onclick="repSort('${c.key}')">${repEsc(c.label)}${arrow}</button></th>` : `<th${al}>${repEsc(c.label)}</th>`;
    }).join('') + '</tr>';
    $('repBody').innerHTML = r.rows.length ? r.rows.map(row => '<tr>' + cols.map(c => repCell(row[c.key], c)).join('') + '</tr>').join('')
        : `<tr><td colspan="${cols.length}"><div class="rep-empty">No records match these filters. Try a wider period or clear a filter.</div></td></tr>`;
    $('repPager').innerHTML = r.pages > 1
        ? `<button type="button" class="btn" ${r.page <= 1 ? 'disabled' : ''} onclick="repPage(${r.page - 1})">Previous</button><span>Page ${r.page} of ${r.pages}</span><button type="button" class="btn" ${r.page >= r.pages ? 'disabled' : ''} onclick="repPage(${r.page + 1})">Next</button>` : '';
    const notes = r.notes || [];
    $('repNotesCard').style.display = notes.length ? '' : 'none';
    $('repNotes').innerHTML = notes.map(n => `<li>${repEsc(n)}</li>`).join('');
}

function repCardHtml(c) {
        let cmp = '';
        if (c.compare) {
            const k = c.compare;
            if (k.pct === null) cmp = `<div class="rep-cmp">vs ${repEsc(k.label)}: ${k.delta === null ? '' : (k.delta > 0 ? '▲ +' : k.delta < 0 ? '▼ ' : '') + repFmt(k.delta, c.unit) + ' — '}${repEsc(k.note)}</div>`;
            else cmp = `<div class="rep-cmp">vs ${repEsc(k.label)} (${repFmt(k.previous, c.unit)}): ${k.delta > 0 ? '▲ +' : k.delta < 0 ? '▼ ' : '• '}${repFmt(k.delta, c.unit)} (${k.pct > 0 ? '+' : ''}${repNum(k.pct)}%)</div>`;
        }
        const val = c.value === null && c.na_text ? `<div class="rep-val rep-na">${repEsc(c.na_text)}</div>` : `<div class="rep-val">${repFmt(c.value, c.unit)}${c.unit && c.unit !== 'PHP' && c.unit !== '%' ? ` <small>${repEsc(c.unit)}</small>` : ''}</div>`;
        return `<div class="rep-card ${repColor(c.color)}"><div class="rep-tag">${repEsc(c.tag)}</div><div class="rep-title">${repEsc(c.title)}</div>${val}<div class="rep-period">${repEsc(c.period)}</div>${cmp}<div class="rep-hint">${repEsc(c.hint)}</div></div>`;
}

function repCell(v, c) {
    if (v === null || v === undefined || v === '') return `<td class="${['money', 'int', 'num', 'pct'].includes(c.type) ? 'right' : ''}">—</td>`;
    switch (c.type) {
        case 'money': return `<td class="right">${repMoney(v)}</td>`;
        case 'pct': return `<td class="right">${repNum(v)}%</td>`;
        case 'int': case 'num': return `<td class="right">${repNum(v)}</td>`;
        case 'status': { const col = REP_STATUS_COLOR[v] || 'gray'; return `<td><span class="rep-badge ${repColor(col)}">${repEsc(repLabel(v))}</span></td>`; }
        default: return `<td>${repEsc(v)}</td>`;
    }
}

function repChart(ch) {
    const head = `<div class="card rep-chart"><h4>${repEsc(ch.title)}</h4>`;
    const foot = (ch.note ? `<div class="rep-hint">${repEsc(ch.note)}</div>` : '') + '</div>';
    if (ch.unavailable) return head + `<div class="rep-empty rep-c-gray">${repEsc(ch.unavailable)}</div>` + foot;
    if (ch.empty) return head + '<div class="rep-empty">No data for the selected filters.</div>' + foot;
    const fm = (v) => repFmt(v, ch.unit);
    if (ch.type === 'donut') {
        const s = ch.series[0], tot = s.values.reduce((a, b) => a + b, 0); let acc = 0;
        const segs = s.values.map((v, i) => { const a = acc / tot * 100; acc += v; return `var(--rep-${s.colors[i]}) ${a}% ${acc / tot * 100}%`; }).join(',');
        const rows = ch.labels.map((l, i) => `<li class="${repColor(s.colors[i])}"><i></i>${repEsc(repLabel(l))} <b>${fm(s.values[i])}</b> <small>${repNum(s.values[i] / tot * 100)}%</small></li>`).join('');
        return head + `<div class="rep-donut-wrap"><div class="rep-donut" style="background:conic-gradient(${segs})" role="img" aria-label="${repEsc(ch.title)}"></div><ul class="rep-list">${rows}</ul></div>` + foot;
    }
    const stacked = ch.type === 'stacked';
    const totals = ch.labels.map((_, i) => ch.series.reduce((a, s) => a + (s.values[i] || 0), 0));
    const max = Math.max(...totals, 1);
    const rows = ch.labels.map((l, i) => {
        const segs = ch.series.map((s, j) => {
            const v = s.values[i] || 0; if (!v) return '';
            const col = stacked ? s.color : (s.colors ? s.colors[i] : s.color);
            return `<span class="rep-seg ${repColor(col)}" style="width:${v / max * 100}%" title="${repEsc(s.name)}: ${fm(v)}"></span>`;
        }).join('');
        return `<div class="rep-row"><span class="rep-rl">${repEsc(repLabel(l))}</span><span class="rep-track">${segs}</span><span class="rep-rv">${fm(totals[i])}</span></div>`;
    }).join('');
    const key = stacked ? `<div class="rep-legend">${ch.series.map(s => `<span class="rep-key ${repColor(s.color)}"><i></i>${repEsc(repLabel(s.name))}</span>`).join('')}</div>` : '';
    return head + key + `<div class="rep-bars">${rows}</div>` + foot;
}

async function repExport() {
    if (!REP.key) return;
    const btn = $('repExportBtn'); btn.disabled = true;
    try {
        const p = repParams(); p.set('action', 'reports_export');
        if (REP.sort) { p.set('sort', REP.sort); p.set('dir', REP.dir || 'asc'); }
        const headers = {};
        try { const t = sessionStorage.getItem('dormflow_token'); if (t) headers['X-Session-Token'] = t; } catch (e) { /* ignore */ }
        showToast('Preparing the Excel file…', 'info');
        const res = await fetch(`${API}?${p.toString()}`, { headers, credentials: 'same-origin', cache: 'no-store' });
        const type = res.headers.get('Content-Type') || '';
        if (!res.ok || type.includes('json')) {
            let msg = 'Export failed.'; try { msg = (await res.json()).error || msg; } catch (e) { /* ignore */ }
            showToast(msg, 'warning'); return;
        }
        const blob = await res.blob();
        // A real .xlsx is a zip and starts with "PK". Anything else is a server message (e.g. a PHP error), so show it.
        const magic = new TextDecoder('latin1').decode(await blob.slice(0, 2).arrayBuffer());
        if (magic !== 'PK') {
            const txt = (await blob.text()).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 160);
            showToast('Export failed: ' + (txt || 'the server returned an empty file.'), 'warning');
            return;
        }
        const m = /filename="([^"]+)"/.exec(res.headers.get('Content-Disposition') || '');
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob); a.download = m ? m[1] : 'DormFlow_report.xlsx';
        document.body.appendChild(a); a.click();
        setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(a.href); }, 200);
        showToast('Excel file downloaded', 'success');
    } catch (e) { showToast('Export failed. Check your connection and try again.', 'warning'); }
    finally { btn.disabled = false; }
}

Object.assign(window, {
    repOpen, repSelect, repSelectCat, repLoadOverview, repApply, repReset, repExport, repPage, repSort, repFilterChanged,
    toggleTheme, showLandingPage, openAuthModule,
    openForgotModal, closeForgotModal, fpSendPin, fpResendPin, fpVerifyPin, fpResetPassword,
    handleAuthSubmit, closeCredentialsModal, toggleCredPassword, downloadCredentialsPDF, handleLogout,
    togglePasswordVisibility, deleteMyAccount, deleteMyApplication,
    openVacateModal, closeVacateModal, onVacateReasonChange, confirmVacate, toggleSidebarHidden,

    switchTab, manualRefresh, toggleMobileNav, scrollToSection, islandAction,
    lpGo, lpTop, lpCloseDrawer,
    pollApprovalUpdates,

    renderLanding, debouncedRenderLanding,
    roomPriceChanged, setRoomPriceTier, resetRoomPriceFilter,
    renderDashboardCategories, debouncedDashboard, dashClearFilters,

    openUserProfile, closeUserProfileModal, unlockAccount,
    suspendAccount, reinstateAccount, warnAccount, removeWarning, loadMyWarnings,
    onRulesScroll, onRulesAgreeChange, confirmRulesAndContinue, closeRulesModal,
    updatePasswordStrength, submitFirstLogin, cancelFirstLogin, loadAccounts, debouncedAccounts, acctPage, acctApprove, unlockAccountThenReload, acctResetPassword,
    openAccountHistory, openCreateAccountModal, closeCreateAccountModal, onCreateRoleChange, submitCreateAccount, toggleIslandMore, loadSuspensions, debouncedSuspendSearch,
    apprReload, apprGo, setApprStatus, apprAsk, apprCancelAsk, toggleApprHistory, apprApprove, confirmApprAction, debouncedApprovals,
    openRateModal, setRateStar, submitRating, remindBill, closeMhModal, setMhView, mhGo, inspReload, inspGo, debouncedInspections, openInspectionStart, submitInspectionStart,
    openInspection, renderInspection, submitInspectionComplete, askInspCancel, submitInspectionCancel, submitInspectionCorrection,
    openRoomHistory, submitReleaseHold, submitTicketStatusForm, openTicketHistory,
    openTenantNotes, closeTenantNotes, setNotesStatus, startNoteEdit, cancelNoteEdit,
    askNoteReason, saveTenantNote, confirmNoteAction, toggleNoteHistory,

    approveUser, rejectUser,

    openRoomDetail, selectBed, closeRoomDetail, confirmApply,
    renderAppRoomCatalog, debouncedRenderAppRoomCatalog,
    openRoomModal, closeRoomModal, onRoomImageSelected, removeRoomImage, removeProfilePhoto, saveRoom,
    toggleRoomMaintenance, deleteRoom, updateLayoutGuide, renderAdminRoomsTable, adminRoomClear, renderOccupancyGrid, occClear,

    renderApplications, debouncedRenderApplications,
    openApproveApp, closeApproveModal, confirmApprove, rejectApp,
    renderMyApplication, clearMyApplications,

    renderBills, debouncedRenderBills,
    openBillModal, closeBillModal, generateBill, markPaid, updateBillPreview,

    renderRepairs, debouncedRenderRepairs,
    submitRepair, updateRepairStatus, assignRepair, setRepairmanSpecialty,

    renderReceipts, downloadReceiptPDF, printReceipt, exportReceiptsPDF, printReceipts,

    renderHistory, debouncedRenderHistory,
    openPaymentModal, closePaymentModal, recordPayment, payFromNotice,
    onPaymentTenantChange, onPaymentTypeChange,
    confirmPendingPayment, openRejectPaymentModal, closeRejectPaymentModal, confirmRejectPayment,
    openUseDepositModal, closeUseDepositModal, onUseDepositBillChange, confirmUseDeposit,

    renderSummaryRecent, renderSuspended, setSummaryPeriod, runSuspendSearch, onSummaryScopeChange, onSummaryPeriodChange, resetSummaryFilters, renderSummary, renderCharts, renderProfitability, downloadSummaryPDF,

    renderAudit, debouncedRenderAudit,

    onProfileImageSelected, updateProfile,
    saveLandingText,
    openChat, sendMessage, loadSupportStaff, renderContacts,

    exportApplicationsPDF, exportBillsPDF, exportRepairsPDF,
    exportPaymentsPDF, exportAuditPDF,
    exportOccupancyPDF, exportOverduePDF, exportResolvedRepairsPDF,
    exportProfitabilityPDF,
});
/* ---- Big record tables: draw 100 rows at a time so thousands of records never freeze the page.
        Searching and filtering still look at EVERY record; only the drawing is paged. ---- */
const ROWCAP_PAGE = 100;
const ROWCAP_IDS = ['applicationsTableBody', 'billsTableBody', 'repairsTableBody', 'historyTableBody',
    'auditTableBody', 'inspTableBody', 'adminRoomsTableBody', 'suspendedTableBody', 'summaryRecentBody'];
function rowCapApply(tb) {
    const old = tb.querySelector(':scope > tr.rc-more'); if (old) old.remove();
    const rows = Array.from(tb.children).filter(r => r.tagName === 'TR');
    const limit = tb._rcLimit || ROWCAP_PAGE;
    rows.forEach((r, i) => r.classList.toggle('rc-hide', i >= limit));
    if (rows.length <= limit) return;
    const cols = (tb.closest('table') && tb.closest('table').querySelectorAll('thead th').length) || 1;
    const next = Math.min(ROWCAP_PAGE, rows.length - limit);
    const tr = document.createElement('tr');
    tr.className = 'rc-more';
    tr.innerHTML = `<td colspan="${cols}"><span class="rc-text">Showing ${limit} of ${rows.length} records.</span> `
        + `<button type="button" class="glass-btn btn-sm" data-rc="more">Show ${next} more</button> `
        + `<button type="button" class="glass-btn btn-sm" data-rc="all">Show all</button></td>`;
    tb.appendChild(tr);
}
function rowCapInit() {
    ROWCAP_IDS.forEach(id => {
        const tb = $(id); if (!tb || tb._rc) return;
        tb._rc = true;
        const obs = new MutationObserver(() => run());
        const run = () => { obs.disconnect(); try { rowCapApply(tb); } finally { obs.observe(tb, { childList: true }); } };
        tb._rcRun = run;
        obs.observe(tb, { childList: true });
        run();
    });
}
document.addEventListener('click', (e) => {
    const b = e.target.closest && e.target.closest('tr.rc-more button[data-rc]'); if (!b) return;
    const tb = b.closest('tbody'); if (!tb || !tb._rcRun) return;
    const total = tb.querySelectorAll(':scope > tr:not(.rc-more)').length;
    tb._rcLimit = b.dataset.rc === 'all' ? total : (tb._rcLimit || ROWCAP_PAGE) + ROWCAP_PAGE;
    tb._rcRun();
});
// Any new search or filter starts the list from the top again.
function rowCapReset(e) {
    const t = e.target; if (!t || !t.closest || t.closest('tbody')) return;
    const scope = t.closest('.card, .tab-content'); if (!scope) return;
    scope.querySelectorAll('tbody').forEach(tb => { if (tb._rc) tb._rcLimit = 0; });
}
document.addEventListener('input', rowCapReset, true);
document.addEventListener('change', rowCapReset, true);

/* ---- Long pick-lists inside forms (tenant pickers): a search box appears above them once they have many names ---- */
const SELSEARCH_IDS = ['billTenant', 'paymentTenant', 'useDepositBill', 'ledTenantSel'];
function selSearchInit() {
    SELSEARCH_IDS.forEach(id => {
        const s = $(id); if (!s || s._ss || !s.parentNode) return;
        s._ss = true;
        const f = document.createElement('input');
        f.type = 'search'; f.className = 'sel-find'; f.placeholder = 'Search the list…'; f.autocomplete = 'off'; f.hidden = true;
        f.setAttribute('aria-label', 'Search the list');
        s.parentNode.insertBefore(f, s);
        let all = null;
        const mo = new MutationObserver(() => { all = null; f.value = ''; f.hidden = s.options.length < 9; });
        const rebuild = () => {
            const toks = mselNorm(f.value).split(/\s+/).filter(Boolean);
            if (!all) all = Array.from(s.options).map(o => ({ v: o.value, t: o.textContent, d: o.disabled }));
            const cur = s.value;
            mo.disconnect();
            s.innerHTML = '';
            all.forEach((o, i) => {
                if ((i === 0 && o.v === '') || o.v === cur || toks.every(t => mselNorm(o.t).includes(t))) {
                    const op = new Option(o.t, o.v); op.disabled = o.d; s.add(op);
                }
            });
            s.value = cur;
            mo.observe(s, { childList: true });
        };
        f.addEventListener('input', rebuild);
        mo.observe(s, { childList: true });
        f.hidden = s.options.length < 9;
    });
}

mselInit();
rowCapInit();
selSearchInit();

if (typeof acctReload === 'function' && !window.acctReload) window.acctReload = acctReload;
if (typeof apprReload === 'function' && !window.apprReload) window.apprReload = apprReload;
if (typeof debouncedAccounts === 'function' && !window.debouncedAccounts) window.debouncedAccounts = debouncedAccounts;
if (typeof debouncedApprovals === 'function' && !window.debouncedApprovals) window.debouncedApprovals = debouncedApprovals;
if (typeof debouncedDashboard === 'function' && !window.debouncedDashboard) window.debouncedDashboard = debouncedDashboard;
if (typeof debouncedInspections === 'function' && !window.debouncedInspections) window.debouncedInspections = debouncedInspections;
if (typeof debouncedRenderAppRoomCatalog === 'function' && !window.debouncedRenderAppRoomCatalog) window.debouncedRenderAppRoomCatalog = debouncedRenderAppRoomCatalog;
if (typeof debouncedRenderApplications === 'function' && !window.debouncedRenderApplications) window.debouncedRenderApplications = debouncedRenderApplications;
if (typeof debouncedRenderAudit === 'function' && !window.debouncedRenderAudit) window.debouncedRenderAudit = debouncedRenderAudit;
if (typeof debouncedRenderBills === 'function' && !window.debouncedRenderBills) window.debouncedRenderBills = debouncedRenderBills;
if (typeof debouncedRenderHistory === 'function' && !window.debouncedRenderHistory) window.debouncedRenderHistory = debouncedRenderHistory;
if (typeof debouncedRenderLanding === 'function' && !window.debouncedRenderLanding) window.debouncedRenderLanding = debouncedRenderLanding;
if (typeof debouncedRenderRepairs === 'function' && !window.debouncedRenderRepairs) window.debouncedRenderRepairs = debouncedRenderRepairs;
if (typeof debouncedSuspendSearch === 'function' && !window.debouncedSuspendSearch) window.debouncedSuspendSearch = debouncedSuspendSearch;
if (typeof filtersClear === 'function' && !window.filtersClear) window.filtersClear = filtersClear;
if (typeof onCreateRoleChange === 'function' && !window.onCreateRoleChange) window.onCreateRoleChange = onCreateRoleChange;
if (typeof onPaymentTenantChange === 'function' && !window.onPaymentTenantChange) window.onPaymentTenantChange = onPaymentTenantChange;
if (typeof onPaymentTypeChange === 'function' && !window.onPaymentTypeChange) window.onPaymentTypeChange = onPaymentTypeChange;
if (typeof onRulesAgreeChange === 'function' && !window.onRulesAgreeChange) window.onRulesAgreeChange = onRulesAgreeChange;
if (typeof onSummaryPeriodChange === 'function' && !window.onSummaryPeriodChange) window.onSummaryPeriodChange = onSummaryPeriodChange;
if (typeof onSummaryScopeChange === 'function' && !window.onSummaryScopeChange) window.onSummaryScopeChange = onSummaryScopeChange;
if (typeof onUseDepositBillChange === 'function' && !window.onUseDepositBillChange) window.onUseDepositBillChange = onUseDepositBillChange;
if (typeof onVacateReasonChange === 'function' && !window.onVacateReasonChange) window.onVacateReasonChange = onVacateReasonChange;
if (typeof renderDashboardCategories === 'function' && !window.renderDashboardCategories) window.renderDashboardCategories = renderDashboardCategories;
if (typeof renderOccupancyGrid === 'function' && !window.renderOccupancyGrid) window.renderOccupancyGrid = renderOccupancyGrid;
if (typeof renderReceipts === 'function' && !window.renderReceipts) window.renderReceipts = renderReceipts;
if (typeof renderSummary === 'function' && !window.renderSummary) window.renderSummary = renderSummary;
if (typeof repLoadOverview === 'function' && !window.repLoadOverview) window.repLoadOverview = repLoadOverview;
if (typeof updateLayoutGuide === 'function' && !window.updateLayoutGuide) window.updateLayoutGuide = updateLayoutGuide;
