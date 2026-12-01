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
 *	\file       designtrace/job_card.php
 *	\ingroup    designtrace
 *	\brief      Card of a production job: fields, workflow, outputs with their routes, materials and attempts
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
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formcompany.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formprojet.class.php';
dol_include_once('/designtrace/class/job.class.php');
dol_include_once('/designtrace/lib/designtrace_job.lib.php');

$langs->loadLangs(array('designtrace@designtrace', 'orders', 'other'));

$id = GETPOSTINT('id');
$ref = GETPOST('ref', 'alpha');
$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$cancel = GETPOST('cancel');
$backtopage = GETPOST('backtopage', 'alpha');
$backtopageforcancel = GETPOST('backtopageforcancel', 'alpha');

$object = new Job($db);
$extrafields = new ExtraFields($db);
$hookmanager->initHooks(array('jobcard', 'globalcard'));

if (empty($action) && empty($id) && empty($ref)) {
	$action = 'view';
}

include DOL_DOCUMENT_ROOT.'/core/actions_fetchobject.inc.php'; // Must be 'include', not 'include_once'

$rights = designtraceJobRights($user);
$permissiontoread = $rights['read'];
$permissiontoadd = $rights['write'];	// Used by actions_addupdatedelete.inc.php
$permissiontodelete = (($rights['delete'] || $rights['write']) && isset($object->status) && (int) $object->status === Job::STATUS_DRAFT);
$permissionnote = $rights['write'];

if ($user->socid > 0 || !isModEnabled('designtrace') || !$permissiontoread) {
	accessforbidden();
}
// A job of another company (multicompany: the entity is only fetched when the module is on)
if (!empty($object->id) && !empty($object->entity) && !in_array((string) $object->entity, explode(',', getEntity('job')), true)) {
	accessforbidden();
}
// Fields only for some job types: hidden on the form, cleared by Job::create()
if ($action == 'create' || $action == 'add') {
	$object->job_type = GETPOSTINT('job_type') ?: Job::TYPE_ORDER;
	if (GETPOSTINT('fk_commande') > 0 && !GETPOSTISSET('job_type')) {
		$object->job_type = Job::TYPE_ORDER;
	}
}
// Only the job's own fields are edited here, and only while it is not done
if ($action == 'edit' || $action == 'update') {
	if (!$object->canEdit()) {
		$action = '';
	}
	foreach (array('job_type', 'fk_commande', 'fk_propal', 'fk_ticket', 'fk_soc') as $key) {
		$object->fields[$key]['noteditable'] = 1;
	}
}


/*
 * Actions
 */

$parameters = array();
$reshook = $hookmanager->executeHooks('doActions', $parameters, $object, $action);
if ($reshook < 0) {
	setEventMessages($hookmanager->error, $hookmanager->errors, 'errors');
}

if (empty($reshook)) {
	$backurlforlist = dol_buildpath('/designtrace/job_list.php', 1);
	if (empty($backtopage) || ($cancel && empty($id))) {
		if (empty($id) && (($action != 'add' && $action != 'create') || $cancel)) {
			$backtopage = $backurlforlist;
		} else {
			$backtopage = dol_buildpath('/designtrace/job_card.php', 1).'?id='.((!empty($id) && $id > 0) ? $id : '__ID__');
		}
	}
	$triggermodname = 'DESIGNTRACE_JOB_MODIFY';

	// Workflow, outputs, steps, materials, attempts (each redirects back to the card)
	$action = designtraceDoJobActions($action, $object, $user);

	// Copy a past job's outputs and routes (by ref)
	if ($action == 'add' && trim(GETPOST('copy_from_ref', 'alphanohtml')) !== '') {
		$sourcejob = new Job($db);
		if ($sourcejob->fetch(0, trim(GETPOST('copy_from_ref', 'alphanohtml'))) > 0) {
			$object->copy_from_job = $sourcejob->id;
		} else {
			setEventMessages($langs->trans('ErrorJobRefNotFound', GETPOST('copy_from_ref', 'alphanohtml')), null, 'errors');
			$action = 'create';
		}
	}

	// From a revision card: that revision becomes the first output
	if ($action == 'add' && GETPOSTINT('fromrevision') > 0) {
		$object->create_from_revision = GETPOSTINT('fromrevision');
	}

	// Generic add, update, delete only: the job's workflow is its own (above)
	if (in_array($action, array('add', 'update', 'confirm_delete', 'cancel'), true) || $cancel) {
		include DOL_DOCUMENT_ROOT.'/core/actions_addupdatedelete.inc.php';
	}
}


/*
 * View
 */

$form = new Form($db);
$title = ($action == 'create' ? $langs->trans('NewObject', $langs->transnoentitiesnoconv('Job')) : $langs->trans('Job'));
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-designtrace page-card');

if ($action == 'create') {
	if (!$permissiontoadd) {
		accessforbidden('NotEnoughPermissions', 0, 1);
	}
	print load_fiche_titre($title, '', $object->picto);
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="add">';
	if (GETPOSTINT('fromrevision') > 0) {
		$fromrev = new ComponentRevision($db);
		if ($fromrev->fetch(GETPOSTINT('fromrevision')) > 0) {
			print '<input type="hidden" name="fromrevision" value="'.((int) $fromrev->id).'">';
			print info_admin($langs->trans('JobCreateFromRevisionInfo', $fromrev->ref), 0, 0, 'info');
		}
	}
	if ($backtopage) {
		print '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($backtopage).'">';
	}
	print dol_get_fiche_head(array(), '');
	print '<table class="border centpercent tableforfieldcreate">'."\n";
	include DOL_DOCUMENT_ROOT.'/core/tpl/commonfields_add.tpl.php';
	print '<tr><td>'.$form->textwithpicto($langs->trans('JobCopyFromJob'), $langs->trans('JobCopyFromJobHelp')).'</td><td><input type="text" class="flat minwidth150" name="copy_from_ref" value="'.dol_escape_htmltag(GETPOST('copy_from_ref', 'alphanohtml')).'" placeholder="JOB-0001"></td></tr>';
	print '</table>';
	print '<div class="opacitymedium">'.$langs->trans('JobCreateHelp').'</div>';
	print dol_get_fiche_end();
	print $form->buttonsSaveCancel('Create');
	print '</form>';
}

if (($id || $ref) && $action == 'edit') {
	print load_fiche_titre($langs->trans('Job'), '', $object->picto);
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="update">';
	print '<input type="hidden" name="id" value="'.((int) $object->id).'">';
	print dol_get_fiche_head();
	print '<table class="border centpercent tableforfieldedit">'."\n";
	include DOL_DOCUMENT_ROOT.'/core/tpl/commonfields_edit.tpl.php';
	print '</table>';
	print dol_get_fiche_end();
	print $form->buttonsSaveCancel();
	print '</form>';
}

if ($object->id > 0 && $action != 'edit' && $action != 'create') {
	print designtraceJobFormConfirm($action, $object, $form);

	print dol_get_fiche_head(jobPrepareHead($object), 'card', $langs->trans('Job'), -1, $object->picto, 0, '', '', 0, '', 0);
	$linkback = '<a href="'.dol_buildpath('/designtrace/job_list.php', 1).'?restore_lastsearch_values=1">'.$langs->trans('BackToList').'</a>';
	$morehtmlref = '<div class="refidno">'.dol_escape_htmltag((string) $object->label).'</div>';
	dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref', $morehtmlref);

	print '<div class="fichecenter"><div class="fichehalfleft"><div class="underbanner clearboth"></div>';
	print '<table class="border centpercent tableforfield">'."\n";
	$keyforbreak = 'billable';
	unset($object->fields['label']);	// In the banner
	include DOL_DOCUMENT_ROOT.'/core/tpl/commonfields_view.tpl.php';
	print '</table></div></div>';
	print '<div class="clearboth"></div>';
	print dol_get_fiche_end();

	print '<div class="tabsAction">'.designtraceJobButtons($object, $user).'</div>';

	designtracePrintJobAttachOrder($object, $user, $form);
	designtracePrintJobOutputs($object, $form, $user);
	designtracePrintJobCost($object, $user);	// Drafts too: the planned machine time charge before starting
}

llxFooter();
$db->close();
