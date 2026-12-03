<?php
/**
 * การแจ้งเตือนของระบบตัวชี้วัด (เรียกจาก core/notifications.php)
 *   ผู้ปฏิบัติ: กิจกรรมที่ยังไม่ส่งและครบกำหนดภายใน 15 วัน (KPI_WARN_DAYS) หรือเกินกำหนดไม่เกิน 30 วัน
 *   ผู้ปฏิบัติ: กิจกรรมที่ผู้ตรวจงานส่งกลับให้แก้ไข
 *   ผู้ตรวจงาน: กิจกรรมที่ผู้ปฏิบัติส่งงานแล้ว รอตรวจ
 *   ผู้อนุมัติข้อมูล: กิจกรรมที่รออนุมัติข้อมูล (ไม่มีผู้ตรวจงาน = ส่งแล้ว · มีผู้ตรวจงาน = ตรวจสอบผ่านแล้ว)
 *   ผู้ควบคุมตัวชี้วัด (ผู้ควบคุม/ผู้สร้างตัวชี้วัด): กิจกรรมที่รออนุมัติ — เฉพาะกิจกรรมที่ไม่มีผู้อนุมัติข้อมูล (แบบเดิม)
 *   ผู้ควบคุมตัวชี้วัด + สถิติจังหวัด/ผู้รักษาราชการแทน (ทุกตัวชี้วัด): แจ้งทุกขั้นตอนภายใน 30 วัน
 *     ผู้ปฏิบัติบันทึกดำเนินการครบถ้วน · ผู้ตรวจงานตรวจสอบข้อมูลแล้ว/ส่งกลับแก้ไข · ผู้อนุมัติข้อมูลอนุมัติแล้ว (พร้อมวันที่บันทึก)
 */
return function (array $user): array {
    require_once __DIR__ . '/lib.php';
    $base = module_url('kpi');
    $uid = (int)$user['id'];
    $today = date('Y-m-d');
    $out = [];
    try {
        // ผู้ปฏิบัติของกิจกรรม = ที่ระบุรายกิจกรรม หรือ (ไม่ระบุ) ผู้ปฏิบัติของตัวชี้วัด
        $st = db()->prepare("SELECT a.id, a.indicator_id, a.title, a.due_date, i.name AS ind_name, i.code
            FROM kpi_activities a JOIN kpi_indicators i ON i.id = a.indicator_id
            WHERE a.status = 'pending' AND a.due_date IS NOT NULL AND a.due_date BETWEEN ? AND ?
              AND (EXISTS (SELECT 1 FROM kpi_activity_users au WHERE au.activity_id = a.id AND au.user_id = ?)
                   OR (NOT EXISTS (SELECT 1 FROM kpi_activity_users au WHERE au.activity_id = a.id)
                       AND EXISTS (SELECT 1 FROM kpi_indicator_users iu WHERE iu.indicator_id = a.indicator_id AND iu.user_id = ?)))
            ORDER BY a.due_date LIMIT 20");
        $st->execute([date('Y-m-d', strtotime('-30 days')), date('Y-m-d', strtotime('+' . KPI_WARN_DAYS . ' days')), $uid, $uid]);
        foreach ($st as $a) {
            $days = (int)floor((strtotime($a['due_date']) - strtotime($today)) / 86400);
            $out[] = ['title' => ($days < 0 ? 'ตัวชี้วัดเกินกำหนดส่ง ' . -$days . ' วัน: ' : ($days === 0 ? 'ตัวชี้วัดครบกำหนดส่งวันนี้: ' : 'ตัวชี้วัดครบกำหนดส่งในอีก ' . $days . ' วัน: '))
                          . mb_strimwidth(preg_replace('/\s+/u', ' ', $a['title']), 0, 80, '…'),
                      'icon' => 'bi-bullseye', 'color' => $days < 0 ? 'danger' : ($days <= 3 ? 'warning' : 'info'),
                      'text' => 'ส่งภายใน ' . thai_date($a['due_date']) . ' · ตัวชี้วัด' . ($a['code'] ? 'ที่ ' . $a['code'] . ' ' : ' ') . mb_strimwidth($a['ind_name'], 0, 70, '…'),
                      'href' => $base . 'indicator?id=' . $a['indicator_id'] . '#act-' . $a['id'],
                      'time' => max(date('Y-m-d 06:00:00', strtotime($a['due_date'] . ' -' . KPI_WARN_DAYS . ' days')), date('Y-m-d 00:00:00', strtotime('-30 days'))),
                      'sticky' => true];
        }
        $hasCheck = kpi_has_checkers();
        // ผู้ตรวจงานของกิจกรรม = ที่ระบุรายกิจกรรม หรือ (ไม่ระบุ) ผู้ตรวจงานของตัวชี้วัด
        $checkerOf = '(EXISTS (SELECT 1 FROM kpi_activity_checkers ac WHERE ac.activity_id = a.id AND ac.user_id = ?)
                   OR (NOT EXISTS (SELECT 1 FROM kpi_activity_checkers ac WHERE ac.activity_id = a.id)
                       AND EXISTS (SELECT 1 FROM kpi_indicator_checkers ic WHERE ic.indicator_id = a.indicator_id AND ic.user_id = ?)))';
        $hasCheckers = '(EXISTS (SELECT 1 FROM kpi_activity_checkers ac WHERE ac.activity_id = a.id)
                         OR EXISTS (SELECT 1 FROM kpi_indicator_checkers ic WHERE ic.indicator_id = a.indicator_id))';
        // ผลการตรวจล่าสุด (ผ่าน/ส่งกลับ) ของกิจกรรม
        $lastCheck = "(SELECT c.%s FROM kpi_checks c WHERE c.activity_id = a.id AND c.result <> 'note' ORDER BY c.id DESC LIMIT 1)";
        if ($hasCheck) {
            // ผู้ปฏิบัติ: ผู้ตรวจงานส่งกลับให้แก้ไข
            $st = db()->prepare("SELECT a.id, a.indicator_id, a.title, i.name AS ind_name, i.code, " . sprintf($lastCheck, 'created_at') . " AS ret_at
                FROM kpi_activities a JOIN kpi_indicators i ON i.id = a.indicator_id
                WHERE a.status = 'pending' AND " . sprintf($lastCheck, 'result') . " = 'return'
                  AND (EXISTS (SELECT 1 FROM kpi_activity_users au WHERE au.activity_id = a.id AND au.user_id = ?)
                       OR (NOT EXISTS (SELECT 1 FROM kpi_activity_users au WHERE au.activity_id = a.id)
                           AND EXISTS (SELECT 1 FROM kpi_indicator_users iu WHERE iu.indicator_id = a.indicator_id AND iu.user_id = ?)))
                ORDER BY a.id DESC LIMIT 20");
            $st->execute([$uid, $uid]);
            foreach ($st as $a) {
                $out[] = ['title' => 'ผู้ตรวจงานส่งกลับให้แก้ไข: ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $a['title']), 0, 80, '…'),
                          'icon' => 'bi-arrow-return-left', 'color' => 'danger',
                          'text' => 'ตัวชี้วัด' . ($a['code'] ? 'ที่ ' . $a['code'] . ' ' : ' ') . mb_strimwidth($a['ind_name'], 0, 70, '…'),
                          'href' => $base . 'indicator?id=' . $a['indicator_id'] . '#act-' . $a['id'], 'time' => $a['ret_at'] ?: date('Y-m-d H:i:s'), 'sticky' => true];
            }
            // ผู้ตรวจงาน: ผู้ปฏิบัติส่งงานแล้ว ยังไม่ตรวจผ่าน
            $st = db()->prepare("SELECT a.id, a.indicator_id, a.title, a.submitted_at, i.name AS ind_name, i.code
                FROM kpi_activities a JOIN kpi_indicators i ON i.id = a.indicator_id
                WHERE a.status = 'submitted' AND $checkerOf
                  AND NOT (" . sprintf($lastCheck, 'result') . " <=> 'pass' AND " . sprintf($lastCheck, 'created_at') . " >= a.submitted_at)
                ORDER BY a.submitted_at DESC LIMIT 20");
            $st->execute([$uid, $uid]);
            foreach ($st as $a) {
                $out[] = ['title' => 'ส่งงานตัวชี้วัดแล้ว รอตรวจงาน: ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $a['title']), 0, 80, '…'),
                          'icon' => 'bi-search', 'color' => 'info',
                          'text' => 'ตัวชี้วัด' . ($a['code'] ? 'ที่ ' . $a['code'] . ' ' : ' ') . mb_strimwidth($a['ind_name'], 0, 70, '…'),
                          'href' => $base . 'indicator?id=' . $a['indicator_id'] . '#act-' . $a['id'], 'time' => $a['submitted_at'] ?: date('Y-m-d H:i:s'), 'sticky' => true];
            }
        }
        // พร้อมอนุมัติ: มีผู้ตรวจงาน = ต้องตรวจผ่านหลังการส่งครั้งล่าสุดก่อน
        $ready = $hasCheck ? " AND (NOT $hasCheckers OR (" . sprintf($lastCheck, 'result') . " <=> 'pass' AND " . sprintf($lastCheck, 'created_at') . " >= a.submitted_at))" : '';
        $hasApv = kpi_has_approvers();
        $hasApprovers = '(EXISTS (SELECT 1 FROM kpi_activity_approvers aa WHERE aa.activity_id = a.id)
                          OR EXISTS (SELECT 1 FROM kpi_indicator_approvers ia WHERE ia.indicator_id = a.indicator_id))';
        if ($hasApv) {
            // ผู้อนุมัติข้อมูลของกิจกรรม = ที่ระบุรายกิจกรรม หรือ (ไม่ระบุ) ผู้อนุมัติข้อมูลของตัวชี้วัด
            $st = db()->prepare("SELECT a.id, a.indicator_id, a.title, a.submitted_at, i.name AS ind_name, i.code
                FROM kpi_activities a JOIN kpi_indicators i ON i.id = a.indicator_id
                WHERE a.status = 'submitted'$ready
                  AND (EXISTS (SELECT 1 FROM kpi_activity_approvers aa WHERE aa.activity_id = a.id AND aa.user_id = ?)
                       OR (NOT EXISTS (SELECT 1 FROM kpi_activity_approvers aa WHERE aa.activity_id = a.id)
                           AND EXISTS (SELECT 1 FROM kpi_indicator_approvers ia WHERE ia.indicator_id = a.indicator_id AND ia.user_id = ?)))
                ORDER BY a.submitted_at DESC LIMIT 20");
            $st->execute([$uid, $uid]);
            foreach ($st as $a) {
                $out[] = ['title' => 'รออนุมัติข้อมูล: ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $a['title']), 0, 80, '…'),
                          'icon' => 'bi-patch-check', 'color' => 'success',
                          'text' => 'ตัวชี้วัด' . ($a['code'] ? 'ที่ ' . $a['code'] . ' ' : ' ') . mb_strimwidth($a['ind_name'], 0, 70, '…'),
                          'href' => $base . 'indicator?id=' . $a['indicator_id'] . '#act-' . $a['id'], 'time' => $a['submitted_at'] ?: date('Y-m-d H:i:s'), 'sticky' => true];
            }
            $ready .= " AND NOT $hasApprovers";      // มีผู้อนุมัติข้อมูล = ผู้ควบคุมไม่ต้องอนุมัติ (ดูภาพรวมเท่านั้น)
        }
        // ผู้ควบคุมตัวชี้วัด: รออนุมัติ (เฉพาะกิจกรรมที่ไม่มีผู้อนุมัติข้อมูล)
        $st = db()->prepare("SELECT a.id, a.indicator_id, a.title, a.submitted_at, i.name AS ind_name, i.code
            FROM kpi_activities a JOIN kpi_indicators i ON i.id = a.indicator_id
            WHERE a.status = 'submitted' AND (i.controller_id = ? OR (i.controller_id IS NULL AND i.created_by = ?))$ready
            ORDER BY a.submitted_at DESC LIMIT 20");
        $st->execute([$uid, $uid]);
        foreach ($st as $a) {
            $out[] = ['title' => 'งานตัวชี้วัดรออนุมัติ: ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $a['title']), 0, 80, '…'),
                      'icon' => 'bi-clipboard-check', 'color' => 'success',
                      'text' => 'ตัวชี้วัด' . ($a['code'] ? 'ที่ ' . $a['code'] . ' ' : ' ') . mb_strimwidth($a['ind_name'], 0, 70, '…'),
                      'href' => $base . 'indicator?id=' . $a['indicator_id'] . '#act-' . $a['id'], 'time' => $a['submitted_at'] ?: date('Y-m-d H:i:s')];
        }
        // ผู้ควบคุมตัวชี้วัด + สถิติจังหวัด/ผู้รักษาราชการแทน: ความเคลื่อนไหวของแต่ละขั้น (ไม่แจ้งรายการที่ตนเองบันทึก)
        if ($hasCheck) {
            $isChief = in_array($uid, kpi_chief_ids(), true);
            $scope = $isChief ? '1' : '(i.controller_id = ? OR (i.controller_id IS NULL AND i.created_by = ?))';
            $since = date('Y-m-d H:i:s', strtotime('-30 days'));
            $events = "SELECT 'submit' AS kind, p.activity_id, p.user_id, p.created_at FROM kpi_progress p WHERE p.is_submit = 1 AND p.created_at >= ?
                UNION ALL SELECT c.result, c.activity_id, c.user_id, c.created_at FROM kpi_checks c WHERE c.result <> 'note' AND c.created_at >= ?"
                . ($hasApv ? " UNION ALL SELECT 'approve', v.activity_id, v.user_id, v.created_at FROM kpi_approvals v WHERE v.created_at >= ?" : '');
            $st = db()->prepare("SELECT e.kind, e.created_at, a.id, a.indicator_id, a.title, i.name AS ind_name, i.code, u.full_name
                FROM ($events) e JOIN kpi_activities a ON a.id = e.activity_id JOIN kpi_indicators i ON i.id = a.indicator_id
                LEFT JOIN core_users u ON u.id = e.user_id
                WHERE $scope AND (e.user_id IS NULL OR e.user_id <> ?) ORDER BY e.created_at DESC LIMIT 30");
            $st->execute(array_merge(array_fill(0, $hasApv ? 3 : 2, $since), $isChief ? [] : [$uid, $uid], [$uid]));
            $kinds = ['submit'  => ['ผู้ปฏิบัติบันทึกดำเนินการครบถ้วน', 'bi-send-check', 'warning'],
                      'pass'    => ['ผู้ตรวจงานตรวจสอบข้อมูลแล้ว', 'bi-search', 'info'],
                      'return'  => ['ผู้ตรวจงานส่งกลับให้แก้ไข', 'bi-arrow-return-left', 'danger'],
                      'approve' => ['ผู้อนุมัติข้อมูลอนุมัติแล้ว', 'bi-patch-check', 'success']];
            foreach ($st as $e) {
                [$label, $icon, $color] = $kinds[$e['kind']];
                $out[] = ['title' => $label . ': ' . mb_strimwidth(preg_replace('/\s+/u', ' ', $e['title']), 0, 80, '…'),
                          'icon' => $icon, 'color' => $color,
                          'text' => trim(preg_replace('/\s+/u', ' ', (string)$e['full_name'])) . ' · ' . thai_date($e['created_at']) . ' ' . substr($e['created_at'], 11, 5) . ' น.'
                                    . ' · ตัวชี้วัด' . ($e['code'] ? 'ที่ ' . $e['code'] . ' ' : ' ') . mb_strimwidth($e['ind_name'], 0, 60, '…'),
                          'href' => $base . 'indicator?id=' . $e['indicator_id'] . '#act-' . $e['id'], 'time' => $e['created_at']];
            }
        }
    } catch (PDOException $e) {
        // ยังไม่ได้รัน migration ระบบตัวชี้วัด
    }
    return $out;
};
