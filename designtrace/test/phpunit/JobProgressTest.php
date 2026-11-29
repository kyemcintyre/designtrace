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
 * \file        designtrace/test/phpunit/JobProgressTest.php
 * \ingroup     designtrace
 * \brief       Customer progress of an order's jobs and estimator statistics (class/jobprogress.class.php), with their
 *              API endpoints
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/designtrace/class/jobprogress.class.php');
dol_include_once('/designtrace/class/jobcost.class.php');

class JobProgressTest extends DesignTraceTestCase
{
	/** @var DesignTrace */
	private $api;

	protected function setUp(): void
	{
		parent::setUp();
		// As ApiLibraryTest: stand-ins instead of Restler's autoloader, which takes over PHPUnit's classes
		require_once DOL_DOCUMENT_ROOT.'/api/class/api.class.php';
		if (!class_exists('Luracast\\Restler\\RestException', false)) {
			eval('namespace Luracast\\Restler; class RestException extends \\Exception { public function __construct($code, $message = null) { parent::__construct((string) $message, $code); } }');
		}
		if (!class_exists('DolibarrApiAccess', false)) {
			eval('class DolibarrApiAccess { public static $user; }');
		}
		dol_include_once('/designtrace/class/api_designtrace.class.php');
		DolibarrApiAccess::$user = $this->user;
		$this->api = new DesignTrace();
	}

	private function expectCode($code, callable $call)
	{
		try {
			$call();
		} catch (\Luracast\Restler\RestException $e) {
			$this->assertSame($code, $e->getCode(), $e->getMessage());
			return;
		}
		$this->fail('Expected a '.$code);
	}

	private function newJob($type, $props = array())
	{
		$job = new Job($this->db);
		$job->job_type = $type;
		$job->label = 'ZZ progress job';
		$warehouse = $this->newWarehouse();
		$job->fk_warehouse = ($warehouse ? $warehouse->id : null);
		foreach ($props as $k => $v) {
			$job->$k = $v;
		}
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		return array($job, $warehouse);
	}

	/**
	 * States of an item's steps as "label:state"
	 */
	private function states($item)
	{
		return array_map(function ($s) {
			return $s['label'].':'.$s['state'];
		}, $item['steps']);
	}

	public function testCustomerSeesStepsOnly()
	{
		$customer = $this->newCustomer();
		$order = $this->newOrder($customer->id, true, false, array(array(50, 3)));
		list($job) = $this->newJob(Job::TYPE_ORDER, array('fk_commande' => $order->id));
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $order->lines[0]->id));
		$this->assertIsObject($output, (string) $job->error);
		$print = $job->addStep($this->user, $output, 'Printing', JobStep::TYPE_PRINT, 0, 60);
		$sand = $job->addStep($this->user, $output, 'Sanding', JobStep::TYPE_POSTPROCESS);
		$job->addStep($this->user, $output, 'Painting', JobStep::TYPE_PAINT);
		$job->addStep($this->user, $output, 'QC', JobStep::TYPE_QC);

		$this->assertSame(array(), DesignTraceJobProgress::fetchOrderProgress($this->db, $order->id), 'Draft jobs are not shown');
		$this->assertSame(array(), DesignTraceJobProgress::fetchOrdersWithJobs($this->db, $customer->id));

		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$progress = DesignTraceJobProgress::fetchOrderProgress($this->db, $order->id);
		$this->assertCount(1, $progress);
		$this->assertSame('ready', $progress[0]['status']);
		$item = $progress[0]['items'][0];
		$this->assertSame('ZZ print', $item['label'], 'The order line, as the customer knows it');
		$this->assertSame(array('Printing:current', 'Sanding:upcoming', 'Painting:upcoming', 'QC:upcoming'), $this->states($item));
		$this->assertSame(array('label', 'qty', 'qty_done', 'complete', 'current', 'steps'), array_keys($item), 'Nothing about costs, attempts or failures');
		$this->assertSame(array('label', 'type', 'state'), array_keys($item['steps'][0]));

		// A failed run is not visible; the good one is
		$this->assertIsObject($job->recordAttempt($this->user, $print, JobAttempt::RESULT_FAILED, array('pct_complete' => 30, 'failure_reason' => 'spaghetti')), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $print, JobAttempt::RESULT_SUCCESS, array('qty_good' => 3)), (string) $job->error);
		$print->fetch($print->id);
		$this->assertSame(1, $job->setStepStatus($this->user, $print, JobStep::STATUS_DONE), (string) $job->error);
		$this->assertSame(1, $job->setStepStatus($this->user, $sand, JobStep::STATUS_SKIPPED), (string) $job->error);
		$progress = DesignTraceJobProgress::fetchOrderProgress($this->db, $order->id);
		$item = $progress[0]['items'][0];
		$this->assertSame('in_progress', $progress[0]['status']);
		$this->assertSame(array('Printing:done', 'Painting:current', 'QC:upcoming'), $this->states($item), 'Skipped steps are left out');
		$this->assertSame('Painting', $item['current']);
		$this->assertFalse($item['complete']);
		$this->assertStringNotContainsString('spaghetti', json_encode($progress));

		// In the customer's documents and through the API
		$docs = DesignTraceCustomerPortal::fetchDocuments($this->db, $customer->id);
		$this->assertSame($progress, $docs['commande_'.$order->id]['progress'] ?? null, 'Listed even with no design files');
		$this->assertSame($progress, $this->api->getDocument($customer->id, 'order', $order->id)['progress']);
		$result = $this->api->getOrderProgress($customer->id, $order->id);
		$this->assertSame($order->ref, $result['order_ref']);
		$this->assertSame($progress, $result['jobs']);
		$other = $this->newCustomer('ZZ Other customer');
		$this->expectCode(404, function () use ($other, $order) {
			$this->api->getOrderProgress($other->id, $order->id);
		});

		// Cancelled jobs are not shown
		$job->cancel($this->user);
		$this->assertSame(array(), DesignTraceJobProgress::fetchOrderProgress($this->db, $order->id));
	}

	public function testEstimatorStats()
	{
		$machine = 0;
		if (isModEnabled('resource')) {
			require_once DOL_DOCUMENT_ROOT.'/resource/class/dolresource.class.php';
			$res = new Dolresource($this->db);
			$res->ref = 'ZZ-EST-'.mt_rand(10000, 99999);
			$res->array_options = array('options_'.DesignTraceJobCost::RATE_FIELD => 60);
			$this->assertGreaterThan(0, $res->create($this->user), (string) $res->error);
			$machine = (int) $res->id;
		}
		list($job, $warehouse) = $this->newJob(Job::TYPE_INTERNAL);
		$product = new Product($this->db);
		$product->ref = 'ZZ-PETG-'.mt_rand(10000, 99999);
		$product->label = 'ZZ PETG';
		$product->type = Product::TYPE_PRODUCT;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		$this->putInStock($product, $warehouse, 1000);
		$output = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'ZZ bracket', 'qty' => 1));
		$step = $job->addStep($this->user, $output, 'ZZ Print', JobStep::TYPE_PRINT, $machine, 30);
		$job->addMaterial($this->user, $step, $product->id, 10);
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_FAILED, array('pct_complete' => 50, 'failure_reason' => 'adhesion', 'machine_minutes' => 20)), (string) $job->error);
		$this->assertIsObject($job->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 1, 'machine_minutes' => 40)), (string) $job->error);

		$stats = DesignTraceJobProgress::fetchEstimatorStats($this->db, dol_now() - 3600, dol_now() + 3600);
		$materials = array_column($stats['materials'], null, 'product_id');
		$m = $materials[(int) $product->id] ?? null;
		$this->assertNotNull($m);
		$this->assertSame(2, $m['runs']);
		$this->assertSame(1, $m['failed_runs']);
		$this->assertEqualsWithDelta(0.5, $m['failure_rate'], 0.0001);
		$this->assertEqualsWithDelta(10.0, $m['planned_qty'], 0.0001, 'Only the good run is planned');
		if (isModEnabled('stock')) {
			$this->assertEqualsWithDelta(15.0, $m['actual_qty'], 0.0001, '10 used + 5 wasted');
			$this->assertEqualsWithDelta(50.0, $m['overrun_pct'], 0.001);
		}
		if ($machine) {
			$machines = array_column($stats['machines'], null, 'resource_id');
			$k = $machines[$machine] ?? null;
			$this->assertNotNull($k);
			$this->assertSame(30, $k['planned_minutes']);
			$this->assertSame(60, $k['actual_minutes']);
			$this->assertEqualsWithDelta(100.0, $k['overrun_pct'], 0.001);
			$this->assertEqualsWithDelta(60.0, $k['cost'], 0.001);
			$this->assertEqualsWithDelta(120.0, $k['cost_per_good_hour'], 0.001, 'An hour of machine for half an hour of good print');
		}
		$this->assertGreaterThanOrEqual(2, $stats['totals']['runs']);

		$this->assertSame(array(), DesignTraceJobProgress::fetchEstimatorStats($this->db, dol_now() - 7200, dol_now() - 3600)['materials'], 'Outside the period');

		// Staff API, job read right
		$api = $this->api->getStaffEstimatorStats();
		$this->assertArrayHasKey('machines', $api);
		DolibarrApiAccess::$user = $this->newUser(array('design/read'));
		$this->expectCode(403, function () {
			$this->api->getStaffEstimatorStats();
		});
		DolibarrApiAccess::$user = $this->user;
	}
}
