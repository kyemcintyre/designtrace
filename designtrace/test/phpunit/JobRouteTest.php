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
 * \file        designtrace/test/phpunit/JobRouteTest.php
 * \ingroup     designtrace
 * \brief       Production jobs, phase 3 (class/jobroute.class.php): templates, copy from a job, reorders, assembly expansion
 */

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
dol_include_once('/designtrace/class/jobroute.class.php');

class JobRouteTest extends DesignTraceTestCase
{
	private function newProduct($label, $type = Product::TYPE_SERVICE)
	{
		$product = new Product($this->db);
		$product->ref = 'ZZ-'.$label.'-'.mt_rand(100000, 999999);
		$product->label = $label;
		$product->type = $type;	// Services by default: no stock needed to plan them
		$product->status = 1;	// On sale (orders refuse products that are not)
		$product->status_buy = 1;
		$this->assertOk($product->create($this->user), $product, 'Create product');
		return $product;
	}

	private function newJob($props = array())
	{
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_INTERNAL;
		foreach ($props as $key => $value) {
			$job->$key = $value;
		}
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		return $job;
	}

	private function routeOf($job, $output)
	{
		$route = array();
		foreach ($job->fetchSteps($output) as $step) {
			$materials = array();
			foreach ($job->fetchMaterials($step) as $m) {
				$materials[] = (int) $m->fk_product.'×'.price2num($m->qty_planned);
			}
			$route[] = $step->label.(int) $step->type.($step->planned_minutes !== null ? '/'.$step->planned_minutes : '').'['.implode(',', $materials).']';
		}
		return $route;
	}

	public function testTemplatesAreSavedFromARouteAndApplied()
	{
		$primer = $this->newProduct('Primer');
		$job = $this->newJob();
		$a = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'A'));
		$job->addStep($this->user, $a, 'Print', JobStep::TYPE_PRINT, 0, 90);
		$paint = $job->addStep($this->user, $a, 'Paint', JobStep::TYPE_PAINT);
		$job->addMaterial($this->user, $paint, $primer->id, 12.5, 0, 1);

		$this->assertSame(-1, DesignTraceJobRoute::saveAsTemplate($this->user, $job, $a, ''), 'Needs a name');
		$templateid = DesignTraceJobRoute::saveAsTemplate($this->user, $job, $a, 'ZZ FDM + paint');
		$this->assertGreaterThan(0, $templateid, (string) $job->error);
		$this->assertArrayHasKey($templateid, DesignTraceJobRoute::fetchTemplates($this->db));

		$b = $job->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'B'));
		$this->assertSame(2, DesignTraceJobRoute::applyTemplate($this->user, $job, $b, $templateid));
		$this->assertSame($this->routeOf($job, $a), $this->routeOf($job, $b));
		$this->assertSame(2, DesignTraceJobRoute::applyTemplate($this->user, $job, $b, $templateid), 'Appended again');
		$this->assertCount(4, $job->fetchSteps($b));

		$this->assertTrue(DesignTraceJobRoute::setTemplateActive($this->db, $templateid, 0));
		$this->assertArrayNotHasKey($templateid, DesignTraceJobRoute::fetchTemplates($this->db), 'Switched off: not offered');
		$this->assertArrayHasKey($templateid, DesignTraceJobRoute::fetchTemplates($this->db, false));
		$this->assertTrue(DesignTraceJobRoute::deleteTemplate($this->db, $templateid));
		$this->assertCount(4, $job->fetchSteps($b), 'Steps stay on the job');
		$this->assertSame(-1, DesignTraceJobRoute::applyTemplate($this->user, $job, $b, $templateid));
	}

	public function testCopyFromAPastJob()
	{
		$filament = $this->newProduct('PLA');
		$partA = $this->newComponent($this->newDesign(), Component::TYPE_PART, 'Gear');
		$revA = $this->newRevision($partA, true);
		$source = $this->newJob(array('label' => 'ZZ first run'));
		$gear = $source->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $revA->id, 'qty' => 4));
		$base = $source->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'Base'));
		$source->addDependency($base, $gear);
		$print = $source->addStep($this->user, $gear, 'Print', JobStep::TYPE_PRINT, 0, 45);
		$source->addMaterial($this->user, $print, $filament->id, 8);
		$source->addStep($this->user, $base, 'Mill', JobStep::TYPE_MACHINE);

		// An empty job takes the outputs, their dependencies and routes
		$copy = $this->newJob(array('copy_from_job' => $source->id));
		$outputs = $copy->fetchOutputs();
		$this->assertCount(2, $outputs);
		$this->assertSame((int) $source->id, (int) $copy->fk_source_job);
		$this->assertSame($this->routeOf($source, $gear), $this->routeOf($copy, $outputs[0]));
		$this->assertSame(array((int) $outputs[0]->id), $copy->getDependencies((int) $outputs[1]->id));

		// A job with its own outputs: matched by component when the revision is newer
		$revB = $this->newRevision($partA);
		$this->release($revB);
		$later = $this->newJob();
		$newgear = $later->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $revB->id, 'qty' => 10));
		$other = $later->addOutput($this->user, array('kind' => JobOutput::KIND_PRODUCT, 'label' => 'Something else'));
		$this->assertSame(1, DesignTraceJobRoute::copyFrom($this->user, $later, $source), (string) $later->error);
		$this->assertSame($this->routeOf($source, $gear), $this->routeOf($later, $newgear));
		$this->assertCount(0, $later->fetchSteps($other), 'No match, no route');
		$this->assertSame(0, DesignTraceJobRoute::copyFrom($this->user, $later, $source), 'Outputs with a route are left alone');
	}

	public function testAJobForAReorderCopiesTheOriginalJob()
	{
		$soc = $this->newCustomer();
		$kit = $this->newProduct('Kit', Product::TYPE_PRODUCT);
		$order = $this->newOrder($soc->id, false);
		$order->addline('ZZ kit', 20, 2, 0, 0, 0, $kit->id);
		$order->fetch($order->id);
		$this->assertOk($order->valid($this->user), $order, 'Validate order');
		$order->fetch($order->id);
		$order->fetch_lines();

		$first = $this->newJob(array('job_type' => Job::TYPE_ORDER, 'fk_commande' => $order->id));
		$out = $first->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => $order->lines[0]->id));
		$step = $first->addStep($this->user, $out, 'Print kit', JobStep::TYPE_PRINT, 0, 120);
		$first->setReady($this->user);
		$first->recordAttempt($this->user, $step, JobAttempt::RESULT_SUCCESS, array('qty_good' => 2));
		$this->assertSame(1, $first->setDone($this->user), (string) $first->error);

		// Reorder: original order → quote → new order
		$quote = $this->newQuote($soc->id);
		$quote->add_object_linked('commande', $order->id);
		$reorder = $this->newOrder($soc->id, false);
		$reorder->addline('ZZ kit', 20, 5, 0, 0, 0, $kit->id);
		$reorder->fetch($reorder->id);
		$this->assertOk($reorder->valid($this->user), $reorder, 'Validate reorder');
		$reorder->add_object_linked('propal', $quote->id);
		$reorder->fetch_lines();

		$job = $this->newJob(array('job_type' => Job::TYPE_ORDER, 'fk_commande' => $reorder->id));
		$this->assertSame((int) $first->id, (int) $job->fk_source_job);
		$outputs = $job->fetchOutputs();
		$this->assertCount(1, $outputs);
		$this->assertSame((int) $reorder->lines[0]->id, (int) $outputs[0]->fk_commandedet, 'Matched to the new order line by product');
		$this->assertEquals(5, (float) $outputs[0]->qty, 'Quantity of the new order');
		$this->assertSame(array('Print kit1/120[]'), $this->routeOf($job, $outputs[0]));
	}

	public function testAssembliesExpandIntoTheirParts()
	{
		$design = $this->newDesign();
		$screw = $this->newProduct('M3 screw', Product::TYPE_SERVICE);
		$plate = $this->newComponent($design, Component::TYPE_PART, 'Plate');
		$knob = $this->newComponent($design, Component::TYPE_PART, 'Knob');
		$fixing = $this->newComponent($design, Component::TYPE_PART, 'Screw');
		$fixing->sourcing = Component::SOURCING_BUY;
		$fixing->fk_product = $screw->id;
		$fixing->update($this->user);
		$loose = $this->newComponent($design, Component::TYPE_PART, 'Magnet');
		$loose->sourcing = Component::SOURCING_BUY;
		$loose->update($this->user);
		$sub = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'Lid');
		$top = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'Box');

		$plateRev = $this->newRevision($plate, true);
		$knobRev = $this->newRevision($knob, true);
		$fixingRev = $this->newRevision($fixing, true);
		$looseRev = $this->newRevision($loose, true);
		$subRev = $this->newRevision($sub);
		$this->newLink($subRev, $knobRev, ComponentLink::TYPE_USES, 1);
		$this->release($subRev);
		$topRev = $this->newRevision($top);
		$this->newLink($topRev, $plateRev, ComponentLink::TYPE_USES, 2);
		$this->newLink($topRev, $subRev, ComponentLink::TYPE_USES, 1);
		$this->newLink($topRev, $fixingRev, ComponentLink::TYPE_USES, 4);
		$this->newLink($topRev, $looseRev, ComponentLink::TYPE_USES, 2);
		$this->release($topRev);

		$job = $this->newJob();
		$box = $job->addOutput($this->user, array('kind' => JobOutput::KIND_REVISION, 'fk_revision' => $topRev->id, 'qty' => 3));
		$job->warnings = array();
		$this->assertSame(3, DesignTraceJobRoute::expandAssembly($this->user, $job, $box), (string) $job->error);

		$byrev = array();
		foreach ($job->fetchOutputs() as $o) {
			$byrev[(int) $o->fk_revision] = $o;
		}
		$this->assertEquals(6, (float) $byrev[(int) $plateRev->id]->qty, '2 per box × 3');
		$this->assertEquals(3, (float) $byrev[(int) $subRev->id]->qty);
		$this->assertEquals(3, (float) $byrev[(int) $knobRev->id]->qty, 'Sub-assembly expanded too');
		$this->assertEqualsCanonicalizing(array((int) $byrev[(int) $plateRev->id]->id, (int) $byrev[(int) $subRev->id]->id), $job->getDependencies((int) $box->id));
		$this->assertSame(array((int) $byrev[(int) $knobRev->id]->id), $job->getDependencies((int) $byrev[(int) $subRev->id]->id));

		$steps = $job->fetchSteps($box);
		$this->assertCount(1, $steps);
		$this->assertSame(JobStep::TYPE_ASSEMBLE, (int) $steps[0]->type);
		$materials = $job->fetchMaterials($steps[0]);
		$this->assertCount(1, $materials);
		$this->assertSame((int) $screw->id, (int) $materials[0]->fk_product);
		$this->assertEquals(4, (float) $materials[0]->qty_planned, '4 per box, per run');
		$this->assertSame(1, (int) $materials[0]->reserve);
		$this->assertCount(1, $job->warnings, 'The magnet has no product');

		$this->assertSame(-1, DesignTraceJobRoute::expandAssembly($this->user, $job, $byrev[(int) $plateRev->id]), 'A part does not expand');
	}
}
