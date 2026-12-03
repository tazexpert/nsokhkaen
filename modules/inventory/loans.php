<?php
/** รายการยืม-คืนครุภัณฑ์ (ผู้ดูแลเห็นทุกรายการ / เจ้าหน้าที่เห็นของตนเอง) — การขออนุมัติยืมทำใน e-office */
require_once __DIR__ . '/bootstrap.php';
$me = require_module(INV_MODULE);
$pdo = db();
$isAdmin = user_can(INV_MODULE, 'admin');

$tab = $_GET['tab'] ?? 'borrowed';
$q = trim($_GET['q'] ?? '');
$where = [];
$params = [];
if (!$isAdmin) {
    $where[] = '(l.borrower_id = ? OR l.created_by = ?)';
    array_push($params, $me['id'], $me['id']);
}
$base = $where;
$baseParams = $params;
if ($q !== '') {
    $where[] = '(l.loan_no LIKE ? OR l.borrower_name LIKE ? OR l.doc_no LIKE ?
        OR EXISTS (SELECT 1 FROM inv_loan_items i WHERE i.loan_id = l.id AND (i.asset_no LIKE ? OR i.brand_model LIKE ? OR i.item_name LIKE ?)))';
    array_push($params, ...array_fill(0, 6, "%$q%"));
}
$today = date('Y-m-d');
if ($tab === 'overdue') {
    $where[] = "l.status = 'borrowed' AND l.due_date < ?";
    $params[] = $today;
} elseif (isset(LOAN_STATUS[$tab])) {
    $where[] = 'l.status = ?';
    $params[] = $tab;
}

// จำนวนในแต่ละแท็บ
$cst = $pdo->prepare('SELECT l.status, COUNT(*) n, SUM(l.status = \'borrowed\' AND l.due_date < ?) od FROM inv_loans l'
    . ($base ? ' WHERE ' . implode(' AND ', $base) : '') . ' GROUP BY l.status');
$cst->execute([$today, ...$baseParams]);
$counts = ['all' => 0, 'overdue' => 0];
foreach ($cst as $r) {
    $counts[$r['status']] = (int)$r['n'];
    $counts['all'] += (int)$r['n'];
    $counts['overdue'] += (int)$r['od'];
}

$st = $pdo->prepare('SELECT l.*, (SELECT COUNT(*) FROM inv_loan_items i WHERE i.loan_id = l.id) AS item_count,
    (SELECT GROUP_CONCAT(COALESCE(i.item_name, i.brand_model, i.asset_no) ORDER BY i.sort_order SEPARATOR ", ") FROM inv_loan_items i WHERE i.loan_id = l.id) AS item_list
    FROM inv_loans l' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY l.id DESC LIMIT 500');
$st->execute($params);
$loans = $st->fetchAll();
// รูปครุภัณฑ์ในแต่ละใบยืม (ไม่ซ้ำรูป แสดงไม่เกิน 4 รูป)
$loanImgs = [];
if ($loans) {
    $ids = implode(',', array_map(fn($l) => (int)$l['id'], $loans));
    foreach ($pdo->query("SELECT DISTINCT li.loan_id, e.image_path, CONCAT_WS(' ', e.brand, e.model) AS name FROM inv_loan_items li
        JOIN inv_equipment e ON e.id = li.equipment_id WHERE li.loan_id IN ($ids) AND e.image_path IS NOT NULL ORDER BY li.sort_order") as $r) {
        $loanImgs[(int)$r['loan_id']][$r['image_path']] ??= $r['name'];
    }
}

$tabs = ['borrowed' => 'กำลังยืม', 'overdue' => 'เกินกำหนดคืน', 'pending' => 'รออนุมัติ e-office', 'returned' => 'คืนแล้ว', 'all' => 'ทั้งหมด'];
$pageActions = $isAdmin ? '<a href="loan_import" class="btn btn-outline-success"><i class="bi bi-filetype-csv"></i> นำเข้า CSV</a>'
    . '<a href="loan_form" class="btn btn-success"><i class="bi bi-plus-lg"></i> บันทึกการยืม</a>' : '';
require __DIR__ . '/header.php';
?>
<ul class="nav nav-pills mb-3 flex-wrap gap-1">
  <?php foreach ($tabs as $k => $label): $n = $counts[$k] ?? 0; if (!$n && in_array($k, ['overdue', 'pending'], true) && $tab !== $k) continue; ?>
    <li class="nav-item"><a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="?tab=<?= $k ?>&q=<?= urlencode($q) ?>"><?= h($label) ?>
      <?php if ($n): ?><span class="badge <?= $k === 'overdue' ? 'text-bg-danger' : ($tab === $k ? 'text-bg-light' : 'text-bg-secondary') ?>"><?= $n ?></span><?php endif; ?></a></li>
  <?php endforeach; ?>
</ul>
<div class="card">
  <div class="card-header">
    <form class="row g-2"><input type="hidden" name="tab" value="<?= h($tab) ?>">
      <div class="col-md-5"><input name="q" class="form-control" placeholder="ค้นหาเลขครุภัณฑ์ / รายการ / ผู้ยืม / เลขที่หนังสือ / รุ่น" value="<?= h($q) ?>"></div>
      <div class="col-auto"><button class="btn btn-outline-secondary"><i class="bi bi-search"></i></button></div>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle mb-0">
      <thead><tr><th>เลขที่หนังสือ e-office</th><th>ผู้ยืม</th><th>รายการ</th><th>ระยะเวลายืม</th><th>สถานะ</th><th class="text-end"></th></tr></thead>
      <tbody>
      <?php foreach ($loans as $l): $od = $l['status'] === 'borrowed' && $l['due_date'] < $today; ?>
        <tr class="<?= $od ? 'table-danger' : '' ?>">
          <td><a href="loan_view?id=<?= (int)$l['id'] ?>" class="fw-semibold text-decoration-none<?= $l['doc_no'] ? '' : ' text-muted fw-normal fst-italic' ?>"><?= h(loan_ref($l)) ?></a>
            <div class="small text-muted">บันทึก <?= h(thai_date($l['created_at'])) ?></div></td>
          <td><?= inv_person_link($l['borrower_id'], $l['borrower_name']) ?><div class="small text-muted"><?= h($l['borrower_position']) ?></div></td>
          <td class="small" style="max-width:360px"><div class="d-flex align-items-center gap-2">
            <?php if ($imgs = $loanImgs[(int)$l['id']] ?? []): ?><span class="eq-stack"><?php foreach (array_slice($imgs, 0, 4, true) as $ip => $nm): ?><?= eq_thumb($ip, 38, null, $nm) ?><?php endforeach; ?></span><?php endif; ?>
            <span class="min-w-0"><span class="badge text-bg-light border"><?= (int)$l['item_count'] ?> รายการ</span> <?= h(mb_strimwidth((string)$l['item_list'], 0, 90, '…')) ?></span></div></td>
          <td class="small text-nowrap"><?= h(thai_date($l['start_date'])) ?> – <?= h(thai_date($l['due_date'])) ?>
            <?php if ($l['returned_at']): ?><div class="text-success">คืน <?= h(thai_date($l['returned_at'])) ?></div><?php endif; ?></td>
          <td><?= loan_status_badge($l['status']) ?><?= $od ? ' <span class="badge text-bg-danger">เกินกำหนด</span>' : '' ?></td>
          <td class="text-end text-nowrap">
            <a href="loan_view?id=<?= (int)$l['id'] ?>" class="btn btn-sm btn-light" title="ดู"><i class="bi bi-eye"></i></a>
            <?php if ($l['file_path']): ?><a href="loan_file?id=<?= (int)$l['id'] ?>" target="_blank" class="btn btn-sm btn-light" title="เปิด/พิมพ์ใบยืม"><i class="bi bi-printer"></i></a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$loans): ?><tr><td colspan="6" class="text-center text-muted py-5">ไม่มีรายการ</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require __DIR__ . '/footer.php'; ?>
