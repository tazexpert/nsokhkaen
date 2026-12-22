<?php
/**
 * ตั้งค่าแจ้งเตือนผ่าน Telegram (ผู้ดูแลระบบกลาง) — วิธีตั้งค่าทั้งหมดดู docs/TELEGRAM.md
 * - Bot token (จาก @BotFather) ตรวจด้วย getMe ก่อนบันทึก · เก็บใน core_settings หรือ define TELEGRAM_BOT_TOKEN ใน config.local.php
 * - เลือกระบบที่ส่งทาง Telegram (ค่าเริ่มต้น: ปฏิทินการปฏิบัติงาน) และช่วงเวลาเงียบ
 * - สถานะการทำงานของ Task Scheduler (tools/telegram_cron.php) · ปุ่มส่งเดี๋ยวนี้ · รายชื่อผู้ที่เชื่อมต่อแล้ว
 */
require_once __DIR__ . '/../core/bootstrap.php';
require_superadmin();

$errors = [];
$tlsChain = null;
$ready = tg_ready();
$fromConfig = defined('TELEGRAM_BOT_TOKEN') && TELEGRAM_BOT_TOKEN;
$available = tg_available_modules();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = post('action');
    if ($action === 'save') {
        $token = post('token');
        $mods = array_values(array_intersect(array_keys($available), (array)($_POST['modules'] ?? [])));
        $qFrom = post('quiet_from');
        $qTo = post('quiet_to');
        foreach ([$qFrom, $qTo] as $t) {
            if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
                $errors[] = 'รูปแบบเวลาไม่ถูกต้อง (เช่น 21:00)';
                break;
            }
        }
        if (($qFrom === '') !== ($qTo === '')) {
            $errors[] = 'ช่วงเวลาเงียบ: กรอกทั้งเวลาเริ่มและเวลาสิ้นสุด หรือเว้นว่างทั้งคู่';
        }
        if (!$mods) {
            $errors[] = 'กรุณาเลือกอย่างน้อย 1 ระบบ';
        }
        if ($token !== '' && !$fromConfig) {
            if (!preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $token)) {
                $errors[] = 'รูปแบบ Bot token ไม่ถูกต้อง (เช่น 123456789:AAH...)';
            } else {
                $me = tg_api('getMe', [], $token);
                if (empty($me['ok'])) {
                    $errors[] = 'ตรวจสอบ Bot token ไม่ผ่าน: ' . ($me['description'] ?? 'ไม่ทราบสาเหตุ');
                    if (preg_match('/self-signed|local issuer/i', (string)($me['description'] ?? ''))) {
                        try {
                            $tlsChain = tg_tls_chain();       // แสดงใบรับรองให้เลือกเชื่อถือทันที (การ์ด #tls)
                        } catch (Throwable $e) {
                            $errors[] = $e->getMessage();
                        }
                    }
                }
            }
        }
        if (!$errors) {
            if ($token !== '' && !$fromConfig) {
                save_setting('telegram_bot_token', $token);
                save_setting('telegram_bot_username', (string)($me['result']['username'] ?? ''));
                save_setting('telegram_update_offset', '0');
                tg_api('deleteWebhook', [], $token);          // ระบบใช้ getUpdates — ต้องไม่มี webhook ค้าง
            }
            save_setting('telegram_enabled', post('enabled') ? '1' : '0');
            save_setting('telegram_modules', implode(',', $mods));
            save_setting('telegram_quiet_from', $qFrom);
            save_setting('telegram_quiet_to', $qTo);
            audit_log('telegram_settings', 'ตั้งค่า Telegram: ' . ($token !== '' ? 'เปลี่ยน Bot token · ' : '') . 'ระบบ ' . implode(',', $mods)
                . ' · เงียบ ' . ($qFrom !== '' ? $qFrom . '-' . $qTo : 'ไม่มี') . ' · ' . (post('enabled') ? 'เปิด' : 'ปิด'));
            flash('บันทึกการตั้งค่า Telegram เรียบร้อยแล้ว');
            redirect(url('admin/telegram'));
        }
    } elseif ($action === 'check_token' && tg_token() !== '') {
        $me = tg_api('getMe');
        if (!empty($me['ok'])) {
            if (!$fromConfig || tg_setting('telegram_bot_username') !== ($me['result']['username'] ?? '')) {
                save_setting('telegram_bot_username', (string)$me['result']['username']);
            }
            flash('เชื่อมต่อ Telegram ได้ — bot: @' . $me['result']['username']);
        } else {
            flash('เชื่อมต่อ Telegram ไม่ได้: ' . ($me['description'] ?? ''), 'danger');
        }
        redirect(url('admin/telegram'));
    } elseif ($action === 'run') {
        $msg = tg_run(true);
        flash('ส่งเดี๋ยวนี้: ' . $msg, str_starts_with($msg, 'สำเร็จ') ? 'success' : 'danger');
        redirect(url('admin/telegram'));
    } elseif ($action === 'remove_token' && !$fromConfig) {
        save_setting('telegram_bot_token', '');
        save_setting('telegram_bot_username', '');
        audit_log('telegram_settings', 'ลบ Bot token');
        flash('ลบ Bot token แล้ว — หยุดส่งการแจ้งเตือนทาง Telegram');
        redirect(url('admin/telegram'));
    } elseif ($action === 'tls_check') {
        try {
            $tlsChain = tg_tls_chain();                     // แสดงในการ์ด "ใบรับรอง" ด้านล่าง (ไม่ redirect)
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'tls_trust') {
        try {
            $c = tg_trust_ca(post('sha256'));
            audit_log('telegram_settings', 'เชื่อถือใบรับรองเครือข่าย: ' . $c['subject'] . ' · SHA-256 ' . $c['sha256']);
            // ทดสอบการเชื่อมต่อ — ยังไม่มี token ก็ใช้ token สมมติได้ (Telegram ตอบ 401/404 = เชื่อมต่อ HTTPS ผ่านแล้ว)
            $me = tg_api('getMe', [], tg_token() ?: '0:probe');
            if (!empty($me['ok'])) {
                flash('บันทึกใบรับรอง "' . $c['subject'] . '" แล้ว — เชื่อมต่อ Telegram ได้แล้ว (@' . $me['result']['username'] . ')');
            } elseif (isset($me['error_code'])) {
                flash('บันทึกใบรับรอง "' . $c['subject'] . '" แล้ว — เชื่อมต่อ api.telegram.org ได้แล้ว · วาง Bot token แล้วกดบันทึกอีกครั้ง');
            } else {
                flash('บันทึกใบรับรองแล้ว แต่ยังเชื่อมต่อไม่ได้: ' . ($me['description'] ?? ''), 'warning');
            }
        } catch (Throwable $e) {
            flash($e->getMessage(), 'danger');
        }
        redirect(url('admin/telegram'));
    } elseif ($action === 'tls_forget') {
        @unlink(APP_ROOT . '/' . TG_CA_FILE);
        audit_log('telegram_settings', 'ลบใบรับรองเครือข่ายที่เชื่อถือ');
        flash('ลบใบรับรองที่บันทึกไว้แล้ว');
        redirect(url('admin/telegram'));
    } elseif ($action === 'send_item' && $ready) {
        $uid = (int)post('user_id');
        $res = tg_send_item($uid, post('hash'));
        flash(!empty($res['ok']) ? 'ส่งรายการทาง Telegram แล้ว' : 'ส่งไม่สำเร็จ: ' . ($res['description'] ?? ''), !empty($res['ok']) ? 'success' : 'danger');
        redirect(url('admin/telegram?check=' . $uid . '#check'));
    } elseif ($action === 'unlink' && $ready) {
        $uid = (int)post('user_id');
        tg_unlink($uid);
        audit_log('telegram_unlink', 'ผู้ดูแลยกเลิกการเชื่อมต่อ Telegram ของผู้ใช้ #' . $uid);
        flash('ยกเลิกการเชื่อมต่อแล้ว');
        redirect(url('admin/telegram'));
    }
}

$token = tg_token();
$botUser = tg_setting('telegram_bot_username');
$enabled = tg_setting('telegram_enabled', '1') === '1';
$selected = $_SERVER['REQUEST_METHOD'] === 'POST' ? (array)($_POST['modules'] ?? []) : tg_selected_modules();
$qFrom = $_SERVER['REQUEST_METHOD'] === 'POST' ? post('quiet_from') : tg_setting('telegram_quiet_from', '21:00');
$qTo = $_SERVER['REQUEST_METHOD'] === 'POST' ? post('quiet_to') : tg_setting('telegram_quiet_to', '07:00');
$lastRun = tg_setting('telegram_last_run');
$lastResult = tg_setting('telegram_last_result');
$linked = [];
$checkUser = null;
$checkItems = [];
$pending = 0;
if ($ready) {
    $linked = sort_staff(db()->query('SELECT u.id, u.username, u.sort_order, u.position, u.full_name, l.tg_name, l.linked_at
        FROM core_telegram_links l JOIN core_users u ON u.id = l.user_id WHERE l.chat_id IS NOT NULL')->fetchAll());
    // ตรวจรายการแจ้งเตือนของผู้ใช้ 1 คน (?check=id) — ดูว่าเรื่องไหนส่งแล้ว/รอส่ง/ไม่ส่งเพราะอะไร
    $checkId = int_param('check');
    $checkUser = null;
    foreach ($linked as $u) {
        if ((int)$u['id'] === $checkId) {
            $checkUser = $u;
        }
    }
    $checkItems = $checkUser ? tg_user_preview($checkId) : [];
    $st = db()->prepare('SELECT COUNT(*) FROM core_telegram_links WHERE chat_id IS NULL AND code_expires > ?');
    $st->execute([date('Y-m-d H:i:s')]);
    $pending = (int)$st->fetchColumn();
}
$stale = $lastRun && strtotime($lastRun) < time() - 15 * 60;
// php.exe ของเครื่องนี้: IIS (FastCGI) รัน php-cgi.exe — php.exe อยู่โฟลเดอร์เดียวกัน · XAMPP (Apache module) ใช้ PHP_BINDIR
$phpExe = 'php';
if (PHP_OS_FAMILY === 'Windows') {
    $phpExe = 'C:\\xampp\\php\\php.exe';
    foreach ([dirname(PHP_BINARY), PHP_BINDIR, 'C:\\xampp\\php'] as $d) {
        if ($d && is_file($d . '\\php.exe')) {
            $phpExe = $d . '\\php.exe';
            break;
        }
    }
}
$cronFile = APP_ROOT . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'telegram_cron.php';
$schtasks = 'schtasks /Create /TN "nsokhkaen Telegram" /SC MINUTE /MO 1 /RU SYSTEM /RL HIGHEST /F /TR "\\"' . $phpExe . '\\" \\"' . $cronFile . '\\""';

$pageTitle = 'แจ้งเตือน Telegram';
$active = 'telegram';
$bodyClass = trim(($bodyClass ?? '') . ' mod-theme theme-admin');
require APP_ROOT . '/core/layout/header.php';
?>
<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('h', $errors)) ?>
  <?php if ($tlsChain): ?><div class="mt-2"><a class="btn btn-sm btn-warning" href="#tls"><i class="bi bi-arrow-down"></i> ดูใบรับรองและกดเชื่อถือ</a></div><?php endif; ?></div><?php endif; ?>
<?php if ($tlsChain): ?><script>addEventListener('load', () => document.getElementById('tls')?.scrollIntoView({behavior: 'smooth', block: 'start'}));</script><?php endif; ?>
<?php if (!$ready): ?>
  <div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> ยังไม่ได้สร้างตาราง — รัน
    <code>database/migrations/20261220_core_telegram.sql</code> ก่อน (ดู docs/MIGRATION.md)</div>
<?php endif; ?>
<?php if (preg_match('~//(localhost|127\.0\.0\.1)[:/]~i', APP_URL)): ?>
  <div class="alert alert-warning small"><i class="bi bi-link-45deg"></i> URL ของระบบยังเป็น <code><?= h(APP_URL) ?></code> — ลิงก์ "เปิดในระบบ" ในข้อความ Telegram
    จะเปิดจากเครื่องอื่นไม่ได้ · แก้ที่ <a href="<?= h(url('admin/settings')) ?>">ตั้งค่าระบบ → URL ของระบบ</a> (เช่น IP ของเซิร์ฟเวอร์)</div>
<?php endif; ?>

<div class="row g-3 align-items-start">
  <div class="col-xl-6 d-flex flex-column gap-3">
<form method="post" class="card">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <div class="card-header"><strong><i class="bi bi-telegram"></i> ตั้งค่า Telegram Bot</strong></div>
  <div class="card-body">
    <div class="mb-3">
      <label class="form-label" for="tgToken">Bot token</label>
      <?php if ($fromConfig): ?>
        <div class="form-control-plaintext small"><i class="bi bi-file-earmark-lock"></i> กำหนดไว้ในไฟล์ <code>config.local.php</code> (TELEGRAM_BOT_TOKEN)</div>
      <?php else: ?>
        <input name="token" id="tgToken" type="password" class="form-control font-monospace" autocomplete="off"
               placeholder="<?= $token !== '' ? 'ตั้งค่าแล้ว (…' . h(substr($token, -4)) . ') — เว้นว่างถ้าไม่เปลี่ยน' : '123456789:AAH...' ?>">
        <div class="form-text">ได้จาก <strong>@BotFather</strong> ใน Telegram (คำสั่ง /newbot) — ระบบตรวจกับ Telegram ก่อนบันทึก</div>
      <?php endif; ?>
      <?php if ($botUser): ?><div class="small mt-1">bot: <a href="https://t.me/<?= h($botUser) ?>" target="_blank" rel="noopener">@<?= h($botUser) ?></a></div><?php endif; ?>
    </div>
    <div class="form-check form-switch mb-3">
      <input class="form-check-input" type="checkbox" name="enabled" value="1" id="tgEnabled"<?= $enabled ? ' checked' : '' ?>>
      <label class="form-check-label" for="tgEnabled">เปิดส่งการแจ้งเตือนทาง Telegram</label>
    </div>
    <div class="mb-3">
      <div class="form-label">ระบบที่ส่งการแจ้งเตือน</div>
      <?php foreach ($available as $k => $name): ?>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="modules[]" value="<?= h($k) ?>" id="tgm_<?= h($k) ?>"<?= in_array($k, $selected, true) ? ' checked' : '' ?>>
          <label class="form-check-label" for="tgm_<?= h($k) ?>"><?= h($name) ?></label>
        </div>
      <?php endforeach; ?>
      <div class="form-text">ส่งรายการเดียวกับกระดิ่งแจ้งเตือน เฉพาะผู้ที่มีสิทธิ์ในระบบนั้น — ปฏิทิน: ได้รับมอบหมายกิจกรรม · เตือนกิจกรรมวันนี้/พรุ่งนี้
        · ขาดราชการ/ลงเวลาไม่ครบ · (ผู้ดูแลปฏิทิน) มีผู้แก้ไขแผนการปฏิบัติงาน</div>
    </div>
    <div class="mb-1">
      <div class="form-label">ช่วงเวลาเงียบ (ไม่ส่ง)</div>
      <div class="d-flex align-items-center gap-2" style="max-width:320px">
        <input type="time" name="quiet_from" class="form-control" value="<?= h($qFrom) ?>" aria-label="ตั้งแต่">
        <span>ถึง</span>
        <input type="time" name="quiet_to" class="form-control" value="<?= h($qTo) ?>" aria-label="ถึง">
      </div>
      <div class="form-text">เรื่องที่เกิดในช่วงนี้จะส่งเมื่อพ้นช่วงเวลา · เว้นว่างทั้งคู่ = ส่งได้ตลอด
        · เตือน "กิจกรรมวันนี้" ส่งตั้งแต่ 06:00 น. (หรือเมื่อพ้นช่วงเวลาเงียบ)</div>
    </div>
  </div>
  <div class="card-footer d-flex flex-wrap gap-2">
    <button class="btn btn-primary"><i class="bi bi-save"></i> บันทึก</button>
    <?php if ($token !== '' && !$fromConfig): ?>
      <button class="btn btn-outline-danger ms-auto" name="action" value="remove_token" formnovalidate
              onclick="return confirm('ลบ Bot token? ระบบจะหยุดส่งการแจ้งเตือนทาง Telegram')"><i class="bi bi-trash"></i> ลบ token</button>
    <?php endif; ?>
  </div>
</form>

<div class="card">
  <div class="card-header"><strong><i class="bi bi-clock-history"></i> การทำงานอัตโนมัติ (Task Scheduler)</strong></div>
  <div class="card-body small">
    <dl class="row mb-2">
      <dt class="col-sm-4">ทำงานล่าสุด</dt>
      <dd class="col-sm-8"><?= $lastRun ? h(thai_date($lastRun)) . ' ' . h(substr($lastRun, 11, 5)) . ' น.' : '<span class="text-muted">ยังไม่เคยทำงาน</span>' ?>
        <?php if ($stale): ?><span class="badge text-bg-warning">เกิน 15 นาที — ตรวจ Task Scheduler</span><?php endif; ?></dd>
      <dt class="col-sm-4">ผลล่าสุด</dt>
      <dd class="col-sm-8<?= str_starts_with($lastResult, 'ผิดพลาด') ? ' text-danger' : '' ?>"><?= h($lastResult ?: '-') ?></dd>
    </dl>
    <p class="mb-1">ให้ Windows Task Scheduler รันคำสั่งนี้ทุก 1–5 นาที (รายละเอียดใน <code>docs/TELEGRAM.md</code>):</p>
    <div class="mb-1">วิธีเร็วที่สุด: เปิด <strong>Command Prompt แบบ Run as administrator</strong> แล้ววางคำสั่งนี้ (สร้าง task รันทุก 1 นาทีด้วยบัญชี SYSTEM)</div>
    <pre class="bg-body-tertiary border rounded p-2 small mb-2 user-select-all" style="white-space:pre-wrap;word-break:break-all"><?= h($schtasks) ?></pre>
    <div class="mb-1">หรือตั้งเองใน Task Scheduler — Program/script: <code class="user-select-all"><?= h($phpExe) ?></code></div>
    <div class="mb-1">Add arguments: <code class="user-select-all">"<?= h($cronFile) ?>"</code></div>
    <div class="mb-2">Start in: <code class="user-select-all"><?= h(APP_ROOT) ?></code></div>
    <form method="post" class="d-flex flex-wrap gap-2">
      <?= csrf_field() ?>
      <button class="btn btn-sm btn-outline-primary" name="action" value="run"<?= $ready && $token !== '' ? '' : ' disabled' ?>>
        <i class="bi bi-send"></i> รับข้อความ + ส่งการแจ้งเตือนเดี๋ยวนี้</button>
      <button class="btn btn-sm btn-outline-secondary" name="action" value="check_token"<?= $token !== '' ? '' : ' disabled' ?>>
        <i class="bi bi-plug"></i> ทดสอบการเชื่อมต่อ Telegram</button>
    </form>
    <div class="form-text">ปุ่ม "ส่งเดี๋ยวนี้" ส่งแม้อยู่ในช่วงเวลาเงียบ</div>
  </div>
</div>
  </div>

  <div class="col-xl-6 d-flex flex-column gap-3">
<?php if ($checkUser):
    $stLabel = ['sent' => ['ส่งแล้ว', 'success'], 'due' => ['รอส่งรอบถัดไป', 'primary'], 'old' => ['ไม่ส่ง: เกิน ' . TG_MAX_AGE_HOURS . ' ชม.', 'secondary'],
                'future' => ['ยังไม่ถึงเวลา', 'info']]; ?>
<div class="card border-primary" id="check">
  <div class="card-header d-flex align-items-center"><strong><i class="bi bi-list-check"></i> รายการแจ้งเตือนของ <?= h($checkUser['full_name']) ?></strong>
    <a class="ms-auto small" href="<?= h(url('admin/telegram')) ?>">ปิด</a></div>
  <?php if (!$checkItems): ?>
    <div class="card-body small text-muted">ตอนนี้ไม่มีรายการแจ้งเตือนจากระบบที่เลือก</div>
  <?php else: ?>
    <ul class="list-group list-group-flush small">
      <?php foreach ($checkItems as $n): [$lab, $col] = $stLabel[$n['status']]; ?>
        <li class="list-group-item d-flex gap-2 align-items-start">
          <div class="flex-grow-1">
            <div class="fw-semibold"><?= h($n['title']) ?></div>
            <div class="text-muted"><?= h(mb_strimwidth((string)$n['text'], 0, 120, '…')) ?></div>
            <div class="text-muted">เวลาแจ้งเตือน <?= h(thai_date(substr((string)$n['time'], 0, 10))) ?> <?= h(substr((string)$n['time'], 11, 5)) ?> น.
              <span class="badge text-bg-<?= $col ?>"><?= h($lab) ?></span>
              <?php if ($n['sent_at']): ?>· ส่ง/บันทึกว่าส่ง <?= h(thai_date(substr($n['sent_at'], 0, 10))) ?> <?= h(substr($n['sent_at'], 11, 5)) ?> น.<?php endif; ?></div>
          </div>
          <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="send_item"><input type="hidden" name="user_id" value="<?= (int)$checkUser['id'] ?>">
            <input type="hidden" name="hash" value="<?= h($n['hash']) ?>">
            <button class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-send"></i> <?= $n['status'] === 'sent' ? 'ส่งซ้ำ' : 'ส่งรายการนี้' ?></button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
    <div class="card-footer small text-muted">"ส่งแล้ว" ที่ผู้ใช้ไม่ได้รับ: ส่วนใหญ่เกิดจากเรื่องนั้นมีอยู่แล้วตอนผู้ใช้กดเชื่อมต่อ (ระบบจึงไม่ส่งย้อนหลัง) — กด "ส่งซ้ำ" ได้
      · "รอส่งรอบถัดไป" ค้างนาน: ตรวจ Task Scheduler และช่วงเวลาเงียบ</div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php $caSaved = is_file(APP_ROOT . '/' . TG_CA_FILE);
      $tlsProblem = preg_match('/self-signed|local issuer|certificate/i', $lastResult . ' ' . implode(' ', $errors)); ?>
<?php if ($tlsChain !== null || $tlsProblem || $caSaved): ?>
<div class="card<?= $tlsProblem && !$caSaved ? ' border-warning' : '' ?>" id="tls">
  <div class="card-header"><strong><i class="bi bi-shield-lock"></i> ใบรับรอง HTTPS ของเครือข่าย</strong></div>
  <div class="card-body small">
    <p>ถ้าขึ้น <code>self-signed certificate in certificate chain</code> แปลว่าไฟร์วอลล์/ระบบรักษาความปลอดภัยของเครือข่ายสำนักงาน
      <strong>ตรวจ HTTPS (SSL inspection)</strong> และใช้ใบรับรองของตนเองแทนของ Telegram — ระบบจึงไม่เชื่อถือ
      แก้ได้โดย (1) ขอฝ่าย IT ยกเว้น <code>api.telegram.org</code> จากการตรวจ HTTPS หรือ (2) ตรวจใบรับรองด้านล่าง แล้วกด "เชื่อถือ" ใบรากของไฟร์วอลล์</p>
    <?php if ($caSaved): ?>
      <form method="post" class="alert alert-info py-2 d-flex align-items-center gap-2 mb-2" onsubmit="return confirm('ลบใบรับรองที่บันทึกไว้?')">
        <?= csrf_field() ?><input type="hidden" name="action" value="tls_forget">
        <span><i class="bi bi-check2-circle"></i> ใช้ใบรับรองที่บันทึกไว้ใน <code><?= h(TG_CA_FILE) ?></code></span>
        <button class="btn btn-sm btn-outline-danger ms-auto">ลบ</button>
      </form>
    <?php endif; ?>
    <?php if ($tlsChain !== null): ?>
      <ol class="list-group list-group-numbered mb-2">
        <?php foreach ($tlsChain as $c): ?>
          <li class="list-group-item">
            <div class="fw-semibold"><?= h($c['subject']) ?>
              <?php if ($c['self_signed']): ?><span class="badge text-bg-warning">ใบราก (self-signed)</span><?php endif; ?></div>
            <div class="text-muted">ออกโดย: <?= h($c['issuer']) ?> · หมดอายุ <?= h($c['valid_to']) ?></div>
            <div class="font-monospace text-break" style="font-size:.75em">SHA-256 <?= h($c['sha256']) ?></div>
            <?php if ($c['self_signed']): ?>
              <form method="post" class="mt-1" onsubmit="return confirm(<?= h(json_encode('เชื่อถือใบรับรอง "' . $c['subject'] . '"?' . "\n" . 'ควรเป็นชื่อไฟร์วอลล์/หน่วยงานของท่านเท่านั้น', JSON_UNESCAPED_UNICODE)) ?>)">
                <?= csrf_field() ?><input type="hidden" name="action" value="tls_trust"><input type="hidden" name="sha256" value="<?= h($c['sha256']) ?>">
                <button class="btn btn-sm btn-warning"><i class="bi bi-shield-check"></i> เชื่อถือใบรับรองนี้</button>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ol>
      <div class="text-muted">ใบรากควรเป็นชื่อไฟร์วอลล์/หน่วยงานของท่าน (เช่น FortiGate, Sophos, Palo Alto, กระทรวง/สำนักงาน) — ถ้าไม่รู้จักชื่อ ให้สอบถามฝ่าย IT ก่อนกดเชื่อถือ
        <?php if (!array_filter($tlsChain, fn($c) => $c['self_signed'])): ?><br>ไม่พบใบราก self-signed ในชุดที่ส่งมา — ขอไฟล์ใบรับรองจากฝ่าย IT แล้วตั้งค่า TELEGRAM_CAINFO ใน config.local.php<?php endif; ?></div>
    <?php else: ?>
      <form method="post"><?= csrf_field() ?>
        <button class="btn btn-sm btn-outline-primary" name="action" value="tls_check"><i class="bi bi-search"></i> ตรวจใบรับรอง</button></form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<div class="card">
  <div class="card-header d-flex align-items-center"><strong><i class="bi bi-people"></i> ผู้ที่เชื่อมต่อ Telegram แล้ว</strong>
    <span class="badge text-bg-primary ms-2"><?= count($linked) ?></span>
    <?php if ($pending): ?><span class="small text-muted ms-auto">รอยืนยันรหัส <?= $pending ?> คน</span><?php endif; ?></div>
  <?php if (!$linked): ?>
    <div class="card-body small text-muted">ยังไม่มีผู้เชื่อมต่อ — ผู้ใช้เชื่อมต่อเองได้ที่ <a href="<?= h(url('account#telegram')) ?>">บัญชีผู้ใช้ → แจ้งเตือนผ่าน Telegram</a></div>
  <?php else: ?>
    <ul class="list-group list-group-flush">
      <?php foreach ($linked as $u): ?>
        <li class="list-group-item d-flex align-items-center gap-2">
          <div class="flex-grow-1">
            <div><?= h($u['full_name']) ?></div>
            <div class="small text-muted"><i class="bi bi-telegram"></i> <?= h($u['tg_name'] ?: '-') ?>
              · เชื่อมต่อ <?= $u['linked_at'] ? h(thai_date($u['linked_at'])) : '-' ?></div>
          </div>
          <a class="btn btn-sm btn-outline-primary" href="<?= h(url('admin/telegram?check=' . (int)$u['id'] . '#check')) ?>" title="ตรวจรายการแจ้งเตือน"><i class="bi bi-list-check"></i> ตรวจรายการ</a>
          <form method="post" onsubmit="return confirm('ยกเลิกการเชื่อมต่อ Telegram ของผู้ใช้นี้?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="unlink"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
            <button class="btn btn-sm btn-outline-danger" title="ยกเลิกการเชื่อมต่อ"><i class="bi bi-x-lg"></i></button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</div>
<div class="card">
  <div class="card-header"><strong><i class="bi bi-list-check"></i> ขั้นตอนตั้งค่าโดยย่อ</strong></div>
  <div class="card-body small">
    <ol class="mb-0 ps-3">
      <li>ใน Telegram คุยกับ <strong>@BotFather</strong> → <code>/newbot</code> → ตั้งชื่อ และ username (ลงท้ายด้วย <code>bot</code>) → คัดลอก token</li>
      <li>วาง token ในช่อง "Bot token" ด้านซ้าย → บันทึก</li>
      <li>ตั้ง <a href="<?= h(url('admin/settings')) ?>">URL ของระบบ</a> เป็นที่อยู่ที่มือถือเปิดได้ (สำหรับลิงก์ "เปิดในระบบ")</li>
      <li>ตั้ง Windows Task Scheduler ให้รัน <code>tools\telegram_cron.php</code> ทุก 1–5 นาที</li>
      <li>เจ้าหน้าที่แต่ละคน: <a href="<?= h(url('account#telegram')) ?>">บัญชีผู้ใช้</a> → "เชื่อมต่อ Telegram" → กด Start ใน Telegram</li>
    </ol>
  </div>
</div>
  </div>
</div>
<?php require APP_ROOT . '/core/layout/footer.php'; ?>
