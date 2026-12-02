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
 *	\file       designtrace/class/jobroute.class.php
 *	\ingroup    designtrace
 *	\brief      Production jobs, phase 3: route templates, copying a past job's route, reorders, assembly expansion
 */

dol_include_once('/designtrace/class/job.class.php');
dol_include_once('/designtrace/class/component.class.php');
dol_include_once('/designtrace/class/componentlink.class.php');


/**
 * Ways to set up a job's routes quickly, since the recipe lives on the job (spec: Production jobs):
 * - route templates (`llx_designtrace_jobtemplate*`): named steps with planned materials, saved from an output's route
 *   and applied to another output (appended after its steps);
 * - copy from a past job: each output of this job without steps takes the route of the matching output of the other job
 *   (same revision, same component, same product, else same label); a job with no outputs copies them first;
 * - reorders: a job for an order made from a reorder quote copies the job of the original order;
 * - assembly expansion: an assembly output gets an output per made or printed child (quantity × link quantity, the
 *   assembly waiting on them, recursively) and its bought children with a product as reserved materials of its
 *   assemble step.
 */
class DesignTraceJobRoute
{
	/*
	 * Templates
	 */

	/**
	 * Templates of the entity
	 *
	 * @param	DoliDB	$db				Database handler
	 * @param	bool	$activeOnly		Active ones only
	 * @return	array<int,array{id:int,label:string,note:string,active:int,steps:int}>
	 */
	public static function fetchTemplates($db, $activeOnly = true)
	{
		$p = $db->prefix();
		$sql = "SELECT t.rowid, t.label, t.note, t.active, (SELECT COUNT(s.rowid) FROM ".$p."designtrace_jobtemplatestep as s WHERE s.fk_template = t.rowid) as nb";
		$sql .= " FROM ".$p."designtrace_jobtemplate as t WHERE t.entity IN (".getEntity('job').")".($activeOnly ? " AND t.active = 1" : "")." ORDER BY t.label";
		$templates = array();
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$templates[(int) $obj->rowid] = array('id' => (int) $obj->rowid, 'label' => (string) $obj->label, 'note' => (string) $obj->note, 'active' => (int) $obj->active, 'steps' => (int) $obj->nb);
		}
		return $templates;
	}

	/**
	 * Steps of a template with their materials
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$templateid	Template
	 * @return	array<int,array{label:string,type:int,fk_resource:int,planned_minutes:?int,labour_minutes:?int,fk_labour_service:int,fk_machine_service:int,materials:array<int,array{fk_product:int,qty_planned:float,serial_required:int,reserve:int,note:string}>}>
	 */
	public static function fetchTemplateSteps($db, $templateid)
	{
		$p = $db->prefix();
		$steps = array();
		$resql = $db->query("SELECT rowid, label, type, fk_resource, planned_minutes, labour_minutes, fk_labour_service, fk_machine_service FROM ".$p."designtrace_jobtemplatestep WHERE fk_template = ".((int) $templateid)." ORDER BY position, rowid");
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$steps[(int) $obj->rowid] = array('label' => (string) $obj->label, 'type' => (int) $obj->type, 'fk_resource' => (int) $obj->fk_resource, 'planned_minutes' => ($obj->planned_minutes === null ? null : (int) $obj->planned_minutes), 'labour_minutes' => ($obj->labour_minutes === null ? null : (int) $obj->labour_minutes), 'fk_labour_service' => (int) $obj->fk_labour_service, 'fk_machine_service' => (int) $obj->fk_machine_service, 'materials' => array());
		}
		if ($steps) {
			$resql = $db->query("SELECT fk_templatestep, fk_product, qty_planned, serial_required, reserve, note FROM ".$p."designtrace_jobtemplatematerial WHERE fk_templatestep IN (".implode(',', array_keys($steps)).") ORDER BY rowid");
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$steps[(int) $obj->fk_templatestep]['materials'][] = array('fk_product' => (int) $obj->fk_product, 'qty_planned' => (float) $obj->qty_planned, 'serial_required' => (int) $obj->serial_required, 'reserve' => (int) $obj->reserve, 'note' => (string) $obj->note);
			}
		}
		return array_values($steps);
	}

	/**
	 * Save an output's route (steps and materials) as a new template
	 *
	 * @param	User		$user		User
	 * @param	Job			$job		Job
	 * @param	JobOutput	$output		Output of the job
	 * @param	string		$label		Template name
	 * @return	int						Template id, <0 if KO (error on the job)
	 */
	public static function saveAsTemplate(User $user, $job, $output, $label)
	{
		global $conf, $langs;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));

		$label = trim((string) $label);
		if ($label === '') {
			return self::fail($job, $langs->trans('ErrorFieldRequired', $langs->transnoentitiesnoconv('Label')));
		}
		$steps = $job->fetchSteps($output);
		if (!$steps || (int) $output->fk_job !== (int) $job->id) {
			return self::fail($job, $langs->trans('ErrorJobTemplateEmpty'));
		}
		$db = $job->db;
		$p = $db->prefix();
		$db->begin();
		$sql = "INSERT INTO ".$p."designtrace_jobtemplate (entity, label, active, date_creation, fk_user_creat) VALUES (".((int) $conf->entity).", '".$db->escape(dol_trunc($label, 250, 'right', 'UTF-8', 1))."', 1, '".$db->idate(dol_now())."', ".((int) $user->id).")";
		if (!$db->query($sql)) {
			$db->rollback();
			return self::fail($job, $db->lasterror());
		}
		$templateid = (int) $db->last_insert_id($p.'designtrace_jobtemplate');
		$pos = 0;
		foreach ($steps as $step) {
			$sql = "INSERT INTO ".$p."designtrace_jobtemplatestep (fk_template, position, label, type, fk_resource, planned_minutes, labour_minutes, fk_labour_service, fk_machine_service) VALUES (".$templateid.", ".(++$pos).", '".$db->escape((string) $step->label)."', ".((int) $step->type);
			$sql .= ", ".(!empty($step->fk_resource) ? (int) $step->fk_resource : 'NULL').", ".($step->planned_minutes !== null && $step->planned_minutes !== '' ? (int) $step->planned_minutes : 'NULL');
			$sql .= ", ".($step->labour_minutes !== null && $step->labour_minutes !== '' ? (int) $step->labour_minutes : 'NULL');
			$sql .= ", ".((int) $step->fk_labour_service > 0 ? (int) $step->fk_labour_service : 'NULL');
			$sql .= ", ".((int) $step->fk_machine_service > 0 ? (int) $step->fk_machine_service : 'NULL').")";
			if (!$db->query($sql)) {
				$db->rollback();
				return self::fail($job, $db->lasterror());
			}
			$stepid = (int) $db->last_insert_id($p.'designtrace_jobtemplatestep');
			foreach ($job->fetchMaterials($step) as $m) {
				$sql = "INSERT INTO ".$p."designtrace_jobtemplatematerial (fk_templatestep, fk_product, qty_planned, serial_required, reserve, note) VALUES (".$stepid.", ".((int) $m->fk_product).", ".((float) $m->qty_planned).", ".((int) $m->serial_required).", ".((int) $m->reserve).", ".((string) $m->note !== '' ? "'".$db->escape((string) $m->note)."'" : 'NULL').")";
				if (!$db->query($sql)) {
					$db->rollback();
					return self::fail($job, $db->lasterror());
				}
			}
		}
		$db->commit();
		return $templateid;
	}

	/**
	 * Append a template's steps and materials to an output's route
	 *
	 * @param	User		$user		User
	 * @param	Job			$job		Job (editable)
	 * @param	JobOutput	$output		Output of the job
	 * @param	int			$templateid	Template
	 * @return	int						Number of steps added, <0 if KO
	 */
	public static function applyTemplate(User $user, $job, $output, $templateid)
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		$steps = self::fetchTemplateSteps($job->db, $templateid);
		if (!$steps || !isset(self::fetchTemplates($job->db, false)[(int) $templateid])) {
			return self::fail($job, $langs->trans('ErrorJobTemplateEmpty'));
		}
		return self::addSteps($user, $job, $output, $steps);
	}

	/**
	 * Switch a template on or off (off: kept, not offered)
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$templateid	Template
	 * @param	int		$active		1 on, 0 off
	 * @return	bool
	 */
	public static function setTemplateActive($db, $templateid, $active)
	{
		return (bool) $db->query("UPDATE ".$db->prefix()."designtrace_jobtemplate SET active = ".((int) (bool) $active)." WHERE rowid = ".((int) $templateid)." AND entity IN (".getEntity('job').")");
	}

	/**
	 * Delete a template (jobs made with it keep their steps)
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$templateid	Template
	 * @return	bool
	 */
	public static function deleteTemplate($db, $templateid)
	{
		$p = $db->prefix();
		if (!isset(self::fetchTemplates($db, false)[(int) $templateid])) {
			return false;
		}
		$db->begin();
		$ok = $db->query("DELETE FROM ".$p."designtrace_jobtemplatematerial WHERE fk_templatestep IN (SELECT rowid FROM (SELECT rowid FROM ".$p."designtrace_jobtemplatestep WHERE fk_template = ".((int) $templateid).") as x)")
			&& $db->query("DELETE FROM ".$p."designtrace_jobtemplatestep WHERE fk_template = ".((int) $templateid))
			&& $db->query("DELETE FROM ".$p."designtrace_jobtemplate WHERE rowid = ".((int) $templateid));
		if ($ok) {
			$db->commit();
		} else {
			$db->rollback();
		}
		return $ok;
	}

	/*
	 * Copy from a past job
	 */

	/**
	 * Copy another job's routes into this one. With no outputs yet, this job first takes the other job's outputs:
	 * revision and product outputs as they are, order lines matched to this job's order lines by product (unmatched
	 * ones become revision or product outputs), with the dependencies between them. Then each output without steps
	 * takes the route of its match. Records the source job.
	 *
	 * @param	User	$user		User
	 * @param	Job		$job		Job (editable)
	 * @param	Job		$source		Job to copy from
	 * @return	int					Number of outputs given a route, <0 if KO
	 */
	public static function copyFrom(User $user, $job, $source)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		if (!$job->canEdit() || (int) $source->id === (int) $job->id || (int) $source->id <= 0) {
			return self::fail($job, $langs->trans('ErrorJobBadStatus', $job->ref));
		}
		$sourceOutputs = $source->fetchOutputs();
		if (!$job->fetchOutputs() && $sourceOutputs) {
			if (self::copyOutputs($user, $job, $source, $sourceOutputs) < 0) {
				return -1;
			}
		}
		$copied = 0;
		$used = array();
		foreach ($job->fetchOutputs() as $output) {
			if ($job->fetchSteps($output)) {
				continue;
			}
			$match = self::matchOutput($job, $output, $sourceOutputs, $used);
			if (!$match) {
				continue;
			}
			$used[(int) $match->id] = true;
			$steps = array();
			foreach ($source->fetchSteps($match) as $step) {
				$materials = array();
				foreach ($source->fetchMaterials($step) as $m) {
					$materials[] = array('fk_product' => (int) $m->fk_product, 'qty_planned' => (float) $m->qty_planned, 'serial_required' => (int) $m->serial_required, 'reserve' => (int) $m->reserve, 'note' => (string) $m->note);
				}
				$steps[] = array('label' => (string) $step->label, 'type' => (int) $step->type, 'fk_resource' => (int) $step->fk_resource, 'planned_minutes' => ($step->planned_minutes === null || $step->planned_minutes === '' ? null : (int) $step->planned_minutes), 'labour_minutes' => ($step->labour_minutes === null || $step->labour_minutes === '' ? null : (int) $step->labour_minutes), 'fk_labour_service' => (int) $step->fk_labour_service, 'fk_machine_service' => (int) $step->fk_machine_service, 'materials' => $materials);
			}
			if ($steps) {
				if (self::addSteps($user, $job, $output, $steps) < 0) {
					return -1;
				}
				$copied++;
			}
		}
		if (empty($job->fk_source_job)) {
			$job->fk_source_job = (int) $source->id;
			$job->db->query("UPDATE ".$job->db->prefix()."designtrace_job SET fk_source_job = ".((int) $source->id)." WHERE rowid = ".((int) $job->id));
		}
		return $copied;
	}

	/**
	 * The other job's output that matches one of this job's: same revision, then same component (another revision),
	 * then same product, then same label; each source output is used once
	 *
	 * @param	Job				$job		Job
	 * @param	JobOutput		$output		Output to match
	 * @param	JobOutput[]		$candidates	Outputs of the other job
	 * @param	array<int,bool>	$used		Source outputs already matched
	 * @return	?JobOutput
	 */
	private static function matchOutput($job, $output, $candidates, $used)
	{
		$component = self::componentOf($job->db, (int) $output->fk_revision);
		$tests = array(
			function ($c) use ($output) {
				return !empty($output->fk_revision) && (int) $c->fk_revision === (int) $output->fk_revision;
			},
			function ($c) use ($job, $component) {
				return $component > 0 && self::componentOf($job->db, (int) $c->fk_revision) === $component;
			},
			function ($c) use ($output) {
				return !empty($output->fk_product) && (int) $c->fk_product === (int) $output->fk_product;
			},
			function ($c) use ($output) {
				return (string) $output->label !== '' && (string) $c->label === (string) $output->label;
			},
		);
		foreach ($tests as $test) {
			foreach ($candidates as $c) {
				if (empty($used[(int) $c->id]) && $test($c)) {
					return $c;
				}
			}
		}
		return null;
	}

	/**
	 * Component of a revision
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$revid	Revision (0 = none)
	 * @return	int				Component id, 0 if none
	 */
	private static function componentOf($db, $revid)
	{
		static $cache = array();
		if ($revid <= 0) {
			return 0;
		}
		if (!isset($cache[$revid])) {
			$resql = $db->query("SELECT fk_component FROM ".$db->prefix()."designtrace_componentrevision WHERE rowid = ".((int) $revid));
			$obj = ($resql ? $db->fetch_object($resql) : null);
			$cache[$revid] = ($obj ? (int) $obj->fk_component : 0);
		}
		return $cache[$revid];
	}

	/**
	 * Give an empty job the other job's outputs and their dependencies
	 *
	 * @param	User			$user			User
	 * @param	Job				$job			Job without outputs
	 * @param	Job				$source			Other job
	 * @param	JobOutput[]		$sourceOutputs	Its outputs
	 * @return	int								>0 if OK, <0 if KO
	 */
	private static function copyOutputs(User $user, $job, $source, $sourceOutputs)
	{
		global $langs;
		$lines = array();
		$linekind = JobOutput::KIND_ORDER_LINE;
		$linefield = 'fk_commandedet';
		$sql = '';
		if ((int) $job->job_type === Job::TYPE_ORDER && (int) $job->fk_commande > 0) {
			$sql = "SELECT rowid, fk_product FROM ".$job->db->prefix()."commandedet WHERE fk_commande = ".((int) $job->fk_commande);
		} elseif ((int) $job->job_type === Job::TYPE_ORDER && (int) $job->fk_propal > 0) {
			// A job waiting on its quote: match the quote's lines
			$linekind = JobOutput::KIND_QUOTE_LINE;
			$linefield = 'fk_propaldet';
			$sql = "SELECT rowid, fk_product FROM ".$job->db->prefix()."propaldet WHERE fk_propal = ".((int) $job->fk_propal);
		}
		if ($sql !== '') {
			$resql = $job->db->query($sql." AND special_code = 0 ORDER BY rang, rowid");
			while ($resql && ($obj = $job->db->fetch_object($resql))) {
				$lines[] = array('id' => (int) $obj->rowid, 'product' => (int) $obj->fk_product);
			}
		}
		$map = array();
		foreach ($sourceOutputs as $o) {
			$data = array('label' => (string) $o->label, 'fk_revision' => (int) $o->fk_revision, 'fk_product' => (int) $o->fk_product, 'qty' => (float) $o->qty);
			$data['kind'] = (!empty($o->fk_revision) ? JobOutput::KIND_REVISION : JobOutput::KIND_PRODUCT);
			foreach ($lines as $i => $line) {
				if ($line['product'] > 0 && $line['product'] === (int) $o->fk_product) {
					$data['kind'] = $linekind;
					$data[$linefield] = $line['id'];
					unset($data['qty'], $lines[$i]);
					break;
				}
			}
			$new = $job->addOutput($user, $data);
			if (!is_object($new) && !empty($data['fk_revision'])) {
				// The revision may no longer be usable (obsolete since): keep the output, without it
				$job->warnings[] = $langs->trans('JobCopiedWithoutRevision', $source->getOutputLabel($o));
				$data['label'] = $source->getOutputLabel($o, false);
				$data['fk_revision'] = 0;
				if ($data['kind'] === JobOutput::KIND_REVISION) {
					$data['kind'] = JobOutput::KIND_PRODUCT;
				}
				$job->error = '';
				$job->errors = array();
				$new = $job->addOutput($user, $data);
			}
			if (!is_object($new)) {
				return -1;
			}
			$map[(int) $o->id] = $new;
		}
		foreach ($sourceOutputs as $o) {
			foreach ($source->getDependencies((int) $o->id) as $depid) {
				if (isset($map[$depid]) && $job->addDependency($map[(int) $o->id], $map[$depid]) < 0) {
					return -1;
				}
			}
		}
		return 1;
	}

	/**
	 * Done or closed job of the original order when this job's order was made from a reorder quote
	 * (original order → reorder quote → this order), the latest first
	 *
	 * @param	Job		$job	Job for an order
	 * @return	int				Job id, 0 if none
	 */
	public static function findReorderSource($job)
	{
		if ((int) $job->job_type !== Job::TYPE_ORDER || ((int) $job->fk_commande <= 0 && (int) $job->fk_propal <= 0)) {
			return 0;
		}
		$p = $job->db->prefix();
		if ((int) $job->fk_commande <= 0) {
			// A job on a reorder quote: the original order (original order → reorder quote) and its job
			$sql = "SELECT j.rowid FROM ".$p."element_element as o INNER JOIN ".$p."designtrace_job as j ON j.fk_commande = o.fk_source";
			$sql .= " WHERE o.sourcetype = 'commande' AND o.targettype = 'propal' AND o.fk_target = ".((int) $job->fk_propal);
			$sql .= " AND j.status IN (".Job::STATUS_DONE.", ".Job::STATUS_CLOSED.") AND j.rowid <> ".((int) $job->id);
			$sql .= " AND j.entity IN (".getEntity('job').") ORDER BY j.date_done DESC, j.rowid DESC";
			$resql = $job->db->query($sql.$job->db->plimit(1));
			$obj = ($resql ? $job->db->fetch_object($resql) : null);
			return ($obj ? (int) $obj->rowid : 0);
		}
		$sql = "SELECT j.rowid FROM ".$p."element_element as q";
		$sql .= " INNER JOIN ".$p."element_element as o ON o.targettype = 'propal' AND o.fk_target = q.fk_source AND o.sourcetype = 'commande'";
		$sql .= " INNER JOIN ".$p."designtrace_job as j ON j.fk_commande = o.fk_source";
		$sql .= " WHERE q.sourcetype = 'propal' AND q.targettype = 'commande' AND q.fk_target = ".((int) $job->fk_commande);
		$sql .= " AND o.fk_source <> ".((int) $job->fk_commande)." AND j.status IN (".Job::STATUS_DONE.", ".Job::STATUS_CLOSED.") AND j.rowid <> ".((int) $job->id);
		$sql .= " AND j.entity IN (".getEntity('job').") ORDER BY j.date_done DESC, j.rowid DESC";
		$resql = $job->db->query($sql.$job->db->plimit(1));
		$obj = ($resql ? $job->db->fetch_object($resql) : null);
		return ($obj ? (int) $obj->rowid : 0);
	}

	/*
	 * Assembly expansion
	 */

	/**
	 * Expand an assembly output: an output per made or printed child (quantity × link quantity, recursively for
	 * sub-assemblies) that the assembly waits on, and its bought children with a product as reserved materials of an
	 * "Assemble" step (added when it has none). Bought children without a product are only reported.
	 *
	 * @param	User		$user		User
	 * @param	Job			$job		Job (editable)
	 * @param	JobOutput	$output		Output of an assembly revision
	 * @param	int			$depth		Nesting level (guards against loops)
	 * @return	int						Number of outputs added, <0 if KO (skipped children in $job->warnings)
	 */
	public static function expandAssembly(User $user, $job, $output, $depth = 0)
	{
		global $langs;
		$langs->load('designtrace@designtrace');

		$revision = new ComponentRevision($job->db);
		$component = new Component($job->db);
		if (empty($output->fk_revision) || $revision->fetch((int) $output->fk_revision) <= 0 || $component->fetch((int) $revision->fk_component) <= 0 || (int) $component->type !== Component::TYPE_ASSEMBLY) {
			return self::fail($job, $langs->trans('ErrorJobNotAssembly'));
		}
		if ($depth > 10) {
			return self::fail($job, $langs->trans('ErrorJobDependencyCycle'));
		}
		$p = $job->db->prefix();
		$sql = "SELECT l.fk_child, l.qty, c.rowid as compid, c.type, c.sourcing, c.fk_product, c.ref, c.label FROM ".$p."designtrace_componentlink as l";
		$sql .= " INNER JOIN ".$p."designtrace_componentrevision as r ON r.rowid = l.fk_child INNER JOIN ".$p."designtrace_component as c ON c.rowid = r.fk_component";
		$sql .= " WHERE l.fk_parent = ".((int) $revision->id)." AND l.link_type = ".ComponentLink::TYPE_USES." ORDER BY c.ref";
		$resql = $job->db->query($sql);
		if (!$resql) {
			return self::fail($job, $job->db->lasterror());
		}
		$children = array();
		while ($obj = $job->db->fetch_object($resql)) {
			$children[] = $obj;
		}
		$added = 0;
		$assemble = null;
		foreach ($children as $child) {
			$perunit = ((float) $child->qty > 0 ? (float) $child->qty : 1.0);
			if ((int) $child->sourcing === Component::SOURCING_BUY) {
				if ((int) $child->fk_product <= 0) {
					$job->warnings[] = $langs->trans('JobBoughtWithoutProduct', $child->ref);
					continue;
				}
				if ($assemble === null) {
					foreach ($job->fetchSteps($output) as $step) {
						if ((int) $step->type === JobStep::TYPE_ASSEMBLE) {
							$assemble = $step;
						}
					}
					if ($assemble === null) {
						$assemble = $job->addStep($user, $output, '', JobStep::TYPE_ASSEMBLE);
						if (!is_object($assemble)) {
							return -1;
						}
					}
				}
				if (!is_object($job->addMaterial($user, $assemble, (int) $child->fk_product, $perunit, 0, 1, $child->ref))) {
					return -1;
				}
				continue;
			}
			$new = $job->addOutput($user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => (int) $child->fk_child, 'fk_product' => (int) $child->fk_product, 'qty' => $perunit * (float) $output->qty));
			if (!is_object($new) || $job->addDependency($output, $new) < 0) {
				return -1;
			}
			$added++;
			if ((int) $child->type === Component::TYPE_ASSEMBLY) {
				$sub = self::expandAssembly($user, $job, $new, $depth + 1);
				if ($sub < 0) {
					return -1;
				}
				$added += $sub;
			}
		}
		return $added;
	}

	/*
	 * Helpers
	 */

	/**
	 * Append steps (with their materials) to an output
	 *
	 * @param	User		$user		User
	 * @param	Job			$job		Job
	 * @param	JobOutput	$output		Output
	 * @param	array<int,array<string,mixed>>	$steps	Steps as fetchTemplateSteps() returns them
	 * @return	int						Steps added, <0 if KO
	 */
	private static function addSteps(User $user, $job, $output, $steps)
	{
		$n = 0;
		foreach ($steps as $s) {
			$step = $job->addStep($user, $output, $s['label'], $s['type'], $s['fk_resource'], $s['planned_minutes'], $s['labour_minutes'] ?? null, $s['fk_labour_service'] ?? 0, $s['fk_machine_service'] ?? 0);
			if (!is_object($step)) {
				return -1;
			}
			foreach ($s['materials'] as $m) {
				if (!is_object($job->addMaterial($user, $step, $m['fk_product'], $m['qty_planned'], $m['serial_required'], $m['reserve'], $m['note']))) {
					return -1;
				}
			}
			$n++;
		}
		return $n;
	}

	/**
	 * Set the job's error and return -1
	 *
	 * @param	Job		$job		Job
	 * @param	string	$message	Message
	 * @return	int<-1,-1>
	 */
	private static function fail($job, $message)
	{
		$job->error = $message;
		$job->errors[] = $message;
		return -1;
	}
}
