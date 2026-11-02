# ERD Addendum — Move-out & Settlement (schema v25)

Two entities were added to the DormFlow ERD (Crow's Foot notation). Existing entities are unchanged.

```mermaid
erDiagram
    USERS ||--o{ MOVE_OUT_REQUESTS : "files (tenant_id)"
    USERS |o--o{ MOVE_OUT_REQUESTS : "decides (decided_by)"
    APPLICATIONS ||--o{ MOVE_OUT_REQUESTS : "is ended by"
    MOVE_OUT_REQUESTS ||--o{ MOVE_OUT_CHARGES : "itemises"
    MOVE_OUT_CHARGES }o--o| FINANCE_ENTRIES : "posts to (ledger_entry_id)"
    MOVE_OUT_CHARGES }o--o| PAYMENTS : "deposit_used (payment_id)"
    MOVE_OUT_CHARGES }o--o| BILLS : "settles (bill_id)"

    MOVE_OUT_REQUESTS {
        int request_id PK
        int application_id FK
        int tenant_id FK
        varchar tenant_name
        varchar room_id
        varchar reason_code
        date notice_date
        date intended_move_out
        date actual_move_out
        decimal monthly_rate
        enum status "pending|approved|rejected|cancelled"
        tinyint open_key "1 while pending, else NULL"
        decimal deposit_held
        decimal total_deductions
        decimal refund_amount
        decimal balance_due
        varchar refund_method
        varchar refund_reason
        int decided_by FK
    }
    MOVE_OUT_CHARGES {
        int charge_id PK
        int request_id FK
        varchar code
        enum kind "auto|manual"
        decimal amount
        tinyint waived
        varchar waive_reason
        decimal applied_amount
        decimal uncovered_amount
        int ledger_entry_id
        int payment_id
    }
```

## Entity descriptions

**MOVE_OUT_REQUESTS** — A tenant's request to leave a room and, once decided, the final deposit settlement. A request is *pending* until a Dorm Admin or Superadmin approves or declines it; the tenant may cancel while pending. `open_key` is 1 while pending and NULL afterwards, so the unique key `(application_id, open_key)` allows only one open request per room assignment but any number of past ones. Tenant name/code and room are copied onto the row so the history survives account changes.

**MOVE_OUT_CHARGES** — The itemised settlement of one request: one row per charge (unpaid bill, short notice, early termination, cleaning, inspection findings) and one row for the refund. Waived rules are kept with their waiver reason. `applied_amount` is what the deposit actually paid; `uncovered_amount` is what it could not cover.

## Relationships

| Relationship | Cardinality | Explanation |
|---|---|---|
| USERS (tenant) → MOVE_OUT_REQUESTS | 1 : N | A tenant can file many requests over time (one open at a time). |
| USERS (admin) → MOVE_OUT_REQUESTS | 0..1 : N | The deciding administrator is stored on decided requests. |
| APPLICATIONS → MOVE_OUT_REQUESTS | 1 : N | A room assignment can have several requests (declined/cancelled ones, then the approved one). |
| MOVE_OUT_REQUESTS → MOVE_OUT_CHARGES | 1 : N | One request has many charge lines. |
| MOVE_OUT_CHARGES → FINANCE_ENTRIES | N : 0..1 | Deductions and the refund each create a ledger entry (reference `MO-xxxxx`). |
| MOVE_OUT_CHARGES → PAYMENTS | N : 0..1 | Bills settled from the deposit create a `deposit_used` payment. |
| MOVE_OUT_CHARGES → BILLS | N : 0..1 | A charge line may point at the bill it settled. |
