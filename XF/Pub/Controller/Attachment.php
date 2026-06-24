<?php

namespace VersoBit\R2Shifter\XF\Pub\Controller;

use XF\Entity\Attachment as AttachmentEntity;
use XF\Mvc\ParameterBag;

class Attachment extends XFCP_Attachment
{
    public function actionIndex(ParameterBag $params)
    {
        /** @var AttachmentEntity|null $attachment */
        $attachment = $this->em()->find('XF:Attachment', $params->attachment_id);
        if ($attachment && $this->requiresLoginForGuestDownload($attachment))
        {
            return $this->noPermission();
        }

        return parent::actionIndex($params);
    }

    protected function requiresLoginForGuestDownload(AttachmentEntity $attachment): bool
    {
        if (\XF::visitor()->user_id)
        {
            return false;
        }

        if ($attachment->content_type !== 'post' || !$attachment->Data)
        {
            return false;
        }

        return in_array(strtolower($attachment->Data->extension), $this->getGuestBlockedExtensions(), true);
    }

    protected function getGuestBlockedExtensions(): array
    {
        return [
            'zip',
            'rar',
            '7z',
            'tar',
            'gz',
            'bz2',
            'xz',
        ];
    }
}
