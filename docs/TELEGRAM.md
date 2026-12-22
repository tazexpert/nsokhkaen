# แจ้งเตือนผ่าน Telegram

ส่งการแจ้งเตือนของระบบ (ค่าเริ่มต้น: **ระบบปฏิทินการปฏิบัติงาน**) ไปยัง Telegram ของเจ้าหน้าที่แต่ละคน
ใช้รายการเดียวกับกระดิ่งแจ้งเตือนในระบบ เช่น

- ได้รับมอบหมายกิจกรรม
- เตือนกิจกรรมวันนี้ (ส่งตั้งแต่ 06:00 น.) และกิจกรรมพรุ่งนี้
- ขาดราชการ / ลงเวลาไม่ครบ
- (ผู้ดูแลปฏิทิน) มีผู้แก้ไข/นำเข้าแผนการปฏิบัติงาน

หลักการทำงาน:

- เซิร์ฟเวอร์ **ไม่ต้องเปิดรับการเชื่อมต่อจากอินเทอร์เน็ต** (ไม่ใช้ webhook)
- ขอแค่ให้เครื่องเซิร์ฟเวอร์ออกไปที่ `https://api.telegram.org` ได้
- Task Scheduler ของ Windows รัน `tools/telegram_cron.php` ทุก 1–5 นาที เพื่อทำ 2 อย่าง:
  1. รับข้อความที่ส่งถึง bot (รหัสเชื่อมต่อบัญชี, `/stop`)
  2. ส่งการแจ้งเตือนใหม่

แต่ละเรื่องส่งครั้งเดียว ระบบจำไว้ในตาราง `core_telegram_sent` จึงไม่ส่งซ้ำ

---

## 1. ฝั่ง Telegram: สร้าง bot (ทำครั้งเดียว)

1. เปิด Telegram แล้วค้นหา **@BotFather** (มีเครื่องหมายถูกสีฟ้า) → กด Start
2. พิมพ์ `/newbot`
3. ตั้งชื่อที่แสดง เช่น `แจ้งเตือน สสจ.ขอนแก่น`
4. ตั้ง username ที่ต้องลงท้ายด้วย `bot` และห้ามซ้ำกับคนอื่น เช่น `nso_khonkaen_bot`
5. BotFather จะตอบกลับเป็น **token** หน้าตาประมาณ `123456789:AAH...` ให้คัดลอกเก็บไว้
   **ห้ามเผยแพร่ token** เพราะใครได้ไปจะส่งข้อความในนาม bot ได้
6. (ไม่บังคับ) ตกแต่ง bot ต่อด้วยคำสั่งใน BotFather:
   - `/setuserpic` ใส่โลโก้สำนักงาน
   - `/setdescription` ใส่คำอธิบาย เช่น "ส่งการแจ้งเตือนปฏิทินการปฏิบัติงาน — เชื่อมต่อได้ที่หน้าบัญชีผู้ใช้ในระบบ"
   - `/setcommands` แล้ววาง 2 บรรทัดนี้:
     ```
     start - เชื่อมต่อบัญชี
     stop - ยกเลิกการแจ้งเตือน
     ```

ถ้า token หลุด: ใน BotFather พิมพ์ `/revoke` → เลือก bot → ได้ token ใหม่ → นำไปใส่ในระบบแทนของเดิม

---

## 2. ฝั่งระบบ (ผู้ดูแลระบบกลาง)

### 2.1 อัปเดตโค้ดและสร้างตาราง

```bash
mysql -u root -p --default-character-set=utf8mb4 nsokhkaen < database/migrations/20261220_core_telegram.sql
```

- migration นี้ใช้ CREATE TABLE อย่างเดียว ไม่ต้องใช้สิทธิ์ ALTER และรันซ้ำได้
- ถ้าใช้ phpMyAdmin: เลือกฐานข้อมูล `nsokhkaen` → แท็บ Import → เลือกไฟล์ `20261220_core_telegram.sql`

### 2.2 ตั้ง URL ของระบบ

ไปที่เมนู **ผู้ดูแลระบบ → ตั้งค่าระบบ → URL ของระบบ** แล้วใส่ที่อยู่ที่มือถือเปิดได้จริง เช่น `http://192.168.1.50/nsokhkaen/`
ลิงก์ "เปิดในระบบ" ในข้อความ Telegram ใช้ค่านี้ ถ้าเป็น `localhost` จะกดจากมือถือไม่ได้

- ระบบอยู่ในเครือข่ายภายใน: ลิงก์จะเปิดได้เฉพาะตอนมือถือต่อ Wi-Fi ของสำนักงาน แต่ข้อความแจ้งเตือนจะได้รับทุกที่
- ระบบมีชื่อโดเมนหรือ IP สาธารณะ: ใส่ค่านั้นแทน

### 2.3 ใส่ token

ไปที่เมนู **ผู้ดูแลระบบ → แจ้งเตือน Telegram** แล้วตั้งค่าดังนี้:

1. วาง token ในช่อง **Bot token**
2. ติ๊ก "เปิดส่งการแจ้งเตือนทาง Telegram"
3. เลือก **ระบบที่ส่งการแจ้งเตือน** (ค่าเริ่มต้นคือปฏิทิน ระบบอื่นเลือกเพิ่มได้ เช่น ระบบตัวชี้วัด)
4. **ช่วงเวลาเงียบ** ค่าเริ่มต้นคือ 21:00–07:00 ระบบจะไม่ส่งในช่วงนี้ แล้วส่งต่อเมื่อพ้นช่วง ถ้าเว้นว่างทั้งคู่จะส่งได้ตลอด
5. กด **บันทึก** ระบบจะตรวจ token กับ Telegram ก่อน ถ้าผ่านจะแสดงชื่อ `@username` ของ bot

อีกทางเลือกหนึ่ง: ถ้าไม่ต้องการเก็บ token ในฐานข้อมูล ให้ใส่ในไฟล์ `config.local.php` (ไฟล์นี้ไม่ถูกเก็บใน git):

```php
define('TELEGRAM_BOT_TOKEN', '123456789:AAH...');
```

### 2.4 ตั้ง Windows Task Scheduler (ให้ส่งอัตโนมัติ)

หน้า **ผู้ดูแลระบบ → แจ้งเตือน Telegram** (การ์ด "การทำงานอัตโนมัติ") แสดงคำสั่งที่ใส่ path จริงของเครื่องนั้นให้แล้ว คัดลอกไปใช้ได้เลย

**ขั้นที่ 1: หา path ของ php.exe**

เปิด Command Prompt แล้วพิมพ์:

```bat
where php
```

- IIS: `php.exe` อยู่โฟลเดอร์เดียวกับ `php-cgi.exe` ที่ตั้งไว้ใน IIS Manager → Handler Mappings → PHP เช่น `C:\Program Files\PHP\v8.5\php.exe`
- XAMPP: `C:\xampp\php\php.exe`

**ขั้นที่ 2: ทดสอบด้วยมือก่อน** (แก้ path ให้ตรงกับเครื่อง)

```bat
"C:\Program Files\PHP\v8.5\php.exe" "C:\inetpub\wwwroot\nsokhkaen\tools\telegram_cron.php"
```

- ถ้าทำงานได้จะแสดงประมาณ `2026-12-22 08:00:00 สำเร็จ · เชื่อมต่อใหม่ 0 บัญชี · ส่ง 2 ข้อความ`
- ถ้าใส่ `--now` ต่อท้าย จะส่งแม้อยู่ในช่วงเวลาเงียบ
- ถ้าขึ้น `ผิดพลาด: …` ให้แก้ตามตาราง 2.5 ก่อน

**ขั้นที่ 3 (วิธีเร็ว): สร้าง task ด้วยคำสั่งเดียว**

เปิด **Command Prompt แบบ Run as administrator** แล้วรันคำสั่งนี้ (แก้ path 2 จุด):

```bat
schtasks /Create /TN "nsokhkaen Telegram" /SC MINUTE /MO 1 /RU SYSTEM /RL HIGHEST /F /TR "\"C:\Program Files\PHP\v8.5\php.exe\" \"C:\inetpub\wwwroot\nsokhkaen\tools\telegram_cron.php\""
```

- task จะรันทุก 1 นาทีด้วยบัญชี SYSTEM ไม่ต้องใส่รหัสผ่าน และทำงานแม้ไม่มีใครล็อกอินเครื่อง
- ถ้าต้องการทุก 5 นาที ให้เปลี่ยน `/MO 1` เป็น `/MO 5`
- `/F` ให้สร้างทับ task เดิมชื่อเดียวกัน

ทดสอบให้รันทันที แล้วดูผลล่าสุด:

```bat
schtasks /Run /TN "nsokhkaen Telegram"
```

```bat
schtasks /Query /TN "nsokhkaen Telegram" /V /FO LIST
```

- `Last Result: 0` แปลว่าสำเร็จ
- `1` แปลว่ามีข้อผิดพลาด ดูข้อความได้ที่ช่อง "ผลล่าสุด" ในหน้าแจ้งเตือน Telegram

ลบ task:

```bat
schtasks /Delete /TN "nsokhkaen Telegram" /F
```

**ขั้นที่ 3 (อีกวิธี): ตั้งเองในหน้าจอ Task Scheduler**

1. เปิด **Task Scheduler** → **Create Task…** (ไม่ใช้ Create Basic Task เพราะตั้งรันซ้ำทุกไม่กี่นาทีไม่ได้)
2. แท็บ **General**:
   - Name: `nsokhkaen Telegram`
   - กด **Change User or Group…** → พิมพ์ `SYSTEM` → OK
   - ติ๊ก **Run with highest privileges**
3. แท็บ **Triggers** → New…:
   - *On a schedule* → *Daily* → เวลาเริ่ม 00:00
   - ติ๊ก **Repeat task every: 1 minute** (พิมพ์ "1 minute" เองได้) → for a duration of: **Indefinitely**
   - ติ๊ก Enabled
4. แท็บ **Actions** → New… → *Start a program*:
   - Program/script: path ของ php.exe เช่น `C:\Program Files\PHP\v8.5\php.exe`
   - Add arguments: `"C:\inetpub\wwwroot\nsokhkaen\tools\telegram_cron.php"` (มีเครื่องหมายคำพูด)
   - Start in: `C:\inetpub\wwwroot\nsokhkaen` (ไม่มีเครื่องหมายคำพูด)
5. แท็บ **Conditions**: เอาติ๊ก "Start the task only if the computer is on AC power" ออก
6. แท็บ **Settings**:
   - If the task is already running: **Do not start a new instance**
   - Stop the task if it runs longer than: **1 hour**
7. กด OK

**ขั้นที่ 4: ตรวจว่าทำงาน**

ไปที่หน้า **แจ้งเตือน Telegram** ช่อง **ทำงานล่าสุด** ควรเปลี่ยนทุก 1 นาที ถ้าเกิน 15 นาทีแล้วยังไม่เปลี่ยน หน้าเว็บจะขึ้นป้ายเตือน ให้ตรวจดังนี้:

- Task Scheduler → เลือก task → แท็บ **History** (ถ้าปิดอยู่ ให้กด "Enable All Tasks History" ที่แถบขวา)
- path ของ php.exe และไฟล์ถูกต้อง และมีเครื่องหมายคำพูดครอบ path ที่มีช่องว่าง
- ลองรันคำสั่งในขั้นที่ 2 ด้วยมือ

### 2.5 ปัญหาที่พบบ่อย (IIS / XAMPP)

| อาการ (ช่อง "ผลล่าสุด") | วิธีแก้ |
|---|---|
| `SSL certificate problem: unable to get local issuer certificate` | PHP 8.2 ขึ้นไปบน Windows: ระบบใช้ใบรับรองของ Windows ให้อัตโนมัติ ถ้ายังขึ้นอยู่ให้ดาวน์โหลด `https://curl.se/ca/cacert.pem` ไปไว้ เช่น `C:\php\extras\ssl\cacert.pem` แล้วเพิ่มใน `config.local.php`: `define('TELEGRAM_CAINFO', 'C:\php\extras\ssl\cacert.pem');` |
| `self-signed certificate in certificate chain` | ไฟร์วอลล์ของเครือข่ายสำนักงานตรวจ HTTPS (SSL inspection) แก้ได้ 2 ทาง: (1) ขอฝ่าย IT ยกเว้น `api.telegram.org` จากการตรวจ HTTPS หรือ (2) ไปที่หน้า **แจ้งเตือน Telegram** → การ์ด "ใบรับรอง HTTPS ของเครือข่าย" → **ตรวจใบรับรอง** → ดูว่าใบราก (self-signed) เป็นชื่อไฟร์วอลล์/หน่วยงานของท่าน → **เชื่อถือใบรับรองนี้** (บันทึกที่ `storage/telegram_ca.pem` ให้สิทธิ์เขียนโฟลเดอร์ `storage` แก่ IIS_IUSRS) |
| `error adding trust anchors from file: …` | path ใน `TELEGRAM_CAINFO` ไม่มีไฟล์อยู่จริง (เช่น ใช้ path ของ XAMPP บนเครื่อง IIS) ให้แก้ path หรือลบบรรทัดนั้นออก |
| `Could not resolve host` / `Connection timed out` | เซิร์ฟเวอร์ออกอินเทอร์เน็ตไม่ได้ หรือไฟร์วอลล์บล็อก `api.telegram.org` (พอร์ต 443) ถ้าต้องผ่าน proxy ให้ใส่ `define('TELEGRAM_PROXY', 'http://proxy:8080');` |
| `Call to undefined function curl_init` | ระบบใช้ทางสำรองให้อัตโนมัติ แต่แนะนำให้เปิด `extension=curl` ใน `php.ini` |
| `Conflict: can't use getUpdates method while webhook is active` | กดบันทึก token ใหม่อีกครั้ง ระบบจะลบ webhook ให้ |
| `Unauthorized` | token ผิดหรือถูก /revoke แล้ว ให้ใส่ token ใหม่ |
| ทำงานล่าสุดไม่เปลี่ยน | ตรวจ Task Scheduler (History / Last Run Result) และ path ของ `php.exe` |

---

## 3. ฝั่งเจ้าหน้าที่: เชื่อมต่อ Telegram ของตนเอง

1. เข้าสู่ระบบ → เมนูรูปโปรไฟล์ → **บัญชีของฉัน** → การ์ด **แจ้งเตือนผ่าน Telegram**
2. กด **เชื่อมต่อ Telegram** → ระบบแสดงปุ่ม "เปิด Telegram" และ QR Code
   - ใช้มือถือ: กดปุ่มได้เลย
   - ใช้คอมพิวเตอร์: สแกน QR ด้วยมือถือ
3. ใน Telegram กด **Start / เริ่ม** → bot ตอบว่า "เชื่อมต่อบัญชี … เรียบร้อยแล้ว"
4. กลับมากด **ตรวจสอบการเชื่อมต่อ** (หรือรอ Task Scheduler รอบถัดไป) → สถานะเป็น "เชื่อมต่อแล้ว"
5. กด **ส่งข้อความทดสอบ** เพื่อลองดูว่าได้รับข้อความ

ข้อควรรู้:

- รหัสเชื่อมต่อใช้ได้ 30 นาทีและใช้ได้ครั้งเดียว **ห้ามส่งลิงก์ให้ผู้อื่น** เพราะผู้ที่กดจะได้รับการแจ้งเตือนของบัญชีนี้
- เมื่อเชื่อมต่อแล้ว ระบบจะไม่ส่งเรื่องเก่าย้อนหลัง จะส่งเฉพาะเรื่องใหม่นับจากนี้
- ยกเลิกได้ 2 ทาง: กด "ยกเลิกการเชื่อมต่อ" ในหน้าบัญชี หรือพิมพ์ `/stop` ในแชตกับ bot
- ถ้าผู้ใช้บล็อก bot ระบบจะยกเลิกการเชื่อมต่อให้อัตโนมัติ
- ผู้ดูแลระบบดูรายชื่อผู้ที่เชื่อมต่อแล้ว และยกเลิกให้ได้ ที่หน้า "แจ้งเตือน Telegram"

---

## ส่วนเทคนิค

| ส่วน | ไฟล์ / ตาราง |
|---|---|
| โค้ดหลัก | `core/telegram.php` |
| หน้าตั้งค่า | `admin/telegram.php` |
| การ์ดเชื่อมต่อของผู้ใช้ | `account.php` |
| สคริปต์ที่ Task Scheduler รัน | `tools/telegram_cron.php` |
| ตาราง | `core_telegram_links`, `core_telegram_sent` |
| ค่าตั้งค่า (`core_settings`) | `telegram_*` |

- เนื้อหาการแจ้งเตือนมาจาก `modules/<ระบบ>/notifications.php` เดิม ระบบใหม่ที่มีไฟล์นี้จะเลือกส่งทาง Telegram ได้ทันที
- ส่งเฉพาะเรื่องที่เกิดไม่เกิน 48 ชั่วโมง และไม่เกิน 10 ข้อความต่อคนต่อรอบ (ที่เหลือส่งรอบถัดไป)
- ลบประวัติการส่งที่เก่ากว่า 90 วันอัตโนมัติ
- บันทึกการใช้งานมี: `telegram_settings`, `telegram_link`, `telegram_unlink`
