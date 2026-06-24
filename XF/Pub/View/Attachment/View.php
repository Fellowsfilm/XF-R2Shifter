<?php

namespace VersoBit\R2Shifter\XF\Pub\View\Attachment;

use VersoBit\R2Shifter\Util\Shift;

class View extends XFCP_View
{
	public function renderRaw()
	{
		/** @var \XF\Entity\Attachment|null $attachment */
		$attachment = $this->params['attachment'] ?? null;
		$data = $attachment ? $attachment->Data : null;

		if ($data)
		{
			$url = Shift::getAttachmentDataPublicUrl($data, true);

			if (is_string($url) && preg_match('#^https?://#i', $url))
			{
				$this->response
					->redirect($url, 302)
					->header('Cache-Control', 'private, max-age=300');

				return '';
			}
		}

		return parent::renderRaw();
	}
}
