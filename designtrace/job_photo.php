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
 *	\file       designtrace/job_photo.php
 *	\ingroup    designtrace
 *	\brief      Shows a photo taken on a production job attempt (staff with the job read right)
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
dol_include_once('/designtrace/class/job.class.php');
dol_include_once('/designtrace/class/clientaccess.class.php');

$langs->loadLangs(array('designtrace@designtrace', 'errors'));

$id = GETPOSTINT('id');
$filename = GETPOST('file', 'alphanohtml');


/*
 * Actions
 */

if (!isModEnabled('designtrace') || $user->socid > 0 || !$user->hasRight('designtrace', 'job', 'read')) {
	accessforbidden();
}
$job = new Job($db);
if ($id <= 0 || $job->fetch($id) <= 0) {
	httponly_accessforbidden($langs->trans('ErrorRecordNotFound'), 404);
}
if (!empty($job->entity) && !in_array((string) $job->entity, explode(',', getEntity('job')), true)) {
	accessforbidden();
}
$path = $job->getPhotoPath((string) $filename);
if ($path === '') {
	httponly_accessforbidden($langs->trans('ErrorRecordNotFound'), 404);
}
DesignTraceClientAccess::sendFile($path, basename($path), true);
