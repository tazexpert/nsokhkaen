-- ============================================================================
-- ระบบตัวชี้วัด: ผู้อนุมัติข้อมูล — รันซ้ำได้
--   ขั้นตอน: ผู้ปฏิบัติบันทึกว่าดำเนินการครบถ้วน → ผู้ตรวจงานตรวจสอบข้อมูล → ผู้อนุมัติข้อมูลอนุมัติ
--   ผู้ควบคุมตัวชี้วัด / สถิติจังหวัด (หรือผู้รักษาราชการแทน) ดูภาพรวมและได้รับแจ้งทุกขั้นตอน
--   kpi_indicator_approvers / kpi_activity_approvers = ผู้อนุมัติข้อมูล · kpi_approvals = บันทึกการอนุมัติ (วันที่/ผู้อนุมัติ)
--   CREATE TABLE อย่างเดียว (ไม่ใช้ ALTER TABLE — ใช้ได้กับเซิร์ฟเวอร์ที่ไม่มีสิทธิ์ ALTER) · ต้องรัน 20261218_kpi_checkers.sql ก่อน
--   mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261219_kpi_approvers.sql
-- ============================================================================
SET NAMES utf8mb4;
USE nsokhkaen;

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
