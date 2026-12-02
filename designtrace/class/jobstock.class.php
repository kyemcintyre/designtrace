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
 *	\file       designtrace/class/jobstock.class.php
 *	\ingroup    designtrace
 *	\brief      Production jobs, phase 2: material taken off the shelf on each attempt, lots, reservations, stock in
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/designtrace/class/joblines.class.php');


/**
 * Stock side of production jobs. Every saved attempt posts what its step's planned materials used (or, for a failed run,
 * the plan × % complete as waste) as core stock movements from the job's warehouse, with the job as their origin, so
 * stock is current and its valuation right. Lot-tracked materials take their oldest lots first (FIFO) unless a lot or
 * serial is given. Reservations are not stored: what open jobs still need of their "reserve" materials is worked out
 * live, so cancelling or finishing a job releases it. With "stock in on completion", Done puts the good outputs in the
 * warehouse. Without the Stock module, consumption is only recorded.
 */
class DesignTraceJobStock
{
	/**
	 * Whether stock movements are made (Stock module on)
	 *
	 * @return	bool
	 */
	public static function isStockManaged()
	{
		return isModEnabled('stock');
	}

	/**
	 * What an attempt will take off the shelf, checked before anything is written
	 *
	 * @param	Job					$job		Job
	 * @param	JobMaterial[]		$materials	Planned materials of the step
	 * @param	int					$result		JobAttempt::RESULT_*
	 * @param	int					$pct		% complete of a failed run
	 * @param	array<int,array{qty?:mixed,batch?:string}>	$overrides	Per material id: actual quantity, lot or serial(s)
	 * @param	string				$error		Set when the plan cannot be posted
	 * @return	array<int,array{material:JobMaterial,product:Product,qty:float,kind:int,batch:string,warehouse:int,move:bool}>
	 */
	public static function planAttempt($job, $materials, $result, $pct, $overrides, &$error)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		$error = '';
		$postings = array();
		$failed = ((int) $result === JobAttempt::RESULT_FAILED);
		foreach ($materials as $material) {
			$ov = (isset($overrides[(int) $material->id]) && is_array($overrides[(int) $material->id]) ? $overrides[(int) $material->id] : array());
			if (isset($ov['qty']) && $ov['qty'] !== '' && $ov['qty'] !== null) {
				$qty = max(0, (float) price2num($ov['qty']));
			} else {
				$qty = (float) $material->qty_planned * ($failed ? max(0, min(100, (int) $pct)) / 100 : 1);
			}
			$qty = (float) price2num($qty, 'MS');
			if ($qty <= 0) {
				continue;
			}
			$product = new Product($job->db);
			if ($product->fetch((int) $material->fk_product) <= 0) {
				$error = $langs->trans('ErrorRecordNotFound');
				return array();
			}
			$batch = trim((string) ($ov['batch'] ?? ''));
			if (!empty($material->serial_required) && $batch === '') {
				$error = $langs->trans('ErrorJobSerialRequired', $product->ref);
				return array();
			}
			$move = (self::isStockManaged() && (int) $product->type === Product::TYPE_PRODUCT);
			if ($move && (int) $job->fk_warehouse <= 0) {
				$error = $langs->trans('ErrorJobNoWarehouse');
				return array();
			}
			$base = array('material' => $material, 'product' => $product, 'kind' => ($failed ? JobConsumption::KIND_WASTE : JobConsumption::KIND_USED), 'warehouse' => (int) $job->fk_warehouse, 'move' => $move);

			$lotted = ($move && isModEnabled('productbatch') && $product->hasbatch());
			if (!$lotted) {
				$postings[] = $base + array('qty' => $qty, 'batch' => $batch);
				continue;
			}
			$serial = ((int) $product->status_batch === 2);
			if ($batch !== '') {
				$given = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', $batch))));
				if ($serial) {
					if (count($given) != $qty) {
						$error = $langs->trans('ErrorJobSerialCount', $product->ref, price2num($qty), count($given));
						return array();
					}
					foreach ($given as $sn) {
						$postings[] = $base + array('qty' => 1.0, 'batch' => $sn);
					}
				} elseif (count($given) > 1) {
					$error = $langs->trans('ErrorJobOneLot', $product->ref);
					return array();
				} else {
					$postings[] = $base + array('qty' => $qty, 'batch' => $given[0]);
				}
				continue;
			}
			// Oldest lots first
			$left = $qty;
			foreach (self::fetchLots($job->db, (int) $product->id, (int) $job->fk_warehouse) as $lot) {
				if ($left <= 1e-9) {
					break;
				}
				$take = ($serial ? min(1.0, (float) $lot['qty']) : min($left, (float) $lot['qty']));
				if ($serial) {
					// Each serial is its own movement of 1
					$postings[] = $base + array('qty' => 1.0, 'batch' => $lot['batch']);
					$left -= 1;
					continue;
				}
				$postings[] = $base + array('qty' => (float) price2num($take, 'MS'), 'batch' => $lot['batch']);
				$left -= $take;
			}
			if ($left > 1e-6) {
				$error = $langs->trans('ErrorJobNotEnoughInLots', $product->ref, price2num($left));
				return array();
			}
		}
		return $postings;
	}

	/**
	 * Lots of a product in a warehouse with stock, oldest first
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	int		$productid		Product
	 * @param	int		$warehouseid	Warehouse
	 * @return	array<int,array{batch:string,qty:float}>
	 */
	public static function fetchLots($db, $productid, $warehouseid)
	{
		$p = $db->prefix();
		$sql = "SELECT pb.batch, pb.qty FROM ".$p."product_batch as pb";
		$sql .= " INNER JOIN ".$p."product_stock as ps ON ps.rowid = pb.fk_product_stock";
		$sql .= " LEFT JOIN ".$p."product_lot as pl ON pl.fk_product = ps.fk_product AND pl.batch = pb.batch";
		$sql .= " WHERE ps.fk_product = ".((int) $productid)." AND ps.fk_entrepot = ".((int) $warehouseid)." AND pb.qty > 0";
		$sql .= " ORDER BY pl.datec ASC, pl.rowid ASC, pb.rowid ASC";
		$lots = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$lots[] = array('batch' => (string) $obj->batch, 'qty' => (float) $obj->qty);
		}
		return $lots;
	}

	/**
	 * Post an attempt's plan: one stock movement and one consumption record per line
	 *
	 * @param	User		$user		User
	 * @param	Job			$job		Job
	 * @param	JobStep		$step		Step
	 * @param	JobAttempt	$attempt	Attempt just recorded
	 * @param	array<int,array<string,mixed>>	$postings	From planAttempt()
	 * @return	int						>0 if OK, <0 if KO (error set on the job)
	 */
	public static function postAttempt(User $user, $job, $step, $attempt, $postings)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		$output = new JobOutput($job->db);
		$output->fetch((int) $step->fk_output);
		foreach ($postings as $posting) {
			$label = $langs->transnoentities('JobStockLabel', $job->ref, $step->label, $attempt->num);
			if ($posting['kind'] === JobConsumption::KIND_WASTE) {
				$label .= ' · '.$langs->transnoentities('JobStockWaste').($attempt->failure_reason ? ': '.$langs->transnoentities('JobFailure'.ucfirst((string) $attempt->failure_reason)) : '');
			}
			$result = self::post($user, $job, $posting['product'], $posting['warehouse'], -1 * $posting['qty'], $posting['batch'], $posting['move'], $label, array(
				'fk_step' => $step->id, 'fk_attempt' => $attempt->id, 'fk_material' => $posting['material']->id, 'fk_output' => $output->id, 'kind' => $posting['kind'],
			));
			if ($result < 0) {
				return -1;
			}
		}
		return 1;
	}

	/**
	 * Done with "stock in on completion": put each output's good parts not yet stocked into the job's warehouse. An
	 * output's product is its own, or its revision's component's. Lot-tracked products get the job ref as lot.
	 *
	 * @param	User	$user	User
	 * @param	Job		$job	Job
	 * @return	int				>0 if OK, <0 if KO (error set on the job; skipped outputs in $job->warnings)
	 */
	public static function stockIn(User $user, $job)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		if (empty($job->stock_in) || !self::isStockManaged()) {
			return 1;
		}
		if ((int) $job->fk_warehouse <= 0) {
			$job->error = $langs->trans('ErrorJobNoWarehouse');
			return -1;
		}
		foreach ($job->fetchOutputs() as $output) {
			$qty = (float) price2num((float) $output->qty_good - (float) $output->qty_stocked, 'MS');
			if ($qty <= 0) {
				continue;
			}
			$productid = (int) $output->fk_product;
			if ($productid <= 0 && !empty($output->fk_revision)) {
				$sql = "SELECT c.fk_product FROM ".$job->db->prefix()."designtrace_componentrevision as r INNER JOIN ".$job->db->prefix()."designtrace_component as c ON c.rowid = r.fk_component WHERE r.rowid = ".((int) $output->fk_revision);
				$resql = $job->db->query($sql);
				$obj = ($resql ? $job->db->fetch_object($resql) : null);
				$productid = ($obj ? (int) $obj->fk_product : 0);
			}
			$product = new Product($job->db);
			if ($productid <= 0 || $product->fetch($productid) <= 0 || (int) $product->type !== Product::TYPE_PRODUCT) {
				$job->warnings[] = $langs->trans('JobOutputNotStocked', $job->getOutputLabel($output));
				continue;
			}
			$batch = '';
			if (isModEnabled('productbatch') && $product->hasbatch()) {
				if ((int) $product->status_batch === 2) {
					$job->warnings[] = $langs->trans('JobOutputSerialNotStocked', $job->getOutputLabel($output));
					continue;
				}
				$batch = (string) $job->ref;
			}
			$label = $langs->transnoentities('JobStockInLabel', $job->ref, $job->getOutputLabel($output, false));	// Stored: the real name
			if (self::post($user, $job, $product, (int) $job->fk_warehouse, $qty, $batch, true, $label, array('fk_output' => $output->id, 'kind' => JobConsumption::KIND_PRODUCED)) < 0) {
				return -1;
			}
			$sql = "UPDATE ".$job->db->prefix()."designtrace_joboutput SET qty_stocked = qty_stocked + ".((float) $qty)." WHERE rowid = ".((int) $output->id);
			if (!$job->db->query($sql)) {
				$job->error = $job->db->lasterror();
				return -1;
			}
		}
		return 1;
	}

	/**
	 * One stock movement (when $move) and its consumption record
	 *
	 * @param	User		$user		User
	 * @param	Job			$job		Job
	 * @param	Product		$product	Product
	 * @param	int			$warehouse	Warehouse
	 * @param	float		$qty		Signed quantity: < 0 takes off the shelf, > 0 puts on it
	 * @param	string		$batch		Lot or serial
	 * @param	bool		$move		Make the stock movement
	 * @param	string		$label		Movement label
	 * @param	array<string,int>	$links	fk_step, fk_attempt, fk_material, fk_output, kind
	 * @return	int						>0 if OK, <0 if KO
	 */
	private static function post(User $user, $job, $product, $warehouse, $qty, $batch, $move, $label, $links)
	{
		require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';

		$movementid = null;
		if ($move) {
			$movement = new MouvementStock($job->db);
			$movement->setOrigin('job@designtrace', (int) $job->id);
			$lotted = (isModEnabled('productbatch') && $product->hasbatch());
			if ($qty < 0) {
				$result = $movement->livraison($user, (int) $product->id, (int) $warehouse, abs($qty), (float) $product->pmp, $label, '', '', '', ($lotted ? $batch : ''), 0, (string) $job->ref);
			} else {
				$result = $movement->reception($user, (int) $product->id, (int) $warehouse, $qty, (float) $product->pmp, $label, '', '', ($lotted ? $batch : ''), '', 0, (string) $job->ref);
			}
			if ($result <= 0) {
				$job->error = ($movement->error ?: implode(', ', (array) $movement->errors)) ?: 'Stock movement failed';
				$job->errors[] = $job->error;
				return -1;
			}
			$movementid = (int) $result;
		}
		$line = new JobConsumption($job->db);
		$line->fk_job = $job->id;
		$line->fk_step = $links['fk_step'] ?? null;
		$line->fk_attempt = $links['fk_attempt'] ?? null;
		$line->fk_material = $links['fk_material'] ?? null;
		$line->fk_output = $links['fk_output'] ?? null;
		$line->fk_product = (int) $product->id;
		$line->fk_warehouse = ($warehouse > 0 ? $warehouse : null);
		$line->batch = ($batch !== '' ? dol_trunc($batch, 128, 'right', 'UTF-8', 1) : null);
		$line->qty = abs($qty);
		$line->kind = (int) $links['kind'];
		$line->unit_cost = (float) $product->pmp;
		$line->fk_stock_mouvement = $movementid;
		if ($line->create($user) <= 0) {
			$job->error = $line->error ?: $job->db->lasterror();
			$job->errors[] = $job->error;
			return -1;
		}
		return 1;
	}

	/**
	 * What open jobs (Ready or In progress) still need of a product they reserve: planned quantity per run × parts
	 * still to make on the output
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	int		$productid		Product
	 * @param	int		$excludeJobId	Leave this job out (0 = none)
	 * @return	float
	 */
	public static function getReservedQty($db, $productid, $excludeJobId = 0)
	{
		$p = $db->prefix();
		$sql = "SELECT SUM(m.qty_planned * (CASE WHEN o.qty > o.qty_good THEN o.qty - o.qty_good ELSE 0 END)) as qty";
		$sql .= " FROM ".$p."designtrace_jobmaterial as m";
		$sql .= " INNER JOIN ".$p."designtrace_jobstep as s ON s.rowid = m.fk_step";
		$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job";
		$sql .= " WHERE m.reserve = 1 AND m.fk_product = ".((int) $productid)." AND s.status IN (0, 1)";
		$sql .= " AND j.status IN (1, 2) AND j.entity IN (".getEntity('job').")";
		if ($excludeJobId > 0) {
			$sql .= " AND j.rowid <> ".((int) $excludeJobId);
		}
		$resql = $db->query($sql);
		$obj = ($resql ? $db->fetch_object($resql) : null);
		return ($obj ? (float) $obj->qty : 0.0);
	}

	/**
	 * Consumption records of a job (all, or of one attempt), oldest first
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$jobid		Job
	 * @param	int		$attemptid	Only this attempt (0 = all)
	 * @return	JobConsumption[]
	 */
	public static function fetchConsumption($db, $jobid, $attemptid = 0)
	{
		$lines = (new JobConsumption($db))->fetchAllFor('fk_job', (int) $jobid, 'rowid ASC');
		if ($attemptid > 0) {
			$lines = array_values(array_filter($lines, function ($l) use ($attemptid) {
				return (int) $l->fk_attempt === (int) $attemptid;
			}));
		}
		return $lines;
	}

	/**
	 * Planned vs actual per product: planned = qty per run × runs (attempts) of each material's step; used, waste and
	 * their cost at the average cost when posted
	 *
	 * @param	Job		$job	Job
	 * @return	array<int,array{planned:float,used:float,waste:float,cost_used:float,cost_waste:float}>	Per product id
	 */
	public static function getSummary($job)
	{
		$p = $job->db->prefix();
		$summary = array();
		// Planned: qty per run × the runs made, and at least one run for a step still to be done (skipped: only its runs)
		$runs = "(SELECT COUNT(a.rowid) FROM ".$p."designtrace_jobattempt as a WHERE a.fk_step = s.rowid)";
		$sql = "SELECT m.fk_product, SUM(m.qty_planned * (CASE WHEN s.status = ".JobStep::STATUS_SKIPPED." THEN ".$runs." ELSE GREATEST(1, ".$runs.") END)) as planned";
		$sql .= " FROM ".$p."designtrace_jobmaterial as m INNER JOIN ".$p."designtrace_jobstep as s ON s.rowid = m.fk_step";
		$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output WHERE o.fk_job = ".((int) $job->id)." GROUP BY m.fk_product";
		$resql = $job->db->query($sql);
		while ($resql && ($obj = $job->db->fetch_object($resql))) {
			$summary[(int) $obj->fk_product] = array('planned' => (float) $obj->planned, 'used' => 0.0, 'waste' => 0.0, 'cost_used' => 0.0, 'cost_waste' => 0.0);
		}
		foreach (self::fetchConsumption($job->db, (int) $job->id) as $line) {
			if ((int) $line->kind === JobConsumption::KIND_PRODUCED) {
				continue;
			}
			$pid = (int) $line->fk_product;
			if (!isset($summary[$pid])) {
				$summary[$pid] = array('planned' => 0.0, 'used' => 0.0, 'waste' => 0.0, 'cost_used' => 0.0, 'cost_waste' => 0.0);
			}
			$key = ((int) $line->kind === JobConsumption::KIND_WASTE ? 'waste' : 'used');
			$summary[$pid][$key] += (float) $line->qty;
			$summary[$pid]['cost_'.$key] += (float) $line->qty * (float) $line->unit_cost;
		}
		return $summary;
	}
}
