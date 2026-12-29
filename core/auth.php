<?php
/**
 * การยืนยันตัวตน (login เดียวทุกระบบ) และสิทธิ์รายระบบ
 *
 * session เก็บเฉพาะ uid — ข้อมูลผู้ใช้และสิทธิ์โหลดจากฐานข้อมูลทุก request
 * ดังนั้นการปิดบัญชี/เปลี่ยนสิทธิ์มีผลทันทีโดยไม่ต้องให้ผู้ใช้ออกจากระบบ
 */

function start_session(): void
{
    if (session_status() !== PHP_SESSION_NONE || PHP_SAPI === 'cli') {
        return;
    }
    ini_set('session.use_strict_mode', '1');       // ไม่รับ session id ที่ server ไม่ได้สร้าง (กัน session fixation)
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('NSOKKSESS');
    session_set_cookie_params([
        'path'     => BASE_URL,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    // เก็บ session ในโฟลเดอร์ของระบบเอง (storage/sessions — เปิดจากเว็บไม่ได้) ไม่ขึ้นกับ session.save_path ใน php.ini
    // ซึ่งมักชี้ไปในโฟลเดอร์ PHP (เช่น C:\php-8.5.12\...) แล้วพังเมื่ออัปเดต PHP เป็นโฟลเดอร์ใหม่ → ล็อกอินไม่ได้
    // ต้องให้ผู้ใช้ของเว็บเซิร์ฟเวอร์ (IIS: IIS_IUSRS) เขียนโฟลเดอร์ storage ได้ · ถ้าเขียนไม่ได้ ใช้ค่าใน php.ini เหมือนเดิม
    $iniPath = session_save_path();
    $dir = APP_ROOT . '/storage/sessions';
    if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
        session_save_path($dir);
        ini_set('session.gc_maxlifetime', (string)max(1440, SESSION_IDLE_MINUTES * 60));
        ini_set('session.gc_probability', '1');      // ลบไฟล์ session ที่หมดอายุ (ประมาณ 1 ใน 100 request)
        ini_set('session.gc_divisor', '100');
    }
    if (session_save_path() === $iniPath) {
        session_start();
    } elseif (!@session_start()) {
        error_log('[nsokhkaen] ใช้โฟลเดอร์ session ' . $dir . ' ไม่ได้ — กลับไปใช้ session.save_path ใน php.ini');
        session_save_path($iniPath);
        session_start();
    }
    // ไม่มีการใช้งานเกิน SESSION_IDLE_MINUTES → ออกจากระบบอัตโนมัติ
    $now = time();
    if (!empty($_SESSION['uid']) && SESSION_IDLE_MINUTES > 0 && isset($_SESSION['last_activity'])
        && $now - (int)$_SESSION['last_activity'] > SESSION_IDLE_MINUTES * 60) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['session_expired'] = true;
    }
    $_SESSION['last_activity'] = $now;
}

/** ผู้ใช้ที่ login อยู่ (พร้อมสิทธิ์รายระบบ) หรือ null */
function current_user(bool $reload = false): ?array
{
    static $user = false;
    if ($reload) {
        $user = false;
    }
    if ($user !== false) {
        return $user;
    }
    $user = null;
    $uid = $_SESSION['uid'] ?? null;
    if (!$uid) {
        return null;
    }
    $st = db()->prepare('SELECT u.id, u.username, u.full_name, u.position, u.email, u.phone, u.nickname, u.photo, u.is_superadmin, u.is_active,
                                u.work_group_id, g.name AS work_group, u.notif_seen_at,
                                (u.pin_hash IS NOT NULL) AS has_pin, (u.password_hash IS NOT NULL) AS has_password
                         FROM core_users u LEFT JOIN core_work_groups g ON g.id = u.work_group_id WHERE u.id = ?');
    $st->execute([$uid]);
    $row = $st->fetch();
    if (!$row || !$row['is_active']) {
        logout_user();            // บัญชีถูกปิด/ลบระหว่างใช้งาน
        return null;
    }
    $st = db()->prepare('SELECT module_key, role FROM core_user_roles WHERE user_id = ?');
    $st->execute([$uid]);
    $row['roles'] = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $row['id'] = (int)$row['id'];
    $row['is_superadmin'] = (bool)$row['is_superadmin'];
    $row['has_pin'] = (bool)$row['has_pin'];
    $row['has_password'] = (bool)$row['has_password'];
    $row['via_pin'] = !empty($_SESSION['via_pin']);
    return $user = $row;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function is_superadmin(): bool
{
    return (bool)(current_user()['is_superadmin'] ?? false);
}

/** ผู้เยี่ยมชม (ไม่ได้ login) — ใช้แทน $user ในหน้าที่เปิดให้ดูได้โดยไม่ต้อง login */
function guest_user(): array
{
    return ['id' => 0, 'username' => null, 'full_name' => 'ผู้เยี่ยมชม', 'position' => null, 'photo' => null,
            'is_guest' => true, 'is_superadmin' => false, 'roles' => [], 'via_pin' => false];
}

/** role ของผู้ใช้ในระบบ $module (superadmin = role สูงสุดของทุกระบบ) หรือ null ถ้าไม่มีสิทธิ์ — ไม่ได้ login = guest_role ของระบบ */
function module_role(string $module, ?array $user = null): ?string
{
    $user ??= current_user();
    if (!module_def($module)) {
        return null;
    }
    if (!$user || !empty($user['is_guest'])) {
        $guest = module_def($module)['guest_role'];
        return $guest !== null && role_level($module, $guest) > 0 ? $guest : null;
    }
    if ($user['is_superadmin'] && module_def($module)['superadmin_access']) {
        return top_role($module);
    }
    $role = $user['roles'][$module] ?? null;
    if (role_level($module, $role) > 0) {
        return $role;
    }
    $default = module_def($module)['default_role'];       // ระบบที่ทุกคนใช้ได้ (เช่น ปฏิทินการปฏิบัติงาน)
    return $default !== null && role_level($module, $default) > 0 ? $default : null;
}

/** มีสิทธิ์ในระบบ $module ตั้งแต่ระดับ $minRole ขึ้นไปหรือไม่ ($minRole ว่าง = มีสิทธิ์ใดก็ได้) */
function user_can(string $module, string $minRole = '', ?array $user = null): bool
{
    $role = module_role($module, $user);
    if ($role === null) {
        return false;
    }
    return $minRole === '' || role_level($module, $role) >= role_level($module, $minRole);
}

/** ระบบที่ผู้ใช้เข้าได้ เรียงตามลำดับที่ผู้ใช้จัดเอง (ถ้ามี) */
function accessible_modules(?array $user = null): array
{
    $user ??= current_user();
    $mods = array_filter(modules(), fn($m) => module_role($m['key'], $user) !== null);
    $order = $user ? (json_decode((string)user_pref('module_order', null, $user['id']), true) ?: []) : [];
    if ($order) {
        $pos = array_flip(array_values(array_filter($order, 'is_string')));
        $i = 0;
        $base = array_map(function () use (&$i) { return $i++; }, $mods);   // ลำดับเดิม
        uksort($mods, fn($a, $b) => [$pos[$a] ?? PHP_INT_MAX, $base[$a]] <=> [$pos[$b] ?? PHP_INT_MAX, $base[$b]]);
    }
    return $mods;
}

/** ค่าที่ผู้ใช้ตั้งเอง (core_user_prefs) */
function user_pref(string $key, $default = null, ?int $userId = null)
{
    static $cache = [];
    $userId ??= current_user()['id'] ?? 0;
    if (!$userId) {
        return $default;
    }
    if (!isset($cache[$userId])) {
        try {
            $st = db()->prepare('SELECT pref_key, pref_value FROM core_user_prefs WHERE user_id = ?');
            $st->execute([$userId]);
            $cache[$userId] = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            $cache[$userId] = [];          // ยังไม่ได้สร้างตาราง (ยังไม่รัน migration)
        }
    }
    return $cache[$userId][$key] ?? $default;
}

function save_user_pref(int $userId, string $key, string $value): void
{
    db()->prepare('INSERT INTO core_user_prefs (user_id, pref_key, pref_value) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE pref_value = VALUES(pref_value)')->execute([$userId, $key, $value]);
}

function login_user(int $userId, bool $viaPin = false): void
{
    session_regenerate_id(true);
    $redirect = $_SESSION['redirect_after_login'] ?? null;
    $_SESSION = ['uid' => $userId, 'via_pin' => $viaPin, 'redirect_after_login' => $redirect];   // แจ้งเตือน: แสดงตัวเลขที่กระดิ่ง ผู้ใช้คลิกดูเอง
    db()->prepare('UPDATE core_users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
    current_user(true);
    audit_log($viaPin ? 'login_pin' : 'login', '', 'core', $userId);
}

function logout_user(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/** จำหน้าที่ผู้ใช้ตั้งใจจะเข้า เพื่อพากลับหลัง login */
function remember_target(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_SERVER['REQUEST_URI'])) {
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
    }
}

/** ดูหน้าเป้าหมายหลัง login โดยไม่ลบออก */
function peek_login_target(string $fallback): string
{
    $t = $_SESSION['redirect_after_login'] ?? '';
    return (is_string($t) && str_starts_with($t, BASE_URL) && !str_starts_with($t, '//')) ? $t : $fallback;
}

/** หน้าที่ควรไปหลัง login สำเร็จ (เฉพาะ URL ภายในระบบ) แล้วล้างค่า */
function take_login_target(string $fallback): string
{
    $t = peek_login_target($fallback);
    unset($_SESSION['redirect_after_login']);
    return $t;
}

/** ต้อง login ก่อน — $loginPage: 'login.php' (รหัสผ่าน) หรือ 'pin.php' (PIN) */
function require_login(string $loginPage = 'login.php'): array
{
    $u = current_user();
    if (!$u) {
        remember_target();
        redirect(url($loginPage));
    }
    return $u;
}

/** ต้องมีสิทธิ์ในระบบ $module ตั้งแต่ระดับ $minRole */
function require_module(string $module, string $minRole = '', string $loginPage = 'login.php'): array
{
    $u = require_login($loginPage);
    if (!user_can($module, $minRole, $u)) {
        forbidden($module, $minRole);
    }
    return $u;
}

/**
 * หน้าที่ผู้เยี่ยมชมดูได้ (ระบบที่กำหนด guest_role): login แล้ว = ตรวจสิทธิ์ตามปกติ
 * ไม่ได้ login = คืน guest_user() ถ้า guest_role ถึง $minRole ไม่เช่นนั้นไปหน้า login
 */
function require_module_or_guest(string $module, string $minRole = ''): array
{
    if (current_user()) {
        return require_module($module, $minRole);
    }
    if (!user_can($module, $minRole, guest_user())) {
        return require_module($module, $minRole);            // → หน้า login
    }
    return guest_user();
}

/** สำหรับ API (JSON): ต้อง login + มีสิทธิ์ และตรวจ CSRF เมื่อเป็น POST */
function require_module_api(string $module, string $minRole = ''): array
{
    $u = current_user();
    if (!$u) {
        json_out(['success' => false, 'message' => 'กรุณาเข้าสู่ระบบก่อนใช้งาน'], 401);
    }
    if (!user_can($module, $minRole, $u)) {
        json_out(['success' => false, 'message' => 'คุณไม่มีสิทธิ์ทำรายการนี้'], 403);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !csrf_valid()) {
        json_out(['success' => false, 'message' => 'คำขอไม่ถูกต้อง (CSRF) กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง'], 400);
    }
    return $u;
}

function require_superadmin(): array
{
    $u = require_login();
    if (!$u['is_superadmin']) {
        forbidden(null, '');
    }
    return $u;
}

function forbidden(?string $module, string $minRole): void   // ไม่คืนค่า (จบการทำงานเสมอ) — ใช้ void เพื่อรองรับ PHP 8.0
{
    http_response_code(403);
    $pageTitle = 'ไม่มีสิทธิ์เข้าถึง';
    $module = null;
    require APP_ROOT . '/core/layout/header.php';
    echo '<div class="card" style="max-width:640px"><div class="card-body text-center py-5">'
        . '<i class="bi bi-shield-lock display-4 text-danger"></i>'
        . '<h2 class="h5 mt-3">คุณไม่มีสิทธิ์เข้าถึงหน้านี้</h2>'
        . '<p class="text-muted mb-4">หากต้องการใช้งาน กรุณาติดต่อผู้ดูแลระบบเพื่อขอสิทธิ์</p>'
        . '<a href="' . h(url('')) . '" class="btn btn-primary">กลับหน้าหลัก</a></div></div>';
    require APP_ROOT . '/core/layout/footer.php';
    exit;
}

/**
 * หาผู้ใช้ที่ใช้งานอยู่จาก PIN (PIN เก็บแบบ hash แยก salt จึงต้องตรวจทีละคน)
 * ใช้ทั้งตอน login ด้วย PIN และตรวจ PIN ซ้ำตอนตั้ง/เปลี่ยน PIN
 */
function find_user_by_pin(string $pin, ?int $excludeId = null): ?array
{
    $sql = 'SELECT * FROM core_users WHERE is_active = 1 AND pin_hash IS NOT NULL';
    $params = [];
    if ($excludeId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeId;
    }
    $st = db()->prepare($sql);
    $st->execute($params);
    foreach ($st->fetchAll() as $u) {
        if (password_verify($pin, $u['pin_hash'])) {
            return $u;
        }
    }
    return null;
}

/** หน่วงเวลาเมื่อกรอกรหัสผ่าน/PIN ผิดหลายครั้งในเซสชันเดียว ลดการเดารหัส */
/**
 * ป้องกันการเดารหัสผ่าน/PIN (brute force) — นับจากบันทึกการใช้งาน จึงลบ cookie แล้วลองใหม่ไม่ได้
 * - IP เดียวกันผิด ≥ LOGIN_LOCK_FAILS ครั้งใน LOGIN_LOCK_MINUTES นาที → ระงับการเข้าสู่ระบบจาก IP นั้นชั่วคราว
 * - ชื่อผู้ใช้เดียวกันผิด ≥ LOGIN_LOCK_FAILS ครั้ง (จากหลาย IP) → ระงับชื่อผู้ใช้นั้นชั่วคราว
 * - ผิดตั้งแต่ 5 ครั้งใน session → หน่วงเวลาตอบกลับเพิ่มขึ้นเรื่อย ๆ (สูงสุด 10 วินาที)
 * คืนข้อความแจ้ง ถ้าถูกระงับ (ไม่ต้องตรวจรหัสผ่าน) หรือ null
 */
const LOGIN_LOCK_FAILS = 10;
const LOGIN_LOCK_MINUTES = 15;

function throttle_failed_logins(?string $username = null): ?string
{
    $fails = $_SESSION['login_fails'] ?? 0;
    if ($fails >= 5) {
        sleep(min(10, $fails - 4));
    }
    try {
        $since = date('Y-m-d H:i:s', time() - LOGIN_LOCK_MINUTES * 60);
        $st = db()->prepare("SELECT COUNT(*) FROM core_audit_log WHERE action IN ('login_failed', 'login_pin_failed') AND ip = ? AND created_at >= ?");
        $st->execute([client_ip(), max($since, login_unlocked_at('ip', client_ip()))]);
        $byIp = (int)$st->fetchColumn();
        $byUser = 0;
        if ($username !== null && $username !== '') {
            $st = db()->prepare("SELECT COUNT(*) FROM core_audit_log WHERE action = 'login_failed' AND detail = ? AND created_at >= ?");
            $st->execute(['username: ' . $username, max($since, login_unlocked_at('username', $username))]);
            $byUser = (int)$st->fetchColumn();
        }
    } catch (Throwable $e) {
        return null;
    }
    if ($byIp >= LOGIN_LOCK_FAILS || $byUser >= LOGIN_LOCK_FAILS) {
        audit_log('login_locked', ($username ? 'username: ' . $username . ' · ' : '') . 'ip: ' . client_ip(), 'core', null);
        return 'เข้าสู่ระบบผิดหลายครั้งเกินไป ระบบระงับการเข้าสู่ระบบชั่วคราว กรุณารอ ' . LOGIN_LOCK_MINUTES . ' นาทีแล้วลองใหม่';
    }
    return null;
}

/**
 * เวลาที่ผู้ดูแลระบบกลางปลดล็อคล่าสุด (บันทึกการใช้งาน action 'login_unlock' detail "ip: …" / "username: …" / "all")
 * นับการกรอกผิดเฉพาะหลังเวลานี้ — ไม่ลบประวัติการเข้าสู่ระบบไม่สำเร็จ
 */
function login_unlocked_at(string $kind, string $key): string
{
    try {
        $st = db()->prepare("SELECT MAX(created_at) FROM core_audit_log WHERE action = 'login_unlock' AND detail IN (?, 'all')");
        $st->execute([$kind . ': ' . $key]);
        return (string)($st->fetchColumn() ?: '0000-00-00 00:00:00');
    } catch (Throwable $e) {
        return '0000-00-00 00:00:00';
    }
}

/**
 * รายการที่ถูกระงับการเข้าสู่ระบบอยู่ตอนนี้ (ผิด ≥ LOGIN_LOCK_FAILS ครั้งใน LOGIN_LOCK_MINUTES นาที หลังการปลดล็อคล่าสุด)
 * คืน [['kind' => 'ip'|'username', 'key' => …, 'fails' => n, 'last' => datetime, 'until' => datetime, 'user' => ชื่อ-สกุล|null], ...]
 */
function login_locks(): array
{
    $since = date('Y-m-d H:i:s', time() - LOGIN_LOCK_MINUTES * 60);
    $out = [];
    try {
        $rows = db()->prepare("SELECT action, detail, ip, created_at FROM core_audit_log
            WHERE action IN ('login_failed', 'login_pin_failed') AND created_at >= ? ORDER BY created_at");
        $rows->execute([$since]);
        $rows = $rows->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    $groups = [];
    foreach ($rows as $r) {
        $groups['ip|' . $r['ip']][] = $r['created_at'];
        if ($r['action'] === 'login_failed' && str_starts_with((string)$r['detail'], 'username: ')) {
            $groups['username|' . substr($r['detail'], 10)][] = $r['created_at'];
        }
    }
    foreach ($groups as $g => $times) {
        [$kind, $key] = explode('|', $g, 2);
        $unlock = login_unlocked_at($kind, $key);
        $times = array_values(array_filter($times, fn($t) => $t >= $unlock));
        if (count($times) >= LOGIN_LOCK_FAILS) {
            $last = end($times);
            $user = null;
            if ($kind === 'username') {
                $st = db()->prepare('SELECT full_name FROM core_users WHERE username = ?');
                $st->execute([$key]);
                $user = $st->fetchColumn() ?: null;
            }
            // ระงับจนกว่าการกรอกผิดครั้งที่ (n - LOGIN_LOCK_FAILS + 1) จะเก่ากว่า LOGIN_LOCK_MINUTES นาที
            $until = date('Y-m-d H:i:s', strtotime($times[count($times) - LOGIN_LOCK_FAILS]) + LOGIN_LOCK_MINUTES * 60);
            $out[] = ['kind' => $kind, 'key' => $key, 'fails' => count($times), 'last' => $last, 'until' => $until, 'user' => $user];
        }
    }
    return $out;
}

/** ปลดล็อคการเข้าสู่ระบบ (ผู้ดูแลระบบกลาง): $kind 'ip' / 'username' / 'all' */
function login_unlock(string $kind, string $key = ''): void
{
    audit_log('login_unlock', $kind === 'all' ? 'all' : $kind . ': ' . $key, 'core');
}
