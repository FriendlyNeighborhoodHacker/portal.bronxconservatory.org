<?php
// POST: start the registration wizard with the signed-in family's answers
// filled in. Nothing is saved to the database until they submit the review.
require_once __DIR__ . '/register_ui.php';
Application::init();
require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /register/reregister.php');
    exit;
}
require_csrf();

$semester = ReregistrationManagement::openSemester();
if (!$semester) {
    header('Location: /register/reregister.php');
    exit;
}
try {
    $state = ReregistrationManagement::wizardState((int)current_user()['id'], (int)$semester['id']);
} catch (InvalidArgumentException $e) {
    registration_fail($e->getMessage(), '/register/reregister.php');
}
registration_reset();
registration_save($state);
header('Location: ' . registration_step_url(1));
exit;
