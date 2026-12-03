<?php
/**
 * การแจ้งเตือนของระบบตัวชี้วัด (เรียกจาก core/notifications.php)
 *   ผู้ปฏิบัติ: กิจกรรมที่ยังไม่ส่งและครบกำหนดภายใน 15 วัน (KPI_WARN_DAYS) หรือเกินกำหนดไม่เกิน 30 วัน
 *   ผู้ปฏิบัติ: กิจกรรมที่ผู้ตรวจงานส่งกลับให้แก้ไข
 *   ผู้ตรวจงาน: กิจกรรมที่ผู้ปฏิบัติส่งงานแล้ว รอตรวจ
 *   ผู้ควบคุมตัวชี้วัด (ผู้ควบคุม/ผู้สร้างตัวชี้วัด): กิจกรรมที่รออนุมัติ (ไม่มีผู้ตรวจงาน = ส่งแล้ว · มีผู้ตรวจงาน = ตรวจผ่านแล้ว)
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
        // ผู้ควบคุมตัวชี้วัด: รออนุมัติ (มีผู้ตรวจงาน = ต้องตรวจผ่านหลังการส่งครั้งล่าสุดก่อน)
        $ready = $hasCheck ? " AND (NOT $hasCheckers OR (" . sprintf($lastCheck, 'result') . " <=> 'pass' AND " . sprintf($lastCheck, 'created_at') . " >= a.submitted_at))" : '';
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
    } catch (PDOException $e) {
        // ยังไม่ได้รัน migration ระบบตัวชี้วัด
    }
    return $out;
};
