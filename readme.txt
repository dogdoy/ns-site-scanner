=== NS Site Scanner ===
Contributors: dogdoy
Tags: security, malware, scanner, integrity
Requires at least: 4.1
Tested up to: 6.9
Requires PHP: 5.6
Stable tag: 1.4.2
License: GPLv2 or later

สแกนไฟล์ WordPress หาโค้ดแปลกปลอม มัลแวร์ และไฟล์ที่ถูกแก้ไข

== Description ==

* เทียบไฟล์ WordPress core กับ checksum จาก wordpress.org
* เทียบไฟล์ปลั๊กอินที่มาจาก wordpress.org กับ checksum ต้นฉบับ
* ตรวจ pattern โค้ดอันตราย (eval/base64, backdoor, web shell, โค้ดที่ถูกซ่อน)
* หาไฟล์ PHP ใน uploads, ไฟล์ .ico ที่ซ่อนโค้ด, .htaccess / .user.ini ที่น่าสงสัย
* กักไฟล์ (quarantine) คืนไฟล์ หรือลบถาวร และตั้งไฟล์ที่ไม่ต้องการให้แจ้งได้

เมนูอยู่ที่ Tools → NS Site Scanner

== Changelog ==

= 1.4.2 =
* รู้จักไฟล์ PHP ที่มีแต่ข้อมูล (เช่น ฟอนต์ของ TCPDF และ cache ฟอนต์ของ dompdf / WooCommerce PDF Invoices) — ไม่แจ้งว่าเป็น PHP ใน uploads และไม่ตรวจ base64/บรรทัดยาวในไฟล์เหล่านี้ เพราะไม่มีโค้ดที่รันได้
* บรรทัดยาวที่เป็นรูปฝังแบบ data:image;base64 ไม่ถูกแจ้งแล้ว

= 1.4.1 =
* .htaccess: ตรวจจาก handler จริงที่สั่งให้รันเป็น PHP — ไม่แจ้ง "code execution protection" ของ Wordfence (AddHandler cgi-script + Options -ExecCGI) และ RemoveHandler ซึ่งเป็นการปิด PHP

= 1.4.0 =
* สแกนอัตโนมัติทุกวันหรือทุกสัปดาห์ตามเวลาที่ตั้ง และส่งอีเมลสรุปแบบย่อเมื่อพบรายการใหม่ (เลือกระดับที่จะแจ้ง หรือให้ส่งสรุปทุกครั้งได้)
* ปุ่มส่งอีเมลทดสอบ

= 1.3.2 =
* กล่องยืนยันแบบใหม่: มีหัวข้อ ไอคอน ปุ่มลบสีแดง และ style ฝังมากับ JS จึงแสดงถูกแม้ CSS ถูก cache ไว้

= 1.3.1 =
* ปุ่มที่ต้องยืนยันใช้กล่องยืนยันในหน้าแทน confirm() ของ browser (ซึ่งอาจถูกบล็อกทำให้ปุ่มดูเหมือนไม่ทำงาน)
* ไฟล์ JS/CSS เปลี่ยน URL ทุกครั้งที่ไฟล์เปลี่ยน — cache จะไม่ค้างเวอร์ชันเก่า
* ย้าย pattern ตรวจมัลแวร์ไปไว้ใน includes/signatures.json เพื่อไม่ให้ scanner ตัวอื่นเข้าใจผิดว่าปลั๊กอินนี้เป็นมัลแวร์

= 1.3.0 =
* ส่วน "โค้ดที่ไม่ได้ใช้งาน": โฟลเดอร์ปลั๊กอินที่ปิดไว้ (เช่น plugins_disabled) ลบได้พร้อมสำรองเป็น zip และปลั๊กอินที่ไม่ได้เปิดใช้ลบได้แบบเดียวกับหน้า Plugins
* ผลสแกนในโค้ดที่ไม่ได้ใช้งานมีป้าย "ไม่ได้ใช้งาน"

= 1.2.2 =
* ถอดรหัสหลายชั้นที่ไม่มีการรันโค้ดในไฟล์ ลดเป็นระดับต่ำ
* ไม่แจ้งบรรทัดยาวที่เป็นข้อมูล JSON, ไฟล์ .phpstorm.meta.php และ index.php เปล่าที่ปลั๊กอินสร้างเอง

= 1.2.1 =
* ไม่แจ้ง index.php เปล่า/"Silence is golden" และ cache ของ Twig (เช่น WPML) ใน uploads — ยังตรวจเนื้อหาด้วย pattern เหมือนเดิม
* include ไฟล์ .css/.svg ไม่ถูกแจ้งแล้ว (ปลั๊กอินใช้ฝัง CSS/ไอคอน), .txt เป็นระดับต่ำ

= 1.2.0 =
* ปุ่ม "แก้ให้อัตโนมัติ" สำหรับ Wordfence ที่ auto_prepend_file ยังชี้ไปเว็บอื่นหรือ path เก่า — สำรองไฟล์ก่อนแก้ และย้อนกลับได้

= 1.1.4 =
* รู้จัก wordfence-waf.php ที่ Wordfence ต่อท้ายไฟล์ auto_prepend เดิมของ host และไฟล์ firewall ของเว็บอื่นบน server เดียวกัน — แจ้งเป็นระดับต่ำพร้อมคำอธิบายแทนระดับสูง

= 1.1.3 =
* auto_prepend_file ที่ไม่ผ่านการตรวจ จะบอกเหตุผล (เช่น ไฟล์ปลายทางไม่ตรง template ของ Wordfence)
* ทำงานได้บน host ที่ปิด realpath() หรือ realpath ใช้ไม่ได้เพราะ open_basedir (รู้จัก Wordfence และกักไฟล์ได้)

= 1.1.2 =
* auto_prepend_file ที่ชี้ไปไฟล์ที่ไม่มีอยู่ (เช่น ค่าค้างของ Wordfence หลังย้ายเว็บ) แจ้งเป็นระดับกลางพร้อมวิธีแก้ และบอกว่า PHP กำลังใช้ค่านั้นอยู่หรือไม่

= 1.1.1 =
* ใช้ชื่อ repo ใหม่ dogdoy/ns-site-scanner

= 1.1.0 =
* เปลี่ยนชื่อเป็น NS Site Scanner (โฟลเดอร์ ns-site-scanner) — เว็บที่ติดตั้ง Site Scanner 1.0.x ต้องลบตัวเก่าแล้วติดตั้งใหม่ 1 ครั้ง

= 1.0.3 =
* กด "ตรวจสอบอัปเดต" แล้วแสดงผล: มีเวอร์ชันใหม่ / ล่าสุดแล้ว / เชื่อมต่อ GitHub ไม่ได้ พร้อมสาเหตุ

= 1.0.2 =
* ไม่แจ้ง firewall ของ Wordfence / NinjaFirewall (auto_prepend_file) และไฟล์ข้อมูลที่ขึ้นต้นด้วย exit() เช่น wflogs

= 1.0.1 =
* รองรับ PHP 5.6+ และ WordPress 4.1+

= 1.0.0 =
* เวอร์ชันแรก
