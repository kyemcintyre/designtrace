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
 * \file        designtrace/test/phpunit/JobQueueTest.php
 * \ingroup     designtrace
 * \brief       Machine queue board (class/jobqueue.class.php, lib/designtrace_jobqueue.lib.php)
 */

dol_include_once('/designtrace/lib/designtrace_jobqueue.lib.php');
dol_include_once('/designtrace/lib/designtrace_shopfloor.lib.php');

class JobQueueTest extends DesignTraceTestCase
{
	private function newMachine($ref)
	{
		require_once DOL_DOCUMENT_ROOT.'/resource/class/dolresource.class.php';
		$machine = new Dolresource($this->db);
		$machine->ref = $ref.'-'.mt_rand(10000, 99999);
		$this->assertGreaterThan(0, $machine->create($this->user), (string) $machine->error);
		return (int) $machine->id;
	}

	/**
	 * A Ready job with one output per step label, each a print step on $machine
	 *
	 * @return array{0:Job,1:JobStep[]}
	 */
	private function newJob($machine, $labels, $ready = true)
	{
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$job->label = 'ZZ queue job';
		$warehouse = $this->newWarehouse();
		$job->fk_warehouse = ($warehouse ? $warehouse->id : null);
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		$steps = array();
		foreach ($labels as $label) {
			$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ out '.$label, 'qty' => 1));
			$steps[$label] = $job->addStep($this->user, $output, $label, JobStep::TYPE_PRINT, $machine, 60);
		}
		if ($ready) {
			$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		}
		return array($job, $steps);
	}

	/**
	 * Labels of a machine's column ('queued' or 'waiting'), only the ZZ ones of this test
	 */
	private function column($machine, $part = 'queued')
	{
		$board = DesignTraceJobQueue::fetchBoard($this->db, $machine);
		return array_values(array_map(function ($i) {
			return $i['label'];
		}, array_filter($board[$machine][$part] ?? array(), function ($i) {
			return strpos($i['label'], 'ZZ') === 0;
		})));
	}

	public function testBoardOrderReorderAndMove()
	{
		if (!isModEnabled('resource')) {
			$this->markTestSkipped('Machines are Dolibarr resources');
		}
		$mk4 = $this->newMachine('ZZ-MK4');
		$x1 = $this->newMachine('ZZ-X1');
		list($a, $stepsA) = $this->newJob($mk4, array('ZZ A1', 'ZZ A2'));
		list($b, $stepsB) = $this->newJob($mk4, array('ZZ B1'));
		$this->newJob($mk4, array('ZZ Draft'), false);
		$this->assertSame(array('ZZ A1', 'ZZ A2', 'ZZ B1'), $this->column($mk4), 'Oldest job first; drafts are not queued');
		$this->assertSame(180, DesignTraceJobQueue::fetchBoard($this->db, $mk4)[$mk4]['minutes']);

		// Reorder by hand, and the shop floor follows
		$this->assertSame(1, DesignTraceJobQueue::reorder($this->user, $mk4, array($stepsB['ZZ B1']->id, $stepsA['ZZ A2']->id)), DesignTraceJobQueue::$error);
		$this->assertSame(array('ZZ B1', 'ZZ A2', 'ZZ A1'), $this->column($mk4), 'Named steps first, the rest after');
		$shop = array();
		foreach (designtraceShopfloorQueue($this->db, $mk4) as $item) {
			if (strpos($item['step']->label, 'ZZ') === 0) {
				$shop[] = $item['step']->label;
			}
		}
		$this->assertSame(array('ZZ B1', 'ZZ A2', 'ZZ A1'), $shop);

		// Arrow buttons
		$this->assertSame(1, DesignTraceJobQueue::move($this->user, $stepsA['ZZ A1']->id, -1), DesignTraceJobQueue::$error);
		$this->assertSame(array('ZZ B1', 'ZZ A1', 'ZZ A2'), $this->column($mk4));
		$this->assertSame(0, DesignTraceJobQueue::move($this->user, $stepsB['ZZ B1']->id, -1), 'Already first');

		// Being done comes first whatever the order
		$this->assertSame(1, $a->setStepStatus($this->user, $stepsA['ZZ A2'], JobStep::STATUS_DOING), (string) $a->error);
		$this->assertSame(array('ZZ A2', 'ZZ B1', 'ZZ A1'), $this->column($mk4));

		// Dropped on another machine: the step moves there; a started step does not
		$this->assertSame(1, DesignTraceJobQueue::reorder($this->user, $x1, array($stepsA['ZZ A1']->id)), DesignTraceJobQueue::$error);
		$this->assertSame(array('ZZ A1'), $this->column($x1));
		$this->assertSame(array('ZZ A2', 'ZZ B1'), $this->column($mk4));
		$this->assertSame(-1, DesignTraceJobQueue::reorder($this->user, $x1, array($stepsA['ZZ A2']->id)));

		// Steps of jobs that are not open cannot be reordered; nor by a reader
		$b->cancel($this->user);
		$this->assertSame(-1, DesignTraceJobQueue::reorder($this->user, $mk4, array($stepsB['ZZ B1']->id)));
		$this->assertSame(-1, DesignTraceJobQueue::reorder($this->newUser(array('job/read')), $mk4, array($stepsA['ZZ A2']->id)));
	}

	public function testWaitingStepsAndBoardHtml()
	{
		if (!isModEnabled('resource')) {
			$this->markTestSkipped('Machines are Dolibarr resources');
		}
		$mk4 = $this->newMachine('ZZ-MK4');
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$warehouse = $this->newWarehouse();
		$job->fk_warehouse = ($warehouse ? $warehouse->id : null);
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		$pcb = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ PCB', 'qty' => 1));
		$case = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ Case', 'qty' => 1));
		$job->addDependency($case, $pcb);
		$job->addStep($this->user, $pcb, 'ZZ Mill', JobStep::TYPE_MACHINE, 0, 30);
		$job->addStep($this->user, $case, 'ZZ Print case', JobStep::TYPE_PRINT, $mk4, 90);
		$job->addStep($this->user, $case, 'ZZ Sand case', JobStep::TYPE_POSTPROCESS, $mk4, 10);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);

		$this->assertSame(array(), $this->column($mk4), 'The case waits on the PCB');
		$this->assertSame(array('ZZ Print case', 'ZZ Sand case'), $this->column($mk4, 'waiting'), 'Later steps wait for the earlier ones');
		$board = DesignTraceJobQueue::fetchBoard($this->db);
		$this->assertContains('ZZ Mill', array_column($board[0]['queued'] ?? array(), 'label'), 'Steps without a machine have their own column');

		ob_start();
		designtracePrintMachineBoard($this->db, $this->user);
		$html = ob_get_clean();
		foreach (array('id="dt-board"', 'data-resource="'.$mk4.'"', 'ZZ Mill', 'ZZ Print case', 'draggable="true"', 'shopfloor.php?stepid=') as $needle) {
			$this->assertStringContainsString($needle, $html);
		}
		ob_start();
		designtracePrintMachineBoard($this->db, $this->newUser(array('job/read')));
		$html = ob_get_clean();
		$this->assertStringNotContainsString('draggable="true"', $html, 'Readers only look');
		$this->assertStringContainsString('data-canmove="0"', $html);
	}
}
