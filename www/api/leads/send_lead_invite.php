<?php
declare(strict_types=1);
// POST /api/leads/send_lead_invite.php — Send a converted lead's parent the "set your password" email, giving them a login.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $lead = ApiViews::need(LeadManagement::findLead($p['id']), 'Lead');
    if (empty($lead['converted_parent_user_id'])) {
        throw new InvalidArgumentException('Convert the lead first — there is no parent account to invite yet.');
    }
    UserManagement::sendAccountInvite($ctx, (int)$lead['converted_parent_user_id']);
    return ['sent_to' => (string)UserManagement::findById((int)$lead['converted_parent_user_id'])['email'], 'what' => 'The "set your password" email.'];
});
