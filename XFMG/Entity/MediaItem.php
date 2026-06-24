<?php

namespace VersoBit\R2Shifter\XFMG\Entity;

use VersoBit\R2Shifter\Util\Shift;

class MediaItem extends XFCP_MediaItem
{
	public function getR2ShifterPublicUrl(bool $canonical = false): ?string
	{
		if ($this->media_type !== 'image' || !$this->Attachment)
		{
			return null;
		}

		return Shift::getAttachmentPublicUrl($this->Attachment, $canonical);
	}

	public function getLightboxSrc(bool $canonical = false): string
	{
		$url = $this->getR2ShifterPublicUrl($canonical);
		if ($url)
		{
			return $url;
		}

		return parent::getLightboxSrc($canonical);
	}

	public function getStructuredData(): array
	{
		$structuredData = parent::getStructuredData();

		$url = $this->getR2ShifterPublicUrl(true);
		if ($url)
		{
			$structuredData['contentUrl'] = \XF::escapeString($url, 'js');
		}

		return $structuredData;
	}
}
