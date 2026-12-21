-- ============================================================================
-- ย้ายระบบทั้งหมดในไฟล์เดียว: สร้างฐานข้อมูล nsokhkaen + ย้ายข้อมูลระบบวัสดุ + ระบบศูนย์ดิจิทัลชุมชน
-- (ไฟล์นี้สร้างอัตโนมัติจาก tools/build_migrate_all.py — อย่าแก้โดยตรง)
--
-- ใช้เมื่อ: ฐานข้อมูลเดิม `nsokhkaen_inventory` และ `digitalcc_khonkaen` อยู่บนเซิร์ฟเวอร์เดียวกัน
-- วิธีใช้:  mysql -u root -p --default-character-set=utf8mb4 < database/legacy/migrate_all_in_one.sql
--          หรือ phpMyAdmin/Navicat: เปิดไฟล์นี้แล้ว Run ทั้งไฟล์ (ไม่ต้องเลือกฐานข้อมูลก่อน)
--
-- ปลอดภัย: อ่านจากฐานข้อมูลเดิมอย่างเดียว ไม่แก้ไข/ลบข้อมูลเดิม
-- ถ้าฐานข้อมูล nsokhkaen มีข้อมูลอยู่แล้ว สคริปต์จะหยุดที่ error "Duplicate entry" (ไม่เขียนทับ)
--   → ต้องการรันใหม่: DROP DATABASE nsokhkaen; แล้วรันไฟล์นี้อีกครั้ง
-- หลังรัน: คัดลอกรูปภาพ และตั้ง redirect ตาม docs/MIGRATION.md ขั้นที่ 5–6
-- ============================================================================

SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS nsokhkaen DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE nsokhkaen;

-- ############################################################################
-- ส่วนที่ 1: โครงสร้างตาราง (database/schema.sql)
-- ############################################################################
-- ----------------------------------------------------------------------------
-- core_ : ระบบกลาง
-- ----------------------------------------------------------------------------

-- ผู้ใช้งาน (ใช้ร่วมกันทุกระบบ — login เดียว)
-- username/password_hash เป็น NULL ได้ (ผู้ใช้ที่ยืนยันตัวตนด้วย PIN อย่างเดียว)
-- pin_hash เป็น NULL ได้ (ผู้ใช้ที่ login ด้วยชื่อผู้ใช้/รหัสผ่านอย่างเดียว)
-- กลุ่มงานของผู้ใช้
CREATE TABLE IF NOT EXISTS core_work_groups (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL UNIQUE,
  sort_order  INT          NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO core_work_groups (id, name, sort_order) VALUES
  (1, 'กลุ่มปฏิบัติการสถิติและดิจิทัล', 1),
  (2, 'กลุ่มวิชาการสถิติและวางแผน', 2),
  (3, 'กลุ่มขับเคลื่อนงานด้านดิจิทัล', 3);

CREATE TABLE IF NOT EXISTS core_users (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username       VARCHAR(50)  NULL UNIQUE,
  password_hash  VARCHAR(255) NULL,
  full_name      VARCHAR(150) NOT NULL,
  position       VARCHAR(150) NULL,
  email          VARCHAR(150) NULL,
  phone          VARCHAR(50)  NULL,
  nickname       VARCHAR(50)  NULL,                   -- ชื่อเล่น
  sort_order     SMALLINT     NULL,                   -- ลำดับการแสดงภายในกลุ่มตำแหน่ง (ว่าง = เรียงตามชื่อผู้ใช้)
  photo          VARCHAR(255) NULL,                   -- รูปโปรไฟล์ (uploads/avatars/...)
  pin_hash       VARCHAR(255) NULL,
  is_superadmin  TINYINT(1)   NOT NULL DEFAULT 0,   -- ผู้ดูแลระบบกลาง: จัดการผู้ใช้/สิทธิ์ และมีสิทธิ์สูงสุดทุกระบบ
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  work_group_id  INT UNSIGNED NULL,                  -- กลุ่มงาน (core_work_groups)
  notif_seen_at  DATETIME     NULL,                  -- เปิดดูการแจ้งเตือนล่าสุดเมื่อ (รายการใหม่กว่านี้ = ยังไม่อ่าน)
  last_login_at  DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
,
  CONSTRAINT fk_core_users_work_group FOREIGN KEY (work_group_id) REFERENCES core_work_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- สิทธิ์ของผู้ใช้ในแต่ละระบบ (1 แถว = 1 ระบบ) — ไม่มีแถว = เข้าระบบนั้นไม่ได้
-- module_key ตรงกับชื่อโฟลเดอร์ใน modules/ ; role ตามที่ module.php ของระบบนั้นกำหนด
-- ตำแหน่งเพิ่มเติมของผู้ใช้ (ควบ / รักษาการ) — ลำดับบุคลากรใช้ตำแหน่งที่สูงที่สุด (staff_sort_key)
CREATE TABLE IF NOT EXISTS core_user_positions (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  position    VARCHAR(150) NOT NULL,                       -- ชื่อตำแหน่ง เช่น สถิติจังหวัดขอนแก่น
  kind        ENUM('concurrent', 'acting') NOT NULL DEFAULT 'concurrent',   -- concurrent = ควบ, acting = รักษาการ (แสดง "รักษาการ" นำหน้า)
  start_date  DATE         NULL,                           -- ช่วงเวลา (ไม่บังคับ) — พ้นวันสิ้นสุดแล้วไม่นำมาใช้
  end_date    DATE         NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  KEY idx_core_user_positions (user_id),
  CONSTRAINT fk_core_up_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS core_user_roles (
  user_id     INT UNSIGNED NOT NULL,
  module_key  VARCHAR(50)  NOT NULL,
  role        VARCHAR(30)  NOT NULL,
  granted_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, module_key),
  KEY idx_module (module_key),
  CONSTRAINT fk_core_roles_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ค่าตั้งค่าระบบกลาง (key/value) เช่น app_name, app_url
-- ค่าที่ผู้ใช้ตั้งเอง เช่น ลำดับกล่องระบบในหน้าหลัก/เมนูด้านบน (module_order = JSON array ของ key ระบบ)
CREATE TABLE IF NOT EXISTS core_user_prefs (
  user_id     INT UNSIGNED NOT NULL,
  pref_key    VARCHAR(50)  NOT NULL,
  pref_value  TEXT         NOT NULL,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, pref_key),
  CONSTRAINT fk_core_prefs_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS core_settings (
  `key`       VARCHAR(80)  NOT NULL PRIMARY KEY,
  `value`     TEXT         NULL,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- สมุดบันทึกส่วนตัวของแต่ละคน (เห็นเฉพาะเจ้าของ) — content เข้ารหัส AES-256-GCM (core/notebook.php) · แถวล่าสุดของผู้ใช้ = เนื้อหาปัจจุบัน แถวก่อนหน้า = ประวัติ
CREATE TABLE IF NOT EXISTS core_notebook_revisions (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NOT NULL,
  content     MEDIUMTEXT   NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_core_notebook_user (user_id, id),
  CONSTRAINT fk_core_notebook_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- กล่องจดหมาย: ข้อความระหว่างบุคลากร (ลบ = ซ่อนจากกล่องของฝ่ายนั้น · ไฟล์แนบอยู่ใน uploads/messages เปิดผ่าน message_file.php)
CREATE TABLE IF NOT EXISTS core_messages (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sender_id          INT UNSIGNED NOT NULL,
  recipient_id       INT UNSIGNED NOT NULL,
  reply_to_id        INT UNSIGNED NULL,
  subject            VARCHAR(200) NOT NULL,
  body               MEDIUMTEXT   NOT NULL,   -- HTML จัดรูปแบบ (core/richtext.php) หรือข้อความล้วนแบบเดิม
  read_at            DATETIME     NULL,
  sender_deleted     TINYINT(1)   NOT NULL DEFAULT 0,
  recipient_deleted  TINYINT(1)   NOT NULL DEFAULT 0,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_core_msg_inbox (recipient_id, recipient_deleted, id),
  KEY idx_core_msg_sent (sender_id, sender_deleted, id),
  CONSTRAINT fk_core_msg_sender FOREIGN KEY (sender_id) REFERENCES core_users(id) ON DELETE CASCADE,
  CONSTRAINT fk_core_msg_recipient FOREIGN KEY (recipient_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS core_message_files (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  message_id  INT UNSIGNED NOT NULL,
  file_path   VARCHAR(255) NOT NULL,
  file_name   VARCHAR(255) NOT NULL,
  file_size   INT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_core_msg_files (message_id),
  CONSTRAINT fk_core_msg_files FOREIGN KEY (message_id) REFERENCES core_messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ลิงก์และเครื่องมือ (หน้าแรก) — จัดการที่ ผู้ดูแลระบบ → ลิงก์และเครื่องมือ (admin/links.php) · url: http(s):// หรือ path ภายในระบบ
-- แชร์ข้อความ: โพสต์ + ผู้รับที่เลือก + ไฟล์แนบ (core/shares.php)
CREATE TABLE IF NOT EXISTS core_shares (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED NOT NULL,                  -- ผู้แชร์
  body           MEDIUMTEXT   NOT NULL,                  -- HTML จัดรูปแบบ (core/richtext.php)
  audience       ENUM('all', 'select') NOT NULL DEFAULT 'all',   -- all = บุคลากรทุกคน · select = เฉพาะใน core_share_users
  audience_text  VARCHAR(500) NULL,                      -- ข้อความสรุปผู้รับ เช่น "กลุ่มวิชาการสถิติและวางแผน, นายก …"
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NULL,
  KEY idx_core_shares_user (user_id, id),
  CONSTRAINT fk_core_shares_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้รับที่เลือก (audience = select) — added_at = เวลาที่ได้รับแจ้งเตือน (เพิ่มผู้รับภายหลังก็ได้รับแจ้งเตือน)
CREATE TABLE IF NOT EXISTS core_share_users (
  share_id   INT UNSIGNED NOT NULL,
  user_id    INT UNSIGNED NOT NULL,
  added_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (share_id, user_id),
  KEY idx_core_share_users_user (user_id),
  CONSTRAINT fk_core_share_users_share FOREIGN KEY (share_id) REFERENCES core_shares(id) ON DELETE CASCADE,
  CONSTRAINT fk_core_share_users_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ไฟล์แนบ (uploads/shares — ปิดการเปิดตรง เปิดผ่าน share_file.php ที่ตรวจสิทธิ์)
CREATE TABLE IF NOT EXISTS core_share_files (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  share_id   INT UNSIGNED NOT NULL,
  file_path  VARCHAR(255) NOT NULL,
  file_name  VARCHAR(255) NOT NULL,
  file_size  INT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_core_share_files (share_id),
  CONSTRAINT fk_core_share_files FOREIGN KEY (share_id) REFERENCES core_shares(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS core_links (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  label         VARCHAR(150) NOT NULL,
  url           VARCHAR(500) NOT NULL,
  icon          VARCHAR(60)  NOT NULL DEFAULT 'bi-link-45deg',
  sort_order    INT          NOT NULL DEFAULT 0,
  members_only  TINYINT(1)   NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO core_links (label, url, icon, sort_order)
SELECT * FROM (
  SELECT 'สำนักงานสถิติจังหวัดขอนแก่น' AS label, 'https://khonkaen.nso.go.th/' AS url, 'bi-building' AS icon, 10 AS sort_order
  UNION ALL SELECT 'ระบบสารบรรณสำนักงานสถิติจังหวัดขอนแก่น', 'https://nso.eoffice.go.th/', 'bi-envelope-paper', 20
  UNION ALL SELECT 'ระบบสารบรรณจังหวัดขอนแก่น', 'https://khonkaen.eoffice.go.th/', 'bi-envelope-paper', 30
  UNION ALL SELECT 'Drive Province (ขอนแก่น)', 'https://driveprovince.nso.go.th/', 'bi-cloud', 40
  UNION ALL SELECT 'เว็บไซต์ศูนย์ดิจิทัลชุมชน', 'modules/digitalcc/public/', 'bi-globe', 50
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM core_links);

-- โครงการที่รับผิดชอบของสำนักงาน (projects.php) — ตัวย่อใช้เป็นรหัสงานในแผนการปฏิบัติงาน
CREATE TABLE IF NOT EXISTS core_projects (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(20)  NOT NULL,                 -- ตัวย่อ ใช้ในแผนการปฏิบัติงาน เช่น สรง
  name           VARCHAR(255) NOT NULL,                 -- ชื่อโครงการเต็ม
  fiscal_year    SMALLINT UNSIGNED NULL,                -- ปีงบประมาณ (พ.ศ.)
  survey_period  VARCHAR(10)  NOT NULL DEFAULT '',      -- คาบการสำรวจ: monthly | quarterly | yearly ('' = ไม่ระบุ)
  start_date     DATE         NULL,                     -- ช่วงปฏิบัติงาน (ไม่บังคับ)
  end_date       DATE         NULL,
  work_group_id  INT UNSIGNED NULL,                     -- กลุ่มงานที่รับผิดชอบ
  owner_id       INT UNSIGNED NULL,                     -- ผู้รับผิดชอบหลัก
  description    TEXT         NULL,
  color          VARCHAR(7)   NOT NULL DEFAULT '#0d6efd',
  sort_order     INT          NOT NULL DEFAULT 0,
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_core_project_code (code),
  CONSTRAINT fk_core_project_group FOREIGN KEY (work_group_id) REFERENCES core_work_groups(id) ON DELETE SET NULL,
  CONSTRAINT fk_core_project_owner FOREIGN KEY (owner_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO core_projects (code, name, color, sort_order) VALUES
  ('สรง', 'สรง', '#2563eb', 10),
  ('สศส', 'สศส', '#16a34a', 20),
  ('ธปท', 'ธปท', '#9333ea', 30),
  ('โพล', 'โพล', '#ea580c', 40),
  ('สพค', 'สพค', '#0891b2', 50);

-- บันทึกการใช้งาน (เข้าสู่ระบบ การจัดการผู้ใช้/สิทธิ์ ฯลฯ)
CREATE TABLE IF NOT EXISTS core_audit_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NULL,
  module_key  VARCHAR(50)  NOT NULL DEFAULT 'core',
  action      VARCHAR(80)  NOT NULL,
  detail      VARCHAR(500) NULL,
  ip          VARCHAR(45)  NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_created (created_at),
  KEY idx_user (user_id),
  CONSTRAINT fk_core_audit_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- การเชื่อมต่อ Telegram ของผู้ใช้ (1 บัญชี = 1 chat)
CREATE TABLE IF NOT EXISTS core_telegram_links (
  user_id       INT UNSIGNED NOT NULL PRIMARY KEY,
  chat_id       BIGINT       NULL,                   -- ว่าง = ยังไม่เชื่อมต่อ (มีแต่รหัสเชื่อมต่อ)
  tg_name       VARCHAR(150) NULL,                   -- ชื่อ/username ใน Telegram (แสดงในหน้าบัญชี)
  link_code     VARCHAR(32)  NULL,                   -- รหัสเชื่อมต่อชั่วคราว (/start รหัส)
  code_expires  DATETIME     NULL,
  linked_at     DATETIME     NULL,
  KEY idx_core_tg_code (link_code),
  KEY idx_core_tg_chat (chat_id),
  CONSTRAINT fk_core_tg_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- การแจ้งเตือนที่ส่งทาง Telegram แล้ว (hash ของ ระบบ+หัวข้อ+ลิงก์) — ลบรายการเก่ากว่า 90 วันอัตโนมัติ
CREATE TABLE IF NOT EXISTS core_telegram_sent (
  user_id   INT UNSIGNED NOT NULL,
  hash      CHAR(40)     NOT NULL,
  sent_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, hash),
  KEY idx_core_tg_sent_at (sent_at),
  CONSTRAINT fk_core_tg_sent_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- inv_ : ระบบบริหารจัดการวัสดุ (เดิมฐานข้อมูล nsokhkaen_inventory)
-- ----------------------------------------------------------------------------

-- ค่าตั้งค่าเฉพาะระบบวัสดุ เช่น ผู้จ่าย/ผู้อนุมัติที่พิมพ์ในใบเบิก
CREATE TABLE IF NOT EXISTS inv_settings (
  `key`       VARCHAR(50)  NOT NULL PRIMARY KEY,
  `value`     VARCHAR(255) NOT NULL,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inv_storage_locations (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(255) NOT NULL UNIQUE,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- หมวดหมู่ (วัสดุ: name = รหัสหมวดวัสดุ เช่น 14111500)
CREATE TABLE IF NOT EXISTS inv_categories (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL,
  item_type   ENUM('material', 'asset') NOT NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inv_materials (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  material_code     VARCHAR(50)  NOT NULL UNIQUE,
  qr_code           VARCHAR(100) NOT NULL UNIQUE,     -- ค่าใน QR สติ๊กเกอร์ (ห้ามเปลี่ยน เพื่อให้สติ๊กเกอร์เดิมใช้ได้)
  name              VARCHAR(255) NOT NULL,
  category_id       INT UNSIGNED NULL,
  category_code     VARCHAR(20)  NULL,
  unit              VARCHAR(50)  NOT NULL DEFAULT 'ชิ้น',
  unit_cost         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  stock_qty         INT          NOT NULL DEFAULT 0,
  min_stock         INT          NOT NULL DEFAULT 0,
  storage_location  VARCHAR(255) NULL,
  image_path        VARCHAR(255) NULL,                -- เช่น uploads/inventory/materials/1411150001.jpg
  note              TEXT         NULL,
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_inv_materials_category FOREIGN KEY (category_id) REFERENCES inv_categories(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_materials_created_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ครุภัณฑ์แบบเดิม (เลิกใช้งานแล้ว — เก็บตารางไว้เพื่อรองรับการย้ายข้อมูลระบบเดิม; ระบบใหม่ใช้ inv_equipment)
CREATE TABLE IF NOT EXISTS inv_assets (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_code        VARCHAR(50)  NOT NULL UNIQUE,
  qr_code           VARCHAR(100) NOT NULL UNIQUE,
  name              VARCHAR(255) NOT NULL,
  category_id       INT UNSIGNED NULL,
  brand_model       VARCHAR(255) NULL,
  serial_number     VARCHAR(150) NULL,
  status            ENUM('available', 'borrowed', 'maintenance', 'disposed') NOT NULL DEFAULT 'available',
  storage_location  VARCHAR(255) NULL,
  acquired_date     DATE         NULL,
  image_path        VARCHAR(255) NULL,
  note              TEXT         NULL,
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_inv_assets_category FOREIGN KEY (category_id) REFERENCES inv_categories(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_assets_created_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ใบเบิกวัสดุ (เลขที่ = เลขรัน/ปี พ.ศ. เช่น 12/2569)
CREATE TABLE IF NOT EXISTS inv_requisitions (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  requisition_no      VARCHAR(50)  NOT NULL UNIQUE,
  purpose             VARCHAR(255) NULL,
  requester_name      VARCHAR(150) NULL,
  requester_position  VARCHAR(150) NULL,
  created_by          INT UNSIGNED NOT NULL,
  created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  approved_by         INT UNSIGNED NULL,               -- NULL = รออนุมัติ
  approved_at         DATETIME     NULL,
  CONSTRAINT fk_inv_req_user FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_inv_req_approved_by FOREIGN KEY (approved_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inv_requisition_items (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  requisition_id      INT UNSIGNED NOT NULL,
  item_type           ENUM('material', 'asset') NOT NULL,
  material_id         INT UNSIGNED NULL,
  asset_id            INT UNSIGNED NULL,
  item_name           VARCHAR(255) NOT NULL,
  unit                VARCHAR(50)  NULL,
  quantity_requested  INT          NOT NULL DEFAULT 1,
  quantity_issued     INT          NOT NULL DEFAULT 1,
  note                VARCHAR(255) NULL,
  CONSTRAINT fk_inv_reqitem_requisition FOREIGN KEY (requisition_id) REFERENCES inv_requisitions(id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_reqitem_material FOREIGN KEY (material_id) REFERENCES inv_materials(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_reqitem_asset FOREIGN KEY (asset_id) REFERENCES inv_assets(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inv_material_transactions (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  material_id       INT UNSIGNED NOT NULL,
  user_id           INT UNSIGNED NOT NULL,
  requisition_id    INT UNSIGNED NULL,
  transaction_type  ENUM('withdraw', 'stock_in') NOT NULL,
  quantity          INT          NOT NULL,
  balance_after     INT          NOT NULL,
  note              VARCHAR(255) NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_inv_mtx_material FOREIGN KEY (material_id) REFERENCES inv_materials(id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_mtx_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_inv_mtx_requisition FOREIGN KEY (requisition_id) REFERENCES inv_requisitions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inv_asset_transactions (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_id        INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NOT NULL,
  requisition_id  INT UNSIGNED NULL,
  action          ENUM('borrow', 'return') NOT NULL,
  borrower_name   VARCHAR(150) NULL,
  note            VARCHAR(255) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_inv_atx_asset FOREIGN KEY (asset_id) REFERENCES inv_assets(id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_atx_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_inv_atx_requisition FOREIGN KEY (requisition_id) REFERENCES inv_requisitions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- ครุภัณฑ์และการยืม-คืน ----------
-- ประเภทครุภัณฑ์ เช่น ไมโครคอมพิวเตอร์ (PC Desktop), โน้ตบุ๊ค (Notebook), แท็บเล็ต (Tablet)
CREATE TABLE IF NOT EXISTS inv_equipment_types (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(150) NOT NULL UNIQUE,
  sort_order  INT          NOT NULL DEFAULT 0,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- รายการครุภัณฑ์ (คอลัมน์ตามรายงานครุภัณฑ์คอมพิวเตอร์ของสำนักงาน)
-- status = สภาพการใช้งาน; การถูกยืมดูจาก inv_loan_items ที่ยังไม่คืน
CREATE TABLE IF NOT EXISTS inv_equipment (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  asset_no          VARCHAR(100) NULL UNIQUE,          -- เลขครุภัณฑ์ (ว่างได้ กรณีรับใหม่ยังไม่ออกเลข)
  type_id           INT UNSIGNED NULL,
  brand             VARCHAR(100) NULL,                 -- ยี่ห้อ
  model             VARCHAR(255) NULL,                 -- รุ่น (Model)
  serial_number     VARCHAR(150) NULL,                 -- หมายเลขเครื่อง (Serial no.)
  fiscal_year       SMALLINT UNSIGNED NULL,            -- ปีงบประมาณที่ได้มา (พ.ศ.)
  status            ENUM('normal', 'repair', 'dispose') NOT NULL DEFAULT 'normal',  -- ใช้งานตามปกติ / เสียรอซ่อม / รอจำหน่าย
  storage_location  VARCHAR(255) NULL,
  assigned_user_id  INT UNSIGNED NULL,                 -- ผู้ใช้งานประจำ (เช่น คอมพิวเตอร์ตั้งโต๊ะที่มีคนนั่งใช้ประจำ)
  image_path        VARCHAR(255) NULL,
  note              VARCHAR(500) NULL,                 -- หมายเหตุ
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_inv_equipment_status (status),
  CONSTRAINT fk_inv_equipment_type FOREIGN KEY (type_id) REFERENCES inv_equipment_types(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_equipment_created_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_equipment_assigned FOREIGN KEY (assigned_user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO inv_equipment_types (id, name, sort_order) VALUES
  (1, 'ไมโครคอมพิวเตอร์ (PC Desktop)', 1),
  (2, 'โน้ตบุ๊ค (Notebook)', 2),
  (3, 'แท็บเล็ต (Tablet)', 3);

-- ทะเบียนการยืมครุภัณฑ์ (เลขที่ = เลขรัน/ปี พ.ศ. เช่น 1/2569)
-- การขออนุมัติยืมทำในระบบ e-office; ระบบนี้บันทึกผลการยืม แนบไฟล์ใบยืม และติดตามการคืน
-- borrowed = กำลังยืม, returned = คืนแล้ว (pending/rejected/cancelled สงวนไว้ ไม่ใช้งาน)
CREATE TABLE IF NOT EXISTS inv_loans (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  loan_no            VARCHAR(50)  NOT NULL UNIQUE,
  borrower_id        INT UNSIGNED NOT NULL,
  borrower_name      VARCHAR(150) NOT NULL,
  borrower_position  VARCHAR(150) NULL,
  borrower_org       VARCHAR(255) NULL,
  borrower_phone     VARCHAR(50)  NULL,
  doc_no             VARCHAR(100) NULL,               -- เลขที่หนังสือ/บันทึกข้อความในระบบ e-office
  file_path          VARCHAR(255) NULL,               -- ไฟล์ใบยืมที่แนบ (PDF/รูป) เก็บใน uploads/inventory/loans/
  file_name          VARCHAR(255) NULL,               -- ชื่อไฟล์เดิม
  purpose            VARCHAR(500) NULL,
  start_date         DATE         NOT NULL,
  due_date           DATE         NOT NULL,
  status             ENUM('pending', 'borrowed', 'returned', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending',
  lender_id          INT UNSIGNED NULL,               -- ผู้บันทึกการยืม
  lender_name        VARCHAR(150) NULL,
  lender_position    VARCHAR(150) NULL,
  approver_name      VARCHAR(150) NULL,               -- ผู้อนุมัติ (ตามที่ตั้งค่าไว้ ณ วันอนุมัติ)
  approver_position  VARCHAR(500) NULL,
  lent_at            DATETIME     NULL,
  returned_at        DATETIME     NULL,
  receiver_id        INT UNSIGNED NULL,               -- ผู้รับคืน
  receiver_name      VARCHAR(150) NULL,
  receiver_position  VARCHAR(150) NULL,
  return_note        VARCHAR(500) NULL,
  reject_reason      VARCHAR(500) NULL,
  created_by         INT UNSIGNED NOT NULL,
  created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_inv_loans_status (status),
  CONSTRAINT fk_inv_loans_borrower FOREIGN KEY (borrower_id) REFERENCES core_users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_inv_loans_lender FOREIGN KEY (lender_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_loans_receiver FOREIGN KEY (receiver_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_inv_loans_created_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- รายการในใบยืม: ครุภัณฑ์จากทะเบียน (equipment_id) หรืออุปกรณ์ประกอบ เช่น สายชาร์จ กระเป๋า (equipment_id = NULL)
CREATE TABLE IF NOT EXISTS inv_loan_items (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  loan_id        INT UNSIGNED NOT NULL,
  equipment_id   INT UNSIGNED NULL,
  item_name      VARCHAR(255) NOT NULL,
  brand_model    VARCHAR(255) NULL,
  serial_number  VARCHAR(150) NULL,
  asset_no       VARCHAR(100) NULL,
  quantity       INT          NOT NULL DEFAULT 1,
  sort_order     INT          NOT NULL DEFAULT 0,
  CONSTRAINT fk_inv_loanitem_loan FOREIGN KEY (loan_id) REFERENCES inv_loans(id) ON DELETE CASCADE,
  CONSTRAINT fk_inv_loanitem_equipment FOREIGN KEY (equipment_id) REFERENCES inv_equipment(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- dcc_ : ระบบบริหารจัดการศูนย์ดิจิทัลชุมชน (เดิมฐานข้อมูล digitalcc_khonkaen)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dcc_centers (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code          VARCHAR(30)  NULL,                    -- รหัสศูนย์ เช่น ONDE0728
  name          VARCHAR(255) NOT NULL,
  center_type   VARCHAR(100) NOT NULL DEFAULT '',     -- สถานศึกษา / องค์กรปกครองส่วนท้องถิ่น / สกร. / วัด/ชุมชน
  house_no      VARCHAR(30)  NOT NULL DEFAULT '',
  moo           VARCHAR(10)  NOT NULL DEFAULT '',
  address       VARCHAR(255) NOT NULL DEFAULT '',
  village       VARCHAR(100) NOT NULL DEFAULT '',
  subdistrict   VARCHAR(100) NOT NULL DEFAULT '',
  district      VARCHAR(100) NOT NULL DEFAULT '',
  province      VARCHAR(100) NOT NULL DEFAULT 'ขอนแก่น',
  postcode      VARCHAR(10)  NOT NULL DEFAULT '',
  lat           DECIMAL(10,7) NULL,
  lng           DECIMAL(10,7) NULL,
  phone         VARCHAR(50)  NOT NULL DEFAULT '',
  email         VARCHAR(150) NOT NULL DEFAULT '',
  facebook      VARCHAR(255) NOT NULL DEFAULT '',
  open_hours    VARCHAR(150) NOT NULL DEFAULT '',
  services      TEXT NULL,
  description   TEXT NULL,
  cover_image   VARCHAR(255) NOT NULL DEFAULT '',     -- path ภายใต้ uploads/ เช่น digitalcc/centers/x.jpg
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_dcc_code (code),
  KEY idx_dcc_district (district)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dcc_center_images (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  center_id   INT UNSIGNED NOT NULL,
  file        VARCHAR(255) NOT NULL,
  caption     VARCHAR(255) NOT NULL DEFAULT '',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_dcc_cimg_center FOREIGN KEY (center_id) REFERENCES dcc_centers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dcc_center_staff (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  center_id   INT UNSIGNED NOT NULL,
  name        VARCHAR(150) NOT NULL,
  position    VARCHAR(150) NOT NULL DEFAULT '',
  phone       VARCHAR(50)  NOT NULL DEFAULT '',
  email       VARCHAR(150) NOT NULL DEFAULT '',
  line_id     VARCHAR(100) NOT NULL DEFAULT '',
  bio         TEXT NULL,
  photo       VARCHAR(255) NOT NULL DEFAULT '',
  sort_order  INT NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_dcc_staff_center FOREIGN KEY (center_id) REFERENCES dcc_centers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dcc_activities (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  center_id     INT UNSIGNED NOT NULL,
  title         VARCHAR(255) NOT NULL,
  activity_date DATE NULL,
  organizer     VARCHAR(255) NOT NULL DEFAULT '',
  participants  INT UNSIGNED NOT NULL DEFAULT 0,
  description   TEXT NULL,
  cover_image   VARCHAR(255) NOT NULL DEFAULT '',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_dcc_center_date (center_id, activity_date),
  CONSTRAINT fk_dcc_act_center FOREIGN KEY (center_id) REFERENCES dcc_centers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dcc_activity_images (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  activity_id INT UNSIGNED NOT NULL,
  file        VARCHAR(255) NOT NULL,
  caption     VARCHAR(255) NOT NULL DEFAULT '',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_dcc_aimg_act FOREIGN KEY (activity_id) REFERENCES dcc_activities(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- การตรวจเยี่ยมศูนย์ (แต่ละครั้งสร้างรายการกิจกรรมคู่กันเพื่อเก็บภาพ)
CREATE TABLE IF NOT EXISTS dcc_visits (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  center_id          INT UNSIGNED NOT NULL,
  activity_id        INT UNSIGNED NULL,
  visit_date         DATE NOT NULL,
  visit_time         TIME NULL,
  data               LONGTEXT NULL,                 -- คำตอบส่วนที่ 1–3 (JSON)
  problems           TEXT NULL,
  suggestions        TEXT NULL,
  informant_name     VARCHAR(150) NOT NULL DEFAULT '',
  informant_position VARCHAR(150) NOT NULL DEFAULT '',
  inspector_name     VARCHAR(150) NOT NULL DEFAULT '',
  inspector_position VARCHAR(150) NOT NULL DEFAULT '',
  lat                DECIMAL(10,7) NULL,
  lng                DECIMAL(10,7) NULL,
  created_by         INT UNSIGNED NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_dcc_visit_center_date (center_id, visit_date),
  CONSTRAINT fk_dcc_visit_center FOREIGN KEY (center_id) REFERENCES dcc_centers(id) ON DELETE CASCADE,
  CONSTRAINT fk_dcc_visit_act FOREIGN KEY (activity_id) REFERENCES dcc_activities(id) ON DELETE SET NULL,
  CONSTRAINT fk_dcc_visit_user FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- pay_ : ระบบสลิปเงินเดือนพนักงาน (payslip) — ย้ายมาจากระบบ Google Sheet เดิม
-- ----------------------------------------------------------------------------

-- รายชื่อพนักงานตามรหัส (เลขที่ในสลิป เช่น 001) ผูกกับบัญชีผู้ใช้ — พนักงานดูได้เฉพาะสลิปของรหัสตนเอง
CREATE TABLE IF NOT EXISTS pay_employees (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code        VARCHAR(20)  NOT NULL UNIQUE,
  full_name   VARCHAR(150) NOT NULL,
  user_id     INT UNSIGNED NULL UNIQUE,
  is_active   TINYINT(1)   NOT NULL DEFAULT 1,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_pay_employees_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- สลิปเงินเดือน 1 แถว = พนักงาน 1 คน / 1 เดือน (ปี พ.ศ.)
CREATE TABLE IF NOT EXISTS pay_slips (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  employee_id     INT UNSIGNED NOT NULL,
  year            SMALLINT UNSIGNED NOT NULL,          -- พ.ศ.
  month           TINYINT UNSIGNED NOT NULL,           -- 1–12
  full_name       VARCHAR(150) NOT NULL,               -- ชื่อตามข้อมูลเดือนนั้น
  salary          DECIMAL(12,2) NULL,                  -- อัตราเงินเดือน
  arrears         DECIMAL(12,2) NULL,                  -- เงินตกเบิก
  cola            DECIMAL(12,2) NULL,                  -- ค่าครองชีพชั่วคราว
  total_income    DECIMAL(12,2) NULL,                  -- รวมรายได้
  tax             DECIMAL(12,2) NULL,                  -- ภาษี
  social_security DECIMAL(12,2) NULL,                  -- เงินประกันสังคม
  loan_welfare    DECIMAL(12,2) NULL,                  -- เงินกู้สวัสดิการ
  loan_ghb        DECIMAL(12,2) NULL,                  -- เงินกู้ ธอส.
  loan_slf        DECIMAL(12,2) NULL,                  -- เงินกู้ กยศ.
  loan_islamic    DECIMAL(12,2) NULL,                  -- เงินกู้ธนาคารอิสลาม
  loan_gsb        DECIMAL(12,2) NULL,                  -- เงินกู้ธนาคารออมสิน
  total_deduct    DECIMAL(12,2) NULL,                  -- รวมรายจ่าย
  net_pay         DECIMAL(12,2) NULL,                  -- เงินเดือนคงเหลือ
  status          ENUM('pending', 'approved') NOT NULL DEFAULT 'pending',
  approved_by     INT UNSIGNED NULL,
  approved_at     DATETIME     NULL,
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pay_slip (employee_id, year, month),
  KEY idx_pay_slips_period (year, month),
  KEY idx_pay_slips_status (status),
  CONSTRAINT fk_pay_slips_employee FOREIGN KEY (employee_id) REFERENCES pay_employees(id) ON DELETE RESTRICT,
  CONSTRAINT fk_pay_slips_approved_by FOREIGN KEY (approved_by) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_pay_slips_created_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ข้อเสนอแก้ไขสลิปจากผู้อนุมัติ (ไม่แก้สลิปโดยตรง) → แจ้งเตือนผู้จัดการสลิปให้ตรวจสอบและแก้ไข
--   changes = JSON {คอลัมน์: [ค่าเดิม, ค่าที่เสนอ]} · status: open = รอผู้จัดการสลิป, resolved = แก้ไข/ตอบแล้ว
CREATE TABLE IF NOT EXISTS pay_slip_comments (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slip_id         INT UNSIGNED NOT NULL,
  user_id         INT UNSIGNED NULL,                   -- ผู้อนุมัติที่แจ้ง
  message         TEXT         NULL,
  changes         TEXT         NULL,
  status          ENUM('open', 'resolved') NOT NULL DEFAULT 'open',
  resolved_by     INT UNSIGNED NULL,
  resolved_at     DATETIME     NULL,
  resolve_note    VARCHAR(500) NULL,
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pay_comments_slip (slip_id, status),
  KEY idx_pay_comments_status (status),
  CONSTRAINT fk_pay_comments_slip FOREIGN KEY (slip_id) REFERENCES pay_slips(id) ON DELETE CASCADE,
  CONSTRAINT fk_pay_comments_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_pay_comments_resolved_by FOREIGN KEY (resolved_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้ลงนามในสลิป แยกตามช่วงเวลา: สลิปเดือนใดใช้ผู้ลงนามที่ "เริ่มตั้งแต่" ล่าสุดไม่เกินเดือนนั้น
-- effective_ym = ปี พ.ศ. × 100 + เดือน เช่น 256911 = พฤศจิกายน 2569 · 0 = ใช้กับทุกเดือนก่อนหน้า (ผู้ลงนามคนแรก)
CREATE TABLE IF NOT EXISTS pay_signers (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  effective_ym    INT UNSIGNED NOT NULL UNIQUE,
  name            VARCHAR(150) NOT NULL,
  position        VARCHAR(300) NULL,
  signature_path  VARCHAR(255) NULL,                   -- uploads/payslip/... (ปิดการเข้าถึงตรง)
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ค่าตั้งค่าอื่นๆ ของระบบสลิป
CREATE TABLE IF NOT EXISTS pay_settings (
  `key`       VARCHAR(50)  NOT NULL PRIMARY KEY,
  `value`     VARCHAR(500) NOT NULL,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- cal_ : ระบบปฏิทินการปฏิบัติงาน (calendar)
-- ----------------------------------------------------------------------------

-- กิจกรรม/ภารกิจ
CREATE TABLE IF NOT EXISTS cal_events (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('event', 'duty', 'guard') NOT NULL DEFAULT 'event',   -- event = กิจกรรม, duty = เวรสำนักงาน (นำเข้ารายเดือน), guard = เวรศาลากลาง (จากแผนการปฏิบัติงาน)
  visibility  ENUM('public', 'private') NOT NULL DEFAULT 'public', -- private = เห็นเฉพาะผู้บันทึกและผู้รับผิดชอบ
  event_date  DATE         NOT NULL,                 -- วันที่
  end_date    DATE         NULL,                     -- ถึงวันที่ (กิจกรรมหลายวัน — ไม่บังคับ)
  start_time  TIME         NULL,                     -- เวลาเริ่ม (ว่าง = ทั้งวัน)
  end_time    TIME         NULL,                     -- เวลาสิ้นสุด
  title       VARCHAR(255) NOT NULL,                 -- กิจกรรม
  location    VARCHAR(255) NULL,                     -- สถานที่
  link        VARCHAR(500) NULL,                     -- ลิงก์ประกอบ
  note        TEXT         NULL,                     -- หมายเหตุ
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_cal_events_date (event_date),
  KEY idx_cal_events_kind (kind, event_date),
  CONSTRAINT fk_cal_events_created_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้รับผิดชอบกิจกรรม (หลายคนได้) — ได้รับการแจ้งเตือน
CREATE TABLE IF NOT EXISTS cal_event_users (
  event_id     INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  show_as      VARCHAR(100) NULL,                   -- ตำแหน่งย่อที่แสดงในตาราง (ผู้มีหลายตำแหน่ง) ว่าง = ตำแหน่งหลัก
  assigned_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (event_id, user_id),
  KEY idx_cal_eu_user (user_id),
  CONSTRAINT fk_cal_eu_event FOREIGN KEY (event_id) REFERENCES cal_events(id) ON DELETE CASCADE,
  CONSTRAINT fk_cal_eu_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- แผนการปฏิบัติงานรายเดือน (คน × วัน × โครงการ / เวรศาลากลาง) — modules/calendar/plan*.php
CREATE TABLE IF NOT EXISTS cal_plans (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plan_year   SMALLINT UNSIGNED NOT NULL,          -- ค.ศ.
  plan_month  TINYINT UNSIGNED  NOT NULL,
  note        TEXT         NULL,
  updated_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cal_plan_month (plan_year, plan_month),
  CONSTRAINT fk_cal_plan_user FOREIGN KEY (updated_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cal_plan_people (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plan_id     INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL,                   -- ว่าง = ผู้ปฏิบัติงานที่ไม่มีบัญชีในระบบ (ใช้ชื่อ)
  name        VARCHAR(150) NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  KEY idx_cal_plan_people (plan_id),
  CONSTRAINT fk_cal_pp_plan FOREIGN KEY (plan_id) REFERENCES cal_plans(id) ON DELETE CASCADE,
  CONSTRAINT fk_cal_pp_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cal_plan_work (
  person_id   INT UNSIGNED NOT NULL,
  day         TINYINT UNSIGNED NOT NULL,
  project_id  INT UNSIGNED NOT NULL,
  PRIMARY KEY (person_id, day, project_id),
  KEY idx_cal_plan_work_project (project_id),
  CONSTRAINT fk_cal_pw_person FOREIGN KEY (person_id) REFERENCES cal_plan_people(id) ON DELETE CASCADE,
  CONSTRAINT fk_cal_pw_project FOREIGN KEY (project_id) REFERENCES core_projects(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cal_plan_guard (
  person_id   INT UNSIGNED NOT NULL,
  day         TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (person_id, day),
  CONSTRAINT fk_cal_pg_person FOREIGN KEY (person_id) REFERENCES cal_plan_people(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- วันหยุดราชการ / วันหยุดพิเศษ (นอกจากเสาร์-อาทิตย์) — ผู้ดูแลปฏิทินกำหนด
CREATE TABLE IF NOT EXISTS cal_holidays (
  holiday_date  DATE         NOT NULL PRIMARY KEY,
  name          VARCHAR(150) NOT NULL,
  created_by    INT UNSIGNED NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cal_holidays_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- การลาในแผนการปฏิบัติงาน (ลก = ลากิจ · ลป = ลาป่วย · ลพ = ลาพักผ่อน) — ผู้ใช้งานลงของตนเองได้
CREATE TABLE IF NOT EXISTS cal_plan_leave (
  person_id   INT UNSIGNED NOT NULL,
  day         TINYINT UNSIGNED NOT NULL,
  leave_type  ENUM('personal', 'sick', 'vacation') NOT NULL,   -- ลากิจ / ลาป่วย / ลาพักผ่อน
  PRIMARY KEY (person_id, day),
  CONSTRAINT fk_cal_pl_person FOREIGN KEY (person_id) REFERENCES cal_plan_people(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ----------------------------------------------------------------------------
-- ea_ : ระบบบริหารจัดการ EA (บัญชีเขตแจงนับ + EA ที่แต่ละโครงการใช้สำรวจ)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ea_areas (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ea_code        VARCHAR(15)  NOT NULL,                 -- รหัส EA 15 หลัก = ภาค(1)+จังหวัด(2)+อำเภอ(2)+ตำบล(2)+เขตการปกครอง(1)+รหัสเทศบาล/อบต.(3)+EA(4)
  seq            INT UNSIGNED NOT NULL DEFAULT 0,       -- ลำดับที่ในบัญชี
  region_code    VARCHAR(2)   NOT NULL DEFAULT '',
  region_name    VARCHAR(50)  NOT NULL DEFAULT '',
  province_code  CHAR(2)      NOT NULL,
  province_name  VARCHAR(50)  NOT NULL DEFAULT '',
  district_code  CHAR(2)      NOT NULL,
  district_name  VARCHAR(100) NOT NULL DEFAULT '',
  tambon_code    CHAR(2)      NOT NULL,
  tambon_name    VARCHAR(100) NOT NULL DEFAULT '',
  area_type      TINYINT UNSIGNED NOT NULL,             -- เขตการปกครอง 1 = ในเขตเทศบาล, 2 = นอกเขตเทศบาล
  local_code     VARCHAR(3)   NOT NULL DEFAULT '',      -- รหัสเทศบาล / อบต. (หลักที่ 9–11 ของรหัส EA)
  local_name     VARCHAR(150) NOT NULL DEFAULT '',      -- ชื่อเทศบาล / อบต.
  ea_no          CHAR(4)      NOT NULL,
  advance_ea     VARCHAR(20)  NOT NULL DEFAULT '',      -- EA สำหรับเสนอผลล่วงหน้า
  village_code   VARCHAR(3)   NOT NULL DEFAULT '',      -- หมู่บ้าน/ชุมชน (นอกเขตเทศบาล)
  village_name   VARCHAR(150) NOT NULL DEFAULT '',
  houses         INT UNSIGNED NOT NULL DEFAULT 0,       -- จำนวนบ้าน (บ้าน/อาคาร/สิ่งปลูกสร้าง)
  households     INT UNSIGNED NOT NULL DEFAULT 0,
  vacant_houses  INT UNSIGNED NOT NULL DEFAULT 0,       -- จำนวนบ้านว่าง
  population     INT UNSIGNED NOT NULL DEFAULT 0,
  note           TEXT         NULL,
  source         VARCHAR(255) NOT NULL DEFAULT '',      -- ที่มาของบัญชี เช่น "โครงการสำมะโนประชากรและเคหะ พ.ศ.2568"
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,       -- 0 = เลิกใช้ (ไม่อยู่ในบัญชีล่าสุด)
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ea_code (ea_code),
  UNIQUE KEY uq_ea_area_key (province_code, district_code, tambon_code, area_type, ea_no),
  KEY idx_ea_area (district_code, tambon_code, area_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ea_project_eas (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id     INT UNSIGNED NOT NULL,
  ea_id          INT UNSIGNED NOT NULL,
  round_label    VARCHAR(50)  NOT NULL DEFAULT '',      -- รอบ/งวดการสำรวจ เช่น "ม.ค. 2570", "ไตรมาส 1" ('' = ไม่แยกรอบ)
  psu_no         VARCHAR(10)  NOT NULL DEFAULT '',      -- เลข PSU (จากไฟล์ EA ของโครงการ)
  enum_type      VARCHAR(10)  NOT NULL DEFAULT '',      -- Q1–Q4 = รายไตรมาส, Month = รายเดือน
  enum_month     TINYINT UNSIGNED NULL,                 -- เดือนที่แจงนับ 1–12
  enum_year      SMALLINT UNSIGNED NULL,                -- ปีที่แจงนับ (พ.ศ.)
  fiscal_year    SMALLINT UNSIGNED NULL,                -- ปีงบประมาณ (พ.ศ.)
  lat            DECIMAL(10,7) NULL,
  lng            DECIMAL(10,7) NULL,
  assigned_user_id INT UNSIGNED NULL,                   -- ผู้รับผิดชอบ EA
  assigned_at    DATETIME     NULL,                     -- เวลาที่มอบหมายผู้รับผิดชอบล่าสุด
  assigned_by    INT UNSIGNED NULL,
  status         ENUM('pending', 'in_progress', 'done') NOT NULL DEFAULT 'pending',
  note           VARCHAR(255) NOT NULL DEFAULT '',
  done_at        DATETIME     NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_ea_project_round (project_id, round_label, ea_id),
  KEY idx_ea_pe_ea (ea_id),
  KEY idx_ea_pe_user (assigned_user_id),
  KEY idx_ea_pe_period (project_id, enum_year, enum_month),
  CONSTRAINT fk_ea_pe_project FOREIGN KEY (project_id) REFERENCES core_projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_ea_pe_ea FOREIGN KEY (ea_id) REFERENCES ea_areas(id),
  CONSTRAINT fk_ea_pe_user FOREIGN KEY (assigned_user_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_ea_pe_creator FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- สถานประกอบการของโครงการ (เช่น สำรวจยอดขายรายไตรมาส)
CREATE TABLE IF NOT EXISTS ea_project_units (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id     INT UNSIGNED NOT NULL,
  round_label    VARCHAR(50)  NOT NULL DEFAULT '',      -- รอบ/งวด เช่น "ไตรมาส 3/2569"
  enum_type      VARCHAR(10)  NOT NULL DEFAULT '',      -- Q1–Q4 / Month
  enum_month     TINYINT UNSIGNED NULL,
  enum_year      SMALLINT UNSIGNED NULL,
  seq            INT UNSIGNED NOT NULL DEFAULT 0,       -- ลำดับในไฟล์
  prefix         VARCHAR(30)  NOT NULL DEFAULT '',      -- บจก. / หจก. / ...
  name           VARCHAR(255) NOT NULL,                 -- ชื่อสถานประกอบการ
  ea_no          VARCHAR(10)  NOT NULL DEFAULT '',      -- EA ตามไฟล์ ('' / 0000 = ไม่ทราบ)
  ea_id          INT UNSIGNED NULL,                     -- EA ในบัญชี (จับคู่ได้)
  moo            VARCHAR(10)  NOT NULL DEFAULT '',      -- หมู่ที่
  house_no       VARCHAR(50)  NOT NULL DEFAULT '',      -- เลขที่
  road           VARCHAR(150) NOT NULL DEFAULT '',      -- ถนน
  tambon_name    VARCHAR(100) NOT NULL DEFAULT '',
  district_name  VARCHAR(100) NOT NULL DEFAULT '',
  district_code  CHAR(2)      NOT NULL DEFAULT '',      -- เติมจากชื่อ (บัญชี EA)
  tambon_code    CHAR(2)      NOT NULL DEFAULT '',
  assigned_user_id INT UNSIGNED NULL,
  assigned_at    DATETIME     NULL,
  assigned_by    INT UNSIGNED NULL,
  status         ENUM('pending', 'in_progress', 'done') NOT NULL DEFAULT 'pending',
  note           VARCHAR(255) NOT NULL DEFAULT '',
  done_at        DATETIME     NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_ea_pu_project (project_id, round_label),
  KEY idx_ea_pu_user (assigned_user_id),
  CONSTRAINT fk_ea_pu_project FOREIGN KEY (project_id) REFERENCES core_projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_ea_pu_ea FOREIGN KEY (ea_id) REFERENCES ea_areas(id) ON DELETE SET NULL,
  CONSTRAINT fk_ea_pu_user FOREIGN KEY (assigned_user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ใบเบิกค่าใช้จ่ายในการเดินทางไปราชการ (ระบบบริหารโครงการ)
CREATE TABLE IF NOT EXISTS ea_claims (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED NOT NULL,                 -- ผู้ขอเบิก
  project_id     INT UNSIGNED NULL,                     -- โครงการที่ไปปฏิบัติงาน
  project_other  VARCHAR(255) NOT NULL DEFAULT '',      -- ชื่อโครงการที่พิมพ์เอง (อื่น ๆ)
  claim_date     DATE         NOT NULL,                 -- วันที่เขียนใบเบิก
  office         VARCHAR(150) NOT NULL DEFAULT '',      -- ที่ทำการ
  addressee      VARCHAR(150) NOT NULL DEFAULT '',      -- เรียน
  order_no       VARCHAR(100) NOT NULL DEFAULT '',      -- ตามคำสั่ง/บันทึก ที่
  order_date     DATE         NULL,                     -- ลงวันที่
  full_name      VARCHAR(150) NOT NULL DEFAULT '',      -- ข้าพเจ้า
  position       VARCHAR(150) NOT NULL DEFAULT '',      -- ตำแหน่ง
  level          VARCHAR(100) NOT NULL DEFAULT '',      -- ระดับ
  department     VARCHAR(150) NOT NULL DEFAULT '',      -- สังกัด
  companions     TEXT         NULL,                     -- พร้อมด้วย
  purpose        TEXT         NULL,                     -- เดินทางไปปฏิบัติราชการ
  depart_from    VARCHAR(10)  NOT NULL DEFAULT 'home',  -- home | office | country
  return_to      VARCHAR(10)  NOT NULL DEFAULT 'home',
  origin_address TEXT         NULL,                     -- ที่อยู่สถานที่ออกเดินทาง (แบบประกอบ / บก.111)
  claim_for      VARCHAR(10)  NOT NULL DEFAULT 'self',  -- self = ข้าพเจ้า | group = คณะเดินทาง
  per_diem_type  VARCHAR(10)  NOT NULL DEFAULT 'ก',
  per_diem_rate  DECIMAL(10,2) NOT NULL DEFAULT 240,    -- อัตราเต็มวัน
  per_diem_days  DECIMAL(5,1) NOT NULL DEFAULT 0,       -- จำนวนวัน (ครึ่งวัน = .5) — คำนวณจากเวลารายวัน แก้ได้
  per_diem_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  per_diem_note  VARCHAR(100) NOT NULL DEFAULT '',      -- เช่น (120x8)
  lodging_type   VARCHAR(100) NOT NULL DEFAULT '',
  lodging_days   DECIMAL(5,1) NOT NULL DEFAULT 0,
  lodging_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  vehicle_kind   VARCHAR(10)  NOT NULL DEFAULT 'car',   -- car (กม.ละ 4) | moto (กม.ละ 2) | other
  km_rate        DECIMAL(6,2) NOT NULL DEFAULT 4,
  vehicle_desc   VARCHAR(255) NOT NULL DEFAULT '',      -- คำอธิบายค่าพาหนะ (ว่าง = สร้างอัตโนมัติจากระยะทาง)
  vehicle_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
  other_desc     VARCHAR(255) NOT NULL DEFAULT '',
  other_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
  total_amount   DECIMAL(12,2) NOT NULL DEFAULT 0,
  receive_amount DECIMAL(12,2) NOT NULL DEFAULT 0,      -- ขอรับเงินเพียง (ปัดเศษสตางค์ทิ้ง)
  loan_no        VARCHAR(50)  NOT NULL DEFAULT '',      -- สัญญายืมเงินเลขที่
  loan_date      DATE         NULL,
  loan_amount    DECIMAL(12,2) NOT NULL DEFAULT 0,
  note           TEXT         NULL,                     -- หมายเหตุ (หน้า 2)
  status         VARCHAR(10)  NOT NULL DEFAULT 'draft', -- draft = ร่าง | issued = ออกใบสำคัญแล้ว
  issued_at      DATETIME     NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_ea_claim_user (user_id, claim_date),
  KEY idx_ea_claim_project (project_id),
  CONSTRAINT fk_ea_claim_user FOREIGN KEY (user_id) REFERENCES core_users(id),
  CONSTRAINT fk_ea_claim_project FOREIGN KEY (project_id) REFERENCES core_projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- รายวันที่เดินทาง (แบบประกอบใบเบิก + ใบรับรองแทนใบเสร็จรับเงิน)
CREATE TABLE IF NOT EXISTS ea_claim_days (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  claim_id       INT UNSIGNED NOT NULL,
  seq            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  trip_date      DATE         NOT NULL,
  depart_time    TIME         NULL,
  return_date    DATE         NULL,                     -- ว่าง = วันเดียวกัน
  return_time    TIME         NULL,
  places         TEXT         NULL,                     -- สถานที่ที่ไปปฏิบัติงาน (หลายบรรทัด)
  km             DECIMAL(10,2) NOT NULL DEFAULT 0,      -- ระยะทางไปกลับ
  amount         DECIMAL(12,2) NOT NULL DEFAULT 0,      -- ค่าพาหนะของวันนี้ (กม. x อัตรา ปัดทศนิยม 2 ตำแหน่ง)
  extra          TEXT         NULL,                     -- รายการค่าใช้จ่ายที่ขอเบิกนอกเหนือจากเบี้ยเลี้ยง ที่พัก ค่าพาหนะ (ว่าง = ใช้วัตถุประสงค์)
  KEY idx_ea_claim_day (claim_id, seq),
  CONSTRAINT fk_ea_claim_day FOREIGN KEY (claim_id) REFERENCES ea_claims(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- เวลาปฏิบัติราชการ (ปฏิทินการปฏิบัติงาน — แสดงในแผนการปฏิบัติงาน)
CREATE TABLE IF NOT EXISTS cal_attendance (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id        INT UNSIGNED NOT NULL,
  work_date      DATE         NOT NULL,
  holiday        TINYINT(1)   NOT NULL DEFAULT 0,       -- วันหยุดราชการ (ตามไฟล์)
  shift          VARCHAR(30)  NOT NULL DEFAULT '',      -- รอบเวลาการทำงาน เช่น 08:30 - 16:30
  time_in        TIME         NULL,                     -- เวลาเข้า
  time_out       TIME         NULL,                     -- เวลาออก
  late           VARCHAR(20)  NOT NULL DEFAULT '',      -- ช่อง "สาย" ในไฟล์ (มีค่า = สาย)
  certify        VARCHAR(20)  NOT NULL DEFAULT '',      -- ช่อง "รับรองการมาปฏิบัติราชการ"
  leave_code     VARCHAR(20)  NOT NULL DEFAULT '',      -- ช่อง "ลา" (ก ป พ ร ...)
  absent_am      TINYINT(1)   NOT NULL DEFAULT 0,       -- ขาดงานครึ่งวันเช้า (ข ในไฟล์)
  absent_pm      TINYINT(1)   NOT NULL DEFAULT 0,
  detail         VARCHAR(255) NOT NULL DEFAULT '',      -- ประเภท/รายละเอียด
  report_at      DATETIME     NULL,                     -- เวลาที่พิมพ์รายงาน (วันนั้นและหลังจากนั้นยังไม่ตัดสิน)
  override_code  VARCHAR(5)   NOT NULL DEFAULT '',      -- ผู้ดูแลแก้ ข → ล (รับรองการมาปฏิบัติราชการ)
  override_by    INT UNSIGNED NULL,
  override_at    DATETIME     NULL,
  imported_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cal_att (user_id, work_date),
  KEY idx_cal_att_date (work_date),
  CONSTRAINT fk_cal_att_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- การจัดเวรกิจกรรม (ข้าราชการ 1 คน + กลุ่มกิจกรรม 1 กลุ่ม ต่อกิจกรรม) — รายชื่อเริ่มต้นอยู่ใน migration 20261207
-- รายชื่อในการหมุนเวียน: official = ลำดับการเข้าร่วมกิจกรรมข้าราชการ · group = สมาชิกกลุ่มกิจกรรม (group_no)
CREATE TABLE IF NOT EXISTS cal_rota_members (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('official', 'group') NOT NULL,
  group_no    TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- official = 0
  user_id     INT UNSIGNED NULL,                     -- ผู้มีบัญชี (ได้รับแจ้งเตือน) · ว่าง = ชื่ออย่างเดียว
  name        VARCHAR(150) NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  KEY idx_cal_rota_members (kind, group_no, sort_order),
  CONSTRAINT fk_cal_rota_members_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- เวรที่จัดแล้ว (1 กิจกรรม = 1 แถว) — ใช้คำนวณว่าถึงคิวใคร/กลุ่มใด
CREATE TABLE IF NOT EXISTS cal_rota_turns (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id          INT UNSIGNED NOT NULL,
  chief_user_id     INT UNSIGNED NULL,                 -- สถิติจังหวัด (หรือผู้รักษาการ) ที่เข้าร่วม · ว่าง = ไม่เข้าร่วม
  chief_name        VARCHAR(150) NULL,
  chief_counted     TINYINT(1)   NOT NULL DEFAULT 0,   -- 1 = ผู้รักษาการถึงคิวข้าราชการพอดี → นับเป็นคิวของคนนั้นแล้ว
  official_user_id  INT UNSIGNED NULL,
  official_name     VARCHAR(150) NOT NULL,
  skipped_names     VARCHAR(500) NULL,                 -- ข้าราชการที่ถูกข้าม (ยังอยู่ในคิวถัดไป)
  dress             VARCHAR(255) NULL,                 -- การแต่งกาย
  group_no          TINYINT UNSIGNED NOT NULL,         -- 0 = ไม่เลือกกลุ่มเจ้าหน้าที่ (เฉพาะข้าราชการ)
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_cal_rota_turns_event (event_id),
  CONSTRAINT fk_cal_rota_turns_event FOREIGN KEY (event_id) REFERENCES cal_events(id) ON DELETE CASCADE,
  CONSTRAINT fk_cal_rota_turns_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ข้าราชการของเวร (หลายคน / ทุกคน) — เวรแบบเดิม (1 คน + กลุ่ม) ไม่มีแถว · ไม่เลือกกลุ่ม = cal_rota_turns.group_no 0
CREATE TABLE IF NOT EXISTS cal_rota_turn_officials (
  turn_id     INT UNSIGNED NOT NULL,
  sort_order  INT          NOT NULL,
  user_id     INT UNSIGNED NULL,
  name        VARCHAR(150) NOT NULL,
  counted     TINYINT(1)   NOT NULL DEFAULT 1,      -- 1 = นับเป็นคิวข้าราชการของคนนั้น · 0 = ไม่นับ (ข้าราชการทุกคน)
  PRIMARY KEY (turn_id, sort_order),
  CONSTRAINT fk_cal_rota_to_turn FOREIGN KEY (turn_id) REFERENCES cal_rota_turns(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- เวรศาลากลางจากคำสั่งจังหวัด (นำเข้า PDF) — วันที่ × ช่วง (กลางวัน/กลางคืน) × หน้าที่ (ผู้ปฏิบัติหน้าที่เวร/ผู้ตรวจเวร) · เดือนที่มีข้อมูล = ใช้แทนเวรศาลากลางจากแผน
CREATE TABLE IF NOT EXISTS cal_guard_shifts (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  guard_date  DATE         NOT NULL,
  shift       ENUM('day', 'night') NOT NULL,              -- กลางวัน (วันหยุด 08.30–16.30) / กลางคืน (16.30–08.30 ของวันรุ่งขึ้น)
  role        ENUM('duty', 'inspector') NOT NULL,         -- ผู้ปฏิบัติหน้าที่เวร / ผู้ตรวจเวร
  user_id     INT UNSIGNED NULL,                          -- ว่าง = ไม่มีบัญชีในระบบ (เก็บชื่อไว้)
  name        VARCHAR(150) NOT NULL,
  sort_order  INT          NOT NULL DEFAULT 0,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_cal_gs_date (guard_date),
  CONSTRAINT fk_cal_gs_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_cal_gs_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- bud_ : ระบบงบประมาณ (budget) — รับเข้างบประมาณ (ได้รับ) / เบิกจ่ายงบประมาณ
-- ----------------------------------------------------------------------------
-- รายการงบประมาณนอกจากโครงการสำรวจ (ผู้ดูแลระบบงบประมาณเพิ่ม/แก้ไขได้)
CREATE TABLE IF NOT EXISTS bud_items (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  budget_name   VARCHAR(100) NOT NULL DEFAULT '',           -- งบรายจ่าย เช่น งบดำเนินงาน / งบบุคลากร / งบรายจ่ายอื่น / เงินนอกงบประมาณ
  expense_name  VARCHAR(150) NOT NULL DEFAULT '',           -- รายการ เช่น ค่าตอบแทนใช้สอยฯ (ไม่บังคับ)
  activity_name VARCHAR(150) NOT NULL DEFAULT '',           -- ค่าใช้จ่าย เช่น ค่าน้ำมันเชื้อเพลิง (ไม่บังคับ)
  -- หมวด (ชื่อเต็ม) = งบรายจ่าย (รายการ) ค่าใช้จ่าย — ประกอบในโปรแกรม (bud_item_name)
  is_other      TINYINT(1)   NOT NULL DEFAULT 0,            -- (ไม่ใช้แล้ว — เดิม: รายจ่ายอื่น)
  project_id    INT UNSIGNED NULL,                          -- โครงการสำรวจที่หมวดนี้สังกัด (1 โครงการมีได้หลายหมวด)
  sort_order    INT          NOT NULL DEFAULT 0,
  is_active     TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bud_item_parts (budget_name, expense_name, activity_name),
  CONSTRAINT fk_bud_item_project FOREIGN KEY (project_id) REFERENCES core_projects(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO bud_items (budget_name, expense_name, activity_name, sort_order) VALUES
  ('เงินนอกงบประมาณ', '', '', 10),
  ('งบดำเนินงาน', 'ค่าตอบแทนใช้สอยฯ', 'ค่าน้ำมันเชื้อเพลิง', 20),
  ('งบดำเนินงาน', 'ค่าตอบแทนใช้สอยฯ', 'ค่าพานพุ่ม ค่าวัสดุ', 30),
  ('งบดำเนินงาน', 'ค่าตอบแทนใช้สอยฯ', 'ค่าเช่าเครื่องถ่ายเอกสาร', 40),
  ('งบบุคลากร', 'ค่าตอบแทนพนักงานราชการ', '', 50),
  ('งบดำเนินงาน', 'ประกันสังคมพนักงานราชการ', '', 60),
  ('งบดำเนินงาน', 'ค่าตอบแทน', 'ค่าเช่าบ้านข้าราชการ', 70),
  ('งบดำเนินงาน', 'ค่าสาธารณูปโภค', 'ค่าไฟฟ้า ค่าไปรษณีย์', 80),
  ('งบรายจ่ายอื่น', 'จ้างเหมา จนท เก็บรวบรวมข้อมูล', '', 90),
  ('งบดำเนินงาน', 'ค่าใช้สอย', 'คนขับรถยนต์', 100),
  ('งบดำเนินงาน', 'ค่าใช้สอย', 'คนทำความสะอาด', 110),
  ('งบดำเนินงาน', 'ค่าสาธารณูปโภค', 'ค่าบริการเน็ต NT', 120);

-- แผนงาน
CREATE TABLE IF NOT EXISTS bud_plans (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(255) NOT NULL,
  sort_order   INT          NOT NULL DEFAULT 0,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bud_plan_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- งานและโครงการ (อยู่ภายใต้แผนงาน)
CREATE TABLE IF NOT EXISTS bud_works (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plan_id      INT UNSIGNED NOT NULL,
  name         VARCHAR(255) NOT NULL,
  sort_order   INT          NOT NULL DEFAULT 0,
  is_active    TINYINT(1)   NOT NULL DEFAULT 1,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bud_work_name (plan_id, name),
  CONSTRAINT fk_bud_work_plan FOREIGN KEY (plan_id) REFERENCES bud_plans(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- รับเข้างบประมาณ (ได้รับ) / เบิกจ่ายงบประมาณ (เบิกจ่าย)
CREATE TABLE IF NOT EXISTS bud_txns (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  txn_type     VARCHAR(10)   NOT NULL,                      -- receive = ได้รับ · spend = เบิกจ่าย
  txn_date     DATE          NOT NULL,                      -- วันที่ เดือน ปี
  fiscal_year  SMALLINT UNSIGNED NOT NULL,                  -- ปีงบประมาณ (พ.ศ.) 1 ต.ค. – 30 ก.ย.
  doc_no       VARCHAR(100)  NOT NULL DEFAULT '',           -- ที่เอกสาร (เลขที่เอกสาร)
  description  VARCHAR(500)  NOT NULL,                      -- รายการ
  detail       VARCHAR(1000) NOT NULL DEFAULT '',           -- รายละเอียด (แสดงต่อจากรายการในทะเบียนคุมเงิน)
  project_id   INT UNSIGNED  NULL,                          -- หมวด: โครงการสำรวจ
  item_id      INT UNSIGNED  NULL,                          --   หรือ หมวดรายจ่าย bud_items (อย่างใดอย่างหนึ่ง)
  plan_id      INT UNSIGNED  NULL,                          -- แผนงาน
  work_id      INT UNSIGNED  NULL,                          -- งานและโครงการ ภายใต้แผนงาน (ไม่บังคับ)
  amount       DECIMAL(14,2) NOT NULL,
  note         VARCHAR(500)  NOT NULL DEFAULT '',
  created_by   INT UNSIGNED  NULL,
  updated_by   INT UNSIGNED  NULL,
  created_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_bud_fy (fiscal_year, txn_type),
  KEY idx_bud_date (txn_date),
  CONSTRAINT fk_bud_txn_project FOREIGN KEY (project_id) REFERENCES core_projects(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bud_txn_item FOREIGN KEY (item_id) REFERENCES bud_items(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bud_txn_plan FOREIGN KEY (plan_id) REFERENCES bud_plans(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bud_txn_work FOREIGN KEY (work_id) REFERENCES bud_works(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bud_txn_cby FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_bud_txn_uby FOREIGN KEY (updated_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- kpi_ : ระบบตัวชี้วัด
-- ----------------------------------------------------------------------------
-- ตัวชี้วัด
CREATE TABLE IF NOT EXISTS kpi_indicators (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  fiscal_year    SMALLINT UNSIGNED NOT NULL,              -- ปีงบประมาณ (พ.ศ.)
  round_no       TINYINT UNSIGNED  NOT NULL DEFAULT 1,    -- รอบที่ 1 = 1 ต.ค. – 31 มี.ค. · รอบที่ 2 = 1 เม.ย. – 30 ก.ย.
  is_office      TINYINT(1)   NOT NULL DEFAULT 1,         -- 1 = ตัวชี้วัดจากสำนักงาน · 0 = ไม่ใช่
  code           VARCHAR(20)  NULL,                       -- ลำดับตัวชี้วัด เช่น 2, 1.1
  name           VARCHAR(500) NOT NULL,
  unit           VARCHAR(100) NULL,                       -- หน่วยวัด
  weight         DECIMAL(6,2) NULL,                       -- น้ำหนัก (ร้อยละ)
  description    TEXT         NULL,                       -- คำอธิบาย
  work_group_id  INT UNSIGNED NULL,                       -- กลุ่มงานที่รับผิดชอบ
  note           TEXT         NULL,                       -- หมายเหตุ
  controller_id  INT UNSIGNED NULL,                       -- ผู้ควบคุมตัวชี้วัด
  collector_id   INT UNSIGNED NULL,                       -- ผู้จัดเก็บข้อมูล
  sort_order     INT          NOT NULL DEFAULT 0,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME     NULL ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_kpi_indicators_period (fiscal_year, round_no, sort_order),
  CONSTRAINT fk_kpi_indicators_wg FOREIGN KEY (work_group_id) REFERENCES core_work_groups(id) ON DELETE SET NULL,
  CONSTRAINT fk_kpi_indicators_ctrl FOREIGN KEY (controller_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_kpi_indicators_coll FOREIGN KEY (collector_id) REFERENCES core_users(id) ON DELETE SET NULL,
  CONSTRAINT fk_kpi_indicators_by FOREIGN KEY (created_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้ปฏิบัติของตัวชี้วัด
CREATE TABLE IF NOT EXISTS kpi_indicator_users (
  indicator_id  INT UNSIGNED NOT NULL,
  user_id       INT UNSIGNED NOT NULL,
  PRIMARY KEY (indicator_id, user_id),
  KEY idx_kpi_indicator_users_user (user_id),
  CONSTRAINT fk_kpi_iu_ind FOREIGN KEY (indicator_id) REFERENCES kpi_indicators(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_iu_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- เกณฑ์การให้คะแนน: ระดับ / ประเด็นการประเมิน / คะแนนเต็มของระดับ
CREATE TABLE IF NOT EXISTS kpi_levels (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  indicator_id  INT UNSIGNED NOT NULL,
  level_no      TINYINT UNSIGNED NOT NULL,
  issue         TEXT         NOT NULL,                    -- ประเด็นการประเมิน
  max_score     DECIMAL(6,2) NULL,
  KEY idx_kpi_levels_ind (indicator_id, level_no),
  CONSTRAINT fk_kpi_levels_ind FOREIGN KEY (indicator_id) REFERENCES kpi_indicators(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- กิจกรรม/หลักฐานในแต่ละระดับ (มอบผู้ปฏิบัติรายกิจกรรม · วันที่ต้องส่ง → แจ้งเตือนก่อน 15 วัน)
CREATE TABLE IF NOT EXISTS kpi_activities (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  indicator_id  INT UNSIGNED NOT NULL,
  level_id      INT UNSIGNED NOT NULL,
  title         TEXT         NOT NULL,                    -- กิจกรรม / หลักฐาน-เอกสารประกอบ
  score_rule    TEXT         NULL,                        -- เงื่อนไขคะแนน เช่น ส่งภายใน 2 มิ.ย. ได้ 0.5 คะแนน
  max_score     DECIMAL(6,2) NULL,
  due_date      DATE         NULL,                        -- วันที่ต้องส่ง
  status        ENUM('pending', 'submitted', 'done') NOT NULL DEFAULT 'pending',   -- ยังไม่ส่ง / ส่งแล้วรอตรวจ / ตรวจแล้ว
  score         DECIMAL(6,2) NULL,                        -- คะแนนที่ได้ (ผู้ควบคุมตัวชี้วัดให้)
  review_note   VARCHAR(500) NULL,
  reviewed_by   INT UNSIGNED NULL,
  reviewed_at   DATETIME     NULL,
  submitted_at  DATETIME     NULL,
  sort_order    INT          NOT NULL DEFAULT 0,
  KEY idx_kpi_activities_level (level_id, sort_order),
  KEY idx_kpi_activities_due (due_date, status),
  CONSTRAINT fk_kpi_act_ind FOREIGN KEY (indicator_id) REFERENCES kpi_indicators(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_act_level FOREIGN KEY (level_id) REFERENCES kpi_levels(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_act_rev FOREIGN KEY (reviewed_by) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้ปฏิบัติรายกิจกรรม (ไม่ระบุ = ผู้ปฏิบัติของตัวชี้วัดทุกคน)
CREATE TABLE IF NOT EXISTS kpi_activity_users (
  activity_id  INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  PRIMARY KEY (activity_id, user_id),
  KEY idx_kpi_activity_users_user (user_id),
  CONSTRAINT fk_kpi_au_act FOREIGN KEY (activity_id) REFERENCES kpi_activities(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_au_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- บันทึกความก้าวหน้า (ข้อความ / ลิงก์ / ร้อยละ · is_submit = ส่งหลักฐานแล้ว)
CREATE TABLE IF NOT EXISTS kpi_progress (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  activity_id  INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NULL,
  note         TEXT         NULL,
  link         VARCHAR(500) NULL,
  percent      TINYINT UNSIGNED NULL,
  is_submit    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_kpi_progress_act (activity_id, id),
  CONSTRAINT fk_kpi_prog_act FOREIGN KEY (activity_id) REFERENCES kpi_activities(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_prog_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ไฟล์หลักฐานของบันทึกความก้าวหน้า
CREATE TABLE IF NOT EXISTS kpi_files (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  progress_id  INT UNSIGNED NOT NULL,
  file_path    VARCHAR(255) NOT NULL,                     -- ภายใต้ uploads/ (kpi/YYYYMM/...)
  file_name    VARCHAR(255) NOT NULL,                     -- ชื่อไฟล์เดิม
  file_size    INT UNSIGNED NOT NULL DEFAULT 0,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_kpi_files_prog (progress_id),
  CONSTRAINT fk_kpi_files_prog FOREIGN KEY (progress_id) REFERENCES kpi_progress(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้ตรวจงานของตัวชี้วัด (ขั้น: ผู้ปฏิบัติส่งงาน → ผู้ตรวจงานตรวจ → ผู้ควบคุมตัวชี้วัดอนุมัติ)
CREATE TABLE IF NOT EXISTS kpi_indicator_checkers (
  indicator_id  INT UNSIGNED NOT NULL,
  user_id       INT UNSIGNED NOT NULL,
  PRIMARY KEY (indicator_id, user_id),
  KEY idx_kpi_indicator_checkers_user (user_id),
  CONSTRAINT fk_kpi_ic_ind FOREIGN KEY (indicator_id) REFERENCES kpi_indicators(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_ic_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้ตรวจงานรายกิจกรรม (ไม่ระบุ = ผู้ตรวจงานของตัวชี้วัดทุกคน)
CREATE TABLE IF NOT EXISTS kpi_activity_checkers (
  activity_id  INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  PRIMARY KEY (activity_id, user_id),
  KEY idx_kpi_activity_checkers_user (user_id),
  CONSTRAINT fk_kpi_ac_act FOREIGN KEY (activity_id) REFERENCES kpi_activities(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_ac_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- รายงานผลการตรวจงาน (ข้อความ/ไฟล์อยู่ใน kpi_progress ที่ progress_id)
--   note = บันทึกการตรวจ · pass = ตรวจผ่าน รออนุมัติ · return = ส่งกลับให้ผู้ปฏิบัติแก้ไข (กิจกรรมกลับเป็น "ยังไม่ส่ง")
CREATE TABLE IF NOT EXISTS kpi_checks (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  activity_id  INT UNSIGNED NOT NULL,
  progress_id  INT UNSIGNED NULL,
  user_id      INT UNSIGNED NULL,
  result       ENUM('note', 'pass', 'return') NOT NULL DEFAULT 'note',
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_kpi_checks_act (activity_id, id),
  KEY idx_kpi_checks_prog (progress_id),
  CONSTRAINT fk_kpi_checks_act FOREIGN KEY (activity_id) REFERENCES kpi_activities(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_checks_prog FOREIGN KEY (progress_id) REFERENCES kpi_progress(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_checks_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้อนุมัติข้อมูลของตัวชี้วัด
CREATE TABLE IF NOT EXISTS kpi_indicator_approvers (
  indicator_id  INT UNSIGNED NOT NULL,
  user_id       INT UNSIGNED NOT NULL,
  PRIMARY KEY (indicator_id, user_id),
  KEY idx_kpi_indicator_approvers_user (user_id),
  CONSTRAINT fk_kpi_ia_ind FOREIGN KEY (indicator_id) REFERENCES kpi_indicators(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_ia_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ผู้อนุมัติข้อมูลรายกิจกรรม (ไม่ระบุ = ผู้อนุมัติข้อมูลของตัวชี้วัดทุกคน)
CREATE TABLE IF NOT EXISTS kpi_activity_approvers (
  activity_id  INT UNSIGNED NOT NULL,
  user_id      INT UNSIGNED NOT NULL,
  PRIMARY KEY (activity_id, user_id),
  KEY idx_kpi_activity_approvers_user (user_id),
  CONSTRAINT fk_kpi_aa_act FOREIGN KEY (activity_id) REFERENCES kpi_activities(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_aa_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- บันทึกการอนุมัติข้อมูล (ข้อความ/ไฟล์อยู่ใน kpi_progress ที่ progress_id) · วันที่อนุมัติ = created_at
CREATE TABLE IF NOT EXISTS kpi_approvals (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  activity_id  INT UNSIGNED NOT NULL,
  progress_id  INT UNSIGNED NULL,
  user_id      INT UNSIGNED NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_kpi_approvals_act (activity_id, id),
  KEY idx_kpi_approvals_prog (progress_id),
  CONSTRAINT fk_kpi_approvals_act FOREIGN KEY (activity_id) REFERENCES kpi_activities(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_approvals_prog FOREIGN KEY (progress_id) REFERENCES kpi_progress(id) ON DELETE CASCADE,
  CONSTRAINT fk_kpi_approvals_user FOREIGN KEY (user_id) REFERENCES core_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ############################################################################
-- ส่วนที่ 2: ย้ายข้อมูลระบบวัสดุ (database/legacy/01_inventory.sql)
-- ############################################################################
-- ============================================================================
-- ย้ายข้อมูลจากระบบวัสดุเดิม (ฐานข้อมูล `nsokhkaen_inventory`) เข้าสู่ระบบใหม่ (`nsokhkaen`)
-- รายละเอียดขั้นตอนทั้งหมด: docs/MIGRATION.md
--
-- เงื่อนไข:
--   1. ฐานข้อมูลเดิมผ่าน migration ของระบบเดิมครบถึง 009_add_requisition_approval.sql แล้ว
--   2. ฐานข้อมูลใหม่สร้างจาก database/schema.sql แล้ว และ "ยังว่าง" (ห้ามรัน seed.sql ก่อน)
--   3. ฐานข้อมูลทั้งสองอยู่บน MySQL/MariaDB เครื่องเดียวกัน
--   ถ้าชื่อฐานข้อมูลเดิมไม่ใช่ nsokhkaen_inventory ให้แทนที่ `nsokhkaen_inventory` ทั้งไฟล์
--   (หรือใช้ php tools/migrate_legacy.php --inventory-db=ชื่อจริง ซึ่งแทนที่ให้อัตโนมัติ)
--
-- สิ่งที่คงไว้เหมือนเดิม: id ทุกตาราง, ชื่อผู้ใช้/รหัสผ่าน/PIN (hash เดิม), qr_code ของวัสดุ
-- (สติ๊กเกอร์เดิมยังสแกนได้), เลขที่ใบเบิก และลำดับเลขที่ใบเบิกถัดไป
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;
START TRANSACTION;

-- ---------- ผู้ใช้ → ระบบกลาง (คง id เดิม) ----------
-- admin ของระบบเดิม ("จัดการได้ทุกระบบ") = ผู้ดูแลระบบกลาง (is_superadmin) ในระบบใหม่
INSERT INTO core_users (id, username, password_hash, full_name, position, pin_hash, is_superadmin, is_active, created_at, updated_at)
SELECT id, username, password_hash, full_name, position, pin_hash, (role = 'admin'), is_active, created_at, updated_at
FROM `nsokhkaen_inventory`.`users`;

-- สิทธิ์ในระบบวัสดุตาม role เดิม (admin / staff)
INSERT INTO core_user_roles (user_id, module_key, role)
SELECT id, 'inventory', role FROM `nsokhkaen_inventory`.`users`;

-- ---------- ค่าตั้งค่า ----------
-- app_name / app_url เดิมเป็นของระบบวัสดุ ไม่ย้าย — ระบบใหม่ใช้ค่ากลางด้านล่าง (แก้ได้ที่เมนูตั้งค่าระบบ)
INSERT INTO inv_settings (`key`, `value`)
SELECT `key`, `value` FROM `nsokhkaen_inventory`.`settings`
WHERE `key` IN ('issuer_name', 'issuer_position', 'approver_name', 'approver_position');

INSERT IGNORE INTO core_settings (`key`, `value`) VALUES
('app_name', 'ระบบบริหารจัดการ สำนักงานสถิติจังหวัดขอนแก่น'),
('org_name', 'สำนักงานสถิติจังหวัดขอนแก่น');

-- ---------- ข้อมูลหลัก ----------
INSERT INTO inv_storage_locations (id, name, created_at)
SELECT id, name, created_at FROM `nsokhkaen_inventory`.`storage_locations`;

INSERT INTO inv_categories (id, name, item_type, created_at)
SELECT id, name, item_type, created_at FROM `nsokhkaen_inventory`.`categories`;

-- รูปภาพย้ายจาก uploads/materials/ → uploads/inventory/materials/
INSERT INTO inv_materials (id, material_code, qr_code, name, category_id, category_code, unit, unit_cost,
                           stock_qty, min_stock, storage_location, image_path, note, created_by, created_at, updated_at)
SELECT id, material_code, qr_code, name, category_id, category_code, unit, unit_cost,
       stock_qty, min_stock, storage_location,
       CASE WHEN image_path LIKE 'uploads/materials/%'
            THEN CONCAT('uploads/inventory/materials/', SUBSTRING(image_path, CHAR_LENGTH('uploads/materials/') + 1))
            ELSE image_path END,
       note, created_by, created_at, updated_at
FROM `nsokhkaen_inventory`.`materials`;

-- ครุภัณฑ์ (ไม่มีหน้าจอใช้งานแล้ว แต่ย้ายไว้เพื่อรักษาข้อมูลเดิม)
INSERT INTO inv_assets (id, asset_code, qr_code, name, category_id, brand_model, serial_number, status,
                        storage_location, acquired_date, image_path, note, created_by, created_at, updated_at)
SELECT id, asset_code, qr_code, name, category_id, brand_model, serial_number, status,
       storage_location, acquired_date,
       CASE WHEN image_path LIKE 'uploads/assets/%'
            THEN CONCAT('uploads/inventory/assets/', SUBSTRING(image_path, CHAR_LENGTH('uploads/assets/') + 1))
            ELSE image_path END,
       note, created_by, created_at, updated_at
FROM `nsokhkaen_inventory`.`assets`;

-- ---------- ใบเบิกและประวัติ ----------
INSERT INTO inv_requisitions (id, requisition_no, purpose, requester_name, requester_position,
                              created_by, created_at, approved_by, approved_at)
SELECT id, requisition_no, purpose, requester_name, requester_position,
       created_by, created_at, approved_by, approved_at
FROM `nsokhkaen_inventory`.`requisitions`;

INSERT INTO inv_requisition_items (id, requisition_id, item_type, material_id, asset_id, item_name, unit,
                                   quantity_requested, quantity_issued, note)
SELECT id, requisition_id, item_type, material_id, asset_id, item_name, unit,
       quantity_requested, quantity_issued, note
FROM `nsokhkaen_inventory`.`requisition_items`;

INSERT INTO inv_material_transactions (id, material_id, user_id, requisition_id, transaction_type,
                                       quantity, balance_after, note, created_at)
SELECT id, material_id, user_id, requisition_id, transaction_type, quantity, balance_after, note, created_at
FROM `nsokhkaen_inventory`.`material_transactions`;

INSERT INTO inv_asset_transactions (id, asset_id, user_id, requisition_id, action, borrower_name, note, created_at)
SELECT id, asset_id, user_id, requisition_id, action, borrower_name, note, created_at
FROM `nsokhkaen_inventory`.`asset_transactions`;

COMMIT;
SET FOREIGN_KEY_CHECKS = 1;

-- ตรวจสอบจำนวนแถว (ควรเท่ากับฐานข้อมูลเดิม)
SELECT 'users' AS tbl, (SELECT COUNT(*) FROM `nsokhkaen_inventory`.`users`) AS legacy, (SELECT COUNT(*) FROM core_users) AS migrated
UNION ALL SELECT 'materials', (SELECT COUNT(*) FROM `nsokhkaen_inventory`.`materials`), (SELECT COUNT(*) FROM inv_materials)
UNION ALL SELECT 'requisitions', (SELECT COUNT(*) FROM `nsokhkaen_inventory`.`requisitions`), (SELECT COUNT(*) FROM inv_requisitions)
UNION ALL SELECT 'requisition_items', (SELECT COUNT(*) FROM `nsokhkaen_inventory`.`requisition_items`), (SELECT COUNT(*) FROM inv_requisition_items)
UNION ALL SELECT 'material_transactions', (SELECT COUNT(*) FROM `nsokhkaen_inventory`.`material_transactions`), (SELECT COUNT(*) FROM inv_material_transactions)
UNION ALL SELECT 'stock_qty_total', (SELECT COALESCE(SUM(stock_qty),0) FROM `nsokhkaen_inventory`.`materials`), (SELECT COALESCE(SUM(stock_qty),0) FROM inv_materials);

-- ############################################################################
-- ส่วนที่ 3: ย้ายข้อมูลระบบศูนย์ดิจิทัลชุมชน (database/legacy/02_digitalcc.sql)
-- ############################################################################
-- ============================================================================
-- ย้ายข้อมูลจากระบบศูนย์ดิจิทัลชุมชนเดิม (ฐานข้อมูล `digitalcc_khonkaen`) เข้าสู่ระบบใหม่ (`nsokhkaen`)
-- รันหลัง 01_inventory.sql (หรือหลังติดตั้งใหม่ถ้าไม่มีระบบวัสดุเดิม) — รายละเอียด: docs/MIGRATION.md
--
-- เงื่อนไข: ฐานข้อมูลเดิมรัน database/migrate_visits.sql ของระบบเดิมแล้ว (มีตาราง visits และคอลัมน์ code, house_no, moo)
-- ถ้าชื่อฐานข้อมูลเดิมไม่ใช่ digitalcc_khonkaen ให้แทนที่ `digitalcc_khonkaen` ทั้งไฟล์
--
-- ผู้ใช้: ถ้าชื่อผู้ใช้ซ้ำกับบัญชีที่มีอยู่แล้ว (เช่น admin จากระบบวัสดุ) ถือว่าเป็นคนเดียวกัน
--         ใช้รหัสผ่านเดิมของบัญชีที่มีอยู่ แล้วเพิ่มสิทธิ์ระบบศูนย์ฯ ให้
-- รูปภาพ: path ในฐานข้อมูลเติมหน้า digitalcc/ (ไฟล์ต้องคัดลอกจาก uploads/ เดิม → uploads/digitalcc/)
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;
START TRANSACTION;

-- ---------- ผู้ใช้ ----------
INSERT INTO core_users (username, password_hash, full_name, created_at)
SELECT u.username, u.password_hash, u.fullname, u.created_at
FROM `digitalcc_khonkaen`.`users` u
WHERE NOT EXISTS (SELECT 1 FROM core_users c WHERE c.username = u.username COLLATE utf8mb4_unicode_ci);

-- ผู้ใช้ระบบเดิมทุกคนมีสิทธิ์เต็ม → ผู้ดูแลระบบศูนย์ฯ
INSERT INTO core_user_roles (user_id, module_key, role)
SELECT c.id, 'digitalcc', 'admin'
FROM `digitalcc_khonkaen`.`users` u
JOIN core_users c ON c.username = u.username COLLATE utf8mb4_unicode_ci
ON DUPLICATE KEY UPDATE role = VALUES(role);

-- ---------- ศูนย์ (คง id เดิม เพื่อให้ลิงก์ center.html?id= เดิมยังใช้ได้) ----------
INSERT INTO dcc_centers (id, code, name, center_type, house_no, moo, address, village, subdistrict, district, province,
                         postcode, lat, lng, phone, email, facebook, open_hours, services, description, cover_image,
                         is_active, created_at, updated_at)
SELECT id, code, name,
       CASE WHEN center_type = 'กศน.' THEN 'สกร.' ELSE center_type END,
       house_no, moo, address, village, subdistrict, district, province, postcode, lat, lng, phone, email, facebook,
       open_hours, services, description,
       CASE WHEN cover_image <> '' THEN CONCAT('digitalcc/', cover_image) ELSE '' END,
       is_active, created_at, updated_at
FROM `digitalcc_khonkaen`.`centers`;

INSERT INTO dcc_center_images (id, center_id, file, caption, created_at)
SELECT id, center_id, CONCAT('digitalcc/', file), caption, created_at FROM `digitalcc_khonkaen`.`center_images`;

INSERT INTO dcc_center_staff (id, center_id, name, position, phone, email, line_id, bio, photo, sort_order, created_at)
SELECT id, center_id, name, position, phone, email, line_id, bio,
       CASE WHEN photo <> '' THEN CONCAT('digitalcc/', photo) ELSE '' END, sort_order, created_at
FROM `digitalcc_khonkaen`.`center_staff`;

INSERT INTO dcc_activities (id, center_id, title, activity_date, organizer, participants, description, cover_image, created_at, updated_at)
SELECT id, center_id, title, activity_date, organizer, participants, description,
       CASE WHEN cover_image <> '' THEN CONCAT('digitalcc/', cover_image) ELSE '' END, created_at, updated_at
FROM `digitalcc_khonkaen`.`activities`;

INSERT INTO dcc_activity_images (id, activity_id, file, caption, created_at)
SELECT id, activity_id, CONCAT('digitalcc/', file), caption, created_at FROM `digitalcc_khonkaen`.`activity_images`;

-- ---------- การตรวจเยี่ยม (created_by เดิม → id ผู้ใช้ใหม่ โดยจับคู่ด้วยชื่อผู้ใช้) ----------
INSERT INTO dcc_visits (id, center_id, activity_id, visit_date, visit_time, data, problems, suggestions,
                        informant_name, informant_position, inspector_name, inspector_position, lat, lng,
                        created_by, created_at, updated_at)
SELECT v.id, v.center_id, v.activity_id, v.visit_date, v.visit_time, v.data, v.problems, v.suggestions,
       v.informant_name, v.informant_position, v.inspector_name, v.inspector_position, v.lat, v.lng,
       c.id, v.created_at, v.updated_at
FROM `digitalcc_khonkaen`.`visits` v
LEFT JOIN `digitalcc_khonkaen`.`users` lu ON lu.id = v.created_by
LEFT JOIN core_users c ON c.username = lu.username COLLATE utf8mb4_unicode_ci;

COMMIT;
SET FOREIGN_KEY_CHECKS = 1;

SELECT 'centers' AS tbl, (SELECT COUNT(*) FROM `digitalcc_khonkaen`.`centers`) AS legacy, (SELECT COUNT(*) FROM dcc_centers) AS migrated
UNION ALL SELECT 'center_staff', (SELECT COUNT(*) FROM `digitalcc_khonkaen`.`center_staff`), (SELECT COUNT(*) FROM dcc_center_staff)
UNION ALL SELECT 'center_images', (SELECT COUNT(*) FROM `digitalcc_khonkaen`.`center_images`), (SELECT COUNT(*) FROM dcc_center_images)
UNION ALL SELECT 'activities', (SELECT COUNT(*) FROM `digitalcc_khonkaen`.`activities`), (SELECT COUNT(*) FROM dcc_activities)
UNION ALL SELECT 'activity_images', (SELECT COUNT(*) FROM `digitalcc_khonkaen`.`activity_images`), (SELECT COUNT(*) FROM dcc_activity_images)
UNION ALL SELECT 'visits', (SELECT COUNT(*) FROM `digitalcc_khonkaen`.`visits`), (SELECT COUNT(*) FROM dcc_visits);

-- ############################################################################
-- ส่วนที่ 4: ค่าตั้งค่าของสำนักงาน
-- ############################################################################
-- URL ของระบบใหม่ (ใช้ใน QR Code) — เครื่องเซิร์ฟเวอร์เดิมของระบบวัสดุคือ 192.168.144.83
-- ถ้าติดตั้งที่อื่น แก้ภายหลังได้ที่ ผู้ดูแลระบบกลาง → ตั้งค่าระบบ
INSERT INTO core_settings (`key`, `value`) VALUES ('app_url', 'http://192.168.144.83/nsokhkaen/')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);

-- สรุปผู้ใช้และสิทธิ์หลังย้าย (ตรวจว่าถูกต้อง แล้วปรับได้ที่เมนู ผู้ใช้งานและสิทธิ์)
SELECT u.id, u.username, u.full_name, u.is_superadmin AS superadmin,
       GROUP_CONCAT(CONCAT(r.module_key, ':', r.role) ORDER BY r.module_key SEPARATOR ', ') AS roles,
       (u.pin_hash IS NOT NULL) AS has_pin
FROM core_users u LEFT JOIN core_user_roles r ON r.user_id = u.id
GROUP BY u.id ORDER BY u.id;
