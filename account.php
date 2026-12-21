<?php
/** บัญชีของฉัน: รูปโปรไฟล์ แก้ไขข้อมูลส่วนตัว เปลี่ยนรหัสผ่าน ตั้ง/ลบ PIN · เชื่อมต่อ Telegram (core/telegram.php) — ทุกคนแก้ได้เฉพาะบัญชีตัวเอง */
require_once __DIR__ . '/core/bootstrap.php';
$user = require_login();
$pdo = db();
$setupPin = !empty($_GET['setup_pin']);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = post('action');
    if ($action === 'photo') {
        try {
            $rel = save_avatar($_FILES['photo'] ?? []);
            if (!$rel) {
                $errors[] = 'กรุณาเลือกรูปภาพ';
            } else {
                $old = $user['photo'] ?? null;
                $pdo->prepare('UPDATE core_users SET photo = ? WHERE id = ?')->execute([$rel, $user['id']]);
                delete_upload($old);
                audit_log('change_photo');
                flash('เปลี่ยนรูปโปรไฟล์เรียบร้อยแล้ว');
                redirect(url('account'));
            }
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    } elseif ($action === 'remove_photo') {
        $pdo->prepare('UPDATE core_users SET photo = NULL WHERE id = ?')->execute([$user['id']]);
        delete_upload($user['photo'] ?? null);
        flash('ลบรูปโปรไฟล์แล้ว');
        redirect(url('account'));
    } elseif ($action === 'profile') {
        $fullName = post('full_name');
        if ($fullName === '') {
            $errors[] = 'กรุณากรอกชื่อ-นามสกุล';
        } else {
            $wg = int_param('work_group_id');
            $pdo->prepare('UPDATE core_users SET full_name = ?, position = ?, work_group_id = ?, email = ?, phone = ?, nickname = ? WHERE id = ?')
                ->execute([$fullName, post('position') ?: null, isset(work_groups()[$wg]) ? $wg : null,
                           post('email') ?: null, post('phone') ?: null, mb_substr(post('nickname'), 0, 50) ?: null, $user['id']]);
            flash('บันทึกข้อมูลส่วนตัวเรียบร้อยแล้ว');
            redirect(url('account'));
        }
    } elseif ($action === 'password') {
        $st = $pdo->prepare('SELECT password_hash FROM core_users WHERE id = ?');
        $st->execute([$user['id']]);
        $hash = $st->fetchColumn();
        $new = (string)($_POST['new_password'] ?? '');
        if (!$hash || !password_verify((string)($_POST['current_password'] ?? ''), $hash)) {
            $errors[] = 'รหัสผ่านปัจจุบันไม่ถูกต้อง';
        } elseif (mb_strlen($new) < PASSWORD_MIN_LENGTH) {
            $errors[] = 'รหัสผ่านใหม่ต้องมีอย่างน้อย ' . PASSWORD_MIN_LENGTH . ' ตัวอักษร';
        } elseif ($new !== ($_POST['confirm_password'] ?? '')) {
            $errors[] = 'รหัสผ่านใหม่และยืนยันรหัสผ่านไม่ตรงกัน';
        } else {
            $pdo->prepare('UPDATE core_users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
            audit_log('change_password');
            flash('เปลี่ยนรหัสผ่านเรียบร้อยแล้ว');
            redirect(url('account'));
        }
    } elseif ($action === 'set_pin') {
        $pin = post('pin');
        if (!preg_match('/^\d{6}$/', $pin)) {
            $errors[] = 'PIN ต้องเป็นตัวเลข 6 หลัก';
        } elseif ($pin !== post('confirm_pin')) {
            $errors[] = 'PIN และยืนยัน PIN ไม่ตรงกัน';
        } elseif (find_user_by_pin($pin, $user['id'])) {
            $errors[] = 'PIN นี้มีผู้ใช้งานอยู่แล้ว กรุณาใช้ PIN อื่น';
        } else {
            $pdo->prepare('UPDATE core_users SET pin_hash = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $user['id']]);
            audit_log('set_pin');
            flash('ตั้ง PIN เรียบร้อยแล้ว');
            redirect($setupPin ? take_login_target(url('')) : url('account'));
        }
    } elseif ($action === 'remove_pin') {
        $pdo->prepare('UPDATE core_users SET pin_hash = NULL WHERE id = ?')->execute([$user['id']]);
        audit_log('remove_pin');
        flash('ลบ PIN เรียบร้อยแล้ว');
        redirect(url('account'));
    } elseif ($action === 'tg_code' && tg_ready() && tg_enabled()) {
        $link = tg_link_of($user['id']);
        if ($link && $link['chat_id']) {
            redirect(url('account#telegram'));                   // เชื่อมต่ออยู่แล้ว
        }
        tg_new_link_code($user['id']);
        redirect(url('account#telegram'));
    } elseif ($action === 'tg_check' && tg_ready() && tg_enabled()) {
        $msg = tg_run();                                         // รับข้อความ /start ที่เพิ่งกด (ไม่ต้องรอ Task Scheduler)
        $link = tg_link_of($user['id']);
        if ($link && $link['chat_id']) {
            flash('เชื่อมต่อ Telegram เรียบร้อยแล้ว');
        } elseif (str_starts_with($msg, 'ผิดพลาด')) {
            flash('ตรวจสอบไม่สำเร็จ — ' . $msg, 'danger');
        } else {
            flash('ยังไม่พบการกด Start จากบัญชีนี้ — เปิดลิงก์แล้วกด Start ใน Telegram ก่อน แล้วกดตรวจสอบอีกครั้ง', 'warning');
        }
        redirect(url('account#telegram'));
    } elseif ($action === 'tg_test' && tg_ready() && tg_enabled()) {
        $link = tg_link_of($user['id']);
        $res = $link && $link['chat_id'] ? tg_send($link['chat_id'], '🔔 ข้อความทดสอบจาก ' . tg_h(APP_NAME) . "
การแจ้งเตือนผ่าน Telegram ของคุณใช้งานได้") : ['ok' => false, 'description' => 'ยังไม่ได้เชื่อมต่อ'];
        flash(!empty($res['ok']) ? 'ส่งข้อความทดสอบแล้ว — ตรวจดูใน Telegram' : 'ส่งไม่สำเร็จ: ' . ($res['description'] ?? ''), !empty($res['ok']) ? 'success' : 'danger');
        redirect(url('account#telegram'));
    } elseif ($action === 'tg_unlink' && tg_ready()) {
        $link = tg_link_of($user['id']);
        if ($link && $link['chat_id'] && tg_enabled()) {
            tg_send($link['chat_id'], 'ยกเลิกการแจ้งเตือนจากระบบเรียบร้อยแล้ว');
        }
        tg_unlink($user['id']);
        audit_log('telegram_unlink', 'ยกเลิกการเชื่อมต่อ Telegram');
        flash('ยกเลิกการเชื่อมต่อ Telegram แล้ว');
        redirect(url('account#telegram'));
    }
}
$user = current_user(true);

$pageTitle = 'บัญชีของฉัน';
$active = 'account';
$bodyClass = trim(($bodyClass ?? '') . ' mod-theme theme-admin');   // เมนูบัญชีผู้ใช้: สีน้ำเงินเดียวกับเมนูหลัก
require APP_ROOT . '/core/layout/header.php';
?>
<?php if ($errors): ?><div class="alert alert-danger"><?= implode('<br>', array_map('h', $errors)) ?></div><?php endif; ?>
<?php if ($setupPin && !$user['has_pin']): ?>
  <div class="alert alert-warning d-flex flex-wrap gap-2 align-items-center">
    <span><i class="bi bi-shield-lock"></i> กรุณาตั้ง <strong>PIN 6 หลัก</strong> สำหรับใช้หน้าสแกน QR Code เบิกวัสดุ โดยไม่ต้องพิมพ์ชื่อผู้ใช้/รหัสผ่าน</span>
    <a class="ms-auto" href="<?= h(peek_login_target(url(''))) ?>">ข้ามไปก่อน</a>
  </div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-6">
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-person-bounding-box"></i> รูปโปรไฟล์</strong></div>
      <div class="card-body d-flex flex-wrap align-items-center gap-4">
        <div class="text-center">
          <div id="photoPreview"><?= user_avatar($user, 128, 'shadow-sm') ?></div>
          <?php if ($user['photo']): ?><a href="<?= h(upload_url($user['photo'])) ?>" target="_blank" class="small d-inline-block mt-2"><i class="bi bi-zoom-in"></i> ดูรูปเต็ม</a><?php endif; ?>
        </div>
        <div class="flex-grow-1" style="min-width:220px">
          <form method="post" enctype="multipart/form-data" id="photoForm">
            <?= csrf_field() ?><input type="hidden" name="action" value="photo">
            <label class="form-label"><?= $user['photo'] ? 'เปลี่ยนรูป' : 'เพิ่มรูป' ?></label>
            <input type="file" name="photo" id="photoInput" accept="image/jpeg,image/png,image/webp,image/gif" class="form-control mb-2" required>
            <div class="form-text mb-2">JPG / PNG / WEBP ไม่เกิน <?= (int)(UPLOAD_MAX_BYTES / 1048576) ?> MB — ระบบตัดเป็นรูปสี่เหลี่ยมจัตุรัสให้อัตโนมัติ (แสดงที่เมนูด้านบนและหน้าหลัก)</div>
            <button class="btn btn-primary" id="photoSave" disabled><i class="bi bi-upload"></i> บันทึกรูป</button>
          </form>
          <?php if ($user['photo']): ?>
            <form method="post" class="mt-2" data-confirm="ลบรูปโปรไฟล์?"><?= csrf_field() ?><input type="hidden" name="action" value="remove_photo">
              <button class="btn btn-link text-danger btn-sm p-0"><i class="bi bi-trash"></i> ลบรูป</button></form>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <script>
    document.getElementById('photoInput').addEventListener('change', e => {
      const f = e.target.files[0], save = document.getElementById('photoSave');
      save.disabled = !f;
      if (!f || !f.type.startsWith('image/')) return;
      const img = document.createElement('img');
      img.className = 'avatar shadow-sm'; img.style.cssText = 'width:128px;height:128px';
      img.src = URL.createObjectURL(f);
      const box = document.getElementById('photoPreview'); box.innerHTML = ''; box.appendChild(img);
    });
    </script>

    <form method="post" class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-person"></i> ข้อมูลส่วนตัว</strong></div>
      <div class="card-body row g-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="profile">
        <div class="col-12"><label class="form-label">ชื่อ-นามสกุล</label><input name="full_name" class="form-control" required value="<?= h($user['full_name']) ?>"></div>
        <div class="col-md-8"><label class="form-label">ตำแหน่ง <small class="text-muted">(พิมพ์ในเอกสาร เช่น ใบเบิกวัสดุ)</small></label><input name="position" class="form-control" value="<?= h($user['position']) ?>"></div>
        <div class="col-md-4"><label class="form-label">ชื่อเล่น</label><input name="nickname" class="form-control" maxlength="50" value="<?= h($user['nickname'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">กลุ่มงาน</label>
          <select name="work_group_id" class="form-select"><option value="">— ไม่ระบุ —</option>
            <?php foreach (work_groups() as $gid => $gname): ?><option value="<?= (int)$gid ?>" <?= (int)$user['work_group_id'] === (int)$gid ? 'selected' : '' ?>><?= h($gname) ?></option><?php endforeach; ?>
          </select></div>
        <div class="col-md-6"><label class="form-label">อีเมล</label><input name="email" type="email" class="form-control" value="<?= h($user['email']) ?>"></div>
        <div class="col-md-6"><label class="form-label">โทรศัพท์</label><input name="phone" class="form-control" value="<?= h($user['phone']) ?>"></div>
        <div class="col-12 small text-muted">ชื่อผู้ใช้: <strong><?= h($user['username'] ?: '— (ใช้ PIN อย่างเดียว)') ?></strong></div>
      </div>
      <div class="card-footer"><button class="btn btn-primary">บันทึก</button></div>
    </form>

    <div class="card">
      <div class="card-header"><strong><i class="bi bi-shield-check"></i> สิทธิ์การใช้งาน</strong></div>
      <ul class="list-group list-group-flush">
        <?php if ($user['is_superadmin']): ?><li class="list-group-item"><i class="bi bi-star-fill text-warning"></i> ผู้ดูแลระบบกลาง (มีสิทธิ์สูงสุดทุกระบบ)</li><?php endif; ?>
        <?php foreach (accessible_modules($user) as $m): ?>
          <li class="list-group-item d-flex"><span><?= module_logo($m, 18) ?> <?= h($m['name']) ?></span>
            <span class="ms-auto text-muted small"><?= h(role_short($m['key'], module_role($m['key'], $user))) ?></span></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>

  <div class="col-lg-6">
    <?php if ($user['has_password']): ?>
    <form method="post" class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-key"></i> เปลี่ยนรหัสผ่าน</strong></div>
      <div class="card-body">
        <?= csrf_field() ?><input type="hidden" name="action" value="password">
        <div class="mb-2"><label class="form-label">รหัสผ่านปัจจุบัน</label><input type="password" name="current_password" class="form-control" required autocomplete="current-password"></div>
        <div class="mb-2"><label class="form-label">รหัสผ่านใหม่</label><input type="password" name="new_password" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" required autocomplete="new-password"></div>
        <div class="mb-0"><label class="form-label">ยืนยันรหัสผ่านใหม่</label><input type="password" name="confirm_password" class="form-control" minlength="<?= PASSWORD_MIN_LENGTH ?>" required autocomplete="new-password"></div>
      </div>
      <div class="card-footer"><button class="btn btn-primary">เปลี่ยนรหัสผ่าน</button></div>
    </form>
    <?php endif; ?>

    <form method="post" class="card" id="pin">
      <div class="card-header d-flex align-items-center"><strong><i class="bi bi-grid-3x3-gap"></i> PIN 6 หลัก</strong>
        <span class="ms-auto badge <?= $user['has_pin'] ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $user['has_pin'] ? 'ตั้งแล้ว' : 'ยังไม่ได้ตั้ง' ?></span></div>
      <div class="card-body">
        <p class="small text-muted">ใช้เข้าระบบแบบรวดเร็ว เช่น หน้าสแกน QR Code เบิกวัสดุ — PIN ต้องไม่ซ้ำกับผู้อื่น และเก็บแบบเข้ารหัส (ลืมต้องตั้งใหม่)</p>
        <?= csrf_field() ?><input type="hidden" name="action" value="set_pin">
        <div class="row g-2">
          <div class="col-6"><label class="form-label">PIN ใหม่</label><input type="password" name="pin" inputmode="numeric" pattern="\d{6}" maxlength="6" class="form-control" required autocomplete="off" <?= $setupPin ? 'autofocus' : '' ?>></div>
          <div class="col-6"><label class="form-label">ยืนยัน PIN</label><input type="password" name="confirm_pin" inputmode="numeric" pattern="\d{6}" maxlength="6" class="form-control" required autocomplete="off"></div>
        </div>
      </div>
      <div class="card-footer d-flex gap-2">
        <button class="btn btn-primary"><?= $user['has_pin'] ? 'เปลี่ยน PIN' : 'ตั้ง PIN' ?></button>
      </div>
    </form>
    <?php if ($user['has_pin']): ?>
      <form method="post" class="mt-2 text-end" data-confirm="ลบ PIN ของคุณ? หลังลบจะเข้าใช้ด้วย PIN ไม่ได้">
        <?= csrf_field() ?><input type="hidden" name="action" value="remove_pin">
        <button class="btn btn-link text-danger btn-sm">ลบ PIN</button>
      </form>
    <?php endif; ?>

    <?php if (!tg_ready() || !tg_enabled()):
        // ยังเปิดใช้ไม่ได้ — แสดงการ์ดพร้อมเหตุผล (ผู้ดูแลระบบกลางมีลิงก์ไปหน้าตั้งค่า)
        $tgWhy = !tg_ready() ? 'ยังไม่ได้สร้างตารางของระบบ (migration 20261220_core_telegram.sql)'
               : (tg_token() === '' ? 'ผู้ดูแลระบบยังไม่ได้ตั้งค่า Telegram Bot' : 'ผู้ดูแลระบบปิดการแจ้งเตือนทาง Telegram ไว้');
    ?>
    <div class="card mt-3" id="telegram">
      <div class="card-header d-flex align-items-center"><strong><i class="bi bi-telegram"></i> แจ้งเตือนผ่าน Telegram</strong>
        <span class="ms-auto badge text-bg-secondary">ยังไม่เปิดใช้</span></div>
      <div class="card-body small text-muted">
        <?= h($tgWhy) ?> — เมื่อเปิดใช้แล้วจะเชื่อมต่อ Telegram เพื่อรับการแจ้งเตือนปฏิทินการปฏิบัติงานได้ที่การ์ดนี้
        <?php if ($user['is_superadmin']): ?><div class="mt-2"><a class="btn btn-sm btn-outline-primary" href="<?= h(url('admin/telegram')) ?>"><i class="bi bi-gear"></i> ไปที่หน้าตั้งค่า Telegram</a></div><?php endif; ?>
      </div>
    </div>
    <?php else:
        // แจ้งเตือนผ่าน Telegram: สร้างรหัส → เปิด t.me/<bot>?start=<รหัส> (หรือสแกน QR ด้วยมือถือ) → กด Start → ระบบผูกบัญชี
        $tgLink = tg_link_of($user['id']);
        $tgBot = tg_setting('telegram_bot_username');
        $tgOn = $tgLink && $tgLink['chat_id'];
        $tgCode = !$tgOn && $tgLink && $tgLink['link_code'] && strtotime((string)$tgLink['code_expires']) > time() ? $tgLink['link_code'] : null;
        $tgUrl = $tgCode && $tgBot ? 'https://t.me/' . $tgBot . '?start=' . $tgCode : null;
        $tgMods = array_map(fn($k) => tg_available_modules()[$k], tg_selected_modules());
    ?>
    <div class="card mt-3" id="telegram">
      <div class="card-header d-flex align-items-center"><strong><i class="bi bi-telegram"></i> แจ้งเตือนผ่าน Telegram</strong>
        <span class="ms-auto badge <?= $tgOn ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $tgOn ? 'เชื่อมต่อแล้ว' : 'ยังไม่ได้เชื่อมต่อ' ?></span></div>
      <div class="card-body">
        <p class="small text-muted">รับการแจ้งเตือนจาก <?= h(implode(', ', $tgMods)) ?> ทาง Telegram — เช่น ได้รับมอบหมายกิจกรรม เตือนกิจกรรมวันนี้/พรุ่งนี้
          (ไม่ส่งช่วงเวลาเงียบที่ผู้ดูแลกำหนด)</p>
        <?php if ($tgOn): ?>
          <div class="mb-3"><i class="bi bi-person-check text-success"></i> เชื่อมต่อกับ <strong><?= h($tgLink['tg_name'] ?: 'Telegram') ?></strong>
            <span class="small text-muted">· ตั้งแต่ <?= h(thai_date((string)$tgLink['linked_at'])) ?></span></div>
          <form method="post" class="d-flex flex-wrap gap-2">
            <?= csrf_field() ?>
            <button class="btn btn-outline-primary btn-sm" name="action" value="tg_test"><i class="bi bi-send"></i> ส่งข้อความทดสอบ</button>
            <button class="btn btn-outline-danger btn-sm ms-auto" name="action" value="tg_unlink"
                    onclick="return confirm('ยกเลิกการแจ้งเตือนผ่าน Telegram?')"><i class="bi bi-x-circle"></i> ยกเลิกการเชื่อมต่อ</button>
          </form>
        <?php elseif ($tgUrl): ?>
          <div class="d-flex flex-wrap gap-3 align-items-center">
            <div class="tg-qr border rounded p-1 bg-white"><?php
              require_once APP_ROOT . '/libs/phpqrcode/qrlib.php';
              $rows = QRcode::text($tgUrl, false, QR_ECLEVEL_L, 1, 0);
              $path = '';
              foreach ($rows as $y => $row) {
                  for ($x = 0, $len = strlen($row); $x < $len; $x++) {
                      if ($row[$x] === '1') {
                          $path .= 'M' . ($x + 2) . ' ' . ($y + 2) . 'h1v1h-1z';
                      }
                  }
              }
              $sz = count($rows) + 4;
              echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $sz . ' ' . $sz . '" width="132" height="132" shape-rendering="crispEdges" role="img" aria-label="QR Code เชื่อมต่อ Telegram">'
                 . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
            ?></div>
            <div class="flex-grow-1" style="min-width:200px">
              <ol class="small ps-3 mb-2">
                <li>กดปุ่มด้านล่าง (หรือสแกน QR ด้วยมือถือ) เพื่อเปิด Telegram</li>
                <li>กด <strong>Start / เริ่ม</strong> ในแชตกับ @<?= h($tgBot) ?></li>
                <li>กลับมากด "ตรวจสอบการเชื่อมต่อ"</li>
              </ol>
              <a class="btn btn-primary btn-sm mb-2" href="<?= h($tgUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-telegram"></i> เปิด Telegram</a>
              <form method="post" class="d-inline"><?= csrf_field() ?>
                <button class="btn btn-outline-success btn-sm mb-2" name="action" value="tg_check"><i class="bi bi-arrow-repeat"></i> ตรวจสอบการเชื่อมต่อ</button></form>
              <div class="small text-muted">ลิงก์ใช้ได้ถึง <?= h(substr((string)$tgLink['code_expires'], 11, 5)) ?> น. · ห้ามส่งลิงก์นี้ให้ผู้อื่น</div>
            </div>
          </div>
        <?php else: ?>
          <form method="post"><?= csrf_field() ?>
            <button class="btn btn-primary" name="action" value="tg_code"<?= $tgBot ? '' : ' disabled' ?>><i class="bi bi-telegram"></i> เชื่อมต่อ Telegram</button>
            <?php if (!$tgBot): ?><div class="small text-danger mt-1">ผู้ดูแลระบบยังตั้งค่า bot ไม่ครบ</div><?php endif; ?>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php require APP_ROOT . '/core/layout/footer.php'; ?>
