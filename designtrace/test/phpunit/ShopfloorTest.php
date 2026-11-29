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
 * \file        designtrace/test/phpunit/ShopfloorTest.php
 * \ingroup     designtrace
 * \brief       Shop floor page (lib/designtrace_shopfloor.lib.php): queue, step and job views, attempt photos
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/designtrace/lib/designtrace_shopfloor.lib.php');

class ShopfloorTest extends DesignTraceTestCase
{
	/** 1×1 transparent PNG */
	const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	/**
	 * Ready job: a PCB (milled, then checked) and a housing (printed) that waits on the PCB
	 *
	 * @return array{0:Job,1:JobOutput,2:JobOutput,3:JobStep,4:JobStep,5:JobStep}
	 */
	private function buildReadyJob()
	{
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$job->label = 'ZZ shop floor job';
		$warehouse = $this->newWarehouse();
		$job->fk_warehouse = ($warehouse ? $warehouse->id : null);
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		$pcb = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ PCB', 'qty' => 2));
		$housing = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ Housing', 'qty' => 3));
		$this->assertSame(1, $job->addDependency($housing, $pcb), (string) $job->error);
		$mill = $job->addStep($this->user, $pcb, 'ZZ Mill', JobStep::TYPE_MACHINE, 0, 30);
		$check = $job->addStep($this->user, $pcb, 'ZZ Check', JobStep::TYPE_QC);
		$print = $job->addStep($this->user, $housing, 'ZZ Print', JobStep::TYPE_PRINT, 0, 95);
		$product = new Product($this->db);
		$product->ref = 'ZZ-PETG-'.mt_rand(1000, 9999);
		$product->label = 'ZZ PETG grey';
		$product->type = Product::TYPE_PRODUCT;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		$this->putInStock($product, $warehouse, 500);
		$job->addMaterial($this->user, $print, $product->id, 60);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		return array($job, $pcb, $housing, $mill, $check, $print);
	}

	/**
	 * Queue items of one job, as "state:step label[:waiting]"
	 */
	private function queueOf($job, $resourceId = 0)
	{
		$items = array();
		foreach (designtraceShopfloorQueue($this->db, $resourceId) as $item) {
			if ((int) $item['job']->id === (int) $job->id) {
				$items[] = $item['state'].':'.$item['step']->label.($item['waiting'] !== '' ? ':waits' : '');
			}
		}
		return $items;
	}

	private function capture(callable $print)
	{
		ob_start();
		$print();
		return ob_get_clean();
	}

	public function testQueueShowsNextStepsThenWhatIsBeingDone()
	{
		list($job, $pcb, , $mill) = $this->buildReadyJob();
		$this->assertSame(array('next:ZZ Mill', 'next:ZZ Print:waits'), $this->queueOf($job), 'First step of each output; the housing waits on the PCB');

		$this->assertSame(1, $job->setStepStatus($this->user, $mill, JobStep::STATUS_DOING), (string) $job->error);
		$this->assertSame(array('doing:ZZ Mill', 'next:ZZ Check', 'next:ZZ Print:waits'), $this->queueOf($job), 'Steps being done come first');

		$this->assertIsObject($job->recordAttempt($this->user, $mill, JobAttempt::RESULT_SUCCESS, array('qty_good' => 2)), (string) $job->error);
		$this->assertSame(2.0, designtraceShopfloorStepGood($this->db, (int) $mill->id));
		$mill->fetch($mill->id);
		$this->assertSame(1, $job->setStepStatus($this->user, $mill, JobStep::STATUS_DONE), (string) $job->error);
		$this->assertSame(array('next:ZZ Check', 'next:ZZ Print:waits'), $this->queueOf($job), 'The PCB counts from its last step: still waiting');
		$check = $job->fetchSteps($pcb)[1];
		$this->assertIsObject($job->recordAttempt($this->user, $check, JobAttempt::RESULT_SUCCESS, array('qty_good' => 2)), (string) $job->error);
		$this->assertSame(array('doing:ZZ Check', 'next:ZZ Print'), $this->queueOf($job), 'The PCB is complete, so the housing no longer waits');

		$this->assertSame(array(), $this->queueOf($job, 999999999), 'A machine filter keeps only its steps');
		$job->cancel($this->user);
		$this->assertSame(array(), $this->queueOf($job), 'Cancelled jobs leave the queue');
	}

	public function testQueueAndJobViews()
	{
		list($job) = $this->buildReadyJob();
		$queue = $this->capture(function () {
			designtracePrintShopfloorQueue($this->db, $this->user);
		});
		$this->assertStringContainsString('ZZ Mill', $queue);
		$this->assertStringContainsString('sf-card-waiting', $queue);
		$this->assertStringContainsString('shopfloor.php?stepid=', $queue);

		$html = $this->capture(function () use ($job) {
			designtracePrintShopfloorJob($this->db, $this->user, $job);
		});
		foreach (array('ZZ PCB', 'ZZ Housing', 'ZZ Mill', 'ZZ Check', 'ZZ Print', '0 / 2', 'job_card.php?id='.((int) $job->id)) as $needle) {
			$this->assertStringContainsString($needle, $html);
		}
	}

	public function testStepViewHasButtonsAndThePrefilledAttemptForm()
	{
		list($job, $pcb, $housing, $mill, , $print) = $this->buildReadyJob();
		$html = $this->capture(function () use ($job, $pcb, $mill) {
			designtracePrintShopfloorStep($this->db, $this->user, $job, $pcb, $mill);
		});
		foreach (array('value="stepstatus"', 'value="recordattempt"', 'enctype="multipart/form-data"', 'name="photos[]"', 'capture="environment"', 'name="machine_minutes" value="30"', 'name="qty_good" value="2"') as $needle) {
			$this->assertStringContainsString($needle, $html);
		}
		$this->assertStringContainsString('sf-btn-start', $html);

		// The housing waits on the PCB: no Start button, but the warning
		$html = $this->capture(function () use ($job, $housing, $print) {
			designtracePrintShopfloorStep($this->db, $this->user, $job, $housing, $print);
		});
		$this->assertStringNotContainsString('sf-btn-start', $html);
		$this->assertStringContainsString('ZZ PCB', $html);
		$this->assertStringContainsString('ZZ PETG grey', $html);
		$this->assertStringContainsString('name="mat_qty[', $html);

		// Part of the run done: the form offers what is left
		$this->assertIsObject($job->recordAttempt($this->user, $mill, JobAttempt::RESULT_PARTIAL, array('qty_good' => 1, 'qty_scrap' => 1, 'pct_complete' => 50, 'failure_reason' => 'adhesion', 'note' => 'ZZ one lifted')), (string) $job->error);
		$mill->fetch($mill->id);
		$html = $this->capture(function () use ($job, $pcb, $mill) {
			designtracePrintShopfloorStep($this->db, $this->user, $job, $pcb, $mill);
		});
		$this->assertStringContainsString('name="qty_good" value="1"', $html);
		$this->assertStringContainsString('ZZ one lifted', $html);
		$this->assertStringContainsString('50%', $html);
	}

	public function testReaderSeesNoForms()
	{
		list($job, $pcb, , $mill) = $this->buildReadyJob();
		$reader = $this->newUser(array('job/read'));
		$html = $this->capture(function () use ($job, $pcb, $mill, $reader) {
			designtracePrintShopfloorStep($this->db, $reader, $job, $pcb, $mill);
		});
		$this->assertStringContainsString('ZZ Mill', $html);
		$this->assertStringNotContainsString('<form', $html);

		$operator = $this->newUser(array('job/read', 'job/attempt'));
		$html = $this->capture(function () use ($job, $pcb, $mill, $operator) {
			designtracePrintShopfloorStep($this->db, $operator, $job, $pcb, $mill);
		});
		$this->assertStringContainsString('value="recordattempt"', $html, 'The attempt right is enough on the shop floor');
	}

	public function testAttemptPhotos()
	{
		list($job, , , $mill) = $this->buildReadyJob();
		$attempt = $job->recordAttempt($this->user, $mill, JobAttempt::RESULT_FAILED, array('pct_complete' => 20, 'failure_reason' => 'adhesion', 'qty_scrap' => 1));
		$this->assertIsObject($attempt, (string) $job->error);

		$png = base64_decode(self::PNG);
		$first = $job->addAttemptPhoto($this->user, $attempt, $this->tmpFile($png), 'bed.png', 0);
		$this->assertSame('a'.((int) $attempt->id).'-bed.png', $first, (string) $job->error);
		$second = $job->addAttemptPhoto($this->user, $attempt, $this->tmpFile($png), 'bed.png', 0);
		$this->assertSame('a'.((int) $attempt->id).'-bed-2.png', $second, 'A taken name gets a number');

		$this->assertSame(-1, $job->addAttemptPhoto($this->user, $attempt, $this->tmpFile('<?php echo 1;'), 'evil.png', 0), 'Content must be a picture');
		$this->assertSame(-1, $job->addAttemptPhoto($this->user, $attempt, $this->tmpFile($png), 'pic.svg', 0), 'Only bitmap extensions');

		$photos = $job->fetchAttemptPhotos();
		$this->assertEqualsCanonicalizing(array($first, $second), $photos[(int) $attempt->id] ?? null, 'Both kept (taken in the same second, so in either order)');
		$this->assertNotSame('', $job->getPhotoPath($first));
		$this->assertSame('', $job->getPhotoPath('../'.$first), 'No path outside the photo folder');
		$this->assertSame('', $job->getPhotoPath('a1-missing.png'));

		$html = $this->capture(function () use ($job, $mill) {
			$output = $job->getStepOutput($mill);
			designtracePrintShopfloorStep($this->db, $this->user, $job, $output, $mill);
		});
		$this->assertStringContainsString('job_photo.php?id='.((int) $job->id).'&amp;file='.urlencode($first), $html);

		// Another job's attempt is refused
		list($other) = $this->buildReadyJob();
		$this->assertSame(-1, $other->addAttemptPhoto($this->user, $attempt, $this->tmpFile($png), 'x.png', 0));
	}
}
