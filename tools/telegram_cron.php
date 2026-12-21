<?php
/**
 * ส่งการแจ้งเตือนผ่าน Telegram (รันจาก command line / Task Scheduler เท่านั้น)
 *
 *   C:\xampp\php\php.exe C:\xampp\htdocs\nsokhkaen\tools\telegram_cron.php
 *   php tools/telegram_cron.php            อ่านข้อความเข้า bot + ส่งการแจ้งเตือนใหม่
 *   php tools/telegram_cron.php --now      ส่งแม้อยู่ในช่วงเวลาเงียบ
 *
 * ตั้ง Task Scheduler ให้รันทุก 1–5 นาที (วิธีตั้งค่า: docs/TELEGRAM.md)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('command line only');
}
require __DIR__ . '/../core/bootstrap.php';

$opts = getopt('', ['now']);
$msg = tg_run(isset($opts['now']));
echo date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL;
exit(str_starts_with($msg, 'ผิดพลาด') ? 1 : 0);
