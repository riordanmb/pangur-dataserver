<?
/*
    ***** BEGIN LICENSE BLOCK *****
    
    This file is part of the Zotero Data Server.
    
    Copyright © 2026 Pangur
    
    This program is free software: you can redistribute it and/or modify
    it under the terms of the GNU Affero General Public License as published by
    the Free Software Foundation, either version 3 of the License, or
    (at your option) any later version.
    
    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU Affero General Public License for more details.
    
    You should have received a copy of the GNU Affero General Public License
    along with this program.  If not, see <http://www.gnu.org/licenses/>.
    
    ***** END LICENSE BLOCK *****
*/

/**
 * Named object-store backends, chosen PER LIBRARY.
 *
 * `Z_CONFIG::$STORAGE_BACKENDS` is a JSON map of name => config (the same
 * text the Pangur API and the provisioner read). The `minio` entry is
 * implicit: when the map does not define it, it is synthesised from the
 * classic `$S3_*` / `$AWS_*` settings, so a config that sets nothing new
 * behaves exactly as before. `libraries.storageBackend` names the backend a
 * library WRITES to ('' = minio); `storageFiles.backend` names where each
 * file actually lives, so a library moved to another backend keeps reading
 * what it stored earlier, and dedup (hash+filename+zip) is per backend.
 *
 * A backend kind is one class with the methods below and one entry in
 * `$kinds`. `s3` covers every S3-compatible store; `r2` is `s3` with the
 * Cloudflare specifics (region `auto`, presigned PUT because R2 has no POST
 * Object, no storage classes).
 */
class Zotero_StorageBackends {
	const LEGACY = 'minio';
	// Short: the provisioner writes `libraries.storageBackend` straight into
	// MySQL, behind memcached's back.
	const CACHE_TTL = 300;
	
	private static $kinds = [
		'minio' => 'Zotero_StorageBackend_S3',
		's3' => 'Zotero_StorageBackend_S3',
		'r2' => 'Zotero_StorageBackend_S3'
	];
	private static $registry = null;
	private static $libraryBackends = [];
	
	
	/**
	 * @return array name => config array
	 */
	public static function configs() {
		$configs = [];
		if (!empty(Z_CONFIG::$STORAGE_BACKENDS)) {
			$raw = Z_CONFIG::$STORAGE_BACKENDS;
			$configs = is_array($raw) ? $raw : json_decode($raw, true);
			if (!is_array($configs)) {
				throw new Exception("STORAGE_BACKENDS is not a JSON object");
			}
		}
		if (!isset($configs[self::LEGACY]) && !empty(Z_CONFIG::$S3_ENDPOINT)) {
			$endpoint = Z_CONFIG::$S3_ENDPOINT;
			if (strpos($endpoint, '://') === false) {
				$endpoint = 'http://' . $endpoint;
			}
			$configs[self::LEGACY] = [
				'kind' => 'minio',
				'endpoint' => $endpoint,
				'region' => !empty(Z_CONFIG::$AWS_REGION) ? Z_CONFIG::$AWS_REGION : 'us-east-1',
				'access_key' => Z_CONFIG::$AWS_ACCESS_KEY,
				'secret_key' => Z_CONFIG::$AWS_SECRET_KEY,
				'path_style' => true,
				'upload' => 'post',
				'buckets' => [
					'files' => Z_CONFIG::$S3_BUCKET,
					'fulltext' => Z_CONFIG::$S3_BUCKET_FULLTEXT
				]
			];
		}
		return $configs;
	}
	
	
	public static function names() {
		return array_keys(self::configs());
	}
	
	
	public static function has($name) {
		return isset(self::configs()[self::normalize($name)]);
	}
	
	
	public static function normalize($name) {
		return ($name === null || $name === '') ? self::LEGACY : $name;
	}
	
	
	public static function defaultName() {
		return !empty(Z_CONFIG::$STORAGE_DEFAULT_BACKEND)
			? Z_CONFIG::$STORAGE_DEFAULT_BACKEND : self::LEGACY;
	}
	
	
	/**
	 * @return Zotero_StorageBackend_S3
	 */
	public static function get($name) {
		$name = self::normalize($name);
		if (self::$registry === null) {
			self::$registry = [];
		}
		if (isset(self::$registry[$name])) {
			return self::$registry[$name];
		}
		$configs = self::configs();
		if (!isset($configs[$name])) {
			throw new Exception("Unknown storage backend '$name'");
		}
		$config = $configs[$name];
		$kind = isset($config['kind']) ? $config['kind'] : 's3';
		if (!isset(self::$kinds[$kind])) {
			throw new Exception("Unknown storage backend kind '$kind' for '$name'");
		}
		$class = self::$kinds[$kind];
		self::$registry[$name] = new $class($name, $config);
		return self::$registry[$name];
	}
	
	
	/**
	 * Every configured backend that has a bucket for $role
	 *
	 * @return Zotero_StorageBackend_S3[]
	 */
	public static function withBucket($role) {
		$backends = [];
		foreach (self::configs() as $name => $config) {
			if (!empty($config['buckets'][$role])) {
				$backends[] = self::get($name);
			}
		}
		return $backends;
	}
	
	
	/**
	 * The backend a library writes new files to
	 */
	public static function forLibrary($libraryID) {
		return self::get(self::nameForLibrary($libraryID));
	}
	
	
	public static function nameForLibrary($libraryID) {
		if (is_null($libraryID)) {
			throw new Exception('$libraryID not provided');
		}
		if (isset(self::$libraryBackends[$libraryID])) {
			return self::$libraryBackends[$libraryID];
		}
		$cacheKey = 'libraryStorageBackend_' . $libraryID;
		$name = Z_Core::$MC->get($cacheKey);
		if ($name === false || $name === null) {
			$sql = "SELECT storageBackend FROM libraries WHERE libraryID=?";
			$name = Zotero_DB::valueQuery($sql, $libraryID);
			if ($name === false) {
				throw new Exception("Library $libraryID not found");
			}
			$name = self::normalize($name);
			Z_Core::$MC->set($cacheKey, $name, self::CACHE_TTL);
		}
		self::$libraryBackends[$libraryID] = $name;
		return $name;
	}
	
	
	public static function clearLibrary($libraryID) {
		unset(self::$libraryBackends[$libraryID]);
		Z_Core::$MC->delete('libraryStorageBackend_' . $libraryID);
	}
	
	
	/**
	 * The backend a stored file lives on, from a storageFiles row (or the
	 * merged array getLocalFileItemInfo() returns) or a Zotero_StorageFileInfo
	 */
	public static function forFileInfo($info) {
		if (is_array($info)) {
			return self::get(isset($info['backend']) ? $info['backend'] : '');
		}
		return self::get(isset($info->backend) ? $info->backend : '');
	}
}


/**
 * One S3-compatible backend (MinIO, AWS, Cloudflare R2, ...)
 */
class Zotero_StorageBackend_S3 {
	public $name;
	public $kind;
	public $upload;
	private $config;
	private $buckets;
	private $client = null;
	
	
	public function __construct($name, array $config) {
		$this->name = $name;
		$this->kind = isset($config['kind']) ? $config['kind'] : 's3';
		$this->config = $config;
		$this->buckets = isset($config['buckets']) ? $config['buckets'] : [];
		if ($this->kind == 'r2') {
			$this->upload = 'put';
		}
		else {
			$this->upload = isset($config['upload']) ? $config['upload'] : 'post';
		}
		if (!isset($this->buckets['files'])) {
			throw new Exception("Storage backend '$name' has no 'files' bucket");
		}
	}
	
	
	public function bucket($role) {
		if (!isset($this->buckets[$role])) {
			throw new Exception("Storage backend '{$this->name}' has no '$role' bucket");
		}
		return $this->buckets[$role];
	}
	
	
	/**
	 * Whether legacy "hash/filename" keys should be probed for. Only the
	 * original store can hold zotero.org-era objects; a fresh bucket never does.
	 */
	private function hasLegacyKeys() {
		return $this->name == Zotero_StorageBackends::LEGACY;
	}
	
	
	private function supportsStorageClass() {
		return $this->kind != 'r2';
	}
	
	
	/**
	 * @return Aws\S3\S3Client
	 */
	public function client() {
		if ($this->client) {
			return $this->client;
		}
		$c = $this->config;
		$isR2 = $this->kind == 'r2';
		$region = !empty($c['region']) ? $c['region'] : ($isR2 ? 'auto' : 'us-east-1');
		$args = [
			'region' => $region,
			'version' => 'latest',
			'signature' => 'v4',
			'endpoint' => $c['endpoint'],
			'use_path_style_endpoint' => !isset($c['path_style']) || (bool) $c['path_style'],
			'http' => [
				// The 3s in header.inc.php suits a LAN MinIO; a remote store
				// copying or putting a large object needs longer.
				'timeout' => $this->name == Zotero_StorageBackends::LEGACY ? 3 : 60
			],
			'retries' => 2
		];
		if (!empty($c['access_key'])) {
			$args['credentials'] = [
				'key' => $c['access_key'],
				'secret' => $c['secret_key']
			];
		}
		$this->client = new Aws\S3\S3Client($args);
		return $this->client;
	}
	
	
	private static function isMissing(\Aws\S3\Exception\S3Exception $e) {
		return $e->getAwsErrorCode() == 'NoSuchKey' || $e->getAwsErrorCode() == 'NotFound';
	}
	
	
	/**
	 * Resolve the key an object is actually stored under, following the
	 * legacy hash/filename layout where that can exist
	 *
	 * @return string|false
	 */
	private function findKey($role, $key) {
		$client = $this->client();
		$bucket = $this->bucket($role);
		try {
			$client->headObject(['Bucket' => $bucket, 'Key' => $key]);
			return $key;
		}
		catch (\Aws\S3\Exception\S3Exception $e) {
			if (!self::isMissing($e)) {
				throw $e;
			}
		}
		if (!$this->hasLegacyKeys()) {
			return false;
		}
		$result = $client->listObjects([
			'Bucket' => $bucket,
			'MaxKeys' => 1,
			'Prefix' => $key
		]);
		$contents = $result->get('Contents');
		if (!$contents || count($contents) < 1) {
			return false;
		}
		return $contents[0]['Key'];
	}
	
	
	/**
	 * @return array|false ['key' => actual key, 'size' => bytes]
	 */
	public function head($role, $key) {
		$actual = $this->findKey($role, $key);
		if ($actual === false) {
			return false;
		}
		$result = $this->client()->headObject([
			'Bucket' => $this->bucket($role),
			'Key' => $actual
		]);
		return ['key' => $actual, 'size' => $result['ContentLength']];
	}
	
	
	/**
	 * @return Aws\Result|false
	 */
	public function get($role, $key, $saveAs = null) {
		$actual = $this->findKey($role, $key);
		if ($actual === false) {
			return false;
		}
		$args = ['Bucket' => $this->bucket($role), 'Key' => $actual];
		if ($saveAs !== null) {
			$args['SaveAs'] = $saveAs;
		}
		try {
			return $this->client()->getObject($args);
		}
		catch (\Aws\S3\Exception\S3Exception $e) {
			if (self::isMissing($e)) {
				return false;
			}
			throw $e;
		}
	}
	
	
	/**
	 * @param array $args Body or SourceFile, ContentType, StorageClass, ...
	 */
	public function put($role, $key, array $args) {
		$args['Bucket'] = $this->bucket($role);
		$args['Key'] = $key;
		if (!$this->supportsStorageClass()) {
			unset($args['StorageClass'], $args['ACL']);
		}
		return $this->client()->putObject($args);
	}
	
	
	public function copy($role, $fromKey, $toKey) {
		$bucket = $this->bucket($role);
		$args = [
			'Bucket' => $bucket,
			'CopySource' => $bucket . '/' . urlencode($fromKey),
			'Key' => $toKey
		];
		if ($this->supportsStorageClass()) {
			$args['ACL'] = 'private';
		}
		return $this->client()->copyObject($args);
	}
	
	
	public function delete($role, $key) {
		return $this->client()->deleteObject([
			'Bucket' => $this->bucket($role),
			'Key' => $key
		]);
	}
	
	
	public function deleteByPrefix($role, $prefix) {
		$client = $this->client();
		$bucket = $this->bucket($role);
		if ($this->kind != 'r2') {
			$client->deleteMatchingObjects($bucket, $prefix);
			return;
		}
		// R2 wants Content-MD5 on batch deletes; per-key is simplest
		$iterator = $client->getIterator('ListObjects', [
			'Bucket' => $bucket,
			'Prefix' => $prefix
		]);
		foreach ($iterator as $object) {
			$client->deleteObject(['Bucket' => $bucket, 'Key' => $object['Key']]);
		}
	}
	
	
	public function presignedGet($role, $key, $ttl, $responseContentType = null) {
		$args = ['Bucket' => $this->bucket($role), 'Key' => $key];
		if ($responseContentType) {
			$args['ResponseContentType'] = $responseContentType;
		}
		$cmd = $this->client()->getCommand('GetObject', $args);
		return (string) $this->client()->createPresignedRequest($cmd, "+$ttl seconds")->getUri();
	}
	
	
	/**
	 * Where a POST-policy upload is sent: the bucket root
	 */
	public function uploadBaseURL() {
		return rtrim($this->config['endpoint'], '/') . '/' . $this->bucket('files') . '/';
	}
	
	
	private static function contentMD5($hash) {
		$contentMD5 = '';
		for ($i = 0; $i < strlen($hash); $i += 2) {
			$contentMD5 .= chr(hexdec(substr($hash, $i, 2)));
		}
		return base64_encode($contentMD5);
	}
	
	
	/**
	 * Step 2 of the upload protocol, in this backend's dialect.
	 *
	 * 'post': the classic S3 POST policy — ['url' => ..., 'params' => [...]],
	 * wrapped into the prefix/suffix body by Zotero_Storage::getUploadPOSTData().
	 * 'put': a presigned PUT — ['url' => ..., 'method' => 'PUT',
	 * 'headers' => [...]]; the client sends the raw bytes with exactly those
	 * headers. Content-MD5 is in the signature, so the store refuses bytes
	 * that are not the registered file; Content-Type and Content-Length are
	 * not, and the size is checked at registration instead.
	 */
	public function uploadAuthorization(Zotero_StorageFileInfo $info, $ttl, $contentType = null) {
		if ($this->upload == 'put') {
			return $this->presignedPut($info, $ttl, $contentType);
		}
		return [
			'url' => $this->uploadBaseURL(),
			'method' => 'POST',
			'params' => $this->postPolicy($info, $ttl)
		];
	}
	
	
	private function presignedPut(Zotero_StorageFileInfo $info, $ttl, $contentType) {
		$contentType = $contentType ? $contentType : 'application/octet-stream';
		$contentMD5 = self::contentMD5($info->hash);
		$cmd = $this->client()->getCommand('PutObject', [
			'Bucket' => $this->bucket('files'),
			'Key' => $info->hash,
			'ContentMD5' => $contentMD5,
			'ContentType' => $contentType,
			'ContentLength' => (int) $info->size
		]);
		$request = $this->client()->createPresignedRequest($cmd, "+$ttl seconds");
		return [
			'url' => (string) $request->getUri(),
			'method' => 'PUT',
			'headers' => [
				'Content-Type' => $contentType,
				'Content-MD5' => $contentMD5,
				'Content-Length' => (string) (int) $info->size
			]
		];
	}
	
	
	/**
	 * Hand-rolled SigV4 POST policy (SDK v3 cannot sign PostObject —
	 * https://github.com/aws/aws-sdk-php/issues/586)
	 */
	private function postPolicy(Zotero_StorageFileInfo $info, $ttl) {
		$s3Client = $this->client();
		$bucket = $this->bucket('files');
		$credentials = $s3Client->getCredentials()->wait();
		$accessKey = $credentials->getAccessKeyId();
		$secretKey = $credentials->getSecretKey();
		$securityToken = $credentials->getSecurityToken();
		$region = $s3Client->getRegion();
		$algorithm = "AWS4-HMAC-SHA256";
		$service = "s3";
		$date = gmdate('Ymd\THis\Z');
		$shortDate = gmdate('Ymd');
		$requestType = "aws4_request";
		$successStatus = '201';
		$contentMD5 = self::contentMD5($info->hash);
		
		$scope = [
			$accessKey,
			$shortDate,
			$region,
			$service,
			$requestType
		];
		$credentials = implode('/', $scope);
		
		$policy = [
			// H, not G: RustFS parses the expiry strictly, and an unpadded hour
			// ("T5:53:37Z") is InvalidPolicyDocument before 10:00 UTC
			'expiration' => gmdate('Y-m-d\TH:i:s\Z', strtotime('+' . $ttl . ' seconds')),
			'conditions' => [
				['bucket' => $bucket],
				['key' => $info->hash],
				['acl' => 'private'],
				['Content-MD5' => $contentMD5],
				// Integers, not strings: RustFS checks the policy literally
				['content-length-range', (int) $info->size, (int) $info->size],
				['success_action_status' => $successStatus],
				['x-amz-credential' => $credentials],
				['x-amz-algorithm' => $algorithm],
				['x-amz-date' => $date]
			]
		];
		
		if ($securityToken) {
			$policy['conditions'][] = ['x-amz-security-token' => $securityToken];
		}
		
		$base64Policy = base64_encode(json_encode($policy, JSON_UNESCAPED_SLASHES));
		
		// Signing Keys
		$dateKey = hash_hmac('sha256', $shortDate, 'AWS4' . $secretKey, true);
		$dateRegionKey = hash_hmac('sha256', $region, $dateKey, true);
		$dateRegionServiceKey = hash_hmac('sha256', $service, $dateRegionKey, true);
		$signingKey = hash_hmac('sha256', $requestType, $dateRegionServiceKey, true);
		
		// Signature
		$signature = hash_hmac('sha256', $base64Policy, $signingKey);
		
		$result = [
			"key" => $info->hash,
			"acl"  => 'private',
			'Content-MD5' => $contentMD5,
			"success_action_status"  => $successStatus,
			"policy"  => $base64Policy,
			"x-amz-algorithm"  => $algorithm,
			"x-amz-credential"  => $credentials,
			"x-amz-date"  => $date,
			"x-amz-signature" => $signature
		];
		
		if ($securityToken) {
			// Necessary for IAM/STS
			$result['x-amz-security-token'] = $securityToken;
		}
		return $result;
	}
}
