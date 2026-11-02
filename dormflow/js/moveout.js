/* ============================================================
 * DormFlow — Move-out requests & deposit settlement (screens)
 * Tenant: asks to leave (with a date), sees an estimate, can cancel while waiting.
 * Admin : reviews the request, sees the settlement the server calculated from the house rules,
 *         adds inspection charges, may waive a rule with a reason, records the refund reason and
 *         method, then approves (or declines with a reason).
 * Every rule and limit is ALSO enforced by php/moveout.php; the checks here are only for convenience.
 * Uses helpers from app.js: $, api, peso, escapeHtml, showToast, setBtnLoading, State, refreshAll.
 * ============================================================ */
const MO = {
    mine: [], policy: null, sig: '', pending: 0,
    page: 1, per: 25, seq: 0, rows: new Map(), canDecide: false, timer: 0, opts: null,
    rv: null, saving: false, estSeq: 0, estTimer: 0, rejectId: 0, viewRows: new Map()
};
const MO_STATUS = { pending: ['Waiting for approval', 'amber'], approved: ['Approved', 'green'], rejected: ['Declined', 'red'], cancelled: ['Cancelled', 'gray'] };
const moBadge = (st) => { const s = MO_STATUS[st] || [st, 'blue']; return `<span class="rep-badge rep-c-${s[1]}">${escapeHtml(s[0])}</span>`; };

function moDateOffset(days) {
    const d = new Date(); d.setDate(d.getDate() + days);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
const moToday = () => moDateOffset(0);

/* ============================ background sync (called by refreshAll) ============================ */

async function moSync() {
    const u = State.currentUser; if (!u) return false;
    let sig = '';
    if (u.role === 'tenant') {
        const r = await api('moveout_my');
        if (!r || r.success === false) return false;
        MO.mine = r.items || []; MO.policy = r.policy || MO.policy;
        sig = JSON.stringify(MO.mine.map(x => [x.id, x.status, x.decided_at]));
    } else if (['superadmin', 'dorm_admin', 'system_admin'].includes(u.role)) {
        const r = await api('moveout_list&status=pending&per_page=10');
        if (!r || r.success === false) return false;
        MO.pending = r.summary.pending;
        const b = $('moveoutBadge');
        if (b) { b.textContent = MO.pending > 99 ? '99+' : MO.pending; b.style.display = MO.pending > 0 ? 'inline-block' : 'none'; }
        sig = JSON.stringify([r.summary, r.items.map(x => x.id)]);
    } else return false;
    const changed = sig !== MO.sig; MO.sig = sig;
    if (changed && State.activeTab === 'moveouts' && !MO.rv) moReload(true);
    return changed;
}

/* ============================ tenant side ============================ */

function moPendingFor(appId) { return MO.mine.find(x => Number(x.application_id) === Number(appId) && x.status === 'pending') || null; }

/** Small HTML block for the "My room" card: pending request, last decision, or the final settlement. */
function moTenantNote(a) {
    const mine = MO.mine.filter(x => Number(x.application_id) === Number(a.id));
    if (!mine.length) return '';
    const p = mine.find(x => x.status === 'pending');
    const box = (inner) => `<div class="mo-note">${inner}</div>`;
    if (p) {
        return box(`<div><b>Move-out request ${escapeHtml(p.ref)}</b> ${moBadge('pending')}</div>
            <div class="led-sub">You asked to leave on ${escapeHtml(p.intended_move_out)}. You keep your room until an administrator approves it.</div>
            <button type="button" class="btn btn-sm glass-btn" style="margin-top:8px" onclick="moCancelMine(${p.id})">Cancel my request</button>`);
    }
    const last = mine[0];
    if (last.status === 'approved') {
        return box(`<div><b>Move-out settled ${escapeHtml(last.ref)}</b> ${moBadge('approved')}</div>
            <div class="led-sub">Deposit held ${peso(last.deposit_held)} · Deductions ${peso(last.total_deductions)} · <b>Refund ${peso(last.refund_amount)}</b>${last.refund_method ? ' (' + escapeHtml(last.refund_method) + ')' : ''}${last.balance_due > 0 ? ' · Still owing ' + peso(last.balance_due) : ''}</div>
            <button type="button" class="btn btn-sm glass-btn" style="margin-top:8px" onclick="moShowDetail(${last.id}, true)">See breakdown</button>`);
    }
    if (last.status === 'rejected') {
        return box(`<div><b>Last move-out request declined</b> ${moBadge('rejected')}</div><div class="led-sub">${escapeHtml(last.decision_reason || '')}</div>`);
    }
    return '';
}

async function moCancelMine(id) {
    if (!confirm('Cancel your move-out request? You keep your room.')) return;
    const r = await api('moveout_cancel', { request_id: Number(id) }, 'POST');
    if (!r || r.success === false) { showToast((r && r.error) || 'Could not cancel the request.', 'danger'); return; }
    showToast(r.message || 'Request cancelled', 'success');
    await moSync(); await refreshAll();
}

function moEstimateSoon() { clearTimeout(MO.estTimer); MO.estTimer = setTimeout(moEstimateLoad, 250); }

async function moEstimateLoad() {
    const box = $('vacateEstimate'); if (!box) return;
    const id = State.vacateAppId, date = $('vacateDate') && $('vacateDate').value;
    if (!id || !date) { box.innerHTML = ''; return; }
    const seq = ++MO.estSeq;
    box.innerHTML = '<div class="led-sub">Calculating your estimate…</div>';
    const r = await api('moveout_estimate&application_id=' + encodeURIComponent(id) + '&move_out_date=' + encodeURIComponent(date));
    if (seq !== MO.estSeq) return;
    if (!r || r.success === false) { box.innerHTML = `<div class="led-sub" style="color:var(--danger,#c0392b)">${escapeHtml((r && r.error) || 'Could not calculate the estimate.')}</div>`; return; }
    const t = r.totals;
    const rows = r.lines.length ? r.lines.map(l => `<tr><td>${escapeHtml(l.label)}<div class="led-sub">${escapeHtml(l.detail || '')}</div></td><td class="led-amt">${peso(l.amount)}</td></tr>`).join('')
        : '<tr><td colspan="2" class="led-sub">No deductions expected.</td></tr>';
    box.innerHTML = `<div class="mo-est">
        <div class="mo-est-title">What to expect (estimate)</div>
        <table class="mo-mini"><tbody>${rows}</tbody></table>
        <div class="mo-sum"><span>Deposit held</span><b>${peso(t.deposit_held)}</b></div>
        <div class="mo-sum"><span>Estimated deductions</span><b>− ${peso(t.total_deductions)}</b></div>
        <div class="mo-sum mo-sum-big"><span>Estimated refund</span><b>${peso(t.refund)}</b></div>
        ${t.balance_due > 0 ? `<div class="mo-sum"><span>Not covered by deposit</span><b>${peso(t.balance_due)}</b></div>` : ''}
        <div class="led-sub">${escapeHtml(r.note)}</div>
        <details class="mo-rules"><summary>House rules</summary><ul>${r.policy.rules.map(x => `<li>${escapeHtml(x)}</li>`).join('')}</ul></details>
    </div>`;
}

/* ============================ admin list ============================ */

async function moOpen() {
    const role = State.currentUser && State.currentUser.role;
    MO.canDecide = role === 'superadmin' || role === 'dorm_admin';
    await moReload();
}

function moSearchSoon() { clearTimeout(MO.timer); MO.timer = setTimeout(() => moReload(), 300); }
function moClear() { $('moSearch').value = ''; $('moStatus').value = ''; moReload(); }
function moGo(n) { MO.page = n; moReload(true); }
function moPerPage(v) { MO.per = Number(v) || 25; moReload(); }

async function moReload(keepPage) {
    if (keepPage !== true) MO.page = 1;
    const seq = ++MO.seq;
    const p = new URLSearchParams();
    const q = ($('moSearch').value || '').trim(); if (q) p.set('q', q);
    const st = $('moStatus').value; if (st) p.set('status', st);
    p.set('page', MO.page); p.set('per_page', MO.per);
    $('moBody').classList.add('led-loading');
    const r = await api('moveout_list&' + p.toString());
    if (seq !== MO.seq) return;                               // a slower, older answer must never overwrite a newer one
    $('moBody').classList.remove('led-loading');
    if (!r || r.success === false) {
        $('moBody').innerHTML = `<tr><td colspan="7"><div class="rep-empty rep-c-red">${escapeHtml((r && r.error) || 'Could not load the requests.')}</div></td></tr>`;
        $('moPager').innerHTML = ''; return;
    }
    MO.canDecide = !!r.can_decide; MO.opts = r;
    MO.rows = new Map(r.items.map(x => [x.id, x]));
    MO.pending = r.summary.pending;
    const b = $('moveoutBadge'); if (b) { b.textContent = MO.pending > 99 ? '99+' : MO.pending; b.style.display = MO.pending > 0 ? 'inline-block' : 'none'; }
    const s = r.summary;
    $('moStats').innerHTML =
        `<div class="stat-card"><span class="stat-label">Waiting for approval</span><span class="stat-value">${Number(s.pending).toLocaleString()}</span></div>`
        + `<div class="stat-card"><span class="stat-label">Approved</span><span class="stat-value">${Number(s.approved).toLocaleString()}</span></div>`
        + `<div class="stat-card"><span class="stat-label">Deposits refunded</span><span class="stat-value">${peso(s.refunded)}</span></div>`
        + `<div class="stat-card"><span class="stat-label">Deposits kept (deductions)</span><span class="stat-value">${peso(s.deducted)}</span></div>`;
    $('moRules').innerHTML = r.policy.rules.map(x => `<li>${escapeHtml(x)}</li>`).join('');

    if (!r.items.length) {
        const filtered = !!(q || st);
        $('moBody').innerHTML = `<tr><td colspan="7"><div class="rep-empty">${filtered ? 'No requests match these filters.' : 'No move-out requests yet. When a tenant asks to leave, it appears here for approval.'}</div></td></tr>`;
    } else {
        $('moBody').innerHTML = r.items.map(x => {
            const settle = x.status === 'approved'
                ? `<div class="led-amt">Refund ${peso(x.refund_amount)}</div><div class="led-sub">Deductions ${peso(x.total_deductions)}${x.balance_due > 0 ? ' · Owing ' + peso(x.balance_due) : ''}</div>`
                : '<span class="led-sub">—</span>';
            const decided = x.decided_at ? `<div class="led-sub">${x.status === 'cancelled' ? 'Cancelled' : 'By ' + escapeHtml(x.decided_by || 'admin')} · ${escapeHtml(String(x.decided_at).slice(0, 16))}</div>` : '';
            let act = `<button type="button" class="btn btn-sm glass-btn" onclick="moShowDetail(${x.id})">Details</button>`;
            if (x.status === 'pending' && MO.canDecide) {
                act = `<button type="button" class="btn btn-primary btn-sm" onclick="moOpenReview(${x.id})">Review &amp; approve</button> `
                    + `<button type="button" class="btn btn-danger btn-sm" onclick="moOpenReject(${x.id})">Decline</button>`;
            }
            return `<tr>
                <td><div class="led-ref">${escapeHtml(x.ref)}</div><div class="led-sub">${escapeHtml(String(x.created_at || '').slice(0, 16))}</div></td>
                <td><span class="user-link" onclick="openUserProfile(${Number(x.tenant_id) || 0})">${escapeHtml(x.tenant_name)}</span><div class="led-sub">${escapeHtml(x.tenant_code)}</div></td>
                <td>Room ${escapeHtml(x.room_id)}<div class="led-sub">${escapeHtml(x.bed)}</div></td>
                <td class="led-desc">${escapeHtml(x.reason)}<div class="led-sub">Wants to leave on ${escapeHtml(x.intended_move_out)}${x.actual_move_out ? ' · Left ' + escapeHtml(x.actual_move_out) : ''}</div></td>
                <td>${moBadge(x.status)}${decided}${x.decision_reason && x.status !== 'cancelled' ? `<div class="led-sub">${escapeHtml(x.decision_reason)}</div>` : ''}</td>
                <td>${settle}</td>
                <td class="mo-actions">${act}</td>
            </tr>`;
        }).join('');
    }
    const from = r.total ? (r.page - 1) * r.per_page + 1 : 0, to = Math.min(r.total, r.page * r.per_page);
    $('moPager').innerHTML = `<span>${from.toLocaleString()}–${to.toLocaleString()} of ${r.total.toLocaleString()} requests</span>`
        + `<span class="led-pager-btns"><label>Per page <select class="glass-select" onchange="moPerPage(this.value)">${[10, 25, 50, 100].map(n => `<option value="${n}"${n === r.per_page ? ' selected' : ''}>${n}</option>`).join('')}</select></label>`
        + (r.pages > 1 ? `<button type="button" class="btn" ${r.page <= 1 ? 'disabled' : ''} onclick="moGo(${r.page - 1})">Previous</button><span>Page ${r.page} of ${r.pages}</span><button type="button" class="btn" ${r.page >= r.pages ? 'disabled' : ''} onclick="moGo(${r.page + 1})">Next</button>` : '')
        + '</span>';
}

/* ============================ details (read-only) ============================ */

function moShowDetail(id, mine) {
    const x = (mine ? MO.mine.find(m => m.id === id) : MO.rows.get(id));
    if (!x) return;
    const lines = (x.charges || []).map(c => `<tr class="${c.waived ? 'mo-waived' : ''}"><td>${escapeHtml(c.label)}<div class="led-sub">${escapeHtml(c.detail || '')}${c.waived ? ' · Waived: ' + escapeHtml(c.waive_reason || '') : ''}</div></td><td class="led-amt">${peso(c.amount)}</td><td class="led-amt">${c.waived ? '—' : peso(c.applied)}</td></tr>`).join('');
    $('moViewBody').innerHTML = `
        <div class="payment-info-box">
            <div class="info-row"><span class="label">Request</span><span>${escapeHtml(x.ref)} ${moBadge(x.status)}</span></div>
            <div class="info-row"><span class="label">Tenant</span><span>${escapeHtml(x.tenant_name)} (${escapeHtml(x.tenant_code)})</span></div>
            <div class="info-row"><span class="label">Room</span><span>${escapeHtml(x.room_id)} — ${escapeHtml(x.bed)}</span></div>
            <div class="info-row"><span class="label">Reason</span><span>${escapeHtml(x.reason)}</span></div>
            <div class="info-row"><span class="label">Notice given</span><span>${escapeHtml(x.notice_date)}</span></div>
            <div class="info-row"><span class="label">Planned move-out</span><span>${escapeHtml(x.intended_move_out)}</span></div>
            ${x.actual_move_out ? `<div class="info-row"><span class="label">Checked out</span><span>${escapeHtml(x.actual_move_out)}</span></div>` : ''}
            ${x.decision_reason ? `<div class="info-row"><span class="label">${x.status === 'rejected' ? 'Declined because' : 'Note'}</span><span>${escapeHtml(x.decision_reason)}</span></div>` : ''}
        </div>
        ${x.status === 'approved' ? `
        <table class="mo-mini"><thead><tr><th>Charge</th><th>Amount</th><th>Taken from deposit</th></tr></thead><tbody>${lines || '<tr><td colspan="3" class="led-sub">No charges.</td></tr>'}</tbody></table>
        <div class="mo-sum"><span>Deposit held</span><b>${peso(x.deposit_held)}</b></div>
        <div class="mo-sum"><span>Deductions</span><b>− ${peso(x.total_deductions)}</b></div>
        <div class="mo-sum mo-sum-big"><span>Refunded${x.refund_method ? ' (' + escapeHtml(x.refund_method) + ')' : ''}</span><b>${peso(x.refund_amount)}</b></div>
        ${x.balance_due > 0 ? `<div class="mo-sum"><span>Not covered by deposit</span><b>${peso(x.balance_due)}</b></div>` : ''}
        ${x.refund_reason ? `<div class="led-sub">Refund reason: ${escapeHtml(x.refund_reason)}</div>` : ''}` : ''}`;
    $('moveoutViewModal').classList.add('open');
}
function closeMoView() { $('moveoutViewModal').classList.remove('open'); }

/* ============================ admin review & approve ============================ */

function moOpenReview(id) {
    if (!MO.canDecide) { showToast('Only a Superadmin or Dorm Admin can approve move-outs.', 'danger'); return; }
    const x = MO.rows.get(id); if (!x || x.status !== 'pending') return;
    MO.rv = { id, row: x, waive: {}, checked: {}, manual: [], pv: null, seq: 0 };
    $('moInfo').innerHTML = `
        <div class="info-row"><span class="label">Request</span><span>${escapeHtml(x.ref)}</span></div>
        <div class="info-row"><span class="label">Tenant</span><span>${escapeHtml(x.tenant_name)} (${escapeHtml(x.tenant_code)})</span></div>
        <div class="info-row"><span class="label">Room</span><span>${escapeHtml(x.room_id)} — ${escapeHtml(x.bed)} · rent ${peso(x.monthly_rate)}/month</span></div>
        <div class="info-row"><span class="label">Reason</span><span>${escapeHtml(x.reason)}</span></div>
        <div class="info-row"><span class="label">Notice given</span><span>${escapeHtml(x.notice_date)} → wants to leave ${escapeHtml(x.intended_move_out)}</span></div>`;
    $('moCheckout').value = moToday(); $('moCheckout').max = moToday(); $('moCheckout').min = x.notice_date;
    $('moManualRows').innerHTML = '';
    $('moRefundMethod').value = ''; $('moRefundReason').value = '';
    $('moLines').innerHTML = '<div class="led-sub">Calculating…</div>';
    $('moTotals').innerHTML = ''; $('moWarn').innerHTML = '';
    moSetApproveEnabled(false);
    $('moveoutModal').classList.add('open');
    moPreview();
}
function closeMoReview() { if (MO.saving) return; $('moveoutModal').classList.remove('open'); MO.rv = null; }

function moSetApproveEnabled(on) { const b = $('moApproveBtn'); if (b) b.disabled = !on || MO.saving; }

/** Reads the manual rows; returns {rows, incomplete}. A completely empty row is ignored. */
function moReadManual() {
    const rows = [], bad = [];
    document.querySelectorAll('#moManualRows .mo-manual').forEach(el => {
        const category = el.querySelector('.mo-m-cat').value, amount = el.querySelector('.mo-m-amt').value.trim(), reason = el.querySelector('.mo-m-reason').value.trim();
        if (!amount && !reason) return;
        const n = Number(amount);
        if (!(n > 0) || reason.length < 3 || !category) { bad.push(el); return; }
        rows.push({ category, amount: amount, reason });
    });
    return { rows, bad };
}

function moAddManual() {
    if (!MO.rv) return;
    const cats = (MO.opts && MO.opts.manual_categories) || {};
    if (document.querySelectorAll('#moManualRows .mo-manual').length >= 10) { showToast('You can add at most 10 extra charges.', 'warning'); return; }
    const el = document.createElement('div'); el.className = 'mo-manual';
    el.innerHTML = `<select class="glass-select mo-m-cat" onchange="moPreviewSoon()">${Object.keys(cats).map(k => `<option value="${k}">${escapeHtml(cats[k])}</option>`).join('')}</select>
        <input type="number" class="mo-m-amt" min="0.01" max="1000000" step="0.01" placeholder="Amount ₱" oninput="moPreviewSoon()">
        <input type="text" class="mo-m-reason" maxlength="150" placeholder="What was found? (required)" oninput="moPreviewSoon()">
        <button type="button" class="btn btn-danger btn-sm" onclick="this.parentNode.remove(); moPreview()" aria-label="Remove">✕</button>`;
    $('moManualRows').appendChild(el);
    el.querySelector('.mo-m-amt').focus();
}

let moPrevTimer = 0;
function moPreviewSoon() { clearTimeout(moPrevTimer); moPrevTimer = setTimeout(moPreview, 350); }

function moPayload(forPreview) {
    const rv = MO.rv;
    const waive = Object.keys(rv.checked).filter(k => rv.checked[k]).map(code => ({ code, reason: (rv.waive[code] || '').trim() || (forPreview ? 'to be entered' : '') }));
    const man = moReadManual();
    return { request_id: rv.id, actual_move_out: $('moCheckout').value, waive, manual: man.rows, _bad: man.bad };
}

async function moPreview() {
    const rv = MO.rv; if (!rv) return;
    const seq = ++rv.seq;
    moSetApproveEnabled(false);
    const pl = moPayload(true); delete pl._bad;
    const r = await api('moveout_preview', pl, 'POST');
    if (!MO.rv || seq !== MO.rv.seq) return;                   // stale answer
    if (!r || r.success === false) {
        rv.pv = null;
        $('moLines').innerHTML = `<div class="rep-empty rep-c-red">${escapeHtml((r && r.error) || 'Could not calculate the settlement.')}</div>`;
        $('moTotals').innerHTML = ''; return;
    }
    rv.pv = r; moRenderPreview();
}

function moRenderPreview() {
    const rv = MO.rv, r = rv.pv, t = r.totals;
    const rows = r.lines.map(l => {
        const canWaive = l.waivable;
        const on = !!rv.checked[l.code];
        const waiveUi = canWaive ? `<label class="mo-waive"><input type="checkbox" ${on ? 'checked' : ''} onchange="moToggleWaive('${escapeHtml(l.code)}', this.checked)"> Waive</label>
            ${on ? `<input type="text" class="mo-waive-reason" maxlength="255" placeholder="Reason for waiving (required)" value="${escapeHtml(rv.waive[l.code] || '')}" oninput="MO.rv.waive['${escapeHtml(l.code)}'] = this.value">` : ''}` : '';
        return `<tr class="${l.waived ? 'mo-waived' : ''}"><td>${escapeHtml(l.label)}<div class="led-sub">${escapeHtml(l.detail || '')}</div>${waiveUi}</td>
            <td class="led-amt">${peso(l.amount)}</td><td class="led-amt">${l.waived ? '—' : peso(l.applied)}${l.uncovered > 0 ? `<div class="led-sub" style="color:var(--danger,#c0392b)">${peso(l.uncovered)} not covered</div>` : ''}</td></tr>`;
    }).join('');
    $('moLines').innerHTML = `<table class="mo-mini"><thead><tr><th>Charge</th><th>Amount</th><th>Taken from deposit</th></tr></thead><tbody>${rows || '<tr><td colspan="3" class="led-sub">No charges apply.</td></tr>'}</tbody></table>`;
    $('moTotals').innerHTML = `
        <div class="mo-sum"><span>Deposit held</span><b>${peso(t.deposit_held)}</b></div>
        <div class="mo-sum"><span>Deductions</span><b>− ${peso(t.total_deductions)}</b></div>
        <div class="mo-sum mo-sum-big"><span>Refund to tenant</span><b>${peso(t.refund)}</b></div>
        ${t.balance_due > 0 ? `<div class="mo-sum"><span>Not covered by deposit (stays owing)</span><b>${peso(t.balance_due)}</b></div>` : ''}`;
    const warn = [];
    if (r.pending_payments > 0) warn.push(`<div class="payment-info-box mo-bad">This tenant has ${r.pending_payments} payment(s) waiting for approval. Approve or reject them first, then come back.</div>`);
    if (r.early) warn.push(`<div class="payment-info-box">The tenant planned to leave on <b>${escapeHtml(MO.rv.row.intended_move_out)}</b>. Approving now ends the stay on <b>${escapeHtml(r.checkout)}</b> and frees the bed immediately.</div>`);
    $('moWarn').innerHTML = warn.join('');
    $('moRefundWrap').style.display = t.refund > 0 ? '' : 'none';
    moSetApproveEnabled(r.pending_payments === 0);
}

function moToggleWaive(code, on) {
    MO.rv.checked[code] = !!on;
    moPreview();
}

async function moApprove(ev) {
    ev.preventDefault();
    const rv = MO.rv; if (!rv || MO.saving || !rv.pv) return;
    const pl = moPayload(false);
    if (pl._bad.length) { showToast('Finish or remove the extra charge rows (amount and reason are required).', 'danger'); return; }
    for (const w of pl.waive) if (w.reason.length < 3) { showToast('Give a reason for each charge you waive.', 'danger'); return; }
    const refund = rv.pv.totals.refund;
    const reason = $('moRefundReason').value.trim(), method = $('moRefundMethod').value;
    if (reason.length < 3) { showToast('Write the refund reason (at least 3 characters).', 'danger'); return; }
    if (refund > 0 && !method) { showToast('Choose how the refund is handed to the tenant.', 'danger'); return; }
    const msg = `Approve the move-out of ${rv.row.tenant_name} (Room ${rv.row.room_id})?\n\nDeductions: ${peso(rv.pv.totals.total_deductions)}\nRefund: ${peso(refund)}${refund > 0 ? ' (' + method + ')' : ''}\n\nThis frees the room, records the refund in Expenses & Refunds and cannot be undone.`;
    if (!confirm(msg)) return;
    delete pl._bad;
    pl.refund_reason = reason; pl.refund_method = refund > 0 ? method : ''; pl.expected_refund = refund;
    const btn = $('moApproveBtn');
    MO.saving = true; setBtnLoading(btn, true, 'Approving…');
    try {
        const r = await api('moveout_approve', pl, 'POST');
        if (!r || r.success === false) {
            showToast((r && r.error) || 'Could not approve the request.', 'danger');
            if (r && r._networkError !== true) moPreview();     // show the latest figures after a "figures changed" refusal
            return;
        }
        showToast(`Move-out approved. Refund ${peso(r.refund)}.`, 'success');
        MO.saving = false; closeMoReview();
        await moReload(true); await refreshAll();
    } finally { MO.saving = false; setBtnLoading(btn, false); }
}

/* ============================ decline ============================ */

function moOpenReject(id) {
    if (!MO.canDecide) return;
    const x = MO.rows.get(id); if (!x) return;
    MO.rejectId = id;
    $('moRejectInfo').textContent = `${x.ref} — ${x.tenant_name}, Room ${x.room_id}, wants to leave on ${x.intended_move_out}`;
    $('moRejectReason').value = '';
    $('moveoutRejectModal').classList.add('open');
    setTimeout(() => $('moRejectReason').focus(), 50);
}
function closeMoReject() { $('moveoutRejectModal').classList.remove('open'); MO.rejectId = 0; }
async function moRejectConfirm(ev) {
    ev.preventDefault();
    if (MO.saving || !MO.rejectId) return;
    const reason = $('moRejectReason').value.trim();
    if (reason.length < 5) { showToast('Give a reason of at least 5 characters. The tenant will read it.', 'danger'); return; }
    const btn = $('moRejectBtn');
    MO.saving = true; setBtnLoading(btn, true, 'Declining…');
    try {
        const r = await api('moveout_reject', { request_id: MO.rejectId, reason }, 'POST');
        if (!r || r.success === false) { showToast((r && r.error) || 'Could not decline the request.', 'danger'); return; }
        showToast('Request declined', 'success');
        closeMoReject(); await moReload(true);
    } finally { MO.saving = false; setBtnLoading(btn, false); }
}

Object.assign(window, {
    moSync, moPendingFor, moTenantNote, moCancelMine, moEstimateSoon, moEstimateLoad, moOpen, moSearchSoon, moClear, moGo, moPerPage, moReload,
    moShowDetail, closeMoView, moOpenReview, closeMoReview, moAddManual, moPreviewSoon, moPreview, moToggleWaive, moApprove,
    moOpenReject, closeMoReject, moRejectConfirm, moDateOffset
});
