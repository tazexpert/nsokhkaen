<?php
/** สรุปการยืมรายประเภท (คลิกจากการ์ด "สรุปการยืม" หน้าครุภัณฑ์): ยอดตามรุ่น (คลิกตัวเลข → รายการครุภัณฑ์) · ผู้ยืม/ผู้ถือครอง */
require_once __DIR__ . '/bootstrap.php';
require_module(INV_MODULE, 'admin');   // รายละเอียดผู้ยืม: เฉพาะผู้ดูแล
$groups = eq_loan_groups();
$gi = int_param('g');
if (!isset($groups[$gi])) {
    redirect('equipment');
}
$g = $groups[$gi];
$pct = fn(int $n, int $t) => $t ? round($n / $t * 100) : 0;
$listHref = 'equipment?' . http_build_query($g['filter']) . '#list';
// ลิงก์ตัวเลข → รายการครุภัณฑ์ (กรองตามประเภท + รุ่น + สถานะการยืม)
$numLink = function (int $n, string $loan = '', ?string $model = null, string $cls = '') use ($g): string {
    if (!$n) {
        return '<span class="text-muted">0</span>';
    }
    $href = 'equipment?' . http_build_query(array_filter($g['filter'] + ['model' => $model, 'loan' => $loan])) . '#list';
    return '<a href="' . h($href) . '" class="num-link ' . $cls . '">' . number_format($n) . '</a>';
};
$who = $g['hold'] ? 'ผู้ถือครอง/ผู้ยืม' : 'ผู้ยืม';

$pageTitle = 'สรุปการยืม ' . $g['label'];
$pageActions = '<a href="equipment" class="btn btn-light"><i class="bi bi-arrow-left"></i> ครุภัณฑ์</a>'
    . '<a href="' . h($listHref) . '" class="btn btn-outline-primary"><i class="bi bi-list-ul"></i> รายการครุภัณฑ์กลุ่มนี้</a>'
    . '<button type="button" class="btn btn-outline-secondary" onclick="print()"><i class="bi bi-printer"></i> พิมพ์</button>';
require __DIR__ . '/header.php';
?>
<ul class="nav nav-pills mb-3 no-print">
  <?php foreach ($groups as $i => $x): ?>
    <li class="nav-item"><a class="nav-link<?= $i === $gi ? ' active' : '' ?>" href="equipment_group?g=<?= $i ?>"><?= h($x['label']) ?>
      <span class="badge <?= $i === $gi ? 'text-bg-light' : 'text-bg-secondary' ?> ms-1"><?= (int)$x['borrowed'] ?>/<?= (int)$x['total'] ?></span></a></li>
  <?php endforeach; ?>
</ul>

<div class="row g-3 mb-4" data-reveal>
  <?php foreach ([[$g['verb'], $g['borrowed'], 'primary', 'bi-box-arrow-up-right', 'borrowed'], ['คงเหลือ', $g['available'], 'success', 'bi-check-circle', 'available'],
                  ['ทั้งหมด', $g['total'], 'dark', 'bi-collection', ''], ['เสีย/รอจำหน่าย', $g['other'], 'secondary', 'bi-tools', 'other']] as $k => [$lbl, $n, $c, $ic, $lk]): ?>
  <div class="col-6 col-lg-3 reveal-item" style="--d:<?= $k * 70 ?>ms">
    <div class="card h-100"><div class="card-body p-3">
      <div class="small text-muted"><i class="bi <?= $ic ?> text-<?= $c ?>"></i> <?= $lbl ?></div>
      <div class="fs-3 fw-bold"><?= $numLink($n, $lk, null, 'text-' . $c) ?></div>
      <?php if ($k < 2): ?><span class="bar-track d-block"><span class="bar-fill<?= $k ? ' grp-ok' : '' ?>" style="width:<?= $pct($n, $g['total']) ?>%"></span></span>
        <div class="small text-muted mt-1"><?= $pct($n, $g['total']) ?>% ของทั้งหมด</div><?php endif; ?>
    </div></div>
  </div>
  <?php endforeach; ?>
</div>

<div class="card mb-4">
  <div class="card-header"><strong><i class="bi <?= h($g['icon']) ?>"></i> แยกตามรุ่น (<?= count($g['models']) ?> รุ่น)</strong></div>
  <div class="table-responsive">
    <table class="table align-middle mb-0" data-reveal>
      <thead><tr><th style="width:64px"></th><th>รุ่น</th><th class="text-center">ปีงบ</th><th class="text-center">ทั้งหมด</th><th class="text-center text-primary"><?= $g['verb'] ?></th>
        <th class="text-center text-success">คงเหลือ</th><th class="text-center text-secondary">เสีย/รอจำหน่าย</th><th style="width:22%">สัดส่วน<?= $g['hold'] ? 'การถือครอง' : 'การยืม' ?></th></tr></thead>
      <tbody>
      <?php foreach ($g['models'] as $name => $m): ?>
        <tr>
          <td class="py-1"><?= eq_thumb($m['image'], 52, $g['label'], $name) ?></td>
          <td><?= h($name) ?></td>
          <td class="text-center"><?= $m['fy'] ?: '-' ?></td>
          <td class="text-center fw-semibold"><?= $numLink($m['total'], '', $name) ?></td>
          <td class="text-center"><?= $numLink($m['borrowed'], 'borrowed', $name) ?></td>
          <td class="text-center"><?= $numLink($m['available'], 'available', $name, 'text-success') ?></td>
          <td class="text-center"><?= $numLink($m['other'], 'other', $name, 'text-secondary') ?></td>
          <td><div class="d-flex align-items-center gap-2"><span class="bar-track"><span class="bar-fill" style="width:<?= $pct($m['borrowed'], $m['total']) ?>%"></span></span>
            <span class="small text-muted" style="width:3em"><?= $pct($m['borrowed'], $m['total']) ?>%</span></div></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$g['models']): ?><tr><td colspan="8" class="text-center text-muted py-4">ยังไม่มีครุภัณฑ์ในกลุ่มนี้</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card mb-4">
  <div class="card-header"><strong><i class="bi bi-person-fill text-primary"></i> <?= $who ?> (<?= count($g['loans']) ?>)</strong>
    <span class="small text-muted ms-2">เรียงตามกำหนดคืนใกล้ที่สุดก่อน<?= $g['hold'] ? ' · ผู้ถือครองไม่มีกำหนดคืน' : '' ?></span></div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr><th style="width:3em">#</th><th><?= $who ?></th><th colspan="2">รุ่น</th><th>เลขครุภัณฑ์</th><th>เลขที่หนังสือ e-office</th><th>กำหนดคืน</th></tr></thead>
      <tbody>
      <?php foreach ($g['loans'] as $i => $l): ?>
        <tr class="<?= $l['over'] ? 'table-danger' : '' ?>">
          <td><?= $i + 1 ?></td>
          <td><?= h($l['name']) ?><?= $g['hold'] && !$l['loan_id'] ? ' <span class="badge text-bg-light border fw-normal">ผู้ถือครอง</span>' : '' ?></td>
          <td class="py-1" style="width:48px"><?= eq_thumb($l['image'], 36, $g['label'], $l['asset'] . ' · ' . $l['model']) ?></td>
          <td class="small"><?= h($l['model']) ?></td>
          <td class="font-monospace small"><a href="equipment_view?id=<?= $l['equipment_id'] ?>" class="text-decoration-none"><?= h($l['asset']) ?></a></td>
          <td class="text-nowrap"><?= $l['loan_id'] ? '<a href="loan_view?id=' . $l['loan_id'] . '">' . h($l['ref']) . '</a>' : '<span class="text-muted">-</span>' ?></td>
          <td class="text-nowrap"><?= $l['due'] ? h(thai_date($l['due'])) : '<span class="text-muted">-</span>' ?><?= $l['over'] ? ' <span class="badge text-bg-danger">เกินกำหนด</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$g['loans']): ?><tr><td colspan="7" class="text-center text-muted py-4">ยังไม่มี<?= $who ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<style>
.num-link{text-decoration:none;font-weight:600;border-bottom:1px dashed currentColor}
.num-link:hover{border-bottom-style:solid}
.bar-fill.grp-ok{background:linear-gradient(90deg,#2ed8b6,#59e0c5)}
@media print{.nav-pills{display:none}}
</style>
<?php require __DIR__ . '/footer.php'; ?>
