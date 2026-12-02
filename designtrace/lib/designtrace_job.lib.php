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
 *	\file       designtrace/lib/designtrace_job.lib.php
 *	\ingroup    designtrace
 *	\brief      Production job card: tabs, actions, and the outputs / steps / materials / attempts block
 */

dol_include_once('/designtrace/class/job.class.php');
dol_include_once('/designtrace/class/jobroute.class.php');
dol_include_once('/designtrace/lib/designtrace_jobcost.lib.php');


/**
 * Tabs of a job
 *
 * @param	Job		$object		Job
 * @return	array<array{string,string,string}>
 */
function jobPrepareHead($object)
{
	global $langs;
	$langs->load('designtrace@designtrace');

	$head = array();
	$head[0] = array(dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $object->id), $langs->trans('Job'), 'card');
	return $head;
}

/**
 * Rights of the current user on jobs
 *
 * @param	User	$user	User
 * @return	array{read:bool,write:bool,delete:bool,attempt:bool,cancel:bool}
 */
function designtraceJobRights($user)
{
	return array(
		'read' => $user->hasRight('designtrace', 'job', 'read'),
		'write' => $user->hasRight('designtrace', 'job', 'write'),
		'delete' => $user->hasRight('designtrace', 'job', 'delete'),
		'attempt' => $user->hasRight('designtrace', 'job', 'attempt'),
		'cancel' => $user->hasRight('designtrace', 'job', 'cancel'),
	);
}

/**
 * Workflow and line actions of the job card. Each handled action redirects back to the card.
 *
 * @param	string	$action		Action
 * @param	Job		$job		Job (loaded)
 * @param	User	$user		User
 * @return	string				Action left for the generic handlers ('' when handled)
 */
function designtraceDoJobActions($action, $job, $user)
{
	global $langs;

	if (empty($job->id) || $action === '') {
		return $action;
	}
	$rights = designtraceJobRights($user);
	$self = dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id);
	$done = function ($result, $okmessage = '') use ($job, $self) {
		if ($result < 0) {
			setEventMessages($job->error, $job->errors, 'errors');
		} elseif ($okmessage !== '') {
			setEventMessages($okmessage, null, 'mesgs');
		}
		if ($result >= 0 && !empty($job->warnings)) {
			setEventMessages(null, $job->warnings, 'warnings');
		}
		header('Location: '.$self);
		exit;
	};
	$loadOutput = function () use ($job) {
		$output = new JobOutput($job->db);
		return ($output->fetch(GETPOSTINT('outputid')) > 0 && (int) $output->fk_job === (int) $job->id) ? $output : null;
	};
	$loadStep = function () use ($job) {
		$step = new JobStep($job->db);
		return ($step->fetch(GETPOSTINT('stepid')) > 0) ? $step : null;
	};
	$confirmed = (GETPOST('confirm', 'alpha') === 'yes');

	// A job waiting on its quote, whose order was not made from the quote
	if ($action === 'attachorder' && $rights['write']) {
		dol_include_once('/designtrace/class/jobquote.class.php');
		$result = DesignTraceJobQuote::attachOrder($job->db, $user, $job, GETPOSTINT('fk_order'));
		$done($result, $langs->trans('JobAttachedToOrder'));
	}

	// Workflow
	if ($action === 'confirm_jobready' && $confirmed && $rights['write']) {
		$done($job->setReady($user), $langs->trans('JobIsReady', $job->ref));
	}
	if ($action === 'jobstart' && ($rights['write'] || $rights['attempt'])) {
		$done($job->start($user));
	}
	if ($action === 'confirm_jobdone' && $confirmed && $rights['write']) {
		$done($job->setDone($user));
	}
	if ($action === 'jobreopen' && $rights['write']) {
		$done($job->reopen($user));
	}
	if ($action === 'confirm_jobclose' && $confirmed && $rights['write']) {
		$done($job->close($user));
	}
	if ($action === 'confirm_jobcancel' && $confirmed && $rights['cancel']) {
		$done($job->cancel($user));
	}

	// Outputs
	if ($action === 'addoutput' && $rights['write']) {
		$data = array(
			'kind' => GETPOSTINT('kind'),
			'fk_commandedet' => GETPOSTINT('fk_commandedet'),
			'fk_propaldet' => GETPOSTINT('fk_propaldet'),
			'fk_product' => GETPOSTINT('fk_product'),
			'label' => GETPOST('output_label', 'alphanohtml'),
			'qty' => GETPOST('qty', 'alpha'),
		);
		$revref = trim(GETPOST('revision_ref', 'alphanohtml'));
		if ($revref !== '') {
			$rev = new ComponentRevision($job->db);
			if ($rev->fetch(0, $revref) <= 0) {
				setEventMessages($langs->trans('ErrorJobRevisionRefNotFound', $revref), null, 'errors');
				header('Location: '.$self);
				exit;
			}
			$data['fk_revision'] = $rev->id;
		}
		$result = $job->addOutput($user, $data);
		if (is_object($result) && GETPOSTINT('expand')) {
			$job->warnings = array();
			$added = DesignTraceJobRoute::expandAssembly($user, $job, $result);
			$done($added, $added >= 0 ? $langs->trans('JobAssemblyExpanded', $added) : '');
		}
		$done(is_object($result) ? 1 : -1);
	}
	if ($action === 'expandassembly' && $rights['write'] && ($output = $loadOutput())) {
		$added = DesignTraceJobRoute::expandAssembly($user, $job, $output);
		$done($added, $added >= 0 ? $langs->trans('JobAssemblyExpanded', $added) : '');
	}
	if ($action === 'applytemplate' && $rights['write'] && ($output = $loadOutput())) {
		$done($job->canEdit() ? DesignTraceJobRoute::applyTemplate($user, $job, $output, GETPOSTINT('templateid')) : -1);
	}
	if ($action === 'savetemplate' && $rights['write'] && ($output = $loadOutput())) {
		$templateid = DesignTraceJobRoute::saveAsTemplate($user, $job, $output, GETPOST('template_label', 'alphanohtml'));
		$done($templateid, $templateid > 0 ? $langs->trans('JobTemplateSaved') : '');
	}
	if ($action === 'copyfromjob' && $rights['write']) {
		$source = new Job($job->db);
		if ($source->fetch(0, trim(GETPOST('source_ref', 'alphanohtml'))) <= 0) {
			setEventMessages($langs->trans('ErrorJobRefNotFound', GETPOST('source_ref', 'alphanohtml')), null, 'errors');
			header('Location: '.$self);
			exit;
		}
		$job->warnings = array();
		$copied = DesignTraceJobRoute::copyFrom($user, $job, $source);
		$done($copied, $copied >= 0 ? $langs->trans('JobRoutesCopied', $copied, $source->ref) : '');
	}
	if ($action === 'setoutputqty' && $rights['write'] && ($output = $loadOutput())) {
		$done($job->setOutputQty($user, $output, (float) price2num(GETPOST('qty', 'alpha'))));
	}
	if ($action === 'confirm_removeoutput' && $confirmed && $rights['write'] && ($output = $loadOutput())) {
		$done($job->removeOutput($user, $output));
	}
	if ($action === 'adddependency' && $rights['write'] && ($output = $loadOutput())) {
		$dep = new JobOutput($job->db);
		$done($dep->fetch(GETPOSTINT('dependson')) > 0 ? $job->addDependency($output, $dep) : -1);
	}
	if ($action === 'removedependency' && $rights['write'] && ($output = $loadOutput())) {
		$dep = new JobOutput($job->db);
		$done($dep->fetch(GETPOSTINT('dependson')) > 0 ? $job->removeDependency($output, $dep) : -1);
	}

	// Steps and materials
	if ($action === 'addstep' && $rights['write'] && ($output = $loadOutput())) {
		$minutes = GETPOST('planned_minutes', 'alpha');
		$result = $job->addStep($user, $output, GETPOST('step_label', 'alphanohtml'), GETPOSTINT('step_type'), GETPOSTINT('fk_resource'), ($minutes === '' ? null : (int) $minutes), GETPOST('labour_minutes', 'int'), GETPOSTINT('fk_labour_service'), GETPOSTINT('fk_machine_service'));
		$done(is_object($result) ? 1 : -1);
	}
	if ($action === 'updatestep' && $rights['write'] && ($step = $loadStep())) {
		$data = array('label' => GETPOST('step_label', 'alphanohtml'), 'planned_minutes' => GETPOST('planned_minutes', 'alpha'),
			'labour_minutes' => GETPOST('labour_minutes', 'alpha'), 'fk_labour_service' => GETPOSTINT('fk_labour_service'), 'fk_machine_service' => GETPOSTINT('fk_machine_service'));
		if (GETPOSTISSET('fk_resource')) {
			$data['fk_resource'] = GETPOSTINT('fk_resource');
		}
		$done($job->updateStep($user, $step, $data));
	}
	if ($action === 'confirm_removestep' && $confirmed && $rights['write'] && ($step = $loadStep())) {
		$done($job->removeStep($user, $step));
	}
	if ($action === 'setstepstatus' && ($rights['write'] || $rights['attempt']) && ($step = $loadStep())) {
		$done($job->setStepStatus($user, $step, GETPOSTINT('status')));
	}
	if ($action === 'addmaterial' && $rights['write'] && ($step = $loadStep())) {
		$result = $job->addMaterial($user, $step, GETPOSTINT('material_product_'.((int) $step->id)), (float) price2num(GETPOST('qty_planned', 'alpha')), GETPOSTINT('serial_required'), GETPOSTINT('reserve'), GETPOST('material_note', 'alphanohtml'));
		$done(is_object($result) ? 1 : -1);
	}
	if ($action === 'removematerial' && $rights['write']) {
		$material = new JobMaterial($job->db);
		$done($material->fetch(GETPOSTINT('materialid')) > 0 ? $job->removeMaterial($user, $material) : -1);
	}

	// Bill extra (approve or dismiss an overrun)
	if (in_array($action, array('approvecharge', 'dismisscharge', 'syncmachinelines', 'applyprice'), true) && designtraceDoJobCostActions($action, $job, $user)) {
		header('Location: '.$self);
		exit;
	}

	// Attempts
	if ($action === 'recordattempt' && $rights['attempt'] && ($step = $loadStep())) {
		$result = $job->recordAttempt($user, $step, GETPOSTINT('result'), array(
			'qty_good' => price2num(GETPOST('qty_good', 'alpha')),
			'qty_scrap' => price2num(GETPOST('qty_scrap', 'alpha')),
			'pct_complete' => GETPOSTINT('pct_complete'),
			'machine_minutes' => GETPOST('machine_minutes', 'alpha'),
			'labour_minutes' => GETPOST('labour_minutes', 'alpha'),
			'failure_reason' => GETPOST('failure_reason', 'aZ09'),
			'note' => GETPOST('attempt_note', 'restricthtml'),
			'materials' => designtraceJobMaterialOverrides(),
		));
		$done(is_object($result) ? 1 : -1, is_object($result) ? $langs->trans('JobAttemptRecorded', $result->num) : '');
	}

	return $action;
}

/**
 * Actual quantities and lots typed on the attempt form, per material id (empty fields keep the plan)
 *
 * @return	array<int,array{qty?:string,batch?:string}>
 */
function designtraceJobMaterialOverrides()
{
	$overrides = array();
	foreach (array('mat_qty' => 'qty', 'mat_batch' => 'batch') as $param => $key) {
		$values = GETPOST($param, 'array');
		foreach ((is_array($values) ? $values : array()) as $materialid => $value) {
			$value = trim((string) $value);
			if ($value !== '' && (int) $materialid > 0) {
				$overrides[(int) $materialid][$key] = ($key === 'qty' ? (string) price2num($value) : dol_string_nohtmltag($value));
			}
		}
	}
	return $overrides;
}

/**
 * Confirmation popups of the job card
 *
 * @param	string	$action		Action
 * @param	Job		$job		Job
 * @param	Form	$form		Form helper
 * @return	string				HTML
 */
function designtraceJobFormConfirm($action, $job, $form)
{
	global $langs;
	$self = dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id);
	$map = array(
		'jobready' => array('JobSetReady', 'ConfirmJobReady'),
		'jobdone' => array('JobSetDone', 'ConfirmJobDone'),
		'jobclose' => array('Close', 'ConfirmJobClose'),
		'jobcancel' => array('Cancel', 'ConfirmJobCancel'),
		'delete' => array('Delete', 'ConfirmDeleteObject'),
	);
	if (isset($map[$action])) {
		return $form->formconfirm($self, $langs->trans($map[$action][0]), $langs->trans($map[$action][1], $job->ref), 'confirm_'.$action, '', 0, 1);
	}
	if ($action === 'removeoutput') {
		return $form->formconfirm($self.'&outputid='.GETPOSTINT('outputid'), $langs->trans('Delete'), $langs->trans('ConfirmJobRemoveOutput'), 'confirm_removeoutput', '', 0, 1);
	}
	if ($action === 'removestep') {
		return $form->formconfirm($self.'&stepid='.GETPOSTINT('stepid'), $langs->trans('Delete'), $langs->trans('ConfirmJobRemoveStep'), 'confirm_removestep', '', 0, 1);
	}
	return '';
}

/**
 * Status buttons of the job card
 *
 * @param	Job		$job	Job
 * @param	User	$user	User
 * @return	string			HTML
 */
function designtraceJobButtons($job, $user)
{
	global $langs;
	$r = designtraceJobRights($user);
	$self = dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id);
	$tok = '&token='.newToken();
	$status = (int) $job->status;
	$out = '';
	if ($job->canEdit()) {
		$out .= dolGetButtonAction('', $langs->trans('Modify'), 'default', $self.'&action=edit'.$tok, '', $r['write']);
	}
	if ($status === Job::STATUS_DRAFT) {
		if ((int) $job->job_type === Job::TYPE_ORDER && empty($job->fk_commande)) {
			// Started from a quote: it can only start once the quote has become an order
			$out .= dolGetButtonAction($langs->trans('ErrorJobWaitsForOrder'), $langs->trans('JobSetReady'), 'default', '#', '', false);
		} else {
			$out .= dolGetButtonAction('', $langs->trans('JobSetReady'), 'default', $self.'&action=jobready'.$tok, '', $r['write']);
		}
	}
	if ($status === Job::STATUS_READY) {
		$out .= dolGetButtonAction('', $langs->trans('JobStart'), 'default', $self.'&action=jobstart'.$tok, '', $r['write'] || $r['attempt']);
	}
	if ($status === Job::STATUS_INPROGRESS) {
		$out .= dolGetButtonAction('', $langs->trans('JobSetDone'), 'default', $self.'&action=jobdone'.$tok, '', $r['write']);
	}
	if ($status === Job::STATUS_DONE) {
		$out .= dolGetButtonAction('', $langs->trans('ReOpen'), 'default', $self.'&action=jobreopen'.$tok, '', $r['write']);
		$out .= dolGetButtonAction('', $langs->trans('Close'), 'default', $self.'&action=jobclose'.$tok, '', $r['write']);
	}
	if ($job->canEdit()) {
		$out .= dolGetButtonAction('', $langs->trans('Cancel'), 'default', $self.'&action=jobcancel'.$tok, '', $r['cancel']);
	}
	if ($job->canRecord()) {
		$out .= dolGetButtonAction('', $langs->trans('Shopfloor'), 'default', dol_buildpath('/designtrace/shopfloor.php', 1).'?id='.((int) $job->id), '', $r['read']);
	}
	if ($status === Job::STATUS_DRAFT) {
		$out .= dolGetButtonAction('', $langs->trans('Delete'), 'delete', $self.'&action=delete'.$tok, '', $r['delete'] || $r['write']);
	}
	return $out;
}

/**
 * Outputs of the job with their routes, planned materials and attempts, and the forms to change them
 *
 * @param	Job		$job	Job
 * @param	Form	$form	Form helper
 * @param	User	$user	User
 * @return	void
 */
function designtracePrintJobOutputs($job, $form, $user)
{
	global $langs, $db, $conf;
	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

	$r = designtraceJobRights($user);
	$edit = ($r['write'] && $job->canEdit());
	$record = ($r['attempt'] && $job->canRecord());
	$self = dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id);
	$tok = newToken();
	$types = JobStep::getTypes();
	$stepstatus = array(JobStep::STATUS_TODO => 'JobStepTodo', JobStep::STATUS_DOING => 'JobStepDoing', JobStep::STATUS_DONE => 'JobStepDone', JobStep::STATUS_SKIPPED => 'JobStepSkipped');
	$stepbadge = array(JobStep::STATUS_TODO => 'status0', JobStep::STATUS_DOING => 'status3', JobStep::STATUS_DONE => 'status4', JobStep::STATUS_SKIPPED => 'status5');
	$results = array(JobAttempt::RESULT_SUCCESS => $langs->trans('JobResultSuccess'), JobAttempt::RESULT_PARTIAL => $langs->trans('JobResultPartial'), JobAttempt::RESULT_FAILED => $langs->trans('JobResultFailed'));
	$reasons = array('' => '');
	foreach (JobAttempt::FAILURE_REASONS as $code) {
		$reasons[$code] = $langs->trans('JobFailure'.ucfirst($code));
	}
	$resourceok = isModEnabled('resource');
	if ($resourceok) {
		require_once DOL_DOCUMENT_ROOT.'/resource/class/html.formresource.class.php';
		require_once DOL_DOCUMENT_ROOT.'/resource/class/dolresource.class.php';
		$formresource = new FormResource($db);
	}
	$products = array();
	$productLink = function ($id) use ($db, &$products) {
		if (empty($id)) {
			return '';
		}
		if (!isset($products[$id])) {
			$products[$id] = new Product($db);
			$products[$id]->fetch((int) $id);
		}
		return $products[$id]->getNomUrl(1).' <span class="opacitymedium">'.dol_escape_htmltag((string) $products[$id]->label).'</span>';
	};

	// Stock of a material in the job's warehouse, and what other open jobs reserve of it
	$stockinfo = null;
	if (DesignTraceJobStock::isStockManaged() && (int) $job->fk_warehouse > 0) {
		$stockinfo = function ($productid) use ($db, $job, $langs, &$products) {
			if (!isset($products[$productid])) {
				$products[$productid] = new Product($db);
				$products[$productid]->fetch($productid);
			}
			$products[$productid]->load_stock('novirtual');
			$instock = (float) ($products[$productid]->stock_warehouse[(int) $job->fk_warehouse]->real ?? 0);
			$reserved = DesignTraceJobStock::getReservedQty($db, $productid, (int) $job->id);
			return $langs->trans('JobStockInfo', price2num($instock), price2num($reserved));
		};
	}
	$consumption = array();
	foreach (DesignTraceJobStock::fetchConsumption($db, (int) $job->id) as $line) {
		$consumption[(int) $line->fk_attempt][] = $line;
	}

	$outputs = $job->fetchOutputs();
	$templates = ($edit ? DesignTraceJobRoute::fetchTemplates($db) : array());
	$isassembly = array();
	foreach ($outputs as $o) {
		if (!empty($o->fk_revision)) {
			$resql = $db->query("SELECT c.type FROM ".$db->prefix()."designtrace_componentrevision as r INNER JOIN ".$db->prefix()."designtrace_component as c ON c.rowid = r.fk_component WHERE r.rowid = ".((int) $o->fk_revision));
			$obj = ($resql ? $db->fetch_object($resql) : null);
			$isassembly[(int) $o->id] = ($obj && (int) $obj->type === 1);
		}
	}
	print load_fiche_titre($langs->trans('JobOutputs'), '', 'fa-cubes');
	if (!$outputs) {
		print '<div class="opacitymedium">'.$langs->trans('JobNoOutputYet').'</div>';
	}
	$labels = array();
	foreach ($outputs as $o) {
		$labels[(int) $o->id] = $job->getOutputLabel($o, $user);
	}

	foreach ($outputs as $output) {
		$oid = (int) $output->id;
		print '<div class="div-table-responsive-no-min">';
		print '<table class="noborder centpercent">';

		// Output header: what, how many, how far
		print '<tr class="liste_titre"><td colspan="8">';
		print '<span class="fas fa-cube pictofixedwidth"></span><strong>'.dol_escape_htmltag($labels[$oid]).'</strong>';
		if (!empty($output->fk_revision) && !Job::isRevisionHidden($db, $user, (int) $output->fk_revision)) {
			$rev = new ComponentRevision($db);
			if ($rev->fetch((int) $output->fk_revision) > 0) {
				print ' &nbsp; '.$rev->getNomUrl(1).' '.$rev->getLibStatut(5);
			}
		}
		if (!empty($output->fk_product)) {
			print ' &nbsp; '.$productLink($output->fk_product);
		}
		$complete = $output->isComplete();
		print ' &nbsp; <span class="badge '.($complete ? 'badge-status4' : 'badge-status1').'">'.price2num($output->qty_good).' / '.price2num($output->qty).'</span>';
		if ((float) $output->qty_scrap > 0) {
			print ' <span class="opacitymedium">'.$langs->trans('JobQtyScrap').': '.price2num($output->qty_scrap).'</span>';
		}
		$deps = $job->getDependencies($oid);
		if ($deps) {
			print '<br><span class="opacitymedium">'.$langs->trans('JobWaitsOn').':</span> ';
			foreach ($deps as $depid) {
				print '<span class="badge badge-secondary marginrightonly">'.dol_escape_htmltag($labels[$depid] ?? '#'.$depid);
				if ($edit) {
					print ' <a href="'.$self.'&action=removedependency&outputid='.$oid.'&dependson='.((int) $depid).'&token='.$tok.'">'.img_delete($langs->trans('Remove'), 'class="small"').'</a>';
				}
				print '</span>';
			}
		}
		if ($edit) {
			print '<div class="inline-block floatright">';
			print '<form method="POST" action="'.$self.'" class="inline-block"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="setoutputqty"><input type="hidden" name="outputid" value="'.$oid.'">';
			print $langs->trans('Qty').' <input type="text" class="flat width50 right" name="qty" value="'.dol_escape_htmltag(price2num($output->qty)).'"> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"></form>';
			$others = array_diff_key($labels, array($oid => 1), array_flip($deps));
			if ($others) {
				print ' <form method="POST" action="'.$self.'" class="inline-block"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="adddependency"><input type="hidden" name="outputid" value="'.$oid.'">';
				print $form->selectarray('dependson', $others, '', 1, 0, 0, '', 0, 0, 0, '', 'minwidth100').' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('JobAddWaitsOn').'"></form>';
			}
			print ' <a href="'.$self.'&action=removeoutput&outputid='.$oid.'&token='.$tok.'">'.img_delete().'</a>';
			print '</div><div class="clearboth"></div><div class="small">';
			if ($templates) {
				print '<form method="POST" action="'.$self.'" class="inline-block marginrightonly"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="applytemplate"><input type="hidden" name="outputid" value="'.$oid.'">';
				print $form->selectarray('templateid', array_map(function ($t) {
					return $t['label'];
				}, $templates), '', 0, 0, 0, '', 0, 0, 0, '', 'minwidth150').' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('JobApplyTemplate').'"></form>';
			}
			if ($job->fetchSteps($output)) {
				print '<form method="POST" action="'.$self.'" class="inline-block marginrightonly"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="savetemplate"><input type="hidden" name="outputid" value="'.$oid.'">';
				print '<input type="text" class="flat minwidth150" name="template_label" placeholder="'.dol_escape_htmltag($langs->trans('JobTemplateName')).'"> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('JobSaveAsTemplate').'"></form>';
			}
			if (!empty($output->fk_revision) && !empty($isassembly[$oid])) {
				print '<a class="butActionSmall" href="'.$self.'&action=expandassembly&outputid='.$oid.'&token='.$tok.'">'.$langs->trans('JobExpandAssembly').'</a>';
			}
			print '</div>';
		}
		print '</td></tr>';

		// Route
		print '<tr class="liste_titre_filter"><td>#</td><td>'.$langs->trans('JobStep').'</td><td>'.$langs->trans('JobStepType').'</td><td>'.$langs->trans('JobMachine').'</td>';
		print '<td class="right">'.$langs->trans('JobPlannedMinutes').'</td><td>'.$langs->trans('Status').'</td><td>'.$langs->trans('JobAttempts').'</td><td></td></tr>';
		$photos = ($photos ?? $job->fetchAttemptPhotos());
		$steps = $job->fetchSteps($output);
		if (!$steps) {
			print '<tr class="oddeven"><td colspan="8"><span class="opacitymedium">'.$langs->trans('JobNoStepYet').'</span></td></tr>';
		}
		foreach ($steps as $step) {
			$sid = (int) $step->id;
			$attempts = $job->fetchAttempts($step);
			$materials = $job->fetchMaterials($step);
			$editable = ($edit && !in_array((int) $step->status, array(JobStep::STATUS_DONE, JobStep::STATUS_SKIPPED), true));
			if ($editable && GETPOST('action', 'aZ09') === 'editstep' && GETPOSTINT('stepid') === $sid) {
				// Change the step's plan in place
				print '<tr class="oddeven"><td>'.((int) $step->position).'</td><td colspan="7">';
				print '<form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="updatestep"><input type="hidden" name="stepid" value="'.$sid.'">';
				print '<input type="text" class="flat minwidth150" name="step_label" value="'.dol_escape_htmltag((string) $step->label).'" placeholder="'.dol_escape_htmltag($langs->trans('Label')).'"> ';
				if ($resourceok && (int) $step->status === JobStep::STATUS_TODO) {
					print $formresource->select_resource_list((int) $step->fk_resource, 'fk_resource', '', 1, 0, 0, array(), '', 2, 20, 'minwidth150').' ';
				}
				print '<label class="nowraponall">'.$langs->trans('JobPlannedMinutes').' <input type="number" min="0" class="flat width50 right" name="planned_minutes" value="'.($step->planned_minutes !== null && $step->planned_minutes !== '' ? (int) $step->planned_minutes : '').'"></label> ';
				// Labour and machine time use the same list: any service of the company
				$machineServices = designtraceLabourServiceOptions($db);
				if ($machineServices) {
					print $form->selectarray('fk_machine_service', $machineServices, (int) $step->fk_machine_service, $langs->trans('JobMachineServiceDefault'), 0, 0, '', 0, 0, 0, '', 'minwidth150').' ';
				}
				print '<label class="nowraponall">'.$langs->trans('JobLabourMinutes').' <input type="number" min="0" class="flat width50 right" name="labour_minutes" value="'.($step->labour_minutes !== null && $step->labour_minutes !== '' ? (int) $step->labour_minutes : '').'"></label> ';
				$labourServices = designtraceLabourServiceOptions($db);
				if ($labourServices) {
					print $form->selectarray('fk_labour_service', $labourServices, (int) $step->fk_labour_service, $langs->trans('JobLabourServiceDefault'), 0, 0, '', 0, 0, 0, '', 'minwidth150').' ';
				}
				print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"> <a href="'.$self.'">'.$langs->trans('Cancel').'</a>';
				print '</form></td></tr>';
				continue;
			}
			print '<tr class="oddeven">';
			print '<td>'.((int) $step->position).'</td>';
			print '<td>'.dol_escape_htmltag((string) $step->label).'</td>';
			print '<td>'.dol_escape_htmltag($types[(int) $step->type] ?? '').'</td>';
			print '<td>';
			if (!empty($step->fk_resource) && $resourceok) {
				$res = new Dolresource($db);
				if ($res->fetch((int) $step->fk_resource) > 0) {
					print $res->getNomUrl(1);
				}
			}
			if (!empty($step->fk_resource) && $resourceok) {
				// Both machine prices: what an hour costs, and what it is charged (missing ones flagged, with the machine's card)
				dol_include_once('/designtrace/class/jobcost.class.php');
				$prices = DesignTraceJobCost::getStepMachinePrices($job, $step);
				$card = '<a href="'.DOL_URL_ROOT.'/resource/card.php?id='.((int) $step->fk_resource).'">'.$langs->trans('JobMachineSetUp').'</a>';
				print '<br><span class="small">';
				print ($prices['rate'] > 0 ? '<span class="opacitymedium">'.$langs->trans('JobMachineCostRate', price($prices['rate'], 0, $langs, 1, -1, -1, $conf->currency)).'</span>' : '<span class="warning">'.$langs->trans('JobMachineNoRate').'</span> '.$card);
				print ' &middot; ';
				if ($prices['service']) {
					print '<span class="opacitymedium">'.$langs->trans('JobMachineChargedRate', price($prices['service']['price'], 0, $langs, 1, -1, -1, $conf->currency), dol_escape_htmltag($prices['service']['ref'])).($prices['own'] ? '' : ' '.$langs->trans('JobMachineServiceFromMachine')).'</span>';
				} else {
					print '<span class="warning">'.$langs->trans('JobMachineNoService').'</span>'.($prices['rate'] > 0 ? ' '.$card : '');
				}
				print '</span>';
			}
			print '</td>';
			print '<td class="right">'.($step->planned_minutes !== null && $step->planned_minutes !== '' ? (int) $step->planned_minutes : '');
			if ((int) $step->labour_minutes > 0) {
				$labourServices = designtraceLabourServiceOptions($db);
				$labourTitle = $langs->trans('JobLabourMinutes').((int) $step->fk_labour_service > 0 && isset($labourServices[(int) $step->fk_labour_service]) ? ': '.$labourServices[(int) $step->fk_labour_service] : '');
				print ' <span class="opacitymedium" title="'.dol_escape_htmltag($labourTitle).'">'.img_picto('', 'user', 'class="pictofixedwidth"').((int) $step->labour_minutes).'</span>';
			}
			print '</td>';
			print '<td>'.dolGetStatus($langs->trans($stepstatus[(int) $step->status]), '', '', $stepbadge[(int) $step->status], 1).'</td>';
			$good = $scrap = 0;
			foreach ($attempts as $a) {
				$good += (float) $a->qty_good;
				$scrap += (float) $a->qty_scrap;
			}
			print '<td>'.count($attempts).($attempts ? ' <span class="opacitymedium">('.$langs->trans('JobQtyGood').' '.price2num($good).', '.$langs->trans('JobQtyScrap').' '.price2num($scrap).')</span>' : '').'</td>';
			print '<td class="right nowraponall">';
			if (($r['write'] || $r['attempt']) && $job->canRecord()) {
				foreach (array(JobStep::STATUS_DOING => 'JobStepStart', JobStep::STATUS_DONE => 'JobStepFinish', JobStep::STATUS_SKIPPED => 'JobStepSkip') as $st => $lbl) {
					if ((int) $step->status !== $st) {
						print '<a class="marginrightonly" href="'.$self.'&action=setstepstatus&stepid='.$sid.'&status='.$st.'&token='.$tok.'">'.$langs->trans($lbl).'</a>';
					}
				}
			}
			if ($editable) {
				print '<a class="marginrightonly" href="'.$self.'&action=editstep&stepid='.$sid.'&token='.$tok.'" title="'.dol_escape_htmltag($langs->trans('JobEditStep')).'">'.img_edit().'</a>';
			}
			if ($edit && !$attempts) {
				print '<a href="'.$self.'&action=removestep&stepid='.$sid.'&token='.$tok.'">'.img_delete().'</a>';
			}
			print '</td></tr>';

			// Planned materials
			if ($materials || $edit) {
				print '<tr class="oddeven"><td></td><td colspan="7"><span class="opacitymedium">'.$langs->trans('JobMaterials').':</span> ';
				foreach ($materials as $m) {
					print '<span class="marginrightonly">'.$productLink($m->fk_product).' × '.price2num($m->qty_planned);
					print ($m->serial_required ? ' <span class="badge badge-secondary">'.$langs->trans('JobSerialRequired').'</span>' : '');
					print ($m->reserve ? ' <span class="badge badge-secondary">'.$langs->trans('JobReserve').'</span>' : '');
					if ($stockinfo) {
						print ' <span class="opacitymedium small">('.$stockinfo((int) $m->fk_product).')</span>';
					}
					if ($edit) {
						print ' <a href="'.$self.'&action=removematerial&materialid='.((int) $m->id).'&token='.$tok.'">'.img_delete($langs->trans('Remove'), 'class="small"').'</a>';
					}
					print '</span> ';
				}
				if ($edit) {
					print '<form method="POST" action="'.$self.'" class="inline-block"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="addmaterial"><input type="hidden" name="stepid" value="'.$sid.'">';
					print $form->select_produits(0, 'material_product_'.$sid, '', 0, 0, -1, 2, '', 0, array(), 0, '1', 0, 'minwidth200', 1);
					print ' <input type="text" class="flat width50 right" name="qty_planned" placeholder="'.dol_escape_htmltag($langs->trans('Qty')).'">';
					print ' <label><input type="checkbox" name="serial_required" value="1"> '.$langs->trans('JobSerialRequired').'</label>';
					print ' <label><input type="checkbox" name="reserve" value="1"> '.$langs->trans('JobReserve').'</label>';
					print ' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Add').'"></form>';
				}
				print '</td></tr>';
			}

			// Attempts made
			foreach ($attempts as $a) {
				print '<tr class="oddeven"><td></td><td colspan="7" class="small">';
				print '#'.((int) $a->num).' '.dol_escape_htmltag($results[(int) $a->result] ?? '').' · '.dol_print_date($a->date_creation, 'dayhour');
				print ' · '.$langs->trans('JobQtyGood').' '.price2num($a->qty_good).', '.$langs->trans('JobQtyScrap').' '.price2num($a->qty_scrap);
				if ((int) $a->result !== JobAttempt::RESULT_SUCCESS) {
					print ' · '.((int) $a->pct_complete).'% · '.dol_escape_htmltag($reasons[(string) $a->failure_reason] ?? (string) $a->failure_reason);
				}
				if ($a->machine_minutes !== null && $a->machine_minutes !== '') {
					print ' · '.((int) $a->machine_minutes).' min';
				}
				if ($a->labour_minutes !== null && $a->labour_minutes !== '') {
					print ' · '.$langs->trans('JobLabourShort', (int) $a->labour_minutes);
				}
				if ((string) $a->note !== '') {
					print ' · <span class="opacitymedium">'.dol_escape_htmltag((string) $a->note).'</span>';
				}
				designtracePrintJobPhotos($job, $photos[(int) $a->id] ?? array());
				foreach ($consumption[(int) $a->id] ?? array() as $line) {
					print '<br><span class="paddingleft opacitymedium">'.((int) $line->kind === JobConsumption::KIND_WASTE ? $langs->trans('JobStockWaste') : $langs->trans('JobStockUsed')).':</span> ';
					print $productLink($line->fk_product).' '.price2num($line->qty).((string) $line->batch !== '' ? ' <span class="badge badge-secondary">'.dol_escape_htmltag((string) $line->batch).'</span>' : '');
				}
				print '</td></tr>';
			}

			// Record an attempt
			if ($record && !$step->isFinished()) {
				print '<tr class="oddeven"><td></td><td colspan="7">';
				print '<form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="recordattempt"><input type="hidden" name="stepid" value="'.$sid.'">';
				print $langs->trans('JobRecordAttempt').': '.$form->selectarray('result', $results, JobAttempt::RESULT_SUCCESS, 0, 0, 0, '', 0, 0, 0, '', 'minwidth100');
				print ' '.$langs->trans('JobQtyGood').' <input type="text" class="flat width50 right" name="qty_good">';
				print ' '.$langs->trans('JobQtyScrap').' <input type="text" class="flat width50 right" name="qty_scrap">';
				print ' '.$langs->trans('JobPctComplete').' <input type="number" min="0" max="100" class="flat width50 right" name="pct_complete">';
				print ' '.$langs->trans('JobMachineMinutes').' <input type="number" min="0" class="flat width50 right" name="machine_minutes" value="'.($step->planned_minutes !== null ? (int) $step->planned_minutes : '').'">';
				print ' '.$langs->trans('JobLabourMinutes').' <input type="number" min="0" class="flat width50 right" name="labour_minutes" value="'.($step->labour_minutes !== null ? (int) $step->labour_minutes : '').'">';
				print ' '.$form->selectarray('failure_reason', $reasons, '', 0, 0, 0, '', 0, 0, 0, '', 'minwidth100');
				print ' <input type="text" class="flat minwidth200" name="attempt_note" placeholder="'.dol_escape_htmltag($langs->trans('Note')).'">';
				// Actual use per material: empty = the plan (failed runs: plan × % complete), lot empty = oldest first
				foreach ($materials as $m) {
					print '<br><span class="paddingleft">'.$productLink($m->fk_product).'</span>';
					print ' <input type="text" class="flat width75 right" name="mat_qty['.((int) $m->id).']" placeholder="'.dol_escape_htmltag(price2num($m->qty_planned)).'">';
					print ' <input type="text" class="flat minwidth150" name="mat_batch['.((int) $m->id).']" placeholder="'.dol_escape_htmltag($langs->trans($m->serial_required ? 'JobSerialPlaceholder' : 'JobLotPlaceholder')).'">';
				}
				print ' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"></form>';
				print '</td></tr>';
			}
		}

		// Add a step
		if ($edit) {
			print '<tr class="oddeven"><td></td><td colspan="7">';
			print '<form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="addstep"><input type="hidden" name="outputid" value="'.$oid.'">';
			print $langs->trans('JobAddStep').': '.$form->selectarray('step_type', $types, JobStep::TYPE_PRINT, 0, 0, 0, '', 0, 0, 0, '', 'minwidth100');
			print ' <input type="text" class="flat minwidth150" name="step_label" placeholder="'.dol_escape_htmltag($langs->trans('Label')).'">';
			if ($resourceok) {
				print ' '.$formresource->select_resource_list(0, 'fk_resource', '', 1, 0, 0, array(), '', 2, 20, 'minwidth150');
			}
			print ' <label class="nowraponall">'.$langs->trans('JobPlannedMinutes').' <input type="number" min="0" class="flat width50 right" name="planned_minutes"></label>';
			$machineServices = designtraceLabourServiceOptions($db);
			if ($machineServices) {
				print ' '.$form->selectarray('fk_machine_service', $machineServices, 0, $langs->trans('JobMachineServiceDefault'), 0, 0, '', 0, 0, 0, '', 'minwidth150');
			}
			print ' <label class="nowraponall">'.$langs->trans('JobLabourMinutes').' <input type="number" min="0" class="flat width50 right" name="labour_minutes"></label>';
			$labourServices = designtraceLabourServiceOptions($db);
			if ($labourServices) {
				print ' '.$form->selectarray('fk_labour_service', $labourServices, 0, $langs->trans('JobLabourServiceDefault'), 0, 0, '', 0, 0, 0, '', 'minwidth150');
			}
			print ' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Add').'"></form>';
			print '</td></tr>';
		}
		print '</table></div><br>';
	}

	designtracePrintJobMaterialSummary($job);

	// Add an output
	if ($edit) {
		$kinds = array(JobOutput::KIND_REVISION => $langs->trans('JobOutputRevision'), JobOutput::KIND_PRODUCT => $langs->trans('JobOutputProduct'));
		$lines = array();
		$linefield = '';
		if ((int) $job->job_type === Job::TYPE_ORDER && (!empty($job->fk_commande) || !empty($job->fk_propal))) {
			// Lines of the order, or of the quote while the job waits for its order
			$onQuote = empty($job->fk_commande);
			$linefield = ($onQuote ? 'fk_propaldet' : 'fk_commandedet');
			$kinds = ($onQuote ? array(JobOutput::KIND_QUOTE_LINE => $langs->trans('JobOutputQuoteLine')) : array(JobOutput::KIND_ORDER_LINE => $langs->trans('JobOutputOrderLine'))) + $kinds;
			$table = ($onQuote ? 'propaldet' : 'commandedet');
			$fk = ($onQuote ? 'fk_propal = '.((int) $job->fk_propal) : 'fk_commande = '.((int) $job->fk_commande));
			$resql = $db->query("SELECT d.rowid, d.qty, d.description, p.ref FROM ".$db->prefix().$table." as d LEFT JOIN ".$db->prefix()."product as p ON p.rowid = d.fk_product WHERE d.".$fk." AND d.special_code = 0 AND d.product_type IN (0, 1) ORDER BY d.rang");
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$lines[(int) $obj->rowid] = trim(($obj->ref ? $obj->ref.' ' : '').dol_trunc(dol_string_nohtmltag((string) $obj->description), 60)).' × '.price2num($obj->qty);
			}
		}
		print load_fiche_titre($langs->trans('JobAddOutput'), '', '');
		print '<form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="addoutput">';
		print '<table class="border centpercent">';
		print '<tr><td class="titlefield">'.$langs->trans('JobOutputKind').'</td><td>'.$form->selectarray('kind', $kinds, array_key_first($kinds), 0, 0, 0, '', 0, 0, 0, '', 'minwidth200').'</td></tr>';
		if ($lines) {
			print '<tr><td>'.$langs->trans($linefield === 'fk_propaldet' ? 'JobQuoteLine' : 'OrderLine').'</td><td>'.$form->selectarray($linefield, $lines, '', 1, 0, 0, '', 0, 0, 0, '', 'minwidth300').'</td></tr>';
		}
		print '<tr><td>'.$form->textwithpicto($langs->trans('ComponentRevision'), $langs->trans('JobRevisionRefHelp')).'</td><td><input type="text" class="flat minwidth200" name="revision_ref" placeholder="PRT-0001-A"></td></tr>';
		print '<tr><td>'.$langs->trans('Product').'</td><td>'.$form->select_produits(0, 'fk_product', '', 0, 0, -1, 2, '', 0, array(), 0, '1', 0, 'minwidth300', 1, '', null, 1).'</td></tr>';
		print '<tr><td>'.$langs->trans('Label').'</td><td><input type="text" class="flat minwidth300" name="output_label"></td></tr>';
		print '<tr><td>'.$langs->trans('Qty').'</td><td><input type="text" class="flat width75" name="qty" placeholder="'.dol_escape_htmltag($langs->trans('JobQtyDefault')).'"></td></tr>';
		print '<tr><td></td><td><label><input type="checkbox" name="expand" value="1"> '.$form->textwithpicto($langs->trans('JobExpandAssembly'), $langs->trans('JobExpandAssemblyHelp')).'</label></td></tr>';
		print '</table>';
		print '<div class="center"><input type="submit" class="button" value="'.$langs->trans('Add').'"></div></form>';

		// Copy the routes (and, with no outputs yet, the outputs) of a past job
		print load_fiche_titre($langs->trans('JobCopyFromJob'), '', '');
		print '<form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="copyfromjob">';
		print '<input type="text" class="flat minwidth150" name="source_ref" placeholder="JOB-0001"> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('JobCopy').'">';
		print ' <span class="opacitymedium small">'.$langs->trans('JobCopyFromJobHelp').'</span></form>';
	}
}

/**
 * Materials of the job: planned (per run × runs made) against used and wasted, with their cost
 *
 * @param	Job		$job	Job
 * @return	void
 */
function designtracePrintJobMaterialSummary($job)
{
	global $langs, $db, $conf;

	$summary = DesignTraceJobStock::getSummary($job);
	if (!$summary) {
		return;
	}
	print load_fiche_titre($langs->trans('JobMaterialSummary'), '', 'fa-boxes');
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('Product').'</td><td class="right">'.$langs->trans('JobPlanned').'</td><td class="right">'.$langs->trans('JobStockUsed').'</td>';
	print '<td class="right">'.$langs->trans('JobStockWaste').'</td><td class="right">'.$langs->trans('JobOverPlan').'</td><td class="right">'.$langs->trans('JobCostUsed').'</td><td class="right">'.$langs->trans('JobCostWaste').'</td></tr>';
	$totalused = $totalwaste = 0.0;
	foreach ($summary as $productid => $row) {
		$product = new Product($db);
		$product->fetch((int) $productid);
		$actual = $row['used'] + $row['waste'];
		$over = ($row['planned'] > 0 ? ($actual - $row['planned']) / $row['planned'] * 100 : 0);
		print '<tr class="oddeven"><td>'.$product->getNomUrl(1).' <span class="opacitymedium">'.dol_escape_htmltag((string) $product->label).'</span></td>';
		print '<td class="right">'.price2num($row['planned']).'</td><td class="right">'.price2num($row['used']).'</td><td class="right">'.price2num($row['waste']).'</td>';
		print '<td class="right">'.($row['planned'] > 0 && $actual > 0 ? price(round($over, 1)).' %' : '').'</td>';	// Nothing used yet: no overrun to show
		print '<td class="right">'.price($row['cost_used'], 0, $langs, 1, -1, -1, $conf->currency).'</td><td class="right">'.price($row['cost_waste'], 0, $langs, 1, -1, -1, $conf->currency).'</td></tr>';
		$totalused += $row['cost_used'];
		$totalwaste += $row['cost_waste'];
	}
	print '<tr class="liste_total"><td colspan="5">'.$langs->trans('Total').'</td><td class="right">'.price($totalused, 0, $langs, 1, -1, -1, $conf->currency).'</td><td class="right">'.price($totalwaste, 0, $langs, 1, -1, -1, $conf->currency).'</td></tr>';
	print '</table></div>';
}

/**
 * Thumbnails of an attempt's photos, each opening the full picture
 *
 * @param	Job			$job		Job
 * @param	string[]	$names		Stored file names (Job::fetchAttemptPhotos())
 * @param	string		$class		CSS class of the block
 * @return	void
 */
function designtracePrintJobPhotos($job, $names, $class = 'designtrace-jobphotos')
{
	if (!$names) {
		return;
	}
	print '<div class="'.dol_escape_htmltag($class).'">';
	foreach ($names as $name) {
		$url = dol_buildpath('/designtrace/job_photo.php', 1).'?id='.((int) $job->id).'&file='.urlencode($name);
		print '<a href="'.dol_escape_htmltag($url).'" target="_blank" rel="noopener"><img src="'.dol_escape_htmltag($url).'" alt="'.dol_escape_htmltag($name).'" loading="lazy" style="max-height: 64px; max-width: 96px; margin: 2px 4px 2px 0; border-radius: 4px;"></a>';
	}
	print '</div>';
}

/**
 * Attach-an-order form on a draft job waiting on its quote, for an order not made from the quote
 *
 * @param	Job		$job	Job
 * @param	User	$user	User
 * @param	Form	$form	Form helper
 * @return	void
 */
function designtracePrintJobAttachOrder($job, $user, $form)
{
	global $langs;
	if ((int) $job->status !== Job::STATUS_DRAFT || (int) $job->job_type !== Job::TYPE_ORDER || (int) $job->fk_commande > 0 || (int) $job->fk_propal <= 0
		|| !$user->hasRight('designtrace', 'job', 'write')) {
		return;
	}
	dol_include_once('/designtrace/class/jobquote.class.php');
	$orders = DesignTraceJobQuote::fetchAttachableOrders($job->db, $job);
	if (!$orders) {
		return;
	}
	print '<form method="POST" action="'.dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id).'" class="paddingbottom">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="attachorder">';
	print $form->textwithpicto($langs->trans('JobAttachOrder'), $langs->trans('JobAttachOrderHelp')).' ';
	print $form->selectarray('fk_order', $orders, '', 1, 0, 0, '', 0, 0, 0, '', 'minwidth200').' ';
	print '<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($langs->trans('JobAttachOrderButton')).'">';
	print '</form>';
}

/**
 * Services labour can be charged with, for the step form and the setup (id => "ref - label")
 *
 * @param	DoliDB	$db		Database handler
 * @return	array<int,string>
 */
function designtraceLabourServiceOptions($db)
{
	global $conf;
	if (!isset($conf->cache['designtrace_labourservices'])) {
		$conf->cache['designtrace_labourservices'] = array();
		$sql = "SELECT rowid, ref, label FROM ".$db->prefix()."product WHERE fk_product_type = 1 AND entity IN (".getEntity('product').") ORDER BY ref";
		$resql = $db->query($sql.$db->plimit(500));
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$conf->cache['designtrace_labourservices'][(int) $obj->rowid] = $obj->ref.' - '.$obj->label;
		}
	}
	return $conf->cache['designtrace_labourservices'];
}
