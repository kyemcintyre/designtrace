<?php
/* Copyright (C) 2004-2017  Laurent Destailleur     <eldy@users.sourceforge.net>
 * Copyright (C) 2024       Frédéric France         <frederic.france@free.fr>
 * Copyright (C) 2026		Kye McIntyre
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    designtrace/admin/setup.php
 * \ingroup designtrace
 * \brief   DesignTrace setup page.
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

// Libraries
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once '../lib/designtrace.lib.php';
//require_once "../class/myclass.class.php";

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var HookManager $hookmanager
 * @var Translate $langs
 * @var User $user
 */

// Translations
$langs->loadLangs(array("admin", "designtrace@designtrace"));

// Initialize a technical object to manage hooks of page. Note that conf->hooks_modules contains an array of hook context
/** @var HookManager $hookmanager */
$hookmanager->initHooks(array('designtracesetup', 'globalsetup'));

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');
$modulepart = GETPOST('modulepart', 'aZ09');	// Used by actions_setmoduleoptions.inc.php

$value = GETPOST('value', 'alpha');
$label = GETPOST('label', 'alpha');
$scandir = GETPOST('scan_dir', 'alpha');
$type = 'design';

$error = 0;
$setupnotempty = 0;

// Access control
if (!$user->admin) {
	accessforbidden();
}


// Set this to 1 to use the factory to manage constants. Warning, the generated module will be compatible with version v15+ only
$useFormSetup = 1;

if (!class_exists('FormSetup')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
}
$formSetup = new FormSetup($db);

// Enter here all parameters in your setup page
dol_include_once('/designtrace/class/revisionfile.class.php');
dol_include_once('/designtrace/class/clientaccess.class.php');

// Revision files
$formSetup->newItem('RevisionFilesSetup')->setAsTitle();

foreach (array('SOURCE' => RevisionFile::DEFAULT_EXT_SOURCE, 'PRESENTATION' => RevisionFile::DEFAULT_EXT_PRESENTATION, 'PRODUCTION' => RevisionFile::DEFAULT_EXT_PRODUCTION) as $role => $default) {
	$item = $formSetup->newItem('DESIGNTRACE_ROLE_EXT_'.$role);
	$item->defaultFieldValue = $default;
	$item->fieldAttr['placeholder'] = $default;
	$item->helpText = $langs->trans('DESIGNTRACE_ROLE_EXT_'.$role.'Tooltip', $default);
	$item->cssClass = 'minwidth500';
}

// These two are on by default: their constants store "off" and the switches are reversed, so an
// unset constant (switching off deletes it) still means on
$item = $formSetup->newItem('DESIGNTRACE_3MF_NO_DETECT')->setAsYesNo();
$item->fieldParams['revertonoff'] = 1;
$item->helpText = $langs->trans('DESIGNTRACE_3MF_NO_DETECTTooltip');

$item = $formSetup->newItem('DESIGNTRACE_FILE_NO_PREFIX')->setAsYesNo();
$item->fieldParams['revertonoff'] = 1;
$item->helpText = $langs->trans('DESIGNTRACE_FILE_NO_PREFIXTooltip');

$formSetup->newItem('DESIGNTRACE_RELEASE_REQUIRES_SOURCE')->setAsYesNo();

// Change orders: off by default, for shops that need ISO 9001-style control
$item = $formSetup->newItem('DESIGNTRACE_RELEASE_REQUIRES_ECO')->setAsYesNo();
$item->helpText = $langs->trans('DESIGNTRACE_RELEASE_REQUIRES_ECOTooltip');

// Design-only orders: off by default, as closing an order is otherwise always done by hand or by shipments
$item = $formSetup->newItem('DESIGNTRACE_CLOSE_PAID_DESIGN_ORDERS')->setAsYesNo();
$item->helpText = $langs->trans('DESIGNTRACE_CLOSE_PAID_DESIGN_ORDERSTooltip');

// Revision credits: defaults for a new design with a customer, and the two CAD rates (Dolibarr services, price per hour)
$formSetup->newItem('RevisionCreditsSetup')->setAsTitle();
$item = $formSetup->newItem('DESIGNTRACE_CREDITS_DEFAULT_TIER')->setAsSelect(array('0' => $langs->trans('CreditTierNone'), '1' => $langs->trans('CreditTierHobby'), '2' => $langs->trans('CreditTierCommercial')));
$item->helpText = $langs->trans('DESIGNTRACE_CREDITS_DEFAULT_TIERTooltip');
foreach (array('DESIGNTRACE_CREDITS_DEFAULT_HOBBY', 'DESIGNTRACE_CREDITS_DEFAULT_COMMERCIAL') as $key) {
	$item = $formSetup->newItem($key);
	$item->fieldAttr['placeholder'] = '0';
	$item->helpText = $langs->trans($key.'Tooltip');
}
$item = $formSetup->newItem('DESIGNTRACE_CREDITS_DEFAULT_MONTHS')->setAsSelect(array('0' => $langs->trans('CreditNeverExpires'), '1' => '1', '3' => '3', '6' => '6', '12' => '12'));
$item->helpText = $langs->trans('DESIGNTRACE_CREDITS_DEFAULT_MONTHSTooltip');
foreach (array('DESIGNTRACE_CREDIT_RATE_PRODUCT_1', 'DESIGNTRACE_CREDIT_RATE_PRODUCT_2') as $key) {
	$item = $formSetup->newItem($key);
	$item->helpText = $langs->trans($key.'Tooltip');
}

// Production jobs: labour and pricing of the estimate
$formSetup->newItem('JobPricingSetup')->setAsTitle();
dol_include_once('/designtrace/lib/designtrace_job.lib.php');
foreach (array('DESIGNTRACE_LABOUR_SERVICE', 'DESIGNTRACE_LABOUR_RATE', 'DESIGNTRACE_JOB_MARKUP') as $key) {
	$item = $formSetup->newItem($key);
	$item->helpText = $langs->trans($key.'Tooltip');
	if ($key === 'DESIGNTRACE_LABOUR_SERVICE') {
		$item->setAsSelect(array('' => '') + designtraceLabourServiceOptions($db));
	} else {
		$item->fieldAttr['placeholder'] = '0';
		$item->cssClass = 'maxwidth100';
	}
}

// Server limit: smallest of upload_max_filesize and post_max_size
$phplimit = 0;
foreach (array('upload_max_filesize', 'post_max_size') as $inikey) {
	$bytes = RevisionFile::iniSizeToBytes((string) ini_get($inikey));
	if ($bytes > 0) {
		$phplimit = ($phplimit > 0 ? min($phplimit, $bytes) : $bytes);
	}
}
$item = $formSetup->newItem('DESIGNTRACE_MAX_UPLOAD_MB');
$item->fieldAttr['placeholder'] = (string) floor($phplimit / 1024 / 1024);
$item->fieldAttr['type'] = 'number';
$item->fieldAttr['min'] = '1';
$item->helpText = $langs->trans('DESIGNTRACE_MAX_UPLOAD_MBTooltip', RevisionFile::formatSize($phplimit));
$item->cssClass = 'maxwidth100';

// File storage: revision files on the local disk (default) or in an S3 bucket, chosen per file
dol_include_once('/designtrace/class/storage.class.php');
$formSetup->newItem('FileStorageSetup')->setAsTitle();
$item = $formSetup->newItem('DESIGNTRACE_STORAGE_DEFAULT')->setAsSelect(DesignTraceStorage::getLocations());
$item->defaultFieldValue = DesignTraceStorage::LOCAL;
$item->helpText = $langs->trans('DESIGNTRACE_STORAGE_DEFAULTTooltip');
$item = $formSetup->newItem('DESIGNTRACE_S3_ENDPOINT');
$item->fieldAttr['placeholder'] = 'https://s3.ap-southeast-2.amazonaws.com';
$item->helpText = $langs->trans('DESIGNTRACE_S3_ENDPOINTTooltip');
$item->cssClass = 'minwidth400';
$item = $formSetup->newItem('DESIGNTRACE_S3_REGION');
$item->fieldAttr['placeholder'] = 'us-east-1';
$item->helpText = $langs->trans('DESIGNTRACE_S3_REGIONTooltip');
$formSetup->newItem('DESIGNTRACE_S3_BUCKET');
$item = $formSetup->newItem('DESIGNTRACE_S3_PREFIX');
$item->fieldAttr['placeholder'] = 'designtrace';
$item->helpText = $langs->trans('DESIGNTRACE_S3_PREFIXTooltip');
// Names ending in _KEY are stored encrypted by Dolibarr
$item = $formSetup->newItem('DESIGNTRACE_S3_ACCESS_KEY');
$item->cssClass = 'minwidth300';
$item = $formSetup->newItem('DESIGNTRACE_S3_SECRET_KEY')->setAsGenericPassword();
$item->cssClass = 'minwidth300';
$item = $formSetup->newItem('DESIGNTRACE_S3_VIRTUAL_HOST')->setAsYesNo();
$item->helpText = $langs->trans('DESIGNTRACE_S3_VIRTUAL_HOSTTooltip');
$item = $formSetup->newItem('DESIGNTRACE_S3_LOCAL_NETWORK')->setAsYesNo();
$item->helpText = $langs->trans('DESIGNTRACE_S3_LOCAL_NETWORKTooltip');
$item = $formSetup->newItem('DESIGNTRACE_S3_CACHE_HOURS');
$item->fieldAttr['placeholder'] = (string) DesignTraceStorage::DEFAULT_CACHE_HOURS;
$item->fieldAttr['type'] = 'number';
$item->fieldAttr['min'] = '0';
$item->helpText = $langs->trans('DESIGNTRACE_S3_CACHE_HOURSTooltip', DesignTraceStorage::DEFAULT_CACHE_HOURS);
$item->cssClass = 'maxwidth100';

// Customer access
$formSetup->newItem('ClientAccessSetup')->setAsTitle();

// On by default, stored negated like the switches above
$item = $formSetup->newItem('DESIGNTRACE_WEBPORTAL_HIDE')->setAsYesNo();
$item->fieldParams['revertonoff'] = 1;
$item->helpText = $langs->trans('DESIGNTRACE_WEBPORTAL_HIDETooltip');

$item = $formSetup->newItem('DESIGNTRACE_LINK_TTL');
$item->fieldAttr['placeholder'] = (string) DesignTraceClientAccess::DEFAULT_LINK_TTL;
$item->fieldAttr['type'] = 'number';
$item->fieldAttr['min'] = '10';
$item->helpText = $langs->trans('DESIGNTRACE_LINK_TTLTooltip', DesignTraceClientAccess::DEFAULT_LINK_TTL);
$item->cssClass = 'maxwidth100';

// Sites whose 3D viewer may fetch view links from the browser (CORS)
$item = $formSetup->newItem('DESIGNTRACE_VIEWER_ORIGINS');
$item->fieldAttr['placeholder'] = 'https://example.com';
$item->helpText = $langs->trans('DESIGNTRACE_VIEWER_ORIGINSTooltip');
$item->cssClass = 'minwidth300';

// What a customer's change request on a proof opens (ticket by default)
$item = $formSetup->newItem('DESIGNTRACE_PROOF_CHANGES_ACTION')->setAsSelect(array(
	'ticket' => $langs->trans('ProofChangesActionTicket'),
	'eco' => $langs->trans('ProofChangesActionEco'),
	'none' => $langs->trans('ProofChangesActionNone'),
));
$item->defaultFieldValue = 'ticket';
$item->helpText = $langs->trans('DESIGNTRACE_PROOF_CHANGES_ACTIONTooltip');

// End of definition of parameters


$setupnotempty += count($formSetup->items);


$dirmodels = array_merge(array('/'), (array) $conf->modules_parts['models']);

$moduledir = 'designtrace';
$myTmpObjects = array();
// TODO Scan list of objects to fill this array
$myTmpObjects['design'] = array('label' => 'Design', 'includerefgeneration' => 1, 'includedocgeneration' => 0, 'class' => 'Design');
$myTmpObjects['component'] = array('label' => 'Component', 'includerefgeneration' => 1, 'includedocgeneration' => 0, 'class' => 'Component');
$myTmpObjects['changeorder'] = array('label' => 'ChangeOrder', 'includerefgeneration' => 1, 'includedocgeneration' => 0, 'class' => 'ChangeOrder');
$myTmpObjects['job'] = array('label' => 'Job', 'includerefgeneration' => 1, 'includedocgeneration' => 0, 'class' => 'Job');

$tmpobjectkey = GETPOST('object', 'aZ09');
if ($tmpobjectkey && !array_key_exists($tmpobjectkey, $myTmpObjects)) {
	accessforbidden('Bad value for object. Hack attempt ?');
}


/*
 * Actions
 */

// For retrocompatibility Dolibarr < 15.0
if (versioncompare(explode('.', DOL_VERSION), array(15)) < 0 && $action == 'update' && !empty($user->admin)) {
	$formSetup->saveConfFromPost();
}

include DOL_DOCUMENT_ROOT.'/core/actions_setmoduleoptions.inc.php';

if ($action == 'updateMask') {
	$maskconst = GETPOST('maskconst', 'aZ09');
	$maskvalue = GETPOST('maskvalue', 'alpha');

	if ($maskconst && preg_match('/_MASK$/', $maskconst)) {
		$res = dolibarr_set_const($db, $maskconst, $maskvalue, 'chaine', 0, '', $conf->entity);
		if (!($res > 0)) {
			$error++;
		}
	}

	if (!$error) {
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
} elseif ($action == 'specimen' && $tmpobjectkey) {
	$modele = GETPOST('module', 'alpha');

	$className = $myTmpObjects[$tmpobjectkey]['class'];
	$tmpobject = new $className($db);
	'@phan-var-force Design $tmpobject';
	$tmpobject->initAsSpecimen();

	// Search template files
	$file = '';
	$className = '';
	$dirmodels = array_merge(array('/'), (array) $conf->modules_parts['models']);
	foreach ($dirmodels as $reldir) {
		$file = dol_buildpath($reldir."core/modules/designtrace/doc/pdf_".$modele."_".strtolower($tmpobjectkey).".modules.php", 0);
		if (file_exists($file)) {
			$className = "pdf_".$modele."_".strtolower($tmpobjectkey);
			break;
		}
	}

	if ($className !== '') {
		require_once $file;

		$module = new $className($db);
		'@phan-var-force ModelePDFDesign $module';

		'@phan-var-force ModelePDFDesign $module';

		if ($module->write_file($tmpobject, $langs) > 0) {
			header("Location: ".DOL_URL_ROOT."/document.php?modulepart=designtrace-".strtolower($tmpobjectkey)."&file=SPECIMEN.pdf");
			exit;
		} else {
			setEventMessages($module->error, null, 'errors');
			dol_syslog($module->error, LOG_ERR);
		}
	} else {
		setEventMessages($langs->trans("ErrorModuleNotFound"), null, 'errors');
		dol_syslog($langs->trans("ErrorModuleNotFound"), LOG_ERR);
	}
} elseif ($action == 'setmod') {
	// TODO Check if numbering module chosen can be activated by calling method canBeActivated
	if (!empty($tmpobjectkey)) {
		$constforval = 'DESIGNTRACE_'.strtoupper($tmpobjectkey)."_ADDON";
		dolibarr_set_const($db, $constforval, $value, 'chaine', 0, '', $conf->entity);
	}
} elseif ($action == 'set') {
	// Activate a model
	$ret = addDocumentModel($value, $type, $label, $scandir);
} elseif ($action == 'del') {
	$ret = delDocumentModel($value, $type);
	if ($ret > 0) {
		if (!empty($tmpobjectkey)) {
			$constforval = 'DESIGNTRACE_'.strtoupper($tmpobjectkey).'_ADDON_PDF';
			if (getDolGlobalString($constforval) == "$value") {
				dolibarr_del_const($db, $constforval, $conf->entity);
			}
		}
	}
} elseif ($action == 'setdoc') {
	// Set or unset default model
	if (!empty($tmpobjectkey)) {
		$constforval = 'DESIGNTRACE_'.strtoupper($tmpobjectkey).'_ADDON_PDF';
		if (dolibarr_set_const($db, $constforval, $value, 'chaine', 0, '', $conf->entity)) {
			// The constant that was read before the new set
			// We therefore requires a variable to have a coherent view
			$conf->global->{$constforval} = $value;
		}

		// We disable/enable the document template (into llx_document_model table)
		$ret = delDocumentModel($value, $type);
		if ($ret > 0) {
			$ret = addDocumentModel($value, $type, $label, $scandir);
		}
	}
} elseif ($action == 'unsetdoc') {
	if (!empty($tmpobjectkey)) {
		$constforval = 'DESIGNTRACE_'.strtoupper($tmpobjectkey).'_ADDON_PDF';
		dolibarr_del_const($db, $constforval, $conf->entity);
	}
}

// Check the S3 settings: write, read back and delete a small object
if ($action == 'tests3') {
	$client = DesignTraceS3Client::fromSetup();
	if ($client === null) {
		setEventMessages($langs->trans('ErrorStorageS3NotSetUp'), null, 'errors');
	} elseif ($client->testConnection(DesignTraceStorage::getPrefix())) {
		setEventMessages($langs->trans('StorageS3TestOk', $client->bucket), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('StorageS3TestFailed', $client->error), null, 'errors');
	}
}

$action = 'edit';


/*
 * View
 */

$form = new Form($db);

$help_url = '';
$title = "DesignTraceSetup";

llxHeader('', $langs->trans($title), $help_url, '', 0, 0, '', '', '', 'mod-designtrace page-admin');

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.img_picto($langs->trans("BackToModuleList"), 'back', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans("BackToModuleList").'</span></a>';

print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

// Configuration header
$head = designtraceAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($title), -1, "designtrace@designtrace");

// Setup page goes here
echo '<span class="opacitymedium">'.$langs->trans("DesignTraceSetupPage").'</span><br><br>';


/*if ($action == 'edit') {
 print $formSetup->generateOutput(true);
 print '<br>';
 } elseif (!empty($formSetup->items)) {
 print $formSetup->generateOutput();
 print '<div class="tabsAction">';
 print '<a class="butAction" href="'.$_SERVER["PHP_SELF"].'?action=edit&token='.newToken().'">'.$langs->trans("Modify").'</a>';
 print '</div>';
 }
 */
if (!empty($formSetup->items)) {
	print $formSetup->generateOutput(true);
	print '<br>';
}

// File storage: files per location and the S3 check
$counts = array(DesignTraceStorage::LOCAL => 0, DesignTraceStorage::S3 => 0);
$resql = $db->query("SELECT storage, COUNT(rowid) as nb FROM ".$db->prefix()."designtrace_revisionfile GROUP BY storage");
while ($resql && ($obj = $db->fetch_object($resql))) {
	$counts[(string) $obj->storage] = (int) $obj->nb;
}
$locations = DesignTraceStorage::getLocations();
print '<div class="opacitymedium">'.$langs->trans('StorageFileCounts', $counts[DesignTraceStorage::LOCAL], $counts[DesignTraceStorage::S3]).'</div>';
print '<div class="tabsAction">';
if (DesignTraceS3Client::fromSetup() !== null) {
	print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=tests3&token='.newToken().'">'.$langs->trans('StorageS3Test').'</a>';
} else {
	print '<span class="butActionRefused classfortooltip" title="'.dolPrintHTMLForAttribute($langs->trans('ErrorStorageS3NotSetUp')).'">'.$langs->trans('StorageS3Test').'</span>';
}
print '</div>';


$refGenerationObjects = array();
$docGenerationObjects = array();

foreach ($myTmpObjects as $myTmpObjectKey => $myTmpObjectArray) {
	if (!empty($myTmpObjectArray['includerefgeneration'])) {
		$refGenerationObjects[$myTmpObjectKey] = $myTmpObjectArray;
	}

	if (!empty($myTmpObjectArray['includedocgeneration'])) {
		$docGenerationObjects[$myTmpObjectKey] = $myTmpObjectArray;
	}
}

// Numbering models
if (!empty($refGenerationObjects)) {
	$setupnotempty++;

	print load_fiche_titre($langs->trans("NumberingModules"), '', '');

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans("Name").'</td>';
	print '<td>'.$langs->trans("Description").'</td>';
	print '<td class="nowrap">'.$langs->trans("Example").'</td>';
	print '<td class="center" width="60">'.$langs->trans("Status").'</td>';
	print '<td class="center" width="16">'.$langs->trans("ShortInfo").'</td>';
	print '</tr>'."\n";

	clearstatcache();

	foreach ($refGenerationObjects as $myTmpObjectKey => $myTmpObjectArray) {
		if (empty($myTmpObjectArray['includerefgeneration'])) {
			continue;
		}

		print '<tr class="liste_titre">';
		print '<td colspan="5"><strong>'.$langs->trans($myTmpObjectArray['label']).'</strong></td>';
		print '</tr>'."\n";

		foreach ($dirmodels as $reldir) {
			$dir = dol_buildpath($reldir."core/modules/".$moduledir);

			if (!is_dir($dir)) {
				continue;
			}

			$handle = opendir($dir);
			if (!is_resource($handle)) {
				continue;
			}

			while (($file = readdir($handle)) !== false) {
				if (strpos($file, 'mod_'.strtolower($myTmpObjectKey).'_') !== 0 || substr($file, dol_strlen($file) - 3, 3) != 'php') {
					continue;
				}

				$file = substr($file, 0, dol_strlen($file) - 4);

				require_once $dir.'/'.$file.'.php';

				$module = new $file($db);
				'@phan-var-force ModeleNumRefDesign $module';

				if ($module->version == 'development' && getDolGlobalInt('MAIN_FEATURES_LEVEL') < 2) {
					continue;
				}
				if ($module->version == 'experimental' && getDolGlobalInt('MAIN_FEATURES_LEVEL') < 1) {
					continue;
				}
				if (!$module->isEnabled()) {
					continue;
				}

				dol_include_once('/'.$moduledir.'/class/'.strtolower($myTmpObjectKey).'.class.php');

				print '<tr class="oddeven"><td>'.$module->getName($langs)."</td><td>\n";
				print $module->info($langs);
				print '</td>';

				print '<td class="nowrap">';
				$tmp = $module->getExample();
				if (preg_match('/^Error/', $tmp)) {
					$langs->load("errors");
					print '<div class="error">'.$langs->trans($tmp).'</div>';
				} elseif ($tmp == 'NotConfigured') {
					print $langs->trans($tmp);
				} else {
					print $tmp;
				}
				print '</td>'."\n";

				print '<td class="center">';
				$constforvar = 'DESIGNTRACE_'.strtoupper($myTmpObjectKey).'_ADDON';
				$defaultifnotset = 'thevaluetousebydefault';
				$activenumberingmodel = getDolGlobalString($constforvar, $defaultifnotset);

				if ($activenumberingmodel == $file) {
					print img_picto($langs->trans("Activated"), 'switch_on');
				} else {
					print '<a href="'.$_SERVER["PHP_SELF"].'?action=setmod&token='.newToken().'&object='.urlencode(strtolower($myTmpObjectKey)).'&value='.urlencode($file).'">';
					print img_picto($langs->trans("Disabled"), 'switch_off');
					print '</a>';
				}
				print '</td>';

				$className = $myTmpObjectArray['class'];
				$mytmpinstance = new $className($db);
				'@phan-var-force Design $mytmpinstance';
				$mytmpinstance->initAsSpecimen();

				$htmltooltip = '';
				$htmltooltip .= ''.$langs->trans("Version").': <b>'.$module->getVersion().'</b><br>';

				$nextval = $module->getNextValue($mytmpinstance);
				if ("$nextval" != $langs->trans("NotAvailable")) {
					$htmltooltip .= ''.$langs->trans("NextValue").': ';
					if ($nextval) {
						if (preg_match('/^Error/', $nextval) || $nextval == 'NotConfigured') {
							$nextval = $langs->trans($nextval);
						}
						$htmltooltip .= $nextval.'<br>';
					} else {
						$htmltooltip .= $langs->trans($module->error).'<br>';
					}
				}

				print '<td class="center">';
				print $form->textwithpicto('', $htmltooltip, 1, 'info');
				print '</td>';

				print "</tr>\n";
			}

			closedir($handle);
		}

		print '<tr><td colspan="5"><br></td></tr>'."\n";
	}

	print "</table><br>\n";
}

// Document templates generators
if (!empty($docGenerationObjects)) {
	$setupnotempty++;

	print load_fiche_titre($langs->trans("DocumentModules"), '', '');

	print '<table class="noborder centpercent">'."\n";
	print '<tr class="liste_titre">'."\n";
	print '<td>'.$langs->trans("Name").'</td>';
	print '<td>'.$langs->trans("Description").'</td>';
	print '<td class="center" width="60">'.$langs->trans("Status")."</td>\n";
	print '<td class="center" width="60">'.$langs->trans("Default")."</td>\n";
	print '<td class="center" width="38">'.$langs->trans("ShortInfo").'</td>';
	print '<td class="center" width="38">'.$langs->trans("Preview").'</td>';
	print "</tr>\n";

	clearstatcache();

	foreach ($docGenerationObjects as $myTmpObjectKey => $myTmpObjectArray) {
		if (empty($myTmpObjectArray['includedocgeneration'])) {
			continue;
		}

		$type = strtolower($myTmpObjectKey);

		print '<tr class="liste_titre">';
		print '<td colspan="6"><strong>'.$langs->trans($myTmpObjectArray['label']).'</strong></td>';
		print '</tr>'."\n";

		$def = array();

		$sql = "SELECT nom";
		$sql .= " FROM ".$db->prefix()."document_model";
		$sql .= " WHERE type = '".$db->escape($type)."'";
		$sql .= " AND entity = ".((int) $conf->entity);

		$resql = $db->query($sql);
		if ($resql) {
			$i = 0;
			$num_rows = $db->num_rows($resql);
			while ($i < $num_rows) {
				$array = $db->fetch_array($resql);
				array_push($def, $array[0]);
				$i++;
			}
		} else {
			dol_print_error($db);
		}

		foreach ($dirmodels as $reldir) {
			foreach (array('', '/doc') as $valdir) {
				$realpath = $reldir."core/modules/".$moduledir.$valdir;
				$dir = dol_buildpath($realpath);

				if (!is_dir($dir)) {
					continue;
				}

				$handle = opendir($dir);
				if (!is_resource($handle)) {
					continue;
				}

				$filelist = array();

				while (($file = readdir($handle)) !== false) {
					$filelist[] = $file;
				}
				closedir($handle);

				arsort($filelist);

				foreach ($filelist as $file) {
					if (!preg_match('/\.modules\.php$/i', $file) || !preg_match('/^(pdf_|doc_)/', $file)) {
						continue;
					}

					if (!preg_match('/_'.preg_quote($type, '/').'(_odt)?\.modules\.php$/i', $file)) {
						continue;
					}

					if (!file_exists($dir.'/'.$file)) {
						continue;
					}

					$name = substr($file, 4, dol_strlen($file) - 16);
					$className = substr($file, 0, dol_strlen($file) - 12);

					require_once $dir.'/'.$file;

					$module = new $className($db);
					'@phan-var-force ModelePDFDesign $module';

					$modulequalified = 1;
					if ($module->version == 'development' && getDolGlobalInt('MAIN_FEATURES_LEVEL') < 2) {
						$modulequalified = 0;
					}
					if ($module->version == 'experimental' && getDolGlobalInt('MAIN_FEATURES_LEVEL') < 1) {
						$modulequalified = 0;
					}

					if (!$modulequalified) {
						continue;
					}

					print '<tr class="oddeven"><td width="100">';
					print(empty($module->name) ? $name : $module->name);
					print "</td><td>\n";

					if (method_exists($module, 'info')) {
						print $module->info($langs);  // @phan-suppress-current-line PhanUndeclaredMethod
					} else {
						print $module->description;
					}

					print '</td>';

					if (in_array($name, $def)) {
						print '<td class="center">'."\n";
						print '<a href="'.$_SERVER["PHP_SELF"].'?action=del&token='.newToken().'&object='.urlencode($type).'&value='.urlencode($name).'&type='.urlencode($type).'">';
						print img_picto($langs->trans("Enabled"), 'switch_on');
						print '</a>';
						print '</td>';
					} else {
						print '<td class="center">'."\n";
						print '<a href="'.$_SERVER["PHP_SELF"].'?action=set&token='.newToken().'&object='.urlencode($type).'&value='.urlencode($name).'&scan_dir='.urlencode($module->scandir).'&label='.urlencode($module->name).'&type='.urlencode($type).'">';
						print img_picto($langs->trans("Disabled"), 'switch_off');
						print '</a>';
						print "</td>";
					}

					print '<td class="center">';
					$constforvar = 'DESIGNTRACE_'.strtoupper($myTmpObjectKey).'_ADDON_PDF';

					if (getDolGlobalString($constforvar) == $name) {
						print '<a href="'.$_SERVER["PHP_SELF"].'?action=unsetdoc&token='.newToken().'&object='.urlencode($type).'&value='.urlencode($name).'&scan_dir='.urlencode($module->scandir).'&label='.urlencode($module->name).'&amp;type='.urlencode($type).'" alt="'.$langs->trans("Disable").'">';
						print img_picto($langs->trans("Enabled"), 'on');
						print '</a>';
					} else {
						print '<a href="'.$_SERVER["PHP_SELF"].'?action=setdoc&token='.newToken().'&object='.urlencode($type).'&value='.urlencode($name).'&scan_dir='.urlencode($module->scandir).'&label='.urlencode($module->name).'&type='.urlencode($type).'" alt="'.$langs->trans("Default").'">';
						print img_picto($langs->trans("Disabled"), 'off');
						print '</a>';
					}

					print '</td>';

					$htmltooltip = ''.$langs->trans("Name").': '.$module->name;
					$htmltooltip .= '<br>'.$langs->trans("Type").': '.($module->type ? $module->type : $langs->trans("Unknown"));

					if ($module->type == 'pdf') {
						$htmltooltip .= '<br>'.$langs->trans("Width").'/'.$langs->trans("Height").': '.$module->page_largeur.'/'.$module->page_hauteur;
					}

					$htmltooltip .= '<br>'.$langs->trans("Path").': '.preg_replace('/^\//', '', $realpath).'/'.$file;
					$htmltooltip .= '<br><br><u>'.$langs->trans("FeaturesSupported").':</u>';
					$htmltooltip .= '<br>'.$langs->trans("Logo").': '.yn($module->option_logo, 1, 1);
					$htmltooltip .= '<br>'.$langs->trans("MultiLanguage").': '.yn($module->option_multilang, 1, 1);

					print '<td class="center">';
					print $form->textwithpicto('', $htmltooltip, 1, 'info');
					print '</td>';

					print '<td class="center">';
					if ($module->type == 'pdf') {
						$newname = preg_replace('/_'.preg_quote($type, '/').'/', '', $name);
						print '<a href="'.$_SERVER["PHP_SELF"].'?action=specimen&module='.urlencode($newname).'&object='.urlencode($type).'">';
						print img_object($langs->trans("Preview"), 'pdf');
						print '</a>';
					} else {
						print img_object($langs->transnoentitiesnoconv("PreviewNotAvailable"), 'generic');
					}
					print '</td>';

					print "</tr>\n";
				}
			}
		}

		print '<tr><td colspan="6"><br></td></tr>'."\n";
	}

	print '</table>';
}

if (empty($setupnotempty)) {
	print '<br>'.$langs->trans("NothingToSetup");
}

// Page end
print dol_get_fiche_end();

llxFooter();
$db->close();
