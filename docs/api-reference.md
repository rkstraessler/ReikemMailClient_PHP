# API reference

Detailed behavior of `Reikem\RKMail_Client\EmailAPIClient`. For installation and a quick start see the [README](../README.md).

## Constructor

```php
new EmailAPIClient(string $apiUrl, string $authKey, string $adapterKey, int $connectTimeout = 10, int $requestTimeout = 30);
```

- `$apiUrl` is the full send endpoint; a trailing slash is removed.
- Use the original, unhashed auth and adapter keys.
- Both timeouts must be positive seconds, otherwise `InvalidArgumentException` is thrown. `requestTimeout` bounds the whole request including the connection.
- Only HTTP and HTTPS are allowed. Redirects are not followed. Use HTTPS in production.

## Recipients

`sendMailList()` takes an `email => name|null` map. Addresses are trimmed, lowercased and validated; empty keys are skipped; blank names become `null`. An empty list throws `InvalidArgumentException`. The server stores one queue entry per recipient, so a successful call can still contain individual rejections.

`sendMail()` validates the single address and delegates to `sendMailList()`.

## Reply-To

- `array $replyTo = []`, an `email => name|null` map with 0 to 10 entries.
- Addresses are trimmed, lowercased and strictly validated. Square brackets are rejected because multipart map keys cannot represent them safely.
- Names must be valid UTF-8 or `null`; blank names become `null`.
- Control characters, including CR/LF and tabs, are rejected before trimming in addresses and names.
- Sent as `reply_to[address]=name`; a `null` name is sent as an empty field. An empty map is omitted.
- Batches share one Reply-To map; there is no per-message override.

## CC

- `array $cc = []`, a real list indexed from zero without gaps. It is not an `email => name` map.
- At most 100 raw entries, counted before deduplication.
- Addresses are trimmed, lowercased, validated and deduplicated in their first-seen order.
- Non-lists, non-strings, invalid UTF-8, any Unicode `Cc` control character and invalid addresses throw `InvalidArgumentException` before the request. Control characters are rejected before trimming.
- Sent as `cc[0]`, `cc[1]`, …; an empty list is omitted.
- The shared list applies to every generated mail in lists and batches. A per-message `cc` key in a batch is ignored and never sent.

Example: `[' Team@EXAMPLE.org ', 'archive@example.org', 'team@example.org']` is sent as `cc[0]=team@example.org` and `cc[1]=archive@example.org`.

## Personalized batch messages

Supported keys per message:

| Field | Keys |
| --- | --- |
| Recipient | `recipient` or `email` |
| Name (optional) | `recipient_name`, `recipientName` or `name` |
| Subject | `regard` or `subject` |
| Body | `content` or `html` |
| Scheduled time (optional) | `delay_until` or `delayUntil` |
| Context hint (optional) | `filter_context` or `filterContext` |

- Subject and body must not be blank; they are sent unchanged otherwise.
- The whole batch is validated before the request, so a local validation error never submits a subset.
- Attachments apply to the whole batch and are uploaded once.
- Results are matched by `index`, the zero-based input order.

## AI filter context

`filterContext` is an optional hint that describes the expected scenario. It is not a replacement for the mail body and cannot change the review rules. Example:

> Contact form for PC purchases. Details about hardware, condition and price are expected. Short, informal questions are normal.

Rules:

- Valid UTF-8 string or `null`; numbers, arrays, objects and booleans are rejected.
- At most 1000 Unicode code points after normalization, not bytes.
- CRLF and CR become LF; surrounding whitespace is trimmed.
- Tabs and line breaks are allowed; other control characters throw `InvalidArgumentException`.
- Never truncated silently. An empty global hint is not sent.
- Batch inheritance: a message without its own context inherits the shared hint; its own text overrides it; an explicit `null`, empty or whitespace-only value clears it. `filter_context` takes precedence over `filterContext`, including `null`. A cleared hint is sent as an empty field so the server does not apply the shared hint.
- The shared hint is validated even when every message overrides it.

The full customer text stays in `content`. Any server-side limit for the text the AI reviews is configured on the server and not enforced by the client. Store the hint in your backend configuration rather than accepting it from visitors. The context is untrusted payload and cannot enable, disable or bypass filtering; whether an AI review runs is decided by the API operator per project.

## Scheduling and numeric IDs

- `delayUntil` accepts a `DateTimeInterface` or a positive Unix timestamp in seconds as `int|string`. It is sent as `delay_until`. `null` or `''` omits scheduling.
- Timestamps, message IDs and file IDs must be in the range `1` to `PHP_INT_MAX`.
- Numeric strings may contain surrounding whitespace and leading zeros. Fractions, exponent notation and oversized values are rejected.
- `delayUntil` and `messageIds` also reject floats (including `NAN` and infinity) and booleans. A `DateTimeInterface` must produce a positive timestamp.

## Attachments

- `createAttachments()` accepts paths to readable regular files and detects the MIME type with `fileinfo` when available.
- You can also construct `Reikem\RKMail_Client\DTO\EmailAttachment` with `filename`, `mimeType`, `tmpPath` and `size`.
- Uploads are sent as `CURLFile` with consecutive indexes.

## Send responses

The client returns the unchanged API envelope plus `httpCode`:

```json
{
  "status": 200,
  "data": {
    "success": true,
    "queueIds": [123],
    "messageIds": ["123"],
    "smtpMessageIds": ["7.123@mail.example.net"],
    "statuses": [
      {
        "queueId": 123,
        "messageId": "123",
        "smtpMessageId": "7.123@mail.example.net",
        "status": "filtering"
      }
    ],
    "results": { "filtered": 0, "reasons": [], "rejections": [] },
    "filters": { "filtered": 0, "reasons": [], "rejections": [] }
  },
  "httpCode": 200
}
```

HTTP 200 and `data.success = true` mean that at least one mail was accepted. They do not mean that the AI review, sending or delivery succeeded; `filtering` is also an acceptance.

### Single mail and recipient list

- `data.statuses` contains the stored IDs and the initial status per entry, without the recipient address.
- `data.filters.rejections` (and `data.results.rejections`) contains synchronous rejections keyed by recipient address, each with `status`, `code`, `reason` and `filter`.
- `queueId` is the stored queue ID, `messageId` its tracking string and `smtpMessageId` the technical SMTP identifier.

```php
foreach ($result['data']['statuses'] ?? [] as $entry) {
    $queueId = $entry['queueId'];
    $initialStatus = $entry['status'];
}
foreach ($result['data']['filters']['rejections'] ?? [] as $recipient => $rejection) {
    $code = $rejection['code'] ?? null;
    $reason = $rejection['reason'] ?? null; // Escape before HTML output.
}
```

### Personalized batch

`data.results` is a list. Every stored entry has `index`, `success`, `queueId`, `messageId`, `smtpMessageId`, `status` and `filters`. A validation failure can contain only `index`, `success = false` and `error` or `errors`, without an ID.

```php
foreach ($result['data']['results'] ?? [] as $entry) {
    $inputIndex = $entry['index'];
    $queueId = $entry['queueId'] ?? null;
    $status = $entry['status'] ?? null;
    $rejections = $entry['filters']['rejections'] ?? [];
    $errors = $entry['errors'] ?? $entry['error'] ?? null;
}
```

HTTP 400 can contain stored, rejected mails with valid IDs. An authentication failure may contain only `data.error`. Unknown fields, status values and rejection codes are preserved.

## History

`getMailHistory()` needs a non-empty ID list or `dateFrom`. `dateTo` is optional; date and IDs can be combined and are joined with AND by the server. `dateTo` alone is not enough.

- Dates: `YYYY-MM-DD` strings or `DateTimeInterface`.
- IDs: a positive integer, a comma-separated string or an array. Duplicates are removed.

```php
$history = $client->getMailHistory(
    dateFrom: new DateTimeImmutable('2026-10-01'),
    dateTo: '2026-10-31'
);
```

`history.Outbound` contains your outbound mails with responses and attachment metadata; `history.Inbound` contains the inbound mails available to the adapter. There is no automatic polling or client-side pagination.

### Outbound fields

| Field | Meaning |
| --- | --- |
| `status` | Current queue status; authoritative over the legacy `sent` flag |
| `rejectionCode`, `rejectionReason` | Stable code and human-readable reason for review or rejection |
| `filteredAt` | Time of the last completed filter decision |
| `filterNextAttemptAt` | Next scheduled AI review attempt, or `null` |
| `filterDetails.ai.result` | Optional AI result: `decision`, `reason_code`, `confidence`, `reason`, `model`, `model_display_name`, `prompt_version`, `prompt_hash` |
| `filterDetails.ai.attempt` | Number of the latest review attempt |
| `filterDetails.ai.last_error_at` | Time of the last technical error |
| `filterDetails.ai.retry.pending` | A technical retry is pending |
| `filterDetails.ai.retry.attempt` | Attempt after which the retry was scheduled |
| `filterDetails.ai.retry.next_attempt_at` | Next attempt inside the retry metadata |
| `filterDetails.ai.retry.delay_seconds` | Server-calculated delay in seconds |
| `filterDetails.ai.retry.http_status` | HTTP status of the review service, if any |
| `filterDetails.ai.retry.retry_after_seconds` | Value derived from `Retry-After`, if any |

`ai.result` is not guaranteed: it is missing before the review finishes, when AI review is disabled or skipped, and on older servers. Check stable codes, not the wording of reasons. Retry fields describe server-side retries of the AI review; they never trigger a client resend. The client returns all values unchanged and never invents defaults for missing fields.

## Status constants

| Constant | Value | Meaning |
| --- | --- | --- |
| `MailStatus::FILTERING` | `filtering` | AI review pending; not sent |
| `MailStatus::QUEUED` | `queued` | Approved for sending, possibly scheduled |
| `MailStatus::REVIEW` | `review` | Quarantine / manual review; not sent automatically |
| `MailStatus::REJECTED` | `rejected` | Rejected; not sent automatically |
| `MailStatus::SENT` | `sent` | Handed to SMTP; not proof of final delivery |
| `MailStatus::FAILED` | `failed` | Technical sending error |
| `MailStatus::PREPARING` | `preparing` | Internal preparation; not sent |
| `MailStatus::SENDING` | `sending` | Picked up by the sending worker |

`MailStatus::all()` returns the known values and `MailStatus::isKnown()` checks one. Unknown future values must neither be treated as approval nor discarded. Approval, status changes and re-reviews happen in the RKMail admin area; the client offers no write access for them.

## Downloads

- `source` is `inbound` or `outbound`; `fileId` comes from the attachment metadata.
- Success data contains `success`, `httpCode`, `fileName`, `contentType`, `bytes` and either `content` or `path`.
- If `targetPath` is an existing directory, the sanitized server file name is appended; otherwise it is the full file path. Existing files can be overwritten.
- JSON error responses are returned without writing a file. A JSON body with a success status throws `RuntimeException`.

## Safe integration

- Escape mail contents, reasons and model names before HTML output; they are untrusted text.
- Keep credentials and controlled recipients in the backend.
- Do not resend blindly after a timeout or partial success; the API offers no idempotency key. Check the history or the admin area first.
- The presence of an AI review does not replace authentication, access control, upload validation or safe HTML output.
