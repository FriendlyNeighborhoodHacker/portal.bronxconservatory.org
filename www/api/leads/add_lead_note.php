<?php
declare(strict_types=1);
// POST /api/leads/add_lead_note.php — Add a staff note to a lead, optionally moving its status in the same save (new, contacted, scheduled, declined).
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $noteId = LeadManagement::addLeadNote($ctx, $p['id'], $p['body'] ?? '', ($p['status'] ?? '') !== '' ? $p['status'] : null);
    return ['note_id' => $noteId, 'status' => (string)LeadManagement::findLead($p['id'])['status'],
            'notes' => ApiSerialize::list(LeadManagement::notesForLead($p['id']), [ApiSerialize::class, 'staffNote'])];
});
