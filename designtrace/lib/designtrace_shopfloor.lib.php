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
 *	\file       designtrace/lib/designtrace_shopfloor.lib.php
 *	\ingroup    designtrace
 *	\brief      Shop floor page (phone): queue of steps, step view with big buttons and the attempt form, job view
 */

dol_include_once('/designtrace/class/job.class.php');
dol_include_once('/designtrace/lib/designtrace_job.lib.php');


/**
 * URL of the shop floor page
 *
 * @param	array<string,int|string>	$params		Query parameters (empty values left out)
 * @return	string
 */
function designtraceShopfloorUrl($params = array())
{
	$params = array_filter($params, function ($v) {
		return $v !== '' && $v !== 0 && $v !== null;
	});
	return dol_buildpath('/designtrace/shopfloor.php', 1).($params ? '?'.http_build_query($params) : '');
}

/**
 * What can be worked on now: steps being done, and the next step to do of each output, on Ready and In progress jobs.
 * Steps being done come first, then the next ones; jobs already in progress before Ready ones.
 *
 * @param	DoliDB	$db				Database
 * @param	int		$resourceId		Only steps on this machine, 0 = all
 * @return	array<int,array{job:Job,output:JobOutput,step:JobStep,state:string,waiting:string,good:float}>
 */
function designtraceShopfloorQueue($db, $resourceId = 0)
{
	$sql = "SELECT rowid FROM ".$db->prefix()."designtrace_job";
	$sql .= " WHERE entity IN (".getEntity('job').") AND status IN (".Job::STATUS_INPROGRESS.", ".Job::STATUS_READY.")";
	$sql .= " ORDER BY status DESC, ref ASC, rowid ASC";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog(__FUNCTION__.' '.$db->lasterror(), LOG_ERR);
		return array();
	}
	$ids = array();
	while ($obj = $db->fetch_object($resql)) {
		$ids[] = (int) $obj->rowid;
	}
	$doing = array();
	$next = array();
	foreach ($ids as $id) {
		$job = new Job($db);
		if ($job->fetch($id) <= 0) {
			continue;
		}
		foreach ($job->fetchOutputs() as $output) {
			$waiting = null;
			$nextFound = false;
			foreach ($job->fetchSteps($output) as $step) {
				$status = (int) $step->status;
				if ($status !== JobStep::STATUS_DOING && ($status !== JobStep::STATUS_TODO || $nextFound)) {
					continue;
				}
				if ($status === JobStep::STATUS_TODO) {
					$nextFound = true;
				}
				if ($resourceId > 0 && (int) $step->fk_resource !== (int) $resourceId) {
					continue;
				}
				if ($waiting === null) {
					$waiting = $job->getUnmetDependency($output);
				}
				$item = array(
					'job' => $job,
					'output' => $output,
					'step' => $step,
					'state' => ($status === JobStep::STATUS_DOING ? 'doing' : 'next'),
					'waiting' => $waiting,
					'good' => designtraceShopfloorStepGood($db, (int) $step->id),
				);
				if ($status === JobStep::STATUS_DOING) {
					$doing[] = $item;
				} else {
					$next[] = $item;
				}
			}
		}
	}
	// Next steps in the machine queue's order (machine_queue.php); steps never ordered after them, as found
	$rank = function ($item) {
		return ($item['step']->queue_position === null || $item['step']->queue_position === '' ? PHP_INT_MAX : (int) $item['step']->queue_position);
	};
	usort($next, function ($a, $b) use ($rank) {
		return $rank($a) <=> $rank($b);
	});
	return array_merge($doing, $next);
}

/**
 * Good parts recorded on one step
 *
 * @param	DoliDB	$db			Database
 * @param	int		$stepid		Step
 * @return	float
 */
function designtraceShopfloorStepGood($db, $stepid)
{
	$sql = "SELECT COALESCE(SUM(qty_good), 0) as good FROM ".$db->prefix()."designtrace_jobattempt WHERE fk_step = ".((int) $stepid);
	$resql = $db->query($sql);
	$obj = ($resql ? $db->fetch_object($resql) : null);
	return ($obj ? (float) $obj->good : 0.0);
}

/**
 * A step with its output and job, when the job is one the user's entity reaches
 *
 * @param	DoliDB	$db			Database
 * @param	int		$stepid		Step
 * @return	?array{job:Job,output:JobOutput,step:JobStep}
 */
function designtraceShopfloorLoadStep($db, $stepid)
{
	$step = new JobStep($db);
	$output = new JobOutput($db);
	$job = new Job($db);
	if ($stepid <= 0 || $step->fetch((int) $stepid) <= 0 || $output->fetch((int) $step->fk_output) <= 0 || $job->fetch((int) $output->fk_job) <= 0) {
		return null;
	}
	if (!empty($job->entity) && !in_array((string) $job->entity, explode(',', getEntity('job')), true)) {
		return null;
	}
	return array('job' => $job, 'output' => $output, 'step' => $step);
}

/**
 * Machines (Dolibarr resources) for the queue filter
 *
 * @param	DoliDB	$db		Database
 * @return	array<int,string>	Id => ref
 */
function designtraceShopfloorMachines($db)
{
	if (!isModEnabled('resource')) {
		return array();
	}
	$machines = array();
	$sql = "SELECT rowid, ref FROM ".$db->prefix()."resource WHERE entity IN (".getEntity('resource').") ORDER BY ref ASC";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$machines[(int) $obj->rowid] = (string) $obj->ref;
	}
	return $machines;
}

/**
 * Name of a machine (Dolibarr resource)
 *
 * @param	DoliDB	$db		Database
 * @param	int		$id		Resource id
 * @return	string
 */
function designtraceShopfloorMachineName($db, $id)
{
	static $cache = array();
	if ((int) $id <= 0 || !isModEnabled('resource')) {
		return '';
	}
	if (!isset($cache[(int) $id])) {
		$cache[(int) $id] = '';
		$resql = $db->query("SELECT ref FROM ".$db->prefix()."resource WHERE rowid = ".((int) $id));
		if ($resql && ($obj = $db->fetch_object($resql))) {
			$cache[(int) $id] = (string) $obj->ref;
		}
	}
	return $cache[(int) $id];
}

/**
 * Keep the photos sent with an attempt ($_FILES[$field], one or several)
 *
 * @param	Job			$job		Job
 * @param	JobAttempt	$attempt	Attempt just recorded
 * @param	User		$user		User
 * @param	string		$field		File input name
 * @return	array{0:int,1:string[]}	Number kept, errors
 */
function designtraceShopfloorSavePhotos($job, $attempt, $user, $field = 'photos')
{
	$saved = 0;
	$errors = array();
	if (empty($_FILES[$field]['name'])) {
		return array($saved, $errors);
	}
	$f = $_FILES[$field];
	$names = (array) $f['name'];
	foreach ($names as $i => $name) {
		$tmp = is_array($f['tmp_name']) ? ($f['tmp_name'][$i] ?? '') : $f['tmp_name'];
		$err = is_array($f['error']) ? (int) ($f['error'][$i] ?? 4) : (int) $f['error'];
		if ((string) $name === '' || $err === UPLOAD_ERR_NO_FILE) {
			continue;
		}
		if ($err !== UPLOAD_ERR_OK || (string) $tmp === '') {
			global $langs;
			$errors[] = $langs->trans('ErrorFileNotUploaded').' ('.dol_escape_htmltag((string) $name).')';
			continue;
		}
		$job->error = '';
		$job->errors = array();
		$result = $job->addAttemptPhoto($user, $attempt, (string) $tmp, (string) $name, 1);
		if (is_string($result)) {
			$saved++;
		} else {
			$errors[] = $job->error;
		}
	}
	return array($saved, $errors);
}

/**
 * Actions of the shop floor page (start, finish, skip a step; record an attempt with photos). Each redirects back to
 * the step.
 *
 * @param	string	$action		Action
 * @param	DoliDB	$db			Database
 * @param	User	$user		User
 * @param	int		$resourceId	Machine filter to keep
 * @return	string				Action left ('' when nothing matched)
 */
function designtraceDoShopfloorActions($action, $db, $user, $resourceId = 0)
{
	global $langs;
	if (!in_array($action, array('stepstatus', 'recordattempt'), true)) {
		return $action;
	}
	$rights = designtraceJobRights($user);
	$loaded = designtraceShopfloorLoadStep($db, GETPOSTINT('stepid'));
	if (!$loaded) {
		setEventMessages($langs->trans('ErrorRecordNotFound'), null, 'errors');
		return '';
	}
	$job = $loaded['job'];
	$step = $loaded['step'];
	$back = designtraceShopfloorUrl(array('stepid' => (int) $step->id, 'resource' => (int) $resourceId));

	if ($action === 'stepstatus' && ($rights['write'] || $rights['attempt'])) {
		$status = GETPOSTINT('status');
		if ($job->setStepStatus($user, $step, $status) > 0) {
			$labels = array(JobStep::STATUS_DOING => 'ShopfloorStepStarted', JobStep::STATUS_DONE => 'ShopfloorStepFinished', JobStep::STATUS_SKIPPED => 'ShopfloorStepSkipped');
			setEventMessages($langs->trans($labels[$status] ?? 'RecordSaved', $step->label), null, 'mesgs');
			if ($status === JobStep::STATUS_DONE || $status === JobStep::STATUS_SKIPPED) {
				$back = designtraceShopfloorUrl(array('resource' => (int) $resourceId));	// On to the next thing
			}
		} else {
			setEventMessages($job->error, $job->errors, 'errors');
		}
	} elseif ($action === 'recordattempt' && $rights['attempt']) {
		$attempt = $job->recordAttempt($user, $step, GETPOSTINT('result'), array(
			'qty_good' => price2num(GETPOST('qty_good', 'alpha')),
			'qty_scrap' => price2num(GETPOST('qty_scrap', 'alpha')),
			'pct_complete' => GETPOSTINT('pct_complete'),
			'machine_minutes' => GETPOST('machine_minutes', 'alpha'),
			'labour_minutes' => GETPOST('labour_minutes', 'alpha'),
			'failure_reason' => GETPOST('failure_reason', 'aZ09'),
			'note' => GETPOST('attempt_note', 'restricthtml'),
			'materials' => designtraceJobMaterialOverrides(),
		));
		if (is_object($attempt)) {
			list($saved, $errors) = designtraceShopfloorSavePhotos($job, $attempt, $user);
			setEventMessages($langs->trans('JobAttemptRecorded', $attempt->num).($saved ? ' '.$langs->trans('ShopfloorPhotosSaved', $saved) : ''), null, 'mesgs');
			if ($errors) {
				setEventMessages(null, $errors, 'warnings');
			}
			if (!empty($job->warnings)) {
				setEventMessages(null, $job->warnings, 'warnings');
			}
		} else {
			setEventMessages($job->error, $job->errors, 'errors');
		}
	} else {
		setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
	}
	header('Location: '.$back);
	exit;
}

/**
 * Print and clear the pending event messages, as plain blocks (no popups on a phone)
 *
 * @return	void
 */
function designtracePrintShopfloorMessages()
{
	if (empty($_SESSION['dol_events']) || !is_array($_SESSION['dol_events'])) {
		return;
	}
	foreach (array('errors' => 'sf-msg-error', 'warnings' => 'sf-msg-warning', 'mesgs' => 'sf-msg-ok') as $key => $class) {
		foreach ((array) ($_SESSION['dol_events'][$key] ?? array()) as $message) {
			if ((string) $message !== '') {
				print '<div class="sf-msg '.$class.'">'.dol_escape_htmltag(dol_string_nohtmltag((string) $message)).'</div>';
			}
		}
	}
	unset($_SESSION['dol_events']);
}

/**
 * Small status label of a step
 *
 * @param	JobStep		$step	Step
 * @return	string				HTML
 */
function designtraceShopfloorStepBadge($step)
{
	global $langs;
	$map = array(
		JobStep::STATUS_TODO => array('JobStepTodo', 'sf-badge-todo'),
		JobStep::STATUS_DOING => array('JobStepDoing', 'sf-badge-doing'),
		JobStep::STATUS_DONE => array('JobStepDone', 'sf-badge-done'),
		JobStep::STATUS_SKIPPED => array('JobStepSkipped', 'sf-badge-skipped'),
	);
	$m = $map[(int) $step->status] ?? $map[JobStep::STATUS_TODO];
	return '<span class="sf-badge '.$m[1].'">'.dol_escape_htmltag($langs->trans($m[0])).'</span>';
}

/**
 * Quantity without trailing zeros
 *
 * @param	float|string|null	$qty	Quantity
 * @return	string
 */
function designtraceShopfloorQty($qty)
{
	return (string) price2num((float) $qty);
}

/**
 * Queue view: machine filter, then the steps being done and the next ones as big cards
 *
 * @param	DoliDB	$db				Database
 * @param	User	$user			User
 * @param	int		$resourceId		Machine filter, 0 = all
 * @return	void
 */
function designtracePrintShopfloorQueue($db, $user, $resourceId = 0)
{
	global $langs;
	$types = JobStep::getTypes();
	$machines = designtraceShopfloorMachines($db);
	if ($machines) {
		print '<form method="GET" action="'.designtraceShopfloorUrl().'" class="sf-filter">';
		print '<label for="sf-resource">'.$langs->trans('JobMachine').'</label> ';
		print '<select id="sf-resource" name="resource" onchange="this.form.submit()">';
		print '<option value="0">'.$langs->trans('All').'</option>';
		foreach ($machines as $id => $ref) {
			print '<option value="'.((int) $id).'"'.((int) $id === (int) $resourceId ? ' selected' : '').'>'.dol_escape_htmltag($ref).'</option>';
		}
		print '</select> <noscript><button type="submit">'.$langs->trans('Filter').'</button></noscript></form>';
	}

	$items = designtraceShopfloorQueue($db, $resourceId);
	if (!$items) {
		print '<div class="sf-empty">'.$langs->trans('ShopfloorNothingToDo').'</div>';
		return;
	}
	$current = '';
	foreach ($items as $item) {
		if ($item['state'] !== $current) {
			$current = $item['state'];
			print '<h2 class="sf-section">'.$langs->trans($current === 'doing' ? 'ShopfloorDoingNow' : 'ShopfloorUpNext').'</h2>';
		}
		$job = $item['job'];
		$output = $item['output'];
		$step = $item['step'];
		$url = designtraceShopfloorUrl(array('stepid' => (int) $step->id, 'resource' => (int) $resourceId));
		print '<a class="sf-card sf-card-'.$current.($item['waiting'] !== '' ? ' sf-card-waiting' : '').'" href="'.dol_escape_htmltag($url).'">';
		print '<span class="sf-card-title">'.dol_escape_htmltag((string) $step->label).'</span>';
		print '<span class="sf-card-sub">'.dol_escape_htmltag($job->ref).' · '.dol_escape_htmltag($job->getOutputLabel($output, $user)).'</span>';
		print '<span class="sf-card-meta">';
		print dol_escape_htmltag($types[(int) $step->type] ?? '');
		$machine = designtraceShopfloorMachineName($db, (int) $step->fk_resource);
		if ($machine !== '') {
			print ' · '.dol_escape_htmltag($machine);
		}
		if ($step->planned_minutes !== null && $step->planned_minutes !== '') {
			print ' · '.((int) $step->planned_minutes).' min';
		}
		print ' · '.$langs->trans('ShopfloorGoodOfQty', designtraceShopfloorQty($item['good']), designtraceShopfloorQty($output->qty));
		print '</span>';
		if ($item['waiting'] !== '') {
			print '<span class="sf-waiting">'.$langs->trans('ShopfloorWaitsOn', dol_escape_htmltag($item['waiting'])).'</span>';
		}
		print '</a>';
	}
}

/**
 * Step view: what to make, big Start / Finish / Skip buttons, materials, the attempt form and the attempts made
 *
 * @param	DoliDB		$db				Database
 * @param	User		$user			User
 * @param	Job			$job			Job
 * @param	JobOutput	$output			Output
 * @param	JobStep		$step			Step
 * @param	int			$resourceId		Machine filter to keep
 * @return	void
 */
function designtracePrintShopfloorStep($db, $user, $job, $output, $step, $resourceId = 0)
{
	global $langs;
	require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';

	$rights = designtraceJobRights($user);
	$types = JobStep::getTypes();
	$tok = newToken();
	$self = designtraceShopfloorUrl(array('resource' => (int) $resourceId));
	$good = designtraceShopfloorStepGood($db, (int) $step->id);
	$remaining = max(0, (float) $output->qty - $good);
	$waiting = $job->getUnmetDependency($output);
	$canMove = (($rights['write'] || $rights['attempt']) && $job->canRecord());
	$canRecord = ($rights['attempt'] && $job->canRecord() && !$step->isFinished());

	print '<div class="sf-nav"><a href="'.dol_escape_htmltag($self).'">&larr; '.$langs->trans('ShopfloorQueue').'</a>';
	print '<a href="'.dol_escape_htmltag(designtraceShopfloorUrl(array('id' => (int) $job->id, 'resource' => (int) $resourceId))).'">'.dol_escape_htmltag($job->ref).' &rarr;</a></div>';

	print '<div class="sf-head">';
	print '<div class="sf-head-title">'.dol_escape_htmltag((string) $step->label).' '.designtraceShopfloorStepBadge($step).'</div>';
	print '<div class="sf-head-sub">'.dol_escape_htmltag($job->getOutputLabel($output, $user)).'</div>';
	print '<dl class="sf-facts">';
	print '<dt>'.$langs->trans('Job').'</dt><dd>'.dol_escape_htmltag($job->ref).((string) $job->label !== '' ? ' · '.dol_escape_htmltag((string) $job->label) : '').'</dd>';
	print '<dt>'.$langs->trans('JobStepType').'</dt><dd>'.dol_escape_htmltag($types[(int) $step->type] ?? '').'</dd>';
	$machine = designtraceShopfloorMachineName($db, (int) $step->fk_resource);
	if ($machine !== '') {
		print '<dt>'.$langs->trans('JobMachine').'</dt><dd>'.dol_escape_htmltag($machine).'</dd>';
	}
	if ($step->planned_minutes !== null && $step->planned_minutes !== '') {
		print '<dt>'.$langs->trans('JobPlannedMinutes').'</dt><dd>'.((int) $step->planned_minutes).' min</dd>';
	}
	if ((int) $step->labour_minutes > 0) {
		print '<dt>'.$langs->trans('JobLabourMinutes').'</dt><dd>'.((int) $step->labour_minutes).' min</dd>';
	}
	print '<dt>'.$langs->trans('ShopfloorThisStep').'</dt><dd>'.$langs->trans('ShopfloorGoodOfQty', designtraceShopfloorQty($good), designtraceShopfloorQty($output->qty)).'</dd>';
	print '</dl></div>';

	if ($waiting !== '') {
		print '<div class="sf-msg sf-msg-warning">'.$langs->trans('ShopfloorWaitsOn', dol_escape_htmltag($waiting)).'</div>';
	}
	if (!$job->canRecord()) {
		print '<div class="sf-msg sf-msg-warning">'.$langs->trans('ShopfloorJobNotOpen', dol_escape_htmltag($job->ref), dol_escape_htmltag($job->getLibStatut(0))).'</div>';
	}

	// Start / Finish / Skip
	if ($canMove) {
		print '<div class="sf-actions">';
		$buttons = array(
			JobStep::STATUS_DOING => array('JobStepStart', 'sf-btn-start'),
			JobStep::STATUS_DONE => array('JobStepFinish', 'sf-btn-finish'),
			JobStep::STATUS_SKIPPED => array('JobStepSkip', 'sf-btn-skip'),
		);
		foreach ($buttons as $status => $b) {
			if ((int) $step->status === $status || ($status === JobStep::STATUS_DOING && $step->isFinished())) {
				continue;
			}
			if ($status === JobStep::STATUS_DOING && $waiting !== '') {
				continue;
			}
			print '<form method="POST" action="'.dol_escape_htmltag($self).'"><input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="stepstatus">';
			print '<input type="hidden" name="stepid" value="'.((int) $step->id).'"><input type="hidden" name="status" value="'.((int) $status).'">';
			print '<button type="submit" class="sf-btn '.$b[1].'">'.$langs->trans($b[0]).'</button></form>';
		}
		print '</div>';
	}

	// Materials of one run
	$materials = $job->fetchMaterials($step);
	$products = array();
	if ($materials) {
		print '<h2 class="sf-section">'.$langs->trans('JobMaterials').'</h2><ul class="sf-list">';
		foreach ($materials as $m) {
			$product = new Product($db);
			$product->fetch((int) $m->fk_product);
			$products[(int) $m->id] = $product;
			print '<li><strong>'.dol_escape_htmltag((string) $product->ref).'</strong> '.dol_escape_htmltag((string) $product->label);
			print ' · '.$langs->trans('ShopfloorPerRun', designtraceShopfloorQty($m->qty_planned));
			if (DesignTraceJobStock::isStockManaged() && (int) $job->fk_warehouse > 0 && (int) $product->type === Product::TYPE_PRODUCT) {
				$sql = "SELECT COALESCE(SUM(reel), 0) as qty FROM ".$db->prefix()."product_stock WHERE fk_product = ".((int) $product->id)." AND fk_entrepot = ".((int) $job->fk_warehouse);
				$resql = $db->query($sql);
				$obj = ($resql ? $db->fetch_object($resql) : null);
				print ' · <span class="sf-muted">'.$langs->trans('ShopfloorInStock', designtraceShopfloorQty($obj ? $obj->qty : 0)).'</span>';
			}
			if ($m->serial_required) {
				print ' <span class="sf-badge sf-badge-todo">'.$langs->trans('JobSerialRequired').'</span>';
			}
			print '</li>';
		}
		print '</ul>';
	}

	// Record an attempt
	if ($canRecord) {
		$reasons = array();
		foreach (JobAttempt::FAILURE_REASONS as $code) {
			$reasons[$code] = $langs->trans('JobFailure'.ucfirst($code));
		}
		print '<h2 class="sf-section">'.$langs->trans('JobRecordAttempt').'</h2>';
		print '<form method="POST" action="'.dol_escape_htmltag($self).'" enctype="multipart/form-data" class="sf-form" id="sf-attempt">';
		print '<input type="hidden" name="token" value="'.$tok.'"><input type="hidden" name="action" value="recordattempt"><input type="hidden" name="stepid" value="'.((int) $step->id).'">';
		print '<div class="sf-results">';
		foreach (array(JobAttempt::RESULT_SUCCESS => array('JobResultSuccess', 'ok'), JobAttempt::RESULT_PARTIAL => array('JobResultPartial', 'partial'), JobAttempt::RESULT_FAILED => array('JobResultFailed', 'failed')) as $value => $r) {
			print '<label class="sf-result sf-result-'.$r[1].'"><input type="radio" name="result" value="'.((int) $value).'"'.($value === JobAttempt::RESULT_SUCCESS ? ' checked' : '').'><span>'.$langs->trans($r[0]).'</span></label>';
		}
		print '</div>';
		print '<div class="sf-row">';
		print '<label>'.$langs->trans('JobQtyGood').'<input type="text" inputmode="decimal" name="qty_good" value="'.($remaining > 0 ? designtraceShopfloorQty($remaining) : '').'"></label>';
		print '<label>'.$langs->trans('JobQtyScrap').'<input type="text" inputmode="decimal" name="qty_scrap" value=""></label>';
		print '</div>';
		print '<div class="sf-row sf-notok">';
		print '<label>'.$langs->trans('JobPctComplete').'<input type="number" inputmode="numeric" min="0" max="100" name="pct_complete" value=""></label>';
		print '<label>'.$langs->trans('JobFailureReason').'<select name="failure_reason"><option value=""></option>';
		foreach ($reasons as $code => $label) {
			print '<option value="'.dol_escape_htmltag($code).'">'.dol_escape_htmltag($label).'</option>';
		}
		print '</select></label>';
		print '</div>';
		print '<div class="sf-row">';
		print '<label>'.$langs->trans('JobMachineMinutes').'<input type="number" inputmode="numeric" min="0" name="machine_minutes" value="'.($step->planned_minutes !== null && $step->planned_minutes !== '' ? (int) $step->planned_minutes : '').'"></label>';
		print '<label>'.$langs->trans('JobLabourMinutes').'<input type="number" inputmode="numeric" min="0" name="labour_minutes" value="'.($step->labour_minutes !== null && $step->labour_minutes !== '' ? (int) $step->labour_minutes : '').'"></label>';
		print '</div>';
		if ($materials) {
			print '<details class="sf-details"><summary>'.$langs->trans('ShopfloorMaterialsUsed').'</summary>';
			print '<p class="sf-muted">'.$langs->trans('ShopfloorMaterialsHelp').'</p>';
			foreach ($materials as $m) {
				$product = $products[(int) $m->id];
				$mid = (int) $m->id;
				print '<div class="sf-row"><label>'.dol_escape_htmltag((string) $product->ref).' ('.$langs->trans('Qty').')<input type="text" inputmode="decimal" name="mat_qty['.$mid.']" placeholder="'.designtraceShopfloorQty($m->qty_planned).'"></label>';
				if (!empty($product->status_batch)) {
					print '<label>'.$langs->trans($m->serial_required || (int) $product->status_batch === 2 ? 'JobSerial' : 'Batch').'<input type="text" name="mat_batch['.$mid.']"></label>';
				}
				print '</div>';
			}
			print '</details>';
		}
		print '<label class="sf-photo">'.$langs->trans('ShopfloorPhotos').'<input type="file" name="photos[]" accept="image/*" capture="environment" multiple></label>';
		print '<label>'.$langs->trans('Note').'<textarea name="attempt_note" rows="2"></textarea></label>';
		print '<button type="submit" class="sf-btn sf-btn-record">'.$langs->trans('ShopfloorSaveAttempt').'</button>';
		print '</form>';
	}

	// Attempts made on this step
	$attempts = $job->fetchAttempts($step);
	if ($attempts) {
		$photos = $job->fetchAttemptPhotos();
		$results = array(JobAttempt::RESULT_SUCCESS => 'JobResultSuccess', JobAttempt::RESULT_PARTIAL => 'JobResultPartial', JobAttempt::RESULT_FAILED => 'JobResultFailed');
		print '<h2 class="sf-section">'.$langs->trans('JobAttempts').'</h2><ul class="sf-list">';
		foreach (array_reverse($attempts) as $a) {
			print '<li><strong>#'.((int) $a->num).' '.$langs->trans($results[(int) $a->result] ?? '').'</strong> <span class="sf-muted">'.dol_print_date($a->date_creation, 'dayhour').'</span><br>';
			print $langs->trans('JobQtyGood').' '.designtraceShopfloorQty($a->qty_good).' · '.$langs->trans('JobQtyScrap').' '.designtraceShopfloorQty($a->qty_scrap);
			if ((int) $a->result !== JobAttempt::RESULT_SUCCESS) {
				print ' · '.((int) $a->pct_complete).'% · '.dol_escape_htmltag($langs->trans('JobFailure'.ucfirst((string) $a->failure_reason)));
			}
			if ($a->machine_minutes !== null && $a->machine_minutes !== '') {
				print ' · '.((int) $a->machine_minutes).' min';
			}
			if ($a->labour_minutes !== null && $a->labour_minutes !== '') {
				print ' · '.$langs->trans('JobLabourShort', (int) $a->labour_minutes);
			}
			if ((string) $a->note !== '') {
				print '<br><span class="sf-muted">'.dol_escape_htmltag((string) $a->note).'</span>';
			}
			designtracePrintJobPhotos($job, $photos[(int) $a->id] ?? array(), 'sf-photos');
			print '</li>';
		}
		print '</ul>';
	}
}

/**
 * Job view: every output with its route, each step a link to the step view
 *
 * @param	DoliDB	$db				Database
 * @param	User	$user			User
 * @param	Job		$job			Job
 * @param	int		$resourceId		Machine filter to keep
 * @return	void
 */
function designtracePrintShopfloorJob($db, $user, $job, $resourceId = 0)
{
	global $langs;
	$types = JobStep::getTypes();
	print '<div class="sf-nav"><a href="'.dol_escape_htmltag(designtraceShopfloorUrl(array('resource' => (int) $resourceId))).'">&larr; '.$langs->trans('ShopfloorQueue').'</a>';
	if (designtraceJobRights($user)['read']) {
		print '<a href="'.dol_escape_htmltag(dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $job->id)).'">'.$langs->trans('ShopfloorFullCard').'</a>';
	}
	print '</div>';
	print '<div class="sf-head"><div class="sf-head-title">'.dol_escape_htmltag($job->ref).' <span class="sf-badge">'.dol_escape_htmltag($job->getLibStatut(0)).'</span></div>';
	if ((string) $job->label !== '') {
		print '<div class="sf-head-sub">'.dol_escape_htmltag((string) $job->label).'</div>';
	}
	print '</div>';
	foreach ($job->fetchOutputs() as $output) {
		print '<h2 class="sf-section">'.dol_escape_htmltag($job->getOutputLabel($output, $user)).' <span class="sf-muted">'.$langs->trans('ShopfloorGoodOfQty', designtraceShopfloorQty($output->qty_good), designtraceShopfloorQty($output->qty)).'</span></h2>';
		$waiting = $job->getUnmetDependency($output);
		if ($waiting !== '') {
			print '<div class="sf-waiting">'.$langs->trans('ShopfloorWaitsOn', dol_escape_htmltag($waiting)).'</div>';
		}
		$steps = $job->fetchSteps($output);
		if (!$steps) {
			print '<div class="sf-empty">'.$langs->trans('JobNoStepYet').'</div>';
			continue;
		}
		foreach ($steps as $step) {
			$url = designtraceShopfloorUrl(array('stepid' => (int) $step->id, 'resource' => (int) $resourceId));
			print '<a class="sf-card sf-card-step" href="'.dol_escape_htmltag($url).'">';
			print '<span class="sf-card-title">'.((int) $step->position).'. '.dol_escape_htmltag((string) $step->label).' '.designtraceShopfloorStepBadge($step).'</span>';
			print '<span class="sf-card-meta">'.dol_escape_htmltag($types[(int) $step->type] ?? '');
			$machine = designtraceShopfloorMachineName($db, (int) $step->fk_resource);
			if ($machine !== '') {
				print ' · '.dol_escape_htmltag($machine);
			}
			print ' · '.$langs->trans('ShopfloorGoodOfQty', designtraceShopfloorQty(designtraceShopfloorStepGood($db, (int) $step->id)), designtraceShopfloorQty($output->qty)).'</span>';
			print '</a>';
		}
	}
}
