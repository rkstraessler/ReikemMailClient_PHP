<?php

namespace Reikem\RKMail_Client;

use Reikem\RKMail_Client\DTO\EmailAttachment;

class EmailAPIClient
{
	public const MAX_FILTER_CONTEXT_CHARACTERS = 1000;

	private string $apiUrl;
	private string $authKey;
	private string $adapterKey;
	private int $connectTimeout;
	private int $requestTimeout;

	public function __construct(
		string $apiUrl,
		string $authKey,
		string $adapterKey,
		int $connectTimeout = 10,
		int $requestTimeout = 30
	)
	{
		if ($connectTimeout <= 0 || $requestTimeout <= 0) {
			throw new \InvalidArgumentException('Timeouts must be positive seconds.');
		}
		$this->apiUrl = rtrim($apiUrl, '/');
		$this->authKey = $authKey;
		$this->adapterKey = $adapterKey;
		$this->connectTimeout = $connectTimeout;
		$this->requestTimeout = $requestTimeout;
	}

	/**
	 * @param string|null $filterContext Optional scenario hint, separate from the full content.
	 * @param string[] $cc Shared CC email list, at most 100 raw entries.
	 */
	public function sendMail(
		string $recipientEmail,
		?string $recipientName,
		string $regard,
		string $content,
		array $attachments = [],
		mixed $delayUntil = null,
		mixed $filterContext = null,
		array $replyTo = [],
		array $cc = []
	): array {
		if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException("Invalid recipient email: {$recipientEmail}");
		}

		return $this->sendMailList(
			[$recipientEmail => $recipientName],
			$regard,
			$content,
			$attachments,
			$delayUntil,
			$filterContext,
			$replyTo,
			$cc
		);
	}

	/**
	 * @param string|null $filterContext Optional scenario hint shared by all recipients.
	 * @param string[] $cc Shared CC email list for each primary mail, at most 100 raw entries.
	 */
	public function sendMailList(
		array $recipients,
		string $regard,
		string $content,
		array $attachments = [],
		mixed $delayUntil = null,
		mixed $filterContext = null,
		array $replyTo = [],
		array $cc = []
	): array {
		$cc = $this->normalizeCc($cc);
		$replyTo = $this->normalizeReplyTo($replyTo);
		$filterContext = $this->normalizeFilterContext($filterContext);
		$recipients = $this->normalizeRecipientsMap($recipients);
		$this->validateAttachments($attachments);

		$postFields = $this->buildBasePostFields($regard, $content);
		if ($filterContext !== null) {
			$postFields['filter_context'] = $filterContext;
		}
		$this->addRecipientsToPostFields($postFields, $recipients);
		$this->addReplyToPostFields($postFields, $replyTo);
		$this->addCcPostFields($postFields, $cc);
		$this->addDelayUntil($postFields, $delayUntil);
		$this->addAttachmentsToPostFields($postFields, $attachments);

		return $this->post($this->apiUrl, $postFields);
	}

	/**
	 * Send many personalized mails in one API request.
	 *
	 * Each message accepts these keys:
	 * - recipient or email
	 * - recipient_name, recipientName, or name (optional)
	 * - regard or subject
	 * - content or html
	 * - delay_until or delayUntil (optional)
	 * - filter_context or filterContext (optional; null/blank clears the shared hint)
	 *
	 * @param array<int, array<string, mixed>> $messages
	 * @param array<int, EmailAttachment> $attachments
	 * @param string|null $filterContext Shared scenario hint; item hints may override or clear it.
	 * @param string[] $cc Shared CC email list for every message; no per-item override.
	 */
	public function sendPersonalizedMailBatch(
		array $messages,
		array $attachments = [],
		mixed $filterContext = null,
		array $replyTo = [],
		array $cc = []
	): array {
		$cc = $this->normalizeCc($cc);
		$replyTo = $this->normalizeReplyTo($replyTo);
		$filterContext = $this->normalizeFilterContext($filterContext);
		$messages = $this->normalizePersonalizedMessages($messages);
		$this->validateAttachments($attachments);

		$postFields = $this->buildPersonalizedBatchPostFields();
		if ($filterContext !== null) {
			$postFields['filter_context'] = $filterContext;
		}
		$this->addPersonalizedMessagesToPostFields($postFields, $messages);
		$this->addReplyToPostFields($postFields, $replyTo);
		$this->addCcPostFields($postFields, $cc);
		$this->addAttachmentsToPostFields($postFields, $attachments);

		return $this->post($this->apiUrl, $postFields);
	}

	public function getMailHistory(
		mixed $dateFrom = null,
		mixed $dateTo = null,
		mixed $messageIds = null
	): array {
		$normalizedMessageIds = $this->normalizeHistoryMessageIds($messageIds);

		if (($dateFrom === null || $dateFrom === '') && $normalizedMessageIds === []) {
			throw new \InvalidArgumentException('dateFrom is required when no messageIds are provided');
		}

		$postFields = [
			'config' => 'get_mail_history',
			'auth_key' => $this->authKey,
			'adapter_key' => $this->adapterKey,
		];

		if ($dateFrom !== null && $dateFrom !== '') {
			$postFields['dateFrom'] = $this->normalizeHistoryDate($dateFrom, 'dateFrom');
		}

		if ($dateTo !== null && $dateTo !== '') {
			$postFields['dateTo'] = $this->normalizeHistoryDate($dateTo, 'dateTo');
		}

		foreach ($normalizedMessageIds as $index => $messageId) {
			$postFields["messageIds[$index]"] = (string)$messageId;
		}

		return $this->post($this->apiUrl, $postFields);
	}

	private function normalizeHistoryMessageIds(mixed $messageIds): array
	{
		if ($messageIds === null || $messageIds === '') {
			return [];
		}

		if (is_int($messageIds) || is_string($messageIds)) {
			$messageIds = preg_split('/\s*,\s*/', trim((string)$messageIds), -1, PREG_SPLIT_NO_EMPTY);
		}

		if (!is_array($messageIds)) {
			throw new \InvalidArgumentException('Invalid messageIds value');
		}

		$out = [];

		foreach ($messageIds as $messageId) {
			if (is_string($messageId) && trim($messageId) === '') {
				continue;
			}

			$out[] = $this->normalizePositiveInteger($messageId, 'messageId');
		}

		return array_values(array_unique($out));
	}

	private function normalizeHistoryDate(mixed $date, string $fieldName): string
	{
		if ($date instanceof \DateTimeInterface) {
			return $date->format('Y-m-d');
		}

		if (!is_string($date)) {
			throw new \InvalidArgumentException("Invalid {$fieldName} value");
		}

		$date = trim($date);
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
			throw new \InvalidArgumentException("Invalid {$fieldName} value: {$date}");
		}

		return $date;
	}

	public function downloadFile(
		string $source,
		int|string $fileId,
		?string $targetPath = null
	): array {
		$source = strtolower(trim($source));
		if (!in_array($source, ['inbound', 'outbound'], true)) {
			throw new \InvalidArgumentException('source must be inbound or outbound');
		}

		$fileId = $this->normalizePositiveInteger($fileId, 'fileId');

		$postFields = [
			'config' => 'filedownload',
			'auth_key' => $this->authKey,
			'adapter_key' => $this->adapterKey,
			'source' => $source,
			'fileId' => $fileId,
		];

		return $this->postDownload($this->apiUrl, $postFields, $targetPath);
	}

	private function postDownload(string $url, array $fields, ?string $targetPath = null): array
	{
		$response = $this->request($url, $fields);
		$httpCode = $response['httpCode'];
		$body = $response['body'];
		$contentType = $response['contentType'];

		if ($httpCode < 200 || $httpCode >= 300) {
			return $this->decodeApiResponse($body, $httpCode);
		}
		if ($contentType !== null && stripos($contentType, 'application/json') === 0) {
			throw new \RuntimeException('Mail API returned JSON instead of a file.');
		}

		$fileName = $this->extractDownloadFileName($response['headers']) ?? 'download';

		if ($targetPath !== null) {
			if (is_dir($targetPath)) {
				$targetPath = rtrim($targetPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
			}

			$targetDir = dirname($targetPath);
			if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
				throw new \RuntimeException('Cannot create the download directory.');
			}

			if (@file_put_contents($targetPath, $body) !== strlen($body)) {
				throw new \RuntimeException('Cannot save the downloaded file completely.');
			}

			return [
				'success' => true,
				'httpCode' => $httpCode,
				'fileName' => $fileName,
				'contentType' => $contentType,
				'bytes' => strlen($body),
				'path' => $targetPath,
			];
		}

		return [
			'success' => true,
			'httpCode' => $httpCode,
			'fileName' => $fileName,
			'contentType' => $contentType,
			'bytes' => strlen($body),
			'content' => $body,
		];
	}

	private function extractDownloadFileName(string $headersRaw): ?string
	{
		if (!preg_match('/Content-Disposition:\s*attachment;\s*filename="([^"]+)"/i', $headersRaw, $matches)) {
			return null;
		}

		$fileName = basename(str_replace('\\', '/', trim($matches[1])));
		if ($fileName === '' || $fileName === '.' || $fileName === '..' || preg_match('/[\x00-\x1F\x7F:]/', $fileName)) {
			return null;
		}
		return $fileName;
	}

	private function buildBasePostFields(string $regard, string $content): array
	{
		return [
			'config' => 'email',
			'auth_key' => $this->authKey,
			'adapter_key' => $this->adapterKey,
			'regard' => $regard,
			'content' => $content,
		];
	}

	private function buildPersonalizedBatchPostFields(): array
	{
		return [
			'config' => 'email_batch_personalized',
			'auth_key' => $this->authKey,
			'adapter_key' => $this->adapterKey,
		];
	}

	/**
	 * @param array<string, string|null> $recipients
	 */
	private function addRecipientsToPostFields(array &$postFields, array $recipients): void
	{
		foreach ($recipients as $email => $name) {
			$postFields["recipients[$email]"] = (string)($name ?? '');
		}
	}

	/**
	 * @param array<int, array{recipient:string, recipient_name:?string, regard:string, content:string, delay_until:int|null, filter_context?:?string}> $messages
	 */
	private function addPersonalizedMessagesToPostFields(array &$postFields, array $messages): void
	{
		foreach ($messages as $index => $message) {
			$postFields["messages[$index][recipient]"] = $message['recipient'];
			$postFields["messages[$index][recipient_name]"] = (string)($message['recipient_name'] ?? '');
			$postFields["messages[$index][regard]"] = $message['regard'];
			$postFields["messages[$index][content]"] = $message['content'];

			if ($message['delay_until'] !== null) {
				$postFields["messages[$index][delay_until]"] = $message['delay_until'];
			}
			if (array_key_exists('filter_context', $message)) {
				// A present empty field clears the shared hint; omission inherits it.
				$postFields["messages[$index][filter_context]"] = $message['filter_context'] ?? '';
			}
		}
	}

	/** @return string[] */
	private function normalizeCc(array $value): array
	{
		if (count($value) > 100) {
			throw new \InvalidArgumentException('cc must be an indexed email list with at most 100 entries.');
		}
		$out = [];
		$seen = [];
		$index = 0;
		foreach ($value as $key => $email) {
			if ($key !== $index++) {
				throw new \InvalidArgumentException('cc must be an indexed email list starting at zero.');
			}
			if (!is_string($email) || preg_match('//u', $email) !== 1 || preg_match('/\p{Cc}/u', $email)) {
				throw new \InvalidArgumentException('cc addresses must be valid UTF-8 strings without control characters.');
			}
			$email = strtolower(trim($email));
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException('cc contains an invalid email address.');
			}
			if (!isset($seen[$email])) {
				$seen[$email] = true;
				$out[] = $email;
			}
		}
		return $out;
	}

	private function addCcPostFields(array &$postFields, array $cc): void
	{
		foreach ($cc as $index => $email) {
			$postFields["cc[$index]"] = $email;
		}
	}

	/** @return array<string, ?string> */
	private function normalizeReplyTo(array $value): array
	{
		if (count($value) > 10) {
			throw new \InvalidArgumentException('reply_to must be an email-to-name map with at most 10 entries.');
		}
		$out = [];
		foreach ($value as $email => $name) {
			if (!is_string($email) || preg_match('//u', $email) !== 1
				|| preg_match('/[\p{Cc}\[\]]/u', $email)
				|| !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException('reply_to contains an invalid email address.');
			}
			if ($name !== null && (!is_string($name) || preg_match('//u', $name) !== 1 || preg_match('/\p{Cc}/u', $name))) {
				throw new \InvalidArgumentException('reply_to names must be valid UTF-8 text without control characters, or null.');
			}
			$name = $name === null ? null : trim($name);
			$out[strtolower(trim($email))] = $name === '' ? null : $name;
		}
		return $out;
	}

	private function addReplyToPostFields(array &$postFields, array $replyTo): void
	{
		foreach ($replyTo as $email => $name) {
			$postFields["reply_to[$email]"] = $name ?? '';
		}
	}

	private function addAttachmentsToPostFields(array &$postFields, array $attachments): void
	{
		foreach (array_values($attachments) as $index => $att) {
			$postFields["attachments[$index]"] = new \CURLFile(
				$att->tmpPath,
				$att->mimeType,
				$att->filename
			);
		}
	}

	private function validateAttachments(array $attachments): void
	{
		foreach ($attachments as $att) {
			if (!($att instanceof EmailAttachment)) {
				throw new \InvalidArgumentException("Attachments must be EmailAttachment objects");
			}
			if (!is_file($att->tmpPath) || !is_readable($att->tmpPath)) {
				throw new \RuntimeException('Attachment must be a readable file.');
			}
		}
	}

	/**
	 * @param array<string, mixed> $recipients
	 * @return array<string, string|null>
	 */
	private function normalizeRecipientsMap(array $recipients): array
	{
		$out = [];

		foreach ($recipients as $email => $name) {
			$email = strtolower(trim((string)$email));
			if ($email === '') {
				continue;
			}

			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException("Invalid recipient email: {$email}");
			}

			if ($name === null) {
				$out[$email] = null;
				continue;
			}

			$name = trim((string)$name);
			$out[$email] = ($name === '') ? null : $name;
		}

		if (count($out) === 0) {
			throw new \InvalidArgumentException("Recipients list is empty");
		}

		return $out;
	}

	/**
	 * @param array<int, array<string, mixed>> $messages
	 * @return array<int, array{recipient:string, recipient_name:?string, regard:string, content:string, delay_until:int|null, filter_context?:?string}>
	 */
	private function normalizePersonalizedMessages(array $messages): array
	{
		$out = [];

		foreach ($messages as $index => $message) {
			if (!is_array($message)) {
				throw new \InvalidArgumentException("Message at index {$index} must be an array");
			}

			$recipient = strtolower(trim((string)($message['recipient'] ?? $message['email'] ?? '')));
			if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
				throw new \InvalidArgumentException("Invalid recipient email at index {$index}: {$recipient}");
			}

			$recipientName = $message['recipient_name'] ?? $message['recipientName'] ?? $message['name'] ?? null;
			if ($recipientName !== null) {
				$recipientName = trim((string)$recipientName);
				$recipientName = ($recipientName === '') ? null : $recipientName;
			}

			$regard = (string)($message['regard'] ?? $message['subject'] ?? '');
			if (trim($regard) === '') {
				throw new \InvalidArgumentException("Missing regard/subject at message index {$index}");
			}

			$content = (string)($message['content'] ?? $message['html'] ?? '');
			if (trim($content) === '') {
				throw new \InvalidArgumentException("Missing content/html at message index {$index}");
			}

			$delayUntil = $message['delay_until'] ?? $message['delayUntil'] ?? null;
			$delayUntil = $this->normalizeDelayUntil($delayUntil);

			$normalized = [
				'recipient' => $recipient,
				'recipient_name' => $recipientName,
				'regard' => $regard,
				'content' => $content,
				'delay_until' => $delayUntil,
			];
			if (array_key_exists('filter_context', $message)) {
				$normalized['filter_context'] = $this->normalizeFilterContext($message['filter_context']);
			} elseif (array_key_exists('filterContext', $message)) {
				$normalized['filter_context'] = $this->normalizeFilterContext($message['filterContext']);
			}
			$out[] = $normalized;
		}

		if (count($out) === 0) {
			throw new \InvalidArgumentException("Personalized messages list is empty");
		}

		return $out;
	}

	/** Normalize the optional scenario hint, never the actual mail body. */
	private function normalizeFilterContext(mixed $context): ?string
	{
		if ($context === null) {
			return null;
		}
		if (!is_string($context) || preg_match('//u', $context) !== 1) {
			throw new \InvalidArgumentException('filterContext must be valid UTF-8 text or null.');
		}
		$context = str_replace(["\r\n", "\r"], "\n", $context);
		if (preg_match('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', $context)) {
			throw new \InvalidArgumentException('filterContext contains unsupported control characters.');
		}
		$context = trim($context);
		if (preg_match_all('/./us', $context) > self::MAX_FILTER_CONTEXT_CHARACTERS) {
			throw new \InvalidArgumentException('filterContext must not exceed ' . self::MAX_FILTER_CONTEXT_CHARACTERS . ' Unicode characters.');
		}
		return $context === '' ? null : $context;
	}

	private function addDelayUntil(array &$postFields, mixed $delayUntil): void
	{
		if ($delayUntil === null) {
			return;
		}

		$normalizedDelayUntil = $this->normalizeDelayUntil($delayUntil);
		if ($normalizedDelayUntil !== null) {
			$postFields['delay_until'] = $normalizedDelayUntil;
		}
	}

	private function normalizeDelayUntil(mixed $delayUntil): ?int
	{
		if ($delayUntil === null || $delayUntil === '') {
			return null;
		}

		if ($delayUntil instanceof \DateTimeInterface) {
			$delayUntil = $delayUntil->getTimestamp();
		}

		return $this->normalizePositiveInteger($delayUntil, 'delay_until');
	}

	private function normalizePositiveInteger(mixed $value, string $fieldName): int
	{
		if (is_string($value)) {
			$value = trim($value);
			$value = preg_match('/^[0-9]+$/D', $value) === 1
				? filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT)
				: false;
		}

		if (!is_int($value) || $value <= 0) {
			throw new \InvalidArgumentException("Invalid {$fieldName} value: expected a positive integer within the PHP integer range.");
		}

		return $value;
	}

	private function post(string $url, array $fields): array
	{
		$response = $this->request($url, $fields);
		return $this->decodeApiResponse($response['body'], $response['httpCode']);
	}

	/** API rejections are values, not exceptions: saved IDs and reasons must survive. */
	private function decodeApiResponse(string $body, int $httpCode): array
	{
		$decoded = json_decode($body, true);
		if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)
			|| !isset($decoded['status']) || !is_int($decoded['status'])
			|| !array_key_exists('data', $decoded) || !is_array($decoded['data'])) {
			throw new \RuntimeException("Mail API returned an invalid JSON response (HTTP {$httpCode}).");
		}
		$decoded['httpCode'] = $httpCode;
		return $decoded;
	}

	/** No redirects or automatic retries: an uncertain response may follow a saved mail. */
	private function request(string $url, array $fields): array
	{
		$curl = curl_init();
		if ($curl === false) {
			throw new \RuntimeException('Mail API transport initialization failed.');
		}
		try {
			curl_setopt_array($curl, [
				CURLOPT_URL => $url,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER => true,
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => $fields,
				CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
				CURLOPT_TIMEOUT => $this->requestTimeout,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			]);
			$raw = curl_exec($curl);
			if ($raw === false) {
				throw new \RuntimeException('Mail API transport failed (cURL code ' . curl_errno($curl) . ').');
			}
			$headerSize = (int)curl_getinfo($curl, CURLINFO_HEADER_SIZE);
			return [
				'httpCode' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE),
				'contentType' => curl_getinfo($curl, CURLINFO_CONTENT_TYPE) ?: null,
				'headers' => substr($raw, 0, $headerSize),
				'body' => substr($raw, $headerSize),
			];
		} finally {
			unset($curl);
		}
	}

	public function createAttachments(array $paths): array
	{
		$attachments = [];

		foreach ($paths as $path) {
			if (!is_string($path) || !is_file($path) || !is_readable($path)) {
				throw new \RuntimeException('Attachment must be a readable file.');
			}
			$size = filesize($path);
			if ($size === false) {
				throw new \RuntimeException('Cannot read the attachment size.');
			}
			$mimeType = function_exists('mime_content_type') ? mime_content_type($path) : false;

			$attachments[] = new EmailAttachment(
				basename($path),
				$mimeType ?: 'application/octet-stream',
				$path,
				$size
			);
		}

		return $attachments;
	}
}
