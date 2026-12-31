<?php

namespace VersoBit\R2Shifter\Service;

use VersoBit\R2Shifter\Util\Shift;
use XF\Service\AbstractService;
use XF\Util\File;

class Converter extends AbstractService
{
    protected array $targetPaths = [
        'post' => 'pub-data/attachments',
        'resource_update' => 'pub-data/attachments',
        'profile_post' => 'pub-data/attachments',
        'xfmg_media' => 'pub-data/media',
    ];

    protected array $sourceContentTypes = [
        'post' => ['post'],
        'resource_update' => ['resource_update'],
        'profile_post' => ['profile_post', 'profile_post_comment'],
        'xfmg_media' => ['post', 'xfmg_media'],
    ];

    protected array $primaryContentTypes = [
        'post' => ['post'],
        'resource_update' => ['resource_update'],
        'profile_post' => ['profile_post', 'profile_post_comment'],
        'xfmg_media' => ['xfmg_media'],
    ];

    public function getStats(): array
    {
        $stats = [];
        foreach ($this->targetPaths AS $contentType => $targetPath)
        {
            $stats[$contentType] = [
                'candidate_count' => $this->countCandidates($contentType),
                'converted_count' => $this->countConverted($contentType),
            ];
        }

        return $stats;
    }

    public function convertBatch(string $contentType, int $limit, bool $dryRun = true): array
    {
        if (!isset($this->targetPaths[$contentType]))
        {
            throw new \InvalidArgumentException('Unsupported content type.');
        }

        $limit = max(1, min(250, $limit));
        $dataIds = $this->getCandidateDataIds($contentType, $limit);

        $result = [
            'content_type' => $contentType,
            'direction' => 'to_public',
            'dry_run' => $dryRun,
            'requested' => count($dataIds),
            'converted' => 0,
            'skipped' => 0,
            'errors' => 0,
            'items' => [],
            'stats' => null,
        ];

        foreach ($dataIds AS $dataId)
        {
            $item = $this->convertDataId((int)$dataId, $contentType, $dryRun);
            $result['items'][] = $item;

            if ($item['status'] === 'converted' || $item['status'] === 'would_convert')
            {
                $result['converted']++;
            }
            else if ($item['status'] === 'error')
            {
                $result['errors']++;
            }
            else
            {
                $result['skipped']++;
            }
        }

        $result['stats'] = $this->getStats();

        return $result;
    }

    public function restorePrivateBatch(string $contentType, int $limit, bool $dryRun = true): array
    {
        if (!isset($this->targetPaths[$contentType]))
        {
            throw new \InvalidArgumentException('Unsupported content type.');
        }

        $limit = max(1, min(250, $limit));
        $dataIds = $this->getPublicDataIds($contentType, $limit);

        $result = [
            'content_type' => $contentType,
            'direction' => 'to_internal',
            'dry_run' => $dryRun,
            'requested' => count($dataIds),
            'converted' => 0,
            'skipped' => 0,
            'errors' => 0,
            'items' => [],
            'stats' => null,
        ];

        foreach ($dataIds AS $dataId)
        {
            $item = $this->restoreDataIdIfPrivate((int)$dataId, $contentType, $dryRun);
            $result['items'][] = $item;

            if ($item['status'] === 'restored' || $item['status'] === 'would_restore')
            {
                $result['converted']++;
            }
            else if ($item['status'] === 'error')
            {
                $result['errors']++;
            }
            else
            {
                $result['skipped']++;
            }
        }

        $result['stats'] = $this->getStats();

        return $result;
    }

    public function restorePrivateDataId(int $dataId, string $contentType, bool $dryRun = false): array
    {
        if (!isset($this->targetPaths[$contentType]))
        {
            throw new \InvalidArgumentException('Unsupported content type.');
        }

        return $this->restoreDataIdIfPrivate($dataId, $contentType, $dryRun);
    }

    public function processQueuedBatch(string $contentType, string $direction, int $afterDataId, int $limit): array
    {
        if (!isset($this->targetPaths[$contentType]))
        {
            throw new \InvalidArgumentException('Unsupported content type.');
        }

        $limit = max(1, min(100, $limit));
        $afterDataId = max(0, $afterDataId);

        if ($direction === 'to_internal')
        {
            $dataIds = $this->getPublicDataIdsAfter($contentType, $afterDataId, $limit);
        }
        else
        {
            $direction = 'to_public';
            $dataIds = $this->getCandidateDataIdsAfter($contentType, $afterDataId, $limit);
        }

        $result = [
            'content_type' => $contentType,
            'direction' => $direction,
            'requested' => count($dataIds),
            'handled' => 0,
            'skipped' => 0,
            'errors' => 0,
            'last_data_id' => $afterDataId,
            'complete' => count($dataIds) === 0,
            'last_message' => '',
        ];

        foreach ($dataIds AS $dataId)
        {
            $dataId = (int)$dataId;
            $item = $direction === 'to_internal'
                ? $this->restoreDataIdIfPrivate($dataId, $contentType, false)
                : $this->convertDataId($dataId, $contentType, false);

            $result['last_data_id'] = $dataId;
            $result['last_message'] = '#' . $dataId . ': ' . $item['status'] . ' - ' . $item['message'];

            if (in_array($item['status'], ['converted', 'restored'], true))
            {
                $result['handled']++;
            }
            else if ($item['status'] === 'error')
            {
                $result['errors']++;
            }
            else
            {
                $result['skipped']++;
            }
        }

        return $result;
    }

    protected function countCandidates(string $contentType): int
    {
        $allowedContentTypesSql = $this->getAllowedContentTypesSql($contentType);
        $primaryContentTypesSql = $this->getPrimaryContentTypesSql($contentType);

        return (int)$this->db()->fetchOne(
            '
                SELECT COUNT(*)
                FROM (
                    SELECT ad.data_id
                    FROM xf_attachment_data AS ad
                    INNER JOIN xf_attachment AS a ON (a.data_id = ad.data_id)
                    WHERE ad.file_path = \'\'
                        AND ad.width > 0
                        AND ad.height > 0
                    GROUP BY ad.data_id
                    HAVING SUM(a.content_type IN (' . $primaryContentTypesSql . ')) > 0
                        AND SUM(a.content_type NOT IN (' . $allowedContentTypesSql . ')) = 0
                        AND SUM(
                            CASE
                                WHEN (a.temp_hash <> \'\' AND a.temp_hash IS NOT NULL)
                                    OR a.unassociated <> 0
                                    OR a.content_id <= 0
                                THEN 1
                                ELSE 0
                            END
                        ) = 0
                ) AS eligible
            '
        );
    }

    protected function countConverted(string $contentType): int
    {
        $allowedContentTypesSql = $this->getAllowedContentTypesSql($contentType);
        $primaryContentTypesSql = $this->getPrimaryContentTypesSql($contentType);

        return (int)$this->db()->fetchOne(
            '
                SELECT COUNT(*)
                FROM (
                    SELECT ad.data_id
                    FROM xf_attachment_data AS ad
                    INNER JOIN xf_attachment AS a ON (a.data_id = ad.data_id)
                    WHERE ad.file_path LIKE ?
                        AND ad.width > 0
                        AND ad.height > 0
                    GROUP BY ad.data_id
                    HAVING SUM(a.content_type IN (' . $primaryContentTypesSql . ')) > 0
                        AND SUM(a.content_type NOT IN (' . $allowedContentTypesSql . ')) = 0
                ) AS eligible
            ',
            'data://' . $this->targetPaths[$contentType] . '/%'
        );
    }

    protected function getCandidateDataIds(string $contentType, int $limit): array
    {
        return $this->getCandidateDataIdsAfter($contentType, 0, $limit, true);
    }

    protected function getCandidateDataIdsAfter(string $contentType, int $afterDataId, int $limit, bool $newestFirst = false): array
    {
        $allowedContentTypesSql = $this->getAllowedContentTypesSql($contentType);
        $primaryContentTypesSql = $this->getPrimaryContentTypesSql($contentType);

        return $this->db()->fetchAllColumn(
            '
                SELECT ad.data_id
                FROM xf_attachment_data AS ad
                INNER JOIN xf_attachment AS a ON (a.data_id = ad.data_id)
                WHERE ad.file_path = \'\'
                    AND ad.width > 0
                    AND ad.height > 0
                    AND ad.data_id > ?
                GROUP BY ad.data_id
                HAVING SUM(a.content_type IN (' . $primaryContentTypesSql . ')) > 0
                    AND SUM(a.content_type NOT IN (' . $allowedContentTypesSql . ')) = 0
                    AND SUM(
                        CASE
                            WHEN (a.temp_hash <> \'\' AND a.temp_hash IS NOT NULL)
                                OR a.unassociated <> 0
                                OR a.content_id <= 0
                            THEN 1
                            ELSE 0
                        END
                    ) = 0
                ORDER BY ad.data_id ' . ($newestFirst ? 'DESC' : 'ASC') . '
                LIMIT ' . (int)$limit,
            $afterDataId
        );
    }

    protected function getPublicDataIds(string $contentType, int $limit): array
    {
        return $this->getPublicDataIdsAfter($contentType, 0, $limit);
    }

    protected function getPublicDataIdsAfter(string $contentType, int $afterDataId, int $limit): array
    {
        $allowedContentTypesSql = $this->getAllowedContentTypesSql($contentType);
        $primaryContentTypesSql = $this->getPrimaryContentTypesSql($contentType);

        return $this->db()->fetchAllColumn(
            '
                SELECT ad.data_id
                FROM xf_attachment_data AS ad
                INNER JOIN xf_attachment AS a ON (a.data_id = ad.data_id)
                WHERE ad.file_path LIKE ?
                    AND ad.width > 0
                    AND ad.height > 0
                    AND ad.data_id > ?
                GROUP BY ad.data_id
                HAVING SUM(a.content_type IN (' . $primaryContentTypesSql . ')) > 0
                    AND SUM(a.content_type NOT IN (' . $allowedContentTypesSql . ')) = 0
                ORDER BY ad.data_id
                LIMIT ' . (int)$limit,
            ['data://' . $this->targetPaths[$contentType] . '/%', $afterDataId]
        );
    }

    protected function convertDataId(int $dataId, string $contentType, bool $dryRun): array
    {
        /** @var \XF\Entity\AttachmentData|null $data */
        $data = $this->em()->find('XF:AttachmentData', $dataId);
        if (!$data)
        {
            return $this->itemResult($dataId, '', 'skipped', 'Attachment data row was not found.');
        }

        $item = [
            'data_id' => $dataId,
            'filename' => $data->filename,
            'status' => 'skipped',
            'message' => '',
            'target_url' => '',
        ];

        if ($data->file_path !== '')
        {
            $item['message'] = 'Already uses a custom file_path.';
            return $item;
        }

        $extension = strtolower($data->extension);
        if (!File::isImageInlineDisplaySafe($extension))
        {
            $item['message'] = 'Not an inline-safe image attachment.';
            return $item;
        }

        $attachments = $this->finder('XF:Attachment')
            ->where('data_id', $dataId)
            ->fetch();

        if (!$attachments->count())
        {
            $item['message'] = 'No attachment rows reference this data.';
            return $item;
        }

        foreach ($attachments AS $attachment)
        {
            /** @var \XF\Entity\Attachment $attachment */
            if (!in_array($attachment->content_type, $this->getAllowedSourceContentTypes($contentType), true))
            {
                $item['message'] = 'Shared attachment data is referenced by an unsupported content type.';
                return $item;
            }

            if ($attachment->temp_hash || $attachment->unassociated || !$attachment->content_id)
            {
                $item['message'] = 'Attachment is temporary or unassociated.';
                return $item;
            }

            if (!$this->canGuestViewAttachment($attachment))
            {
                $item['message'] = 'Guest cannot view this attachment, so it will not be made public.';
                return $item;
            }
        }

        $newFilePath = $this->buildTargetFilePath($contentType, $extension);
        $oldPath = $data->getAbstractedDataPath();
        $newPath = $this->expandDataFilePath($newFilePath, $data);
        $item['target_url'] = $this->app->applyExternalDataUrl(substr($newPath, 7), true);

        if (!$this->app->fs()->has($oldPath))
        {
            $item['message'] = 'Source file is missing from the current filesystem.';
            return $item;
        }

        if ($dryRun)
        {
            $item['status'] = 'would_convert';
            $item['message'] = 'Eligible for conversion.';
            return $item;
        }

        try
        {
            $this->copyAbstractedPath($oldPath, $newPath);
            $data->file_path = $newFilePath;
            $data->save();
            File::deleteFromAbstractedPath($oldPath);

            $item['status'] = 'converted';
            $item['message'] = 'Converted to public R2 path.';
            return $item;
        }
        catch (\Throwable $e)
        {
            $item['status'] = 'error';
            $item['message'] = $e->getMessage();
            return $item;
        }
    }

    protected function restoreDataIdIfPrivate(int $dataId, string $contentType, bool $dryRun): array
    {
        /** @var \XF\Entity\AttachmentData|null $data */
        $data = $this->em()->find('XF:AttachmentData', $dataId);
        if (!$data)
        {
            return $this->itemResult($dataId, '', 'skipped', 'Attachment data row was not found.');
        }

        $item = [
            'data_id' => $dataId,
            'filename' => $data->filename,
            'status' => 'skipped',
            'message' => '',
            'target_url' => '',
        ];

        if (!$this->isTargetPublicPath($data->file_path, $contentType))
        {
            $item['message'] = 'Attachment data is not on the selected public CDN path.';
            return $item;
        }

        $attachments = $this->finder('XF:Attachment')
            ->where('data_id', $dataId)
            ->fetch();

        if (!$attachments->count())
        {
            $item['message'] = 'No attachment rows reference this data.';
            return $item;
        }

        $shouldRestore = false;
        foreach ($attachments AS $attachment)
        {
            /** @var \XF\Entity\Attachment $attachment */
            if (!in_array($attachment->content_type, $this->getAllowedSourceContentTypes($contentType), true))
            {
                $shouldRestore = true;
                $item['message'] = 'Shared attachment data is referenced by an unsupported content type.';
                break;
            }

            if ($attachment->temp_hash || $attachment->unassociated || !$attachment->content_id)
            {
                $shouldRestore = true;
                $item['message'] = 'Attachment is temporary or unassociated.';
                break;
            }

            if (!$this->canGuestViewAttachment($attachment))
            {
                $shouldRestore = true;
                $item['message'] = 'Guest can no longer view every reference to this attachment data.';
                break;
            }
        }

        if (!$shouldRestore)
        {
            $item['message'] = 'Still guest-viewable; public CDN path is allowed.';
            $item['target_url'] = Shift::getAttachmentDataPublicUrl($data, true) ?: '';
            return $item;
        }

        $oldPath = $data->getAbstractedDataPath();
        $newPath = $this->getDefaultInternalDataPath($data);

        if (!$this->app->fs()->has($oldPath))
        {
            $item['status'] = 'error';
            $item['message'] = 'Public source file is missing from the current filesystem.';
            return $item;
        }

        if ($dryRun)
        {
            $item['status'] = 'would_restore';
            return $item;
        }

        try
        {
            $this->copyAbstractedPath($oldPath, $newPath);
            $data->file_path = '';
            $data->save();
            File::deleteFromAbstractedPath($oldPath);

            $item['status'] = 'restored';
            $item['message'] = 'Moved back to internal attachment storage.';
            return $item;
        }
        catch (\Throwable $e)
        {
            $item['status'] = 'error';
            $item['message'] = $e->getMessage();
            return $item;
        }
    }

    protected function canGuestViewAttachment(\XF\Entity\Attachment $attachment): bool
    {
        $guest = $this->repository('XF:User')->getGuestUser();

        return (bool)\XF::asVisitor($guest, function () use ($attachment)
        {
            return $attachment->canView();
        });
    }

    protected function buildTargetFilePath(string $contentType, string $extension): string
    {
        return sprintf(
            'data://%s/%%FLOOR%%/%%DATA_ID%%-%%HASH%%.%s',
            $this->targetPaths[$contentType],
            $extension
        );
    }

    protected function getAllowedSourceContentTypes(string $contentType): array
    {
        return $this->sourceContentTypes[$contentType] ?? [$contentType];
    }

    protected function getPrimaryContentTypes(string $contentType): array
    {
        return $this->primaryContentTypes[$contentType] ?? [$contentType];
    }

    protected function getAllowedContentTypesSql(string $contentType): string
    {
        $quoted = [];
        foreach ($this->getAllowedSourceContentTypes($contentType) AS $allowedContentType)
        {
            $quoted[] = $this->db()->quote($allowedContentType);
        }

        return implode(', ', $quoted);
    }

    protected function getPrimaryContentTypesSql(string $contentType): string
    {
        $quoted = [];
        foreach ($this->getPrimaryContentTypes($contentType) AS $primaryContentType)
        {
            $quoted[] = $this->db()->quote($primaryContentType);
        }

        return implode(', ', $quoted);
    }

    protected function isTargetPublicPath(string $filePath, string $contentType): bool
    {
        return strpos($filePath, 'data://' . $this->targetPaths[$contentType] . '/') === 0;
    }

    protected function getDefaultInternalDataPath(\XF\Entity\AttachmentData $data): string
    {
        return sprintf(
            'internal-data://attachments/%d/%d-%s.data',
            floor($data->data_id / 1000),
            $data->data_id,
            $data->file_hash
        );
    }

    protected function expandDataFilePath(string $filePath, \XF\Entity\AttachmentData $data): string
    {
        return strtr($filePath, [
            '%FLOOR%' => floor($data->data_id / 1000),
            '%DATA_ID%' => $data->data_id,
            '%HASH%' => $data->file_hash,
        ]);
    }

    protected function copyAbstractedPath(string $sourcePath, string $targetPath): void
    {
        $stream = $this->app->fs()->readStream($sourcePath);
        if (!is_resource($stream))
        {
            throw new \RuntimeException('Unable to open source object for reading.');
        }

        try
        {
            $written = $this->app->fs()->putStream($targetPath, $stream);
        }
        finally
        {
            if (is_resource($stream))
            {
                @fclose($stream);
            }
        }

        if ($written === false)
        {
            throw new \RuntimeException('Unable to write target object.');
        }
    }

    protected function itemResult(int $dataId, string $filename, string $status, string $message): array
    {
        return [
            'data_id' => $dataId,
            'filename' => $filename,
            'status' => $status,
            'message' => $message,
            'target_url' => '',
        ];
    }
}
