# University Attendance System — API Documentation

This API powers the desktop offline University Attendance System for a single instructor/teaching assistant.
All endpoints run on `http://127.0.0.1:8000/api` and require the `X-Device-Token` header, except `GET /health`.

All user-facing messages and validation errors are returned in natural **Egyptian Arabic**.
All examples below are captured directly from real test runs (`storage/api-examples/`).

---

## 1. كيف تتصل بالـ API (Connection Guide)
التطبيق يعمل أوفلاين بالكامل على السيرفر المحلي `http://127.0.0.1:8000`.
- **المصادقة المحلية**: بدلاً من كلمات المرور أو شاشات تسجيل الدخول، تتم حماية الـ API بتوكن جهاز مكوّن من 64 خانة سداسية عشرية (`device token`).
- **كيف يحصل الفرونت (Electron / React) عليه؟**:
  1. تقوم طبقة الإلكترون (Node.js main process) بقراءة الملف السري المحلي:
     `storage/app/device_token`
  2. في بيئة التطوير، يمكن معرفة التوكن عبر سطر الأوامر:
     ```bash
     php artisan app:device-token
     ```
  3. يرسل تطبيق الفرونت التوكن إجبارياً في الهيدر مع كل الطلبات:
     ```http
     X-Device-Token: <64-hex-token>
     Accept: application/json
     ```
- **الطلب المستثنى الوحيد**: `GET /api/health` متاح بدون توكن لفحص جاهزية السيرفر.

### شكل خطأ التوكن غير الصالح (HTTP 401)
```json
{
  "message": "التوكن مش صح.",
  "code": "DEVICE_TOKEN_INVALID"
}
```

---

## 2. ترتيب الاستخدام للبرنامج (Workflow Order)
يسير استخدام البرنامج بالترتيب المنطقي التالي:
1. **التهيئة لمرة واحدة (Setup)**: `POST /api/setup` لتسجيل اسم ورتبة صاحب الجهاز (دكتور / معيد).
2. **الفصل الدراسي (Academic Term)**: `POST /api/terms` لإنشاء أول فصل دراسي وتفعيله كترم حالي.
3. **استيراد الجدول الأسبوعي (Schedule Import)**: `POST /api/schedule/import` لاستيراد جدول المحاضرات الأسبوعي والقاعات والتخصصات المستهدفة (مع إمكانية التجربة بـ `dry_run=1`).
4. **استيراد كشف الطلاب (Students Import)**: `POST /api/students/import` لاستيراد الطلاب والتوزيع التلقائي في المقررات حسب الفرقة والتخصص.
5. **جدول اليوم (Today Sessions)**: `GET /api/today` لتوليد جلسات اليوم التلقائية والتأكد من عدم وجود إجازات.
6. **فتح الجلسة (Open Session)**: `POST /api/sessions/{id}/open` لبدء التسجيل وتجهيز سجلات الطلاب المؤهلين بحالة معلقة (`pending`).
7. **تسجيل الحضور بالماسح (Scan QR Code)**: `POST /api/sessions/{id}/scan` لإرسال الأكواد الجامعية المقروءة من الماسح (QR).
8. **إغلاق الجلسة (Close Session)**: `POST /api/sessions/{id}/close` لتحويل كل طالب لم يحضر إلى غائب (`absent`).
9. **سجل الجلسة والتعديل اليدوي (Records & Manual Patch)**: `GET /api/sessions/{id}/records` ومراجعة أو تعديل الحضور بعذر طبي عبر `PATCH /api/records/{id}` مع حفظ سجل رقابة (`AuditLog`).
10. **التقارير والنسخ الاحتياطي (Report & Backup)**: `GET /api/courses/{offering}/report` لنسب الحضور والغياب، و`GET /api/backup/export` لحفظ نسخة احتياطية من قاعدة البيانات.

---

## 3. الأشكال القياسية للاستجابات (Standard Response Structures)

### شكل تقرير استيراد ملفات الإكسيل (Import Report)
كل عمليات استيراد الإكسيل والـ CSV ترجع تقريراً موحداً بالعربي يوضح السطور الناجحة والتحذيرات والأخطاء برقم السطر:
```json
{
  "has_errors": false,
  "dry_run": false,
  "message": "تم استيراد الملف بنجاح.",
  "total_rows": 2,
  "new_students": 0,
  "updated_students": 2,
  "level_changes_count": 0,
  "warnings": [
    "السطر 2: هيتم إضافة مادة جديدة 'خوارزميات'.",
    "السطر 2: هيتم إضافة قاعة جديدة 'مدرج 2'."
  ],
  "errors": []
}
```

### شكل التصفح والصفحات (Pagination Structure)
القوائم الطويلة (الطلاب، الجلسات، سجل الحضور، سجل الرقابة) ترجع بالشكل القياسي:
```json
{
  "current_page": 1,
  "data": [ ... ],
  "first_page_url": "http://127.0.0.1:8000/api/students?page=1",
  "from": 1,
  "last_page": 1,
  "last_page_url": "http://127.0.0.1:8000/api/students?page=1",
  "next_page_url": null,
  "path": "http://127.0.0.1:8000/api/students",
  "per_page": 15,
  "prev_page_url": null,
  "to": 4,
  "total": 4
}
```

---

## 4. جدول أكواد الأعمال والأخطاء (Error Codes Reference)

| Code | Description | HTTP Status |
| --- | --- | --- |
| `DEVICE_TOKEN_INVALID` | التوكن غير صالح أو غير مرسل | 401 |
| `STUDENT_NOT_FOUND` | الكود الجامعي غير موجود بالنظام | 422 |
| `STUDENT_INACTIVE` | الطالب حالته غير نشطة (موقوف أو منسحب) | 422 |
| `SESSION_NOT_OPEN` | الجلسة غير مفتوحة للتسجيل حالياً | 422 |
| `NOT_ELIGIBLE` | الطالب غير مسجل في هذه المادة | 422 |
| `ALREADY_SCANNED` | الطالب تم تسجيل حضوره بالفعل في هذه الجلسة | 422 |
| `SESSION_ALREADY_OPEN` | الجلسة مفتوحة مسبقاً | 422 |
| `SESSION_ALREADY_CLOSED` | الجلسة مغلقة بالفعل ولا يمكن فتحها مجدداً | 422 |
| `TERM_NOT_CURRENT` | لا يمكن فتح جلسة لفصل دراسي غير نشط أو منتهي | 422 |
| `EXCUSE_REQUIRES_ABSENT` | لا يمكن إضافة عذر طبي إلا للغياب | 422 |
| `INVALID_BACKUP_FILE` | الملف المرفوع ليس قاعدة بيانات SQLite صالحة | 422 |
| `CORRUPT_BACKUP_FILE` | ملف النسخة الاحتياطية ناقص جداول أساسية | 422 |

---

## 5. Endpoints Reference

### Health & Setup

#### `GET /api/health`
Public health check. Requires no device token.
- **Request**: `GET /api/health`
- **Response (200)**:
```json
{
  "status": "ok"
}
```

#### `GET /api/setup/status`
Checks if the initial owner profile is created.
- **Request**: `GET /api/setup/status`
- **Response (200)**:
```json
{
  "is_setup": true
}
```

#### `POST /api/setup`
Creates the single system owner. Allowed only once.
- **Request**: `POST /api/setup`
```json
{
  "name": "أ.د. محمد مصطفى",
  "role": "doctor"
}
```
- **Response (201)**:
```json
{
  "message": "تم إنشاء حساب الدكتور بنجاح.",
  "user": {
    "name": "أ.د. محمد مصطفى",
    "role": "doctor",
    "id": "e4566ff7-06eb-44c1-8ce5-7973fb031971",
    "updated_at": "2026-11-20T17:53:38.000000Z",
    "created_at": "2026-11-20T17:53:38.000000Z"
  }
}
```

#### `GET /api/me`
Retrieves current instructor profile.
- **Request**: `GET /api/me`
- **Response (200)**:
```json
{
  "user": {
    "id": "e4566ff7-06eb-44c1-8ce5-7973fb031971",
    "name": "أ.د. محمد مصطفى",
    "role": "doctor",
    "created_at": "2026-11-20 17:40:33",
    "updated_at": "2026-11-20 17:40:33"
  }
}
```

---

### Academic Terms

#### `GET /api/terms`
Lists all academic terms.
- **Request**: `GET /api/terms`
- **Response (200)**:
```json
[
  {
    "id": "74bac88d-2adb-4746-8f79-e911be8879a4",
    "year": 2026,
    "term_name": "خريف 2026",
    "start_date": "2026-09-15",
    "end_date": "2027-01-31",
    "is_current": 1,
    "created_at": "2026-11-20T15:40:33.000000Z",
    "updated_at": "2026-11-20T15:40:33.000000Z"
  }
]
```

#### `POST /api/terms`
Creates a new academic term. The first term automatically becomes active (`is_current = 1`).
- **Request**: `POST /api/terms`
```json
{
  "year": 2026,
  "term_name": "ربيع 2026",
  "start_date": "2026-02-01",
  "end_date": "2026-06-30"
}
```
- **Response (201)**:
```json
{
  "id": "8935c156-f85a-4cb7-b507-68b31a39d892",
  "year": 2026,
  "term_name": "ربيع 2026",
  "start_date": "2026-02-01",
  "end_date": "2026-06-30",
  "is_current": 0,
  "updated_at": "2026-11-20T17:53:38.000000Z",
  "created_at": "2026-11-20T17:53:38.000000Z"
}
```

#### `POST /api/terms/{id}/make-current`
Switches the active academic term.
- **Request**: `POST /api/terms/74bac88d-2adb-4746-8f79-e911be8879a4/make-current`
- **Response (200)**:
```json
{
  "message": "تم تفعيل الفصل الدراسي بنجاح."
}
```

---

### Excel Templates & Imports

#### `GET /api/imports/templates/{type}`
Downloads an Excel template (`.xlsx`) with RTL layout and Arabic headers.
- Supported types: `schedule` | `students`

#### `POST /api/schedule/import` (Dry Run)
Simulates schedule import without writing to database.
- **Request**: `POST /api/schedule/import` (`dry_run=1`, multipart `file=schedule.xlsx`)
- **Response (200)**:
```json
{
  "has_errors": false,
  "dry_run": true,
  "message": "تم فحص الملف بنجاح بدون أخطاء، وجاهز للاستيراد الفعلي.",
  "slots_count": 1,
  "total_rows": 1,
  "warnings": [
    "السطر 2: هيتم إضافة مادة جديدة 'خوارزميات'.",
    "السطر 2: هيتم إضافة قاعة جديدة 'مدرج 2'."
  ],
  "errors": []
}
```

#### `POST /api/schedule/import` (Row Errors)
Validation rejection with exact line numbers.
- **Request**: `POST /api/schedule/import` (`file=schedule_bad.xlsx`)
- **Response (422)**:
```json
{
  "has_errors": true,
  "message": "الملف فيه أخطاء، اتأكد من تصليحها الأول.",
  "errors": [
    "السطر 2: اسم المادة أو كود المادة مطلوب."
  ],
  "warnings": [],
  "total_rows": 1
}
```

#### `POST /api/students/import`
Upserts students and automatically synchronizes course enrollments by year and specialization.
- **Request**: `POST /api/students/import` (`file=students.xlsx`)
- **Response (200)**:
```json
{
  "has_errors": false,
  "dry_run": false,
  "message": "تم استيراد الملف بنجاح.",
  "total_rows": 2,
  "new_students": 0,
  "updated_students": 2,
  "level_changes_count": 0,
  "warnings": [],
  "errors": []
}
```

---

### Daily Schedule & Holidays

#### `GET /api/today?date=YYYY-MM-DD`
Lazy generates scheduled sessions for date (default today).
- **Request**: `GET /api/today?date=2026-09-21`
- **Response (200)**:
```json
{
  "date": "2026-09-21",
  "weekday": "mon",
  "weekday_arabic": "الاثنين",
  "is_holiday": false,
  "sessions": []
}
```

#### `POST /api/holidays`
Creates an official holiday. Automatically cancels any scheduled session in date range.
- **Request**: `POST /api/holidays`
```json
{
  "from_date": "2026-10-06",
  "to_date": "2026-10-06",
  "reason": "إجازة أكتوبر"
}
```
- **Response (201)**:
```json
{
  "message": "تم تسجيل الإجازة وإلغاء أي جلسات مجدولة فيها بنجاح.",
  "holiday": {
    "from_date": "2026-10-06",
    "to_date": "2026-10-06",
    "reason": "إجازة أكتوبر",
    "id": "1e326b0e-d7ee-45f8-b7ae-24ec997f7fa2",
    "updated_at": "2026-11-20T17:53:38.000000Z",
    "created_at": "2026-11-20T17:53:38.000000Z"
  }
}
```

---

### Attendance Sessions & Scanning

#### `POST /api/sessions/{id}/open`
Opens session for attendance and populates pending records for all eligible students.
- **Request**: `POST /api/sessions/39639ad3-f647-474d-aaa6-563ced56496e/open`
```json
{
  "late_after_minutes": 15
}
```
- **Response (200)**:
```json
{
  "message": "تم فتح الجلسة وبدأ تسجيل الحضور بنجاح.",
  "session": {
    "id": "39639ad3-f647-474d-aaa6-563ced56496e",
    "schedule_id": "9b252e30-45d1-4ce7-9cd4-63388d7fbb9d",
    "date": "2026-09-20",
    "status": "open",
    "opened_at": "2026-11-20T15:53:38.000000Z",
    "closed_at": null,
    "late_after_minutes": 15,
    "created_at": "2026-11-20T15:40:33.000000Z",
    "updated_at": "2026-11-20T15:53:38.000000Z",
    "deleted_at": null
  }
}
```

#### `POST /api/sessions/{id}/scan` (Success)
Scans student university code via USB Scanner. Normalizes codes (Arabic-Indic digits, whitespace, lowercase).
- **Request**: `POST /api/sessions/39639ad3-f647-474d-aaa6-563ced56496e/scan`
```json
{
  "code": "20240001"
}
```
- **Response (200)**:
```json
{
  "student": {
    "id": "0a1ebdd2-ea29-4287-9c44-949df3d83ee4",
    "name": "أحمد محمود",
    "university_id": "20240001",
    "academic_level": 2,
    "specialization": "حاسبات"
  },
  "status": "present",
  "scanned_at": "2026-11-20 17:53:38",
  "counters": {
    "present": 1,
    "late": 0,
    "pending": 2,
    "absent": 1,
    "total": 4
  }
}
```

#### `POST /api/sessions/{id}/scan` (Rejections)

##### 1. Student Not Found (422)
```json
{
  "message": "الكود الجامعي ده مش موجود في السيستم.",
  "code": "STUDENT_NOT_FOUND"
}
```

##### 2. Student Inactive (422)
```json
{
  "message": "الطالب حالته غير نشطة.",
  "code": "STUDENT_INACTIVE"
}
```

##### 3. Not Eligible (422)
```json
{
  "message": "الطالب مش مسجّل في المادة دي.",
  "code": "NOT_ELIGIBLE"
}
```

##### 4. Already Scanned (422)
```json
{
  "message": "الطالب ده اتسجّل حضوره في الجلسة دي قبل كده.",
  "code": "ALREADY_SCANNED"
}
```

#### `POST /api/sessions/{id}/close`
Closes session and converts all remaining `pending` records to `absent`.
- **Request**: `POST /api/sessions/39639ad3-f647-474d-aaa6-563ced56496e/close`
- **Response (200)**:
```json
{
  "message": "تم إغلاق الجلسة وتحويل باقي الطلاب لغياب.",
  "session": {
    "id": "39639ad3-f647-474d-aaa6-563ced56496e",
    "schedule_id": "9b252e30-45d1-4ce7-9cd4-63388d7fbb9d",
    "date": "2026-09-20",
    "status": "closed",
    "opened_at": "2026-11-20T15:53:38.000000Z",
    "closed_at": "2026-11-20T15:53:38.000000Z",
    "late_after_minutes": 15
  }
}
```

#### `GET /api/sessions/{id}/records`
Returns paginated attendance roster of the session.
- **Request**: `GET /api/sessions/39639ad3-f647-474d-aaa6-563ced56496e/records`
- **Response (200)**:
```json
{
  "current_page": 1,
  "data": [
    {
      "id": "673f8a00-eb9d-4720-94cb-5b43fe7d06bb",
      "session_id": "39639ad3-f647-474d-aaa6-563ced56496e",
      "student_id": "0a1ebdd2-ea29-4287-9c44-949df3d83ee4",
      "status": "present",
      "scanned_at": "2026-11-20 17:53:38",
      "method": "qr",
      "excuse_note": null,
      "student": {
        "id": "0a1ebdd2-ea29-4287-9c44-949df3d83ee4",
        "university_id": "20240001",
        "name": "أحمد محمود",
        "academic_level": 2
      }
    }
  ],
  "total": 4
}
```

#### `PATCH /api/records/{id}`
Manual adjustment of an attendance record. Automatically creates an Audit Log entry.
- **Request**: `PATCH /api/records/014822c2-ef1d-49a6-855a-76fa84bfe7e9`
```json
{
  "status": "absent",
  "excuse_note": "عذر طبي معتمد"
}
```
- **Response (200)**:
```json
{
  "message": "تم تعديل حالة الحضور وتسجيلها في سجل الرقابة بنجاح.",
  "data": {
    "id": "014822c2-ef1d-49a6-855a-76fa84bfe7e9",
    "student_id": "aff1f3c4-ee92-446d-bf65-17871b5f1b77",
    "session_id": "39639ad3-f647-474d-aaa6-563ced56496e",
    "status": "absent",
    "scanned_at": null,
    "method": "manual",
    "excuse_note": "عذر طبي معتمد"
  }
}
```

---

### Student Cards & QR

#### `GET /api/students/{id}/card`
Returns formatted card data with Arabic academic level title.
- **Request**: `GET /api/students/0a1ebdd2-ea29-4287-9c44-949df3d83ee4/card`
- **Response (200)**:
```json
{
  "data": {
    "student_id": "0a1ebdd2-ea29-4287-9c44-949df3d83ee4",
    "name": "أحمد محمود",
    "university_id": "20240001",
    "academic_level": 2,
    "academic_level_arabic": "الفرقة الثانية",
    "specialization": "حاسبات",
    "qr_content": "20240001"
  }
}
```

#### `GET /api/students/{id}/qr.svg`
Direct SVG download of the QR code. Encodes exclusively the student's normalized university code.
- **Content-Type**: `image/svg+xml`

---

### Reports & Backup

#### `GET /api/courses/{offering}/report`
Cumulative attendance percentages, count of total sessions, and below 75% warning count.
- **Request**: `GET /api/courses/32658e32-e90c-42b4-b199-88a7dd8036e4/report`
- **Response (200)**:
```json
{
  "course": {
    "code": "CS101",
    "name": "مقدمة في الحاسبات",
    "term": "خريف 2026"
  },
  "summary": {
    "total_sessions": 1,
    "students_count": 4,
    "average_attendance": 25,
    "below_75_count": 3
  },
  "data": [
    {
      "student_id": "0a1ebdd2-ea29-4287-9c44-949df3d83ee4",
      "university_id": "20240001",
      "name": "أحمد محمود",
      "academic_level": 2,
      "specialization": "حاسبات",
      "present_count": 1,
      "late_count": 0,
      "absent_count": 0,
      "attendance_percentage": 100
    },
    {
      "student_id": "aff1f3c4-ee92-446d-bf65-17871b5f1b77",
      "university_id": "20240002",
      "name": "فاطمة علي",
      "academic_level": 2,
      "specialization": "حاسبات",
      "present_count": 0,
      "late_count": 0,
      "absent_count": 1,
      "attendance_percentage": 0
    }
  ]
}
```

#### `GET /api/backup/export`
Atomic `VACUUM INTO` SQLite database snapshot.
- **Response**: Binary file `attendance-backup-YYYY-MM-DD-HHmm.sqlite`
- **Content-Type**: `application/x-sqlite3`

#### `POST /api/backup/import`
Restores database after validating SQLite format 3 header and core tables, preserving a safety copy.
- **Request**: `POST /api/backup/import` (multipart `file=backup.sqlite`)
- **Response (200)**:
```json
{
  "message": "تم استرجاع النسخة الاحتياطية بنجاح."
}
```
