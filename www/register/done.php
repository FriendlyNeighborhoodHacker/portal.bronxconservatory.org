<?php
// Thank-you page after a registration submission. Shows paid/unpaid state
// from the lead the browser session created; offers a payment retry after a
// canceled or failed checkout.
require_once __DIR__ . '/register_ui.php';
require_once __DIR__ . '/../lib/StripeCheckout.php';
Application::init();

$leadId = (int)($_SESSION['registration_lead_id'] ?? 0);
$lead = $leadId ? LeadManagement::findLead($leadId) : null;
// Reaching this page ends the wizard (paid, or paying later): clear its
// answers, so the next registration started in this browser begins blank and
// becomes its own lead. The session still remembers this lead, for the
// summary below and for "Pay now".
registration_reset();
if (!$lead) {
    // No lead in this browser session (link revisited later, session gone).
    header('Location: /welcome.php');
    exit;
}

$reregistered = !empty($lead['reregistering_family_user_id']);
// Kept the same lessons and paid in full: they are confirmed already.
$confirmed = $reregistered && !empty($lead['keeps_current_lessons']) && !empty($lead['converted_at']);
$paid = (int)$lead['amount_paid_cents'] > 0;
$payFlag = (string)($_GET['pay'] ?? '');
$canRetry = !$paid && StripeCheckout::isConfigured() && (int)$lead['amount_due_now_cents'] > 0;

ApplicationUI::minimalHeaderHtml($reregistered ? 'Re-registration Received' : 'Registration Received');
?>
<div style="max-width:640px;margin:0 auto;text-align:center;">
  <h1>Thank you for <?=$reregistered ? 're-registering' : 'registering'?><?=$paid ? ' — payment received!' : '!'?> 🎵</h1>

  <?php if ($payFlag === 'canceled' && !$paid): ?>
    <p class="error" style="text-align:left;">Checkout was canceled — nothing was charged.
      Your registration is saved either way; you can try the payment again below or
      arrange it with us by phone.</p>
  <?php elseif ($payFlag === 'error' && !$paid): ?>
    <p class="error" style="text-align:left;">We couldn't start the online payment just
      now. Your registration is saved — you can try again below or pay over the phone.</p>
  <?php elseif ($payFlag === 'later' && !$paid): ?>
    <p class="flash" style="text-align:left;">No problem — your registration is saved.
      You can pay below whenever you're ready, or we'll sort it out when we call.</p>
  <?php elseif ($payFlag === 'processing' && !$paid): ?>
    <p class="flash" style="text-align:left;">Your payment is still processing. We'll email
      you when it clears — there's nothing more you need to do.</p>
  <?php elseif ($payFlag === 'unconfirmed' && !$paid): ?>
    <p class="flash" style="text-align:left;">We couldn't confirm the payment status just
      now. If your card was charged it will appear shortly — please don't pay twice; call
      us at <?=h(Settings::contactPhone())?> if you're unsure.</p>
  <?php endif; ?>

  <?php if ($confirmed): ?>
  <p>Your lessons are <strong>confirmed</strong> for <?=h(ucfirst((string)$lead['season']) . ' ' . $lead['year'])?>, at the
    same times as before. You can see them on your calendar.</p>
  <?php else: ?>
  <p>Thank you for <?=$reregistered ? 're-registering' : 'registering'?> for the Bronx Conservatory of Music! If you have not
    heard from our team within <strong>5 business days</strong> of registering, please
    reach out via email or phone at
    <a href="mailto:info@bronxconservatory.org">info@bronxconservatory.org</a> or
    <a href="tel:+17188417415"><?=h(Settings::contactPhone())?></a>.
    Thank you and we can't wait to make music together!</p>
  <?php endif; ?>

  <p class="small">A confirmation email with a review of your registration was sent to
    <strong><?=h($lead['email'])?></strong>.</p>

  <?php if ($paid): ?>
    <p class="small">Payment received: <strong><?=registration_dollars((int)$lead['amount_paid_cents'])?></strong>
      <?php if (!empty($lead['installment_plan'])): ?>(installment plan — the remaining tuition is due by week 4)<?php endif; ?></p>
  <?php elseif ($canRetry): ?>
    <form method="post" action="/register/pay_eval.php" style="margin-top:16px;">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <button type="submit" class="btn-cta">Pay <?=registration_dollars((int)$lead['amount_due_now_cents'])?> Now</button>
    </form>
  <?php else: ?>
    <p class="small">We'll arrange payment with you when we call to confirm your schedule.</p>
  <?php endif; ?>

  <p style="margin-top:24px;"><a class="btn-outline" href="<?=$reregistered ? '/index.php' : '/welcome.php'?>">Done</a></p>
</div>
<?php ApplicationUI::minimalFooterHtml(); ?>
