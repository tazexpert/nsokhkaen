<?php
/**
 * แบบขออนุมัติยืมพัสดุ (พิมพ์ / บันทึกเป็น PDF เพื่อยื่นในระบบ e-office)
 *   ข้อความเรียงตามใบยืมเดิมของ e-office (loan_pdf_lib อ่านกลับได้) · ผู้อนุมัติจากตั้งค่าระบบ (approver_name/position)
 */
require_once __DIR__ . '/bootstrap.php';
require_module(INV_MODULE);
$pdo = db();
$id = int_param('id');
$st = $pdo->prepare('SELECT * FROM inv_loans WHERE id = ?');
$st->execute([$id]);
$loan = $st->fetch();
if (!$loan || !can_view_loan($loan)) {
    http_response_code(404);
    exit('ไม่พบรายการยืม');
}
$st = $pdo->prepare('SELECT * FROM inv_loan_items WHERE loan_id = ? ORDER BY sort_order, id');
$st->execute([$id]);
$items = $st->fetchAll();
$sign = $pdo->query("SELECT `key`, `value` FROM inv_settings WHERE `key` IN ('issuer_name', 'issuer_position', 'approver_name', 'approver_position')")
    ->fetchAll(PDO::FETCH_KEY_PAIR);

$t = fn($s) => h(thai_digits($s));
$dot = fn(?string $v, int $n = 40) => trim((string)$v) !== '' ? $t($v) : str_repeat('.', $n);
$dateFull = function (?string $d) use ($t): string {   // "วันที่ ๑ เดือน ตุลาคม พ.ศ. ๒๕๖๙"
    $ts = strtotime((string)$d);
    return $ts ? 'วันที่ ' . $t((int)date('j', $ts)) . ' เดือน ' . thai_month_name((int)date('n', $ts)) . ' พ.ศ. ' . $t((int)date('Y', $ts) + 543)
               : 'วันที่ ........ เดือน ................ พ.ศ. ........';
};
$round = loan_round($loan['start_date']);
$blank = max(0, 8 - count($items));
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>แบบขออนุมัติยืมพัสดุ <?= h($loan['borrower_name']) ?></title>
<style>
@font-face{font-family:'TH Sarabun New';src:url('<?= BASE_URL ?>assets/fonts/THSarabunNew.ttf') format('truetype');font-weight:normal}
@font-face{font-family:'TH Sarabun New';src:url('<?= BASE_URL ?>assets/fonts/THSarabunNew-Bold.ttf') format('truetype');font-weight:bold}
@page{size:A4;margin:15mm 18mm 12mm 25mm}
body{font-family:'TH Sarabun New',Tahoma,sans-serif;font-size:16pt;line-height:1.35;color:#000;margin:0;background:#e5e7eb}
.paper{background:#fff;width:210mm;min-height:297mm;margin:16px auto;padding:15mm 18mm 12mm 25mm;box-sizing:border-box;box-shadow:0 4px 18px rgba(0,0,0,.15)}
.toolbar{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:center;padding:10px;background:#1e293b;color:#fff;font-family:Tahoma,sans-serif;font-size:14px}
.toolbar button,.toolbar a{font:inherit;padding:6px 14px;border-radius:8px;border:0;background:#2563eb;color:#fff;text-decoration:none;cursor:pointer}
.toolbar a{background:#475569}
.toolbar .hint{opacity:.8}
h1{text-align:center;font-size:20pt;margin:0 0 4px}
.right{text-align:right}
.indent{text-indent:2.5cm;margin:6px 0;text-align:justify}
p{margin:4px 0}
table{width:100%;border-collapse:collapse;margin:6px 0 8px}
th,td{border:1px solid #000;padding:2px 6px;vertical-align:top}
th{font-weight:bold;text-align:center;line-height:1.15}
td.c{text-align:center}
.signs{display:grid;grid-template-columns:1fr 1fr;gap:6mm 10mm;margin-top:8mm}
.sg{text-align:center}
.sg .sp{height:10mm}
.approve{margin-top:8mm;border:1px solid #000;padding:4mm 6mm}
.approve .ck{display:flex;gap:12mm;justify-content:center;margin:2mm 0}
.box{display:inline-block;width:4.5mm;height:4.5mm;border:1px solid #000;vertical-align:-1mm;margin-right:2mm}
@media print{body{background:#fff}.toolbar{display:none}.paper{margin:0;width:auto;min-height:0;padding:0;box-shadow:none}}
</style>
</head>
<body>
<div class="toolbar">
  <button type="button" onclick="print()">พิมพ์ / บันทึกเป็น PDF</button>
  <a href="loan_view?id=<?= $id ?>">← กลับไปหน้ารายการยืม</a>
  <span class="hint">บันทึกเป็น PDF แล้วแนบยื่นขออนุมัติในระบบ e-office · ได้เลขที่หนังสือแล้วนำมาบันทึกที่หน้ารายการยืม</span>
</div>
<div class="paper">
  <h1>ใบยืมพัสดุ</h1>
  <p class="right">เขียนที่ <?= h(ORG_NAME) ?></p>
  <p class="right"><?= $dateFull(date('Y-m-d')) ?></p>
  <p>เรื่อง&nbsp; ขออนุมัติยืมพัสดุ <?= $t($round['label']) ?></p>
  <p>เรียน&nbsp; <?= h(($sign['approver_position'] ?? '') ?: 'สถิติจังหวัดขอนแก่น') ?></p>
  <p class="indent">ข้าพเจ้า <?= $dot($loan['borrower_name']) ?> ตำแหน่ง <?= $dot($loan['borrower_position']) ?>
    หน่วยงาน <?= $dot($loan['borrower_org'] ?: ORG_NAME) ?> หมายเลขโทรศัพท์ <?= $dot($loan['borrower_phone'], 20) ?>
    มีความประสงค์ขอยืมพัสดุ <?= $loan['purpose'] ? 'เพื่อ' . $t(preg_replace('/^เพื่อ\s*/u', '', $loan['purpose'])) : 'เพื่อใช้ในการปฏิบัติงานของทางราชการ' ?>
    ตั้งแต่ <?= $dateFull($loan['start_date']) ?> ถึง <?= $dateFull($loan['due_date']) ?> ดังรายการต่อไปนี้</p>
  <table>
    <thead><tr><th style="width:9%">ลำดับ</th><th>รายการ</th><th style="width:22%">ยี่ห้อ/รุ่น</th><th style="width:15%">หมายเลขเครื่อง<br>(Serial – no.)</th>
      <th style="width:22%">หมายเลขพัสดุ</th><th style="width:8%">จำนวน</th></tr></thead>
    <tbody>
    <?php foreach ($items as $i => $it): ?>
      <tr><td class="c"><?= $t($i + 1) ?></td><td><?= h($it['item_name']) ?></td><td><?= h($it['brand_model'] ?: '-') ?></td>
        <td><?= h($it['serial_number'] ?: '-') ?></td><td><?= $t($it['asset_no'] ?: '-') ?></td><td class="c"><?= $t((int)$it['quantity']) ?></td></tr>
    <?php endforeach; ?>
    <?php for ($i = 0; $i < $blank; $i++): ?><tr><td>&nbsp;</td><td></td><td></td><td></td><td></td><td></td></tr><?php endfor; ?>
    </tbody>
  </table>
  <p class="indent">ข้าพเจ้าจะส่งคืนภายใน<?= $dateFull($loan['due_date']) ?> หากพัสดุที่นำมาส่งคืนชำรุดเสียหาย หรือใช้การไม่ได้ หรือสูญหายไป
    ข้าพเจ้ายินดีจัดการแก้ไขซ่อมแซมให้คงสภาพเดิม โดยเสียค่าใช้จ่ายของตนเอง หรือชดใช้เป็นพัสดุประเภท ชนิด ขนาด ลักษณะและคุณภาพอย่างเดียวกัน
    หรือชดใช้เป็นเงินตามราคาที่เป็นอยู่ในขณะยืม ตามหลักเกณฑ์ที่กระทรวงการคลังกำหนด</p>
  <div class="signs">
    <div class="sg"><div class="sp"></div>ลงชื่อ ........................................ ผู้ยืม<br>(<?= h($loan['borrower_name']) ?>)<br><?= h($loan['borrower_position'] ?: '') ?></div>
    <div class="sg"><div class="sp"></div>ลงชื่อ ........................................ เจ้าหน้าที่พัสดุ<br>(<?= h(($sign['issuer_name'] ?? '') ?: str_repeat('.', 40)) ?>)<br><?= h($sign['issuer_position'] ?? '') ?></div>
  </div>
  <div class="approve">
    <div class="ck"><span><span class="box"></span>อนุมัติ</span><span><span class="box"></span>ไม่อนุมัติ</span></div>
    <div class="sg"><div class="sp"></div>ลงชื่อ ........................................ ผู้อนุมัติ<br>(<?= h(($sign['approver_name'] ?? '') ?: str_repeat('.', 40)) ?>)<br><?= h(($sign['approver_position'] ?? '') ?: 'สถิติจังหวัดขอนแก่น') ?><br>วันที่ ........ / ................ / ........</div>
  </div>
</div>
</body>
</html>
