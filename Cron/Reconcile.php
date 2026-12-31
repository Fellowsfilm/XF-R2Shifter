<?php

namespace VersoBit\R2Shifter\Cron;

class Reconcile
{
	public static function restorePrivatePublicAssets(): void
	{
		$converter = \XF::app()->service('VersoBit\R2Shifter:Converter');

		foreach (['post', 'xfmg_media', 'resource_update', 'profile_post'] AS $contentType)
		{
			$converter->restorePrivateBatch($contentType, 25, false);
		}
	}

	public static function publishGuestVisibleAssets(): void
	{
		$converter = \XF::app()->service('VersoBit\R2Shifter:Converter');

		foreach (['post', 'xfmg_media', 'resource_update', 'profile_post'] AS $contentType)
		{
			$converter->convertBatch($contentType, 10, false);
		}
	}

	public static function enqueueIntegrityCheck(): void
	{
		$app = \XF::app();
		$db = $app->db();

		$db->insert('xf_vb_r2_integrity_run', [
			'start_date' => \XF::$time,
			'status' => 'running',
			'content_filter' => 'all',
			'batch_limit' => 100,
			'max_runtime' => 20,
			'started_user_id' => 0,
		]);
		$runId = $db->lastInsertId();

		$app->jobManager()->enqueueUnique(
			'vbR2Shifter:integrity',
				'VersoBit\R2Shifter\Job\IntegrityCheck',
				[
					'run_id' => $runId,
					'content_filter' => 'all',
					'batch_limit' => 100,
					'max_runtime' => 20,
					'delay' => 30,
					'retry_failed_only' => false,
				],
				false
			);
		}
	}
