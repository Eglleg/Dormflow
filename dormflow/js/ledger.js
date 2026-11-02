/* ============================================================
 * DormFlow — Expenses & Refunds panel
 * Records money going OUT (expenses, tenant refunds, deposit deductions) and lets administrators
 * search and filter it. Entries are never edited or deleted; a mistake is voided with a reason.
 * Every limit below is ALSO enforced by php/ledger.php; the browser checks are only for convenience.
 * Uses helpers from app.js: $, api, peso, escapeHtml, showToast, setBtnLoading, mselSync, mselGet.
 * ============================================================ */
const LED = { opts: null, page: 1, per: 50, seq: 0, canWrite: false, saving: false, rows: new Map(), voidId: 0, timer: 0 };
const LED_TYPE_COLOR = { expense: 'red', refund: 'amber', deduction: 'purple' };

function ledToday() {
    const d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
const ledBadge = (text, color) => `<span class="rep-badge rep-c-${color}">${escapeHtml(text)}</span>`;

async function ledgerOpen() {
    const role = State.currentUser && State.currentUser.role;
    LED.canWrite = role === 'superadmin' || role === 'dorm_admin';
    const add = $('ledgerAddBtn'); if (add) add.style.display = LED.canWrite ? 'inline-flex' : 'none';
    await ledgerLoadOptions(false);
    await ledgerReload();
}

async function ledgerLoadOptions(force) {
    if (LED.opts && !force) return;
    const r = await api('ledger_options');
    if (!r || r.success === false) { showToast((r && r.error) || 'Could not load the Expenses & Refunds lists.', 'danger'); return; }
    LED.opts = r;
    const cats = [];
    Object.keys(r.categories).forEach(t => Object.keys(r.categories[t]).forEach(k => cats.push([k, r.categories[t][k]])));
    mselSync('ledgerType', Object.keys(r.types).map(k => [k, r.types[k]]));
    mselSync('ledgerCategory', cats);
    mselSync('ledgerTenant', r.tenants.map(t => [String(t.user_id), `${t.full_name} (${t.user_code})`]));
}

function ledgerSearchDebounced() { clearTimeout(LED.timer); LED.timer = setTimeout(() => ledgerReload(), 300); }

function ledgerParams() {
    const p = new URLSearchParams();
    const q = ($('ledgerSearch').value || '').trim(); if (q) p.set('q', q);
    [['type', 'ledgerType'], ['category', 'ledgerCategory'], ['tenant_id', 'ledgerTenant'], ['status', 'ledgerStatus']].forEach(([k, id]) => {
        const v = mselGet(id).join(','); if (v) p.set(k, v);
    });
    const f = $('ledgerFrom').value, t = $('ledgerTo').value;
    if (f) p.set('from', f);
    if (t) p.set('to', t);
    p.set('page', LED.page); p.set('per_page', LED.per);
    return p;
}

async function ledgerReload(keepPage) {
    if (keepPage !== true) LED.page = 1;
    const f = $('ledgerFrom').value, t = $('ledgerTo').value;
    if (f && t && f > t) { $('ledgerBody').innerHTML = '<tr><td colspan="8"><div class="rep-empty rep-c-red">The “From” date is after the “To” date.</div></td></tr>'; $('ledgerPager').innerHTML = ''; return; }
    const seq = ++LED.seq;                                   // a slower, older answer must never overwrite a newer one
    $('ledgerBody').classList.add('led-loading');
    const r = await api('ledger_list&' + ledgerParams().toString());
    if (seq !== LED.seq) return;
    $('ledgerBody').classList.remove('led-loading');
    if (!r || r.success === false) {
        $('ledgerBody').innerHTML = `<tr><td colspan="8"><div class="rep-empty rep-c-red">${escapeHtml((r && r.error) || 'Could not load the entries.')}</div></td></tr>`;
        $('ledgerPager').innerHTML = '';
        return;
    }
    ledgerRender(r);
}

function ledgerRender(r) {
    LED.page = r.page;
    LED.rows = new Map(r.items.map(e => [e.id, e]));
    const s = r.summary;
    $('ledgerStats').innerHTML =
        `<div class="stat-card"><span class="stat-label">Operating expenses</span><span class="stat-value">${peso(s.expenses)}</span></div>`
        + `<div class="stat-card"><span class="stat-label">Refunds</span><span class="stat-value">${peso(s.refunds)}</span></div>`
        + `<div class="stat-card"><span class="stat-label">Deposit deductions</span><span class="stat-value">${peso(s.deductions)}</span></div>`
        + `<div class="stat-card"><span class="stat-label">Voided entries</span><span class="stat-value">${Number(s.voided).toLocaleString()}</span></div>`;

    if (!r.items.length) {
        const filtered = !!($('ledgerSearch').value.trim() || ['ledgerType', 'ledgerCategory', 'ledgerTenant', 'ledgerStatus'].some(id => mselGet(id).length) || $('ledgerFrom').value || $('ledgerTo').value);
        $('ledgerBody').innerHTML = `<tr><td colspan="8"><div class="rep-empty">${filtered
            ? 'No entries match these filters. Try fewer filters or a wider date range.'
            : 'No entries yet.' + (LED.canWrite ? ' Use “Record entry” to add the first expense, refund or deposit deduction.' : '')}</div></td></tr>`;
    } else {
        $('ledgerBody').innerHTML = r.items.map(e => {
            const voided = e.status === 'voided';
            const sub = [];
            if (e.payee) sub.push('Paid to ' + escapeHtml(e.payee));
            if (e.reference_no) sub.push('Ref ' + escapeHtml(e.reference_no));
            const tenant = e.tenant_name
                ? `<span class="user-link" onclick="openUserProfile(${Number(e.tenant_id)})">${escapeHtml(e.tenant_name)}</span><div class="led-sub">${escapeHtml(e.tenant_code || '')}</div>` : '<span class="led-sub">—</span>';
            const voidInfo = voided ? `<div class="led-sub led-void-note">Voided${e.voided_by ? ' by ' + escapeHtml(e.voided_by) : ''}: ${escapeHtml(e.void_reason || '')}</div>` : '';
            return `<tr class="${voided ? 'led-voided' : ''}">
                <td>${escapeHtml(e.date)}</td>
                <td><div class="led-ref">${escapeHtml(e.ref)}</div>${ledBadge(e.type_label, LED_TYPE_COLOR[e.type] || 'blue')}</td>
                <td>${escapeHtml(e.category_label)}${sub.length ? `<div class="led-sub">${sub.join(' · ')}</div>` : ''}</td>
                <td>${tenant}</td>
                <td class="led-desc">${escapeHtml(e.description)}<div class="led-sub">Recorded by ${escapeHtml(e.recorded_by || 'unknown')}</div>${voidInfo}</td>
                <td class="led-amt">${peso(e.amount)}</td>
                <td>${ledBadge(voided ? 'Voided' : 'Active', voided ? 'gray' : 'green')}</td>
                <td>${LED.canWrite && !voided ? `<button type="button" class="btn btn-danger btn-sm" onclick="openLedgerVoid(${e.id})">Void</button>` : ''}</td>
            </tr>`;
        }).join('');
    }
    const from = r.total ? (r.page - 1) * r.per_page + 1 : 0, to = Math.min(r.total, r.page * r.per_page);
    $('ledgerPager').innerHTML =
        `<span>${from.toLocaleString()}–${to.toLocaleString()} of ${r.total.toLocaleString()} entries</span>`
        + `<span class="led-pager-btns"><label>Per page <select class="glass-select" onchange="ledgerPerPage(this.value)">${[25, 50, 100, 200].map(n => `<option value="${n}"${n === r.per_page ? ' selected' : ''}>${n}</option>`).join('')}</select></label>`
        + (r.pages > 1 ? `<button type="button" class="btn" ${r.page <= 1 ? 'disabled' : ''} onclick="ledgerGo(${r.page - 1})">Previous</button><span>Page ${r.page} of ${r.pages}</span><button type="button" class="btn" ${r.page >= r.pages ? 'disabled' : ''} onclick="ledgerGo(${r.page + 1})">Next</button>` : '')
        + `</span>`;
}
function ledgerGo(n) { LED.page = n; ledgerReload(true); const t = $('ledgerBody'); if (t) t.scrollIntoView({ block: 'nearest' }); }
function ledgerPerPage(v) { LED.per = Number(v) || 50; ledgerReload(); }

/* ---------------- record an entry ---------------- */
function ledgerReducesDeposit() {
    const t = $('ledType').value, c = $('ledCategory').value;
    return t === 'deduction' || (t === 'refund' && c === 'deposit_refund');
}

function openLedgerModal() {
    if (!LED.canWrite) { showToast('Only a Superadmin or Dorm Admin can record entries.', 'danger'); return; }
    if (!LED.opts) { ledgerLoadOptions(false).then(() => { if (LED.opts) openLedgerModal(); }); return; }
    $('ledForm').reset();
    $('ledDate').max = ledToday();
    $('ledDate').value = ledToday();
    $('ledTenantSel').innerHTML = '<option value="">-- Select tenant --</option>' + LED.opts.tenants.map(t =>
        `<option value="${t.user_id}">${escapeHtml(t.full_name)} (${escapeHtml(t.user_code)})</option>`).join('');
    ledgerTypeChanged();
    $('ledgerModal').classList.add('open');
    setTimeout(() => { const el = $('ledType'); if (el) el.focus(); }, 50);
}
function closeLedgerModal() { $('ledgerModal').classList.remove('open'); }

function ledgerTypeChanged() {
    const t = $('ledType').value;
    const list = LED.opts.categories[t] || {};
    $('ledCategory').innerHTML = Object.keys(list).map(k => `<option value="${k}">${escapeHtml(list[k])}</option>`).join('');
    const needTenant = t !== 'expense';
    $('ledTenantGroup').hidden = !needTenant;
    $('ledTenantSel').required = needTenant;               // a hidden required field would block the form
    $('ledPayeeLabel').textContent = t === 'expense' ? 'Paid to (optional)' : 'Handed to / note (optional)';
    ledgerCheckDeposit();
}

function ledgerCheckDeposit() {
    const box = $('ledDepositInfo'), amt = $('ledAmount');
    amt.removeAttribute('max');
    box.hidden = true;
    if (!ledgerReducesDeposit()) return;
    const id = Number($('ledTenantSel').value);
    if (!id) { box.hidden = false; box.textContent = 'Choose the tenant to see how much deposit they hold.'; return; }
    const t = LED.opts.tenants.find(x => x.user_id === id);
    const held = t ? Number(t.deposit_held) : 0;
    box.hidden = false;
    box.textContent = held > 0 ? `Deposit held for this tenant: ${peso(held)}. The amount cannot be more than that.` : 'This tenant has no deposit held, so a deposit refund or deduction cannot be recorded.';
    if (held > 0) amt.max = String(held);
}

async function ledgerSave(ev) {
    ev.preventDefault();
    if (LED.saving) return;                                  // double-click guard (the server has one too)
    const t = $('ledType').value;
    const payload = {
        entry_type: t, category: $('ledCategory').value, amount: $('ledAmount').value, entry_date: $('ledDate').value,
        description: $('ledDesc').value.trim(), payee: $('ledPayee').value.trim(), reference_no: $('ledRef').value.trim(),
        tenant_id: t === 'expense' ? 0 : Number($('ledTenantSel').value) || 0
    };
    if (ledgerReducesDeposit() && $('ledAmount').max && Number(payload.amount) > Number($('ledAmount').max) + 0.004) {
        showToast('That is more than the deposit held for this tenant.', 'danger'); return;
    }
    const btn = $('ledSaveBtn');
    LED.saving = true; setBtnLoading(btn, true, 'Saving…');
    try {
        const r = await api('ledger_create', payload, 'POST');
        if (!r || r.success === false) { showToast((r && r.error) || 'Could not save the entry.', 'danger'); return; }
        showToast('Entry saved');
        closeLedgerModal();
        await ledgerLoadOptions(true);
        await ledgerReload();
    } finally { LED.saving = false; setBtnLoading(btn, false); }
}

/* ---------------- void an entry ---------------- */
function openLedgerVoid(id) {
    const e = LED.rows.get(id); if (!e) return;
    LED.voidId = id;
    $('ledVoidInfo').textContent = `${e.ref} — ${e.type_label}: ${e.category_label}, ${peso(e.amount)} on ${e.date}`;
    $('ledVoidReason').value = '';
    $('ledgerVoidModal').classList.add('open');
    setTimeout(() => $('ledVoidReason').focus(), 50);
}
function closeLedgerVoid() { $('ledgerVoidModal').classList.remove('open'); LED.voidId = 0; }
async function ledgerVoidConfirm(ev) {
    ev.preventDefault();
    if (LED.saving || !LED.voidId) return;
    const reason = $('ledVoidReason').value.trim();
    if (reason.length < 3) { showToast('Give a reason of at least 3 characters.', 'danger'); return; }
    const btn = $('ledVoidBtn');
    LED.saving = true; setBtnLoading(btn, true, 'Voiding…');
    try {
        const r = await api('ledger_void', { entry_id: LED.voidId, reason }, 'POST');
        if (!r || r.success === false) { showToast((r && r.error) || 'Could not void the entry.', 'danger'); return; }
        showToast('Entry voided');
        closeLedgerVoid();
        await ledgerLoadOptions(true);
        await ledgerReload(true);
    } finally { LED.saving = false; setBtnLoading(btn, false); }
}
