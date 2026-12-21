# แนวทางการย้ายระบบ (Migration) สู่ระบบบริหารจัดการใหม่

เอกสารนี้อธิบายการย้าย **ระบบบริหารจัดการวัสดุ (nsokhkaen_inventory) ที่ใช้งานอยู่จริง**
และ **ระบบศูนย์ดิจิทัลชุมชน (nsokhkaen_digitalcc)** เข้าสู่ระบบใหม่ `nsokhkaen` ที่ใช้ login เดียว

> ระยะเวลาที่ควรเผื่อ: ประมาณ 30–60 นาที ควรทำนอกเวลาที่มีการเบิกวัสดุ (เช่น หลังเลิกงาน)
> ระหว่างย้ายให้ "ปิดรับการเบิก" ชั่วคราว เพื่อไม่ให้มีข้อมูลใหม่เข้าระบบเดิมหลังสำรองข้อมูล

---

## สรุปสิ่งที่เปลี่ยน

| เรื่อง | ระบบเดิม | ระบบใหม่ |
|---|---|---|
| ฐานข้อมูล | `nsokhkaen_inventory`, `digitalcc_khonkaen` (แยกกัน) | `nsokhkaen` ฐานข้อมูลเดียว แยกตารางด้วย prefix |
| ตารางผู้ใช้ | `users` แยกแต่ละระบบ | `core_users` ใช้ร่วมกัน + `core_user_roles` สิทธิ์รายระบบ |
| ตารางระบบวัสดุ | `materials`, `requisitions`, … | `inv_materials`, `inv_requisitions`, … |
| ตารางศูนย์ฯ | `centers`, `visits`, … | `dcc_centers`, `dcc_visits`, … |
| URL ระบบวัสดุ | `/nsokhkaen_inventory/public/scan.php` | `/nsokhkaen/modules/inventory/scan.php` |
| URL เว็บศูนย์ฯ | `/digital.html`, `/center.html?id=` | `/nsokhkaen/modules/digitalcc/public/` |
| รูปวัสดุ | `uploads/materials/` | `uploads/inventory/materials/` |
| รูปศูนย์ฯ | `uploads/centers/` ฯลฯ | `uploads/digitalcc/centers/` ฯลฯ |

**สิ่งที่คงเดิม (ผู้ใช้ไม่ต้องทำอะไร):**
- ชื่อผู้ใช้ / รหัสผ่าน / PIN เดิมใช้ได้ทันที (ย้าย hash เดิมมาทั้งหมด)
- `id` ของทุกตาราง, เลขที่ใบเบิก และ **เลขที่ใบเบิกถัดไปต่อจากเดิม** (เช่น เดิมล่าสุด 57/2569 → ใบถัดไป 58/2569)
- ค่า `qr_code` ของวัสดุทุกรายการ → **สติ๊กเกอร์ QR Code ที่พิมพ์แปะไว้แล้วใช้ต่อได้** (ผ่านไฟล์ redirect ในขั้นที่ 6)
- ประวัติการเบิก การอนุมัติ ยอดคงเหลือ รูปภาพ และชื่อผู้จ่าย/ผู้อนุมัติในใบเบิก
- `id` ของศูนย์ดิจิทัลชุมชน → ลิงก์ `center.html?id=` เดิมยังพาไปศูนย์เดียวกัน

**สิทธิ์หลังย้าย (ข้อมูลจริงของสำนักงาน):** `admin` และ `zianso` → ผู้ดูแลระบบกลาง, ผู้ใช้อื่น 18 คน → เจ้าหน้าที่ระบบวัสดุ
· บัญชี `admin` ของระบบศูนย์ฯ รวมกับ `admin` ของระบบวัสดุ (ใช้รหัสผ่านของระบบวัสดุ)

**หลักการกำหนดสิทธิ์:**
- ผู้ใช้ role `admin` ของระบบวัสดุเดิม → **ผู้ดูแลระบบกลาง** (จัดการผู้ใช้ทุกระบบ + สิทธิ์สูงสุดทุกระบบ) และผู้ดูแลระบบวัสดุ
- ผู้ใช้ role `staff` → เจ้าหน้าที่ระบบวัสดุ (เหมือนเดิม)
- ผู้ใช้ระบบศูนย์ฯ เดิม → ผู้ดูแลระบบศูนย์ฯ
- ชื่อผู้ใช้ที่ซ้ำกันระหว่างสองระบบ (เช่น `admin`) ถือเป็นคนเดียวกัน: ใช้รหัสผ่านของ **ระบบวัสดุ** และได้สิทธิ์ทั้งสองระบบ
- ปรับสิทธิ์ภายหลังได้ที่เมนู **ผู้ดูแลระบบกลาง → ผู้ใช้งานและสิทธิ์**

---

## ระบบใหม่ใช้งานอยู่แล้ว แต่ระบบเบิกวัสดุเดิมยังเปิดอยู่ (ดึงข้อมูลรอบสุดท้ายก่อนเปิดใช้จริง)

ใช้กรณีนี้เมื่อ: ติดตั้งระบบใหม่และย้ายข้อมูลไปแล้ว มีการใช้งานระบบใหม่บางส่วน (สลิป ปฏิทิน ครุภัณฑ์ การยืม สิทธิ์ผู้ใช้ รูปโปรไฟล์)
แต่เจ้าหน้าที่ยังเบิกวัสดุผ่านระบบเดิมอยู่ → **ห้ามใช้ขั้นที่ 3 / `migrate_all_in_one.sql`** (ต้องเริ่มจากฐานข้อมูลว่าง ข้อมูลใหม่จะหายหมด)
ให้ใช้ "ดึงข้อมูลรอบสุดท้าย" ซึ่งแทนที่ **เฉพาะข้อมูลวัสดุ/ใบเบิก** ด้วยข้อมูลล่าสุดจากระบบเดิม

| แทนที่ด้วยข้อมูลระบบเดิม | ไม่แตะ (คงข้อมูลในระบบใหม่) |
|---|---|
| วัสดุ (ยอดคงเหลือ รูป qr_code) หมวดหมู่ ที่เก็บ | ผู้ใช้ที่มีอยู่แล้ว: รหัสผ่าน PIN สิทธิ์ กลุ่มงาน รูปโปรไฟล์ |
| ใบเบิก รายการเบิก ประวัติรับ-จ่าย (เลขที่ใบเบิกถัดไปต่อจากระบบเดิม) | ทะเบียนครุภัณฑ์ใหม่ การยืม-คืน ผู้ลงนาม/ตั้งค่า |
| ผู้ใช้ที่เพิ่มในระบบเดิมภายหลัง → สร้างบัญชีให้ (รหัสผ่าน/PIN เดิม สิทธิ์เจ้าหน้าที่วัสดุ) | สลิปเงินเดือน ปฏิทิน ศูนย์ดิจิทัลชุมชน |

> ใบเบิกที่ทดลองบันทึกในระบบใหม่จะถูกแทนที่ (ระบบเดิมเป็นข้อมูลจริงจนถึงวันเปิดใช้) · รันซ้ำได้ ไม่สร้างผู้ใช้ซ้ำ

**ขั้นตอน (วันเปิดใช้จริง ทำนอกเวลาเบิก ~20 นาที)**

1. อัปเดตโค้ดระบบใหม่ให้ล่าสุด และรันไฟล์ใน `database/migrations/` ที่ยังไม่เคยรัน (ดูหัวข้อ "อัปเดตฐานข้อมูลที่ย้ายไปแล้ว")
2. **ปิดรับการเบิกในระบบเดิม** (แจ้งเจ้าหน้าที่หยุดเบิก)
3. **สำรองข้อมูลทั้งสองฐานข้อมูล**
   ```bash
   mysqldump -u root -p --routines nsokhkaen_inventory > backup_inventory_final.sql
   mysqldump -u root -p --routines nsokhkaen > backup_nsokhkaen_before_resync.sql
   ```
4. ตรวจความพร้อม (ไม่เขียนข้อมูล) — ที่โฟลเดอร์ `nsokhkaen` (XAMPP: `C:\xampp\php\php.exe` แทน `php`)
   ```bash
   php tools/migrate_legacy.php --check --resync-inventory --inventory-db=nsokhkaen_inventory --inventory-dir=C:\xampp\htdocs\nsokhkaen_inventory
   ```
   จะแสดงจำนวนข้อมูล ผู้ใช้ใหม่ที่จะสร้างบัญชีให้ และใบเบิกในระบบใหม่ที่จะถูกแทนที่
   (ผู้ใช้ฐานข้อมูลใน `config.local.php` ต้องมีสิทธิ์ SELECT ฐานข้อมูลเดิม — ใช้ root ได้เลย)
5. ดึงข้อมูลจริง (คัดลอกรูปวัสดุให้ด้วย)
   ```bash
   php tools/migrate_legacy.php --run --resync-inventory --inventory-db=nsokhkaen_inventory --inventory-dir=C:\xampp\htdocs\nsokhkaen_inventory
   ```
   ตารางสรุปต้องเป็น `OK` ทุกบรรทัด และ "ไฟล์รูปครบ"
   - ใช้ phpMyAdmin / Navicat แทนได้: Import `database/legacy/03_resync_inventory.sql`
     แล้วคัดลอกรูปเอง `nsokhkaen_inventory/uploads/materials/*` → `nsokhkaen/uploads/inventory/materials/`
6. ตั้ง redirect URL เดิมและสติ๊กเกอร์ QR เดิม ตาม **ขั้นที่ 6** (ถ้ายังไม่ได้ทำ) — หลังขั้นนี้ระบบเดิมจะเปิดไม่ได้อีก
7. ตรวจ: ยอดคงเหลือ/ใบเบิกล่าสุดตรงกับระบบเดิม · เบิกทดสอบ 1 ใบได้เลขที่ต่อจากระบบเดิม · สแกนสติ๊กเกอร์เดิมได้ · APP_URL ไม่ใช่ localhost
8. ย้อนกลับ (ถ้ามีปัญหา): นำเข้า `backup_nsokhkaen_before_resync.sql` กลับเข้าฐานข้อมูล `nsokhkaen`

---

## ขั้นที่ 0 — เตรียมความพร้อม

1. **ระบบเดิมต้องเป็นเวอร์ชันล่าสุด**
   - ระบบวัสดุ: รัน migration ของระบบเดิมครบถึง `009_add_requisition_approval.sql`
     (ตรวจได้: ตาราง `requisitions` ต้องมีคอลัมน์ `approved_at`)
   - ระบบศูนย์ฯ (ถ้าใช้): รัน `database/migrate_visits.sql` ของระบบเดิมแล้ว
2. PHP 8.0+ (`pdo_mysql`, `gd`, `zip`, `simplexml`), MySQL 5.7+ / MariaDB 10.3+
3. ฐานข้อมูลเดิมและใหม่ต้องอยู่บน **เซิร์ฟเวอร์ MySQL เดียวกัน** (สคริปต์ใช้ `INSERT … SELECT` ข้ามฐานข้อมูล)

## ขั้นที่ 1 — สำรองข้อมูล (สำคัญที่สุด)

```bash
mysqldump -u root -p --routines nsokhkaen_inventory > backup_inventory_YYYYMMDD.sql
mysqldump -u root -p --routines digitalcc_khonkaen  > backup_digitalcc_YYYYMMDD.sql
```

และคัดลอกโฟลเดอร์โปรเจกต์เดิมทั้งโฟลเดอร์เก็บไว้ (โดยเฉพาะ `uploads/`) เช่น
`C:\xampp\htdocs\nsokhkaen_inventory` → `C:\backup\nsokhkaen_inventory_YYYYMMDD`

> ใช้ phpMyAdmin ก็ได้: เลือกฐานข้อมูล → Export → Quick → SQL

## ขั้นที่ 2 — ติดตั้งโค้ดระบบใหม่

```bash
cd C:\xampp\htdocs          # หรือโฟลเดอร์เว็บของเซิร์ฟเวอร์
git clone https://github.com/tazexpert/nsokhkaen.git
```

สร้างไฟล์ `nsokhkaen/config.local.php` (ไม่ถูกเก็บใน git):

```php
<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'nsokhkaen');
define('DB_USER', 'root');
define('DB_PASS', '');
```

ให้เว็บเซิร์ฟเวอร์เขียนโฟลเดอร์ `uploads/` และ `libs/phpqrcode/cache/` ได้

## ขั้นที่ 3 — สร้างฐานข้อมูลใหม่ (โครงสร้างอย่างเดียว)

```bash
mysql -u root -p < database/schema.sql
```

> **ห้ามรัน `database/seed.sql`** ในกรณี migrate — ไฟล์นั้นสร้างผู้ใช้ `admin` ใหม่ ซึ่งจะชนกับ id ของผู้ใช้เดิม

## ขั้นที่ 4 — ปิดรับการเบิกในระบบเดิม

แจ้งเจ้าหน้าที่ให้หยุดเบิกชั่วคราว แล้ว (ถ้าข้อมูลเปลี่ยนหลังขั้นที่ 1) สำรองข้อมูลซ้ำอีกครั้ง

## ขั้นที่ 5 — ย้ายข้อมูล

### วิธี ก. ใช้เครื่องมือ (แนะนำ) — ตรวจความพร้อม ย้ายข้อมูล คัดลอกรูป และตรวจผลให้อัตโนมัติ

เปิด Command Prompt ที่โฟลเดอร์ `nsokhkaen` (XAMPP: `C:\xampp\php\php.exe` แทน `php`)

```bash
# 1) ตรวจความพร้อม (ไม่เขียนข้อมูล)
php tools/migrate_legacy.php --check ^
    --inventory-db=nsokhkaen_inventory --inventory-dir=C:\xampp\htdocs\nsokhkaen_inventory ^
    --digitalcc-db=digitalcc_khonkaen  --digitalcc-dir=C:\xampp\htdocs\nsokhkaen_digitalcc

# 2) ถ้าทุกข้อเป็น [OK] ให้ย้ายจริง พร้อมตั้ง URL ของระบบใหม่ (ใช้ใน QR Code)
php tools/migrate_legacy.php --run ^
    --inventory-db=nsokhkaen_inventory --inventory-dir=C:\xampp\htdocs\nsokhkaen_inventory ^
    --digitalcc-db=digitalcc_khonkaen  --digitalcc-dir=C:\xampp\htdocs\nsokhkaen_digitalcc ^
    --app-url=http://192.168.1.50/nsokhkaen/
```

(บน Linux ใช้ `\` แทน `^` ต่อบรรทัด) ถ้าไม่เคยใช้ระบบศูนย์ฯ ให้ตัดตัวเลือก `--digitalcc-*` ออก

ผลลัพธ์จะแสดงจำนวนแถวเดิม/ใหม่ของแต่ละตาราง (ต้องเป็น `OK` ทั้งหมด) และตรวจว่าไฟล์รูปที่อ้างถึงมีครบ
ถ้าย้ายไม่สำเร็จกลางทาง: ลบฐานข้อมูล `nsokhkaen` ทิ้ง รันขั้นที่ 3 ใหม่ แล้วลองอีกครั้ง (ฐานข้อมูลเดิมไม่ถูกแก้ไข)

### วิธี ข. ไฟล์ SQL ไฟล์เดียว (phpMyAdmin / Navicat) — ทำขั้นที่ 3 และ 5 ในครั้งเดียว

ไฟล์ `database/legacy/migrate_all_in_one.sql` สร้างฐานข้อมูล `nsokhkaen` พร้อมตาราง แล้วย้ายข้อมูลทั้งสองระบบ
และตั้ง URL ระบบใหม่เป็น `http://192.168.144.83/nsokhkaen/` ให้เลย (ข้ามขั้นที่ 3 ได้)

```bash
mysql -u root -p --default-character-set=utf8mb4 < database/legacy/migrate_all_in_one.sql
```

Navicat: คลิกขวาที่ connection → Execute SQL File… → เลือกไฟล์นี้ · phpMyAdmin: แท็บ Import (ไม่ต้องเลือกฐานข้อมูลก่อน)

ท้ายไฟล์แสดงตารางเทียบจำนวนแถวเดิม/ใหม่ และรายชื่อผู้ใช้พร้อมสิทธิ์หลังย้าย — ตรวจให้ครบ
ถ้าเจอ `Duplicate entry` แปลว่าฐานข้อมูล `nsokhkaen` มีข้อมูลแล้ว: `DROP DATABASE nsokhkaen;` แล้วรันใหม่
จากนั้นคัดลอกรูปตามข้อ 4 ของวิธี ค. ด้านล่าง

> ผลทดสอบกับฐานข้อมูลจริง (export วันที่ 28 ต.ค. 2569): ผู้ใช้ 20, วัสดุ 94 (มีรูปทุกรายการ), ใบเบิก 9,
> รายการเบิก 40, ประวัติ 41, ยอดคงเหลือรวม 3,449 · ศูนย์ 46, ผู้ดูแล 46 — ตรงกันทุกตาราง,
> hash รหัสผ่าน/PIN และ qr_code ตรงกันทุกแถว, ใบเบิกถัดไปออกเลข 12/2569

### วิธี ค. รันไฟล์ SQL แยกทีละระบบ (phpMyAdmin)

1. (ถ้าชื่อฐานข้อมูลเดิมไม่ตรง) แก้ชื่อ `` `nsokhkaen_inventory` `` / `` `digitalcc_khonkaen` `` ในไฟล์ให้ตรง
2. Import `database/legacy/01_inventory.sql` แล้ว `database/legacy/02_digitalcc.sql`
3. ตรวจตารางสรุปท้ายไฟล์: คอลัมน์ legacy กับ migrated ต้องเท่ากัน
4. คัดลอกรูปเอง (ระบบวัสดุปัจจุบันมีรูป 94 ไฟล์):
   - `nsokhkaen_inventory/uploads/materials/*` → `nsokhkaen/uploads/inventory/materials/`
   - `nsokhkaen_digitalcc/uploads/centers/*` → `nsokhkaen/uploads/digitalcc/centers/` (และ `staff`, `activities` เช่นเดียวกัน)
5. เข้าสู่ระบบ แล้วตั้งค่า URL ที่ **ผู้ดูแลระบบกลาง → ตั้งค่าระบบ → URL ของระบบ**

## ขั้นที่ 6 — ให้ URL เดิมและสติ๊กเกอร์ QR เดิมใช้งานต่อได้

สติ๊กเกอร์ที่พิมพ์ไว้ฝังลิงก์เดิม เช่น `http://192.168.1.50/nsokhkaen_inventory/public/scan.php?qr=MAT-QR-0001`
ให้แทนที่โฟลเดอร์ระบบเดิมด้วยไฟล์ redirect:

1. ย้ายโฟลเดอร์เดิมไปเก็บ: `htdocs/nsokhkaen_inventory` → `htdocs/_old_nsokhkaen_inventory` (หรือเก็บในที่สำรอง)
2. คัดลอก `nsokhkaen/legacy-redirects/nsokhkaen_inventory` ไปเป็น `htdocs/nsokhkaen_inventory`
3. แก้ `htdocs/nsokhkaen_inventory/redirect-config.php` ให้เป็น URL ระบบใหม่:
   ```php
   const NEW_APP_URL = 'http://192.168.1.50/nsokhkaen/';
   ```
4. ทำเช่นเดียวกันกับเว็บศูนย์ฯ เดิม (ถ้ามี) ด้วย `legacy-redirects/digitalcc` และแก้ `redirect-config.js`

ผล: สแกนสติ๊กเกอร์เดิม → เปิด `…/nsokhkaen/modules/inventory/scan.php?qr=MAT-QR-0001` อัตโนมัติ
(ถ้ายังไม่ได้ยืนยันตัวตน จะไปหน้ากรอก PIN ก่อนแล้วกลับมาที่รายการนั้นเหมือนเดิม)

> สติ๊กเกอร์ที่พิมพ์ใหม่จากระบบใหม่จะใช้ URL ใหม่โดยตรง ไม่ต้องผ่าน redirect

## ขั้นที่ 7 — ตรวจสอบหลังย้าย (Checklist)

เข้าสู่ระบบที่ `http://<เซิร์ฟเวอร์>/nsokhkaen/` แล้วตรวจ:

- [ ] ผู้ดูแลระบบเดิม login ด้วยรหัสผ่านเดิมได้ และเห็นเมนู "ผู้ดูแลระบบกลาง"
- [ ] เจ้าหน้าที่ (staff) login ได้ และ **ไม่เห็น** รายงาน/ตั้งค่า/เมนูผู้ดูแลระบบกลาง
- [ ] หน้า "เข้าใช้ด้วย PIN" ใช้ PIN เดิมได้
- [ ] สแกนสติ๊กเกอร์เดิมด้วยมือถือ → เปิดรายการถูกต้อง → เพิ่มลงใบเบิก → บันทึก → ได้เลขที่ใบเบิกต่อจากเดิม
- [ ] เมนูวัสดุ: จำนวนรายการ ยอดคงเหลือ และรูปภาพตรงกับระบบเดิม
- [ ] ใบเบิกเก่าเปิดดู/พิมพ์ได้ ชื่อผู้จ่าย/ผู้อนุมัติขึ้นถูกต้อง สถานะอนุมัติถูกต้อง
- [ ] รายงานช่วงวันที่ย้อนหลังให้ยอดเท่ากับระบบเดิม
- [ ] พิมพ์ QR Code ใหม่ 1 ใบ แล้วสแกนจากมือถือได้ (ตรวจว่า APP_URL ถูกต้อง ไม่ใช่ localhost)
- [ ] (ศูนย์ฯ) เว็บไซต์สาธารณะแสดงศูนย์ แผนที่ และรูปครบ / หน้าตรวจเยี่ยมเปิดประวัติเดิมได้
- [ ] ผู้ดูแลระบบกลางตรวจ/ปรับสิทธิ์ผู้ใช้แต่ละคนที่ **ผู้ใช้งานและสิทธิ์**
- [ ] เปลี่ยนรหัสผ่านบัญชีที่ใช้รหัสผ่านเริ่มต้น (เช่น `password123`)

## ขั้นที่ 8 — เปิดใช้งาน และเก็บระบบเดิม

- แจ้งเจ้าหน้าที่ URL ใหม่: `http://<เซิร์ฟเวอร์>/nsokhkaen/`
- เก็บฐานข้อมูลเดิมไว้อย่างน้อย 1–3 เดือน (อ่านอย่างเดียว) ก่อนลบ
- ห้ามใช้ระบบเดิมบันทึกข้อมูลต่อ เพราะข้อมูลจะไม่ถูกส่งต่อมาระบบใหม่

## การย้อนกลับ (Rollback)

ระบบใหม่ไม่แก้ไขฐานข้อมูลเดิม หากต้องย้อนกลับ:
1. นำโฟลเดอร์ระบบเดิม (ที่ย้ายเก็บไว้ในขั้นที่ 6) กลับมาแทนไฟล์ redirect
2. ใช้งานระบบเดิมต่อได้ทันที (ข้อมูลที่บันทึกในระบบใหม่หลังย้ายจะไม่อยู่ในระบบเดิม)

## อัปเดตฐานข้อมูลที่ย้ายไปแล้ว

- ถ้า **ยังไม่ได้ย้าย** หรือจะย้ายใหม่: ใช้ `migrate_all_in_one.sql` / `schema.sql` เวอร์ชันล่าสุดได้เลย (มีครบแล้ว)
- ถ้า **ย้ายไปแล้วด้วยไฟล์เวอร์ชันก่อนหน้า**: รันไฟล์ใน `database/migrations/` ที่ยังไม่เคยรัน ตามลำดับ (รันซ้ำได้ ไม่กระทบข้อมูลเดิม)

| ไฟล์ | เนื้อหา |
|---|---|
| `20261028_core_workgroup_inv_equipment.sql` | กลุ่มงานผู้ใช้ การแจ้งเตือน ทะเบียนครุภัณฑ์และตารางการยืม |
| `20261029_inv_loans_attachment.sql` | การยืมผ่าน e-office: แนบไฟล์ใบยืม + เลขที่หนังสือ (ตัดการอนุมัติในระบบ) |
| `20261030_inv_equipment_assigned_user.sql` | ผู้ใช้งานประจำของครุภัณฑ์ (คอลัมน์ "ผู้ยืม/ผู้ใช้งาน") |
| `20261031_payslip_init.sql` | ระบบสลิปเงินเดือนพนักงาน (ตาราง `pay_*`) |
| `20261101_payslip_signers.sql` | ผู้ลงนามในสลิปแยกตามช่วงเวลา (ย้ายผู้ลงนามเดิมเป็นคนแรกให้อัตโนมัติ) |
| `20261102_calendar_userprefs.sql` | ระบบปฏิทินการปฏิบัติงาน (`cal_*`) + ลำดับระบบที่ผู้ใช้จัดเอง (`core_user_prefs`) |
| `20261103_payslip_comments.sql` | สลิปเงินเดือน: ผู้อนุมัติแจ้งแก้ไขให้ผู้จัดการสลิป (`pay_slip_comments`) |
| `20261104_calendar_duty.sql` | ปฏิทิน: เวรสำนักงาน (`cal_events.kind`) |
| `20261105_core_user_photo.sql` | รูปโปรไฟล์ผู้ใช้ (`core_users.photo`) |
| `20261106_calendar_visibility.sql` | ปฏิทิน: กิจกรรมสาธารณะ / ส่วนตัว (`cal_events.visibility`) |
| `20261107_core_user_nickname.sql` | ผู้ใช้งาน: ชื่อเล่น (`core_users.nickname`) |
| `20261108_core_user_sort_order.sql` | ผู้ใช้งาน: ลำดับการแสดงภายในกลุ่มตำแหน่ง (`core_users.sort_order`) |
| `20261109_core_notebook.sql` | สมุดบันทึกส่วนตัว เข้ารหัส (`core_notebook_revisions`) — **สำรองไฟล์ `storage/notebook_key.php` ไว้เสมอ** ถ้าหายจะเปิดบันทึกเดิมไม่ได้ |
| `20261110_core_messages.sql` | กล่องจดหมาย: ส่งข้อความถึงบุคลากร แนบไฟล์ได้ (`core_messages`, `core_message_files`) |
| `20261111_core_messages_richtext.sql` | กล่องจดหมาย: ข้อความจัดรูปแบบ (ขยาย `core_messages.body`) |
| `20261112_core_links.sql` | ลิงก์และเครื่องมือในหน้าแรก เก็บในฐานข้อมูล ผู้ดูแลจัดการได้ (`core_links`) |
| `20261113_calendar_plan.sql` | ปฏิทิน: แผนการปฏิบัติงานรายเดือน + เวรศาลากลาง (`cal_plan_*`, `cal_events.kind = guard`) |
| `20261114_calendar_guard_name.sql` | ปฏิทิน: เปลี่ยนชื่อเวรรักษาการณ์ศาลากลางฯ เป็น "เวรศาลากลาง" |
| `20261115_core_projects.sql` | โครงการที่รับผิดชอบ (`core_projects`) ใช้เป็นรหัสงานในแผน — ย้ายรหัสงานและแผนเดิมให้อัตโนมัติ |
| `20261116_core_user_positions.sql` | ผู้ใช้งาน: ตำแหน่งเพิ่มเติม ควบ / รักษาการ (`core_user_positions`) |
| `20261117_calendar_show_as.sql` | ปฏิทิน: เลือกตำแหน่งที่แสดงในตารางของผู้มีหลายตำแหน่ง (`cal_event_users.show_as`) |
| `20261118_ea.sql` | ระบบบริหารจัดการ EA: บัญชีเขตแจงนับ (`ea_areas`) และ EA ที่โครงการใช้สำรวจ (`ea_project_eas`) — นำเข้าบัญชี EA ที่เมนู EA → นำเข้าบัญชี EA |
| `20261119_ea_project_import.sql` | ระบบ EA: เลข PSU ประเภทการแจงนับ (Q1–Q4/Month) เดือน/ปีที่แจงนับ ปีงบประมาณ และพิกัด ของ EA โครงการ (นำเข้าจากไฟล์ EA_Report.csv) |
| `20261120_ea_assign.sql` | ระบบ EA: เวลา/ผู้มอบหมายผู้ปฏิบัติงาน (`assigned_at`, `assigned_by`) — ใช้กับหน้าสุ่มผู้ปฏิบัติงานและการแจ้งเตือน |
| `20261121_ea_code15.sql` | ระบบ EA: รหัส EA 15 หลัก (ภาค+จังหวัด+อำเภอ+ตำบล+เขตการปกครอง+หมู่บ้าน 3 หลัก/999+EA) เช่น 640010119990001 — แปลงรหัสเดิมให้อัตโนมัติ |
| `20261122_ea_local_org.sql` | ระบบ EA: เทศบาล / อบต. ของ EA (`local_code`, `local_name`) — หลังรันให้นำเข้าไฟล์ SurveyEaHome.xlsx ที่ EA → นำเข้าบัญชี EA เพื่อปรับรหัส EA 15 หลักให้ถูกต้อง (ปัจจุบันใช้ไฟล์ EaDetail.xlsx) |
| `20261123_ea_vacant.sql` | ระบบ EA: จำนวนบ้านว่าง (`vacant_houses`) — นำเข้าไฟล์ EaDetail.xlsx ที่ EA → นำเข้าบัญชี EA |
| `20261124_project_period.sql` | โครงการที่รับผิดชอบ: คาบการสำรวจ รายเดือน/รายไตรมาส/รายปี (`core_projects.survey_period`) — เติมจาก EA ของโครงการที่นำเข้าแล้วให้อัตโนมัติ |
| `20261125_ea_project_units.sql` | ระบบบริหารโครงการ: สถานประกอบการของโครงการ (`ea_project_units`) — นำเข้าจากบัญชีมอบหมายแบบมีชื่อสถานประกอบการ (เช่น สำรวจยอดขายรายไตรมาส) |
| `20261126_ea_claims.sql` | ระบบบริหารโครงการ: ใบเบิกค่าใช้จ่ายในการเดินทางไปราชการ (`ea_claims`, `ea_claim_days`) — พิมพ์แบบ 8708 แบบประกอบ และ บก.111 |
| `20261127_ea_claim_project_other.sql` | ใบเบิกค่าเดินทาง: โครงการ "อื่น ๆ" พิมพ์ชื่อเอง (`ea_claims.project_other`) |
| `20261128_cal_attendance.sql` | ปฏิทิน: เวลาปฏิบัติราชการ (`cal_attendance`) นำเข้าจาก PDF รายงานข้อมูลเวลาปฏิบัติราชการ แสดงในแผนการปฏิบัติงาน |
| `20261129_budget.sql` | ระบบงบประมาณ: รายการงบประมาณ (`bud_items`) และรับเข้า/เบิกจ่าย (`bud_txns`) — หลังรันกำหนดสิทธิ์ผู้ดูรายงานงบ / ผู้จัดทำงบประมาณ / ผู้ดูแลระบบงบประมาณ ที่ผู้ใช้งานและสิทธิ์ |
| `20261130_budget_plan.sql` | ระบบงบประมาณ: แผนงาน (`bud_plans`) → งานและโครงการ (`bud_works`) และรายละเอียดของรายการ (`bud_txns.detail`, `work_id`) — ใช้กับทะเบียนคุมเงินประจำงวดส่วนจังหวัด · หลังรันเพิ่มแผนงาน/งานและโครงการที่เมนูแผนงานและหมวด |
| `20261201_budget_txn_plan.sql` | ระบบงบประมาณ: รายการรับเข้า/เบิกจ่ายเลือกแผนงานได้โดยตรง (`bud_txns.plan_id`) งานและโครงการไม่บังคับ — เติมแผนงานของรายการเดิมให้อัตโนมัติ |
| `20261202_budget_item_parts.sql` | ระบบงบประมาณ: แยกหมวดเป็น งบรายจ่าย · รายการ · ค่าใช้จ่าย (`bud_items.budget_name`, `expense_name`, `activity_name`) — แยกจากชื่อหมวดเดิมให้อัตโนมัติ เช่น "งบดำเนินงาน (ค่าตอบแทนใช้สอยฯ) ค่าน้ำมันเชื้อเพลิง" · ทะเบียนคุมเงิน/รายงานยังรวมเป็นหมวดเหมือนเดิม |
| `20261203_budget_item_drop_name.sql` | ระบบงบประมาณ: ลบ `bud_items.name` (ชื่อหมวดประกอบจาก งบรายจ่าย (รายการ) ค่าใช้จ่าย) — **ต้องรัน 20261202 ก่อน** |
| `20261205_cal_drop_ical_tokens.sql` | ปฏิทิน: ลบตาราง `cal_ical_tokens` (ลิงก์สมัครรับที่ยกเลิกแล้ว — ส่งออก "งานของฉัน" เป็นไฟล์ .ics อย่างเดียว) · รันได้แม้ไม่เคยรัน 20261204 |
| `20261206_budget_utility_activity.sql` | ระบบงบประมาณ: หมวด งบดำเนินงาน (ค่าสาธารณูปโภค) ที่ไม่ระบุค่าใช้จ่าย → ค่าไฟฟ้า ค่าไปรษณีย์ |
| `20261209_core_shares.sql` | แชร์ข้อความ (`core_shares`, `core_share_users`, `core_share_files`) — เมนูบัญชีผู้ใช้ → แชร์ข้อความ · ไฟล์แนบเก็บที่ `uploads/shares/` (ให้เว็บเซิร์ฟเวอร์เขียนได้) |
| `20261210_cal_abbr_dir3.sql` | ปฏิทิน: ตัวย่อ ผู้อำนวยการกลุ่มขับเคลื่อนงานด้านดิจิทัล เปลี่ยนจาก ผอ.กข เป็น ผอ.กด (แก้ตำแหน่งที่เลือกแสดงไว้ในกิจกรรมเดิม) |
| `20261211_cal_rota_chief.sql` | ปฏิทิน: เวรกิจกรรม — เลือก "สถิติจังหวัดเข้าร่วมด้วย" ต่อกิจกรรม (`cal_rota_turns.chief_user_id`, `chief_name`, `chief_counted`) · ผู้รักษาการที่ถึงคิวข้าราชการพอดี = นับเป็นคิวแล้ว |
| `20261212_kpi.sql` | ระบบตัวชี้วัด (`kpi_indicators`, `kpi_indicator_users`, `kpi_levels`, `kpi_activities`, `kpi_activity_users`, `kpi_progress`, `kpi_files`) · ไฟล์หลักฐานเก็บที่ `uploads/kpi/` (ให้เว็บเซิร์ฟเวอร์เขียนได้) |
| `20261213_kpi_office.sql` | ระบบตัวชี้วัด: ระบุว่าเป็น "ตัวชี้วัดจากสำนักงาน" หรือไม่ (`kpi_indicators.is_office`) · เซิร์ฟเวอร์ที่ไม่มีสิทธิ์ ALTER TABLE ใช้ `database/noalter/20261213_kpi_office.sql` แทน (สำรองข้อมูล → สร้างตารางใหม่ → ใส่ข้อมูลคืน · รันครั้งเดียว) |
| `20261214_cal_rota_multi.sql` | ปฏิทิน: เวรกิจกรรม — เลือกเฉพาะข้าราชการได้หลายคน / ข้าราชการทุกคน โดยไม่เลือกกลุ่มเจ้าหน้าที่ (`cal_rota_turn_officials`) · CREATE TABLE อย่างเดียว (ไม่ต้องใช้สิทธิ์ ALTER) |
| `20261215_cal_guard_shifts.sql` | ปฏิทิน: นำเข้าเวรศาลากลางจากไฟล์ PDF คำสั่งจังหวัด (`cal_guard_shifts`) — ผู้ปฏิบัติหน้าที่เวร/ผู้ตรวจเวร · กลางวัน/กลางคืน · CREATE TABLE อย่างเดียว |
| `20261216_cal_plan_leave.sql` | ปฏิทิน: ลงแผนการลาในแผนการปฏิบัติงาน — ลากิจ (ลก) / ลาป่วย (ลป) / ลาพักผ่อน (ลพ) (`cal_plan_leave`) · CREATE TABLE อย่างเดียว |
| `20261217_cal_holidays.sql` | ปฏิทิน: วันหยุดราชการ/วันหยุดพิเศษนอกจากเสาร์-อาทิตย์ (`cal_holidays`) — เมนู "วันหยุด" (ผู้ดูแลปฏิทิน) · CREATE TABLE อย่างเดียว |
| `20261218_kpi_checkers.sql` | ระบบตัวชี้วัด: ขั้นตอนตรวจงาน ผู้ปฏิบัติส่งงาน → ผู้ตรวจงานตรวจ (ผ่าน/ส่งกลับแก้ไข) → ผู้ควบคุมตัวชี้วัดอนุมัติ (`kpi_indicator_checkers`, `kpi_activity_checkers`, `kpi_checks`) · CREATE TABLE อย่างเดียว |
| `20261219_kpi_approvers.sql` | ระบบตัวชี้วัด: ผู้อนุมัติข้อมูล — ผู้ปฏิบัติบันทึกครบถ้วน → ผู้ตรวจงานตรวจสอบ → **ผู้อนุมัติข้อมูล**อนุมัติ (บันทึกวันที่ทุกขั้น · แจ้งผู้ควบคุมตัวชี้วัดและสถิติจังหวัด/ผู้รักษาราชการแทน) (`kpi_indicator_approvers`, `kpi_activity_approvers`, `kpi_approvals`) · CREATE TABLE อย่างเดียว · รันหลัง 20261218 |
| `20261220_core_telegram.sql` | แจ้งเตือนผ่าน Telegram (`core_telegram_links`, `core_telegram_sent`) — ตั้งค่าที่ ผู้ดูแลระบบ → แจ้งเตือน Telegram · ผู้ใช้เชื่อมต่อที่หน้าบัญชีผู้ใช้ · ตั้ง Task Scheduler รัน `tools/telegram_cron.php` (ดู `docs/TELEGRAM.md`) · CREATE TABLE อย่างเดียว |
| `20261208_payslip_loan_gsb.sql` | สลิปเงินเดือน: รายการหักข้อ 7 เงินกู้ธนาคารออมสิน (`pay_slips.loan_gsb`) · นำเข้าไฟล์ได้จากคอลัมน์ "เงินกู้ธนาคารออมสิน" |
| `20261207_cal_rota.sql` | ปฏิทิน: การจัดเวรกิจกรรม (`cal_rota_members`, `cal_rota_turns`) — ลำดับข้าราชการ 6 คน + กลุ่มกิจกรรม 3 กลุ่ม (ใส่รายชื่อเริ่มต้นให้เมื่อยังว่าง) |

> ระบบเบิกวัสดุเดิมยังเปิดใช้อยู่? ก่อนเปิดใช้ระบบใหม่ให้ "ดึงข้อมูลรอบสุดท้าย" ตามหัวข้อด้านบน (`--resync-inventory`)

```bash
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261028_core_workgroup_inv_equipment.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261029_inv_loans_attachment.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261030_inv_equipment_assigned_user.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261031_payslip_init.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261101_payslip_signers.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261102_calendar_userprefs.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261103_payslip_comments.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261104_calendar_duty.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261105_core_user_photo.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261106_calendar_visibility.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261107_core_user_nickname.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261108_core_user_sort_order.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261109_core_notebook.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261110_core_messages.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261111_core_messages_richtext.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261112_core_links.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261113_calendar_plan.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261114_calendar_guard_name.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261115_core_projects.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261116_core_user_positions.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261117_calendar_show_as.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261118_ea.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261119_ea_project_import.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261120_ea_assign.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261121_ea_code15.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261122_ea_local_org.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261123_ea_vacant.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261124_project_period.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261125_ea_project_units.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261126_ea_claims.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261127_ea_claim_project_other.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261128_cal_attendance.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261129_budget.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261130_budget_plan.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261201_budget_txn_plan.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261202_budget_item_parts.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261203_budget_item_drop_name.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261205_cal_drop_ical_tokens.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261206_budget_utility_activity.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261207_cal_rota.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261208_payslip_loan_gsb.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261209_core_shares.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261210_cal_abbr_dir3.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261211_cal_rota_chief.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261212_kpi.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261213_kpi_office.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261214_cal_rota_multi.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261215_cal_guard_shifts.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261216_cal_plan_leave.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261217_cal_holidays.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261218_kpi_checkers.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261219_kpi_approvers.sql
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261220_core_telegram.sql
```

หลังอัปเดต:
1. ผู้ดูแลระบบกลาง → ผู้ใช้งานและสิทธิ์ → กำหนด **กลุ่มงาน** ให้ผู้ใช้แต่ละคน
2. วัสดุและครุภัณฑ์ → ครุภัณฑ์ → **นำเข้า CSV** (ไฟล์รายงานครุภัณฑ์คอมพิวเตอร์ที่บันทึกเป็น CSV)
3. ให้เว็บเซิร์ฟเวอร์เขียนโฟลเดอร์ `uploads/inventory/loans/` ได้ (ไฟล์ใบยืม — มี `.htaccess` ปิดการเปิดตรงจาก URL;
   ถ้าใช้ Nginx ให้ตั้ง `location /nsokhkaen/uploads/inventory/loans/ { deny all; }`)

## ย้ายระบบสลิปเงินเดือน (Google Apps Script + Google Sheet)

1. ผู้ดูแลระบบกลาง → ผู้ใช้งานและสิทธิ์: ให้สิทธิ์ระบบสลิปเงินเดือน
   - สถิติจังหวัด (ผู้อนุมัติเดิม กลุ่ม 9) → **ผู้อนุมัติ** · ผู้ที่ดูแล Google Sheet → **ผู้จัดการสลิป**
   - ผู้ดูแลระบบ (ตั้งค่าสลิป/ลายมือชื่อ และนำเข้าพร้อมสถานะอนุมัติเดิม) → **ผู้ดูแลระบบสลิป**
   - ผู้ดูแลระบบกลางไม่ได้สิทธิ์อัตโนมัติ (ข้อมูลส่วนบุคคล)
2. เปิด Google Sheet → ไฟล์ → ดาวน์โหลด → Microsoft Excel (.xlsx)
3. ผู้ดูแลระบบสลิปเข้า สลิปเงินเดือน → นำเข้าข้อมูล → เลือกไฟล์ → ติ๊ก **"ใช้สถานะจากคอลัมน์ อนุมัติ"** (สลิปเดิมที่อนุมัติแล้วจะไม่ต้องอนุมัติซ้ำ) → ยืนยัน
4. สลิปเงินเดือน → รายชื่อพนักงาน: ตรวจว่าทุกเลขที่ผูกกับบัญชีผู้ใช้แล้ว (ระบบผูกให้อัตโนมัติเมื่อชื่อ-นามสกุลตรงกัน)
   — พนักงานที่ยังไม่มีบัญชี ให้ผู้ดูแลระบบกลางสร้างบัญชีก่อน แล้วกลับมาเลือกผูก
5. ตั้งค่าสลิป: ผู้ลงนาม "ตั้งแต่เริ่มต้น" + รูปลายมือชื่อ (PNG พื้นโปร่งใส)
   — เมื่อเปลี่ยนผู้ลงนาม ให้ "เพิ่มผู้ลงนาม" พร้อมเดือนที่เริ่มใช้ สลิปเดือนก่อนหน้ายังแสดงผู้ลงนามเดิม
6. แจ้งพนักงานให้เข้าใช้ด้วยบัญชีของระบบบริหารจัดการ — **รหัสผ่านเดิมของระบบสลิป (ชีต UserData) ไม่ได้ย้ายมา**
7. เดือนถัดไป: ผู้จัดการสลิปนำเข้าไฟล์ของเดือนนั้น (หรือเพิ่มรายใบ) → ผู้อนุมัติกดอนุมัติ → พนักงานเห็นสลิปและได้รับแจ้งเตือน

## ปัญหาที่พบบ่อย

| อาการ | สาเหตุ / วิธีแก้ |
|---|---|
| `--check` ขาดคอลัมน์ `requisitions.approved_at` | รัน migration ของระบบเดิมให้ครบก่อน (`009_add_requisition_approval.sql`) |
| `ฐานข้อมูลปลายทางมีข้อมูล…อยู่แล้ว` | เคยรัน seed.sql หรือย้ายไปแล้ว — ลบฐานข้อมูล `nsokhkaen` แล้วรัน schema.sql ใหม่ |
| `ไม่พบฐานข้อมูล …` | ชื่อฐานข้อมูลไม่ตรง หรือผู้ใช้ใน config.local.php ไม่มีสิทธิ์ SELECT ฐานข้อมูลเดิม |
| รูปวัสดุไม่ขึ้น | ยังไม่ได้คัดลอก `uploads/materials` → `uploads/inventory/materials` |
| สแกน QR แล้วเปิด localhost | ตั้ง APP_URL ที่ผู้ดูแลระบบกลาง → ตั้งค่าระบบ ให้เป็น IP/โดเมนที่มือถือเข้าถึงได้ |
| สติ๊กเกอร์เดิม 404 | ยังไม่ได้ทำขั้นที่ 6 หรือ `NEW_APP_URL` ใน redirect-config.php ไม่ถูกต้อง |
| ภาษาไทยเพี้ยนหลังนำเข้า SQL | นำเข้าด้วย `mysql --default-character-set=utf8mb4` (ไฟล์ SQL มี `SET NAMES utf8mb4` แล้ว) |

## URL ไม่มี .php (ตั้งแต่ 10 พ.ย. 2569)

ลิงก์ในระบบไม่มี `.php` แล้ว เช่น `/nsokhkaen/modules/calendar/plan?m=2026-11` — `.htaccess` (ราก) แปลงให้ด้วย **mod_rewrite**
- XAMPP เปิดไว้แล้วตามค่าเริ่มต้น: `httpd.conf` มี `LoadModule rewrite_module modules/mod_rewrite.so` (ไม่มี `#` นำหน้า)
  และโฟลเดอร์ htdocs เป็น `AllowOverride All` — ถ้าปิดอยู่ ลิงก์จะขึ้น 404 ให้เปิดแล้วรีสตาร์ต Apache
- ลิงก์เดิม / bookmark / QR Code ที่มี `.php` ยังใช้ได้ (GET ถูกพาไป URL ใหม่แบบ 301 · ฟอร์ม POST ไม่ถูก redirect)
- ทดสอบ: เปิด `http://<เซิร์ฟเวอร์>/nsokhkaen/login` ต้องขึ้นหน้าเข้าสู่ระบบ
