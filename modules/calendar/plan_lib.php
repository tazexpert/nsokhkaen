<?php
/**
 * แผนการปฏิบัติงานรายเดือน (คน × วัน × รหัสงาน) — ใช้โดย plan.php / plan_edit.php / plan_import.php
 * - รหัสงาน = ตัวย่อโครงการที่รับผิดชอบ (core_projects จัดการที่ระบบบริหารโครงการ → โครงการที่รับผิดชอบ) + "*" = เวรศาลากลาง
 *   เก็บใน cal_plan_work (คน × วัน × โครงการ) และ cal_plan_guard (คน × วัน)
 * - ในโค้ด "รหัสงาน" [id => row] = โครงการ (kind 'field') + เวรศาลากลาง (id = PLAN_GUARD_ID, kind 'guard')
 *   + การลา (kind 'leave': ลก ลากิจ / ลป ลาป่วย / ลพ ลาพักผ่อน — PLAN_LEAVES, เก็บใน cal_plan_leave) ผู้ใช้งานลงของตนเองได้
 * - ช่องหนึ่งมีได้หลายรหัส เช่น "สพค*" = ออกสนาม สพค และอยู่เวรศาลากลาง
 * - เวรศาลากลาง → กิจกรรม kind = 'guard' ในปฏิทิน (ตารางการปฏิบัติงาน + แจ้งเตือน) ผ่าน plan_sync_guard()
 * - เวรสำนักงาน ("เวร") ไม่เก็บในแผน — ดึงจากปฏิทิน (kind = 'duty') มาแสดง
 * - ไม่มีการแจ้งเตือนสำหรับงานสนาม
 */
require_once __DIR__ . '/lib.php';

const PLAN_DUTY_WORD = 'เวร';
const PLAN_GUARD_ID = -1;
// การลา (ผู้ใช้งานลงแผนการลาของตนเองได้) — id ติดลบ เก็บใน cal_plan_leave (migration 20261216)
const PLAN_LEAVES = [
    -2 => ['code' => 'ลก', 'name' => 'ลากิจ', 'type' => 'personal', 'color' => '#d97706'],
    -3 => ['code' => 'ลป', 'name' => 'ลาป่วย', 'type' => 'sick', 'color' => '#db2777'],
    -4 => ['code' => 'ลพ', 'name' => 'ลาพักผ่อน', 'type' => 'vacation', 'color' => '#0d9488'],
];

/** มีตาราง cal_plan_leave แล้วหรือยัง */
function plan_has_leave(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $has = (bool)db()->query("SHOW TABLES LIKE 'cal_plan_leave'")->fetch();
        } catch (PDOException $e) {
            $has = false;
        }
    }
    return $has;
}

/** รหัสการลา [id => row] (ว่าง = ยังไม่ได้รัน migration) */
function plan_leave_codes(array $codes): array
{
    return array_filter($codes, fn($c) => $c['kind'] === 'leave');
}
const PLAN_NO_CHANGE = 'ไม่มีการเปลี่ยนแปลง';        // บันทึกแผนโดยไม่แก้ช่องใด — ไม่แจ้งเตือนผู้ดูแล
const PLAN_MONTHS = ['มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];

/** รหัสงานทั้งหมด [id => row]: โครงการ (เรียงตามลำดับ) + เวรศาลากลาง (id = PLAN_GUARD_ID) */
function plan_codes(): array
{
    $out = [];
    foreach (projects_all() as $id => $p) {
        $out[$id] = $p + ['kind' => 'field'];
    }
    $out[PLAN_GUARD_ID] = ['id' => PLAN_GUARD_ID, 'code' => '*', 'name' => CAL_GUARD_TITLE, 'kind' => 'guard', 'color' => '#dc2626',
                           'is_active' => 1, 'start_date' => null, 'end_date' => null];
    if (plan_has_leave()) {
        foreach (PLAN_LEAVES as $id => $l) {
            $out[$id] = ['id' => $id, 'code' => $l['code'], 'name' => $l['name'], 'kind' => 'leave', 'leave_type' => $l['type'], 'color' => $l['color'],
                         'is_active' => 1, 'start_date' => null, 'end_date' => null];
        }
    }
    return $out;
}

function plan_guard_code_id(array $codes): int
{
    return PLAN_GUARD_ID;
}

/** โครงการที่ใช้งานอยู่และมีช่วงปฏิบัติงานคาบเกี่ยวเดือนนั้น (สำหรับแถบเครื่องมือ / คอลัมน์สรุป) */
function plan_month_projects(array $codes, int $y, int $m): array
{
    $from = sprintf('%04d-%02d-01', $y, $m);
    $to = date('Y-m-t', strtotime($from));
    return array_filter($codes, fn($c) => $c['kind'] === 'field' && $c['is_active'] && project_in_range($c, $from, $to));
}

/** "YYYY-MM" → [ปี ค.ศ., เดือน] (ค่าผิด = เดือนปัจจุบัน) */
function plan_ym(?string $m): array
{
    return preg_match('/^(\d{4})-(\d{2})$/', (string)$m, $x) && (int)$x[2] >= 1 && (int)$x[2] <= 12
        ? [(int)$x[1], (int)$x[2]] : [(int)date('Y'), (int)date('n')];
}

function plan_month_text(int $y, int $m): string
{
    return PLAN_MONTHS[$m - 1] . ' ' . ($y + 543);
}

/**
 * สรุปการเปลี่ยนแปลงระหว่างแผนเดิมของเดือนกับรายการใหม่ (เรียกก่อน plan_save) — ใช้ในบันทึกการใช้งานและการแจ้งเตือนผู้ดูแลปฏิทิน
 * คืน '' = ไม่มีการเปลี่ยนแปลง · เช่น "นาย ก (วันที่ 3, 5) · นาง ข (เพิ่มรายชื่อ)"
 */
function plan_change_summary(int $y, int $m, array $people): string
{
    $key = fn($uid, $name) => $uid ? 'u' . (int)$uid : 'n' . preg_replace('/\s+/u', ' ', trim((string)$name));
    $norm = function (array $cells): array {
        $out = [];
        foreach ($cells as $d => $ids) {
            $ids = array_values(array_unique(array_map('intval', (array)$ids)));
            sort($ids);
            if ($ids) {
                $out[(int)$d] = $ids;
            }
        }
        return $out;
    };
    $old = [];
    $names = [];
    if ($plan = plan_get($y, $m)) {
        $cells = plan_cells((int)$plan['id']);
        foreach (plan_people((int)$plan['id']) as $pp) {
            $k = $key($pp['user_id'], $pp['name']);
            $old[$k] = $norm($cells[(int)$pp['id']] ?? []);
            $names[$k] = $pp['name'];
        }
    }
    $parts = [];
    $seen = [];
    foreach ($people as $p) {
        $k = $key($p['user_id'] ?? null, $p['name'] ?? '');
        $seen[$k] = true;
        $name = preg_replace('/\s+/u', ' ', trim((string)($names[$k] ?? $p['name'] ?? '')));
        $new = $norm($p['cells'] ?? []);
        if (!array_key_exists($k, $old)) {
            if ($plan || $new) {
                $parts[] = $name . ' (' . trim(($plan ? 'เพิ่มรายชื่อ ' : '') . ($new ? 'วันที่ ' . implode(', ', array_keys($new)) : '')) . ')';
            }
            continue;
        }
        $days = [];
        foreach (array_unique(array_merge(array_keys($old[$k]), array_keys($new))) as $d) {
            if (($old[$k][$d] ?? []) !== ($new[$d] ?? [])) {
                $days[] = $d;
            }
        }
        if ($days) {
            sort($days);
            $parts[] = $name . ' (วันที่ ' . implode(', ', $days) . ')';
        }
    }
    foreach ($old as $k => $_) {
        if (!isset($seen[$k])) {
            $parts[] = $names[$k] . ' (นำรายชื่อออก)';
        }
    }
    return mb_strimwidth(implode(' · ', $parts), 0, 320, '…');
}

function plan_get(int $y, int $m): ?array
{
    $st = db()->prepare('SELECT p.*, u.full_name AS updated_by_name FROM cal_plans p LEFT JOIN core_users u ON u.id = p.updated_by
                         WHERE p.plan_year = ? AND p.plan_month = ?');
    $st->execute([$y, $m]);
    return $st->fetch() ?: null;
}

/**
 * รายชื่อในแผน: ผู้มีบัญชีเรียงตามลำดับบุคลากร (sort_staff) แล้วตามด้วยผู้ไม่มีบัญชีตามลำดับที่เพิ่ม
 * แต่ละแถว: id, user_id, name, (username, sort_order, position ของผู้มีบัญชี)
 */
function plan_people(int $planId): array
{
    $st = db()->prepare('SELECT pp.id, pp.user_id, pp.sort_order AS pp_order, COALESCE(u.full_name, pp.name) AS name,
                                u.username, u.sort_order, u.position
                         FROM cal_plan_people pp LEFT JOIN core_users u ON u.id = pp.user_id
                         WHERE pp.plan_id = ? ORDER BY pp.sort_order, pp.id');
    $st->execute([$planId]);
    return plan_sort_people($st->fetchAll());
}

function plan_sort_people(array $rows): array
{
    $acc = array_values(array_filter($rows, fn($r) => !empty($r['user_id'])));
    $ext = array_values(array_filter($rows, fn($r) => empty($r['user_id'])));
    return array_merge(array_values(sort_staff($acc)), $ext);
}

/** รหัสงานในแผน [person_id][day] => [code id, ...] (โครงการเรียงตามลำดับ แล้วเวรศาลากลาง) */
function plan_cells(int $planId): array
{
    $out = [];
    $st = db()->prepare('SELECT w.person_id, w.day, w.project_id FROM cal_plan_work w JOIN cal_plan_people pp ON pp.id = w.person_id
                         JOIN core_projects p ON p.id = w.project_id WHERE pp.plan_id = ? ORDER BY p.sort_order, p.id');
    $st->execute([$planId]);
    foreach ($st as $r) {
        $out[(int)$r['person_id']][(int)$r['day']][] = (int)$r['project_id'];
    }
    $st = db()->prepare('SELECT g.person_id, g.day FROM cal_plan_guard g JOIN cal_plan_people pp ON pp.id = g.person_id WHERE pp.plan_id = ?');
    $st->execute([$planId]);
    foreach ($st as $r) {
        $out[(int)$r['person_id']][(int)$r['day']][] = PLAN_GUARD_ID;
    }
    if (plan_has_leave()) {                       // การลา
        $byType = array_flip(array_column(PLAN_LEAVES, 'type'));
        $ids = array_keys(PLAN_LEAVES);
        $st = db()->prepare('SELECT l.person_id, l.day, l.leave_type FROM cal_plan_leave l JOIN cal_plan_people pp ON pp.id = l.person_id WHERE pp.plan_id = ?');
        $st->execute([$planId]);
        foreach ($st as $r) {
            $out[(int)$r['person_id']][(int)$r['day']][] = $ids[$byType[$r['leave_type']]];
        }
    }
    return $out;
}

/** เวรสำนักงานจากปฏิทิน [user_id][day] => true */
function plan_duty_map(int $y, int $m): array
{
    $from = sprintf('%04d-%02d-01', $y, $m);
    $to = date('Y-m-t', strtotime($from));
    $st = db()->prepare("SELECT eu.user_id, e.event_date, COALESCE(e.end_date, e.event_date) AS end_date
                         FROM cal_events e JOIN cal_event_users eu ON eu.event_id = e.id
                         WHERE e.kind = 'duty' AND e.event_date <= ? AND COALESCE(e.end_date, e.event_date) >= ?");
    $st->execute([$to, $from]);
    $out = [];
    foreach ($st as $r) {
        for ($d = max($r['event_date'], $from); $d <= min($r['end_date'], $to); $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $out[(int)$r['user_id']][(int)substr($d, 8, 2)] = true;
        }
    }
    return $out;
}

/**
 * ข้อความในช่อง → [code ids, รหัสที่ไม่รู้จัก, มีคำว่า "เวร" หรือไม่]
 * รองรับ "สพค*", "สพค *", "สพค,โพล", "สพค+โพล" — "*" = เวรศาลากลาง · "เวร" = เวรสำนักงาน (ไม่เก็บ ดึงจากปฏิทิน)
 */
function plan_parse_cell(string $v, array $codes): array
{
    $v = trim(preg_replace('/\s+/u', ' ', $v));
    if ($v === '') {
        return [[], [], false];
    }
    $byCode = [];
    foreach ($codes as $id => $c) {
        $byCode[mb_strtolower($c['code'])] = $id;
        if ($c['kind'] === 'leave') {
            $byCode[$c['name']] = $id;            // พิมพ์ชื่อเต็มได้ (ลากิจ / ลาป่วย / ลาพักผ่อน)
        }
    }
    $ids = [];
    $unknown = [];
    if (str_contains($v, '*') && isset($byCode['*'])) {
        $ids[] = $byCode['*'];
    }
    $v = str_replace('*', ' ', $v);
    $duty = false;
    foreach (preg_split('/[\s,+\/、]+/u', $v, -1, PREG_SPLIT_NO_EMPTY) as $tok) {
        $key = mb_strtolower($tok);
        if ($tok === PLAN_DUTY_WORD) {
            $duty = true;
        } elseif (isset($byCode[$key])) {
            $ids[] = $byCode[$key];
        } else {
            $unknown[] = $tok;
        }
    }
    return [array_values(array_unique($ids)), $unknown, $duty];
}

/** code ids → ข้อความแสดงในช่อง เช่น "สพค*" */
function plan_cell_text(array $ids, array $codes): string
{
    $txt = '';
    $guard = false;
    foreach ($ids as $id) {
        if (!isset($codes[$id])) {
            continue;
        }
        if ($codes[$id]['kind'] === 'guard') {
            $guard = true;
        } else {                                   // การลาแสดงชื่อเต็ม (ลากิจ / ลาป่วย / ลาพักผ่อน)
            $txt .= ($txt === '' ? '' : ' ') . ($codes[$id]['kind'] === 'leave' ? $codes[$id]['name'] : $codes[$id]['code']);
        }
    }
    return $txt . ($guard ? '*' : '');
}

/**
 * บันทึกแผนทั้งเดือน (แทนที่ของเดิม) แล้วสร้าง/ปรับเวรศาลากลางในปฏิทิน
 * $people: [['user_id' => int|null, 'name' => string, 'cells' => [day => [code ids]]], ...]
 */
function plan_save(int $y, int $m, array $people, ?string $note, int $actorId): array
{
    $pdo = db();
    $days = (int)date('t', strtotime(sprintf('%04d-%02d-01', $y, $m)));
    $pdo->beginTransaction();
    try {
        $plan = plan_get($y, $m);
        if ($plan) {
            $planId = (int)$plan['id'];
            $pdo->prepare('UPDATE cal_plans SET note = ?, updated_by = ?, updated_at = NOW() WHERE id = ?')->execute([$note, $actorId, $planId]);
            $pdo->prepare('DELETE FROM cal_plan_people WHERE plan_id = ?')->execute([$planId]);     // ช่องถูกลบตาม (CASCADE)
        } else {
            $pdo->prepare('INSERT INTO cal_plans (plan_year, plan_month, note, updated_by) VALUES (?, ?, ?, ?)')->execute([$y, $m, $note, $actorId]);
            $planId = (int)$pdo->lastInsertId();
        }
        $insP = $pdo->prepare('INSERT INTO cal_plan_people (plan_id, user_id, name, sort_order) VALUES (?, ?, ?, ?)');
        $insW = $pdo->prepare('INSERT IGNORE INTO cal_plan_work (person_id, day, project_id) VALUES (?, ?, ?)');
        $insG = $pdo->prepare('INSERT IGNORE INTO cal_plan_guard (person_id, day) VALUES (?, ?)');
        $insL = plan_has_leave() ? $pdo->prepare('INSERT IGNORE INTO cal_plan_leave (person_id, day, leave_type) VALUES (?, ?, ?)') : null;
        $seen = [];
        foreach (array_values($people) as $i => $p) {
            $uid = !empty($p['user_id']) ? (int)$p['user_id'] : null;
            if ($uid && isset($seen[$uid])) {
                continue;                        // ชื่อซ้ำในแผนเดียวกัน
            }
            $seen[$uid ?? 'x' . $i] = true;
            $insP->execute([$planId, $uid, mb_substr(trim((string)$p['name']), 0, 150), $i + 1]);
            $pid = (int)$pdo->lastInsertId();
            foreach ($p['cells'] ?? [] as $day => $ids) {
                if ((int)$day >= 1 && (int)$day <= $days) {
                    foreach ($ids as $cid) {
                        if ((int)$cid === PLAN_GUARD_ID) {
                            $insG->execute([$pid, (int)$day]);
                        } elseif (isset(PLAN_LEAVES[(int)$cid])) {     // การลา: 1 วันได้ 1 ประเภท (ตัวแรก)
                            $insL?->execute([$pid, (int)$day, PLAN_LEAVES[(int)$cid]['type']]);
                        } elseif ((int)$cid > 0) {
                            $insW->execute([$pid, (int)$day, (int)$cid]);
                        }
                    }
                }
            }
        }
        $guard = plan_sync_guard($y, $m, $actorId);
        if (guard_month_has($y, $m)) {            // เวรศาลากลางตามคำสั่งจังหวัด (นำเข้า PDF) = เครื่องหมาย * ในแผน
            guard_mark_plan($y, $m);
        }
        $pdo->commit();
        return ['plan_id' => $planId, 'guard' => $guard];
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * เวรศาลากลางในแผน → กิจกรรม kind = 'guard' วันละ 1 รายการ
 * ผู้รับผิดชอบที่ไม่เปลี่ยน คงเวลามอบหมายเดิม (ไม่แจ้งเตือนซ้ำ) · ผู้ไม่มีบัญชีระบุชื่อไว้ในหมายเหตุ
 * คืน [created, updated, deleted]
 */
function plan_sync_guard(int $y, int $m, int $actorId): array
{
    require_once __DIR__ . '/guard_lib.php';
    if (guard_month_has($y, $m)) {                 // เดือนที่นำเข้าเวรศาลากลางจากคำสั่งจังหวัดแล้ว ใช้ข้อมูลนั้นแทน (guard_import.php)
        return [0, 0, 0];
    }
    $pdo = db();
    $from = sprintf('%04d-%02d-01', $y, $m);
    $to = date('Y-m-t', strtotime($from));
    $want = [];      // date => ['users' => [...], 'names' => [...]]
    $st = $pdo->prepare('SELECT g.day, pp.user_id, pp.name FROM cal_plan_guard g
                         JOIN cal_plan_people pp ON pp.id = g.person_id JOIN cal_plans p ON p.id = pp.plan_id
                         WHERE p.plan_year = ? AND p.plan_month = ? ORDER BY pp.sort_order, pp.id');
    $st->execute([$y, $m]);
    foreach ($st as $r) {
        $date = sprintf('%04d-%02d-%02d', $y, $m, $r['day']);
        $want[$date] ??= ['users' => [], 'names' => []];
        if ($r['user_id']) {
            $want[$date]['users'][] = (int)$r['user_id'];
        } else {
            $want[$date]['names'][] = $r['name'];
        }
    }
    $have = [];
    $st = $pdo->prepare("SELECT id, event_date FROM cal_events WHERE kind = 'guard' AND event_date BETWEEN ? AND ? ORDER BY id");
    $st->execute([$from, $to]);
    foreach ($st as $r) {
        if (isset($have[$r['event_date']])) {             // ซ้ำวันเดียวกัน (ไม่ควรเกิด) → ลบส่วนเกิน
            $pdo->prepare('DELETE FROM cal_events WHERE id = ?')->execute([$r['id']]);
            continue;
        }
        $have[$r['event_date']] = (int)$r['id'];
    }
    $created = $updated = $deleted = 0;
    foreach ($have as $date => $eid) {
        if (!isset($want[$date])) {
            $pdo->prepare('DELETE FROM cal_events WHERE id = ?')->execute([$eid]);
            $deleted++;
        }
    }
    $insE = $pdo->prepare("INSERT INTO cal_events (kind, event_date, title, location, note, created_by) VALUES ('guard', ?, ?, ?, ?, ?)");
    $updE = $pdo->prepare('UPDATE cal_events SET note = ?, title = ? WHERE id = ?');
    $insU = $pdo->prepare('INSERT IGNORE INTO cal_event_users (event_id, user_id) VALUES (?, ?)');
    foreach ($want as $date => $w) {
        $note = $w['names'] ? 'ผู้ปฏิบัติงานที่ไม่มีบัญชีในระบบ: ' . implode(', ', $w['names']) : null;
        $users = array_values(array_unique($w['users']));
        if (isset($have[$date])) {
            $eid = $have[$date];
            $cur = cal_assignees([$eid])[$eid] ?? [];
            $add = array_diff($users, $cur);
            $del = array_diff($cur, $users);
            if ($del) {
                $pdo->exec('DELETE FROM cal_event_users WHERE event_id = ' . $eid . ' AND user_id IN (' . implode(',', array_map('intval', $del)) . ')');
            }
            foreach ($add as $uid) {
                $insU->execute([$eid, $uid]);
            }
            $updE->execute([$note, CAL_GUARD_TITLE, $eid]);
            if ($add || $del) {
                $updated++;
            }
        } else {
            $insE->execute([$date, CAL_GUARD_TITLE, 'ศาลากลางจังหวัดขอนแก่น', $note, $actorId]);
            $eid = (int)$pdo->lastInsertId();
            foreach ($users as $uid) {
                $insU->execute([$eid, $uid]);
            }
            $created++;
        }
    }
    return [$created, $updated, $deleted];
}

/* ---------- นำเข้าไฟล์ Excel รูปแบบ "แผนการปฏิบัติงาน…ประจำเดือน …" ---------- */

/**
 * ชื่อ → [id ผู้ใช้|null, วิธีจับคู่ 'exact' | 'near' | ''] — เทียบแบบไม่สนช่องว่าง/คำนำหน้า
 * ไม่ตรงทุกตัวอักษร → เลือกชื่อที่ใกล้เคียงที่สุด (≥ 90%) เช่น สะกดต่างกัน 1 ตัว (ให้ผู้ใช้ยืนยันในหน้าตรวจสอบ)
 */
function plan_match_user(string $name): array
{
    static $users = null;
    $strip = fn(string $n) => preg_replace('/^(นางสาว|นาง|นาย|ว่าที่ร้อยตรี|ว่าที่ร\.ต\.|ดร\.)/u', '', preg_replace('/\s+/u', '', $n));
    if ($users === null) {
        $users = [];
        foreach (db()->query('SELECT id, full_name FROM core_users WHERE is_active = 1 ORDER BY username REGEXP \'^[0-9]+$\' DESC, id') as $u) {
            $users[] = ['id' => (int)$u['id'], 'key' => $strip($u['full_name'])];
        }
    }
    $key = $strip($name);
    if ($key === '') {
        return [null, ''];
    }
    foreach ($users as $u) {
        if ($u['key'] === $key) {
            return [$u['id'], 'exact'];
        }
    }
    $best = null;
    $bestPct = 0;
    $second = 0;
    foreach ($users as $u) {
        similar_text($u['key'], $key, $pct);
        if ($pct > $bestPct) {
            $second = $bestPct;
            $bestPct = $pct;
            $best = $u['id'];
        } elseif ($pct > $second) {
            $second = $pct;
        }
    }
    return $bestPct >= 90 && $bestPct - $second >= 5 ? [$best, 'near'] : [null, ''];
}

/** หาเดือน/ปีจากข้อความหัวตาราง เช่น "…ประจำเดือน พฤศจิกายน พ.ศ. 2569" (ทนคำสะกดผิดเล็กน้อย) */
function plan_detect_month(string $text): ?array
{
    if (!preg_match('/(25\d\d|20\d\d)/u', $text, $ym)) {
        return null;
    }
    $year = (int)$ym[1] > 2400 ? (int)$ym[1] - 543 : (int)$ym[1];
    $best = 0;
    $bestScore = 0;
    $words = preg_split('/[\s\n]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($words as $w) {
        foreach (PLAN_MONTHS as $i => $mn) {
            $w2 = preg_replace('/^(ประจำเดือน|เดือน)/u', '', $w);
            if ($w2 === '') {
                continue;
            }
            similar_text($w2, $mn, $pct);
            if ($pct > $bestScore) {
                $bestScore = $pct;
                $best = $i + 1;
            }
        }
    }
    return $bestScore >= 80 ? [$year, $best] : null;
}

/**
 * อ่านไฟล์ .xlsx → ['month' => [y, m]|null, 'people' => [...], 'unknown' => [[ชื่อ, วัน, รหัส]], 'duty' => [[user_id|null, name, day]], 'errors' => []]
 * โครงสร้าง: หัวตารางมีเลขวันที่ 1…N เรียงกัน · คอลัมน์ก่อนวันที่ 1 = ลำดับ / ชื่อ / นามสกุล · หยุดที่แถว "หมายเหตุ"
 */
function plan_parse_xlsx(string $path, array $codes): array
{
    require_once APP_ROOT . '/libs/simplexlsx/SimpleXLSX.php';
    $res = ['month' => null, 'people' => [], 'unknown' => [], 'duty' => [], 'errors' => []];
    $x = \Shuchkin\SimpleXLSX::parse($path);
    if (!$x) {
        $res['errors'][] = 'อ่านไฟล์ Excel ไม่ได้: ' . \Shuchkin\SimpleXLSX::parseError();
        return $res;
    }
    $rows = $x->rows(0);
    $headRow = null;
    $dayCol = [];
    foreach (array_slice($rows, 0, 15, true) as $ri => $r) {
        $r = array_values($r);
        foreach ($r as $ci => $v) {
            if ((string)$v === '1' || $v === 1 || $v === 1.0) {
                $cols = [];
                for ($d = 1; $d <= 31 && isset($r[$ci + $d - 1]) && (int)$r[$ci + $d - 1] === $d && trim((string)$r[$ci + $d - 1]) !== ''; $d++) {
                    $cols[$d] = $ci + $d - 1;
                }
                if (count($cols) >= 28) {
                    $headRow = $ri;
                    $dayCol = $cols;
                    break 2;
                }
            }
        }
    }
    if ($headRow === null) {
        $res['errors'][] = 'ไม่พบหัวตารางวันที่ 1–28/31 ในไฟล์ (ตรวจว่าเป็นไฟล์แผนการปฏิบัติงานรูปแบบเดิม)';
        return $res;
    }
    $title = '';
    foreach (array_slice($rows, 0, $headRow, true) as $r) {
        $title .= ' ' . implode(' ', array_map('strval', $r));
    }
    $res['month'] = plan_detect_month($title);
    $firstDay = $dayCol[1];
    foreach (array_slice($rows, $headRow + 1, null, true) as $ri => $r) {
        $r = array_values($r);
        $lead = array_map(fn($v) => trim((string)$v), array_slice($r, 0, $firstDay));
        $joined = implode(' ', $lead);
        if (str_contains($joined, 'หมายเหตุ')) {
            break;
        }
        // ชื่อ = คอลัมน์ก่อนวันที่ 1 ที่ไม่ใช่ตัวเลขลำดับ
        $nameParts = array_filter($lead, fn($v) => $v !== '' && !preg_match('/^\d+$/', $v));
        $name = trim(preg_replace('/\s+/u', ' ', implode(' ', $nameParts)));
        if ($name === '' || in_array($name, ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'], true)) {
            continue;
        }
        [$uid, $how] = plan_match_user($name);
        $cells = [];
        foreach ($dayCol as $d => $ci) {
            $v = trim((string)($r[$ci] ?? ''));
            if ($v === '') {
                continue;
            }
            [$ids, $unk, $duty] = plan_parse_cell($v, $codes);
            if ($ids) {
                $cells[$d] = $ids;
            }
            foreach ($unk as $u) {
                $res['unknown'][] = [$name, $d, $u];
            }
            if ($duty) {
                $res['duty'][] = [$uid, $name, $d];
            }
        }
        $res['people'][] = ['user_id' => $uid, 'match' => $how, 'name' => $name, 'cells' => $cells];
    }
    if (!$res['people']) {
        $res['errors'][] = 'ไม่พบรายชื่อผู้ปฏิบัติงานในไฟล์';
    }
    return $res;
}

/**
 * รายชื่อเริ่มต้นของเดือนที่ยังไม่มีแผน: รายชื่อแผนเดือนก่อน (ไม่มี = บุคลากรทั้งหมด)
 * คืนแถวรูปแบบเดียวกับ plan_people() — id ติดลบ (ยังไม่บันทึก) · เรียงตามลำดับบุคลากร
 */
function plan_default_people(int $y, int $m): array
{
    $rows = [];
    [$py, $pm] = plan_ym(date('Y-m', strtotime(sprintf('%04d-%02d-01', $y, $m) . ' -1 month')));
    if ($prev = plan_get($py, $pm)) {
        foreach (plan_people((int)$prev['id']) as $p) {
            $rows[] = ['user_id' => $p['user_id'] ? (int)$p['user_id'] : null, 'name' => $p['name'], 'username' => $p['username'], 'sort_order' => $p['sort_order'], 'position' => $p['position']];
        }
    } else {
        foreach (cal_users() as $u) {
            $rows[] = ['user_id' => (int)$u['id'], 'name' => $u['full_name'], 'username' => $u['username'], 'sort_order' => $u['sort_order'], 'position' => $u['position']];
        }
    }
    $rows = plan_sort_people($rows);
    foreach ($rows as $i => &$r) {
        $r['id'] = -($i + 1);
    }
    unset($r);
    return $rows;
}

/** เวรศาลากลางตามคำสั่งจังหวัด (นำเข้า PDF) ของเดือน → [user_id => [day => true]] (ใช้กับแผนที่ยังไม่บันทึก) */
function plan_guard_days(int $y, int $m): array
{
    require_once __DIR__ . '/guard_lib.php';
    $out = [];
    foreach (guard_month_rows($y, $m) as $r) {
        if ($r['user_id']) {
            $out[(int)$r['user_id']][(int)substr($r['guard_date'], 8, 2)] = true;
        }
    }
    return $out;
}
