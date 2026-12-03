<?php
/**
 * งานของฉัน: กิจกรรม/หลักฐานที่ได้รับมอบ (ทุกปีงบประมาณ/รอบ ที่ยังไม่อนุมัติ + ที่อนุมัติแล้วในรอบปัจจุบัน) เรียงตามวันที่ต้องส่ง
 *   + งานที่รอฉันตรวจ (เป็นผู้ตรวจงาน · ผู้ปฏิบัติส่งแล้ว ยังไม่ตรวจผ่าน)
 *   + งานที่รอฉันอนุมัติข้อมูล (เป็นผู้อนุมัติข้อมูล · ตรวจสอบผ่านแล้ว / ส่งแล้วถ้าไม่มีผู้ตรวจงาน)
 */
require_once __DIR__ . '/bootstrap.php';
$me = require_module(KPI_MODULE);
$myId = (int)$me['id'];
[$fy, $round] = kpi_period_of(date('Y-m-d'));
// ตัวชี้วัดที่เป็นผู้ปฏิบัติ (ทั้งระดับตัวชี้วัด หรือระบุรายกิจกรรม)
$st = db()->prepare('SELECT DISTINCT i.id FROM kpi_indicators i
    LEFT JOIN kpi_indicator_users iu ON iu.indicator_id = i.id AND iu.user_id = ?
    LEFT JOIN kpi_activities a ON a.indicator_id = i.id LEFT JOIN kpi_activity_users au ON au.activity_id = a.id AND au.user_id = ?
    WHERE iu.user_id IS NOT NULL OR au.user_id IS NOT NULL');
$st->execute([$myId, $myId]);
$ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
if (kpi_has_checkers()) {      // ตัวชี้วัดที่เป็นผู้ตรวจงาน
    $st = db()->prepare('SELECT indicator_id FROM kpi_indicator_checkers WHERE user_id = ?
        UNION SELECT a.indicator_id FROM kpi_activity_checkers ac JOIN kpi_activities a ON a.id = ac.activity_id WHERE ac.user_id = ?');
    $st->execute([$myId, $myId]);
    $ids = array_values(array_unique(array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)))));
}
if (kpi_has_approvers()) {     // ตัวชี้วัดที่เป็นผู้อนุมัติข้อมูล
    $st = db()->prepare('SELECT indicator_id FROM kpi_indicator_approvers WHERE user_id = ?
        UNION SELECT a.indicator_id FROM kpi_activity_approvers aa JOIN kpi_activities a ON a.id = aa.activity_id WHERE aa.user_id = ?');
    $st->execute([$myId, $myId]);
    $ids = array_values(array_unique(array_merge($ids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)))));
}
$indUsers = kpi_indicator_users($ids);
$indCheckers = kpi_indicator_checkers($ids);
$indApprovers = kpi_indicator_approvers($ids);
$items = [];
foreach ($ids as $iid) {
    $ind = kpi_get($iid);
    foreach (kpi_structure($iid, $indUsers[$iid] ?? [], $indCheckers[$iid] ?? [], $indApprovers[$iid] ?? []) as $l) {
        foreach ($l['activities'] as $a) {
            $current = (int)$ind['fiscal_year'] === $fy && (int)$ind['round_no'] === $round;
            if (in_array($myId, $a['users'], true) && ($a['status'] !== 'done' || $current)) {
                $items[] = $a + ['ind' => $ind, 'level_no' => $l['level_no'], 'as_checker' => false, 'as_approver' => false];
            } elseif (in_array($myId, $a['checkers'], true) && $a['status'] === 'submitted' && !$a['checked']) {
                $items[] = $a + ['ind' => $ind, 'level_no' => $l['level_no'], 'as_checker' => true, 'as_approver' => false];
            } elseif (in_array($myId, $a['approvers'], true) && $a['awaiting']) {
                $items[] = $a + ['ind' => $ind, 'level_no' => $l['level_no'], 'as_checker' => false, 'as_approver' => true];
            }
        }
    }
}
// รอฉันตรวจ/อนุมัติ → ยังไม่ส่ง (ตามวันที่ต้องส่ง · ไม่ระบุวันไว้ท้าย) → ส่งแล้ว → อนุมัติแล้ว
$rank = ['pending' => 1, 'submitted' => 2, 'done' => 3];
$rk = fn($a) => $a['as_checker'] || $a['as_approver'] ? 0 : $rank[$a['status']];
usort($items, fn($a, $b) => [$rk($a), $a['due_date'] ?? '9999', $a['id']] <=> [$rk($b), $b['due_date'] ?? '9999', $b['id']]);

$pageTitle = 'งานของฉัน';
$active = 'mine';
require __DIR__ . '/header.php';
?>
<div class="card">
  <div class="card-header"><strong><i class="bi bi-person-check"></i> กิจกรรม/หลักฐานที่ได้รับมอบ (<?= count($items) ?>)</strong></div>
  <div class="list-group list-group-flush" data-reveal>
    <?php foreach ($items as $i => $a): ?>
      <a href="indicator?id=<?= (int)$a['indicator_id'] ?>#act-<?= (int)$a['id'] ?>" class="list-group-item list-group-item-action d-flex gap-3 align-items-center reveal-item" style="--d:<?= min($i, 10) * 40 ?>ms">
        <div class="text-nowrap" style="min-width:7.5rem"><?= $a['as_checker'] ? '<span class="badge text-bg-info"><i class="bi bi-search"></i> รอฉันตรวจ</span>' : ($a['as_approver'] ? '<span class="badge text-bg-success"><i class="bi bi-patch-check"></i> รอฉันอนุมัติข้อมูล</span>' : kpi_status_badge($a)) ?>
          <div class="small text-muted mt-1"><?= $a['due_date'] ? 'ส่งภายใน ' . h(thai_date($a['due_date'])) : 'ไม่ระบุวันส่ง' ?></div></div>
        <div class="min-w-0"><div class="fw-semibold"><?= h(mb_strimwidth(preg_replace('/\s+/u', ' ', $a['title']), 0, 180, '…')) ?></div>
          <div class="small text-muted"><?= h(kpi_round_text((int)$a['ind']['fiscal_year'], (int)$a['ind']['round_no'], false)) ?> · ตัวชี้วัด<?= $a['ind']['code'] ? 'ที่ ' . h($a['ind']['code']) : '' ?> <?= h(mb_strimwidth($a['ind']['name'], 0, 100, '…')) ?> · ระดับ <?= (int)$a['level_no'] ?></div></div>
        <?php if ($a['status'] === 'done' && $a['score'] !== null): ?><span class="badge text-bg-primary ms-auto"><?= kpi_num($a['score']) ?> คะแนน</span><?php endif; ?>
      </a>
    <?php endforeach; ?>
    <?php if (!$items): ?><div class="list-group-item text-center text-muted py-5"><i class="bi bi-inbox fs-2 d-block mb-1"></i>ยังไม่มีกิจกรรมที่ได้รับมอบ</div><?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
