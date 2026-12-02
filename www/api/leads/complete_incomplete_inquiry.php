<?php
declare(strict_types=1);
// POST /api/leads/complete_incomplete_inquiry.php — Finish an uncompleted Request Information form on the family's behalf, making it a lead: give the student (name, age, new or continuing, instrument...
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $current = ApiViews::need(InquiryManagement::find($p['id']), 'Uncompleted form');
    [$contact, $address] = ApiViews::inquiryContactAndAddress($current, $p);
    $student = ['first_name' => $p['student_first_name'], 'last_name' => $p['student_last_name'], 'age' => $p['student_age'],
                'enrollment_status' => $p['enrollment_status'], 'instruments_of_interest' => $p['instruments_of_interest'],
                'instruments_other' => $p['instruments_other'] ?? ''];
    $details = ['semester_label' => $p['semester_label'] ?? '', 'owned_instruments' => $p['owned_instruments'] ?? [],
                'owned_instruments_other' => $p['owned_instruments_other'] ?? '', 'music_background' => $p['music_background'] ?? '',
                'theory_program_interest' => $p['theory_program_interest'] ?? '', 'theory_knowledge' => $p['theory_knowledge'] ?? '',
                'referral_source' => $p['referral_source'] ?? '', 'comments' => $p['comments'] ?? ''];
    $leadId = InquiryManagement::completeAsLead($ctx, $p['id'], $contact, $address, $student, $details, Settings::inquirySemesterOptions());
    return ['lead' => ApiSerialize::lead(LeadManagement::findLead($leadId) + ['students' => LeadManagement::studentsForLead($leadId)]),
            'term_choices' => Settings::inquirySemesterOptions()];
});
