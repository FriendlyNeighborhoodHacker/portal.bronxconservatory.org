<?php
// Student home: greeting, announcement (if any), next lesson, other upcoming lessons with a link to the full calendar.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/LessonManagement.php';
require_once __DIR__ . '/../lib/LessonDetailUIManager.php';
require_once __DIR__ . '/../lib/LessonUIHelper.php';
require_once __DIR__ . '/../lib/NotesManagement.php';
Application::init();
require_login();

$me = current_user();
$roles = Application::rolesForUser((int)$me['id']);
if (!in_array('student', $roles, true) && empty($me['is_admin'])) {
    http_response_code(403);
    die('Students only');
}

$upcomingLessons = LessonManagement::upcomingLessonsForStudent((int)$me['id'], date('Y-m-d'));
$announcement = Settings::announcement();

// The last class that has actually happened, today's included — a student
// checking in after this morning's lesson should see this morning's notes,
// not last week's. recentLessonsForStudent cuts on the date, so ask up to
// tomorrow and drop anything still in the future.
$lastLesson = null;
foreach (LessonManagement::recentLessonsForStudent((int)$me['id'], date('Y-m-d', strtotime('+1 day')), 3) as $candidate) {
    if (strtotime($candidate['start_datetime']) <= time()) {
        $lastLesson = $candidate;
        break;
    }
}

header_html('My Schedule');
?>

<div class="page-head">
  <h2><?=h('Hi, ' . ($me['preferred_name'] ?: $me['first_name'])) ?>!</h2>
  <span class="actions">
    <a class="button" href="/student/notes.php">See all notes</a>
  </span>
</div>

<?php if ($lastLesson): ?>
<div class="card">
  <h3 style="margin-top:0;">Notes from Your Last Class</h3>
  <p class="small" style="margin-top:0;">
    <?=h(date('l F j', strtotime($lastLesson['start_datetime'])))?> ·
    Teacher: <?=h(trim(($lastLesson['substitute_first_name'] ?? null ?: $lastLesson['teacher_first_name']) . ' '
      . ($lastLesson['substitute_last_name'] ?? null ?: $lastLesson['teacher_last_name'])))?><?=LessonManagement::isCancelled($lastLesson) ? ' · cancelled' : ''?>
  </p>
  <div class="lesson-notes">
    <?=LessonDetailUIManager::threadHtml((int)$lastLesson['id'])?>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
    <a href="#" data-lesson-detail="<?=(int)$lastLesson['id']?>" class="button notes">Notes &amp; Materials</a>
    <a href="/student/notes.php" class="button notes">See notes from all classes.</a>
  </div>
</div>
<?php endif; ?>

<?php if ($announcement): ?>
<div class="card" style="background-color:var(--color-bg-highlight,#f5f5f5);border-left:4px solid var(--color-primary,#0062DC);">
  <p style="margin:0;"><?=nl2br(h($announcement))?></p>
</div>
<?php endif; ?>

<?php if ($upcomingLessons): ?>
<?php $nextLesson = $upcomingLessons[0]; $cancelled = LessonManagement::isCancelled($nextLesson); ?>
<div class="card<?=$cancelled ? ' style="opacity:0.6;"' : ''?>">
  <h3 style="margin-top:0;">Next Lesson</h3>
  <div style="font-size:18px;font-weight:500;margin-bottom:4px;">
    <?=h(date('l F j', strtotime($nextLesson['start_datetime'])))?>
  </div>
  <div style="font-size:16px;margin-bottom:12px;">
    <?=h(date('g:i', strtotime($nextLesson['start_datetime'])) . ' – ' .
         date('g:i A', strtotime($nextLesson['start_datetime']) + ($nextLesson['duration_minutes'] * 60)))?>
  </div>
  <div style="margin-bottom:4px;">
    <strong><?=lesson_place_html($nextLesson)?></strong>
  </div>
  <div style="margin-bottom:12px;">
    Teacher: <?=h(trim(($nextLesson['substitute_first_name'] ?? null ?: $nextLesson['teacher_first_name']) . ' '
      . ($nextLesson['substitute_last_name'] ?? null ?: $nextLesson['teacher_last_name'])))?>
  </div>
  <?php if ($cancelled): ?>
    <div style="color:var(--color-text-secondary);">This lesson has been cancelled.</div>
  <?php else: ?>
    <h4 style="margin-bottom:4px;">Notes &amp; Materials</h4>
    <?=LessonDetailUIManager::notesBlockHtml((int)$nextLesson['id'], true, 'Add a note — a question for the teacher, or how practice went…')?>
    <?=LessonDetailUIManager::resourcesEditButtonHtml((int)$nextLesson['id'])?>
  <?php endif; ?>
</div>

<?php if (count($upcomingLessons) > 1): ?>
<div class="card">
  <h3 style="margin-top:0;">Other Upcoming Lessons</h3>
  <?php echo LessonUIHelper::renderOtherUpcomingLessons(array_slice($upcomingLessons, 1), showStudentName: false, includeWrapper: false, inlineNotes: true); ?>
  <p class="small" style="margin-top:12px;margin-bottom:0;"><a href="/student/calendar.php">View full calendar</a></p>
</div>
<?php endif; ?>
<?php else: ?>
<div class="card">
  <p class="small">No upcoming lessons scheduled.</p>
</div>
<?php endif; ?>

<?php
  // The page itself says so when registration is not open yet. ?>
<div class="actions" style="margin-top:24px;">
  <a class="btn-cta" href="/register/reregister.php">Reregister for next semester</a>
</div>

<?php LessonDetailUIManager::renderModal(); ?>
<?php footer_html(); ?>
