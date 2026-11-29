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
 *	\file       designtrace/job_template_list.php
 *	\ingroup    designtrace
 *	\brief      Route templates of production jobs: list, steps, switch off, delete (made from a job output's route)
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
 * @var Translate $langs
 * @var User $user
 */
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/designtrace/class/jobroute.class.php');

$langs->loadLangs(array('designtrace@designtrace'));

if ($user->socid > 0 || !isModEnabled('designtrace') || !$user->hasRight('designtrace', 'job', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('designtrace', 'job', 'write');
$action = GETPOST('action', 'aZ09');
$templateid = GETPOSTINT('templateid');

/*
 * Actions
 */

if ($canwrite && $templateid > 0) {
	if ($action == 'setactive') {
		DesignTraceJobRoute::setTemplateActive($db, $templateid, GETPOSTINT('active'));
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
	if ($action == 'confirm_delete' && GETPOST('confirm', 'alpha') == 'yes') {
		if (DesignTraceJobRoute::deleteTemplate($db, $templateid)) {
			setEventMessages($langs->trans('RecordDeleted'), null, 'mesgs');
		} else {
			setEventMessages($db->lasterror() ?: $langs->trans('Error'), null, 'errors');
		}
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
}

/*
 * View
 */

$form = new Form($db);
llxHeader('', $langs->trans('JobTemplates'), '', '', 0, 0, '', '', '', 'mod-designtrace page-list');
if ($action == 'delete' && $canwrite && $templateid > 0) {
	print $form->formconfirm($_SERVER['PHP_SELF'].'?templateid='.$templateid, $langs->trans('Delete'), $langs->trans('ConfirmJobTemplateDelete'), 'confirm_delete', '', 0, 1);
}
print load_fiche_titre($langs->trans('JobTemplates'), '', 'fa-route');
print '<div class="opacitymedium">'.$langs->trans('JobTemplatesHelp').'</div><br>';

$types = JobStep::getTypes();
$products = array();
print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Label').'</td><td>'.$langs->trans('JobSteps').'</td><td class="center">'.$langs->trans('Status').'</td><td></td></tr>';
$templates = DesignTraceJobRoute::fetchTemplates($db, false);
foreach ($templates as $t) {
	print '<tr class="oddeven"><td class="tdoverflowmax200"><strong>'.dol_escape_htmltag($t['label']).'</strong></td><td>';
	foreach (DesignTraceJobRoute::fetchTemplateSteps($db, $t['id']) as $i => $step) {
		print ($i ? ' → ' : '').dol_escape_htmltag($step['label']).' <span class="opacitymedium">('.dol_escape_htmltag($types[$step['type']] ?? '').($step['planned_minutes'] !== null ? ', '.$step['planned_minutes'].' min' : '').')</span>';
		foreach ($step['materials'] as $m) {
			if (!isset($products[$m['fk_product']])) {
				$products[$m['fk_product']] = new Product($db);
				$products[$m['fk_product']]->fetch($m['fk_product']);
			}
			print ' <span class="badge badge-secondary">'.dol_escape_htmltag($products[$m['fk_product']]->ref).' × '.price2num($m['qty_planned']).'</span>';
		}
	}
	print '</td><td class="center">';
	if ($canwrite) {
		print '<a href="'.$_SERVER['PHP_SELF'].'?action=setactive&templateid='.$t['id'].'&active='.($t['active'] ? 0 : 1).'&token='.newToken().'">'.($t['active'] ? img_picto($langs->trans('Activated'), 'switch_on') : img_picto($langs->trans('Disabled'), 'switch_off')).'</a>';
	} else {
		print $t['active'] ? $langs->trans('Enabled') : $langs->trans('Disabled');
	}
	print '</td><td class="right">';
	if ($canwrite) {
		print '<a href="'.$_SERVER['PHP_SELF'].'?action=delete&templateid='.$t['id'].'&token='.newToken().'">'.img_delete().'</a>';
	}
	print '</td></tr>';
}
if (!$templates) {
	print '<tr><td colspan="4"><span class="opacitymedium">'.$langs->trans('JobNoTemplateYet').'</span></td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
