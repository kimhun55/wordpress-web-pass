# Web Pass 1.0.0

WordPress 6.0+ / PHP 7.4+ (syntax checked on PHP 8.4.12).
Single-site activation; multisite network activation is not supported. No external dependencies.

## ภาพตัวอย่าง (Screenshots)

### หน้าเข้าสู่เว็บไซต์ (Gate — หน้าใช้งานจริง)
![Web Pass Gate Login](docs/screenshots/gate.png)

### ตัวอย่างหน้าหลังบ้าน (Design Preview จาก `preview.html` — ข้อมูลจำลอง)
| Dashboard (ภาพรวม) | จัดการรหัสผ่าน |
| --- | --- |
| ![Dashboard](docs/screenshots/admin-overview.png) | ![Passwords](docs/screenshots/admin-passwords.png) |

| Access Logs (ประวัติการเข้าถึง) | ตั้งค่า |
| --- | --- |
| ![Access Logs](docs/screenshots/admin-logs.png) | ![Settings](docs/screenshots/admin-settings.png) |

## ติดตั้งและเปิดใช้งาน (Staging ก่อน)

1. สำรอง WordPress files/database และตั้ง staging ให้ใช้ HTTPS
2. Upload ZIP ที่ Plugins > Add New > Upload Plugin > Activate
3. เปิดเมนู Web Pass > จัดการรหัสผ่าน เพิ่มรหัสแรก (4–72 ไบต์ แนะนำรหัสสุ่ม)
4. ตรวจการป้องกันระดับ server ตามด้านล่างและล้าง cache ทุกชั้น
5. Web Pass > ตั้งค่า: เปิดระบบป้องกัน, อายุ Login 24 ชั่วโมง, เก็บ Log 90 วัน, ติ๊กยืนยันการตรวจสอบ, บันทึก
6. ทดสอบ Incognito และบัญชี Admin รวมถึง endpoint/API ก่อนใช้กับ production

**Activate อย่างเดียวจะยังไม่เปิดการป้องกัน** เพื่อกันผู้ดูแลล็อกตัวเองออกจากเว็บไซต์
หากรหัสทั้งหมดหมดอายุ ผู้ดูแลยังเข้าที่ /wp-admin/ และปิด Plugin ได้ตามปกติ
ถ้าเข้าหลังบ้านไม่ได้ ให้ปิด Plugin ผ่าน WP-CLI หรือเปลี่ยนชื่อโฟลเดอร์ Plugin ทาง server.
เมื่อ Deactivate จะปิด protection และเพิกถอน sessions แต่รักษา password hashes และ logs ไว้.
เมื่อลบ Plugin จะยังเก็บตาราง/option ไว้เพื่อป้องกันการสูญหายของข้อมูล.

## Features / Policy

- หน้า HTML frontend, posts, pages, archive, search, feed, embed ก่อนยืนยันรหัสถูกป้องกันทั้ง GET/POST; admin สามารถ bypass โดย WordPress capability manage_options
- **ปรับแต่งหน้า Login (`Web Pass > ปรับแต่งหน้า Login`)**: รองรับธีมสำเร็จรูป 4 แบบ (`Classic Green`, `Dark Tech`, `Minimal Blue`, `Warm Amber`), ปรับสี/ข้อความ/ความโค้ง/การจัดวาง พร้อม Live Preview และแสดง **โลโก้เว็บไซต์** อัตโนมัติ (ดึงจาก Site Logo / Site Icon หรือเลือกจาก Media Library) ผ่าน endpoint ภายใน `?kwp_logo=1` ที่จำกัดเฉพาะไฟล์โลโก้ที่ตั้งค่าไว้
- รหัสผ่านหลายชุด (สูงสุด 30), ชื่อกำกับ, หมดอายุ, edit/enable/disable/delete. เปลี่ยนหรือปิดรหัสเพิกถอน session
- Cookies: HTTPS only, __Host- prefix, HttpOnly, SameSite=Lax; random 256-bit token; database เก็บ SHA-256 ของ token เท่านั้น; server expiry 24 ชั่วโมง
- Login challenge CSRF (random host-only cookie + form token), logout token ผูกกับ session, admin nonce/capability, SQL prepared queries
- Rate limit fixed 15-minute UTC window: 8 attempts per REMOTE_ADDR; 150 globally สำหรับ attempts ที่ผ่าน IP limiter. ไม่เชื่อ X-Forwarded-For โดยอัตโนมัติ; shared proxy อาจต้องตั้งค่า real IP ให้ถูกต้อง
- REST API: ต้องใช้บัญชี WordPress ที่มี edit_posts/manage_options (เช่น Application Password ผ่าน HTTPS). Web Pass ไม่ใช่ WordPress user และไม่ให้สิทธิ์ API. ไม่ข้าม auth จาก User-Agent
- XML-RPC ปิดเมื่อเปิด protection; core sitemap ปิด; login WordPress/admin/cron ยังใช้ได้
- Anonymous AJAX/admin-post/comment endpoints ปิด; ผู้มี session ใช้ public handlers ที่ Plugin อื่นอนุญาตได้ตามปกติ
- Kimhun55 PWA ที่มีอยู่: อนุญาตเฉพาะ manifest, service worker และ offline fallback ที่เป็นข้อมูลสาธารณะ ไม่อนุญาต content page ก่อนผ่านรหัส
- Dashboard: view count, unique viewing sessions (ไม่ใช่ unique persons), active passwords, failed login, chart 7 days, top posts
- Access Logs: login_success, login_failed, logout, view (post เท่านั้น; ไม่รวม WordPress Admin bypass, HEAD, detected prefetch, embed, preview, post-password protected pages ก่อนผ่านรหัส); reload เพิ่มยอด; view คือการร้องขอ render ไม่ใช่ยืนยันการอ่านจริง
- ตัวกรองชื่อบทความ/รหัส, event, key ID, วันที่ตาม timezone WP; CSV timestamps เป็น UTC; CSV formula injection neutralization
- 90-day retention คำนวณจาก UTC และลบโดย WP-Cron daily; ตั้ง system cron ให้เรียก wp-cron.php หาก DISABLE_WP_CRON; การลบอาจช้าตาม cron
- ไม่เก็บรหัสจริง, token จริง, full IP, full User-Agent, query string; เก็บเฉพาะ Browser/OS แบบคร่าว ๆ และ label/key/session IDs. IP HMAC ใช้เฉพาะใน rate-limit table ชั่วคราว; ไม่ใช่ IP raw ใน log

## ขอบเขตที่ต้องตั้งระดับ Hosting (สำคัญมาก)

WordPress Plugin ไม่สามารถรับประกัน private content ที่ถูกส่งจาก Nginx/Apache/CDN ก่อน PHP ได้
**อย่าเปิด production ก่อนตรวจสอบส่วนนี้**. ต้องป้องกันไฟล์สื่อและสำเนา cache ที่อยู่ก่อน WordPress ด้วย.

### 1. HTTPS
ใช้ HTTPS ทั้งเว็บและ redirect HTTP ไป HTTPS ที่ reverse proxy/server. WordPress ต้องตรวจ is_ssl() ได้ถูกต้อง.
กรณี TLS termination ตั้ง trusted proxy/config ที่ server และ WordPress ให้ถูกต้อง ไม่เชื่อ header จาก client โดยตรง.

### 2. Cache / CDN / PWA
ปิด full-page cache ของ WordPress, advanced-cache.php, Nginx FastCGI cache, Varnish, LiteSpeed และ CDN สำหรับ host นี้
(หรือบังคับทุก protected request เข้า PHP โดยไม่มี cache). Purge cached HTML, feeds, API และ media ทุกชั้น.
Plugin ตั้ง DONOTCACHEPAGE และ Cache-Control: private, no-store แต่ไม่สามารถหยุด cache hit ก่อน PHP.
สำหรับ service workers อื่น ๆ ต้องไม่ cache protected content; ล้าง caches เก่าและตรวจ client ที่เคย offline.
PWA ของ kimhun55 ที่ตรวจใน repository ใช้ network-first navigation และ cache เฉพาะ offline fallback; ตรวจ version บน server จริงด้วย.
ข้อมูลที่ผู้ใช้เคยดาวน์โหลดหรือ cache ไว้ก่อนเปิดระบบ ไม่สามารถย้อนกลับไปลบจากเครื่องผู้ใช้ได้.

### 3. Direct uploads (ตัวอย่าง WordPress ติดตั้งที่ document root, uploads มาตรฐาน)
ให้ server rewrite URL รูป/ไฟล์ทุกชนิดใน /wp-content/uploads/ เข้า index.php?kwp_media=1
โดยคง original REQUEST_URI ไว้. Plugin ตรวจ authorization, path containment และ file extension allowlist ก่อนส่งไฟล์.
ห้ามมี static fallback อื่นที่ bypass location, private bucket/CDN origin ไม่ต้อง publicly readable.
ไฟล์ที่อยู่นอก uploads, backup, exports, custom static routes, thumbnails จาก CDN และ object storage ต้องตรวจแยก.

**Nginx** — ตัวอย่างเพิ่มใน server block ก่อน regex locations อื่น (ปรับตาม config จริง/aaPanel):
```nginx
location ^~ /wp-content/uploads/ {
    rewrite ^ /index.php?kwp_media=1 last;
}
```
ตรวจว่า PHP location ส่ง fastcgi_param REQUEST_URI $request_uri และ index.php ผ่าน PHP-FPM จริง.
หากมี alias/static location อื่น ให้เอาออกหรือแก้เพื่อบังคับ access control.
**Apache** — ตัวอย่างใน .htaccess root ก่อน canonical WordPress rules:
```apache
RewriteEngine On
RewriteRule ^wp-content/uploads/ index.php?kwp_media=1 [L]
```
ต้องป้องกัน direct access ที่ layer อื่นด้วยหากใช้ Nginx reverse proxy หน้า Apache.
ทดสอบด้วย staging และ config syntax check (nginx -t หรือ apachectl -t) ก่อน reload.
ตัวอย่างนี้ไม่ได้ถูกติดตั้งบน server อัตโนมัติ; สำหรับ WordPress subdir หรือ uploads custom ให้ปรับ prefix/entry point.

Media proxy รองรับ jpg/jpeg/png/gif/webp/avif, pdf, mp4/webm/mp3/m4a/wav, zip/docx/xlsx/pptx.
ไฟล์อื่น (รวม SVG/HTML/PHP) จะถูกปฏิเสธ; PDF/Office/ZIP ดาวน์โหลดเป็น attachment.
รองรับ GET/HEAD, ยังไม่มี Range streaming; video seeking หรือไฟล์ขนาดใหญ่อาจไม่เหมาะกับ PHP streaming.
ถ้าต้องการ private media แบบ production-scale แนะนำ authenticated internal redirect (X-Accel-Redirect / X-Sendfile) ตั้งโดย hosting admin.

### 4. Alternate routes / SEO
ทดสอบ GraphQL, custom endpoints, plugin/theme direct PHP files, oEmbed, sitemap ของ SEO plugin, feeds และ static exports.
Custom endpoint ที่ execute ก่อน plugin hooks ต้องป้องกันที่ server หรือปิด; อย่า allowlist ด้วย User-Agent.
Search engine ไม่สามารถ index protected content ได้หลังเปิด; ข้อมูลที่ index ก่อนหน้าอาจยังแสดงจาก cache ด้านนอก.

## Database

ใช้ prefix ตาม site จริง (ตัวอย่าง wp_):
- wp_web_pass_keys — label, password_hash, revision, enabled, expire, timestamps
- wp_web_pass_sessions — key/version, token_hash, expiry
- wp_web_pass_logs — event, key label snapshot, session ID, post ID/title, coarse device, created_at UTC
- wp_web_pass_limits — HMAC bucket, attempts, expiry (ไม่มี IP จริง)

## Acceptance tests (Staging)
- [ ] Activate ไม่ล็อกเว็บ; สร้างรหัสอย่างน้อยสองชุด; duplicate/expired ถูกปฏิเสธ
- [ ] Anonymous home/post/search/archive/feed/embed/sitemap ไม่เผย title/body; browser bot User-Agent ไม่ bypass
- [ ] Wrong password, CSRF invalid, rate limiting; valid password redirect URL เดิม, cookie flags ถูกต้อง
- [ ] Logout แล้ว cookie เดิมใช้ซ้ำไม่ได้, disable/change/delete key แล้ว session เดิมใช้ไม่ได้; expire server-side
- [ ] WP admin bypass และ WP admin login/rollback; protected users ไม่ได้สิทธิ์ WP account
- [ ] /wp-json/wp/v2/posts และ ?rest_route=/wp/v2/posts anonymous ถูกปฏิเสธ; WP Application Password editor/admin ใช้งานได้
- [ ] XML-RPC, anonymous AJAX และ custom routes ไม่เปิดเผยเนื้อหา; PWA manifest/worker offline asset ไม่เปิดเผยเนื้อหา
- [ ] Badge/log หลัง login สำเร็จ/ผิด, view/logout ตรงข้อมูลจริง, filter/date/pagination/CSV; ไม่มี plaintext/real IP/token
- [ ] test cleanup: old log 91 days ถูกลบ, recent 89 days คงอยู่, expired session ถูกลบ
- [ ] Static media URL anonymous ได้ 401/403; logged in ได้ 200; traversal/unknown extension ถูกปฏิเสธ
- [ ] Cache hit: user A เข้าบทความแล้ว anonymous B ยังเข้าไม่ได้; logout และ browser Back ไม่แสดงสำเนาที่ cache โดย server
- [ ] Mobile/PWA installed app ทดสอบ online/offline; clear old caches; compatibility Blocksy/SEO/cache plugins
- [ ] ทดสอบ traffic และจำลอง DB failure บน staging, ตรวจ WP_DEBUG_LOG, restore backup/rollback

## Local validation
`php tests/unit.php` — 32 standalone checks (stubs ไม่ใช่ WordPress/DB integration).
`find . -name '*.php' -exec php -l {} \;` — PHP syntax.
Full integration ยังไม่ได้รัน: ไม่มี WordPress staging ใน workspace และ Docker socket ไม่อนุญาตการเข้าถึง.
