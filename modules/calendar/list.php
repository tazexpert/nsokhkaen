<?php
/** ตารางกิจกรรมตามช่วงวันที่ (ค่าเริ่มต้น: วันนี้ + 30 วัน) · ค้นหาจากชื่อกิจกรรม/สถานที่ (ในช่วงวันที่ หรือทุกช่วงวันที่) */
require_once __DIR__ . '/bootstrap.php';
$me = require_module_or_guest(CAL_MODULE);
$valid = fn($d) => is_string($d) && DateTime::createFromFormat('!Y-m-d', $d) ? $d : null;
$from = $valid($_GET['from'] ?? null) ?? date('Y-m-d');
$to = $valid($_GET['to'] ?? null) ?? date('Y-m-d', strtotime($from . ' +30 days'));
if ($to < $from) {
    $to = $from;
}
$guest = !empty($me['is_guest']);            // ผู้เยี่ยมชม: ดูได้อย่างเดียว ไม่มี "งานของฉัน"
$mine = !$guest && !empty($_GET['mine']);
$duty = !empty($_GET['duty']);              // ค่าเริ่มต้นไม่แสดงเวรสำนักงาน (เลือกแสดงได้)
$guard = !empty($_GET['guard']);            // ค่าเริ่มต้นไม่แสดงเวรศาลากลาง (เลือกแสดงได้)
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$all = $q !== '' && !empty($_GET['all']);   // ค้นหาทุกช่วงวันที่ (ไม่สนใจวันที่ที่เลือก)
const CAL_SEARCH_MAX = 500;
$events = $all ? cal_events_between('1000-01-01', '9999-12-31', $mine ? $me['id'] : null, $duty, $guard, $q, CAL_SEARCH_MAX + 1)
               : cal_events_between($from, $to, $mine ? $me['id'] : null, $duty, $guard, $q);
$more = $all && count($events) > CAL_SEARCH_MAX;
if ($more) {
    $events = array_slice($events, 0, CAL_SEARCH_MAX);
}

$active = $mine ? 'mine' : 'list';
$pageTitle = $mine ? 'งานของฉัน' : 'ตารางกิจกรรม';
$pageActions = (cal_can('editor') ? '<a href="event_form" class="btn btn-primary"><i class="bi bi-plus-lg"></i> เพิ่มกิจกรรม</a>' : '');
require __DIR__ . '/header.php';
?>
<div class="card">
  <div class="card-header cal-month-head no-print">
    <form class="row g-2 align-items-center">
      <div class="col-12 col-md-auto"><div class="input-group input-group-sm"><span class="input-group-text"><i class="bi bi-search"></i></span>
        <input type="search" name="q" class="form-control" value="<?= h($q) ?>" placeholder="ค้นหาชื่อกิจกรรม / สถานที่" style="min-width:16rem"></div></div>
      <div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" name="all" value="1" id="all" <?= $all || ($q === '' && !empty($_GET['all'])) ? 'checked' : '' ?>>
        <label class="form-check-label" for="all" title="ค้นหาโดยไม่จำกัดช่วงวันที่">ทุกช่วงวันที่</label></div></div>
      <div class="col-auto"><input type="date" name="from" class="form-control form-control-sm" value="<?= h($from) ?>"></div>
      <div class="col-auto">ถึง</div>
      <div class="col-auto"><input type="date" name="to" class="form-control form-control-sm" value="<?= h($to) ?>"></div>
      <div class="col-auto<?= $guest ? ' d-none' : '' ?>"><div class="form-check"><input class="form-check-input" type="checkbox" name="mine" value="1" id="mine" <?= $mine ? 'checked' : '' ?>>
        <label class="form-check-label" for="mine">เฉพาะงานของฉัน</label></div></div>
      <div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" name="duty" value="1" id="duty" <?= $duty ? 'checked' : '' ?> onchange="this.form.submit()">
        <label class="form-check-label" for="duty">แสดงเวรสำนักงาน</label></div></div>
      <div class="col-auto"><div class="form-check"><input class="form-check-input" type="checkbox" name="guard" value="1" id="guard" <?= $guard ? 'checked' : '' ?> onchange="this.form.submit()">
        <label class="form-check-label" for="guard">แสดงเวรศาลากลาง</label></div></div>
      <div class="col-auto"><button class="btn btn-sm btn-light"><i class="bi bi-search"></i> แสดง</button></div>
      <div class="col-auto ms-auto"><button type="button" class="btn btn-sm btn-light" onclick="window.print()"><i class="bi bi-printer"></i> พิมพ์</button></div>
    </form>
  </div>
  <div class="px-3 pt-2 small text-muted"><?php if ($q !== ''): ?><i class="bi bi-search"></i> ค้นหา "<b><?= h($q) ?></b>" · <?php endif; ?>
    <?= $all ? 'ทุกช่วงวันที่' : h(cal_date_text($from)) . ' – ' . h(cal_date_text($to)) ?> · <?= count($events) ?><?= $more ? '+' : '' ?> กิจกรรม
    <?php if ($q !== ''): ?> · <a href="?<?= h(http_build_query(array_filter(['from' => $all ? null : $from, 'to' => $all ? null : $to, 'mine' => $mine ? 1 : null, 'duty' => $duty ? 1 : null, 'guard' => $guard ? 1 : null]))) ?>" class="no-print">ล้างการค้นหา</a><?php endif; ?></div>
  <?php if ($more): ?><div class="px-3 small text-warning">แสดง <?= CAL_SEARCH_MAX ?> รายการแรก — ระบุคำค้นให้ละเอียดขึ้น หรือเลือกช่วงวันที่</div><?php endif; ?>
  <?php if (!$events && $q !== ''): ?>
    <div class="text-center text-muted py-4"><i class="bi bi-search fs-3 d-block"></i>ไม่พบกิจกรรมที่ตรงกับ "<?= h($q) ?>"<?= $all ? '' : ' ในช่วงวันที่นี้ — ลองเลือก "ทุกช่วงวันที่"' ?></div>
  <?php else: ?>
  <?= cal_render_table($events, $all ? '' : $from, $me['id']) ?>
  <?php endif; ?>
</div>
<script>
// เลือก "ทุกช่วงวันที่" = ไม่ใช้ช่องวันที่ (ค้นหาทุกช่วง)
(() => {
  const all = document.getElementById('all'), dates = document.querySelectorAll('input[name=from], input[name=to]');
  const sync = () => dates.forEach(d => { d.disabled = all.checked; });
  all.addEventListener('change', sync);
  sync();
})();
</script>
<?= cal_modal_script() ?>
<?php require __DIR__ . '/footer.php'; ?>
