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
			$job->fk_commande = (int) $order->id;
			$job->fk_soc = (int) $order->socid;
			if (empty($job->fk_project) && !empty($order->fk_project)) {
				$job->fk_project = (int) $order->fk_project;
			}
			if ($job->update($user, 1) < 0) {
				return -1;
			}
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
					return -1;
				}
			}
			dol_include_once('/designtrace/class/jobcost.class.php');
			DesignTraceJobCost::moveMachineLines($db, (int) $job->id, $map);
			$moved++;
			dol_syslog(__METHOD__.' job '.$job->ref.' moved from quote '.((int) $quoteid).' to order '.$order->ref, LOG_INFO);
		}
		return $moved;
	}

	/**
	 * Quote line → order line
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$quoteid	Quote
	 * @param	int		$orderid	Order
	 * @return	array<int,int>
	 */
	public static function matchLines($db, $quoteid, $orderid)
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
		if (count($quote) === count($order)) {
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
}
