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
 * \file        designtrace/class/jobqueue.class.php
 * \ingroup     designtrace
 * \brief       Machine queues of production job steps: what each machine runs next, in an order staff set
 */

dol_include_once('/designtrace/class/job.class.php');


/**
 * A step is in its machine's queue while its job is Ready or In progress and it is to do or being done. Steps being
 * done come first, then the steps to do in queue order (set by hand; steps never ordered come after, oldest job
 * first). A step whose output still waits on another output is listed apart as waiting.
 */
class DesignTraceJobQueue
{
	/** @var string Last error */
	public static $error = '';

	/**
	 * The board: one column per machine (Dolibarr resource) plus one for steps without a machine (key 0)
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int		$onlyResource	Only this machine's column (0 = all)
	 * @return	array<int,array{ref:string,queued:array<int,array<string,mixed>>,waiting:array<int,array<string,mixed>>,minutes:int}>
	 */
	public static function fetchBoard($db, $onlyResource = 0)
	{
		$p = $db->prefix();
		$columns = array();
		if (isModEnabled('resource')) {
			$sql = "SELECT rowid, ref FROM ".$p."resource WHERE entity IN (".getEntity('resource').")";
			if ($onlyResource > 0) {
				$sql .= " AND rowid = ".((int) $onlyResource);
			}
			$sql .= " ORDER BY ref ASC";
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$columns[(int) $obj->rowid] = array('ref' => (string) $obj->ref, 'queued' => array(), 'waiting' => array(), 'minutes' => 0);
			}
		}

		$sql = "SELECT s.rowid, s.label, s.type, s.status, s.fk_resource, s.planned_minutes, s.queue_position, s.position,";
		$sql .= " o.rowid as output_id, j.rowid as job_id, j.ref as job_ref, j.status as job_status,";
		$sql .= " (SELECT COUNT(a.rowid) FROM ".$p."designtrace_jobattempt as a WHERE a.fk_step = s.rowid) as attempts";
		$sql .= " FROM ".$p."designtrace_jobstep as s";
		$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job";
		$sql .= " WHERE j.entity IN (".getEntity('job').") AND j.status IN (".Job::STATUS_READY.", ".Job::STATUS_INPROGRESS.")";
		$sql .= " AND s.status IN (".JobStep::STATUS_TODO.", ".JobStep::STATUS_DOING.")";
		if ($onlyResource > 0) {
			$sql .= " AND s.fk_resource = ".((int) $onlyResource);
		}
		$sql .= " ORDER BY s.status DESC, CASE WHEN s.queue_position IS NULL THEN 1 ELSE 0 END, s.queue_position ASC, j.date_ready ASC, j.rowid ASC, o.position ASC, s.position ASC, s.rowid ASC";
		$resql = $db->query($sql);
		if (!$resql) {
			self::$error = $db->lasterror();
			return $columns;
		}
		$rows = array();
		while ($obj = $db->fetch_object($resql)) {
			$rows[] = $obj;
		}

		// An output's steps run in order: only its first unfinished one counts as next, the later ones wait for it
		$jobs = array();
		$firstTodo = array();
		foreach (self::fetchFirstTodoSteps($db, array_unique(array_map(function ($r) {
			return (int) $r->output_id;
		}, $rows))) as $oid => $sid) {
			$firstTodo[$oid] = $sid;
		}
		foreach ($rows as $obj) {
			$rid = (int) $obj->fk_resource;
			if (!isset($columns[$rid])) {
				if ($rid > 0 && $onlyResource <= 0 && isModEnabled('resource')) {
					continue;	// A machine of another entity, or deleted
				}
				$columns[$rid] = array('ref' => '', 'queued' => array(), 'waiting' => array(), 'minutes' => 0);
			}
			if (!isset($jobs[(int) $obj->job_id])) {
				$jobs[(int) $obj->job_id] = new Job($db);
				$jobs[(int) $obj->job_id]->fetch((int) $obj->job_id);
			}
			$job = $jobs[(int) $obj->job_id];
			$output = new JobOutput($db);
			$output->fetch((int) $obj->output_id);
			$waiting = $job->getUnmetDependency($output);
			$doing = ((int) $obj->status === JobStep::STATUS_DOING);
			if ($waiting === '' && !$doing && isset($firstTodo[(int) $obj->output_id]) && $firstTodo[(int) $obj->output_id] !== (int) $obj->rowid) {
				$waiting = (string) self::stepLabel($db, $firstTodo[(int) $obj->output_id]);
			}
			$item = array(
				'step_id' => (int) $obj->rowid,
				'label' => (string) $obj->label,
				'type' => (int) $obj->type,
				'status' => (int) $obj->status,
				'planned_minutes' => ($obj->planned_minutes === null ? null : (int) $obj->planned_minutes),
				'queue_position' => ($obj->queue_position === null ? null : (int) $obj->queue_position),
				'attempts' => (int) $obj->attempts,
				'job_id' => (int) $obj->job_id,
				'job_ref' => (string) $obj->job_ref,
				'job_label' => (string) $job->label,
				'output_id' => (int) $obj->output_id,
				'output_label' => $job->getOutputLabel($output),
				'qty' => (float) $output->qty,
				'qty_good' => (float) $output->qty_good,
				'waiting' => ($doing ? '' : $waiting),
			);
			if ($item['waiting'] === '') {
				$columns[$rid]['queued'][] = $item;
				$columns[$rid]['minutes'] += (int) $item['planned_minutes'];
			} else {
				$columns[$rid]['waiting'][] = $item;
			}
		}
		if (isset($columns[0])) {	// Steps without a machine last
			$none = $columns[0];
			unset($columns[0]);
			$columns[0] = $none;
		}
		return $columns;
	}

	/**
	 * First step still to do (or being done) of each output, in route order
	 *
	 * @param	DoliDB	$db			Database handler
	 * @param	int[]	$outputIds	Outputs
	 * @return	array<int,int>		Output id => step id
	 */
	private static function fetchFirstTodoSteps($db, $outputIds)
	{
		$first = array();
		$outputIds = array_values(array_filter(array_map('intval', $outputIds)));
		if (!$outputIds) {
			return $first;
		}
		$sql = "SELECT rowid, fk_output FROM ".$db->prefix()."designtrace_jobstep WHERE fk_output IN (".$db->sanitize(implode(',', $outputIds)).")";
		$sql .= " AND status IN (".JobStep::STATUS_TODO.", ".JobStep::STATUS_DOING.") ORDER BY fk_output ASC, position ASC, rowid ASC";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			if (!isset($first[(int) $obj->fk_output])) {
				$first[(int) $obj->fk_output] = (int) $obj->rowid;
			}
		}
		return $first;
	}

	/**
	 * Label of a step
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$stepid	Step
	 * @return	string
	 */
	private static function stepLabel($db, $stepid)
	{
		$resql = $db->query("SELECT label FROM ".$db->prefix()."designtrace_jobstep WHERE rowid = ".((int) $stepid));
		$obj = ($resql ? $db->fetch_object($resql) : null);
		return ($obj ? (string) $obj->label : '');
	}

	/**
	 * Put a machine's queue in this order, and move steps onto it from another machine. Only steps to do of Ready or In
	 * progress jobs are moved; steps not named keep their order after the named ones.
	 *
	 * @param	User	$user			User (right job write)
	 * @param	int		$resourceId		Machine (0 = no machine)
	 * @param	int[]	$stepIds		Steps in the wanted order
	 * @return	int						>0 if OK, <0 if KO (self::$error)
	 */
	public static function reorder(User $user, $resourceId, $stepIds)
	{
		global $langs, $db;
		$langs->loadLangs(array('errors', 'designtrace@designtrace'));
		self::$error = '';
		if (!$user->hasRight('designtrace', 'job', 'write')) {
			self::$error = $langs->trans('NotEnoughPermissions');
			return -1;
		}
		$resourceId = (int) $resourceId;
		if ($resourceId > 0 && !self::isMachine($db, $resourceId)) {
			self::$error = $langs->trans('ErrorRecordNotFound');
			return -1;
		}
		$stepIds = array_values(array_unique(array_filter(array_map('intval', (array) $stepIds))));
		$p = $db->prefix();
		$steps = array();
		if ($stepIds) {
			$sql = "SELECT s.rowid, s.status, s.fk_resource FROM ".$p."designtrace_jobstep as s";
			$sql .= " INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job";
			$sql .= " WHERE s.rowid IN (".$db->sanitize(implode(',', $stepIds)).") AND j.entity IN (".getEntity('job').")";
			$sql .= " AND j.status IN (".Job::STATUS_READY.", ".Job::STATUS_INPROGRESS.")";
			$resql = $db->query($sql);
			while ($resql && ($obj = $db->fetch_object($resql))) {
				$steps[(int) $obj->rowid] = $obj;
			}
		}
		foreach ($stepIds as $sid) {
			if (!isset($steps[$sid])) {
				self::$error = $langs->trans('ErrorJobQueueStepNotQueued', $sid);
				return -1;
			}
			if ((int) $steps[$sid]->fk_resource !== $resourceId && (int) $steps[$sid]->status !== JobStep::STATUS_TODO) {
				self::$error = $langs->trans('ErrorJobQueueMoveStarted');
				return -1;
			}
		}

		$db->begin();
		$pos = 0;
		foreach ($stepIds as $sid) {
			$pos += 10;
			$sql = "UPDATE ".$p."designtrace_jobstep SET queue_position = ".$pos.", fk_resource = ".($resourceId > 0 ? $resourceId : "NULL")." WHERE rowid = ".((int) $sid);
			if (!$db->query($sql)) {
				$db->rollback();
				self::$error = $db->lasterror();
				return -1;
			}
		}
		// The rest of the queue keeps its order after the steps named
		$sql = "SELECT s.rowid FROM ".$p."designtrace_jobstep as s INNER JOIN ".$p."designtrace_joboutput as o ON o.rowid = s.fk_output";
		$sql .= " INNER JOIN ".$p."designtrace_job as j ON j.rowid = o.fk_job";
		$sql .= " WHERE ".($resourceId > 0 ? "s.fk_resource = ".$resourceId : "s.fk_resource IS NULL")." AND s.queue_position IS NOT NULL";
		$sql .= " AND s.status IN (".JobStep::STATUS_TODO.", ".JobStep::STATUS_DOING.") AND j.entity IN (".getEntity('job').")";
		$sql .= ($stepIds ? " AND s.rowid NOT IN (".$db->sanitize(implode(',', $stepIds)).")" : "")." ORDER BY s.queue_position ASC, s.rowid ASC";
		$resql = $db->query($sql);
		$rest = array();
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$rest[] = (int) $obj->rowid;
		}
		foreach ($rest as $sid) {
			$pos += 10;
			if (!$db->query("UPDATE ".$p."designtrace_jobstep SET queue_position = ".$pos." WHERE rowid = ".$sid)) {
				$db->rollback();
				self::$error = $db->lasterror();
				return -1;
			}
		}
		$db->commit();
		dol_syslog(__METHOD__.' machine '.$resourceId.' steps '.implode(',', $stepIds).' by '.$user->login, LOG_DEBUG);
		return 1;
	}

	/**
	 * Move a step one place up or down in its machine's queue (the board's buttons, for touch screens and no JavaScript)
	 *
	 * @param	User	$user		User (right job write)
	 * @param	int		$stepid		Step
	 * @param	int		$dir		-1 up, +1 down
	 * @return	int					>0 if OK, 0 if already at the end, <0 if KO
	 */
	public static function move(User $user, $stepid, $dir)
	{
		global $db, $langs;
		$step = new JobStep($db);
		if ($step->fetch((int) $stepid) <= 0) {
			$langs->load('errors');
			self::$error = $langs->trans('ErrorRecordNotFound');
			return -1;
		}
		$rid = (int) $step->fk_resource;
		$board = self::fetchBoard($db, $rid > 0 ? $rid : 0);
		$ids = array_map(function ($i) {
			return (int) $i['step_id'];
		}, $board[$rid]['queued'] ?? array());
		$index = array_search((int) $stepid, $ids, true);
		if ($index === false) {
			$langs->load('designtrace@designtrace');
			self::$error = $langs->trans('ErrorJobQueueStepNotQueued', (int) $stepid);
			return -1;
		}
		$to = $index + ($dir < 0 ? -1 : 1);
		if ($to < 0 || $to >= count($ids)) {
			return 0;
		}
		$ids[$index] = $ids[$to];
		$ids[$to] = (int) $stepid;
		return self::reorder($user, $rid, $ids);
	}

	/**
	 * Whether a resource exists in the user's entities
	 *
	 * @param	DoliDB	$db		Database handler
	 * @param	int		$id		Resource id
	 * @return	bool
	 */
	private static function isMachine($db, $id)
	{
		if (!isModEnabled('resource')) {
			return false;
		}
		$resql = $db->query("SELECT rowid FROM ".$db->prefix()."resource WHERE rowid = ".((int) $id)." AND entity IN (".getEntity('resource').")");
		return ($resql && $db->fetch_object($resql));
	}
}
