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
 *	\file       designtrace/lib/designtrace_jobcost.lib.php
 *	\ingroup    designtrace
 *	\brief      Job card: cost and margin block, suggested invoice lines for overruns (bill extra)
 */

dol_include_once('/designtrace/class/jobcost.class.php');


/**
 * Approve or dismiss a suggested overrun. Returns true when the action was one of these (a message is set).
 *
 * @param	string	$action		Action
 * @param	Job		$job		Job
 * @param	User	$user		User
 * @return	bool
 */
function designtraceDoJobCostActions($action, $job, $user)
{
	global $langs;
	if ($action === 'applyprice') {
		if (DesignTraceJobCost::applySuggestedPrice($user, $job, GETPOSTINT('outputid')) > 0) {
			setEventMessages($langs->trans('JobPriceApplied'), null, 'mesgs');
		} else {
			setEventMessages(DesignTraceJobCost::$error, null, 'errors');
		}
		return true;
	}
	if ($action === 'syncmachinelines') {
		$result = DesignTraceJobCost::syncMachineLines($user, $job);
		if ($result > 0) {
			setEventMessages($langs->trans('JobMachineLinesDone', $result), null, 'mesgs');
		} else {
			setEventMessages(DesignTraceJobCost::$error, null, 'errors');
		}
		return true;
	}
	if ($action === 'approvecharge') {
		$key = GETPOST('chargekey', 'alphanohtml');
		$qty = (float) price2num(GETPOST('charge_qty', 'alpha'));
		$price = (float) price2num(GETPOST('charge_price', 'alpha'));
		$invoiceid = DesignTraceJobCost::approveCharge($user, $job, $key, $qty, $price, GETPOST('charge_note', 'alphanohtml'));
		if ($invoiceid > 0) {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$invoice = new Facture($job->db);
			$invoice->fetch($invoiceid);
			setEventMessages($langs->trans('JobChargeApproved', $invoice->ref), null, 'mesgs');
		} else {
			setEventMessages(DesignTraceJobCost::$error, null, 'errors');
		}
		return true;
	}
	if ($action === 'dismisscharge') {
		if (DesignTraceJobCost::dismissCharge($user, $job, GETPOST('chargekey', 'alphanohtml'), GETPOST('charge_note', 'alphanohtml')) > 0) {
			setEventMessages($langs->trans('JobChargeDismissed'), null, 'mesgs');
		} else {
			setEventMessages(DesignTraceJobCost::$error, null, 'errors');
		}
		return true;
	}
	return false;
}

/**
 * Cost of the job against what the customer pays, per output cost per unit, CAD time alongside, and the overruns
 * suggested as invoice lines
 *
 * @param	Job		$job	Job
 * @param	User	$user	User
 * @return	void
 */
function designtracePrintJobCost($job, $user)
{
	global $langs, $conf;
	$db = $job->db;
	$langs->loadLangs(array('bills', 'margins', 'designtrace@designtrace'));
	$money = function ($amount) use ($langs, $conf) {
		return price((float) $amount, 0, $langs, 1, -1, -1, $conf->currency);
	};

	$cost = DesignTraceJobCost::getCost($job);
	$revenue = DesignTraceJobCost::getRevenue($job);
	$billable = DesignTraceJobCost::isBillable($job);

	print load_fiche_titre($langs->trans('JobCost'), '', 'fa-coins');
	if (DesignTraceJobCost::isRateFieldMissing($db)) {
		print '<div class="warning">'.$langs->trans('JobRateFieldMissing').'</div>';
	}
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('JobCost').'</td><td class="right">'.$langs->trans('Amount').'</td></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans('JobCostUsed').'</td><td class="right">'.$money($cost['material_used']).'</td></tr>';
	print '<tr class="oddeven"><td>'.$langs->trans('JobCostWaste').'</td><td class="right">'.$money($cost['material_waste']).'</td></tr>';
	foreach ($cost['machines'] as $rid => $row) {
		print '<tr class="oddeven"><td>'.$langs->trans('JobCostMachine', dol_escape_htmltag(DesignTraceJobCost::machineRef($db, (int) $rid)), (int) $row['minutes']);
		print ' <span class="opacitymedium">'.($row['rate'] > 0 ? $langs->trans('JobCostRate', $money($row['rate'])) : $langs->trans('JobCostNoRate')).'</span></td>';
		print '<td class="right">'.$money($row['cost']).'</td></tr>';
	}
	$unassigned = $cost['machine_minutes'] - array_sum(array_column($cost['machines'], 'minutes'));
	if ($unassigned > 0) {
		print '<tr class="oddeven"><td>'.$langs->trans('JobCostNoMachine', (int) $unassigned).'</td><td class="right">'.$money(0).'</td></tr>';
	}
	if ($cost['labour_minutes'] > 0) {
		print '<tr class="oddeven"><td>'.$langs->trans('JobCostLabour', (int) $cost['labour_minutes']).'</td><td class="right">'.$money($cost['labour']).'</td></tr>';
	}
	print '<tr class="liste_total"><td>'.$langs->trans('JobCostTotal').'</td><td class="right">'.$money($cost['total']).'</td></tr>';
	if (!$billable) {
		print '<tr class="oddeven"><td colspan="2"><span class="opacitymedium">'.$langs->trans((int) $job->job_type === Job::TYPE_REWORK ? 'JobCostWarranty' : 'JobCostNotBilled').'</span></td></tr>';
	} elseif ($revenue === null) {
		print '<tr class="oddeven"><td colspan="2"><span class="opacitymedium">'.$langs->trans('JobCostNoRevenue').'</span></td></tr>';
	} else {
		$margin = $revenue - $cost['total'];
		print '<tr class="oddeven"><td>'.$langs->trans('JobRevenue').'</td><td class="right">'.$money($revenue).'</td></tr>';
		print '<tr class="liste_total"><td>'.$langs->trans('Margin').'</td><td class="right'.($margin < 0 ? ' error' : '').'">'.$money($margin);
		print ($revenue > 0 ? ' <span class="opacitymedium">('.price(round($margin / $revenue * 100, 1)).' %)</span>' : '').'</td></tr>';
	}
	foreach (DesignTraceJobCost::getCadTime($job) as $ref => $seconds) {
		print '<tr class="oddeven"><td colspan="2"><span class="opacitymedium">'.$langs->trans('JobCadTime', dol_escape_htmltag($ref), convertSecondToTime($seconds, 'allhourmin')).'</span></td></tr>';
	}
	print '</table></div>';

	// Machine and labour time charged with their services (planned minutes) against what it actually cost
	$charges = DesignTraceJobCost::getTimeCharges($job);
	if ($charges && $billable) {
		print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>'.$langs->trans('JobMachineTime').'</td><td>'.$langs->trans('Service').'</td><td class="right">'.$langs->trans('JobChargedHours').'</td>';
		print '<td class="right">'.$langs->trans('JobCharged').'</td><td class="right">'.$langs->trans('JobActualCost').'</td><td class="right">'.$langs->trans('Margin').'</td></tr>';
		$shownMachines = array();
		foreach ($charges as $charge) {
			$isLabour = ($charge['kind'] === 'labour');
			$rid = (int) $charge['resource'];
			// A machine's actual cost is shown once, on its first service row
			$row = ($isLabour ? ($cost['labour_services'][(int) $charge['service']['id']] ?? array()) : (isset($shownMachines[$rid]) ? array() : ($cost['machines'][$rid] ?? array())));
			$shownMachines[$rid] = true;
			$actual = (float) ($row['cost'] ?? 0.0);
			$actualMinutes = (int) ($row['minutes'] ?? 0);
			print '<tr class="oddeven"><td>'.($isLabour ? $langs->trans('JobLabour') : dol_escape_htmltag(DesignTraceJobCost::machineRef($db, $rid))).'</td>';
			print '<td>'.dol_escape_htmltag($charge['service']['ref']).' <span class="opacitymedium">'.$langs->trans('JobCostRate', $money($charge['service']['price'])).'</span></td>';
			print '<td class="right">'.price2num($charge['hours']).' h</td><td class="right">'.$money($charge['amount']).'</td>';
			print '<td class="right">'.($row ? $money($actual).' <span class="opacitymedium">('.$actualMinutes.' min)</span>' : '').'</td>';
			print '<td class="right'.($charge['amount'] - $actual < 0 ? ' error' : '').'">'.$money($charge['amount'] - $actual).'</td></tr>';
		}
		print '</table></div>';
		if ((int) $job->job_type === Job::TYPE_ORDER && $user->hasRight('designtrace', 'job', 'write')) {
			$docref = designtraceJobMachineDocument($job);
			print '<div class="right paddingbottom">';
			if ($docref['draft']) {
				print '<form method="POST" action="'.dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id).'" class="inline-block">';
				print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="syncmachinelines">';
				print '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans('JobAddMachineLines', $docref['ref'])).'"></form>';
			} elseif ($docref['ref'] !== '') {
				print '<span class="opacitymedium">'.$langs->trans('ErrorJobMachineLinesNotDraft', dol_escape_htmltag($docref['ref'])).'</span>';
			}
			print '</div>';
		}
	}

	designtracePrintJobEstimate($job, $user);

	// Cost per good unit of each output
	$units = DesignTraceJobCost::getUnitCosts($job);
	if ($units) {
		print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>'.$langs->trans('JobOutputs').'</td><td class="right">'.$langs->trans('JobQtyGood').'</td><td class="right">'.$langs->trans('JobCost').'</td><td class="right">'.$langs->trans('JobCostPerUnit').'</td></tr>';
		foreach ($job->fetchOutputs() as $output) {
			if (!isset($units[(int) $output->id])) {
				continue;
			}
			print '<tr class="oddeven"><td>'.dol_escape_htmltag($job->getOutputLabel($output, $user)).'</td><td class="right">'.price2num($output->qty_good).'</td>';
			print '<td class="right">'.$money($cost['outputs'][(int) $output->id] ?? 0).'</td><td class="right">'.$money($units[(int) $output->id]).'</td></tr>';
		}
		print '</table></div>';
	}

	if (!$billable) {
		return;
	}

	// Bill extra: overruns suggested as invoice lines, approved by hand
	$suggestions = DesignTraceJobCost::getSuggestedCharges($job);
	$charges = DesignTraceJobCost::fetchCharges($job);
	if (!$suggestions && !$charges) {
		return;
	}
	$canBill = ($user->hasRight('designtrace', 'job', 'billinvoice') && $user->hasRight('facture', 'creer'));
	$canDismiss = $user->hasRight('designtrace', 'job', 'billinvoice');
	$self = dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id);
	$tok = newToken();
	print load_fiche_titre($langs->trans('JobBillExtra'), '', 'fa-file-invoice-dollar');
	print '<div class="opacitymedium small paddingbottom">'.$langs->trans('JobBillExtraHelp').'</div>';
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('Description').'</td><td class="right">'.$langs->trans('JobPlanned').'</td><td class="right">'.$langs->trans('JobActual').'</td>';
	print '<td class="right">'.$langs->trans('Qty').'</td><td class="right">'.$langs->trans('PriceUHT').'</td><td></td></tr>';
	foreach ($suggestions as $s) {
		$isMachine = ((int) $s['kind'] === DesignTraceJobCost::KIND_MACHINE);
		print '<tr class="oddeven"><td>'.dol_escape_htmltag($s['label']).'</td>';
		print '<td class="right">'.price2num($s['planned']).'</td><td class="right">'.price2num($s['actual']).'</td>';
		print '<td class="right nowraponall" colspan="3">';
		if ($canBill || $canDismiss) {
			print '<form method="POST" action="'.$self.'" class="inline-block"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="chargekey" value="'.dol_escape_htmltag($s['key']).'">';
			print '<input type="text" class="flat width50 right" name="charge_qty" value="'.price2num($s['qty']).'" title="'.dol_escape_htmltag($langs->trans($isMachine ? 'JobChargeQtyMinutes' : 'Qty')).'"'.($canBill ? '' : ' disabled').'>';
			print ' <input type="text" class="flat width75 right" name="charge_price" value="'.price2num($s['unit_price'], 'MU').'" title="'.dol_escape_htmltag($langs->trans($isMachine ? 'JobChargePricePerHour' : 'PriceUHT')).'"'.($canBill ? '' : ' disabled').'>';
			print ' <input type="text" class="flat minwidth100" name="charge_note" placeholder="'.dol_escape_htmltag($langs->trans('Note')).'">';
			if ($canBill) {
				print ' <button type="submit" class="button smallpaddingimp" name="action" value="approvecharge">'.$langs->trans('JobChargeApprove').'</button>';
			}
			print ' <button type="submit" class="button button-cancel smallpaddingimp" name="action" value="dismisscharge">'.$langs->trans('JobChargeDismiss').'</button>';
			print '</form>';
		} else {
			print price2num($s['qty']).' × '.$money($s['unit_price']);
		}
		print '</td></tr>';
	}
	if ($charges) {
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		foreach ($charges as $c) {
			$isMachine = ((int) $c->kind === DesignTraceJobCost::KIND_MACHINE);
			print '<tr class="oddeven opacitymedium"><td>'.dol_print_date($c->date_creation, 'day').' · ';
			print dol_escape_htmltag($isMachine ? DesignTraceJobCost::machineRef($db, (int) $c->fk_resource) : designtraceJobCostProductRef($db, (int) $c->fk_product));
			print ((string) $c->note !== '' ? ' · '.dol_escape_htmltag((string) $c->note) : '').'</td>';
			print '<td></td><td></td><td class="right">'.price2num($c->qty).($isMachine ? ' min' : '').'</td><td class="right">'.$money($c->unit_price).'</td><td class="right">';
			if ((int) $c->status === DesignTraceJobCost::CHARGE_APPROVED) {
				$invoice = new Facture($db);
				print ($invoice->fetch((int) $c->fk_facture) > 0 ? $invoice->getNomUrl(1) : $langs->trans('JobChargeApprovedShort'));
			} else {
				print $langs->trans('JobChargeDismissedShort');
			}
			print '</td></tr>';
		}
	}
	print '</table></div>';
}

/**
 * Ref of a product
 *
 * @param	DoliDB	$db		Database handler
 * @param	int		$id		Product id
 * @return	string
 */
function designtraceJobCostProductRef($db, $id)
{
	$resql = $db->query("SELECT ref FROM ".$db->prefix()."product WHERE rowid = ".((int) $id));
	$obj = ($resql ? $db->fetch_object($resql) : null);
	return ($obj ? (string) $obj->ref : '#'.((int) $id));
}

/**
 * Rows for a quote card: the actual cost per unit of each linked revision on its last finished job
 *
 * @param	DoliDB			$db			Database handler
 * @param	CommonObject	$object		Quote
 * @param	User			$user		User
 * @return	string						HTML rows ('' when none)
 */
function designtraceQuoteJobCostRows($db, $object, $user)
{
	global $langs, $conf;
	if (!$user->hasRight('designtrace', 'job', 'read') || empty($object->id)) {
		return '';
	}
	dol_include_once('/designtrace/class/doclinks.class.php');
	$langs->load('designtrace@designtrace');
	$out = '';
	foreach (DesignTraceDocLinks::fetchRevisionsOfDocument($db, $object) as $row) {
		if (Job::isRevisionHidden($db, $user, (int) $row->rev_id)) {
			continue;	// A confidential design the user cannot see
		}
		$last = DesignTraceJobCost::getLastUnitCost($db, (int) $row->rev_id);
		if (!$last) {
			continue;
		}
		$out .= '<li>'.dol_escape_htmltag((string) $row->rev_ref).': '.price($last['unit_cost'], 0, $langs, 1, -1, -1, $conf->currency);
		$out .= ' <span class="opacitymedium">'.$langs->trans('JobLastCostDetail', '<a href="'.dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $last['job_id']).'">'.dol_escape_htmltag($last['job_ref']).'</a>', price2num($last['qty_good'])).'</span></li>';
	}
	if ($out === '') {
		return '';
	}
	return '<tr><td>'.$langs->trans('JobLastCost').'</td><td><ul class="nomarginbottom nomargintop paddingleft">'.$out.'</ul></td></tr>';
}

/**
 * Row for a quote or order card: its production jobs with their status (a quote's drafts wait for the order)
 *
 * @param	DoliDB			$db			Database handler
 * @param	CommonObject	$object		Quote or order
 * @param	User			$user		User
 * @return	string						HTML row ('' when none)
 */
function designtraceDocumentJobRows($db, $object, $user)
{
	global $langs;
	if (!$user->hasRight('designtrace', 'job', 'read') || empty($object->id) || !in_array($object->element, array('propal', 'commande'), true)) {
		return '';
	}
	$field = ($object->element === 'propal' ? 'fk_propal' : 'fk_commande');
	$sql = "SELECT rowid FROM ".$db->prefix()."designtrace_job WHERE ".$field." = ".((int) $object->id);
	$sql .= " AND entity IN (".getEntity('job').") ORDER BY rowid ASC";
	$resql = $db->query($sql);
	$out = array();
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$job = new Job($db);
		if ($job->fetch((int) $obj->rowid) > 0) {
			$text = $job->getNomUrl(1).' '.$job->getLibStatut(5);
			if ($object->element === 'propal' && !empty($job->fk_commande)) {
				$text .= ' <span class="opacitymedium">'.$langs->trans('JobMovedToOrder').'</span>';
			}
			$out[] = $text;
		}
	}
	if (!$out) {
		return '';
	}
	$langs->load('designtrace@designtrace');
	return '<tr><td>'.$langs->trans('JobsProduction').'</td><td>'.implode('<br>', $out).'</td></tr>';
}

/**
 * Quote or order a job's machine time lines go to, and whether lines can still be added to it (draft)
 *
 * @param	Job		$job	Order job
 * @return	array{ref:string,draft:bool}
 */
function designtraceJobMachineDocument($job)
{
	$table = ((int) $job->fk_commande > 0 ? 'commande' : 'propal');
	$id = ((int) $job->fk_commande > 0 ? (int) $job->fk_commande : (int) $job->fk_propal);
	if ($id <= 0) {
		return array('ref' => '', 'draft' => false);
	}
	$resql = $job->db->query("SELECT ref, fk_statut FROM ".$job->db->prefix().$table." WHERE rowid = ".$id);
	$obj = ($resql ? $job->db->fetch_object($resql) : null);
	return array('ref' => ($obj ? (string) $obj->ref : ''), 'draft' => ($obj && (int) $obj->fk_statut === 0));
}

/**
 * Estimate block: cost and suggested price of each output from its route, with a button to put the unit price on the
 * quote or order line it makes (draft documents)
 *
 * @param	Job		$job	Job
 * @param	User	$user	User
 * @return	void
 */
function designtracePrintJobEstimate($job, $user)
{
	global $langs, $conf;
	if (!DesignTraceJobCost::isBillable($job)) {
		return;
	}
	$estimate = DesignTraceJobCost::getEstimate($job);
	if ($estimate['total']['cost'] <= 0 && $estimate['total']['price'] <= 0) {
		return;
	}
	$money = function ($amount) use ($langs, $conf) {
		return price((float) $amount, 0, $langs, 1, -1, -1, $conf->currency);
	};
	$docref = designtraceJobMachineDocument($job);
	$canApply = ($docref['draft'] && $user->hasRight('designtrace', 'job', 'write'));
	$onQuote = ((int) $job->fk_commande <= 0);
	$lineKind = ($onQuote ? JobOutput::KIND_QUOTE_LINE : JobOutput::KIND_ORDER_LINE);

	print load_fiche_titre($langs->trans('JobEstimate'), '', 'fa-calculator');
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('JobOutputs').'</td><td class="right">'.$langs->trans('Qty').'</td>';
	print '<td class="right">'.$langs->trans('JobEstimateMaterial').'</td><td class="right">'.$langs->trans('JobMachineTime').'</td><td class="right">'.$langs->trans('JobLabour').'</td>';
	print '<td class="right">'.$langs->trans('JobEstimateAllowance').'</td><td class="right">'.$langs->trans('JobEstimateCost').'</td>';
	print '<td class="right">'.$langs->trans('JobSuggestedPrice').'</td><td class="right">'.$langs->trans('JobSuggestedUnitPrice').'</td><td></td></tr>';
	foreach ($job->fetchOutputs() as $output) {
		$e = $estimate['outputs'][(int) $output->id] ?? null;
		if (!$e) {
			continue;
		}
		print '<tr class="oddeven"><td>'.dol_escape_htmltag($job->getOutputLabel($output, $user)).'</td><td class="right">'.price2num($e['qty']).'</td>';
		print '<td class="right">'.$money($e['material']).'</td><td class="right">'.$money($e['machine']).'</td><td class="right">'.$money($e['labour']).'</td>';
		print '<td class="right">'.$money($e['allowance']).'</td><td class="right">'.$money($e['cost']).'</td>';
		print '<td class="right"><strong>'.$money($e['price']).'</strong></td><td class="right">'.$money($e['unit_price']).'</td><td class="right">';
		if ($canApply && (int) $output->kind === $lineKind && $e['unit_price'] > 0) {
			print '<form method="POST" action="'.dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id).'" class="inline-block">';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="applyprice"><input type="hidden" name="outputid" value="'.((int) $output->id).'">';
			print '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans('JobApplyPrice', $docref['ref'])).'"></form>';
		}
		print '</td></tr>';
	}
	print '<tr class="liste_total"><td colspan="5">'.$langs->trans('Total').'</td><td class="right">'.$money($estimate['total']['allowance']).'</td>';
	print '<td class="right">'.$money($estimate['total']['cost']).'</td><td class="right">'.$money($estimate['total']['price']).'</td><td></td><td></td></tr>';
	print '</table></div>';
	$notes = array($langs->trans('JobEstimateHelp', price2num($estimate['markup'])));
	if ($estimate['separate']) {
		$notes[] = $langs->trans('JobEstimateSeparate');
	}
	print '<div class="opacitymedium paddingbottom">'.implode(' ', $notes).'</div>';
}
