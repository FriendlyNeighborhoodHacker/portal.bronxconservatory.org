<?php
declare(strict_types=1);
// GET /api/meta/get_site_info.php — About this copy of the portal: its title, URL and time zone, today's date, the current semester and the one registration is open for, whether this...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = SemesterManagement::resolveDefaultSemester();
    $registrationId = Settings::registrationSemesterId();
    $registration = $registrationId ? SemesterManagement::find($registrationId) : null;
    $redirect = email_redirect_status();
    return [
        'site_title' => Settings::siteTitle(),
        'base_url' => Settings::absoluteUrl(''),
        'timezone' => Settings::timezone(),
        'today' => date('Y-m-d'),
        'now' => date('c'),
        // A DEV copy holds test data: nothing done here reaches real families.
        'dev_mode' => Application::isDevSite(),
        'email' => [
            // When redirected, every email the portal sends goes to a test inbox instead of its recipient.
            'redirected' => (bool)$redirect['on'],
            'redirect_to' => $ctx->admin ? ($redirect['to_list'] ?: null) : null,
            'delivered_normally_to' => $ctx->admin ? ($redirect['allowlist'] ?: null) : null,
        ],
        'current_semester' => $current ? ApiSerialize::semester($current) : null,
        'registration_open_for' => $registration ? ApiSerialize::semester($registration) : null,
        'contact_phone' => Settings::contactPhone(),
        'api_version' => Api::VERSION,
    ];
});
