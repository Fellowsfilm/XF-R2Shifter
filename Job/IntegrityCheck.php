<?php

namespace VersoBit\R2Shifter\Job;

use VersoBit\R2Shifter\Util\Shift;
use XF\Job\AbstractJob;
use XF\Job\JobResult;

class IntegrityCheck extends AbstractJob
{
	protected $defaultData = [
		'run_id' => 0,
		'content_filter' => 'all',
		'batch_limit' => 100,
		'max_runtime' => 20,
		'delay' => 30,
		'retry_failed_only' => false,
		'last_data_id' => 0,
		'checked_count' => 0,
		'ok_count' => 0,
		'missing_count' => 0,
		'denied_count' => 0,
		'transient_error_count' => 0,
		'unknown_count' => 0,
		'last_message' => '',
	];

	public function run($maxRunTime)
	{
		$runId = (int)$this->data['run_id'];
		if (!$runId)
		{
			return $this->complete();
		}

		$this->markRunRunning();

		$batchLimit = max(1, min(500, (int)$this->data['batch_limit']));
		$allowedRuntime = max(1, min(60, (int)$this->data['max_runtime']));
		$delay = max(0, min(300, (int)$this->data['delay']));
		if ($maxRunTime > 0)
		{
			$allowedRuntime = min($allowedRuntime, max(1, (int)$maxRunTime));
		}

		$stopTime = microtime(true) + $allowedRuntime;
		$rows = $this->fetchRows($batchLimit);

		if (!$rows)
		{
			$this->finishRun('complete', 'No more public CDN attachment rows matched this check.');
			return $this->complete();
		}

		$processed = 0;
		foreach ($rows AS $row)
		{
			if (microtime(true) >= $stopTime && $processed > 0)
			{
				break;
			}

			$this->checkRow($row);
			$this->data['last_data_id'] = (int)$row['data_id'];
			$processed++;
		}

		$this->syncRunCounters();

		if ($processed < count($rows))
		{
			return $this->continueJob($delay);
		}

		if (count($rows) < $batchLimit)
		{
			$this->finishRun('complete', 'Integrity check completed.');
			return $this->complete();
		}

		return $this->continueJob($delay);
	}

	protected function continueJob(int $delay = 0): JobResult
	{
		$result = new JobResult(
			false,
			$this->jobId,
			$this->data,
			$this->getStatusMessage(),
			$this->canCancel()
		);

		if ($delay > 0)
		{
			$result->continueDate = \XF::$time + $delay;
		}

		return $result;
	}

	protected function fetchRows(int $batchLimit): array
	{
		$db = $this->app->db();
		$where = $this->getContentFilterWhere('ad');
		$params = [(int)$this->data['last_data_id']];

		if ($this->data['retry_failed_only'])
		{
			return $db->fetchAll(
				'
					SELECT ad.data_id, ad.file_path, ad.file_hash, ad.filename,
						(
							SELECT GROUP_CONCAT(DISTINCT a.content_type ORDER BY a.content_type SEPARATOR ", ")
							FROM xf_attachment AS a
							WHERE a.data_id = ad.data_id
						) AS content_types
					FROM xf_vb_r2_integrity_issue AS i
					INNER JOIN xf_attachment_data AS ad ON
						(ad.data_id = i.data_id AND ad.file_path = i.file_path)
					WHERE i.resolved_date = 0
						AND ad.data_id > ?
						AND (' . $where . ')
					ORDER BY ad.data_id
					LIMIT ' . $batchLimit,
				$params
			);
		}

		return $db->fetchAll(
			'
				SELECT ad.data_id, ad.file_path, ad.file_hash, ad.filename,
					(
						SELECT GROUP_CONCAT(DISTINCT a.content_type ORDER BY a.content_type SEPARATOR ", ")
						FROM xf_attachment AS a
						WHERE a.data_id = ad.data_id
					) AS content_types
				FROM xf_attachment_data AS ad
				WHERE ad.data_id > ?
					AND (' . $where . ')
				ORDER BY ad.data_id
				LIMIT ' . $batchLimit,
			$params
		);
	}

	protected function getContentFilterWhere(string $alias): string
	{
		$field = $alias . '.file_path';
		$contentFilter = $this->data['content_filter'];

		if ($contentFilter === 'attachments')
		{
			return "{$field} LIKE 'data://pub-data/attachments/%' OR {$field} LIKE '%DATA%/pub-data/attachments/%'";
		}

		if ($contentFilter === 'media')
		{
			return "{$field} LIKE 'data://pub-data/media/%' OR {$field} LIKE '%DATA%/pub-data/media/%'";
		}

		return "{$field} LIKE 'data://pub-data/attachments/%'
			OR {$field} LIKE '%DATA%/pub-data/attachments/%'
			OR {$field} LIKE 'data://pub-data/media/%'
			OR {$field} LIKE '%DATA%/pub-data/media/%'";
	}

	protected function checkRow(array $row): void
	{
		$url = Shift::buildPublicUrlFromFilePath(
			(string)$row['file_path'],
			(int)$row['data_id'],
			(string)$row['file_hash'],
			true
		);

		if (!$url)
		{
			$this->recordResult($row, 'unknown', 0, 'Could not build a CDN URL for this public path.');
			return;
		}

		$result = $this->checkUrl($url);
		$this->recordResult($row, $result['status'], $result['http_status'], $result['error_message'], $url);
	}

	protected function checkUrl(string $url): array
	{
		$client = $this->app->http()->client();
		$options = [
			'exceptions' => false,
			'timeout' => 6,
			'connect_timeout' => 3,
			'headers' => [
				'User-Agent' => 'Fellowsfilm R2 Shifter Integrity/1.0',
			],
		];

		try
		{
			$response = $client->head($url, $options);
			$httpStatus = (int)$response->getStatusCode();

			if ($this->isOkHttpStatus($httpStatus))
			{
				return $this->result('ok', $httpStatus);
			}

			if ($this->shouldRangeFallback($httpStatus))
			{
				$getOptions = $options;
				$getOptions['headers']['Range'] = 'bytes=0-0';
				$response = $client->get($url, $getOptions);
				$httpStatus = (int)$response->getStatusCode();
			}

			if ($this->isOkHttpStatus($httpStatus) || $httpStatus === 206)
			{
				return $this->result('ok', $httpStatus);
			}

			if ($httpStatus === 404 || $httpStatus === 410)
			{
				return $this->result('missing', $httpStatus);
			}

			if ($httpStatus === 401 || $httpStatus === 403)
			{
				return $this->result('denied', $httpStatus);
			}

			if ($httpStatus === 429 || $httpStatus >= 500)
			{
				return $this->result('transient_error', $httpStatus);
			}

			return $this->result('unknown', $httpStatus);
		}
		catch (\Throwable $e)
		{
			return $this->result('transient_error', 0, $e->getMessage());
		}
	}

	protected function shouldRangeFallback(int $httpStatus): bool
	{
		return $httpStatus === 0
			|| $httpStatus === 403
			|| $httpStatus === 405
			|| $httpStatus >= 500;
	}

	protected function isOkHttpStatus(int $httpStatus): bool
	{
		return $httpStatus >= 200 && $httpStatus < 400;
	}

	protected function result(string $status, int $httpStatus, string $errorMessage = ''): array
	{
		return [
			'status' => $status,
			'http_status' => $httpStatus,
			'error_message' => $errorMessage,
		];
	}

	protected function recordResult(array $row, string $status, int $httpStatus, string $errorMessage = '', string $url = ''): void
	{
		$db = $this->app->db();
		$counter = $status . '_count';
		if (!array_key_exists($counter, $this->data))
		{
			$counter = 'unknown_count';
		}

		$this->data['checked_count']++;
		$this->data[$counter]++;
		$this->data['last_message'] = sprintf(
			'#%d %s: %s',
			$row['data_id'],
			$row['filename'],
			$status
		);

		if ($status === 'ok')
		{
			$db->query(
				'
					UPDATE xf_vb_r2_integrity_issue
					SET status = ?,
						http_status = ?,
						error_message = ?,
						last_checked_date = ?,
						resolved_date = ?,
						check_count = check_count + 1
					WHERE data_id = ?
						AND file_path = ?
				',
				[
					'ok',
					$httpStatus,
					'',
					\XF::$time,
					\XF::$time,
					(int)$row['data_id'],
					(string)$row['file_path'],
				]
			);
			return;
		}

		$db->query(
			'
				INSERT INTO xf_vb_r2_integrity_issue
					(data_id, filename, content_types, file_path, cdn_url, status, http_status, error_message, first_seen_date, last_checked_date, resolved_date, check_count)
				VALUES
					(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 1)
				ON DUPLICATE KEY UPDATE
					filename = VALUES(filename),
					content_types = VALUES(content_types),
					cdn_url = VALUES(cdn_url),
					status = VALUES(status),
					http_status = VALUES(http_status),
					error_message = VALUES(error_message),
					last_checked_date = VALUES(last_checked_date),
					resolved_date = 0,
					check_count = check_count + 1
			',
			[
				(int)$row['data_id'],
				(string)$row['filename'],
				(string)($row['content_types'] ?? ''),
				(string)$row['file_path'],
				$url,
				$status,
				$httpStatus,
				substr($errorMessage, 0, 255),
				\XF::$time,
				\XF::$time,
			]
		);
	}

	protected function markRunRunning(): void
	{
		$this->app->db()->query(
			'
				UPDATE xf_vb_r2_integrity_run
				SET status = ?
				WHERE run_id = ?
					AND status = ?
			',
			['running', (int)$this->data['run_id'], 'queued']
		);
	}

	protected function syncRunCounters(): void
	{
		$this->app->db()->update(
			'xf_vb_r2_integrity_run',
			[
				'last_data_id' => (int)$this->data['last_data_id'],
				'checked_count' => (int)$this->data['checked_count'],
				'ok_count' => (int)$this->data['ok_count'],
				'missing_count' => (int)$this->data['missing_count'],
				'denied_count' => (int)$this->data['denied_count'],
				'transient_error_count' => (int)$this->data['transient_error_count'],
				'unknown_count' => (int)$this->data['unknown_count'],
				'message' => substr((string)$this->data['last_message'], 0, 255),
			],
			'run_id = ?',
			[(int)$this->data['run_id']]
		);
	}

	protected function finishRun(string $status, string $message): void
	{
		$this->syncRunCounters();
		$this->app->db()->update(
			'xf_vb_r2_integrity_run',
			[
				'status' => $status,
				'end_date' => \XF::$time,
				'message' => $message,
			],
			'run_id = ?',
			[(int)$this->data['run_id']]
		);
	}

	public function getStatusMessage()
	{
		return sprintf(
			'R2 Shifter is checking CDN integrity. Last data ID: %d; checked: %d; missing: %d; transient: %d.',
			$this->data['last_data_id'],
			$this->data['checked_count'],
			$this->data['missing_count'],
			$this->data['transient_error_count']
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
