<?php
/**
 * ============================================================
 * DormFlow — Configuration Constants
 * ------------------------------------------------------------
 * Lahat ng hard-coded values na hindi dapat baguhin ng user
 * ay nasa file na ito.
 * ============================================================
 */

// ------------------------------------------------------------
// DATABASE CREDENTIALS
// ------------------------------------------------------------
define('DB_HOST', 'localhost');
// Tests set DORMFLOW_DB to a separate database; normal use is unchanged.
define('DB_NAME', getenv('DORMFLOW_DB') ?: 'dormflow_db');
define('DB_USER', 'root');
define('DB_PASS', '');

// ------------------------------------------------------------
// BUSINESS RULES
// ------------------------------------------------------------
define('SUPERADMIN_LIMIT', 3);
define('APPROVAL_VOID_DAYS', 2);
define('ELECTRIC_RATE', 12);
define('WATER_RATE', 35);
/** Seconds without a heartbeat before a user is shown offline (browsers slow timers in background tabs to ~1/min). */
define('ONLINE_THRESHOLD', 90);
define('SCHEMA_VERSION', 25);
define('DUE_SOON_DAYS', 10);
define('DUE_WARN_DAYS', 5);
define('AUTO_DEPOSIT_OVERDUE_DAYS', 10);

// ------------------------------------------------------------
// VALIDATION LIMITS
// ------------------------------------------------------------
define('MAX_BEDS_PER_ROOM', 8);
define('MIN_BEDS_PER_ROOM', 1);
define('MAX_ROOM_PRICE', 100000);
define('MAX_PAYMENT_AMOUNT', 1000000);
/** Room class types (the room "layout"). The key is stored in rooms.layout; the value is the label people see. */
define('ROOM_LAYOUTS', [
    'standard' => 'Standard',
    'wide'     => 'Wide',
    'bunk'     => 'Bunk',
    'solo'     => 'Solo',
    'cols-3'   => 'Cols (3 columns)',
    'studio'   => 'Studio',
]);

// ------------------------------------------------------------
// SECURITY — IP rate limiting (DoS protection)
// ------------------------------------------------------------
define('RATE_LIMIT_LOGIN_MAX', 30);
define('RATE_LIMIT_LOGIN_WINDOW', 60);
define('RATE_LIMIT_REGISTER_MAX', 5);
define('RATE_LIMIT_REGISTER_WINDOW', 300);

// ------------------------------------------------------------
// SECURITY — Password policy
// ------------------------------------------------------------
define('MIN_PASSWORD_LENGTH', 8);
define('MAX_PASSWORD_LENGTH', 100);

// ------------------------------------------------------------
// ACCOUNTS — administrator-created only (no public registration)
// ------------------------------------------------------------
/**
 * System ID format: <ROLE PREFIX>-<5 or more digits>, e.g. TENT-00001, REPAIR-00002, DORMADM-00003,
 * SYSTEMADM-00004, SUPERADMIN-00005. The prefixes are the ones DormFlow has always used, so every
 * existing account keeps working. The number comes from the database (never from the client).
 */
define('SYSTEM_ID_PATTERN', '/^(TENT|REPAIR|DORMADM|SYSTEMADM|SUPERADMIN)-[0-9]{5,9}$/');
/** Length of the one-time temporary password the server generates for a new account. */
define('TEMP_PASSWORD_LENGTH', 12);
/** Accounts listed per page in the Accounts panel. */
define('ACCOUNTS_PAGE_SIZE', 25);

// ------------------------------------------------------------
// LOGIN ATTEMPT TRACKING (PER-USER)
// ------------------------------------------------------------
/** Notify user + admins at this many failed attempts */
define('LOGIN_NOTIFY_AT', 5);
/** Disable account at this many failed attempts */
define('LOGIN_DISABLE_AT', 8);
/** How many hours to disable the account */
define('LOGIN_DISABLE_HOURS', 12);

// ------------------------------------------------------------
// FORGOT PASSWORD — PIN reset
// ------------------------------------------------------------
/** Number of digits in the reset PIN */
define('RESET_PIN_LENGTH', 6);
/** Minutes a freshly issued PIN stays valid */
define('RESET_PIN_TTL_MINUTES', 10);
/** Wrong PIN guesses allowed before the PIN is destroyed */
define('RESET_PIN_MAX_ATTEMPTS', 5);
/** Minutes allowed to type the new password after the PIN is verified */
define('RESET_VERIFIED_TTL_MINUTES', 10);
/** IP rate limit: PIN requests */
define('RATE_LIMIT_RESET_MAX', 5);
define('RATE_LIMIT_RESET_WINDOW', 300);

// ------------------------------------------------------------
// APPROVAL HISTORY / EXPIRATION
// ------------------------------------------------------------
/** The waiting period is 48 ELAPSED HOURS (not calendar days), judged by the MySQL clock. */
define('APPROVAL_EXPIRY_HOURS', APPROVAL_VOID_DAYS * 24);

// ------------------------------------------------------------
// MAINTENANCE SERVICE TARGETS (hours until a ticket counts as overdue)
// ------------------------------------------------------------
define('REPAIR_SLA_HIGH_HOURS', 24);
define('REPAIR_SLA_MEDIUM_HOURS', 72);
define('REPAIR_SLA_LOW_HOURS', 168);

// ------------------------------------------------------------
// ACCOUNT SUSPENSION (superadmin only)
// ------------------------------------------------------------
define('SUSPEND_REASON_MIN', 5);
define('SUSPEND_REASON_MAX', 255);

// Three-strikes rule: this many warnings and the account is suspended automatically.
define('WARNING_LIMIT', 3);
define('WARNING_REASON_MIN', 5);
define('WARNING_REASON_MAX', 255);

// Dorm rules shown at registration. Bump this number when the rules change materially;
// each account stores the version it agreed to.
define('RULES_VERSION', 1);

// ------------------------------------------------------------
// BILL CORRECTIONS (editing meter readings of an unpaid bill)
// ------------------------------------------------------------
/** The reason is shown to the tenant, so it must say something. */
define('BILL_EDIT_REASON_MIN', 5);
define('BILL_EDIT_REASON_MAX', 255);
/** Largest meter reading accepted (the column is DECIMAL(10,2)). */
define('BILL_MAX_READING', 1000000);

// ------------------------------------------------------------
// TENANT NOTES
// ------------------------------------------------------------
define('TENANT_NOTE_MIN', 3);
define('TENANT_NOTE_MAX', 2000);

// ------------------------------------------------------------
// REPORTS PANEL
// ------------------------------------------------------------
/** Refuse a single Excel export larger than this many rows (never silently truncated). */
define('REPORT_EXPORT_MAX_ROWS', 500000);
/** true = write a REPORT_EXPORT line to the audit log each time a report is exported. */
define('REPORT_AUDIT_EXPORTS', false);

// ------------------------------------------------------------
// MOVE-OUT & DEPOSIT SETTLEMENT (house rules, see php/moveout.php)
// ------------------------------------------------------------
/** Days of notice a tenant must give. Leaving sooner costs the daily rent for the missing days (max 1 month). */
define('MOVEOUT_NOTICE_DAYS', 30);
/** Minimum stay in full months. Leaving earlier costs MOVEOUT_EARLY_TERMINATION_MONTHS of rent. */
define('MOVEOUT_MIN_STAY_MONTHS', 3);
define('MOVEOUT_EARLY_TERMINATION_MONTHS', 1);
/** Flat check-out cleaning fee in pesos (set 0 to turn it off). An administrator can waive it with a reason. */
define('MOVEOUT_CLEANING_FEE', 500);
/** Furthest ahead (days) a tenant may schedule a move-out. */
define('MOVEOUT_MAX_FUTURE_DAYS', 180);
define('MOVEOUT_REJECT_REASON_MIN', 5);
define('MOVEOUT_MAX_MANUAL_LINES', 10);
