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

	/** Extrafield of Dolibarr resources holding the machine's hourly rate (what an hour costs you) */
	const RATE_FIELD = 'designtrace_hourly_rate';

	/** Extrafield of Dolibarr resources holding the service you charge machine time with (priced per hour) */
	const SERVICE_FIELD = 'designtrace_billing_service';

	/**
	 * Key of a labour service among time charges and time lines (jobdocline.chargekey)
	 *
	 * @param	int		$serviceid	Labour service (product id)
	 * @return	string
	 */
	public static function labourKey($serviceid)
	{
		return 'l:'.abs((int) $serviceid);
	}

	/**
	 * Key of a machine's time charged with one service among time charges and time lines (jobdocline.chargekey): a
	 * machine runs steps charged with different services (standard, engineering-grade...), each its own line
	 *
	 * @param	int		$resourceid		Machine (resource id)
	 * @param	int		$serviceid		Service its time is charged with
	 * @return	string
	 */
	public static function machineKey($resourceid, $serviceid)
	{
		return 'm:'.((int) $resourceid).':'.((int) $serviceid);
	}

	/**
	 * Charge key of a time line already on a document: its stored key, else (lines added before keys were stored) the
	 * labour service (negative fk_resource) or the machine with its own service
	 *
	 * @param	DoliDB		$db		Database handler
	 * @param	stdClass	$obj	jobdocline row (chargekey, fk_resource)
	 * @return	string
	 */
	public static function docLineKey($db, $obj)
	{
		if (!empty($obj->chargekey)) {
			return (string) $obj->chargekey;
		}
		$rid = (int) $obj->fk_resource;
		if ($rid < 0) {
			return self::labourKey(-$rid);
		}
		$services = self::getMachineServices($db, array($rid));
		return self::machineKey($rid, (int) ($services[$rid]['id'] ?? 0));
	}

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
	 * Service each machine's time is charged with (resource extrafield designtrace_billing_service)
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int[]	$ids	Resource ids
	 * @return	array<int,array{id:int,ref:string,label:string,price:float}>	Machines with a service only
	 */
	public static function getMachineServices($db, $ids)
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));
		$services = array();
		if (!$ids || !isModEnabled('resource')) {
			return $services;
		}
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($db);
		$extrafields->fetch_name_optionals_label('resource');
		if (empty($extrafields->attributes['resource']['label'][self::SERVICE_FIELD])) {
			return $services;
		}
		$sql = "SELECT e.fk_object, p.rowid, p.ref, p.label, p.price FROM ".$db->prefix()."resource_extrafields as e";
		$sql .= " INNER JOIN ".$db->prefix()."product as p ON p.rowid = e.".self::SERVICE_FIELD;
		$sql .= " WHERE e.fk_object IN (".$db->sanitize(implode(',', $ids)).")";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$services[(int) $obj->fk_object] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref, 'label' => (string) $obj->label, 'price' => (float) $obj->price);
		}
		return $services;
	}

	/**
	 * Price per hour of each machine's service for a customer: Dolibarr's sale price for that customer (price levels,
	 * customer prices), else the service's base price
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	array<int,array{id:int,ref:string,label:string,price:float}>	$services	getMachineServices()
	 * @param	int		$socid		Customer, 0 for the base price
	 * @return	array<int,array{id:int,ref:string,label:string,price:float}>
	 */
	public static function applyCustomerPrices($db, $services, $socid)
	{
		global $mysoc;
		if ((int) $socid <= 0 || !$services) {
			return $services;
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$soc = new Societe($db);
		if ($soc->fetch((int) $socid) <= 0) {
			return $services;
		}
		$prices = array();
		foreach ($services as $rid => $service) {
			if (!isset($prices[$service['id']])) {
				$product = new Product($db);
				$prices[$service['id']] = $service['price'];
				if ($product->fetch($service['id']) > 0) {
					$sell = $product->getSellPrice($mysoc, $soc);
					// A price level or customer price that is not filled in (0) leaves the base price
					if (is_array($sell) && isset($sell['pu_ht']) && (float) $sell['pu_ht'] > 0) {
						$prices[$service['id']] = (float) $sell['pu_ht'];
					}
				}
			}
			$services[$rid]['price'] = $prices[$service['id']];
		}
		return $services;
	}

	/**
	 * Machine time charged to the customer: the route's planned minutes (× runs once more than one good run was needed)
	 * at the price per hour of each machine's service. Machines without a service are not charged this way.
	 *
	 * @param	Job		$job	Job
	 * @return	array<int,array{minutes:int,hours:float,service:array{id:int,ref:string,label:string,price:float},amount:float}>
	 */
	public static function getMachineCharges($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$sql = "SELECT s.fk_resource, s.fk_machine_service, s.planned_minutes,";
		$sql .= " (SELECT COUNT(a.rowid) FROM ".$p."designtrace_jobattempt as a WHERE a.fk_step = s.rowid AND a.result <> ".JobAttempt::RESULT_FAILED.") as runs_ok";
		$sql .= " FROM ".$p."designtrace_jobstep as s INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " WHERE o.fk_job = ".((int) $job->id)." AND s.fk_resource > 0 AND s.planned_minutes > 0 AND s.status <> ".JobStep::STATUS_SKIPPED;
		$sql .= " ORDER BY s.rowid";
		$rows = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rows[] = $obj;
		}
		// Each step's service: its own, else its machine's
		$machineServices = self::getMachineServices($db, array_unique(array_map(function ($o) {
			return (int) $o->fk_resource;
		}, $rows)));
		$minutes = array();
		$serviceIds = array();
		foreach ($rows as $obj) {
			$rid = (int) $obj->fk_resource;
			$sid = ((int) $obj->fk_machine_service > 0 ? (int) $obj->fk_machine_service : (int) ($machineServices[$rid]['id'] ?? 0));
			if ($sid <= 0) {
				continue;
			}
			$key = self::machineKey($rid, $sid);
			$minutes[$key] = array('resource' => $rid, 'service' => $sid, 'minutes' => ($minutes[$key]['minutes'] ?? 0) + (int) $obj->planned_minutes * max(1, (int) $obj->runs_ok));
			$serviceIds[$sid] = $sid;
		}
		$services = self::applyCustomerPrices($db, self::getLabourServices($db, $serviceIds), (int) $job->fk_soc);
		$charges = array();
		foreach ($minutes as $key => $m) {
			if (!isset($services[$m['service']])) {
				continue;
			}
			$hours = round($m['minutes'] / 60, 2);
			$charges[$key] = array('kind' => 'machine', 'resource' => $m['resource'], 'minutes' => $m['minutes'], 'hours' => $hours, 'service' => $services[$m['service']],
				'amount' => $hours * $services[$m['service']]['price']);
		}
		return $charges;
	}

	/**
	 * A step's two machine prices: what an hour of its machine costs (the machine's hourly rate) and what it is charged
	 * (the step's own service, else the machine's, at the job customer's price)
	 *
	 * @param	Job			$job	Job
	 * @param	JobStep		$step	Step on a machine
	 * @return	array{rate:float,service:?array{id:int,ref:string,label:string,price:float},own:bool}
	 */
	public static function getStepMachinePrices($job, $step)
	{
		$db = $job->db;
		$rid = (int) $step->fk_resource;
		$own = ((int) $step->fk_machine_service > 0);
		$sid = ($own ? (int) $step->fk_machine_service : (int) (self::getMachineServices($db, array($rid))[$rid]['id'] ?? 0));
		$service = null;
		if ($sid > 0) {
			$service = self::applyCustomerPrices($db, self::getLabourServices($db, array($sid)), (int) $job->fk_soc)[$sid] ?? null;
		}
		return array('rate' => (float) (self::getMachineRates($db, array($rid))[$rid] ?? 0.0), 'service' => $service, 'own' => $own);
	}

	/**
	 * Labour cost per hour when the labour service has no cost price: the user's hourly rate (user card, Dolibarr's
	 * thm) when set, else DESIGNTRACE_LABOUR_RATE
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$userid	User who did the work, 0 for the default rate
	 * @return	float
	 */
	public static function getLabourRate($db, $userid = 0)
	{
		static $cache = array();
		$default = (float) price2num(getDolGlobalString('DESIGNTRACE_LABOUR_RATE', '0'));
		if ((int) $userid <= 0) {
			return $default;
		}
		if (!isset($cache[(int) $userid])) {
			$resql = $db->query("SELECT thm FROM ".$db->prefix()."user WHERE rowid = ".((int) $userid));
			$obj = ($resql ? $db->fetch_object($resql) : null);
			$cache[(int) $userid] = ($obj && $obj->thm !== null && (float) $obj->thm > 0 ? (float) $obj->thm : null);
		}
		return ($cache[(int) $userid] ?? $default);
	}

	/**
	 * Labour services (Dolibarr services, priced and costed per hour) by id, with their base sale price and cost price
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int[]	$ids	Product ids
	 * @return	array<int,array{id:int,ref:string,label:string,price:float,cost:float}>
	 */
	public static function getLabourServices($db, $ids)
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));
		$services = array();
		if (!$ids) {
			return $services;
		}
		$sql = "SELECT rowid, ref, label, price, cost_price FROM ".$db->prefix()."product WHERE fk_product_type = 1 AND entity IN (".getEntity('product').")";
		$sql .= " AND rowid IN (".$db->sanitize(implode(',', $ids)).")";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$services[(int) $obj->rowid] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref, 'label' => (string) $obj->label, 'price' => (float) $obj->price, 'cost' => (float) $obj->cost_price);
		}
		return $services;
	}

	/**
	 * Default labour service (DESIGNTRACE_LABOUR_SERVICE: a service picked in the setup; a reference typed before is still
	 * understood), used by steps that do not name their own
	 *
	 * @param	DoliDB	$db		Database handler
	 * @return	?array{id:int,ref:string,label:string,price:float,cost:float}
	 */
	public static function getLabourService($db)
	{
		$product = trim(getDolGlobalString('DESIGNTRACE_LABOUR_SERVICE'));
		if ($product === '') {
			return null;
		}
		$id = 0;
		if (ctype_digit($product)) {
			$id = (int) $product;
		} else {
			$resql = $db->query("SELECT rowid FROM ".$db->prefix()."product WHERE ref = '".$db->escape($product)."' AND entity IN (".getEntity('product').")");
			$obj = ($resql ? $db->fetch_object($resql) : null);
			$id = ($obj ? (int) $obj->rowid : 0);
		}
		return (self::getLabourServices($db, array($id))[$id] ?? null);
	}

	/**
	 * Labour service and cost per hour for a run: the step's service, else the default one; its cost price, else the
	 * user's hourly rate, else the fallback rate
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$serviceid	Step's labour service, 0 for the default one
	 * @param	int		$userid		User doing the work
	 * @return	array{service:int,rate:float}
	 */
	public static function resolveLabour($db, $serviceid, $userid)
	{
		$service = ((int) $serviceid > 0 ? (self::getLabourServices($db, array((int) $serviceid))[(int) $serviceid] ?? null) : self::getLabourService($db));
		return array('service' => ($service ? $service['id'] : 0), 'rate' => ($service && $service['cost'] > 0 ? $service['cost'] : self::getLabourRate($db, $userid)));
	}

	/**
	 * Labour of a job's steps that are not skipped: per step its planned minutes, the runs it took (at least 1, failed
	 * ones left out) and its labour service (the step's own, else the default one)
	 *
	 * @param	Job		$job	Job
	 * @return	array<int,array{output:int,minutes:int,runs:int,service:int}>	By step id
	 */
	private static function fetchLabourSteps($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$default = self::getLabourService($db);
		$sql = "SELECT s.rowid, s.fk_output, s.labour_minutes, s.fk_labour_service,";
		$sql .= " (SELECT COUNT(a.rowid) FROM ".$p."designtrace_jobattempt as a WHERE a.fk_step = s.rowid AND a.result <> ".JobAttempt::RESULT_FAILED.") as runs";
		$sql .= " FROM ".$p."designtrace_jobstep as s INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " WHERE o.fk_job = ".((int) $job->id)." AND s.labour_minutes > 0 AND s.status <> ".JobStep::STATUS_SKIPPED;
		$resql = $db->query($sql);
		$steps = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$steps[(int) $obj->rowid] = array('output' => (int) $obj->fk_output, 'minutes' => (int) $obj->labour_minutes, 'runs' => max(1, (int) $obj->runs),
				'service' => ((int) $obj->fk_labour_service > 0 ? (int) $obj->fk_labour_service : ($default ? $default['id'] : 0)));
		}
		return $steps;
	}

	/**
	 * Machine and labour time charged to the customer: getMachineCharges() plus, per labour service (key labourKey()),
	 * the route's planned labour minutes (× runs once more than one good run was needed) at that service's price for the
	 * customer (price level, customer prices)
	 *
	 * @param	Job		$job	Job
	 * @return	array<int,array{minutes:int,hours:float,service:array{id:int,ref:string,label:string,price:float},amount:float}>
	 */
	public static function getTimeCharges($job)
	{
		$charges = self::getMachineCharges($job);
		$minutes = array();
		foreach (self::fetchLabourSteps($job) as $s) {
			if ($s['service'] > 0) {
				$minutes[$s['service']] = ($minutes[$s['service']] ?? 0) + $s['minutes'] * $s['runs'];
			}
		}
		$services = self::applyCustomerPrices($job->db, self::getLabourServices($job->db, array_keys($minutes)), (int) $job->fk_soc);
		foreach ($minutes as $sid => $min) {
			if (isset($services[$sid]) && $services[$sid]['price'] > 0) {
				$hours = round($min / 60, 2);
				$charges[self::labourKey($sid)] = array('kind' => 'labour', 'resource' => 0, 'minutes' => $min, 'hours' => $hours, 'service' => $services[$sid], 'amount' => $hours * $services[$sid]['price']);
			}
		}
		return $charges;
	}

	/**
	 * Actual cost of a job. Machine minutes not recorded on an attempt count as the step's plan.
	 *
	 * @param	Job		$job	Job
	 * Labour: minutes recorded on each attempt (else the step's plan) at the cost price of the step's labour service (else
	 * the default one), else the rate of the user who recorded it.
	 *
	 * @param	Job		$job	Job
	 * @return	array{material_used:float,material_waste:float,machine:float,machine_minutes:int,labour:float,labour_minutes:int,labour_services:array<int,array{minutes:int,cost:float}>,total:float,machines:array<int,array{minutes:int,planned:int,rate:float,cost:float}>,outputs:array<int,float>}
	 */
	public static function getCost($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$cost = array('material_used' => 0.0, 'material_waste' => 0.0, 'machine' => 0.0, 'machine_minutes' => 0, 'labour' => 0.0, 'labour_minutes' => 0, 'labour_services' => array(), 'total' => 0.0, 'machines' => array(), 'outputs' => array());

		// Labour, at the rate kept on each run when it was recorded; runs recorded before rates were kept: the cost price
		// of the labour service, else the hourly rate of whoever recorded it
		$sql = "SELECT s.fk_output, COALESCE(a.fk_labour_service, s.fk_labour_service) as fk_labour_service, a.fk_user_creat, a.labour_rate,";
		$sql .= " SUM(COALESCE(a.labour_minutes, s.labour_minutes, 0)) as minutes FROM ".$p."designtrace_jobattempt as a";
		$sql .= " INNER JOIN ".$p."designtrace_jobstep as s ON s.rowid = a.fk_step INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " WHERE o.fk_job = ".((int) $job->id)." GROUP BY s.fk_output, COALESCE(a.fk_labour_service, s.fk_labour_service), a.fk_user_creat, a.labour_rate";
		$resql = $db->query($sql);
		$labour = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$labour[] = $obj;
		}
		$defaultLabour = self::getLabourService($db);
		$labourServices = self::getLabourServices($db, array_column($labour, 'fk_labour_service'));
		foreach ($labour as $obj) {
			$service = ((int) $obj->fk_labour_service > 0 ? ($labourServices[(int) $obj->fk_labour_service] ?? null) : $defaultLabour);
			$rate = ($obj->labour_rate !== null ? (float) $obj->labour_rate : ($service && $service['cost'] > 0 ? $service['cost'] : self::getLabourRate($db, (int) $obj->fk_user_creat)));
			$amount = (int) $obj->minutes / 60 * $rate;
			$sid = ($service ? $service['id'] : 0);
			$cost['labour_services'][$sid]['minutes'] = ($cost['labour_services'][$sid]['minutes'] ?? 0) + (int) $obj->minutes;
			$cost['labour_services'][$sid]['cost'] = ($cost['labour_services'][$sid]['cost'] ?? 0.0) + $amount;
			$cost['labour'] += $amount;
			$cost['labour_minutes'] += (int) $obj->minutes;
			$cost['outputs'][(int) $obj->fk_output] = ($cost['outputs'][(int) $obj->fk_output] ?? 0.0) + $amount;
		}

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
		$cost['total'] = $cost['material_used'] + $cost['material_waste'] + $cost['machine'] + $cost['labour'];
		return $cost;
	}

	/**
	 * Machine minutes per step (actual, plan for missing values) and per machine with what the good runs needed
	 * (planned minutes × runs that were not failed)
	 *
	 * @param	Job		$job	Job
	 * @return	array{steps:array<int,array{output:int,resource:int,minutes:int}>,resources:array<int,array{minutes:int,planned:int}>,services:array<string,array{resource:int,service:int,minutes:int,planned:int}>}
	 */
	public static function fetchMachineTime($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$sql = "SELECT s.rowid, s.fk_output, s.fk_resource, s.fk_machine_service, s.planned_minutes,";
		$sql .= " SUM(COALESCE(a.machine_minutes, s.planned_minutes, 0)) as minutes,";
		$sql .= " SUM(CASE WHEN a.result <> ".JobAttempt::RESULT_FAILED." THEN 1 ELSE 0 END) as runs_ok";
		$sql .= " FROM ".$p."designtrace_jobstep as s INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " INNER JOIN ".$p."designtrace_jobattempt as a ON a.fk_step = s.rowid";
		$sql .= " WHERE o.fk_job = ".((int) $job->id);
		$sql .= " GROUP BY s.rowid, s.fk_output, s.fk_resource, s.fk_machine_service, s.planned_minutes";
		$out = array('steps' => array(), 'resources' => array(), 'services' => array());
		$resql = $db->query($sql);
		$rows = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rows[] = $obj;
		}
		$machineServices = self::getMachineServices($db, array_unique(array_map(function ($o) {
			return (int) $o->fk_resource;
		}, $rows)));
		foreach ($rows as $obj) {
			$rid = (int) $obj->fk_resource;
			$out['steps'][(int) $obj->rowid] = array('output' => (int) $obj->fk_output, 'resource' => $rid, 'minutes' => (int) $obj->minutes);
			if ($rid > 0) {
				$row = $out['resources'][$rid] ?? array('minutes' => 0, 'planned' => 0);
				$row['minutes'] += (int) $obj->minutes;
				$row['planned'] += (int) $obj->planned_minutes * (int) $obj->runs_ok;
				$out['resources'][$rid] = $row;
				// Per service its time is charged with (the step's own, else the machine's; 0 = none)
				$sid = ((int) $obj->fk_machine_service > 0 ? (int) $obj->fk_machine_service : (int) ($machineServices[$rid]['id'] ?? 0));
				$skey = $rid.':'.$sid;
				$srow = $out['services'][$skey] ?? array('resource' => $rid, 'service' => $sid, 'minutes' => 0, 'planned' => 0);
				$srow['minutes'] += (int) $obj->minutes;
				$srow['planned'] += (int) $obj->planned_minutes * (int) $obj->runs_ok;
				$out['services'][$skey] = $srow;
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
		// Machine time counts once its line is on the order ("Add machine time"), as that line stands (staff may have
		// changed its price or discount); a planned charge that was never put on the order is not revenue
		if ((int) $job->fk_commande > 0) {
			$sql = "SELECT SUM(d.total_ht) as total, COUNT(d.rowid) as nb FROM ".$p."designtrace_jobdocline as l INNER JOIN ".$p."commandedet as d ON d.rowid = l.fk_line";
			$sql .= " WHERE l.fk_job = ".((int) $job->id)." AND l.element = 'commande' AND d.fk_commande = ".((int) $job->fk_commande);
			$resql = $db->query($sql);
			$obj = ($resql ? $db->fetch_object($resql) : null);
			if ($obj && (int) $obj->nb > 0) {
				$revenue = ($revenue ?? 0.0) + (float) $obj->total;
			}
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

	/**
	 * Put the job's machine time on its quote or order (draft only): one line per machine with a service, its planned
	 * hours (getMachineCharges()) at the service's price. Lines added before are updated (quantity), not added again.
	 *
	 * @param	User	$user	User (job write, and create on the quote or order)
	 * @param	Job		$job	Order job, on its order or, before the order exists, its quote
	 * @return	int				Lines added or updated, <0 if KO (self::$error)
	 */
	public static function syncMachineLines(User $user, $job)
	{
		global $langs, $mysoc;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		self::$error = '';
		$db = $job->db;
		$doc = self::loadDraftDocument($user, $job);
		if (!is_object($doc)) {
			return -1;
		}
		$docid = (int) $doc->id;
		$charges = self::getTimeCharges($job);
		$element = $doc->element;
		$table = ($element === 'propal' ? 'propaldet' : 'commandedet');
		$fk = ($element === 'propal' ? 'fk_propal' : 'fk_commande');
		// Lines this job already put on the document, per machine
		$existing = array();
		$sql = "SELECT l.rowid, l.fk_line, l.fk_resource, l.chargekey FROM ".$db->prefix()."designtrace_jobdocline as l INNER JOIN ".$db->prefix().$table." as d ON d.rowid = l.fk_line AND d.".$fk." = ".$docid;
		$sql .= " WHERE l.fk_job = ".((int) $job->id)." AND l.element = '".$db->escape($element)."'";
		$resql = $db->query($sql);
		$rows = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rows[] = $obj;
		}
		foreach ($rows as $obj) {
			$existing[self::docLineKey($db, $obj)] = array('map' => (int) $obj->rowid, 'line' => (int) $obj->fk_line);
		}
		if (!$charges && !$existing) {
			return self::fail($langs->trans('ErrorJobMachineLinesNone'));
		}
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$soc = new Societe($db);
		$soc->fetch((int) $doc->socid);
		$done = 0;
		$db->begin();
		// A machine no longer charged (step moved to another machine, skipped, plan or service removed): its line goes
		foreach (array_diff_key($existing, $charges) as $row) {
			$result = ($element === 'propal' ? $doc->deleteLine($row['line']) : $doc->deleteLine($user, $row['line']));
			if ($result <= 0 || !$db->query("DELETE FROM ".$db->prefix()."designtrace_jobdocline WHERE rowid = ".((int) $row['map']))) {
				$db->rollback();
				return self::fail($doc->error ?: ($db->lasterror() ?: $langs->trans('Error')));
			}
			$done++;
		}
		foreach ($charges as $key => $charge) {
			$desc = ($charge['kind'] === 'labour' ? $langs->transnoentities('JobLabourLine', $charge['service']['label'], $job->ref, $charge['minutes']) : $langs->transnoentities('JobMachineLine', self::machineRef($db, $charge['resource']), $charge['minutes']));
			$lineid = (int) ($existing[$key]['line'] ?? 0);
			if ($lineid > 0) {
				// Keep the line's price, discount and tax (staff may have changed them): the hours and text follow the plan
				$resql = $db->query("SELECT subprice, remise_percent, tva_tx, vat_src_code FROM ".$db->prefix().$table." WHERE rowid = ".$lineid);
				$line = ($resql ? $db->fetch_object($resql) : null);
				$vat = (string) $line->tva_tx.((string) $line->vat_src_code !== '' ? ' ('.$line->vat_src_code.')' : '');
				if ($element === 'propal') {
					$result = $doc->updateline($lineid, (float) $line->subprice, $charge['hours'], (float) $line->remise_percent, $vat, 0, 0, $desc, 'HT', 0, 0, 0, 0, 0, 0, '', 1);
				} else {
					$result = $doc->updateline($lineid, $desc, (float) $line->subprice, $charge['hours'], (float) $line->remise_percent, $vat, 0, 0, 'HT', 0, '', '', 1);
				}
			} else {
				$vat = get_default_tva($mysoc, $soc, (int) $charge['service']['id']);
				if ($element === 'propal') {
					$result = $doc->addline($desc, $charge['service']['price'], $charge['hours'], $vat, 0, 0, (int) $charge['service']['id'], 0, 'HT', 0, 0, 1);
				} else {
					$result = $doc->addline($desc, $charge['service']['price'], $charge['hours'], $vat, 0, 0, (int) $charge['service']['id'], 0, 0, 0, 'HT', 0, '', '', 1);
				}
				$rid = ($charge['kind'] === 'labour' ? -((int) $charge['service']['id']) : (int) $charge['resource']);
				if ($result > 0 && !$db->query("INSERT INTO ".$db->prefix()."designtrace_jobdocline (fk_job, element, fk_line, fk_resource, chargekey) VALUES (".((int) $job->id).", '".$db->escape($element)."', ".((int) $result).", ".$rid.", '".$db->escape($key)."')")) {
					$result = -1;
				}
			}
			if ($result <= 0) {
				$db->rollback();
				return self::fail($doc->error ?: ($db->lasterror() ?: $langs->trans('Error')));
			}
			$done++;
		}
		$db->commit();
		return $done;
	}

	/**
	 * The job's draft order, else its draft quote, that lines can be written to by this user
	 *
	 * @param	User	$user	User (job write, and create on the quote or order)
	 * @param	Job		$job	Order job
	 * @return	Propal|Commande|int<-1,-1>		-1 if KO (self::$error)
	 */
	private static function loadDraftDocument(User $user, $job)
	{
		global $langs;
		$db = $job->db;
		if ((int) $job->job_type !== Job::TYPE_ORDER || ((int) $job->fk_commande <= 0 && (int) $job->fk_propal <= 0)) {
			return self::fail($langs->trans('ErrorJobMachineLinesNoDocument'));
		}
		if ((int) $job->fk_commande > 0) {
			require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
			$doc = new Commande($db);
			$docid = (int) $job->fk_commande;
			$right = $user->hasRight('commande', 'creer');
		} else {
			require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
			$doc = new Propal($db);
			$docid = (int) $job->fk_propal;
			$right = $user->hasRight('propal', 'creer');
		}
		if (!$user->hasRight('designtrace', 'job', 'write') || !$right) {
			return self::fail($langs->trans('NotEnoughPermissions'));
		}
		if ($doc->fetch($docid) <= 0) {
			return self::fail($langs->trans('ErrorRecordNotFound'));
		}
		if ((int) $doc->status !== 0) {
			return self::fail($langs->trans('ErrorJobMachineLinesNotDraft', $doc->ref));
		}
		return $doc;
	}

	/*
	 * Estimate (suggested price)
	 */

	/**
	 * What the job should cost and sell for, from its route: per step, planned materials at their cost (average cost,
	 * else cost price), planned machine minutes at the machine's hourly rate and planned labour minutes at the default
	 * labour rate, all scaled by the runs it is expected to take (1 / (1 - the machine's failure rate over the last 12
	 * months), failures counted as fully lost). Price: machine and labour time at their services' prices for the
	 * customer, materials at their sale price for the customer (price levels, customer prices), anything without a
	 * price (a material not for sale, a machine or labour without a service) at cost + DESIGNTRACE_JOB_MARKUP %. Time already on its own line of the job's quote or
	 * order ("Add machine and labour time") is left out of the price, so it is not charged twice.
	 *
	 * @param	Job		$job	Job
	 * @return	array{markup:float,separate:string[],outputs:array<int,array{qty:float,material:float,machine:float,labour:float,allowance:float,cost:float,price:float,unit_price:float}>,total:array{cost:float,allowance:float,price:float}}
	 */
	public static function getEstimate($job)
	{
		$db = $job->db;
		$p = $db->prefix();
		$markup = (float) price2num(getDolGlobalString('DESIGNTRACE_JOB_MARKUP', '0'));
		$estimate = array('markup' => $markup, 'separate' => array(), 'outputs' => array(), 'total' => array('cost' => 0.0, 'allowance' => 0.0, 'price' => 0.0));
		$outputs = $job->fetchOutputs();
		if (!$outputs) {
			return $estimate;
		}
		foreach ($outputs as $output) {
			$estimate['outputs'][(int) $output->id] = array('qty' => (float) $output->qty, 'material' => 0.0, 'machine' => 0.0, 'labour' => 0.0, 'allowance' => 0.0, 'cost' => 0.0, 'price' => 0.0, 'unit_price' => 0.0);
		}

		$steps = array();
		$sql = "SELECT s.rowid, s.fk_output, s.fk_resource, s.fk_machine_service, s.planned_minutes, s.labour_minutes, s.fk_labour_service FROM ".$p."designtrace_jobstep as s";
		$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output WHERE o.fk_job = ".((int) $job->id)." AND s.status <> ".JobStep::STATUS_SKIPPED;
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$steps[(int) $obj->rowid] = array('output' => (int) $obj->fk_output, 'resource' => (int) $obj->fk_resource, 'machine_min' => (int) $obj->planned_minutes, 'labour_min' => (int) $obj->labour_minutes, 'labour_service' => (int) $obj->fk_labour_service, 'machine_service' => (int) $obj->fk_machine_service, 'material' => 0.0, 'material_price' => 0.0);
		}
		if (!$steps) {
			return $estimate;
		}
		// Materials: cost at the average cost (else cost price), price at their sale price for the customer (price
		// levels, customer prices), else cost + markup
		$factor = 1 + $markup / 100;
		$sql = "SELECT m.fk_step, m.fk_product, m.qty_planned, pr.pmp, pr.cost_price, pr.price FROM ".$p."designtrace_jobmaterial as m LEFT JOIN ".$p."product as pr ON pr.rowid = m.fk_product";
		$sql .= " WHERE m.fk_step IN (".$db->sanitize(implode(',', array_keys($steps))).")";
		$resql = $db->query($sql);
		$materials = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$materials[] = $obj;
		}
		$sale = array();
		foreach ($materials as $obj) {
			if ((int) $obj->fk_product > 0 && !isset($sale[(int) $obj->fk_product])) {
				$sale[(int) $obj->fk_product] = array('id' => (int) $obj->fk_product, 'ref' => '', 'label' => '', 'price' => (float) $obj->price);
			}
		}
		$sale = self::applyCustomerPrices($db, $sale, (int) $job->fk_soc);
		foreach ($materials as $obj) {
			$unit = ((float) $obj->pmp > 0 ? (float) $obj->pmp : (float) $obj->cost_price);
			$price = (float) ($sale[(int) $obj->fk_product]['price'] ?? 0.0);
			$steps[(int) $obj->fk_step]['material'] += (float) $obj->qty_planned * $unit;
			$steps[(int) $obj->fk_step]['material_price'] += (float) $obj->qty_planned * ($price > 0 ? $price : $unit * $factor);
		}

		// Failure rates of the machines over the last 12 months
		dol_include_once('/designtrace/class/jobprogress.class.php');
		$now = dol_now();
		$failure = array();
		foreach (DesignTraceJobProgress::fetchEstimatorStats($db, dol_time_plus_duree($now, -12, 'm'), $now)['machines'] as $m) {
			if ($m['failure_rate'] !== null) {
				$failure[(int) $m['resource_id']] = min(0.9, (float) $m['failure_rate']);
			}
		}
		$resources = array_values(array_filter(array_unique(array_column($steps, 'resource'))));
		$rates = self::getMachineRates($db, $resources);
		// Machine time services: the step's own, else its machine's, priced for the customer
		$machineServices = self::getMachineServices($db, $resources);
		foreach ($steps as $sid => $s) {
			if ($s['machine_service'] <= 0 && $s['resource'] > 0) {
				$steps[$sid]['machine_service'] = (int) ($machineServices[$s['resource']]['id'] ?? 0);
			}
		}
		$services = self::applyCustomerPrices($db, self::getLabourServices($db, array_column($steps, 'machine_service')), (int) $job->fk_soc);
		// Labour services: the step's own, else the default one; costed at their cost price, else the default labour
		// rate, and priced for the customer
		$labourRate = self::getLabourRate($db);
		$defaultLabour = self::getLabourService($db);
		foreach ($steps as $sid => $s) {
			if ($s['labour_service'] <= 0) {
				$steps[$sid]['labour_service'] = ($defaultLabour ? $defaultLabour['id'] : 0);
			}
		}
		$labourCosts = self::getLabourServices($db, array_column($steps, 'labour_service'));
		$labourPrices = self::applyCustomerPrices($db, $labourCosts, (int) $job->fk_soc);
		// Time billed on its own lines of the job's current document (lines still there: one deleted by hand is not billed)
		$onOrder = ((int) $job->fk_commande > 0);
		$sql = "SELECT DISTINCT l.fk_resource, l.chargekey FROM ".$p."designtrace_jobdocline as l";
		$sql .= " INNER JOIN ".$p.($onOrder ? "commandedet" : "propaldet")." as d ON d.rowid = l.fk_line AND d.".($onOrder ? "fk_commande = ".((int) $job->fk_commande) : "fk_propal = ".((int) $job->fk_propal));
		$sql .= " WHERE l.fk_job = ".((int) $job->id)." AND l.element = '".($onOrder ? 'commande' : 'propal')."'";
		$resql = $db->query($sql);
		$rows = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rows[] = $obj;
		}
		foreach ($rows as $obj) {
			$estimate['separate'][] = self::docLineKey($db, $obj);
		}

		foreach ($steps as $s) {
			$runs = 1 / (1 - ($failure[$s['resource']] ?? 0.0));
			$machineCost = $s['machine_min'] / 60 * ($s['resource'] > 0 ? (float) ($rates[$s['resource']] ?? 0.0) : 0.0);
			$labour = $labourCosts[$s['labour_service']] ?? null;
			$labourCost = $s['labour_min'] / 60 * ($labour && $labour['cost'] > 0 ? $labour['cost'] : $labourRate);
			$runCost = $s['material'] + $machineCost + $labourCost;
			$price = $s['material_price'] * $runs;
			if ($s['resource'] > 0 && isset($services[$s['machine_service']])) {
				$price += (in_array(self::machineKey($s['resource'], $s['machine_service']), $estimate['separate'], true) ? 0.0 : $s['machine_min'] / 60 * $runs * $services[$s['machine_service']]['price']);
			} else {
				$price += $machineCost * $runs * $factor;
			}
			if ($labour && ($labourPrices[$s['labour_service']]['price'] ?? 0) > 0) {
				$price += (in_array(self::labourKey($s['labour_service']), $estimate['separate'], true) ? 0.0 : $s['labour_min'] / 60 * $runs * $labourPrices[$s['labour_service']]['price']);
			} else {
				$price += $labourCost * $runs * $factor;
			}
			$o = &$estimate['outputs'][$s['output']];
			$o['material'] += $s['material'] * $runs;
			$o['machine'] += $machineCost * $runs;
			$o['labour'] += $labourCost * $runs;
			$o['allowance'] += $runCost * ($runs - 1);
			$o['cost'] += $runCost * $runs;
			$o['price'] += $price;
			unset($o);
		}
		foreach ($estimate['outputs'] as $oid => $o) {
			$estimate['outputs'][$oid]['price'] = round($o['price'], 2);
			$estimate['outputs'][$oid]['unit_price'] = ($o['qty'] > 0 ? round($o['price'] / $o['qty'], 2) : 0.0);
			$estimate['total']['cost'] += $o['cost'];
			$estimate['total']['allowance'] += $o['allowance'];
			$estimate['total']['price'] += round($o['price'], 2);
		}
		return $estimate;
	}

	/**
	 * Put an output's suggested unit price on the quote or order line it makes (draft only): the line keeps its
	 * quantity, discount, tax, description and everything else
	 *
	 * @param	User		$user		User (job write, and create on the quote or order)
	 * @param	Job			$job		Order job
	 * @param	int			$outputid	Output of kind quote line (job on its quote) or order line
	 * @return	int						1 if OK, <0 if KO (self::$error)
	 */
	public static function applySuggestedPrice(User $user, $job, $outputid)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		self::$error = '';
		$db = $job->db;
		$doc = self::loadDraftDocument($user, $job);
		if (!is_object($doc)) {
			return -1;
		}
		$onQuote = ($doc->element === 'propal');
		$output = null;
		foreach ($job->fetchOutputs() as $o) {
			if ((int) $o->id === (int) $outputid) {
				$output = $o;
			}
		}
		$lineid = ($output ? (int) ($onQuote ? $output->fk_propaldet : $output->fk_commandedet) : 0);
		if (!$output || (int) $output->kind !== ($onQuote ? JobOutput::KIND_QUOTE_LINE : JobOutput::KIND_ORDER_LINE) || $lineid <= 0) {
			return self::fail($langs->trans('ErrorJobPriceNoLine'));
		}
		$estimate = self::getEstimate($job);
		$unit = (float) ($estimate['outputs'][(int) $output->id]['unit_price'] ?? 0);
		if ($unit <= 0) {
			return self::fail($langs->trans('ErrorJobPriceNothing'));
		}
		$table = ($onQuote ? 'propaldet' : 'commandedet');
		$fk = ($onQuote ? 'fk_propal' : 'fk_commande');
		$sql = "SELECT description, label, qty, remise_percent, tva_tx, vat_src_code, localtax1_tx, localtax2_tx, info_bits, product_type, fk_parent_line, special_code,";
		$sql .= " fk_product_fournisseur_price, buy_price_ht, date_start, date_end, fk_unit FROM ".$db->prefix().$table." WHERE rowid = ".$lineid." AND ".$fk." = ".((int) $doc->id);
		$resql = $db->query($sql);
		$line = ($resql ? $db->fetch_object($resql) : null);
		if (!$line) {
			return self::fail($langs->trans('ErrorJobPriceNoLine'));
		}
		$vat = (string) $line->tva_tx.((string) $line->vat_src_code !== '' ? ' ('.$line->vat_src_code.')' : '');
		if ($onQuote) {
			$result = $doc->updateline($lineid, $unit, (float) $line->qty, (float) $line->remise_percent, $vat, (float) $line->localtax1_tx, (float) $line->localtax2_tx, (string) $line->description, 'HT', (int) $line->info_bits, (int) $line->special_code, (int) $line->fk_parent_line, 0, (int) $line->fk_product_fournisseur_price, (float) $line->buy_price_ht, (string) $line->label, (int) $line->product_type, $db->jdate($line->date_start), $db->jdate($line->date_end), array(), ($line->fk_unit === null ? null : (int) $line->fk_unit));
		} else {
			$result = $doc->updateline($lineid, (string) $line->description, $unit, (float) $line->qty, (float) $line->remise_percent, $vat, (float) $line->localtax1_tx, (float) $line->localtax2_tx, 'HT', (int) $line->info_bits, $db->jdate($line->date_start), $db->jdate($line->date_end), (int) $line->product_type, (int) $line->fk_parent_line, 0, (int) $line->fk_product_fournisseur_price, (float) $line->buy_price_ht, (string) $line->label, (int) $line->special_code, array(), ($line->fk_unit === null ? null : (int) $line->fk_unit));
		}
		if ($result <= 0) {
			return self::fail($doc->error ?: $langs->trans('Error'));
		}
		return 1;
	}

	/**
	 * Machine time lines of a quote follow the job to the order made from it
	 *
	 * @param	DoliDB				$db			Database handler
	 * @param	int					$jobid		Job
	 * @param	array<int,int>		$map		Quote line => order line (DesignTraceJobQuote::matchLines())
	 * @return	void
	 */
	public static function moveMachineLines($db, $jobid, $map)
	{
		$sql = "SELECT l.rowid, l.fk_line, d.fk_product FROM ".$db->prefix()."designtrace_jobdocline as l";
		$sql .= " LEFT JOIN ".$db->prefix()."propaldet as d ON d.rowid = l.fk_line WHERE l.fk_job = ".((int) $jobid)." AND l.element = 'propal'";
		$resql = $db->query($sql);
		$rows = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rows[] = $obj;
		}
		$products = array();
		$resql = ($map ? $db->query("SELECT rowid, fk_product FROM ".$db->prefix()."commandedet WHERE rowid IN (".$db->sanitize(implode(',', array_map('intval', $map))).")") : false);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$products[(int) $obj->rowid] = (int) $obj->fk_product;
		}
		foreach ($rows as $row) {
			$line = (int) ($map[(int) $row->fk_line] ?? 0);
			// Only onto a line of the same service: never take over another order line
			if ($line > 0 && ($products[$line] ?? -1) !== (int) $row->fk_product) {
				$line = 0;
			}
			$db->query($line > 0
				? "UPDATE ".$db->prefix()."designtrace_jobdocline SET element = 'commande', fk_line = ".$line." WHERE rowid = ".((int) $row->rowid)
				: "DELETE FROM ".$db->prefix()."designtrace_jobdocline WHERE rowid = ".((int) $row->rowid));
		}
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
			$key = self::chargeKey((int) $charge->kind, (int) ($charge->kind == self::KIND_MATERIAL ? $charge->fk_product : $charge->fk_resource), ($charge->kind == self::KIND_MATERIAL ? 0 : (int) $charge->fk_product));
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
		// Sale prices for this customer (price levels, customer prices), as the estimate and machine time use
		$sale = array();
		foreach (array_keys($actual) as $pid) {
			$sale[$pid] = array('id' => (int) $pid, 'ref' => '', 'label' => '', 'price' => 0.0);
		}
		$sale = self::applyCustomerPrices($db, $sale, (int) $job->fk_soc);
		foreach ($actual as $pid => $qty) {
			$key = self::chargeKey(self::KIND_MATERIAL, $pid);
			$over = round($qty - ($planned[$pid] ?? 0.0) - ($decided[$key] ?? 0.0), 4);
			if ($over <= 0) {
				continue;
			}
			$product = new Product($db);
			$product->fetch($pid);
			$customerPrice = (float) ($sale[$pid]['price'] ?? 0.0);
			$price = ($customerPrice > 0 ? $customerPrice : ((float) $product->price > 0 ? (float) $product->price : (float) $product->pmp));
			$suggestions[$key] = array('key' => $key, 'kind' => self::KIND_MATERIAL, 'fk_product' => $pid, 'fk_resource' => 0, 'qty' => $over,
				'planned' => ($planned[$pid] ?? 0.0), 'actual' => $qty, 'unit_price' => $price,
				'label' => $langs->trans('JobChargeMaterial', $job->ref, $product->ref.' '.$product->label));
		}

		// Machine time, per machine and service its time is charged with (a machine can carry two rates on one job)
		$machines = self::fetchMachineTime($job)['services'];
		$rates = self::getMachineRates($db, array_unique(array_column($machines, 'resource')));
		$services = self::applyCustomerPrices($db, self::getLabourServices($db, array_filter(array_column($machines, 'service'))), (int) $job->fk_soc);
		foreach ($machines as $row) {
			$rid = (int) $row['resource'];
			$sid = (int) $row['service'];
			$key = self::chargeKey(self::KIND_MACHINE, $rid, $sid);
			$over = $row['minutes'] - $row['planned'] - (int) ($decided[$key] ?? 0);
			if ($over <= 0) {
				continue;
			}
			// Charged with the service when there is one (its price per hour), else at the hourly rate
			$suggestions[$key] = array('key' => $key, 'kind' => self::KIND_MACHINE, 'fk_product' => (int) ($services[$sid]['id'] ?? 0), 'fk_resource' => $rid, 'qty' => (float) $over,
				'planned' => (float) $row['planned'], 'actual' => (float) $row['minutes'], 'unit_price' => (isset($services[$sid]) ? $services[$sid]['price'] : ($rates[$rid] ?? 0.0)),
				'label' => $langs->trans('JobChargeMachine', $job->ref, self::machineRef($db, $rid), $over));
		}
		return $suggestions;
	}

	/**
	 * Key of a suggestion
	 *
	 * @param	int		$kind	KIND_*
	 * @param	int		$id		Product or resource id
	 * @param	int		$sub	Machine: the service its time is charged with (0 = none)
	 * @return	string
	 */
	public static function chargeKey($kind, $id, $sub = 0)
	{
		return ($kind === self::KIND_MACHINE ? 'machine' : 'material').':'.((int) $id).((int) $sub > 0 && $kind === self::KIND_MACHINE ? ':'.((int) $sub) : '');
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
		$vat = get_default_tva($mysoc, $soc, (int) $suggestion['fk_product']);
		$lineid = $invoice->addline($desc, (float) $price, $lineqty, $vat, 0, 0, (int) $suggestion['fk_product'], 0, '', '', 0, 0, 0, 'HT', 0, $isMachine ? 1 : 0);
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
