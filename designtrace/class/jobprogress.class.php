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
 * \file        designtrace/class/jobprogress.class.php
 * \ingroup     designtrace
 * \brief       Production progress of a customer's order (steps only) and estimator statistics for staff
 */

require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
dol_include_once('/designtrace/class/job.class.php');


/**
 * What a customer sees of the jobs making their order: each item with its steps (Printing → Sanding → QC) done, current
 * or to come. Never costs, attempts, failures, scrap or machines.
 */
class DesignTraceJobProgress
{
	/** Job statuses a customer sees (drafts and cancelled jobs are not shown) */
	const VISIBLE_STATUSES = array(Job::STATUS_READY, Job::STATUS_INPROGRESS, Job::STATUS_DONE, Job::STATUS_CLOSED);

	/**
	 * Step type codes for the API
	 *
	 * @return	array<int,string>
	 */
	public static function getTypeCodes()
	{
		return array(JobStep::TYPE_PRINT => 'print', JobStep::TYPE_MACHINE => 'machine', JobStep::TYPE_POSTPROCESS => 'postprocess',
			JobStep::TYPE_PAINT => 'paint', JobStep::TYPE_ASSEMBLE => 'assemble', JobStep::TYPE_QC => 'qc');
	}

	/**
	 * Orders of a customer that have a job a customer sees
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$socid		Customer
	 * @param	int		$orderid	Only this order (0 = all)
	 * @return	array<int,string>	Order id => ref
	 */
	public static function fetchOrdersWithJobs($db, $socid, $orderid = 0)
	{
		$p = $db->prefix();
		$sql = "SELECT DISTINCT c.rowid, c.ref FROM ".$p."designtrace_job as j INNER JOIN ".$p."commande as c ON c.rowid = j.fk_commande";
		$sql .= " WHERE c.fk_soc = ".((int) $socid)." AND c.fk_statut NOT IN (".Commande::STATUS_DRAFT.", ".Commande::STATUS_CANCELED.")";
		$sql .= " AND c.entity IN (".getEntity('order').") AND j.entity IN (".getEntity('job').")";
		$sql .= " AND j.status IN (".implode(',', self::VISIBLE_STATUSES).")";
		if ($orderid > 0) {
			$sql .= " AND c.rowid = ".((int) $orderid);
		}
		$orders = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$orders[(int) $obj->rowid] = (string) $obj->ref;
		}
		return $orders;
	}

	/**
	 * Progress of an order's jobs
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$orderid	Order
	 * @return	array<int,array{job_ref:string,status:string,items:array<int,array<string,mixed>>}>
	 *			items: label, qty, qty_done, complete, current (label of the current step, '' when complete),
	 *			steps (label, type, state done|current|upcoming)
	 */
	public static function fetchOrderProgress($db, $orderid)
	{
		$p = $db->prefix();
		$sql = "SELECT rowid FROM ".$p."designtrace_job WHERE fk_commande = ".((int) $orderid);
		$sql .= " AND entity IN (".getEntity('job').") AND status IN (".implode(',', self::VISIBLE_STATUSES).") ORDER BY rowid ASC";
		$resql = $db->query($sql);
		$ids = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		$codes = self::getTypeCodes();
		$statuses = array(Job::STATUS_READY => 'ready', Job::STATUS_INPROGRESS => 'in_progress', Job::STATUS_DONE => 'done', Job::STATUS_CLOSED => 'done');
		$jobs = array();
		foreach ($ids as $id) {
			$job = new Job($db);
			if ($job->fetch($id) <= 0) {
				continue;
			}
			$finished = in_array((int) $job->status, array(Job::STATUS_DONE, Job::STATUS_CLOSED), true);
			$items = array();
			foreach ($job->fetchOutputs() as $output) {
				$steps = array();
				$current = '';
				foreach ($job->fetchSteps($output) as $step) {
					if ((int) $step->status === JobStep::STATUS_SKIPPED) {
						continue;
					}
					$state = ($finished || (int) $step->status === JobStep::STATUS_DONE ? 'done' : 'upcoming');
					if ($state === 'upcoming' && $current === '') {
						$state = 'current';
						$current = (string) $step->label;
					}
					$steps[] = array('label' => (string) $step->label, 'type' => $codes[(int) $step->type] ?? '', 'state' => $state);
				}
				$items[] = array(
					'label' => self::customerLabel($db, $job, $output),
					'qty' => (float) $output->qty,
					'qty_done' => (float) min((float) $output->qty_good, (float) $output->qty),
					'complete' => ($finished || $output->isComplete()),
					'current' => $current,
					'steps' => $steps,
				);
			}
			$jobs[] = array('job_ref' => (string) $job->ref, 'status' => $statuses[(int) $job->status], 'items' => $items);
		}
		return $jobs;
	}

	/**
	 * What the customer calls an output: its order line's product or description, else the label or product
	 *
	 * @param	DoliDB		$db		Database handler
	 * @param	Job			$job	Job
	 * @param	JobOutput	$output	Output
	 * @return	string
	 */
	private static function customerLabel($db, $job, $output)
	{
		if ((int) $output->kind === JobOutput::KIND_ORDER_LINE && !empty($output->fk_commandedet)) {
			$sql = "SELECT d.description, d.label, p.label as plabel FROM ".$db->prefix()."commandedet as d";
			$sql .= " LEFT JOIN ".$db->prefix()."product as p ON p.rowid = d.fk_product WHERE d.rowid = ".((int) $output->fk_commandedet);
			$resql = $db->query($sql);
			$obj = ($resql ? $db->fetch_object($resql) : null);
			if ($obj) {
				foreach (array($obj->plabel, $obj->label, $obj->description) as $text) {
					$text = trim(dol_string_nohtmltag((string) $text));
					if ($text !== '') {
						return dol_trunc($text, 120);
					}
				}
			}
		}
		if (!empty($output->fk_revision) && (string) $output->label === '') {
			$sql = "SELECT c.label FROM ".$db->prefix()."designtrace_componentrevision as r INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component";
			$sql .= " WHERE r.rowid = ".((int) $output->fk_revision);
			$resql = $db->query($sql);
			$obj = ($resql ? $db->fetch_object($resql) : null);
			if ($obj && (string) $obj->label !== '') {
				return (string) $obj->label;
			}
		}
		return $job->getOutputLabel($output, false);	// The customer's own design
	}

	/*
	 * Estimator statistics (staff)
	 */

	/**
	 * Statistics for quoting, from the attempts recorded between two dates: per material the failure rate and how far
	 * actual use (used + waste) runs over the plan for the good runs; per machine the failure rate, the minutes over
	 * plan and the actual cost per good hour (all minutes × rate ÷ the planned hours of the good runs).
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$from	Start (timestamp)
	 * @param	int		$to		End (timestamp)
	 * @return	array{from:int,to:int,materials:array<int,array<string,mixed>>,machines:array<int,array<string,mixed>>,totals:array<string,mixed>}
	 */
	public static function fetchEstimatorStats($db, $from, $to)
	{
		dol_include_once('/designtrace/class/jobcost.class.php');
		$p = $db->prefix();
		$range = " AND a.date_creation >= '".$db->idate($from)."' AND a.date_creation <= '".$db->idate($to)."' AND j.entity IN (".getEntity('job').")";
		$joins = " INNER JOIN ".$p."designtrace_jobstep as s ON s.rowid = a.fk_step INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$joins .= " INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job";
		$failed = JobAttempt::RESULT_FAILED;

		// Materials: runs of steps that plan them
		$materials = array();
		$sql = "SELECT m.fk_product, pr.ref, pr.label, COUNT(a.rowid) as runs, SUM(CASE WHEN a.result = ".$failed." THEN 1 ELSE 0 END) as failed,";
		$sql .= " SUM(CASE WHEN a.result <> ".$failed." THEN m.qty_planned ELSE 0 END) as planned";
		$sql .= " FROM ".$p."designtrace_jobattempt as a".$joins;
		$sql .= " INNER JOIN ".$p."designtrace_jobmaterial as m ON m.fk_step = s.rowid LEFT JOIN ".$p."product as pr ON pr.rowid = m.fk_product";
		$sql .= " WHERE 1 = 1".$range." GROUP BY m.fk_product, pr.ref, pr.label";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$materials[(int) $obj->fk_product] = array('product_id' => (int) $obj->fk_product, 'ref' => (string) $obj->ref, 'label' => (string) $obj->label,
				'runs' => (int) $obj->runs, 'failed_runs' => (int) $obj->failed, 'planned_qty' => (float) $obj->planned, 'actual_qty' => 0.0);
		}
		$sql = "SELECT c.fk_product, SUM(c.qty) as qty FROM ".$p."designtrace_jobconsumption as c INNER JOIN ".$p."designtrace_jobattempt as a ON a.rowid = c.fk_attempt".$joins;
		$sql .= " WHERE c.kind IN (".JobConsumption::KIND_USED.", ".JobConsumption::KIND_WASTE.")".$range." GROUP BY c.fk_product";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			if (isset($materials[(int) $obj->fk_product])) {
				$materials[(int) $obj->fk_product]['actual_qty'] = (float) $obj->qty;
			}
		}
		foreach ($materials as $pid => $m) {
			$materials[$pid]['failure_rate'] = ($m['runs'] > 0 ? round($m['failed_runs'] / $m['runs'], 4) : null);
			$materials[$pid]['overrun_pct'] = ($m['planned_qty'] > 0 ? round(($m['actual_qty'] - $m['planned_qty']) / $m['planned_qty'] * 100, 2) : null);
		}

		// Machines
		$machines = array();
		$sql = "SELECT s.fk_resource, COUNT(a.rowid) as runs, SUM(CASE WHEN a.result = ".$failed." THEN 1 ELSE 0 END) as failed,";
		$sql .= " SUM(COALESCE(a.machine_minutes, s.planned_minutes, 0)) as minutes,";
		$sql .= " SUM(CASE WHEN a.result <> ".$failed." THEN COALESCE(s.planned_minutes, 0) ELSE 0 END) as planned";
		$sql .= " FROM ".$p."designtrace_jobattempt as a".$joins;
		$sql .= " WHERE s.fk_resource IS NOT NULL AND s.fk_resource > 0".$range." GROUP BY s.fk_resource";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$machines[(int) $obj->fk_resource] = array('resource_id' => (int) $obj->fk_resource, 'ref' => '', 'runs' => (int) $obj->runs, 'failed_runs' => (int) $obj->failed,
				'actual_minutes' => (int) $obj->minutes, 'planned_minutes' => (int) $obj->planned);
		}
		$rates = DesignTraceJobCost::getMachineRates($db, array_keys($machines));
		foreach ($machines as $rid => $m) {
			$rate = (float) ($rates[$rid] ?? 0.0);
			$cost = $m['actual_minutes'] / 60 * $rate;
			$machines[$rid]['ref'] = DesignTraceJobCost::machineRef($db, $rid);
			$machines[$rid]['hourly_rate'] = $rate;
			$machines[$rid]['cost'] = round($cost, 2);
			$machines[$rid]['failure_rate'] = ($m['runs'] > 0 ? round($m['failed_runs'] / $m['runs'], 4) : null);
			$machines[$rid]['overrun_pct'] = ($m['planned_minutes'] > 0 ? round(($m['actual_minutes'] - $m['planned_minutes']) / $m['planned_minutes'] * 100, 2) : null);
			$machines[$rid]['cost_per_good_hour'] = ($m['planned_minutes'] > 0 && $rate > 0 ? round($cost / ($m['planned_minutes'] / 60), 2) : null);
		}

		// All runs
		$sql = "SELECT COUNT(a.rowid) as runs, SUM(CASE WHEN a.result = ".$failed." THEN 1 ELSE 0 END) as failed, COUNT(DISTINCT j.rowid) as jobs";
		$sql .= " FROM ".$p."designtrace_jobattempt as a".$joins." WHERE 1 = 1".$range;
		$resql = $db->query($sql);
		$obj = ($resql ? $db->fetch_object($resql) : null);
		$runs = ($obj ? (int) $obj->runs : 0);
		$totals = array('jobs' => ($obj ? (int) $obj->jobs : 0), 'runs' => $runs, 'failed_runs' => ($obj ? (int) $obj->failed : 0));
		$totals['failure_rate'] = ($runs > 0 ? round($totals['failed_runs'] / $runs, 4) : null);
		return array('from' => (int) $from, 'to' => (int) $to, 'materials' => array_values($materials), 'machines' => array_values($machines), 'totals' => $totals);
	}
}
