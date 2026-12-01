<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') {
    echo 'ready';
    return;
}
if ($path === '/redirect') {
    header('Location: /echo', true, 302);
    return;
}
if ($path === '/slow') {
    sleep(2);
}
if ($path === '/binary' || $path === '/binary-json') {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="fixture.bin"');
    echo $path === '/binary-json' ? '{"document":"a real JSON attachment"}' : "\x00fixture\xff\r\n";
    return;
}
if ($path === '/html-error') {
    http_response_code(502);
    echo '<html>PRIVATE_RAW_ERROR_BODY</html>';
    return;
}
if ($path === '/malformed') {
    echo '{PRIVATE_RAW_ERROR_BODY';
    return;
}
header('Content-Type: application/json');
$responses = require __DIR__ . '/responses.php';
if (isset($responses[$path])) {
    http_response_code($responses[$path]['status']);
    echo json_encode($responses[$path]);
    return;
}
$invalid = [
    '/scalar' => '"PRIVATE_RAW_ERROR_BODY"',
    '/list' => '[{"status":200,"data":{}}]',
    '/missing-data' => '{"status":200}',
    '/missing-status' => '{"data":{}}',
    '/invalid-status' => '{"status":"PRIVATE_RAW_ERROR_BODY","data":{}}',
    '/invalid-data' => '{"status":200,"data":"PRIVATE_RAW_ERROR_BODY"}',
];
if (isset($invalid[$path])) {
    echo $invalid[$path];
    return;
}
if (preg_match('~^/error(400|401|429|503)$~', (string)$path, $matches)) {
    $status = (int)$matches[1];
    http_response_code($status);
    echo json_encode(['status' => $status, 'data' => [
        'success' => false, 'queueIds' => [17], 'error' => 'fixture denial',
        'results' => [['index' => 9, 'queueId' => '19', 'status' => 'future_status',
            'rejection' => ['code' => 'future_reason', 'reason' => 'fixture reason']]],
    ]]);
    return;
}
$files = [];
foreach ($_FILES as $field => $upload) {
    foreach ((array)$upload['tmp_name'] as $index => $tmp) {
        $files[$field][$index] = [
            'name' => $upload['name'][$index],
            'type' => $upload['type'][$index],
            'error' => $upload['error'][$index],
            'content' => base64_encode((string)file_get_contents($tmp)),
        ];
    }
}
echo json_encode(['status' => 200, 'data' => [
    'post' => $_POST, 'files' => $files,
    'contentType' => $_SERVER['CONTENT_TYPE'] ?? null,
]]);
