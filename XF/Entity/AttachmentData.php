<?php

namespace VersoBit\R2Shifter\XF\Entity;

use VersoBit\R2Shifter\Util\Shift;

class AttachmentData extends XFCP_AttachmentData
{
	public function isDataAvailable()
	{
		if (Shift::isR2ShifterPublicPath((string)$this->file_path))
		{
			return true;
		}

		return parent::isDataAvailable();
	}

	public function getR2ShifterPublicUrl(bool $canonical = false): ?string
	{
		return Shift::getAttachmentDataPublicUrl($this, $canonical);
	}
}
