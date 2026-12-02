<?php
declare(strict_types=1);
// GET /api/leads/list_leads.php — The leads queue, newest first: families from the public Register form (source registration: quoted, maybe paid) and the Request Information form (s...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $status = $p['status'] ?? '';
    $filters = ['source' => $p['source'] ?? ''];
    if ($status === '' || $status === 'active') {
        $filters['statuses'] = LeadManagement::ACTIVE_STATUSES;
    } elseif ($status !== 'all') {
        $filters['statuses'] = [$status];
    }
    $limit = min(200, $p['limit']);
    return ['leads' => ApiSerialize::list(LeadManagement::listLeads($filters, $limit, $p['offset']), [ApiSerialize::class, 'lead']),
            'total' => LeadManagement::countLeads($filters),
            'counts' => LeadManagement::statusCounts(['source' => $p['source'] ?? ''])];
});
