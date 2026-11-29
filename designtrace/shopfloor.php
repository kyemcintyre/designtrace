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
 *	\file       designtrace/shopfloor.php
 *	\ingroup    designtrace
 *	\brief      Shop floor page for a phone: queue of steps to do, a step with big buttons and the attempt form, a job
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
dol_include_once('/designtrace/lib/designtrace_shopfloor.lib.php');

$langs->loadLangs(array('designtrace@designtrace', 'errors', 'other'));

$action = GETPOST('action', 'aZ09');
$stepid = GETPOSTINT('stepid');
$id = GETPOSTINT('id');
$resourceId = GETPOSTINT('resource');

$rights = designtraceJobRights($user);
if ($user->socid > 0 || !isModEnabled('designtrace') || !$rights['read']) {
	accessforbidden();
}


/*
 * Actions
 */

$hookmanager->initHooks(array('designtraceshopfloor', 'globalcard'));
$parameters = array('stepid' => $stepid, 'id' => $id, 'resource' => $resourceId);
$reshook = $hookmanager->executeHooks('doActions', $parameters, $user, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}
if (empty($reshook)) {
	$action = designtraceDoShopfloorActions($action, $db, $user, $resourceId);
}


/*
 * View
 */

$loaded = null;
$job = null;
if ($stepid > 0) {
	$loaded = designtraceShopfloorLoadStep($db, $stepid);
} elseif ($id > 0) {
	$job = new Job($db);
	if ($job->fetch($id) <= 0 || (!empty($job->entity) && !in_array((string) $job->entity, explode(',', getEntity('job')), true))) {
		$job = null;
	}
}
if (($stepid > 0 && !$loaded) || ($id > 0 && !$job)) {
	setEventMessages($langs->trans('ErrorRecordNotFound'), null, 'errors');
}

$title = $langs->trans('Shopfloor');
top_htmlhead('', $title, 0, 0, array('/designtrace/js/shopfloor.js'), array('/designtrace/css/shopfloor.css'));
print '<body class="sf-body">'."\n";
print '<div class="sf-top"><a class="sf-top-title" href="'.dol_escape_htmltag(designtraceShopfloorUrl(array('resource' => $resourceId))).'">'.$langs->trans('Shopfloor').'</a>';
print '<span class="sf-top-links"><a href="'.dol_escape_htmltag(dol_buildpath('/designtrace/job_list.php', 1)).'">'.$langs->trans('Jobs').'</a>';
print '<a href="'.dol_escape_htmltag(DOL_URL_ROOT.'/index.php').'">'.$langs->trans('ShopfloorDesktop').'</a></span></div>';
print '<div class="sf-main">';
designtracePrintShopfloorMessages();

if ($loaded) {
	designtracePrintShopfloorStep($db, $user, $loaded['job'], $loaded['output'], $loaded['step'], $resourceId);
} elseif ($job) {
	designtracePrintShopfloorJob($db, $user, $job, $resourceId);
} else {
	designtracePrintShopfloorQueue($db, $user, $resourceId);
}

print '</div>'."\n";
print '</body></html>'."\n";

$db->close();
