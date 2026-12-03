<?php
/**
 * สรุปการยืมรายประเภท / แท็บเล็ตรายรุ่น (คลิกจากการ์ดหน้าครุภัณฑ์)
 *   เน้น "อยู่กับใคร": การ์ดผู้ยืม/ผู้ถือครอง (รูปโปรไฟล์ + เครื่องที่ถือ + กำหนดคืน) · ยอดตามรุ่น (คลิกตัวเลข → รายการครุภัณฑ์)
 */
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
// แถบเมนู 2 ชั้น: ชั้นบน = ประเภทครุภัณฑ์ · ชั้นล่าง (เฉพาะเมื่อดูแท็บเล็ต) = แท็บเล็ตแยกตามยี่ห้อ
//   หน้ารายรุ่น (คลิกจากการ์ดแท็บเล็ตแยกตามรุ่น) → เลือกประเภทแท็บเล็ต + ยี่ห้อของรุ่นนั้น
$isTabletCtx = $g['level'] !== 'type' || preg_match('/tablet|แท็บเล็ต/iu', $g['label']);
$activeType = $g['level'] === 'type' ? $gi : array_key_first(array_filter($groups, fn($x) => $x['level'] === 'type' && $x['type_id'] === $g['type_id']));
$activeBrand = $g['level'] === 'brand' ? $gi : ($g['parent'] ?? null);
$navTypes = array_filter($groups, fn($x) => $x['level'] === 'type');
$navBrands = $isTabletCtx ? array_filter($groups, fn($x) => $x['level'] === 'brand' && $x['type_id'] === $g['type_id']) : [];

$pageTitle = 'สรุปการยืม ' . $g['label'];
$pageActions = '<a href="equipment" class="btn btn-light"><i class="bi bi-arrow-left"></i> ครุภัณฑ์</a>'
    . '<a href="' . h($listHref) . '" class="btn btn-outline-primary"><i class="bi bi-list-ul"></i> รายการครุภัณฑ์กลุ่มนี้</a>'
    . '<button type="button" class="btn btn-outline-secondary" onclick="print()"><i class="bi bi-printer"></i> พิมพ์</button>';
require __DIR__ . '/header.php';
?>
<ul class="nav nav-pills <?= $navBrands ? 'mb-2' : 'mb-3' ?> no-print">
  <?php foreach ($navTypes as $i => $x): $on = $i === $activeType; ?>
    <li class="nav-item"><a class="nav-link<?= $on ? ' active' : '' ?>" href="equipment_group?g=<?= $i ?>"><?= h($x['label']) ?>
      <span class="badge <?= $on ? 'text-bg-light' : 'text-bg-secondary' ?> ms-1"><?= (int)$x['borrowed'] ?>/<?= (int)$x['total'] ?></span></a></li>
  <?php endforeach; ?>
</ul>
<?php if ($navBrands): ?>
<ul class="nav nav-pills nav-sub mb-3 no-print">
  <li class="nav-item nav-sub-lbl"><i class="bi bi-arrow-return-right"></i> แยกตามยี่ห้อ</li>
  <?php foreach ($navBrands as $i => $x): $on = $i === $activeBrand; ?>
    <li class="nav-item"><a class="nav-link<?= $on ? ' active' : '' ?>" href="equipment_group?g=<?= $i ?>"><?= h($x['label']) ?>
      <span class="badge <?= $on ? 'text-bg-light' : 'text-bg-secondary' ?> ms-1"><?= (int)$x['borrowed'] ?>/<?= (int)$x['total'] ?></span></a></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>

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
  <div class="card-header d-flex align-items-center flex-wrap gap-2"><strong><i class="bi bi-people-fill text-primary"></i> <?= $who ?></strong></div>
  <div class="card-body">
    <?php if ($g['loans']): ?>
    <?php
    // แยกตามรุ่น (ลำดับเดียวกับตาราง "แยกตามรุ่น": รุ่นใหม่ก่อน) — ภายในรุ่น: เกินกำหนด/ใกล้ครบกำหนดก่อน
    $byModel = array_fill_keys(array_keys($g['models']), []);
    foreach ($g['loans'] as $l) {
        $byModel[$l['model']][] = $l;
    }
    $byModel = array_filter($byModel);
    $n = 0;
    ?>
    <?php foreach ($byModel as $mdl => $ls): $md = $g['models'][$mdl] ?? null; ?>
    <section class="who-model">
      <div class="who-model-head">
        <?= eq_thumb($md['image'] ?? null, 56, $g['label'], $mdl) ?>
        <div class="min-w-0">
          <div class="fw-bold text-truncate"><?= h($mdl) ?></div>
          <div class="small text-muted"><?= $g['verb'] ?> <strong class="text-primary"><?= count($ls) ?></strong><?= $md ? ' จาก ' . number_format($md['total']) . ' เครื่อง' : '' ?><?= !empty($md['fy']) ? ' · ปีงบ ' . $md['fy'] : '' ?></div>
        </div>
      </div>
      <div class="who-grid" data-reveal>
        <?php foreach ($ls as $l): ?>
        <div class="who-card reveal-item<?= $l['over'] ? ' is-over' : '' ?>" style="--d:<?= min($n++, 12) * 40 ?>ms"
           title="<?= h($l['name'] . ($l['due'] ? ' · คืน ' . thai_date($l['due']) : '') . ($l['over'] ? ' (เกินกำหนด)' : '')) ?>">
          <span class="min-w-0"><span class="d-block fw-semibold text-truncate who-name"><?= inv_person_link($l['user_id'], $l['name']) ?></span>
            <span class="d-block small text-muted text-truncate"><a href="equipment_view?id=<?= $l['equipment_id'] ?>" class="font-monospace text-reset text-decoration-none stretched-link"><?= h($l['asset']) ?></a><?php if ($l['over']): ?> <span class="badge text-bg-danger">เกินกำหนด</span><?php endif; ?></span></span>
        </div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>
    <?php else: ?><div class="text-center text-muted py-4">ยังไม่มี<?= $who ?> — ว่างทุกเครื่อง</div><?php endif; ?>
  </div>
</div>

<?php if ($g['level'] !== 'model'): /* หน้ารายรุ่น: มีรุ่นเดียว ไม่ต้องแยก */ ?>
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
<?php endif; ?>
<style>
.nav-sub{align-items:center;gap:.15rem;padding:.35rem .5rem;margin-left:1rem;border-left:3px solid var(--bs-border-color,#dee2e6);background:var(--bs-tertiary-bg,#f8f9fa);border-radius:0 10px 10px 0}
.nav-sub .nav-link{padding:.25rem .7rem;font-size:.9rem}
.nav-sub-lbl{font-size:.8rem;color:#6c757d;margin-right:.35rem}
.who-model+.who-model{margin-top:1.25rem;padding-top:1.25rem;border-top:1px solid var(--bs-border-color,#e5e7eb)}
.who-model-head{display:flex;align-items:center;gap:.75rem;margin-bottom:.65rem}
.who-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:.5rem}
.who-card{position:relative;display:flex;gap:.5rem;align-items:center;padding:.45rem .7rem;color:inherit;text-decoration:none;border:1px solid var(--bs-border-color,#e5e7eb);border-radius:14px;background:var(--bs-body-bg,#fff)}
.who-name{position:relative;z-index:2}   /* ชื่อ → หน้าบุคคล · ส่วนอื่นของการ์ด → หน้าครุภัณฑ์ */
.who-card.is-over{border-color:#fca5a5;background:#fef2f2}
.who-card:hover{color:inherit;border-color:var(--bs-primary)}
@media print{.who-grid{grid-template-columns:repeat(4,1fr)}.who-card{break-inside:avoid}.who-model{break-inside:avoid-page}}
.num-link{text-decoration:none;font-weight:600;border-bottom:1px dashed currentColor}
.num-link:hover{border-bottom-style:solid}
.bar-fill.grp-ok{background:linear-gradient(90deg,#2ed8b6,#59e0c5)}
@media print{.nav-pills{display:none}}
</style>
<?php require __DIR__ . '/footer.php'; ?>
