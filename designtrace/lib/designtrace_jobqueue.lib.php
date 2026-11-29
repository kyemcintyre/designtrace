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
 *	\file       designtrace/lib/designtrace_jobqueue.lib.php
 *	\ingroup    designtrace
 *	\brief      Machine queue board: one column per machine, cards to drag (or move with the arrows) into order
 */

dol_include_once('/designtrace/class/jobqueue.class.php');


/**
 * Print the board
 *
 * @param	DoliDB	$db				Database handler
 * @param	User	$user			User
 * @param	int		$onlyResource	Only this machine (0 = all)
 * @return	void
 */
function designtracePrintMachineBoard($db, $user, $onlyResource = 0)
{
	global $langs;
	$langs->load('designtrace@designtrace');
	$canMove = $user->hasRight('designtrace', 'job', 'write');
	$types = JobStep::getTypes();
	$self = dol_buildpath('/designtrace/machine_queue.php', 1);
	$tok = newToken();
	$board = DesignTraceJobQueue::fetchBoard($db, $onlyResource);
	if (!$board) {
		print '<div class="opacitymedium">'.$langs->trans('JobQueueNoMachine').'</div>';
		return;
	}

	print '<div class="dt-board" id="dt-board" data-url="'.dol_escape_htmltag($self).'" data-token="'.dol_escape_htmltag($tok).'" data-canmove="'.($canMove ? '1' : '0').'" data-error="'.dol_escape_htmltag($langs->trans('JobQueueSaveFailed')).'">';
	foreach ($board as $rid => $column) {
		$title = ($rid > 0 ? $column['ref'] : $langs->trans('JobQueueNoMachineColumn'));
		print '<div class="dt-column">';
		print '<div class="dt-column-head"><span class="dt-column-title">'.img_picto('', 'resource', 'class="pictofixedwidth"').dol_escape_htmltag($title).'</span>';
		print '<span class="dt-column-meta opacitymedium">'.$langs->trans('JobQueueCount', count($column['queued']), convertSecondToTime($column['minutes'] * 60, 'allhourmin')).'</span>';
		if ($rid > 0 && $onlyResource <= 0) {
			print ' <a class="dt-column-link" href="'.dol_escape_htmltag($self.'?resource='.((int) $rid)).'" title="'.dol_escape_htmltag($langs->trans('JobQueueOnlyThis')).'">'.img_picto('', 'filter').'</a>';
		}
		print '</div>';
		print '<ul class="dt-list" data-resource="'.((int) $rid).'">';
		$count = count($column['queued']);
		foreach ($column['queued'] as $i => $item) {
			$todo = ($item['status'] === JobStep::STATUS_TODO);
			$arrows = ($canMove && $todo ? array('first' => $i === 0 || $column['queued'][$i - 1]['status'] !== JobStep::STATUS_TODO, 'last' => $i === $count - 1, 'self' => $self, 'token' => $tok) : null);
			designtracePrintMachineCard($item, $types, $canMove && $todo, $arrows);
		}
		if (!$count) {
			print '<li class="dt-empty opacitymedium">'.$langs->trans('JobQueueEmpty').'</li>';
		}
		print '</ul>';
		if ($column['waiting']) {
			print '<details class="dt-waiting"><summary>'.$langs->trans('JobQueueWaiting', count($column['waiting'])).'</summary><ul class="dt-list-waiting">';
			foreach ($column['waiting'] as $item) {
				designtracePrintMachineCard($item, $types, false, null);
			}
			print '</ul></details>';
		}
		print '</div>';
	}
	print '</div>';
}

/**
 * One card of the board
 *
 * @param	array<string,mixed>			$item		Board item (DesignTraceJobQueue::fetchBoard())
 * @param	array<int,string>			$types		Step type labels
 * @param	bool						$draggable	Can be dragged (steps to do, with the write right)
 * @param	?array<string,mixed>		$arrows		Arrow buttons: first, last, self, token (null = none)
 * @return	void
 */
function designtracePrintMachineCard($item, $types, $draggable, $arrows)
{
	global $langs;
	$doing = ($item['status'] === JobStep::STATUS_DOING);
	print '<li class="dt-card'.($doing ? ' dt-card-doing' : '').($item['waiting'] !== '' ? ' dt-card-waiting' : '').'" data-step="'.((int) $item['step_id']).'"'.($draggable ? ' draggable="true"' : '').'>';
	print '<div class="dt-card-title">'.dol_escape_htmltag($item['label']);
	if ($doing) {
		print ' <span class="badge badge-status4">'.$langs->trans('JobStepDoing').'</span>';
	}
	print '</div>';
	print '<div class="dt-card-sub"><a href="'.dol_buildpath('/designtrace/job_card.php', 1).'?id='.((int) $item['job_id']).'">'.dol_escape_htmltag($item['job_ref']).'</a> · '.dol_escape_htmltag($item['output_label']).'</div>';
	print '<div class="dt-card-meta opacitymedium small">'.dol_escape_htmltag($types[$item['type']] ?? '');
	if ($item['planned_minutes'] !== null) {
		print ' · '.((int) $item['planned_minutes']).' min';
	}
	print ' · '.$langs->trans('ShopfloorGoodOfQty', price2num($item['qty_good']), price2num($item['qty']));
	if ($item['attempts'] > 0) {
		print ' · '.$langs->trans('JobQueueAttempts', (int) $item['attempts']);
	}
	print '</div>';
	if ($item['waiting'] !== '') {
		print '<div class="dt-card-wait small">'.$langs->trans('ShopfloorWaitsOn', dol_escape_htmltag($item['waiting'])).'</div>';
	}
	if ($arrows) {
		print '<div class="dt-card-actions">';
		foreach (array('moveup' => array(!$arrows['first'], 'fa-arrow-up', 'JobQueueMoveUp'), 'movedown' => array(!$arrows['last'], 'fa-arrow-down', 'JobQueueMoveDown')) as $action => $b) {
			if ($b[0]) {
				print '<form method="POST" action="'.dol_escape_htmltag($arrows['self']).'" class="inline-block"><input type="hidden" name="token" value="'.dol_escape_htmltag($arrows['token']).'">';
				print '<input type="hidden" name="action" value="'.$action.'"><input type="hidden" name="stepid" value="'.((int) $item['step_id']).'">';
				print '<input type="hidden" name="resource" value="'.GETPOSTINT('resource').'">';
				print '<button type="submit" class="dt-arrow" title="'.dol_escape_htmltag($langs->trans($b[2])).'">'.img_picto('', $b[1]).'</button></form>';
			}
		}
		print ' <a class="dt-arrow" href="'.dol_escape_htmltag(dol_buildpath('/designtrace/shopfloor.php', 1).'?stepid='.((int) $item['step_id'])).'" title="'.dol_escape_htmltag($langs->trans('Shopfloor')).'">'.img_picto('', 'fa-mobile-alt').'</a>';
		print '</div>';
	}
	print '</li>';
}
