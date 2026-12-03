-- ============================================================================
-- ระบบตัวชี้วัด: ขั้นตอนตรวจงาน (ผู้ปฏิบัติส่งงาน → ผู้ตรวจงานตรวจ → ผู้ควบคุมตัวชี้วัดอนุมัติ) — รันซ้ำได้
--   kpi_indicator_checkers / kpi_activity_checkers = ผู้ตรวจงาน · kpi_checks = รายงานผลการตรวจงาน
--   CREATE TABLE อย่างเดียว (ไม่ใช้ ALTER TABLE — ใช้ได้กับเซิร์ฟเวอร์ที่ไม่มีสิทธิ์ ALTER)
--   mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261218_kpi_checkers.sql
-- ============================================================================
SET NAMES utf8mb4;
USE nsokhkaen;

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
