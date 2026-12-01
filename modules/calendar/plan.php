<?php
/**
 * แผนการปฏิบัติงาน (รายเดือน) — ตารางคน × วัน เหมือนไฟล์ Excel เดิม · ทุกคนที่ login ดูได้
 * - สรุปจำนวนวันต่อรหัสงาน / เวรสำนักงาน / เวรศาลากลาง คำนวณอัตโนมัติ + แถวรวมคนออกสนามรายวัน
 * - เวรสำนักงานดึงจากปฏิทิน · แก้ไข/นำเข้า/รหัสงาน: ผู้ดูแลปฏิทิน · ผู้ใช้งานทุกคนแก้ไขแถวของตนได้ (plan_edit.php)
 * - เดือนที่ยังไม่มีแผน: แสดงตารางรายชื่อเริ่มต้น (plan_default_people) ให้ดู/แก้แผนของตนได้เลย
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/plan_lib.php';
require_once __DIR__ . '/att_lib.php';
$me = require_module(CAL_MODULE);
[$y, $m] = plan_ym($_GET['m'] ?? null);

// เจ้าของรายการ (ไม่ใช่ผู้ดูแล) แก้ "ข" (ขาดราชการ) → "ล" (รับรองการมาปฏิบัติราชการ) ของตนเองได้อย่างเดียว
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'att_certify') {
    check_csrf();
    $date = (string)post('date');
    if (att_certify((int)$me['id'], $date)) {
        flash('บันทึกรับรองการมาปฏิบัติราชการ วันที่ ' . thai_date($date) . ' แล้ว');
    } else {
        flash('แก้ได้เฉพาะวันที่เป็น "ขาดราชการ" หรือ "ลงเวลาไม่ครบ" ของตนเองเท่านั้น', 'warning');
    }
    redirect('plan?m=' . (preg_match('/^\d{4}-\d{2}/', $date) ? substr($date, 0, 7) : sprintf('%04d-%02d', $y, $m)));
}
$ym = sprintf('%04d-%02d', $y, $m);
$prev = date('Y-m', strtotime($ym . '-01 -1 month'));
$next = date('Y-m', strtotime($ym . '-01 +1 month'));
$days = (int)date('t', strtotime($ym . '-01'));
$hol = [];                                            // วันหยุดราชการ/วันหยุดพิเศษ [วันที่ => ชื่อ] — แสดงสีเทาเหมือนเสาร์-อาทิตย์
foreach (cal_holidays($ym . '-01', date('Y-m-t', strtotime($ym . '-01'))) as $hd => $hn) {
    $hol[(int)substr($hd, 8, 2)] = $hn;
}
$isAdmin = cal_can('admin');

$plan = plan_get($y, $m);
$codes = plan_codes();
$people = $plan ? plan_people((int)$plan['id']) : plan_default_people($y, $m);   // ยังไม่มีแผน = ตารางรายชื่อเริ่มต้น (แก้แผนของตนเองได้)
$cells = $plan ? plan_cells((int)$plan['id']) : [];
if (!$plan) {
    $gd = plan_guard_days($y, $m);
    foreach ($people as $p) {
        foreach ($gd[(int)$p['user_id']] ?? [] as $d => $_) {
            $cells[(int)$p['id']][$d] = [PLAN_GUARD_ID];
        }
    }
}
$canSelf = empty($me['is_guest']);                 // ผู้ใช้งานทุกคน (login) แก้แผนของตนเองได้
$duty = plan_duty_map($y, $m);
$att = att_month($y, $m);                 // เวลาปฏิบัติราชการ [user_id][day]
$trips = att_trip_map($y, $m);           // กิจกรรมไปราชการ [user_id][day]
$attAt = db()->prepare('SELECT MAX(report_at) FROM cal_attendance WHERE work_date BETWEEN ? AND ?');
$attAt->execute([sprintf('%04d-%02d-01', $y, $m), date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $y, $m)))]);
$attAt = $attAt->fetchColumn();
$guardId = plan_guard_code_id($codes);

// คอลัมน์สรุปจำนวนวัน: เฉพาะโครงการที่มีคนลงแผนในเดือนนี้
$used = [];
foreach ($cells as $byDay) {
    foreach ($byDay as $ids) {
        foreach ($ids as $id) {
            $used[$id] = true;
        }
    }
}
$fieldCodes = array_filter($codes, fn($c) => $c['kind'] === 'field' && isset($used[(int)$c['id']]));   // สรุปจำนวนวัน: เฉพาะโครงการที่มีคนลงแผนในเดือนนี้

// ส่งออก Excel (.xlsx) — ตารางเดียวกับหน้าจอ: รหัสโครงการ · การลา · เวร · * · เวลาปฏิบัติราชการ (ตามสิทธิ์ที่เห็นบนหน้า) · สรุปจำนวนวัน
if (($_GET['export'] ?? '') === 'xlsx') {
    require_once APP_ROOT . '/libs/simplexlsx/SimpleXLSXGen.php';
    $pale = function (string $hex, float $k = 0.82): string {          // สีอ่อนสำหรับพื้นช่อง (ผสมขาว)
        $hex = ltrim($hex, '#');
        $c = array_map(fn($i) => (int)round(hexdec(substr($hex, $i, 2)) * (1 - $k) + 255 * $k), [0, 2, 4]);
        return sprintf('#%02X%02X%02X', ...$c);
    };
    $B = ' border="thin#94A3B8"';
    $cell = fn(string $txt, string $style = '', string $align = '<center>') => '<style' . $B . $style . '>' . $align . '<middle>' . h($txt) . '</middle>' . str_replace('<', '</', $align) . '</style>';
    $wdName = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'];
    $nSum = count($fieldCodes) + 5;
    $lastCol = 2 + $days + $nSum;
    $colL = function (int $i): string { $s = ''; for (; $i > 0; $i = intdiv($i - 1, 26)) { $s = chr(65 + ($i - 1) % 26) . $s; } return $s; };
    $rows = [];
    $rows[] = ['<style font-size="14"><b><center>แผนการปฏิบัติงานสนามโครงการต่าง ๆ ประจำเดือน ' . h(plan_month_text($y, $m)) . '</center></b></style>'];
    $rows[] = ['<center>' . h(ORG_NAME) . '</center>'];
    $h1 = [$cell('ที่', ' bgcolor="#E2E8F0"'), $cell('รายชื่อผู้ปฏิบัติงาน', ' bgcolor="#E2E8F0"')];
    $h2 = [$cell('', ' bgcolor="#E2E8F0"'), $cell('', ' bgcolor="#E2E8F0"')];
    for ($d = 1; $d <= $days; $d++) {
        $w = (int)date('w', strtotime(sprintf('%s-%02d', $ym, $d)));
        $bg = $w === 0 || $w === 6 || isset($hol[$d]) ? ' bgcolor="#CBD5E1"' : ' bgcolor="#E2E8F0"';
        $h1[] = $cell((string)$d, $bg);
        $h2[] = $cell($wdName[$w], $bg);
    }
    $h1[] = $cell('สรุปจำนวนวัน', ' bgcolor="#E2E8F0"');
    for ($i = 1; $i < $nSum; $i++) { $h1[] = $cell('', ' bgcolor="#E2E8F0"'); }
    foreach ($fieldCodes as $c) { $h2[] = $cell($c['code'], ' bgcolor="' . $pale($c['color'], .7) . '"'); }
    foreach (['เวร', '*', 'ส', 'ข', 'ลา'] as $t) { $h2[] = $cell($t, ' bgcolor="#E2E8F0"'); }
    $rows[] = $h1;
    $rows[] = $h2;
    $dayFieldX = array_fill(1, $days, 0);
    foreach ($people as $i => $p) {
        $pid = (int)$p['id'];
        $uid = (int)$p['user_id'];
        $mine = $uid === (int)$me['id'];
        $sum = [];
        $n = ['duty' => 0, 'guard' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0];
        $r = [$cell((string)($i + 1)), $cell(preg_replace('/\s+/u', ' ', $p['name']), '', '<left>')];
        for ($d = 1; $d <= $days; $d++) {
            $ids = $cells[$pid][$d] ?? [];
            $w = (int)date('w', strtotime(sprintf('%s-%02d', $ym, $d)));
            $parts = [];
            $color = null;
            $leaveX = null;
            $field = false;
            foreach ($ids as $cid) {
                $k = $codes[$cid]['kind'] ?? '';
                if ($k === 'field') { $parts[] = $codes[$cid]['code']; $sum[$cid] = ($sum[$cid] ?? 0) + 1; $color ??= $codes[$cid]['color']; $field = true; }
                if ($k === 'leave') { $leaveX = $codes[$cid]; }
            }
            if ($field) { $dayFieldX[$d]++; }
            if ($leaveX) { $parts[] = $leaveX['name']; $color ??= $leaveX['color']; $n['leave']++; }
            if ($uid && !empty($duty[$uid][$d])) { $parts[] = 'เวร'; $n['duty']++; }
            if (in_array(PLAN_GUARD_ID, $ids, true)) { $parts[] = '*'; $n['guard']++; }
            $as = $uid && ($mine || $isAdmin) ? att_status($att[$uid][$d] ?? null, $field, $trips[$uid][$d] ?? null, $leaveX !== null) : null;
            if ($as) {
                $parts[] = $as['code'];
                $n['late'] += $as['code'] === 'ส' ? 1 : 0;
                $n['absent'] += $as['code'] === 'ข' ? 1 : 0;
            }
            $bg = $color ? $pale($color) : ($w === 0 || $w === 6 || isset($hol[$d]) ? '#F1F5F9' : '');
            $r[] = $cell(implode(' ', $parts), $bg ? ' bgcolor="' . $bg . '"' : '');
        }
        foreach ($fieldCodes as $cid => $c) { $r[] = $cell(!empty($sum[$cid]) ? (string)$sum[$cid] : ''); }
        foreach (['duty', 'guard', 'late', 'absent', 'leave'] as $k) { $r[] = $cell($n[$k] ? (string)$n[$k] : ''); }
        $rows[] = $r;
    }
    $t = [$cell(''), $cell('ออกสนาม (คน)', '', '<left>')];
    for ($d = 1; $d <= $days; $d++) { $t[] = $cell($dayFieldX[$d] ? (string)$dayFieldX[$d] : ''); }
    for ($i = 0; $i < $nSum; $i++) { $t[] = $cell(''); }
    $rows[] = $t;
    $rows[] = [];
    $legend = [];
    foreach ($fieldCodes as $c) { $legend[] = $c['code'] . ($c['name'] !== $c['code'] ? ' = ' . $c['name'] : ''); }
    $rows[] = ['สัญลักษณ์: ' . implode(' · ', array_merge($legend, ['เวร = เวรสำนักงาน', '* = เวรศาลากลาง', 'ส = สาย', 'ข = ขาดราชการ', 'ร = ไปราชการ', 'ล = ลงเวลาไม่ครบ / รับรองการมาปฏิบัติราชการ']))];
    if ($hol) { $rows[] = ['วันหยุด: ' . implode(' · ', array_map(fn($d, $nm) => $d . ' ' . $nm, array_keys($hol), $hol))]; }
    if (!empty($plan['note'])) { $rows[] = ['หมายเหตุ: ' . $plan['note']]; }
    $x = \Shuchkin\SimpleXLSXGen::fromArray($rows, 'แผน ' . PLAN_MONTHS[$m - 1])->setDefaultFont('TH Sarabun New')->setDefaultFontSize(14);
    $x->mergeCells('A1:' . $colL($lastCol) . '1')->mergeCells('A2:' . $colL($lastCol) . '2')
      ->mergeCells('A3:A4')->mergeCells('B3:B4')->mergeCells($colL($days + 3) . '3:' . $colL($lastCol) . '3');
    $x->setColWidth(1, 4)->setColWidth(2, 26)->setColWidth($colL(3) . ':' . $colL($days + 2), 7)->setColWidth($colL($days + 3) . ':' . $colL($lastCol), 5);
    $x->freezePanes('C5');
    audit_log('cal_plan_export', 'ส่งออกแผนการปฏิบัติงาน ' . plan_month_text($y, $m) . ' (.xlsx)', CAL_MODULE);
    $x->downloadAs(sprintf('plan_%04d-%02d.xlsx', $y + 543, $m));      // ชื่อไฟล์ภาษาอังกฤษ (ชื่อไทยใน header บางเบราว์เซอร์อ่านไม่ได้)
    exit;
}

$pageTitle = 'แผนการปฏิบัติงาน';
$active = 'plan';
$pageActions = '<button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> พิมพ์</button>'
    . '<a href="plan?m=' . $ym . '&amp;export=xlsx" class="btn btn-outline-success"><i class="bi bi-file-earmark-excel"></i> ส่งออก Excel</a>'
    . ($isAdmin ? '<a href="plan_edit?m=' . $ym . '" class="btn btn-primary"><i class="bi bi-pencil-square"></i> ' . ($plan ? 'แก้ไขแผน' : 'สร้างแผน') . '</a>'
        . '<a href="plan_import?m=' . $ym . '" class="btn btn-outline-primary"><i class="bi bi-file-earmark-excel"></i> นำเข้า Excel</a>'
        . '<a href="att_import" class="btn btn-outline-primary"><i class="bi bi-clock-history"></i> นำเข้าเวลาปฏิบัติราชการ</a>'
        . '<a href="' . h(module_url('ea', 'projects')) . '" class="btn btn-outline-secondary"><i class="bi bi-kanban"></i> โครงการ</a>'
        : ($canSelf ? '<a href="plan_edit?m=' . $ym . '" class="btn btn-primary"><i class="bi bi-pencil-square"></i> แก้ไขแผนของฉัน</a>' : ''));
$wd = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'];
$today = date('Y-m-d');
require __DIR__ . '/header.php';
?>
<div class="card plan-card">
  <div class="card-header cal-month-head d-flex flex-wrap align-items-center gap-2 no-print">
    <a href="?m=<?= $prev ?>" class="btn btn-light btn-sm" aria-label="เดือนก่อน"><i class="bi bi-chevron-left"></i></a>
    <h2 class="h5 mb-0 mx-1"><?= h(plan_month_text($y, $m)) ?></h2>
    <a href="?m=<?= $next ?>" class="btn btn-light btn-sm" aria-label="เดือนถัดไป"><i class="bi bi-chevron-right"></i></a>
    <a href="?m=<?= date('Y-m') ?>" class="btn btn-outline-secondary btn-sm">เดือนนี้</a>
    <?php if ($plan): ?><span class="ms-auto small">ปรับปรุงล่าสุด <?= h(thai_date($plan['updated_at'])) ?> <?= h(substr($plan['updated_at'], 11, 5)) ?> น.<?= $plan['updated_by_name'] ? ' โดย ' . h($plan['updated_by_name']) : '' ?></span><?php endif; ?>
  </div>
  <h1 class="plan-print-title d-none d-print-block">แผนการปฏิบัติงานสนามโครงการต่าง ๆ ประจำเดือน <?= h(plan_month_text($y, $m)) ?><br><?= h(ORG_NAME) ?></h1>

  <?php if (!$plan): ?>
    <div class="alert alert-light border-0 border-bottom rounded-0 mb-0 small no-print d-flex flex-wrap align-items-center gap-2">
      <span><i class="bi bi-info-circle"></i> ยังไม่มีการบันทึกแผนเดือน<?= h(plan_month_text($y, $m)) ?> — แสดงรายชื่อเริ่มต้น<?= $canSelf ? ' · กด "แก้ไขแผนของฉัน" เพื่อบันทึกแผนของคุณได้เลย' : '' ?></span>
      <?php if ($isAdmin): ?><a href="plan_import?m=<?= $ym ?>" class="btn btn-sm btn-outline-primary ms-auto"><i class="bi bi-file-earmark-excel"></i> นำเข้าจาก Excel</a><?php endif; ?>
    </div>
  <?php endif; ?>
  <div class="table-responsive plan-scroll">
    <table class="table table-bordered table-sm align-middle mb-0 plan-grid">
      <thead>
        <tr>
          <th rowspan="2" class="text-center plan-no">ที่</th>
          <th rowspan="2" class="plan-name">รายชื่อผู้ปฏิบัติงาน</th>
          <?php for ($d = 1; $d <= $days; $d++): $date = sprintf('%s-%02d', $ym, $d); $w = (int)date('w', strtotime($date)); ?>
            <th class="text-center plan-day<?= $w === 0 || $w === 6 || isset($hol[$d]) ? ' we' : '' ?><?= $date === $today ? ' today' : '' ?>"<?= isset($hol[$d]) ? ' title="วันหยุด: ' . h($hol[$d]) . '"' : '' ?>><?= $d ?><?= isset($hol[$d]) ? '<i class="bi bi-flag-fill plan-hol"></i>' : '' ?></th>
          <?php endfor; ?>
          <th colspan="<?= count($fieldCodes) + 5 ?>" class="text-center plan-sum-head">สรุปจำนวนวัน</th>
        </tr>
        <tr>
          <?php for ($d = 1; $d <= $days; $d++): $date = sprintf('%s-%02d', $ym, $d); $w = (int)date('w', strtotime($date)); ?>
            <th class="text-center plan-wd<?= $w === 0 || $w === 6 || isset($hol[$d]) ? ' we' : '' ?><?= $date === $today ? ' today' : '' ?>"><?= $wd[$w] ?></th>
          <?php endfor; ?>
          <?php foreach ($fieldCodes as $c): ?><th class="text-center plan-sum" style="--c:<?= h($c['color']) ?>" title="<?= h($c['name']) ?>"><?= h($c['code']) ?></th><?php endforeach; ?>
          <th class="text-center plan-sum" style="--c:#16a34a" title="เวรสำนักงาน (จากปฏิทิน)">เวร</th>
          <th class="text-center plan-sum" style="--c:#dc2626" title="เวรศาลากลาง">*</th>
          <th class="text-center plan-sum" style="--c:#b45309" title="สาย (จากเวลาปฏิบัติราชการ)">ส</th>
          <th class="text-center plan-sum" style="--c:#dc2626" title="ขาดราชการ">ข</th>
          <th class="text-center plan-sum" style="--c:#0d9488" title="ลา (ลากิจ / ลาป่วย / ลาพักผ่อน ตามแผน)">ลา</th>
        </tr>
      </thead>
      <tbody>
      <?php $dayField = array_fill(1, $days, 0);
      foreach ($people as $i => $p):
        $pid = (int)$p['id'];
        $sum = [];
        $dutyN = 0;
        $guardN = 0;
        $lateN = 0;
        $absentN = 0;
        $leaveN = 0;
        $uid = (int)$p['user_id'];
        $mine = (int)$p['user_id'] === (int)$me['id']; ?>
        <tr class="<?= $mine ? 'plan-me' : '' ?>">
          <td class="text-center text-muted"><?= $i + 1 ?></td>
          <td class="plan-name text-nowrap"><?= h(preg_replace('/\s+/u', ' ', $p['name'])) ?><?= $p['user_id'] ? '' : ' <i class="bi bi-person-dash text-muted small" title="ไม่มีบัญชีในระบบ"></i>' ?></td>
          <?php for ($d = 1; $d <= $days; $d++):
            $ids = $cells[$pid][$d] ?? [];
            $date = sprintf('%s-%02d', $ym, $d);
            $w = (int)date('w', strtotime($date));
            $hasDuty = $p['user_id'] && !empty($duty[(int)$p['user_id']][$d]);
            $hasGuard = $guardId && in_array($guardId, $ids, true);
            $first = null;
            $field = false;
            foreach ($ids as $cid) {
                if (($codes[$cid]['kind'] ?? '') === 'field') {
                    $sum[$cid] = ($sum[$cid] ?? 0) + 1;
                    $first ??= $codes[$cid];
                    $field = true;
                }
            }
            if ($field) { $dayField[$d]++; }
            // เวลาปฏิบัติราชการ: ส / ลาเช้า / ลาบ่าย / ล / ร / ข / การลา
            // แสดงเฉพาะแถวของตนเอง (ผู้ดูแลปฏิทินดูได้ทุกแถว)
            $leave = null;                                // การลาตามแผน (ลก / ลป / ลพ) — มีแล้วไม่แสดงการลาจากไฟล์ซ้ำ
            foreach ($ids as $cid) { if (($codes[$cid]['kind'] ?? '') === 'leave') { $leave = $codes[$cid]; } }
            $as = $uid && ($mine || $isAdmin) ? att_status($att[$uid][$d] ?? null, $field, $trips[$uid][$d] ?? null, $leave !== null) : null;
            if ($as && $as['code'] === 'ส') { $lateN++; }
            if ($as && $as['code'] === 'ข') { $absentN++; }
            if ($leave) { $leaveN++; }
            if ($hasDuty) { $dutyN++; }
            if ($hasGuard) { $guardN++; }
            $title = implode(' + ', array_filter(array_merge(
                array_map(fn($cid) => in_array($codes[$cid]['kind'], ['field', 'leave'], true) ? $codes[$cid]['code'] . ($codes[$cid]['name'] !== $codes[$cid]['code'] ? ' (' . $codes[$cid]['name'] . ')' : '') : '', $ids),
                [$hasDuty ? 'เวรสำนักงาน' : '', $hasGuard ? 'เวรศาลากลาง' : '', $as ? $as['title'] : '']))); ?>
            <td class="text-center plan-cell<?= $w === 0 || $w === 6 || isset($hol[$d]) ? ' we' : '' ?><?= $date === $today ? ' today' : '' ?><?= $first ? ' has' : '' ?>"
                <?= $first ? 'style="--c:' . h($first['color']) . '"' : '' ?><?= $title !== '' ? ' title="' . h($d . ' ' . thai_month_long($m) . ': ' . $title) . '"' : '' ?>>
              <?php foreach ($ids as $cid): if (($codes[$cid]['kind'] ?? '') === 'field'): ?><span class="pc"><?= h($codes[$cid]['code']) ?></span><?php endif; endforeach; ?>
              <?php if ($leave): ?><span class="pc-leave" style="--lc:<?= h($leave['color']) ?>"><?= h($leave['name']) ?></span><?php endif; ?>
              <?php if ($hasDuty): ?><span class="pc-duty">เวร</span><?php endif; ?>
              <?php if ($hasGuard): ?><span class="pc-guard">*</span><?php endif; ?>
              <?php if ($as): if (!empty($as['certifiable']) && $mine): ?><button type="button" class="att-chip <?= $as['cls'] ?>" data-att-certify data-date="<?= $date ?>" data-kind="<?= $as['cls'] === 'att-pending' ? 'ลงเวลาไม่ครบ' : 'ขาดราชการ (ไม่ได้ลงเวลา)' ?>"><?= h($as['code']) ?></button>
              <?php elseif ($as['cls'] === 'att-leave'): ?><span class="pc-leave" style="--lc:<?= h($as['color'] ?? '#64748b') ?>"><?= h($as['code']) ?></span>
              <?php else: ?><span class="att-chip <?= $as['cls'] ?>"><?= h($as['code']) ?></span><?php endif; endif; ?>
            </td>
          <?php endfor; ?>
          <?php foreach ($fieldCodes as $cid => $c): ?><td class="text-center plan-sumv"><?= !empty($sum[$cid]) ? $sum[$cid] : '' ?></td><?php endforeach; ?>
          <td class="text-center plan-sumv"><?= $dutyN ?: '' ?></td>
          <td class="text-center plan-sumv"><?= $guardN ?: '' ?></td>
          <td class="text-center plan-sumv" style="color:#b45309"><?= $lateN ?: '' ?></td>
          <td class="text-center plan-sumv" style="color:#dc2626"><?= $absentN ?: '' ?></td>
          <td class="text-center plan-sumv" style="color:#0d9488"><?= $leaveN ?: '' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$people): ?><tr><td colspan="<?= $days + count($fieldCodes) + 7 ?>" class="text-center text-muted py-4">ยังไม่มีรายชื่อในแผน</td></tr><?php endif; ?>
      </tbody>
      <?php if ($people): ?>
      <tfoot>
        <tr class="plan-total">
          <td></td><td class="plan-name">ออกสนาม (คน)</td>
          <?php for ($d = 1; $d <= $days; $d++): $w = (int)date('w', strtotime(sprintf('%s-%02d', $ym, $d))); ?>
            <td class="text-center<?= $w === 0 || $w === 6 || isset($hol[$d]) ? ' we' : '' ?>"><?= $dayField[$d] ?: '' ?></td>
          <?php endfor; ?>
          <td colspan="<?= count($fieldCodes) + 5 ?>"></td>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
  <div class="card-footer small plan-legend">
    <?php foreach ($fieldCodes as $c): ?><span class="me-3 text-nowrap"><span class="plan-chip" style="--c:<?= h($c['color']) ?>"><?= h($c['code']) ?></span> <?= h($c['name'] !== $c['code'] ? $c['name'] : '') ?></span><?php endforeach; ?>
    <span class="me-3 text-nowrap"><span class="pc-duty">เวร</span> เวรสำนักงาน (จากปฏิทิน)</span>
    <?php if ($hol): ?><div class="mb-1"><i class="bi bi-flag-fill text-danger"></i> วันหยุด: <?= h(implode(' · ', array_map(fn($d, $n) => $d . ' ' . $n, array_keys($hol), $hol))) ?></div><?php endif; ?>
    <span class="me-3 text-nowrap"><span class="pc-guard">*</span> <?= h($codes[$guardId]['name'] ?? 'เวรศาลากลาง') ?></span>
    <?php foreach (plan_leave_codes($codes) as $c): ?><span class="me-3 text-nowrap"><span class="pc-leave" style="--lc:<?= h($c['color']) ?>"><?= h($c['name']) ?></span> (พิมพ์ในช่อง: <?= h($c['code']) ?>)</span><?php endforeach; ?>
    <div class="mt-1">เวลาปฏิบัติราชการ<?= $isAdmin ? '' : ' (แสดงเฉพาะของคุณ)' ?><?= $attAt ? ' (ข้อมูล ณ ' . h(thai_date(substr($attAt, 0, 10)) . ' ' . substr($attAt, 11, 5)) . ' น.)' : ' (ยังไม่ได้นำเข้า)' ?>:
      <span class="me-2 text-nowrap"><span class="att-chip att-late">ส</span> สาย</span>
      <span class="me-2 text-nowrap"><span class="att-chip att-half">ลาเช้า</span>/<span class="att-chip att-half">ลาบ่าย</span></span>
      <span class="me-2 text-nowrap"><span class="att-chip att-pending">ล</span> ลงเวลาไม่ครบ (เจ้าของคลิกเพื่อรับรอง)</span>
      <span class="me-2 text-nowrap"><span class="att-chip att-cert">ล</span> รับรองการมาปฏิบัติราชการ</span>
      <span class="me-2 text-nowrap"><span class="att-chip att-trip">ร</span> ไปราชการ</span>
      <span class="me-2 text-nowrap"><span class="att-chip att-absent">ข</span> ขาดราชการ (เจ้าของคลิกเพื่อรับรอง เมื่อทำใบรับรองแล้ว)</span>
      <span class="me-2 text-nowrap">การลาตามไฟล์แสดงชื่อเต็มเหมือนการลาในแผน (เช่น <span class="pc-leave" style="--lc:#db2777">ลาป่วย</span>)</span></div>
    <?php if (!empty($plan['note'])): ?><div class="mt-2"><b>หมายเหตุ:</b> <?= nl2br(h($plan['note'])) ?></div><?php endif; ?>
  </div>
</div>
<style>
  .plan-scroll { max-height: 78vh; }
  .plan-grid { font-size: .82rem; white-space: nowrap; }
  .plan-grid th, .plan-grid td { padding: .2rem .25rem; }
  .plan-grid thead th { position: sticky; top: 0; z-index: 2; background: var(--bs-body-bg); }
  .plan-grid thead tr:nth-child(2) th { top: 1.65rem; }
  .plan-grid .plan-name { position: sticky; left: 0; z-index: 1; background: var(--bs-body-bg); min-width: 180px; }
  .plan-grid thead .plan-name { z-index: 3; }
  .plan-day, .plan-wd { min-width: 2.4rem; }
  .plan-grid .we { background-color: #f1f5f9; }
  .plan-hol { font-size: .55rem; color: #fecaca; margin-left: 1px; vertical-align: top; }
  .plan-grid th.today, .plan-grid td.today { box-shadow: inset 0 0 0 2px #f59e0b; }
  .plan-cell.has { background: color-mix(in srgb, var(--c) 16%, white); color: color-mix(in srgb, var(--c) 85%, black); font-weight: 600; }
  .plan-cell .pc + .pc::before { content: ' '; }
  .pc-duty { display: inline-block; font-size: .68rem; padding: 0 .25rem; border-radius: .25rem; background: #dcfce7; color: #15803d; font-weight: 600; }
  .pc-guard { color: #dc2626; font-weight: 700; font-size: 1rem; line-height: 1; }
  .pc-leave { display: inline-block; background: var(--lc); color: #fff; border-radius: 4px; padding: 0 3px; font-size: .68rem; font-weight: 600; line-height: 1.35; white-space: nowrap; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  .plan-sum { color: var(--c); }
  .plan-sumv { font-weight: 600; background: #f8fafc; }
  .plan-sum-head { background: #f8fafc !important; }
  tr.plan-me td { background-color: #fffbeb; }
  tr.plan-me td.plan-cell.has { background: color-mix(in srgb, var(--c) 22%, #fffbeb); }
  tr.plan-me .plan-name { font-weight: 700; background: #fffbeb; }
  .plan-total td { font-weight: 600; background: #f8fafc; }
  .plan-chip { display: inline-block; padding: 0 .4rem; border-radius: .3rem; font-weight: 600; color: var(--c); background: color-mix(in srgb, var(--c) 16%, white); }
  /* โทนเดียวกับปฏิทินรายเดือน (จอเท่านั้น): หัววันฟ้า · เสาร์-อาทิตย์เทา · วันนี้ชมพู · แถวของฉันชมพูอ่อน */
  @media screen {
    .plan-grid thead th:not(.plan-sum):not(.plan-sum-head) { background: #5cc4dd; color: #fff; border-color: rgba(255, 255, 255, .35); }
    .plan-grid thead th.we { background: #a9b7c6 !important; }
    .plan-grid thead th.today { background: #db2777 !important; box-shadow: none; }
    .plan-grid td.we { background-color: #f4f6f9; }
    .plan-grid td.today { box-shadow: inset 2px 0 0 #db2777, inset -2px 0 0 #db2777; background-color: #fdf2f8; }
    .plan-grid td.plan-cell.has.today { background: color-mix(in srgb, var(--c) 16%, #fdf2f8); }
    tr.plan-me td { background-color: #fdf2f8; }
    tr.plan-me td.plan-cell.has { background: color-mix(in srgb, var(--c) 22%, #fdf2f8); }
    tr.plan-me .plan-name { background: #fdf2f8; color: #be185d; }
  }
  @media print {
    @page { size: A4 landscape; margin: 8mm; }
    .plan-scroll { max-height: none; overflow: visible; }
    .plan-grid { font-size: 7pt; }
    .plan-grid th, .plan-grid td { padding: 1px 2px; }
    .plan-grid thead th, .plan-grid .plan-name { position: static; }
    .plan-day, .plan-wd { min-width: 0; }
    .plan-grid .plan-name { min-width: 0; }
    .plan-print-title { font-size: 11pt; text-align: center; margin: 0 0 6px; }
    .plan-card { box-shadow: none !important; border: 0; }
    .plan-cell.has, .plan-grid .we, .pc-duty, .plan-chip { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    tr.plan-me td, tr.plan-me .plan-name { background: transparent; font-weight: normal; }
  }
</style>
<form method="post" id="attCertForm" class="d-none"><?= csrf_field() ?><input type="hidden" name="action" value="att_certify"><input type="hidden" name="date"></form>
<script>
// เจ้าของคลิก "ข" / "ล" สีแดง (ลงเวลาไม่ครบ) → ยืนยันว่าทำใบรับรองแล้ว → เปลี่ยนเป็น "ล" รับรองการมาปฏิบัติราชการ
document.querySelectorAll('[data-att-certify]').forEach(b => b.addEventListener('click', () => {
  if (!confirm('วันที่ ' + b.dataset.date.split('-').reverse().join('/') + ' ' + b.dataset.kind + '\nทำใบรับรองการมาปฏิบัติราชการแล้ว — เปลี่ยนเป็น "รับรองการมาปฏิบัติราชการ (ล)"?')) { return; }
  const f = document.getElementById('attCertForm');
  f.date.value = b.dataset.date;
  f.submit();
}));
</script>
<?php require __DIR__ . '/footer.php'; ?>
