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
 * \file        designtrace/test/phpunit/JobCostTest.php
 * \ingroup     designtrace
 * \brief       Production job costing (class/jobcost.class.php, lib/designtrace_jobcost.lib.php): cost, margin, bill extra
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
dol_include_once('/designtrace/lib/designtrace_jobcost.lib.php');
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

class JobCostTest extends DesignTraceTestCase
{
	/** @var ?Entrepot */
	private $warehouse;

	/**
	 * A printer (Dolibarr resource) costing $rate an hour; 0 when the Resource module is off
	 */
	private function newMachine($rate)
	{
		if (!isModEnabled('resource')) {
			return 0;
		}
		require_once DOL_DOCUMENT_ROOT.'/resource/class/dolresource.class.php';
		$machine = new Dolresource($this->db);
		$machine->ref = 'ZZ-MK4-'.mt_rand(10000, 99999);
		$machine->array_options = array('options_'.DesignTraceJobCost::RATE_FIELD => $rate);
		$this->assertGreaterThan(0, $machine->create($this->user), (string) $machine->error);
		return (int) $machine->id;
	}

	/**
	 * PLA in stock at an average cost of 1.5 per gram (putInStock receives at 1.5)
	 */
	private function newFilament()
	{
		$product = new Product($this->db);
		$product->ref = 'ZZ-PLA-'.mt_rand(10000, 99999);
		$product->label = 'ZZ PLA';
		$product->type = Product::TYPE_PRODUCT;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		$this->putInStock($product, $this->warehouse, 1000);
		$product->fetch($product->id);
		return $product;
	}

	/**
	 * One print step (30 min, 10 g per run) on an output of the job, then a failed run (half way, 20 min) and a good
	 * one (40 min, $good parts): 15 g used or wasted against 10 planned, 60 min against 30
	 */
	private function runPrint($job, $output, $machine, $filament, $good)
	{
		$step = $job->addStep($this->user, $output, 'ZZ Print', JobStep::TYPE_PRINT, $machine, 30);
		$this->assertIsObject($step, (string) $job->error);
		$job->addMaterial($this->user, $step, $filament->id, 10);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_FAILED, array('pct_complete' => 50, 'failure_reason' => 'adhesion', 'machine_minutes' => 20)), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => $good, 'machine_minutes' => 40)), (string) $job->error);
		$job->fetch($job->id);
		return $step;
	}

	private function newJob($type, $props = array())
	{
		$this->warehouse = $this->newWarehouse();
		$job = new Job($this->db);
		$job->job_type = $type;
		$job->label = 'ZZ cost job';
		$job->fk_warehouse = ($this->warehouse ? $this->warehouse->id : null);
		foreach ($props as $k => $v) {
			$job->$k = $v;
		}
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		return $job;
	}

	public function testCostOfAnInternalJobAndLastUnitCost()
	{
		if (!isModEnabled('stock')) {
			$this->markTestSkipped('Material cost needs the Stock module');
		}
		$machine = $this->newMachine(60);
		$revision = $this->newRevision($this->newComponent($this->newDesign(), Component::TYPE_PART, 'ZZ bracket'), true);
		$job = $this->newJob(Job::TYPE_INTERNAL);
		$filament = $this->newFilament();
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $revision->id, 'qty' => 2));
		$this->runPrint($job, $output, $machine, $filament, 2);

		$cost = DesignTraceJobCost::getCost($job);
		$this->assertEqualsWithDelta(15.0, $cost['material_used'], 0.001, '10 g at 1.5');
		$this->assertEqualsWithDelta(7.5, $cost['material_waste'], 0.001, 'Half of a failed run: 5 g at 1.5');
		$this->assertSame(60, $cost['machine_minutes']);
		$this->assertEqualsWithDelta($machine ? 60.0 : 0.0, $cost['machine'], 0.001, '60 min at 60 an hour');
		$this->assertEqualsWithDelta($cost['material_used'] + $cost['material_waste'] + $cost['machine'], $cost['total'], 0.001);
		$this->assertNull(DesignTraceJobCost::getRevenue($job), 'Internal jobs are not billed');
		$this->assertSame(array(), DesignTraceJobCost::getSuggestedCharges($job));

		$units = DesignTraceJobCost::getUnitCosts($job);
		$this->assertEqualsWithDelta($cost['total'] / 2, $units[(int) $output->id], 0.001);

		$this->assertNull(DesignTraceJobCost::getLastUnitCost($this->db, $revision->id), 'Only finished jobs count');
		$this->assertSame(1, $job->setDone($this->user), (string) $job->error);
		$last = DesignTraceJobCost::getLastUnitCost($this->db, $revision->id);
		$this->assertSame((int) $job->id, $last['job_id'] ?? null);
		$this->assertEqualsWithDelta($cost['total'] / 2, $last['unit_cost'], 0.001);

		// Shown on a quote for the same revision
		$quote = $this->newQuote($this->newCustomer()->id);
		$this->assertGreaterThan(0, $this->linkDoc($revision, 'propal', $quote->id), (string) $revision->error);
		$rows = designtraceQuoteJobCostRows($this->db, $quote, $this->user);
		$this->assertStringContainsString($job->ref, $rows);
		$this->assertStringContainsString($revision->ref, $rows);
		$this->assertSame('', designtraceQuoteJobCostRows($this->db, $quote, $this->newUser(array('design/read'))), 'Needs the job read right');
	}

	public function testOrderJobMarginAndBillExtra()
	{
		$machine = $this->newMachine(60);
		$soc = $this->newCustomer();
		$order = $this->newOrder($soc->id, true, false, array(array(100, 2)));
		$job = $this->newJob(Job::TYPE_ORDER, array('fk_commande' => $order->id));
		$filament = $this->newFilament();
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $order->lines[0]->id));
		$this->assertIsObject($output, (string) $job->error);
		$this->runPrint($job, $output, $machine, $filament, 2);

		$this->assertTrue(DesignTraceJobCost::isBillable($job));
		$this->assertEqualsWithDelta(200.0, DesignTraceJobCost::getRevenue($job), 0.001, 'The order line it makes');

		$suggestions = DesignTraceJobCost::getSuggestedCharges($job);
		$materialKey = DesignTraceJobCost::chargeKey(DesignTraceJobCost::KIND_MATERIAL, (int) $filament->id);
		$machineKey = DesignTraceJobCost::chargeKey(DesignTraceJobCost::KIND_MACHINE, $machine);
		if (isModEnabled('stock')) {
			$this->assertEqualsWithDelta(5.0, $suggestions[$materialKey]['qty'] ?? 0, 0.001, '15 g against 10 for the one good run');
			$this->assertEqualsWithDelta(1.5, $suggestions[$materialKey]['unit_price'], 0.001, 'No sale price: the average cost');

			// For sale with price levels: the overrun is priced at the customer's level, like the estimate
			$this->setConst('PRODUIT_MULTIPRICES', '1');
			$this->setConst('PRODUIT_MULTIPRICES_LIMIT', '2');
			$this->assertOk($filament->updatePrice(4.0, 'HT', $this->user, 0, 0, 1), $filament, 'Level 1 price');
			$this->assertOk($filament->updatePrice(3.0, 'HT', $this->user, 0, 0, 2), $filament, 'Level 2 price');
			$this->db->query("UPDATE ".$this->db->prefix()."societe SET price_level = 2 WHERE rowid = ".((int) $job->fk_soc));
			$this->assertEqualsWithDelta(3.0, DesignTraceJobCost::getSuggestedCharges($job)[$materialKey]['unit_price'] ?? 0, 0.001, 'Level 2, not the level 1 price');
			$this->setConst('PRODUIT_MULTIPRICES', null);
		}
		if ($machine) {
			$this->assertEqualsWithDelta(30.0, $suggestions[$machineKey]['qty'] ?? 0, 0.001, '60 min against 30');
			$this->assertEqualsWithDelta(60.0, $suggestions[$machineKey]['unit_price'], 0.001);
		}
		if (!isModEnabled('stock') || !$machine) {
			return;
		}

		// Someone without the billing right cannot approve
		$reader = $this->newUser(array('job/read'));
		$this->assertSame(-1, DesignTraceJobCost::approveCharge($reader, $job, $materialKey, 5, 2));
		$this->assertSame(-1, DesignTraceJobCost::approveCharge($this->user, $job, $materialKey, 6, 2), 'Not more than the overrun');

		// Approve the material onto a new draft invoice linked to the order, then the machine time onto the same one
		$invoiceid = DesignTraceJobCost::approveCharge($this->user, $job, $materialKey, 5, 2, 'ZZ adhesion');
		$this->assertGreaterThan(0, $invoiceid, DesignTraceJobCost::$error);
		$this->assertArrayNotHasKey($materialKey, DesignTraceJobCost::getSuggestedCharges($job));
		$again = DesignTraceJobCost::approveCharge($this->user, $job, $machineKey, 30, 60);
		$this->assertSame($invoiceid, $again, DesignTraceJobCost::$error);
		$invoice = new Facture($this->db);
		$invoice->fetch($invoiceid);
		$this->assertSame(Facture::STATUS_DRAFT, (int) $invoice->status);
		$this->assertCount(2, $invoice->lines);
		$this->assertEqualsWithDelta(10.0 + 30.0, (float) $invoice->total_ht, 0.001, '5 g × 2 + 0.5 h × 60');
		$invoice->fetchObjectLinked();
		$this->assertContains((int) $order->id, array_map('intval', $invoice->linkedObjectsIds['commande'] ?? array()));
		$this->assertEqualsWithDelta(240.0, DesignTraceJobCost::getRevenue($job), 0.001, 'Extra billed counts as revenue');
		$this->assertSame(array(), DesignTraceJobCost::getSuggestedCharges($job));

		// A new failed run is suggested again, and can be dismissed for good
		$step = $job->fetchSteps($output)[0];
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_FAILED, array('pct_complete' => 100, 'failure_reason' => 'spaghetti', 'machine_minutes' => 30)), (string) $job->error);
		$this->assertEqualsWithDelta(10.0, DesignTraceJobCost::getSuggestedCharges($job)[$materialKey]['qty'] ?? 0, 0.001);
		$this->assertSame(1, DesignTraceJobCost::dismissCharge($this->user, $job, $materialKey, 'ZZ our fault'), DesignTraceJobCost::$error);
		$this->assertArrayNotHasKey($materialKey, DesignTraceJobCost::getSuggestedCharges($job));
		$this->assertCount(3, DesignTraceJobCost::fetchCharges($job));

		// The card block shows cost, margin and the decisions
		ob_start();
		designtracePrintJobCost($job, $this->user);
		$html = ob_get_clean();
		foreach (array('approvecharge', 'ZZ our fault', $invoice->ref) as $needle) {
			$this->assertStringContainsString($needle, $html);
		}
	}

	public function testWarrantyReworkIsCostOnly()
	{
		$soc = $this->newCustomer();
		$ticket = $this->newTicket($soc->id);
		$job = $this->newJob(Job::TYPE_REWORK, array('fk_ticket' => $ticket->id, 'fk_soc' => $soc->id, 'billable' => 0));
		$filament = $this->newFilament();
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ remake', 'qty' => 1));
		$this->runPrint($job, $output, $this->newMachine(60), $filament, 1);
		$this->assertFalse(DesignTraceJobCost::isBillable($job));
		$this->assertNull(DesignTraceJobCost::getRevenue($job));
		$this->assertSame(array(), DesignTraceJobCost::getSuggestedCharges($job));
		ob_start();
		designtracePrintJobCost($job, $this->user);
		$html = ob_get_clean();
		$this->assertStringContainsString('Warranty', $html);
		$this->assertStringNotContainsString('approvecharge', $html);
	}

	public function testAnOrderLineMadeTwiceIsCountedOnce()
	{
		$soc = $this->newCustomer();
		$order = $this->newOrder($soc->id, true, false, array(array(100, 2)));
		$jobs = array();
		foreach (array('first', 'remake') as $name) {
			list($job) = array($this->newJob(Job::TYPE_ORDER, array('fk_commande' => $order->id)));
			$this->assertIsObject($job->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $order->lines[0]->id)), (string) $job->error);
			$jobs[$name] = $job;
		}
		$this->assertEqualsWithDelta(200.0, DesignTraceJobCost::getRevenue($jobs['first']), 0.001);
		$this->assertEqualsWithDelta(0.0, DesignTraceJobCost::getRevenue($jobs['remake']), 0.001, 'The line was already made by the first job');
		$jobs['first']->cancel($this->user);
		$this->assertEqualsWithDelta(200.0, DesignTraceJobCost::getRevenue($jobs['remake']), 0.001, 'A cancelled job gives its share back');
	}

	public function testMachineTimeChargedWithAServiceOnTheQuoteThenTheOrder()
	{
		if (!isModEnabled('resource')) {
			$this->markTestSkipped('Machines are Dolibarr resources');
		}
		$service = new Product($this->db);
		$service->ref = 'ZZ-PRINT-HOUR-'.mt_rand(10000, 99999);
		$service->label = 'ZZ Printer time';
		$service->type = Product::TYPE_SERVICE;
		$service->price = 40;
		$service->price_base_type = 'HT';
		$service->status = 1;
		$this->assertOk($service->create($this->user), $service, 'Create service');
		$machine = $this->newMachine(12);
		$this->db->query("UPDATE ".$this->db->prefix()."resource_extrafields SET ".DesignTraceJobCost::SERVICE_FIELD." = ".((int) $service->id)." WHERE fk_object = ".$machine);
		$this->assertSame(array($machine), array_keys(DesignTraceJobCost::getMachineServices($this->db, array($machine))));

		// A draft quote job: 3 shades, printed in 90 planned minutes
		$customer = $this->newCustomer();
		$quote = $this->newQuote($customer->id, false);
		$this->assertGreaterThan(0, $quote->addline('ZZ lamp shade', 50, 3, 0), (string) $quote->error);
		$quote->fetch($quote->id);
		$job = $this->newJob(Job::TYPE_ORDER, array('fk_propal' => $quote->id));
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$this->assertIsObject($output, (string) $job->error);
		$step = $job->addStep($this->user, $output, 'ZZ Print', JobStep::TYPE_PRINT, $machine, 90);
		$this->assertIsObject($step, (string) $job->error);

		$charges = DesignTraceJobCost::getMachineCharges($job);
		$key = DesignTraceJobCost::machineKey($machine, $service->id);
		$this->assertSame(90, $charges[$key]['minutes'] ?? null);
		$this->assertEqualsWithDelta(1.5, $charges[$key]['hours'], 0.001);
		$this->assertEqualsWithDelta(60.0, $charges[$key]['amount'], 0.001, '1.5 h at the service\'s 40, not the 12 an hour it costs');

		// Added to the quote, then updated (not added twice) when the plan changes
		$this->assertSame(1, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertCount(2, $quote->lines);
		$this->assertSame((int) $service->id, (int) $quote->lines[1]->fk_product);
		$this->assertEquals(1.5, (float) $quote->lines[1]->qty);
		$this->assertEquals(40, (float) $quote->lines[1]->subprice);
		$this->assertStringContainsString('90 min planned', (string) $quote->lines[1]->desc);
		$this->db->query("UPDATE ".$this->db->prefix()."designtrace_jobstep SET planned_minutes = 120 WHERE rowid = ".((int) $step->id));
		$step->planned_minutes = 120;	// recordAttempt() saves the step as it has it
		$this->assertSame(1, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertCount(2, $quote->lines, 'Updated, not added again');
		$this->assertEquals(2, (float) $quote->lines[1]->qty);
		$this->assertStringContainsString('120 min planned', (string) $quote->lines[1]->desc, 'The text follows the plan too');

		// The step moves to another printer: the first printer's line goes, the new one's is added
		$other = $this->newMachine(12);
		$this->db->query("UPDATE ".$this->db->prefix()."resource_extrafields SET ".DesignTraceJobCost::SERVICE_FIELD." = ".((int) $service->id)." WHERE fk_object = ".$other);
		$this->db->query("UPDATE ".$this->db->prefix()."designtrace_jobstep SET fk_resource = ".$other." WHERE rowid = ".((int) $step->id));
		$step->fk_resource = $other;
		$this->assertSame(2, DesignTraceJobCost::syncMachineLines($this->user, $job), 'One line removed, one added');
		$quote->fetch($quote->id);
		$this->assertCount(2, $quote->lines, 'Never charged twice');
		$this->assertStringContainsString(DesignTraceJobCost::machineRef($this->db, $other), (string) $quote->lines[1]->desc);
		$machine = $other;
		$this->assertLessThan(0, DesignTraceJobCost::syncMachineLines($this->newUser(array('job/read', 'job/write')), $job), 'Needs the quote create right too');

		// The order made from the quote takes the line with the job; edits on the order line are what count
		$order = new Commande($this->db);
		$orderid = $order->createFromProposal($quote, $this->user);
		$this->assertGreaterThan(0, $orderid, (string) $order->error);
		$order->fetch($orderid);
		$job->fetch($job->id);
		$this->assertSame((int) $orderid, (int) $job->fk_commande);
		$this->assertEqualsWithDelta(150.0 + 80.0, (float) DesignTraceJobCost::getRevenue($job), 0.001, 'The machine line came with the order');
		$this->db->query("DELETE FROM ".$this->db->prefix()."commandedet WHERE rowid = ".((int) $order->lines[1]->id));
		$this->assertEqualsWithDelta(150.0, (float) DesignTraceJobCost::getRevenue($job), 0.001, 'Machine time not on the order is not revenue');
		$this->assertSame(1, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$order->fetch($orderid);
		$this->assertCount(2, $order->lines, 'Added back');
		$this->assertSame(1, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$order->fetch($orderid);
		$this->assertCount(2, $order->lines, 'The quote\'s machine line is the order\'s');
		$this->assertOk($order->updateline($order->lines[1]->id, $order->lines[1]->desc, 40, 2, 10, 0, 0, 0, 'HT', 0, '', '', 1), $order, '10% off the machine time');
		$this->assertOk($order->valid($this->user), $order, 'Validate order');
		$this->assertLessThan(0, DesignTraceJobCost::syncMachineLines($this->user, $job), 'Only on a draft');
		$this->assertStringContainsString('no longer a draft', DesignTraceJobCost::$error);
		$this->assertEqualsWithDelta(150.0 + 72.0, (float) DesignTraceJobCost::getRevenue($job), 0.001, 'Shades 3 × 50, machine 2 h × 40 less 10%');

		// Bill extra on a machine with a service is at the service's price
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 3, 'machine_minutes' => 150)), (string) $job->error);
		$suggestion = DesignTraceJobCost::getSuggestedCharges($job)[DesignTraceJobCost::chargeKey(DesignTraceJobCost::KIND_MACHINE, $machine, $service->id)] ?? array();
		$this->assertEquals(30, (float) ($suggestion['qty'] ?? 0), '150 min against 120 planned');
		$this->assertSame((int) $service->id, $suggestion['fk_product'] ?? null);
		$this->assertEqualsWithDelta(40.0, (float) ($suggestion['unit_price'] ?? 0), 0.001);

		ob_start();
		designtracePrintJobCost($job, $this->user);
		$html = ob_get_clean();
		$this->assertStringContainsString($service->ref, $html, 'Charged with the service on the cost block');
	}

	/**
	 * A service on sale at $price an hour
	 */
	private function newService($ref, $price)
	{
		$service = new Product($this->db);
		$service->ref = $ref.'-'.mt_rand(10000, 99999);
		$service->label = $ref;
		$service->type = Product::TYPE_SERVICE;
		$service->price = $price;
		$service->price_base_type = 'HT';
		$service->status = 1;
		$this->assertOk($service->create($this->user), $service, 'Create service');
		return $service;
	}

	public function testLabourCostAtEachUsersRate()
	{
		$this->setConst('DESIGNTRACE_LABOUR_RATE', '30');
		$this->db->query("UPDATE ".$this->db->prefix()."user SET thm = NULL WHERE rowid = ".((int) $this->user->id));
		$sander = $this->newUser(array('job/read', 'job/attempt'));
		$this->db->query("UPDATE ".$this->db->prefix()."user SET thm = 45 WHERE rowid = ".((int) $sander->id));

		$job = $this->newJob(Job::TYPE_INTERNAL);
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ vase', 'qty' => 1));
		$step = $job->addStep($this->user, $output, 'ZZ Sand', JobStep::TYPE_POSTPROCESS, 0, null, 30);
		$this->assertIsObject($step, (string) $job->error);
		$this->assertSame(30, (int) $step->labour_minutes);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($sander, $step, JobAttempt::RESULT_FAILED, array('pct_complete' => 50, 'failure_reason' => 'other', 'labour_minutes' => 40)), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1)), (string) $job->error);

		$cost = DesignTraceJobCost::getCost($job);
		$this->assertSame(70, $cost['labour_minutes'], '40 recorded, then the plan (30) where none was recorded');
		$this->assertEqualsWithDelta(30.0 + 15.0, $cost['labour'], 0.001, '40 min at the user\'s 45, 30 min at the default 30');
		$this->assertEqualsWithDelta($cost['labour'], $cost['total'], 0.001, 'No material or machine on this job');
		$this->assertEqualsWithDelta(45.0, DesignTraceJobCost::getUnitCosts($job)[(int) $output->id] ?? 0, 0.001);

		// A step with its own labour service: costed at that service's cost price, whoever did it
		$painting = $this->newService('ZZ-PAINTING', 70);
		$this->db->query("UPDATE ".$this->db->prefix()."product SET cost_price = 50 WHERE rowid = ".((int) $painting->id));
		$paint = $job->addStep($this->user, $output, 'ZZ Paint', JobStep::TYPE_PAINT, 0, null, 60, $painting->id);
		$this->assertIsObject($paint, (string) $job->error);
		$this->assertSame((int) $painting->id, (int) $paint->fk_labour_service);
		$this->assertIsObject($job->recordAttempt($sander, $paint, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'labour_minutes' => 30)), (string) $job->error);
		$cost = DesignTraceJobCost::getCost($job);
		$this->assertEqualsWithDelta(45.0 + 25.0, $cost['labour'], 0.001, '30 min at the service\'s cost price 50, not the user\'s 45');
		$this->assertEqualsWithDelta(25.0, $cost['labour_services'][(int) $painting->id]['cost'] ?? 0, 0.001);

		// Each run keeps the service and rate it was recorded at: later price or setup changes never re-cost it
		$this->db->query("UPDATE ".$this->db->prefix()."product SET cost_price = 80 WHERE rowid = ".((int) $painting->id));
		$this->setConst('DESIGNTRACE_LABOUR_RATE', '99');
		$this->db->query("UPDATE ".$this->db->prefix()."user SET thm = 60 WHERE rowid = ".((int) $sander->id));
		$this->assertEqualsWithDelta(70.0, DesignTraceJobCost::getCost($job)['labour'], 0.001, 'Same cost as when it was done');

		// Only a service can be a step's labour service
		$plate = new Product($this->db);
		$plate->ref = 'ZZ-PLATE-'.mt_rand(10000, 99999);
		$plate->label = 'ZZ plate';
		$plate->type = Product::TYPE_PRODUCT;
		$this->assertOk($plate->create($this->user), $plate, 'Create product');
		$this->assertSame(-1, $job->addStep($this->user, $output, 'ZZ Wrong', JobStep::TYPE_PAINT, 0, null, 10, $plate->id));
		$this->assertStringContainsString('must be a service', (string) $job->error);
	}

	public function testEstimateLabourServiceAndSuggestedPrice()
	{
		$this->setConst('DESIGNTRACE_LABOUR_RATE', '30');
		$this->setConst('DESIGNTRACE_JOB_MARKUP', '50');
		$labour = $this->newService('ZZ-LABOUR', 60);
		$this->setConst('DESIGNTRACE_LABOUR_SERVICE', $labour->ref);
		$resin = new Product($this->db);
		$resin->ref = 'ZZ-RESIN-'.mt_rand(10000, 99999);
		$resin->label = 'ZZ resin';
		$resin->type = Product::TYPE_PRODUCT;
		$this->assertOk($resin->create($this->user), $resin, 'Create product');
		$this->db->query("UPDATE ".$this->db->prefix()."product SET cost_price = 2, pmp = 0 WHERE rowid = ".((int) $resin->id));

		// A draft quote job: 3 parts, one step with 10 resin (20 at cost) and 30 min of hands-on work
		$customer = $this->newCustomer();
		$quote = $this->newQuote($customer->id, false);
		$this->assertGreaterThan(0, $quote->addline('ZZ figurine', 1, 3, 0), (string) $quote->error);
		$quote->fetch($quote->id);
		$job = $this->newJob(Job::TYPE_ORDER, array('fk_propal' => $quote->id));
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$step = $job->addStep($this->user, $output, 'ZZ Cast', JobStep::TYPE_POSTPROCESS, 0, null, 30);
		$this->assertIsObject($job->addMaterial($this->user, $step, $resin->id, 10), (string) $job->error);

		$e = DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id];
		$this->assertEqualsWithDelta(20.0, $e['material'], 0.001);
		$this->assertEqualsWithDelta(15.0, $e['labour'], 0.001, '30 min at 30 an hour');
		$this->assertEqualsWithDelta(35.0, $e['cost'], 0.001);
		$this->assertEqualsWithDelta(0.0, $e['allowance'], 0.001, 'No machine, no failure history');
		$this->assertEqualsWithDelta(30.0 + 30.0, $e['price'], 0.001, 'Resin not for sale: cost + 50 %; labour at the service\'s 60 an hour');
		$this->assertEqualsWithDelta(20.0, $e['unit_price'], 0.001);

		// Onto the quote line it makes
		$this->assertSame(1, DesignTraceJobCost::applySuggestedPrice($this->user, $job, $output->id), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertEquals(20, (float) $quote->lines[0]->subprice);
		$this->assertEquals(3, (float) $quote->lines[0]->qty, 'Its quantity kept');
		$this->assertLessThan(0, DesignTraceJobCost::applySuggestedPrice($this->newUser(array('job/read', 'job/write')), $job, $output->id), 'Needs the quote create right too');

		// Labour on its own line: charged there, so no longer in the part's price
		$charges = DesignTraceJobCost::getTimeCharges($job);
		$this->assertEqualsWithDelta(30.0, $charges[DesignTraceJobCost::labourKey($labour->id)]['amount'] ?? 0, 0.001, '0.5 h at 60');
		$this->assertSame(1, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertCount(2, $quote->lines);
		$this->assertSame((int) $labour->id, (int) $quote->lines[1]->fk_product);
		$this->assertStringContainsString('30 min planned', (string) $quote->lines[1]->desc);
		$estimate = DesignTraceJobCost::getEstimate($job);
		$this->assertSame(array(DesignTraceJobCost::labourKey($labour->id)), $estimate['separate']);
		$this->assertEqualsWithDelta(10.0, $estimate['outputs'][(int) $output->id]['unit_price'], 0.001, 'Resin only: 30 / 3');

		// A time line deleted by hand from the quote is billed nowhere: back in the price
		$quote->deleteLine($quote->lines[1]->id);
		$estimate = DesignTraceJobCost::getEstimate($job);
		$this->assertSame(array(), $estimate['separate']);
		$this->assertEqualsWithDelta(20.0, $estimate['outputs'][(int) $output->id]['unit_price'], 0.001, 'Resin and labour again');

		// The setting names a service by ref, or by id when it is only digits
		$this->setConst('DESIGNTRACE_LABOUR_SERVICE', (string) $labour->id);
		$this->assertSame((int) $labour->id, DesignTraceJobCost::getLabourService($this->db)['id'] ?? 0);
		$this->setConst('DESIGNTRACE_LABOUR_SERVICE', $labour->id.'-NOT-A-REF');
		$this->assertNull(DesignTraceJobCost::getLabourService($this->db), 'Never the id a mistyped ref starts with');
		$this->setConst('DESIGNTRACE_LABOUR_SERVICE', $labour->ref);

		ob_start();
		designtracePrintJobCost($job, $this->user);
		$html = ob_get_clean();
		$this->assertStringContainsString('applyprice', $html, 'The estimate block with its button');
	}

	public function testEstimateSellsMaterialsAtTheCustomersPriceLevel()
	{
		$this->setConst('PRODUIT_MULTIPRICES', '1');
		$this->setConst('PRODUIT_MULTIPRICES_LIMIT', '2');
		$this->setConst('DESIGNTRACE_JOB_MARKUP', '50');
		$filament = new Product($this->db);
		$filament->ref = 'ZZ-PETG-'.mt_rand(10000, 99999);
		$filament->label = 'ZZ PETG (g)';
		$filament->type = Product::TYPE_PRODUCT;
		$this->assertOk($filament->create($this->user), $filament, 'Create product');
		$this->db->query("UPDATE ".$this->db->prefix()."product SET cost_price = 0.02, pmp = 0 WHERE rowid = ".((int) $filament->id));
		$this->assertOk($filament->updatePrice(0.10, 'HT', $this->user, 0, 0, 1), $filament, 'Level 1 price');
		$this->assertOk($filament->updatePrice(0.08, 'HT', $this->user, 0, 0, 2), $filament, 'Level 2 price');

		$customer = $this->newCustomer();
		$this->db->query("UPDATE ".$this->db->prefix()."societe SET price_level = 2 WHERE rowid = ".((int) $customer->id));
		$quote = $this->newQuote($customer->id, false);
		$this->assertGreaterThan(0, $quote->addline('ZZ bracket', 1, 2, 0), (string) $quote->error);
		$quote->fetch($quote->id);
		$job = $this->newJob(Job::TYPE_ORDER, array('fk_propal' => $quote->id));
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$step = $job->addStep($this->user, $output, 'ZZ Print', JobStep::TYPE_PRINT);
		$this->assertIsObject($job->addMaterial($this->user, $step, $filament->id, 100), (string) $job->error);

		$e = DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id];
		$this->assertEqualsWithDelta(2.0, $e['material'], 0.001, 'Cost: 100 g at the cost price');
		$this->assertEqualsWithDelta(8.0, $e['price'], 0.001, 'Price: 100 g at the customer\'s level 2 price, no markup');
		$this->assertEqualsWithDelta(4.0, $e['unit_price'], 0.001);

		$this->db->query("UPDATE ".$this->db->prefix()."societe SET price_level = 1 WHERE rowid = ".((int) $customer->id));
		$this->assertEqualsWithDelta(10.0, DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id]['price'], 0.001, 'Level 1');
	}

	public function testLabourServicePerStepAtItsCostAndThePriceLevel()
	{
		$this->setConst('PRODUIT_MULTIPRICES', '1');
		$this->setConst('PRODUIT_MULTIPRICES_LIMIT', '2');
		$this->setConst('DESIGNTRACE_LABOUR_RATE', '30');
		$sanding = $this->newService('ZZ-SANDING', 60);
		$painting = $this->newService('ZZ-PAINTING', 90);
		$this->db->query("UPDATE ".$this->db->prefix()."product SET cost_price = 35 WHERE rowid = ".((int) $painting->id));
		$this->assertOk($painting->updatePrice(90, 'HT', $this->user, 0, 0, 1), $painting, 'Level 1 price');
		$this->assertOk($painting->updatePrice(80, 'HT', $this->user, 0, 0, 2), $painting, 'Level 2 price');
		$this->setConst('DESIGNTRACE_LABOUR_SERVICE', (string) $sanding->id);

		$customer = $this->newCustomer();
		$this->db->query("UPDATE ".$this->db->prefix()."societe SET price_level = 2 WHERE rowid = ".((int) $customer->id));
		$quote = $this->newQuote($customer->id, false);
		$this->assertGreaterThan(0, $quote->addline('ZZ sign', 1, 1, 0), (string) $quote->error);
		$quote->fetch($quote->id);
		$job = $this->newJob(Job::TYPE_ORDER, array('fk_propal' => $quote->id));
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$job->addStep($this->user, $output, 'ZZ Sand', JobStep::TYPE_POSTPROCESS, 0, null, 30);					// default service
		$job->addStep($this->user, $output, 'ZZ Paint', JobStep::TYPE_PAINT, 0, null, 60, $painting->id);		// its own

		$e = DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id];
		$this->assertEqualsWithDelta(15.0 + 35.0, $e['labour'], 0.001, 'Sanding has no cost price: the fallback 30; painting at its cost price 35');
		$this->assertEqualsWithDelta(30.0 + 80.0, $e['price'], 0.001, 'Sanding 0.5 h at 60, painting 1 h at the customer\'s level 2 price 80');

		// One line per labour service, at the customer's level
		$charges = DesignTraceJobCost::getTimeCharges($job);
		$this->assertEqualsWithDelta(30.0, $charges[DesignTraceJobCost::labourKey($sanding->id)]['amount'] ?? 0, 0.001);
		$this->assertEqualsWithDelta(80.0, $charges[DesignTraceJobCost::labourKey($painting->id)]['amount'] ?? 0, 0.001);
		$this->assertSame(2, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertCount(3, $quote->lines);
		$this->assertEquals(80, (float) $quote->lines[2]->subprice, 'Painting line at level 2');
		$this->assertStringContainsString('ZZ-PAINTING', (string) $quote->lines[2]->desc);
		$this->assertEqualsWithDelta(0.0, DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id]['price'], 0.001, 'Both on their own lines now');
	}

	public function testStepPicksTheServiceItsMachineTimeIsChargedWith()
	{
		if (!isModEnabled('resource')) {
			$this->markTestSkipped('Machines are Dolibarr resources');
		}
		$standard = $this->newService('ZZ-FDM-STD', 3);
		$engineering = $this->newService('ZZ-FDM-ENG', 5);
		$machine = $this->newMachine(1);
		$this->db->query("UPDATE ".$this->db->prefix()."resource_extrafields SET ".DesignTraceJobCost::SERVICE_FIELD." = ".((int) $standard->id)." WHERE fk_object = ".$machine);

		$customer = $this->newCustomer();
		$quote = $this->newQuote($customer->id, false);
		$this->assertGreaterThan(0, $quote->addline('ZZ headset clip', 1, 10, 0), (string) $quote->error);
		$quote->fetch($quote->id);
		$job = $this->newJob(Job::TYPE_ORDER, array('fk_propal' => $quote->id));
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$abs = $job->addStep($this->user, $output, 'ZZ ABS clips', JobStep::TYPE_PRINT, $machine, 180, null, 0, $engineering->id);	// engineering grade
		$this->assertIsObject($abs, (string) $job->error);
		$this->assertSame((int) $engineering->id, (int) $abs->fk_machine_service);
		$job->addStep($this->user, $output, 'ZZ PLA jig', JobStep::TYPE_PRINT, $machine, 60);		// the machine's own

		// Both prices of each step's machine time, on the route
		$prices = DesignTraceJobCost::getStepMachinePrices($job, $abs);
		$this->assertEqualsWithDelta(1.0, $prices['rate'], 0.001, 'What an hour costs: the machine\'s rate');
		$this->assertSame((int) $engineering->id, $prices['service']['id'] ?? 0, 'What it is charged: the step\'s service');
		$this->assertTrue($prices['own']);
		dol_include_once('/designtrace/lib/designtrace_job.lib.php');
		global $db;
		$db = $this->db;
		ob_start();
		designtracePrintJobOutputs($job, new Form($this->db), $this->user);
		$html = ob_get_clean();
		$this->assertStringContainsString('ZZ-FDM-ENG', $html);
		$this->assertStringContainsString('ZZ-FDM-STD', $html, 'The other step: the machine\'s service');
		$this->assertStringNotContainsString($GLOBALS['langs']->trans('JobMachineNoRate'), $html);

		$charges = DesignTraceJobCost::getMachineCharges($job);
		$this->assertEqualsWithDelta(15.0, $charges[DesignTraceJobCost::machineKey($machine, $engineering->id)]['amount'] ?? 0, 0.001, '3 h at 5');
		$this->assertEqualsWithDelta(3.0, $charges[DesignTraceJobCost::machineKey($machine, $standard->id)]['amount'] ?? 0, 0.001, '1 h at the machine\'s 3');
		$this->assertEqualsWithDelta(18.0, DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id]['price'], 0.001);

		// One line per service on the same machine
		$this->assertSame(2, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertCount(3, $quote->lines);
		$this->assertSame((int) $engineering->id, (int) $quote->lines[1]->fk_product);
		$this->assertEquals(3, (float) $quote->lines[1]->qty);
		$this->assertSame((int) $standard->id, (int) $quote->lines[2]->fk_product);
		$this->assertEqualsWithDelta(0.0, DesignTraceJobCost::getEstimate($job)['outputs'][(int) $output->id]['price'], 0.001, 'Both on their own lines');

		// Switching the step back to the machine's service: the engineering line goes, the standard one takes its hours
		$this->assertSame(1, $job->updateStep($this->user, $abs, array('fk_machine_service' => 0)), (string) $job->error);
		$this->assertSame(2, DesignTraceJobCost::syncMachineLines($this->user, $job), DesignTraceJobCost::$error);
		$quote->fetch($quote->id);
		$this->assertCount(2, $quote->lines);
		$this->assertSame((int) $standard->id, (int) $quote->lines[1]->fk_product);
		$this->assertEquals(4, (float) $quote->lines[1]->qty);

		// Bill extra per service: back on two services, an overrun in the ABS step is charged at the ABS rate
		$this->assertSame(1, $job->updateStep($this->user, $abs, array('fk_machine_service' => $engineering->id)), (string) $job->error);
		$order = new Commande($this->db);
		$orderid = $order->createFromProposal($quote, $this->user);
		$this->assertGreaterThan(0, $orderid, (string) $order->error);
		$order->fetch($orderid);
		$this->assertOk($order->valid($this->user), $order, 'Validate order');
		$job->fetch($job->id);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $abs, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'machine_minutes' => 240)), (string) $job->error);
		$suggestions = DesignTraceJobCost::getSuggestedCharges($job);
		$absKey = DesignTraceJobCost::chargeKey(DesignTraceJobCost::KIND_MACHINE, $machine, $engineering->id);
		$this->assertEquals(60, (float) ($suggestions[$absKey]['qty'] ?? 0), '240 min against 180 planned');
		$this->assertEqualsWithDelta(5.0, (float) ($suggestions[$absKey]['unit_price'] ?? 0), 0.001, 'The step\'s service, not the machine\'s');
		$this->assertArrayNotHasKey(DesignTraceJobCost::chargeKey(DesignTraceJobCost::KIND_MACHINE, $machine, $standard->id), $suggestions, 'The PLA step ran no longer than planned');
	}
}
