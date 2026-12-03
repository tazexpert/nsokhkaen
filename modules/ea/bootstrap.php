<?php
/**
 * จุดเริ่มต้นของระบบบริหารโครงการ (ea — เดิมชื่อระบบบริหารจัดการ EA)
 * สิทธิ์ (core_user_roles, module_key = 'ea'): viewer = ดูข้อมูล (ทุกคนได้อัตโนมัติ),
 *   editor = กำหนด EA ให้โครงการ/ผู้รับผิดชอบ/สถานะ, admin = นำเข้าและแก้ไขบัญชี EA
 * ตาราง: ea_areas (บัญชีเขตแจงนับ) · ea_project_eas (EA ที่โครงการใน core_projects ใช้สำรวจ แยกตามรอบ/งวด)
 */
require_once __DIR__ . '/../../core/bootstrap.php';

const EA_MODULE = 'ea';
const EA_AREA_TYPES = [1 => 'ในเขตเทศบาล', 2 => 'นอกเขตเทศบาล'];
const EA_STATUSES = [
    'pending'     => ['รอดำเนินการ', 'secondary'],
    'in_progress' => ['กำลังสำรวจ', 'warning'],
    'done'        => ['สำรวจเสร็จ', 'success'],
];
const EA_PER_PAGE = 100;

function ea_can(string $role): bool
{
    return user_can(EA_MODULE, $role);
}

/**
 * เจ้าหน้าที่โครงการ (editor ที่ไม่ใช่ผู้ดูแล): เห็นเฉพาะโครงการ/EA/สถานประกอบการที่ตนรับผิดชอบ และอัปเดตสถานะได้
 * คืน id ผู้ใช้ (ใช้กรองข้อมูล) หรือ null = เห็นทั้งหมด (ผู้ดูข้อมูล / ผู้ดูแล)
 */
function ea_mine_only(): ?int
{
    return ea_can('editor') && !ea_can('admin') ? (int)current_user()['id'] : null;
}

function ea_require(string $role): void
{
    if (!ea_can($role)) {
        forbidden(EA_MODULE, $role);
    }
}

function ea_status_badge(string $s): string
{
    [$label, $color] = EA_STATUSES[$s] ?? [$s, 'secondary'];
    return '<span class="badge text-bg-' . $color . '">' . h($label) . '</span>';
}

/** ชื่อพื้นที่ของ EA เช่น "อ.เมืองขอนแก่น ต.ในเมือง (ในเขตเทศบาล)" */
function ea_place(array $r): string
{
    return 'อ.' . $r['district_name'] . ' ต.' . $r['tambon_name']
        . ($r['village_name'] !== '' ? ' ' . ($r['village_code'] !== '' ? 'ม.' . (int)$r['village_code'] . ' ' : '') . $r['village_name'] : '');
}

/** อำเภอทั้งหมดในบัญชี [code => name] */
function ea_districts(): array
{
    static $d = null;
    if ($d === null) {
        $d = db()->query('SELECT district_code, MAX(district_name) FROM ea_areas GROUP BY district_code ORDER BY district_code')->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return $d;
}

/** ตำบลของอำเภอ [code => name] */
function ea_tambons(string $district): array
{
    if ($district === '') {
        return [];
    }
    $st = db()->prepare('SELECT tambon_code, MAX(tambon_name) FROM ea_areas WHERE district_code = ? GROUP BY tambon_code ORDER BY tambon_code');
    $st->execute([$district]);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** บุคลากรที่ใช้งานอยู่ (เรียงตามลำดับตำแหน่ง) [id => row] */
function ea_staff(): array
{
    static $s = null;
    if ($s === null) {
        $s = [];
        foreach (db()->query('SELECT id, username, sort_order, position, full_name FROM core_users WHERE is_active = 1') as $u) {
            $s[(int)$u['id']] = $u;
        }
        $s = sort_staff($s);
    }
    return $s;
}

/** <option> รายชื่อบุคลากร */
function ea_staff_options(?int $selected = null): string
{
    $out = '';
    foreach (ea_staff() as $id => $u) {
        $out .= '<option value="' . $id . '"' . ($selected === $id ? ' selected' : '') . '>' . h($u['full_name']) . '</option>';
    }
    return $out;
}

/**
 * รหัส EA 15 หลัก = ภาค(1) + จังหวัด(2) + อำเภอ(2) + ตำบล(2) + เขตการปกครอง(1) + รหัสเทศบาล/อบต.(3) + EA(4)
 * เช่น 6 40 01 01 1 999 0001 = 640010119990001 (999 = เทศบาลนครขอนแก่น) · 6 40 01 03 2 002 0001 (002 = อบต.โคกสี)
 * ไม่ทราบรหัสเทศบาล/อบต. = 999 (ปรับให้ถูกต้องโดยนำเข้าไฟล์ SurveyEaHome)
 */
function ea_make_code(string $region, string $province, string $district, string $tambon, $area, string $local, string $eaNo): string
{
    $l = ctype_digit($local) && $local !== '' ? str_pad(substr($local, -3), 3, '0', STR_PAD_LEFT) : '999';
    return substr($region, 0, 1) . $province . $district . $tambon . $area . $l . $eaNo;
}

/** EA ทั้งหมดในระบบ [คีย์ 11 หลัก => แถว] */
function ea_existing_by_key(): array
{
    $out = [];
    foreach (db()->query('SELECT * FROM ea_areas') as $r) {
        $out[ea_key($r)] = $r;
    }
    return $out;
}

/** แยกรหัส EA 15 หลัก → ส่วนประกอบ (null = รูปแบบไม่ถูกต้อง) */
function ea_split_code(string $code): ?array
{
    if (!preg_match('/^(\d)(\d{2})(\d{2})(\d{2})([12])(\d{3})(\d{4})$/', $code, $m)) {
        return null;
    }
    return ['region_code' => $m[1], 'province_code' => $m[2], 'district_code' => $m[3], 'tambon_code' => $m[4],
            'area_type' => (int)$m[5], 'local_code' => $m[6], 'ea_no' => $m[7]];
}

/**
 * เติมรหัสเทศบาล/อบต. และรหัส EA 15 หลักให้แถวที่ไม่มี (ไฟล์บัญชีเขตแจงนับ / EA ของโครงการไม่มีรหัสเทศบาล/อบต.)
 * ลำดับ: EA เดิมในระบบ → EA อื่นในตำบล+เขตการปกครองเดียวกัน (ในระบบหรือในไฟล์) → 999
 */
function ea_resolve_codes(array &$rows, array $existingByKey): void
{
    $tl = [];                                       // อำเภอ+ตำบล+เขต => [local_code, local_name] ที่พบบ่อยที่สุด
    $count = [];
    $add = function (array $r) use (&$count) {
        if (($r['local_code'] ?? '') !== '') {
            $k = $r['province_code'] . $r['district_code'] . $r['tambon_code'] . $r['area_type'];
            $kk = $r['local_code'] . '|' . ($r['local_name'] ?? '');
            $count[$k][$kk] = ($count[$k][$kk] ?? 0) + 1;
        }
    };
    array_map($add, $existingByKey);
    array_map($add, $rows);
    foreach ($count as $k => $c) {
        arsort($c);
        $tl[$k] = explode('|', (string)array_key_first($c), 2);
    }
    $lname = [];                                    // อำเภอ+รหัสเทศบาล/อบต. => ชื่อ (เติมชื่อให้ EA ใหม่จากไฟล์ที่ไม่มีคอลัมน์ชื่อ)
    foreach ($existingByKey as $o) {
        if ($o['local_code'] !== '' && $o['local_name'] !== '') {
            $lname[$o['province_code'] . $o['district_code'] . $o['local_code']] = $o['local_name'];
        }
    }
    foreach ($rows as &$r) {
        if (($r['local_code'] ?? '') !== '' && !isset($r['local_name']) && !isset($existingByKey[$r['ea_key']])) {
            $r['local_name'] = $lname[$r['province_code'] . $r['district_code'] . $r['local_code']] ?? '';
        }
        if (!array_key_exists('local_code', $r) || $r['local_code'] === null) {
            $old = $existingByKey[$r['ea_key']] ?? null;
            $k = $r['province_code'] . $r['district_code'] . $r['tambon_code'] . $r['area_type'];
            if ($old && $old['local_code'] !== '') {
                [$r['local_code'], $r['local_name']] = [$old['local_code'], $old['local_name']];
            } elseif (isset($tl[$k])) {
                [$r['local_code'], $r['local_name']] = $tl[$k];
            } else {
                [$r['local_code'], $r['local_name']] = ['', ''];
            }
        }
        $region = $r['region_code'] ?? ($existingByKey[$r['ea_key']]['region_code'] ?? '');
        $r['ea_code'] = ea_make_code((string)$region, $r['province_code'], $r['district_code'], $r['tambon_code'], $r['area_type'], (string)$r['local_code'], $r['ea_no']);
    }
    unset($r);
}

/** คีย์ไม่ซ้ำของ EA (ใช้จับคู่) = จังหวัด + อำเภอ + ตำบล + เขตการปกครอง + EA (11 หลัก) */
function ea_key(array $r): string
{
    return $r['province_code'] . $r['district_code'] . $r['tambon_code'] . $r['area_type'] . $r['ea_no'];
}

/** SQL ของคีย์ EA (ตาราง alias a) */
const EA_KEY_SQL = 'CONCAT(a.province_code, a.district_code, a.tambon_code, a.area_type, a.ea_no)';

/** แยกรหัส EA จากข้อความ (คั่นด้วยช่องว่าง/จุลภาค/ขึ้นบรรทัด) — รับรหัส 15 หลัก หรือรหัสเดิม 11 หลัก */
function ea_parse_codes(string $text): array
{
    preg_match_all('/(?<!\d)(\d{15}|\d{11})(?!\d)/', $text, $m);
    return array_values(array_unique($m[1]));
}

/** เงื่อนไข SQL หา EA จากรายการรหัส (15 หลัก = ea_code, 11 หลัก = คีย์) → [sql, params] */
function ea_codes_sql(array $codes): array
{
    $c15 = array_values(array_filter($codes, fn($c) => strlen($c) === 15));
    $c11 = array_values(array_filter($codes, fn($c) => strlen($c) === 11));
    $or = [];
    if ($c15) {
        $or[] = 'a.ea_code IN (' . implode(',', array_fill(0, count($c15), '?')) . ')';
    }
    if ($c11) {
        $or[] = EA_KEY_SQL . ' IN (' . implode(',', array_fill(0, count($c11), '?')) . ')';
    }
    return ['(' . ($or ? implode(' OR ', $or) : '0') . ')', array_merge($c15, $c11)];
}

/** เงื่อนไขกรอง EA จาก $_GET (ใช้ร่วมหลายหน้า) — คืน [where[], params[]] ; ตารางต้องมี alias a */
function ea_filter_sql(array $f): array
{
    $where = [];
    $params = [];
    if (($f['district'] ?? '') !== '') {
        $where[] = 'a.district_code = ?';
        $params[] = $f['district'];
    }
    if (($f['tambon'] ?? '') !== '') {
        $where[] = 'a.tambon_code = ?';
        $params[] = $f['tambon'];
    }
    if (isset(EA_AREA_TYPES[(int)($f['area'] ?? 0)])) {
        $where[] = 'a.area_type = ?';
        $params[] = (int)$f['area'];
    }
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        $codes = ea_parse_codes($q);
        if ($codes) {
            [$cw, $cp] = ea_codes_sql($codes);
            $where[] = $cw;
            array_push($params, ...$cp);
        } else {
            $where[] = '(a.ea_code LIKE ? OR a.village_name LIKE ? OR a.tambon_name LIKE ? OR a.district_name LIKE ? OR a.local_name LIKE ? OR a.note LIKE ?)';
            array_push($params, "$q%", "%$q%", "%$q%", "%$q%", "%$q%", "%$q%");
        }
    }
    return [$where, $params];
}

/** ตัวกรองจาก $_GET ที่ผ่านการตรวจรูปแบบแล้ว */
function ea_filter_input(): array
{
    $d = preg_match('/^\d{2}$/', $_GET['district'] ?? '') ? $_GET['district'] : '';
    return [
        'district' => $d,
        'tambon'   => $d !== '' && preg_match('/^\d{2}$/', $_GET['tambon'] ?? '') ? $_GET['tambon'] : '',
        'area'     => isset(EA_AREA_TYPES[(int)($_GET['area'] ?? 0)]) ? (string)(int)$_GET['area'] : '',
        'q'        => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 2000),
    ];
}

/** ส่วนเลือกอำเภอ/ตำบล/เขตการปกครอง (ในฟอร์ม GET) — เปลี่ยนอำเภอแล้วส่งฟอร์มเพื่อโหลดตำบล */
function ea_filter_selects(array $f, string $prefix = ''): string
{
    $out = '<div class="col-md-3 col-6"><select name="' . $prefix . 'district" class="form-select" data-autosubmit>'
         . '<option value="">ทุกอำเภอ</option>';
    foreach (ea_districts() as $c => $n) {
        $out .= '<option value="' . h($c) . '"' . ($f['district'] === (string)$c ? ' selected' : '') . '>' . h($c . ' ' . $n) . '</option>';
    }
    $out .= '</select></div><div class="col-md-3 col-6"><select name="' . $prefix . 'tambon" class="form-select"' . ($f['district'] === '' ? ' disabled' : '') . '>'
          . '<option value="">ทุกตำบล</option>';
    foreach (ea_tambons($f['district']) as $c => $n) {
        $out .= '<option value="' . h($c) . '"' . ($f['tambon'] === (string)$c ? ' selected' : '') . '>' . h($c . ' ' . $n) . '</option>';
    }
    $out .= '</select></div><div class="col-md-2 col-6"><select name="' . $prefix . 'area" class="form-select"><option value="">ทุกเขตการปกครอง</option>';
    foreach (EA_AREA_TYPES as $k => $label) {
        $out .= '<option value="' . $k . '"' . ($f['area'] === (string)$k ? ' selected' : '') . '>' . $k . ' ' . h($label) . '</option>';
    }
    return $out . '</select></div>';
}

/** แถบแบ่งหน้า */
function ea_pager(int $total, int $page, int $per, array $query): string
{
    $pages = (int)ceil($total / $per);
    if ($pages <= 1) {
        return '';
    }
    $link = fn(int $p, string $label, bool $active = false, bool $disabled = false) =>
        '<li class="page-item' . ($active ? ' active' : '') . ($disabled ? ' disabled' : '') . '"><a class="page-link" href="?'
        . h(http_build_query(array_filter(['page' => $p] + $query, fn($v, $k) => $v !== null && ($v !== '' || $k === 'round'), ARRAY_FILTER_USE_BOTH))) . '">' . $label . '</a></li>';
    $out = '<nav><ul class="pagination pagination-sm mb-0 flex-wrap">' . $link(max(1, $page - 1), '&laquo;', false, $page <= 1);
    $last = 0;
    for ($p = 1; $p <= $pages; $p++) {
        if ($p === 1 || $p === $pages || abs($p - $page) <= 2) {
            if ($last && $p - $last > 1) {
                $out .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
            $out .= $link($p, (string)$p, $p === $page);
            $last = $p;
        }
    }
    return $out . $link(min($pages, $page + 1), '&raquo;', false, $page >= $pages) . '</ul></nav>';
}

/** ส่ง CSV (UTF-8 BOM ให้ Excel อ่านภาษาไทยได้) */
function ea_csv_start(string $filename)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    return $out;
}

/** หัวคอลัมน์ CSV ของบัญชี EA (รูปแบบเดียวกับไฟล์ "บัญชีเขตแจงนับ") */
const EA_CSV_HEAD = ['รหัส EA', 'รหัสภาค', 'ภาค', 'รหัสจังหวัด', 'จังหวัด', 'รหัสอำเภอ', 'อำเภอ', 'รหัสตำบล', 'ตำบล', 'เขตการปกครอง',
                     'รหัสเทศบาล/อบต.', 'เทศบาล / อบต.', 'EA',
                     'EA สำหรับเสนอผลล่วงหน้า', 'รหัสหมู่บ้าน', 'หมู่บ้าน/ชุมชน', 'จำนวนบ้าน', 'จำนวนครัวเรือน', 'บ้านว่าง', 'จำนวนประชากร', 'หมายเหตุ'];

function ea_csv_row(array $r): array
{
    // ใส่ ="..." ให้รหัสที่ขึ้นต้นด้วย 0 ไม่ถูก Excel ตัดเลขศูนย์
    $t = fn($v) => $v === '' ? '' : '="' . $v . '"';
    return [$t($r['ea_code']), $r['region_code'], $r['region_name'], $t($r['province_code']), $r['province_name'], $t($r['district_code']), $r['district_name'],
            $t($r['tambon_code']), $r['tambon_name'], $r['area_type'], $t($r['local_code']), $r['local_name'], $t($r['ea_no']), $r['advance_ea'], $t($r['village_code']), $r['village_name'],
            (int)$r['houses'], (int)$r['households'], (int)$r['vacant_houses'], (int)$r['population'], (string)$r['note']];
}

/* ------------------------------------------------------------------------
 * นำเข้าบัญชีเขตแจงนับจาก Excel (รูปแบบไฟล์ "บัญชีเขตแจงนับ" ของ สสช.)
 * หัวตาราง 2 แถว: ลำดับที่ | ภาค (รหัส ชื่อ) | จังหวัด | อำเภอ/เขต | ตำบล/แขวง | เขตการปกครอง | EA |
 *   EA สำหรับเสนอผลล่วงหน้า | หมู่บ้าน/ชุมชน (รหัส ชื่อ) | ข้อมูลเบื้องต้น (บ้าน ครัวเรือน ประชากร) | หมายเหตุ
 * ------------------------------------------------------------------------ */
function ea_parse_xlsx(string $path): array
{
    require_once APP_ROOT . '/libs/simplexlsx/SimpleXLSX.php';
    $res = ['source' => '', 'rows' => [], 'errors' => [], 'skipped' => 0];
    $x = \Shuchkin\SimpleXLSX::parse($path);
    if (!$x) {
        $res['errors'][] = 'อ่านไฟล์ Excel ไม่ได้: ' . \Shuchkin\SimpleXLSX::parseError();
        return $res;
    }
    $rows = $x->rows(0);
    $norm = fn($v) => preg_replace('/\s+/u', '', (string)$v);
    // ไฟล์ EaDetail / SurveyEaHome (มีคอลัมน์ "EA CODE" / "รหัส EA" 15 หลัก)
    foreach (array_slice($rows, 0, 10, true) as $ri => $r) {
        $cells = array_map(fn($v) => mb_strtoupper($norm($v)), array_values($r));
        if (in_array('EACODE', $cells, true) || in_array('รหัสEA', $cells, true)) {
            return ea_parse_survey_rows($rows, $ri);
        }
    }
    $res['format'] = 'census';
    // หาแถวหัวตาราง: มีช่อง "EA" และ "อำเภอ..."
    $head = null;
    foreach (array_slice($rows, 0, 15, true) as $ri => $r) {
        $cells = array_map($norm, array_values($r));
        if (in_array('EA', $cells, true) && array_filter($cells, fn($c) => str_starts_with($c, 'อำเภอ'))) {
            $head = $ri;
            break;
        }
    }
    if ($head === null) {
        $res['errors'][] = 'ไม่พบหัวตาราง (ต้องมีคอลัมน์ "อำเภอ/เขต" และ "EA") — ตรวจว่าเป็นไฟล์บัญชีเขตแจงนับรูปแบบเดิม';
        return $res;
    }
    foreach (array_slice($rows, 0, $head) as $r) {
        foreach ($r as $v) {
            $v = trim((string)$v);
            if ($v !== '' && $res['source'] === '' && $norm($v) !== 'บัญชีเขตแจงนับ') {
                $res['source'] = mb_substr(preg_replace('/\s+/u', ' ', $v), 0, 255);
            }
        }
    }
    $h1 = array_map($norm, array_values($rows[$head]));
    $h2 = array_map($norm, array_values($rows[$head + 1] ?? []));
    $find = function (callable $test) use ($h1) {
        foreach ($h1 as $i => $c) {
            if ($test($c)) {
                return $i;
            }
        }
        return null;
    };
    $col = [
        'region'   => $find(fn($c) => $c === 'ภาค'),
        'province' => $find(fn($c) => $c === 'จังหวัด'),
        'district' => $find(fn($c) => str_starts_with($c, 'อำเภอ')),
        'tambon'   => $find(fn($c) => str_starts_with($c, 'ตำบล')),
        'area'     => $find(fn($c) => str_contains($c, 'ปกครอง')),
        'ea'       => $find(fn($c) => $c === 'EA'),
        'advance'  => $find(fn($c) => str_starts_with($c, 'EA') && str_contains($c, 'ล่วงหน้า')),
        'village'  => $find(fn($c) => str_starts_with($c, 'หมู่บ้าน')),
        'note'     => $find(fn($c) => str_starts_with($c, 'หมายเหตุ')),
    ];
    foreach ($h2 as $i => $c) {
        if (str_contains($c, 'ครัวเรือน')) {
            $col['households'] = $i;
        } elseif (str_contains($c, 'ประชากร')) {
            $col['population'] = $i;
        } elseif (str_contains($c, 'บ้าน') || str_contains($c, 'อาคาร')) {
            $col['houses'] = $i;
        }
    }
    foreach (['province' => 'จังหวัด', 'district' => 'อำเภอ/เขต', 'tambon' => 'ตำบล/แขวง', 'area' => 'เขตการปกครอง', 'ea' => 'EA'] as $k => $label) {
        if ($col[$k] === null) {
            $res['errors'][] = 'ไม่พบคอลัมน์ "' . $label . '" ในหัวตาราง';
        }
    }
    if ($res['errors']) {
        return $res;
    }
    $get = fn(array $r, ?int $i) => $i === null ? '' : trim(preg_replace('/\s+/u', ' ', (string)($r[$i] ?? '')));
    $code = function (string $v, int $len) {
        if ($v === '' || !preg_match('/^\d+(\.0+)?$/', $v)) {
            return null;
        }
        $v = (string)(int)$v;
        return strlen($v) <= $len ? str_pad($v, $len, '0', STR_PAD_LEFT) : null;
    };
    $num = fn(string $v) => $v === '' ? 0 : max(0, (int)round((float)str_replace(',', '', $v)));
    $seen = [];
    foreach (array_slice($rows, $head + 2, null, true) as $ri => $r) {
        $r = array_values($r);
        $line = $ri + 1;
        $rawEa = $get($r, $col['ea']);
        if ($rawEa === '' && $get($r, $col['district']) === '') {
            $res['skipped']++;
            continue;                                   // แถวว่าง / แถวรวม
        }
        $p = $code($get($r, $col['province']), 2);
        $d = $code($get($r, $col['district']), 2);
        $t = $code($get($r, $col['tambon']), 2);
        $a = $get($r, $col['area']);
        $e = $code($rawEa, 4);
        if (!$p || !$d || !$t || !in_array($a, ['1', '2'], true) || !$e) {
            if (count($res['errors']) < 30) {
                $res['errors'][] = 'แถวที่ ' . $line . ': รหัสไม่ถูกต้อง (จังหวัด/อำเภอ/ตำบล 2 หลัก · เขตการปกครอง 1 หรือ 2 · EA 4 หลัก)';
            }
            continue;
        }
        $ea = $p . $d . $t . $a . $e;                  // คีย์ไม่ซ้ำ (ไม่รวมภาค/หมู่บ้าน)
        if (isset($seen[$ea])) {
            if (count($res['errors']) < 30) {
                $res['errors'][] = 'แถวที่ ' . $line . ': EA ' . $p . '-' . $d . '-' . $t . '-' . $a . '-' . $e . ' ซ้ำกับแถวที่ ' . $seen[$ea];
            }
            continue;
        }
        $seen[$ea] = $line;
        $vc = $get($r, $col['village'] ?? null);
        $vcode = $vc === '' ? '' : ($code($vc, 2) ?? mb_substr($vc, 0, 3));
        $rc = mb_substr($get($r, $col['region']), 0, 2);
        $res['rows'][] = [
            'ea_key' => $ea, 'seq' => (int)$get($r, 0),        // ea_code / local_code เติมด้วย ea_resolve_codes()
            'region_code' => $rc, 'region_name' => mb_substr($get($r, $col['region'] === null ? null : $col['region'] + 1), 0, 50),
            'province_code' => $p, 'province_name' => mb_substr($get($r, $col['province'] + 1), 0, 50),
            'district_code' => $d, 'district_name' => mb_substr($get($r, $col['district'] + 1), 0, 100),
            'tambon_code' => $t, 'tambon_name' => mb_substr($get($r, $col['tambon'] + 1), 0, 100),
            'area_type' => (int)$a, 'ea_no' => $e,
            'advance_ea' => mb_substr($get($r, $col['advance']), 0, 20),
            'village_code' => $vcode,
            'village_name' => mb_substr($get($r, $col['village'] === null ? null : $col['village'] + 1), 0, 150),
            'houses' => $num($get($r, $col['houses'] ?? null)), 'households' => $num($get($r, $col['households'] ?? null)),
            'population' => $num($get($r, $col['population'] ?? null)),
            'note' => mb_substr($get($r, $col['note']), 0, 2000),
        ];
    }
    if (!$res['rows'] && !$res['errors']) {
        $res['errors'][] = 'ไม่พบข้อมูล EA ในไฟล์';
    }
    return $res;
}

/** คอลัมน์ข้อมูลที่นำเข้า (ใช้เทียบว่ามีการเปลี่ยนแปลง) */
const EA_IMPORT_COLS = ['seq', 'region_code', 'region_name', 'province_code', 'province_name', 'district_code', 'district_name', 'tambon_code', 'tambon_name',
                        'area_type', 'local_code', 'local_name', 'ea_no', 'advance_ea', 'village_code', 'village_name', 'houses', 'households', 'vacant_houses',
                        'population', 'note'];

/** คอลัมน์ที่แถวนำเข้ามีค่า (ไม่รวม null) ตามลำดับ ea_code + EA_IMPORT_COLS + source */
function ea_row_cols(array $r): array
{
    return array_values(array_filter(array_merge(['ea_code'], EA_IMPORT_COLS, ['source']), fn($c) => array_key_exists($c, $r) && $r[$c] !== null));
}

/* ------------------------------------------------------------------------
 * ไฟล์บัญชี EA ล่าสุด (รหัส EA 15 หลัก) — รหัส ภาค จังหวัด อำเภอ ตำบล เขตการปกครอง เทศบาล/อบต. EA เติมจากรหัส EA
 * 1) EaDetail.xlsx (รูปแบบหลัก): ลำดับที่ | EA CODE | ภูมิภาค | จังหวัด | เขต/อำเภอ | แขวง/ตำบล | จำนวนบ้าน |
 *    ครัวเรือนนับจดได้ | บ้านว่าง | จำนวนประชากร
 * 2) SurveyEaHome.xlsx: ลำดับที่ | ภูมิภาค | จังหวัด | เขต/อำเภอ | แขวง/ตำบล | เทศบาล / อบต. | รหัส EA |
 *    จำนวนบ้าน/อาคารฯ (= ครัวเรือน) | จำนวนอาคาร/สิ่งปลูกสร้าง (= บ้าน ใช้เมื่อมากกว่า 0)
 * ช่องว่าง / คอลัมน์ที่ไฟล์ไม่มี (หมู่บ้าน เทศบาล/อบต. หมายเหตุ ฯลฯ) คงค่าเดิมในระบบ
 * ------------------------------------------------------------------------ */
function ea_parse_survey_rows(array $rows, int $head): array
{
    $norm = fn($v) => preg_replace('/\s+/u', '', (string)$v);
    $isDetail = in_array('EACODE', array_map(fn($v) => mb_strtoupper($norm($v)), array_values($rows[$head])), true);
    $res = ['format' => $isDetail ? 'detail' : 'survey', 'source' => 'บัญชี EA ล่าสุด (' . ($isDetail ? 'EaDetail' : 'SurveyEaHome') . ')',
            'rows' => [], 'errors' => [], 'skipped' => 0];
    $col = [];
    foreach (array_values($rows[$head]) as $i => $c) {
        $c = $norm($c);
        $k = match (true) {
            str_starts_with($c, 'ลำดับ') => 'seq',
            $c === 'ภูมิภาค' || $c === 'ภาค' => 'region_name',
            $c === 'จังหวัด' => 'province_name',
            str_contains($c, 'อำเภอ') => 'district_name',
            str_contains($c, 'ตำบล') => 'tambon_name',
            str_contains($c, 'เทศบาล') || str_contains($c, 'อบต') => 'local_name',
            $c === 'รหัสEA' || mb_strtoupper($c) === 'EACODE' => 'ea_code',
            str_starts_with($c, 'บ้านว่าง') => 'vacant_houses',
            str_contains($c, 'ประชากร') => 'population',
            str_contains($c, 'ครัวเรือน') => 'households',
            $c === 'จำนวนบ้าน' => 'houses',                       // EaDetail
            str_starts_with($c, 'จำนวนอาคาร') => 'houses_opt',      // SurveyEaHome: 0 = ไม่มีข้อมูล
            str_starts_with($c, 'จำนวนบ้าน') => 'households',       // SurveyEaHome: จำนวนบ้าน/อาคารฯ
            default => null,
        };
        if ($k !== null && !isset($col[$k])) {
            $col[$k] = $i;
        }
    }
    $get = fn(array $r, string $k) => isset($col[$k]) ? trim(preg_replace('/\s+/u', ' ', (string)($r[$col[$k]] ?? ''))) : '';
    $num = fn(string $v) => $v === '' ? null : max(0, (int)round((float)str_replace(',', '', $v)));
    $seen = [];
    foreach (array_slice($rows, $head + 1, null, true) as $ri => $r) {
        $r = array_values($r);
        $line = $ri + 1;
        $raw = preg_replace('/\D/', '', $get($r, 'ea_code'));
        if ($raw === '') {
            $res['skipped']++;
            continue;
        }
        $p = ea_split_code(str_pad($raw, 15, '0', STR_PAD_LEFT));
        if (!$p) {
            if (count($res['errors']) < 30) {
                $res['errors'][] = 'แถวที่ ' . $line . ': รหัส EA "' . $get($r, 'ea_code') . '" ต้องเป็นตัวเลข 15 หลัก (ภาค จังหวัด อำเภอ ตำบล เขต 1/2 เทศบาล/อบต. EA)';
            }
            continue;
        }
        $code = implode('', [$p['region_code'], $p['province_code'], $p['district_code'], $p['tambon_code'], $p['area_type'], $p['local_code'], $p['ea_no']]);
        $key = $p['province_code'] . $p['district_code'] . $p['tambon_code'] . $p['area_type'] . $p['ea_no'];
        if (isset($seen[$key])) {
            if (count($res['errors']) < 30) {
                $res['errors'][] = 'แถวที่ ' . $line . ': รหัส EA ' . $code . ' ซ้ำกับแถวที่ ' . $seen[$key];
            }
            continue;
        }
        $seen[$key] = $line;
        $row = $p + ['ea_key' => $key, 'ea_code' => $code, 'seq' => (int)$get($r, 'seq'),
            'region_name' => mb_substr($get($r, 'region_name'), 0, 50), 'province_name' => mb_substr($get($r, 'province_name'), 0, 50),
            'district_name' => mb_substr($get($r, 'district_name'), 0, 100), 'tambon_name' => mb_substr($get($r, 'tambon_name'), 0, 100)];
        if (isset($col['local_name'])) {
            $row['local_name'] = mb_substr($get($r, 'local_name'), 0, 150);
        }
        foreach (['houses', 'households', 'vacant_houses', 'population'] as $k) {
            $v = $num($get($r, $k));
            if ($v !== null) {                      // ว่าง = ไม่มีข้อมูล คงค่าเดิม
                $row[$k] = $v;
            }
        }
        if (!isset($row['houses']) && ($bld = $num($get($r, 'houses_opt')))) {
            $row['houses'] = $bld;
        }
        $res['rows'][] = $row;
    }
    if (!$res['rows'] && !$res['errors']) {
        $res['errors'][] = 'ไม่พบข้อมูล EA ในไฟล์';
    }
    return $res;
}

/* ------------------------------------------------------------------------
 * EA ของโครงการ: ไฟล์ EA_Report (CSV/xlsx) — 1 แถว = EA ที่โครงการใช้ในเดือนที่แจงนับนั้น
 * psu_no, รหัสอำเภอ, อำเภอ, รหัสตำบล, ตำบล, ea, รหัสหมู่บ้าน, หมู่บ้าน, latitude, longitude,
 * enumerate_month, enumerate_type, enumerate_year, project, เขตเทศบาล, ปีงบประมาณ
 * รอบ/งวด = เดือน + ปีที่แจงนับ เช่น "ม.ค. 2569" (ไม่ระบุเดือน = "ปี 2569")
 * ------------------------------------------------------------------------ */
const EA_REPORT_HEAD = ['psu_no', 'รหัสอำเภอ', 'อำเภอ', 'รหัสตำบล', 'ตำบล', 'ea', 'รหัสหมู่บ้าน', 'หมู่บ้าน', 'latitude', 'longitude',
                       'enumerate_month', 'enumerate_type', 'enumerate_year', 'project', 'เขตเทศบาล', 'ปีงบประมาณ'];
const EA_MONTHS_SHORT = [1 => 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
const EA_MONTHS_LONG = [1 => 'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม', 'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'];

/** ชื่อรอบ/งวดจากเดือน-ปีที่แจงนับ */
function ea_round_label(?int $month, ?int $year): string
{
    if ($month && $year) {
        return EA_MONTHS_SHORT[$month] . ' ' . $year;
    }
    return $year ? 'ปี ' . $year : '';
}

/** เดือนจากข้อความ (มกราคม / ม.ค. / 1) → 1–12 หรือ null */
function ea_month_num(string $v): ?int
{
    $v = trim($v);
    if ($v === '') {
        return null;
    }
    if (ctype_digit($v)) {
        return (int)$v >= 1 && (int)$v <= 12 ? (int)$v : null;
    }
    $n = str_replace([' ', '.'], '', $v);
    foreach (EA_MONTHS_LONG as $i => $m) {
        if ($n === $m || $n === str_replace('.', '', EA_MONTHS_SHORT[$i])) {
            return $i;
        }
    }
    return null;
}

/** ปี พ.ศ. (รับ ค.ศ. ได้) */
function ea_year(string $v): ?int
{
    $y = (int)preg_replace('/\D/', '', $v);
    if ($y > 1900 && $y < 2400) {
        $y += 543;
    }
    return $y >= 2400 && $y <= 2700 ? $y : null;
}

/** รหัสโครงการเพื่อจับคู่ (ตัดจุด/ช่องว่าง) เช่น "สรง." → "สรง" */
function ea_project_key(string $code): string
{
    return mb_strtolower(preg_replace('/[\s.]+/u', '', $code));
}

/** อ่านแถวจากไฟล์ CSV หรือ xlsx → array ของ array (ค่าเป็นข้อความ) */
function ea_read_table(string $path, string $ext, ?string &$sheetName = null): array
{
    $sheetName = '';
    if ($ext === 'xlsx') {
        require_once APP_ROOT . '/libs/simplexlsx/SimpleXLSX.php';
        $x = \Shuchkin\SimpleXLSX::parse($path);
        if (!$x) {
            throw new RuntimeException('อ่านไฟล์ Excel ไม่ได้: ' . \Shuchkin\SimpleXLSX::parseError());
        }
        $sheetName = (string)$x->sheetName(0);
        return array_map(fn($r) => array_map('strval', array_values($r)), $x->rows(0));
    }
    $text = text_to_utf8((string)file_get_contents($path));
    $first = strtok($text, "\n");
    $delim = substr_count((string)$first, "\t") > substr_count((string)$first, ',') ? "\t" : (substr_count((string)$first, ';') > substr_count((string)$first, ',') ? ';' : ',');
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $text);
    rewind($fh);
    $rows = [];
    while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $rows[] = array_map(fn($v) => (string)$v, $r);
    }
    fclose($fh);
    return $rows;
}

/**
 * อ่านไฟล์ EA ของโครงการ → ['rows' => [...], 'errors' => [], 'projects' => [key => code ในไฟล์]]
 * แต่ละแถว: ea_key (11 หลัก ใช้จับคู่), ea_code (15 หลัก), project_key, project_raw, psu_no, enum_type, enum_month, enum_year, fiscal_year, lat, lng, round_label
 *           + ข้อมูลพื้นที่ (ใช้สร้าง EA ใหม่ถ้าไม่มีในบัญชี)
 */
function ea_parse_project_file(string $path, string $ext, string $province = '40', string $region = '6'): array
{
    $res = ['format' => 'report', 'rows' => [], 'errors' => [], 'projects' => [], 'skipped' => 0];
    try {
        $rows = ea_read_table($path, $ext, $sheetName);
    } catch (RuntimeException $e) {
        $res['errors'][] = $e->getMessage();
        return $res;
    }
    $norm = fn($v) => mb_strtolower(preg_replace('/\s+/u', '', (string)$v));
    // บัญชีมอบหมายแบบสถานประกอบการ (มีคอลัมน์ ชื่อสถานประกอบการ) เช่น โครงการสำรวจยอดขายรายไตรมาส
    foreach (array_slice($rows, 0, 15, true) as $i => $r) {
        if (array_filter(array_map($norm, $r), fn($c) => str_contains($c, 'สถานประกอบการ'))) {
            return ea_parse_units_sheet($rows, $i, (string)$sheetName);
        }
    }
    // แบบฟอร์ม "บัญชีมอบหมายการปฏิบัติงาน" (มีคอลัมน์ PSU-No และ ชื่อผู้ตรวจงาน/ปฏิบัติงาน)
    foreach (array_slice($rows, 0, 15, true) as $i => $r) {
        $cells = array_map($norm, $r);
        if (in_array('psu-no', $cells, true) && array_filter($cells, fn($c) => str_contains($c, 'ปฏิบัติงาน'))) {
            return ea_parse_assign_sheet($rows, $i, (string)$sheetName, $province, $region);
        }
    }
    // แถวหัวตาราง: มีคอลัมน์ ea และ project
    $head = null;
    foreach (array_slice($rows, 0, 10, true) as $i => $r) {
        $cells = array_map($norm, $r);
        if (in_array('ea', $cells, true) && in_array('project', $cells, true)) {
            $head = $i;
            break;
        }
    }
    if ($head === null) {
        $res['errors'][] = 'ไม่พบหัวตาราง (ต้องมีคอลัมน์ ' . implode(', ', EA_REPORT_HEAD) . ')';
        return $res;
    }
    $col = [];
    foreach ($rows[$head] as $i => $c) {
        $col[$norm($c)] ??= $i;
    }
    $need = ['รหัสอำเภอ', 'รหัสตำบล', 'ea', 'project', 'เขตเทศบาล'];
    foreach ($need as $k) {
        if (!isset($col[$k])) {
            $res['errors'][] = 'ไม่พบคอลัมน์ "' . $k . '"';
        }
    }
    if ($res['errors']) {
        return $res;
    }
    // ค่าในเซลล์: ตัด ="..." ที่ใส่กันเลขศูนย์หน้าหาย (ไฟล์ที่ส่งออกจากระบบนี้)
    $get = function (array $r, string $k) use ($col) {
        if (!isset($col[$k])) {
            return '';
        }
        $v = trim((string)($r[$col[$k]] ?? ''));
        return preg_match('/^="(.*)"$/s', $v, $m) ? trim($m[1]) : $v;
    };
    $code = function (string $v, int $len) {
        if ($v === '' || !preg_match('/^\d+(\.0+)?$/', $v)) {
            return null;
        }
        $v = (string)(int)$v;
        return strlen($v) <= $len ? str_pad($v, $len, '0', STR_PAD_LEFT) : null;
    };
    $areaOf = function (string $v) {
        $v = preg_replace('/\s+/u', '', $v);
        if ($v === '1' || str_starts_with($v, 'ใน')) {
            return 1;
        }
        return $v === '2' || str_starts_with($v, 'นอก') ? 2 : null;
    };
    $coord = function (string $v, float $min, float $max) {
        return is_numeric($v) && (float)$v >= $min && (float)$v <= $max ? round((float)$v, 7) : null;
    };
    $seen = [];
    $err = function (string $msg) use (&$res) {
        if (count($res['errors']) < 30) {
            $res['errors'][] = $msg;
        }
    };
    foreach (array_slice($rows, $head + 1, null, true) as $i => $r) {
        $line = $i + 1;
        if (!array_filter($r, fn($v) => trim((string)$v) !== '')) {
            $res['skipped']++;
            continue;
        }
        $d = $code($get($r, 'รหัสอำเภอ'), 2);
        $t = $code($get($r, 'รหัสตำบล'), 2);
        $e = $code($get($r, 'ea'), 4);
        $a = $areaOf($get($r, 'เขตเทศบาล'));
        $proj = $get($r, 'project');
        if (!$d || !$t || !$e || !$a) {
            $err('แถวที่ ' . $line . ': รหัสอำเภอ/ตำบล (2 หลัก) EA (4 หลัก) หรือเขตเทศบาล (ในเขต/นอกเขตเทศบาล) ไม่ถูกต้อง');
            continue;
        }
        if (ea_project_key($proj) === '') {
            $err('แถวที่ ' . $line . ': ไม่ระบุโครงการ (project)');
            continue;
        }
        $rawMonth = $get($r, 'enumerate_month');
        $month = ea_month_num($rawMonth);
        if ($rawMonth !== '' && !$month) {
            $err('แถวที่ ' . $line . ': เดือนไม่ถูกต้อง "' . $rawMonth . '"');
            continue;
        }
        $year = ea_year($get($r, 'enumerate_year'));
        $fy = ea_year($get($r, 'ปีงบประมาณ'));
        $ea = $province . $d . $t . $a . $e;
        $label = ea_round_label($month, $year);
        $pk = ea_project_key($proj);
        $key = $pk . '|' . $label . '|' . $ea;
        if (isset($seen[$key])) {
            $err('แถวที่ ' . $line . ': EA ' . $ea . ' ของ ' . $proj . ' รอบ ' . ($label ?: '-') . ' ซ้ำกับแถวที่ ' . $seen[$key]);
            continue;
        }
        $seen[$key] = $line;
        $res['projects'][$pk] ??= $proj;
        $psu = $get($r, 'psu_no');
        $type = $get($r, 'enumerate_type');
        $vcode = ($vc = $get($r, 'รหัสหมู่บ้าน')) === '' ? '' : ($code($vc, 2) ?? mb_substr($vc, 0, 3));
        $res['rows'][] = [
            'ea_key' => $ea, 'region_code' => $region, 'province_code' => $province, 'project_key' => $pk, 'round_label' => $label,
            'psu_no' => mb_substr($psu, 0, 10), 'enum_type' => mb_substr($type, 0, 10),
            'enum_month' => $month, 'enum_year' => $year, 'fiscal_year' => $fy,
            'lat' => $coord($get($r, 'latitude'), -90, 90), 'lng' => $coord($get($r, 'longitude'), -180, 180),
            'district_code' => $d, 'district_name' => mb_substr($get($r, 'อำเภอ'), 0, 100),
            'tambon_code' => $t, 'tambon_name' => mb_substr($get($r, 'ตำบล'), 0, 100),
            'area_type' => $a, 'ea_no' => $e,
            'village_code' => $vcode,
            'village_name' => mb_substr($get($r, 'หมู่บ้าน'), 0, 150),
        ];
    }
    if (!$res['rows'] && !$res['errors']) {
        $res['errors'][] = 'ไม่พบข้อมูล EA ในไฟล์';
    }
    return $res;
}

/** แถวสำหรับส่งออก EA ของโครงการในรูปแบบเดียวกับไฟล์ EA_Report (นำเข้ากลับได้) */
function ea_report_row(array $r, string $projectCode): array
{
    $t = fn($v) => $v === '' || $v === null ? '' : '="' . $v . '"';
    return [$t($r['psu_no']), $t($r['district_code']), $r['district_name'], $t($r['tambon_code']), $r['tambon_name'], $t($r['ea_no']),
            $t($r['village_code']), $r['village_name'], $r['lat'] !== null ? (float)$r['lat'] : '', $r['lng'] !== null ? (float)$r['lng'] : '',
            $r['enum_month'] ? EA_MONTHS_LONG[(int)$r['enum_month']] : '', $r['enum_type'], $r['enum_year'] ?? '', $projectCode,
            EA_AREA_TYPES[(int)$r['area_type']] ?? '', $r['fiscal_year'] ?? ''];
}

/** ลำดับรอบ/งวด: ตามปี-เดือนที่แจงนับ แล้วตามชื่อรอบ */
const EA_ROUND_ORDER = 'pe.enum_year IS NULL, pe.enum_year, pe.enum_month IS NULL, pe.enum_month, pe.round_label';

/* ------------------------------------------------------------------------
 * แบบฟอร์ม "บัญชีมอบหมายการปฏิบัติงาน" (Excel เดิมของสำนักงาน) — 1 แผ่นงาน = 1 โครงการ 1 เดือน
 *   แถวหัวเรื่อง: บัญชีมอบหมายการปฏิบัติงานโครงการ... พ.ศ. xxxx · ประจำเดือน ... พ.ศ. xxxx
 *   หัวตาราง: ที่ | ชื่อผู้ตรวจงาน/ปฏิบัติงาน | PSU-No | อำเภอ (รหัส ชื่อ) | ตำบล (รหัส ชื่อ) | EA | BLK/หมู่ที่/ชื่อหมู่บ้าน (รหัส ชื่อ) | ยานพาหนะ
 *   แถวที่ไม่มีชื่อ = EA ของผู้ปฏิบัติงานคนก่อนหน้า · นำเข้าเฉพาะแถวที่มี EA (ข้ามผู้ตรวจงาน แถวรวม แถวว่าง)
 * โครงการ = ชื่อแผ่นงาน (เช่น "สรง.") หรือชื่อโครงการในหัวเรื่อง · รอบ/งวด = เดือน + ปี
 * ไฟล์ไม่มีเขตการปกครอง — กำหนดภายหลังด้วย ea_resolve_area_rows()
 * ------------------------------------------------------------------------ */
function ea_thai_digits(string $s): string
{
    return strtr($s, ['๐' => '0', '๑' => '1', '๒' => '2', '๓' => '3', '๔' => '4', '๕' => '5', '๖' => '6', '๗' => '7', '๘' => '8', '๙' => '9']);
}

/** ชื่อบุคคลสำหรับจับคู่ (ตัดช่องว่างซ้ำ) */
function ea_norm_name(string $n): string
{
    return trim(preg_replace('/\s+/u', ' ', $n));
}

function ea_parse_assign_sheet(array $rows, int $head, string $sheet, string $province, string $region): array
{
    $res = ['format' => 'assign', 'rows' => [], 'errors' => [], 'projects' => [], 'project_titles' => [], 'people' => [], 'skipped' => 0, 'round' => ''];
    $norm = fn($v) => mb_strtolower(preg_replace('/\s+/u', '', (string)$v));
    $title = '';
    $month = $year = null;
    foreach (array_slice($rows, 0, $head) as $r) {
        foreach ($r as $v) {
            $v = ea_thai_digits(trim(preg_replace('/\s+/u', ' ', (string)$v)));
            if ($v === '') {
                continue;
            }
            if (preg_match('/ประจำเดือน\s*(\S+)\s*(?:พ\.ศ\.)?\s*(\d{4})/u', $v, $m)) {
                $month = ea_month_num($m[1]);
                $year = ea_year($m[2]);
            } elseif (str_contains($v, 'บัญชีมอบหมาย')) {
                $title = $v;
                if (!$year && preg_match('/พ\.ศ\.\s*(\d{4})/u', $v, $m)) {
                    $year = ea_year($m[1]);           // ไม่มีบรรทัดประจำเดือน = ใช้ปีในหัวเรื่อง
                }
            }
        }
    }
    $projName = trim(preg_replace(['/^บัญชีมอบหมายการปฏิบัติงาน\s*/u', '/\s*พ\.ศ\..*$/u'], '', $title));
    $raw = trim($sheet) !== '' && !preg_match('/^sheet\d*$/i', trim($sheet)) ? trim($sheet) : $projName;
    $pk = ea_project_key($raw);
    if ($pk === '') {
        $res['errors'][] = 'ไม่พบชื่อโครงการ (ชื่อแผ่นงาน หรือหัวเรื่อง "บัญชีมอบหมายการปฏิบัติงานโครงการ...")';
        return $res;
    }
    $res['projects'][$pk] = $raw;
    $res['project_titles'][$pk] = $projName;
    $label = ea_round_label($month, $year);
    $res['round'] = $label;
    // คอลัมน์จากหัวตาราง (รหัสอยู่คอลัมน์เดียวกับหัว ชื่ออยู่ถัดไป)
    $col = [];
    foreach ($rows[$head] as $i => $c) {
        $c = $norm($c);
        $k = match (true) {
            str_contains($c, 'ชื่อผู้') || str_contains($c, 'ปฏิบัติงาน') => 'name',
            $c === 'psu-no' || $c === 'psu' => 'psu',
            str_contains($c, 'อำเภอ') => 'district',
            str_contains($c, 'ตำบล') => 'tambon',
            $c === 'ea' => 'ea',
            str_contains($c, 'หมู่') || str_contains($c, 'blk') => 'village',
            default => null,
        };
        if ($k !== null && !isset($col[$k])) {
            $col[$k] = $i;
        }
    }
    foreach (['name' => 'ชื่อผู้ตรวจงาน/ปฏิบัติงาน', 'district' => 'อำเภอ', 'tambon' => 'ตำบล', 'ea' => 'EA'] as $k => $l) {
        if (!isset($col[$k])) {
            $res['errors'][] = 'ไม่พบคอลัมน์ "' . $l . '" ในแบบฟอร์มบัญชีมอบหมาย';
        }
    }
    if ($res['errors']) {
        return $res;
    }
    $get = fn(array $r, int $i) => ea_thai_digits(trim(preg_replace('/\s+/u', ' ', (string)($r[$i] ?? ''))));
    $code = function (string $v, int $len) {
        if ($v === '' || !preg_match('/^\d+(\.0+)?$/', $v)) {
            return null;
        }
        $v = (string)(int)$v;
        return strlen($v) <= $len ? str_pad($v, $len, '0', STR_PAD_LEFT) : null;
    };
    $person = '';
    $seen = [];
    foreach (array_slice($rows, $head + 1, null, true) as $i => $r) {
        $line = $i + 1;
        $name = ea_norm_name($get($r, $col['name']));
        if ($name !== '') {
            $person = $name;
        }
        $rawEa = $get($r, $col['ea']);
        if ($rawEa === '') {
            $res['skipped']++;                         // ผู้ตรวจงาน / แถวรวม / แถวว่าง
            continue;
        }
        $d = $code($get($r, $col['district']), 2);
        $t = $code($get($r, $col['tambon']), 2);
        $e = $code($rawEa, 4);
        if (!$d || !$t || !$e) {
            if (count($res['errors']) < 30) {
                $res['errors'][] = 'แถวที่ ' . $line . ': รหัสอำเภอ/ตำบล (2 หลัก) หรือ EA (4 หลัก) ไม่ถูกต้อง';
            }
            continue;
        }
        $key = $d . $t . $e;
        if (isset($seen[$key])) {
            if (count($res['errors']) < 30) {
                $res['errors'][] = 'แถวที่ ' . $line . ': EA อำเภอ ' . $d . ' ตำบล ' . $t . ' EA ' . $e . ' ซ้ำกับแถวที่ ' . $seen[$key];
            }
            continue;
        }
        $seen[$key] = $line;
        $vcRaw = isset($col['village']) ? $get($r, $col['village']) : '';
        $res['rows'][] = [
            'partial' => true, 'project_key' => $pk, 'round_label' => $label,
            'psu_no' => mb_substr($get($r, $col['psu'] ?? -1), 0, 10),
            'enum_type' => null, 'enum_month' => $month, 'enum_year' => $year,
            // ปีงบประมาณ: คงค่าเดิมของ EA ที่มีอยู่ · EA ใหม่ใช้ fiscal_year_new (ต.ค.–ธ.ค. = ปีถัดไป)
            'fiscal_year' => null, 'fiscal_year_new' => $month && $year ? ($month >= 10 ? $year + 1 : $year) : null, 'lat' => null, 'lng' => null,
            'region_code' => $region, 'province_code' => $province,
            'district_code' => $d, 'district_name' => mb_substr($get($r, $col['district'] + 1), 0, 100),
            'tambon_code' => $t, 'tambon_name' => mb_substr($get($r, $col['tambon'] + 1), 0, 100),
            'area_type' => null, 'ea_no' => $e,
            'village_code' => $vcRaw === '' ? '' : ($code($vcRaw, 2) ?? mb_substr($vcRaw, 0, 3)),
            'village_name' => isset($col['village']) ? mb_substr($get($r, $col['village'] + 1), 0, 150) : '',
            'assignee' => $person, 'line' => $line,
        ];
        if ($person !== '') {
            $res['people'][$person] = true;
        }
    }
    $res['people'] = array_keys($res['people']);
    if (!$res['rows'] && !$res['errors']) {
        $res['errors'][] = 'ไม่พบแถวที่มี EA ในแบบฟอร์มบัญชีมอบหมาย';
    }
    return $res;
}

/**
 * กำหนดเขตการปกครอง (ในเขต/นอกเขตเทศบาล) ให้แถวจากบัญชีมอบหมาย (ไฟล์ไม่มีช่องนี้) แล้วเติม ea_key
 * ลำดับ: EA ที่โครงการนั้นใช้อยู่แล้ว → มีในบัญชี EA เพียงเขตเดียว → มีหมู่บ้าน = นอกเขต (2) / ไม่มี = ในเขต (1)
 */
function ea_resolve_area_rows(array &$rows, array $map): void
{
    $cands = [];
    foreach (db()->query('SELECT province_code, district_code, tambon_code, ea_no, area_type FROM ea_areas') as $a) {
        $cands[$a['province_code'] . $a['district_code'] . $a['tambon_code'] . $a['ea_no']][] = (int)$a['area_type'];
    }
    $used = [];
    foreach (db()->query('SELECT pe.project_id, a.province_code, a.district_code, a.tambon_code, a.ea_no, a.area_type
                          FROM ea_project_eas pe JOIN ea_areas a ON a.id = pe.ea_id') as $a) {
        $used[$a['project_id'] . '|' . $a['province_code'] . $a['district_code'] . $a['tambon_code'] . $a['ea_no']] = (int)$a['area_type'];
    }
    foreach ($rows as &$r) {
        if ($r['area_type'] === null) {
            $k = $r['province_code'] . $r['district_code'] . $r['tambon_code'] . $r['ea_no'];
            $pid = $map[$r['project_key']] ?? null;
            $c = array_values(array_unique($cands[$k] ?? []));
            if ($pid && isset($used[$pid . '|' . $k])) {
                $r['area_type'] = $used[$pid . '|' . $k];
            } elseif (count($c) === 1) {
                $r['area_type'] = $c[0];
            } else {
                $r['area_type'] = $r['village_code'] !== '' || $r['village_name'] !== '' ? 2 : 1;
            }
        }
        $r['ea_key'] = $r['province_code'] . $r['district_code'] . $r['tambon_code'] . $r['area_type'] . $r['ea_no'];
    }
    unset($r);
}

/* ------------------------------------------------------------------------
 * บัญชีมอบหมายแบบสถานประกอบการ (เช่น "บัญชีมอบหมายการปฏิบัติงานโครงการสำรวจยอดขายรายไตรมาส ๓/2569")
 *   หัวตาราง 2 แถว: ที่ | ชื่อผู้ตรวจงาน/ปฏิบัติงาน | ชื่อสถานประกอบการ (คำนำหน้า, ชื่อ) |
 *   สถานที่ติดต่อได้ในปัจจุบัน (EA, หมู่ที่, เลขที่, ถนน, ตำบล, อำเภอ) | ยานพาหนะ
 *   แถวที่ไม่มีชื่อผู้ปฏิบัติงาน = สถานประกอบการของคนก่อนหน้า · นำเข้าเฉพาะแถวที่มีชื่อสถานประกอบการ
 * รอบ: "ไตรมาส n/ปี" → "ไตรมาส n/ปี" (Q n) หรือ "ประจำเดือน ..." → เดือน ปี
 * ------------------------------------------------------------------------ */
function ea_parse_units_sheet(array $rows, int $head, string $sheet): array
{
    $res = ['format' => 'units', 'rows' => [], 'units' => [], 'errors' => [], 'projects' => [], 'project_titles' => [], 'people' => [],
            'skipped' => 0, 'round' => ''];
    $norm = fn($v) => mb_strtolower(preg_replace('/\s+/u', '', (string)$v));
    $title = '';
    $month = $year = $quarter = null;
    foreach (array_slice($rows, 0, $head) as $r) {
        foreach ($r as $v) {
            $v = ea_thai_digits(trim(preg_replace('/\s+/u', ' ', (string)$v)));
            if ($v === '') {
                continue;
            }
            if (preg_match('/ประจำเดือน\s*(\S+)\s*(?:พ\.ศ\.)?\s*(\d{4})/u', $v, $m)) {
                $month = ea_month_num($m[1]);
                $year = ea_year($m[2]);
            } elseif (str_contains($v, 'บัญชีมอบหมาย')) {
                $title = $v;
                if (preg_match('/ไตรมาส\s*(?:ที่)?\s*([1-4])\s*\/\s*(\d{4})/u', $v, $m)) {
                    $quarter = (int)$m[1];
                    $year = ea_year($m[2]);
                } elseif (!$year && preg_match('/พ\.ศ\.\s*(\d{4})/u', $v, $m)) {
                    $year = ea_year($m[1]);
                }
            }
        }
    }
    $projName = trim(preg_replace(['/^บัญชีมอบหมายการปฏิบัติงาน\s*/u', '/\s*[1-4]\s*\/\s*\d{4}.*$/u', '/\s*พ\.ศ\..*$/u'], '', $title));
    $codes = array_map(fn($p) => ea_project_key($p['code']), projects_all());
    $raw = in_array(ea_project_key($sheet), $codes, true) ? trim($sheet) : ($projName !== '' ? $projName : trim($sheet));
    $pk = ea_project_key($raw);
    if ($pk === '') {
        $res['errors'][] = 'ไม่พบชื่อโครงการในหัวเรื่อง "บัญชีมอบหมายการปฏิบัติงานโครงการ..."';
        return $res;
    }
    $res['projects'][$pk] = $raw;
    $res['project_titles'][$pk] = $projName;
    if ($quarter && $year) {
        $label = 'ไตรมาส ' . $quarter . '/' . $year;
        $enumType = 'Q' . $quarter;
    } else {
        $label = ea_round_label($month, $year);
        $enumType = $month ? 'Month' : '';
    }
    $res['round'] = $label;
    // คอลัมน์: หัวแถวแรก (ชื่อผู้ปฏิบัติงาน, ชื่อสถานประกอบการ) + หัวแถวที่สอง (EA หมู่ที่ เลขที่ ถนน ตำบล อำเภอ)
    $col = [];
    foreach ($rows[$head] as $i => $c) {
        $c = $norm($c);
        if (!isset($col['person']) && (str_contains($c, 'ชื่อผู้') || str_contains($c, 'ปฏิบัติงาน'))) {
            $col['person'] = $i;
        } elseif (!isset($col['unit']) && str_contains($c, 'สถานประกอบการ')) {
            $col['unit'] = $i;
        }
    }
    foreach ($rows[$head + 1] ?? [] as $i => $c) {
        $c = $norm($c);
        $k = match (true) {
            $c === 'ea' => 'ea',
            str_contains($c, 'หมู่') => 'moo',
            str_contains($c, 'เลขที่') => 'house',
            str_contains($c, 'ถนน') => 'road',
            str_contains($c, 'ตำบล') || str_contains($c, 'แขวง') => 'tambon',
            str_contains($c, 'อำเภอ') || str_contains($c, 'เขต') => 'district',
            default => null,
        };
        if ($k !== null && !isset($col[$k])) {
            $col[$k] = $i;
        }
    }
    foreach (['person' => 'ชื่อผู้ตรวจงาน/ปฏิบัติงาน', 'unit' => 'ชื่อสถานประกอบการ', 'tambon' => 'ตำบล', 'district' => 'อำเภอ'] as $k => $l) {
        if (!isset($col[$k])) {
            $res['errors'][] = 'ไม่พบคอลัมน์ "' . $l . '" ในบัญชีมอบหมายสถานประกอบการ';
        }
    }
    if ($res['errors']) {
        return $res;
    }
    // ชื่อสถานประกอบการ: คอลัมน์แรก = คำนำหน้า (บจก. หจก.) คอลัมน์ถัดไป = ชื่อ
    $nameCol = $col['unit'] + 1;
    $get = fn(array $r, ?int $i) => $i === null ? '' : ea_thai_digits(trim(preg_replace('/\s+/u', ' ', (string)($r[$i] ?? ''))));
    $person = '';
    $seq = 0;
    foreach (array_slice($rows, $head + 2, null, true) as $i => $r) {
        $name = ea_norm_name($get($r, $col['person']));
        if ($name !== '' && !in_array($name, ['ผู้ตรวจงาน', 'ผู้ปฏิบัติงาน'], true)) {
            $person = $name;
        }
        $prefix = $get($r, $col['unit']);
        $unit = $get($r, $nameCol);
        if ($unit === '' && $prefix !== '' && !preg_match('/^(บจก|หจก|บมจ|หสม)\.?$/u', $prefix)) {
            [$unit, $prefix] = [$prefix, ''];       // ชื่ออยู่คอลัมน์เดียว
        }
        if ($unit === '') {
            $res['skipped']++;                       // ผู้ตรวจงาน / แถวว่าง
            continue;
        }
        $ea = preg_replace('/\D/', '', $get($r, $col['ea'] ?? null));
        $res['units'][] = [
            'seq' => ++$seq, 'line' => $i + 1, 'assignee' => $person,
            'prefix' => mb_substr($prefix, 0, 30), 'name' => mb_substr($unit, 0, 255),
            'ea_no' => $ea === '' ? '' : str_pad(substr($ea, -4), 4, '0', STR_PAD_LEFT),
            'moo' => mb_substr($get($r, $col['moo'] ?? null), 0, 10), 'house_no' => mb_substr($get($r, $col['house'] ?? null), 0, 50),
            'road' => mb_substr($get($r, $col['road'] ?? null), 0, 150),
            'tambon_name' => mb_substr($get($r, $col['tambon']), 0, 100), 'district_name' => mb_substr($get($r, $col['district']), 0, 100),
            'round_label' => $label, 'enum_type' => $enumType, 'enum_month' => $quarter ? null : $month, 'enum_year' => $year, 'project_key' => $pk,
        ];
        if ($person !== '') {
            $res['people'][$person] = true;
        }
    }
    $res['people'] = array_keys($res['people']);
    if (!$res['units']) {
        $res['errors'][] = 'ไม่พบรายชื่อสถานประกอบการในไฟล์';
    }
    return $res;
}

/** เติมรหัสอำเภอ/ตำบลจากชื่อ และจับคู่ EA ในบัญชี (ถ้าไฟล์ระบุ EA ที่ไม่ใช่ 0000) */
function ea_resolve_units(array &$units): void
{
    $dist = [];
    $tamb = [];
    $eas = [];
    foreach (db()->query('SELECT id, district_code, district_name, tambon_code, tambon_name, area_type, ea_no FROM ea_areas') as $a) {
        $dist[$a['district_name']] = $a['district_code'];
        $tamb[$a['district_code'] . '|' . $a['tambon_name']] = $a['tambon_code'];
        $eas[$a['district_code'] . $a['tambon_code'] . $a['ea_no']][(int)$a['area_type']] = (int)$a['id'];
    }
    foreach ($units as &$u) {
        $d = $dist[$u['district_name']] ?? '';
        $t = $d !== '' ? ($tamb[$d . '|' . $u['tambon_name']] ?? '') : '';
        $u['district_code'] = $d;
        $u['tambon_code'] = $t;
        $u['ea_id'] = null;
        if ($t !== '' && $u['ea_no'] !== '' && $u['ea_no'] !== '0000' && isset($eas[$d . $t . $u['ea_no']])) {
            $c = $eas[$d . $t . $u['ea_no']];
            $u['ea_id'] = count($c) === 1 ? reset($c) : ($c[$u['moo'] !== '' ? 2 : 1] ?? reset($c));
        }
    }
    unset($u);
}

/** ที่ตั้งสถานประกอบการแบบย่อ เช่น "59 ถ.รอบเมือง ม.3 ต.ในเมือง อ.เมืองขอนแก่น" */
function ea_unit_address(array $u): string
{
    return trim(implode(' ', array_filter([
        $u['house_no'] !== '' ? $u['house_no'] : '',
        $u['road'] !== '' ? 'ถ.' . $u['road'] : '',
        $u['moo'] !== '' ? 'ม.' . (int)$u['moo'] : '',
        $u['tambon_name'] !== '' ? 'ต.' . $u['tambon_name'] : '',
        $u['district_name'] !== '' ? 'อ.' . $u['district_name'] : '',
    ])));
}
