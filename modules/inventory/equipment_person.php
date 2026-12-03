<?php
/**
 * สรุปครุภัณฑ์รายบุคคล (คลิกชื่อบุคคลในระบบครุภัณฑ์ — inv_person_link())
 *   ถือครอง = ครุภัณฑ์ที่กำหนดผู้ถือครอง (assigned_user_id) · ยืมอยู่ = ใบยืมสถานะ "ยืมอยู่" ของผู้ยืม
 */
require_once __DIR__ . '/bootstrap.php';
$me = require_module(INV_MODULE);
$uid = int_param('u') ?: (int)$me['id'];
if ($uid !== (int)$me['id'] && !user_can(INV_MODULE, 'admin')) {   // ผู้ดูแลดูได้ทุกคน · เจ้าหน้าที่ดูได้เฉพาะของตนเอง
    redirect('equipment');
}
$st = db()->prepare('SELECT id, username, full_name, position, photo, sort_order FROM core_users WHERE id = ?');
$st->execute([$uid]);
$person = $st->fetch();
if (!$person) {
    redirect('equipment');
}
$today = date('Y-m-d');
$eqCols = 'e.id, e.asset_no, e.brand, e.model, e.serial_number, e.fiscal_year, e.status, e.image_path, t.name AS type_name';

// ถือครอง
$st = db()->prepare("SELECT $eqCols FROM inv_equipment e LEFT JOIN inv_equipment_types t ON t.id = e.type_id
                     WHERE e.assigned_user_id = ? ORDER BY t.sort_order, t.id, e.brand, e.model, e.asset_no");
$st->execute([$uid]);
$holds = $st->fetchAll();

// ยืมอยู่ (จัดกลุ่มตามใบยืม)
$st = db()->prepare("SELECT l.id AS loan_id, l.doc_no, l.start_date, l.due_date, l.purpose,
                            li.item_name, li.brand_model, li.asset_no AS li_asset, li.equipment_id, $eqCols
                     FROM inv_loans l JOIN inv_loan_items li ON li.loan_id = l.id
                     LEFT JOIN inv_equipment e ON e.id = li.equipment_id
                     LEFT JOIN inv_equipment_types t ON t.id = e.type_id
                     WHERE l.borrower_id = ? AND l.status = 'borrowed' ORDER BY l.due_date, l.id, li.sort_order, li.id");
$st->execute([$uid]);
$loans = [];
foreach ($st->fetchAll() as $r) {
    $loans[$r['loan_id']] ??= ['ref' => loan_ref($r), 'start' => $r['start_date'], 'due' => $r['due_date'], 'purpose' => $r['purpose'],
                               'over' => $r['due_date'] < $today, 'items' => []];
    $loans[$r['loan_id']]['items'][] = $r;
}
// นับเฉพาะครุภัณฑ์ในทะเบียน (ไม่นับอุปกรณ์ประกอบ เช่น เมาส์ สายชาร์จ)
$nEq = fn(array $l) => count(array_filter($l['items'], fn($r) => $r['equipment_id']));
$nBorrow = array_sum(array_map($nEq, $loans));
$nOver = array_sum(array_map(fn($l) => $l['over'] ? $nEq($l) : 0, $loans));

// การ์ดครุภัณฑ์ 1 ชิ้น
$eqCard = function (array $e, int $k) {
    $id = (int)($e['equipment_id'] ?? $e['id']);
    $name = $id ? eq_model_name($e) : trim($e['item_name'] . ' ' . $e['brand_model']);
    $asset = $id ? $e['asset_no'] : ($e['li_asset'] ?? '');
    $type = $id ? ($e['type_name'] ?? '') : 'ไม่อยู่ในทะเบียนครุภัณฑ์';
    ob_start(); ?>
    <div class="pc-item reveal-item" style="--d:<?= min($k, 12) * 50 ?>ms">
      <?= eq_thumb($e['image_path'] ?? null, 64, $type, $name) ?>
      <div class="min-w-0 flex-grow-1">
        <?php if ($id): ?><a href="equipment_view?id=<?= $id ?>" class="pc-name stretched-link"><?= h($name) ?></a>
        <?php else: ?><span class="pc-name"><?= h($name) ?></span><?php endif; ?>
        <div class="small text-muted text-truncate"><?= h($type) ?></div>
        <div class="small mt-1 d-flex flex-wrap gap-1 align-items-center">
          <?php if ($asset): ?><span class="pc-asset font-monospace"><?= h($asset) ?></span><?php endif; ?>
          <?php if ($id && $e['status'] !== 'normal'): ?><?= eq_status_badge($e['status']) ?><?php endif; ?>
          <?php if (!empty($e['fiscal_year'])): ?><span class="text-muted">ปีงบ <?= (int)$e['fiscal_year'] ?></span><?php endif; ?>
        </div>
      </div>
    </div>
    <?php return ob_get_clean();
};

$pageTitle = 'ครุภัณฑ์ของ ' . $person['full_name'];
$pageActions = '<a href="equipment" class="btn btn-light"><i class="bi bi-arrow-left"></i> ครุภัณฑ์</a>'
    . '<button type="button" class="btn btn-outline-secondary" onclick="print()"><i class="bi bi-printer"></i> พิมพ์</button>';
require __DIR__ . '/header.php';
?>
<div class="pc-hero mb-4">
  <?= user_avatar($person, 84, 'pc-avatar') ?>
  <div class="min-w-0 flex-grow-1">
    <div class="pc-hero-name"><?= h($person['full_name']) ?></div>
    <?php foreach (staff_position_lines($person) as $p): ?><div class="pc-hero-pos"><?= h($p) ?></div><?php endforeach; ?>
  </div>
  <div class="pc-stats" data-reveal>
    <?php foreach ([['ถือครอง', count($holds), 'bi-pc-display', '#hold'], ['ยืมอยู่', $nBorrow, 'bi-box-arrow-up-right', '#borrow'],
                    ['เกินกำหนด', $nOver, 'bi-exclamation-triangle', '#borrow']] as $k => [$lbl, $n, $ic, $href]): ?>
    <a href="<?= $href ?>" class="pc-stat reveal-item<?= $k === 2 && $n ? ' is-over' : '' ?>" style="--d:<?= $k * 80 ?>ms">
      <span class="pc-stat-n"><?= number_format($n) ?></span><span class="pc-stat-l"><i class="bi <?= $ic ?>"></i> <?= $lbl ?></span>
    </a>
    <?php endforeach; ?>
  </div>
</div>

<div class="card mb-4 pc-sec" id="hold" style="--sc:#2563eb">
  <div class="card-header"><strong><i class="bi bi-pc-display"></i> ครุภัณฑ์ที่ถือครอง</strong> <span class="badge rounded-pill pc-badge ms-1"><?= count($holds) ?></span></div>
  <div class="card-body">
    <?php if ($holds): ?>
    <div class="pc-grid" data-reveal><?php foreach ($holds as $k => $e) { echo $eqCard($e, $k); } ?></div>
    <?php else: ?><div class="text-center text-muted py-3">ไม่มีครุภัณฑ์ที่ถือครอง</div><?php endif; ?>
  </div>
</div>

<div class="card mb-4 pc-sec" id="borrow" style="--sc:#ea580c">
  <div class="card-header"><strong><i class="bi bi-box-arrow-up-right"></i> ครุภัณฑ์ที่ยืมอยู่</strong> <span class="badge rounded-pill pc-badge ms-1"><?= $nBorrow ?></span></div>
  <div class="card-body">
    <?php if ($loans): $k = 0; ?>
    <?php foreach ($loans as $lid => $l): ?>
    <section class="pc-loan<?= $l['over'] ? ' is-over' : '' ?>">
      <div class="pc-loan-head">
        <a href="loan_view?id=<?= (int)$lid ?>" class="fw-semibold"><i class="bi bi-file-earmark-text"></i> <?= h($l['ref']) ?></a>
        <span class="small text-muted">ยืม <?= h(thai_date($l['start'])) ?> · กำหนดคืน <strong class="<?= $l['over'] ? 'text-danger' : '' ?>"><?= h(thai_date($l['due'])) ?></strong></span>
        <?php if ($l['over']): ?><span class="badge text-bg-danger">เกินกำหนด</span><?php endif; ?>
        <?php if ($l['purpose']): ?><span class="small text-muted text-truncate pc-purpose">· <?= h($l['purpose']) ?></span><?php endif; ?>
      </div>
      <div class="pc-grid" data-reveal><?php foreach ($l['items'] as $e) { echo $eqCard($e, $k++); } ?></div>
    </section>
    <?php endforeach; ?>
    <?php else: ?><div class="text-center text-muted py-3">ไม่มีครุภัณฑ์ที่ยืมอยู่</div><?php endif; ?>
  </div>
</div>
<style>
.pc-hero{display:flex;flex-wrap:wrap;align-items:center;gap:1.1rem;padding:1.25rem 1.4rem;border-radius:18px;color:#fff;
  background:linear-gradient(135deg,#2563eb,#7c3aed);box-shadow:0 8px 22px rgba(37,99,235,.28)}
.pc-hero .pc-avatar{border:3px solid rgba(255,255,255,.85);box-shadow:0 4px 12px rgba(0,0,0,.18);background:#fff;object-fit:cover}
.pc-hero .avatar-empty{color:#7c3aed}
.pc-hero-name{font-size:1.35rem;font-weight:700;line-height:1.3}
.pc-hero-pos{opacity:.9;font-size:.92rem}
.pc-stats{display:flex;gap:.6rem;flex-wrap:wrap}
.pc-stat{min-width:100px;padding:.55rem .9rem;border-radius:14px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.3);color:#fff;text-decoration:none;text-align:center}
.pc-stat:hover{color:#fff;background:rgba(255,255,255,.26)}
.pc-stat.is-over{background:#dc2626;border-color:#fecaca}
.pc-stat-n{display:block;font-size:1.7rem;font-weight:700;line-height:1.1}
.pc-stat-l{font-size:.82rem;opacity:.95}
.pc-sec{border-top:4px solid var(--sc);border-radius:14px;overflow:hidden}
.pc-sec .card-header strong{color:var(--sc)}
.pc-badge{background:var(--sc);color:#fff}
.pc-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:.65rem}
.pc-item{position:relative;display:flex;gap:.75rem;align-items:center;padding:.6rem .75rem;border-radius:14px;
  border:1px solid color-mix(in srgb,var(--sc) 25%,#fff);background:linear-gradient(135deg,color-mix(in srgb,var(--sc) 7%,#fff),#fff);transition:transform .15s,box-shadow .15s}
.pc-item:hover{transform:translateY(-2px);box-shadow:0 6px 16px color-mix(in srgb,var(--sc) 20%,transparent)}
.pc-item .eq-thumb{position:relative;z-index:2}
.pc-name{display:block;font-weight:700;color:color-mix(in srgb,var(--sc) 70%,#000);text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pc-asset{padding:0 .4rem;border-radius:6px;background:#f1f5f9;color:#334155}
.pc-loan+.pc-loan{margin-top:1rem;padding-top:1rem;border-top:1px dashed var(--bs-border-color,#e5e7eb)}
.pc-loan-head{display:flex;flex-wrap:wrap;align-items:center;gap:.4rem .75rem;margin-bottom:.6rem}
.pc-loan-head a{text-decoration:none}
.pc-purpose{max-width:100%}
.pc-loan.is-over .pc-item{border-color:#fca5a5;background:#fef2f2}
@media (prefers-reduced-motion:reduce){.pc-item{transition:none}.pc-item:hover{transform:none}}
@media print{.pc-hero{box-shadow:none;-webkit-print-color-adjust:exact;print-color-adjust:exact}.pc-item{break-inside:avoid}.pc-item:hover{transform:none;box-shadow:none}}
</style>
<?php require __DIR__ . '/footer.php'; ?>
