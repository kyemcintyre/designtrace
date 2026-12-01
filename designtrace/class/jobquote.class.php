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
 * \file        designtrace/class/jobquote.class.php
 * \ingroup     designtrace
 * \brief       Production jobs started from a quote: drafts until the quote becomes an order, then moved to it
 */

dol_include_once('/designtrace/class/job.class.php');


/**
 * A job can be prepared on a quote (outputs from its lines, route, materials) but stays a draft: it cannot be set Ready
 * until it belongs to an order. When an order is made from the quote, its draft jobs move to that order and each quote
 * line output becomes an output of the matching order line.
 */
class DesignTraceJobQuote
{
	/** @var string[] What could not be carried over */
	public static $warnings = array();

	/**
	 * Jobs of a quote (not cancelled)
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$quoteid	Quote
	 * @param	bool	$waiting	Only drafts not yet moved to an order
	 * @return	int[]				Job ids, oldest first
	 */
	public static function fetchJobIds($db, $quoteid, $waiting = false)
	{
		$sql = "SELECT rowid FROM ".$db->prefix()."designtrace_job WHERE fk_propal = ".((int) $quoteid);
		$sql .= " AND entity IN (".getEntity('job').") AND status <> ".Job::STATUS_CANCELED;
		if ($waiting) {
			$sql .= " AND status = ".Job::STATUS_DRAFT." AND (fk_commande IS NULL OR fk_commande = 0)";
		}
		$sql .= " ORDER BY rowid ASC";
		$ids = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}
		return $ids;
	}

	/**
	 * Move the quote's waiting jobs to an order made from it. Quote lines are matched to order lines in line order when
	 * both have the same number of lines (as when Dolibarr copies a quote), else by product and quantity; an output
	 * whose line has no match keeps its product or label, as a product output.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	User	$user		User
	 * @param	int		$quoteid	Quote
	 * @param	int		$orderid	Order made from it
	 * @return	int					Jobs moved, <0 if KO
	 */
	public static function moveToOrder($db, User $user, $quoteid, $orderid)
	{
		self::$warnings = array();
		$ids = self::fetchJobIds($db, $quoteid, true);
		if (!$ids) {
			return 0;
		}
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		$order = new Commande($db);
		if ($order->fetch((int) $orderid) <= 0) {
			return -1;
		}
		$map = self::matchLines($db, (int) $quoteid, (int) $orderid);
		$moved = 0;
		foreach ($ids as $id) {
			$job = new Job($db);
			if ($job->fetch($id) <= 0) {
				continue;
			}
			if ((int) $job->fk_soc > 0 && (int) $job->fk_soc !== (int) $order->socid) {
				self::$warnings[] = $job->ref.': '.$order->ref;
				continue;
			}
			if (self::moveJob($db, $user, $job, $order, $map) < 0) {
				return -1;
			}
			$moved++;
		}
		return $moved;
	}

	/**
	 * Quote line → order line
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$quoteid	Quote
	 * @param	int		$orderid	Order
	 * @param	bool	$byPosition	Match line by line when both have as many lines (an order copied from the quote)
	 * @return	array<int,int>
	 */
	public static function matchLines($db, $quoteid, $orderid, $byPosition = true)
	{
		$fetch = function ($table, $fk, $id) use ($db) {
			$rows = array();
			$resql = $db->query("SELECT rowid, fk_product, qty FROM ".$db->prefix().$table." WHERE ".$fk." = ".((int) $id)." ORDER BY rang ASC, rowid ASC");
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$rows[] = array('id' => (int) $obj->rowid, 'product' => (int) $obj->fk_product, 'qty' => (float) $obj->qty);
			}
			return $rows;
		};
		$quote = $fetch('propaldet', 'fk_propal', $quoteid);
		$order = $fetch('commandedet', 'fk_commande', $orderid);
		$map = array();
		if ($byPosition && count($quote) === count($order)) {
			foreach ($quote as $i => $line) {
				$map[$line['id']] = $order[$i]['id'];
			}
			return $map;
		}
		foreach ($quote as $line) {
			foreach ($order as $j => $candidate) {
				if ($candidate['product'] === $line['product'] && abs($candidate['qty'] - $line['qty']) < 1e-9) {
					$map[$line['id']] = $candidate['id'];
					unset($order[$j]);
					break;
				}
			}
		}
		return $map;
	}

	/**
	 * Attach an order to a job waiting on its quote, when the order was not made from the quote (made by hand, cloned):
	 * same customer, not cancelled or closed; lines matched as when the order is made from the quote.
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	User	$user		User (job write)
	 * @param	Job		$job		Draft job waiting on its quote
	 * @param	int		$orderid	Order
	 * @return	int					1 if OK, <0 if KO ($job->error)
	 */
	public static function attachOrder($db, User $user, Job $job, $orderid)
	{
		global $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		self::$warnings = array();
		if (!$user->hasRight('designtrace', 'job', 'write')) {
			$job->error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		if ((int) $job->status !== Job::STATUS_DRAFT || (int) $job->job_type !== Job::TYPE_ORDER || (int) $job->fk_commande > 0 || (int) $job->fk_propal <= 0) {
			$job->error = $langs->trans('ErrorJobNotWaitingForOrder');
			return -1;
		}
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		$order = new Commande($db);
		if ($order->fetch((int) $orderid) <= 0) {
			$job->error = $langs->trans('ErrorRecordNotFound');
			return -1;
		}
		if ((int) $order->socid !== (int) $job->fk_soc) {
			$job->error = $langs->trans('ErrorJobOtherCustomer', $order->ref);
			return -1;
		}
		if (!in_array((int) $order->status, array(Commande::STATUS_DRAFT, Commande::STATUS_VALIDATED, Commande::STATUS_SHIPMENTONPROCESS), true)) {
			$job->error = $langs->trans('ErrorJobOrderNotOpen', $order->ref);
			return -1;
		}
		// Not a copy of the quote: same line count says nothing, match by product and quantity only
		$result = self::moveJob($db, $user, $job, $order, self::matchLines($db, (int) $job->fk_propal, (int) $order->id, false));
		if ($result > 0) {
			$job->fetch($job->id);
			$job->warnings = self::$warnings;
		}
		return $result;
	}

	/**
	 * Customer's orders a waiting job can be attached to (draft, validated, in progress)
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	Job		$job	Job
	 * @return	array<int,string>	Order id => ref
	 */
	public static function fetchAttachableOrders($db, Job $job)
	{
		$orders = array();
		if ((int) $job->fk_soc <= 0) {
			return $orders;
		}
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		$sql = "SELECT rowid, ref, ref_client FROM ".$db->prefix()."commande WHERE fk_soc = ".((int) $job->fk_soc);
		$sql .= " AND entity IN (".getEntity('commande').") AND fk_statut IN (".Commande::STATUS_DRAFT.", ".Commande::STATUS_VALIDATED.", ".Commande::STATUS_SHIPMENTONPROCESS.")";
		$sql .= " ORDER BY rowid DESC";
		$resql = $db->query($sql.$db->plimit(100));
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$orders[(int) $obj->rowid] = $obj->ref.($obj->ref_client ? ' ('.$obj->ref_client.')' : '');
		}
		return $orders;
	}

	/**
	 * Move one job to the order: its quote-line outputs become order-line outputs (or product outputs when their line has
	 * no match), then the job takes the order. Each change is undone by hand on failure (a rollback nested in the order's
	 * transaction does nothing), so a job is never left half moved.
	 *
	 * @param	DoliDB				$db		Database handler
	 * @param	User				$user	User
	 * @param	Job					$job	Job waiting on its quote
	 * @param	Commande			$order	Order
	 * @param	array<int,int>		$map	Quote line => order line
	 * @return	int							1 if OK, <0 if KO
	 */
	private static function moveJob($db, User $user, Job $job, $order, $map)
	{
		$undo = array();
		$restore = function () use ($db, &$undo) {
			foreach (array_reverse($undo) as $sql) {
				$db->query($sql);
			}
		};
		foreach ($job->fetchOutputs() as $output) {
			if ((int) $output->kind !== JobOutput::KIND_QUOTE_LINE) {
				continue;
			}
			$lineid = (int) ($map[(int) $output->fk_propaldet] ?? 0);
			$sql = "UPDATE ".$db->prefix()."designtrace_joboutput SET fk_propaldet = NULL,";
			if ($lineid > 0) {
				$sql .= " kind = ".JobOutput::KIND_ORDER_LINE.", fk_commandedet = ".$lineid;
			} else {
				$label = $job->getOutputLabel($output, false);
				$sql .= " kind = ".JobOutput::KIND_PRODUCT.", label = '".$db->escape($label)."'";
				self::$warnings[] = $job->ref.': '.$label;
			}
			$sql .= " WHERE rowid = ".((int) $output->id);
			if (!$db->query($sql)) {
				$job->error = $db->lasterror();
				$restore();
				return -1;
			}
			$undo[] = "UPDATE ".$db->prefix()."designtrace_joboutput SET kind = ".JobOutput::KIND_QUOTE_LINE.", fk_propaldet = ".((int) $output->fk_propaldet).", fk_commandedet = NULL, label = ".($output->label === null ? "NULL" : "'".$db->escape((string) $output->label)."'")." WHERE rowid = ".((int) $output->id);
		}
		$job->fk_commande = (int) $order->id;
		$job->fk_soc = (int) $order->socid;
		if (empty($job->fk_project) && !empty($order->fk_project)) {
			$job->fk_project = (int) $order->fk_project;
		}
		if ($job->update($user, 1) < 0) {
			$job->fk_commande = null;
			$restore();
			return -1;
		}
		dol_include_once('/designtrace/class/jobcost.class.php');
		DesignTraceJobCost::moveMachineLines($db, (int) $job->id, $map);
		dol_syslog(__METHOD__.' job '.$job->ref.' moved from quote '.((int) $job->fk_propal).' to order '.$order->ref, LOG_INFO);
		return 1;
	}
}
