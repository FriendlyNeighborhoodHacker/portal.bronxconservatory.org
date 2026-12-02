<?php
declare(strict_types=1);
// GET /api/leads/get_lead.php — One lead: the family, its students, what they asked for, the quote they were given and any payment held on it, and the staff notes.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $lead = ApiViews::need(LeadManagement::findLead($p['id']), 'Lead');
    return ['lead' => ApiSerialize::lead($lead + ['students' => LeadManagement::studentsForLead($p['id'])]),
            'notes' => ApiSerialize::list(LeadManagement::notesForLead($p['id']), [ApiSerialize::class, 'staffNote'])];
});
