<?php
declare(strict_types=1);
// GET /api/parents/get_parent.php — One parent: details, their children with instruments and what each owes, the family balance, and their parent credit.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $user = ApiViews::needUser($p['id'], 'Parent');
    if (!$ctx->admin && $ctx->id !== $p['id']) {
        throw new ForbiddenException('A family\'s page is for admins and that parent.');
    }
    $balances = Billing::balancesForParentChildren($p['id']);
    return [
        'parent' => ApiSerialize::user($user),
        'children' => array_map(fn(array $c) => ApiSerialize::person($c) + ['balance_cents' => $balances[(int)$c['id']] ?? 0], StudentTeacherManagement::childrenOfParent($p['id'])),
        'family_balance_cents' => Billing::balanceForParentCents($p['id']),
        'parent_credit_cents' => Billing::parentCreditBalanceCents($p['id']),
    ];
});
