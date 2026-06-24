<?php

namespace VersoBit\R2Shifter;

use XF\AddOn\AbstractSetup;
use XF\AddOn\StepRunnerInstallTrait;
use XF\AddOn\StepRunnerUninstallTrait;
use XF\AddOn\StepRunnerUpgradeTrait;
use XF\Db\Schema\Create;

class Setup extends AbstractSetup
{
	use StepRunnerInstallTrait;
	use StepRunnerUpgradeTrait;
	use StepRunnerUninstallTrait;

	public function installStep1()
	{
		$this->createIntegrityTables();
	}

	public function upgrade1000900Step1()
	{
		$this->createIntegrityTables();
	}

	public function uninstallStep1()
	{
		$this->schemaManager()->dropTable('xf_vb_r2_integrity_issue');
		$this->schemaManager()->dropTable('xf_vb_r2_integrity_run');
	}

	protected function createIntegrityTables(): void
	{
		if (!$this->schemaManager()->tableExists('xf_vb_r2_integrity_run'))
		{
			$this->schemaManager()->createTable('xf_vb_r2_integrity_run', function(Create $table)
			{
				$table->addColumn('run_id', 'int')->autoIncrement();
				$table->addColumn('start_date', 'int')->setDefault(0);
				$table->addColumn('end_date', 'int')->setDefault(0);
				$table->addColumn('status', 'varchar', 25)->setDefault('running');
				$table->addColumn('content_filter', 'varchar', 25)->setDefault('all');
				$table->addColumn('batch_limit', 'smallint')->setDefault(100);
				$table->addColumn('max_runtime', 'smallint')->setDefault(20);
				$table->addColumn('started_user_id', 'int')->setDefault(0);
				$table->addColumn('last_data_id', 'int')->setDefault(0);
				$table->addColumn('checked_count', 'int')->setDefault(0);
				$table->addColumn('ok_count', 'int')->setDefault(0);
				$table->addColumn('missing_count', 'int')->setDefault(0);
				$table->addColumn('denied_count', 'int')->setDefault(0);
				$table->addColumn('transient_error_count', 'int')->setDefault(0);
				$table->addColumn('unknown_count', 'int')->setDefault(0);
				$table->addColumn('message', 'varchar', 255)->setDefault('');
				$table->addKey(['status', 'start_date']);
			});
		}

		if (!$this->schemaManager()->tableExists('xf_vb_r2_integrity_issue'))
		{
			$this->schemaManager()->createTable('xf_vb_r2_integrity_issue', function(Create $table)
			{
				$table->addColumn('issue_id', 'int')->autoIncrement();
				$table->addColumn('data_id', 'int');
				$table->addColumn('filename', 'varchar', 255)->setDefault('');
				$table->addColumn('content_types', 'varchar', 255)->setDefault('');
				$table->addColumn('file_path', 'varchar', 250);
				$table->addColumn('cdn_url', 'varchar', 512)->setDefault('');
				$table->addColumn('status', 'varchar', 25)->setDefault('unknown');
				$table->addColumn('http_status', 'smallint')->setDefault(0);
				$table->addColumn('error_message', 'varchar', 255)->setDefault('');
				$table->addColumn('first_seen_date', 'int')->setDefault(0);
				$table->addColumn('last_checked_date', 'int')->setDefault(0);
				$table->addColumn('resolved_date', 'int')->setDefault(0);
				$table->addColumn('check_count', 'int')->setDefault(0);
				$table->addUniqueKey(['data_id', 'file_path'], 'data_file_path');
				$table->addKey(['status', 'resolved_date']);
				$table->addKey('last_checked_date');
			});
		}
	}
}
