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
 *	\file       designtrace/class/s3client.class.php
 *	\ingroup    designtrace
 *	\brief      Minimal S3 client (AWS S3 and compatible stores: MinIO, Cloudflare R2, Backblaze B2, Wasabi...)
 */

require_once DOL_DOCUMENT_ROOT.'/core/lib/geturl.lib.php';


/**
 * Only what DesignTrace needs: put a file, get it into a file, head, delete. Requests are signed with
 * AWS Signature Version 4 and sent with Dolibarr's getURLContent(), streaming the body from and to disk so
 * large CAD files never sit in memory. The payload hash of a PUT is the file's SHA-256, so the store checks
 * the upload against the hash DesignTrace recorded.
 */
class DesignTraceS3Client
{
	/** @var string Endpoint, e.g. https://s3.ap-southeast-2.amazonaws.com or https://minio.lan:9000 */
	public $endpoint;
	/** @var string Region (us-east-1 for most compatible stores, auto for R2) */
	public $region;
	/** @var string Bucket */
	public $bucket;
	/** @var string Access key id */
	public $accessKey;
	/** @var string Secret access key */
	public $secretKey;
	/** @var bool Path-style URLs (endpoint/bucket/key) instead of virtual-hosted (bucket.endpoint/key) */
	public $pathStyle;
	/** @var bool The endpoint is on the local network (private IP): allowed only when set */
	public $allowLocal;
	/** @var string Last error */
	public $error = '';

	const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
	const TIMEOUT_CONNECT = 15;
	const TIMEOUT_TRANSFER = 3600;	// Large files over a slow link

	/**
	 * Constructor
	 *
	 * @param	string	$endpoint	Endpoint URL (scheme and host, optional port)
	 * @param	string	$region		Region
	 * @param	string	$bucket		Bucket
	 * @param	string	$accessKey	Access key id
	 * @param	string	$secretKey	Secret access key
	 * @param	bool	$pathStyle	Path-style URLs
	 * @param	bool	$allowLocal	Allow an endpoint on a private network
	 */
	public function __construct($endpoint, $region, $bucket, $accessKey, $secretKey, $pathStyle = true, $allowLocal = false)
	{
		$this->endpoint = rtrim(trim((string) $endpoint), '/');
		$this->region = (trim((string) $region) !== '' ? trim((string) $region) : 'us-east-1');
		$this->bucket = trim((string) $bucket);
		$this->accessKey = trim((string) $accessKey);
		$this->secretKey = (string) $secretKey;
		$this->pathStyle = (bool) $pathStyle;
		$this->allowLocal = (bool) $allowLocal;
	}

	/**
	 * Client from the module setup, null when S3 is not set up
	 *
	 * @return	?DesignTraceS3Client
	 */
	public static function fromSetup()
	{
		$client = new self(
			getDolGlobalString('DESIGNTRACE_S3_ENDPOINT'),
			getDolGlobalString('DESIGNTRACE_S3_REGION'),
			getDolGlobalString('DESIGNTRACE_S3_BUCKET'),
			getDolGlobalString('DESIGNTRACE_S3_ACCESS_KEY'),
			getDolGlobalString('DESIGNTRACE_S3_SECRET_KEY'),
			!getDolGlobalInt('DESIGNTRACE_S3_VIRTUAL_HOST'),
			getDolGlobalInt('DESIGNTRACE_S3_LOCAL_NETWORK') > 0
		);
		return $client->isConfigured() ? $client : null;
	}

	/**
	 * Whether every setting needed to reach the bucket is there
	 *
	 * @return	bool
	 */
	public function isConfigured()
	{
		return preg_match('#^https?://[^/\s]+$#i', $this->endpoint) && $this->bucket !== '' && $this->accessKey !== '' && $this->secretKey !== '';
	}

	/**
	 * Upload a local file, streamed from disk
	 *
	 * @param	string	$localpath	File to send
	 * @param	string	$key		Object key
	 * @param	string	$sha256		Hex SHA-256 of the file (signed, so the store rejects a corrupted upload)
	 * @return	bool
	 */
	public function putFile($localpath, $key, $sha256)
	{
		$fh = @fopen($localpath, 'rb');
		if (!$fh) {
			$this->error = 'Cannot read '.$localpath;
			return false;
		}
		$size = (int) filesize($localpath);
		$res = $this->request('PUT', $key, array(), strtolower($sha256), array(
			CURLOPT_CUSTOMREQUEST => 'PUT',
			CURLOPT_UPLOAD => true,
			CURLOPT_INFILE => $fh,
			CURLOPT_INFILESIZE => $size,
		), array('Content-Type' => 'application/octet-stream'));
		fclose($fh);
		return $this->isOk($res, array(200));
	}

	/**
	 * Download an object into a local file, streamed to disk. The file is only written when the
	 * download succeeds (a temporary file is renamed over it).
	 *
	 * @param	string	$key		Object key
	 * @param	string	$destpath	File to write
	 * @return	bool
	 */
	public function getToFile($key, $destpath)
	{
		$tmp = $destpath.'.part'.getmypid();
		$fh = @fopen($tmp, 'wb');
		if (!$fh) {
			$this->error = 'Cannot write '.$tmp;
			return false;
		}
		$res = $this->request('GET', $key, array(), self::EMPTY_SHA256, array(CURLOPT_FILE => $fh));
		fclose($fh);
		if (!$this->isOk($res, array(200))) {
			@unlink($tmp);
			return false;
		}
		if (!@rename($tmp, $destpath)) {
			@unlink($tmp);
			$this->error = 'Cannot write '.$destpath;
			return false;
		}
		return true;
	}

	/**
	 * Size of an object
	 *
	 * @param	string	$key	Object key
	 * @return	int				Size in bytes, -1 if missing (404), -2 on any other error
	 */
	public function head($key)
	{
		$res = $this->request('HEAD', $key, array(), self::EMPTY_SHA256);
		if ((int) ($res['http_code'] ?? 0) === 404) {
			return -1;
		}
		if (!$this->isOk($res, array(200))) {
			return -2;
		}
		if (preg_match('/^content-length:\s*(\d+)/mi', (string) ($res['header'] ?? ''), $m)) {
			return (int) $m[1];
		}
		return isset($res['download_content_length']) ? (int) $res['download_content_length'] : 0;
	}

	/**
	 * Delete an object (a missing object counts as deleted)
	 *
	 * @param	string	$key	Object key
	 * @return	bool
	 */
	public function delete($key)
	{
		$res = $this->request('DELETE', $key, array(), self::EMPTY_SHA256);
		return $this->isOk($res, array(200, 204, 404));
	}

	/**
	 * Check the settings: write, read back the size and delete a small test object
	 *
	 * @param	string	$prefix		Key prefix the module writes under
	 * @return	bool
	 */
	public function testConnection($prefix = '')
	{
		$key = $prefix.'.designtrace-test-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S', 'gmt');
		$tmp = tempnam(sys_get_temp_dir(), 'dts3');
		$content = 'DesignTrace storage test';
		file_put_contents($tmp, $content);
		$ok = $this->putFile($tmp, $key, hash('sha256', $content));
		@unlink($tmp);
		if (!$ok) {
			return false;
		}
		if ($this->head($key) !== strlen($content)) {
			if ($this->error === '') {
				$this->error = 'The test object was written but could not be read back';
			}
			return false;
		}
		return $this->delete($key);
	}

	/**
	 * URL parts of an object
	 *
	 * @param	string	$key	Object key
	 * @return	array{url:string,host:string,uri:string}
	 */
	public function objectUrl($key)
	{
		$parts = parse_url($this->endpoint);
		$scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
		$host = strtolower((string) ($parts['host'] ?? ''));
		$port = (isset($parts['port']) ? (int) $parts['port'] : 0);
		$hostheader = $host.($port && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? ':'.$port : '');
		$path = self::encodePath(ltrim($key, '/'));
		if ($this->pathStyle) {
			$uri = '/'.rawurlencode($this->bucket).'/'.$path;
		} else {
			$hostheader = $this->bucket.'.'.$hostheader;
			$uri = '/'.$path;
		}
		return array('url' => $scheme.'://'.$hostheader.$uri, 'host' => $hostheader, 'uri' => $uri);
	}

	/** Longest lifetime S3 accepts for a presigned URL (7 days) */
	const PRESIGN_MAX_SECONDS = 604800;

	/**
	 * Presigned GET URL of an object (SigV4 query-string authentication): anyone holding it can download the object
	 * until it expires, straight from the store. Response headers (content type, disposition) are set through the
	 * response-* parameters, which are signed too.
	 *
	 * @param	string					$key		Object key
	 * @param	int						$expires	Lifetime in seconds (1 to 7 days' worth)
	 * @param	array<string,string>	$response	response-content-type, response-content-disposition...
	 * @param	?int					$now		Signing time (timestamp), null = now (tests)
	 * @return	string
	 */
	public function presignGet($key, $expires, $response = array(), $now = null)
	{
		$target = $this->objectUrl($key);
		$amzdate = gmdate('Ymd\THis\Z', $now === null ? time() : (int) $now);
		$expires = max(1, min(self::PRESIGN_MAX_SECONDS, (int) $expires));
		$scope = substr($amzdate, 0, 8).'/'.$this->region.'/s3/aws4_request';
		$query = array_merge($response, array(
			'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential' => $this->accessKey.'/'.$scope,
			'X-Amz-Date' => $amzdate,
			'X-Amz-Expires' => (string) $expires,
			'X-Amz-SignedHeaders' => 'host',
		));
		$auth = self::signV4('GET', $target['uri'], $query, array('host' => $target['host']), 'UNSIGNED-PAYLOAD', $this->region, 's3', $this->accessKey, $this->secretKey, $amzdate);
		$signature = (preg_match('/Signature=([0-9a-f]{64})$/', $auth, $m) ? $m[1] : '');
		return $target['url'].'?'.self::canonicalQuery($query).'&X-Amz-Signature='.$signature;
	}

	/**
	 * Send a signed request
	 *
	 * @param	string					$method			HTTP method
	 * @param	string					$key			Object key
	 * @param	array<string,string>	$query			Query parameters
	 * @param	string					$payloadhash	Hex SHA-256 of the body
	 * @param	array<int,mixed>		$curloptions	Extra curl options (streams)
	 * @param	array<string,string>	$extraheaders	Extra signed headers
	 * @return	array<string,mixed>						getURLContent() result
	 */
	private function request($method, $key, $query, $payloadhash, $curloptions = array(), $extraheaders = array())
	{
		$this->error = '';
		$target = $this->objectUrl($key);
		$amzdate = gmdate('Ymd\THis\Z');
		$headers = array_merge($extraheaders, array(
			'host' => $target['host'],
			'x-amz-content-sha256' => $payloadhash,
			'x-amz-date' => $amzdate,
		));
		$auth = self::signV4($method, $target['uri'], $query, $headers, $payloadhash, $this->region, 's3', $this->accessKey, $this->secretKey, $amzdate);
		$send = array();
		foreach ($headers as $name => $value) {
			if (strtolower($name) !== 'host') {	// curl sends Host itself, from the URL
				$send[] = $name.': '.$value;
			}
		}
		$send[] = 'Authorization: '.$auth;
		$url = $target['url'].($query ? '?'.self::canonicalQuery($query) : '');
		// GET with no curl options reads the body into the result (small answers, errors)
		$verb = ($method === 'HEAD' || $method === 'DELETE' ? $method : 'GET');
		$result = getURLContent($url, $verb, '', 0, $send, array('http', 'https'), ($this->allowLocal ? 2 : 0), -1, self::TIMEOUT_CONNECT, self::TIMEOUT_TRANSFER, $curloptions, '');
		return is_array($result) ? $result : array('http_code' => 0, 'content' => '', 'curl_error_msg' => 'No answer');
	}

	/**
	 * Tell whether a result has one of the expected status codes, else set $this->error
	 *
	 * @param	array<string,mixed>	$res		getURLContent() result
	 * @param	int[]				$codes		Accepted HTTP codes
	 * @return	bool
	 */
	private function isOk($res, $codes)
	{
		$code = (int) ($res['http_code'] ?? 0);
		if (in_array($code, $codes, true)) {
			return true;
		}
		$message = '';
		if (preg_match('#<Code>([^<]+)</Code>#', (string) ($res['content'] ?? ''), $m)) {
			$message = $m[1];
			if (preg_match('#<Message>([^<]+)</Message>#', (string) $res['content'], $mm)) {
				$message .= ': '.$mm[1];
			}
		}
		if ($message === '') {
			$message = trim((string) ($res['curl_error_msg'] ?? ''));
		}
		$this->error = 'S3 '.($code ? 'HTTP '.$code : 'error').($message !== '' ? ' - '.dol_trunc($message, 200) : '');
		dol_syslog(__METHOD__.' '.$this->error, LOG_WARNING);
		return false;
	}

	/**
	 * AWS Signature Version 4: the Authorization header of a request
	 *
	 * @param	string					$method			HTTP method
	 * @param	string					$canonicaluri	Path, already URI-encoded
	 * @param	array<string,string>	$query			Query parameters (not encoded)
	 * @param	array<string,string>	$headers		Headers to sign, host included
	 * @param	string					$payloadhash	Hex SHA-256 of the body (or UNSIGNED-PAYLOAD)
	 * @param	string					$region			Region
	 * @param	string					$service		Service (s3)
	 * @param	string					$accesskey		Access key id
	 * @param	string					$secretkey		Secret access key
	 * @param	string					$amzdate		Request time, YYYYMMDD'T'HHMMSS'Z'
	 * @return	string								Authorization header value
	 */
	public static function signV4($method, $canonicaluri, $query, $headers, $payloadhash, $region, $service, $accesskey, $secretkey, $amzdate)
	{
		$canon = array();
		foreach ($headers as $name => $value) {
			$canon[strtolower(trim($name))] = preg_replace('/\s+/', ' ', trim((string) $value));
		}
		ksort($canon, SORT_STRING);
		$canonicalheaders = '';
		foreach ($canon as $name => $value) {
			$canonicalheaders .= $name.':'.$value."\n";
		}
		$signedheaders = implode(';', array_keys($canon));
		$request = strtoupper($method)."\n".$canonicaluri."\n".self::canonicalQuery($query)."\n".$canonicalheaders."\n".$signedheaders."\n".$payloadhash;

		$date = substr($amzdate, 0, 8);
		$scope = $date.'/'.$region.'/'.$service.'/aws4_request';
		$tosign = "AWS4-HMAC-SHA256\n".$amzdate."\n".$scope."\n".hash('sha256', $request);
		$k = hash_hmac('sha256', $date, 'AWS4'.$secretkey, true);
		$k = hash_hmac('sha256', $region, $k, true);
		$k = hash_hmac('sha256', $service, $k, true);
		$k = hash_hmac('sha256', 'aws4_request', $k, true);
		$signature = hash_hmac('sha256', $tosign, $k);

		return 'AWS4-HMAC-SHA256 Credential='.$accesskey.'/'.$scope.', SignedHeaders='.$signedheaders.', Signature='.$signature;
	}

	/**
	 * Canonical query string: names and values RFC 3986-encoded, sorted by name
	 *
	 * @param	array<string,string>	$query	Parameters
	 * @return	string
	 */
	public static function canonicalQuery($query)
	{
		$pairs = array();
		foreach ($query as $name => $value) {
			$pairs[rawurlencode((string) $name)] = rawurlencode((string) $value);
		}
		ksort($pairs, SORT_STRING);
		$out = array();
		foreach ($pairs as $name => $value) {
			$out[] = $name.'='.$value;
		}
		return implode('&', $out);
	}

	/**
	 * URI-encode each segment of a key, keeping the slashes
	 *
	 * @param	string	$key	Object key
	 * @return	string
	 */
	public static function encodePath($key)
	{
		return implode('/', array_map('rawurlencode', explode('/', $key)));
	}
}
