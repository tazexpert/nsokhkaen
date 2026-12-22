<?php
/**
 * แจ้งเตือนผ่าน Telegram (วิธีตั้งค่าดู docs/TELEGRAM.md)
 *
 *   - ผู้ดูแลระบบตั้งค่า Bot token ที่ admin/telegram (หรือ define TELEGRAM_BOT_TOKEN ใน config.local.php)
 *   - ผู้ใช้เชื่อมต่อบัญชีที่หน้า "บัญชีผู้ใช้" → ได้ลิงก์ t.me/<bot>?start=<รหัส> → กด Start ใน Telegram
 *   - tools/telegram_cron.php (Task Scheduler ทุก 1–5 นาที) เรียก tg_run():
 *       1) tg_poll_updates()  อ่านข้อความที่ส่งถึง bot (รับรหัสเชื่อมต่อ /start, ยกเลิก /stop)
 *       2) tg_dispatch()      ส่งการแจ้งเตือนใหม่ของระบบที่เลือก (ค่าเริ่มต้น: ปฏิทินการปฏิบัติงาน)
 *          ใช้รายการเดียวกับกระดิ่งแจ้งเตือน (modules/<key>/notifications.php) — ไม่ต้องแก้ระบบงาน
 *          กันส่งซ้ำด้วย core_telegram_sent · ไม่ส่งช่วงเวลาเงียบ (ค่าเริ่มต้น 21:00–07:00) แล้วส่งต่อเมื่อพ้นช่วง
 *   ไม่ใช้ webhook — เซิร์ฟเวอร์ในสำนักงานไม่ต้องเปิดรับจากอินเทอร์เน็ต ขอแค่ออกไปหา api.telegram.org ได้
 *
 *   ค่าเพิ่มเติมใน config.local.php (ถ้าจำเป็น):
 *     define('TELEGRAM_PROXY', 'http://proxy.example:8080');   // ออกอินเทอร์เน็ตผ่าน proxy
 *     define('TELEGRAM_CAINFO', 'C:\\php\\extras\\ssl\\cacert.pem');   // แก้ "SSL certificate problem" — ต้องเป็นไฟล์ที่มีอยู่จริง
 *   บน Windows (PHP 8.2+) ระบบใช้ใบรับรองของ Windows ให้อัตโนมัติ (CURLSSLOPT_NATIVE_CA) จึงมักไม่ต้องตั้ง TELEGRAM_CAINFO
 *     define('TELEGRAM_API_BASE', 'http://127.0.0.1:8081');   // ใช้ Bot API server ของตนเอง/ทดสอบ (ค่าเริ่มต้น api.telegram.org)
 */

const TG_MAX_AGE_HOURS = 48;        // ส่งเฉพาะรายการที่เกิดไม่เกิน 48 ชั่วโมง (กันส่งเรื่องเก่าย้อนหลัง)
const TG_MAX_PER_USER = 10;         // ส่งไม่เกินกี่ข้อความต่อคนต่อรอบ (ที่เหลือส่งรอบถัดไป)
const TG_CODE_MINUTES = 30;         // อายุรหัสเชื่อมต่อ

/** ค่าตั้งค่าแบบอ่านจากฐานข้อมูลทุกครั้ง (setting() จำค่าไว้ทั้ง request) */
function tg_setting(string $key, string $default = ''): string
{
    try {
        $st = db()->prepare('SELECT `value` FROM core_settings WHERE `key` = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (Throwable $e) {
        return $default;
    }
}

function tg_token(): string
{
    if (defined('TELEGRAM_BOT_TOKEN') && TELEGRAM_BOT_TOKEN) {
        return (string)TELEGRAM_BOT_TOKEN;
    }
    return trim(tg_setting('telegram_bot_token'));
}

function tg_enabled(): bool
{
    return tg_token() !== '' && tg_setting('telegram_enabled', '1') === '1';
}

/** ตารางยังไม่ถูกสร้าง (ยังไม่ได้รัน migration 20261220) */
function tg_ready(): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            db()->query('SELECT 1 FROM core_telegram_links LIMIT 1');
            db()->query('SELECT 1 FROM core_telegram_sent LIMIT 1');
            $ok = true;
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

/** ระบบที่ส่งแจ้งเตือนทาง Telegram ได้ (มีไฟล์ notifications.php) => ชื่อ */
function tg_available_modules(): array
{
    $out = [];
    foreach (modules() as $key => $m) {
        if (is_file(APP_ROOT . '/modules/' . $key . '/notifications.php')) {
            $out[$key] = $m['name'];
        }
    }
    return $out;
}

/** ระบบที่เลือกให้ส่งทาง Telegram (ค่าเริ่มต้น: ปฏิทิน) */
function tg_selected_modules(): array
{
    $raw = tg_setting('telegram_modules', 'calendar');
    return array_values(array_intersect(array_filter(array_map('trim', explode(',', $raw))), array_keys(tg_available_modules())));
}

/** ไฟล์ใบรับรองของเครือข่ายที่ผู้ดูแลกด "เชื่อถือ" ในหน้าแจ้งเตือน Telegram (โฟลเดอร์ storage/ เปิดจากเว็บไม่ได้ และไม่อยู่ใน git) */
const TG_CA_FILE = 'storage/telegram_ca.pem';

/**
 * ไฟล์ CA ที่ curl ใช้ตรวจใบรับรอง:
 *   1) TELEGRAM_CAINFO ใน config.local.php (ใช้เฉพาะเมื่อมีไฟล์อยู่จริง ไม่งั้น curl จะล้มทั้งหมด)
 *   2) storage/telegram_ca.pem — ใบรับรองของไฟร์วอลล์/ระบบตรวจ HTTPS ของเครือข่ายสำนักงาน (SSL inspection)
 */
function tg_cainfo(): ?string
{
    if (defined('TELEGRAM_CAINFO') && TELEGRAM_CAINFO && is_file((string)TELEGRAM_CAINFO)) {
        return (string)TELEGRAM_CAINFO;
    }
    $f = APP_ROOT . '/' . TG_CA_FILE;
    return is_file($f) ? $f : null;
}

/**
 * ใบรับรองที่ api.telegram.org (หรืออุปกรณ์ตรวจ HTTPS ระหว่างทาง) ส่งมา — ใช้ตรวจปัญหา "self-signed certificate in certificate chain"
 * คืน [['subject','issuer','self_signed','sha256','valid_to','pem'], ...] เรียงจากใบของเว็บ → ใบราก
 */
function tg_tls_chain(): array
{
    $ctx = stream_context_create(['ssl' => ['capture_peer_cert_chain' => true, 'verify_peer' => false,
                                            'verify_peer_name' => false, 'SNI_enabled' => true]]);
    $u = parse_url(defined('TELEGRAM_API_BASE') && TELEGRAM_API_BASE ? (string)TELEGRAM_API_BASE : 'https://api.telegram.org');
    $host = ($u['host'] ?? 'api.telegram.org') . ':' . ($u['port'] ?? 443);
    $fp = @stream_socket_client('ssl://' . $host, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException('เชื่อมต่อ ' . $host . ' ไม่ได้: ' . $errstr);
    }
    $chain = stream_context_get_params($fp)['options']['ssl']['peer_certificate_chain'] ?? [];
    fclose($fp);
    $out = [];
    foreach ($chain as $cert) {
        openssl_x509_export($cert, $pem);
        $i = openssl_x509_parse($cert) ?: [];
        $name = function (array $n): string {
            $parts = [];
            foreach (['CN', 'O', 'OU'] as $k) {
                if (!empty($n[$k])) {
                    $parts[] = is_array($n[$k]) ? implode(', ', $n[$k]) : $n[$k];
                }
            }
            return implode(' · ', $parts) ?: '-';
        };
        $out[] = ['subject' => $name($i['subject'] ?? []), 'issuer' => $name($i['issuer'] ?? []),
                  'self_signed' => ($i['subject'] ?? null) == ($i['issuer'] ?? null),
                  'sha256' => strtoupper(openssl_x509_fingerprint($cert, 'sha256')),
                  'valid_to' => isset($i['validTo_time_t']) ? date('Y-m-d', $i['validTo_time_t']) : '', 'pem' => $pem];
    }
    return $out;
}

/** บันทึกใบรับรอง (เลือกด้วย SHA-256 จากการเชื่อมต่อใหม่ — กันใบถูกสลับระหว่างดูกับกดเชื่อถือ) ลง storage/telegram_ca.pem */
function tg_trust_ca(string $sha256): array
{
    foreach (tg_tls_chain() as $c) {
        if (hash_equals($c['sha256'], strtoupper($sha256))) {
            $f = APP_ROOT . '/' . TG_CA_FILE;
            $old = is_file($f) ? (string)file_get_contents($f) : '';
            if (strpos($old, trim($c['pem'])) === false) {
                if (file_put_contents($f, rtrim($old) . ($old !== '' ? "\n" : '') . '# ' . $c['subject'] . "\n" . trim($c['pem']) . "\n") === false) {
                    throw new RuntimeException('เขียนไฟล์ ' . TG_CA_FILE . ' ไม่ได้ — ให้สิทธิ์เขียนโฟลเดอร์ storage แก่ผู้ใช้ของเว็บเซิร์ฟเวอร์ (IIS: IIS_IUSRS)');
                }
            }
            return $c;
        }
    }
    throw new RuntimeException('ไม่พบใบรับรองนี้ในการเชื่อมต่อล่าสุด — กดตรวจใบรับรองอีกครั้ง');
}

/**
 * เรียก Telegram Bot API — คืน ['ok' => bool, 'result' => ..., 'description' => ..., 'error_code' => int]
 * ใช้ curl (มีใน XAMPP) ถ้าไม่มีใช้ stream ของ PHP
 */
function tg_api(string $method, array $params = [], ?string $token = null): array
{
    $token = $token ?? tg_token();
    if ($token === '') {
        return ['ok' => false, 'description' => 'ยังไม่ได้ตั้งค่า Bot token'];
    }
    $base = defined('TELEGRAM_API_BASE') && TELEGRAM_API_BASE ? rtrim((string)TELEGRAM_API_BASE, '/') : 'https://api.telegram.org';
    $url = $base . '/bot' . $token . '/' . $method;
    $body = json_encode($params, JSON_UNESCAPED_UNICODE);
    $raw = false;
    $err = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opt = [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20];
        if (defined('TELEGRAM_PROXY') && TELEGRAM_PROXY) {
            $opt[CURLOPT_PROXY] = TELEGRAM_PROXY;
        }
        if ($ca = tg_cainfo()) {
            $opt[CURLOPT_CAINFO] = $ca;
        }
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            $opt[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;     // ใช้ใบรับรองของ Windows ด้วย (ไม่ต้องมีไฟล์ cacert.pem)
        }
        curl_setopt_array($ch, $opt);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
        }
        unset($ch);                                  // ปิด handle (curl_close() เลิกใช้ใน PHP 8.5 — ไม่มีผลตั้งแต่ PHP 8.0)
    } else {
        $ctx = ['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $body,
                           'timeout' => 20, 'ignore_errors' => true]];
        if (defined('TELEGRAM_PROXY') && TELEGRAM_PROXY) {
            $ctx['http']['proxy'] = preg_replace('~^https?://~', 'tcp://', TELEGRAM_PROXY);
            $ctx['http']['request_fulluri'] = true;
        }
        if ($ca = tg_cainfo()) {
            $ctx['ssl'] = ['cafile' => $ca];
        }
        $raw = @file_get_contents($url, false, stream_context_create($ctx));
        if ($raw === false) {
            $err = error_get_last()['message'] ?? 'เชื่อมต่อไม่ได้';
        }
    }
    if ($raw === false) {
        // ไม่ใส่ URL (มี token) ในข้อความผิดพลาด
        $hint = defined('TELEGRAM_CAINFO') && TELEGRAM_CAINFO && !is_file((string)TELEGRAM_CAINFO)
            ? ' (ไม่พบไฟล์ TELEGRAM_CAINFO ' . TELEGRAM_CAINFO . ' — แก้ path หรือลบบรรทัดนี้ใน config.local.php)' : '';
        if (stripos($err, 'self-signed') !== false || stripos($err, 'unable to get local issuer') !== false) {
            $hint .= ' — เครือข่ายอาจมีไฟร์วอลล์ตรวจ HTTPS: ไปที่ ผู้ดูแลระบบ → แจ้งเตือน Telegram → "ตรวจใบรับรอง"';
        }
        return ['ok' => false, 'description' => 'เชื่อมต่อ api.telegram.org ไม่ได้: ' . str_replace($token, '***', $err) . $hint];
    }
    $res = json_decode((string)$raw, true);
    if (!is_array($res)) {
        return ['ok' => false, 'description' => 'คำตอบจาก Telegram ไม่ถูกต้อง'];
    }
    return $res;
}

function tg_send($chatId, string $html): array
{
    return tg_api('sendMessage', ['chat_id' => $chatId, 'text' => $html, 'parse_mode' => 'HTML',
                                  'disable_web_page_preview' => true]);
}

/** ข้อความสำหรับ parse_mode HTML */
function tg_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** ลิงก์ภายใน (มี BASE_URL นำหน้า) → URL เต็มตาม APP_URL (ตั้งค่า "URL ของระบบ" ที่หน้าตั้งค่าระบบ) */
function tg_abs_url(string $href): string
{
    if ($href === '' || $href === '#') {
        return APP_URL;
    }
    if (preg_match('~^https?://~i', $href)) {
        return $href;
    }
    if (BASE_URL !== '/' && str_starts_with($href, BASE_URL)) {
        $href = substr($href, strlen(BASE_URL));
    }
    return APP_URL . ltrim($href, '/');
}

/** ลิงก์ภายในแบบไม่ขึ้นกับ BASE_URL — ใช้ทำ hash ให้ตรงกันทั้งตอนรันจากเว็บและจาก Task Scheduler */
function tg_item_hash(array $n): string
{
    $href = (string)($n['href'] ?? '');
    if (BASE_URL !== '/' && str_starts_with($href, BASE_URL)) {
        $href = '/' . substr($href, strlen(BASE_URL));
    }
    return sha1(($n['module'] ?? '') . '|' . ($n['title'] ?? '') . '|' . $href);
}

/** ข้อมูลผู้ใช้แบบเดียวกับ current_user() สำหรับเรียกไฟล์ notifications.php นอก session */
function tg_load_user(int $id): ?array
{
    $st = db()->prepare('SELECT u.id, u.username, u.full_name, u.position, u.email, u.phone, u.nickname, u.photo, u.is_superadmin, u.is_active,
                                u.work_group_id, g.name AS work_group, u.notif_seen_at
                         FROM core_users u LEFT JOIN core_work_groups g ON g.id = u.work_group_id WHERE u.id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row || !$row['is_active']) {
        return null;
    }
    $st = db()->prepare('SELECT module_key, role FROM core_user_roles WHERE user_id = ?');
    $st->execute([$id]);
    $row['roles'] = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $row['id'] = (int)$row['id'];
    $row['is_superadmin'] = (bool)$row['is_superadmin'];
    $row['has_pin'] = $row['has_password'] = false;
    $row['via_pin'] = false;
    return $row;
}

/** การแจ้งเตือนของผู้ใช้ เฉพาะระบบที่เลือกส่งทาง Telegram และผู้ใช้มีสิทธิ์ */
function tg_user_items(array $user): array
{
    $items = [];
    foreach (tg_selected_modules() as $key) {
        if (module_role($key, $user) === null) {
            continue;
        }
        $fn = require APP_ROOT . '/modules/' . $key . '/notifications.php';
        if (!is_callable($fn)) {
            continue;
        }
        try {
            foreach ($fn($user) as $n) {
                $items[] = $n + ['module' => $key, 'text' => '', 'href' => '#', 'time' => date('Y-m-d H:i:s')];
            }
        } catch (Throwable $e) {
            error_log('telegram notifications ' . $key . ': ' . $e->getMessage());
        }
    }
    usort($items, fn($a, $b) => strcmp((string)$a['time'], (string)$b['time']));   // เก่า → ใหม่
    return $items;
}

/** ข้อความที่ส่งทาง Telegram */
function tg_format_item(array $n): string
{
    $mod = module_def((string)($n['module'] ?? ''));
    $head = $mod ? '🔔 ' . tg_h($mod['short'] ?? $mod['name']) . "\n" : '';
    $color = (string)($n['color'] ?? '');
    $mark = ['danger' => '🔴 ', 'warning' => '🟠 '][$color] ?? '';
    $text = trim((string)($n['text'] ?? ''));
    return $head . $mark . '<b>' . tg_h((string)$n['title']) . '</b>'
         . ($text !== '' ? "\n" . tg_h(mb_strimwidth($text, 0, 600, '…')) : '')
         . "\n" . '<a href="' . tg_h(tg_abs_url((string)$n['href'])) . '">เปิดในระบบ</a>';
}

/** ช่วงเวลาเงียบ (ไม่ส่ง) เช่น 21:00–07:00 · ว่าง = ส่งได้ตลอด */
function tg_is_quiet(?int $now = null): bool
{
    $from = tg_setting('telegram_quiet_from', '21:00');
    $to = tg_setting('telegram_quiet_to', '07:00');
    if (!preg_match('/^\d{2}:\d{2}$/', $from) || !preg_match('/^\d{2}:\d{2}$/', $to) || $from === $to) {
        return false;
    }
    $t = date('H:i', $now ?? time());
    return $from < $to ? ($t >= $from && $t < $to) : ($t >= $from || $t < $to);
}

/** ทำเครื่องหมายว่ารายการปัจจุบันของผู้ใช้ "ส่งแล้ว" (ตอนเพิ่งเชื่อมต่อ — ไม่ส่งเรื่องเก่าย้อนหลังทีเดียวจำนวนมาก) */
function tg_mark_current_sent(int $userId): void
{
    $user = tg_load_user($userId);
    if (!$user) {
        return;
    }
    $ins = db()->prepare('INSERT IGNORE INTO core_telegram_sent (user_id, hash, sent_at) VALUES (?, ?, ?)');
    foreach (tg_user_items($user) as $n) {
        if (!empty($n['sticky'])) {
            continue;                      // เรื่องที่ยังต้องดำเนินการ (กิจกรรมวันนี้/พรุ่งนี้ ขาดราชการ) ยังส่งให้หลังเชื่อมต่อ
        }
        $ins->execute([$userId, tg_item_hash($n), date('Y-m-d H:i:s')]);
    }
}

/**
 * รายการแจ้งเตือนของผู้ใช้พร้อมสถานะการส่ง Telegram (หน้าผู้ดูแล → ตรวจรายการ) — ใช้ตรวจว่าทำไมเรื่องหนึ่งไม่ถูกส่ง
 * status: sent = ส่งแล้ว (sent_at) · due = รอส่งรอบถัดไป · old = เกิน 48 ชม. · future = ยังไม่ถึงเวลา
 */
function tg_user_preview(int $userId): array
{
    $user = tg_load_user($userId);
    if (!$user) {
        return [];
    }
    $st = db()->prepare('SELECT hash, sent_at FROM core_telegram_sent WHERE user_id = ?');
    $st->execute([$userId]);
    $sent = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $now = date('Y-m-d H:i:s');
    $minTime = date('Y-m-d H:i:s', strtotime('-' . TG_MAX_AGE_HOURS . ' hours'));
    $out = [];
    foreach (array_reverse(tg_user_items($user)) as $n) {
        $h = tg_item_hash($n);
        $t = (string)$n['time'];
        $n['hash'] = $h;
        $n['sent_at'] = $sent[$h] ?? null;
        $n['status'] = isset($sent[$h]) ? 'sent' : ($t > $now ? 'future' : ($t < $minTime ? 'old' : 'due'));
        $out[] = $n;
    }
    return $out;
}

/** ส่งรายการเดียวให้ผู้ใช้ทันที (ผู้ดูแลกด "ส่งรายการนี้") — เลือกด้วย hash จากรายการปัจจุบัน */
function tg_send_item(int $userId, string $hash): array
{
    $link = tg_link_of($userId);
    if (!$link || !$link['chat_id']) {
        return ['ok' => false, 'description' => 'ผู้ใช้ยังไม่ได้เชื่อมต่อ Telegram'];
    }
    foreach (tg_user_preview($userId) as $n) {
        if (hash_equals($n['hash'], $hash)) {
            $res = tg_send($link['chat_id'], tg_format_item($n));
            if (!empty($res['ok'])) {
                db()->prepare('INSERT INTO core_telegram_sent (user_id, hash, sent_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE sent_at = VALUES(sent_at)')
                    ->execute([$userId, $hash, date('Y-m-d H:i:s')]);
            }
            return $res;
        }
    }
    return ['ok' => false, 'description' => 'ไม่พบรายการนี้แล้ว (อาจหมดอายุ)'];
}

/** สร้างรหัสเชื่อมต่อใหม่ (อายุ 30 นาที) — เวลาทั้งหมดใช้ของ PHP (Asia/Bangkok) ไม่ใช้ NOW() ของฐานข้อมูล ซึ่งอาจคนละเขตเวลา */
function tg_new_link_code(int $userId): string
{
    $code = bin2hex(random_bytes(8));
    db()->prepare('INSERT INTO core_telegram_links (user_id, link_code, code_expires) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE link_code = VALUES(link_code), code_expires = VALUES(code_expires)')
        ->execute([$userId, $code, date('Y-m-d H:i:s', time() + TG_CODE_MINUTES * 60)]);
    return $code;
}

function tg_link_of(int $userId): ?array
{
    if (!tg_ready()) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM core_telegram_links WHERE user_id = ?');
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

function tg_unlink(int $userId): void
{
    db()->prepare('DELETE FROM core_telegram_links WHERE user_id = ?')->execute([$userId]);
}

/** ชื่อที่แสดงของผู้ส่งใน Telegram */
function tg_from_name(array $from): string
{
    $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
    if (!empty($from['username'])) {
        $name .= ($name !== '' ? ' ' : '') . '@' . $from['username'];
    }
    return mb_substr($name, 0, 150);
}

/**
 * อ่านข้อความที่ส่งถึง bot (getUpdates) — คืนจำนวนบัญชีที่เชื่อมต่อสำเร็จในรอบนี้
 *   /start <รหัส>  เชื่อมต่อบัญชี · /stop  ยกเลิกการแจ้งเตือน · อื่น ๆ ตอบวิธีใช้
 */
function tg_poll_updates(): int
{
    $offset = (int)tg_setting('telegram_update_offset', '0');
    $res = tg_api('getUpdates', ['offset' => $offset, 'timeout' => 0, 'limit' => 100, 'allowed_updates' => ['message']]);
    if (empty($res['ok'])) {
        throw new RuntimeException((string)($res['description'] ?? 'getUpdates ไม่สำเร็จ'));
    }
    $linked = 0;
    foreach ($res['result'] as $u) {
        $offset = max($offset, (int)$u['update_id'] + 1);
        save_setting('telegram_update_offset', (string)$offset);       // บันทึกทีละรายการ — ถ้าล้มกลางทางจะไม่ทำซ้ำ
        $msg = $u['message'] ?? null;
        if (!$msg || ($msg['chat']['type'] ?? '') !== 'private') {
            continue;                                                     // รับเฉพาะแชตส่วนตัวกับ bot
        }
        $chatId = (int)$msg['chat']['id'];
        $text = trim((string)($msg['text'] ?? ''));
        if (preg_match('~^/start(?:@\w+)?\s+([A-Za-z0-9]{8,32})$~', $text, $m)) {
            $st = db()->prepare('SELECT l.user_id, u.full_name FROM core_telegram_links l JOIN core_users u ON u.id = l.user_id
                                 WHERE l.link_code = ? AND l.code_expires > ? AND u.is_active = 1');
            $st->execute([$m[1], date('Y-m-d H:i:s')]);
            $row = $st->fetch();
            if (!$row) {
                tg_send($chatId, 'รหัสเชื่อมต่อไม่ถูกต้องหรือหมดอายุแล้ว — กรุณากด "เชื่อมต่อ Telegram" ที่หน้าบัญชีผู้ใช้ในระบบอีกครั้ง');
                continue;
            }
            db()->prepare('UPDATE core_telegram_links SET chat_id = ?, tg_name = ?, link_code = NULL, code_expires = NULL, linked_at = ? WHERE user_id = ?')
                ->execute([$chatId, tg_from_name($msg['from'] ?? []), date('Y-m-d H:i:s'), $row['user_id']]);
            tg_mark_current_sent((int)$row['user_id']);
            audit_log('telegram_link', 'เชื่อมต่อ Telegram: ' . tg_from_name($msg['from'] ?? []), 'core', (int)$row['user_id']);
            $mods = array_map(fn($k) => tg_available_modules()[$k], tg_selected_modules());
            tg_send($chatId, '✅ เชื่อมต่อบัญชี <b>' . tg_h(trim((string)$row['full_name'])) . '</b> เรียบร้อยแล้ว'
                . "\nจะส่งการแจ้งเตือนใหม่จาก " . tg_h(implode(', ', $mods) ?: '-') . ' มาที่แชตนี้'
                . "\nพิมพ์ /stop เพื่อยกเลิกการแจ้งเตือน");
            $linked++;
        } elseif (preg_match('~^/stop(?:@\w+)?$~', $text)) {
            $st = db()->prepare('SELECT user_id FROM core_telegram_links WHERE chat_id = ?');
            $st->execute([$chatId]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                tg_unlink((int)$id);
                audit_log('telegram_unlink', 'ยกเลิกการแจ้งเตือน Telegram (/stop)', 'core', (int)$id);
            }
            tg_send($chatId, $ids ? 'ยกเลิกการแจ้งเตือนเรียบร้อยแล้ว — เชื่อมต่อใหม่ได้ที่หน้าบัญชีผู้ใช้ในระบบ' : 'แชตนี้ยังไม่ได้เชื่อมต่อกับบัญชีในระบบ');
        } else {
            tg_send($chatId, 'bot นี้ใช้ส่งการแจ้งเตือนจาก ' . tg_h(ORG_NAME)
                . "\nวิธีเชื่อมต่อ: เข้าสู่ระบบ → เมนูบัญชีผู้ใช้ → \"แจ้งเตือนผ่าน Telegram\" → กด \"เชื่อมต่อ Telegram\""
                . "\nพิมพ์ /stop เพื่อยกเลิกการแจ้งเตือน");
        }
    }
    return $linked;
}

/** ส่งการแจ้งเตือนใหม่ให้ผู้ใช้ที่เชื่อมต่อแล้ว — คืนจำนวนข้อความที่ส่ง */
function tg_dispatch(bool $ignoreQuiet = false): int
{
    if (!$ignoreQuiet && tg_is_quiet()) {
        return 0;
    }
    $now = date('Y-m-d H:i:s');
    $minTime = date('Y-m-d H:i:s', strtotime('-' . TG_MAX_AGE_HOURS . ' hours'));
    $sent = 0;
    $ins = db()->prepare('INSERT IGNORE INTO core_telegram_sent (user_id, hash, sent_at) VALUES (?, ?, ?)');
    $links = db()->query('SELECT l.user_id, l.chat_id FROM core_telegram_links l JOIN core_users u ON u.id = l.user_id
                          WHERE l.chat_id IS NOT NULL AND u.is_active = 1')->fetchAll();
    foreach ($links as $l) {
        $user = tg_load_user((int)$l['user_id']);
        if (!$user) {
            continue;
        }
        $st = db()->prepare('SELECT hash FROM core_telegram_sent WHERE user_id = ?');
        $st->execute([$user['id']]);
        $done = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        $n = 0;
        foreach (tg_user_items($user) as $item) {
            $t = (string)$item['time'];
            if ($t < $minTime || $t > $now) {
                continue;                                  // เรื่องเก่า / ยังไม่ถึงเวลา (เช่น เตือนกิจกรรมวันนี้ ส่ง 06:00)
            }
            $hash = tg_item_hash($item);
            if (isset($done[$hash])) {
                continue;
            }
            if ($n >= TG_MAX_PER_USER) {
                break;
            }
            $res = tg_send($l['chat_id'], tg_format_item($item));
            if (!empty($res['ok'])) {
                $ins->execute([$user['id'], $hash, date('Y-m-d H:i:s')]);
                $done[$hash] = true;
                $sent++;
                $n++;
                usleep(60000);                             // Telegram จำกัด ~30 ข้อความ/วินาที
            } elseif (in_array((int)($res['error_code'] ?? 0), [400, 403], true)
                      && preg_match('/blocked|deactivated|chat not found/i', (string)($res['description'] ?? ''))) {
                tg_unlink($user['id']);                    // ผู้ใช้บล็อก bot / ลบแชต → ยกเลิกการเชื่อมต่อ
                audit_log('telegram_unlink', 'ยกเลิกการเชื่อมต่อ Telegram อัตโนมัติ: ' . ($res['description'] ?? ''), 'core', $user['id']);
                break;
            } else {
                throw new RuntimeException((string)($res['description'] ?? 'ส่งข้อความไม่สำเร็จ'));
            }
        }
    }
    db()->prepare('DELETE FROM core_telegram_sent WHERE sent_at < ?')->execute([date('Y-m-d H:i:s', strtotime('-90 days'))]);
    return $sent;
}

/**
 * รอบการทำงาน (Task Scheduler / ปุ่ม "ส่งเดี๋ยวนี้") — อ่านข้อความเข้า + ส่งแจ้งเตือน
 * ใช้ GET_LOCK กันรันซ้อนกัน · บันทึกผลไว้ที่ telegram_last_run / telegram_last_result
 */
function tg_run(bool $ignoreQuiet = false): string
{
    if (!tg_ready()) {
        return 'ยังไม่ได้รัน migration 20261220_core_telegram.sql';
    }
    if (!tg_enabled()) {
        return 'ยังไม่ได้ตั้งค่า Bot token หรือปิดการแจ้งเตือนไว้';
    }
    if ((int)db()->query("SELECT GET_LOCK('nsokhkaen_telegram', 0)")->fetchColumn() !== 1) {
        return 'มีการทำงานอีกรอบหนึ่งอยู่ — ข้ามรอบนี้';
    }
    try {
        $linked = tg_poll_updates();
        $sent = tg_dispatch($ignoreQuiet);
        $msg = 'สำเร็จ · เชื่อมต่อใหม่ ' . $linked . ' บัญชี · ส่ง ' . $sent . ' ข้อความ'
             . (!$ignoreQuiet && tg_is_quiet() ? ' (อยู่ในช่วงเวลาเงียบ — ยังไม่ส่ง)' : '');
    } catch (Throwable $e) {
        $msg = 'ผิดพลาด: ' . $e->getMessage();
        error_log('telegram: ' . $e->getMessage());
    } finally {
        db()->query("SELECT RELEASE_LOCK('nsokhkaen_telegram')");
    }
    save_setting('telegram_last_run', date('Y-m-d H:i:s'));
    save_setting('telegram_last_result', mb_substr($msg, 0, 250));
    return $msg;
}
