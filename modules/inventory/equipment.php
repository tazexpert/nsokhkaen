<?php
/** ครุภัณฑ์ (เจ้าหน้าที่เห็นเฉพาะสรุปการยืม + สรุปตามประเภท ไม่มีลิงก์ · ตารางครุภัณฑ์เฉพาะผู้ดูแล): สรุปการยืม 4 กลุ่ม (Samsung Galaxy Tab / โน้ตบุ๊ค / แท็บเล็ต Lenovo / Microsoft) + สรุปตามประเภท + รายการทั้งหมด พร้อมสภาพการใช้งาน และผู้ยืม/ผู้ถือครอง */
require_once __DIR__ . '/bootstrap.php';
require_module(INV_MODULE);
$pdo = db();
$isAdmin = user_can(INV_MODULE, 'admin');

// ผู้ดูแล: เปลี่ยนสภาพหลายรายการพร้อมกัน
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_module(INV_MODULE, 'admin');
    check_csrf();
    $ids = array_filter(array_map('intval', (array)($_POST['ids'] ?? [])));
    $status = post('bulk_status');
    if ($ids && isset(EQ_STATUS[$status])) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pdo->prepare("UPDATE inv_equipment SET status = ? WHERE id IN ($in)")->execute([$status, ...$ids]);
        audit_log('equipment_bulk_status', count($ids) . ' รายการ → ' . $status, INV_MODULE);
        flash('เปลี่ยนสภาพเป็น "' . EQ_STATUS[$status][0] . '" จำนวน ' . count($ids) . ' รายการ');
    } else {
        flash('กรุณาเลือกรายการและสภาพที่ต้องการ', 'warning');
    }
    redirect('equipment?' . ($_POST['back'] ?? ''));
}

$types = equipment_types();
$activeLoans = active_loans_by_equipment();

// ---------- สรุปตามประเภท ----------
$summary = [];
foreach ($pdo->query('SELECT id, type_id, status FROM inv_equipment') as $r) {
    $t = (int)$r['type_id'];
    $summary[$t] ??= ['total' => 0, 'normal' => 0, 'repair' => 0, 'dispose' => 0, 'borrowed' => 0, 'available' => 0];
    $s = &$summary[$t];
    $s['total']++;
    $s[$r['status']]++;
    $loan = $activeLoans[(int)$r["id"]] ?? null;
    if ($loan) {
        $s['borrowed']++;
    } elseif ($r['status'] === 'normal') {
        $s['available']++;
    }
    unset($s);
}
$totals = array_fill_keys(['total', 'normal', 'repair', 'dispose', 'borrowed', 'available'], 0);
foreach ($summary as $s) {
    foreach ($s as $k => $v) {
        $totals[$k] += $v;
    }
}

$link = fn(array $f) => 'equipment?' . (http_build_query(array_filter($f)) ?: 'all=1') . '#list';   // ไม่มีตัวกรอง (รวมทั้งหมด) → all=1 แสดงตารางทันที

// ---------- สรุปการยืม: ตามประเภทครุภัณฑ์ + แท็บเล็ตแยกตามรุ่น (คลิกการ์ด → equipment_group?g=index) ----------
$models = eq_loan_groups($activeLoans);
// แยกตามรุ่น (เฉพาะรุ่นที่มีผู้ยืม/ผู้ถือครอง): แท็บเล็ต → ไมโครคอมพิวเตอร์ → โน้ตบุ๊ค
$modelSections = [];
foreach ($models as $i => $m) {
    if ($m['level'] === 'model' && $m['loans']) {
        $modelSections[$m['type_id']][$i] = $m;
    }
}
$secOrder = fn(int $tid) => match (true) {
    (bool)preg_match('/tablet|แท็บเล็ต/iu', $types[$tid] ?? '')   => 0,
    (bool)preg_match('/คอมพิวเตอร์|desktop/iu', $types[$tid] ?? '') => 1,
    default                                                       => 2,
};
uksort($modelSections, fn($a, $b) => $secOrder($a) <=> $secOrder($b));

// ---------- รายการ ----------
$q = trim($_GET['q'] ?? '');
$fType = int_param('type');
$fStatus = $_GET['status'] ?? '';
$fLoan = $_GET['loan'] ?? '';
$fModel = trim($_GET['model'] ?? '');            // จากหน้าสรุปการยืม: "ยี่ห้อ รุ่น" (eq_model_name)
$fHold = !empty($_GET['hold']);                 // ประเภทถือครอง: ผู้ถือครองนับเป็น "ถือครอง" เหมือนผู้ยืม
$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(e.asset_no LIKE ? OR e.brand LIKE ? OR e.model LIKE ? OR e.serial_number LIKE ? OR e.note LIKE ?
        OR e.assigned_user_id IN (SELECT id FROM core_users WHERE full_name LIKE ?)
        OR e.id IN (SELECT li.equipment_id FROM inv_loan_items li JOIN inv_loans l ON l.id = li.loan_id WHERE l.status = \'borrowed\' AND l.borrower_name LIKE ?))';
    array_push($params, ...array_fill(0, 7, "%$q%"));
}
if ($fType) {
    $where[] = 'e.type_id = ?';
    $params[] = $fType;
}
if (isset(EQ_STATUS[$fStatus])) {
    $where[] = 'e.status = ?';
    $params[] = $fStatus;
}
$st = $pdo->prepare('SELECT e.*, t.name AS type_name, au.full_name AS assigned_name FROM inv_equipment e
    LEFT JOIN inv_equipment_types t ON t.id = e.type_id LEFT JOIN core_users au ON au.id = e.assigned_user_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY t.sort_order IS NULL, t.sort_order, e.fiscal_year DESC, e.asset_no IS NULL, e.asset_no, e.id');
$st->execute($params);
$rows = array_values(array_filter($st->fetchAll(), function ($e) use ($fLoan, $fModel, $fHold, $activeLoans) {
    if ($fModel !== '' && mb_strtolower(eq_model_name($e)) !== mb_strtolower($fModel)) {
        return false;
    }
    $busy = isset($activeLoans[(int)$e['id']]) || ($fHold && $e['assigned_user_id']);
    return match ($fLoan) {
        'borrowed'  => $busy,
        'available' => !$busy && $e['status'] === 'normal',
        'other'     => !$busy && $e['status'] !== 'normal',     // เสีย/รอจำหน่าย (ไม่มีผู้ยืม/ผู้ถือครอง)
        default     => true,
    };
}));
$view = ($_GET['view'] ?? '') === 'grid' ? 'grid' : 'table';   // มุมมองรายการ: ตาราง / รูปภาพ
$hasFilter = $q !== '' || $fType || $fStatus !== '' || $fLoan !== '' || $fModel !== '';
// ตารางครุภัณฑ์ทั้งหมด: ซ่อนไว้จนกว่าจะคลิก "แสดงรายการ" (all=1) หรือมีตัวกรอง (เช่น คลิกตัวเลขในสรุป)
$showList = $hasFilter || !empty($_GET['all']) || $view === 'grid';
$filterQs = http_build_query(array_filter(['all' => $showList && !$hasFilter ? 1 : null, 'q' => $q, 'type' => $fType ?: null, 'status' => $fStatus, 'loan' => $fLoan, 'model' => $fModel, 'hold' => $fHold ? 1 : null]));

$pageActions = ($isAdmin ? '<a href="loan_form" class="btn btn-success"><i class="bi bi-box-arrow-up-right"></i> บันทึกการยืม</a>'
        . '<a href="equipment_form" class="btn btn-primary"><i class="bi bi-plus-lg"></i> เพิ่มครุภัณฑ์</a>'
        . '<a href="equipment_import" class="btn btn-outline-primary"><i class="bi bi-filetype-csv"></i> นำเข้า CSV</a>' : '');
require __DIR__ . '/header.php';
?>
<?php if ($models): ?>
<div class="d-flex align-items-center mb-2"><h2 class="h6 mb-0"><i class="bi bi-box-arrow-up-right text-primary"></i> สรุปการยืม</h2>
  <?php if ($isAdmin): ?><span class="ms-auto small text-muted no-print">คลิกการ์ดเพื่อดูรายละเอียดและผู้ยืม</span><?php endif; ?></div>
<?php $tileColors = [   // สีเดียวกับการ์ดแดชบอร์ดระบบงบประมาณ [สีหลัก, ไล่สี]
      ['#2563eb', 'linear-gradient(135deg, #1d4ed8, #3b82f6)'], ['#ea580c', 'linear-gradient(135deg, #c2410c, #f97316)'],
      ['#059669', 'linear-gradient(135deg, #047857, #10b981)'], ['#0891b2', 'linear-gradient(135deg, #0e7490, #06b6d4)'],
      ['#7c3aed', 'linear-gradient(135deg, #6d28d9, #8b5cf6)'], ['#db2777', 'linear-gradient(135deg, #be185d, #ec4899)']];
  ?>
<div class="row g-3 mb-4" data-reveal>
  <?php foreach ($models as $i => $m): if ($m['level'] !== 'type') { continue; } $pct = $m['total'] ? round($m['borrowed'] / $m['total'] * 100) : 0; [$tc, $tg] = $tileColors[$i % 6]; ?>
  <div class="col-sm-6 col-xl-3 reveal-item" style="--d:<?= $i * 70 ?>ms">
    <<?= $isAdmin ? 'a href="equipment_group?g=' . $i . '"' : 'div' ?> class="eq-tile<?= $isAdmin ? ' eq-tile-link' : '' ?>" style="--tc:<?= $tc ?>;--tg:<?= $tg ?>">
      <div class="t-label"><?php if ($m['image']): ?><span class="t-ico t-ico-photo"><img src="<?= h(upload_url($m['image'])) ?>" alt="" loading="lazy"></span>
        <?php else: ?><span class="t-ico"><i class="bi <?= h($m['icon']) ?>"></i></span><?php endif; ?>
        <span class="text-truncate"><?= h($m['label']) ?></span>
        <span class="ms-auto t-sub" title="<?= h(implode(', ', array_keys($m['models']))) ?>"><?= count($m['models']) ?> รุ่น</span></div>
      <div class="d-flex gap-3 mt-2 eq-tile-nums">
        <div><div class="n"><?= number_format($m['borrowed']) ?></div><div class="l"><?= $m['verb'] ?></div></div>
        <div><div class="n"><?= number_format($m['available']) ?></div><div class="l">คงเหลือ</div></div>
        <div><div class="n"><?= number_format($m['total']) ?></div><div class="l">ทั้งหมด</div></div>
        <div class="ms-auto align-self-end t-sub"><?= $m['hold'] ? 'ถือครอง' : 'ยืม' ?> <?= $pct ?>%</div>
      </div>
      <span class="eq-tile-bar"><span class="bar-fill" style="width:<?= $pct ?>%"></span></span>
    </<?= $isAdmin ? 'a' : 'div' ?>>
  </div>
  <?php endforeach; ?>
</div>
<?php $mcColors = ['#2563eb', '#ea580c', '#059669', '#7c3aed', '#db2777', '#0891b2', '#ca8a04', '#4f46e5', '#dc2626', '#0d9488'];   // สีการ์ดรายรุ่น (วนต่อเนื่องทุกหมวด)
$mcI = 0;
foreach ($modelSections as $secTid => $secModels): $secName = trim(preg_replace('/\s*\(.*?\)\s*/u', ' ', $types[$secTid] ?? ''));
  // การ์ดประเภทครุภัณฑ์ (สีเดียวกับการ์ดสรุปการยืมด้านบน) ครอบการ์ดรายรุ่น
  $ti = array_key_first(array_filter($models, fn($x) => $x['level'] === 'type' && $x['type_id'] === $secTid));
  $tgrp = $models[$ti]; [$stc, $stg] = $tileColors[$ti % 6]; ?>
<div class="tm-sec-card mb-4" style="--tc:<?= $stc ?>;--tg:<?= $stg ?>">
  <<?= $isAdmin ? 'a href="equipment_group?g=' . $ti . '"' : 'div' ?> class="tm-sec-head">
    <span class="t-ico"><?php if ($tgrp['image']): ?><img src="<?= h(upload_url($tgrp['image'])) ?>" alt="" loading="lazy"><?php else: ?><i class="bi <?= h($tgrp['icon']) ?>"></i><?php endif; ?></span>
    <span class="min-w-0"><span class="d-block fw-bold"><?= h($secName) ?>แยกตามรุ่น</span>
      <span class="d-block small opacity-75"><?= h($tgrp['label']) ?> · <?= count($secModels) ?> รุ่นที่มี<?= $tgrp['hold'] ? 'ผู้ถือครอง' : 'ผู้ยืม' ?></span></span>
    <span class="ms-auto text-end text-nowrap"><span class="d-block fs-4 fw-bold lh-1"><?= number_format($tgrp['borrowed']) ?><span class="fs-6 fw-normal opacity-75">/<?= number_format($tgrp['total']) ?></span></span>
      <span class="small opacity-75"><?= $tgrp['verb'] ?></span></span>
  </<?= $isAdmin ? 'a' : 'div' ?>>
<div class="row g-3 tm-sec-body" data-reveal>
  <?php $n = 0; foreach ($secModels as $i => $m): $tag = $isAdmin ? 'a' : 'div'; ?>
  <div class="col-md-6 col-xl-4 reveal-item" style="--d:<?= $n++ * 70 ?>ms">
    <<?= $tag ?><?= $isAdmin ? ' href="equipment_group?g=' . $i . '"' : '' ?> class="tm-card<?= $isAdmin ? ' tm-link' : '' ?>" style="--mc:<?= $mcColors[$mcI++ % count($mcColors)] ?>">
      <span class="tm-photo"><?php if ($m['image']): ?><img src="<?= h(upload_url($m['image'])) ?>" alt="" loading="lazy"><?php else: ?><i class="bi <?= h($m['icon']) ?>"></i><?php endif; ?></span>
      <span class="min-w-0 flex-grow-1">
        <span class="d-flex align-items-baseline gap-2"><span class="tm-name text-truncate"><?= h($m['label']) ?></span>
          <span class="ms-auto small text-muted text-nowrap"><?= $m['verb'] ?> <strong class="text-primary"><?= number_format($m['borrowed']) ?></strong>/<?= number_format($m['total']) ?></span></span>
        <?php if ($isAdmin): /* ชื่อผู้ยืม: เฉพาะผู้ดูแล · แสดงชื่อต้น (เกินกำหนด = สีแดง) */ ?>
        <span class="tm-names">
          <?php foreach ($m['loans'] as $l): ?><span class="tm-nm<?= $l['over'] ? ' is-over' : '' ?>" title="<?= h($l['name'] . ' · ' . $l['asset'] . ($l['due'] ? ' · คืน ' . thai_date($l['due']) : '') . ($l['over'] ? ' (เกินกำหนด)' : '')) ?>"><?= h(person_first_name($l['name'])) ?></span><?php endforeach; ?>
        </span>
        <?php endif; ?>
      </span>
    </<?= $tag ?>>
  </div>
  <?php endforeach; ?>
</div>
</div>
<?php endforeach; ?>
<style>
.tm-sec-card{border-radius:18px;background:color-mix(in srgb,var(--tc) 6%,var(--bs-body-bg,#fff));border:1px solid color-mix(in srgb,var(--tc) 25%,#fff);
  box-shadow:0 6px 18px color-mix(in srgb,var(--tc) 14%,transparent);overflow:hidden}
.tm-sec-head{display:flex;align-items:center;gap:.75rem;padding:.8rem 1.1rem;background:var(--tg);color:#fff;text-decoration:none}
a.tm-sec-head:hover,a.tm-sec-head:focus-visible{color:#fff;filter:brightness(1.05)}
.tm-sec-head .t-ico{flex:none;width:46px;height:46px;border-radius:12px;background:#fff;display:grid;place-items:center;color:var(--tc);font-size:1.4rem;overflow:hidden}
.tm-sec-head .t-ico img{width:100%;height:100%;object-fit:contain;padding:4px}
.tm-sec-body{padding:1rem;margin:0}
@media print{.tm-sec-card{box-shadow:none;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
.tm-card{--mc:#2563eb;height:100%;display:flex;gap:.75rem;align-items:flex-start;padding:.7rem .8rem .7rem .9rem;border-radius:14px;
  background:linear-gradient(135deg,color-mix(in srgb,var(--mc) 14%,#fff),color-mix(in srgb,var(--mc) 5%,#fff));
  border:1px solid color-mix(in srgb,var(--mc) 30%,#fff);border-left:6px solid var(--mc);
  box-shadow:0 3px 10px color-mix(in srgb,var(--mc) 12%,transparent);color:inherit;text-decoration:none;transition:transform .15s,box-shadow .15s}
.tm-link:hover,.tm-link:focus-visible{color:inherit;transform:translateY(-2px);box-shadow:0 8px 20px color-mix(in srgb,var(--mc) 25%,transparent)}
.tm-card .tm-name{color:color-mix(in srgb,var(--mc) 75%,#000)}
.tm-card .text-primary{color:var(--mc)!important}
.tm-photo{flex:none;width:48px;height:48px;border-radius:12px;border:1px solid color-mix(in srgb,var(--mc) 30%,#fff);display:grid;place-items:center;overflow:hidden;background:#fff;color:#adb5bd;font-size:1.4rem}
.tm-photo img{width:100%;height:100%;object-fit:contain;padding:3px}
.tm-name{font-weight:700}
.tm-names{display:flex;flex-wrap:wrap;gap:.25rem;margin-top:.35rem}
.tm-nm{font-size:.78rem;padding:.05rem .5rem;border-radius:999px;background:#fff;color:color-mix(in srgb,var(--mc) 80%,#000);
  border:1px solid color-mix(in srgb,var(--mc) 35%,#fff);white-space:nowrap}
.tm-nm.is-over{background:#dc2626;color:#fff;border-color:#dc2626;font-weight:600}
@media (prefers-reduced-motion:reduce){.tm-card{transition:none}.tm-link:hover{transform:none}}
@media print{.tm-card{box-shadow:none;break-inside:avoid;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
.eq-tile{display:block;height:100%;border-radius:16px;padding:1rem 1.15rem;color:#fff;text-decoration:none;background:var(--tg);
  box-shadow:0 6px 18px color-mix(in srgb,var(--tc) 30%,transparent);transition:transform .15s,box-shadow .15s}
.eq-tile-link:hover,.eq-tile-link:focus-visible{color:#fff;transform:translateY(-2px);box-shadow:0 10px 24px color-mix(in srgb,var(--tc) 40%,transparent)}
.eq-tile .t-label{font-size:.95rem;font-weight:600;display:flex;align-items:center;gap:.45rem;min-width:0}
.eq-tile .t-ico{flex:none;width:32px;height:32px;border-radius:10px;display:grid;place-items:center;background:rgba(255,255,255,.2)}
.eq-tile .t-ico-photo{width:54px;height:54px;border-radius:14px;background:#fff;padding:4px;box-shadow:0 3px 10px rgba(0,0,0,.18)}
.eq-tile .t-ico-photo img{width:100%;height:100%;object-fit:contain;transition:transform .2s}
.eq-tile-link:hover .t-ico-photo img{transform:scale(1.1)}
@media (prefers-reduced-motion:reduce){.eq-tile .t-ico-photo img{transition:none}}
.eq-tile .t-sub{font-size:.78rem;color:rgba(255,255,255,.85);white-space:nowrap}
.eq-tile-nums .n{font-size:1.6rem;font-weight:800;line-height:1.15}
.eq-tile-nums .l{font-size:.75rem;color:rgba(255,255,255,.85)}
.eq-tile-bar{display:block;height:8px;margin-top:.5rem;border-radius:6px;background:rgba(255,255,255,.28);overflow:hidden}
.eq-tile-bar .bar-fill{background:#fff}
@media print{.eq-tile{transform:none!important;box-shadow:none!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style>
<?php endif; ?>
<div class="card mb-4">
  <div class="card-header d-flex align-items-center"><strong><i class="bi bi-pie-chart"></i> สรุปครุภัณฑ์ตามประเภท</strong>
    <?php if ($isAdmin): ?><span class="ms-auto small text-muted no-print">คลิกตัวเลขเพื่อดูรายการ</span><?php endif; ?></div>
  <div class="table-responsive">
    <table class="table align-middle mb-0 text-center eq-summary">
      <thead><tr>
        <th class="text-start">ประเภทครุภัณฑ์</th><th>ทั้งหมด</th>
        <th class="text-success">ใช้งานตามปกติ</th><th class="text-warning-emphasis">เสียรอซ่อม</th><th class="text-secondary">รอจำหน่าย</th>
        <th class="text-primary">กำลังยืม</th><th class="text-success">ว่างให้ยืม</th>
      </tr></thead>
      <tbody>
      <?php
      $sumRow = function (string $label, array $s, ?int $typeId) use ($link, $isAdmin) {
          // เจ้าหน้าที่: เห็นเฉพาะตัวเลข (ไม่มีลิงก์ไปตารางครุภัณฑ์)
          $c = fn($k, $f) => !$s[$k] ? '<span class="text-muted">0</span>'
              : ($isAdmin ? '<a href="' . h($link(['type' => $typeId] + $f)) . '">' . number_format($s[$k]) . '</a>' : number_format($s[$k]));
          echo '<tr' . ($typeId === null ? ' class="table-light fw-semibold"' : '') . '><td class="text-start">' . h($label) . '</td>'
              . '<td class="fw-semibold">' . $c('total', []) . '</td>'
              . '<td>' . $c('normal', ['status' => 'normal']) . '</td>'
              . '<td>' . $c('repair', ['status' => 'repair']) . '</td>'
              . '<td>' . $c('dispose', ['status' => 'dispose']) . '</td>'
              . '<td>' . $c('borrowed', ['loan' => 'borrowed']) . '</td>'
              . '<td>' . $c('available', ['loan' => 'available']) . '</td></tr>';
      };
      foreach ($types as $tid => $tname) {
          if (isset($summary[$tid])) {
              $sumRow($tname, $summary[$tid], $tid);
          }
      }
      if (isset($summary[0])) {
          $sumRow('ไม่ระบุประเภท', $summary[0], null);
      }
      if ($summary) {
          $sumRow('รวมทั้งหมด', $totals, null);
      } else {
          echo '<tr><td colspan="7" class="text-muted py-4">ยังไม่มีข้อมูลครุภัณฑ์' . ($isAdmin ? ' — เพิ่มทีละรายการ หรือนำเข้าจากไฟล์ CSV' : '') . '</td></tr>';
      }
      ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($isAdmin && !$showList): /* ยังไม่คลิกดูรายการ → แสดงปุ่มแทนตาราง */ ?>
<div class="card" id="list"><div class="card-body text-center py-4">
  <a href="equipment?all=1#list" class="btn btn-primary btn-lg"><i class="bi bi-list-ul"></i> แสดงรายการครุภัณฑ์ทั้งหมด (<?= number_format(count($rows)) ?> รายการ)</a>
  <div class="small text-muted mt-2">หรือคลิกตัวเลขในตารางสรุปด้านบนเพื่อดูเฉพาะกลุ่ม</div>
</div></div>
<?php elseif ($isAdmin): /* ตารางครุภัณฑ์: เฉพาะผู้ดูแล */ ?>
<div class="card" id="list">
  <div class="card-header no-print">
    <form class="row g-2 align-items-center" action="equipment#list">
      <div class="col-lg-3 col-md-6"><input name="q" class="form-control" placeholder="ค้นหาเลขครุภัณฑ์ / ยี่ห้อ / รุ่น / ผู้ยืม/ผู้ถือครอง" value="<?= h($q) ?>"></div>
      <div class="col-lg-3 col-md-6"><select name="type" class="form-select" onchange="this.form.submit()">
        <option value="">ทุกประเภท</option>
        <?php foreach ($types as $tid => $tname): ?><option value="<?= (int)$tid ?>" <?= $fType === (int)$tid ? 'selected' : '' ?>><?= h($tname) ?></option><?php endforeach; ?>
      </select></div>
      <div class="col-lg-2 col-md-4"><select name="status" class="form-select" onchange="this.form.submit()">
        <option value="">ทุกสภาพ</option>
        <?php foreach (EQ_STATUS as $k => $s): ?><option value="<?= $k ?>" <?= $fStatus === $k ? 'selected' : '' ?>><?= h($s[0]) ?></option><?php endforeach; ?>
      </select></div>
      <div class="col-lg-2 col-md-4"><select name="loan" class="form-select" onchange="this.form.submit()">
        <option value="">การยืมทั้งหมด</option>
        <option value="borrowed" <?= $fLoan === 'borrowed' ? 'selected' : '' ?>><?= $fHold ? 'ถือครอง/กำลังยืม' : 'กำลังยืม' ?></option>
        <option value="available" <?= $fLoan === 'available' ? 'selected' : '' ?>>ว่างให้ยืม</option>
        <option value="other" <?= $fLoan === 'other' ? 'selected' : '' ?>>เสีย/รอจำหน่าย (ไม่มีผู้ยืม)</option>
      </select></div>
      <?php if ($fHold): ?><input type="hidden" name="hold" value="1"><?php endif; ?>
      <?php if ($fModel !== ''): ?><div class="col-auto"><input type="hidden" name="model" value="<?= h($fModel) ?>">
        <span class="badge text-bg-info fw-normal">รุ่น: <?= h($fModel) ?></span></div><?php endif; ?>
      <div class="col-auto"><button class="btn btn-outline-secondary"><i class="bi bi-search"></i></button>
        <?php if ($hasFilter): ?><a href="equipment?all=1#list" class="btn btn-link">ล้างตัวกรอง</a><?php endif; ?>
        <a href="equipment" class="btn btn-link text-muted">ซ่อนรายการ</a></div>
      <?php if ($view === 'grid'): ?><input type="hidden" name="view" value="grid"><?php endif; ?>
      <input type="hidden" name="all" value="1">
      <div class="col-auto ms-auto d-flex gap-2">
        <div class="btn-group" role="group" aria-label="มุมมอง">
          <a href="equipment?<?= h($filterQs) ?>#list" class="btn btn-outline-secondary<?= $view === 'table' ? ' active' : '' ?>" title="มุมมองตาราง"><i class="bi bi-list-ul"></i></a>
          <a href="equipment?<?= h($filterQs . ($filterQs ? '&' : '') . 'view=grid') ?>#list" class="btn btn-outline-secondary<?= $view === 'grid' ? ' active' : '' ?>" title="มุมมองรูปภาพ"><i class="bi bi-grid-3x3-gap"></i></a>
        </div>
        <button type="button" class="btn btn-light" onclick="window.print()"><i class="bi bi-printer"></i> พิมพ์</button></div>
    </form>
  </div>
  <form method="post" id="bulkForm">
    <?= csrf_field() ?><input type="hidden" name="back" value="<?= h($filterQs) ?>">
    <?php if ($view === 'grid'): ?>
    <div class="eq-grid" data-reveal>
      <?php foreach ($rows as $i => $e): $loan = $activeLoans[(int)$e['id']] ?? null; ?>
      <div class="eq-card reveal-item" style="--d:<?= min($i, 12) * 40 ?>ms">
        <span class="eq-card-status"><?= eq_status_badge($e['status']) ?></span>
        <?= eq_thumb($e['image_path'], 150, $e['type_name'], trim(($e['asset_no'] ? $e['asset_no'] . ' · ' : '') . eq_model_name($e))) ?>
        <div class="eq-card-body">
          <a href="equipment_view?id=<?= (int)$e['id'] ?>" class="fw-semibold text-decoration-none"><?= h(eq_model_name($e)) ?></a>
          <span class="font-monospace small"><?= $e['asset_no'] ? h($e['asset_no']) : '<span class="text-muted fst-italic">(ยังไม่มีเลข)</span>' ?></span>
          <span class="small text-muted"><?= h($e['type_name'] ?? '-') ?><?= $e['fiscal_year'] ? ' · ปี ' . h($e['fiscal_year']) : '' ?></span>
          <span class="small mt-auto pt-1"><?php if ($loan): ?><a href="loan_view?id=<?= (int)$loan['loan_id'] ?>" class="text-decoration-none"><i class="bi bi-person-fill text-primary"></i> <?= h($loan['borrower_name']) ?></a>
            <?php if ($loan['due_date'] < date('Y-m-d')): ?><span class="badge text-bg-danger">เกินกำหนด</span><?php endif; ?>
          <?php elseif ($e['assigned_name']): ?><i class="bi bi-person-workspace text-success"></i> <?= h($e['assigned_name']) ?>
          <?php else: ?><span class="text-muted">ว่าง</span><?php endif; ?></span>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (!$rows): ?><div class="text-center text-muted py-5" style="grid-column:1/-1">ไม่พบรายการ</div><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table table-hover align-middle mb-0 eq-table">
        <thead><tr>
          <?php if ($isAdmin): ?><th class="no-print" style="width:32px"><input type="checkbox" class="form-check-input" id="checkAll"></th><?php endif; ?>
          <th class="text-center">ที่</th><th class="text-center">รูป</th><th>เลขครุภัณฑ์</th><th>ประเภท</th><th>ยี่ห้อ</th><th>รุ่น (Model)</th>
          <th class="text-center">ปีงบ</th><th class="text-center">อายุ</th><th>สภาพการใช้งาน</th><th>ผู้ยืม/ผู้ถือครอง</th><th>หมายเหตุ</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $i => $e): $loan = $activeLoans[(int)$e["id"]] ?? null; $age = equipment_age($e['fiscal_year'] ? (int)$e['fiscal_year'] : null); ?>
          <tr>
            <?php if ($isAdmin): ?><td class="no-print"><input type="checkbox" class="form-check-input row-check" name="ids[]" value="<?= (int)$e['id'] ?>"></td><?php endif; ?>
            <td class="text-center text-muted"><?= $i + 1 ?></td>
            <td class="text-center py-1"><?= eq_thumb($e['image_path'], 44, $e['type_name'], trim(($e['asset_no'] ? $e['asset_no'] . ' · ' : '') . eq_model_name($e))) ?></td>
            <td class="text-nowrap"><a href="equipment_view?id=<?= (int)$e['id'] ?>" class="text-decoration-none font-monospace small"><?= $e['asset_no'] ? h($e['asset_no']) : '<span class="text-muted fst-italic">(ยังไม่มีเลข)</span>' ?></a></td>
            <td class="small"><?= h($e['type_name'] ?? '-') ?></td>
            <td><?= h($e['brand']) ?></td>
            <td><a href="equipment_view?id=<?= (int)$e['id'] ?>" class="text-decoration-none text-reset"><?= h($e['model']) ?></a></td>
            <td class="text-center"><?= h($e['fiscal_year']) ?></td>
            <td class="text-center"><?= $age === null ? '-' : $age ?></td>
            <td class="text-nowrap"><?= eq_status_badge($e['status']) ?></td>
            <td class="small eq-person"><?php if ($loan): ?>
              <a href="loan_view?id=<?= (int)$loan['loan_id'] ?>" class="text-decoration-none">
                <i class="bi bi-person-fill text-primary"></i> <?= h($loan['borrower_name']) ?></a>
              <div class="text-muted">คืน <?= h(thai_date($loan['due_date'])) ?>
                <?php if ($loan['due_date'] < date('Y-m-d')): ?><span class="badge text-bg-danger">เกินกำหนด</span><?php endif; ?></div>
            <?php elseif ($e['assigned_name']): ?>
              <i class="bi bi-person-workspace text-success"></i> <?= h($e['assigned_name']) ?><div class="text-muted">ผู้ถือครอง</div>
            <?php else: ?><span class="text-muted">-</span><?php endif; ?></td>
            <td class="small text-muted"><?= h($e['note']) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="12" class="text-center text-muted py-5">ไม่พบรายการ</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
    <div class="card-footer d-flex flex-wrap gap-2 align-items-center">
      <span class="small text-muted">แสดง <?= count($rows) ?> รายการ</span>
      <?php if ($isAdmin && $rows && $view === 'table'): ?>
        <div class="ms-auto d-flex gap-2 align-items-center no-print">
          <span class="small">รายการที่เลือก <strong id="checkedCount">0</strong> →</span>
          <select name="bulk_status" class="form-select form-select-sm" style="width:auto">
            <option value="">เปลี่ยนสภาพเป็น…</option>
            <?php foreach (EQ_STATUS as $k => $s): ?><option value="<?= $k ?>"><?= h($s[0]) ?></option><?php endforeach; ?>
          </select>
          <button class="btn btn-sm btn-primary">บันทึก</button>
        </div>
      <?php endif; ?>
    </div>
  </form>
</div>
<script>
(() => {
  const all = document.getElementById('checkAll');
  const boxes = () => document.querySelectorAll('.row-check');
  const count = () => { const n = document.querySelectorAll('.row-check:checked').length; const el = document.getElementById('checkedCount'); if (el) el.textContent = n; };
  all?.addEventListener('change', () => { boxes().forEach(b => b.checked = all.checked); count(); });
  document.addEventListener('change', e => { if (e.target.classList.contains('row-check')) count(); });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>
