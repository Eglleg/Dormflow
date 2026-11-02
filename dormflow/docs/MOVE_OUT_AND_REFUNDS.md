# Move-out, Deposit Settlement & Refunds

How DormFlow handles a tenant leaving, written the way an accommodation / lodging business runs it:
**notice → approval → check-out inspection → itemised deposit settlement → refund**.

## 1. The workflow

```
TENANT                                   ADMIN (Superadmin / Dorm Admin)
------                                   -------------------------------
"Request to leave"  ──────────────────▶  Move-outs panel: request is PENDING
  • reason                               (red badge in the sidebar + notification)
  • planned move-out date (the notice)
  • sees an ESTIMATE of deductions/refund
  keeps the room while waiting                    │
  can CANCEL while pending                        ▼
                                          Review & approve  ──or──  Decline (reason required)
                                           • check-out date (the day they really leave)
                                           • system calculates the settlement from the house rules
                                           • admin adds inspection findings (damage, final utilities…)
                                           • admin may WAIVE a rule, with a written reason
                                           • refund method + REFUND REASON are required
                                                  │
                                                  ▼  one database transaction
                                          1. deposit pays unpaid bills (deposit_used payments)
                                          2. every other deduction → Expenses & Refunds ledger
                                          3. deposit refund       → Expenses & Refunds ledger
                                          4. application becomes VACATED, the bed is free
                                          5. request + every charge line saved forever
```

Statuses of a request: `pending` → `approved` | `rejected` | `cancelled`. A decided request never changes again.

## 2. House rules (change them in `php/config.php`)

| Rule | Default | What it does |
|---|---|---|
| Notice period | `MOVEOUT_NOTICE_DAYS = 30` | Less notice ⇒ charge = (monthly rent ÷ 30) × missing days, **never more than one month**. |
| Minimum stay | `MOVEOUT_MIN_STAY_MONTHS = 3` | Fewer full months ⇒ early-termination fee of `MOVEOUT_EARLY_TERMINATION_MONTHS = 1` month of rent. Stay is counted from the move-in date to the check-out date. |
| Unpaid bills | always | Paid from the deposit **first**. Cannot be waived (a bill is a debt; fix a wrong bill from Billing). |
| Cleaning fee | `MOVEOUT_CLEANING_FEE = 500` | Flat check-out cleaning. Admin can waive it when the room is left spotless. `0` turns it off. |
| Damage / final utilities / other | admin-entered | From the check-out inspection. Each line needs an amount and a reason (max 10 lines). |
| Refund | automatic | `deposit held − deductions`, never negative. |
| Shortfall | automatic | If the deposit cannot cover everything, the rest is saved as **balance due** and unpaid bills stay open on the tenant's account. |

The deposit pays charges in this order: **1** unpaid bills → **2** inspection findings → **3** short notice → **4** early termination → **5** cleaning.

## 3. Worked examples

Rent ₱3,000/month, deposit ₱6,000.

**A — a clean exit.** Moved in 1 Jun 2026, filed 2 Nov, leaves 5 Dec (33 days notice, 6 months stayed). November bill ₱2,350 unpaid, ₱600 damage found.

| Charge | Amount |
|---|---|
| Unpaid bill (November) | ₱2,350 |
| Damage (inspection) | ₱600 |
| Cleaning | ₱500 |
| **Deductions** | **₱3,450** |
| **Refund** | **₱2,550** |

**B — a short, early exit.** Moved in 1 Sep 2026, filed 2 Nov, leaves 12 Nov (10 days notice, 2 months stayed). ₱1,500 bill unpaid.

| Charge | Amount | Taken from deposit |
|---|---|---|
| Unpaid bill | ₱1,500 | ₱1,500 |
| Short notice (20 days × ₱100) | ₱2,000 | ₱2,000 |
| Early termination (1 month) | ₱3,000 | ₱2,500 |
| Cleaning | ₱500 | ₱0 |
| **Refund** | | **₱0** |
| **Balance due** | | **₱1,000** |

If the admin waives the early-termination fee (reason: "medical emergency"), the deductions are ₱4,000 and the refund is **₱2,000**.

## 4. What is recorded (audit trail)

* `move_out_requests` — one row per request: who, which room, reason, notice date, planned and actual move-out date, deposit held, deductions, refund, balance due, refund method, **refund reason**, who decided and when.
* `move_out_charges` — one row per charge line (including waived ones with their waiver reason), what was taken from the deposit, and links to the ledger entry / deposit payment it created.
* `finance_entries` (Expenses & Refunds) — each deduction and the refund appear here with reference `MO-00012`, so the Financial reports and totals include them automatically.
* `payments` (`deposit_used`) — unpaid bills settled from the deposit.
* `audit_log` — `MOVEOUT_REQUEST`, `MOVEOUT_CANCEL`, `MOVEOUT_APPROVE`, `MOVEOUT_REJECT`.
* Notifications — admins on request; the tenant on approval (with the amounts), decline (with the reason).

## 5. Why it is safe ("bullet-proof" list)

| Risk | Protection (server side) |
|---|---|
| Tenant leaves without approval | `apps_vacate` now only files a request; the old instant-vacate code is disabled. |
| Two requests for one room assignment | Database unique key `uq_mo_open (application_id, open_key)` + row lock. |
| Two admins approve the same request | Row locks (room → application → request → tenant, same order as the rest of DormFlow); the second gets "already decided". |
| Admin approves stale numbers | Admin must send the refund they saw (`expected_refund`); if a bill/payment changed, approval is refused and the figures refresh. |
| Deposit spent twice | Tenant row is locked; after posting, the code re-checks that deposit held = refund, then = 0. Any mismatch **rolls everything back**. |
| Money rounding | DECIMAL in MySQL, whole cents in PHP. |
| Refund larger than the deposit | Impossible by construction (refund = held − deductions, floored at 0). |
| Payment still waiting for approval | Approval is blocked until it is approved/rejected. |
| Wrong role / wrong tenant | Tenants only touch their own requests; only Superadmin & Dorm Admin decide; System Admin read-only. |
| Forged requests | Method checks, CSRF token on every POST, strict validation of dates, amounts (≤ 2 decimals, positive, capped), text lengths, categories. |
| Waiving what must not be waived | Server only accepts waivers for waivable rules and requires a reason of ≥ 3 characters. |
| History lost | No deletes. Foreign keys use `SET NULL`, and names/codes are copied onto the request. |
| Tenant account removed while pending | Request can still be declined; approval refuses cleanly. |

## 6. API (all in `php/moveout.php`)

| Action | Method | Who | Purpose |
|---|---|---|---|
| `moveout_request` (also the old `apps_vacate`) | POST | tenant | file a request: `id`, `reason_code`, `reason_detail`, `move_out_date` |
| `moveout_estimate` | GET | tenant | non-binding estimate for a date |
| `moveout_my` | GET | tenant | own requests + house rules |
| `moveout_cancel` | POST | tenant | cancel while pending |
| `moveout_list` | GET | admins | filter by status/search, paged, with totals |
| `moveout_preview` | POST | Superadmin, Dorm Admin | recalculate the settlement (read-only) |
| `moveout_approve` | POST | Superadmin, Dorm Admin | settle, refund, vacate |
| `moveout_reject` | POST | Superadmin, Dorm Admin | decline with reason |
