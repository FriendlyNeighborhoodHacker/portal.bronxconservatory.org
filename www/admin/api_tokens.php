<?php
// Admin > Maintenance > API Tokens: every API token on the site, whose it is
// and when it was last used, with Revoke (docs/api-spec.md §2.1). Developers
// only. Nobody makes a token for someone else: people make their own on
// Profile > API Access.
require_once __DIR__ . '/../partials.php';
require_once __DIR__ . '/../lib/ApiTokens.php';
Application::init();
require_developer();

$msg = $_SESSION['success'] ?? null;
$err = $_SESSION['error'] ?? null;
unset($_SESSION['success'], $_SESSION['error']);

$notReady = false;
$tokens = [];
try {
    $tokens = ApiTokens::listAll(UserContext::getLoggedInUserContext());
} catch (\PDOException $e) {
    $notReady = true;
}
$urlTokensAccepted = defined('MCP_ALLOW_URL_TOKEN') && MCP_ALLOW_URL_TOKEN === true;
$when = fn(?string $datetime): string => $datetime ? date('M j, Y g:i a', strtotime($datetime)) : '';

header_html('API Tokens');
?>
<div class="page-head">
  <h2>API Tokens</h2>
</div>
<p class="small">Every token that lets a program or an AI agent act as someone. People make their own on <a href="/profile/api_tokens.php">My Profile &gt; API Access</a>; here a developer can see them all and revoke any.
  Connector tokens (a token in the MCP address) are <strong><?= $urlTokensAccepted ? 'accepted' : 'not accepted' ?></strong> on this site (MCP_ALLOW_URL_TOKEN in config.local.php).</p>

<?php if ($msg): ?><p class="flash"><?=h($msg)?></p><?php endif; ?>
<?php if ($err): ?><p class="error"><?=h($err)?></p><?php endif; ?>

<div class="card">
  <?php if ($notReady): ?>
    <p>The API tables are not here yet: apply the pending <a href="/admin/migrations.php">database migration</a>.</p>
  <?php elseif (!$tokens): ?>
    <p class="small">Nobody has made a token.</p>
  <?php else: ?>
  <div style="overflow-x:auto;">
  <table class="list">
    <thead><tr><th>Whose</th><th>Name</th><th>Kind</th><th>Access</th><th>Made</th><th>Last used</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $token): ?>
      <tr<?= $token['is_active'] ? '' : ' style="opacity:.55;"' ?>>
        <td><a href="/admin/user_edit.php?id=<?=(int)$token['user_id']?>"><?=h(trim($token['first_name'] . ' ' . $token['last_name']))?></a>
            <?php if (empty($token['is_admin']) || !empty($token['is_deleted'])): ?><span class="small">(no longer able to use it)</span><?php endif; ?></td>
        <td><?=h($token['name'])?></td>
        <td class="small"><?= $token['kind'] === 'url' ? 'Connector' : 'Header' ?></td>
        <td class="small"><?=h(ApiTokens::describeScopes((string)$token['scopes']))?></td>
        <td class="small"><?=h($when($token['created_at']))?></td>
        <td class="small"><?= $token['last_used_at'] ? h($when($token['last_used_at'])) : 'Never' ?></td>
        <td class="small">
          <?php if ($token['revoked_at']): ?>Revoked <?=h($when($token['revoked_at']))?>
          <?php elseif (!$token['is_active']): ?>Expired <?=h($when($token['expires_at']))?>
          <?php else: ?>Active<?= $token['expires_at'] ? ', expires ' . h($when($token['expires_at'])) : ', no expiry' ?><?php endif; ?>
        </td>
        <td>
          <?php if ($token['is_active']): ?>
          <form method="post" action="/admin/api_tokens_eval.php" onsubmit="return confirm('Revoke this token? Whatever uses it stops working at once.');">
            <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="id" value="<?=(int)$token['id']?>">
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

<p class="small">What tokens did is in the <a href="/admin/activity_log.php?via=mcp">Activity Log</a> (filter by how the action arrived) and, call by call, in the API request log under <a href="/admin/l/index.php">Server Logs</a>.</p>

<?php footer_html(); ?>
