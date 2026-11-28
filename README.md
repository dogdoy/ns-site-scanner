# NS Site Scanner

ปลั๊กอิน WordPress สำหรับสแกนไฟล์ในเว็บ หาโค้ดแปลกปลอม มัลแวร์ และไฟล์ที่ถูกแก้ไข เมนูอยู่ที่ **Tools → NS Site Scanner**

รองรับ **PHP 5.6+** และ **WordPress 4.1+** (ทดสอบกับ PHP 5.6 + WP 4.1, 4.9 และ PHP 8.3 + WP 7.1)

## ตรวจอะไรบ้าง

| การตรวจ | รายละเอียด |
|---|---|
| WordPress core | เทียบ MD5 ของทุกไฟล์ใน `wp-admin`, `wp-includes` และไฟล์ที่ root กับ checksum จาก api.wordpress.org และแจ้งไฟล์แปลกที่ไม่ใช่ของ WordPress ในโฟลเดอร์ core |
| ปลั๊กอินจาก wordpress.org | เทียบกับ `downloads.wordpress.org/plugin-checksums/{slug}/{version}.json` และแจ้งไฟล์ PHP ที่ไม่มีในต้นฉบับ |
| Pattern โค้ดอันตราย | `eval(base64_decode(`, backdoor ที่รันค่าจาก `$_POST`/`$_GET`, web shell, โค้ดถูกซ่อน (base64 ยาว, `\x` escapes, `chr()` chain), include ไฟล์รูป ฯลฯ |
| ไฟล์ผิดที่ | ไฟล์ PHP ใน `uploads`, ไฟล์ PHP ที่ซ่อน, ไฟล์ `.ico` ที่มีโค้ด |
| ไฟล์ตั้งค่า | `.htaccess` / `.user.ini` ที่มี `auto_prepend_file`, ตั้งให้รูปรันเป็น PHP, redirect SEO spam |

ไฟล์ที่ checksum ตรงกับต้นฉบับจะถือว่าสะอาดและไม่ตรวจ pattern ซ้ำ ผล false positive จึงน้อยลงมาก

ปลั๊กอินเสียเงินหรือปลั๊กอินที่อัปเดตจากที่อื่น (มี `Update URI` เช่น Bricks หรือปลั๊กอินจาก GitHub) ไม่มี checksum ให้เทียบ จึงตรวจด้วย pattern อย่างเดียว

## การทำงาน

สแกนเป็นช่วงสั้น ๆ ผ่าน AJAX (ช่วงละไม่เกิน ~8 วินาที) จึงไม่ชน PHP timeout บน shared host ถ้าปิดหน้าไประหว่างสแกน เปิดกลับมาจะสแกนต่อเอง

## กักไฟล์

ไฟล์ที่กักจะถูกย้ายไปที่ `wp-content/ns-site-scanner-quarantine/` และเปลี่ยนชื่อเป็น `.quarantined` จึงรันไม่ได้ กด **คืนไฟล์** หรือ **ลบถาวร** ได้ภายหลัง ส่วน `wp-config.php` จะไม่ถูกกัก

## แก้ Wordfence ที่ชี้ไปเว็บอื่นให้อัตโนมัติ

เว็บที่ copy หรือย้ายมา มักมี `.user.ini` / `.htaccess` ที่ `auto_prepend_file` ยังชี้ไปที่ `wordfence-waf.php` ของเว็บต้นทาง หรือ path เก่าที่ไม่มีแล้ว รายการแบบนี้จะมีปุ่ม **แก้ให้อัตโนมัติ** ซึ่งจะ:

- แก้เฉพาะบรรทัด `auto_prepend_file` ใน block `Wordfence WAF` ที่ Wordfence เขียนไว้ ส่วนอื่นของไฟล์ไม่แตะ
- ชี้ไปที่ `wordfence-waf.php` ของเว็บนี้ และถ้าไฟล์เดิม include ไฟล์ของ host (เช่น `/var/www/html/...`) จะเขียน `wordfence-waf.php` ใหม่ตาม template ของ Wordfence โดยยัง include ไฟล์นั้นต่อ
- สำรองไฟล์ก่อนแก้ไว้ที่ `wp-content/ns-site-scanner-quarantine/backups/` และกด **ย้อนกลับ** ได้

จะไม่แก้ให้ ถ้า: ไม่มีปลั๊กอิน Wordfence, ไม่มี block ของ Wordfence, ไฟล์ปลายทางหรือ `wordfence-waf.php` ของเว็บนี้ไม่ตรงกับ template ของ Wordfence, หรือไฟล์ตั้งค่าไม่ได้อยู่ที่ root ของเว็บ

หลังแก้ PHP อาจใช้เวลาประมาณ 5 นาที (`user_ini.cache_ttl`) กว่าจะอ่านค่าใหม่

## โค้ดที่ไม่ได้ใช้งาน

ไฟล์ของปลั๊กอินที่ปิดไว้ยังเปิดผ่าน URL ได้ ถ้ามีช่องโหว่ก็ยังถูกโจมตีได้ หน้าสแกนจึงแสดง:

- **โฟลเดอร์ปลั๊กอินที่ปิดไว้** ใน wp-content (เช่น `plugins_disabled`) — ตรวจจากว่ามีปลั๊กอินอยู่ข้างในจริง ไม่ใช่จากชื่อโฟลเดอร์ ปุ่มลบจะสำรองทั้งโฟลเดอร์เป็น zip ไว้ใน `wp-content/ns-site-scanner-quarantine/backups/` ก่อน
- **ปลั๊กอินที่ติดตั้งแต่ไม่ได้เปิดใช้** — ปุ่มลบใช้ `delete_plugins()` ของ WordPress (เหมือนกดลบในหน้า Plugins)

ผลสแกนที่อยู่ในโค้ดเหล่านี้จะมีป้าย "ไม่ได้ใช้งาน"

## ปลั๊กอินนี้จะถูก scanner ตัวอื่นแจ้งไหม

pattern ที่ใช้ตรวจเก็บอยู่ใน `includes/signatures.json` (ไฟล์ข้อมูล ไม่ใช่โค้ด) ไฟล์ PHP ของปลั๊กอินจึงไม่มีชื่อ web shell หรือ pattern มัลแวร์อยู่ในรูป string ทดสอบกับ php-malware-finder แล้ว ไฟล์ PHP ไม่ถูกแจ้งเรื่องโค้ดอันตราย (ที่ขึ้น NonPrintableChars มาจากข้อความภาษาไทย) ทดสอบกับ Wordfence ตรง ๆ ไม่ได้เพราะ signature ของ Wordfence ต้องดาวน์โหลดจาก server ของเขา ถ้า Wordfence แจ้งไฟล์ของปลั๊กอินนี้ ให้ตรวจว่าเป็นไฟล์จาก release จริง แล้วกด ignore ใน Wordfence ได้

## ข้อจำกัด

- ถ้าเว็บโดนเจาะไปแล้ว มัลแวร์อาจแก้ตัวปลั๊กอินนี้ได้ ผลสแกนจึงช่วยหาได้ แต่ไม่ใช่การรับรองว่าเว็บสะอาด 100%
- ปลั๊กอินนี้ไม่ตรวจโฟลเดอร์ของตัวเอง (เพราะ pattern ในโค้ดจะ match ตัวเอง)
- ยังไม่สแกนฐานข้อมูล (แผน v2)

## ย้ายจาก Site Scanner 1.0.x

ตั้งแต่ 1.1.0 ปลั๊กอินเปลี่ยนชื่อเป็น **NS Site Scanner** และใช้โฟลเดอร์ `ns-site-scanner` เว็บที่ติดตั้งเวอร์ชัน 1.0.x (โฟลเดอร์ `site-scanner`) จะอัปเดตผ่านหน้า Plugins ไม่ได้ ให้ Deactivate → Delete ตัวเก่า แล้วติดตั้ง `ns-site-scanner-x.y.z.zip` ใหม่ ผลสแกนเดิมจะหายไป ส่วนไฟล์ที่เคยกักไว้ยังอยู่ใน `wp-content/site-scanner-quarantine/`

## อัปเดต

ปลั๊กอินอัปเดตผ่านหน้า Plugins ของ WordPress เหมือนปลั๊กอินทั่วไป (update now / เปิด auto-updates ได้) โดยดึงจาก GitHub Releases ของ repo นี้ และกด **ตรวจสอบอัปเดต** ใต้ชื่อปลั๊กอินเพื่อเช็กทันทีได้

วิธีออกเวอร์ชันใหม่:

1. แก้ `Version:` ในหัวไฟล์ `ns-site-scanner.php` และ `NS_SITE_SCANNER_VERSION` ให้ตรงกัน (และ `Stable tag` ใน readme.txt)
2. push ขึ้น `main` แล้ว GitHub Actions จะสร้าง release `v<version>` พร้อม `ns-site-scanner-<version>.zip` ให้เอง

ก่อนสร้าง release, workflow จะตรวจด้วย PHPCompatibility ว่าโค้ดยังรันบน PHP 5.6 ได้ ถ้าใช้ syntax ใหม่กว่า (เช่น `??`, type hints, arrow functions) release จะไม่ถูกสร้าง เพราะ WordPress เก่ากว่า 5.2 ไม่เช็ก `Requires PHP` ก่อนอัปเดต และเว็บอาจพังทันที
