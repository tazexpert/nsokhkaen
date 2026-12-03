<?php
/**
 * ครุภัณฑ์และการยืม-คืน: ค่าคงที่และฟังก์ชันที่ใช้ร่วมกัน
 *   inv_equipment.status = สภาพการใช้งาน (normal / repair / dispose)
 *   การถูกยืม = มีรายการใน inv_loan_items ของใบยืมสถานะ borrowed (การขออนุมัติยืมทำในระบบ e-office
 *   ระบบนี้บันทึกผลการยืม แนบไฟล์ใบยืม และอัปเดตสถานะเมื่อคืน)
 */

const EQ_STATUS = [
    'normal'  => ['ใช้งานตามปกติ', 'success', 'bi-check-circle'],
    'repair'  => ['เสียรอซ่อม', 'warning', 'bi-tools'],
    'dispose' => ['รอจำหน่าย', 'secondary', 'bi-archive'],
];

const LOAN_STATUS = [
    'borrowed'  => ['กำลังยืม', 'primary'],
    'returned'  => ['คืนแล้ว', 'success'],
    'pending'   => ['รออนุมัติ e-office', 'warning'],   // ยืมรอบถัดไป: รอเลขที่หนังสือ e-office (loan_renew → อนุมัติที่ loan_view)
    'rejected'  => ['ไม่อนุมัติ', 'danger'],
    'cancelled' => ['ยกเลิก', 'secondary'],
];

/** ไฟล์ใบยืมที่แนบ: ชนิดที่รับ [mime => นามสกุล] และขนาดสูงสุด */
const LOAN_FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const LOAN_FILE_MAX = 10 * 1024 * 1024;
const LOAN_FILE_DIR = 'inventory/loans';      // ภายใต้ uploads/ (ปิดการเข้าถึงตรง — เปิดผ่าน loan_file.php)

function eq_status_badge(string $status): string
{
    [$label, $color, $icon] = EQ_STATUS[$status] ?? [$status, 'light', 'bi-question'];
    return '<span class="badge text-bg-' . $color . '"><i class="bi ' . $icon . '"></i> ' . h($label) . '</span>';
}

function loan_status_badge(string $status): string
{
    [$label, $color] = LOAN_STATUS[$status] ?? [$status, 'light'];
    return '<span class="badge text-bg-' . $color . '">' . h($label) . '</span>';
}

/** อายุการใช้งาน (ปี) = ปี พ.ศ. ปัจจุบัน - ปีงบที่ได้มา */
function equipment_age(?int $fiscalYear): ?int
{
    return $fiscalYear ? max(0, (int)date('Y') + 543 - $fiscalYear) : null;
}

/**
 * ครุภัณฑ์ประเภท "ถือครอง" (ไมโครคอมพิวเตอร์ / PC Desktop): ไม่ใช่การยืม — บันทึกผู้ถือครองในข้อมูลครุภัณฑ์
 * จึงไม่แสดงให้เลือกในการยืม และนำเข้าการยืมไม่ได้
 */
function eq_is_holding_type(?string $typeName): bool
{
    return (bool)preg_match('/PC\s*Desktop|ไมโครคอมพิวเตอร์|คอมพิวเตอร์ตั้งโต๊ะ|ซิม|\bsim\b/iu', (string)$typeName);
}

/** เลขที่ใบยืม: เลขรัน/ปี พ.ศ. เริ่ม 1 ใหม่ทุกปี (แบบเดียวกับใบเบิก) */
function generate_loan_no(PDO $pdo): string
{
    $suffix = '/' . ((int)date('Y') + 543);
    $st = $pdo->prepare('SELECT loan_no FROM inv_loans WHERE loan_no LIKE ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $st->execute(['%' . $suffix]);
    $last = $st->fetchColumn();
    return ($last ? (int)strtok($last, '/') + 1 : 1) . $suffix;
}

/**
 * ข้อความอ้างอิงใบยืมที่แสดงผล = เลขที่หนังสือ e-office (loan_no เก็บในฐานข้อมูลเท่านั้น ไม่ได้อ้างอิงอะไร)
 */
function loan_ref(array $l): string
{
    $doc = trim((string)($l['doc_no'] ?? ''));
    return $doc !== '' ? $doc : (($l['status'] ?? '') === 'pending' ? 'รอเลขที่หนังสือ e-office' : 'ไม่ระบุเลขที่หนังสือ');
}

/**
 * ใบยืมที่ยังไม่ปิดของครุภัณฑ์แต่ละชิ้น [equipment_id => [loan_id, loan_no, doc_no, status, borrower_name, due_date]]
 * ($ids ว่าง = ทั้งหมด)
 */
function active_loans_by_equipment(array $ids = []): array
{
    $sql = "SELECT li.equipment_id, l.id AS loan_id, l.loan_no, l.doc_no, l.status, l.borrower_id, l.borrower_name, l.due_date
            FROM inv_loan_items li JOIN inv_loans l ON l.id = li.loan_id
            WHERE li.equipment_id IS NOT NULL AND l.status = 'borrowed'";
    if ($ids) {
        $sql .= ' AND li.equipment_id IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
    $out = [];
    foreach (db()->query($sql . ' ORDER BY l.id') as $r) {
        $out[(int)$r['equipment_id']] = $r;
    }
    return $out;
}

/** ข้อความแสดงครุภัณฑ์ 1 ชิ้น เช่น "โน้ตบุ๊ค (Notebook) HP ProBook 450" */
function equipment_label(array $e): string
{
    return trim(($e['type_name'] ?? '') . ' ' . ($e['brand'] ?? '') . ' ' . ($e['model'] ?? ''));
}

/** วันที่แบบเต็ม เช่น 1 ตุลาคม 2569 */
function thai_date_full(?string $date): string
{
    if (!$date || ($ts = strtotime($date)) === false) {
        return '';
    }
    return (int)date('j', $ts) . ' ' . thai_month_name((int)date('n', $ts)) . ' ' . ((int)date('Y', $ts) + 543);
}

function thai_month_name(int $m): string
{
    return ['', 'มกราคม', 'กุมภาพันธ์', 'มีนาคม', 'เมษายน', 'พฤษภาคม', 'มิถุนายน', 'กรกฎาคม',
            'สิงหาคม', 'กันยายน', 'ตุลาคม', 'พฤศจิกายน', 'ธันวาคม'][$m] ?? '';
}

/** แปลงตัวเลขอารบิกเป็นเลขไทย (ใช้ในเอกสารราชการ) */
function thai_digits(string|int|null $s): string
{
    return strtr((string)$s, ['0' => '๐', '1' => '๑', '2' => '๒', '3' => '๓', '4' => '๔',
                               '5' => '๕', '6' => '๖', '7' => '๗', '8' => '๘', '9' => '๙']);
}

/** ประเภทครุภัณฑ์ทั้งหมด [id => name] */
function equipment_types(): array
{
    return db()->query('SELECT id, name FROM inv_equipment_types ORDER BY sort_order, name')->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** ไอคอนตามชื่อประเภทครุภัณฑ์ */
function eq_type_icon(?string $t): string
{
    $t = (string)$t;
    return match (true) {
        (bool)preg_match('/tablet|แท็บเล็ต/iu', $t)            => 'bi-tablet',
        (bool)preg_match('/notebook|โน้ตบุ๊[คก]/iu', $t)        => 'bi-laptop',
        (bool)preg_match('/ซิม|\bsim\b/iu', $t)               => 'bi-sim',
        (bool)preg_match('/คอมพิวเตอร์|desktop|\bPC\b/iu', $t) => 'bi-pc-display',
        (bool)preg_match('/พิมพ์|printer/iu', $t)               => 'bi-printer',
        default                                                => 'bi-box-seam',
    };
}

/**
 * สรุปการยืม (การ์ดหน้าครุภัณฑ์ + หน้า equipment_group)
 *   level 'type'  : 1 การ์ดต่อประเภทครุภัณฑ์ (ทุกประเภท)
 *   level 'brand' : แท็บเล็ตแยกตามยี่ห้อ (คำแรกของยี่ห้อ เช่น Samsung / Lenovo / Microsoft) — แถบเมนูย่อยของประเภทแท็บเล็ตในหน้าสรุป
 *   level 'model' : แท็บเล็ต / ไมโครคอมพิวเตอร์ / โน้ตบุ๊ค แยกตามรุ่น (ยี่ห้อ + รุ่น) — การ์ดหน้าครุภัณฑ์ (parent = index ของกลุ่มยี่ห้อ เฉพาะแท็บเล็ต)
 *   ประเภทถือครอง (eq_is_holding_type): "ถือครอง" = มีผู้ถือครอง หรือ มีผู้ยืม · ประเภทอื่น: "ยืมอยู่" = มีผู้ยืม
 *   คืน [index => ['label', 'level', 'type_id', 'hold', 'verb', 'icon', 'filter', 'models', 'total', 'borrowed', 'available', 'other',
 *                  'loans', 'free', 'image', 'fy']]
 *     models[ชื่อรุ่น] = ['total', 'borrowed', 'available', 'other', 'fy', 'image']
 *     loans = ผู้ยืม/ผู้ถือครอง ['name', 'user_id', 'photo', 'ref', 'loan_id', 'due', 'over', 'asset', 'equipment_id', 'model', 'image']
 *     free  = เครื่องว่าง ['asset', 'equipment_id', 'model', 'image']
 */
function eq_loan_groups(?array $activeLoans = null): array
{
    $activeLoans ??= active_loans_by_equipment();
    $photos = db()->query("SELECT id, photo FROM core_users WHERE photo IS NOT NULL AND photo <> ''")->fetchAll(PDO::FETCH_KEY_PAIR);
    $blank = fn(array $x) => $x + ['models' => [], 'total' => 0, 'borrowed' => 0, 'available' => 0, 'other' => 0,
                                    'loans' => [], 'free' => [], 'image' => null, 'imgs' => [], 'fy' => 0];
    $types = [];
    foreach (equipment_types() as $tid => $name) {
        $hold = eq_is_holding_type($name);
        $types[(int)$tid] = $blank(['label' => $name, 'level' => 'type', 'type_id' => (int)$tid, 'hold' => $hold, 'verb' => $hold ? 'ถือครอง' : 'ยืมอยู่',
            'icon' => eq_type_icon($name), 'filter' => ['type' => (int)$tid] + ($hold ? ['hold' => 1] : [])]);
    }
    $brands = [];                                            // แท็บเล็ตแยกตามยี่ห้อ
    $models = [];                                            // แท็บเล็ตแยกตามรุ่น
    $today = date('Y-m-d');
    $add = function (array &$g, array $r, string $mdl, ?array $loan) use ($today, $photos) {
        $md = &$g['models'][$mdl];
        $md ??= ['total' => 0, 'borrowed' => 0, 'available' => 0, 'other' => 0, 'fy' => 0, 'image' => null];
        $md['fy'] = max($md['fy'], (int)$r['fiscal_year']);
        $g['fy'] = max($g['fy'], (int)$r['fiscal_year']);
        if ($r['image_path']) {
            $md['image'] ??= $r['image_path'];
            $g['imgs'][$r['image_path']] = ($g['imgs'][$r['image_path']] ?? 0) + 1;
        }
        $g['total']++;
        $md['total']++;
        $base = ['asset' => $r['asset_no'] ?: '-', 'equipment_id' => (int)$r['id'], 'model' => $mdl, 'image' => $r['image_path']];
        if ($loan) {
            $k = 'borrowed';
            $uid = (int)$loan['borrower_id'];
            $g['loans'][] = $base + ['name' => $loan['borrower_name'], 'user_id' => $uid, 'photo' => $photos[$uid] ?? null, 'ref' => loan_ref($loan),
                                     'loan_id' => (int)$loan['loan_id'], 'due' => $loan['due_date'], 'over' => $loan['due_date'] < $today];
        } elseif ($g['hold'] && $r['assigned_name']) {
            $k = 'borrowed';
            $uid = (int)$r['assigned_user_id'];
            $g['loans'][] = $base + ['name' => $r['assigned_name'], 'user_id' => $uid, 'photo' => $photos[$uid] ?? null, 'ref' => '',
                                     'loan_id' => 0, 'due' => '', 'over' => false];
        } else {
            $k = $r['status'] === 'normal' ? 'available' : 'other';
            if ($k === 'available') {
                $g['free'][] = $base;
            }
        }
        $g[$k]++;
        $md[$k]++;
    };
    foreach (db()->query('SELECT e.id, e.type_id, e.brand, e.model, e.status, e.asset_no, e.fiscal_year, e.image_path, e.assigned_user_id,
            u.full_name AS assigned_name, t.name AS type_name
        FROM inv_equipment e LEFT JOIN core_users u ON u.id = e.assigned_user_id LEFT JOIN inv_equipment_types t ON t.id = e.type_id
        ORDER BY e.asset_no') as $r) {
        $tid = (int)$r['type_id'];
        if (!isset($types[$tid])) {
            continue;
        }
        $mdl = eq_model_name($r);
        $loan = $activeLoans[(int)$r['id']] ?? null;
        $add($types[$tid], $r, $mdl, $loan);
        $isTab = (bool)preg_match('/tablet|แท็บเล็ต/iu', (string)$r['type_name']);
        $bk = null;
        if ($isTab) {                                        // แท็บเล็ตแยกตามยี่ห้อ (เมนูย่อยหน้าสรุป)
            $brand = trim(preg_split('/\s+/u', trim((string)$r['brand']))[0] ?? '');
            $bk = mb_strtolower($brand) ?: '-';
            $brands[$bk] ??= $blank(['label' => 'แท็บเล็ต ' . ($brand !== '' ? $brand : '(ไม่ระบุยี่ห้อ)'), 'level' => 'brand', 'type_id' => $tid,
                'hold' => $types[$tid]['hold'], 'verb' => $types[$tid]['verb'], 'icon' => 'bi-tablet',
                'filter' => ['type' => $tid] + ($brand !== '' ? ['q' => $brand] : [])]);
            $add($brands[$bk], $r, $mdl, $loan);
        }
        // แยกตามรุ่น: แท็บเล็ต / ไมโครคอมพิวเตอร์ / โน้ตบุ๊ค (การ์ดหน้าครุภัณฑ์)
        if ($isTab || preg_match('/notebook|โน้ตบุ๊[คก]|คอมพิวเตอร์|desktop/iu', (string)$r['type_name'])) {
            $mk = $tid . '|' . mb_strtolower($mdl);
            $models[$mk] ??= $blank(['label' => $mdl, 'level' => 'model', 'type_id' => $tid, 'hold' => $types[$tid]['hold'], 'brand_key' => $bk,
                'verb' => $types[$tid]['verb'], 'icon' => $types[$tid]['icon'], 'filter' => ['type' => $tid, 'model' => $mdl] + ($types[$tid]['hold'] ? ['hold' => 1] : [])]);
            $add($models[$mk], $r, $mdl, $loan);
        }
    }
    uasort($brands, fn($a, $b) => [$b['total'], $a['label']] <=> [$a['total'], $b['label']]);   // ยี่ห้อที่มีมากก่อน
    uasort($models, fn($a, $b) => [$b['fy'], $b['total']] <=> [$a['fy'], $a['total']]);   // รุ่นใหม่ก่อน
    $out = array_merge(array_values($types), array_values($brands));
    $brandIdx = [];                                          // key ยี่ห้อ → index ใน $out
    foreach (array_keys($brands) as $n => $bk) {
        $brandIdx[$bk] = count($types) + $n;
    }
    foreach ($models as $m) {
        $m['parent'] = $m['brand_key'] !== null ? ($brandIdx[$m['brand_key']] ?? null) : null;   // เฉพาะแท็บเล็ต (PHP 8.5: ห้ามใช้ null เป็น key)
        $out[] = $m;
    }
    foreach ($out as &$g) {
        arsort($g['imgs']);                                  // รูปตัวแทน = รูปที่ใช้มากที่สุด
        $g['image'] = array_key_first($g['imgs']);
        uasort($g['models'], fn($a, $b) => [$b['fy'], $b['total']] <=> [$a['fy'], $a['total']]);
        // ผู้ยืม: เกินกำหนด/ใกล้ครบกำหนดก่อน (ผู้ถือครองไม่มีกำหนดคืน → ท้ายสุด เรียงตามชื่อ)
        usort($g['loans'], fn($a, $b) => [$a['due'] === '', $a['due'], $a['name']] <=> [$b['due'] === '', $b['due'], $b['name']]);
    }
    unset($g);
    return $out;
}

/** ชื่อรุ่นสำหรับสรุป "ยี่ห้อ รุ่น" (ว่าง = "(ไม่ระบุรุ่น)") — ใช้ตัวกรอง model ในหน้าครุภัณฑ์ด้วย */
function eq_model_name(array $r): string
{
    return trim(trim((string)$r['brand']) . ' ' . trim((string)$r['model'])) ?: '(ไม่ระบุรุ่น)';
}

/** หา/สร้างประเภทครุภัณฑ์ตามชื่อ */
function equipment_type_id(PDO $pdo, string $name): ?int
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT id FROM inv_equipment_types WHERE name = ?');
    $st->execute([$name]);
    if ($id = $st->fetchColumn()) {
        return (int)$id;
    }
    $pdo->prepare('INSERT INTO inv_equipment_types (name, sort_order) SELECT ?, COALESCE(MAX(sort_order), 0) + 1 FROM inv_equipment_types')->execute([$name]);
    return (int)$pdo->lastInsertId();
}

/** ใบยืมนี้ผู้ใช้ปัจจุบันดูได้หรือไม่ (ผู้ดูแล = ทุกใบ, เจ้าหน้าที่ = ที่ตนเป็นผู้ยืม/ผู้บันทึก) */
function can_view_loan(array $loan): bool
{
    $me = current_user();
    return user_can(INV_MODULE, 'admin') || (int)$loan['borrower_id'] === $me['id'] || (int)$loan['created_by'] === $me['id'];
}

/**
 * บันทึกไฟล์ใบยืมที่อัปโหลด (PDF/JPG/PNG/WebP ไม่เกิน 10 MB) คืน [path สัมพัทธ์จาก uploads/, ชื่อไฟล์เดิม]
 * โยน RuntimeException ถ้าไฟล์ไม่ถูกต้อง; คืน null ถ้าไม่ได้เลือกไฟล์
 */
function save_loan_file(array $file): ?array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('อัปโหลดไฟล์ใบยืมไม่สำเร็จ (รหัส ' . $file['error'] . ')');
    }
    if ($file['size'] > LOAN_FILE_MAX) {
        throw new RuntimeException('ไฟล์ใบยืมใหญ่เกิน ' . (LOAN_FILE_MAX / 1048576) . ' MB');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(LOAN_FILE_TYPES[$mime])) {
        throw new RuntimeException('ไฟล์ใบยืมต้องเป็น PDF หรือรูปภาพ (JPG, PNG, WebP)');
    }
    $dir = UPLOAD_DIR . '/' . LOAN_FILE_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('ไม่สามารถสร้างโฟลเดอร์ uploads/' . LOAN_FILE_DIR);
    }
    if (!is_file($dir . '/.htaccess')) {           // ห้ามเปิดไฟล์ตรงจาก URL (ต้องผ่านการตรวจสิทธิ์)
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
    }
    $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . LOAN_FILE_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('บันทึกไฟล์ไม่สำเร็จ ตรวจสอบสิทธิ์การเขียนโฟลเดอร์ uploads');
    }
    $orig = mb_substr(preg_replace('/[\x00-\x1f\/\\\\]/u', '_', basename((string)$file['name'])), 0, 200);
    return [LOAN_FILE_DIR . '/' . $name, $orig ?: $name];
}

/** ผู้ใช้จากชื่อ-นามสกุล (ไม่ใส่คำนำหน้าได้) หรือชื่อผู้ใช้ → [user row|null, error] — ใช้ในการนำเข้าการยืม / ผู้ถือครองครุภัณฑ์ */
function inv_find_user(string $v, string $role = 'ผู้ยืม'): array
{
    static $byName = null, $byUser = null;
    if ($byName === null) {
        $byName = $byUser = [];
        foreach (db()->query('SELECT id, username, full_name, position, phone FROM core_users WHERE is_active = 1') as $u) {
            $n = preg_replace('/\s+/u', '', $u['full_name']);
            $byName[$n][] = $u;
            $byName[preg_replace('/^(นางสาว|นาง|นาย|ว่าที่ร้อยตรี|ดร\.)/u', '', $n)][] = $u;
            if ($u['username']) {
                $byUser[mb_strtolower($u['username'])] = $u;
            }
        }
    }
    $k = preg_replace('/\s+/u', '', $v);
    if (isset($byUser[mb_strtolower(trim($v))])) {
        return [$byUser[mb_strtolower(trim($v))], null];
    }
    $list = $byName[$k] ?? $byName[preg_replace('/^(นางสาว|นาง|นาย|ว่าที่ร้อยตรี|ดร\.)/u', '', $k)] ?? [];   // ใส่คำนำหน้ามาแต่ในระบบไม่มี
    $uniq = array_unique(array_column($list, 'id'));
    if (count($uniq) === 1) {
        return [$list[0], null];
    }
    return [null, $list ? 'ชื่อ' . $role . ' "' . $v . '" มีหลายบัญชี — ใช้ชื่อผู้ใช้แทน' : 'ไม่พบ' . $role . ' "' . $v . '" ในรายชื่อผู้ใช้'];
}

/* ---------- รูปครุภัณฑ์ใช้ร่วมกันตามยี่ห้อ + รุ่น ---------- */

/** id ครุภัณฑ์อื่นที่ยี่ห้อ + รุ่นเดียวกัน (ไม่สนตัวพิมพ์/ช่องว่างหัวท้าย) — ไม่ระบุทั้งยี่ห้อและรุ่น = ไม่มี */
function eq_same_model_ids(?string $brand, ?string $model, int $exceptId = 0): array
{
    $b = mb_strtolower(trim((string)$brand));
    $m = mb_strtolower(trim((string)$model));
    if ($b === '' && $m === '') {
        return [];
    }
    $st = db()->prepare("SELECT id FROM inv_equipment WHERE LOWER(TRIM(COALESCE(brand, ''))) = ? AND LOWER(TRIM(COALESCE(model, ''))) = ? AND id <> ?");
    $st->execute([$b, $m, $exceptId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** ลบไฟล์รูปเมื่อไม่มีครุภัณฑ์ใดใช้แล้ว (รูปอาจใช้ร่วมกันหลายรายการ) */
function eq_delete_image_if_unused(?string $path): void
{
    if (!$path) {
        return;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM inv_equipment WHERE image_path = ?');
    $st->execute([$path]);
    if (!(int)$st->fetchColumn()) {
        delete_upload($path);
    }
}

/**
 * รูปย่อครุภัณฑ์ (คลิกดูรูปใหญ่ — assets/js/eq-photo.js) · ไม่มีรูป → ไอคอนตามประเภท
 *   $size: px (สี่เหลี่ยมจัตุรัส) · $caption: ข้อความใต้รูปใหญ่
 */
function eq_thumb(?string $path, int $size = 40, ?string $typeName = null, string $caption = '', string $class = ''): string
{
    $st = 'width:' . $size . 'px;height:' . $size . 'px';
    if (!$path) {
        return '<span class="eq-thumb eq-thumb-empty ' . h($class) . '" style="' . $st . ';font-size:' . round($size * .5) . 'px" aria-hidden="true"><i class="bi ' . eq_type_icon($typeName) . '"></i></span>';
    }
    $url = upload_url($path);
    return '<button type="button" class="eq-thumb ' . h($class) . '" style="' . $st . '" data-photo="' . h($url) . '" data-caption="' . h($caption) . '" title="ดูรูปใหญ่">'
        . '<img src="' . h($url) . '" alt="' . h($caption) . '" loading="lazy"></button>';
}

/** ชื่อต้น (ตัดคำนำหน้าและนามสกุล) เช่น "นางปิ่นอนงค์ นาพิลา" → "ปิ่นอนงค์" */
function person_first_name(string $full): string
{
    $n = trim(preg_replace('/^(นางสาว|นาง|นาย|น\.ส\.|ว่าที่\s*ร(้อย)?\.?\s*ต(รี)?\.?(หญิง)?|ดร\.|Mr\.|Mrs\.|Ms\.|Miss)\s*/u', '', trim($full)));
    return preg_split('/\s+/u', $n)[0] ?: $full;
}


/**
 * ชื่อบุคคลแบบลิงก์ → หน้าสรุปครุภัณฑ์รายบุคคล (equipment_person: ถือครอง + ยืมอยู่)
 *   ลิงก์ได้เฉพาะผู้ดูแล หรือชื่อของตนเอง · ไม่มีรหัสผู้ใช้ = ข้อความธรรมดา · $text = ข้อความที่แสดง (ค่าเริ่มต้น = ชื่อ)
 */
function inv_person_link($uid, ?string $name, string $class = '', ?string $text = null): string
{
    $uid = (int)$uid;
    $label = h($text ?? (string)$name);
    $me = current_user();
    if (!$uid || !($me && ((int)$me['id'] === $uid || user_can(INV_MODULE, 'admin')))) {
        return $label;
    }
    return '<a href="equipment_person?u=' . $uid . '" class="person-link ' . h($class) . '" title="ดูครุภัณฑ์ที่ถือครอง/ยืมของ ' . h((string)$name) . '">' . $label . '</a>';
}

/**
 * อุปกรณ์เสริมที่แนะนำในใบยืม (เลือกหลังเลือกครุภัณฑ์) — ตามรายการที่ยืมคู่กันจริงในใบยืมที่ผ่านมา
 *   [['type' => regex ประเภท, 'model' => regex รุ่น|null, 'name', 'brand' => ยี่ห้อคงที่|null (null = ยี่ห้อของเครื่อง)]]
 */
function loan_accessory_catalog(): array
{
    $tab = '/แท็บเล็ต|tablet/iu';
    $nb = '/โน้ตบุ๊ค|โน๊ตบุ๊ค|notebook|laptop/iu';
    $any = '/.*/u';
    return [
        ['type' => $tab, 'model' => null, 'name' => 'ปลั๊กเสียบชาร์จ', 'brand' => null],
        ['type' => $tab, 'model' => null, 'name' => 'สายชาร์จ USB', 'brand' => null],
        ['type' => $tab, 'model' => null, 'name' => 'Case/กระเป๋าใส่อุปกรณ์', 'brand' => null],
        ['type' => $tab, 'model' => null, 'name' => 'วัสดุห่อหุ้ม (Cover Case)', 'brand' => null],
        ['type' => $tab, 'model' => '/tab4|tb-8504/iu', 'name' => 'Power Bank', 'brand' => 'Lenovo PA10400'],
        ['type' => $tab, 'model' => '/tab4|tb-8504/iu', 'name' => 'ปลั๊กเสียบชาร์จ Power Bank', 'brand' => 'Lenovo PA10400'],
        ['type' => $tab, 'model' => '/tab\s*s9|sm-x71/iu', 'name' => 'S-Pen', 'brand' => null],
        ['type' => $tab, 'model' => null, 'name' => 'ซิมการ์ด', 'brand' => ''],
        ['type' => $tab, 'model' => null, 'name' => 'คู่มือการใช้งาน', 'brand' => null],
        ['type' => $nb, 'model' => null, 'name' => 'Adapter พร้อมสายไฟ AC', 'brand' => null],
        ['type' => $nb, 'model' => null, 'name' => 'Mouse / แผ่นรองเมาส์', 'brand' => null],
        ['type' => $nb, 'model' => null, 'name' => 'กระเป๋าใส่ Notebook', 'brand' => null],
        ['type' => $nb, 'model' => null, 'name' => 'ชุดโปรแกรมระบบปฏิบัติการ', 'brand' => 'Microsoft (Windows 11 Pro)'],
        ['type' => $nb, 'model' => null, 'name' => 'ชุดโปรแกรมสำนักงาน', 'brand' => 'Thai WPS (WPS Office for Business)'],
        ['type' => $nb, 'model' => null, 'name' => 'คู่มือการใช้งาน', 'brand' => null],
        ['type' => $any, 'model' => null, 'name' => 'ปลั๊กเสียบชาร์จ', 'brand' => null],
        ['type' => $any, 'model' => null, 'name' => 'คู่มือการใช้งาน', 'brand' => null],
    ];
}

/**
 * อุปกรณ์เสริมแนะนำของครุภัณฑ์ 1 ชิ้น (ตามประเภท/รุ่น จาก loan_accessory_catalog) — คืน [['name', 'brand']] ไม่ซ้ำชื่อ
 */
function loan_accessory_suggest(string $type, string $brand, string $model): array
{
    $key = fn(string $s) => mb_strtolower(preg_replace('/[\s\/\-()]+/u', '', $s));
    $out = [];
    $isSpecific = false;
    foreach (loan_accessory_catalog() as $c) {
        if ($c['type'] === '/.*/u' && $isSpecific) {
            break;                                           // รายการทั่วไป ใช้เฉพาะประเภทที่ไม่มีรายการเฉพาะ
        }
        if (!preg_match($c['type'], $type) || ($c['model'] && !preg_match($c['model'], $brand . ' ' . $model))) {
            continue;
        }
        $isSpecific = $isSpecific || $c['type'] !== '/.*/u';
        $out[$key($c['name'])] ??= ['name' => $c['name'], 'brand' => $c['brand'] ?? $brand];
    }
    return array_values($out);
}

/**
 * รอบการยืม (ไตรมาสตามปีงบประมาณ) ที่มีวันที่ $date
 *   รอบ 1 ต.ค.–ธ.ค. · รอบ 2 ม.ค.–มี.ค. · รอบ 3 เม.ย.–มิ.ย. · รอบ 4 ก.ค.–ก.ย.
 *   คืน ['no' => 1-4, 'fy' => ปีงบ พ.ศ., 'start' => Y-m-d, 'end' => Y-m-d, 'label']
 */
function loan_round(string $date): array
{
    $ts = strtotime($date) ?: time();
    $y = (int)date('Y', $ts);
    $m = (int)date('n', $ts);
    $sm = intdiv($m - 1, 3) * 3 + 1;                       // เดือนแรกของไตรมาส (1, 4, 7, 10)
    $no = [1 => 2, 4 => 3, 7 => 4, 10 => 1][$sm];
    $fy = ($sm === 10 ? $y + 1 : $y) + 543;
    $start = sprintf('%04d-%02d-01', $y, $sm);
    $end = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $y, $sm + 2)));
    $mn = ['', 'ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
    return ['no' => $no, 'fy' => $fy, 'start' => $start, 'end' => $end,
            'label' => 'รอบที่ ' . $no . ' ปีงบ ' . $fy . ' (' . $mn[$sm] . '–' . $mn[$sm + 2] . ' ' . ($y + 543) . ')'];
}

/** รอบถัดไปของใบยืม: รอบที่มีวันถัดจากวันครบกำหนดคืน (ถ้าผ่านมาแล้ว = รอบปัจจุบัน) + อีก 3 รอบ ให้เลือก */
function loan_next_rounds(string $dueDate, int $n = 4): array
{
    $from = max(date('Y-m-d', strtotime($dueDate . ' +1 day')), date('Y-m-d'));
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $r = loan_round($from);
        $out[] = $r;
        $from = date('Y-m-d', strtotime($r['end'] . ' +1 day'));
    }
    return $out;
}

/** ผู้ยืมจัดการใบยืมของตนเองได้ (บันทึกวันที่ส่งคืน / ขอยืมรอบถัดไป / ใส่เลขที่ e-office) — ผู้ดูแลทำได้ทุกใบ */
function can_manage_loan(array $loan): bool
{
    $me = current_user();
    return user_can(INV_MODULE, 'admin') || ($me && (int)$loan['borrower_id'] === (int)$me['id']);
}
