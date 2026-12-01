<?php

namespace Reikem\RKMail_Client\DTO;

class EmailAttachment
{
	public string $filename;
	public string $mimeType;
	public string $tmpPath;
	public int $size;

	public function __construct(string $filename, string $mimeType, string $tmpPath, int $size)
	{
		$this->filename = $filename;
		$this->mimeType = $mimeType;
		$this->tmpPath = $tmpPath;
		$this->size = $size;
	}
}