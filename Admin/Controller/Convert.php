<?php

namespace VersoBit\R2Shifter\Admin\Controller;

use XF\Admin\Controller\AbstractController;
use XF\Mvc\ParameterBag;

class Convert extends AbstractController
{
    protected function preDispatchController($action, ParameterBag $params)
    {
        $this->assertAdminPermission('cron');
    }

    public function actionIndex()
    {
        return $this->view(
            'VersoBit\R2Shifter:Convert\Index',
            'vb_r2shifter_convert',
            $this->getIndexViewParams()
        );
    }

    public function actionRun()
    {
        $this->assertPostOnly();

        $input = $this->filter([
            'content_type' => 'str',
            'direction' => 'str',
            'batch_limit' => 'uint',
            'dry_run' => 'bool',
        ]);

        $contentType = $input['content_type'] ?: 'post';
        $direction = $input['direction'] ?: 'to_public';
        $batchLimit = $input['batch_limit'] ?: 25;

        $converter = $this->getConverterService();
        if ($direction === 'to_internal')
        {
            $result = $converter->restorePrivateBatch(
                $contentType,
                $batchLimit,
                $input['dry_run']
            );
        }
        else
        {
            $result = $converter->convertBatch(
                $contentType,
                $batchLimit,
                $input['dry_run']
            );
        }

        $viewParams = $this->getIndexViewParams([
            'stats' => $result['stats'],
            'result' => $result,
        ]);

        return $this->view(
            'VersoBit\R2Shifter:Convert\Index',
            'vb_r2shifter_convert',
            $viewParams
        );
    }

    public function actionEnqueue()
    {
        $this->assertPostOnly();

        $input = $this->filter([
            'content_type' => 'str',
            'direction' => 'str',
            'batch_limit' => 'uint',
            'delay' => 'uint',
        ]);

        $direction = $input['direction'] === 'to_internal' ? 'to_internal' : 'to_public';
        $batchLimit = $input['batch_limit'] ?: 25;
        $delay = $input['delay'] ?: 30;
        $contentTypes = $this->normalizeContentTypes($input['content_type'] ?: 'all');
        $jobIds = [];

        foreach ($contentTypes AS $contentType)
        {
            $uniqueKey = $this->getMoveJobUniqueKey($direction, $contentType);
            $jobIds[$contentType] = $this->app->jobManager()->enqueueUnique(
                $uniqueKey,
                'VersoBit\R2Shifter\Job\MoveAssets',
                [
                    'content_type' => $contentType,
                    'direction' => $direction,
                    'batch_limit' => max(1, min(100, $batchLimit)),
                    'delay' => max(0, min(300, $delay)),
                    'last_data_id' => 0,
                    'processed' => 0,
                    'handled' => 0,
                    'skipped' => 0,
                    'errors' => 0,
                    'started_at' => \XF::$time,
                ],
                false
            );
        }

        $viewParams = $this->getIndexViewParams([
            'queueResult' => [
                'direction' => $direction,
                'direction_label' => $direction === 'to_internal' ? 'private restore' : 'public CDN',
                'content_types' => $contentTypes,
                'content_type_label' => $this->getContentTypeLabel($contentTypes),
                'job_ids' => $jobIds,
                'batch_limit' => max(1, min(100, $batchLimit)),
                'delay' => max(0, min(300, $delay)),
            ],
        ]);

        return $this->view(
            'VersoBit\R2Shifter:Convert\Index',
            'vb_r2shifter_convert',
            $viewParams
        );
    }

    public function actionCancel()
    {
        $this->assertPostOnly();

        $input = $this->filter([
            'unique_key' => 'str',
        ]);

        if ($input['unique_key'])
        {
            $this->app->jobManager()->cancelUniqueJob($input['unique_key']);
        }

        return $this->redirect($this->buildLink('vb-r2-shifter'));
    }

    public function actionIntegrityEnqueue()
    {
        $this->assertPostOnly();

        $input = $this->filter([
            'content_filter' => 'str',
            'batch_limit' => 'uint',
            'max_runtime' => 'uint',
            'retry_failed_only' => 'bool',
        ]);

        $contentFilter = $this->normalizeIntegrityContentFilter($input['content_filter'] ?: 'all');
        $batchLimit = max(1, min(500, $input['batch_limit'] ?: 100));
        $maxRuntime = max(1, min(60, $input['max_runtime'] ?: 20));

        $db = $this->app->db();
        $db->insert('xf_vb_r2_integrity_run', [
            'start_date' => \XF::$time,
            'status' => 'running',
            'content_filter' => $contentFilter,
            'batch_limit' => $batchLimit,
            'max_runtime' => $maxRuntime,
            'started_user_id' => \XF::visitor()->user_id,
        ]);
        $runId = $db->lastInsertId();

        $jobId = $this->app->jobManager()->enqueueUnique(
            'vbR2Shifter:integrity',
            'VersoBit\R2Shifter\Job\IntegrityCheck',
	            [
	                'run_id' => $runId,
	                'content_filter' => $contentFilter,
	                'batch_limit' => $batchLimit,
	                'max_runtime' => $maxRuntime,
	                'delay' => 30,
	                'retry_failed_only' => $input['retry_failed_only'],
	            ],
	            false
	        );

        return $this->view(
            'VersoBit\R2Shifter:Convert\Index',
            'vb_r2shifter_convert',
            $this->getIndexViewParams([
                'integrityQueueResult' => [
                    'run_id' => $runId,
                    'job_id' => $jobId,
                    'content_filter' => $contentFilter,
                    'batch_limit' => $batchLimit,
                    'max_runtime' => $maxRuntime,
                    'retry_failed_only' => $input['retry_failed_only'],
                ],
            ])
        );
    }

    public function actionIntegrityClearResolved()
    {
        $this->assertPostOnly();

        $deleted = $this->app->db()->delete(
            'xf_vb_r2_integrity_issue',
            'resolved_date > 0'
        );

        return $this->view(
            'VersoBit\R2Shifter:Convert\Index',
            'vb_r2shifter_convert',
            $this->getIndexViewParams([
                'integrityClearResult' => [
                    'deleted' => $deleted,
                ],
            ])
        );
    }

    protected function getIndexViewParams(array $overrides = []): array
    {
        return array_replace([
            'stats' => $this->getConverterService()->getStats(),
            'result' => null,
            'queueResult' => null,
            'activeJobs' => $this->getActiveMoveJobs(),
            'integrityQueueResult' => null,
            'integrityClearResult' => null,
            'integritySummary' => $this->getIntegritySummary(),
            'integrityIssues' => $this->getIntegrityIssues(),
            'activeIntegrityJobs' => $this->getActiveIntegrityJobs(),
        ], $overrides);
    }

    protected function getConverterService(): \VersoBit\R2Shifter\Service\Converter
    {
        return $this->service('VersoBit\R2Shifter:Converter');
    }

    protected function normalizeContentTypes(string $contentType): array
    {
        $supported = $this->getSupportedContentTypes();
        if (in_array($contentType, $supported, true))
        {
            return [$contentType];
        }

        return $supported;
    }

    protected function getSupportedContentTypes(): array
    {
        return [
            'post',
            'resource_update',
            'profile_post',
            'xfmg_media',
        ];
    }

    protected function getMoveJobUniqueKey(string $direction, string $contentType): string
    {
        return 'vbR2Shifter:' . $direction . ':' . $contentType;
    }

    protected function getActiveMoveJobs(): array
    {
        $rows = $this->app->db()->fetchAll(
            '
                SELECT job_id, unique_key, execute_data, trigger_date, last_run_date
                FROM xf_job
                WHERE execute_class = ?
                ORDER BY job_id
            ',
            'VersoBit\R2Shifter\Job\MoveAssets'
        );

        $jobs = [];
        foreach ($rows AS $row)
        {
            $data = @unserialize($row['execute_data']);
            if (!is_array($data))
            {
                $data = [];
            }

            $jobs[] = [
                'job_id' => $row['job_id'],
                'unique_key' => $row['unique_key'],
                'trigger_date' => $row['trigger_date'],
                'last_run_date' => $row['last_run_date'],
                'content_type' => $data['content_type'] ?? '',
                'direction' => $data['direction'] ?? '',
                'batch_limit' => $data['batch_limit'] ?? 0,
                'delay' => $data['delay'] ?? 0,
                'last_data_id' => $data['last_data_id'] ?? 0,
                'processed' => $data['processed'] ?? 0,
                'handled' => $data['handled'] ?? 0,
                'skipped' => $data['skipped'] ?? 0,
                'errors' => $data['errors'] ?? 0,
                'last_message' => $data['last_message'] ?? '',
                'started_at' => $data['started_at'] ?? 0,
                'direction_label' => ($data['direction'] ?? '') === 'to_internal' ? 'Private restore' : 'Public CDN migration',
                'content_type_label' => $this->getContentTypeLabel([($data['content_type'] ?? '')]),
            ];
        }

        return $jobs;
    }

    protected function normalizeIntegrityContentFilter(string $contentFilter): string
    {
        if (in_array($contentFilter, ['all', 'attachments', 'media'], true))
        {
            return $contentFilter;
        }

        return 'all';
    }

    protected function getIntegritySummary(): array
    {
        $db = $this->app->db();
        $lastRun = $db->fetchRow(
            '
                SELECT *
                FROM xf_vb_r2_integrity_run
                ORDER BY run_id DESC
                LIMIT 1
            '
        ) ?: null;

        $issueCounts = $db->fetchRow(
            '
                SELECT COUNT(*) AS unresolved_count,
                    SUM(status = \'missing\') AS missing_count,
                    SUM(status = \'denied\') AS denied_count,
                    SUM(status = \'transient_error\') AS transient_error_count,
                    SUM(status = \'unknown\') AS unknown_count
                FROM xf_vb_r2_integrity_issue
                WHERE resolved_date = 0
            '
        ) ?: [];

        return [
            'last_run' => $lastRun,
            'unresolved_count' => (int)($issueCounts['unresolved_count'] ?? 0),
            'missing_count' => (int)($issueCounts['missing_count'] ?? 0),
            'denied_count' => (int)($issueCounts['denied_count'] ?? 0),
            'transient_error_count' => (int)($issueCounts['transient_error_count'] ?? 0),
            'unknown_count' => (int)($issueCounts['unknown_count'] ?? 0),
        ];
    }

    protected function getIntegrityIssues(): array
    {
        return $this->app->db()->fetchAll(
            '
                SELECT *
                FROM xf_vb_r2_integrity_issue
                WHERE resolved_date = 0
                ORDER BY last_checked_date DESC, issue_id DESC
                LIMIT 50
            '
        );
    }

    protected function getActiveIntegrityJobs(): array
    {
        $rows = $this->app->db()->fetchAll(
            '
                SELECT job_id, unique_key, execute_data, trigger_date, last_run_date
                FROM xf_job
                WHERE execute_class = ?
                ORDER BY job_id
            ',
            'VersoBit\R2Shifter\Job\IntegrityCheck'
        );

        $jobs = [];
        foreach ($rows AS $row)
        {
            $data = @unserialize($row['execute_data']);
            if (!is_array($data))
            {
                $data = [];
            }

            $jobs[] = [
                'job_id' => $row['job_id'],
                'unique_key' => $row['unique_key'],
                'trigger_date' => $row['trigger_date'],
                'last_run_date' => $row['last_run_date'],
                'run_id' => $data['run_id'] ?? 0,
                'content_filter' => $data['content_filter'] ?? 'all',
                'batch_limit' => $data['batch_limit'] ?? 0,
                'max_runtime' => $data['max_runtime'] ?? 0,
                'retry_failed_only' => $data['retry_failed_only'] ?? false,
                'last_data_id' => $data['last_data_id'] ?? 0,
                'checked_count' => $data['checked_count'] ?? 0,
                'missing_count' => $data['missing_count'] ?? 0,
                'transient_error_count' => $data['transient_error_count'] ?? 0,
                'last_message' => $data['last_message'] ?? '',
            ];
        }

        return $jobs;
    }

    protected function getContentTypeLabel(array $contentTypes): string
    {
        $labels = [];
        foreach ($contentTypes AS $contentType)
        {
            if ($contentType === 'post')
            {
                $labels[] = 'forum post images';
            }
            else if ($contentType === 'resource_update')
            {
                $labels[] = 'resource content images';
            }
            else if ($contentType === 'profile_post')
            {
                $labels[] = 'profile post images';
            }
            else if ($contentType === 'xfmg_media')
            {
                $labels[] = 'XFMG media images';
            }
        }

        return $labels ? implode(' and ', $labels) : 'selected content';
    }
}
