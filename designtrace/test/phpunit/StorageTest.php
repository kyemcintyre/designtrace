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
 * \file        designtrace/test/phpunit/StorageTest.php
 * \ingroup     designtrace
 * \brief       File storage: revision files on the local disk or in S3, moves, reads, deletes; the S3 request signature
 */

dol_include_once('/designtrace/class/storage.class.php');
dol_include_once('/designtrace/class/s3client.class.php');


/**
 * Bucket kept in memory, with the methods of DesignTraceS3Client that DesignTraceStorage uses
 */
class DesignTraceFakeS3
{
	/** @var array<string,string> Key => content */
	public $objects = array();
	/** @var string */
	public $error = '';
	/** @var bool Fail every call (bucket unreachable) */
	public $down = false;

	public function putFile($localpath, $key, $sha256)
	{
		if ($this->down || hash_file('sha256', $localpath) !== $sha256) {
			$this->error = 'put failed';
			return false;
		}
		$this->objects[$key] = file_get_contents($localpath);
		return true;
	}

	public function getToFile($key, $destpath)
	{
		if ($this->down || !isset($this->objects[$key])) {
			$this->error = 'get failed';
			return false;
		}
		return file_put_contents($destpath, $this->objects[$key]) !== false;
	}

	public function head($key)
	{
		if ($this->down) {
			$this->error = 'head failed';
			return -2;
		}
		return isset($this->objects[$key]) ? strlen($this->objects[$key]) : -1;
	}

	public function delete($key)
	{
		if ($this->down) {
			$this->error = 'delete failed';
			return false;
		}
		unset($this->objects[$key]);
		return true;
	}
}


class StorageTest extends DesignTraceTestCase
{
	/** @var DesignTraceFakeS3 */
	private $s3;
	private $part;
	private $revision;

	protected function setUp(): void
	{
		parent::setUp();
		$this->s3 = new DesignTraceFakeS3();
		DesignTraceStorage::$client = $this->s3;
		$this->part = $this->newComponent($this->newDesign(), Component::TYPE_PART, 'Plate');
		$this->revision = $this->newRevision($this->part);
	}

	protected function tearDown(): void
	{
		DesignTraceStorage::$client = null;
		$cache = DesignTraceStorage::getCacheDir();
		if ($cache !== '' && is_dir($cache)) {
			dol_delete_dir_recursive($cache);
		}
		parent::tearDown();
	}

	private function addTo($name, $content, $location)
	{
		$file = $this->revision->addFile($this->user, $this->tmpFile($content), $name, 0, 0, $location);
		$this->assertIsObject($file, 'Add '.$name.': '.$this->revision->error);
		return $file;
	}

	public function testUploadToS3KeepsNoLocalCopyAndReadsBackThroughTheCache()
	{
		$file = $this->addTo('Bracket.step', 'step v1', DesignTraceStorage::S3);
		$this->assertSame(DesignTraceStorage::S3, $file->storage);
		$this->assertSame(DesignTraceStorage::buildKey($file, $this->revision->getEntityId()), $file->storage_key);
		$this->assertSame('step v1', $this->s3->objects[$file->storage_key]);
		$this->assertFileDoesNotExist($this->revision->getFilesDir().'/'.$file->filename);

		$reloaded = new RevisionFile($this->db);
		$reloaded->fetch($file->id);
		$this->assertSame(DesignTraceStorage::S3, $reloaded->storage, 'Stored in the record');

		$path = DesignTraceStorage::getReadablePath($reloaded, $this->revision);
		$this->assertNotSame('', $path, DesignTraceStorage::$error);
		$this->assertSame('step v1', file_get_contents($path));

		// The portals and the API read through getFilePath()
		$row = (object) array('rev_id' => $this->revision->id, 'file_id' => $file->id, 'filename' => $file->filename);
		$this->assertSame('step v1', file_get_contents(DesignTraceClientAccess::getFilePath($this->db, $row)));
	}

	public function testDefaultLocationNeedsS3()
	{
		$this->setConst('DESIGNTRACE_STORAGE_DEFAULT', DesignTraceStorage::S3);
		$this->assertSame(DesignTraceStorage::S3, DesignTraceStorage::getDefaultLocation());
		$this->assertSame(DesignTraceStorage::S3, $this->addTo('a.stl', 'x', '')->storage, 'Default used when none is chosen');

		DesignTraceStorage::$client = null;	// No S3 set up in the test database
		$this->assertSame(DesignTraceStorage::LOCAL, DesignTraceStorage::getDefaultLocation());
		$this->assertSame(-1, $this->revision->addFile($this->user, $this->tmpFile('x'), 'b.stl', 0, 0, DesignTraceStorage::S3));
	}

	public function testFailedUploadLeavesNothingAndKeepsTheReplacedFile()
	{
		$local = $this->addTo('Plate.stl', 'old', DesignTraceStorage::LOCAL);
		$this->s3->down = true;
		$this->assertSame(-1, $this->revision->addFile($this->user, $this->tmpFile('new'), 'Plate.stl', 0, 0, DesignTraceStorage::S3));
		$this->assertSame('old', file_get_contents($this->revision->getFilesDir().'/'.$local->filename), 'A failed S3 upload never overwrites the local file');
		$reloaded = new RevisionFile($this->db);
		$reloaded->fetch($local->id);
		$this->assertSame(hash('sha256', 'old'), $reloaded->sha256);
		$this->assertSame(DesignTraceStorage::LOCAL, $reloaded->storage);
		$this->assertSame(array(), $this->s3->objects);
	}

	public function testReplacingAnS3FileDeletesItsOldObject()
	{
		$first = $this->addTo('Plate.stl', 'v1', DesignTraceStorage::S3);
		$oldkey = $first->storage_key;
		$second = $this->addTo('Plate.stl', 'v2', DesignTraceStorage::S3);
		$this->assertSame((int) $first->id, (int) $second->id, 'Same record');
		$this->assertArrayNotHasKey($oldkey, $this->s3->objects);
		$this->assertSame('v2', $this->s3->objects[$second->storage_key]);

		$third = $this->addTo('Plate.stl', 'v3', DesignTraceStorage::LOCAL);
		$this->assertSame(array(), $this->s3->objects, 'Replaced by a local file: the object goes');
		$this->assertSame(DesignTraceStorage::LOCAL, $third->storage);
		$this->assertSame('v3', file_get_contents($this->revision->getFilesDir().'/'.$third->filename));
	}

	public function testMoveBothWaysOnAReleasedRevision()
	{
		$file = $this->addTo('Plate.stl', 'solid plate', DesignTraceStorage::LOCAL);
		$localpath = $this->revision->getFilesDir().'/'.$file->filename;
		$this->release($this->revision);
		$this->assertTrue($this->revision->isLocked());

		$this->assertSame(1, $this->revision->moveFileStorage($this->user, $file, DesignTraceStorage::S3), (string) $this->revision->error);
		$this->assertFileDoesNotExist($localpath);
		$this->assertSame('solid plate', $this->s3->objects[$file->storage_key]);
		$this->assertSame(0, $this->revision->moveFileStorage($this->user, $file, DesignTraceStorage::S3), 'Already there');
		$this->assertSame(1, $this->countRows("SELECT COUNT(id) as nb FROM ".$this->db->prefix()."actioncomm WHERE code = 'AC_DESIGNTRACE_FILE_STORAGE' AND fk_element = ".((int) $this->revision->id)));

		$key = $file->storage_key;
		$this->assertSame(1, $this->revision->moveFileStorage($this->user, $file, DesignTraceStorage::LOCAL), (string) $this->revision->error);
		$this->assertSame('solid plate', file_get_contents($localpath));
		$this->assertArrayNotHasKey($key, $this->s3->objects);
		$this->assertSame(DesignTraceStorage::LOCAL, $file->storage);
		$this->assertNull($file->storage_key);
		$this->assertSame(hash('sha256', 'solid plate'), $file->sha256, 'Content unchanged');
	}

	public function testMoveRefusesAChangedLocalFileAndAnUnreachableBucket()
	{
		$file = $this->addTo('Plate.stl', 'original', DesignTraceStorage::LOCAL);
		file_put_contents($this->revision->getFilesDir().'/'.$file->filename, 'tampered');
		$this->assertSame(-1, $this->revision->moveFileStorage($this->user, $file, DesignTraceStorage::S3));
		$this->assertSame(array(), $this->s3->objects);

		$s3file = $this->addTo('Other.stl', 'in bucket', DesignTraceStorage::S3);
		$this->s3->down = true;
		$this->assertSame(-1, $this->revision->moveFileStorage($this->user, $s3file, DesignTraceStorage::LOCAL));
		$this->assertSame(DesignTraceStorage::S3, $s3file->storage, 'Record unchanged');
	}

	public function testRenameVerifyAndDeleteS3Files()
	{
		$file = $this->addTo('Plate.stl', 'abc', DesignTraceStorage::S3);
		$key = $file->storage_key;
		$this->assertSame(1, $this->revision->renameFile($this->user, $file, 'Plate-v2.stl'), (string) $this->revision->error);
		$this->assertSame($key, $file->storage_key, 'The key does not depend on the name');
		$this->assertSame($this->part->ref.'-Plate-v2.stl', $file->filename);

		$result = $this->revision->verifyFiles();
		$this->assertSame('ok', $result['files'][$file->id]);
		$this->s3->objects[$key] = 'abcd';
		$this->assertSame('changed', $this->revision->verifyFiles()['files'][$file->id]);
		unset($this->s3->objects[$key]);
		$this->assertSame('missing', $this->revision->verifyFiles()['files'][$file->id]);
		$this->s3->down = true;
		$this->assertSame('error', $this->revision->verifyFiles()['files'][$file->id]);
		$this->s3->down = false;

		$this->s3->objects[$key] = 'abc';
		$this->assertSame(1, $this->revision->deleteFile($this->user, $file));
		$this->assertArrayNotHasKey($key, $this->s3->objects);
	}

	public function testCachedCopyIsCheckedAgainstTheHash()
	{
		$file = $this->addTo('Plate.stl', 'genuine', DesignTraceStorage::S3);
		DesignTraceStorage::forgetCache($file);
		$this->s3->objects[$file->storage_key] = 'GENUINE';	// Same size, other content
		$this->assertSame('', DesignTraceStorage::getReadablePath($file, $this->revision));
		$this->assertStringContainsString('SHA-256', DesignTraceStorage::$error);
	}

	public function testDeletingADraftRevisionDeletesItsObjects()
	{
		$file = $this->addTo('Plate.stl', 'x', DesignTraceStorage::S3);
		$this->assertArrayHasKey($file->storage_key, $this->s3->objects);
		$this->assertSame(1, $this->revision->delete($this->user));
		$this->assertSame(array(), $this->s3->objects);
	}

	/**
	 * AWS's published Signature Version 4 examples for S3 (GET with a range, PUT with an encoded key, a query)
	 */
	public function testSignatureMatchesAwsExamples()
	{
		$ak = 'AKIAIOSFODNN7EXAMPLE';
		$sk = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
		$host = 'examplebucket.s3.amazonaws.com';
		$date = '20130524T000000Z';
		$empty = DesignTraceS3Client::EMPTY_SHA256;

		$auth = DesignTraceS3Client::signV4('GET', '/test.txt', array(), array('host' => $host, 'range' => 'bytes=0-9', 'x-amz-content-sha256' => $empty, 'x-amz-date' => $date), $empty, 'us-east-1', 's3', $ak, $sk, $date);
		$this->assertSame('AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $auth);

		$payload = hash('sha256', 'Welcome to Amazon S3.');
		$auth = DesignTraceS3Client::signV4('PUT', '/'.DesignTraceS3Client::encodePath('test$file.text'), array(), array('Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'host' => $host, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $date, 'x-amz-storage-class' => 'REDUCED_REDUNDANCY'), $payload, 'us-east-1', 's3', $ak, $sk, $date);
		$this->assertStringEndsWith('Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $auth);

		$auth = DesignTraceS3Client::signV4('GET', '/', array('lifecycle' => ''), array('host' => $host, 'x-amz-content-sha256' => $empty, 'x-amz-date' => $date), $empty, 'us-east-1', 's3', $ak, $sk, $date);
		$this->assertStringEndsWith('Signature=fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', $auth);
	}

	public function testObjectUrls()
	{
		$path = new DesignTraceS3Client('https://minio.lan:9000/', '', 'cad', 'a', 'b', true);
		$this->assertSame(array('url' => 'https://minio.lan:9000/cad/p/1/a%20b.stl', 'host' => 'minio.lan:9000', 'uri' => '/cad/p/1/a%20b.stl'), $path->objectUrl('p/1/a b.stl'));
		$this->assertSame('us-east-1', $path->region);
		$virtual = new DesignTraceS3Client('https://s3.ap-southeast-2.amazonaws.com', 'ap-southeast-2', 'cad', 'a', 'b', false);
		$this->assertSame('https://cad.s3.ap-southeast-2.amazonaws.com/k', $virtual->objectUrl('k')['url']);
		$this->assertFalse((new DesignTraceS3Client('minio.lan', '', 'cad', 'a', 'b'))->isConfigured(), 'Endpoint needs a scheme');
	}
}
