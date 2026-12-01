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
 * \file        designtrace/test/phpunit/JobQuoteTest.php
 * \ingroup     designtrace
 * \brief       Production jobs started from a quote (class/jobquote.class.php): drafts until the order, then moved to it
 */

require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
dol_include_once('/designtrace/class/jobquote.class.php');
dol_include_once('/designtrace/lib/designtrace_jobcost.lib.php');

class JobQuoteTest extends DesignTraceTestCase
{
	/**
	 * Validated quote with two lines: 3 lamp shades at 50, 1 base at 80
	 */
	private function newQuoteWithLines($socid)
	{
		$quote = $this->newQuote($socid, false);
		$this->assertGreaterThan(0, $quote->addline('ZZ lamp shade', 50, 3, 0), (string) $quote->error);
		$this->assertGreaterThan(0, $quote->addline('ZZ lamp base', 80, 1, 0), (string) $quote->error);
		$this->assertOk($quote->valid($this->user), $quote, 'Validate quote');
		$quote->fetch($quote->id);
		return $quote;
	}

	private function newQuoteJob($quote)
	{
		$job = new Job($this->db);
		$job->job_type = Job::TYPE_ORDER;
		$job->fk_propal = $quote->id;
		$job->label = 'ZZ lamp job';
		$this->assertGreaterThan(0, $job->create($this->user), (string) $job->error);
		return $job;
	}

	public function testDraftOnTheQuoteThenMovedToTheOrder()
	{
		$customer = $this->newCustomer();
		$quote = $this->newQuoteWithLines($customer->id);
		$job = $this->newQuoteJob($quote);
		$this->assertSame((int) $customer->id, (int) $job->fk_soc, 'The quote\'s customer');
		$this->assertEmpty($job->fk_commande);

		$shade = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$this->assertIsObject($shade, (string) $job->error);
		$this->assertEquals(3, (float) $shade->qty, 'The quote line\'s quantity');
		$base = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[1]->id));
		$this->assertIsObject($base, (string) $job->error);
		$this->assertFalse(is_object($job->addOutput($this->user, array('kind' => JobOutput::KIND_ORDER_LINE, 'fk_commandedet' => 1))), 'No order yet');
		$job->addStep($this->user, $shade, 'ZZ Print shade', JobStep::TYPE_PRINT);
		$job->addStep($this->user, $base, 'ZZ Print base', JobStep::TYPE_PRINT);

		$this->assertSame(-1, $job->setReady($this->user), 'Cannot start before the order');
		$this->assertStringContainsString('it has an order', (string) $job->error);

		$rows = designtraceDocumentJobRows($this->db, $quote, $this->user);
		$this->assertStringContainsString('job_card.php?id='.((int) $job->id), $rows, 'Listed on the quote card');

		// The order made from the quote takes the job (ORDER_CREATE trigger)
		$order = new Commande($this->db);
		$orderid = $order->createFromProposal($quote, $this->user);
		$this->assertGreaterThan(0, $orderid, (string) $order->error);
		$order->fetch($orderid);
		$job->fetch($job->id);
		$this->assertSame((int) $orderid, (int) $job->fk_commande, 'Moved to the order');
		$this->assertSame((int) $quote->id, (int) $job->fk_propal, 'Still knows its quote');
		$outputs = $job->fetchOutputs();
		$this->assertSame(array(JobOutput::KIND_ORDER_LINE, JobOutput::KIND_ORDER_LINE), array_map(function ($o) {
			return (int) $o->kind;
		}, $outputs));
		$this->assertSame((int) $order->lines[0]->id, (int) $outputs[0]->fk_commandedet, 'Each quote line onto its order line');
		$this->assertSame((int) $order->lines[1]->id, (int) $outputs[1]->fk_commandedet);
		$this->assertEmpty($outputs[0]->fk_propaldet);
		$this->assertStringContainsString('now on the order', designtraceDocumentJobRows($this->db, $quote, $this->user));
		$this->assertStringContainsString('job_card.php?id='.((int) $job->id), designtraceDocumentJobRows($this->db, $order, $this->user), 'And on the order card');

		$this->assertSame(-1, $job->setReady($this->user), 'The order is still a draft');
		$this->assertOk($order->valid($this->user), $order, 'Validate order');
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
		$this->assertStringStartsWith('JOB-', $job->ref);
		$this->assertEqualsWithDelta(230.0, (float) DesignTraceJobCost::getRevenue($job), 0.001, 'Both order lines (3 × 50 + 80) now count as its revenue');
	}

	public function testOnlyOpenQuotesAndLinesOfTheQuote()
	{
		$customer = $this->newCustomer();
		$quote = $this->newQuoteWithLines($customer->id);
		$other = $this->newQuoteWithLines($customer->id);
		$job = $this->newQuoteJob($quote);
		$this->assertFalse(is_object($job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $other->lines[0]->id))), 'Not a line of another quote');

		$this->db->query("UPDATE ".$this->db->prefix()."propal SET fk_statut = ".Propal::STATUS_NOTSIGNED." WHERE rowid = ".((int) $other->id));
		$refused = new Job($this->db);
		$refused->job_type = Job::TYPE_ORDER;
		$refused->fk_propal = $other->id;
		$this->assertLessThan(0, $refused->create($this->user), 'A refused quote');

		// Lines that no longer match: the output keeps its label as a product output
		$this->assertIsObject($job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[1]->id)), (string) $job->error);
		$order = $this->newOrder($customer->id, false, false, array(array(10, 7)));
		$this->assertSame(1, DesignTraceJobQuote::moveToOrder($this->db, $this->user, $quote->id, $order->id));
		$outputs = $job->fetchOutputs();
		$this->assertSame(JobOutput::KIND_PRODUCT, (int) $outputs[0]->kind);
		$this->assertSame('ZZ lamp base', (string) $outputs[0]->label);
		$this->assertCount(1, DesignTraceJobQuote::$warnings);
		$this->assertSame(0, DesignTraceJobQuote::moveToOrder($this->db, $this->user, $quote->id, $order->id), 'Moved once');
	}

	public function testAttachAnOrderNotMadeFromTheQuote()
	{
		$customer = $this->newCustomer();
		$quote = $this->newQuoteWithLines($customer->id);
		$job = $this->newQuoteJob($quote);
		$shade = $job->addOutput($this->user, array('kind' => JobOutput::KIND_QUOTE_LINE, 'fk_propaldet' => $quote->lines[0]->id));
		$this->assertIsObject($shade, (string) $job->error);

		$this->assertLessThan(0, DesignTraceJobQuote::attachOrder($this->db, $this->user, $job, $this->newOrder($this->newCustomer('ZZ Other')->id, false)->id), 'Another customer\'s order');
		$this->assertStringContainsString('another customer', (string) $job->error);
		$this->assertLessThan(0, DesignTraceJobQuote::attachOrder($this->db, $this->newUser(array('job/read')), $job, 1), 'Needs job write');

		// An order made by hand with the same lines
		$order = $this->newOrder($customer->id, false, false, array(array(50, 3), array(80, 1)));
		$this->assertArrayHasKey((int) $order->id, DesignTraceJobQuote::fetchAttachableOrders($this->db, $job));
		$this->assertSame(1, DesignTraceJobQuote::attachOrder($this->db, $this->user, $job, $order->id), (string) $job->error);
		$this->assertSame((int) $order->id, (int) $job->fk_commande);
		$order->fetch($order->id);
		$outputs = $job->fetchOutputs();
		$this->assertSame(JobOutput::KIND_ORDER_LINE, (int) $outputs[0]->kind);
		$this->assertSame((int) $order->lines[0]->id, (int) $outputs[0]->fk_commandedet);
		$this->assertLessThan(0, DesignTraceJobQuote::attachOrder($this->db, $this->user, $job, $order->id), 'Once only');

		$job->addStep($this->user, $outputs[0], 'ZZ Print shade', JobStep::TYPE_PRINT);
		$this->assertOk($order->valid($this->user), $order, 'Validate order');
		$this->assertSame(1, $job->setReady($this->user), (string) $job->error);
	}
}
