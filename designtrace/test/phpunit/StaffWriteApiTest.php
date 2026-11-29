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
 * \file        designtrace/test/phpunit/StaffWriteApiTest.php
 * \ingroup     designtrace
 * \brief       Staff write endpoints used by CAD plugins: create designs, components and revisions, files, submit, links, CAD time
 */

dol_include_once('/designtrace/class/cadtime.class.php');
dol_include_once('/designtrace/class/componentlink.class.php');

class StaffWriteApiTest extends DesignTraceTestCase
{
	/**
	 * @var DesignTrace
	 */
	private $api;

	protected function setUp(): void
	{
		parent::setUp();
		// See ApiLibraryTest: Restler's own loader and exception are not loaded under PHPUnit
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

	private function expectCode($code, callable $call, $contains = '')
	{
		try {
			$call();
		} catch (\Luracast\Restler\RestException $e) {
			$this->assertSame($code, $e->getCode(), $e->getMessage());
			if ($contains !== '') {
				$this->assertStringContainsString($contains, $e->getMessage());
			}
			return;
		}
		$this->fail('Expected a '.$code);
	}

	public function testRightsAreChecked()
	{
		$reader = $this->newUser(array('design/read', 'component/read', 'componentrevision/read'));
		DolibarrApiAccess::$user = $reader;
		$this->expectCode(403, function () {
			$this->api->createStaffDesign(array('label' => 'ZZ'));
		}, 'design write');
		$this->expectCode(403, function () {
			$this->api->createStaffComponent(1, array('type' => 'part'));
		}, 'component write');
		$this->expectCode(403, function () {
			$this->api->createStaffRevision(1);
		}, 'componentrevision write');
		$this->expectCode(403, function () {
			$this->api->uploadStaffRevisionFile(1, 'a.step', base64_encode('x'));
		}, 'componentrevision write');
		$this->expectCode(403, function () {
			$this->api->submitStaffRevision(1);
		}, 'componentrevision write');
		$this->expectCode(403, function () {
			$this->api->syncStaffRevisionChildren(1, array('children' => array()));
		}, 'componentrevision write');
		$this->expectCode(403, function () {
			$this->api->logStaffComponentTime(1, array('seconds' => 60));
		}, 'component write');
	}

	public function testNoComponentsInAnArchivedDesign()
	{
		$design = $this->api->createStaffDesign(array('label' => 'ZZ archived'));
		$obj = new Design($this->db);
		$obj->fetch($design['id']);
		$this->assertGreaterThan(0, $obj->cancel($this->user));
		$this->expectCode(409, function () use ($design) {
			$this->api->createStaffComponent($design['id'], array('type' => 'part'));
		}, 'archived');
	}

	public function testProjectNeedsTheProjectRight()
	{
		$user = $this->newUser(array('design/read', 'design/write'));
		DolibarrApiAccess::$user = $user;
		$this->expectCode(403, function () {
			$this->api->createStaffDesign(array('label' => 'ZZ', 'project_id' => 1));
		}, 'projects');
	}

	public function testChildrenAndFileDeleteRefusedOnLockedRevisions()
	{
		$design = $this->newDesign(array(), true);
		$asm = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'ZZ asm');
		$part = $this->newComponent($design, Component::TYPE_PART, 'ZZ part');
		$partRev = $this->newRevision($part, true);
		$asmRev = $this->newRevision($asm);
		$file = $this->api->uploadStaffRevisionFile($asmRev->id, 'asm.FCStd', base64_encode('data'));
		$this->release($asmRev);

		$this->expectCode(409, function () use ($asmRev, $partRev) {
			$this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array(array('child_revision_id' => $partRev->id, 'type' => 'uses'))));
		}, '');
		$this->expectCode(409, function () use ($file) {
			$this->api->deleteStaffRevisionFile($file['file_id']);
		}, '');
		$this->assertSame(1, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_revisionfile WHERE fk_revision = ".((int) $asmRev->id)));
	}

	public function testAcknowledgeNeedsItsOwnRight()
	{
		// Writing revisions is not enough to clear a flag: the cards ask for the acknowledge right
		$writer = $this->newUser(array('design/read', 'component/read', 'componentrevision/read', 'componentrevision/write'));
		DolibarrApiAccess::$user = $writer;
		$this->expectCode(403, function () {
			$this->api->acknowledgeStaffLink(1, 'x');
		}, 'componentrevision acknowledgeflag');
	}

	public function testCreateDesignChecksCustomerAndProject()
	{
		$this->expectCode(404, function () {
			$this->api->createStaffDesign(array('label' => 'ZZ', 'project_id' => 999999999));
		}, 'Project');
		$this->expectCode(404, function () {
			$this->api->createStaffDesign(array('label' => 'ZZ', 'socid' => 999999999));
		}, 'Customer');
	}

	public function testOversizedUploadIsRefusedBeforeDecoding()
	{
		$this->setConst('DESIGNTRACE_MAX_UPLOAD_MB', '1');
		$design = $this->newDesign(array(), true);
		$part = $this->newComponent($design, Component::TYPE_PART, 'ZZ big');
		$rev = $this->newRevision($part);
		$big = base64_encode(str_repeat('a', 3 * 1048576));
		$this->expectCode(409, function () use ($rev, $big) {
			$this->api->uploadStaffRevisionFile($rev->id, 'big.step', $big);
		}, 'larger than');
	}

	public function testCreateDesignComponentAndRevision()
	{
		$this->expectCode(400, function () {
			$this->api->createStaffDesign(array('label' => ' '));
		}, 'label');
		$this->expectCode(400, function () {
			$this->api->createStaffDesign(array('label' => 'ZZ', 'ownership' => 'nobody'));
		}, 'ownership');

		$design = $this->api->createStaffDesign(array('label' => 'ZZ API design'));
		$this->assertGreaterThan(0, $design['id']);
		$this->assertStringNotContainsString('PROV', $design['ref'], 'A design gets its number at once');
		$this->assertSame(Design::STATUS_VALIDATED, $design['status']);

		$this->expectCode(400, function () use ($design) {
			$this->api->createStaffComponent($design['id'], array('type' => 'widget'));
		}, 'type');
		$this->expectCode(400, function () use ($design) {
			$this->api->createStaffComponent($design['id'], array('type' => 'drawing'));
		}, 'drawing_type');
		$this->expectCode(400, function () use ($design) {
			$this->api->createStaffComponent($design['id'], array('type' => 'part', 'drawing_type' => 'proof'));
		}, 'drawing_type');
		$this->expectCode(404, function () {
			$this->api->createStaffComponent(999999999, array('type' => 'part'));
		}, 'Design');

		$part = $this->api->createStaffComponent($design['id'], array('type' => 'part', 'label' => 'ZZ bracket'));
		$asm = $this->api->createStaffComponent($design['id'], array('type' => 'assembly', 'label' => 'ZZ frame'));
		$drw = $this->api->createStaffComponent($design['id'], array('type' => 'drawing', 'drawing_type' => 'proof', 'label' => 'ZZ frame drawing'));
		$this->assertNotSame($part['ref'], $asm['ref']);
		$this->assertNotEmpty($drw['ref']);

		$rev = $this->api->createStaffRevision($part['id']);
		$this->assertSame('A', $rev['rev']);
		$this->assertSame(ComponentRevision::STATUS_DRAFT, $rev['status']);
		$this->assertSame($part['ref'].'-A', $rev['ref']);
		$this->expectCode(409, function () use ($part) {
			$this->api->createStaffRevision($part['id']);
		}, '');
		$this->expectCode(404, function () {
			$this->api->createStaffRevision(999999999);
		}, 'Component');
	}

	public function testFilesOnlyOnDraftsAndReplaced()
	{
		$design = $this->newDesign(array(), true);
		$component = $this->newComponent($design);
		$rev = $this->newRevision($component);

		$this->expectCode(400, function () use ($rev) {
			$this->api->uploadStaffRevisionFile($rev->id, 'a.FCStd', '***not base64***');
		}, 'base64');
		$this->expectCode(400, function () use ($rev) {
			$this->api->uploadStaffRevisionFile($rev->id, 'a.FCStd', base64_encode('x'), 'weird');
		}, 'role');

		$first = $this->api->uploadStaffRevisionFile($rev->id, 'bracket.FCStd', base64_encode('version one'));
		$this->assertSame(RevisionFile::ROLE_SOURCE, $first['role'], 'The role is guessed from the extension');
		$this->assertSame(hash('sha256', 'version one'), $first['sha256']);
		$this->assertSame(11, $first['filesize']);

		$second = $this->api->uploadStaffRevisionFile($rev->id, 'bracket.FCStd', base64_encode('version two!'));
		$this->assertSame($first['file_id'], $second['file_id'], 'The same name replaces the file');
		$this->assertSame(hash('sha256', 'version two!'), $second['sha256']);

		$step = $this->api->uploadStaffRevisionFile($rev->id, 'bracket.step', base64_encode('step data'), 'presentation');
		$this->assertSame(RevisionFile::ROLE_PRESENTATION, $step['role']);
		$this->assertSame(2, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_revisionfile WHERE fk_revision = ".((int) $rev->id)));

		$this->assertTrue($this->api->deleteStaffRevisionFile($step['file_id'])['deleted']);
		$this->assertSame(1, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_revisionfile WHERE fk_revision = ".((int) $rev->id)));
		$this->expectCode(404, function () use ($step) {
			$this->api->deleteStaffRevisionFile($step['file_id']);
		}, 'File');

		// In review: no more uploads
		$this->assertSame(ComponentRevision::STATUS_INREVIEW, $this->api->submitStaffRevision($rev->id)['status']);
		$this->expectCode(409, function () use ($rev) {
			$this->api->uploadStaffRevisionFile($rev->id, 'late.step', base64_encode('x'));
		}, 'Draft');
		$this->expectCode(409, function () use ($rev) {
			$this->api->submitStaffRevision($rev->id);
		}, '');
	}

	public function testSyncChildren()
	{
		$design = $this->newDesign(array(), true);
		$asm = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'ZZ asm');
		$partA = $this->newComponent($design, Component::TYPE_PART, 'ZZ part A');
		$partB = $this->newComponent($design, Component::TYPE_PART, 'ZZ part B');
		$drw = $this->newComponent($design, Component::TYPE_DRAWING, 'ZZ drawing', Component::DRAWING_CONCEPT);
		$asmRev = $this->newRevision($asm);
		$revA = $this->newRevision($partA);
		$revB = $this->newRevision($partB);
		$drwRev = $this->newRevision($drw);

		$this->expectCode(400, function () use ($asmRev) {
			$this->api->syncStaffRevisionChildren($asmRev->id, array());
		}, 'children');
		$this->expectCode(400, function () use ($asmRev, $revA) {
			$this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array(array('child_revision_id' => $revA->id, 'type' => 'contains'))));
		}, 'type');
		$this->expectCode(400, function () use ($asmRev, $revA) {
			$this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array(
				array('child_revision_id' => $revA->id, 'type' => 'uses'),
				array('child_revision_id' => $revA->id, 'type' => 'uses'),
			)));
		}, 'twice');

		$res = $this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array(
			array('child_revision_id' => $revA->id, 'type' => 'uses', 'qty' => 4),
			array('child_revision_id' => $revB->id, 'type' => 'uses'),
		)));
		$this->assertSame(2, $res['created']);
		$this->assertCount(2, $res['links']);

		// Change one quantity, drop the other, add nothing
		$res = $this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array(
			array('child_revision_id' => $revA->id, 'type' => 'uses', 'qty' => 6),
		)));
		$this->assertSame(array(0, 1, 1), array($res['created'], $res['updated'], $res['removed']));
		$this->assertSame(6.0, $res['links'][0]['qty']);

		// Same list again changes nothing
		$res = $this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array(
			array('child_revision_id' => $revA->id, 'type' => 'uses', 'qty' => 6),
		)));
		$this->assertSame(array(0, 0, 0), array($res['created'], $res['updated'], $res['removed']));

		// A refused entry (a part cannot "use" anything) leaves the links alone
		$this->expectCode(409, function () use ($revA, $revB) {
			$this->api->syncStaffRevisionChildren($revA->id, array('children' => array(array('child_revision_id' => $revB->id, 'type' => 'uses'))));
		}, '');
		$this->assertSame(0, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_componentlink WHERE fk_parent = ".((int) $revA->id)));

		// A drawing depicts
		$res = $this->api->syncStaffRevisionChildren($drwRev->id, array('children' => array(array('child_revision_id' => $asmRev->id, 'type' => 'depicts'))));
		$this->assertSame('depicts', $res['links'][0]['type']);
		$this->assertNull($res['links'][0]['qty']);

		// An empty list removes everything
		$res = $this->api->syncStaffRevisionChildren($asmRev->id, array('children' => array()));
		$this->assertSame(1, $res['removed']);
		$this->assertSame(0, $this->countRows("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."designtrace_componentlink WHERE fk_parent = ".((int) $asmRev->id)));
	}

	public function testAcknowledgeLink()
	{
		$design = $this->newDesign(array(), true);
		$asm = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'ZZ asm');
		$part = $this->newComponent($design, Component::TYPE_PART, 'ZZ part');
		$partRev = $this->newRevision($part, true);
		$asmRev = $this->newRevision($asm);
		$link = $this->newLink($asmRev, $partRev, ComponentLink::TYPE_USES, 1);
		$this->assertGreaterThan(0, $link->id);
		$this->release($asmRev);	// only the links of a component's current (released) revision carry flags

		$this->expectCode(400, function () use ($link) {
			$this->api->acknowledgeStaffLink($link->id, ' ');
		}, 'note');
		$this->expectCode(409, function () use ($link) {
			$this->api->acknowledgeStaffLink($link->id, 'Fine as is');
		}, '');	// not flagged: the child has not changed
		$this->expectCode(404, function () {
			$this->api->acknowledgeStaffLink(999999999, 'x');
		}, 'Link');

		// A newer released revision of the part flags the link; acknowledging clears it
		$newRev = $this->newRevision($part, true);
		$this->assertGreaterThan(0, $newRev->id);
		$link->fetch($link->id);
		$this->assertSame(ComponentLink::FLAG_NEEDS_UPDATE, (int) $link->flag_status);
		$res = $this->api->acknowledgeStaffLink($link->id, 'Fine as is');
		$this->assertSame(ComponentLink::FLAG_ACKNOWLEDGED, $res['flag_status']);
	}

	public function testOverviewShowsNeedsUpdateFlags()
	{
		$design = $this->newDesign(array(), true);
		$asm = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'ZZ asm');
		$part = $this->newComponent($design, Component::TYPE_PART, 'ZZ part');
		$partRev = $this->newRevision($part, true);
		$asmRev = $this->newRevision($asm);
		$this->newLink($asmRev, $partRev, ComponentLink::TYPE_USES, 1);
		$this->release($asmRev);
		$flags = function () use ($design, $asm, $part) {
			$byid = array();
			foreach ($this->api->getStaffDesignOverview($design->id)['tree'] as $node) {
				$byid[$node['id']] = $node['flag'];
			}
			return array($byid[$asm->id], $byid[$part->id]);
		};
		$this->assertSame(array(null, null), $flags());
		$this->newRevision($part, true);	// a newer part revision flags the assembly
		$this->assertSame(array('needs_update', null), $flags());
	}

	public function testOverviewListsTheRevisionLinks()
	{
		$design = $this->newDesign(array(), true);
		$asm = $this->newComponent($design, Component::TYPE_ASSEMBLY, 'ZZ asm');
		$part = $this->newComponent($design, Component::TYPE_PART, 'ZZ part');
		$partRev = $this->newRevision($part, true);
		$asmRev = $this->newRevision($asm);
		$link = $this->newLink($asmRev, $partRev, ComponentLink::TYPE_USES, 3);
		$this->assertGreaterThan(0, $link->id);
		$nodes = array();
		foreach ($this->api->getStaffDesignOverview($design->id)['tree'] as $node) {
			$nodes[$node['id']] = $node;
		}
		$this->assertSame(array(), $nodes[$part->id]['revisions'][0]['links']);
		$links = $nodes[$asm->id]['revisions'][0]['links'];
		$this->assertCount(1, $links);
		$this->assertSame(array((int) $partRev->id, (int) $part->id, 'uses', 3.0), array($links[0]['child_revision_id'], $links[0]['child_component_id'], $links[0]['type'], $links[0]['qty']));
	}

	public function testLogComponentTime()
	{
		$project = $this->newProject();
		$design = $this->newDesign(array('fk_project' => $project->id), true);
		$component = $this->newComponent($design);

		$this->expectCode(400, function () use ($component) {
			$this->api->logStaffComponentTime($component->id, array('seconds' => 0));
		}, 'seconds');
		$this->expectCode(404, function () {
			$this->api->logStaffComponentTime(999999999, array('seconds' => 60));
		}, 'Component');

		$res = $this->api->logStaffComponentTime($component->id, array('seconds' => 1800, 'note' => 'From FreeCAD'));
		$this->assertGreaterThan(0, $res['time_id']);
		$lines = DesignTraceCadTime::fetchLines($this->db, $design);
		$this->assertSame(1800, array_sum(array_map(function ($l) {
			return (int) $l->duration;
		}, $lines)), 'The design rolls up the component time');
	}
}
