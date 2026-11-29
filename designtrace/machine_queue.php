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
 *	\file       designtrace/machine_queue.php
 *	\ingroup    designtrace
 *	\brief      Machine queue board: what each machine runs next across production jobs, put in order by drag and drop
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}
/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */
dol_include_once('/designtrace/lib/designtrace_jobqueue.lib.php');

$langs->loadLangs(array('designtrace@designtrace', 'errors'));

$action = GETPOST('action', 'aZ09');
$resourceId = GETPOSTINT('resource');
$isAjax = (GETPOSTINT('ajax') === 1);

if ($user->socid > 0 || !isModEnabled('designtrace') || !$user->hasRight('designtrace', 'job', 'read')) {
	accessforbidden();
}


/*
 * Actions
 */

$hookmanager->initHooks(array('designtracemachinequeue', 'globalcard'));
$parameters = array('resource' => $resourceId);
$reshook = $hookmanager->executeHooks('doActions', $parameters, $user, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}
if (empty($reshook)) {
	// Drag and drop: the new order of one machine's column (steps may come from another machine)
	if ($action === 'reorder') {
		$steps = GETPOST('steps', 'array');
		$result = DesignTraceJobQueue::reorder($user, GETPOSTINT('target'), is_array($steps) ? $steps : array());
		if ($isAjax) {
			top_httphead('application/json');
			print json_encode(array('ok' => $result > 0, 'error' => $result > 0 ? '' : DesignTraceJobQueue::$error));
			$db->close();
			exit;
		}
		if ($result < 0) {
			setEventMessages(DesignTraceJobQueue::$error, null, 'errors');
		}
		header('Location: '.dol_buildpath('/designtrace/machine_queue.php', 1).($resourceId > 0 ? '?resource='.$resourceId : ''));
		exit;
	}
	// Arrow buttons
	if ($action === 'moveup' || $action === 'movedown') {
		if (DesignTraceJobQueue::move($user, GETPOSTINT('stepid'), $action === 'moveup' ? -1 : 1) < 0) {
			setEventMessages(DesignTraceJobQueue::$error, null, 'errors');
		}
		header('Location: '.dol_buildpath('/designtrace/machine_queue.php', 1).($resourceId > 0 ? '?resource='.$resourceId : ''));
		exit;
	}
}


/*
 * View
 */

$title = $langs->trans('JobMachineQueue');
llxHeader('', $title, '', '', 0, 0, array('/designtrace/js/machinequeue.js'), array('/designtrace/css/machinequeue.css'), '', 'mod-designtrace page-machinequeue');

$morehtmlright = '';
if ($resourceId > 0) {
	$morehtmlright = '<a href="'.dol_escape_htmltag(dol_buildpath('/designtrace/machine_queue.php', 1)).'">'.$langs->trans('JobQueueAllMachines').'</a>';
}
print load_fiche_titre($title, $morehtmlright, 'fa-industry');
print '<div class="opacitymedium paddingbottom">'.$langs->trans('JobQueueHelp').'</div>';
if (!isModEnabled('resource')) {
	print '<div class="warning paddingbottom">'.$langs->trans('JobQueueResourceOff').'</div>';
}
dol_include_once('/designtrace/class/jobcost.class.php');
if (DesignTraceJobCost::isRateFieldMissing($db)) {
	print '<div class="warning paddingbottom">'.$langs->trans('JobRateFieldMissing').'</div>';
}

designtracePrintMachineBoard($db, $user, $resourceId);

llxFooter();
$db->close();
