<?php
declare(strict_types=1);

// RKMail response shapes: statuses are separate from the pipeline result,
// and rejection details are keyed by recipient address.
$rejected = ['queueId' => 103, 'messageId' => '103', 'smtpMessageId' => '7.103@mail.example.net', 'status' => 'rejected'];
$review = ['queueId' => 104, 'messageId' => '104', 'smtpMessageId' => '7.104@mail.example.net', 'status' => 'review'];
$filtering = ['queueId' => 102, 'messageId' => '102', 'smtpMessageId' => '7.102@mail.example.net', 'status' => 'filtering'];
$queued = ['queueId' => 101, 'messageId' => '101', 'smtpMessageId' => '7.101@mail.example.net', 'status' => 'queued'];
$rejection = ['status' => 'rejected', 'code' => 'recipient_domain_no_mail',
    'reason' => 'Fixture domain does not accept mail', 'filter' => 'RecipientDomainDnsFilter'];
$quarantine = ['status' => 'review', 'code' => 'recipient_dns_unavailable',
    'reason' => 'Fixture DNS temporarily unavailable', 'filter' => 'RecipientDomainDnsFilter'];
$filters = ['filtered' => 2, 'reasons' => [$rejection['reason'], $quarantine['reason']],
    'rejections' => ['rejected@example.org' => $rejection, 'review@example.org' => $quarantine]];
$singleRejection = ['filtered' => 1, 'reasons' => [$rejection['reason']],
    'rejections' => ['rejected@example.org' => $rejection]];
$emptyFilters = ['filtered' => 0, 'reasons' => [], 'rejections' => []];
$aiResult = ['decision' => 'allow', 'reason_code' => 'legitimate', 'confidence' => 0.97,
    'reason' => 'Fixture AI explanation', 'model' => 'fixture-model:8b-q4_K_M',
    'model_display_name' => 'Fixture model 8B', 'prompt_version' => 'fixture-v1',
    'prompt_hash' => str_repeat('a', 64), 'future_field' => ['retained' => true]];
$outbound = [];
foreach (['filtering', 'queued', 'review', 'rejected', 'sent', 'failed', 'preparing', 'sending'] as $index => $status) {
    $id = 201 + $index;
    $details = ['filter_context' => 'Fixture form context', 'pipeline' => $emptyFilters];
    if ($status === 'filtering') {
        $details['ai'] = ['attempt' => 4, 'last_error_at' => '2026-10-27 10:00:00',
            'retry' => ['pending' => true, 'attempt' => 4, 'next_attempt_at' => '2026-10-27 10:02:00',
                'delay_seconds' => 120, 'http_status' => 429, 'retry_after_seconds' => 120]];
    } elseif ($status === 'review') {
        $details['ai'] = ['skipped' => true, 'reason_code' => 'input_too_long', 'attempt' => 1];
    } elseif ($status === 'rejected') {
        $details['pipeline'] = $singleRejection;
    } elseif (in_array($status, ['queued', 'sent', 'sending'], true)) {
        $details['ai'] = ['result' => $aiResult, 'evaluated_at' => '2026-10-26 10:00:00', 'attempt' => 1];
    }
    $outbound[] = [
        'queueId' => $id, 'messageId' => (string)$id, 'smtpMessageId' => '7.' . $id . '@mail.example.net',
        'recipient' => 'history@example.org', 'regard' => 'History fixture',
        'content' => '<p>Original history HTML</p>', 'status' => $status,
        'sent' => $status === 'sent' ? 1 : 0,
        'rejectionCode' => $status === 'review' ? 'ai_input_too_long' : ($status === 'rejected' ? 'recipient_domain_no_mail' : null),
        'rejectionReason' => in_array($status, ['review', 'rejected'], true) ? 'Fixture explanation' : null,
        'filteredAt' => in_array($status, ['queued', 'review', 'rejected', 'sent', 'sending'], true) ? '2026-10-26 10:00:00' : null,
        'filterNextAttemptAt' => $status === 'filtering' ? '2026-10-27 10:02:00' : null,
        'filterDetails' => $status === 'failed' ? [] : $details,
        'attachments' => [], 'responses' => [],
    ];
}
return [
    '/normal-mixed' => ['status' => 200, 'data' => [
        'success' => true, 'queueIds' => [102, 103, 104], 'messageIds' => ['102', '103', '104'],
        'smtpMessageIds' => ['7.102@mail.example.net', '7.103@mail.example.net', '7.104@mail.example.net'],
        'statuses' => [$filtering, $rejected, $review], 'results' => $filters, 'filters' => $filters,
    ]],
    '/normal-queued' => ['status' => 200, 'data' => [
        'success' => true, 'queueIds' => [101], 'messageIds' => ['101'], 'smtpMessageIds' => ['7.101@mail.example.net'],
        'statuses' => [$queued], 'results' => $emptyFilters, 'filters' => $emptyFilters,
    ]],
    '/normal-rejected' => ['status' => 400, 'data' => [
        'success' => false, 'queueIds' => [103], 'messageIds' => ['103'], 'smtpMessageIds' => ['7.103@mail.example.net'],
        'statuses' => [$rejected], 'results' => $singleRejection, 'filters' => $singleRejection,
    ]],
    '/batch-mixed' => ['status' => 200, 'data' => [
        'success' => true, 'queueIds' => [102, 103], 'logs' => ['error' => []],
        'results' => [
            ['index' => 0, 'success' => true, 'filters' => $emptyFilters] + $filtering,
            ['index' => 1, 'success' => false, 'filters' => $singleRejection] + $rejected,
            ['index' => 2, 'success' => false, 'errors' => ['Fixture invalid recipient']],
        ],
    ]],
    '/middleware401' => ['status' => 401, 'data' => ['error' => 'Fixture invalid access key']],
    '/legacy-history' => ['status' => 200, 'data' => [
        'success' => true, 'history' => ['Outbound' => [[
            'queueId' => 17, 'messageId' => '17', 'smtpMessageId' => '7.17@mail.example.net',
            'recipient' => 'legacy@example.org', 'sent' => 1, 'attachments' => [], 'responses' => [],
        ]], 'Inbound' => []],
    ]],
    '/ai-unavailable-history' => ['status' => 200, 'data' => [
        'success' => true, 'history' => ['Outbound' => [
            ['queueId' => 301, 'status' => 'filtering', 'rejectionCode' => null, 'rejectionReason' => null,
                'filterDetails' => ['ai' => ['attempt' => 1, 'last_error_at' => '2026-10-26 10:00:00']]],
            ['queueId' => 302, 'status' => 'review', 'rejectionCode' => 'ai_unavailable',
                'rejectionReason' => 'Fixture AI unavailable; manual review required', 'filterDetails' => ['ai' => ['attempt' => 3]]],
            ['queueId' => 303, 'status' => 'review', 'rejectionCode' => 'ai_project_disabled',
                'rejectionReason' => 'Fixture project AI opt-in disabled',
                'filterDetails' => ['ai' => ['skipped' => true, 'reason_code' => 'project_disabled', 'project_ai_enabled' => false]]],
        ], 'Inbound' => []],
    ]],
    '/history' => ['status' => 200, 'data' => [
        'success' => true, 'filters' => ['from' => null, 'to' => null, 'messageIds' => array_column($outbound, 'queueId')],
        'history' => ['Outbound' => $outbound, 'Inbound' => []],
    ]],
];
