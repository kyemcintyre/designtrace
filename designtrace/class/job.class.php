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
 *	\file       designtrace/class/job.class.php
 *	\ingroup    designtrace
 *	\brief      Production job (spec: Production jobs): what is made, its route, planned materials and attempts
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
dol_include_once('/designtrace/class/joblines.class.php');
dol_include_once('/designtrace/class/jobstock.class.php');
dol_include_once('/designtrace/class/componentrevision.class.php');


/**
 * A production job JOB-0001: one-off and complex work, separate from Dolibarr's MRP manufacturing orders (kept for
 * repeat orders). It holds outputs (an order line, a revision and a quantity, or a plain product), each with its own
 * route of steps; each step has planned materials and the attempts made. Each attempt posts what it used as stock
 * movements from the job's warehouse (DesignTraceJobStock).
 *
 * Draft (PROVn) -> Ready (numbered) -> In progress (first step started or attempt recorded) -> Done (good quantity
 * matches on every output) -> Closed; Cancelled from Draft, Ready or In progress. Outputs, steps and materials can be
 * edited until Done. All changes go through this class.
 */
class Job extends CommonObject
{
	/** @var string */
	public $module = 'designtrace';
	/** @var string */
	public $element = 'job';
	/** @var string */
	public $TRIGGER_PREFIX = 'DESIGNTRACE_JOB';
	/** @var string */
	public $table_element = 'designtrace_job';
	/** @var string */
	public $picto = 'fa-industry';
	/** @var int<0,1> */
	public $isextrafieldmanaged = 0;
	/** @var int<0,1>|string */
	public $ismultientitymanaged = 1;

	const STATUS_DRAFT = 0;
	const STATUS_READY = 1;
	const STATUS_INPROGRESS = 2;
	const STATUS_DONE = 3;
	const STATUS_CLOSED = 4;
	const STATUS_CANCELED = 9;

	const TYPE_ORDER = 1;		// For a customer order
	const TYPE_INTERNAL = 2;	// Own designs, for stock or sale
	const TYPE_PROTOTYPE = 3;	// Test print, may use a draft or in-review revision
	const TYPE_REWORK = 4;		// Remake from a ticket, billable or warranty

	/** @var array<string,array<string,mixed>> */
	public $fields = array(
		"rowid" => array("type" => "integer", "label" => "TechnicalID", "enabled" => "1", 'position' => 1, 'notnull' => 1, "visible" => "0", "noteditable" => "1", "index" => "1"),
		"entity" => array("type" => "integer", "label" => "Entity", "enabled" => "1", 'position' => 5, 'notnull' => 1, "visible" => "0", "default" => "1", "index" => "1"),
		"ref" => array("type" => "varchar(128)", "label" => "Ref", "enabled" => "1", 'position' => 10, 'notnull' => 1, "visible" => "4", "noteditable" => "1", "default" => "(PROV)", "index" => "1", "searchall" => "1", "showoncombobox" => "1"),
		"label" => array("type" => "varchar(255)", "label" => "Label", "enabled" => "1", 'position' => 20, 'notnull' => 0, "visible" => "1", "searchall" => "1", "css" => "minwidth300", "showoncombobox" => "2"),
		"job_type" => array("type" => "integer", "label" => "JobType", "enabled" => "1", 'position' => 30, 'notnull' => 1, "visible" => "1", "default" => "1", "index" => "1", "arrayofkeyval" => array("1" => "JobTypeOrder", "2" => "JobTypeInternal", "3" => "JobTypePrototype", "4" => "JobTypeRework")),
		"fk_soc" => array("type" => "integer:Societe:societe/class/societe.class.php:1", "label" => "ThirdParty", "picto" => "company", "enabled" => "isModEnabled('societe')", 'position' => 40, 'notnull' => -1, "visible" => "1", "index" => "1", "css" => "maxwidth500 widthcentpercentminusxx", "csslist" => "tdoverflowmax150"),
		"fk_project" => array("type" => "integer:Project:projet/class/project.class.php:1", "label" => "Project", "picto" => "project", "enabled" => "isModEnabled('project')", 'position' => 45, 'notnull' => -1, "visible" => "-1", "css" => "maxwidth500 widthcentpercentminusxx"),
		"fk_commande" => array("type" => "integer:Commande:commande/class/commande.class.php", "label" => "JobCustomerOrder", "picto" => "order", "enabled" => "1", 'position' => 50, 'notnull' => -1, "visible" => "1", "index" => "1"),
		"fk_propal" => array("type" => "integer:Propal:comm/propal/class/propal.class.php", "label" => "JobQuote", "picto" => "propal", "enabled" => "isModEnabled('propal')", 'position' => 52, 'notnull' => -1, "visible" => "1", "index" => "1", "help" => "JobQuoteHelp"),
		"fk_ticket" => array("type" => "integer:Ticket:ticket/class/ticket.class.php", "label" => "Ticket", "picto" => "ticket", "enabled" => "1", 'position' => 55, 'notnull' => -1, "visible" => "-1"),
		"billable" => array("type" => "integer", "label" => "JobBillable", "enabled" => "1", 'position' => 60, 'notnull' => 1, "visible" => "-1", "default" => "1", "help" => "JobBillableHelp", "arrayofkeyval" => array("1" => "Yes", "0" => "No")),
		"stock_in" => array("type" => "integer", "label" => "JobStockIn", "enabled" => "1", 'position' => 65, 'notnull' => 1, "visible" => "-1", "default" => "0", "help" => "JobStockInHelp", "arrayofkeyval" => array("0" => "No", "1" => "Yes")),
		"fk_warehouse" => array("type" => "integer:Entrepot:product/stock/class/entrepot.class.php", "label" => "Warehouse", "picto" => "stock", "enabled" => "1", 'position' => 70, 'notnull' => -1, "visible" => "-1"),
		"fk_source_job" => array("type" => "integer:Job:designtrace/class/job.class.php", "label" => "JobSource", "enabled" => "1", 'position' => 75, 'notnull' => -1, "visible" => "5", "noteditable" => "1"),
		"description" => array("type" => "html", "label" => "Description", "enabled" => "1", 'position' => 80, 'notnull' => 0, "visible" => "3", "cssview" => "wordbreak"),
		"note_public" => array("type" => "html", "label" => "NotePublic", "enabled" => "1", 'position' => 81, 'notnull' => 0, "visible" => "0"),
		"note_private" => array("type" => "html", "label" => "NotePrivate", "enabled" => "1", 'position' => 82, 'notnull' => 0, "visible" => "0"),
		"date_creation" => array("type" => "datetime", "label" => "DateCreation", "enabled" => "1", 'position' => 500, 'notnull' => 1, "visible" => "-2"),
		"tms" => array("type" => "timestamp", "label" => "DateModification", "enabled" => "1", 'position' => 501, 'notnull' => 0, "visible" => "-2"),
		"fk_user_creat" => array("type" => "integer:User:user/class/user.class.php", "label" => "UserAuthor", "picto" => "user", "enabled" => "1", 'position' => 510, 'notnull' => 1, "visible" => "-2"),
		"fk_user_modif" => array("type" => "integer:User:user/class/user.class.php", "label" => "UserModif", "picto" => "user", "enabled" => "1", 'position' => 511, 'notnull' => -1, "visible" => "-2"),
		"date_ready" => array("type" => "datetime", "label" => "JobDateReady", "enabled" => "1", 'position' => 520, 'notnull' => 0, "visible" => "5", "noteditable" => "1"),
		"fk_user_ready" => array("type" => "integer:User:user/class/user.class.php", "label" => "JobUserReady", "picto" => "user", "enabled" => "1", 'position' => 521, 'notnull' => -1, "visible" => "-2", "noteditable" => "1"),
		"date_done" => array("type" => "datetime", "label" => "JobDateDone", "enabled" => "1", 'position' => 522, 'notnull' => 0, "visible" => "5", "noteditable" => "1"),
		"date_closed" => array("type" => "datetime", "label" => "DateClosing", "enabled" => "1", 'position' => 523, 'notnull' => 0, "visible" => "-2", "noteditable" => "1"),
		"last_main_doc" => array("type" => "varchar(255)", "label" => "LastMainDoc", "enabled" => "1", 'position' => 600, 'notnull' => 0, "visible" => "0"),
		"import_key" => array("type" => "varchar(14)", "label" => "ImportId", "enabled" => "1", 'position' => 1000, 'notnull' => -1, "visible" => "-2"),
		"model_pdf" => array("type" => "varchar(255)", "label" => "Model pdf", "enabled" => "1", 'position' => 1010, 'notnull' => -1, "visible" => "0"),
		"status" => array("type" => "integer", "label" => "Status", "enabled" => "1", 'position' => 2000, 'notnull' => 1, "visible" => "2", "default" => "0", "index" => "1", "arrayofkeyval" => array("0" => "Draft", "1" => "JobReady", "2" => "JobInProgress", "3" => "JobDone", "4" => "JobClosed", "9" => "Canceled")),
	);
	public $rowid;
	public $entity;
	public $ref;
	public $label;
	public $job_type;
	public $fk_soc;
	public $fk_project;
	public $fk_commande;
	public $fk_propal;
	public $fk_ticket;
	public $billable;
	public $stock_in;
	public $fk_warehouse;
	public $fk_source_job;
	public $description;
	public $note_public;
	public $note_private;
	public $date_creation;
	public $tms;
	public $fk_user_creat;
	public $fk_user_modif;
	public $date_ready;
	public $fk_user_ready;
	public $date_done;
	public $date_closed;
	public $last_main_doc;
	public $import_key;
	public $model_pdf;
	public $status;

	/**
	 * @var int Revision to add as the first output on create() (an output of 1, from the revision card)
	 */
	public $create_from_revision = 0;

	/**
	 * @var int Job whose outputs and routes create() copies (0 = none; a job for an order made from a reorder quote
	 *          copies the original order's job by itself)
	 */
	public $copy_from_job = 0;

	/**
	 * @var string[] Warnings of the last action (reservations short on Ready, outputs not stocked in on Done)
	 */
	public $warnings = array();

	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db		Database handler
	 */
	public function __construct(DoliDB $db)
	{
		global $langs;

		$this->db = $db;
		if (!isModEnabled('multicompany')) {
			$this->fields['entity']['enabled'] = 0;
		}
		foreach ($this->fields as $key => $val) {
			if (isset($val['enabled']) && empty($val['enabled'])) {
				unset($this->fields[$key]);
			}
		}
		if (is_object($langs)) {
			$langs->load('designtrace@designtrace');
			foreach ($this->fields as $key => $val) {
				if (!empty($val['arrayofkeyval']) && is_array($val['arrayofkeyval'])) {
					foreach ($val['arrayofkeyval'] as $key2 => $val2) {
						$this->fields[$key]['arrayofkeyval'][$key2] = $langs->trans($val2);
					}
				}
			}
		}
	}

	/**
	 * Create a draft job. A job for an order takes its customer and project; a rework job needs its ticket and takes
	 * its customer from it; a prototype or internal job needs neither.
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						Id, <0 if KO
	 */
	public function create(User $user, $notrigger = 0)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));

		$this->job_type = (int) ($this->job_type ?: self::TYPE_ORDER);
		if (!in_array($this->job_type, array(self::TYPE_ORDER, self::TYPE_INTERNAL, self::TYPE_PROTOTYPE, self::TYPE_REWORK), true)) {
			return $this->setErrorAndFail($langs->trans('ErrorBadValueForParameter', (string) $this->job_type, $langs->transnoentitiesnoconv('JobType')));
		}
		if ($this->job_type === self::TYPE_ORDER && (int) $this->fk_commande <= 0 && (int) $this->fk_propal > 0) {
			// Started from a quote: a draft until the quote becomes an order (DesignTraceJobQuotes::moveToOrder())
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			$quote = new Propal($this->db);
			if ($quote->fetch((int) $this->fk_propal) <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorRecordNotFound'));
			}
			if (!in_array((int) $quote->status, array(Propal::STATUS_DRAFT, Propal::STATUS_VALIDATED, Propal::STATUS_SIGNED), true)) {
				return $this->setErrorAndFail($langs->trans('ErrorJobQuoteNotOpen', $quote->ref));
			}
			if ((int) $this->fk_soc > 0 && (int) $this->fk_soc !== (int) $quote->socid) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOtherCustomer', $quote->ref));
			}
			$this->fk_soc = (int) $quote->socid;
			if (empty($this->fk_project) && !empty($quote->fk_project)) {
				$this->fk_project = (int) $quote->fk_project;
			}
		} elseif ($this->job_type === self::TYPE_ORDER) {
			if ((int) $this->fk_commande <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('JobCustomerOrder')));
			}
			require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
			$order = new Commande($this->db);
			if ($order->fetch((int) $this->fk_commande) <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorRecordNotFound'));
			}
			if ((int) $order->status < Commande::STATUS_VALIDATED || (int) $order->status === Commande::STATUS_CANCELED) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOrderNotOpen', $order->ref));
			}
			if ((int) $this->fk_soc > 0 && (int) $this->fk_soc !== (int) $order->socid) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOtherCustomer', $order->ref));
			}
			$this->fk_soc = (int) $order->socid;
			if (empty($this->fk_project) && !empty($order->fk_project)) {
				$this->fk_project = (int) $order->fk_project;
			}
		}
		if ($this->job_type === self::TYPE_REWORK) {
			if ((int) $this->fk_ticket <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Ticket')));
			}
			require_once DOL_DOCUMENT_ROOT.'/ticket/class/ticket.class.php';
			$ticket = new Ticket($this->db);
			if ($ticket->fetch((int) $this->fk_ticket) <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorRecordNotFound'));
			}
			if ((int) $this->fk_soc > 0 && (int) $ticket->fk_soc > 0 && (int) $this->fk_soc !== (int) $ticket->fk_soc) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOtherCustomer', $ticket->ref));
			}
			if (empty($this->fk_soc) && !empty($ticket->fk_soc)) {
				$this->fk_soc = (int) $ticket->fk_soc;
			}
		} else {
			$this->billable = 1;	// Only rework can be warranty
		}
		if ($this->job_type !== self::TYPE_ORDER) {
			$this->fk_commande = null;
			$this->fk_propal = null;
		}
		$this->billable = ($this->billable === null || $this->billable === '' ? 1 : (int) (bool) $this->billable);
		$this->stock_in = (int) (bool) $this->stock_in;
		$this->status = self::STATUS_DRAFT;
		if (empty($this->date_creation)) {
			$this->date_creation = dol_now();
		}
		$this->ref = '(PROV)';

		$this->db->begin();
		$result = $this->createCommon($user, $notrigger);
		if ($result > 0 && (int) $this->create_from_revision > 0) {
			$output = $this->addOutput($user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => (int) $this->create_from_revision, 'qty' => 1));
			if (!is_object($output)) {
				$error = $this->error;
				$this->deleteCommon($user, 1);	// By hand: a rollback nested in a caller's transaction does nothing
				$this->error = $error;
				$result = -1;
			}
		}
		// Copy a past job: the one asked for, else for a reorder the original order's job
		if ($result > 0 && (int) $this->create_from_revision <= 0) {
			dol_include_once('/designtrace/class/jobroute.class.php');
			$sourceid = ((int) $this->copy_from_job > 0 ? (int) $this->copy_from_job : DesignTraceJobRoute::findReorderSource($this));
			$source = new Job($this->db);
			if ($sourceid > 0 && $source->fetch($sourceid) > 0 && DesignTraceJobRoute::copyFrom($user, $this, $source) < 0) {
				$error = $this->error;
				$this->status = self::STATUS_DRAFT;
				$this->delete($user, 1);	// By hand, as above
				$this->error = $error;
				$result = -1;
			}
		}
		if ($result > 0) {
			$this->db->commit();
			return $result;
		}
		$this->db->rollback();
		$this->id = 0;
		return -1;
	}

	/**
	 * Load a job
	 *
	 * @param	int			$id		Id
	 * @param	?string		$ref	Ref
	 * @return	int					>0 if found, 0 if not, <0 if KO
	 */
	public function fetch($id, $ref = null)
	{
		return $this->fetchCommon($id, $ref);
	}

	/**
	 * Save the job's own fields
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function update(User $user, $notrigger = 0)
	{
		return ($this->updateCommon($user, $notrigger) > 0 ? 1 : -1);
	}

	/**
	 * Delete a draft job with its outputs, steps, materials and attempts
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function delete(User $user, $notrigger = 0)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		if ((int) $this->status !== self::STATUS_DRAFT) {
			return $this->setErrorAndFail($langs->trans('ErrorJobOnlyDraftDeleted', $this->ref));
		}
		$this->db->begin();
		$p = $this->db->prefix();
		$outputs = "SELECT o.rowid FROM ".$p."designtrace_joboutput as o WHERE o.fk_job = ".((int) $this->id);
		$steps = "SELECT s.rowid FROM ".$p."designtrace_jobstep as s WHERE s.fk_output IN (".$outputs.")";
		$queries = array(
			"DELETE FROM ".$p."designtrace_jobattempt WHERE fk_step IN (SELECT rowid FROM (".$steps.") as x)",
			"DELETE FROM ".$p."designtrace_jobmaterial WHERE fk_step IN (SELECT rowid FROM (".$steps.") as x)",
			"DELETE FROM ".$p."designtrace_jobstep WHERE fk_output IN (SELECT rowid FROM (".$outputs.") as x)",
			"DELETE FROM ".$p."designtrace_joboutput_dep WHERE fk_output IN (SELECT rowid FROM (".$outputs.") as x)",
			"DELETE FROM ".$p."designtrace_joboutput WHERE fk_job = ".((int) $this->id),
			"DELETE FROM ".$p."designtrace_jobdocline WHERE fk_job = ".((int) $this->id),
		);
		foreach ($queries as $sql) {
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				return $this->setErrorAndFail($this->db->lasterror());
			}
		}
		$result = $this->deleteCommon($user, $notrigger);
		if ($result > 0) {
			$this->db->commit();
			return 1;
		}
		$this->db->rollback();
		return -1;
	}

	/*
	 * Workflow
	 */

	/**
	 * Whether outputs, steps and materials can still change (Draft, Ready, In progress)
	 *
	 * @return	bool
	 */
	public function canEdit()
	{
		return in_array((int) $this->status, array(self::STATUS_DRAFT, self::STATUS_READY, self::STATUS_INPROGRESS), true);
	}

	/**
	 * Whether work can be recorded (Ready or In progress)
	 *
	 * @return	bool
	 */
	public function canRecord()
	{
		return in_array((int) $this->status, array(self::STATUS_READY, self::STATUS_INPROGRESS), true);
	}

	/**
	 * Draft -> Ready: checks every output has a route and a revision it may use, then gives the job its number
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function setReady(User $user, $notrigger = 0)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		if ((int) $this->status !== self::STATUS_DRAFT) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if ((int) $this->job_type === self::TYPE_ORDER) {
			// A job started from a quote waits for its order, and an order job for the order to be validated
			if ((int) $this->fk_commande <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorJobWaitsForOrder'));
			}
			require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
			$order = new Commande($this->db);
			if ($order->fetch((int) $this->fk_commande) <= 0 || (int) $order->status < Commande::STATUS_VALIDATED || (int) $order->status === Commande::STATUS_CANCELED) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOrderNotOpen', (string) $order->ref));
			}
		}
		$outputs = $this->fetchOutputs();
		if (!$outputs) {
			return $this->setErrorAndFail($langs->trans('ErrorJobNoOutput'));
		}
		foreach ($outputs as $output) {
			if (!(new JobStep($this->db))->fetchAllFor('fk_output', $output->id)) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOutputNoStep', $this->getOutputLabel($output)));
			}
			if (!empty($output->fk_revision) && $this->checkRevision((int) $output->fk_revision) < 0) {
				return -1;
			}
		}
		$this->warnings = $this->checkReservations($outputs);
		$ref = $this->getNextNumRef();
		if ($ref === '') {
			return -1;
		}
		$this->ref = $ref;
		$this->status = self::STATUS_READY;
		$this->date_ready = dol_now();
		$this->fk_user_ready = $user->id;
		return ($this->updateCommon($user, $notrigger) > 0 ? 1 : -1);
	}

	/**
	 * Ready -> In progress (also done by starting a step or recording an attempt)
	 *
	 * @param	User	$user	User
	 * @return	int				>0 if OK, 0 if already in progress, <0 if KO
	 */
	public function start(User $user)
	{
		global $langs;
		if ((int) $this->status === self::STATUS_INPROGRESS) {
			return 0;
		}
		if ((int) $this->status !== self::STATUS_READY) {
			$langs->load('designtrace@designtrace');
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		$this->status = self::STATUS_INPROGRESS;
		return ($this->updateCommon($user, 1) > 0 ? 1 : -1);
	}

	/**
	 * In progress -> Done, once the good quantity matches on every output
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function setDone(User $user, $notrigger = 0)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		if ((int) $this->status !== self::STATUS_INPROGRESS) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		foreach ($this->fetchOutputs() as $output) {
			if (!$output->isComplete()) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOutputIncomplete', $this->getOutputLabel($output), price2num($output->qty_good), price2num($output->qty)));
			}
		}
		$this->warnings = array();
		$this->db->begin();
		if (DesignTraceJobStock::stockIn($user, $this) < 0) {
			$this->db->rollback();
			return -1;
		}
		$this->status = self::STATUS_DONE;
		$this->date_done = dol_now();
		if ($this->updateCommon($user, $notrigger) <= 0) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Reserved materials the job's warehouse cannot cover for the whole job, once what other open jobs reserve is
	 * taken out (a warning, never a block: stock may arrive before the step runs)
	 *
	 * @param	JobOutput[]		$outputs	Outputs of the job
	 * @return	string[]					Warnings
	 */
	public function checkReservations($outputs)
	{
		global $langs;
		$warnings = array();
		if (!DesignTraceJobStock::isStockManaged() || (int) $this->fk_warehouse <= 0) {
			return $warnings;
		}
		$needs = array();
		foreach ($outputs as $output) {
			foreach ($this->fetchSteps($output) as $step) {
				foreach ($this->fetchMaterials($step) as $material) {
					if (!empty($material->reserve)) {
						$needs[(int) $material->fk_product] = ($needs[(int) $material->fk_product] ?? 0) + (float) $material->qty_planned * max(0, (float) $output->qty - (float) $output->qty_good);
					}
				}
			}
		}
		foreach ($needs as $productid => $need) {
			$product = new Product($this->db);
			if ($product->fetch($productid) <= 0) {
				continue;
			}
			$product->load_stock('novirtual');
			$instock = (float) ($product->stock_warehouse[(int) $this->fk_warehouse]->real ?? 0);
			$available = $instock - DesignTraceJobStock::getReservedQty($this->db, $productid, (int) $this->id);
			if ($available + 1e-9 < $need) {
				$warnings[] = $langs->trans('JobReservationShort', $product->ref, price2num($need), price2num(max(0, $available)));
			}
		}
		return $warnings;
	}

	/**
	 * Done -> In progress (more work needed)
	 *
	 * @param	User	$user	User
	 * @return	int				>0 if OK, <0 if KO
	 */
	public function reopen(User $user)
	{
		global $langs;
		if ((int) $this->status !== self::STATUS_DONE) {
			$langs->load('designtrace@designtrace');
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		$this->status = self::STATUS_INPROGRESS;
		$this->date_done = null;
		return ($this->updateCommon($user, 1) > 0 ? 1 : -1);
	}

	/**
	 * Done -> Closed
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function close(User $user, $notrigger = 0)
	{
		global $langs;
		if ((int) $this->status !== self::STATUS_DONE) {
			$langs->load('designtrace@designtrace');
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		$this->status = self::STATUS_CLOSED;
		$this->date_closed = dol_now();
		return ($this->updateCommon($user, $notrigger) > 0 ? 1 : -1);
	}

	/**
	 * Draft, Ready or In progress -> Cancelled
	 *
	 * @param	User		$user		User
	 * @param	int<0,1>	$notrigger	1 = no trigger
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function cancel(User $user, $notrigger = 0)
	{
		global $langs;
		if (!$this->canEdit()) {
			$langs->load('designtrace@designtrace');
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		$this->status = self::STATUS_CANCELED;
		return ($this->updateCommon($user, $notrigger) > 0 ? 1 : -1);
	}

	/*
	 * Outputs
	 */

	/**
	 * Outputs of the job, in order
	 *
	 * @return	JobOutput[]
	 */
	public function fetchOutputs()
	{
		return (new JobOutput($this->db))->fetchAllFor('fk_job', $this->id);
	}

	/**
	 * Add an output. $data: kind (JobOutput::KIND_*), fk_commandedet (order line of the job's order; its product and
	 * quantity are the defaults), fk_revision (required for KIND_REVISION, optional on an order line), fk_product,
	 * label, qty.
	 *
	 * @param	User					$user	User
	 * @param	array<string,mixed>		$data	Values
	 * @return	JobOutput|int<-1,-1>			The output, -1 if KO
	 */
	public function addOutput(User $user, $data)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));

		if (!$this->canEdit()) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		$output = new JobOutput($this->db);
		$output->fk_job = $this->id;
		$output->kind = (int) ($data['kind'] ?? 0);
		$output->label = trim((string) ($data['label'] ?? ''));
		$output->fk_revision = ((int) ($data['fk_revision'] ?? 0) > 0 ? (int) $data['fk_revision'] : null);
		$output->fk_product = ((int) ($data['fk_product'] ?? 0) > 0 ? (int) $data['fk_product'] : null);
		$qty = (isset($data['qty']) && $data['qty'] !== '' ? (float) $data['qty'] : null);
		if (!empty($output->fk_revision) && self::isRevisionHidden($this->db, $user, (int) $output->fk_revision)) {
			return $this->setErrorAndFail($langs->trans('ErrorJobConfidentialRevision'));
		}

		if ($output->kind === JobOutput::KIND_ORDER_LINE) {
			if ((int) $this->job_type !== self::TYPE_ORDER || (int) $this->fk_commande <= 0) {
				return $this->setErrorAndFail($langs->trans('ErrorJobOrderLineNeedsOrder'));
			}
			$sql = "SELECT rowid, fk_product, qty, description FROM ".$this->db->prefix()."commandedet";
			$sql .= " WHERE rowid = ".((int) ($data['fk_commandedet'] ?? 0))." AND fk_commande = ".((int) $this->fk_commande);
			$resql = $this->db->query($sql);
			$line = ($resql ? $this->db->fetch_object($resql) : null);
			if (!$line) {
				return $this->setErrorAndFail($langs->trans('ErrorJobLineNotInOrder'));
			}
			$output->fk_commandedet = (int) $line->rowid;
			if (empty($output->fk_product) && !empty($line->fk_product)) {
				$output->fk_product = (int) $line->fk_product;
			}
			if ($qty === null) {
				$qty = (float) $line->qty;
			}
			if ($output->label === '' && empty($output->fk_product)) {
				$output->label = dol_trunc(dol_string_nohtmltag((string) $line->description), 250);
			}
		} elseif ($output->kind === JobOutput::KIND_QUOTE_LINE) {
			if ((int) $this->job_type !== self::TYPE_ORDER || (int) $this->fk_propal <= 0 || (int) $this->fk_commande > 0) {
				return $this->setErrorAndFail($langs->trans('ErrorJobQuoteLineNeedsQuote'));
			}
			$sql = "SELECT rowid, fk_product, qty, description FROM ".$this->db->prefix()."propaldet";
			$sql .= " WHERE rowid = ".((int) ($data['fk_propaldet'] ?? 0))." AND fk_propal = ".((int) $this->fk_propal);
			$resql = $this->db->query($sql);
			$line = ($resql ? $this->db->fetch_object($resql) : null);
			if (!$line) {
				return $this->setErrorAndFail($langs->trans('ErrorJobLineNotInQuote'));
			}
			$output->fk_propaldet = (int) $line->rowid;
			if (empty($output->fk_product) && !empty($line->fk_product)) {
				$output->fk_product = (int) $line->fk_product;
			}
			if ($qty === null) {
				$qty = (float) $line->qty;
			}
			if ($output->label === '' && empty($output->fk_product)) {
				$output->label = dol_trunc(dol_string_nohtmltag((string) $line->description), 250);
			}
		} elseif ($output->kind === JobOutput::KIND_REVISION) {
			if (empty($output->fk_revision)) {
				return $this->setErrorAndFail($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('ComponentRevision')));
			}
		} elseif ($output->kind === JobOutput::KIND_PRODUCT) {
			$output->fk_revision = null;
			if (empty($output->fk_product) && $output->label === '') {
				return $this->setErrorAndFail($langs->trans('ErrorJobProductOrLabel'));
			}
		} else {
			return $this->setErrorAndFail($langs->trans('ErrorBadValueForParameter', (string) $output->kind, $langs->transnoentitiesnoconv('JobOutputKind')));
		}
		if (!empty($output->fk_revision) && $this->checkRevision((int) $output->fk_revision) < 0) {
			return -1;
		}
		$output->qty = ($qty === null ? 1 : $qty);
		if ($output->qty <= 0) {
			return $this->setErrorAndFail($langs->trans('ErrorFieldMustBeANumeric', $langs->transnoentitiesnoconv('Qty')));
		}
		$output->qty_good = 0;
		$output->qty_scrap = 0;
		$output->position = $this->nextPosition('designtrace_joboutput', 'fk_job', $this->id);
		if ($output->create($user) <= 0) {
			$this->setErrorsFromObject($output);
			return -1;
		}
		return $output;
	}

	/**
	 * Change the quantity of an output
	 *
	 * @param	User		$user		User
	 * @param	JobOutput	$output		Output of this job
	 * @param	float		$qty		New quantity
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function setOutputQty(User $user, $output, $qty)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		if (!$this->canEdit() || (int) $output->fk_job !== (int) $this->id) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if ((float) $qty <= 0) {
			return $this->setErrorAndFail($langs->trans('ErrorFieldMustBeANumeric', $langs->transnoentitiesnoconv('Qty')));
		}
		$output->qty = (float) $qty;
		return ($output->update($user) > 0 ? 1 : $this->failFrom($output));
	}

	/**
	 * Remove an output that has no attempt yet, with its steps, materials and dependencies
	 *
	 * @param	User		$user		User
	 * @param	JobOutput	$output		Output of this job
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function removeOutput(User $user, $output)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		if (!$this->canEdit() || (int) $output->fk_job !== (int) $this->id) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if ($this->countAttemptsOfOutput($output) > 0) {
			return $this->setErrorAndFail($langs->trans('ErrorJobHasAttempts', $this->getOutputLabel($output)));
		}
		$p = $this->db->prefix();
		$this->db->begin();
		$queries = array(
			"DELETE FROM ".$p."designtrace_jobmaterial WHERE fk_step IN (SELECT rowid FROM (SELECT rowid FROM ".$p."designtrace_jobstep WHERE fk_output = ".((int) $output->id).") as x)",
			"DELETE FROM ".$p."designtrace_jobstep WHERE fk_output = ".((int) $output->id),
			"DELETE FROM ".$p."designtrace_joboutput_dep WHERE fk_output = ".((int) $output->id)." OR fk_depends_on = ".((int) $output->id),
		);
		foreach ($queries as $sql) {
			if (!$this->db->query($sql)) {
				$this->db->rollback();
				return $this->setErrorAndFail($this->db->lasterror());
			}
		}
		if ($output->delete($user) <= 0) {
			$this->db->rollback();
			return $this->failFrom($output);
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Make an output wait on another output of the same job (no cycles)
	 *
	 * @param	JobOutput	$output		Output that waits
	 * @param	JobOutput	$dependsOn	Output it waits on
	 * @return	int						>0 if OK, 0 if already there, <0 if KO
	 */
	public function addDependency($output, $dependsOn)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		if (!$this->canEdit() || (int) $output->fk_job !== (int) $this->id || (int) $dependsOn->fk_job !== (int) $this->id) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if ((int) $output->id === (int) $dependsOn->id || in_array((int) $output->id, $this->getDependencyClosure((int) $dependsOn->id), true)) {
			return $this->setErrorAndFail($langs->trans('ErrorJobDependencyCycle'));
		}
		if (in_array((int) $dependsOn->id, $this->getDependencies((int) $output->id), true)) {
			return 0;
		}
		$sql = "INSERT INTO ".$this->db->prefix()."designtrace_joboutput_dep (fk_output, fk_depends_on) VALUES (".((int) $output->id).", ".((int) $dependsOn->id).")";
		return ($this->db->query($sql) ? 1 : $this->setErrorAndFail($this->db->lasterror()));
	}

	/**
	 * Remove a dependency
	 *
	 * @param	JobOutput	$output		Output that waits
	 * @param	JobOutput	$dependsOn	Output it waits on
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function removeDependency($output, $dependsOn)
	{
		if ((int) $output->fk_job !== (int) $this->id) {
			return -1;
		}
		$sql = "DELETE FROM ".$this->db->prefix()."designtrace_joboutput_dep WHERE fk_output = ".((int) $output->id)." AND fk_depends_on = ".((int) $dependsOn->id);
		return ($this->db->query($sql) ? 1 : $this->setErrorAndFail($this->db->lasterror()));
	}

	/**
	 * Outputs an output waits on directly
	 *
	 * @param	int		$outputid	Output id
	 * @return	int[]
	 */
	public function getDependencies($outputid)
	{
		$ids = array();
		$resql = $this->db->query("SELECT fk_depends_on FROM ".$this->db->prefix()."designtrace_joboutput_dep WHERE fk_output = ".((int) $outputid));
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$ids[] = (int) $obj->fk_depends_on;
		}
		return $ids;
	}

	/**
	 * Outputs an output waits on, directly or not
	 *
	 * @param	int		$outputid	Output id
	 * @return	int[]
	 */
	private function getDependencyClosure($outputid)
	{
		$seen = array();
		$todo = array($outputid);
		while ($todo) {
			foreach ($this->getDependencies(array_pop($todo)) as $id) {
				if (!isset($seen[$id])) {
					$seen[$id] = true;
					$todo[] = $id;
				}
			}
		}
		return array_keys($seen);
	}

	/**
	 * Whether every output this one waits on is complete
	 *
	 * @param	JobOutput	$output		Output
	 * @return	string					'' if met, else the label of the first output still to finish
	 */
	public function getUnmetDependency($output)
	{
		foreach ($this->getDependencies((int) $output->id) as $id) {
			$dep = new JobOutput($this->db);
			if ($dep->fetch($id) > 0 && !$dep->isComplete()) {
				return $this->getOutputLabel($dep);
			}
		}
		return '';
	}

	/**
	 * What an output is called on screen and in messages: its label, else its product or revision ref
	 *
	 * @param	JobOutput	$output		Output
	 * @param	User|false|null	$forUser	Shown to this user (null = the current user): a part of a confidential design they
	 *										cannot see is masked; false = the real label (stored data, the design's own customer)
	 * @return	string
	 */
	public function getOutputLabel($output, $forUser = null)
	{
		if ($forUser === null) {
			global $user;
			$forUser = (is_object($user) && !empty($user->id) ? $user : false);
		}
		if ($forUser !== false && !empty($output->fk_revision) && self::isRevisionHidden($this->db, $forUser, (int) $output->fk_revision)) {
			global $langs;
			$langs->load('designtrace@designtrace');
			return $langs->trans('JobConfidentialPart');
		}
		if ((string) $output->label !== '') {
			return (string) $output->label;
		}
		if (!empty($output->fk_revision)) {
			$rev = new ComponentRevision($this->db);
			if ($rev->fetch((int) $output->fk_revision) > 0) {
				return $rev->ref;
			}
		}
		if (!empty($output->fk_product)) {
			require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
			$product = new Product($this->db);
			if ($product->fetch((int) $output->fk_product) > 0) {
				return $product->ref;
			}
		}
		return '#'.((int) $output->id);
	}

	/**
	 * Whether a revision belongs to a confidential design the user cannot see (shown as a confidential part)
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	User	$user	User
	 * @param	int		$revid	Revision
	 * @return	bool
	 */
	public static function isRevisionHidden($db, $user, $revid)
	{
		static $cache = array();
		dol_include_once('/designtrace/class/design.class.php');
		if ((int) $revid <= 0 || Design::canReadAllConfidential($user)) {
			return false;
		}
		$key = ((int) $user->id).'-'.((int) $revid);
		if (!isset($cache[$key])) {
			$sql = "SELECT d.confidential, d.fk_user_designer, d.fk_user_creat FROM ".$db->prefix()."designtrace_componentrevision as r";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
			$sql .= " INNER JOIN ".$db->prefix()."designtrace_design as d ON d.rowid = c.fk_design WHERE r.rowid = ".((int) $revid);
			$resql = $db->query($sql);
			$design = ($resql ? $db->fetch_object($resql) : null);
			$cache[$key] = ($design && !Design::userCanSee($user, $design));
		}
		return $cache[$key];
	}

	/*
	 * Steps and materials
	 */

	/**
	 * Add a step at the end of an output's route
	 *
	 * @param	User		$user			User
	 * @param	JobOutput	$output			Output of this job
	 * @param	string		$label			Label
	 * @param	int			$type			JobStep::TYPE_*
	 * @param	int			$fkResource		Machine (Dolibarr resource), 0 = none
	 * @param	?int		$plannedMinutes	Planned machine minutes per run
	 * @param	?int		$labourMinutes	Planned hands-on minutes per run
	 * @param	int			$labourService	Labour service (a Dolibarr service), 0 = the default one
	 * @param	int			$machineService	Service the machine time is charged with, 0 = the machine's own
	 * @return	JobStep|int<-1,-1>
	 */
	public function addStep(User $user, $output, $label, $type = JobStep::TYPE_PRINT, $fkResource = 0, $plannedMinutes = null, $labourMinutes = null, $labourService = 0, $machineService = 0)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		if (!$this->canEdit() || (int) $output->fk_job !== (int) $this->id) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		$types = JobStep::getTypes();
		if (!isset($types[(int) $type])) {
			return $this->setErrorAndFail($langs->trans('ErrorBadValueForParameter', (string) $type, $langs->transnoentitiesnoconv('JobStepType')));
		}
		$label = trim((string) $label);
		$step = new JobStep($this->db);
		$step->fk_output = $output->id;
		$step->label = ($label !== '' ? $label : $types[(int) $type]);
		$step->type = (int) $type;
		$step->fk_resource = ((int) $fkResource > 0 ? (int) $fkResource : null);
		$step->planned_minutes = ($plannedMinutes === null || $plannedMinutes === '' ? null : max(0, (int) $plannedMinutes));
		$step->labour_minutes = ($labourMinutes === null || $labourMinutes === '' ? null : max(0, (int) $labourMinutes));
		$step->fk_labour_service = null;
		if ((int) $labourService > 0) {
			dol_include_once('/designtrace/class/jobcost.class.php');
			if (!DesignTraceJobCost::getLabourServices($this->db, array((int) $labourService))) {
				return $this->setErrorAndFail($langs->trans('ErrorJobLabourNotService'));
			}
			$step->fk_labour_service = (int) $labourService;
		}
		$step->fk_machine_service = null;
		if ((int) $machineService > 0) {
			dol_include_once('/designtrace/class/jobcost.class.php');
			if (!DesignTraceJobCost::getLabourServices($this->db, array((int) $machineService))) {
				return $this->setErrorAndFail($langs->trans('ErrorJobMachineNotService'));
			}
			$step->fk_machine_service = (int) $machineService;
		}
		$step->status = JobStep::STATUS_TODO;
		$step->position = $this->nextPosition('designtrace_jobstep', 'fk_output', (int) $output->id);
		if ($step->create($user) <= 0) {
			$this->setErrorsFromObject($step);
			return -1;
		}
		return $step;
	}

	/**
	 * Change a step's plan: label, machine (not once started), planned machine minutes, planned labour minutes and labour
	 * service. Done and skipped steps are history and stay as they are.
	 *
	 * @param	User		$user	User
	 * @param	JobStep		$step	Step of this job
	 * @param	array<string,mixed>	$data	label, fk_resource, planned_minutes, labour_minutes, fk_labour_service, fk_machine_service ('' = none)
	 * @return	int					1 if OK, <0 if KO
	 */
	public function updateStep(User $user, $step, $data)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		$output = $this->getStepOutput($step);
		if (!$output || !$this->canEdit() || in_array((int) $step->status, array(JobStep::STATUS_DONE, JobStep::STATUS_SKIPPED), true)) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if (array_key_exists('fk_resource', $data) && (int) $data['fk_resource'] !== (int) $step->fk_resource) {
			if ((int) $step->status !== JobStep::STATUS_TODO) {
				return $this->setErrorAndFail($langs->trans('ErrorJobStepStarted', $step->label));
			}
			$step->fk_resource = ((int) $data['fk_resource'] > 0 ? (int) $data['fk_resource'] : null);
		}
		if (array_key_exists('label', $data)) {
			$step->label = trim((string) $data['label']);
		}
		foreach (array('planned_minutes', 'labour_minutes') as $key) {
			if (array_key_exists($key, $data)) {
				$step->$key = ($data[$key] === null || $data[$key] === '' ? null : max(0, (int) $data[$key]));
			}
		}
		foreach (array('fk_labour_service', 'fk_machine_service') as $key) {
			if (array_key_exists($key, $data)) {
				$service = (int) $data[$key];
				if ($service > 0) {
					dol_include_once('/designtrace/class/jobcost.class.php');
					if (!DesignTraceJobCost::getLabourServices($this->db, array($service))) {
						return $this->setErrorAndFail($langs->trans($key === 'fk_machine_service' ? 'ErrorJobMachineNotService' : 'ErrorJobLabourNotService'));
					}
				}
				$step->$key = ($service > 0 ? $service : null);
			}
		}
		if ($step->update($user, 1) < 0) {
			return $this->setErrorAndFail($step->error ?: $this->db->lasterror());
		}
		return 1;
	}

	/**
	 * Remove a step with no attempt, and its materials
	 *
	 * @param	User		$user	User
	 * @param	JobStep		$step	Step of this job
	 * @return	int					>0 if OK, <0 if KO
	 */
	public function removeStep(User $user, $step)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		$output = $this->getStepOutput($step);
		if (!$output || !$this->canEdit()) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if (count((new JobAttempt($this->db))->fetchAllFor('fk_step', $step->id, 'num ASC')) > 0) {
			return $this->setErrorAndFail($langs->trans('ErrorJobHasAttempts', $step->label));
		}
		$this->db->begin();
		if (!$this->db->query("DELETE FROM ".$this->db->prefix()."designtrace_jobmaterial WHERE fk_step = ".((int) $step->id)) || $step->delete($user) <= 0) {
			$this->db->rollback();
			return $this->setErrorAndFail($this->db->lasterror() ?: $step->error);
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Steps of an output, in order
	 *
	 * @param	JobOutput	$output		Output
	 * @return	JobStep[]
	 */
	public function fetchSteps($output)
	{
		return (new JobStep($this->db))->fetchAllFor('fk_output', (int) $output->id);
	}

	/**
	 * Start, finish or skip a step. Starting one needs the job Ready or In progress and the output's dependencies
	 * complete, and puts the job In progress.
	 *
	 * @param	User		$user		User
	 * @param	JobStep		$step		Step of this job
	 * @param	int			$status		JobStep::STATUS_*
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function setStepStatus(User $user, $step, $status)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		$output = $this->getStepOutput($step);
		$status = (int) $status;
		if (!$output || !in_array($status, array(JobStep::STATUS_TODO, JobStep::STATUS_DOING, JobStep::STATUS_DONE, JobStep::STATUS_SKIPPED), true)) {
			return $this->setErrorAndFail($langs->trans('ErrorRecordNotFound'));
		}
		if ($status === JobStep::STATUS_TODO ? !$this->canEdit() : !$this->canRecord()) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if ($status === JobStep::STATUS_DOING && ($waiting = $this->getUnmetDependency($output)) !== '') {
			return $this->setErrorAndFail($langs->trans('ErrorJobWaitsOn', $this->getOutputLabel($output), $waiting));
		}
		$this->db->begin();
		$step->status = $status;
		if ($status === JobStep::STATUS_DOING && empty($step->date_start)) {
			$step->date_start = dol_now();
		}
		$step->date_end = ($status === JobStep::STATUS_DONE || $status === JobStep::STATUS_SKIPPED ? dol_now() : null);
		$result = $step->update($user);
		if ($result > 0 && $status !== JobStep::STATUS_TODO) {
			$result = ($this->start($user) >= 0 ? 1 : -1);
		}
		if ($result > 0) {
			$result = $this->recomputeOutput($output);	// Skipping the last step changes which step counts
		}
		if ($result <= 0) {
			$this->db->rollback();
			return ($this->error ? -1 : $this->failFrom($step));
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Plan a material for each run of a step
	 *
	 * @param	User		$user			User
	 * @param	JobStep		$step			Step of this job
	 * @param	int			$fkProduct		Product (filament, resin, screw, PCB...)
	 * @param	float		$qtyPlanned		Quantity per run, in the product's stock unit (g, ml, pcs)
	 * @param	int<0,1>	$serialRequired	Record the serial used
	 * @param	int<0,1>	$reserve		Reserve it when the job is Ready (phase 2)
	 * @param	string		$note			Note
	 * @return	JobMaterial|int<-1,-1>
	 */
	public function addMaterial(User $user, $step, $fkProduct, $qtyPlanned, $serialRequired = 0, $reserve = 0, $note = '')
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		if (!$this->getStepOutput($step) || !$this->canEdit()) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$product = new Product($this->db);
		if ((int) $fkProduct <= 0 || $product->fetch((int) $fkProduct) <= 0) {
			return $this->setErrorAndFail($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Product')));
		}
		if ((float) $qtyPlanned < 0) {
			return $this->setErrorAndFail($langs->trans('ErrorFieldMustBeANumeric', $langs->transnoentitiesnoconv('JobQtyPlanned')));
		}
		$material = new JobMaterial($this->db);
		$material->fk_step = $step->id;
		$material->fk_product = (int) $fkProduct;
		$material->qty_planned = (float) $qtyPlanned;
		$material->serial_required = (int) (bool) $serialRequired;
		$material->reserve = (int) (bool) $reserve;
		$material->note = dol_trunc(trim((string) $note), 250, 'right', 'UTF-8', 1);
		if ($material->create($user) <= 0) {
			$this->setErrorsFromObject($material);
			return -1;
		}
		return $material;
	}

	/**
	 * Remove a planned material
	 *
	 * @param	User			$user		User
	 * @param	JobMaterial		$material	Material of this job
	 * @return	int							>0 if OK, <0 if KO
	 */
	public function removeMaterial(User $user, $material)
	{
		global $langs;
		$step = new JobStep($this->db);
		if (!$this->canEdit() || $step->fetch((int) $material->fk_step) <= 0 || !$this->getStepOutput($step)) {
			$langs->load('designtrace@designtrace');
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		return ($material->delete($user) > 0 ? 1 : $this->failFrom($material));
	}

	/**
	 * Planned materials of a step
	 *
	 * @param	JobStep		$step	Step
	 * @return	JobMaterial[]
	 */
	public function fetchMaterials($step)
	{
		return (new JobMaterial($this->db))->fetchAllFor('fk_step', (int) $step->id, 'rowid ASC');
	}

	/*
	 * Attempts
	 */

	/**
	 * Record a run of a step. $data: qty_good, qty_scrap, pct_complete (failed runs: how far it got, 0-100),
	 * machine_minutes, labour_minutes, failure_reason (required when failed or partial, JobAttempt::FAILURE_REASONS), note.
	 * A failed run has no good parts. The step starts if it was to do, the job goes In progress, the output's
	 * good and scrap quantities are recomputed, and the step's planned materials are taken off the shelf: as used, or
	 * for a failed run plan × % complete as waste. $data['materials'][material id] = array('qty' => actual quantity,
	 * 'batch' => lot or serial(s)) overrides the plan and the oldest-lot-first choice.
	 *
	 * @param	User					$user	User
	 * @param	JobStep					$step	Step of this job
	 * @param	int						$result	JobAttempt::RESULT_*
	 * @param	array<string,mixed>		$data	Values
	 * @return	JobAttempt|int<-1,-1>
	 */
	public function recordAttempt(User $user, $step, $result, $data = array())
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));

		$output = $this->getStepOutput($step);
		$result = (int) $result;
		if (!$output || !$this->canRecord()) {
			return $this->setErrorAndFail($langs->trans('ErrorJobBadStatus', $this->ref));
		}
		if ($step->isFinished()) {
			return $this->setErrorAndFail($langs->trans('ErrorJobStepFinished', $step->label));
		}
		if (!in_array($result, array(JobAttempt::RESULT_SUCCESS, JobAttempt::RESULT_FAILED, JobAttempt::RESULT_PARTIAL), true)) {
			return $this->setErrorAndFail($langs->trans('ErrorBadValueForParameter', (string) $result, $langs->transnoentitiesnoconv('JobAttemptResult')));
		}
		if (($waiting = $this->getUnmetDependency($output)) !== '') {
			return $this->setErrorAndFail($langs->trans('ErrorJobWaitsOn', $this->getOutputLabel($output), $waiting));
		}
		$attempt = new JobAttempt($this->db);
		$attempt->fk_step = $step->id;
		$attempt->result = $result;
		$attempt->qty_good = ($result === JobAttempt::RESULT_FAILED ? 0 : max(0, (float) ($data['qty_good'] ?? 0)));
		$attempt->qty_scrap = max(0, (float) ($data['qty_scrap'] ?? 0));
		$attempt->pct_complete = ($result === JobAttempt::RESULT_SUCCESS ? 100 : min(100, max(0, (int) ($data['pct_complete'] ?? 0))));
		$attempt->machine_minutes = (isset($data['machine_minutes']) && $data['machine_minutes'] !== '' ? max(0, (int) $data['machine_minutes']) : null);
		$attempt->labour_minutes = (isset($data['labour_minutes']) && $data['labour_minutes'] !== '' ? max(0, (int) $data['labour_minutes']) : null);
		// Labour service and its cost per hour as they are now, so later setup or price changes never re-cost this run
		dol_include_once('/designtrace/class/jobcost.class.php');
		$labour = DesignTraceJobCost::resolveLabour($this->db, (int) $step->fk_labour_service, (int) $user->id);
		$attempt->fk_labour_service = ($labour['service'] > 0 ? $labour['service'] : null);
		$attempt->labour_rate = $labour['rate'];
		$attempt->failure_reason = (string) ($data['failure_reason'] ?? '');
		$attempt->note = trim((string) ($data['note'] ?? ''));
		if ($result === JobAttempt::RESULT_SUCCESS) {
			$attempt->failure_reason = null;
		} elseif (!in_array($attempt->failure_reason, JobAttempt::FAILURE_REASONS, true)) {
			return $this->setErrorAndFail($langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('JobFailureReason')));
		}
		if ($result !== JobAttempt::RESULT_FAILED && $attempt->qty_good <= 0) {
			return $this->setErrorAndFail($langs->trans('ErrorJobAttemptNoGood'));
		}
		// What it takes off the shelf, checked before anything is written
		$planerror = '';
		$postings = DesignTraceJobStock::planAttempt($this, $this->fetchMaterials($step), $result, (int) $attempt->pct_complete, (array) ($data['materials'] ?? array()), $planerror);
		if ($planerror !== '') {
			return $this->setErrorAndFail($planerror);
		}

		$this->db->begin();
		// The step's row is locked while its next attempt number is taken (two phones recording at once)
		$sql = "SELECT rowid, status FROM ".$this->db->prefix()."designtrace_jobstep WHERE rowid = ".((int) $step->id)." FOR UPDATE";
		$resql = $this->db->query($sql);
		$locked = ($resql ? $this->db->fetch_object($resql) : null);
		if (!$locked || in_array((int) $locked->status, array(JobStep::STATUS_DONE, JobStep::STATUS_SKIPPED), true)) {
			$this->db->rollback();
			return $this->setErrorAndFail($locked ? $langs->trans('ErrorJobStepFinished', $step->label) : $this->db->lasterror());
		}
		$sql = "SELECT MAX(num) as num FROM ".$this->db->prefix()."designtrace_jobattempt WHERE fk_step = ".((int) $step->id);
		$resql = $this->db->query($sql);
		$obj = ($resql ? $this->db->fetch_object($resql) : null);
		$attempt->num = ($obj ? (int) $obj->num : 0) + 1;
		$ok = ($attempt->create($user) > 0);
		if ($ok && (int) $step->status === JobStep::STATUS_TODO) {
			$step->status = JobStep::STATUS_DOING;
			$step->date_start = dol_now();
			$ok = ($step->update($user) > 0);
		}
		$ok = $ok && $this->start($user) >= 0 && $this->recomputeOutput($output) > 0;
		$ok = $ok && DesignTraceJobStock::postAttempt($user, $this, $step, $attempt, $postings) > 0;
		if (!$ok) {
			$this->db->rollback();
			if (!$this->error) {
				$this->setErrorsFromObject($attempt);
			}
			return -1;
		}
		$this->db->commit();
		return $attempt;
	}

	/**
	 * Attempts of a step, in order
	 *
	 * @param	JobStep		$step	Step
	 * @return	JobAttempt[]
	 */
	public function fetchAttempts($step)
	{
		return (new JobAttempt($this->db))->fetchAllFor('fk_step', (int) $step->id, 'num ASC');
	}

	/**
	 * Good quantity = good parts from the last step of the route that is not skipped (what came out of the end);
	 * scrap = scrap of every step
	 *
	 * @param	JobOutput	$output		Output
	 * @return	int						>0 if OK, <0 if KO
	 */
	public function recomputeOutput($output)
	{
		$p = $this->db->prefix();
		$sql = "SELECT s.rowid, s.status, COALESCE(SUM(a.qty_good), 0) as good, COALESCE(SUM(a.qty_scrap), 0) as scrap";
		$sql .= " FROM ".$p."designtrace_jobstep as s LEFT JOIN ".$p."designtrace_jobattempt as a ON a.fk_step = s.rowid";
		$sql .= " WHERE s.fk_output = ".((int) $output->id)." GROUP BY s.rowid, s.status, s.position ORDER BY s.position ASC, s.rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return $this->setErrorAndFail($this->db->lasterror());
		}
		$good = 0.0;
		$scrap = 0.0;
		while ($obj = $this->db->fetch_object($resql)) {
			$scrap += (float) $obj->scrap;
			if ((int) $obj->status !== JobStep::STATUS_SKIPPED) {
				$good = (float) $obj->good;
			}
		}
		$sql = "UPDATE ".$p."designtrace_joboutput SET qty_good = ".((float) $good).", qty_scrap = ".((float) $scrap)." WHERE rowid = ".((int) $output->id);
		if (!$this->db->query($sql)) {
			return $this->setErrorAndFail($this->db->lasterror());
		}
		$output->qty_good = $good;
		$output->qty_scrap = $scrap;
		return 1;
	}

	/*
	 * Attempt photos (shop floor)
	 */

	/** Picture extensions an attempt photo may have */
	const PHOTO_EXTENSIONS = array('jpg', 'jpeg', 'png', 'gif', 'webp');

	/** Most photos kept per attempt */
	const PHOTO_MAX_PER_ATTEMPT = 10;

	/**
	 * Folder of the job's attempt photos: documents/designtrace/job/<ref>/photos
	 *
	 * @return	string		'' when the job has no ref yet
	 */
	public function getPhotoDir()
	{
		global $conf;
		$entity = (empty($this->entity) ? $conf->entity : $this->entity);
		if ((string) $this->ref === '' || empty($conf->designtrace->multidir_output[$entity])) {
			return '';
		}
		return $conf->designtrace->multidir_output[$entity].'/job/'.dol_sanitizeFileName($this->ref).'/photos';
	}

	/**
	 * Keep a photo of an attempt (a failed print, the finished part). Pictures only, checked by content; stored as
	 * a<attempt id>-<name>, a number added when the name is taken.
	 *
	 * @param	User		$user		User
	 * @param	JobAttempt	$attempt	Attempt of this job
	 * @param	string		$srcpath	Uploaded (or, $isupload = 0, local) file
	 * @param	string		$origname	Name given by the browser
	 * @param	int<0,1>	$isupload	1 = a PHP upload (moved with move_uploaded_file)
	 * @return	string|int<-1,-1>		Stored file name, or -1 (error set)
	 */
	public function addAttemptPhoto(User $user, $attempt, $srcpath, $origname, $isupload = 1)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

		$step = new JobStep($this->db);
		if (empty($attempt->fk_step) || $step->fetch((int) $attempt->fk_step) <= 0 || !$this->getStepOutput($step)) {
			return $this->setErrorAndFail($langs->trans('ErrorRecordNotFound'));
		}
		$name = dol_sanitizeFileName(basename((string) $origname));
		$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$info = (is_file($srcpath) ? @getimagesize($srcpath) : false);
		if (!in_array($ext, self::PHOTO_EXTENSIONS, true) || !is_array($info) || empty($info[0])) {
			return $this->setErrorAndFail($langs->trans('ErrorJobPhotoNotImage', $name));
		}
		dol_include_once('/designtrace/class/revisionfile.class.php');
		$max = RevisionFile::getMaxUploadBytes();
		if ($max > 0 && dol_filesize($srcpath) > $max) {
			return $this->setErrorAndFail($langs->trans('ErrorFileSizeTooLarge').' ('.$name.')');
		}
		if (count($this->fetchAttemptPhotos((int) $attempt->id)[(int) $attempt->id] ?? array()) >= self::PHOTO_MAX_PER_ATTEMPT) {
			return $this->setErrorAndFail($langs->trans('ErrorJobTooManyPhotos', self::PHOTO_MAX_PER_ATTEMPT));
		}
		$dir = $this->getPhotoDir();
		if ($dir === '' || dol_mkdir($dir) < 0) {
			return $this->setErrorAndFail($langs->trans('ErrorCanNotCreateDir', $dir));
		}
		$prefix = 'a'.((int) $attempt->id).'-';
		$base = pathinfo($name, PATHINFO_FILENAME);
		$stored = $prefix.$base.'.'.$ext;
		for ($n = 2; file_exists(dol_osencode($dir.'/'.$stored)); $n++) {
			$stored = $prefix.$base.'-'.$n.'.'.$ext;
		}
		$res = dol_move_uploaded_file($srcpath, $dir.'/'.$stored, 0, 0, 0, 0, 'userfile', $dir, $isupload ? 0 : 1);
		if (!is_numeric($res) || (int) $res <= 0) {
			return $this->setErrorAndFail($langs->trans(is_numeric($res) ? 'ErrorFileNotUploaded' : (string) preg_replace('/:.*$/', '', (string) $res)).' ('.$name.')');
		}
		dol_syslog(__METHOD__.' '.$this->ref.' attempt '.((int) $attempt->id).' photo '.$stored.' by '.$user->login, LOG_DEBUG);
		return $stored;
	}

	/**
	 * Photos of the job's attempts, per attempt id
	 *
	 * @param	int		$attemptid	Only this attempt, 0 = all
	 * @return	array<int,string[]>	Attempt id => file names, oldest first
	 */
	public function fetchAttemptPhotos($attemptid = 0)
	{
		$dir = $this->getPhotoDir();
		$photos = array();
		if ($dir === '' || !is_dir(dol_osencode($dir))) {
			return $photos;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
		$filter = '^a'.($attemptid > 0 ? ((int) $attemptid) : '[0-9]+').'-';
		foreach (dol_dir_list($dir, 'files', 0, $filter, '', 'date', SORT_ASC) as $file) {
			if (preg_match('/^a(\d+)-/', $file['name'], $m)) {
				$photos[(int) $m[1]][] = $file['name'];
			}
		}
		return $photos;
	}

	/**
	 * Full path of one of the job's photos, '' when it is not one
	 *
	 * @param	string	$filename	Stored name
	 * @return	string
	 */
	public function getPhotoPath($filename)
	{
		$dir = $this->getPhotoDir();
		$filename = (string) $filename;
		if ($dir === '' || $filename !== basename($filename) || !preg_match('/^a\d+-/', $filename) || !in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::PHOTO_EXTENSIONS, true)) {
			return '';
		}
		$path = $dir.'/'.$filename;
		return (is_file(dol_osencode($path)) ? $path : '');
	}

	/*
	 * Helpers
	 */

	/**
	 * A revision this job may make: Released, or for a prototype job also Draft or In review
	 *
	 * @param	int		$revid	Revision id
	 * @return	int				>0 if OK, <0 if not (error set)
	 */
	public function checkRevision($revid)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		$rev = new ComponentRevision($this->db);
		if ($rev->fetch((int) $revid) <= 0) {
			return $this->setErrorAndFail($langs->trans('ErrorRecordNotFound'));
		}
		$allowed = array(ComponentRevision::STATUS_RELEASED);
		if ((int) $this->job_type === self::TYPE_PROTOTYPE) {
			$allowed = array(ComponentRevision::STATUS_DRAFT, ComponentRevision::STATUS_INREVIEW, ComponentRevision::STATUS_RELEASED);
		}
		if (!in_array((int) $rev->status, $allowed, true)) {
			return $this->setErrorAndFail($langs->trans((int) $this->job_type === self::TYPE_PROTOTYPE ? 'ErrorJobRevisionNotUsable' : 'ErrorJobRevisionNotReleased', $rev->ref));
		}
		return 1;
	}

	/**
	 * Output a step belongs to, when it is one of this job's
	 *
	 * @param	JobStep		$step	Step
	 * @return	?JobOutput
	 */
	public function getStepOutput($step)
	{
		$output = new JobOutput($this->db);
		if (empty($step->fk_output) || $output->fetch((int) $step->fk_output) <= 0 || (int) $output->fk_job !== (int) $this->id) {
			return null;
		}
		return $output;
	}

	/**
	 * Number of attempts on an output's steps
	 *
	 * @param	JobOutput	$output		Output
	 * @return	int
	 */
	private function countAttemptsOfOutput($output)
	{
		$p = $this->db->prefix();
		$sql = "SELECT COUNT(a.rowid) as nb FROM ".$p."designtrace_jobattempt as a INNER JOIN ".$p."designtrace_jobstep as s ON s.rowid = a.fk_step";
		$sql .= " WHERE s.fk_output = ".((int) $output->id);
		$resql = $this->db->query($sql);
		$obj = ($resql ? $this->db->fetch_object($resql) : null);
		return ($obj ? (int) $obj->nb : 0);
	}

	/**
	 * Next position under a parent
	 *
	 * @param	string	$table		Table without prefix
	 * @param	string	$column		Parent column
	 * @param	int		$parentid	Parent id
	 * @return	int
	 */
	private function nextPosition($table, $column, $parentid)
	{
		$resql = $this->db->query("SELECT MAX(position) as pos FROM ".$this->db->prefix().$this->db->sanitize($table)." WHERE ".$this->db->sanitize($column)." = ".((int) $parentid));
		$obj = ($resql ? $this->db->fetch_object($resql) : null);
		return ($obj && $obj->pos !== null ? (int) $obj->pos + 1 : 1);
	}

	/**
	 * Copy the errors of a part and return -1
	 *
	 * @param	CommonObject	$object		Part that failed
	 * @return	int<-1,-1>
	 */
	private function failFrom($object)
	{
		$this->setErrorsFromObject($object);
		return -1;
	}

	/**
	 * Set an error and return -1
	 *
	 * @param	string	$message	Translated message
	 * @return	int<-1,-1>
	 */
	private function setErrorAndFail($message)
	{
		$this->error = $message;
		$this->errors[] = $message;
		return -1;
	}

	/*
	 * Display
	 */

	/**
	 * Next number from the numbering module (DESIGNTRACE_JOB_ADDON, default mod_job_standard)
	 *
	 * @return	string	Ref, '' if KO
	 */
	public function getNextNumRef()
	{
		global $conf, $langs;
		$langs->load('designtrace@designtrace');

		$classname = getDolGlobalString('DESIGNTRACE_JOB_ADDON', 'mod_job_standard');
		$found = false;
		foreach (array_merge(array('/'), (array) $conf->modules_parts['models']) as $reldir) {
			$found = $found || @include_once dol_buildpath($reldir.'core/modules/designtrace/'.$classname.'.php');
		}
		if (!$found || !class_exists($classname)) {
			$this->setErrorAndFail($langs->trans('ErrorJobNumbering', $classname));
			return '';
		}
		$numbering = new $classname();
		'@phan-var-force ModeleNumRefJob $numbering';
		$ref = $numbering->getNextValue($this);
		if (empty($ref) || $ref == '-1') {	// A mask model returns 0 when no mask is set up
			$this->setErrorAndFail($numbering->error ?: $langs->trans('ErrorJobNumbering', $classname));
			return '';
		}
		return (string) $ref;
	}

	/**
	 * Tooltip
	 *
	 * @param	array<string,mixed>	$params		Parameters
	 * @return	array<string,string>
	 */
	public function getTooltipContentArray($params)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		$datas = array();
		$datas['picto'] = img_picto('', $this->picto).' <u>'.$langs->trans('Job').'</u> '.$this->getLibStatut(5);
		$datas['ref'] = '<br><b>'.$langs->trans('Ref').':</b> '.dol_escape_htmltag((string) $this->ref);
		if ((string) $this->label !== '') {
			$datas['label'] = '<br><b>'.$langs->trans('Label').':</b> '.dol_escape_htmltag((string) $this->label);
		}
		return $datas;
	}

	/**
	 * Link to the job card
	 *
	 * @param	int		$withpicto		0 no picto, 1 picto and ref, 2 picto only
	 * @param	string	$option			'nolink' for no link
	 * @param	int		$notooltip		1 = no tooltip
	 * @param	string	$morecss		More CSS
	 * @param	int		$save_lastsearch_value	Unused
	 * @return	string
	 */
	public function getNomUrl($withpicto = 0, $option = '', $notooltip = 0, $morecss = '', $save_lastsearch_value = -1)
	{
		$label = ($notooltip ? '' : implode($this->getTooltipContentArray(array())));
		$attrs = ($label ? ' title="'.dolPrintHTMLForAttribute($label).'" class="classfortooltip'.($morecss ? ' '.$morecss : '').'"' : ($morecss ? ' class="'.$morecss.'"' : ''));
		$start = ($option === 'nolink' ? '<span'.$attrs.'>' : '<a href="'.dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $this->id).'"'.$attrs.'>');
		$end = ($option === 'nolink' ? '</span>' : '</a>');
		$out = $start;
		if ($withpicto) {
			$out .= img_object('', $this->picto, ($withpicto != 2 ? 'class="paddingright"' : ''));
		}
		if ($withpicto != 2) {
			$out .= dol_escape_htmltag((string) $this->ref);
		}
		return $out.$end;
	}

	/**
	 * Label of the job's status
	 *
	 * @param	int<0,6>	$mode	See LibStatut()
	 * @return	string
	 */
	public function getLibStatut($mode = 0)
	{
		return $this->LibStatut($this->status, $mode);
	}

	// phpcs:disable PEAR.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
	/**
	 * Label of a status
	 *
	 * @param	int			$status		Status
	 * @param	int<0,6>	$mode		0 long, 1 short, 2 picto + short, 3 picto, 4 picto + long, 5 short + picto, 6 long + picto
	 * @return	string
	 */
	public function LibStatut($status, $mode = 0)
	{
		// phpcs:enable
		global $langs;
		if ($status === null || $status === '') {
			return '';
		}
		$langs->load('designtrace@designtrace');
		$labels = array(self::STATUS_DRAFT => 'Draft', self::STATUS_READY => 'JobReady', self::STATUS_INPROGRESS => 'JobInProgress', self::STATUS_DONE => 'JobDone', self::STATUS_CLOSED => 'JobClosed', self::STATUS_CANCELED => 'Canceled');
		$types = array(self::STATUS_DRAFT => 'status0', self::STATUS_READY => 'status1', self::STATUS_INPROGRESS => 'status3', self::STATUS_DONE => 'status4', self::STATUS_CLOSED => 'status6', self::STATUS_CANCELED => 'status9');
		$label = $langs->transnoentitiesnoconv($labels[(int) $status] ?? 'Unknown');
		return dolGetStatus($label, $label, '', $types[(int) $status] ?? 'status0', $mode);
	}
}
