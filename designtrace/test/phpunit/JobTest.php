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
 * \file        designtrace/test/phpunit/JobTest.php
 * \ingroup     designtrace
 * \brief       Production jobs (phase 1): types, outputs, routes, materials, attempts, dependencies, workflow
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';


class JobTest extends DesignTraceTestCase
{
	private function newProduct($ref, $type = Product::TYPE_PRODUCT)
	{
		$product = new Product($this->db);
		$product->ref = 'ZZ-'.$ref.'-'.dol_print_date(dol_now(), '%H%M%S').mt_rand(100, 999);
		$product->label = $ref;
		$product->type = $type;
		$product->status = 1;
		$product->status_buy = 1;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		return $product;
	}

	private function newJob($props)
	{
		$job = new Job($this->db);
		foreach ($props as $key => $value) {
			$job->$key = $value;
		}
		$this->assertGreaterThan(0, $job->create($this->user), 'Create job: '.((string) $job->error));
		return $job;
	}

	private function releasedRevision($label = 'Bracket')
	{
		$part = $this->newComponent($this->newDesign(), Component::TYPE_PART, $label);
		return $this->newRevision($part, true);
	}

	public function testTypesTakeCustomerFromOrderAndTicket()
	{
		$soc = $this->newCustomer();
		$order = $this->newOrder($soc->id, true, false, array(array(10, 2)));
		$job = $this->newJob(array('job_type' => Job::TYPE_ORDER, 'fk_commande' => $order->id));
		$this->assertSame((int) $soc->id, (int) $job->fk_soc);
		$this->assertStringStartsWith('(PROV', $job->ref);
		$this->assertSame(Job::STATUS_DRAFT, (int) $job->status);

		$this->assertSame(-1, (new Job($this->db))->create($this->user), 'An order job needs its order');
		$draft = $this->newOrder($soc->id, false);
		$bad = new Job($this->db);
		$bad->fk_commande = $draft->id;
		$this->assertSame(-1, $bad->create($this->user), 'Not a draft order');

		$ticket = $this->newTicket($soc->id);
		$rework = $this->newJob(array('job_type' => Job::TYPE_REWORK, 'fk_ticket' => $ticket->id, 'billable' => 0));
		$this->assertSame((int) $soc->id, (int) $rework->fk_soc);
		$this->assertSame(0, (int) $rework->billable, 'Warranty rework');

		$internal = $this->newJob(array('job_type' => Job::TYPE_INTERNAL, 'billable' => 0, 'fk_commande' => $order->id));
		$this->assertSame(1, (int) $internal->billable, 'Only rework can be warranty');
		$this->assertEmpty($internal->fk_commande, 'Only order jobs keep an order');
	}

	public function testOutputsFromOrderLinesRevisionsAndProducts()
	{
		$soc = $this->newCustomer();
		$order = $this->newOrder($soc->id, true, false, array(array(10, 3)));
		$order->fetch_lines();
		$job = $this->newJob(array('job_type' => Job::TYPE_ORDER, 'fk_commande' => $order->id));
		$rev = $this->releasedRevision();

		$out = $job->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $order->lines[0]->id, 'fk_revision' => $rev->id));
		$this->assertIsObject($out, (string) $job->error);
		$this->assertEquals(3, (float) $out->qty, 'Quantity from the order line');

		$other = $this->newOrder($soc->id, true, false, array(array(10, 1)));
		$other->fetch_lines();
		$this->assertSame(-1, $job->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $other->lines[0]->id)), 'Line of another order');

		$draftrev = $this->newRevision($this->newComponent($this->newDesign(), Component::TYPE_PART, 'Draft one'));
		$this->assertSame(-1, $job->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $draftrev->id, 'qty' => 1)), 'Order jobs need released revisions');
		$this->assertIsObject($job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'Customer STL: gear', 'qty' => 4)), (string) $job->error);
		$this->assertSame(-1, $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT)), 'Product or label needed');

		$proto = $this->newJob(array('job_type' => Job::TYPE_PROTOTYPE));
		$this->assertIsObject($proto->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $draftrev->id)), 'Prototypes may print a draft: '.((string) $proto->error));
		$this->assertSame(-1, $proto->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $order->lines[0]->id)), 'No order lines without an order');
		$this->assertSame(2, count($job->fetchOutputs()));
	}

	public function testReadyNeedsRoutesAndGivesTheNumber()
	{
		$job = $this->newJob(array('job_type' => Job::TYPE_INTERNAL, 'label' => 'Tractor kit'));
		$this->assertSame(-1, $job->setReady($this->user), 'No output');
		$out = $job->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $this->releasedRevision()->id, 'qty' => 2));
		$this->assertSame(-1, $job->setReady($this->user), 'Output without a step');
		$this->assertIsObject($job->addStep($this->user, $out, '', JobStep::TYPE_PRINT, 0, 95));
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertMatchesRegularExpression('/^JOB-\d{4,}$/', $job->ref);
		$this->assertSame(Job::STATUS_READY, (int) $job->status);
		$this->assertSame(-1, $job->delete($this->user), 'Only drafts are deleted');
		$this->assertSame(-1, $job->setDone($this->user), 'Not started');
		$this->assertSame(1, $job->cancel($this->user));
		$this->assertFalse($job->canEdit());
	}

	public function testAttemptsDriveGoodAndScrapAndTheWorkflow()
	{
		$warehouse = $this->newWarehouse();	// The filament moves through it when the Stock module is on
		$job = $this->newJob(array('job_type' => Job::TYPE_INTERNAL, 'fk_warehouse' => $warehouse ? $warehouse->id : null));
		$out = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'Plate', 'qty' => 2));
		$print = $job->addStep($this->user, $out, 'Print', JobStep::TYPE_PRINT);
		$sand = $job->addStep($this->user, $out, 'Sand', JobStep::TYPE_POSTPROCESS);
		$filament = $this->newProduct('PLA');
		$this->putInStock($filament, $warehouse, 1000);
		$this->assertIsObject($job->addMaterial($this->user, $print, $filament->id, 42.5), (string) $job->error);
		$this->assertSame(-1, $job->recordAttempt($this->user, $print, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'Draft: nothing recorded');
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);

		$this->assertSame(-1, $job->recordAttempt($this->user, $print, JobAttempt::RESULT_FAILED, array('pct_complete' => 60)), 'Failure needs a reason');
		$failed = $job->recordAttempt($this->user, $print, JobAttempt::RESULT_FAILED, array('pct_complete' => 60, 'failure_reason' => 'layershift', 'qty_scrap' => 2, 'machine_minutes' => 57));
		$this->assertIsObject($failed, (string) $job->error);
		$this->assertSame(1, (int) $failed->num);
		$this->assertEquals(0, (float) $failed->qty_good, 'A failed run has no good parts');
		$job->fetch($job->id);
		$this->assertSame(Job::STATUS_INPROGRESS, (int) $job->status, 'First attempt starts the job');
		$print->fetch($print->id);
		$this->assertSame(JobStep::STATUS_DOING, (int) $print->status);

		$ok = $job->recordAttempt($this->user, $print, JobAttempt::RESULT_SUCCESS, array('qty_good' => 2, 'machine_minutes' => 95));
		$this->assertSame(2, (int) $ok->num);
		$out->fetch($out->id);
		$this->assertEquals(0, (float) $out->qty_good, 'Good parts count from the last step of the route');
		$this->assertEquals(2, (float) $out->qty_scrap, 'Scrap counts from every step');
		$this->assertSame(-1, $job->setDone($this->user), 'Sanding not done');

		$this->assertIsObject($job->recordAttempt($this->user, $sand, JobAttempt::RESULT_PARTIAL, array('qty_good' => 1, 'qty_scrap' => 1, 'failure_reason' => 'operator')));
		$this->assertSame(-1, $job->setDone($this->user), '1 of 2');
		$this->assertIsObject($job->recordAttempt($this->user, $sand, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)));
		$out->fetch($out->id);
		$this->assertEquals(2, (float) $out->qty_good);
		$this->assertEquals(3, (float) $out->qty_scrap);
		$this->assertSame(-1, $job->removeStep($this->user, $sand), 'Steps with attempts stay');

		$this->assertSame(1, $job->setDone($this->user), (string) $job->error);
		$this->assertSame(1, $job->reopen($this->user));
		$this->assertSame(1, $job->setDone($this->user));
		$this->assertSame(1, $job->close($this->user));
		$this->assertSame(-1, $job->cancel($this->user), 'Closed jobs stay closed');
	}

	public function testSkippingTheLastStepCountsTheOneBefore()
	{
		$job = $this->newJob(array('job_type' => Job::TYPE_INTERNAL));
		$out = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'Knob', 'qty' => 1));
		$print = $job->addStep($this->user, $out, 'Print', JobStep::TYPE_PRINT);
		$paint = $job->addStep($this->user, $out, 'Paint', JobStep::TYPE_PAINT);
		$job->setReady($this->user);
		$job->recordAttempt($this->user, $print, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1));
		$out->fetch($out->id);
		$this->assertEquals(0, (float) $out->qty_good);
		$this->assertSame(1, $job->setStepStatus($this->user, $paint, JobStep::STATUS_SKIPPED), (string) $job->error);
		$out->fetch($out->id);
		$this->assertEquals(1, (float) $out->qty_good);
		$this->assertSame(-1, $job->recordAttempt($this->user, $paint, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'No attempt on a skipped step');
		$this->assertStringContainsString('finished or skipped', (string) $job->error);
		$this->assertSame(1, $job->setStepStatus($this->user, $print, JobStep::STATUS_DONE), (string) $job->error);
		$this->assertSame(-1, $job->recordAttempt($this->user, $print, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'Nor on a finished one');
		$this->assertSame(1, $job->setStepStatus($this->user, $print, JobStep::STATUS_TODO), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $print, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'Back to To do: recorded again');
		$job->fetch($job->id);
		$this->assertSame(1, $job->setDone($this->user), (string) $job->error);
	}

	public function testDependenciesHoldBackTheAssembly()
	{
		$job = $this->newJob(array('job_type' => Job::TYPE_INTERNAL));
		$pcb = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'PCB', 'qty' => 1));
		$asm = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'Assembly', 'qty' => 1));
		$mill = $job->addStep($this->user, $pcb, 'Mill', JobStep::TYPE_MACHINE);
		$build = $job->addStep($this->user, $asm, 'Build', JobStep::TYPE_ASSEMBLE);
		$this->assertSame(1, $job->addDependency($asm, $pcb));
		$this->assertSame(0, $job->addDependency($asm, $pcb), 'Already there');
		$this->assertSame(-1, $job->addDependency($pcb, $asm), 'No cycles');
		$this->assertSame(-1, $job->addDependency($pcb, $pcb), 'Not on itself');
		$job->setReady($this->user);

		$this->assertSame(-1, $job->recordAttempt($this->user, $build, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'PCB not made yet');
		$this->assertSame(-1, $job->setStepStatus($this->user, $build, JobStep::STATUS_DOING));
		$this->assertIsObject($job->recordAttempt($this->user, $mill, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)));
		$this->assertIsObject($job->recordAttempt($this->user, $build, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), (string) $job->error);
	}

	public function testCreatedFromARevisionGetsItAsFirstOutput()
	{
		$draftrev = $this->newRevision($this->newComponent($this->newDesign(), Component::TYPE_PART, 'Proto'));
		$proto = $this->newJob(array('job_type' => Job::TYPE_PROTOTYPE, 'create_from_revision' => $draftrev->id));
		$outputs = $proto->fetchOutputs();
		$this->assertCount(1, $outputs);
		$this->assertSame((int) $draftrev->id, (int) $outputs[0]->fk_revision);

		$before = $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_job");
		$internal = new Job($this->db);
		$internal->job_type = Job::TYPE_INTERNAL;
		$internal->create_from_revision = $draftrev->id;
		$this->assertSame(-1, $internal->create($this->user), 'Internal jobs need a released revision');
		$this->assertSame(0, (int) $internal->id);
		$this->assertStringContainsString($draftrev->ref, (string) $internal->error);
		$this->assertSame($before, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_job"), 'No job left behind');
	}

	public function testEditingAndDeletingADraft()
	{
		$job = $this->newJob(array('job_type' => Job::TYPE_INTERNAL));
		$a = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'A'));
		$b = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'B'));
		$step = $job->addStep($this->user, $a, '', JobStep::TYPE_QC);
		$this->assertSame('QC', $step->label, 'Default label from the type');
		$this->assertSame(-1, $job->addStep($this->user, $a, 'x', 99), 'Unknown type');
		$material = $job->addMaterial($this->user, $step, $this->newProduct('IPA')->id, 5);
		$this->assertSame(1, $job->removeMaterial($this->user, $material));
		$job->addDependency($b, $a);
		$this->assertSame(1, $job->setOutputQty($this->user, $b, 5));
		$this->assertSame(1, $job->removeOutput($this->user, $a), (string) $job->error);
		$this->assertSame(array(), $job->getDependencies((int) $b->id), 'Its dependencies go with it');
		$c = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'C'));
		$this->assertGreaterThan((int) $b->position, (int) $c->position, 'Added at the end');
		$id = $job->id;
		$this->assertSame(1, $job->delete($this->user), (string) $job->error);
		$this->assertSame(0, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_joboutput WHERE fk_job = ".((int) $id)));
	}

	public function testNumberingWithAMaskOfYourOwn()
	{
		$this->setConst('DESIGNTRACE_JOB_ADDON', 'mod_job_advanced');
		$this->setConst('DESIGNTRACE_JOB_ADVANCED_MASK', 'PJ{yy}-{0000}');
		$job = $this->newJob(array('job_type' => Job::TYPE_INTERNAL, 'label' => 'ZZ masked'));
		$out = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ plate', 'qty' => 1));
		$this->assertIsObject($job->addStep($this->user, $out, '', JobStep::TYPE_PRINT));
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertMatchesRegularExpression('/^PJ'.dol_print_date(dol_now(), '%y').'-\d{4}$/', $job->ref);

		$this->setConst('DESIGNTRACE_JOB_ADVANCED_MASK', null);
		$other = $this->newJob(array('job_type' => Job::TYPE_INTERNAL, 'label' => 'ZZ no mask'));
		$out = $other->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ plate', 'qty' => 1));
		$other->addStep($this->user, $out, '', JobStep::TYPE_PRINT);
		$this->assertSame(-1, $other->setReady($this->user), 'No mask set up: no number');
	}
}
