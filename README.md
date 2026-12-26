# Smart Attendance System — نظام الحضور الجامعي الذكي

مشروع تخرج: تطبيق سطح مكتب (Desktop) يعمل **بدون إنترنت** لأخذ حضور الطلاب في المحاضرات باستخدام كارنيه الطالب (QR Code / Barcode)، مصمم ليستخدمه الدكتور أو المعيد على لابتوبه مباشرة.

> Graduation project: an offline-first desktop application for university lecture attendance using student ID cards (QR / barcode scanning).

## الفكرة

1. الطالب يسجل بياناته وصورته في Google Form.
2. الدكتور يرفع شيت الطلاب وشيت الجدول (Excel/CSV) من الإعدادات — الإنترنت مطلوب مرة واحدة فقط لتنزيل صور الطلاب، وبعدها النظام يعمل أوفلاين بالكامل.
3. كارنيهات الطلاب تتولد تلقائيًا (وجه بباركود طويل، وظهر بـ QR) وتتصدر PDF بمقاس الطباعة الدقيق 88.9×50.8 مم.
4. في المحاضرة، الدكتور يفتح الجلسة ويمسح الكارنيهات بقارئ USB، فيتسجل الحضور/التأخير فورًا.
5. تقارير الحضور والغياب، خريطة غياب، تنبيهات الطلاب المعرضين للخطر، وتصدير Excel.

## التقنيات

| الجزء | التقنية |
|---|---|
| الواجهة | React 19 + Vite |
| تطبيق سطح المكتب | Electron |
| الباك إند | Laravel 12 (API-only) |
| قاعدة البيانات | SQLite (محلية، على جهاز الدكتور) |

## بنية المشروع

```
Smart-Attendance-System/   # الواجهة (React + Electron)
attendance-system/         # الباك إند (Laravel API + SQLite)
```

## التشغيل للتطوير

### الباك إند

```bash
cd attendance-system
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```

### الواجهة

```bash
cd Smart-Attendance-System
npm install
npm run dev
```

### بناء نسخة ويندوز

```bash
cd Smart-Attendance-System
npm run dist:win
```

## ملاحظات

- البيانات كلها محلية على جهاز المستخدم (SQLite في مجلد بيانات التطبيق)، ولا تُرسل لأي خادم.
- هذا المستودع لا يحتوي على أي بيانات حقيقية للطلاب.
- واجهة البرنامج بالعربية، وأسماء ملفات البرنامج بالإنجليزية.
