<?php
declare(strict_types=1);
// GET /api/lessons/list_lessons.php — Lessons, in date order: by date range (from/to), or all of one student's or one teacher's in a semester.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $studentIds = isset($p['student_user_id']) ? [$p['student_user_id']] : null;
    $teacherId = $p['teacher_user_id'] ?? null;
    $onlyTaughtBy = null;   // a teacher looking at a student sees the lessons they teach, not the student's others
    if (!$ctx->admin) {
        if ($studentIds !== null) {
            StudentTeacherManagement::assertCanViewStudent($ctx, $studentIds[0]);
            if ($ctx->id !== $studentIds[0] && !StudentTeacherManagement::isParentOf($ctx->id, $studentIds[0])) {
                $onlyTaughtBy = $ctx->id;
            }
            if ($teacherId !== null && $teacherId !== $ctx->id && $onlyTaughtBy !== null) {
                throw new ForbiddenException('You may see only the lessons you teach.');
            }
        } elseif ($teacherId !== null) {
            if ($teacherId !== $ctx->id) {
                throw new ForbiddenException('You may see only your own teaching.');
            }
        } elseif (in_array('teacher', Application::rolesForUser($ctx->id), true)) {
            $teacherId = $ctx->id;
        } else {
            // A family: the children's lessons, and their own if they take lessons.
            $studentIds = array_map(fn(array $c): int => (int)$c['id'], StudentTeacherManagement::childrenOfParent($ctx->id));
            if (StudentTeacherManagement::findStudentProfile($ctx->id)) {
                $studentIds[] = $ctx->id;
            }
            if (!$studentIds) {
                return ['lessons' => []];
            }
        }
    }
    $from = $p['from'] ?? null;
    $to = $p['to'] ?? null;
    $ranged = $from !== null || $to !== null;
    if ($ranged) {
        $from ??= $to;
        $to ??= $from;
        if ($to < $from) {
            throw new ApiException('bad_request', 'to must not be before from.');
        }
    }
    // Without dates: the whole semester asked for, or the semesters that have not ended.
    $semesterIds = isset($p['semester_id']) ? [$p['semester_id']]
        : array_map(fn(array $s): int => (int)$s['id'], SemesterManagement::currentAndFutureSemesters());
    if (!$semesterIds && ($current = ApiViews::currentSemesterId())) {
        $semesterIds = [$current];
    }
    if ($studentIds !== null) {
        $lessons = $ranged ? LessonManagement::lessonsBetweenForStudents($studentIds, $from, $to)
                           : LessonManagement::lessonsForStudentsInSemesters($studentIds, $semesterIds);
    } elseif ($teacherId !== null) {
        $lessons = $ranged ? LessonManagement::lessonsBetweenForTeacher($teacherId, $from, $to)
                           : LessonManagement::lessonsForTeacherInSemesters($teacherId, $semesterIds);
    } else {
        if (!$ranged) {
            throw new ApiException('bad_request', 'Give a date range (from, to), or a student_user_id or teacher_user_id.');
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 92) {
            throw new ApiException('bad_request', 'A date range of every lesson can be three months at most. Narrow it, or ask for one student or teacher.');
        }
        $lessons = LessonManagement::lessonsBetween($from, $to);
    }
    $effectiveTeacher = $onlyTaughtBy ?? ($studentIds !== null ? $teacherId : null);
    $lessons = array_filter($lessons, fn(array $l): bool =>
        ($effectiveTeacher === null || (int)$l['effective_teacher_user_id'] === $effectiveTeacher)
        && (!$ranged || !isset($p['semester_id']) || (int)$l['semester_id'] === $p['semester_id'])
        && (($p['include_cancelled'] ?? true) || !LessonManagement::isCancelled($l)));
    return ['lessons' => ApiSerialize::list($lessons, [ApiSerialize::class, 'lesson'])];
});
