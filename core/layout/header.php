<?php
/**
 * ส่วนหัว + เมนูด้านบนที่ใช้ร่วมกันทุกระบบ
 * ตัวแปรที่หน้าเรียกใช้กำหนดได้ก่อน require:
 *   $pageTitle  หัวข้อหน้า
 *   $module     key ของระบบปัจจุบัน (null = หน้าระบบกลาง)
 *   $active     id ของเมนูที่เลือก
 *   $useLeaflet true เพื่อโหลดไลบรารีแผนที่
 *   $headExtra  HTML เพิ่มใน <head>
 *   $pageActions HTML ปุ่มด้านขวาของหัวข้อหน้า (ไม่บังคับ)
 */
$user = current_user();
$pageTitle = $pageTitle ?? APP_NAME;
$module = $module ?? null;
$active = $active ?? '';
$navMods = accessible_modules($user);   // ไม่ได้ login = เฉพาะระบบที่เปิดให้ผู้เยี่ยมชม (guest_role) · ชื่อเฉพาะ — กันชนกับตัวแปรของหน้าที่เรียก (เช่น $mods ในหน้าผู้ใช้งาน)
// แสดง 7 ระบบแรก (ตามลำดับที่ผู้ใช้จัด) ที่เหลือรวมในเมนู "ระบบอื่นๆ" — เหลือระบบเดียว = แสดงเป็นเมนูระบบเลย (ไม่ต้องมี "ระบบอื่นๆ")
$navLimit = count($navMods) <= 8 ? 8 : 7;
$navMore = array_slice($navMods, $navLimit, null, true);
$navMain = array_slice($navMods, 0, $navLimit, true);
$cur = $module ? module_def($module) : null;
$notifs = $user ? user_notifications($user) : [];
$unread = $user ? unread_notification_count($notifs, $user) : 0;
$navActive = fn(bool $on) => $on ? ' active' : '';
?><!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= h(csrf_token()) ?>">
<title><?= h($pageTitle) ?> · <?= h($cur['short'] ?? ORG_NAME) ?></title>
<link rel="icon" type="image/png" href="<?= h(url('assets/img/favicon.png')) ?>">
<link rel="apple-touch-icon" href="<?= h(url('assets/img/apple-touch-icon.png')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Prompt:wght@400;500;600&family=Sarabun:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
<?php if (!empty($useLeaflet)): ?><link href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" rel="stylesheet" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous"><?php endif; ?>
<link href="<?= h(asset_v('assets/css/app.css')) ?>" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.7.1.min.js" integrity="sha384-1H217gwSVyLSIfaLxHbE7dRb3v4mYCKbpQvzx0cegeju1MVsGrX5xXxAvs/HgeFs" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz" crossorigin="anonymous"></script>
<script>
  document.documentElement.classList.add('js-reveal');   // animation กล่อง ([data-reveal] .reveal-item) — ไม่มี JS = แสดงปกติ
  const BASE_URL_JS = <?= json_encode(BASE_URL) ?>;
  const CSRF_TOKEN = <?= json_encode(csrf_token()) ?>;
  // ส่ง CSRF token ไปกับทุกคำขอ AJAX ของ jQuery
  $.ajaxSetup({ headers: { 'X-CSRF-Token': CSRF_TOKEN } });
</script>
<?= $headExtra ?? '' ?>
</head>
<body class="<?= h($bodyClass ?? '') ?>">
<nav class="navbar navbar-dark navbar-expand-xl app-nav sticky-top">
  <div class="container-fluid">
    <a class="navbar-brand app-brand" href="<?= h(url('')) ?>" title="ระบบบริหารจัดการ สำนักงานสถิติจังหวัดขอนแก่น">
      <img src="<?= h(url('assets/img/logo.png')) ?>" alt="" class="brand-logo">
      <span class="brand-text"><small>ระบบบริหารจัดการ</small><strong>สำนักงานสถิติจังหวัดขอนแก่น</strong></span>
    </a>

    <?php if ($user): ?>
    <div class="d-flex align-items-center gap-1 order-xl-last ms-auto">
      <!-- การแจ้งเตือน -->
      <div class="dropdown">
        <button class="btn nav-icon-btn position-relative" type="button" id="notifBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="การแจ้งเตือน">
          <i class="bi bi-bell<?= $unread ? '-fill' : '' ?>"></i>
          <?php if ($unread): ?><span class="notif-badge" id="notifBadge"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
        </button>
        <div class="dropdown-menu dropdown-menu-end notif-menu shadow" aria-labelledby="notifBtn">
          <div class="notif-head"><strong><i class="bi bi-bell"></i> การแจ้งเตือน</strong>
            <?php if ($notifs): ?><span class="small text-muted"><?= count($notifs) ?> รายการ</span><?php endif; ?></div>
          <div class="notif-list">
            <?php foreach ($notifs as $__n): $__isNew = !$user['notif_seen_at'] || $__n['time'] > $user['notif_seen_at']; ?>
              <a class="notif-item<?= $__isNew ? ' is-new' : '' ?>" href="<?= h($__n['href']) ?>">
                <span class="notif-icon text-bg-<?= h($__n['color']) ?>"><i class="bi <?= h($__n['icon']) ?>"></i></span>
                <span class="min-w-0">
                  <span class="d-block fw-semibold"><?= h($__n['title']) ?></span>
                  <?php if ($__n['text'] !== ''): ?><span class="d-block small text-muted"><?= h($__n['text']) ?></span><?php endif; ?>
                  <span class="d-block notif-time"><?= h(time_ago($__n['time'])) ?></span>
                </span>
              </a>
            <?php endforeach; ?>
            <?php if (!$notifs): ?><div class="text-center text-muted py-4 small"><i class="bi bi-check2-circle fs-3 d-block"></i>ไม่มีการแจ้งเตือน</div><?php endif; ?>
          </div>
        </div>
      </div>
      <!-- บัญชีผู้ใช้ -->
      <div class="dropdown">
        <button class="btn nav-icon-btn d-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="บัญชีผู้ใช้">
          <?= user_avatar($user, 32, 'nav-avatar') ?>
          <span class="text-start lh-sm user-chip">
            <span class="d-block"><?= h($user['full_name']) ?></span>
            <small><?= $user['via_pin'] ? 'ยืนยันตัวตนด้วย PIN' : h($user['work_group'] ?: ($user['position'] ?: '')) ?></small>
          </span>
        </button>
        <ul class="dropdown-menu dropdown-menu-end shadow">
          <li class="dropdown-header d-flex align-items-center gap-2"><?= user_avatar($user, 40) ?><span><?= h($user['full_name']) ?><?php if ($user['username']): ?><br><small class="font-monospace"><?= h($user['username']) ?></small><?php endif; ?></span></li>
          <li><a class="dropdown-item<?= $navActive(!$module && $active === 'account') ?>" href="<?= h(url('account')) ?>"><i class="bi bi-person-gear"></i> บัญชีของฉัน</a></li>
          <li><a class="dropdown-item<?= $navActive(!$module && $active === 'notebook') ?>" href="<?= h(url('notebook')) ?>"><i class="bi bi-journal-bookmark"></i> สมุดบันทึก</a></li>
          <li><a class="dropdown-item<?= $navActive(!$module && $active === 'shares') ?>" href="<?= h(url('shares')) ?>"><i class="bi bi-megaphone"></i> แชร์ข้อความ</a></li>
          <li><a class="dropdown-item d-flex align-items-center<?= $navActive(!$module && $active === 'messages') ?>" href="<?= h(url('messages')) ?>"><i class="bi bi-envelope me-1"></i> กล่องจดหมาย<?php if ($__mu = msg_unread_count((int)$user['id'])): ?><span class="badge rounded-pill text-bg-danger ms-auto"><?= $__mu > 99 ? '99+' : $__mu ?></span><?php endif; ?></a></li>
          <li><a class="dropdown-item<?= $navActive(!$module && $active === 'staff') ?>" href="<?= h(url('staff')) ?>"><i class="bi bi-people"></i> บุคลากรสถิติขอนแก่น</a></li>
          <li><a class="dropdown-item<?= $navActive(!$module && $active === 'manual') ?>" href="<?= h(url('manual')) ?>"><i class="bi bi-book"></i> คู่มือการใช้งาน</a></li>
          <li><a class="dropdown-item" href="<?= h(url('#arrange')) ?>"><i class="bi bi-arrows-move"></i> จัดเรียงเมนูระบบ</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><a class="dropdown-item text-danger" href="<?= h(url('logout')) ?>"><i class="bi bi-box-arrow-right"></i> ออกจากระบบ</a></li>
        </ul>
      </div>
      <button class="navbar-toggler ms-1" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="เมนู">
        <span class="navbar-toggler-icon"></span>
      </button>
    </div>
    <?php else: /* ผู้เยี่ยมชม: ปุ่มเข้าสู่ระบบ */ ?>
    <div class="d-flex align-items-center gap-1 order-xl-last ms-auto">
      <?php if (!(!$module && $active === 'home')): /* หน้าหลักมีปุ่มเข้าสู่ระบบในส่วนทักทายแล้ว */ ?>
      <a href="<?= h(url('login')) ?>" class="btn btn-light btn-login" data-login-modal><i class="bi bi-box-arrow-in-right"></i> <span class="d-none d-sm-inline">เข้าสู่ระบบ</span></a>
      <?php endif; ?>
      <button class="navbar-toggler ms-1" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="เมนู">
        <span class="navbar-toggler-icon"></span>
      </button>
    </div>
    <?php endif; ?>

    <div class="collapse navbar-collapse" id="mainNav">
      <ul class="navbar-nav me-auto">
        <li class="nav-item"><a class="nav-link<?= $navActive(!$module && $active === 'home') ?>" href="<?= h(url('')) ?>"><i class="bi bi-house-door"></i> หน้าหลัก</a></li>
        <?php foreach ($navMain as $__m): $__isCur = $module === $__m['key']; ?>
          <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle<?= $navActive($__isCur) ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
              <?= h($__m['short']) ?></a>
            <ul class="dropdown-menu shadow">
              <li class="dropdown-header"><?= h($__m['name']) ?></li>
              <?php foreach ($__m['menu'] as $__item): if (!menu_item_visible($__m['key'], $__item, $user)) continue; ?>
                <li><a class="dropdown-item<?= $navActive($__isCur && $active === $__item['id']) ?>" href="<?= h(module_url($__m['key'], $__item['href'])) ?>"
                   <?= !empty($__item['target']) ? 'target="' . h($__item['target']) . '"' : '' ?>><i class="bi <?= h($__item['icon']) ?>"></i> <?= h($__item['label']) ?></a></li>
              <?php endforeach; ?>
            </ul>
          </li>
        <?php endforeach; ?>
        <?php if ($navMore): $__isCurMore = $module !== null && isset($navMore[$module]);   // หน้าระบบกลาง $module = null (PHP 8.5: ห้ามใช้ null เป็น key) ?>
          <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle<?= $navActive($__isCurMore) ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
              <i class="bi bi-grid-3x3-gap"></i> ระบบอื่นๆ<?= $__isCurMore ? ': ' . h($navMore[$module]['short']) : '' ?></a>
            <ul class="dropdown-menu shadow more-menu">
              <?php foreach ($navMore as $__m): $__isCur = $module === $__m['key']; ?>
                <li class="dropdown-header d-flex align-items-center gap-1"><?= module_logo($__m, 18) ?> <?= h($__m['name']) ?></li>
                <?php foreach ($__m['menu'] as $__item): if (!menu_item_visible($__m['key'], $__item, $user)) continue; ?>
                  <li><a class="dropdown-item<?= $navActive($__isCur && $active === $__item['id']) ?>" href="<?= h(module_url($__m['key'], $__item['href'])) ?>"
                     <?= !empty($__item['target']) ? 'target="' . h($__item['target']) . '"' : '' ?>><i class="bi <?= h($__item['icon']) ?>"></i> <?= h($__item['label']) ?></a></li>
                <?php endforeach; ?>
                <li><hr class="dropdown-divider"></li>
              <?php endforeach; ?>
              <?php if ($user): ?><li><a class="dropdown-item small text-muted" href="<?= h(url('#arrange')) ?>"><i class="bi bi-arrows-move"></i> จัดเรียงระบบในเมนู</a></li><?php endif; ?>
            </ul>
          </li>
        <?php endif; ?>
        <?php if (!empty($user['is_superadmin'])): $__isAdm = !$module && in_array($active, ['users', 'projects', 'links', 'settings', 'telegram', 'audit'], true); ?>
          <li class="nav-item dropdown">
            <a class="nav-link dropdown-toggle<?= $navActive($__isAdm) ?>" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-shield-lock"></i> ผู้ดูแลระบบ</a>
            <ul class="dropdown-menu shadow">
              <li><a class="dropdown-item<?= $navActive(!$module && $active === 'users') ?>" href="<?= h(url('admin/users')) ?>"><i class="bi bi-people"></i> ผู้ใช้งานและสิทธิ์</a></li>
              <li><a class="dropdown-item<?= $navActive(!$module && $active === 'links') ?>" href="<?= h(url('admin/links')) ?>"><i class="bi bi-link-45deg"></i> ลิงก์และเครื่องมือ</a></li>
              <li><a class="dropdown-item<?= $navActive(!$module && $active === 'settings') ?>" href="<?= h(url('admin/settings')) ?>"><i class="bi bi-sliders"></i> ตั้งค่าระบบ</a></li>
              <li><a class="dropdown-item<?= $navActive(!$module && $active === 'telegram') ?>" href="<?= h(url('admin/telegram')) ?>"><i class="bi bi-telegram"></i> แจ้งเตือน Telegram</a></li>
              <li><a class="dropdown-item<?= $navActive(!$module && $active === 'audit') ?>" href="<?= h(url('admin/audit')) ?>"><i class="bi bi-journal-text"></i> บันทึกการใช้งาน</a></li>
            </ul>
          </li>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</nav>

<?php if ($cur): /* แถบเมนูย่อยของระบบปัจจุบัน */ ?>
<div class="mod-bar no-print">
  <div class="container-fluid">
    <span class="mod-bar-name" style="--mod-color:<?= h($cur['color']) ?>"><?= module_logo($cur, 24) ?> <span class="d-none d-sm-inline"><?= h($cur['short']) ?></span></span>
    <nav class="mod-bar-links">
      <?php foreach ($cur['menu'] as $__item): if (!menu_item_visible($cur['key'], $__item, $user)) continue; ?>
        <a href="<?= h(module_url($cur['key'], $__item['href'])) ?>" class="<?= $active === $__item['id'] ? 'active' : '' ?>"
           <?= !empty($__item['target']) ? 'target="' . h($__item['target']) . '"' : '' ?>><i class="bi <?= h($__item['icon']) ?>"></i> <?= h($__item['label']) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
</div>
<?php endif; ?>

<?php if (!$user): /* popup เข้าสู่ระบบ (ผู้เยี่ยมชม) — ปุ่ม/ลิงก์ที่มี data-login-modal จะเปิด popup นี้ */ ?>
<div class="modal fade" id="loginModal" tabindex="-1" aria-labelledby="loginModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered" style="max-width:420px">
    <form class="modal-content login-modal" method="post" action="<?= h(url('login')) ?>" id="loginForm" novalidate>
      <button type="button" class="btn-close position-absolute top-0 end-0 m-3 z-3" data-bs-dismiss="modal" aria-label="ปิด"></button>
      <div class="modal-body p-4 pt-5">
        <div class="text-center mb-4">
          <img src="<?= h(url('assets/img/logo.png')) ?>" alt="" class="auth-logo" style="height:80px">
          <h2 class="h5 mt-3 mb-1" id="loginModalTitle">เข้าสู่ระบบ</h2>
          <p class="text-muted small mb-0">ระบบบริหารจัดการ <?= h(ORG_NAME) ?></p>
        </div>
        <?php if (!empty($_SESSION['session_expired'])): unset($_SESSION['session_expired']); ?>
          <div class="alert alert-warning py-2 small"><i class="bi bi-clock-history"></i> ออกจากระบบอัตโนมัติ เนื่องจากไม่มีการใช้งานเกิน <?= (int)SESSION_IDLE_MINUTES ?> นาที กรุณาเข้าสู่ระบบอีกครั้ง</div>
        <?php elseif (!empty($_GET['login']) && !empty($_SESSION['redirect_after_login'])): ?>
          <div class="alert alert-info py-2 small"><i class="bi bi-info-circle"></i> กรุณาเข้าสู่ระบบเพื่อใช้งานหน้าที่ต้องการ</div>
        <?php endif; ?>
        <div class="alert alert-danger py-2 small d-none" id="loginError"></div>
        <?= csrf_field() ?>
        <input type="hidden" name="ajax" value="1"><input type="hidden" name="return" id="loginReturn">
        <div class="mb-3">
          <label class="form-label" for="loginUser">ชื่อผู้ใช้</label>
          <input name="username" id="loginUser" class="form-control form-control-lg" required autocomplete="username">
        </div>
        <div class="mb-4">
          <label class="form-label" for="loginPass">รหัสผ่าน</label>
          <div class="input-group input-group-lg">   <!-- ปุ่มตา = แสดง/ซ่อนรหัสผ่านที่พิมพ์ -->
            <input name="password" id="loginPass" type="password" class="form-control" required autocomplete="current-password">
            <button type="button" class="btn btn-outline-secondary" tabindex="-1" title="แสดงรหัสผ่าน" aria-label="แสดงรหัสผ่าน" onclick="const i=this.previousElementSibling,s=i.type==='password';i.type=s?'text':'password';this.firstElementChild.className=s?'bi bi-eye-slash':'bi bi-eye';this.title=this.ariaLabel=s?'ซ่อนรหัสผ่าน':'แสดงรหัสผ่าน';i.focus()"><i class="bi bi-eye"></i></button>
          </div>
        </div>
        <button class="btn btn-primary btn-lg w-100" id="loginSubmit"><span class="spinner-border spinner-border-sm d-none me-1"></span>เข้าสู่ระบบ</button>
        <div class="text-center mt-3 small"><a href="<?= h(url('pin')) ?>"><i class="bi bi-grid-3x3-gap"></i> เข้าใช้ด้วย PIN 6 หลัก</a></div>
      </div>
    </form>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const el = document.getElementById('loginModal'), form = document.getElementById('loginForm');
  const err = document.getElementById('loginError'), btn = document.getElementById('loginSubmit');
  const modal = bootstrap.Modal.getOrCreateInstance(el);
  document.getElementById('loginReturn').value = location.pathname + location.search;
  document.addEventListener('click', e => {
    const a = e.target.closest('[data-login-modal]');
    if (!a || e.ctrlKey || e.metaKey) return;
    e.preventDefault(); modal.show();
  });
  el.addEventListener('shown.bs.modal', () => document.getElementById('loginUser').focus());
  form.addEventListener('submit', e => {
    e.preventDefault();
    if (!form.username.value.trim() || !form.password.value) { err.textContent = 'กรุณากรอกชื่อผู้ใช้และรหัสผ่าน'; err.classList.remove('d-none'); return; }
    btn.disabled = true; btn.querySelector('.spinner-border').classList.remove('d-none'); err.classList.add('d-none');
    fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(r => r.json())
      .then(d => {
        if (d.ok) { location.href = d.redirect; return; }
        err.textContent = d.error || 'เข้าสู่ระบบไม่สำเร็จ'; err.classList.remove('d-none');
        form.password.value = ''; form.password.focus();
      })
      .catch(() => { err.textContent = 'เชื่อมต่อไม่สำเร็จ กรุณาโหลดหน้าใหม่แล้วลองอีกครั้ง'; err.classList.remove('d-none'); })
      .finally(() => { btn.disabled = false; btn.querySelector('.spinner-border').classList.add('d-none'); });
  });
  if (new URLSearchParams(location.search).has('login')) {     // มาจากหน้า login / หน้าที่ต้อง login
    history.replaceState(null, '', location.pathname + location.search.replace(/([?&])login=1(&|$)/, '$1').replace(/[?&]$/, ''));
    document.getElementById('loginReturn').value = location.pathname + location.search;
    modal.show();
  }
});
</script>
<?php endif; ?>

<main class="content">
  <?php if (empty($hidePageHead)): ?>
  <header class="page-head">
    <div class="min-w-0">
      <h1 class="h4 mb-0 text-truncate"><?= h($pageTitle) ?></h1>
      <?php if ($cur && $user): ?><div class="small text-muted"><?= h($cur['name']) ?> · <?= $user['via_pin'] ? 'ยืนยันตัวตนด้วย PIN' : h(role_short($cur['key'], module_role($cur['key'], $user))) ?></div><?php endif; ?>
    </div>
    <?php if (!empty($pageActions)): ?><div class="ms-auto d-flex gap-2 flex-wrap"><?= $pageActions ?></div><?php endif; ?>
  </header>
  <?php endif; ?>
  <div class="content-body">
  <?php foreach (take_flash() as $__f): ?>
    <div class="alert alert-<?= h($__f['type']) ?> alert-dismissible fade show"><?= h($__f['msg']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
  <?php endforeach; ?>
<?php if ($user): ?>
<script>
  // การแจ้งเตือน: ผู้ใช้คลิกกระดิ่งเปิดดูเอง → บันทึกเวลา (ตัวเลขบนกระดิ่งหายไป) · หลัง login ไม่เปิดรายการให้อัตโนมัติ
  document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('notifBtn');
    if (!btn) return;
    btn.addEventListener('shown.bs.dropdown', () => {
      const badge = document.getElementById('notifBadge');
      if (!badge) return;
      $.post(BASE_URL_JS + 'api/notifications', { action: 'seen' });
      badge.remove();
      btn.querySelector('.bi').className = 'bi bi-bell';
    });
  });
</script>
<?php endif; ?>
