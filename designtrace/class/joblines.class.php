<?php
/* Copyright (C) 2026		Kye McIntyre
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 *	\file       designtrace/class/joblines.class.php
 *	\ingroup    designtrace
 *	\brief      Parts of a production job: outputs, steps, planned materials and attempts
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';


/**
 * Common base of the job's parts: no extrafields, no entity of their own (the job's), records changed only through Job
 */
abstract class DesignTraceJobPart extends CommonObject
{
	/** @var string */
	public $module = 'designtrace';
	/** @var int<0,2> */
	public $ismultientitymanaged = 0;
	/** @var int<0,1> */
	public $isextrafieldmanaged = 0;

	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Insert (date_creation set first: see CLAUDE.md, createCommon() pitfall)
	 *
	 * @param	User	$user	User
	 * @return	int				Id, <0 if KO
	 */
	public function create(User $user)
	{
		if (empty($this->date_creation)) {
			$this->date_creation = dol_now();
		}
		return $this->createCommon($user, 1);
	}

	/**
	 * Load
	 *
	 * @param	int		$id		Id
	 * @return	int				>0 if found, 0 if not, <0 if KO
	 */
	public function fetch($id)
	{
		return $this->fetchCommon($id);
	}

	/**
	 * Save
	 *
	 * @param	User	$user	User
	 * @return	int				>0 if OK, <0 if KO
	 */
	public function update(User $user)
	{
		return $this->updateCommon($user, 1);
	}

	/**
	 * Delete
	 *
	 * @param	User	$user	User
	 * @return	int				>0 if OK, <0 if KO
	 */
	public function delete(User $user)
	{
		return $this->deleteCommon($user, 1);
	}

	/**
	 * Records of this kind under a parent, in order
	 *
	 * @param	string	$parentfield	Parent column
	 * @param	int		$parentid		Parent id
	 * @param	string	$order			ORDER BY columns
	 * @return	static[]				Records (empty on error)
	 */
	public function fetchAllFor($parentfield, $parentid, $order = 'position ASC, rowid ASC')
	{
		$records = array();
		$sql = "SELECT rowid FROM ".$this->db->prefix().$this->table_element." WHERE ".$this->db->sanitize($parentfield)." = ".((int) $parentid);
		$sql .= " ORDER BY ".$order;
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$record = new static($this->db);
			if ($record->fetch((int) $obj->rowid) > 0) {
				$records[] = $record;
			}
		}
		return $records;
	}
}


/**
 * What a job makes
 */
class JobOutput extends DesignTraceJobPart
{
	/** @var string */
	public $element = 'joboutput';
	/** @var string */
	public $table_element = 'designtrace_joboutput';

	const KIND_ORDER_LINE = 1;	// A line of the job's customer order
	const KIND_REVISION = 2;	// A revision and a quantity (internal and prototype jobs)
	const KIND_PRODUCT = 3;		// A plain product or a label, e.g. a customer's own STL (no design record)
	const KIND_QUOTE_LINE = 4;	// A line of the job's quote, until the quote becomes an order (then an order line)

	/** @var array<string,array<string,mixed>> */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "TechnicalID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "0"),
		"fk_job" => array("type" => "integer", "label" => "Job", "enabled" => "1", 'position' => 10, 'notnull' => 1, "visible" => "0"),
		"position" => array("type" => "integer", "label" => "Position", "enabled" => "1", 'position' => 20, 'notnull' => 1, "visible" => "0", "default" => "0"),
		"kind" => array("type" => "integer", "label" => "JobOutputKind", "enabled" => "1", 'position' => 30, 'notnull' => 1, "visible" => "1"),
		"fk_commandedet" => array("type" => "integer", "label" => "OrderLine", "enabled" => "1", 'position' => 40, 'notnull' => 0, "visible" => "1"),
		"fk_propaldet" => array("type" => "integer", "label" => "JobQuoteLine", "enabled" => "1", 'position' => 41, 'notnull' => 0, "visible" => "0"),
		"fk_revision" => array("type" => "integer", "label" => "ComponentRevision", "enabled" => "1", 'position' => 50, 'notnull' => 0, "visible" => "1"),
		"fk_product" => array("type" => "integer", "label" => "Product", "enabled" => "1", 'position' => 60, 'notnull' => 0, "visible" => "1"),
		"label" => array("type" => "varchar(255)", "label" => "Label", "enabled" => "1", 'position' => 70, 'notnull' => 0, "visible" => "1"),
		"qty" => array("type" => "double(24,8)", "label" => "Qty", "enabled" => "1", 'position' => 80, 'notnull' => 1, "visible" => "1", "default" => "1"),
		"qty_good" => array("type" => "double(24,8)", "label" => "JobQtyGood", "enabled" => "1", 'position' => 90, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"qty_scrap" => array("type" => "double(24,8)", "label" => "JobQtyScrap", "enabled" => "1", 'position' => 100, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"qty_stocked" => array("type" => "double(24,8)", "label" => "JobQtyStocked", "enabled" => "1", 'position' => 110, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"date_creation" => array("type" => "datetime", "label" => "DateCreation", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-2"),
		"tms" => array("type" => "timestamp", "label" => "DateModification", "enabled" => "1", 'position' => 501, 'notnull' => 0, "visible" => "-2"),
		"fk_user_creat" => array("type" => "integer", "label" => "UserAuthor", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2"),
	);
	public $rowid;
	public $qty_stocked;
	public $fk_job;
	public $position;
	public $kind;
	public $fk_commandedet;
	public $fk_propaldet;
	public $fk_revision;
	public $fk_product;
	public $label;
	public $qty;
	public $qty_good;
	public $qty_scrap;
	public $date_creation;
	public $tms;
	public $fk_user_creat;

	/**
	 * Whether enough good parts are made
	 *
	 * @return	bool
	 */
	public function isComplete()
	{
		return (float) $this->qty_good + 1e-9 >= (float) $this->qty;
	}
}


/**
 * One step of an output's route
 */
class JobStep extends DesignTraceJobPart
{
	/** @var string */
	public $element = 'jobstep';
	/** @var string */
	public $table_element = 'designtrace_jobstep';

	const TYPE_PRINT = 1;
	const TYPE_MACHINE = 2;
	const TYPE_POSTPROCESS = 3;
	const TYPE_PAINT = 4;
	const TYPE_ASSEMBLE = 5;
	const TYPE_QC = 6;

	const STATUS_TODO = 0;
	const STATUS_DOING = 1;
	const STATUS_DONE = 2;
	const STATUS_SKIPPED = 3;

	/** @var array<string,array<string,mixed>> */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "TechnicalID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "0"),
		"fk_output" => array("type" => "integer", "label" => "JobOutput", "enabled" => "1", 'position' => 10, 'notnull' => 1, "visible" => "0"),
		"position" => array("type" => "integer", "label" => "Position", "enabled" => "1", 'position' => 20, 'notnull' => 1, "visible" => "0", "default" => "0"),
		"label" => array("type" => "varchar(255)", "label" => "Label", "enabled" => "1", 'position' => 30, 'notnull' => 1, "visible" => "1"),
		"type" => array("type" => "integer", "label" => "JobStepType", "enabled" => "1", 'position' => 40, 'notnull' => 1, "visible" => "1", "default" => "1"),
		"fk_resource" => array("type" => "integer", "label" => "JobMachine", "enabled" => "1", 'position' => 50, 'notnull' => 0, "visible" => "1"),
		"planned_minutes" => array("type" => "integer", "label" => "JobPlannedMinutes", "enabled" => "1", 'position' => 60, 'notnull' => 0, "visible" => "1"),
		"labour_minutes" => array("type" => "integer", "label" => "JobLabourMinutes", "enabled" => "1", 'position' => 65, 'notnull' => 0, "visible" => "1"),
		"fk_labour_service" => array("type" => "integer:Product:product/class/product.class.php", "label" => "JobLabourService", "enabled" => "1", 'position' => 66, 'notnull' => 0, "visible" => "1"),
		"fk_machine_service" => array("type" => "integer:Product:product/class/product.class.php", "label" => "JobMachineService", "enabled" => "1", 'position' => 67, 'notnull' => 0, "visible" => "1"),
		"status" => array("type" => "integer", "label" => "Status", "enabled" => "1", 'position' => 70, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"queue_position" => array("type" => "integer", "label" => "JobQueuePosition", "enabled" => "1", 'position' => 75, 'notnull' => 0, "visible" => "0"),
		"date_start" => array("type" => "datetime", "label" => "DateStart", "enabled" => "1", 'position' => 80, 'notnull' => 0, "visible" => "1"),
		"date_end" => array("type" => "datetime", "label" => "DateEnd", "enabled" => "1", 'position' => 90, 'notnull' => 0, "visible" => "1"),
		"date_creation" => array("type" => "datetime", "label" => "DateCreation", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-2"),
		"tms" => array("type" => "timestamp", "label" => "DateModification", "enabled" => "1", 'position' => 501, 'notnull' => 0, "visible" => "-2"),
		"fk_user_creat" => array("type" => "integer", "label" => "UserAuthor", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2"),
	);
	public $rowid;
	public $fk_output;
	public $position;
	public $label;
	public $type;
	public $fk_resource;
	public $planned_minutes;
	/** @var ?int Planned hands-on minutes per run */
	public $labour_minutes;
	/** @var ?int Labour service (product), empty = DESIGNTRACE_LABOUR_SERVICE */
	public $fk_labour_service;
	/** @var ?int Service the machine time is charged with (product), empty = the machine's own */
	public $fk_machine_service;
	public $status;
	public $queue_position;
	public $date_start;
	public $date_end;
	public $date_creation;
	public $tms;
	public $fk_user_creat;

	/**
	 * Step types with their labels
	 *
	 * @return	array<int,string>
	 */
	public static function getTypes()
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		return array(
			self::TYPE_PRINT => $langs->trans('JobStepPrint'),
			self::TYPE_MACHINE => $langs->trans('JobStepMachine'),
			self::TYPE_POSTPROCESS => $langs->trans('JobStepPostProcess'),
			self::TYPE_PAINT => $langs->trans('JobStepPaint'),
			self::TYPE_ASSEMBLE => $langs->trans('JobStepAssemble'),
			self::TYPE_QC => $langs->trans('JobStepQC'),
		);
	}

	/**
	 * Whether the step is finished (done or skipped)
	 *
	 * @return	bool
	 */
	public function isFinished()
	{
		return in_array((int) $this->status, array(self::STATUS_DONE, self::STATUS_SKIPPED), true);
	}
}


/**
 * Material planned for one run of a step
 */
class JobMaterial extends DesignTraceJobPart
{
	/** @var string */
	public $element = 'jobmaterial';
	/** @var string */
	public $table_element = 'designtrace_jobmaterial';

	/** @var array<string,array<string,mixed>> */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "TechnicalID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "0"),
		"fk_step" => array("type" => "integer", "label" => "JobStep", "enabled" => "1", 'position' => 10, 'notnull' => 1, "visible" => "0"),
		"fk_product" => array("type" => "integer", "label" => "Product", "enabled" => "1", 'position' => 20, 'notnull' => 1, "visible" => "1"),
		"qty_planned" => array("type" => "double(24,8)", "label" => "JobQtyPlanned", "enabled" => "1", 'position' => 30, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"serial_required" => array("type" => "integer", "label" => "JobSerialRequired", "enabled" => "1", 'position' => 40, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"reserve" => array("type" => "integer", "label" => "JobReserve", "enabled" => "1", 'position' => 50, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"note" => array("type" => "varchar(255)", "label" => "Note", "enabled" => "1", 'position' => 60, 'notnull' => 0, "visible" => "1"),
		"date_creation" => array("type" => "datetime", "label" => "DateCreation", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-2"),
		"tms" => array("type" => "timestamp", "label" => "DateModification", "enabled" => "1", 'position' => 501, 'notnull' => 0, "visible" => "-2"),
		"fk_user_creat" => array("type" => "integer", "label" => "UserAuthor", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2"),
	);
	public $rowid;
	public $fk_step;
	public $fk_product;
	public $qty_planned;
	public $serial_required;
	public $reserve;
	public $note;
	public $date_creation;
	public $tms;
	public $fk_user_creat;
}


/**
 * One run of a step
 */
class JobAttempt extends DesignTraceJobPart
{
	/** @var string */
	public $element = 'jobattempt';
	/** @var string */
	public $table_element = 'designtrace_jobattempt';

	const RESULT_SUCCESS = 1;
	const RESULT_FAILED = 2;
	const RESULT_PARTIAL = 3;

	/** Failure reasons (codes stored, labels JobFailure<Code>) */
	const FAILURE_REASONS = array('adhesion', 'spaghetti', 'layershift', 'supports', 'resin', 'power', 'operator', 'other');

	/** @var array<string,array<string,mixed>> */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "TechnicalID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "0"),
		"fk_step" => array("type" => "integer", "label" => "JobStep", "enabled" => "1", 'position' => 10, 'notnull' => 1, "visible" => "0"),
		"num" => array("type" => "integer", "label" => "JobAttemptNum", "enabled" => "1", 'position' => 20, 'notnull' => 1, "visible" => "1"),
		"result" => array("type" => "integer", "label" => "JobAttemptResult", "enabled" => "1", 'position' => 30, 'notnull' => 1, "visible" => "1"),
		"pct_complete" => array("type" => "integer", "label" => "JobPctComplete", "enabled" => "1", 'position' => 40, 'notnull' => 1, "visible" => "1", "default" => "100"),
		"qty_good" => array("type" => "double(24,8)", "label" => "JobQtyGood", "enabled" => "1", 'position' => 50, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"qty_scrap" => array("type" => "double(24,8)", "label" => "JobQtyScrap", "enabled" => "1", 'position' => 60, 'notnull' => 1, "visible" => "1", "default" => "0"),
		"machine_minutes" => array("type" => "integer", "label" => "JobMachineMinutes", "enabled" => "1", 'position' => 70, 'notnull' => 0, "visible" => "1"),
		"labour_minutes" => array("type" => "integer", "label" => "JobLabourMinutes", "enabled" => "1", 'position' => 75, 'notnull' => 0, "visible" => "1"),
		"fk_labour_service" => array("type" => "integer", "label" => "JobLabourService", "enabled" => "1", 'position' => 76, 'notnull' => 0, "visible" => "0"),
		"labour_rate" => array("type" => "double(24,8)", "label" => "JobLabourRate", "enabled" => "1", 'position' => 77, 'notnull' => 0, "visible" => "0"),
		"failure_reason" => array("type" => "varchar(32)", "label" => "JobFailureReason", "enabled" => "1", 'position' => 80, 'notnull' => 0, "visible" => "1"),
		"note" => array("type" => "text", "label" => "Note", "enabled" => "1", 'position' => 90, 'notnull' => 0, "visible" => "1"),
		"date_creation" => array("type" => "datetime", "label" => "DateCreation", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-2"),
		"tms" => array("type" => "timestamp", "label" => "DateModification", "enabled" => "1", 'position' => 501, 'notnull' => 0, "visible" => "-2"),
		"fk_user_creat" => array("type" => "integer", "label" => "UserAuthor", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2"),
	);
	public $rowid;
	public $fk_step;
	public $num;
	public $result;
	public $pct_complete;
	public $qty_good;
	public $qty_scrap;
	public $machine_minutes;
	/** @var ?int Hands-on minutes spent */
	public $labour_minutes;
	/** @var ?int Labour service when recorded */
	public $fk_labour_service;
	/** @var ?float Labour cost per hour when recorded */
	public $labour_rate;
	public $failure_reason;
	public $note;
	public $date_creation;
	public $tms;
	public $fk_user_creat;
}


/**
 * What a job took off the shelf (used or waste, per attempt) or put on it (finished outputs), with its stock movement
 */
class JobConsumption extends DesignTraceJobPart
{
	/** @var string */
	public $element = 'jobconsumption';
	/** @var string */
	public $table_element = 'designtrace_jobconsumption';

	const KIND_USED = 1;
	const KIND_WASTE = 2;
	const KIND_PRODUCED = 3;

	/** @var array<string,array<string,mixed>> */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "TechnicalID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "0"),
		"fk_job" => array("type" => "integer", "label" => "Job", "enabled" => "1", 'position' => 10, 'notnull' => 1, "visible" => "0"),
		"fk_step" => array("type" => "integer", "label" => "JobStep", "enabled" => "1", 'position' => 20, 'notnull' => 0, "visible" => "0"),
		"fk_attempt" => array("type" => "integer", "label" => "JobAttemptNum", "enabled" => "1", 'position' => 30, 'notnull' => 0, "visible" => "0"),
		"fk_material" => array("type" => "integer", "label" => "JobMaterials", "enabled" => "1", 'position' => 40, 'notnull' => 0, "visible" => "0"),
		"fk_output" => array("type" => "integer", "label" => "JobOutput", "enabled" => "1", 'position' => 50, 'notnull' => 0, "visible" => "0"),
		"fk_product" => array("type" => "integer", "label" => "Product", "enabled" => "1", 'position' => 60, 'notnull' => 1, "visible" => "1"),
		"fk_warehouse" => array("type" => "integer", "label" => "Warehouse", "enabled" => "1", 'position' => 70, 'notnull' => 0, "visible" => "1"),
		"batch" => array("type" => "varchar(128)", "label" => "Batch", "enabled" => "1", 'position' => 80, 'notnull' => 0, "visible" => "1"),
		"qty" => array("type" => "double(24,8)", "label" => "Qty", "enabled" => "1", 'position' => 90, 'notnull' => 1, "visible" => "1"),
		"kind" => array("type" => "integer", "label" => "Type", "enabled" => "1", 'position' => 100, 'notnull' => 1, "visible" => "1"),
		"unit_cost" => array("type" => "double(24,8)", "label" => "UnitPrice", "enabled" => "1", 'position' => 110, 'notnull' => 0, "visible" => "1"),
		"fk_stock_mouvement" => array("type" => "integer", "label" => "StockMovement", "enabled" => "1", 'position' => 120, 'notnull' => 0, "visible" => "0"),
		"date_creation" => array("type" => "datetime", "label" => "DateCreation", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-2"),
		"fk_user_creat" => array("type" => "integer", "label" => "UserAuthor", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2"),
	);
	public $rowid;
	public $fk_job;
	public $fk_step;
	public $fk_attempt;
	public $fk_material;
	public $fk_output;
	public $fk_product;
	public $fk_warehouse;
	public $batch;
	public $qty;
	public $kind;
	public $unit_cost;
	public $fk_stock_mouvement;
	public $date_creation;
	public $fk_user_creat;
}
