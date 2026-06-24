<?php

namespace VersoBit\R2Shifter\XF\Attachment;

use VersoBit\R2Shifter\Util\Shift;
use XF\Entity\Attachment;
use XF\FileWrapper;
use XF\Mvc\Entity\Entity;

class ProfilePostComment extends XFCP_ProfilePostComment
{
    public function beforeNewAttachment(FileWrapper $file, array &$extra = [])
    {
        parent::beforeNewAttachment($file, $extra);

        Shift::applyPublicImagePath($file, $extra, 'pub-data/attachments');
    }

    public function onAssociation(Attachment $attachment, ?Entity $container = null)
    {
        parent::onAssociation($attachment, $container);

        if ($attachment->Data && $attachment->Data->file_path)
        {
            \XF::app()
                ->service('VersoBit\R2Shifter:Converter')
                ->restorePrivateDataId($attachment->data_id, 'profile_post', false);
        }
    }
}
