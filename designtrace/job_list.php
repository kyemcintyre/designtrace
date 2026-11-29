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
 *	\file       designtrace/job_list.php
 *	\ingroup    designtrace
 *	\brief      List of production jobs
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
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
dol_include_once('/designtrace/class/job.class.php');

$langs->loadLangs(array('designtrace@designtrace', 'orders', 'companies'));

if ($user->socid > 0 || !isModEnabled('designtrace') || !$user->hasRight('designtrace', 'job', 'read')) {
	accessforbidden();
}

$limit = GETPOSTINT('limit') ?: $conf->liste_limit;
$page = max(0, GETPOSTISSET('pageplusone') ? (GETPOSTINT('pageplusone') - 1) : GETPOSTINT('page'));
$offset = $limit * $page;
$sortfield = GETPOST('sortfield', 'aZ09comma') ?: 't.date_creation';
$sortorder = GETPOST('sortorder', 'aZ09comma') ?: 'DESC';
if (!in_array($sortfield, array('t.ref', 't.label', 't.job_type', 's.nom', 't.status', 't.date_creation', 't.date_ready'), true)) {
	$sortfield = 't.date_creation';
}

if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	$_GET = $_POST = array();
}
$search_ref = GETPOST('search_ref', 'alpha');
$search_label = GETPOST('search_label', 'alpha');
$search_soc = GETPOST('search_soc', 'alpha');
$search_type = GETPOST('search_type', 'intcomma');
$search_status = GETPOST('search_status', 'alpha');
if (!GETPOSTISSET('search_status')) {
	$search_status = 'open';
}

$object = new Job($db);
$types = $object->fields['job_type']['arrayofkeyval'];
$statuses = array(
	'open' => $langs->trans('JobOpenJobs'),
	Job::STATUS_DRAFT => $langs->trans('Draft'),
	Job::STATUS_READY => $langs->trans('JobReady'),
	Job::STATUS_INPROGRESS => $langs->trans('JobInProgress'),
	Job::STATUS_DONE => $langs->trans('JobDone'),
	Job::STATUS_CLOSED => $langs->trans('JobClosed'),
	Job::STATUS_CANCELED => $langs->trans('Canceled'),
);

$p = $db->prefix();
$sql = "SELECT t.rowid, t.ref, t.label, t.job_type, t.fk_soc, t.fk_commande, t.status, t.date_creation, t.date_ready, s.nom as socname, c.ref as orderref,";
$sql .= " (SELECT COUNT(o.rowid) FROM ".$p."designtrace_joboutput as o WHERE o.fk_job = t.rowid) as nboutputs,";
$sql .= " (SELECT COUNT(o.rowid) FROM ".$p."designtrace_joboutput as o WHERE o.fk_job = t.rowid AND o.qty_good >= o.qty) as nbcomplete";
$sql .= " FROM ".$p."designtrace_job as t";
$sql .= " LEFT JOIN ".$p."societe as s ON s.rowid = t.fk_soc";
$sql .= " LEFT JOIN ".$p."commande as c ON c.rowid = t.fk_commande";
$sql .= " WHERE t.entity IN (".getEntity('job').")";
if ($search_ref !== '') {
	$sql .= natural_search('t.ref', $search_ref);
}
if ($search_label !== '') {
	$sql .= natural_search('t.label', $search_label);
}
if ($search_soc !== '') {
	$sql .= natural_search('s.nom', $search_soc);
}
if ($search_type !== '' && (int) $search_type > 0) {
	$sql .= " AND t.job_type = ".((int) $search_type);
}
if ($search_status === 'open') {
	$sql .= " AND t.status IN (".Job::STATUS_DRAFT.", ".Job::STATUS_READY.", ".Job::STATUS_INPROGRESS.", ".Job::STATUS_DONE.")";
} elseif ($search_status !== '' && $search_status !== '-1') {
	$sql .= " AND t.status = ".((int) $search_status);
}
$nbtotalofrecords = 0;
$resql = $db->query("SELECT COUNT(*) as nb FROM (".$sql.") as x");
if ($resql && ($obj = $db->fetch_object($resql))) {
	$nbtotalofrecords = (int) $obj->nb;
}
$sql .= $db->order($sortfield, $sortorder).$db->plimit($limit + 1, $offset);
$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	exit;
}
$num = $db->num_rows($resql);

/*
 * View
 */

$form = new Form($db);
llxHeader('', $langs->trans('Jobs'), '', '', 0, 0, '', '', '', 'mod-designtrace page-list');

$param = '&search_ref='.urlencode($search_ref).'&search_label='.urlencode($search_label).'&search_soc='.urlencode($search_soc).'&search_type='.urlencode((string) $search_type).'&search_status='.urlencode((string) $search_status);
if ($limit != $conf->liste_limit) {
	$param .= '&limit='.((int) $limit);
}
$newbutton = dolGetButtonTitle($langs->trans('New'), '', 'fa fa-plus-circle', dol_buildpath('/designtrace/job_card.php', 1).'?action=create', '', $user->hasRight('designtrace', 'job', 'write'));

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="sortfield" value="'.dol_escape_htmltag($sortfield).'">';
print '<input type="hidden" name="sortorder" value="'.dol_escape_htmltag($sortorder).'">';
print_barre_liste($langs->trans('Jobs'), $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, '', $num, $nbtotalofrecords, $object->picto, 0, $newbutton, '', $limit, 0, 0, 1);

print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste">';
print '<tr class="liste_titre_filter">';
print '<td class="liste_titre"><input type="text" class="flat maxwidth100" name="search_ref" value="'.dol_escape_htmltag($search_ref).'"></td>';
print '<td class="liste_titre"><input type="text" class="flat maxwidth150" name="search_label" value="'.dol_escape_htmltag($search_label).'"></td>';
print '<td class="liste_titre">'.$form->selectarray('search_type', $types, $search_type, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150').'</td>';
print '<td class="liste_titre"><input type="text" class="flat maxwidth150" name="search_soc" value="'.dol_escape_htmltag($search_soc).'"></td>';
print '<td class="liste_titre"></td><td class="liste_titre"></td><td class="liste_titre"></td>';
print '<td class="liste_titre center">'.$form->selectarray('search_status', $statuses, $search_status, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150').'</td>';
print '<td class="liste_titre center">'.$form->showFilterButtons().'</td>';
print '</tr>';

print '<tr class="liste_titre">';
print_liste_field_titre('Ref', $_SERVER['PHP_SELF'], 't.ref', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Label', $_SERVER['PHP_SELF'], 't.label', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('JobType', $_SERVER['PHP_SELF'], 't.job_type', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('ThirdParty', $_SERVER['PHP_SELF'], 's.nom', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('JobCustomerOrder', $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('JobOutputs', $_SERVER['PHP_SELF'], '', '', $param, '', $sortfield, $sortorder, 'center ');
print_liste_field_titre('DateCreation', $_SERVER['PHP_SELF'], 't.date_creation', '', $param, '', $sortfield, $sortorder, 'center ');
print_liste_field_titre('Status', $_SERVER['PHP_SELF'], 't.status', '', $param, '', $sortfield, $sortorder, 'center ');
print_liste_field_titre('');
print '</tr>';

$soc = new Societe($db);
$order = new Commande($db);
$i = 0;
while ($i < min($num, $limit) && ($obj = $db->fetch_object($resql))) {
	$object->id = (int) $obj->rowid;
	$object->ref = $obj->ref;
	$object->label = $obj->label;
	$object->status = (int) $obj->status;
	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.$object->getNomUrl(1).'</td>';
	print '<td class="tdoverflowmax200">'.dol_escape_htmltag((string) $obj->label).'</td>';
	print '<td>'.dol_escape_htmltag($types[(int) $obj->job_type] ?? '').'</td>';
	print '<td class="tdoverflowmax150">';
	if ($obj->fk_soc) {
		$soc->id = (int) $obj->fk_soc;
		$soc->name = (string) $obj->socname;
		print $soc->getNomUrl(1);
	}
	print '</td><td class="nowraponall">';
	if ($obj->fk_commande) {
		$order->id = (int) $obj->fk_commande;
		$order->ref = (string) $obj->orderref;
		print $order->getNomUrl(1);
	}
	print '</td>';
	print '<td class="center">'.((int) $obj->nbcomplete).' / '.((int) $obj->nboutputs).'</td>';
	print '<td class="center nowraponall">'.dol_print_date($db->jdate($obj->date_creation), 'day').'</td>';
	print '<td class="center">'.$object->getLibStatut(5).'</td>';
	print '<td></td>';
	print '</tr>';
	$i++;
}
if ($num == 0) {
	print '<tr><td colspan="9"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
}
print '</table></div></form>';

llxFooter();
$db->close();
