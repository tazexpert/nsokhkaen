<?php
/**
 * การแจ้งเตือนของระบบปฏิทิน (เรียกจาก core/notifications.php)
 *   ผู้รับผิดชอบ: ได้รับมอบหมาย/กิจกรรมมีการเปลี่ยนแปลง (14 วันล่าสุด) และเตือนกิจกรรมวันนี้/พรุ่งนี้
 *   เวลาปฏิบัติราชการ: ขาดราชการ / ลงเวลาไม่ครบ ใน 45 วันล่าสุด → เตือนเจ้าของให้ทำใบรับรองการมาปฏิบัติราชการ
 *   ผู้ดูแลปฏิทิน: มีผู้แก้ไข/บันทึก/นำเข้าแผนการปฏิบัติงาน (14 วันล่าสุด · ไม่แจ้งที่ตนเองแก้ และที่ไม่มีการเปลี่ยนแปลง)
 *     อ่านจากบันทึกการใช้งาน (core_audit_log: cal_plan_self / cal_plan_save / cal_plan_import) — ไม่ต้องเพิ่มตาราง
 */
return function (array $user): array {
    require_once __DIR__ . '/lib.php';
    $base = module_url('calendar');
    $today = date('Y-m-d');
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $out = [];
    $st = db()->prepare("SELECT e.*, eu.assigned_at FROM cal_event_users eu JOIN cal_events e ON e.id = eu.event_id
        WHERE eu.user_id = ? AND COALESCE(e.end_date, e.event_date) >= ?
          AND (eu.assigned_at >= NOW() - INTERVAL 14 DAY OR e.event_date <= ?)
        ORDER BY e.event_date, e.start_time LIMIT 30");
    $st->execute([$user['id'], $today, $tomorrow]);
    foreach ($st as $e) {
        $href = $base . 'event_view?id=' . $e['id'];
        $when = cal_is_shift($e) ? cal_range_text($e) : cal_range_text($e) . ' · ' . cal_time_text($e) . ($e['location'] ? ' · ' . $e['location'] : '');
        $soon = $e['event_date'] <= $tomorrow;
        if ($soon) {
            $isToday = $e['event_date'] <= $today;
            $out[] = ['title' => ($isToday ? 'กิจกรรมวันนี้: ' : 'กิจกรรมพรุ่งนี้: ') . $e['title'], 'icon' => 'bi-alarm',
                      'color' => $isToday ? 'danger' : 'warning', 'text' => $when, 'href' => $href,
                      'time' => max($e['assigned_at'], date('Y-m-d 06:00:00')), 'sticky' => true];
        } elseif (strtotime($e['assigned_at']) >= strtotime('-14 days')) {
            $out[] = ['title' => 'ได้รับมอบหมาย: ' . $e['title'], 'icon' => 'bi-calendar-check', 'color' => 'primary',
                      'text' => $when, 'href' => $href, 'time' => $e['assigned_at']];
        }
    }
    // ขาดราชการ / ลงเวลาไม่ครบ ใน 45 วันล่าสุด — เตือนเจ้าของให้ทำใบรับรองการมาปฏิบัติราชการ
    try {
        require_once __DIR__ . '/att_lib.php';
        $items = att_user_statuses((int)$user['id'], date('Y-m-d', strtotime('-45 days')), $today);
        $n = 0;
        foreach (array_reverse($items, true) as $d => $a) {
            if (!in_array($a['cls'], ['att-absent', 'att-pending'], true) || ++$n > 10) {
                continue;
            }
            $r = $a['row'];
            $absent = $a['cls'] === 'att-absent';
            $out[] = ['title' => ($absent ? 'ขาดราชการ' : 'ลงเวลาไม่ครบ') . ' วันที่ ' . thai_date($d), 'icon' => 'bi-clock-history', 'color' => 'danger',
                      'text' => ($absent ? 'ไม่ได้ลงเวลา' : 'เข้า ' . ($r['time_in'] ? substr($r['time_in'], 0, 5) : '-') . ' · ออก ' . ($r['time_out'] ? substr($r['time_out'], 0, 5) : '-'))
                              . ' — กรุณาทำใบรับรองการมาปฏิบัติราชการ',
                      'href' => $base . 'att_view?date=' . $d, 'time' => $r['imported_at'], 'sticky' => true];
        }
    } catch (PDOException $e) {
        // ยังไม่ได้รัน migration cal_attendance
    }
    // ผู้ดูแลปฏิทิน: การแก้ไขแผนการปฏิบัติงาน
    if (user_can('calendar', 'admin', $user)) {
        require_once __DIR__ . '/plan_lib.php';
        $st = db()->prepare("SELECT a.action, a.detail, a.created_at, u.full_name FROM core_audit_log a LEFT JOIN core_users u ON u.id = a.user_id
            WHERE a.module_key = 'calendar' AND a.action IN ('cal_plan_self', 'cal_plan_save', 'cal_plan_import')
              AND a.created_at >= ? AND (a.user_id IS NULL OR a.user_id <> ?) AND a.detail NOT LIKE ?
            ORDER BY a.id DESC LIMIT 20");
        $st->execute([date('Y-m-d H:i:s', strtotime('-14 days')), (int)$user['id'], '%' . PLAN_NO_CHANGE . '%']);
        $monthRe = '/(' . implode('|', PLAN_MONTHS) . ') (\d{4})/u';
        foreach ($st as $a) {
            $ym = preg_match($monthRe, (string)$a['detail'], $mm)
                ? sprintf('%04d-%02d', (int)$mm[2] - 543, array_search($mm[1], PLAN_MONTHS, true) + 1) : null;
            $who = trim(preg_replace('/\s+/u', ' ', (string)$a['full_name'])) ?: 'ผู้ใช้';
            $what = ['cal_plan_self' => 'แก้ไขแผนของตนเอง', 'cal_plan_save' => 'แก้ไขแผนการปฏิบัติงาน', 'cal_plan_import' => 'นำเข้าแผนการปฏิบัติงาน'][$a['action']];
            $chg = strpos((string)$a['detail'], 'เปลี่ยน: ') !== false ? substr((string)$a['detail'], strpos((string)$a['detail'], 'เปลี่ยน: ')) : (string)$a['detail'];
            $out[] = ['title' => $who . ' ' . $what . ($ym ? ' เดือน' . $mm[1] . ' ' . $mm[2] : ''),
                      'icon' => 'bi-grid-3x3', 'color' => 'info', 'text' => mb_strimwidth($chg, 0, 200, '…'),
                      'href' => $base . 'plan' . ($ym ? '?m=' . $ym : ''), 'time' => $a['created_at']];
        }
    }
    return $out;
};
