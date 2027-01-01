<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/UserContext.php';
require_once __DIR__ . '/lib/EmailLog.php';

/**
 * Normalise an EMAIL_REDIRECT_TO value — one address or an array of them —
 * into a list of trimmed, non-empty addresses, duplicates (case-insensitive)
 * dropped. [] means the redirect is off.
 */
function email_redirect_normalize($raw): array {
  $out = [];
  foreach (is_array($raw) ? $raw : [$raw] as $address) {
    $address = trim((string)$address);
    if ($address !== '' && !isset($out[strtolower($address)])) {
      $out[strtolower($address)] = $address;
    }
  }
  return array_values($out);
}

/** The configured redirect addresses; [] when the redirect is off. */
function email_redirect_addresses(): array {
  return defined('EMAIL_REDIRECT_TO') ? email_redirect_normalize(EMAIL_REDIRECT_TO) : [];
}

/**
 * Demo/staging safety net. When EMAIL_REDIRECT_TO is set (config.local.php)
 * to an address, or an array of addresses, every outgoing email is delivered
 * there instead of to its real recipient, so a live demo can never
 * accidentally email a family. Recipients on EMAIL_REDIRECT_ALLOWLIST — and
 * the redirect addresses themselves — are still delivered normally. Returns
 * the addresses to actually deliver to, or null to deliver as addressed. The
 * email log keeps the intended recipient either way; the subject is tagged
 * with it so the demo inbox shows who each message was for.
 */
function email_redirect_targets(string $toEmail, ?array $redirectTo = null, ?array $allowlist = null): ?array {
  $redirectTo = $redirectTo ?? email_redirect_addresses();
  if (!$redirectTo) {
    return null;
  }
  if ($allowlist === null) {
    $allowlist = (defined('EMAIL_REDIRECT_ALLOWLIST') && is_array(EMAIL_REDIRECT_ALLOWLIST))
      ? EMAIL_REDIRECT_ALLOWLIST : [];
  }
  $needle = strtolower(trim($toEmail));
  // Already going to a redirect address: nothing to rewrite.
  foreach (array_merge($allowlist, $redirectTo) as $allowed) {
    if (strtolower(trim((string)$allowed)) === $needle) {
      return null;
    }
  }
  return $redirectTo;
}

/**
 * The redirect as configured, for showing admins what will happen to mail:
 * ['on' => bool, 'to' => the addresses as one display string,
 *  'to_list' => [addresses], 'allowlist' => [addresses still delivered normally]].
 */
function email_redirect_status(): array {
  $toList = email_redirect_addresses();
  $allowlist = (defined('EMAIL_REDIRECT_ALLOWLIST') && is_array(EMAIL_REDIRECT_ALLOWLIST))
    ? array_values(array_filter(array_map(static fn($a) => strtolower(trim((string)$a)), EMAIL_REDIRECT_ALLOWLIST)))
    : [];
  return [
    'on' => (bool)$toList,
    'to' => implode(', ', $toList),
    'to_list' => $toList,
    'allowlist' => $toList ? $allowlist : [],
  ];
}

/**
 * Send an HTML email via SMTP (supports SSL 465 and STARTTLS 587).
 * Returns true on success, false on failure.
 */
function send_smtp_mail(string $toEmail, string $toName, string $subject, string $html): bool {
  // Basic guardrails
  if (!defined('SMTP_HOST') || !defined('SMTP_PORT') || !defined('SMTP_USER') || !defined('SMTP_PASS')) {
    return false;
  }

  $host = SMTP_HOST;
  $port = (int)SMTP_PORT;
  $secure = defined('SMTP_SECURE') ? strtolower(SMTP_SECURE) : 'tls';
  $fromEmail = defined('SMTP_FROM_EMAIL') && SMTP_FROM_EMAIL ? SMTP_FROM_EMAIL : SMTP_USER;
  $fromName  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'BCM Family Portal';

  $timeout = 20;
  $transport = ($secure === 'ssl') ? "ssl://$host" : $host;
  $fp = @stream_socket_client("$transport:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
  if (!$fp) return false;

  stream_set_timeout($fp, $timeout);

  $expect = function(array $codes) use ($fp): bool {
    $line = '';
    do {
      $line = fgets($fp, 515);
      if ($line === false) return false;
      $code = (int)substr($line, 0, 3);
      $more = isset($line[3]) && $line[3] === '-';
    } while ($more);
    return in_array($code, $codes, true);
  };

  $send = function(string $cmd) use ($fp): bool {
    return fwrite($fp, $cmd . "\r\n") !== false;
  };

  if (!$expect([220])) { fclose($fp); return false; }

  $ehloName = $_SERVER['SERVER_NAME'] ?? 'localhost';
  if (!$send("EHLO " . $ehloName)) { fclose($fp); return false; }
  if (!$expect([250])) { fclose($fp); return false; }

  if ($secure === 'tls') {
    if (!$send("STARTTLS")) { fclose($fp); return false; }
    if (!$expect([220])) { fclose($fp); return false; }
    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { fclose($fp); return false; }
    if (!$send("EHLO " . $ehloName)) { fclose($fp); return false; }
    if (!$expect([250])) { fclose($fp); return false; }
  }

  // AUTH LOGIN
  if (!$send("AUTH LOGIN")) { fclose($fp); return false; }
  if (!$expect([334])) { fclose($fp); return false; }
  if (!$send(base64_encode(SMTP_USER))) { fclose($fp); return false; }
  if (!$expect([334])) { fclose($fp); return false; }
  if (!$send(base64_encode(SMTP_PASS))) { fclose($fp); return false; }
  if (!$expect([235])) { fclose($fp); return false; }

  // Envelope
  if (!$send("MAIL FROM:<$fromEmail>")) { fclose($fp); return false; }
  if (!$expect([250])) { fclose($fp); return false; }
  if (!$send("RCPT TO:<$toEmail>")) { fclose($fp); return false; }
  if (!$expect([250,251])) { fclose($fp); return false; }
  if (!$send("DATA")) { fclose($fp); return false; }
  if (!$expect([354])) { fclose($fp); return false; }

  // Headers
  $date = date('r');
  $headers = [];
  $headers[] = "Date: $date";
  $headers[] = "From: ".mb_encode_mimeheader($fromName)." <{$fromEmail}>";
  $headers[] = "To: ".mb_encode_mimeheader($toName)." <{$toEmail}>";
  $headers[] = "Subject: ".mb_encode_mimeheader($subject);
  $headers[] = "MIME-Version: 1.0";
  $headers[] = "Content-Type: text/html; charset=UTF-8";
  $headers[] = "Content-Transfer-Encoding: 8bit";

  // Normalize newlines and dot-stuffing
  $body = preg_replace("/\r\n|\r|\n/", "\r\n", $html);
  $body = preg_replace("/^\./m", "..", $body);

  $data = implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.";
  if (!$send($data)) { fclose($fp); return false; }
  if (!$expect([250])) { fclose($fp); return false; }

  $send("QUIT");
  fclose($fp);
  return true;
}

/**
 * Enhanced version that returns detailed error information.
 * Returns array with 'success' (bool) and 'error' (string|null) keys.
 */
function send_email_with_error(string $toEmail, string $subject, string $html, string $toName = '', string &$errorMessage = '', ?array $smtp = null, string $replyTo = ''): bool {
  if ($toName === '') $toName = $toEmail;

  // Every send in the app funnels through here, so the demo redirect cannot
  // be bypassed by a code path that forgot about it.
  // A redirect may name several addresses; each gets the one message.
  $recipients = [$toEmail];
  $redirect = email_redirect_targets($toEmail);
  if ($redirect !== null) {
    $subject = '[Redirected — was to ' . $toEmail . '] ' . $subject;
    $recipients = $redirect;
  }

  if ($smtp !== null) {
    // SMTP override:
    // ['host','port','username','password','secure','from_email','from_name']
    $host = (string)$smtp['host'];
    $port = (int)$smtp['port'];
    $user = (string)$smtp['username'];
    $pass = (string)$smtp['password'];
    $secure = strtolower((string)($smtp['secure'] ?? 'tls'));
    $fromEmail = ($smtp['from_email'] ?? '') !== '' ? (string)$smtp['from_email'] : $user;
    $fromName  = ($smtp['from_name'] ?? '') !== '' ? (string)$smtp['from_name'] : 'BCM Family Portal';
  } else {
    if (!defined('SMTP_HOST') || !defined('SMTP_PORT') || !defined('SMTP_USER') || !defined('SMTP_PASS')) {
      $errorMessage = 'SMTP configuration missing (SMTP_HOST, SMTP_PORT, SMTP_USER, or SMTP_PASS not defined)';
      return false;
    }

    $host = SMTP_HOST;
    $port = (int)SMTP_PORT;
    $user = SMTP_USER;
    $pass = SMTP_PASS;
    $secure = defined('SMTP_SECURE') ? strtolower(SMTP_SECURE) : 'tls';
    $fromEmail = defined('SMTP_FROM_EMAIL') && SMTP_FROM_EMAIL ? SMTP_FROM_EMAIL : SMTP_USER;
    $fromName  = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'BCM Family Portal';
  }

  $timeout = 20;
  $transport = ($secure === 'ssl') ? "ssl://$host" : $host;
  $fp = @stream_socket_client("$transport:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
  if (!$fp) {
    $errorMessage = "Failed to connect to SMTP server $host:$port - $errstr (errno: $errno)";
    return false;
  }

  stream_set_timeout($fp, $timeout);

  $lastResponse = '';
  $expect = function(array $codes) use ($fp, &$lastResponse): bool {
    $line = '';
    do {
      $line = fgets($fp, 515);
      if ($line === false) {
        $lastResponse = 'Connection lost or timeout';
        return false;
      }
      $lastResponse = trim($line);
      $code = (int)substr($line, 0, 3);
      $more = isset($line[3]) && $line[3] === '-';
    } while ($more);
    return in_array($code, $codes, true);
  };

  $send = function(string $cmd) use ($fp): bool {
    return fwrite($fp, $cmd . "\r\n") !== false;
  };

  if (!$expect([220])) { 
    fclose($fp); 
    $errorMessage = "SMTP greeting failed: $lastResponse";
    return false;
  }

  $ehloName = $_SERVER['SERVER_NAME'] ?? 'localhost';
  if (!$send("EHLO " . $ehloName)) { 
    fclose($fp); 
    $errorMessage = "Failed to send EHLO command";
    return false;
  }
  if (!$expect([250])) { 
    fclose($fp); 
    $errorMessage = "EHLO failed: $lastResponse";
    return false;
  }

  if ($secure === 'tls') {
    if (!$send("STARTTLS")) { 
      fclose($fp); 
      $errorMessage = "Failed to send STARTTLS command";
      return false;
    }
    if (!$expect([220])) { 
      fclose($fp); 
      $errorMessage = "STARTTLS failed: $lastResponse";
      return false;
    }
    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { 
      fclose($fp); 
      $errorMessage = "Failed to enable TLS encryption";
      return false;
    }
    if (!$send("EHLO " . $ehloName)) { 
      fclose($fp); 
      $errorMessage = "Failed to send EHLO after STARTTLS";
      return false;
    }
    if (!$expect([250])) { 
      fclose($fp); 
      $errorMessage = "EHLO after STARTTLS failed: $lastResponse";
      return false;
    }
  }

  // AUTH LOGIN
  if (!$send("AUTH LOGIN")) { 
    fclose($fp); 
    $errorMessage = "Failed to send AUTH LOGIN command";
    return false;
  }
  if (!$expect([334])) { 
    fclose($fp); 
    $errorMessage = "AUTH LOGIN failed: $lastResponse";
    return false;
  }
  if (!$send(base64_encode($user))) {
    fclose($fp);
    $errorMessage = "Failed to send username";
    return false;
  }
  if (!$expect([334])) { 
    fclose($fp); 
    $errorMessage = "Username authentication failed: $lastResponse";
    return false;
  }
  if (!$send(base64_encode($pass))) {
    fclose($fp);
    $errorMessage = "Failed to send password";
    return false;
  }
  if (!$expect([235])) { 
    fclose($fp); 
    $errorMessage = "Password authentication failed: $lastResponse";
    return false;
  }

  // Envelope
  if (!$send("MAIL FROM:<$fromEmail>")) { 
    fclose($fp); 
    $errorMessage = "Failed to send MAIL FROM command";
    return false;
  }
  if (!$expect([250])) { 
    fclose($fp); 
    $errorMessage = "MAIL FROM failed: $lastResponse";
    return false;
  }
  foreach ($recipients as $recipient) {
    if (!$send("RCPT TO:<$recipient>")) {
      fclose($fp);
      $errorMessage = "Failed to send RCPT TO command";
      return false;
    }
    if (!$expect([250,251])) {
      fclose($fp);
      $errorMessage = "RCPT TO failed: $lastResponse";
      return false;
    }
  }
  if (!$send("DATA")) { 
    fclose($fp); 
    $errorMessage = "Failed to send DATA command";
    return false;
  }
  if (!$expect([354])) { 
    fclose($fp); 
    $errorMessage = "DATA command failed: $lastResponse";
    return false;
  }

  // Headers
  $date = date('r');
  $headers = [];
  $headers[] = "Date: $date";
  $headers[] = "From: ".mb_encode_mimeheader($fromName)." <{$fromEmail}>";
  $headers[] = "To: ".implode(', ', array_map(
    static fn($recipient) => mb_encode_mimeheader($toName)." <{$recipient}>", $recipients
  ));
  $headers[] = "Subject: ".mb_encode_mimeheader($subject);
  if ($replyTo !== '') {
    $headers[] = "Reply-To: <{$replyTo}>";
  }
  $headers[] = "MIME-Version: 1.0";
  $headers[] = "Content-Type: text/html; charset=UTF-8";
  $headers[] = "Content-Transfer-Encoding: 8bit";

  // Normalize newlines and dot-stuffing
  $body = preg_replace("/\r\n|\r|\n/", "\r\n", $html);
  $body = preg_replace("/^\./m", "..", $body);

  $data = implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.";
  if (!$send($data)) {
    fclose($fp);
    $errorMessage = "Failed to send email data";
    return false;
  }
  if (!$expect([250])) { 
    fclose($fp); 
    $errorMessage = "Email data transmission failed: $lastResponse";
    return false;
  }

  $send("QUIT");
  fclose($fp);
  return true;
}

/**
 * Convenience wrapper with logging. Returns true/false. Pass $smtp (an
 * override array) to send through a different SMTP server instead of the
 * global config, and/or $replyTo to set a Reply-To header — the two are
 * independent.
 */
function send_email(string $to, string $subject, string $html, string $toName = '', ?array $smtp = null, string $replyTo = ''): bool {
  if ($toName === '') $toName = $to;

  $errorMessage = '';
  $success = send_email_with_error($to, $subject, $html, $toName, $errorMessage, $smtp, $replyTo);
  
  // Log the email attempt
  $ctx = UserContext::getLoggedInUserContext();
  EmailLog::log($ctx, $to, $toName, $subject, $html, $success, $success ? null : $errorMessage);
  
  return $success;
}

function send_verification_email(string $email, string $token, string $firstName = ''): bool {
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $verifyUrl = $scheme . '://' . $host . '/verify_email.php?token=' . urlencode($token);
  
  $siteTitle = Settings::siteTitle();
  $name = $firstName ? htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') : htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
  
  $html = '<p>Hello ' . $name . ',</p>'
        . '<p>Please verify your email to activate your account for ' . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . '.</p>'
        . '<p><a href="' . htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8') . '</a></p>'
        . '<p>After verifying, you will be prompted to set your password.</p>';
  
  return send_email($email, 'Verify your ' . $siteTitle . ' account', $html, $name);
}

function send_password_reset_email(string $email, string $token, string $firstName = ''): bool {
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $resetUrl = $scheme . '://' . $host . '/reset_password.php?token=' . urlencode($token);
  
  $siteTitle = Settings::siteTitle();
  $name = $firstName ? htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') : htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
  
  $html = '<p>Hello ' . $name . ',</p>'
        . '<p>You requested a password reset for your ' . htmlspecialchars($siteTitle, ENT_QUOTES, 'UTF-8') . ' account.</p>'
        . '<p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '</a></p>'
        . '<p>This link will expire in 30 minutes. If you did not request this reset, you can safely ignore this email.</p>';
  
  return send_email($email, 'Reset your ' . $siteTitle . ' password', $html, $name);
}

/**
 * Confirmation for a public registration-form submission (a lead): the
 * thank-you copy plus a full review of what the family entered. $lead and
 * $students are the freshly created leads/lead_students rows; $quoteLines is
 * the frozen quote ([['label','amount_cents'],...]).
 */
function send_lead_registration_email(array $lead, array $students, array $quoteLines): bool {
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
  $dollars = fn(int $cents) => '$' . number_format($cents / 100, 2);

  $semesterLabel = '';
  if (!empty($lead['season']) && !empty($lead['year'])) {
    $semesterLabel = ' for the ' . ucfirst((string)$lead['season']) . ' ' . $lead['year'] . ' term';
  }

  $studentRows = '';
  foreach ($students as $student) {
    $detail = $e($student['instrument']) . ', ' . (int)$student['lesson_length_minutes'] . '-minute lessons';
    if (!empty($student['guitar_ensemble'])) {
      $detail .= ' + Guitar Ensemble';
    }
    $studentRows .= '<li>' . $e($student['first_name'] . ' ' . $student['last_name'])
      . (!empty($student['class_of']) ? ' (Class of ' . (int)$student['class_of'] . ')' : '')
      . ' — ' . $detail . '</li>';
  }

  $quoteRows = '';
  foreach ($quoteLines as $line) {
    $quoteRows .= '<tr><td style="padding:2px 12px 2px 0;">' . $e($line['label']) . '</td>'
      . '<td style="text-align:right;">' . $dollars((int)$line['amount_cents']) . '</td></tr>';
  }
  $quoteRows .= '<tr><td style="padding:6px 12px 2px 0;font-weight:bold;">Total</td>'
    . '<td style="text-align:right;font-weight:bold;">' . $dollars((int)$lead['amount_quoted_cents']) . '</td></tr>';
  if ((int)$lead['amount_due_now_cents'] !== (int)$lead['amount_quoted_cents']) {
    $quoteRows .= '<tr><td style="padding:2px 12px 2px 0;">Due today (installment plan)</td>'
      . '<td style="text-align:right;">' . $dollars((int)$lead['amount_due_now_cents']) . '</td></tr>';
  }

  $days = json_decode((string)($lead['preferred_days'] ?? '[]'), true) ?: [];
  $blocks = json_decode((string)($lead['availability_blocks'] ?? '[]'), true) ?: [];

  // Inline hex, not a CSS variable: mail clients don't resolve custom
  // properties. #00132A is the portal's navy (www/styles.css :root).
  $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#00132A;">'
    . '<p>Hello ' . $e($lead['parent_first_name']) . ',</p>'
    . '<p>Thank you for ' . (!empty($lead['reregistering_family_user_id']) ? 're-registering' : 'registering') . $semesterLabel . ' at the Bronx Conservatory of Music! '
    . 'Our team is reviewing your submission and confirming your lesson time(s). '
    . 'You will hear back from us within 48 hours with confirmation of your schedule.</p>'
    . '<p>Any questions? Please reach out via email or phone at info@bronxconservatory.org or '
    . $e(Settings::contactPhone()) . '. '
    . 'Thank you and we can\'t wait to make music together!</p>'
    . '<p><strong>Students</strong></p><ul>' . $studentRows . '</ul>'
    . '<p><strong>Scheduling preferences</strong><br>'
    . 'Location: ' . $e($lead['location_preference'] ?: 'No preference') . '<br>'
    . 'Days: ' . $e($days ? implode(', ', $days) : '—') . '<br>'
    . 'Times: ' . $e($blocks ? implode(', ', $blocks) : '—')
    . (trim((string)($lead['scheduling_notes'] ?? '')) !== '' ? '<br>Notes: ' . $e($lead['scheduling_notes']) : '')
    . '</p>'
    . '<p><strong>Tuition &amp; fees</strong></p>'
    . '<table style="border-collapse:collapse;">' . $quoteRows . '</table>'
    . '<p>Payment: ' . (!empty($lead['installment_plan'])
        ? 'installment plan — fees and 50% of tuition now, the remainder due by week 4 of the semester.'
        : 'full tuition and fees.') . '</p>'
    . '<p>— The Bronx Conservatory of Music</p>'
    . '</div>';

  return send_email(
    (string)$lead['email'],
    !empty($lead['reregistering_family_user_id'])
      ? 'Your Bronx Conservatory of Music re-registration' : 'Welcome to the Bronx Conservatory of Music!',
    $html,
    trim($lead['parent_first_name'] . ' ' . $lead['parent_last_name'])
  );
}

/**
 * The two emails a completed information request sends. Both are rendered from
 * admin-editable templates (Admin > Email Templates), so staff can reword them
 * without a deploy. Each returns false rather than throwing when the template
 * row is missing or the recipient is unset — the lead is already saved, and
 * losing it over an email would be the worse outcome.
 */
function send_inquiry_confirmation_email(array $lead, array $leadStudent): bool {
  require_once __DIR__ . '/lib/EmailTemplateManagement.php';

  $to = trim((string)($lead['email'] ?? ''));
  if ($to === '') return false;

  $rendered = EmailTemplateManagement::render(
    EmailTemplateManagement::KEY_INQUIRY_FAMILY,
    EmailTemplateManagement::inquiryVariables($lead, $leadStudent)
  );
  if ($rendered === null) return false;

  return send_email(
    $to,
    $rendered['subject'],
    $rendered['body_html'],
    trim(($lead['parent_first_name'] ?? '') . ' ' . ($lead['parent_last_name'] ?? ''))
  );
}

// Reply-To is the family's own address, so staff can answer straight from the
// notification instead of copying the address out of the portal.
function send_inquiry_staff_notification_email(array $lead, array $leadStudent): bool {
  require_once __DIR__ . '/lib/EmailTemplateManagement.php';

  $to = Settings::inquiryNotificationEmail();
  if ($to === '') return false;

  $rendered = EmailTemplateManagement::render(
    EmailTemplateManagement::KEY_INQUIRY_STAFF,
    EmailTemplateManagement::inquiryVariables($lead, $leadStudent)
  );
  if ($rendered === null) return false;

  return send_email($to, $rendered['subject'], $rendered['body_html'], '', null, trim((string)($lead['email'] ?? '')));
}
