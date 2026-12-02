<?php
declare(strict_types=1);
// GET /api/billing/get_family_balance.php — A parent's family account: what each child owes (oldest debt first), the family total, and the parent credit with its history.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::needUser($p['parent_user_id'], 'Parent');
    if (!$ctx->admin && $ctx->id !== $p['parent_user_id']) {
        throw new ForbiddenException('A family\'s account is for admins and that parent.');
    }
    return [
        'parent_user_id' => $p['parent_user_id'],
        'family_balance_cents' => Billing::balanceForParentCents($p['parent_user_id']),
        'children_owing' => array_map(fn(array $row) => array_diff_key($row, ['oldest_start_date' => 1]), Billing::outstandingByChildForParent($p['parent_user_id'])),
        'parent_credit_cents' => Billing::parentCreditBalanceCents($p['parent_user_id']),
        'parent_credit_entries' => ApiSerialize::list(Billing::parentCreditEntries($p['parent_user_id']), [ApiSerialize::class, 'parentCreditEntry']),
    ];
});
