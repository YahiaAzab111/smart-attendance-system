<div align="center">

<img src="assets/banner.svg" alt="Smart Attendance System — نظام الحضور الجامعي الذكي" width="100%"/>

<br/>

[![Graduation Project](https://img.shields.io/badge/🎓_Graduation_Project-2026-0a2547?style=for-the-badge&labelColor=f5c542)](https://github.com/YahiaAzab111/smart-attendance-system)
[![Offline First](https://img.shields.io/badge/Offline-First-0f9d6e?style=for-the-badge&logo=wifioff&logoColor=white)](https://github.com/YahiaAzab111/smart-attendance-system)
[![Platform](https://img.shields.io/badge/Windows-Desktop_App-0078D6?style=for-the-badge&logo=windows&logoColor=white)](https://github.com/YahiaAzab111/smart-attendance-system)
[![Arabic UI](https://img.shields.io/badge/UI-العربية-f5c542?style=for-the-badge&labelColor=0a2547)](https://github.com/YahiaAzab111/smart-attendance-system)

[![React](https://img.shields.io/badge/React_19-20232A?style=flat-square&logo=react&logoColor=61DAFB)](https://react.dev)
[![Vite](https://img.shields.io/badge/Vite-646CFF?style=flat-square&logo=vite&logoColor=white)](https://vite.dev)
[![Electron](https://img.shields.io/badge/Electron-47848F?style=flat-square&logo=electron&logoColor=white)](https://www.electronjs.org)
[![Laravel](https://img.shields.io/badge/Laravel_12-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![PHP](https://img.shields.io/badge/PHP_8.2+-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net)
[![SQLite](https://img.shields.io/badge/SQLite-003B57?style=flat-square&logo=sqlite&logoColor=white)](https://www.sqlite.org)
[![Bootstrap](https://img.shields.io/badge/Bootstrap_5-7952B3?style=flat-square&logo=bootstrap&logoColor=white)](https://getbootstrap.com)

### 🪪 كارنيه طالب بـ QR وباركود &nbsp;•&nbsp; 🔫 اسكان فوري في المحاضرة &nbsp;•&nbsp; 📈 تقارير غياب ذكية &nbsp;•&nbsp; 🔌 بيشتغل أوفلاين

**مشروع تخرج** — تطبيق سطح مكتب يأخذ حضور الطلاب في المحاضرات بمسح كارنيه الطالب،
مصمم ليستخدمه الدكتور أو المعيد على لابتوبه مباشرة، من غير إنترنت ومن غير سيرفر.

> **Graduation project** — an offline-first desktop app for university lecture attendance
> using student ID cards (QR / barcode scanning), with reports, absence analytics and Excel export.

</div>

---

## ⬇️ تنزيل حزمة التثبيت — Download

<div align="center">

### 🪟 Smart-Attendance-Setup.exe — نسخة ويندوز جاهزة للتثبيت

[![Download Installer](https://img.shields.io/badge/⬇️_Download_Smart--Attendance--Setup.exe-Google_Drive-0a2547?style=for-the-badge&labelColor=f5c542&logo=googledrive&logoColor=0a2547)](https://drive.google.com/file/d/1sBCetaW6WULB3qKOJNW1tCXWjM8bIkZJ/view?usp=drivesdk)

**[اضغط هنا لتنزيل ملف التثبيت من Google Drive](https://drive.google.com/file/d/1sBCetaW6WULB3qKOJNW1tCXWjM8bIkZJ/view?usp=drivesdk)**

</div>

| | |
|---|---|
| 📦 **الملف** | `Smart-Attendance-Setup.exe` |
| 🪟 **النظام** | Windows — مثبّت NSIS، اختصار على سطح المكتب وقائمة Start |
| 🔌 **الإنترنت** | مش مطلوب للتشغيل — PHP وقاعدة البيانات مضمّنين داخل البرنامج |
| 💾 **البيانات** | محلية على جهاز الدكتور فقط، ولا تُرسل لأي خادم |
| ⚠️ **ملحوظة** | المثبّت غير موقّع رقميًا، فويندوز قد يعرض SmartScreen: اختر **More info ← Run anyway** |

> ملف التثبيت مستضاف على Google Drive (الرابط أعلاه)، وليس داخل هذا المستودع.
> الكود المصدري الكامل موجود هنا في الريبو للاطّلاع والتطوير.
>
> The Windows installer is hosted on Google Drive (link above), not inside this repository.
> The full source code lives here for review and development.

---

## ✨ الفكرة — How it works

<div align="center">
<img src="assets/flow.svg" alt="Google Form → Excel Sheets → Student Cards → USB Scan → Reports" width="100%"/>
</div>

1. 📝 **الطالب يسجل** بياناته وصورته في Google Form.
2. 📊 **الدكتور يرفع** شيت الطلاب وشيت الجدول (Excel/CSV) من الإعدادات — الإنترنت مطلوب **مرة واحدة فقط** لتنزيل صور الطلاب، وبعدها النظام أوفلاين بالكامل.
3. 🪪 **الكارنيهات تتولد تلقائيًا** لكل الطلاب: وجه بباركود طويل، وظهر بـ QR، وتتصدر PDF بمقاس طباعة دقيق **88.9×50.8 مم** جاهز للمطبعة.
4. 🔫 **في المحاضرة** الدكتور يفتح الجلسة ويمسح الكارنيهات بقارئ USB، فيتسجل الحضور/التأخير فورًا مع صورة الطالب واسمه على الشاشة.
5. 📈 **التقارير**: نسب حضور، خريطة غياب، تنبيهات طلاب معرضين للخطر، وتصدير Excel.

---

## 🚀 المميزات — Features

| | الميزة | الوصف |
|---|---|---|
| 🔌 | **أوفلاين بالكامل** | لا سيرفر ولا حسابات — البيانات SQLite محلية على جهاز الدكتور |
| 🪪 | **كارنيهات تلقائية** | توليد جماعي بصورة الطالب، باركود أمامي + QR خلفي، PDF بمقاس الطباعة الدقيق |
| 🔫 | **اسكان فوري** | قارئ USB يسجل الحضور/التأخير في ثانية، مع كارت كبير بصورة الطالب |
| 📊 | **استيراد Excel/CSV** | شيت طلاب وشيت جدول، مع معاينة وتحقق قبل الحفظ وتنزيل صور الطلاب |
| 📅 | **جدول وجلسات** | جلسات تتولد من الجدول، إجازات، إلغاء/إعادة جلسات |
| 📈 | **تقارير ورسوم** | منحنى حضور أسبوعي، خريطة غياب، منحنى حضور الطالب |
| ⚠️ | **تنبيهات خطر** | طلاب تحت 75% حضور يظهروا تلقائيًا في الرئيسية |
| 📤 | **تصدير Excel** | كشف جلسة وتقرير مادة، عربي RTL منسّق وجاهز للطباعة |
| 💾 | **نسخ احتياطي** | نسخة احتياطية واستعادة من داخل البرنامج |
| 🌙 | **واجهة عربية حية** | دارك مود، ألوان مميزة، بحث سريع Ctrl+K، ساعة حية 12 ساعة ص/م |

---

## 🛠️ التقنيات — Tech Stack

<div align="center">

<img src="https://skillicons.dev/icons?i=react,vite,electron,laravel,php,sqlite,bootstrap,js,html,css" alt="React, Vite, Electron, Laravel, PHP, SQLite, Bootstrap" />

</div>

| الجزء | التقنية | الدور |
|---|---|---|
| 🎨 الواجهة | **React 19 + Vite + Bootstrap 5** | واجهة عربية ديناميكية، رسوم SVG، كارنيهات |
| 🖥️ سطح المكتب | **Electron** | تطبيق ويندوز، يشغّل الباك إند المضمّن محليًا |
| ⚙️ الباك إند | **Laravel 12** (API-only) | منطق الحضور، الاستيراد، التقارير، النسخ الاحتياطي |
| 🗄️ قاعدة البيانات | **SQLite** | ملف محلي واحد على جهاز الدكتور — سهل النسخ والحماية |
| 📗 ملفات Excel | **ExcelJS + OpenSpout** | استيراد وتصدير الشيتات |
| 🔳 الأكواد | **qrcode.react + Bacon QR** | QR وباركود الكارنيه |

---

## 🗂️ بنية المشروع — Project Structure

```text
smart-attendance-system/
├── assets/                    # 🎨 بانر وفلو الـREADME (SVG متحرك)
├── Smart-Attendance-System/   # 🎨 الواجهة — React 19 + Vite + Electron
│   ├── electron/              #    تشغيل سطح المكتب والباك إند المضمّن
│   └── src/                   #    الصفحات والمكونات والخدمات
└── attendance-system/         # ⚙️ الباك إند — Laravel 12 API + SQLite
    ├── app/                   #    Controllers + Services
    ├── database/              #    Migrations
    └── routes/                #    API routes
```

---

## 💻 التشغيل للتطوير — Development

### ⚙️ الباك إند

```bash
cd attendance-system
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```

### 🎨 الواجهة

```bash
cd Smart-Attendance-System
npm install
npm run dev
```

### 🪟 بناء مثبّت ويندوز

```bash
cd Smart-Attendance-System
npm run dist:win
# الناتج: release/Smart-Attendance-Setup.exe
```

---

## 👥 فريق المشروع — Team **Scanvengers** 🦸

<div align="center">

[![Team](https://img.shields.io/badge/🦸_Team-Scanvengers-0a2547?style=for-the-badge&labelColor=f5c542)](https://github.com/YahiaAzab111/smart-attendance-system)
[![Members](https://img.shields.io/badge/Members-7-0f9d6e?style=for-the-badge)](https://github.com/YahiaAzab111/smart-attendance-system)

**سبعة أبطال، مشروع تخرج واحد، وهدف واحد: حضور من غير ورق** 🪪🔫✅

</div>

| # | الاسم — Name | الدور — Role |
|---|---|---|
| 1 | Yahia Azab | Backend, Testing & AI |
| 2 | Nour Ghaly | Backend, Testing & AI |
| 3 | Mariam Amer | Database |
| 4 | Alaa Salah El-Din | Frontend |
| 5 | Samaa Ashraf | Data Analysis & AI |
| 6 | Nourhan Youssef | UI/UX |
| 7 | Rokaya Abdel Tawab | Frontend |

<div align="center">

**تحت إشراف د. رحاب السواح — Supervised by Dr. Rehab El-Sawah** 🎓

</div>

---

## 🔒 الخصوصية — Privacy

- ✅ البيانات كلها **محلية** على جهاز المستخدم (SQLite في مجلد بيانات التطبيق)، ولا تُرسل لأي خادم.
- ✅ هذا المستودع **لا يحتوي على أي بيانات حقيقية** للطلاب — لا أسماء، لا صور، لا أكواد جامعية، لا أسرار.
- ✅ واجهة البرنامج بالعربية، وأسماء ملفات البرنامج بالإنجليزية، وملفات التنزيل داخل البرنامج بأسماء عربية مفهومة.

---

<div align="center">

### 🎓 Smart Attendance System — Graduation Project

**Scan the card. Mark present. Done.** ✅

<sub>نظام الحضور الجامعي الذكي • Offline-first • QR student cards • Made as a graduation project</sub>

</div>
