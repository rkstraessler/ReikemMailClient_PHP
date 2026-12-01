<?php
declare(strict_types=1);

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['config'] ?? '') !== 'email'
    || ($_POST['auth_key'] ?? '') !== 'fixture-auth' || ($_POST['adapter_key'] ?? '') !== 'fixture-adapter') {
    http_response_code(401);
    echo json_encode(['status' => 401, 'data' => ['success' => false]]);
    return;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$rows = [];
foreach (array_keys($_POST['recipients'] ?? []) as $index => $email) {
    $rows[] = ['queueId' => 101 + $index, 'status' => $path === '/rejected' && $index === 0 ? 'rejected' : 'filtering'];
}
$rows[0]['fixture'] = [
    'recipients' => $_POST['recipients'] ?? [], 'reply_to' => $_POST['reply_to'] ?? [],
    'filter_context' => $_POST['filter_context'] ?? null, 'content' => $_POST['content'] ?? '',
    'attachments' => $_FILES['attachments']['name'] ?? [],
];
if ($path === '/rejected') {
    // The HTTP request succeeds even though one of the recipients was rejected.
    $rows[0]['status'] = 'rejected';
}
echo json_encode(['status' => 200, 'data' => ['success' => true,
    'queueIds' => array_column($rows, 'queueId'), 'statuses' => $rows]], JSON_THROW_ON_ERROR);
