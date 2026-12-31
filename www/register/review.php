<?php
// Registration wizard step 5: review everything, see the itemized cost, pass
// the reCAPTCHA check, and submit (then straight to Stripe Checkout when
// configured). Evaluates to submit_eval.php.
require_once __DIR__ . '/register_ui.php';
require_once __DIR__ . '/../lib/StripeCheckout.php';
Application::init();
$semester = registration_require_open();
$state = registration_require_step(5);

$error = registration_flash_error();
$family = (array)$state['family'];
$students = registration_clean_students($state);
$scheduling = (array)$state['scheduling'];
$installment = (int)$state['installment'] === 1;
$online = LeadManagement::wantsOnlineLessons($scheduling);
$nonresident = registration_uses_nonresident_pricing($state);
$feeWaived = registration_fee_waived($state, $semester);
$quote = LeadManagement::priceQuote((int)$semester['id'], $students, $installment, $nonresident, $feeWaived);
$twoRates = SemesterManagement::hasNonresidentPricing($semester);
$stripeReady = StripeCheckout::isConfigured();

$reregister = $state['reregister'] ?? null;
$changes = registration_lesson_changes($state);

ApplicationUI::minimalHeaderHtml(registration_verb($state) . ' — Review');
?>
<div style="max-width:720px;margin:0 auto;">
  <h1>Review &amp; <?=$stripeReady ? 'Checkout' : 'Submit'?></h1>
  <?=registration_steps_html(5)?>

  <?php if ($error): ?><p class="error"><?=h($error)?></p><?php endif; ?>

  <?php if ($reregister && !$changes): ?>
  <p class="flash"><strong>You are keeping the same lessons.</strong>
    <?php if ($installment || !$stripeReady): ?>
      Your time is saved, and our staff will contact you to confirm it.
    <?php else: ?>
      Once you pay in full, they are confirmed for <?=h(registration_semester_label($semester))?>.
    <?php endif; ?></p>
  <?php elseif ($reregister): ?>
  <p class="flash"><strong>You changed <?=h(implode(', ', $changes))?>.</strong>
    Our staff will use your preferences to arrange your lessons and will contact you to confirm them.</p>
  <?php endif; ?>

  <div class="card">
    <h3 style="margin-top:0;">Tuition &amp; fees</h3>
    <?php if ($feeWaived): ?>
    <p class="flash">Your family has already paid the <?=h(registration_semester_label($semester))?> registration fee,
      so it is <strong>waived</strong> for this registration.</p>
    <?php endif; ?>
    <?php if ($twoRates): ?>
    <p class="small"><?php if ($online): ?>
        Online lessons are at the non-resident / online tuition.
      <?php elseif ($nonresident): ?>
        Non-resident tuition applies, based on your address
        (<?=h(trim(($family['address_city'] ?? '') . ' ' . ($family['address_zip'] ?? '')))?>).
      <?php else: ?>
        Bronx-resident tuition applies, based on your address
        (<?=h(trim(($family['address_city'] ?? '') . ' ' . ($family['address_zip'] ?? '')))?>).
      <?php endif; ?></p>
    <?php endif; ?>
    <table class="list">
      <thead><tr><th>Description</th><th style="text-align:right;">Item Price</th></tr></thead>
      <tbody>
        <?php foreach ($quote['lines'] as $line): ?>
        <tr>
          <td><?=h($line['label'])?></td>
          <td style="text-align:right;"><?=registration_dollars((int)$line['amount_cents'])?></td>
        </tr>
        <?php endforeach; ?>
        <tr>
          <td><strong>Total</strong></td>
          <td style="text-align:right;"><strong><?=registration_dollars($quote['total_cents'])?></strong></td>
        </tr>
        <?php if ($installment): ?>
        <tr>
          <td>Due today (installment plan: fees + 50% of tuition)</td>
          <td style="text-align:right;"><strong><?=registration_dollars($quote['due_now_cents'])?></strong></td>
        </tr>
        <?php endif; ?>
      </tbody>
    </table>
    <?php if ($feeNotice = SemesterManagement::installmentFeeNotice($semester)): ?>
      <p class="small"><?=h($feeNotice)?></p>
    <?php endif; ?>
  </div>

  <div class="card">
    <h3 style="margin-top:0;">Your answers
      <span class="small" style="font-weight:400;">(<a href="/register/family.php">edit family</a> ·
        <a href="/register/students.php">edit students</a> ·
        <a href="/register/payment_plan.php">edit payment plan</a>)</span></h3>
    <p class="small">
      <strong><?=h(($family['first_name'] ?? '') . ' ' . ($family['last_name'] ?? ''))?></strong><br>
      <?=h($family['email'] ?? '')?> · <?=h($family['phone'] ?? '')?><?=!empty($family['sms_consent']) ? ' · SMS ok' : ''?><br>
      <?=h(trim(($family['address_street_1'] ?? '') . ' ' . ($family['address_street_2'] ?? '')))?>,
      <?=h(($family['address_city'] ?? '') . ', ' . ($family['address_state'] ?? '') . ' ' . ($family['address_zip'] ?? ''))?>
    </p>
    <?php foreach ($students as $student): ?>
    <p class="small">
      <strong><?=h($student['first_name'] . ' ' . $student['last_name'])?></strong><?php
        if (trim((string)($student['class_of'] ?? '')) !== ''): ?> (Class of <?=h($student['class_of'])?>)<?php endif; ?>
      — <?=h($student['instrument'])?>,
      <?=(int)$student['lesson_length_minutes']?>-minute lessons<?=!empty($student['guitar_ensemble']) ? ' + Guitar Ensemble' : ''?>
      <?php $lesson = $reregister && !$changes ? ($reregister['lessons'][$student['lesson_key'] ?? ''] ?? null) : null; ?>
      <?php if ($lesson): ?><br><?=h(ReregistrationManagement::lessonTimeLabel($lesson))?>, <?=h($lesson['location_name'])?><?php endif; ?>
    </p>
    <?php endforeach; ?>
    <p class="small">
      Location: <?=h($scheduling['location_preference'] ?? '—')?>
      <?php if (!$online && !($reregister && !$changes)): ?><br>
      Days: <?=h(implode(', ', (array)($scheduling['preferred_days'] ?? [])) ?: '—')?> ·
      Times: <?=h(implode(', ', (array)($scheduling['availability_blocks'] ?? [])) ?: '—')?>
      <?php endif; ?>
      <?php if (trim((string)($scheduling['notes'] ?? '')) !== ''): ?><br>Notes: <?=h($scheduling['notes'])?><?php endif; ?>
    </p>
    <p class="small">Payment: <?=$installment ? 'installment plan' : 'pay in full'?> ·
      Policies agreed ✓</p>
  </div>

  <form method="post" action="/register/submit_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <?=recaptcha_widget_html('register_submit')?>
    <div class="actions">
      <a class="btn-outline" href="/register/payment_plan.php">Back</a>
      <button type="submit" class="btn-cta">
        <?=$stripeReady ? 'Continue to Checkout' : ($reregister ? 'Submit Re-registration' : 'Submit Registration')?>
      </button>
    </div>
    <?php if (!$stripeReady): ?>
      <p class="small">We'll follow up within 5 business days to arrange payment and scheduling.</p>
    <?php endif; ?>
  </form>
</div>
<?php ApplicationUI::minimalFooterHtml(); ?>
