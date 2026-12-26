<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * v_session_eligible_students
         * ----------------------------
         * A student is eligible for a session if ALL of the following hold:
         *   1. The student has a confirmed enrollment in the offering.
         *   2. The student is active (not deleted).
         *   3. Year check: the schedule slot's academic_levels is empty ('[]')
         *      OR the student's academic_level appears in that JSON array.
         *   4. Specialization check: the schedule_departments pivot for this slot
         *      is empty (= targets all specializations)
         *      OR the student's department_id is listed in the pivot.
         *   5. Exception: if the enrollment source = 'manual', skip the year
         *      and specialization checks (but NOT the active/confirmed checks).
         */
        DB::statement("
            CREATE VIEW v_session_eligible_students AS
            SELECT sc.id   AS session_id,
                   e.student_id
            FROM   sessions_class sc
            JOIN   rules_schedule r  ON r.id = sc.schedule_id AND r.deleted_at IS NULL
            JOIN   enrollments_offering e
                       ON  e.offering_id = r.offering_id
                       AND e.status = 'confirmed'
                       AND e.deleted_at IS NULL
            JOIN   students st ON st.id = e.student_id AND st.deleted_at IS NULL AND st.enrollment_status = 'active'
            WHERE  sc.deleted_at IS NULL
              AND (
                    -- manual enrollments bypass year + specialization checks
                    e.source = 'manual'
                    OR (
                        -- year check: slot targets all years OR student's year is in list
                        (r.academic_levels = '[]' OR r.academic_levels = '' OR
                         EXISTS (
                             SELECT 1 FROM json_each(r.academic_levels)
                             WHERE  json_each.value = st.academic_level
                         ))
                        AND
                        -- specialization check: no pivot rows OR student's dept is listed
                        (NOT EXISTS (SELECT 1 FROM schedule_departments sd WHERE sd.schedule_id = r.id)
                         OR EXISTS (SELECT 1 FROM schedule_departments sd
                                    WHERE sd.schedule_id = r.id
                                      AND sd.department_id = st.department_id))
                    )
              );
        ");

        /*
         * v_attendance_summary
         * ---------------------
         * Per student × offering aggregates (excluding cancelled sessions).
         */
        DB::statement("
            CREATE VIEW v_attendance_summary AS
            SELECT ra.student_id,
                   r.offering_id,
                   COUNT(*)                   AS sessions_total,
                   SUM(CASE WHEN ra.status = 'present' THEN 1 ELSE 0 END) AS present_count,
                   SUM(CASE WHEN ra.status = 'late'    THEN 1 ELSE 0 END) AS late_count,
                   SUM(CASE WHEN ra.status = 'absent'  THEN 1 ELSE 0 END) AS absent_count,
                   SUM(CASE WHEN ra.status = 'pending' THEN 1 ELSE 0 END) AS pending_count
            FROM   records_attendance ra
            JOIN   sessions_class sc ON sc.id = ra.session_id
            JOIN   rules_schedule r  ON r.id  = sc.schedule_id
            WHERE  sc.status <> 'cancelled'
              AND  ra.deleted_at IS NULL
              AND  sc.deleted_at IS NULL
            GROUP BY ra.student_id, r.offering_id;
        ");
    }

    public function down(): void
    {
        DB::statement("DROP VIEW IF EXISTS v_attendance_summary;");
        DB::statement("DROP VIEW IF EXISTS v_session_eligible_students;");
    }
};
