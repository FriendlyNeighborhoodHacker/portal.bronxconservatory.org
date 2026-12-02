<?php
// Profile > API Access: a person's own API tokens (docs/api-spec.md §2).
// A token lets a program, or the person's AI agent, act as them, with their
// permissions. Making, renewing and revoking are handled by api_tokens_eval.php.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ApiTokens.php';
Application::init();
require_login();

$me = current_user();
$allowed = ApiTokens::mayHaveTokens($me);
$urlTokensAccepted = defined('MCP_ALLOW_URL_TOKEN') && MCP_ALLOW_URL_TOKEN === true;
$mcpUrl = Settings::absoluteUrl('/mcp/index.php');

$msg = $_SESSION['success'] ?? null;
$err = $_SESSION['error'] ?? null;
// Shown once, straight after a token is made: the only time it can be read.
$fresh = $_SESSION['api_token_new'] ?? null;
$old = $_SESSION['api_token_old'] ?? [];
unset($_SESSION['success'], $_SESSION['error'], $_SESSION['api_token_new'], $_SESSION['api_token_old']);

$tokens = [];
$notReady = false;
if ($allowed) {
    try {
        $tokens = ApiTokens::listForUser((int)$me['id']);
    } catch (\PDOException $e) {
        // The tables come with a migration; say so rather than fail.
        $notReady = true;
    }
}
$when = fn(?string $datetime): string => $datetime ? date('M j, Y', strtotime($datetime)) : '';

header_html('API Access');
?>
<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;">
  <h2>API Access</h2>
  <a class="button" href="/profile/">Back to My Profile</a>
</div>

<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<?php if (!$allowed): ?>
  <div class="card"><p>API access is for admins only at the moment.</p></div>
<?php elseif ($notReady): ?>
  <div class="card"><p>API access is not set up on this site yet: a database migration is pending (Admin &gt; Maintenance &gt; Database Migrations).</p></div>
<?php else: ?>

<?php if ($fresh): ?>
<div class="card" style="border:2px solid var(--color-primary);">
  <h3 style="margin-top:0;">Your new token: <?=h($fresh['name'])?></h3>
  <p><strong>Copy it now. It is shown only this once</strong> and cannot be looked up again; if it is lost, revoke it and make another.</p>
  <?php if ($fresh['kind'] === 'url'): ?>
    <p class="small">Paste this address into your AI app as the address of a custom connector (remote MCP server):</p>
    <textarea readonly rows="3" style="width:100%;font-family:monospace;" onclick="this.select()"><?=h($mcpUrl . '?token=' . $fresh['token'])?></textarea>
    <?php if (!$urlTokensAccepted): ?>
      <p class="error">This site is not accepting connector tokens right now (MCP_ALLOW_URL_TOKEN is off), so this address will not connect.</p>
    <?php endif; ?>
    <p class="small">Treat the whole address as a password: anyone who has it can act as you until it expires or you revoke it.</p>
  <?php else: ?>
    <textarea readonly rows="2" style="width:100%;font-family:monospace;" onclick="this.select()"><?=h($fresh['token'])?></textarea>
    <p class="small">A program sends it as the header <code>Authorization: Bearer &lt;token&gt;</code>. For Claude Code:</p>
    <textarea readonly rows="3" style="width:100%;font-family:monospace;" onclick="this.select()">claude mcp add --transport http bcm <?=h($mcpUrl)?> --header "Authorization: Bearer <?=h($fresh['token'])?>"</textarea>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
  <p>A token lets a program, or an AI agent you use, work in the portal <strong>as you</strong>: it can see and do what you can, and nothing more.
     Everything it does is recorded under your name, marked as done through the API.</p>
  <p class="small">The portal holds families' and children's details. An agent you connect reads them on the service that runs it, so give it no more access than the job needs.
     A read-only token cannot change anything.</p>
</div>

<div class="card">
  <h3 style="margin-top:0;">Make a token</h3>
  <form method="post" action="/profile/api_tokens_eval.php" class="stack">
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="action" value="create">
    <label>What is it for?
      <input type="text" name="name" maxlength="100" required placeholder="Claude connector" value="<?=h($old['name'] ?? '')?>">
    </label>
    <fieldset style="border:0;padding:0;margin:0;">
      <legend>What may it do?</legend>
      <label class="inline"><input type="radio" name="access" value="read" <?= ($old['access'] ?? 'read') !== 'full' ? 'checked' : '' ?>> Read only: it can look, and change nothing</label>
      <label class="inline"><input type="radio" name="access" value="full" <?= ($old['access'] ?? '') === 'full' ? 'checked' : '' ?>> Full access: everything you can do</label>
      <label class="inline" style="margin-top:6px;"><input type="checkbox" name="sql" value="1" <?= !empty($old['sql']) ? 'checked' : '' ?>> Also let a read-only token run read-only database queries (full access already can)</label>
    </fieldset>
    <fieldset style="border:0;padding:0;margin:0;">
      <legend>How will it be given to the program?</legend>
      <label class="inline"><input type="radio" name="kind" value="header" <?= ($old['kind'] ?? 'header') !== 'url' ? 'checked' : '' ?>> Header token: for a program that can send a header (Claude Code, Claude Desktop's config file)</label>
      <label class="inline"><input type="radio" name="kind" value="url" <?= ($old['kind'] ?? '') === 'url' ? 'checked' : '' ?>> Connector token: part of the address, for an app that can only be given a URL. It always expires<?= $urlTokensAccepted ? '' : ' (not accepted on this site right now)' ?></label>
    </fieldset>
    <label>How long should it last?
      <select name="days" style="width:auto;">
        <?php foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days', 365 => '1 year (header tokens only)', 0 => 'Until I revoke it (header tokens only)'] as $days => $label): ?>
          <option value="<?=(int)$days?>" <?= (int)($old['days'] ?? 30) === $days ? 'selected' : '' ?>><?=h($label)?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <div class="actions"><button class="primary" type="submit">Make token</button></div>
  </form>
</div>

<div class="card">
  <h3 style="margin-top:0;">Your tokens</h3>
  <?php if (!$tokens): ?>
    <p class="small">You have not made any.</p>
  <?php else: ?>
  <div style="overflow-x:auto;">
  <table class="list">
    <thead><tr><th>Name</th><th>Kind</th><th>Access</th><th>Made</th><th>Last used</th><th>Expires</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $token): ?>
      <tr<?= $token['is_active'] ? '' : ' style="opacity:.55;"' ?>>
        <td><?=h($token['name'])?></td>
        <td class="small"><?= $token['kind'] === 'url' ? 'Connector' : 'Header' ?></td>
        <td class="small"><?=h(ApiTokens::describeScopes((string)$token['scopes']))?></td>
        <td class="small"><?=h($when($token['created_at']))?></td>
        <td class="small"><?= $token['last_used_at'] ? h($when($token['last_used_at'])) : 'Never' ?></td>
        <td class="small">
          <?php if ($token['revoked_at']): ?>Revoked <?=h($when($token['revoked_at']))?>
          <?php elseif (!$token['is_active']): ?>Expired <?=h($when($token['expires_at']))?>
          <?php else: ?><?= $token['expires_at'] ? h($when($token['expires_at'])) : 'Never' ?><?php endif; ?>
        </td>
        <td style="white-space:nowrap;">
          <?php if (!$token['revoked_at']): ?>
          <form method="post" action="/profile/api_tokens_eval.php" style="display:inline;" onsubmit="return confirm('Make a new token to replace this one? The old one stops working at once.');">
            <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="renew"><input type="hidden" name="id" value="<?=(int)$token['id']?>">
            <button type="submit">Renew</button>
          </form>
          <?php endif; ?>
          <?php if ($token['is_active']): ?>
          <form method="post" action="/profile/api_tokens_eval.php" style="display:inline;" onsubmit="return confirm('Revoke this token? Whatever uses it stops working at once.');">
            <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?=(int)$token['id']?>">
            <button type="submit">Revoke</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php footer_html(); ?>
