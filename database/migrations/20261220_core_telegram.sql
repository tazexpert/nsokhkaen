-- ============================================================================
-- แจ้งเตือนผ่าน Telegram — รันซ้ำได้ · CREATE TABLE อย่างเดียว (ไม่ต้องใช้สิทธิ์ ALTER)
--   core_telegram_links = การเชื่อมต่อบัญชีผู้ใช้กับ Telegram (chat_id) + รหัสเชื่อมต่อชั่วคราว
--   core_telegram_sent  = การแจ้งเตือนที่ส่งแล้ว (กันส่งซ้ำ)
--   ตั้งค่า bot ที่เมนู ผู้ดูแลระบบ → แจ้งเตือน Telegram · วิธีตั้งค่าดู docs/TELEGRAM.md
--   mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261220_core_telegram.sql
-- ============================================================================
SET NAMES utf8mb4;
USE nsokhkaen;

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
