<?php

namespace Reikem\RKMail_Client;

/** Known queue statuses, not an exhaustive validation rule for future API responses. */
final class MailStatus
{
	public const FILTERING = 'filtering';
	public const QUEUED = 'queued';
	public const REVIEW = 'review';
	public const REJECTED = 'rejected';
	public const SENT = 'sent';
	public const FAILED = 'failed';
	public const PREPARING = 'preparing';
	public const SENDING = 'sending';

	public static function all(): array
	{
		return [self::FILTERING, self::QUEUED, self::REVIEW, self::REJECTED, self::SENT,
			self::FAILED, self::PREPARING, self::SENDING];
	}

	public static function isKnown(string $status): bool
	{
		return in_array($status, self::all(), true);
	}
}
