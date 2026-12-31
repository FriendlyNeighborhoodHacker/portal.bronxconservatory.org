<?php
// Re-registration, page 1: the lessons on file, one block per student, before
// the registration form opens with everything filled in. Read-only; continuing
// posts to reregister_eval.php.
require_once __DIR__ . '/register_ui.php';
Application::init();
require_login();

$semester = ReregistrationManagement::openSemester();
$found = $semester
    ? ReregistrationManagement::lessonsForUser((int)current_user()['id'], (int)$semester['id'])
    : ['lessons' => [], 'registered' => []];
$error = registration_flash_error();

// One block per student, however many lessons they take.
$byStudent = [];
foreach ($found['lessons'] as $lesson) {
    $byStudent[$lesson['student_user_id']][] = $lesson;
}

ApplicationUI::minimalHeaderHtml('Re-register');
?>
<div style="max-width:720px;margin:0 auto;">
  <?php if (!$semester): ?>
    <h1>Re-register for next semester</h1>
    <p>Registration for next semester is not open yet. Please check back soon, or call us at
      <a href="tel:+17188417415"><?=h(Settings::contactPhone())?></a>.</p>
  <?php else: ?>
    <h1>Re-register for <?=h(registration_semester_label($semester))?></h1>
    <?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>
    <?php if ($found['registered']): ?>
      <p class="flash">Already registered for <?=h(registration_semester_label($semester))?>:
        <strong><?=h(implode(', ', $found['registered']))?></strong>.</p>
    <?php endif; ?>
    <?php if (!$byStudent && !$found['registered']): ?>
      <p>We could not find any earlier lessons on your account. Please call us at
        <a href="tel:+17188417415"><?=h(Settings::contactPhone())?></a> and we will help you register.</p>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($byStudent): ?>
    <p>Here is what we have on file. On the next page you can keep everything the same or make changes.</p>
    <?php foreach ($byStudent as $lessons): ?>
    <div class="card">
      <h3 style="margin-top:0;"><?=h($lessons[0]['first_name'])?></h3>
      <?php foreach ($lessons as $lesson): ?>
      <p style="margin:0 0 8px;"><?=h(ReregistrationManagement::lessonTimeLabel($lesson))?><br><?=h($lesson['location_name'])?></p>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <form method="post" action="/register/reregister_eval.php">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <div class="actions">
        <a class="btn-outline" href="/index.php">Back</a>
        <button type="submit" class="btn-cta">Continue to re-register</button>
      </div>
    </form>
  <?php else: ?>
    <p style="margin-top:24px;"><a class="btn-outline" href="/index.php">Back</a></p>
  <?php endif; ?>
</div>
<?php ApplicationUI::minimalFooterHtml(); ?>
