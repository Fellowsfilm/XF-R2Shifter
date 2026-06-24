<?php

namespace VersoBit\R2Shifter\XFMG\Attachment;

use VersoBit\R2Shifter\Util\Shift;
use XF\Entity\Attachment;
use XF\FileWrapper;
use XF\Mvc\Entity\Entity;

class Media extends XFCP_Media
{
	public function beforeNewAttachment(FileWrapper $file, array &$extra = [])
	{
		parent::beforeNewAttachment($file, $extra);

        Shift::applyPublicImagePath($file, $extra, 'pub-data/media');
	}

	public function onAssociation(Attachment $attachment, ?Entity $container = null)
	{
		parent::onAssociation($attachment, $container);

		if ($attachment->Data && $attachment->Data->file_path)
		{
			\XF::app()
				->service('VersoBit\R2Shifter:Converter')
				->restorePrivateDataId($attachment->data_id, 'xfmg_media', false);
		}
	}
}
