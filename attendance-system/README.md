# University Attendance System (Backend)

نظام تسجيل الحضور والغياب للجامعة (إصدار الحاسوب المكتبي غير المتصل بالإنترنت).  
يعمل محلياً بالكامل على جهاز عضو هيئة التدريس (دكتور / معيد) باستخدام Laravel API وقاعدة بيانات SQLite مدمجة.

---

> [!IMPORTANT]
> **قاعدة بيئية صارمة (Strict Disk Policy)**:
> - مساحة القرص `C:` منخفضة ومخصصة لنظام التشغيل فقط.
> - **ممنوع تماماً أي كتابة أو حفظ كاش على قرص `C:`**.
> - يتم حفظ كافة ملفات المشروع وقواعد البيانات والملفات المؤقتة والـ Cache والـ Vendor على القرص `D:` حصراً (`d:\xampp\htdocs\attendance-system`).

---

## متطلبات التشغيل
- **نظام التشغيل**: Windows 10 / 11
- **الخادم المحلي**: XAMPP مع PHP 8.2+ (تفعيل إضافات `pdo_sqlite`, `sqlite3`, `mbstring`, `fileinfo`)
- **المنفذ المحلي الافتراضي**: `http://127.0.0.1:8000`

---

## خطوات التشغيل بالترتيب (Step-by-Step Run Instructions)

### 1. الانتقال لمجلد المشروع
افتح موجه الأوامر (CMD أو PowerShell) وانتقل لمجلد المشروع:
```powershell
Set-Location D:\xampp\htdocs\attendance-system
```

### 2. تثبيت الحزم (Composer Install)
مع توجيه الكاش إلى القرص `D:`:
```powershell
$env:COMPOSER_HOME = "D:\xampp\htdocs\attendance-system\.dev-cache\composer"
$env:COMPOSER_CACHE_DIR = "D:\xampp\htdocs\attendance-system\.dev-cache\composer\files"
composer install
```

### 3. إعداد ملف البيئة (.env)
تأكد من وجود ملف `.env` منسوخاً من `.env.example`:
```powershell
copy .env.example .env
php artisan key:generate
```

### 4. تهيئة قاعدة البيانات (Migrate)
إنشاء الجداول والـ Views في قاعدة بيانات SQLite المحلية:
```powershell
php artisan migrate --force
```

### 5. استخراج رمز أمان الجهاز (Device Token)
يقوم هذا الأمر بعرض التوكن السري (64 خانة) الخاص بتثبيت البرنامج على هذا الجهاز، والذي يستخدمه تطبيق الـ Desktop (Electron / React):
```powershell
php artisan app:device-token
```
*يتم تضمين هذا الرمز تلقائياً في ترويسة الطلبات*: `X-Device-Token: <token>`

### 6. تشغيل خادم الـ API (Serve)
تشغيل السيرفر المحلي للاستماع على الشبكة الداخلية للجهاز:
```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

---

## تشغيل الاختبارات الآلية (Running Tests)
لتشغيل حزمة الاختبارات الشاملة (31 اختباراً تغطي كافة بنود E8):
```powershell
$env:TEMP = "D:\xampp\htdocs\attendance-system\.dev-cache\tmp"
$env:TMP = "D:\xampp\htdocs\attendance-system\.dev-cache\tmp"
php artisan test
```

---

## التوثيق و Postman
- التوثيق الكامل لجميع نقاط الاتصال وردودها الحقيقية: [docs/API.md](docs/API.md)
- مجموعة Postman جاهزة للاستيراد: [postman/attendance_api_collection.json](postman/attendance_api_collection.json)
- متغيرات البيئة لـ Postman: [postman/attendance_api_environment.json](postman/attendance_api_environment.json)
