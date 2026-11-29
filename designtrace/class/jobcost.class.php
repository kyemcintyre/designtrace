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
 * \file        designtrace/class/jobcost.class.php
 * \ingroup     designtrace
 * \brief       Production job costing: actual cost, margin against the order, overruns suggested as invoice lines
 */

dol_include_once('/designtrace/class/job.class.php');


/**
 * Cost of a job = material used + material wasted (at the average cost when posted) + machine minutes × the machine's
 * hourly rate (Resource extrafield designtrace_hourly_rate). Overruns of a billable job (material or machine time above
 * what the good runs needed) are suggested as invoice lines; approving one adds it to a draft invoice of the order.
 */
class DesignTraceJobCost
{
	const KIND_MATERIAL = 1;
	const KIND_MACHINE = 2;

	const CHARGE_APPROVED = 1;
	const CHARGE_DISMISSED = 2;

	/** Extrafield of Dolibarr resources holding the machine's hourly rate */
	const RATE_FIELD = 'designtrace_hourly_rate';

	/** @var string Last error */
	public static $error = '';

	/**
	 * Hourly rates of machines (Dolibarr resources), 0 when not set
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int[]	$ids	Resource ids
	 * @return	array<int,float>
	 */
	public static function getMachineRates($db, $ids)
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));
		$rates = array_fill_keys($ids, 0.0);
		if (!$ids || !isModEnabled('resource')) {
			return $rates;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('resource');
		if (empty($extrafields->attributes['resource']['label'][self::RATE_FIELD])) {
			return $rates;
		}
		$sql = "SELECT fk_object, ".self::RATE_FIELD." as rate FROM ".$db->prefix()."resource_extrafields WHERE fk_object IN (".$db->sanitize(implode(',', $ids)).")";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rates[(int) $obj->fk_object] = (float) $obj->rate;
		}
		return $rates;
	}

	/**
	 * Whether the Resource module is on but the hourly rate field is not there (DesignTrace was activated before
	 * Resource: switching DesignTrace off and on creates it)
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	bool
	 */
	public static function isRateFieldMissing($db)
	{
		if (!isModEnabled('resource')) {
			return false;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('resource');
		return empty($extrafields->attributes['resource']['label'][self::RATE_FIELD]);
	}

	/**
	 * Actual cost of a job. Machine minutes not recorded on an attempt count as the step's plan.
	 *
	 * @param	Job		$job	Job
	 * @return	array{material_used:float,material_waste:float,machine:float,machine_minutes:int,total:float,machines:array<int,array{minutes:int,planned:int,rate:float,cost:float}>,outputs:array<int,float>}
	 */
	public static function getCost($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$cost = array('material_used' => 0.0, 'material_waste' => 0.0, 'machine' => 0.0, 'machine_minutes' => 0, 'total' => 0.0, 'machines' => array(), 'outputs' => array());

		// Material, at the average cost stored when it was posted
		$sql = "SELECT c.kind, c.fk_output, SUM(c.qty * COALESCE(c.unit_cost, 0)) as amount FROM ".$p."designtrace_jobconsumption as c";
		$sql .= " WHERE c.fk_job = ".((int) $job->id)." AND c.kind IN (".JobConsumption::KIND_USED.", ".JobConsumption::KIND_WASTE.")";
		$sql .= " GROUP BY c.kind, c.fk_output";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$cost[(int) $obj->kind === JobConsumption::KIND_WASTE ? 'material_waste' : 'material_used'] += (float) $obj->amount;
			$oid = (int) $obj->fk_output;
			$cost['outputs'][$oid] = ($cost['outputs'][$oid] ?? 0.0) + (float) $obj->amount;
		}

		// Machine time, per step on its machine
		$machines = self::fetchMachineTime($job);
		$rates = self::getMachineRates($db, array_keys($machines['resources']));
		foreach ($machines['steps'] as $row) {
			$amount = $row['minutes'] / 60 * ($rates[$row['resource']] ?? 0.0);
			$cost['machine'] += $amount;
			$cost['machine_minutes'] += $row['minutes'];
			$cost['outputs'][$row['output']] = ($cost['outputs'][$row['output']] ?? 0.0) + $amount;
		}
		foreach ($machines['resources'] as $rid => $row) {
			$rate = ($rates[$rid] ?? 0.0);
			$cost['machines'][$rid] = array('minutes' => $row['minutes'], 'planned' => $row['planned'], 'rate' => $rate, 'cost' => $row['minutes'] / 60 * $rate);
		}
		$cost['total'] = $cost['material_used'] + $cost['material_waste'] + $cost['machine'];
		return $cost;
	}

	/**
	 * Machine minutes per step (actual, plan for missing values) and per machine with what the good runs needed
	 * (planned minutes × runs that were not failed)
	 *
	 * @param	Job		$job	Job
	 * @return	array{steps:array<int,array{output:int,resource:int,minutes:int}>,resources:array<int,array{minutes:int,planned:int}>}
	 */
	public static function fetchMachineTime($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$sql = "SELECT s.rowid, s.fk_output, s.fk_resource, s.planned_minutes,";
		$sql .= " SUM(COALESCE(a.machine_minutes, s.planned_minutes, 0)) as minutes,";
		$sql .= " SUM(CASE WHEN a.result <> ".JobAttempt::RESULT_FAILED." THEN 1 ELSE 0 END) as runs_ok";
		$sql .= " FROM ".$p."designtrace_jobstep as s INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " INNER JOIN ".$p."designtrace_jobattempt as a ON a.fk_step = s.rowid";
		$sql .= " WHERE o.fk_job = ".((int) $job->id);
		$sql .= " GROUP BY s.rowid, s.fk_output, s.fk_resource, s.planned_minutes";
		$out = array('steps' => array(), 'resources' => array());
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rid = (int) $obj->fk_resource;
			$out['steps'][(int) $obj->rowid] = array('output' => (int) $obj->fk_output, 'resource' => $rid, 'minutes' => (int) $obj->minutes);
			if ($rid > 0) {
				$row = $out['resources'][$rid] ?? array('minutes' => 0, 'planned' => 0);
				$row['minutes'] += (int) $obj->minutes;
				$row['planned'] += (int) $obj->planned_minutes * (int) $obj->runs_ok;
				$out['resources'][$rid] = $row;
			}
		}
		return $out;
	}

	/**
	 * What the customer pays for the job: totals (excl. tax) of the order lines it makes, plus extra lines approved
	 * onto invoices. Null when nothing is billed (internal, prototype, warranty rework, no order line).
	 *
	 * @param	Job		$job	Job
	 * @return	?float
	 */
	public static function getRevenue($job)
	{
		if (!self::isBillable($job)) {
			return null;
		}
		$db = $job->db;
		$p = $db->prefix();
		$revenue = null;
		// An order line made by several jobs (a split batch, a remake) is shared out first come, first served: each
		// job's output takes what is left of the line's qty, so a remake of parts already made earns nothing
		$sql = "SELECT d.rowid as line_id, d.qty as line_qty, d.total_ht, o.qty, o.fk_job FROM ".$p."commandedet as d";
		$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.fk_commandedet = d.rowid AND o.kind = ".JobOutput::KIND_ORDER_LINE;
		$sql .= " INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job AND j.status <> ".Job::STATUS_CANCELED;
		$sql .= " WHERE d.rowid IN (SELECT o2.fk_commandedet FROM ".$p."designtrace_joboutput as o2 WHERE o2.fk_job = ".((int) $job->id)." AND o2.kind = ".JobOutput::KIND_ORDER_LINE.")";
		$sql .= " ORDER BY d.rowid ASC, o.fk_job ASC, o.rowid ASC";
		$resql = $db->query($sql);
		$left = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$lid = (int) $obj->line_id;
			if (!isset($left[$lid])) {
				$left[$lid] = (float) $obj->line_qty;
			}
			$share = min((float) $obj->qty, $left[$lid]);
			$left[$lid] -= $share;
			if ((int) $obj->fk_job === (int) $job->id) {
				$revenue = ($revenue ?? 0.0) + ((float) $obj->line_qty > 0 ? (float) $obj->total_ht * $share / (float) $obj->line_qty : 0.0);
			}
		}
		$billed = 0.0;
		foreach (self::fetchCharges($job) as $charge) {
			if ((int) $charge->status === self::CHARGE_APPROVED) {
				$billed += self::chargeAmount((int) $charge->kind, (float) $charge->qty, (float) $charge->unit_price);
			}
		}
		if ($billed > 0) {
			$revenue = ($revenue ?? 0.0) + $billed;
		}
		return $revenue;
	}

	/**
	 * Whether the customer pays for this job: order jobs, and rework jobs not under warranty
	 *
	 * @param	Job		$job	Job
	 * @return	bool
	 */
	public static function isBillable($job)
	{
		if ((int) $job->fk_soc <= 0) {
			return false;
		}
		return ((int) $job->job_type === Job::TYPE_ORDER || ((int) $job->job_type === Job::TYPE_REWORK && !empty($job->billable)));
	}

	/**
	 * Amount excl. tax of a charge (machine time is priced per hour, counted in minutes)
	 *
	 * @param	int		$kind		KIND_*
	 * @param	float	$qty		Quantity
	 * @param	float	$price		Unit price
	 * @return	float
	 */
	public static function chargeAmount($kind, $qty, $price)
	{
		return ($kind === self::KIND_MACHINE ? round($qty / 60, 2) : $qty) * $price;
	}

	/**
	 * Cost per good unit of each output (material and machine time booked to it; nothing when nothing good came out)
	 *
	 * @param	Job		$job	Job
	 * @return	array<int,float>	Output id => cost per good unit
	 */
	public static function getUnitCosts($job)
	{
		$cost = self::getCost($job);
		$units = array();
		foreach ($job->fetchOutputs() as $output) {
			if ((float) $output->qty_good > 0) {
				$units[(int) $output->id] = ($cost['outputs'][(int) $output->id] ?? 0.0) / (float) $output->qty_good;
			}
		}
		return $units;
	}

	/**
	 * Actual cost per unit of a revision on the last Done or Closed job that made good parts of it (for quoting)
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$revid	Revision
	 * @return	?array{job_id:int,job_ref:string,unit_cost:float,qty_good:float,date:int}
	 */
	public static function getLastUnitCost($db, $revid)
	{
		$p = $db->prefix();
		$sql = "SELECT o.rowid, o.fk_job, o.qty_good FROM ".$p."designtrace_joboutput as o INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job";
		$sql .= " WHERE o.fk_revision = ".((int) $revid)." AND o.qty_good > 0 AND j.status IN (".Job::STATUS_DONE.", ".Job::STATUS_CLOSED.")";
		$sql .= " AND j.entity IN (".getEntity('job').")";
		$sql .= " ORDER BY j.date_done DESC, j.rowid DESC";
		$sql .= $db->plimit(1);
		$resql = $db->query($sql);
		$obj = ($resql ? $db->fetch_object($resql) : null);
		if (!$obj) {
			return null;
		}
		$job = new Job($db);
		if ($job->fetch((int) $obj->fk_job) <= 0) {
			return null;
		}
		$units = self::getUnitCosts($job);
		return array('job_id' => (int) $job->id, 'job_ref' => (string) $job->ref, 'unit_cost' => (float) ($units[(int) $obj->rowid] ?? 0.0), 'qty_good' => (float) $obj->qty_good, 'date' => (int) $job->date_done);
	}

	/*
	 * Bill extra
	 */

	/**
	 * Decisions already taken on the job's overruns
	 *
	 * @param	Job		$job	Job
	 * @return	stdClass[]	rowid, kind, fk_product, fk_resource, qty, unit_price, status, fk_facture, fk_facturedet, note, date_creation, fk_user_creat
	 */
	public static function fetchCharges($job)
	{
		$rows = array();
		$sql = "SELECT rowid, kind, fk_product, fk_resource, qty, unit_price, status, fk_facture, fk_facturedet, note, date_creation, fk_user_creat";
		$sql .= " FROM ".$job->db->prefix()."designtrace_jobcharge WHERE fk_job = ".((int) $job->id)." ORDER BY rowid ASC";
		$resql = $job->db->query($sql);
		while ($resql && ($obj = $job->db->fetch_object($resql))) {
			$obj->date_creation = $job->db->jdate($obj->date_creation);
			$rows[] = $obj;
		}
		return $rows;
	}

	/**
	 * Overruns of a billable job not yet approved or dismissed. Material: used + wasted above qty per run × runs that
	 * were not failed. Machine time: minutes above planned minutes × runs that were not failed.
	 *
	 * @param	Job		$job	Job
	 * @return	array<string,array{key:string,kind:int,fk_product:int,fk_resource:int,qty:float,planned:float,actual:float,unit_price:float,label:string}>
	 */
	public static function getSuggestedCharges($job)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		if (!self::isBillable($job)) {
			return array();
		}
		$db = $job->db;
		$p = $db->prefix();
		$decided = array();
		foreach (self::fetchCharges($job) as $charge) {
			$key = self::chargeKey((int) $charge->kind, (int) ($charge->kind == self::KIND_MATERIAL ? $charge->fk_product : $charge->fk_resource));
			$decided[$key] = ($decided[$key] ?? 0.0) + (float) $charge->qty;
		}
		$suggestions = array();

		// Material: actual (used + waste) against plan for the runs that were not failed
		$planned = array();
		$sql = "SELECT m.fk_product, SUM(m.qty_planned * (SELECT COUNT(a.rowid) FROM ".$p."designtrace_jobattempt as a WHERE a.fk_step = s.rowid AND a.result <> ".JobAttempt::RESULT_FAILED.")) as planned";
		$sql .= " FROM ".$p."designtrace_jobmaterial as m INNER JOIN ".$p."designtrace_jobstep as s ON s.rowid = m.fk_step";
		$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output WHERE o.fk_job = ".((int) $job->id)." GROUP BY m.fk_product";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$planned[(int) $obj->fk_product] = (float) $obj->planned;
		}
		$actual = array();
		$sql = "SELECT fk_product, SUM(qty) as qty FROM ".$p."designtrace_jobconsumption WHERE fk_job = ".((int) $job->id);
		$sql .= " AND kind IN (".JobConsumption::KIND_USED.", ".JobConsumption::KIND_WASTE.") GROUP BY fk_product";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$actual[(int) $obj->fk_product] = (float) $obj->qty;
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		foreach ($actual as $pid => $qty) {
			$key = self::chargeKey(self::KIND_MATERIAL, $pid);
			$over = round($qty - ($planned[$pid] ?? 0.0) - ($decided[$key] ?? 0.0), 4);
			if ($over <= 0) {
				continue;
			}
			$product = new Product($db);
			$product->fetch($pid);
			$price = ((float) $product->price > 0 ? (float) $product->price : (float) $product->pmp);
			$suggestions[$key] = array('key' => $key, 'kind' => self::KIND_MATERIAL, 'fk_product' => $pid, 'fk_resource' => 0, 'qty' => $over,
				'planned' => ($planned[$pid] ?? 0.0), 'actual' => $qty, 'unit_price' => $price,
				'label' => $langs->trans('JobChargeMaterial', $job->ref, $product->ref.' '.$product->label));
		}

		// Machine time
		$machines = self::fetchMachineTime($job)['resources'];
		$rates = self::getMachineRates($db, array_keys($machines));
		foreach ($machines as $rid => $row) {
			$key = self::chargeKey(self::KIND_MACHINE, $rid);
			$over = $row['minutes'] - $row['planned'] - (int) ($decided[$key] ?? 0);
			if ($over <= 0) {
				continue;
			}
			$suggestions[$key] = array('key' => $key, 'kind' => self::KIND_MACHINE, 'fk_product' => 0, 'fk_resource' => $rid, 'qty' => (float) $over,
				'planned' => (float) $row['planned'], 'actual' => (float) $row['minutes'], 'unit_price' => ($rates[$rid] ?? 0.0),
				'label' => $langs->trans('JobChargeMachine', $job->ref, self::machineRef($db, $rid), $over));
		}
		return $suggestions;
	}

	/**
	 * Key of a suggestion
	 *
	 * @param	int		$kind	KIND_*
	 * @param	int		$id		Product or resource id
	 * @return	string
	 */
	public static function chargeKey($kind, $id)
	{
		return ($kind === self::KIND_MACHINE ? 'machine' : 'material').':'.((int) $id);
	}

	/**
	 * Approve a suggested overrun onto a draft invoice: the one an earlier charge of this job went to, else a draft
	 * invoice made from the job's order, else a new draft invoice for the job's customer linked to the order (or ticket)
	 *
	 * @param	User	$user		User (rights job billinvoice and facture creer)
	 * @param	Job		$job		Job
	 * @param	string	$key		Suggestion key
	 * @param	float	$qty		Quantity to bill (stock unit, or minutes), at most the suggestion's
	 * @param	float	$price		Unit price excl. tax (per stock unit, or per hour)
	 * @param	string	$note		Note kept with the decision
	 * @return	int					Invoice id if OK, <0 if KO (self::$error)
	 */
	public static function approveCharge(User $user, $job, $key, $qty, $price, $note = '')
	{
		global $langs, $mysoc;
		$langs->loadLangs(array('errors', 'bills', 'designtrace@designtrace'));
		self::$error = '';
		if (!$user->hasRight('designtrace', 'job', 'billinvoice') || !$user->hasRight('facture', 'creer')) {
			return self::fail($langs->trans('NotEnoughPermissions'));
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$soc = new Societe($job->db);
		if ($soc->fetch((int) $job->fk_soc) <= 0) {
			return self::fail($langs->trans('ErrorRecordNotFound'));
		}

		// The job row is locked while the overrun is read and billed: a double submit cannot bill it twice
		$job->db->begin();
		if (!self::lockJob($job)) {
			$job->db->rollback();
			return -1;
		}
		$suggestion = self::getSuggestedCharges($job)[$key] ?? null;
		if (!$suggestion) {
			$job->db->rollback();
			return self::fail($langs->trans('ErrorJobChargeNotSuggested'));
		}
		$qty = (float) $qty;
		if ($qty <= 0 || $qty > $suggestion['qty'] + 1e-6 || (float) $price < 0) {
			$job->db->rollback();
			return self::fail($langs->trans('ErrorJobChargeQty', price2num($suggestion['qty'])));
		}
		$invoice = self::findDraftInvoice($job);
		if (!$invoice) {
			$invoice = new Facture($job->db);
			$invoice->socid = (int) $job->fk_soc;
			$invoice->type = Facture::TYPE_STANDARD;
			$invoice->date = dol_now();
			$invoice->fk_project = (int) $job->fk_project;
			$invoice->note_private = $langs->transnoentities('JobChargeInvoiceNote', $job->ref);
			$invoice->linked_objects = array();
			if (!empty($job->fk_commande)) {
				$invoice->linked_objects['commande'] = (int) $job->fk_commande;
			}
			if (!empty($job->fk_ticket)) {
				$invoice->linked_objects['ticket'] = (int) $job->fk_ticket;
			}
			if ($invoice->create($user) <= 0) {
				$job->db->rollback();
				return self::fail($invoice->error ?: implode(', ', $invoice->errors));
			}
		}
		$isMachine = ((int) $suggestion['kind'] === self::KIND_MACHINE);
		$lineqty = ($isMachine ? round($qty / 60, 2) : $qty);
		$desc = ($isMachine ? $langs->transnoentities('JobChargeMachine', $job->ref, self::machineRef($job->db, (int) $suggestion['fk_resource']), (int) round($qty)) : $langs->transnoentities('JobChargeMaterialLine', $job->ref));
		$vat = get_default_tva($mysoc, $soc, $isMachine ? 0 : (int) $suggestion['fk_product']);
		$lineid = $invoice->addline($desc, (float) $price, $lineqty, $vat, 0, 0, $isMachine ? 0 : (int) $suggestion['fk_product'], 0, '', '', 0, 0, 0, 'HT', 0, $isMachine ? 1 : 0);
		if ($lineid <= 0) {
			$job->db->rollback();
			return self::fail($invoice->error ?: implode(', ', $invoice->errors));
		}
		if (self::insertCharge($user, $job, $suggestion, $qty, (float) $price, self::CHARGE_APPROVED, $note, (int) $invoice->id, (int) $lineid) < 0) {
			$job->db->rollback();
			return -1;
		}
		$job->db->commit();
		return (int) $invoice->id;
	}

	/**
	 * Dismiss (part of) a suggested overrun: it is not billed and no longer suggested
	 *
	 * @param	User	$user	User (right job billinvoice)
	 * @param	Job		$job	Job
	 * @param	string	$key	Suggestion key
	 * @param	string	$note	Why (kept with the decision)
	 * @return	int				>0 if OK, <0 if KO (self::$error)
	 */
	public static function dismissCharge(User $user, $job, $key, $note = '')
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		self::$error = '';
		if (!$user->hasRight('designtrace', 'job', 'billinvoice')) {
			return self::fail($langs->trans('NotEnoughPermissions'));
		}
		$job->db->begin();
		if (!self::lockJob($job)) {
			$job->db->rollback();
			return -1;
		}
		$suggestion = self::getSuggestedCharges($job)[$key] ?? null;
		if (!$suggestion) {
			$job->db->rollback();
			return self::fail($langs->trans('ErrorJobChargeNotSuggested'));
		}
		if (self::insertCharge($user, $job, $suggestion, (float) $suggestion['qty'], (float) $suggestion['unit_price'], self::CHARGE_DISMISSED, $note) < 0) {
			$job->db->rollback();
			return -1;
		}
		$job->db->commit();
		return 1;
	}

	/**
	 * Lock the job's row until the end of the transaction (charges are decided one at a time per job)
	 *
	 * @param	Job		$job	Job
	 * @return	bool
	 */
	private static function lockJob($job)
	{
		if (!$job->db->query("SELECT rowid FROM ".$job->db->prefix()."designtrace_job WHERE rowid = ".((int) $job->id)." FOR UPDATE")) {
			self::fail($job->db->lasterror());
			return false;
		}
		return true;
	}

	/**
	 * Draft invoice for the job's charges: one an earlier charge went to, else one made from the job's order
	 *
	 * @param	Job		$job	Job
	 * @return	?Facture
	 */
	private static function findDraftInvoice($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$ids = array();
		$sql = "SELECT f.rowid FROM ".$p."facture as f INNER JOIN ".$p."designtrace_jobcharge as c ON c.fk_facture = f.rowid";
		$sql .= " WHERE c.fk_job = ".((int) $job->id)." AND f.fk_statut = ".Facture::STATUS_DRAFT." ORDER BY f.rowid DESC";
		$resql = $db->query($sql);
		if ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		if (!$ids && !empty($job->fk_commande)) {
			$sql = "SELECT f.rowid FROM ".$p."facture as f INNER JOIN ".$p."element_element as ee ON ee.fk_target = f.rowid AND ee.targettype = 'facture'";
			$sql .= " AND ee.sourcetype = 'commande' AND ee.fk_source = ".((int) $job->fk_commande);
			$sql .= " WHERE f.fk_statut = ".Facture::STATUS_DRAFT." AND f.type = ".Facture::TYPE_STANDARD." AND f.fk_soc = ".((int) $job->fk_soc)." ORDER BY f.rowid DESC";
			$resql = $db->query($sql);
			if ($resql && ($obj = $db->fetch_object($resql))) {
				$ids[] = (int) $obj->rowid;
			}
		}
		if (!$ids) {
			return null;
		}
		$invoice = new Facture($db);
		return ($invoice->fetch($ids[0]) > 0 ? $invoice : null);
	}

	/**
	 * Record a decision on a suggestion
	 *
	 * @param	User					$user			User
	 * @param	Job						$job			Job
	 * @param	array<string,mixed>		$suggestion		Suggestion
	 * @param	float					$qty			Quantity
	 * @param	float					$price			Unit price
	 * @param	int						$status			CHARGE_*
	 * @param	string					$note			Note
	 * @param	int						$invoiceid		Invoice
	 * @param	int						$lineid			Invoice line
	 * @return	int										>0 if OK, <0 if KO
	 */
	private static function insertCharge(User $user, $job, $suggestion, $qty, $price, $status, $note, $invoiceid = 0, $lineid = 0)
	{
		global $conf;
		$db = $job->db;
		$sql = "INSERT INTO ".$db->prefix()."designtrace_jobcharge (entity, fk_job, kind, fk_product, fk_resource, qty, unit_price, status, fk_facture, fk_facturedet, note, date_creation, fk_user_creat)";
		$sql .= " VALUES (".((int) (empty($job->entity) ? $conf->entity : $job->entity)).", ".((int) $job->id).", ".((int) $suggestion['kind']).",";
		$sql .= " ".((int) $suggestion['fk_product'] > 0 ? (int) $suggestion['fk_product'] : "NULL").", ".((int) $suggestion['fk_resource'] > 0 ? (int) $suggestion['fk_resource'] : "NULL").",";
		$sql .= " ".((float) $qty).", ".((float) $price).", ".((int) $status).", ".($invoiceid > 0 ? (int) $invoiceid : "NULL").", ".($lineid > 0 ? (int) $lineid : "NULL").",";
		$sql .= " '".$db->escape(dol_trunc(trim((string) $note), 250, 'right', 'UTF-8', 1))."', '".$db->idate(dol_now())."', ".((int) $user->id).")";
		if (!$db->query($sql)) {
			return self::fail($db->lasterror());
		}
		return 1;
	}

	/**
	 * Ref of a machine (Dolibarr resource)
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$id		Resource id
	 * @return	string
	 */
	public static function machineRef($db, $id)
	{
		if ((int) $id <= 0 || !isModEnabled('resource')) {
			return '#'.((int) $id);
		}
		$resql = $db->query("SELECT ref FROM ".$db->prefix()."resource WHERE rowid = ".((int) $id));
		$obj = ($resql ? $db->fetch_object($resql) : null);
		return ($obj ? (string) $obj->ref : '#'.((int) $id));
	}

	/**
	 * CAD time logged on the designs the job makes, in seconds per design ref (shown alongside, never added to the cost)
	 *
	 * @param	Job		$job	Job
	 * @return	array<string,int>
	 */
	public static function getCadTime($job)
	{
		dol_include_once('/designtrace/class/cadtime.class.php');
		dol_include_once('/designtrace/class/design.class.php');
		$db = $job->db;
		$p = $db->prefix();
		$sql = "SELECT DISTINCT d.rowid, d.ref FROM ".$p."designtrace_joboutput as o";
		$sql .= " INNER JOIN ".$p."designtrace_componentrevision as r ON r.rowid = o.fk_revision";
		$sql .= " INNER JOIN ".$p."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " INNER JOIN ".$p."designtrace_design as d ON d.rowid = c.fk_design";
		$sql .= " WHERE o.fk_job = ".((int) $job->id);
		$times = array();
		$resql = $db->query($sql);
		$designs = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$designs[(int) $obj->rowid] = (string) $obj->ref;
		}
		foreach ($designs as $id => $ref) {
			$design = new Design($db);
			$design->id = $id;
			$design->element = 'design';
			$seconds = 0;
			foreach (DesignTraceCadTime::fetchLines($db, $design) as $line) {
				$seconds += (int) $line->duration;
			}
			if ($seconds > 0) {
				$times[$ref] = $seconds;
			}
		}
		return $times;
	}

	/**
	 * Set the error and fail
	 *
	 * @param	string	$message	Message
	 * @return	int<-1,-1>
	 */
	private static function fail($message)
	{
		self::$error = (string) $message;
		return -1;
	}
}
