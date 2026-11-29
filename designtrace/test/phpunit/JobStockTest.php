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
 * \file        designtrace/test/phpunit/JobStockTest.php
 * \ingroup     designtrace
 * \brief       Production jobs, phase 2 (class/jobstock.class.php): consumption on attempts, lots, serials, reservations, stock in
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/entrepot.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/stock/class/mouvementstock.class.php';

class JobStockTest extends DesignTraceTestCase
{
	private $warehouse;

	protected function setUp(): void
	{
		parent::setUp();
		if (!isModEnabled('stock')) {
			$this->markTestSkipped('The Stock module is off');
		}
		$this->warehouse = new Entrepot($this->db);
		$this->warehouse->ref = 'ZZ-WS-'.mt_rand(10000, 99999);
		$this->warehouse->label = 'ZZ workshop';
		$this->warehouse->statut = 1;
		$this->assertGreaterThan(0, $this->warehouse->create($this->user), (string) $this->warehouse->error);
	}

	private function newProduct($label, $type = Product::TYPE_PRODUCT, $batch = 0, $stock = 0.0, $lots = array())
	{
		$product = new Product($this->db);
		$product->ref = 'ZZ-'.$label.'-'.mt_rand(100000, 999999);
		$product->label = $label;
		$product->type = $type;
		$product->status = 1;
		$product->status_buy = 1;
		$product->status_batch = $batch;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		if ($stock > 0) {
			$this->receive($product, $stock);
		}
		foreach ($lots as $lot => $qty) {
			$this->receive($product, $qty, $lot);
		}
		$product->fetch($product->id);
		return $product;
	}

	private function receive($product, $qty, $lot = '')
	{
		$movement = new MouvementStock($this->db);
		$this->assertGreaterThan(0, $movement->reception($this->user, $product->id, $this->warehouse->id, $qty, 1.5, 'ZZ seed', '', '', $lot), implode(', ', (array) $movement->errors));
	}

	private function stockOf($product, $lot = null)
	{
		if ($lot !== null) {
			foreach (DesignTraceJobStock::fetchLots($this->db, (int) $product->id, (int) $this->warehouse->id) as $row) {
				if ($row['batch'] === $lot) {
					return (float) $row['qty'];
				}
			}
			return 0.0;
		}
		$product->load_stock('novirtual');
		return (float) ($product->stock_warehouse[(int) $this->warehouse->id]->real ?? 0);
	}

	/**
	 * Ready internal job making $qty of one output with one print step that plans $planned of $material per run
	 */
	private function readyJob($material, $planned, $qty = 1, $props = array(), $reserve = 0)
	{
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$job->fk_warehouse = $this->warehouse->id;
		foreach ($props as $key => $value) {
			$job->$key = $value;
		}
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ part', 'qty' => $qty, 'fk_product' => $props['output_product'] ?? 0));
		$step = $job->addStep($this->user, $output, 'Print', JobStep::TYPE_PRINT);
		$this->assertIsObject($job->addMaterial($this->user, $step, $material->id, $planned, 0, $reserve), (string) $job->error);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		return array($job, $output, $step);
	}

	public function testAttemptsTakeUsedAndWasteOffTheShelf()
	{
		$pla = $this->newProduct('PLA', Product::TYPE_PRODUCT, 0, 1000);
		list($job, $output, $step) = $this->readyJob($pla, 40, 2);

		$failed = $job->recordAttempt($this->user, $step, JobAttempt::RESULT_FAILED, array('pct_complete' => 25, 'failure_reason' => 'adhesion'));
		$this->assertIsObject($failed, (string) $job->error);
		$this->assertEqualsWithDelta(990, $this->stockOf($pla), 0.001, 'Failed at 25%: 10 g wasted');
		$lines = DesignTraceJobStock::fetchConsumption($this->db, (int) $job->id, (int) $failed->id);
		$this->assertCount(1, $lines);
		$this->assertSame(JobConsumption::KIND_WASTE, (int) $lines[0]->kind);
		$this->assertGreaterThan(0, (int) $lines[0]->fk_stock_mouvement);
		$this->assertEqualsWithDelta(1.5, (float) $lines[0]->unit_cost, 0.001, 'Average cost when posted');
		$label = $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."stock_mouvement WHERE rowid = ".((int) $lines[0]->fk_stock_mouvement)." AND label LIKE '".$this->db->escape($job->ref)."%' AND fk_origin = ".((int) $job->id)." AND origintype = 'job@designtrace'");
		$this->assertSame(1, $label, 'Movement labelled with the job and its origin set');

		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 2)));
		$this->assertEqualsWithDelta(950, $this->stockOf($pla), 0.001, 'Success: the plan');
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'materials' => array(0 => array('qty' => 99)))), 'An override for another material is ignored');
		$materials = $job->fetchMaterials($step);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_PARTIAL, array('qty_good' => 1, 'failure_reason' => 'supports', 'materials' => array((int) $materials[0]->id => array('qty' => 55)))));
		$this->assertEqualsWithDelta(855, $this->stockOf($pla), 0.001, 'Override: what was actually used');

		$summary = DesignTraceJobStock::getSummary($job)[(int) $pla->id];
		$this->assertEqualsWithDelta(160, $summary['planned'], 0.001, '4 runs of 40');
		$this->assertEqualsWithDelta(135, $summary['used'], 0.001);
		$this->assertEqualsWithDelta(10, $summary['waste'], 0.001);
		$this->assertEqualsWithDelta(15, $summary['cost_waste'], 0.001);
	}

	public function testNothingIsWrittenWhenThePlanCannotBePosted()
	{
		$pla = $this->newProduct('PLA', Product::TYPE_PRODUCT, 0, 100);
		list($job, , $step) = $this->readyJob($pla, 40);
		$job->fk_warehouse = null;
		$this->assertSame(-1, $job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)));
		$this->assertNotSame('', (string) $job->error, 'No warehouse');
		$this->assertCount(0, $job->fetchAttempts($step), 'No attempt recorded');
		$this->assertEqualsWithDelta(100, $this->stockOf($pla), 0.001);
	}

	public function testServicesAreRecordedWithoutMovement()
	{
		$labour = $this->newProduct('Sanding', Product::TYPE_SERVICE);
		list($job, , $step) = $this->readyJob($labour, 0.5);
		$attempt = $job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1));
		$lines = DesignTraceJobStock::fetchConsumption($this->db, (int) $job->id, (int) $attempt->id);
		$this->assertCount(1, $lines);
		$this->assertEmpty($lines[0]->fk_stock_mouvement);
	}

	public function testLotsAreTakenOldestFirstOrAsGiven()
	{
		if (!isModEnabled('productbatch')) {
			$this->markTestSkipped('Lots and serials module off');
		}
		$resin = $this->newProduct('Resin', Product::TYPE_PRODUCT, 1, 0, array('LOT-A' => 30, 'LOT-B' => 100));
		list($job, , $step) = $this->readyJob($resin, 50, 3);
		$attempt = $job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1));
		$this->assertIsObject($attempt, (string) $job->error);
		$this->assertEqualsWithDelta(0, $this->stockOf($resin, 'LOT-A'), 0.001, 'Oldest lot used up first');
		$this->assertEqualsWithDelta(80, $this->stockOf($resin, 'LOT-B'), 0.001);
		$this->assertCount(2, DesignTraceJobStock::fetchConsumption($this->db, (int) $job->id, (int) $attempt->id), 'One line per lot');

		$materials = $job->fetchMaterials($step);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'materials' => array((int) $materials[0]->id => array('batch' => 'LOT-B')))));
		$this->assertEqualsWithDelta(30, $this->stockOf($resin, 'LOT-B'), 0.001);
		$this->assertSame(-1, $job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'Only 30 left for a plan of 50');
		$this->assertStringContainsString($resin->ref, (string) $job->error);
	}

	public function testSerialsAreRequiredWhenAsked()
	{
		$board = $this->newProduct('Controller', Product::TYPE_PRODUCT, 0, 5);
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		$job->fk_warehouse = $this->warehouse->id;
		$job->create($this->user);
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ unit'));
		$step = $job->addStep($this->user, $output, 'Assemble', JobStep::TYPE_ASSEMBLE);
		$material = $job->addMaterial($this->user, $step, $board->id, 1, 1);
		$job->setReady($this->user);
		$this->assertSame(-1, $job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), 'Serial required');
		$attempt = $job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'materials' => array((int) $material->id => array('batch' => 'SN-0042'))));
		$this->assertIsObject($attempt, (string) $job->error);
		$this->assertSame('SN-0042', DesignTraceJobStock::fetchConsumption($this->db, (int) $job->id, (int) $attempt->id)[0]->batch);
	}

	public function testReservationsAreLiveAndReleasedOnCancel()
	{
		$pcb = $this->newProduct('PCB', Product::TYPE_PRODUCT, 0, 4);
		list($job, , $step) = $this->readyJob($pcb, 2, 3, array(), 1);
		$this->assertNotEmpty($job->warnings, '6 needed, 4 in stock');
		$this->assertEqualsWithDelta(6, DesignTraceJobStock::getReservedQty($this->db, (int) $pcb->id), 0.001);
		$this->assertEqualsWithDelta(0, DesignTraceJobStock::getReservedQty($this->db, (int) $pcb->id, (int) $job->id), 0.001, 'Not counted against itself');
		$job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1));
		$this->assertEqualsWithDelta(4, DesignTraceJobStock::getReservedQty($this->db, (int) $pcb->id), 0.001, '2 parts still to make');
		$this->assertSame(1, $job->cancel($this->user));
		$this->assertEqualsWithDelta(0, DesignTraceJobStock::getReservedQty($this->db, (int) $pcb->id), 0.001);
	}

	public function testDoneStocksInTheGoodPartsOnce()
	{
		$pla = $this->newProduct('PLA', Product::TYPE_PRODUCT, 0, 500);
		$kit = $this->newProduct('Tractor kit');
		list($job, $output, $step) = $this->readyJob($pla, 10, 2, array('stock_in' => 1, 'output_product' => $kit->id));
		$job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 2));
		$this->assertSame(1, $job->setDone($this->user), (string) $job->error);
		$this->assertEqualsWithDelta(2, $this->stockOf($kit), 0.001);
		$output->fetch($output->id);
		$this->assertEqualsWithDelta(2, (float) $output->qty_stocked, 0.001);

		$this->assertSame(1, $job->reopen($this->user));
		$this->assertSame(1, $job->setDone($this->user));
		$this->assertEqualsWithDelta(2, $this->stockOf($kit), 0.001, 'Not stocked in twice');

		$plain = $this->readyJob($pla, 10, 1, array('stock_in' => 1))[0];
		$plain->recordAttempt($this->user, $plain->fetchSteps($plain->fetchOutputs()[0])[0], JobAttempt::RESULT_SUCCESS, array('qty_good' => 1));
		$this->assertSame(1, $plain->setDone($this->user));
		$this->assertNotEmpty($plain->warnings, 'No product: done, with a warning');
	}
}
