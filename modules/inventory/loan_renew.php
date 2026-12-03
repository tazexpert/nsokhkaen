<?php
/**
 * ยืมครุภัณฑ์เดิมในรอบถัดไป (ยืมรายไตรมาส: ต.ค.–ธ.ค. / ม.ค.–มี.ค. / เม.ย.–มิ.ย. / ก.ค.–ก.ย.)
 *   1) บันทึกวันที่ส่งคืนใบเดิม (ถ้ายังไม่คืน)
 *   2) สร้างใบยืมใหม่ สถานะ "รออนุมัติ e-office" (รายการเดิม) → พิมพ์แบบขออนุมัติ (loan_request_print) ยื่นในระบบ e-office
 *   3) ได้เลขที่หนังสือ e-office แล้ว → ใส่เลขที่ที่หน้ารายการยืม → เปลี่ยนเป็น "กำลังยืม"
 *   ผู้ยืมทำเองได้ (ใบของตนเอง) · ผู้ดูแลทำได้ทุกใบ
 */
require_once __DIR__ . '/bootstrap.php';
$me = require_module(INV_MODULE);
$pdo = db();
$id = int_param('id');
$st = $pdo->prepare('SELECT * FROM inv_loans WHERE id = ?');
$st->execute([$id]);
$old = $st->fetch();
if (!$old || !can_manage_loan($old) || !in_array($old['status'], ['borrowed', 'returned'], true)) {
    flash('ยืมรอบถัดไปได้เฉพาะใบยืมของตนเองที่กำลังยืมหรือคืนแล้ว', 'warning');
    redirect($old ? 'loan_view?id=' . $id : 'loans');
}
// มีใบรอบถัดไปที่รออนุมัติอยู่แล้ว → ไปที่ใบนั้น
$st = $pdo->prepare("SELECT l.id FROM inv_loans l WHERE l.status = 'pending' AND l.borrower_id = ? AND l.start_date > ?
    AND EXISTS (SELECT 1 FROM inv_loan_items a JOIN inv_loan_items b ON b.equipment_id = a.equipment_id
                WHERE a.loan_id = l.id AND b.loan_id = ?) LIMIT 1");
$st->execute([$old['borrower_id'], $old['due_date'], $id]);
if ($dup = $st->fetchColumn()) {
    flash('มีใบขอยืมรอบถัดไปของครุภัณฑ์นี้อยู่แล้ว (รออนุมัติ e-office)', 'info');
    redirect('loan_view?id=' . $dup);
}

$st = $pdo->prepare('SELECT li.*, e.status AS eq_status, e.image_path, t.name AS type_name FROM inv_loan_items li
    LEFT JOIN inv_equipment e ON e.id = li.equipment_id LEFT JOIN inv_equipment_types t ON t.id = e.type_id
    WHERE li.loan_id = ? ORDER BY li.sort_order, li.id');
$st->execute([$id]);
$items = $st->fetchAll();
$rounds = loan_next_rounds($old['due_date']);
$minStart = date('Y-m-d', strtotime($old['due_date'] . ' +1 day'));
$defStart = fn(array $r) => max($r['start'], $minStart);
$busy = active_loans_by_equipment();
// เหตุที่ยืมรายการนี้ต่อไม่ได้ (null = ยืมได้)
$blocked = function (array $it) use ($busy, $id): ?string {
    if (!$it['equipment_id']) {
        return null;
    }
    if ($it['eq_status'] === null) {
        return 'ไม่พบในทะเบียนครุภัณฑ์แล้ว';
    }
    if (isset($busy[$it['equipment_id']]) && (int)$busy[$it['equipment_id']]['loan_id'] !== $id) {
        return 'ถูกยืมโดย ' . $busy[$it['equipment_id']]['borrower_name'];
    }
    if ($it['eq_status'] !== 'normal') {
        return 'สภาพ "' . EQ_STATUS[$it['eq_status']][0] . '"';
    }
    if (eq_is_holding_type($it['type_name'])) {
        return 'เป็นการถือครอง ไม่ใช่การยืม';
    }
    return null;
};

$errors = [];
$form = ['start_date' => $defStart($rounds[0]), 'due_date' => $rounds[0]['end'], 'purpose' => (string)$old['purpose'],
         'returned_date' => min($old['due_date'], date('Y-m-d')), 'items' => array_column($items, 'id')];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $form = ['start_date' => post('start_date'), 'due_date' => post('due_date'), 'purpose' => post('purpose'),
             'returned_date' => post('returned_date'), 'items' => array_map('intval', (array)($_POST['items'] ?? []))];
    $d1 = DateTime::createFromFormat('!Y-m-d', $form['start_date']);
    $d2 = DateTime::createFromFormat('!Y-m-d', $form['due_date']);
    $dr = DateTime::createFromFormat('!Y-m-d', $form['returned_date']);
    if (!$d1 || !$d2 || $d2 < $d1) {
        $errors[] = 'กรุณาระบุระยะเวลายืมรอบใหม่ให้ถูกต้อง';
    }
    if ($old['status'] === 'borrowed' && (!$dr || $dr->format('Y-m-d') > date('Y-m-d'))) {
        $errors[] = 'กรุณาระบุวันที่ส่งคืนใบเดิม (ไม่เกินวันนี้)';
    }
    $pick = array_values(array_filter($items, fn($it) => in_array((int)$it['id'], $form['items'], true) && !$blocked($it)));
    if (!array_filter($pick, fn($it) => $it['equipment_id'])) {
        $errors[] = 'กรุณาเลือกครุภัณฑ์ที่จะยืมรอบถัดไปอย่างน้อย 1 รายการ';
    }
    if (!$errors) {
        $st = $pdo->prepare('SELECT full_name, position, phone FROM core_users WHERE id = ?');
        $st->execute([$old['borrower_id']]);
        $bu = $st->fetch() ?: [];
        $pdo->beginTransaction();
        try {
            if ($old['status'] === 'borrowed') {      // ส่งคืนใบเดิม (สภาพครุภัณฑ์คงเดิม)
                $pdo->prepare("UPDATE inv_loans SET status = 'returned', returned_at = ?, receiver_id = ?, receiver_name = ?, receiver_position = ?,
                    return_note = ? WHERE id = ? AND status = 'borrowed'")
                    ->execute([$dr->format('Y-m-d') . ' ' . date('H:i:s'), $me['id'], $me['full_name'], $me['position'], 'ส่งคืนเพื่อยืมรอบถัดไป', $id]);
            }
            $data = ['loan_no' => generate_loan_no($pdo), 'borrower_id' => $old['borrower_id'],
                     'borrower_name' => $bu['full_name'] ?? $old['borrower_name'], 'borrower_position' => ($bu['position'] ?? '') ?: $old['borrower_position'],
                     'borrower_org' => $old['borrower_org'], 'borrower_phone' => ($bu['phone'] ?? '') ?: $old['borrower_phone'],
                     'doc_no' => null, 'purpose' => $form['purpose'] ?: null, 'start_date' => $form['start_date'], 'due_date' => $form['due_date'],
                     'status' => 'pending', 'created_by' => $me['id']];
            $cols = array_keys($data);
            $pdo->prepare('INSERT INTO inv_loans (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($data));
            $newId = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO inv_loan_items (loan_id, equipment_id, item_name, brand_model, serial_number, asset_no, quantity, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($pick as $n => $it) {
                $ins->execute([$newId, $it['equipment_id'], $it['item_name'], $it['brand_model'], $it['serial_number'], $it['asset_no'], $it['quantity'], $n + 1]);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        audit_log('loan_renew', 'loan #' . $id . ' → #' . $newId, INV_MODULE);
        flash('สร้างใบขอยืมรอบถัดไปแล้ว — พิมพ์แบบขออนุมัติยื่นในระบบ e-office แล้วนำเลขที่หนังสือมาบันทึกในหน้านี้');
        redirect('loan_view?id=' . $newId);
    }
}

$pageTitle = 'ยืมรอบถัดไป — ' . loan_ref($old);
$pageActions = '<a href="loan_view?id=' . $id . '" class="btn btn-light"><i class="bi bi-arrow-left"></i> ใบยืมเดิม</a>';
require __DIR__ . '/header.php';
?>
<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('h', $errors)) ?></div><?php endif; ?>
<ol class="renew-steps mb-3">
  <li class="on"><i class="bi bi-box-arrow-in-down"></i> ส่งคืนใบเดิม</li>
  <li class="on"><i class="bi bi-arrow-repeat"></i> เลือกรอบ / รายการ</li>
  <li><i class="bi bi-printer"></i> พิมพ์แบบขออนุมัติ ยื่น e-office</li>
  <li><i class="bi bi-check2-circle"></i> ใส่เลขที่ e-office → กำลังยืม</li>
</ol>
<form method="post" class="row g-3">
  <?= csrf_field() ?>
  <div class="col-lg-5">
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-box-arrow-in-down"></i> 1. ใบยืมเดิม</strong></div>
      <div class="card-body">
        <div class="mb-2"><?= h($old['borrower_name']) ?> · <span class="text-muted"><?= h(loan_ref($old)) ?></span></div>
        <div class="small text-muted mb-3">ยืม <?= h(thai_date($old['start_date'])) ?> – <?= h(thai_date($old['due_date'])) ?></div>
        <?php if ($old['status'] === 'borrowed'): ?>
          <label class="form-label">วันที่ส่งคืน</label>
          <input type="date" name="returned_date" class="form-control" value="<?= h($form['returned_date']) ?>" max="<?= date('Y-m-d') ?>" required>
          <div class="form-text">บันทึกคืนใบเดิมพร้อมกัน (สภาพครุภัณฑ์คงเดิม)</div>
        <?php else: ?>
          <div class="alert alert-success py-2 mb-0"><i class="bi bi-check-circle"></i> ส่งคืนแล้วเมื่อ <?= h(thai_date_full($old['returned_at'])) ?></div>
        <?php endif; ?>
      </div>
    </div>
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-calendar-range"></i> 2. รอบการยืมใหม่</strong></div>
      <div class="card-body">
        <div class="d-grid gap-2 mb-3" id="rounds">
          <?php foreach ($rounds as $i => $r): $on = $form['due_date'] === $r['end']; ?>
          <label class="round-opt<?= $on ? ' on' : '' ?>"><input type="radio" name="round" class="form-check-input me-2" data-start="<?= $defStart($r) ?>" data-end="<?= $r['end'] ?>" <?= $on ? 'checked' : '' ?>>
            <span><strong><?= h($r['label']) ?></strong><?= $i === 0 ? ' <span class="badge text-bg-primary">รอบถัดไป</span>' : '' ?>
              <span class="d-block small text-muted"><?= h(thai_date($defStart($r))) ?> – <?= h(thai_date($r['end'])) ?></span></span></label>
          <?php endforeach; ?>
        </div>
        <div class="row g-2">
          <div class="col-6"><label class="form-label">วันที่ยืม</label><input type="date" name="start_date" id="rStart" class="form-control" value="<?= h($form['start_date']) ?>" required></div>
          <div class="col-6"><label class="form-label">กำหนดส่งคืน</label><input type="date" name="due_date" id="rEnd" class="form-control" value="<?= h($form['due_date']) ?>" required></div>
          <div class="col-12"><label class="form-label">วัตถุประสงค์</label><input name="purpose" class="form-control" value="<?= h($form['purpose']) ?>" placeholder="เช่น ใช้ปฏิบัติงานสำรวจภาคสนาม"></div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-list-check"></i> รายการที่ยืมรอบถัดไป</strong> <span class="small text-muted">นำเครื่องหมายออกถ้าไม่ยืมต่อ</span></div>
      <ul class="list-group list-group-flush">
        <?php foreach ($items as $it): $why = $blocked($it); ?>
        <li class="list-group-item d-flex align-items-center gap-2<?= $why ? ' text-muted' : '' ?>">
          <input type="checkbox" class="form-check-input mt-0" name="items[]" value="<?= (int)$it['id'] ?>" <?= !$why && in_array((int)$it['id'], $form['items'], true) ? 'checked' : '' ?> <?= $why ? 'disabled' : '' ?>>
          <?= eq_thumb($it['equipment_id'] ? $it['image_path'] : null, 44, $it['type_name'], trim($it['asset_no'] . ' ' . $it['brand_model'])) ?>
          <span class="min-w-0"><span class="d-block"><?= h($it['item_name']) ?><?= (int)$it['quantity'] > 1 ? ' × ' . (int)$it['quantity'] : '' ?> <span class="text-muted small"><?= h($it['brand_model']) ?></span></span>
            <span class="small"><?php if ($it['asset_no']): ?><span class="font-monospace"><?= h($it['asset_no']) ?></span><?php endif; ?>
            <?= $it['equipment_id'] ? '' : '<span class="text-muted">อุปกรณ์เสริม</span>' ?><?= $why ? ' <span class="badge text-bg-warning">ยืมต่อไม่ได้: ' . h($why) . '</span>' : '' ?></span></span>
        </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
  <div class="col-12 sticky-actions">
    <button class="btn btn-primary btn-lg"><i class="bi bi-arrow-repeat"></i> <?= $old['status'] === 'borrowed' ? 'ส่งคืนและสร้างใบขอยืมรอบถัดไป' : 'สร้างใบขอยืมรอบถัดไป' ?></button>
    <a href="loan_view?id=<?= $id ?>" class="btn btn-light btn-lg">ยกเลิก</a>
  </div>
</form>
<style>
.renew-steps{display:flex;flex-wrap:wrap;gap:.4rem;list-style:none;padding:0;counter-reset:s}
.renew-steps li{padding:.35rem .8rem;border-radius:999px;background:var(--bs-tertiary-bg,#f1f5f9);color:#64748b;font-size:.9rem}
.renew-steps li.on{background:var(--bs-primary);color:#fff}
.round-opt{display:flex;align-items:flex-start;padding:.55rem .75rem;border:1px solid var(--bs-border-color,#dee2e6);border-radius:12px;cursor:pointer;transition:border-color .15s,background .15s}
.round-opt.on{border-color:var(--bs-primary);background:color-mix(in srgb,var(--bs-primary) 8%,#fff)}
@media (prefers-reduced-motion:reduce){.round-opt{transition:none}}
</style>
<script>
document.getElementById('rounds').addEventListener('change', ev => {
  const r = ev.target;
  if (!r.dataset.end) return;
  document.getElementById('rStart').value = r.dataset.start;
  document.getElementById('rEnd').value = r.dataset.end;
  document.querySelectorAll('.round-opt').forEach(l => l.classList.toggle('on', l.contains(r)));
});
</script>
<?php require __DIR__ . '/footer.php'; ?>
