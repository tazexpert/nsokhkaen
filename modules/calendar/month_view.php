<?php
/**
 * ปฏิทินรายเดือน (ใช้ร่วมกัน: หน้าปฏิทินรายเดือน index.php และหน้าหลัก home_widget.php)
 *   ต้องกำหนดก่อน include: $me (ผู้ใช้/ผู้เยี่ยมชม) · $m (Y-m) · $mine · $guest
 *   $calBase = คำนำหน้าลิงก์ในระบบปฏิทิน ('' ในระบบปฏิทิน / module_url('calendar') บนหน้าหลัก)
 *   $qs = fn(['m' => …, 'mine' => …]) → ลิงก์เปลี่ยนเดือน/ทุกคน · $calAutoOpen = เปิด popup สรุปรายวันทันที
 */
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/att_lib.php';
$first = $m . '-01';
$last = date('Y-m-t', strtotime($first));
$gridStart = date('Y-m-d', strtotime($first . ' -' . date('w', strtotime($first)) . ' days'));          // อาทิตย์ก่อนวันที่ 1
$gridEnd = date('Y-m-d', strtotime($last . ' +' . (6 - (int)date('w', strtotime($last))) . ' days'));    // เสาร์หลังวันสุดท้าย
$events = cal_events_between($gridStart, $gridEnd, $mine ? $me['id'] : null);
$assignees = cal_assignees(array_column($events, 'id'));
$holidays = cal_holidays($gridStart, $gridEnd);       // วันหยุดราชการ/วันหยุดพิเศษ (นอกจากเสาร์-อาทิตย์) — แสดงสีเทา + ชื่อวันหยุด
$byDay = [];
foreach ($events as $e) {
    $d = max($e['event_date'], $gridStart);
    $end = min($e['end_date'] ?: $e['event_date'], $gridEnd);
    for (; $d <= $end; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        $byDay[$d][] = $e;
    }
}
// ในช่องวันที่: เวร สนง. เป็นรายการแรก → เวรศาลากลาง → กิจกรรมอื่นตามเวลา
$shiftRank = fn(array $e) => cal_is_duty($e) ? 0 : (cal_is_guard($e) ? 1 : 2);
foreach ($byDay as &$list) {
    uksort($list, fn($i, $j) => [$shiftRank($list[$i]), $i] <=> [$shiftRank($list[$j]), $j]);
    $list = array_values($list);
}
unset($list);
// เวลาปฏิบัติราชการของตนเอง (ส่วนตัว): มาสาย / ขาดราชการ / ลงเวลาไม่ครบ / รับรองแล้ว
$attItems = [];
if (!$guest) {
    try {
        $attItems = array_filter(att_user_statuses((int)$me['id'], $gridStart, $gridEnd), 'att_is_certify_item');
    } catch (PDOException $e) {
        // ยังไม่ได้รัน migration cal_attendance
    }
}
// สรุปรายวัน (คลิกวันที่ → popup): 1. เวรสำนักงาน / เวรศาลากลาง · 2. กิจกรรม (หัว = ชื่อกิจกรรม ตามเวลา + ผู้รับผิดชอบเรียงตามลำดับบุคลากร)
$staffOrder = array_flip(array_keys(cal_users()));
$nameOf = [];
if ($allIds = array_unique(array_merge([], ...array_values($assignees)))) {
    foreach (db()->query('SELECT id, full_name FROM core_users WHERE id IN (' . implode(',', array_map('intval', $allIds)) . ')') as $u) {
        $nameOf[(int)$u['id']] = preg_replace('/\s+/u', ' ', trim($u['full_name']));
    }
}
$dayInfo = [];
foreach ($byDay as $d => $list) {
    $info = ['duty' => [], 'guard' => [], 'events' => []];
    usort($list, fn($a, $b) => [(string)$a['start_time'], (int)$a['id']] <=> [(string)$b['start_time'], (int)$b['id']]);
    foreach ($list as $e) {
        $ids = $assignees[(int)$e['id']] ?? [];
        $names = array_values(array_filter(array_map(fn($id) => $nameOf[$id] ?? null, $ids)));
        if (cal_is_duty($e)) {
            $info['duty'] = array_values(array_unique(array_merge($info['duty'], $names ?: [$e['title']])));
            continue;
        }
        if (cal_is_guard($e)) {                        // "เวรศาลากลาง-กลางคืน (ผู้ตรวจเวร): ชื่อ, ชื่อ" แยกบรรทัดตามช่วง/หน้าที่
            usort($ids, fn($a, $b) => [$staffOrder[$a] ?? PHP_INT_MAX, $a] <=> [$staffOrder[$b] ?? PHP_INT_MAX, $b]);
            $info['guard'][] = cal_guard_short($e['title']) . ': ' . (implode(', ', array_filter(array_map(fn($id) => $nameOf[$id] ?? null, $ids))) ?: '-');
            continue;
        }
        $item = ['id' => (int)$e['id'], 'title' => $e['title'], 'loc' => (string)$e['location'], 'priv' => cal_is_private($e),
                 't' => ($e['end_date'] && $e['end_date'] !== $e['event_date'] ? cal_range_text($e) . ' · ' : '') . cal_time_text($e)];
        usort($ids, fn($a, $b) => [$staffOrder[$a] ?? PHP_INT_MAX, $a] <=> [$staffOrder[$b] ?? PHP_INT_MAX, $b]);
        $item['names'] = array_map(fn($id) => $nameOf[$id] ?? ('#' . $id), $ids);
        $info['events'][] = $item;
    }
    $dayInfo[$d] = $info;
}

// เวรในช่องวันที่: "เวร สนง. : ชื่อ, ชื่อ" / "เวรศาลากลาง : ชื่อ" (ชื่อต้น ไม่มีคำนำหน้า/นามสกุล · ชี้เมาส์เห็นชื่อเต็ม)
$firstName = fn(string $n) => explode(' ', preg_replace('/^(นางสาว|นาง|นาย|ว่าที่ร้อยตรี|ว่าที่ ร\.ต\.|ว่าที่ร\.ต\.|ดร\.)\s*/u', '', $n))[0];
$dutyLabel = function (array $e) use ($assignees, $staffOrder, $nameOf, $firstName) {
    $ids = $assignees[(int)$e['id']] ?? [];
    usort($ids, fn($a, $b) => [$staffOrder[$a] ?? PHP_INT_MAX, $a] <=> [$staffOrder[$b] ?? PHP_INT_MAX, $b]);
    $names = array_filter(array_map(fn($id) => isset($nameOf[$id]) ? $firstName($nameOf[$id]) : null, $ids));
    return (cal_is_duty($e) ? 'เวร สนง.' : cal_guard_short($e['title'])) . ' : ' . ($names ? implode(', ', $names) : '-');
};

$ts = strtotime($first);
$prev = date('Y-m', strtotime($first . ' -1 month'));
$next = date('Y-m', strtotime($first . ' +1 month'));
$today = date('Y-m-d');
?>
<div class="card">
  <div class="card-header cal-month-head d-flex flex-wrap align-items-center gap-2">
    <a href="<?= h($qs(['m' => $prev])) ?>" class="btn btn-light btn-sm"><i class="bi bi-chevron-left"></i></a>
    <h2 class="h5 mb-0 mx-1"><?= h(thai_month_long((int)date('n', $ts))) ?> <?= (int)date('Y', $ts) + 543 ?></h2>
    <a href="<?= h($qs(['m' => $next])) ?>" class="btn btn-light btn-sm"><i class="bi bi-chevron-right"></i></a>
    <a href="<?= h($qs(['m' => date('Y-m')])) ?>" class="btn btn-outline-secondary btn-sm">เดือนนี้</a>
    <?php // ค้นหากิจกรรม (ชื่อกิจกรรม/สถานที่ ทุกช่วงวันที่) → ตารางกิจกรรม ?>
    <form action="<?= h($calBase) ?>list" class="no-print" role="search"><input type="hidden" name="all" value="1"><?php if ($mine): ?><input type="hidden" name="mine" value="1"><?php endif; ?>
      <div class="input-group input-group-sm"><input type="search" name="q" class="form-control" placeholder="ค้นหาชื่อกิจกรรม / สถานที่" aria-label="ค้นหากิจกรรม" required style="width:14rem">
        <button class="btn btn-light" title="ค้นหา"><i class="bi bi-search"></i></button></div></form>
    <div class="btn-group btn-group-sm ms-auto<?= $guest ? ' invisible' : '' ?>">
      <a href="<?= h($qs(['mine' => null])) ?>" class="btn btn-outline-primary<?= $mine ? '' : ' active' ?>">ทุกคน</a>
      <a href="<?= h($qs(['mine' => 1])) ?>" class="btn btn-outline-primary<?= $mine ? ' active' : '' ?>">เฉพาะงานของฉัน</a>
    </div>
    <a href="<?= h($calBase) ?>list?from=<?= h($first) ?>&to=<?= h($last) ?><?= $mine ? '&mine=1' : '' ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-list-task"></i> แบบตาราง</a>
    <?php if ($mine): ?><a href="<?= h($calBase) ?>ical?download=1" class="btn btn-outline-success btn-sm" title="ดาวน์โหลดไฟล์ .ics งานของฉัน (ย้อนหลัง 6 เดือน – ล่วงหน้า 1 ปี) แล้วนำเข้าใน Google Calendar: การตั้งค่า → นำเข้าและส่งออก"><i class="bi bi-google"></i> ส่งออกไปยัง Google Calendar</a><?php endif; ?>
  </div>
  <div class="cal-grid">
    <?php foreach (CAL_WEEKDAYS_SHORT as $i => $w): ?><div class="cal-wd<?= $i === 0 ? ' sun' : '' ?>"><?= $w ?></div><?php endforeach; ?>
    <?php for ($d = $gridStart; $d <= $gridEnd; $d = date('Y-m-d', strtotime($d . ' +1 day'))):
        $out = substr($d, 0, 7) !== $m; ?>
      <div class="cal-cell<?= $out ? ' out' : '' ?><?= $d === $today ? ' today' : '' ?><?= isset($holidays[$d]) ? ' holiday' : '' ?>" data-date="<?= $d ?>" data-label="<?= h(cal_date_text($d)) ?>"<?= isset($holidays[$d]) ? ' data-holiday="' . h($holidays[$d]) . '"' : '' ?>>
        <div class="cal-dnum"><?php if (cal_can('editor')): ?><a href="<?= h($calBase) ?>event_form?date=<?= $d ?>" class="cal-add" title="เพิ่มกิจกรรมวันนี้"><i class="bi bi-plus"></i></a><?php endif; ?><?= $d === $today ? '<span class="cal-today-tag">วันนี้</span>' : '' ?><span class="cal-n"><?= substr($d, 8, 2) ?></span></div>
        <?php if (isset($holidays[$d])): ?><div class="cal-holiday" title="วันหยุด"><i class="bi bi-flag-fill"></i> <?= h($holidays[$d]) ?></div><?php endif; ?>
        <?php foreach ($byDay[$d] ?? [] as $e): $isMine = in_array($me['id'], $assignees[(int)$e['id']] ?? [], true); ?>
          <a href="<?= h($calBase) ?>event_view?id=<?= (int)$e['id'] ?>" class="cal-ev<?= cal_is_duty($e) ? ' duty' : '' ?><?= cal_is_guard($e) ? ' guard' : '' ?><?= $isMine ? ' mine' : '' ?>" title="<?= h(cal_is_shift($e) ? $e['title'] . ': ' . implode(', ', array_map(fn($id) => $nameOf[$id] ?? '', $assignees[(int)$e['id']] ?? [])) : cal_time_text($e) . ' ' . $e['title'] . ($e['location'] ? ' @ ' . $e['location'] : '')) ?>">
            <?php if ($e['start_time'] && $d === $e['event_date'] && !cal_is_guard($e)): ?><span class="t"><?= cal_time_thai($e['start_time']) ?></span><?php endif; ?><?= cal_is_private($e) ? '<i class="bi bi-lock-fill me-1" title="ส่วนตัว"></i>' : '' ?><?= h(cal_is_shift($e) ? $dutyLabel($e) : $e['title']) ?></a>
        <?php endforeach; ?>
        <?php if (isset($attItems[$d])): $ai = $attItems[$d]; ?>
          <a href="<?= h($calBase) ?>att_view?date=<?= $d ?>" class="cal-ev att-ev<?= $ai['cls'] === 'att-cert' ? ' done' : ($ai['cls'] === 'att-late' ? ' late' : '') ?>" title="<?= h($ai['title']) ?> (เห็นเฉพาะคุณ)"><i class="bi bi-lock-fill me-1"></i><?= h(att_item_title($ai)) ?></a>
        <?php endif; ?>
      </div>
    <?php endfor; ?>
  </div>
  <div class="card-footer small text-muted"><?php if (!$guest): ?><span class="cal-ev mine d-inline-block px-2">งานของคุณ</span> <?php endif; ?><span class="cal-ev d-inline-block px-2">งานของผู้อื่น</span> <span class="cal-ev duty d-inline-block px-2">เวรสำนักงาน</span> <span class="cal-ev guard d-inline-block px-2">เวรศาลากลาง</span><?php if (!$guest): ?> <span class="cal-ev att-ev d-inline-block px-2"><i class="bi bi-lock-fill me-1"></i>ขาดราชการ/ลงเวลาไม่ครบ (เห็นเฉพาะคุณ)</span> <span class="cal-ev att-ev late d-inline-block px-2">มาสาย</span> <span class="cal-ev att-ev done d-inline-block px-2">รับรองการมาปฏิบัติราชการ</span><?php endif; ?> · คลิกกิจกรรมเพื่อดูรายละเอียด</div>
</div>
<div class="cal-day-panel d-none" id="dayPanel" role="dialog" aria-labelledby="dayPanelTitle">
  <div class="cal-day-head" id="dayPanelHead" title="ลากเพื่อย้ายตำแหน่ง">
    <i class="bi bi-grip-vertical"></i>
    <div class="cal-day-date"><div class="d" id="dayPanelD"></div><div class="m" id="dayPanelM"></div></div>
    <div class="min-w-0 flex-grow-1"><div class="small"><i class="bi bi-calendar-day"></i> สรุปรายวัน · ใครมีกิจกรรมบ้าง</div><div class="fw-semibold text-truncate" id="dayPanelTitle"></div></div>
    <button type="button" class="btn-close btn-close-white" id="dayPanelClose" aria-label="ปิด"></button>
  </div>
  <div class="cal-day-body" id="dayPanelBody"></div>
  <div class="cal-day-foot"><button type="button" class="btn btn-secondary w-100" id="dayPanelHide" title="ไม่เปิดหน้าต่างนี้เองเมื่อเข้าหน้า จนกว่าจะคลิกวันที่ในปฏิทิน"><i class="bi bi-x-circle"></i> ปิด (ไม่ต้องแสดงอัตโนมัติ)</button></div>
</div>
<script>
(() => {
  // คลิกวันที่ในปฏิทิน → แผงสรุปรายวัน (ลากย้ายได้ · เริ่มที่มุมบนขวา สูงเต็มจอ กว้าง 1/4)
  const data = <?= json_encode($dayInfo, JSON_UNESCAPED_UNICODE) ?>;
  const panel = document.getElementById('dayPanel'), body = document.getElementById('dayPanelBody'), head = document.getElementById('dayPanelHead');
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  // กิจกรรม: หัว = ชื่อกิจกรรม · เวลา @ สถานที่ · ผู้รับผิดชอบ 1 คน/บรรทัด
  const evCard = (it, i) => `<a href="<?= h($calBase) ?>event_view?id=${it.id}" class="cal-day-person"><div class="cal-day-no">${i + 1}</div><div class="cal-day-pbody">`
    + `<div class="cal-day-name">${it.priv ? '<i class="bi bi-lock-fill" title="ส่วนตัว"></i> ' : ''}${esc(it.title)}</div>`
    + `<div class="cal-day-item"><span class="t">${esc(it.t)}</span>${it.loc ? `<span class="loc"> @ ${esc(it.loc)}</span>` : ''}</div>`
    + (it.names.length ? `<div class="cal-day-who">${it.names.map(n => `<div><i class="bi bi-person-fill"></i> ${esc(n)}</div>`).join('')}</div>`
                       : '<div class="cal-day-who text-muted">ไม่ระบุผู้รับผิดชอบ</div>') + '</div></a>';
  let cur = null;
  // ปุ่มปิดด้านล่าง: ไม่เปิด popup เองเมื่อเข้าหน้าอีก จนกว่าผู้ใช้คลิกวันที่ในปฏิทิน (จำในเบราว์เซอร์นี้)
  const KEY = 'cal_day_panel_off';
  const store = v => { try { v ? localStorage.setItem(KEY, v) : localStorage.removeItem(KEY); } catch (e) {} };
  const isOff = () => { try { return localStorage.getItem(KEY) === '1'; } catch (e) { return false; } };
  const open = cell => {
    const d = data[cell.dataset.date] || { duty: [], guard: [], events: [] };
    document.getElementById('dayPanelTitle').textContent = cell.dataset.label;
    const [, mm, dd] = cell.dataset.date.split('-').map(Number);
    document.getElementById('dayPanelD').textContent = dd;
    document.getElementById('dayPanelM').textContent = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'][mm];
    let html = (cell.dataset.holiday ? `<div class="cal-day-holiday"><i class="bi bi-flag-fill"></i> วันหยุด: ${esc(cell.dataset.holiday)}</div>` : '')
      + `<div class="cal-day-sec duty"><div class="cal-day-h"><i class="bi bi-shield-check"></i> 1. เวรสำนักงาน</div><div class="cal-day-c">`
      + (d.duty.length ? d.duty.map(esc).join(', ') : '<span class="text-muted">-</span>')
      + d.guard.map(g => `<div class="cal-day-guard"><i class="bi bi-building"></i> ${esc(g)}</div>`).join('') + '</div></div>';
    html += `<div class="cal-day-sec people"><div class="cal-day-h"><i class="bi bi-list-check"></i> 2. กิจกรรม <span class="badge rounded-pill ms-auto">${d.events.length} รายการ</span></div><div class="cal-day-c">`
      + (d.events.length ? d.events.map(evCard).join('') : '<div class="text-muted">ไม่มีกิจกรรม</div>') + '</div></div>';
    body.innerHTML = html;
    panel.classList.remove('d-none');
    cur?.classList.remove('cal-picked'); cur = cell; cell.classList.add('cal-picked');
  };
  document.querySelector('.cal-grid').addEventListener('click', ev => {
    const cell = ev.target.closest('.cal-cell[data-date]');
    if (!cell || ev.target.closest('a, button')) return;          // คลิกกิจกรรม/ปุ่มเพิ่ม = ทำงานตามเดิม
    open(cell);
    store(null);                                                    // คลิกปฏิทิน = กลับมาแสดงอัตโนมัติ
  });
  document.getElementById('dayPanelHide').addEventListener('click', () => { store('1'); document.getElementById('dayPanelClose').click(); });
  document.getElementById('dayPanelClose').addEventListener('click', () => { panel.classList.add('d-none'); cur?.classList.remove('cal-picked'); cur = null; });
  document.addEventListener('keydown', ev => { if (ev.key === 'Escape' && !panel.classList.contains('d-none') && !document.querySelector('.modal.show')) document.getElementById('dayPanelClose').click(); });
  // ลากย้าย (เมาส์/นิ้ว) — ไม่ให้หลุดขอบจอ
  head.addEventListener('pointerdown', ev => {
    if (ev.target.closest('button')) return;
    const r = panel.getBoundingClientRect(), dx = ev.clientX - r.left, dy = ev.clientY - r.top;
    head.setPointerCapture(ev.pointerId); panel.classList.add('dragging');
    const move = e => {
      const x = Math.min(Math.max(0, e.clientX - dx), innerWidth - r.width), y = Math.min(Math.max(0, e.clientY - dy), innerHeight - 60);
      Object.assign(panel.style, { left: x + 'px', top: y + 'px', right: 'auto' });
    };
    const up = () => { head.removeEventListener('pointermove', move); head.removeEventListener('pointerup', up); panel.classList.remove('dragging'); };
    head.addEventListener('pointermove', move); head.addEventListener('pointerup', up);
  });
  <?php if ($calAutoOpen): ?>// เปิดหน้า = แสดง popup สรุปรายวันทันที (วันนี้ · ดูเดือนอื่น = วันที่ 1)
  const start = document.querySelector('.cal-cell[data-date="<?= substr($today, 0, 7) === $m ? $today : $first ?>"]');
  if (start && !isOff()) open(start);
  <?php endif; ?>
})();
</script>
