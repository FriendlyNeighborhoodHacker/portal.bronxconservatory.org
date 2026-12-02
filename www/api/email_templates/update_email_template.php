<?php
declare(strict_types=1);
// POST /api/email_templates/update_email_template.php — Change the wording of an email the portal sends to families or staff.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    ApiViews::need(EmailTemplateManagement::find($p['key']), 'Email template');
    EmailTemplateManagement::update($ctx, $p['key'], $p['subject'], $p['body_markdown']);
    return ['email_template' => ApiSerialize::emailTemplate(EmailTemplateManagement::find($p['key'])),
            // {{variables}} this wording uses that the portal does not supply: they will render empty.
            'unknown_variables' => EmailTemplateManagement::unknownPlaceholders($p['key'], $p['subject'], $p['body_markdown'])];
});
