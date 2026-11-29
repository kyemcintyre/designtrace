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
 * \file        designtrace/test/phpunit/JobCardTest.php
 * \ingroup     designtrace
 * \brief       Job card blocks (lib/designtrace_job.lib.php): outputs, routes, attempts, buttons, confirmations, rights
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/designtrace/lib/designtrace_job.lib.php');

class JobCardTest extends DesignTraceTestCase
{
	private function render($job, $user = null)
	{
		global $db;
		$db = $this->db;
		ob_start();
		designtracePrintJobOutputs($job, new Form($this->db), $user ?: $this->user);
		return ob_get_clean();
	}

	private function buildJob()
	{
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$job->label = 'ZZ card job';
		$warehouse = $this->newWarehouse();
		$job->fk_warehouse = ($warehouse ? $warehouse->id : null);
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		$pcb = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ PCB', 'qty' => 1));
		$asm = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ Housing', 'qty' => 2));
		$job->addDependency($asm, $pcb);
		$job->addStep($this->user, $pcb, 'ZZ Mill', JobStep::TYPE_MACHINE, 0, 30);
		$print = $job->addStep($this->user, $asm, 'ZZ Print', JobStep::TYPE_PRINT, 0, 95);
		$product = new Product($this->db);
		$product->ref = 'ZZ-PLA-'.mt_rand(1000, 9999);
		$product->label = 'ZZ PLA black';
		$product->type = Product::TYPE_PRODUCT;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		$this->putInStock($product, $warehouse, 1000);
		$job->addMaterial($this->user, $print, $product->id, 42, 0, 1);
		return array($job, $pcb, $asm, $print);
	}

	public function testDraftShowsRoutesAndEditingForms()
	{
		list($job) = $this->buildJob();
		$html = $this->render($job);
		foreach (array('ZZ PCB', 'ZZ Housing', 'ZZ Mill', 'ZZ Print', 'ZZ PLA black', 'value="addstep"', 'value="addoutput"', 'value="addmaterial"', 'action=removestep') as $needle) {
			$this->assertStringContainsString($needle, $html);
		}
		$this->assertMatchesRegularExpression('/badge[^>]*>ZZ PCB/', $html, 'The housing waits on the PCB');
		$this->assertStringNotContainsString('value="recordattempt"', $html, 'Nothing is recorded on a draft');
		$buttons = designtraceJobButtons($job, $this->user);
		$this->assertStringContainsString('action=jobready', $buttons);
		$this->assertStringContainsString('action=delete', $buttons);
		$this->assertStringNotContainsString('action=jobdone', $buttons);
	}

	public function testReadyJobRecordsAttemptsAndShowsThem()
	{
		list($job, $pcb, $asm, $print) = $this->buildJob();
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$html = $this->render($job);
		$this->assertStringContainsString('value="recordattempt"', $html);
		$this->assertStringContainsString('action=setstepstatus', $html);

		$mill = $job->fetchSteps($pcb)[0];
		$job->recordAttempt($this->user, $mill, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'machine_minutes' => 31));
		$this->assertIsObject($job->recordAttempt($this->user, $print, JobAttempt::RESULT_FAILED, array('pct_complete' => 40, 'failure_reason' => 'spaghetti', 'qty_scrap' => 2, 'note' => 'ZZ came off the bed')), (string) $job->error);
		$job->fetch($job->id);
		$html = $this->render($job);
		$this->assertStringContainsString('ZZ came off the bed', $html);
		$this->assertStringContainsString('40%', $html);
		$this->assertStringContainsString('1 / 1', $html, 'PCB complete');
		$this->assertStringNotContainsString('action=removestep&stepid='.((int) $print->id), $html);
		$this->assertStringContainsString('action=jobdone', designtraceJobButtons($job, $this->user));
	}

	public function testReadOnlyUserSeesNoForms()
	{
		list($job) = $this->buildJob();
		$reader = $this->newUser(array('job/read'));
		$html = $this->render($job, $reader);
		$this->assertStringContainsString('ZZ Mill', $html);
		$this->assertStringNotContainsString('<form', $html);
		$this->assertStringNotContainsString('action=removestep', $html);
	}

	public function testConfirmationsAndTabs()
	{
		global $conf;
		list($job) = $this->buildJob();
		$form = new Form($this->db);
		if (empty($conf->browser->layout)) {
			$conf->browser->layout = 'classic';	// Set by main.inc.php in a browser, not on the command line
		}
		$this->assertStringContainsString('confirm_jobready', designtraceJobFormConfirm('jobready', $job, $form));
		$this->assertStringContainsString('confirm_jobcancel', designtraceJobFormConfirm('jobcancel', $job, $form));
		$this->assertSame('', designtraceJobFormConfirm('somethingelse', $job, $form));
		$this->assertSame('card', jobPrepareHead($job)[0][2]);
	}

	public function testConfidentialPartsAreMaskedForOthers()
	{
		$design = $this->newDesign(array('label' => 'ZZ Secret design', 'confidential' => 1), true);
		$revision = $this->newRevision($this->newComponent($design, Component::TYPE_PART, 'ZZ Secret bracket'), true);
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $revision->id, 'qty' => 1));
		$this->assertIsObject($output, (string) $job->error);

		$other = $this->newUser(array('job/read', 'job/write', 'design/read', 'componentrevision/read'));
		$html = $this->render($job, $other);
		$this->assertStringContainsString('Confidential part', $html);
		$this->assertStringNotContainsString('<strong>'.$revision->ref.'</strong>', $html, 'Not the ref (it may be the form\'s placeholder)');
		$this->assertStringNotContainsString('componentrevision_card.php?id='.((int) $revision->id), $html, 'Nor a link to the revision');
		$mine = $this->render($job);
		$this->assertStringContainsString('<strong>'.$revision->ref.'</strong>', $mine, 'Users who can see the design see it');
		$this->assertStringContainsString('componentrevision_card.php?id='.((int) $revision->id), $mine);
		$this->assertSame($revision->ref, $job->getOutputLabel($output, false), 'Stored data keeps the real label');

		$this->assertFalse(is_object($job->addOutput($other, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $revision->id, 'qty' => 1))), 'Cannot add a confidential revision by its ref');
		$this->assertStringContainsString('confidential', (string) $job->error);
	}
}
