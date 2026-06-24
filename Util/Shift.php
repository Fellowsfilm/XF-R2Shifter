<?php

namespace VersoBit\R2Shifter\Util;

use XF\FileWrapper;
use XF\Util\File;

class Shift
{
	public const PUBLIC_FILE_PATH_PATTERN = '#^(?:data://|%DATA%/?)?pub-data/(?:attachments|media)/#';

    public static function applyPublicImagePath(FileWrapper $file, array &$extra, string $pathPrefix): void
	{
		$extension = strtolower($file->getExtension());
		if (!File::isImageInlineDisplaySafe($extension))
		{
			return;
		}

		$pathPrefix = trim($pathPrefix, '/');
		if ($pathPrefix === '')
		{
			return;
		}

		$extra['file_path'] = sprintf(
			'data://%s/%%FLOOR%%/%%DATA_ID%%-%%HASH%%.%s',
			$pathPrefix,
			$extension
		);
	}

	public static function getAttachmentPublicUrl(\XF\Entity\Attachment $attachment, bool $canonical = false): ?string
	{
		if (!$attachment->Data)
		{
			return null;
		}

		return self::getAttachmentDataPublicUrl($attachment->Data, $canonical);
	}

	public static function getAttachmentDataPublicUrl(\XF\Entity\AttachmentData $data, bool $canonical = false): ?string
	{
		return self::buildPublicUrlFromFilePath(
			(string)$data->file_path,
			(int)$data->data_id,
			(string)$data->file_hash,
			$canonical
		);
	}

	public static function isR2ShifterPublicPath(string $filePath): bool
	{
		return preg_match(self::PUBLIC_FILE_PATH_PATTERN, $filePath) === 1;
	}

	public static function buildPublicUrlFromFilePath(string $filePath, int $dataId, string $fileHash, bool $canonical = false): ?string
	{
		if (!self::isR2ShifterPublicPath($filePath))
		{
			return null;
		}

		$path = strtr($filePath, [
			'%INTERNAL%' => 'internal-data://',
			'%DATA%' => 'data://',
			'%FLOOR%' => floor($dataId / 1000),
			'%DATA_ID%' => $dataId,
			'%HASH%' => $fileHash,
		]);
		$path = str_replace(':///', '://', $path);

		if (substr($path, 0, 7) === 'data://')
		{
			$path = substr($path, 7);
		}

		if (strpos($path, 'pub-data/') !== 0)
		{
			return null;
		}

		return \XF::app()->applyExternalDataUrl($path, $canonical);
	}
}
