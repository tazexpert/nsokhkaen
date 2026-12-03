<?php
/**
 * บันทึกข้อความ ขออนุมัติยืมพัสดุ (พิมพ์ / บันทึกเป็น PDF เพื่อยื่นในระบบ e-office) — ตามแบบฟอร์มของสำนักงาน
 *   หน้า 1: บันทึกข้อความ + ตารางพัสดุ + ลงชื่อ ผู้ยืม / ผู้ให้ยืม / ผู้อนุมัติ
 *   หน้า 2: บันทึกการรับคืน (ผู้ส่งคืน / ผู้รับคืน) + ข้อกำหนดการยืม-คืน
 *   ผู้ให้ยืม / ผู้อนุมัติ / เรียน / โทรศัพท์ / โทรสาร: ตั้งค่าที่ "ตั้งค่าระบบ → ผู้ลงนาม" (inv_settings loan_*)
 *   ข้อความเรียงตามใบยืมของ e-office (loan_pdf_lib อ่านกลับได้)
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
$cfg = $pdo->query("SELECT `key`, `value` FROM inv_settings WHERE `key` LIKE 'loan\\_%'")->fetchAll(PDO::FETCH_KEY_PAIR)
     + ['loan_to' => '', 'loan_org_phone' => '', 'loan_org_fax' => '', 'loan_lender_name' => '', 'loan_lender_position' => '',
        'loan_approver_name' => '', 'loan_approver_position' => ''];
$cfg['loan_to'] = $cfg['loan_to'] ?: 'ผู้ว่าราชการจังหวัดขอนแก่น';
$cfg['loan_org_phone'] = $cfg['loan_org_phone'] ?: '0-4324-6639';
$cfg['loan_org_fax'] = $cfg['loan_org_fax'] ?: '0-4324-6183';

$t = fn($s) => h(thai_digits((string)$s));
$date3 = function (?string $d) use ($t): array {        // [วัน, เดือน, ปี พ.ศ.] เลขไทย
    $ts = $d ? strtotime($d) : false;
    return $ts ? [$t((int)date('j', $ts)), thai_month_name((int)date('n', $ts)), $t((int)date('Y', $ts) + 543)] : ['', '', ''];
};
$dateLine = fn(?string $d) => implode(' ', array_filter($date3($d)));   // "๑ ตุลาคม ๒๕๖๙"
[$sd, $sm, $sy] = $date3($loan['start_date']);
[$dd, $dm, $dy] = $date3($loan['due_date']);
$returned = $loan['status'] === 'returned' ? $loan['returned_at'] : null;
[$rd, $rm, $ry] = $date3($returned);
$purpose = trim((string)$loan['purpose']);
$purpose = $purpose === '' ? 'เพื่อใช้ปฏิบัติงานของทางราชการ' : (preg_match('/^เพื่อ/u', $purpose) ? $purpose : 'เพื่อ' . $purpose);
$rows = max(7, count($items));
// วันที่ใต้ลายเซ็น (ผู้ยืม/ผู้ให้ยืม/ผู้อนุมัติ) = วันที่สร้างแบบฟอร์ม ไม่ใช่วันเริ่มยืม (วันเริ่มยืมอาจตรงวันหยุด)
$signDate = $dateLine($loan['created_at']);
// ช่องลงชื่อ: ชื่อ + ตำแหน่ง (หลายบรรทัด) + วันที่
$sign = function (string $role, string $name, string $position, string $date, string $cls = '') use ($t): string {
    $pos = array_values(array_filter(array_map('trim', preg_split('/\R/u', $position)), 'strlen'));
    $html = '<div class="sg ' . $cls . '"><div class="sg-l"><span class="lb">(ลงชื่อ)</span><span class="fill"></span><span>' . $role . '</span></div>'
          . '<div class="sg-n">(<span class="fill nm">' . ($name !== '' ? h($name) : '') . '</span>)</div>'
          . '<div class="sg-l"><span class="lb">ตำแหน่ง</span><span class="fill">' . h($pos[0] ?? '') . '</span></div>';
    foreach (array_slice($pos, 1) as $p) {
        $html .= '<div class="sg-l sg-more"><span class="fill">' . h($p) . '</span></div>';
    }
    return $html . '<div class="sg-l"><span class="lb">วันที่</span><span class="fill c">' . $date . '</span></div></div>';
};
?>
<!DOCTYPE html>
<html lang="th">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ขออนุมัติยืมพัสดุ <?= h($loan['borrower_name']) ?></title>
<style>
@font-face{font-family:'TH Sarabun New';src:url('<?= BASE_URL ?>assets/fonts/THSarabunNew.ttf') format('truetype');font-weight:normal}
@font-face{font-family:'TH Sarabun New';src:url('<?= BASE_URL ?>assets/fonts/THSarabunNew-Bold.ttf') format('truetype');font-weight:bold}
@page{size:A4;margin:0}
*{box-sizing:border-box}
body{font-family:'TH Sarabun New',Tahoma,sans-serif;font-size:16pt;line-height:1.125;color:#000;margin:0;background:#e5e7eb}
/* ระยะขอบตามระเบียบงานสารบรรณ (บันทึกข้อความ): บน 1.5 ซม. ซ้าย 3 ซม. ขวา 2 ซม. ล่าง 2 ซม. */
.paper{position:relative;background:#fff;width:210mm;height:297mm;margin:16px auto;padding:15mm 20mm 20mm 30mm;box-shadow:0 4px 18px rgba(0,0,0,.15);overflow:hidden}
.toolbar{position:sticky;top:0;z-index:5;display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:center;padding:10px;background:#1e293b;color:#fff;font-family:Tahoma,sans-serif;font-size:14px}
.toolbar button,.toolbar a{font:inherit;padding:6px 14px;border-radius:8px;border:0;background:#2563eb;color:#fff;text-decoration:none;cursor:pointer}
.toolbar a{background:#475569}
.toolbar .hint{opacity:.8}
/* หัวบันทึกข้อความ */
.head{position:relative;height:19mm}
.garuda{position:absolute;left:0;top:0;height:15mm}   /* ครุฑสูง 1.5 ซม. */
.head h1{position:absolute;left:0;right:0;top:5.3mm;margin:0;text-align:center;font-size:29pt;line-height:1;font-weight:bold}
/* บรรทัดที่มีช่องกรอก: ทุกช่องสูงเท่ากันและชิดล่าง → เส้นจุดอยู่ระดับเดียวกันทั้งช่องที่มี/ไม่มีข้อมูล */
.ln,.sg-l,.sg-n{display:flex;align-items:flex-end;gap:1.5mm;white-space:nowrap}
.ln>*,.sg-l>*,.sg-n>*{line-height:1.125}
.ln b{font-size:20pt}
.ln.big{min-height:8mm}
/* เส้นจุด: วาดด้วย ::after ที่ระดับเส้นฐานของตัวอักษร (ไม่ใช่ขอบล่างกล่อง) → ช่องที่มี/ไม่มีข้อมูลเส้นอยู่ระดับเดียวกันและชิดตัวอักษรเหมือนต้นฉบับ */
.fill{position:relative;flex:1 1 auto;min-width:0;padding:0 1.5mm;overflow-x:clip;overflow-y:visible;text-overflow:ellipsis}
.fill::after{content:"";position:absolute;left:0;right:0;bottom:var(--ul,1.3mm);border-bottom:1px dotted #000}
.fill::before{content:"\200b"}           /* ช่องว่างก็สูงเท่าบรรทัดข้อความ */
.fill.c{text-align:center}
.fill.m{flex:2 1 auto}
.ln.dt{gap:1mm}
.ln.dt .fill{padding:0 .5mm}
.ind{padding-left:25mm}   /* ย่อหน้า 2.5 ซม. */
.sp6{margin-top:2.1mm}     /* Before 6 pt */
/* ที่ | วันที่ — "วันที่" เริ่มที่กึ่งกลางพื้นที่พิมพ์ (80 มม. จากขอบซ้าย) */
.ln .half{display:flex;align-items:flex-end;gap:1.5mm;flex:0 0 78.5mm;padding-right:2mm}   /* 78.5 + gap 1.5 = 80 มม. */
/* ตาราง: ความกว้างคอลัมน์ตามต้นฉบับ (มม.) */
table{width:100%;table-layout:fixed;border-collapse:collapse;margin:3.3mm 0 2mm;font-size:14pt;line-height:1.1}
th,td{border:1px solid #000;padding:.6mm 1mm;vertical-align:top;overflow-wrap:anywhere}
th{font-weight:normal;text-align:center;vertical-align:middle;height:11.9mm}
td.c{text-align:center}
tbody tr{height:7.6mm}
/* หมายเลขพัสดุ: ไม่ตัดกลางเลข (ต้นฉบับอยู่บรรทัดเดียว) — ย่อระยะตัวอักษรเล็กน้อยให้พอดีช่อง */
td.an{padding:.6mm .5mm;letter-spacing:-.25pt;overflow-wrap:anywhere}   /* เลขยาวขึ้นบรรทัดใหม่ที่ - หรือ / (<wbr>) ไม่ล้นช่อง */
p{margin:0}
.just{text-indent:25mm;text-align:justify}
.just u{text-decoration:underline}
/* ลงชื่อ */
.sg{width:76mm}
.sg .fill{white-space:nowrap;overflow:visible}   /* ไม่ตัดบรรทัด ไม่ย่อตัวอักษร (16pt) — ยาวเกินช่องให้ล้นขอบขวาได้ */
.sg-l .lb{flex:none}
.sg-more{padding-left:14mm}
.sg-more .fill{text-align:center}   /* ตำแหน่งบรรทัดที่ 2 เป็นต้นไป จัดกึ่งกลางใต้บรรทัดแรก */
.sg-n{padding-left:16mm;padding-right:14mm}
.sg-n .nm{text-align:center}
.sign-right{display:flex;justify-content:flex-end;margin-top:2.8mm}
.sign-right .sg{width:80mm;margin-right:0}   /* ช่องลงชื่อเริ่มที่กึ่งกลางพื้นที่พิมพ์ */
/* ผู้ให้ยืม | ผู้อนุมัติ (และผู้ส่งคืน | ผู้รับคืน) แบ่งครึ่ง 50:50 ภายในขอบซ้าย-ขวา */
.sign-two{display:grid;grid-template-columns:1fr 1fr;margin-top:10.5mm}
.sign-two .sg{width:auto;min-width:0}
.sign-two .sg:first-child{padding-right:5mm}   /* ช่องขวาเริ่มที่กึ่งกลางพอดี */
.pg{text-align:center;margin-top:.5mm}
.p2-ret{margin-top:5.7mm}
.p2-sign{margin-top:4.7mm;margin-left:0}
.note{font-weight:bold;margin-top:2.7mm}
.rules h3{text-align:center;font-size:16pt;margin:4.5mm 0 0;text-decoration:underline}
.rules p{text-indent:25mm;text-align:justify;line-height:1}
.foot{position:absolute;left:26.5mm;top:264.1mm;width:157.3mm}
@media print{body{background:#fff}.toolbar{display:none}.paper{margin:0;box-shadow:none;break-after:page}.paper:last-child{break-after:auto}}
</style>
</head>
<body>
<div class="toolbar">
  <button type="button" onclick="print()">พิมพ์ / บันทึกเป็น PDF</button>
  <a href="loan_view?id=<?= $id ?>">← กลับไปหน้ารายการยืม</a>
  <span class="hint">บันทึกเป็น PDF แล้วแนบยื่นขออนุมัติในระบบ e-office · ได้เลขที่หนังสือแล้วนำมาบันทึกที่หน้ารายการยืม</span>
</div>

<div class="paper">
  <div class="head"><img src="<?= INV_URL ?>assets/img/garuda.png" class="garuda" alt=""><h1>บันทึกข้อความ</h1></div>
  <div class="ln big"><b>ส่วนราชการ</b><span class="fill"><?= h(ORG_NAME) ?> &nbsp;&nbsp;&nbsp;โทรศัพท์ <?= $t($cfg['loan_org_phone']) ?> &nbsp;&nbsp;&nbsp;โทรสาร <?= $t($cfg['loan_org_fax']) ?></span></div>
  <div class="ln big"><span class="half"><b>ที่</b><span class="fill"><?= $t($loan['doc_no']) ?></span></span><b>วันที่</b><span class="fill"></span></div>
  <div class="ln big"><b>เรื่อง</b><span class="fill">ขออนุมัติยืมพัสดุ</span></div>
  <div class="ln sp6"><span>เรียน</span><span class="fill"><?= h($cfg['loan_to']) ?></span></div>
  <div class="ln ind sp6"><span>ข้าพเจ้า</span><span class="fill"><?= h($loan['borrower_name']) ?></span><span>ตำแหน่ง</span><span class="fill"><?= h($loan['borrower_position']) ?></span></div>
  <div class="ln"><span>หน่วยงาน</span><span class="fill c"><?= h($loan['borrower_org'] ?: ORG_NAME) ?></span><span>หมายเลขโทรศัพท์</span><span class="fill"><?= $t($loan['borrower_phone']) ?></span></div>
  <div class="ln"><span>มีความประสงค์จะขอยืมพัสดุ</span><span class="fill"><?= $t($purpose) ?></span></div>
  <div class="ln"><span class="fill">&nbsp;</span></div>
  <div class="ln dt"><span>ตั้งแต่ วันที่</span><span class="fill c"><?= $sd ?></span><span>เดือน</span><span class="fill c m"><?= $sm ?></span>
    <span>พ.ศ.</span><span class="fill c"><?= $sy ?></span><span>ถึง วันที่</span><span class="fill c"><?= $dd ?></span>
    <span>เดือน</span><span class="fill c m"><?= $dm ?></span><span>พ.ศ.</span><span class="fill c"><?= $dy ?></span><span>ดังนี้</span></div>
  <table>
    <colgroup><col style="width:11.1mm"><col style="width:38.1mm"><col style="width:38.1mm"><col style="width:25.4mm"><col style="width:34.8mm"><col style="width:12.5mm"></colgroup>
    <thead><tr><th>ลำดับ</th><th>รายการ</th><th>ยี่ห้อ/รุ่น</th><th>หมายเลขเครื่อง<br>(Serial – no.)</th><th>หมายเลขพัสดุ</th><th>จำนวน</th></tr></thead>
    <tbody>
    <?php for ($i = 0; $i < $rows; $i++): $it = $items[$i] ?? null; ?>
      <?php if ($it): ?>
      <tr><td class="c"><?= $t($i + 1) ?></td><td><?= h($it['item_name']) ?></td><td><?= $t($it['brand_model']) ?></td>
        <td><?= $t($it['serial_number']) ?></td><td class="an"><?= preg_replace('~([-/])~u', '$1<wbr>', $t($it['asset_no'])) ?></td><td class="c"><?= $t((int)$it['quantity']) ?></td></tr>
      <?php else: ?><tr class="blank"><td></td><td></td><td></td><td></td><td></td><td></td></tr><?php endif; ?>
    <?php endfor; ?>
    </tbody>
  </table>
  <p class="just">ตามรายการที่ยืมข้างต้นนี้ ข้าพเจ้าจะดูแลรักษาเป็นอย่างดี <u>หากสิ่งของที่ส่งคืนเกิดการชำรุด เสียหาย
    ใช้การไม่ได้หรือสูญหายไป ข้าพเจ้ายินดีรับผิดชอบชดใช้หรือจัดการแก้ไขซ่อมแซมให้คงสภาพเดิม โดยจะรับผิดชอบในค่าใช้จ่ายที่เกิดขึ้น
    หรือชดใช้เป็นพัสดุประเภท ชนิด ขนาด ลักษณะ และคุณภาพอย่างเดียวกัน หรือชดใช้เป็นเงินตามราคาที่เป็นอยู่ในขณะยืมตามหลักเกณฑ์ที่กระทรวงการคลังกำหนด</u></p>
  <div class="ln" style="padding-left:25mm;margin-top:3mm"><span>ทั้งนี้ ข้าพเจ้าจะส่งคืนพัสดุ ภายในวันที่</span><span class="fill c"><?= $dd ?></span>
    <span>เดือน</span><span class="fill c m"><?= $dm ?></span><span>พ.ศ.</span><span class="fill c"><?= $dy ?></span></div>
  <div class="sign-right"><?= $sign('ผู้ยืม', $loan['borrower_name'], (string)$loan['borrower_position'], $signDate) ?></div>
  <div class="sign-two">
    <?= $sign('ผู้ให้ยืม', $cfg['loan_lender_name'], $cfg['loan_lender_position'], $signDate) ?>
    <?= $sign('ผู้อนุมัติ', $cfg['loan_approver_name'], $cfg['loan_approver_position'], $signDate, 'wide') ?>
  </div>
</div>

<div class="paper">
  <div class="pg">-๒-</div>
  <div class="ln p2-ret"><span>ได้รับพัสดุคืนถูกต้อง ครบถ้วน สมบูรณ์เรียบร้อยแล้ว เมื่อวันที่</span><span class="fill c"><?= $rd ?></span>
    <span>เดือน</span><span class="fill c m"><?= $rm ?></span><span>พ.ศ.</span><span class="fill c"><?= $ry ?></span></div>
  <div class="sign-two p2-sign">
    <?= $sign('ผู้ส่งคืน', $loan['borrower_name'], (string)$loan['borrower_position'], $returned ? $dateLine($returned) : '') ?>
    <?php $byReceiver = $returned && $loan['receiver_name'];   // คืนแล้ว = ผู้ที่บันทึกรับคืน · ยังไม่คืน = ผู้ให้ยืมตามตั้งค่า ?>
    <?= $sign('ผู้รับคืน', $byReceiver ? (string)$loan['receiver_name'] : $cfg['loan_lender_name'],
              $byReceiver ? (string)$loan['receiver_position'] : $cfg['loan_lender_position'], $returned ? $dateLine($returned) : '') ?>
  </div>
  <div class="note">หมายเหตุ : โปรดอ่านข้อกำหนดและแนวปฏิบัติในการยืม-คืน</div>
  <div class="rules">
    <h3>ข้อกำหนดการยืม-คืน</h3>
    <p>๑. การยืมควรระบุเหตุผลความจำเป็นที่ต้องการใช้งานทุกครั้ง และยืมเพื่อประโยชน์ในทางราชการเท่านั้น</p>
    <p>๒. ผู้ยืมมีหน้าที่รับผิดชอบต่อทรัพย์สินที่ได้ยืมไว้ใช้งาน เสมือนหนึ่งเป็นทรัพย์สินของผู้ใช้ยืมเอง ไม่ให้เกิดความเสียหาย หรือสูญหาย</p>
    <p>๓. ผู้ยืมมีหน้าที่ต้องชดใช้ความเสียหายในกรณีที่ทรัพย์สินชำรุด หรือสูญหาย ตามมูลค่าของทรัพย์สิน หากความเสียหายนั้นเกิดจากความประมาทของผู้ยืม</p>
    <p>๔. ผู้ยืมต้องไม่ให้ผู้อื่นยืมทรัพย์สินที่ตนเองได้ยืมมาไม่ว่ากรณีใดๆ เว้นแต่การยืมนั้นได้รับการอนุมัติเป็นลายลักษณ์อักษรจากผู้มีอำนาจอนุมัติแล้วเท่านั้น</p>
    <p>๕. ทรัพย์สินที่ผู้ยืมไปใช้งาน มีไว้ใช้เพื่อประโยชน์ของทางราชการเท่านั้น ห้ามมิให้ผู้ยืมนำทรัพย์สินไปใช้อย่างอื่น นอกเหนือจากที่หน่วยงานกำหนด
      หรือทำให้เกิดความเสียหายที่เกิดจากการละเมิดดังกล่าวให้ถือเป็นความผิดส่วนบุคคล โดยผู้ยืมต้องรับผิดต่อความเสียหายที่เกิดขึ้นนั้น</p>
    <p>๖. ผู้ยืมจะต้องกำหนดระยะเวลาการยืมให้ชัดเจน และจะต้องนำมาคืนภายในระยะเวลาที่กำหนด</p>
    <p>๗. กรณีมีความจำเป็นต้องใช้งานต่อ ให้ดำเนินการส่งคืนตามระยะเวลาที่กำหนดให้เรียบร้อยก่อน แล้วจัดทำบันทึกขอยืมและกำหนดระยะเวลาการยืมใหม่</p>
  </div>
  <img src="<?= INV_URL ?>assets/img/nso-footer.png" class="foot" alt="">   <?php /* <img> ไม่ใช่ background — พิมพ์ออกแม้ไม่เปิด "กราฟิกพื้นหลัง" */ ?>
</div>
<script>
// จัดให้พอดีหน้า: ถ้าเนื้อหาเกินขอบล่าง 2 ซม. ตัดแถวว่างในตาราง / ลดระยะก่อนแถวลงชื่อ (ผู้ให้ยืม | ผู้อนุมัติ)
function fitPage() {
  var MM = 96 / 25.4;   // px ต่อ มม.
  document.querySelectorAll('.paper').forEach(function (pg) {
    var st = pg.querySelector('.sign-two'), mm = 10.5;
    // ขอบล่าง 2 ซม. — เนื้อหาต้องจบก่อน (ไม่นับรูปท้ายกระดาษที่วางตำแหน่งตายตัว)
    var over = function () {
      var lim = pg.getBoundingClientRect().bottom - 20 * MM, last = null;
      [].forEach.call(pg.children, function (c) { if (!c.classList.contains('foot')) last = c; });
      return last && last.getBoundingClientRect().bottom > lim + 1;
    };
    // 1) ตัดแถวว่างท้ายตารางก่อน (คงแถวว่างไว้อย่างน้อย 1 แถว) 2) แล้วจึงลดระยะก่อนแถวลงชื่อ
    var empty = [].filter.call(pg.querySelectorAll('tbody tr.blank'), function () { return true; });
    while (over() && empty.length > 1) { empty.pop().remove(); }
    while (st && over() && mm > 4) { mm -= 0.5; st.style.marginTop = mm + 'mm'; }
  });
}
// วัดหลังโหลดฟอนต์ Sarabun เสร็จ (ฟอนต์สำรองกว้างกว่า → วัดคลาด)
(document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve()).then(fitPage);
</script>
</body>
</html>
