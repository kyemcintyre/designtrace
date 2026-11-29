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
 *	\file       designtrace/class/storage.class.php
 *	\ingroup    designtrace
 *	\brief      Where a revision file is kept: on the local disk or in an S3 bucket
 */

dol_include_once('/designtrace/class/s3client.class.php');


/**
 * Each revision file has a storage location (RevisionFile::$storage): 'local' (the revision's documents
 * directory, as before) or 's3' (an object in the bucket of the module setup, key in RevisionFile::$storage_key).
 *
 * Object keys do not depend on the file name or the revision ref ({prefix}{entity}/revisionfile/{id}/{sha256}),
 * so renaming a file or a draft's rev never touches the bucket. Everything that reads a file's content asks
 * getReadablePath(): an S3 file is downloaded once into a local cache (checked against the recorded SHA-256)
 * and served from there, so downloads, the API, the Web portal and hashing work the same for both.
 */
class DesignTraceStorage
{
	const LOCAL = 'local';
	const S3 = 's3';

	const DEFAULT_CACHE_HOURS = 24;

	/**
	 * @var DesignTraceS3Client|object|null	Client used instead of the setup's (tests: any object with the same methods)
	 */
	public static $client = null;

	/**
	 * @var string Last error
	 */
	public static $error = '';

	/**
	 * Locations a file can be kept in, with their labels
	 *
	 * @return	array<string,string>
	 */
	public static function getLocations()
	{
		global $langs;
		$langs->load('designtrace@designtrace');
		return array(self::LOCAL => $langs->trans('StorageLocal'), self::S3 => $langs->trans('StorageS3'));
	}

	/**
	 * The S3 client, null when S3 is not set up
	 *
	 * @return	DesignTraceS3Client|object|null
	 */
	public static function getClient()
	{
		if (self::$client !== null) {
			return self::$client;
		}
		return DesignTraceS3Client::fromSetup();
	}

	/**
	 * Whether files can be stored in S3
	 *
	 * @return	bool
	 */
	public static function isS3Available()
	{
		return self::getClient() !== null;
	}

	/**
	 * Location new uploads go to when the user does not choose (setup DESIGNTRACE_STORAGE_DEFAULT)
	 *
	 * @return	string	self::LOCAL or self::S3
	 */
	public static function getDefaultLocation()
	{
		return (getDolGlobalString('DESIGNTRACE_STORAGE_DEFAULT') === self::S3 && self::isS3Available()) ? self::S3 : self::LOCAL;
	}

	/**
	 * Key prefix from the setup, with a trailing slash when not empty
	 *
	 * @return	string
	 */
	public static function getPrefix()
	{
		$prefix = trim(str_replace('\\', '/', getDolGlobalString('DESIGNTRACE_S3_PREFIX')), '/ ');
		return ($prefix === '' ? '' : $prefix.'/');
	}

	/**
	 * Object key of a revision file's content
	 *
	 * @param	RevisionFile	$file		File (id and sha256 set)
	 * @param	int				$entity		Entity of its revision
	 * @return	string
	 */
	public static function buildKey($file, $entity)
	{
		return self::getPrefix().((int) $entity).'/revisionfile/'.((int) $file->id).'/'.strtolower((string) $file->sha256);
	}

	/**
	 * Upload a local file as the content of a revision file
	 *
	 * @param	string			$localpath	File on disk
	 * @param	RevisionFile	$file		Its record (id and sha256 set)
	 * @param	int				$entity		Entity of its revision
	 * @return	string						The object key, '' on error (see self::$error)
	 */
	public static function upload($localpath, $file, $entity)
	{
		self::$error = '';
		$client = self::getClient();
		if ($client === null) {
			return self::fail('S3 storage is not set up');
		}
		$key = self::buildKey($file, $entity);
		if (!$client->putFile($localpath, $key, (string) $file->sha256)) {
			return self::fail($client->error);
		}
		// Read back the size: a store that answered 200 to a truncated upload is caught here
		if ((int) $client->head($key) !== (int) filesize($localpath)) {
			$client->delete($key);
			return self::fail($client->error !== '' ? $client->error : 'S3 object size does not match the file');
		}
		return $key;
	}

	/**
	 * Delete the object of an S3 file (a missing object counts as deleted)
	 *
	 * @param	string	$key	Object key
	 * @return	bool
	 */
	public static function deleteObject($key)
	{
		self::$error = '';
		if ((string) $key === '') {
			return true;
		}
		$client = self::getClient();
		if ($client === null) {
			self::fail('S3 storage is not set up');
			return false;
		}
		if (!$client->delete($key)) {
			self::fail($client->error);
			return false;
		}
		return true;
	}

	/**
	 * Check an S3 file is in the bucket with its size
	 *
	 * @param	RevisionFile	$file	File kept in S3
	 * @return	string					'ok', 'missing', 'changed' (other size) or 'error'
	 */
	public static function checkObject($file)
	{
		$client = self::getClient();
		if ($client === null) {
			self::fail('S3 storage is not set up');
			return 'error';
		}
		$size = (int) $client->head((string) $file->storage_key);
		if ($size === -1) {
			return 'missing';
		}
		if ($size < 0) {
			self::fail($client->error);
			return 'error';
		}
		return ($size === (int) $file->filesize ? 'ok' : 'changed');
	}

	/**
	 * Presigned S3 link to download a file straight from the bucket (Dolibarr is not in the data path). Lifetime
	 * DESIGNTRACE_LINK_TTL (default 300 s, at most 7 days); the name and type the browser gets are signed into it.
	 *
	 * @param	RevisionFile	$file		File kept in S3
	 * @param	string			$filename	Name given to the browser
	 * @param	bool			$inline		Shown in place (3D viewer) rather than saved
	 * @param	int				$ttl		Lifetime in seconds, 0 = the setting
	 * @return	string						URL, '' if KO (see self::$error)
	 */
	public static function getDownloadUrl($file, $filename, $inline = false, $ttl = 0)
	{
		self::$error = '';
		if ((string) $file->storage !== self::S3 || (string) $file->storage_key === '') {
			return self::fail('Not an S3 file');
		}
		$client = self::getClient();
		if ($client === null) {
			return self::fail('S3 storage is not set up');
		}
		if ($ttl <= 0) {
			$ttl = (getDolGlobalInt('DESIGNTRACE_LINK_TTL') > 0 ? getDolGlobalInt('DESIGNTRACE_LINK_TTL') : 300);
		}
		$filename = str_replace(array('"', "\r", "\n"), '', basename((string) $filename));
		$type = dol_mimetype($filename);
		if (!dolIsAllowedForPreview($filename)) {
			$type = 'application/octet-stream';
		}
		$ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename);
		return $client->presignGet((string) $file->storage_key, $ttl, array(
			'response-content-type' => $type,
			'response-content-disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($filename),
			'response-cache-control' => 'private, no-store',
		));
	}

	/**
	 * Local path to read a revision file's content from: its place in the revision's directory, or for an S3
	 * file a cached copy, downloaded when needed and checked against the recorded SHA-256
	 *
	 * @param	RevisionFile		$file		File
	 * @param	ComponentRevision	$revision	Its revision
	 * @return	string							Path, '' if not available (see self::$error)
	 */
	public static function getReadablePath($file, $revision)
	{
		self::$error = '';
		if ((string) $file->storage !== self::S3) {
			return $revision->getFilesDir().'/'.$file->filename;
		}
		$dir = self::getCacheDir();
		if ($dir === '' || dol_mkdir($dir) < 0) {
			return self::fail('Cannot create the S3 cache directory');
		}
		$path = $dir.'/'.((int) $file->id).'-'.strtolower((string) $file->sha256);
		if (is_file($path) && (int) filesize($path) === (int) $file->filesize) {
			@touch($path);
			return $path;
		}
		self::pruneCache();
		$client = self::getClient();
		if ($client === null) {
			return self::fail('S3 storage is not set up');
		}
		if (!$client->getToFile((string) $file->storage_key, $path)) {
			return self::fail($client->error);
		}
		if (hash_file('sha256', $path) !== strtolower((string) $file->sha256)) {
			@unlink($path);
			return self::fail('The file read from S3 does not match its recorded SHA-256');
		}
		return $path;
	}

	/**
	 * Local cache of S3 files of the current entity
	 *
	 * @return	string
	 */
	public static function getCacheDir()
	{
		global $conf;
		if (empty($conf->designtrace->dir_temp)) {
			return '';
		}
		return $conf->designtrace->dir_temp.'/s3cache';
	}

	/**
	 * Remove cached copies not read for DESIGNTRACE_S3_CACHE_HOURS (default 24; 0 keeps nothing past this request)
	 *
	 * @return	int		Number of files removed
	 */
	public static function pruneCache()
	{
		$dir = self::getCacheDir();
		if ($dir === '' || !is_dir($dir)) {
			return 0;
		}
		$hours = getDolGlobalString('DESIGNTRACE_S3_CACHE_HOURS') === '' ? self::DEFAULT_CACHE_HOURS : getDolGlobalInt('DESIGNTRACE_S3_CACHE_HOURS');
		$limit = time() - max(0, $hours) * 3600 - 60;
		$removed = 0;
		foreach ((array) @scandir($dir) as $name) {
			$path = $dir.'/'.$name;
			if ($name !== '.' && $name !== '..' && is_file($path) && (int) @filemtime($path) < $limit && @unlink($path)) {
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Remove the cached copy of a file (after it is deleted or moved back to local)
	 *
	 * @param	RevisionFile	$file	File
	 * @return	void
	 */
	public static function forgetCache($file)
	{
		$dir = self::getCacheDir();
		if ($dir !== '') {
			@unlink($dir.'/'.((int) $file->id).'-'.strtolower((string) $file->sha256));
		}
	}

	/**
	 * Set the error and return ''
	 *
	 * @param	string	$message	Error
	 * @return	string				Always ''
	 */
	private static function fail($message)
	{
		self::$error = ($message !== '' ? $message : 'S3 error');
		dol_syslog('DesignTraceStorage '.self::$error, LOG_WARNING);
		return '';
	}
}
