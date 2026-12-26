<?php

return [
    // Device Token
    'device_token_invalid' => 'التوكن مش صح.',

    // Setup
    'setup_already_completed' => 'النظام اتعمله إعداد قبل كده ومينفعش يتعاد.',
    'setup_success'           => 'تم إنشاء حساب الدكتور بنجاح.',
    'setup_required'          => 'النظام لسه ما اتعملوش إعداد أولي.',
    'setup_only_one_owner'    => 'مفيش غير حساب واحد في النظام.',
    'owner_updated'           => 'تم تحديث بياناتك بنجاح.',

    // General
    'not_found'               => 'العنصر المطلوب مش موجود.',

    // Auth
    'invalid_credentials' => 'الإيميل أو كلمة المرور مش صح.',
    'account_inactive' => 'الحساب ده موقوف حالياً، كلّم منسّق القسم.',
    'student_login_disabled' => 'حسابات الطلبة ملهاش تسجيل دخول في الإصدار ده.',
    'logged_out' => 'تم تسجيل الخروج بنجاح.',
    'password_changed' => 'تم تغيير كلمة المرور بنجاح.',
    'current_password_incorrect' => 'كلمة المرور الحالية مش صحيحة.',
    'unauthorized' => 'مش مصرح ليك بالدخول، سجل دخولك الأول.',
    'forbidden' => 'ما عندكش الصلاحية المطلوبة للعملية دي.',
    'coordinator_required' => 'العملية دي محتاجة صلاحية منسّق (is_coordinator).',

    // Staff
    'staff_created' => 'تم إضافة عضو هيئة التدريس بنجاح.',
    'staff_updated' => 'تم تحديث بيانات العضو بنجاح.',
    'staff_deleted' => 'تم حذف العضو بنجاح.',
    'cannot_delete_self' => 'مينفعش تحذف حسابك وأنت مسجل دخول بيه.',

    // References
    'department_created' => 'تم إضافة القسم بنجاح.',
    'department_updated' => 'تم تحديث بيانات القسم بنجاح.',
    'department_deleted' => 'تم حذف القسم بنجاح.',

    'room_created' => 'تم إضافة القاعة بنجاح.',
    'room_updated' => 'تم تحديث بيانات القاعة بنجاح.',
    'room_deleted' => 'تم حذف القاعة بنجاح.',

    'term_created' => 'تم إضافة الفصل الدراسي بنجاح.',
    'term_updated' => 'تم تحديث بيانات الفصل الدراسي بنجاح.',
    'term_deleted' => 'تم حذف الفصل الدراسي بنجاح.',

    'course_created' => 'تم إضافة المادة بنجاح.',
    'course_updated' => 'تم تحديث بيانات المادة بنجاح.',
    'course_deleted' => 'تم حذف المادة بنجاح.',

    'offering_created' => 'تم فتح المادة في الفصل الدراسي بنجاح.',
    'offering_deleted' => 'تم إلغاء طرح المادة بنجاح.',

    // Students & Cards
    'student_created' => 'تم إضافة بيانات الطالب بنجاح.',
    'student_updated' => 'تم تحديث بيانات الطالب بنجاح.',
    'student_deleted' => 'تم حذف الطالب بنجاح.',
    'card_issued' => 'تم إصدار كارنيه جديد للطالب بنجاح.',
    'card_reissued' => 'تم إلغاء الكارنيه القديم وإصدار كارنيه جديد بنجاح.',
    'card_cancelled' => 'تم إلغاء الكارنيه بنجاح.',
    'no_active_card' => 'الطالب ده ملهوش كارنيه نشط حالياً.',
    'student_already_has_active_card' => 'الطالب عنده كارنيه نشط بالفعل، استخدم إعادة الإصدار.',

    // Scan Rejection Messages
    'scan_card_not_found' => 'الكارنيه ده مش متسجّل في السيستم.',
    'scan_card_cancelled' => 'الكارنيه ده ملغي، استخدم الكارنيه الجديد.',
    'scan_student_inactive' => 'الطالب حالته غير نشطة (موقوف أو منسحب).',
    'scan_session_not_open' => 'الجلسة مش مفتوحة للتسجيل حالياً.',
    'scan_not_eligible' => 'الطالب مش مسجّل في المادة دي أو مش في قسم السكشن ده.',
    'scan_already_scanned' => 'الطالب ده اتسجّل حضوره في الجلسة دي قبل كده.',

    // Sessions & Attendance
    'session_opened' => 'تم فتح الجلسة وبدأ تسجيل الحضور بنجاح.',
    'session_closed' => 'تم قفل الجلسة وحساب الغياب تلقائياً.',
    'session_cancelled' => 'تم إلغاء الجلسة بنجاح.',
    'session_already_open' => 'الجلسة مفتوحة بالفعل.',
    'session_already_closed' => 'الجلسة مقفولة ومينفعش تتفتح تاني.',
    'cannot_reopen_closed_session' => 'مينفعش تعيد فتح جلسة اتقفلت.',
    'record_updated' => 'تم تعديل حالة الحضور وتسجيلها في سجل الرقابة بنجاح.',
    'excuse_note_requires_absent' => 'ملاحظة العذر مينفعش تتكتب إلا لو حالة الطالب غائب.',

    // Schedule Conflicts
    'schedule_saved' => 'تم حفظ الميعاد في الجدول بنجاح.',
    'schedule_deleted' => 'تم حذف الميعاد من الجدول بنجاح.',
    'lecture_requires_doctor' => 'المحاضرة لازم يدرسها دكتور، مش معيد.',
    'lecture_dept_must_be_null' => 'المحاضرة لازم تكون عامة لكل الطلاب المسجلين (بدون قسم محدد).',
    'section_dept_required' => 'السكشن أو المعمل لازم يتحدد له القسم المستهدف.',
    'room_conflict' => ':room محجوز يوم :weekday من :start إلى :end (:course: :type). غيّر القاعة أو الوقت.',
    'instructor_conflict' => ':instructor عنده ميعاد تاني يوم :weekday في نفس التوقيت (:start إلى :end). غيّر الوقت أو المدرس.',

    // Terms
    'term_make_current'       => 'تم تحديد الفصل الدراسي ده كالفصل الحالي.',
    'no_current_term'         => 'مفيش فصل دراسي حالي متحدد.',

    // Holidays
    'holiday_created'         => 'تم إضافة الإجازة بنجاح.',
    'holiday_updated'         => 'تم تحديث بيانات الإجازة بنجاح.',
    'holiday_deleted'         => 'تم حذف الإجازة بنجاح.',

    // Enrollment Sync
    'enrollment_synced'       => 'تم مزامنة قوائم التسجيل تلقائياً.',
    'enrollment_updated'      => 'تم تحديث حالة التسجيل بنجاح.',
    'enrollment_already_exists' => 'الطالب ده مسجّل بالفعل في المادة دي.',

    // QR
    'qr_student_not_found'    => 'الكود الجامعي ده مش موجود في السيستم.',
    'qr_student_inactive'     => 'الطالب حالته غير نشطة.',
    'scan_not_eligible'       => 'الطالب مش مسجّل في المادة دي.',
    'scan_already_scanned'    => 'الطالب ده اتسجّل حضوره في الجلسة دي قبل كده.',
    'scan_manually_excused'   => 'تم تسجيل غياب الطالب بعذر يدوياً، يرجى مراجعة عضو هيئة التدريس قبل أي تعديل.',
    'scan_session_not_open'   => 'الجلسة مش مفتوحة للتسجيل حالياً.',

    // Imports
    'import_completed' => 'تم استيراد الملف بنجاح.',
    'import_dry_run_success' => 'تم فحص الملف بنجاح بدون أخطاء، وجاهز للاستيراد الفعلي.',
    'import_validation_failed' => 'الملف فيه أخطاء، اتأكد من تصليحها الأول.',
    'invalid_file_type' => 'نوع الملف مش مدعوم، ارفع ملف Excel (.xlsx) أو CSV.',
    'empty_import_file' => 'الملف فاضي ومفيهوش أي بيانات.',
    'unknown_import_type' => 'نوع الاستيراد ده مش معروف.',

    // Backup
    'backup_restored' => 'تم استرجاع النسخة الاحتياطية بنجاح.',
];
