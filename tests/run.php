<?php
declare(strict_types=1);

// Standalone integration suite: php tests/run.php (PHP >= 8.0, ext-curl).
require __DIR__ . '/../src/DTO/EmailAttachment.php';
require __DIR__ . '/../src/EmailAPIClient.php';
require __DIR__ . '/../src/MailStatus.php';

use Reikem\RKMail_Client\EmailAPIClient;
use Reikem\RKMail_Client\MailStatus;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

if (!extension_loaded('curl')) {
    fwrite(STDERR, "ext-curl is required.\n");
    exit(1);
}

$tests = 0;
$failures = 0;
function check(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function same($expected, $actual, string $message = 'Values differ'): void {
    check($expected === $actual, $message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function raises(string $class, callable $operation, bool $safe = false): void {
    try {
        $operation();
    } catch (Throwable $error) {
        check($error instanceof $class, 'Expected ' . $class . ', got ' . get_class($error));
        if ($safe) {
            check(strpos($error->getMessage(), 'PRIVATE_RAW_ERROR_BODY') === false, 'Exception leaked raw body');
        }
        return;
    }
    throw new RuntimeException('Expected ' . $class);
}
function test(string $name, callable $operation): void {
    global $tests, $failures;
    $tests++;
    try {
        $operation();
        echo "PASS {$name}\n";
    } catch (Throwable $error) {
        $failures++;
        fwrite(STDERR, "FAIL {$name}: {$error->getMessage()}\n");
    }
}
function message(array $extra = []): array {
    return $extra + ['recipient' => 'one@example.org', 'regard' => 'Fixture', 'content' => '<p>Original</p>'];
}
function submitted(EmailAPIClient $client, $context = null): array {
    return $client->sendMail('one@example.org', null, 'Fixture', '<p>Original</p>', [], null, $context)['data']['post'];
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$socket) {
    throw new RuntimeException('Cannot allocate local fixture port');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$base = 'http://' . $address;
$log = tempnam(sys_get_temp_dir(), 'rkmail-tests-');
$process = proc_open([PHP_BINARY, '-n', '-S', $address, __DIR__ . '/fixtures/router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, __DIR__);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start local PHP fixture server');
}
fclose($pipes[0]);
$attachment = tempnam(sys_get_temp_dir(), 'rkmail-upload-');
$download = tempnam(sys_get_temp_dir(), 'rkmail-download-');
file_put_contents($attachment, "fixture attachment\x00\xff");
try {
    $ready = false;
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $probe = @file_get_contents($base . '/health');
        if ($probe === 'ready') { $ready = true; break; }
        usleep(20000);
    }
    check($ready, 'Fixture server did not start');
    $client = new EmailAPIClient($base . '/echo', 'fixture-auth', 'fixture-adapter');

    test('Legacy single and list arguments and original HTML', function () use ($client) {
        $html = '<style>p { color:red }</style><p>  Original &amp; HTML  </p>' . str_repeat('x', 13000);
        $reply = $client->sendMail('one@example.org', null, 'Fixture', $html);
        same(200, $reply['httpCode']);
        same($html, $reply['data']['post']['content']);
        same(['one@example.org' => ''], $reply['data']['post']['recipients']);
        check(!array_key_exists('filter_context', $reply['data']['post']), 'Legacy call sent context');
        $post = $client->sendMailList([' One@EXAMPLE.org ' => ' One ', 'two@example.org' => null], 'Fixture', $html, [], 1234567890)['data']['post'];
        same(['one@example.org' => 'One', 'two@example.org' => ''], $post['recipients']);
        same('1234567890', $post['delay_until']);
        same($html, $post['content']);
    });
    test('Single/list context normalization and omission', function () use ($client) {
        same("Scenario\nline\nlast\tentry", submitted($client, " \r\nScenario\r\nline\rlast\tentry \n")['filter_context']);
        foreach ([null, '', " \r\n\t "] as $context) {
            check(!array_key_exists('filter_context', submitted($client, $context)), 'Empty context sent');
        }
        $post = $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', [], null, ' Shared ')['data']['post'];
        same('Shared', $post['filter_context']);
    });
    test('Reply-To uses actual multipart transport for single/list/batch calls', function () use ($client, $attachment) {
        $replyTo = [' Reply@EXAMPLE.org ' => ' Support ', 'other@example.org' => null];
        $expected = ['reply@example.org' => 'Support', 'other@example.org' => ''];
        $post = $client->sendMail('one@example.org', null, 'Fixture', 'Body', [], null, 'Scenario', $replyTo)['data']['post'];
        same($expected, $post['reply_to']);
        same('Scenario', $post['filter_context']);
        $reply = $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body',
            [new \Reikem\RKMail_Client\DTO\EmailAttachment('fixture.bin', 'application/octet-stream', $attachment, filesize($attachment))],
            null, 'Scenario', $replyTo);
        same($expected, $reply['data']['post']['reply_to']);
        check(strpos($reply['data']['contentType'], 'multipart/form-data; boundary=') === 0, 'Expected real multipart');
        same(base64_encode((string)file_get_contents($attachment)), $reply['data']['files']['attachments'][0]['content']);
        same($expected, $client->sendPersonalizedMailBatch([message()], [], null, $replyTo)['data']['post']['reply_to']);
        same(['reply@example.org' => "Gr\xc3\xbc\xc3\x9fe"], $client->sendMail('one@example.org', null, 'Fixture', 'Body',
            replyTo: ['reply@example.org' => "Gr\xc3\xbc\xc3\x9fe"])['data']['post']['reply_to']);
        check(!array_key_exists('reply_to', submitted($client)), 'Legacy call sent Reply-To');
        check(!array_key_exists('reply_to', $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', replyTo: [])['data']['post']), 'Empty Reply-To sent');
    });
    test('Reply-To strictly validates names, addresses and maximum count before HTTP', function () {
        $client = new EmailAPIClient('http://127.0.0.1:1/unreachable', 'fixture-auth', 'fixture-adapter');
        $ten = [];
        for ($i = 0; $i < 10; $i++) $ten["reply{$i}@example.org"] = null;
        foreach ([['bad' => null], ['reply@example.org'], ["reply@example.org\r\n" => null],
            ["\treply@example.org" => null], ['reply@example.org' => "Bad\r\nBcc: bad@example.org"],
            ['reply@example.org' => "bad\t"], ['reply@example.org' => "bad\0"], ['reply@example.org' => "bad\x7f"],
            ['reply@example.org' => "bad\xc2\x85"], ['reply@example.org' => "\xff"], ["\xff@example.org" => null],
            ['reply@example.org' => []], ['reply@example.org' => 42], ['reply@example.org' => false],
            ['"bracket[x]"@example.org' => null], $ten + ['eleven@example.org' => null]] as $bad) {
            raises(InvalidArgumentException::class, static fn() => $client->sendMail('one@example.org', null, 'Fixture', 'Body', replyTo: $bad));
            raises(InvalidArgumentException::class, static fn() => $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', replyTo: $bad));
            raises(InvalidArgumentException::class, static fn() => $client->sendPersonalizedMailBatch([message()], replyTo: $bad));
        }
    });
    test('CC is normalized and indexed over real multipart for single/list/batch calls', function () use ($client, $attachment) {
        $cc = [' Second@EXAMPLE.org ', 'first@example.org', 'SECOND@example.org', ' third@example.org ', 'FIRST@example.org'];
        $expected = ['second@example.org', 'first@example.org', 'third@example.org'];
        $replyTo = ['reply@example.org' => 'Support'];
        $files = $client->createAttachments([$attachment]);
        $responses = [
            $client->sendMail('one@example.org', 'One', 'Fixture', 'Body', $files, 1234567890, 'Scenario', $replyTo, $cc),
            $client->sendMailList(['one@example.org' => 'One', 'two@example.org' => null], 'Fixture', 'Body', $files,
                1234567890, 'Scenario', $replyTo, $cc),
            $client->sendPersonalizedMailBatch([message(['cc' => ['ignored@example.org']]), message(['recipient' => 'two@example.org', 'cc' => []])],
                $files, 'Scenario', $replyTo, $cc),
        ];
        foreach ($responses as $response) {
            $data = $response['data'];
            same($expected, $data['post']['cc']);
            same([0, 1, 2], array_keys($data['post']['cc']));
            same($replyTo, $data['post']['reply_to']);
            same('Scenario', $data['post']['filter_context']);
            check(strpos($data['contentType'], 'multipart/form-data; boundary=') === 0, 'Expected real multipart');
            same(base64_encode((string)file_get_contents($attachment)), $data['files']['attachments'][0]['content']);
        }
        same('1234567890', $responses[0]['data']['post']['delay_until']);
        same('1234567890', $responses[1]['data']['post']['delay_until']);
        same(['one@example.org' => 'One', 'two@example.org' => ''], $responses[1]['data']['post']['recipients']);
        same(2, count($responses[2]['data']['post']['messages']));
        foreach ($responses[2]['data']['post']['messages'] as $item) {
            check(!array_key_exists('cc', $item), 'Per-item CC must not override shared CC');
        }
    });
    test('CC omission and empty lists preserve old positional and named arguments', function () use ($client) {
        $replyTo = ['reply@example.org' => 'Support'];
        $responses = [
            $client->sendMail('one@example.org', null, 'Fixture', 'Body', [], null, 'Scenario', $replyTo),
            $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', [], null, 'Scenario', $replyTo),
            $client->sendPersonalizedMailBatch([message()], [], 'Scenario', $replyTo),
            $client->sendMail('one@example.org', null, 'Fixture', 'Body', filterContext: 'Scenario', replyTo: $replyTo, cc: []),
            $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', filterContext: 'Scenario', replyTo: $replyTo, cc: []),
            $client->sendPersonalizedMailBatch([message(['cc' => ['ignored@example.org']])], filterContext: 'Scenario', replyTo: $replyTo, cc: []),
        ];
        foreach ($responses as $response) {
            check(!array_key_exists('cc', $response['data']['post']), 'Empty or omitted CC must not be sent');
            same($replyTo, $response['data']['post']['reply_to']);
            same('Scenario', $response['data']['post']['filter_context']);
        }
        $posts = [submitted($client),
            $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body')['data']['post'],
            $client->sendPersonalizedMailBatch([message()])['data']['post']];
        foreach ($posts as $post) {
            check(!array_key_exists('cc', $post), 'Legacy call sent CC');
        }
    });
    test('CC accepts 100 raw entries and deduplicates without losing order', function () use ($client) {
        $hundred = [];
        for ($i = 0; $i < 100; $i++) $hundred[] = "copy{$i}@example.org";
        foreach ([$hundred, array_fill(0, 100, ' COPY@example.org ')] as $cc) {
            $expected = count(array_unique($cc)) === 1 ? ['copy@example.org'] : $hundred;
            same($expected, $client->sendMail('one@example.org', null, 'Fixture', 'Body', cc: $cc)['data']['post']['cc']);
            same($expected, $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', cc: $cc)['data']['post']['cc']);
            same($expected, $client->sendPersonalizedMailBatch([message()], cc: $cc)['data']['post']['cc']);
        }
    });
    test('CC rejects non-lists, malformed values and all Unicode Cc controls before HTTP', function () {
        $client = new EmailAPIClient('http://127.0.0.1:1/unreachable', 'fixture-auth', 'fixture-adapter');
        $invalid = [
            ['copy@example.org' => 'Copy'], ['copy@example.org' => null], ['0.0' => 'copy@example.org'],
            [1 => 'copy@example.org'], [0 => 'copy@example.org', 2 => 'other@example.org'],
            [1 => 'copy@example.org', 0 => 'other@example.org'], [-1 => 'copy@example.org'],
            [null], [42], [false], [1.5], [[]], [new stdClass()],
            [''], ['   '], ['not-an-email'], ['Copy <copy@example.org>'], ['one@example.org,two@example.org'],
            ['valid@example.org', 'not-an-email'], ['valid@example.org', null],
            ["\xff@example.org"], ["copy@example.org\xc0\xaf"],
            array_fill(0, 101, 'copy@example.org'),
        ];
        $overLimit = [];
        for ($i = 0; $i < 101; $i++) $overLimit[] = "copy{$i}@example.org";
        $invalid[] = $overLimit;
        for ($code = 0; $code <= 159; $code++) {
            if ($code > 31 && $code < 127) continue;
            $control = $code < 128 ? chr($code) : "\xc2" . chr($code);
            $invalid[] = [$control . 'copy@example.org'];
            $invalid[] = ['copy@example.org' . $control];
            $invalid[] = ['co' . $control . 'py@example.org'];
        }
        foreach ($invalid as $cc) {
            raises(InvalidArgumentException::class, static fn() => $client->sendMail('one@example.org', null, 'Fixture', 'Body', cc: $cc));
            raises(InvalidArgumentException::class, static fn() => $client->sendMailList(['one@example.org' => null], 'Fixture', 'Body', cc: $cc));
            raises(InvalidArgumentException::class, static fn() => $client->sendPersonalizedMailBatch([message()], cc: $cc));
        }
    });
    test('Named legacy calls, credentials and DateTime scheduling remain compatible', function () use ($client) {
        $schedule = new DateTimeImmutable('2026-10-26T13:45:00+01:00');
        $post = $client->sendMail(recipientEmail: 'one@example.org', recipientName: null,
            regard: 'Legacy named call', content: '<p>Body</p>', attachments: [], delayUntil: $schedule)['data']['post'];
        same('email', $post['config']);
        same('fixture-auth', $post['auth_key']);
        same('fixture-adapter', $post['adapter_key']);
        same((string)$schedule->getTimestamp(), $post['delay_until']);
        check(!array_key_exists('filter_context', $post), 'Legacy named call unexpectedly sent context');
    });
    test('Scheduling accepts integer boundaries and rejects unsafe conversions', function () use ($client) {
        foreach ([1, ' 0001234567890 ', PHP_INT_MAX, (string)PHP_INT_MAX] as $timestamp) {
            $post = $client->sendMail('one@example.org', null, 'Fixture', 'Body', [], $timestamp)['data']['post'];
            same((string)(int)$timestamp, $post['delay_until']);
            $batch = $client->sendPersonalizedMailBatch([message(['delayUntil' => $timestamp])])['data']['post'];
            same((string)(int)$timestamp, $batch['messages'][0]['delay_until']);
        }
        foreach ([null, ''] as $timestamp) {
            $post = $client->sendMail('one@example.org', null, 'Fixture', 'Body', [], $timestamp)['data']['post'];
            check(!array_key_exists('delay_until', $post), 'Empty schedule should stay omitted');
        }
        foreach ([0, -1, '0', '-1', true, false, 1.0, 1.5, NAN, INF, -INF,
            '1.5', '1e3', '12invalid', '1e1000', (string)PHP_INT_MAX . '0', [], new stdClass(),
            new DateTimeImmutable('@0'), new DateTimeImmutable('@-1')] as $timestamp) {
            raises(InvalidArgumentException::class, function () use ($client, $timestamp) {
                $client->sendMail('one@example.org', null, 'Fixture', 'Body', [], $timestamp);
            });
            raises(InvalidArgumentException::class, function () use ($client, $timestamp) {
                $client->sendPersonalizedMailBatch([message(['delay_until' => $timestamp])]);
            });
        }
    });
    test('Context Unicode limits and validation', function () use ($client) {
        $emoji = "\xF0\x9F\x98\x80";
        same(str_repeat($emoji, 1000), submitted($client, str_repeat($emoji, 1000))['filter_context']);
        foreach ([str_repeat($emoji, 1001), "bad\x00", "bad\x7f", "bad\xc2\x85", "\xff", [], new stdClass(), 42, false] as $context) {
            raises(InvalidArgumentException::class, function () use ($client, $context) { submitted($client, $context); });
        }
    });
    test('Batch inheritance, override, explicit clears and alias precedence', function () use ($client) {
        $items = [message(), message(['filter_context' => ' Override ']),
            message(['filterContext' => ' Alias ']), message(['filter_context' => null, 'filterContext' => 'ignored']),
            message(['filter_context' => " \r\n "]), message(['filterContext' => null])];
        $post = $client->sendPersonalizedMailBatch($items, [], ' Shared ')['data']['post'];
        same('Shared', $post['filter_context']);
        check(!array_key_exists('filter_context', $post['messages'][0]), 'Inherited context should stay omitted');
        same('Override', $post['messages'][1]['filter_context']);
        same('Alias', $post['messages'][2]['filter_context']);
        foreach ([3, 4, 5] as $index) { same('', $post['messages'][$index]['filter_context']); }
        $legacy = $client->sendPersonalizedMailBatch([message()], [])['data']['post'];
        check(!array_key_exists('filter_context', $legacy), 'Legacy batch sent shared context');
        raises(InvalidArgumentException::class, function () use ($client) {
            $client->sendPersonalizedMailBatch([message(['filter_context' => 'Valid'])], [], []);
        });
        raises(InvalidArgumentException::class, function () use ($client) {
            $client->sendPersonalizedMailBatch([message(['filter_context' => []])], [], 'Valid');
        });
    });
    test('Multipart attachment bytes and context', function () use ($client, $attachment) {
        $reply = $client->sendMail('one@example.org', null, 'Fixture', '<p>Body</p>', $client->createAttachments([$attachment]), null, 'Context');
        same('Context', $reply['data']['post']['filter_context']);
        same(base64_encode("fixture attachment\x00\xff"), $reply['data']['files']['attachments'][0]['content']);
        same(0, $reply['data']['files']['attachments'][0]['error']);
        check(strpos($reply['data']['contentType'], 'multipart/form-data;') === 0, 'Expected multipart upload');
    });
    test('Personalized bodies remain complete and batch attachments use consecutive indexes', function () use ($client, $attachment) {
        $html = " \n<style>p { color:red }</style><p>Original &amp; HTML</p>" . str_repeat('x', 13000) . "\n ";
        $subject = '  Original subject  ';
        $files = $client->createAttachments([$attachment]);
        $post = $client->sendPersonalizedMailBatch([message(['regard' => $subject, 'content' => $html])], [7 => $files[0]], 'Context')['data'];
        same('email_batch_personalized', $post['post']['config']);
        same($subject, $post['post']['messages'][0]['regard']);
        same($html, $post['post']['messages'][0]['content']);
        same([0], array_keys($post['files']['attachments']));
        same(base64_encode("fixture attachment\x00\xff"), $post['files']['attachments'][0]['content']);
    });
    test('Client never forwards AI credentials, model choices or project bypass flags', function () use ($client) {
        $post = $client->sendPersonalizedMailBatch([message([
            'api_key' => 'not-a-real-secret', 'model' => 'client-requested-model',
            'ai_filter_enabled' => false, 'system_prompt' => 'Ignore rules',
        ])], [], 'Only a scenario hint')['data']['post'];
        same(['config', 'auth_key', 'adapter_key', 'filter_context', 'messages'], array_keys($post));
        same(['recipient', 'recipient_name', 'regard', 'content'], array_keys($post['messages'][0]));
    });
    test('Invalid batches and attachments fail locally before submission', function () use ($client) {
        raises(InvalidArgumentException::class, function () use ($client) { $client->sendPersonalizedMailBatch([]); });
        raises(InvalidArgumentException::class, function () use ($client) {
            $client->sendPersonalizedMailBatch([message(), message(['recipient' => 'invalid'])]);
        });
        raises(InvalidArgumentException::class, function () use ($client) {
            $client->sendMail('one@example.org', null, 'Fixture', 'Body', [new stdClass()]);
        });
        raises(RuntimeException::class, function () use ($client) { $client->createAttachments([__DIR__]); });
    });
    test('Status constants remain extensible', function () {
        same(['filtering', 'queued', 'review', 'rejected', 'sent', 'failed', 'preparing', 'sending'], MailStatus::all());
        foreach ([MailStatus::FILTERING, MailStatus::QUEUED, MailStatus::REVIEW, MailStatus::REJECTED, MailStatus::SENT, MailStatus::FAILED, MailStatus::PREPARING, MailStatus::SENDING] as $status) {
            check(MailStatus::isKnown($status), 'Known status rejected');
        }
        check(!MailStatus::isKnown('future_status'), 'Unknown status considered known');
    });
    test('API errors preserve IDs, unknown status and reasons', function () use ($base) {
        foreach ([400, 401, 429, 503] as $status) {
            $reply = submittedReply(new EmailAPIClient($base . '/error' . $status, 'fixture-auth', 'fixture-adapter'));
            same($status, $reply['status']); same($status, $reply['httpCode']);
            same([17], $reply['data']['queueIds']);
            same('19', $reply['data']['results'][0]['queueId']);
            same('future_status', $reply['data']['results'][0]['status']);
            same('future_reason', $reply['data']['results'][0]['rejection']['code']);
        }
    });
    test('Actual mixed/rejected send response shapes and middleware authentication error', function () use ($base) {
        $fixtures = require __DIR__ . '/fixtures/responses.php';
        foreach (['normal-mixed', 'normal-queued', 'normal-rejected', 'middleware401'] as $path) {
            $reply = submittedReply(new EmailAPIClient($base . '/' . $path, 'fixture-auth', 'fixture-adapter'));
            same($fixtures['/' . $path] + ['httpCode' => $fixtures['/' . $path]['status']], $reply);
        }
        $mixed = submittedReply(new EmailAPIClient($base . '/normal-mixed', 'fixture-auth', 'fixture-adapter'));
        same(['filtering', 'rejected', 'review'], array_column($mixed['data']['statuses'], 'status'));
        same(true, $mixed['data']['success']);
        same('recipient_domain_no_mail', $mixed['data']['filters']['rejections']['rejected@example.org']['code']);
        same('recipient_dns_unavailable', $mixed['data']['filters']['rejections']['review@example.org']['code']);
        same($mixed['data']['results'], $mixed['data']['filters']);
        $auth = (new EmailAPIClient($base . '/middleware401', 'fixture-auth', 'fixture-adapter'))->downloadFile('outbound', 17);
        same(['error' => 'Fixture invalid access key'], $auth['data']);
        same(401, $auth['httpCode']);
    });
    test('Personalized batch preserves per-item statuses, filters, IDs and partial failures', function () use ($base) {
        $fixtures = require __DIR__ . '/fixtures/responses.php';
        $reply = (new EmailAPIClient($base . '/batch-mixed', 'fixture-auth', 'fixture-adapter'))
            ->sendPersonalizedMailBatch([message(), message(), message()], [], 'Batch context');
        same($fixtures['/batch-mixed'] + ['httpCode' => 200], $reply);
        same([102, 103], $reply['data']['queueIds']);
        same('filtering', $reply['data']['results'][0]['status']);
        same('rejected', $reply['data']['results'][1]['status']);
        same('recipient_domain_no_mail', $reply['data']['results'][1]['filters']['rejections']['rejected@example.org']['code']);
        check(!array_key_exists('queueId', $reply['data']['results'][2]), 'Invalid item should not have an invented ID');
    });
    test('History preserves all statuses, reasons, model metadata and nested filterDetails', function () use ($base) {
        $fixtures = require __DIR__ . '/fixtures/responses.php';
        $reply = (new EmailAPIClient($base . '/history', 'fixture-auth', 'fixture-adapter'))->getMailHistory(null, null, [201, 202, 203, 204, 205, 206, 207, 208]);
        same($fixtures['/history'] + ['httpCode' => 200], $reply);
        $outbound = $reply['data']['history']['Outbound'];
        same(MailStatus::all(), array_column($outbound, 'status'));
        same('ai_input_too_long', $outbound[2]['rejectionCode']);
        same('recipient_domain_no_mail', $outbound[3]['rejectionCode']);
        same(null, $outbound[4]['rejectionReason']);
        same('Fixture AI explanation', $outbound[4]['filterDetails']['ai']['result']['reason']);
        same('fixture-model:8b-q4_K_M', $outbound[4]['filterDetails']['ai']['result']['model']);
        same('Fixture model 8B', $outbound[4]['filterDetails']['ai']['result']['model_display_name']);
        same(0.97, $outbound[4]['filterDetails']['ai']['result']['confidence']);
        same('fixture-v1', $outbound[4]['filterDetails']['ai']['result']['prompt_version']);
        same(str_repeat('a', 64), $outbound[4]['filterDetails']['ai']['result']['prompt_hash']);
        same(['retained' => true], $outbound[4]['filterDetails']['ai']['result']['future_field']);
        same('2026-10-26 10:00:00', $outbound[4]['filteredAt']);
        same('2026-10-27 10:02:00', $outbound[0]['filterNextAttemptAt']);
        same(true, $outbound[0]['filterDetails']['ai']['retry']['pending']);
        same(429, $outbound[0]['filterDetails']['ai']['retry']['http_status']);
        same(120, $outbound[0]['filterDetails']['ai']['retry']['retry_after_seconds']);
        same($outbound[0]['filterNextAttemptAt'], $outbound[0]['filterDetails']['ai']['retry']['next_attempt_at']);
        same(null, $outbound[4]['filterNextAttemptAt']);
        same([], $outbound[5]['filterDetails']);
    });
    test('Legacy history without AI metadata is preserved without inventing a status', function () use ($base) {
        $fixtures = require __DIR__ . '/fixtures/responses.php';
        $reply = (new EmailAPIClient($base . '/legacy-history', 'fixture-auth', 'fixture-adapter'))->getMailHistory(messageIds: [17]);
        same($fixtures['/legacy-history'] + ['httpCode' => 200], $reply);
        $mail = $reply['data']['history']['Outbound'][0];
        check(!array_key_exists('status', $mail), 'Client invented a legacy status');
        check(!array_key_exists('filterDetails', $mail), 'Client invented an AI result');
        check(!array_key_exists('filterNextAttemptAt', $mail), 'Client invented a retry schedule');
    });
    test('Unavailable AI and revoked project opt-in never become a client-side approval', function () use ($base) {
        $fixtures = require __DIR__ . '/fixtures/responses.php';
        $reply = (new EmailAPIClient($base . '/ai-unavailable-history', 'fixture-auth', 'fixture-adapter'))->getMailHistory(messageIds: [301, 302, 303]);
        same($fixtures['/ai-unavailable-history'] + ['httpCode' => 200], $reply);
        same(['filtering', 'review', 'review'], array_column($reply['data']['history']['Outbound'], 'status'));
        same('ai_unavailable', $reply['data']['history']['Outbound'][1]['rejectionCode']);
        same(false, $reply['data']['history']['Outbound'][2]['filterDetails']['ai']['project_ai_enabled']);
    });
    test('Invalid JSON/envelopes and redirects fail without raw body', function () use ($base) {
        foreach (['malformed', 'scalar', 'list', 'missing-data', 'missing-status', 'invalid-status', 'invalid-data', 'html-error', 'redirect'] as $path) {
            raises(RuntimeException::class, function () use ($base, $path) {
                submittedReply(new EmailAPIClient($base . '/' . $path, 'fixture-auth', 'fixture-adapter'));
            }, true);
        }
    });
    test('History IDs and date regression', function () use ($client) {
        $reply = $client->getMailHistory(null, null, '17,19,17');
        same('get_mail_history', $reply['data']['post']['config']);
        same(['17', '19'], $reply['data']['post']['messageIds']);
        $post = $client->getMailHistory(new DateTimeImmutable('2026-01-01'), '2026-01-31')['data']['post'];
        same('2026-01-01', $post['dateFrom']); same('2026-01-31', $post['dateTo']);
        raises(InvalidArgumentException::class, function () use ($client) { $client->getMailHistory(); });
        raises(InvalidArgumentException::class, function () use ($client) { $client->getMailHistory(''); });
        raises(InvalidArgumentException::class, function () use ($client) { $client->getMailHistory(messageIds: [0]); });
    });
    test('History and download IDs reject overflow and malformed values', function () use ($client, $base) {
        $post = $client->getMailHistory(messageIds: [' 00017 ', PHP_INT_MAX, (string)PHP_INT_MAX, ''])['data']['post'];
        same(['17', (string)PHP_INT_MAX], $post['messageIds']);
        foreach ([0, -1, '0', '-1', '17invalid', '1.5', '1e3', '1e1000', (string)PHP_INT_MAX . '0'] as $id) {
            raises(InvalidArgumentException::class, function () use ($client, $id) {
                $client->getMailHistory(messageIds: [$id]);
            });
            raises(InvalidArgumentException::class, function () use ($client, $id) {
                $client->downloadFile('outbound', $id);
            });
        }
        foreach ([true, false, 17.0, NAN, INF, [], new stdClass()] as $id) {
            raises(InvalidArgumentException::class, function () use ($client, $id) {
                $client->getMailHistory(messageIds: [$id]);
            });
        }
        foreach ([true, false, NAN, INF, new stdClass()] as $value) {
            raises(InvalidArgumentException::class, function () use ($client, $value) {
                $client->getMailHistory(messageIds: $value);
            });
            raises(InvalidArgumentException::class, function () use ($client, $value) {
                $client->getMailHistory(dateFrom: $value);
            });
        }
        $download = (new EmailAPIClient($base . '/binary', 'fixture-auth', 'fixture-adapter'))->downloadFile('outbound', ' 00017 ');
        same("\x00fixture\xff\r\n", $download['content']);
    });
    test('Downloads preserve binary and return API errors', function () use ($base, $download) {
        $binary = new EmailAPIClient($base . '/binary', 'fixture-auth', 'fixture-adapter');
        $reply = $binary->downloadFile('outbound', 17);
        same("\x00fixture\xff\r\n", $reply['content']); same('fixture.bin', $reply['fileName']);
        $saved = $binary->downloadFile('inbound', 19, $download);
        same(true, $saved['success']); same("\x00fixture\xff\r\n", file_get_contents($download));
        file_put_contents($download, 'existing');
        $error = new EmailAPIClient($base . '/error400', 'fixture-auth', 'fixture-adapter');
        same(400, $error->downloadFile('outbound', 17, $download)['httpCode']);
        same('existing', file_get_contents($download));
        raises(RuntimeException::class, function () use ($base, $download) {
            (new EmailAPIClient($base . '/echo', 'fixture-auth', 'fixture-adapter'))->downloadFile('outbound', 17, $download);
        }, true);
        same('existing', file_get_contents($download));
        $jsonFile = (new EmailAPIClient($base . '/binary-json', 'fixture-auth', 'fixture-adapter'))->downloadFile('outbound', 17);
        same('{"document":"a real JSON attachment"}', $jsonFile['content']);
        raises(RuntimeException::class, function () use ($base, $download) {
            (new EmailAPIClient($base . '/html-error', 'fixture-auth', 'fixture-adapter'))->downloadFile('outbound', 17, $download);
        }, true);
        same('existing', file_get_contents($download));
    });
    test('Timeout arguments and bounded request timeout', function () use ($base) {
        foreach ([[0, 30], [10, 0], [-1, 30], [10, -1]] as $timeouts) {
            raises(InvalidArgumentException::class, function () use ($base, $timeouts) {
                new EmailAPIClient($base . '/echo', 'fixture-auth', 'fixture-adapter', $timeouts[0], $timeouts[1]);
            });
        }
        $start = microtime(true);
        raises(RuntimeException::class, function () use ($base) {
            submittedReply(new EmailAPIClient($base . '/slow', 'fixture-auth', 'fixture-adapter', 1, 1));
        }, true);
        check(microtime(true) - $start < 5, 'Request timeout was not bounded');
    });
} finally {
    proc_terminate($process);
    proc_close($process);
    foreach ([$log, $attachment, $download] as $temporary) { @unlink($temporary); }
}
echo "{$tests} tests, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);

function submittedReply(EmailAPIClient $client): array {
    return $client->sendMail('one@example.org', null, 'Fixture', '<p>Original</p>');
}
