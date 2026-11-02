<?php
/**
 * ============================================================
 * DormFlow — Event-based inspections + maintenance workflow
 * ------------------------------------------------------------
 * Nothing in this file runs on a schedule. An inspection exists only
 * because a person created it for a real event (pre-occupancy,
 * tenant request, follow-up, or a documented other reason).
 *
 * Ticket workflow (repairs.status), kept simple:
 *   PENDING -> IN PROGRESS -> RESOLVED   (or CANCELLED from PENDING / IN PROGRESS)
 * The assigned repairman (or any repairman, if the ticket is not assigned yet) and any
 * administrator can start and resolve a ticket. Tickets that still carry an older status
 * from a previous version can be moved to IN PROGRESS / RESOLVED / CANCELLED.
 * ============================================================
 */

function enh_maintenance_post_only(): array {
    return ['inspection_item_save', 'inspections_create', 'inspections_complete', 'inspections_cancel', 'inspections_correct',
            'rooms_release_hold', 'repairs_transition', 'repairs_rate'];
}

function enh_maintenance_routes(): array {
    $staff = ['superadmin', 'system_admin', 'dorm_admin', 'repairman'];
    return [
        'inspection_items_list' => fn() => enh_items_list(require_role($staff)),
        'inspection_item_save'  => fn() => enh_item_save(require_role(['superadmin', 'system_admin'])),
        'inspections_create'    => fn() => enh_insp_create(require_role($staff)),
        'inspections_complete'  => fn() => enh_insp_complete(require_role($staff)),
        'inspections_cancel'    => fn() => enh_insp_cancel(require_role($staff)),
        'inspections_correct'   => fn() => enh_insp_correct(require_role(enh_admin_roles())),
        'inspections_list'      => fn() => enh_insp_list(require_role($staff)),
        'inspections_get'       => fn() => enh_insp_get(require_role($staff)),
        'rooms_release_hold'    => fn() => enh_release_hold(require_role(['superadmin', 'system_admin'])),
        'room_history'          => fn() => enh_room_history(require_role($staff)),
        'maintenance_dashboard' => fn() => enh_dashboard(require_role($staff)),
        // Replaces the old handlers (same URLs, same parameters, stricter workflow + history).
        'repairs_create'        => fn() => enh_repair_create(require_user()),
        'repairs_update_status' => fn() => enh_repair_status(require_role($staff)),
        'repairs_transition'    => fn() => enh_repair_status(require_user()),
        'repairs_assign'        => fn() => enh_repair_assign(require_role(enh_admin_roles())),
        'repairs_history'       => fn() => enh_repair_history(require_user()),
        'repairs_rate'          => fn() => enh_repair_rate(require_user()),
        'repairman_ratings'     => fn() => enh_repairman_ratings(require_role($staff)),
    ];
}

function mh_log(PDO $pdo, string $entity, $entityId, ?string $room, string $action, ?string $from, ?string $to,
                ?int $actor, $details = null, ?string $key = null): void {
    if (is_array($details)) $details = json_encode($details, JSON_UNESCAPED_UNICODE);
    $pdo->prepare('INSERT IGNORE INTO maintenance_history
        (entity, entity_id, room_id, action, from_status, to_status, actor_id, details, event_key) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$entity, (string)$entityId, $room, $action, $from, $to, $actor, $details, $key]);
}

function mh_timeline(string $entity, $id): array {
    $s = db()->prepare('SELECT h.history_id, h.action, h.from_status, h.to_status, h.actor_id, u.full_name AS actor_name,
                               h.details, h.created_at
                        FROM maintenance_history h LEFT JOIN users u ON u.user_id = h.actor_id
                        WHERE h.entity = ? AND h.entity_id = ? ORDER BY h.history_id ASC');
    $s->execute([$entity, (string)$id]);
    return $s->fetchAll();
}

function enh_is_admin(array $me): bool { return in_array($me['role'], enh_admin_roles(), true); }

function enh_sla_sql(string $col = 'r.urgency'): string {
    return "(CASE $col WHEN 'High' THEN " . (int)REPAIR_SLA_HIGH_HOURS . " WHEN 'Medium' THEN " . (int)REPAIR_SLA_MEDIUM_HOURS
         . " ELSE " . (int)REPAIR_SLA_LOW_HOURS . " END)";
}

/* ============================================================
 * CHECKLIST ITEMS (configurable)
 * ============================================================ */

function enh_items_list(array $me): void {
    $all = enh_is_admin($me) && (string)p('include_inactive', '') === '1';
    $s = db()->query('SELECT item_code, label, is_critical, is_active, sort_order FROM inspection_checklist_items'
        . ($all ? '' : ' WHERE is_active = 1') . ' ORDER BY sort_order, item_code');
    ok(['items' => $s->fetchAll()]);
}

function enh_item_save(array $me): void {
    $code = strtolower(trim((string)p('item_code', '')));
    if (!preg_match('/^[a-z][a-z0-9_]{1,39}$/', $code)) throw enh_err('Item code must be 2-40 lowercase letters, digits or underscores.', 422);
    $label = trim((string)p('label', ''));
    if (mb_strlen($label) < 3 || mb_strlen($label) > 120) throw enh_err('Label must be 3-120 characters.', 422);
    $crit = p('is_critical') ? 1 : 0; $active = p('is_active', 1) ? 1 : 0; $sort = (int)p('sort_order', 100);
    db()->prepare('INSERT INTO inspection_checklist_items (item_code, label, is_critical, is_active, sort_order) VALUES (?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE label = VALUES(label), is_critical = VALUES(is_critical), is_active = VALUES(is_active), sort_order = VALUES(sort_order)')
        ->execute([$code, $label, $crit, $active, $sort]);
    log_audit($me['user_id'], 'INSPECT_ITEM', "Checklist item $code saved");
    ok(['message' => 'Checklist item saved']);
}

/* ============================================================
 * INSPECTIONS
 * ============================================================ */

const ENH_INSP_TYPES = ['pre_occupancy', 'maintenance_request', 'follow_up', 'other'];
const ENH_RESULTS = ['pass', 'needs_attention', 'not_applicable'];

function insp_load(int $id, bool $lock = false): array {
    $s = db()->prepare('SELECT * FROM room_inspections WHERE inspection_id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$id]);
    $r = $s->fetch();
    if (!$r) throw enh_err('Inspection not found.', 404);
    return $r;
}

/** Repairmen only touch inspections they started. Admins touch all. */
function insp_check_access(array $me, array $i): void {
    if (!enh_is_admin($me) && (int)$i['inspector_id'] !== (int)$me['user_id']) throw enh_err('Forbidden', 403);
}

function insp_outcome(array $rows): string {
    $outcome = 'passed';
    foreach ($rows as $r) {
        if ($r['result'] !== 'needs_attention') continue;
        if ((int)$r['is_critical'] === 1) return 'critical_issue';
        $outcome = 'minor_issues';
    }
    return $outcome;
}

function insp_set_hold(PDO $pdo, string $room, int $inspectionId, int $actor): bool {
    $s = $pdo->prepare('SELECT inspection_hold FROM rooms WHERE room_id = ? FOR UPDATE'); $s->execute([$room]);
    $r = $s->fetch();
    if (!$r || (int)$r['inspection_hold'] === 1) return false;
    $pdo->prepare('UPDATE rooms SET inspection_hold = 1, hold_reason = ?, hold_set_at = NOW() WHERE room_id = ?')
        ->execute(["Critical finding in inspection #$inspectionId", $room]);
    mh_log($pdo, 'room', $room, $room, 'hold_set', null, 'on_hold', $actor, ['inspection_id' => $inspectionId], 'hold:' . $inspectionId);
    return true;
}

function enh_insp_create(array $me): void {
    $room = trim((string)p('room_id', '')); $type = (string)p('inspection_type', '');
    if (!in_array($type, ENH_INSP_TYPES, true)) throw enh_err('Invalid inspection type.', 422);
    $repairId = (int)p('repair_id', 0) ?: null;
    $reason = trim((string)p('reason', ''));
    if ($type === 'other' && mb_strlen($reason) < 3) throw enh_err('A documented reason is required for this inspection type.', 422);
    if (mb_strlen($reason) > 255) throw enh_err('Reason is too long (max 255 characters).', 422);
    if (in_array($type, ['maintenance_request', 'follow_up'], true) && !$repairId) throw enh_err('A repair ticket is required for this inspection type.', 422);
    if ($type === 'pre_occupancy' && !enh_is_admin($me)) throw enh_err('Only administrators can start pre-occupancy inspections.', 403);

    $res = enh_tx(function (PDO $pdo) use ($me, $room, $type, $repairId, $reason) {
        $s = $pdo->prepare('SELECT room_id FROM rooms WHERE room_id = ? FOR UPDATE'); $s->execute([$room]);
        if (!$s->fetch()) throw enh_err('Room not found.', 404);
        if ($repairId) {
            $t = $pdo->prepare('SELECT room_id, assigned_to FROM repairs WHERE ticket_id = ?'); $t->execute([$repairId]);
            $tk = $t->fetch();
            if (!$tk || $tk['room_id'] !== $room) throw enh_err('Repair ticket does not belong to this room.', 422);
            if (!enh_is_admin($me) && (int)$tk['assigned_to'] !== (int)$me['user_id']) throw enh_err('You can only inspect rooms for tickets assigned to you.', 403);
        } elseif (!enh_is_admin($me)) {
            throw enh_err('Forbidden', 403);
        }
        // One open inspection per room + type + ticket: repeated clicks/requests return the same record.
        $d = $pdo->prepare('SELECT inspection_id FROM room_inspections
                            WHERE room_id = ? AND inspection_type = ? AND status = "in_progress" AND (repair_id <=> ?) LIMIT 1');
        $d->execute([$room, $type, $repairId]);
        if ($row = $d->fetch()) return ['id' => (int)$row['inspection_id'], 'existing' => true];
        $pdo->prepare('INSERT INTO room_inspections (room_id, inspection_type, repair_id, reason, inspector_id) VALUES (?,?,?,?,?)')
            ->execute([$room, $type, $repairId, $reason ?: null, $me['user_id']]);
        $id = (int)$pdo->lastInsertId();
        mh_log($pdo, 'inspection', $id, $room, 'started', null, 'in_progress', (int)$me['user_id'],
            ['type' => $type, 'repair_id' => $repairId, 'reason' => $reason ?: null], 'started');
        if ($repairId) mh_log($pdo, 'repair', $repairId, $room, 'inspection_started', null, null, (int)$me['user_id'], ['inspection_id' => $id]);
        return ['id' => $id, 'existing' => false];
    });
    if (!$res['existing']) log_audit($me['user_id'], 'INSPECT', "Started $type inspection #{$res['id']} for room $room");
    ok(['message' => $res['existing'] ? 'An inspection is already in progress for this room' : 'Inspection started',
        'id' => $res['id'], 'existing' => $res['existing']]);
}

function insp_parse_results($raw): array {
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) throw enh_err('Checklist results are required.', 422);
    $out = [];
    foreach ($raw as $row) {
        if (!is_array($row)) throw enh_err('Invalid checklist results.', 422);
        $code = (string)($row['item_code'] ?? ''); $res = (string)($row['result'] ?? '');
        $cmt = trim((string)($row['comment'] ?? ''));
        if (!in_array($res, ENH_RESULTS, true)) throw enh_err("Invalid result for item '$code'.", 422);
        if ($res === 'needs_attention' && mb_strlen($cmt) < 3) throw enh_err("Add a comment for '$code' (needs attention).", 422);
        if (mb_strlen($cmt) > 500) throw enh_err("Comment for '$code' is too long (max 500).", 422);
        if (isset($out[$code])) throw enh_err("Item '$code' appears twice.", 422);
        $out[$code] = ['result' => $res, 'comment' => $cmt === '' ? null : $cmt];
    }
    return $out;
}

function enh_insp_complete(array $me): void {
    $id = (int)p('id'); $results = insp_parse_results(p('results'));
    $findings = trim((string)p('findings', ''));
    if (mb_strlen($findings) > 2000) throw enh_err('Findings are too long (max 2000 characters).', 422);

    $out = enh_tx(function (PDO $pdo) use ($me, $id, $results, $findings) {
        $i = insp_load($id, true); insp_check_access($me, $i);
        if ($i['status'] !== 'in_progress') throw enh_err('This inspection is already ' . $i['status'] . '.', 409);

        $items = $pdo->query('SELECT item_code, label, is_critical FROM inspection_checklist_items WHERE is_active = 1')->fetchAll();
        $missing = [];
        foreach ($items as $it) if (!isset($results[$it['item_code']])) $missing[] = $it['item_code'];
        if ($missing) throw enh_err('Missing checklist results: ' . implode(', ', $missing), 422);
        $known = array_column($items, null, 'item_code');
        foreach (array_keys($results) as $c) if (!isset($known[$c])) throw enh_err("Unknown checklist item '$c'.", 422);

        $rows = [];
        $ins = $pdo->prepare('INSERT INTO inspection_results (inspection_id, item_code, item_label, is_critical, result, comment) VALUES (?,?,?,?,?,?)');
        foreach ($results as $code => $r) {
            $ins->execute([$id, $code, $known[$code]['label'], $known[$code]['is_critical'], $r['result'], $r['comment']]);
            $rows[] = ['result' => $r['result'], 'is_critical' => $known[$code]['is_critical']];
        }
        $outcome = insp_outcome($rows);
        $pdo->prepare('UPDATE room_inspections SET status = "completed", outcome = ?, findings = ?, completed_at = NOW() WHERE inspection_id = ?')
            ->execute([$outcome, $findings === '' ? null : $findings, $id]);
        mh_log($pdo, 'inspection', $id, $i['room_id'], 'completed', 'in_progress', 'completed', (int)$me['user_id'],
            ['outcome' => $outcome, 'findings' => $findings ?: null], 'completed');
        if ($i['repair_id']) mh_log($pdo, 'repair', $i['repair_id'], $i['room_id'], 'inspection_completed', null, null, (int)$me['user_id'],
            ['inspection_id' => $id, 'outcome' => $outcome, 'type' => $i['inspection_type']]);
        $held = $outcome === 'critical_issue' ? insp_set_hold($pdo, $i['room_id'], $id, (int)$me['user_id']) : false;
        return ['outcome' => $outcome, 'room' => $i['room_id'], 'held' => $held];
    });
    log_audit($me['user_id'], 'INSPECT', "Completed inspection #$id ({$out['outcome']})");
    if ($out['outcome'] === 'critical_issue') {
        notify_roles(['superadmin', 'system_admin', 'dorm_admin'], 'system', 'Room Flagged: Critical Inspection Finding',
            "Room {$out['room']} is on hold after inspection #$id. It cannot be assigned until the issue is resolved and released.", 'maintenance');
    }
    ok(['message' => 'Inspection completed', 'outcome' => $out['outcome'], 'room_on_hold' => $out['outcome'] === 'critical_issue']);
}

function enh_insp_cancel(array $me): void {
    $id = (int)p('id'); $reason = enh_reason(true);
    enh_tx(function (PDO $pdo) use ($me, $id, $reason) {
        $i = insp_load($id, true); insp_check_access($me, $i);
        if ($i['status'] !== 'in_progress') throw enh_err('Only in-progress inspections can be cancelled.', 409);
        $pdo->prepare('UPDATE room_inspections SET status = "cancelled", completed_at = NOW() WHERE inspection_id = ?')->execute([$id]);
        mh_log($pdo, 'inspection', $id, $i['room_id'], 'cancelled', 'in_progress', 'cancelled', (int)$me['user_id'], ['reason' => $reason], 'cancelled');
    });
    log_audit($me['user_id'], 'INSPECT', "Cancelled inspection #$id: $reason");
    ok(['message' => 'Inspection cancelled']);
}

/** Corrections never overwrite silently: the full "before" state is stored in history. */
function enh_insp_correct(array $me): void {
    $id = (int)p('id'); $reason = enh_reason(true);
    $newRes = p('results') !== null ? insp_parse_results(p('results')) : [];
    $newFind = p('findings') !== null ? trim((string)p('findings')) : null;
    if ($newFind !== null && mb_strlen($newFind) > 2000) throw enh_err('Findings are too long (max 2000 characters).', 422);
    if (!$newRes && $newFind === null) throw enh_err('Nothing to correct.', 422);

    $out = enh_tx(function (PDO $pdo) use ($me, $id, $reason, $newRes, $newFind) {
        $i = insp_load($id, true);
        if ($i['status'] !== 'completed') throw enh_err('Only completed inspections can be corrected.', 409);
        $cur = $pdo->prepare('SELECT item_code, result, comment, is_critical FROM inspection_results WHERE inspection_id = ?');
        $cur->execute([$id]); $before = $cur->fetchAll();
        $beforeState = ['outcome' => $i['outcome'], 'findings' => $i['findings'], 'results' => $before];
        $known = array_column($before, null, 'item_code');
        foreach ($newRes as $code => $r) {
            if (!isset($known[$code])) throw enh_err("Item '$code' is not part of this inspection.", 422);
            $pdo->prepare('UPDATE inspection_results SET result = ?, comment = ? WHERE inspection_id = ? AND item_code = ?')
                ->execute([$r['result'], $r['comment'], $id, $code]);
        }
        $cur->execute([$id]); $after = $cur->fetchAll();
        $outcome = insp_outcome($after);
        $findings = $newFind !== null ? ($newFind === '' ? null : $newFind) : $i['findings'];
        $pdo->prepare('UPDATE room_inspections SET outcome = ?, findings = ? WHERE inspection_id = ?')->execute([$outcome, $findings, $id]);
        mh_log($pdo, 'inspection', $id, $i['room_id'], 'corrected', $i['outcome'], $outcome, (int)$me['user_id'],
            ['reason' => $reason, 'before' => $beforeState, 'after' => ['outcome' => $outcome, 'findings' => $findings, 'results' => $after]]);
        // A correction can raise a hold, but it can never release one.
        if ($outcome === 'critical_issue') insp_set_hold($pdo, $i['room_id'], $id, (int)$me['user_id']);
        return $outcome;
    });
    log_audit($me['user_id'], 'INSPECT', "Corrected inspection #$id: $reason");
    ok(['message' => 'Inspection corrected (original findings kept in history)', 'outcome' => $out]);
}

function enh_release_hold(array $me): void {
    $room = trim((string)p('room_id', '')); $reason = enh_reason(true);
    enh_tx(function (PDO $pdo) use ($me, $room, $reason) {
        $s = $pdo->prepare('SELECT inspection_hold, hold_set_at FROM rooms WHERE room_id = ? FOR UPDATE'); $s->execute([$room]);
        $r = $s->fetch();
        if (!$r) throw enh_err('Room not found.', 404);
        if ((int)$r['inspection_hold'] !== 1) throw enh_err('This room is not on hold.', 409);
        $i = $pdo->prepare('SELECT inspection_id, outcome FROM room_inspections
                            WHERE room_id = ? AND status = "completed" AND completed_at >= ?
                            ORDER BY completed_at DESC, inspection_id DESC LIMIT 1');
        $i->execute([$room, $r['hold_set_at']]);
        $last = $i->fetch();
        if (!$last || $last['outcome'] === 'critical_issue') {
            throw enh_err('Complete a new inspection with no critical finding before releasing the hold.', 409);
        }
        $pdo->prepare('UPDATE rooms SET inspection_hold = 0, hold_reason = NULL, hold_set_at = NULL WHERE room_id = ?')->execute([$room]);
        mh_log($pdo, 'room', $room, $room, 'hold_released', 'on_hold', 'ready', (int)$me['user_id'],
            ['reason' => $reason, 'clearing_inspection_id' => (int)$last['inspection_id']]);
    });
    log_audit($me['user_id'], 'HOLD_RELEASE', "Room $room released: $reason");
    ok(['message' => 'Hold released. The room can be assigned again.']);
}

function enh_insp_list(array $me): void {
    [$page, $per, $off] = enh_paging();
    $where = ['1=1']; $args = [];
    if (!enh_is_admin($me)) { $where[] = 'i.inspector_id = ?'; $args[] = $me['user_id']; }
    foreach (['room_id' => 'i.room_id', 'inspection_type' => 'i.inspection_type', 'status' => 'i.status', 'outcome' => 'i.outcome'] as $k => $col) {
        $vals = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', (string)p($k, ''))), 'strlen'))), 0, 20);
        if ($vals) { $where[] = "$col IN (" . implode(',', array_fill(0, count($vals), '?')) . ")"; array_push($args, ...$vals); }
    }
    $insp = (int)p('inspector_id', 0); if ($insp) { $where[] = 'i.inspector_id = ?'; $args[] = $insp; }
    $d = enh_date(p('from')); if ($d) { $where[] = 'DATE(i.started_at) >= ?'; $args[] = $d; }
    $d = enh_date(p('to'));   if ($d) { $where[] = 'DATE(i.started_at) <= ?'; $args[] = $d; }
    $w = implode(' AND ', $where);
    $t = db()->prepare("SELECT COUNT(*) n FROM room_inspections i WHERE $w"); $t->execute($args);
    $total = (int)$t->fetch()['n'];
    $s = db()->prepare("SELECT i.*, u.full_name AS inspector_name FROM room_inspections i
                        LEFT JOIN users u ON u.user_id = i.inspector_id WHERE $w
                        ORDER BY i.started_at DESC, i.inspection_id DESC LIMIT $per OFFSET $off");
    $s->execute($args);
    ok(['items' => $s->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => max(1, (int)ceil($total / $per))]);
}

function enh_insp_get(array $me): void {
    $i = insp_load((int)p('id')); insp_check_access($me, $i);
    $r = db()->prepare('SELECT item_code, item_label, is_critical, result, comment FROM inspection_results WHERE inspection_id = ? ORDER BY result_id');
    $r->execute([$i['inspection_id']]);
    $i['inspector_name'] = enh_user_name((int)$i['inspector_id']);
    ok(['inspection' => $i, 'results' => $r->fetchAll(), 'history' => mh_timeline('inspection', $i['inspection_id'])]);
}

function enh_room_history(array $me): void {
    $room = trim((string)p('room_id', ''));
    $s = db()->prepare('SELECT room_id, room_type, building, status, inspection_hold, hold_reason, hold_set_at FROM rooms WHERE room_id = ?');
    $s->execute([$room]); $r = $s->fetch();
    if (!$r) throw enh_err('Room not found.', 404);

    if (!enh_is_admin($me)) { // repairmen: only rooms they are assigned to
        $a = db()->prepare('SELECT 1 FROM repairs WHERE room_id = ? AND assigned_to = ? LIMIT 1');
        $a->execute([$room, $me['user_id']]);
        if (!$a->fetch()) throw enh_err('Forbidden', 403);
    }
    $li = db()->prepare('SELECT inspection_id, completed_at, outcome FROM room_inspections WHERE room_id = ? AND status = "completed" ORDER BY completed_at DESC, inspection_id DESC LIMIT 1');
    $li->execute([$room]); $last = $li->fetch();
    $r['last_inspected_at'] = $last['completed_at'] ?? null;     // real inspections only
    $r['last_inspection_outcome'] = $last['outcome'] ?? null;
    $r['inspected_today'] = $last ? (substr($last['completed_at'], 0, 10) === db()->query('SELECT CURDATE() d')->fetch()['d']) : false;

    $in = db()->prepare('SELECT i.inspection_id, i.inspection_type, i.status, i.outcome, i.started_at, i.completed_at, u.full_name AS inspector_name
                         FROM room_inspections i LEFT JOIN users u ON u.user_id = i.inspector_id WHERE i.room_id = ? ORDER BY i.started_at DESC LIMIT 100');
    $in->execute([$room]);
    $rp = db()->prepare('SELECT ticket_id, category, urgency, status, created_at, resolved_at FROM repairs WHERE room_id = ? ORDER BY created_at DESC LIMIT 100');
    $rp->execute([$room]);
    $ev = db()->prepare('SELECT h.entity, h.entity_id, h.action, h.from_status, h.to_status, u.full_name AS actor_name, h.details, h.created_at
                         FROM maintenance_history h LEFT JOIN users u ON u.user_id = h.actor_id
                         WHERE h.room_id = ? ORDER BY h.history_id DESC LIMIT 200');
    $ev->execute([$room]);
    ok(['room' => $r, 'inspections' => $in->fetchAll(), 'repairs' => $rp->fetchAll(), 'events' => $ev->fetchAll()]);
}

/* ============================================================
 * REPAIR TICKETS
 * ============================================================ */

function repair_transitions(): array {
    $open = ['IN PROGRESS', 'RESOLVED', 'CANCELLED'];
    return [
        'PENDING'     => $open,
        'IN PROGRESS' => ['RESOLVED', 'CANCELLED'],
        'RESOLVED'    => [],
        'CANCELLED'   => [],
    ];
}

function enh_repair_create(array $me): void {
    $room = trim((string)p('room', '')); $desc = trim((string)p('description', ''));
    $cat = trim((string)p('category', 'Other')); $urg = (string)p('urgency', 'Medium');
    if (!$room || !$desc) throw enh_err('Missing fields');
    if (mb_strlen($desc) > 1000) throw enh_err('Description too long (max 1000 chars)');
    if (mb_strlen($cat) < 1 || mb_strlen($cat) > 40) $cat = 'Other';
    if (!in_array($urg, ['Low', 'Medium', 'High'], true)) $urg = 'Medium';

    $res = enh_tx(function (PDO $pdo) use ($me, $room, $desc, $cat, $urg) {
        $s = $pdo->prepare('SELECT 1 FROM rooms WHERE room_id = ?'); $s->execute([$room]);
        if (!$s->fetch()) throw enh_err('Room not found');
        // Double-click guard: same reporter, room and text within 30 seconds returns the same ticket.
        $d = $pdo->prepare('SELECT ticket_id FROM repairs WHERE reported_by = ? AND room_id = ? AND description = ? AND created_at > (NOW() - INTERVAL 30 SECOND) LIMIT 1');
        $d->execute([$me['user_id'], $room, $desc]);
        if ($row = $d->fetch()) return ['id' => (int)$row['ticket_id'], 'dup' => true, 'assignee' => null];

        $pdo->prepare('INSERT INTO repairs (room_id, description, category, urgency, parts_replaced, status, reported_by)
                       VALUES (?, ?, ?, ?, "None", "PENDING", ?)')->execute([$room, $desc, $cat, $urg, $me['user_id']]);
        $id = (int)$pdo->lastInsertId();
        mh_log($pdo, 'repair', $id, $room, 'submitted', null, 'PENDING', (int)$me['user_id'],
            ['category' => $cat, 'urgency' => $urg, 'description' => $desc], 'submitted');

        $assignee = null;
        // Prefer a repairman whose specialty matches the ticket category, then the lightest workload.
        $q = $pdo->prepare('SELECT u.user_id FROM users u WHERE u.status = "approved" AND u.role = "repairman"
                            AND (SELECT COUNT(*) FROM repairs r WHERE r.assigned_to = u.user_id AND r.status NOT IN ("RESOLVED","CANCELLED")) < 5
                          ORDER BY (u.specialty <=> ?) DESC,
                                   (SELECT COUNT(*) FROM repairs r WHERE r.assigned_to = u.user_id AND r.status NOT IN ("RESOLVED","CANCELLED")) ASC LIMIT 1');
        $q->execute([specialty_for_category($cat)]);
        if ($rm = $q->fetch()) {
            $pdo->prepare('UPDATE repairs SET assigned_to = ? WHERE ticket_id = ?')->execute([$rm['user_id'], $id]);
            mh_log($pdo, 'repair', $id, $room, 'assigned', null, null, null, ['assigned_to' => (int)$rm['user_id'], 'auto' => true]);
            $assignee = (int)$rm['user_id'];
        }
        return ['id' => $id, 'dup' => false, 'assignee' => $assignee];
    });
    if (!$res['dup']) {
        $id = $res['id'];
        if ($res['assignee']) push_notification($res['assignee'], 'system', 'New Ticket Auto-Assigned', "Ticket $id — Room $room ($urg)", 'maintenance');
        notify_roles(['superadmin', 'system_admin', 'dorm_admin'], 'system', 'New Repair Ticket', "Ticket $id — Room $room ($urg)", 'maintenance');
        log_audit($me['user_id'], 'REPAIR', "New $urg ticket #$id");
    }
    ok(['message' => 'Repair ticket submitted', 'id' => $res['id']]);
}

function enh_repair_status(array $me): void {
    $id = (int)p('id'); $to = (string)p('status', p('to_status', ''));
    $comment = trim((string)p('comment', '')); $work = trim((string)p('work_performed', ''));
    $T = repair_transitions();
    if (!isset($T[$to]) && $to !== 'PENDING') throw enh_err('Invalid status');
    if (mb_strlen($comment) > 500 || mb_strlen($work) > 2000) throw enh_err('Comment or work description is too long.', 422);

    // Self-heal: make sure the columns used by RESOLVED exist (safe to repeat, runs outside the transaction).
    enh_add_col('repairs', 'work_performed', 'TEXT DEFAULT NULL');
    enh_add_col('repairs', 'resolved_at', 'DATETIME DEFAULT NULL');

    $out = enh_tx(function (PDO $pdo) use ($me, $id, $to, $comment, $work, $T) {
        $s = $pdo->prepare('SELECT * FROM repairs WHERE ticket_id = ? FOR UPDATE'); $s->execute([$id]);
        $t = $s->fetch();
        if (!$t) throw enh_err('Ticket not found', 404);
        $admin = enh_is_admin($me);
        $assignee = (int)$t['assigned_to'] === (int)$me['user_id'];
        $reporter = (int)$t['reported_by'] === (int)$me['user_id'];
        $free = $me['role'] === 'repairman' && !$t['assigned_to']; // any repairman may take an unassigned ticket
        if (!$admin && !$assignee && !$reporter && !$free) throw enh_err('You can only update tickets assigned to you', 403);

        $from = $t['status'];
        if ($from === $to) return ['changed' => false, 'room' => $t['room_id'], 'reporter' => $t['reported_by'], 'from' => $from];
        if (!in_array($to, $T[$from] ?? [], true)) {
            throw enh_err("A ticket cannot move from $from to $to. Allowed next: " . (implode(', ', $T[$from] ?? []) ?: 'none (final)') . '.', 409);
        }

        // Who may perform which step.
        $canWork = $admin || ($me['role'] === 'repairman' && ($assignee || $reporter || $free));
        if (in_array($to, ['IN PROGRESS', 'RESOLVED'], true) && !$canWork) {
            throw enh_err('Only the assigned repairman or an administrator can do this.', 403);
        }
        if ($to === 'CANCELLED' && !$admin && !($reporter && in_array($from, ['PENDING'], true))) {
            throw enh_err('You cannot cancel this ticket.', 403);
        }

        $set = ['status = ?']; $args = [$to];
        if (in_array($to, ['IN PROGRESS', 'RESOLVED'], true) && !$t['assigned_to'] && $me['role'] === 'repairman') {
            $set[] = 'assigned_to = ?'; $args[] = $me['user_id']; // taking an unassigned ticket assigns it to you
        }
        if ($to === 'RESOLVED') {
            // Only touch optional columns that really exist in this database.
            $cols = array_column($pdo->query('SHOW COLUMNS FROM repairs')->fetchAll(), 'Field');
            if (in_array('resolved_at', $cols, true)) $set[] = 'resolved_at = NOW()';
            if ($work !== '' && in_array('work_performed', $cols, true)) { $set[] = 'work_performed = ?'; $args[] = $work; }
        }
        $args[] = $id; $args[] = $from;
        $upd = $pdo->prepare('UPDATE repairs SET ' . implode(', ', $set) . ' WHERE ticket_id = ? AND status = ?');
        $upd->execute($args);
        if ($upd->rowCount() !== 1) throw enh_err('The ticket changed while you were editing it. Refresh and try again.', 409);

        try {
            mh_log($pdo, 'repair', $id, $t['room_id'], 'status_change', $from, $to, (int)$me['user_id'],
                ['comment' => $comment ?: null, 'work_performed' => ($to === 'RESOLVED' ? ($work ?: null) : null)]);
        } catch (Throwable $e) { error_log('DormFlow repair history log failed: ' . $e->getMessage()); }
        $newAssignee = (int)($t['assigned_to'] ?: (($me['role'] === 'repairman' && in_array($to, ['IN PROGRESS', 'RESOLVED'], true)) ? $me['user_id'] : 0));
        return ['changed' => true, 'room' => $t['room_id'], 'reporter' => $t['reported_by'], 'from' => $from, 'assignee' => $newAssignee];
    });

    if ($out['changed']) {
        log_audit($me['user_id'], 'REPAIR', "Ticket $id {$out['from']} → $to");
        if ($out['reporter'] && (int)$out['reporter'] !== (int)$me['user_id'] && in_array($to, ['RESOLVED', 'IN PROGRESS', 'CANCELLED'], true)) {
            push_notification((int)$out['reporter'], 'system', 'Repair Ticket Update', "Ticket #$id (Room {$out['room']}) is now $to." . ($to === 'RESOLVED' && !empty($out['assignee']) ? ' Please rate the repairman.' : ''), 'maintenance');
        }
    }
    ok(['message' => $out['changed'] ? 'Status updated' : 'Status unchanged', 'changed' => $out['changed']]);
}

function enh_repair_assign(array $me): void {
    $id = (int)p('id'); $to = (int)p('assigned_to');
    if (!$id) throw enh_err('Ticket ID required');
    $u = null;
    if ($to) {
        $s = db()->prepare('SELECT role, full_name, user_code FROM users WHERE user_id = ? AND status = "approved"'); $s->execute([$to]);
        $u = $s->fetch();
        if (!$u) throw enh_err('User not found');
        if ($u['role'] !== 'repairman') throw enh_err('Tickets can only be assigned to a repairman', 422);
    }
    $t = enh_tx(function (PDO $pdo) use ($me, $id, $to) {
        $s = $pdo->prepare('SELECT * FROM repairs WHERE ticket_id = ? FOR UPDATE'); $s->execute([$id]);
        $t = $s->fetch();
        if (!$t) throw enh_err('Ticket not found', 404);
        if (in_array($t['status'], ['RESOLVED', 'CANCELLED'], true)) throw enh_err('Closed tickets cannot be reassigned.', 409);
        $prev = $t['assigned_to'] ? (int)$t['assigned_to'] : null; $new = $to ?: null;
        if ($prev === $new) return $t + ['changed' => false];
        $pdo->prepare('UPDATE repairs SET assigned_to = ? WHERE ticket_id = ?')->execute([$new, $id]);
        mh_log($pdo, 'repair', $id, $t['room_id'], $new === null ? 'unassigned' : ($prev === null ? 'assigned' : 'reassigned'),
            null, null, (int)$me['user_id'], ['from_user' => $prev, 'to_user' => $new]);
        return $t + ['changed' => true];
    });
    if ($t['changed']) {
        if ($to) {
            log_audit($me['user_id'], 'REPAIR', "Assigned $id to {$u['full_name']} ({$u['user_code']})");
            push_notification($to, 'system', 'New Ticket Assigned', "Ticket $id — Room {$t['room_id']} ({$t['urgency']}) assigned to you by {$me['full_name']}", 'maintenance');
        } else {
            log_audit($me['user_id'], 'REPAIR', "Unassigned $id");
        }
    }
    if ($to) ok(['message' => 'Ticket assigned', 'assigned_to_name' => $u['full_name'], 'assigned_to_code' => $u['user_code']]);
    ok(['message' => 'Ticket unassigned']);
}

function enh_repair_history(array $me): void {
    $id = (int)p('id');
    $s = db()->prepare('SELECT t.*, ua.full_name AS assigned_to_name, ur.full_name AS reporter_name FROM repairs t
                        LEFT JOIN users ua ON ua.user_id = t.assigned_to LEFT JOIN users ur ON ur.user_id = t.reported_by WHERE t.ticket_id = ?');
    $s->execute([$id]); $t = $s->fetch();
    if (!$t) throw enh_err('Ticket not found', 404);
    if (!enh_is_admin($me) && (int)$t['assigned_to'] !== (int)$me['user_id'] && (int)$t['reported_by'] !== (int)$me['user_id']) throw enh_err('Forbidden', 403);
    $targets = ['High' => REPAIR_SLA_HIGH_HOURS, 'Medium' => REPAIR_SLA_MEDIUM_HOURS, 'Low' => REPAIR_SLA_LOW_HOURS];
    $deadline = (int)($targets[$t['urgency']] ?? REPAIR_SLA_LOW_HOURS);
    $rt = null;
    try { $rs = db()->prepare('SELECT rating, comment FROM repair_ratings WHERE ticket_id = ?'); $rs->execute([$id]); $rt = $rs->fetch() ?: null; } catch (Throwable $e) {}
    ok(['ticket' => [
            'id' => (int)$t['ticket_id'], 'room' => $t['room_id'], 'category' => $t['category'], 'urgency' => $t['urgency'],
            'description' => $t['description'], 'status' => $t['status'], 'created_at' => $t['created_at'],
            'assigned_to_name' => $t['assigned_to_name'], 'reporter_name' => $t['reporter_name'],
            'work_performed' => $t['work_performed'] ?? null, 'resolved_at' => $t['resolved_at'] ?? null,
            'service_target_hours' => $deadline],
        'rating' => $rt ? (int)$rt['rating'] : null, 'rating_comment' => $rt['comment'] ?? null,
        'timeline' => mh_timeline('repair', $id)]);
}

/* ============================================================
 * REPAIRMAN RATINGS (tenant gives 1-5 stars after a ticket is resolved)
 * ============================================================ */

function enh_repair_rate(array $me): void {
    $id = (int)p('id'); $rating = (int)p('rating', 0); $comment = trim((string)p('comment', ''));
    if ($rating < 1 || $rating > 5) throw enh_err('Choose a rating from 1 to 5 stars.', 422);
    if (mb_strlen($comment) > 500) throw enh_err('Comment is too long (max 500 characters).', 422);

    $s = db()->prepare('SELECT * FROM repairs WHERE ticket_id = ?'); $s->execute([$id]);
    $t = $s->fetch();
    if (!$t) throw enh_err('Ticket not found', 404);
    if ((int)$t['reported_by'] !== (int)$me['user_id']) throw enh_err('Only the person who reported this ticket can rate the repair.', 403);
    if ($t['status'] !== 'RESOLVED') throw enh_err('You can rate the repair once it is resolved.', 409);
    if (!$t['assigned_to']) throw enh_err('No repairman was assigned to this ticket.', 409);

    db()->prepare('INSERT INTO repair_ratings (ticket_id, tenant_id, repairman_id, rating, comment) VALUES (?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE rating = VALUES(rating), comment = VALUES(comment)')
        ->execute([$id, $me['user_id'], $t['assigned_to'], $rating, $comment !== '' ? $comment : null]);

    try {
        mh_log(db(), 'repair', $id, $t['room_id'], 'rated', null, null, (int)$me['user_id'], ['rating' => $rating, 'comment' => $comment ?: null]);
    } catch (Throwable $e) { error_log('DormFlow rating history log failed: ' . $e->getMessage()); }

    push_notification((int)$t['assigned_to'], 'system', 'New Rating',
        "Ticket #$id (Room {$t['room_id']}) was rated $rating out of 5 stars.", 'maintenance');
    log_audit($me['user_id'], 'REPAIR', "Rated ticket $id: $rating/5");
    ok(['message' => 'Thank you for your rating!', 'rating' => $rating]);
}

function enh_repairman_ratings(array $me): void {
    $admin = enh_is_admin($me);
    $sql = 'SELECT u.user_id, u.full_name, u.user_code,
                   (SELECT COUNT(*) FROM repairs r WHERE r.assigned_to = u.user_id AND r.status = "RESOLVED") AS resolved_count,
                   COUNT(rr.rating_id) AS rating_count, ROUND(AVG(rr.rating), 2) AS avg_rating
            FROM users u LEFT JOIN repair_ratings rr ON rr.repairman_id = u.user_id
            WHERE u.role = "repairman" AND u.status = "approved"' . ($admin ? '' : ' AND u.user_id = ?') . '
            GROUP BY u.user_id, u.full_name, u.user_code
            ORDER BY (AVG(rr.rating) IS NULL), AVG(rr.rating) DESC, COUNT(rr.rating_id) DESC';
    $s = db()->prepare($sql); $s->execute($admin ? [] : [$me['user_id']]);
    $items = $s->fetchAll();

    $sql = 'SELECT rr.ticket_id, rr.rating, rr.comment, rr.created_at, ru.full_name AS repairman_name' . ($admin ? ', tu.full_name AS tenant_name' : '') . '
            FROM repair_ratings rr JOIN users ru ON ru.user_id = rr.repairman_id' . ($admin ? ' JOIN users tu ON tu.user_id = rr.tenant_id' : '') . '
            ' . ($admin ? '' : 'WHERE rr.repairman_id = ?') . ' ORDER BY rr.updated_at DESC LIMIT 15';
    $s = db()->prepare($sql); $s->execute($admin ? [] : [$me['user_id']]);
    ok(['items' => $items, 'recent' => $s->fetchAll()]);
}

/* ============================================================
 * DASHBOARD
 * ============================================================ */

function enh_dashboard(array $me): void {
    [$page, $per, $off] = enh_paging();
    $admin = enh_is_admin($me);

    $where = ['1=1']; $args = [];
    if (!$admin) { $where[] = 'r.assigned_to = ?'; $args[] = $me['user_id']; }
    foreach (['room_id' => 'r.room_id', 'category' => 'r.category', 'urgency' => 'r.urgency', 'building' => 'rm.building'] as $k => $col) {
        $v = trim((string)p($k, '')); if ($v !== '') { $where[] = "$col = ?"; $args[] = $v; }
    }
    $as = (int)p('assigned_to', 0); if ($as && $admin) { $where[] = 'r.assigned_to = ?'; $args[] = $as; }
    $d = enh_date(p('from')); if ($d) { $where[] = 'DATE(r.created_at) >= ?'; $args[] = $d; }
    $d = enh_date(p('to'));   if ($d) { $where[] = 'DATE(r.created_at) <= ?'; $args[] = $d; }
    $base = 'FROM repairs r JOIN rooms rm ON rm.room_id = r.room_id
                LEFT JOIN users ua ON ua.user_id = r.assigned_to LEFT JOIN users ur ON ur.user_id = r.reported_by
                WHERE ' . implode(' AND ', $where);
    $sla = enh_sla_sql('r.urgency');

    $views = [
        'new_requests'          => "r.status = 'PENDING'",
        'awaiting_assignment'   => "r.status = 'PENDING' AND r.assigned_to IS NULL",
        'repairs_in_progress'   => "r.status = 'IN PROGRESS'",
        'resolved'              => "r.status = 'RESOLVED'",
        'overdue'               => "r.status NOT IN ('RESOLVED','CANCELLED') AND TIMESTAMPDIFF(HOUR, r.created_at, NOW()) > $sla",
    ];
    $sel = [];
    foreach ($views as $k => $cond) $sel[] = "COALESCE(SUM($cond), 0) AS $k";
    $c = db()->prepare('SELECT ' . implode(', ', $sel) . " $base"); $c->execute($args);
    $counts = array_map('intval', $c->fetch());

    if ($admin) {
        $counts['inspections_in_progress'] = (int)db()->query("SELECT COUNT(*) n FROM room_inspections WHERE status = 'in_progress'")->fetch()['n'];
        $counts['rooms_awaiting_inspection'] = (int)db()->query(
            "SELECT COUNT(DISTINCT r.room_id) n FROM rooms r JOIN applications a ON a.room_id = r.room_id AND a.status = 'PENDING'
             WHERE NOT EXISTS (SELECT 1 FROM room_inspections i WHERE i.room_id = r.room_id AND i.inspection_type = 'pre_occupancy'
                               AND i.status = 'completed' AND i.outcome IN ('passed','minor_issues') AND i.completed_at >= a.applied_at)")->fetch()['n'];
        $counts['rooms_with_issues'] = (int)db()->query(
            "SELECT COUNT(*) n FROM rooms r WHERE r.inspection_hold = 1
                OR EXISTS (SELECT 1 FROM repairs x WHERE x.room_id = r.room_id AND x.urgency = 'High' AND x.status NOT IN ('RESOLVED','CANCELLED'))")->fetch()['n'];
    } else {
        $i = db()->prepare("SELECT COUNT(*) n FROM room_inspections WHERE status = 'in_progress' AND inspector_id = ?"); $i->execute([$me['user_id']]);
        $counts['inspections_in_progress'] = (int)$i->fetch()['n'];
    }

    $view = (string)p('view', 'new_requests');
    $list = []; $total = 0;
    if (isset($views[$view])) {
        $listWhere = $base . ' AND ' . $views[$view]; $st = trim((string)p('status', ''));
        $la = $args; if ($st !== '') { $listWhere .= ' AND r.status = ?'; $la[] = $st; }
        $t = db()->prepare("SELECT COUNT(*) n $listWhere"); $t->execute($la); $total = (int)$t->fetch()['n'];
        $s = db()->prepare("SELECT r.ticket_id, r.room_id, rm.building, r.category, r.urgency, r.status, r.description, r.created_at,
                                   r.assigned_to, ua.full_name AS assigned_to_name, ur.full_name AS reporter_name,
                                   TIMESTAMPDIFF(HOUR, r.created_at, NOW()) AS hours_open, $sla AS service_target_hours,
                                   (r.status NOT IN ('RESOLVED','CANCELLED') AND TIMESTAMPDIFF(HOUR, r.created_at, NOW()) > $sla) AS is_overdue
                            $listWhere
                            ORDER BY FIELD(r.urgency,'High','Medium','Low'), r.created_at ASC LIMIT $per OFFSET $off");
        $s->execute($la);
        $list = $s->fetchAll();
    } elseif ($admin && $view === 'inspections_in_progress') {
        $total = $counts['inspections_in_progress'];
        $list = db()->query("SELECT i.inspection_id, i.room_id, i.inspection_type, i.started_at, u.full_name AS inspector_name
                             FROM room_inspections i LEFT JOIN users u ON u.user_id = i.inspector_id
                             WHERE i.status = 'in_progress' ORDER BY i.started_at ASC LIMIT $per OFFSET $off")->fetchAll();
    } elseif ($admin && $view === 'rooms_awaiting_inspection') {
        $total = $counts['rooms_awaiting_inspection'];
        $list = db()->query("SELECT r.room_id, r.room_type, r.building, MIN(a.applied_at) AS waiting_since
                             FROM rooms r JOIN applications a ON a.room_id = r.room_id AND a.status = 'PENDING'
                             WHERE NOT EXISTS (SELECT 1 FROM room_inspections i WHERE i.room_id = r.room_id AND i.inspection_type = 'pre_occupancy'
                                               AND i.status = 'completed' AND i.outcome IN ('passed','minor_issues') AND i.completed_at >= a.applied_at)
                             GROUP BY r.room_id, r.room_type, r.building ORDER BY waiting_since ASC LIMIT $per OFFSET $off")->fetchAll();
    } elseif ($admin && $view === 'rooms_with_issues') {
        $total = $counts['rooms_with_issues'];
        $list = db()->query("SELECT r.room_id, r.room_type, r.building, r.inspection_hold, r.hold_reason,
                                    (SELECT COUNT(*) FROM repairs x WHERE x.room_id = r.room_id AND x.urgency = 'High' AND x.status NOT IN ('RESOLVED','CANCELLED')) AS open_high_priority_tickets,
                                    (SELECT MAX(i.completed_at) FROM room_inspections i WHERE i.room_id = r.room_id AND i.status = 'completed') AS last_inspected_at
                             FROM rooms r WHERE r.inspection_hold = 1
                                OR EXISTS (SELECT 1 FROM repairs x WHERE x.room_id = r.room_id AND x.urgency = 'High' AND x.status NOT IN ('RESOLVED','CANCELLED'))
                             ORDER BY r.inspection_hold DESC, r.room_id LIMIT $per OFFSET $off")->fetchAll();
    } else {
        throw enh_err('Unknown dashboard view.', 422);
    }
    ok(['counts' => $counts, 'view' => $view, 'items' => $list, 'total' => $total, 'page' => $page,
        'pages' => max(1, (int)ceil($total / $per)),
        'note' => 'Inspections are created only by events; nothing here is generated automatically.']);
}
