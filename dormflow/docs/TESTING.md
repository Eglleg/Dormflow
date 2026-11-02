# Testing the Move-out Feature

## A. Automatic rule tests (no database)

```
php tests/moveout_rules_test.php
```
Checks the settlement arithmetic (priority order, waivers, shortfall, cents), the stay-length rule and the input validation. Exit code 0 = all passed.

## B. Manual walkthrough (about 10 minutes)

Prepare: a tenant with an approved room, a paid deposit (e.g. ₱6,000) and one unpaid bill. Use two browsers/tabs: tenant and Dorm Admin.

| # | Do this | Expect |
|---|---|---|
| 1 | Tenant: My room → **Request to leave**. Pick a reason, a date 10 days from now. | The estimate shows short-notice, early-termination (if stay < 3 months), cleaning, the unpaid bill, and an estimated refund. |
| 2 | Send the request. | Card shows **Waiting for approval**; the tenant still has the room; "Cancel my request" is available; Request-to-leave button is gone. |
| 3 | Admin: sidebar **Move-outs** shows a badge with 1. | Request is listed first, status *Waiting for approval*. |
| 4 | Admin: **Review & approve**. | Settlement table with the same rules. Approve button works only after the preview loaded. |
| 5 | Tick **Waive** on cleaning without a reason, press Approve. | Refused: "Give a reason for each charge you waive." |
| 6 | Add an inspection charge (Damage, ₱400, "Broken mirror"). | Deductions and refund update at once. |
| 7 | Leave the refund reason empty → Approve. | Refused (reason required). |
| 8 | Fill refund method + reason → Approve → confirm. | "Move-out approved". Room is free. Request shows the refund and deductions. |
| 9 | Admin: **Expenses & Refunds**. | `MO-xxxxx` deduction rows and one *Deposit refund* row, with the tenant. Totals include them. |
| 10 | Tenant: notification "Move-out Approved" with amounts; room card shows the breakdown. | ✔ |
| 11 | Tenant (another account): file a request, then admin **Decline** with a reason. | Tenant is notified with the reason and keeps the room. |
| 12 | Tenant: file a request, then **Cancel my request**. | Status *Cancelled*; admin is notified. |

## C. Abuse checks (the server must say no)

| Attempt | Expected |
|---|---|
| Tenant sends a second request while one is pending | 409 "already have a move-out request waiting". |
| Tenant sends a date in the past / more than 180 days ahead | 422 with a clear message. |
| Tenant calls `moveout_approve` | 403 Forbidden. |
| System Admin calls `moveout_approve` | 403 Forbidden (read-only). |
| Admin approves with a wrong `expected_refund` | 409 "The figures changed…", nothing saved. |
| Admin approves while the tenant has a pending payment | 409 "payments waiting for approval". |
| Two admins click Approve at the same moment | One succeeds, the other gets "already decided"; the ledger has one refund only. |
| Waive code `bill:5` | 400 "That charge cannot be waived." |
| Check-out date in the future | 422. |
| GET to a POST action | 405. |
| Old client posts `apps_vacate` | Treated as a request (needs `move_out_date`); the room is **not** vacated. |
