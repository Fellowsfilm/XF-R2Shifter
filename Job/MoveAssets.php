<?php

namespace VersoBit\R2Shifter\Job;

use XF\Job\AbstractJob;
use XF\Job\JobResult;

class MoveAssets extends AbstractJob
{
    protected $defaultData = [
        'content_type' => 'post',
        'direction' => 'to_public',
        'batch_limit' => 25,
        'delay' => 30,
        'last_data_id' => 0,
        'processed' => 0,
        'handled' => 0,
        'skipped' => 0,
        'errors' => 0,
        'started_at' => 0,
        'last_message' => '',
    ];

    public function run($maxRunTime)
    {
        if (!$this->data['started_at'])
        {
            $this->data['started_at'] = \XF::$time;
        }

        $contentType = $this->data['content_type'];
        $direction = $this->data['direction'] === 'to_internal' ? 'to_internal' : 'to_public';
        $batchLimit = max(1, min(100, (int)$this->data['batch_limit']));
        $delay = max(0, min(300, (int)$this->data['delay']));

        /** @var \VersoBit\R2Shifter\Service\Converter $converter */
        $converter = $this->app->service('VersoBit\R2Shifter:Converter');
        $result = $converter->processQueuedBatch(
            $contentType,
            $direction,
            (int)$this->data['last_data_id'],
            $batchLimit
        );

        if ($result['complete'])
        {
            return $this->complete();
        }

        $this->data['last_data_id'] = $result['last_data_id'];
        $this->data['processed'] += $result['requested'];
        $this->data['handled'] += $result['handled'];
        $this->data['skipped'] += $result['skipped'];
        $this->data['errors'] += $result['errors'];
        $this->data['last_message'] = $result['last_message'];
        $this->data['batch_limit'] = $batchLimit;
        $this->data['delay'] = $delay;

        $jobResult = new JobResult(
            false,
            $this->jobId,
            $this->data,
            $this->getStatusMessage(),
            $this->canCancel()
        );

        if ($delay > 0)
        {
            $jobResult->continueDate = \XF::$time + $delay;
        }

        return $jobResult;
    }

    public function getStatusMessage()
    {
        $direction = $this->data['direction'] === 'to_internal'
            ? 'restoring private CDN assets'
            : 'publishing guest-visible assets';

        return sprintf(
            'R2 Shifter is %s for %s. Last data ID: %d; handled: %d; skipped: %d; errors: %d.',
            $direction,
            $this->data['content_type'],
            $this->data['last_data_id'],
            $this->data['handled'],
            $this->data['skipped'],
            $this->data['errors']
        );
    }

    public function canCancel()
    {
        return true;
    }

    public function canTriggerByChoice()
    {
        return true;
    }
}
