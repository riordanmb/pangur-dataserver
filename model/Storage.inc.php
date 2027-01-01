<?
/*
    ***** BEGIN LICENSE BLOCK *****
    
    This file is part of the Zotero Data Server.
    
    Copyright © 2010 Center for History and New Media
                     George Mason University, Fairfax, Virginia, USA
                     http://zotero.org
    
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

use GeoIp2\Database\Reader;

class Zotero_Storage {
	public static $defaultQuota = 300;
	// Pangur's API is the only caller and sends whole batches of photographs;
	// zotero.org's 10 per five minutes is anti-abuse for the open internet.
	public static $uploadQueueLimit = 1000;
	public static $uploadQueueTimeout = 300;
	private static $s3PresignedRequestTTL = 3600;
	
	public static function getDownloadDetails($item) {
		// TODO: get attachment link mode value from somewhere
		if (!$item->isAttachment() || !$item->isStoredFileAttachment()) {
			return false;
		}
		$sql = "SELECT storageFileID FROM storageFileItems WHERE itemID=?";
		$storageFileID = Zotero_DB::valueQuery($sql, $item->id, Zotero_Shards::getByLibraryID($item->libraryID));
		if (!$storageFileID) {
			return false;
		}
		
		$url = Zotero_API::getItemURI($item) . "/file/view";
		$info = self::getFileInfoByID($storageFileID);
		if ($info['zip']) {
			return array(
				'url' => $url
			);
		}
		else {
			return array(
				'url' => $url,
				'filename' => $info['filename'],
				'size' => $info['size']
			);
		}
	}
	
	public static function getDownloadURL(Zotero_Item $item, $ttl=60) {
		if (!$item->isAttachment()) {
			throw new Exception("Item $item->id is not an attachment");
		}
		
		$info = self::getLocalFileItemInfo($item);
		if (!$info) {
			return false;
		}
		
		$contentType = $item->attachmentMIMEType;
		$charset = $item->attachmentCharset;
		if ($charset) {
			// TEMP: Make sure charset is printable ASCII
			$charset = preg_replace('/[^A-Za-z0-9\-]/', '', $charset);
			$contentType .= "; charset=$charset";
		}
		
		// The file lives on whichever backend it was uploaded to (storageFiles.backend)
		$backend = Zotero_StorageBackends::forFileInfo($info);
		$remote = $backend->head('files', $info['hash']);
		if (!$remote) {
			return false;
		}
		return $backend->presignedGet('files', $remote['key'], $ttl, $info['zip'] ? 'application/zip' : $contentType);
	}
	
	
	public static function downloadFile(array $localFileItemInfo, $savePath, $filename=false) {
		if (!file_exists($savePath)) {
			throw new Exception("Path '$savePath' does not exist");
		}
		
		if (!is_dir($savePath)) {
			throw new Exception("'$savePath' is not a directory");
		}
		
		$backend = Zotero_StorageBackends::forFileInfo($localFileItemInfo);
		return $backend->get(
			'files',
			$localFileItemInfo['hash'],
			$savePath . "/" . ($filename ? $filename : $localFileItemInfo['filename'])
		);
	}
	
	
	public static function uploadFile(Zotero_StorageFileInfo $info, $file, $contentType) {
		if (!file_exists($file)) {
			throw new Exception("File '$file' does not exist");
		}
		
		Zotero_StorageBackends::get($info->backend)->put('files', $info->hash, [
			'SourceFile' => $file,
			'ACL' => 'private',
			'StorageClass' => 'INTELLIGENT_TIERING'
		]);
		
		return self::addFile($info);
	}
	
	
	public static function queueUpload($userID, Zotero_StorageFileInfo $info) {
		$uploadKey = md5(uniqid(rand(), true));
		
		// Rows are removed on registration only, so a failed upload's row
		// would otherwise stay forever
		Zotero_DB::query("DELETE FROM storageUploadQueue WHERE time < (NOW() - INTERVAL 1 DAY)");
		
		$sql = "SELECT COUNT(*) FROM storageUploadQueue WHERE userID=?
				AND time > (NOW() - INTERVAL " . self::$uploadQueueTimeout . " SECOND)";
		$num = Zotero_DB::valueQuery($sql, $userID);
		if ($num > self::$uploadQueueLimit) {
			Z_Core::logError("Too many queued uploads ($num) for user $userID");
			return false;
		}
		
		$sql = "INSERT INTO storageUploadQueue "
			. "(uploadKey, userID, hash, filename, zip, itemHash, itemFilename, "
			. "size, mtime, contentType, charset, backend) "
			. "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
		Zotero_DB::query(
			$sql,
			array(
				$uploadKey,
				$userID,
				$info->hash,
				$info->filename,
				$info->zip ? 1 : 0,
				!empty($info->itemHash) ? $info->itemHash : "",
				!empty($info->itemFilename) ? $info->itemFilename : "",
				$info->size,
				$info->mtime,
				$info->contentType,
				$info->charset,
				// Fixed at authorization: a library moved between step 1
				// and step 3 still registers the file where it was put
				Zotero_StorageBackends::normalize($info->backend)
			)
		);
		
		return $uploadKey;
	}
	
	
	public static function getUploadInfo($key) {
		$sql = "SELECT * FROM storageUploadQueue WHERE uploadKey=?";
		$row = Zotero_DB::rowQuery($sql, $key);
		if (!$row) {
			return false;
		}
		
		$info = new Zotero_StorageFileInfo;
		foreach ($row as $key => $val) {
			$info->$key = $val;
		}
		return $info;
	}
	
	
	public static function markUploadAsCompleted($key) {
		$sql = "DELETE FROM storageUploadQueue WHERE uploadKey=?";
		Zotero_DB::query($sql, $key);
	}
	
	
	public static function getUploadBaseURL($backend = '') {
		return Zotero_StorageBackends::get($backend)->uploadBaseURL();
	}
	
	
	public static function patchFile($item, $info, $algorithm, $patch) {
		switch ($algorithm) {
			case 'bsdiff':
			case 'xdelta':
			case 'vcdiff':
				break;
				
			case 'xdiff':
				if (!function_exists('xdiff_file_patch_binary')) {
					throw new Exception("=xdiff not available");
				}
				break;
				
			default:
				throw new Exception("Invalid algorithm '$algorithm'", Z_ERROR_INVALID_INPUT);
		}
		
		$originalInfo = Zotero_Storage::getLocalFileItemInfo($item);
		if ($originalInfo && Zotero_StorageBackends::normalize($originalInfo['backend'])
				!= Zotero_StorageBackends::normalize($info->backend)) {
			throw new Exception(
				"Original file is on another storage backend", Z_ERROR_INVALID_INPUT
			);
		}
		
		$basePath = "/tmp/zfsupload/";
		$path = $basePath . $info->hash . "_" . uniqid() . "/";
		mkdir($path, 0777, true);
		
		$cleanup = function () use ($basePath, $path) {
			unlink("original");
			unlink("patch");
			unlink("new");
			chdir($basePath);
			rmdir($path);
		};
		
		$e = null;
		try {
			// Download file from S3 to temp directory
			if (!Zotero_Storage::downloadFile($originalInfo, $path, "original")) {
				throw new Exception("Error downloading original file");
			}
			chdir($path);
			
			// Save body to temp file
			file_put_contents("patch", $patch);
			
			// Patch file
			switch ($algorithm) {
				case 'bsdiff':
					exec('bspatch original new patch 2>&1', $output, $ret);
					if ($ret) {
						throw new Exception("Error applying patch ($ret): " . implode("\n", $output));
					}
					if (!file_exists("new")) {
						throw new Exception("Error applying patch ($ret)");
					}
					break;
				
				case 'xdelta':
				case 'vcdiff':
					exec('xdelta3 -d -s original patch new 2>&1', $output, $ret);
					if ($ret) {
						if ($ret == 2) {
							throw new Exception("Invalid delta", Z_ERROR_INVALID_INPUT);
						}
						throw new Exception("Error applying patch ($ret): " . implode("\n", $output));
					}
					if (!file_exists("new")) {
						throw new Exception("Error applying patch ($ret)");
					}
					break;
				
				case 'xdiff':
					$ret = xdiff_file_patch_binary("original", "patch", "new");
					if (!$ret) {
						throw new Exception("Error applying patch");
					}
					break;
			}
			
			// Check MD5 hash
			if (md5_file("new") != $info->hash) {
				$cleanup();
				throw new HTTPException("Patched file does not match hash", 409);
			}
			
			// Check file size
			if (filesize("new") != $info->size) {
				$cleanup();
				throw new HTTPException("Patched file size does not match "
						. "(" . filesize("new") . " != {$info->size})", 409);
			}
			
			// If ZIP, make sure it's a ZIP
			if ($info->zip && file_get_contents("new", false, null, 0, 4) != "PK" . chr(03) . chr(04)) {
				$cleanup();
				throw new HTTPException("Patched file is not a ZIP file", 409);
			}
			
			// Upload to S3
			$t = $info->contentType . (($info->contentType && $info->charset) ? "; charset={$info->charset}" : "");
			$storageFileID = Zotero_Storage::uploadFile($info, "new", $t);
		}
		catch (Exception $e) {
			//$cleanup();
			throw ($e);
		}
		
		return $storageFileID;
	}
	
	public static function duplicateFile($storageFileID, $newName, $zip, $contentType=null) {
		if (strlen($newName) == 0) {
			throw new Exception("New name not provided");
		}
		
		$localInfo = self::getFileInfoByID($storageFileID);
		if (!$localInfo) {
			throw new Exception("File $storageFileID not found");
		}
		
		// Same backend as the existing row: getFileByHash() only ever finds
		// files on the library's own backend, so this never copies across
		$backend = Zotero_StorageBackends::forFileInfo($localInfo);
		$remote = $backend->head('files', $localInfo['hash']);
		if (!$remote) {
			return false;
		}
		// If file doesn't already exist named with just hash, copy it over
		if ($remote['key'] != $localInfo['hash']) {
			try {
				$backend->copy('files', $remote['key'], $localInfo['hash']);
			}
			catch (\Aws\S3\Exception\S3Exception $e) {
				if ($e->getAwsErrorCode() == 'NoSuchKey') {
					return false;
				}
				throw $e;
			}
		}
		
		$info = new Zotero_StorageFileInfo;
		foreach ($localInfo as $key => $val) {
			$info->$key = $val;
		}
		$info->filename = $newName;
		return self::addFile($info);
	}
	
	
	public static function getFileByHash($hash, $zip, $backend = '') {
		$sql = "SELECT storageFileID FROM storageFiles WHERE hash=? AND zip=? AND backend=? LIMIT 1";
		return Zotero_DB::valueQuery(
			$sql, array($hash, (int) $zip, Zotero_StorageBackends::normalize($backend))
		);
	}
	
	public static function getFileInfoByID($storageFileID) {
		$sql = "SELECT * FROM storageFiles WHERE storageFileID=?";
		return Zotero_DB::rowQuery($sql, $storageFileID);
	}
	
	public static function getLocalFileInfo(Zotero_StorageFileInfo $info) {
		// Dedup is per backend: the same bytes uploaded by libraries on two
		// backends are two files
		$sql = "SELECT * FROM storageFiles WHERE hash=? AND filename=? AND zip=? AND backend=?";
		return Zotero_DB::rowQuery($sql, array(
			$info->hash, $info->filename, (int) $info->zip,
			Zotero_StorageBackends::normalize($info->backend)
		));
	}
	
	public static function getRemoteFileInfo(Zotero_StorageFileInfo $info) {
		$remote = Zotero_StorageBackends::get($info->backend)->head('files', $info->hash);
		if (!$remote) {
			return false;
		}
		$storageFileInfo = new Zotero_StorageFileInfo;
		$storageFileInfo->size = $remote['size'];
		$storageFileInfo->backend = Zotero_StorageBackends::normalize($info->backend);
		return $storageFileInfo;
	}
	
	
	/**
	 * Get item-specific file info
	 */
	public static function getLocalFileItemInfo($item) {
		$sql = "SELECT * FROM storageFileItems WHERE itemID=?";
		$info = Zotero_DB::rowQuery($sql, $item->id, Zotero_Shards::getByLibraryID($item->libraryID));
		if (!$info) {
			return false;
		}
		$moreInfo = self::getFileInfoByID($info['storageFileID']);
		if (!$moreInfo) {
			error_log("WARNING: storageFileID {$info['storageFileID']} not found in storageFiles "
				. "for item $item->libraryKey");
			return false;
		}
		return array_merge($moreInfo, $info);
	}
	
	/**
	 * Get items associated with a unique file on S3
	 */
	public static function getFileItems($hash, $filename, $zip) {
		throw new Exception("Unimplemented"); // would need to work across shards
		
		$sql = "SELECT itemID FROM storageFiles JOIN storageFileItems USING (storageFileID)
				WHERE hash=? AND filename=? AND zip=?";
		$itemIDs = Zotero_DB::columnQuery($sql, array($hash, $filename, (int) $zip));
		if (!$itemIDs) {
			return array();
		}
		return $itemIDs;
	}
	
	
	public static function addFile(Zotero_StorageFileInfo $info) {
		$sql = "INSERT INTO storageFiles (hash, filename, size, zip, backend) VALUES (?,?,?,?,?)";
		return Zotero_DB::query($sql, array(
			$info->hash, $info->filename, $info->size, (int) $info->zip,
			Zotero_StorageBackends::normalize($info->backend)
		));
	}
	
	
	public static function updateFileItemInfo($item, $storageFileID, Zotero_StorageFileInfo $info) {
		if (!$item->isStoredFileAttachment()) {
			throw new Exception("Cannot add storage file for linked file/URL");
		}
		
		Zotero_DB::beginTransaction();

		// Write to master first so that if the master connection dies, we haven't
		// written to the shard yet. A storageFileLibraries row without a
		// storageFileItems row is harmless, but the reverse could cause incorrect
		// purging of in-use files.
		self::addFileLibraryReference($storageFileID, $item->libraryID);
		self::updateLastAdded($storageFileID);

		Zotero_Libraries::updateVersionAndTimestamp($item->libraryID);
		
		// 4.0 client doesn't set filename for ZIP files
		if (!$info->zip || !empty($info->itemFilename)) {
			$item->attachmentFilename = !empty($info->itemFilename) ? $info->itemFilename : $info->filename;
		}
		$item->attachmentStorageHash = !empty($info->itemHash) ? $info->itemHash : $info->hash;
		$item->attachmentStorageModTime = $info->mtime;
		// contentType and charset may not have been included in the
		// upload authorization, in which case we shouldn't overwrite
		// any values that may already be set on the attachment
		if (isset($info->contentType)) {
			$item->attachmentMIMEType = $info->contentType;
		}
		if (isset($info->charset)) {
			$item->attachmentCharset = $info->charset;
		}
		$item->save();
		
		// Note: We set the size on the shard so that usage queries are instantaneous
		$sql = "INSERT INTO storageFileItems (storageFileID, itemID, mtime, size) VALUES (?,?,?,?)
				ON DUPLICATE KEY UPDATE storageFileID=VALUES(storageFileID), mtime=VALUES(mtime), size=VALUES(size)";
		Zotero_DB::query(
			$sql,
			[
				$storageFileID,
				$item->id,
				$info->mtime,
				$info->size
			],
			Zotero_Shards::getByLibraryID($item->libraryID)
		);
		self::clearUserUsage(Zotero_Libraries::getOwner($item->libraryID));

		Zotero_DB::commit();
	}
	
	
	public static function deleteFileItemInfo($item) {
		$libraryID = $item->libraryID;
		$itemID = $item->id;
		$shardID = Zotero_Shards::getByLibraryID($libraryID);
		
		$sql = "SELECT storageFileID FROM storageFileItems WHERE itemID=?";
		$storageFileID = Zotero_DB::valueQuery($sql, $itemID, $shardID);
		if (!$storageFileID) {
			return;
		}
		
		Zotero_DB::beginTransaction();
		
		$sql = "DELETE FROM storageFileItems WHERE storageFileID=?";
		Zotero_DB::query($sql, $storageFileID, $shardID);
		
		self::clearUserUsage(Zotero_Libraries::getOwner($libraryID));
		self::deleteFileLibraryReference($storageFileID, $libraryID);
		
		Zotero_DB::commit();
	}
	
	
	public static function addFileLibraryReference($storageFileID, $libraryID) {
		$sql = "INSERT IGNORE INTO storageFileLibraries (storageFileID, libraryID) VALUES (?,?)";
		return Zotero_DB::query($sql, [$storageFileID, $libraryID]);
	}
	
	
	/**
	 * Delete a file's library reference if it's not associated with any other items in the library
	 */
	public static function deleteFileLibraryReference($storageFileID, $libraryID) {
		$sql = "SELECT 1 FROM storageFileItems JOIN items USING (itemID) "
			. "WHERE storageFileID = ? AND libraryID=? LIMIT 1";
		$exists = Zotero_DB::valueQuery(
			$sql, [$storageFileID, $libraryID], Zotero_Shards::getByLibraryID($libraryID)
		);
		if (!$exists) {
			$sql = "DELETE FROM storageFileLibraries WHERE storageFileID = ? AND libraryID = ?";
			Zotero_DB::query($sql, [$storageFileID, $libraryID]);
		}
	}
	
	
	/**
	 * Step 2 of the upload protocol, as the client will receive it.
	 *
	 * POST backends: ['url', 'contentType', 'prefix', 'suffix'] — the classic
	 * multipart body the client wraps around the bytes (Zotero clients and
	 * Pangur both speak this). PUT backends (R2): ['url', 'method' => 'PUT',
	 * 'headers'] — raw bytes with exactly those headers.
	 */
	public static function getUploadAuthorization($item, Zotero_StorageFileInfo $info, $contentType = null) {
		self::checkUploadable($item, $info);
		$backend = Zotero_StorageBackends::get($info->backend);
		$auth = $backend->uploadAuthorization($info, self::$s3PresignedRequestTTL, $contentType);
		if ($auth['method'] == 'PUT') {
			return $auth;
		}
		
		$boundary = "---------------------------" . md5(uniqid());
		
		// Prefix
		$prefix = "";
		foreach ($auth['params'] as $key => $val) {
			$prefix .= "--$boundary\r\n"
				. "Content-Disposition: form-data; name=\"$key\"\r\n\r\n"
				. $val . "\r\n";
		}
		$prefix .= "--$boundary\r\nContent-Disposition: form-data; name=\"file\"\r\n\r\n";
		
		// Suffix
		// The close delimiter ends with CRLF: RustFS reads the file part as empty without it
		$suffix = "\r\n--$boundary--\r\n";
		
		$attachmentProxy = false;
		try {
			$db = Z_ENV_BASE_PATH . 'misc/GeoLite2-City.mmdb';
			if (file_exists($db)) {
				$reader = new Reader($db);
				$ip = IPAddress::getIP();
				$record = $reader->city($ip);
				$country = $record->country->isoCode;
				$proxiedCountries = ['CN'];
				$attachmentProxy = in_array($country, $proxiedCountries);
			}
		}
		catch (\GeoIp2\Exception\AddressNotFoundException $e) {
			Z_Core::logError("IP address $ip not in GeoIP database");
		}
		catch (Exception $e) {
			Z_Core::logError($e);
		}
		
		return [
			'url' => $attachmentProxy
				? Zotero_Attachments::getTemporaryUploadURL($item)
				: $auth['url'],
			'contentType' => "multipart/form-data; boundary=$boundary",
			'prefix' => $prefix,
			'suffix' => $suffix
		];
	}
	
	
	public static function getUploadPOSTData($item, Zotero_StorageFileInfo $info) {
		$auth = self::getUploadAuthorization($item, $info);
		if (isset($auth['method']) && $auth['method'] == 'PUT') {
			throw new Exception("Storage backend '{$info->backend}' does not accept form uploads");
		}
		return $auth;
	}
	
	
	/**
	 * The bare POST-policy fields (the `params=1` and 4.0-client shapes)
	 */
	public static function generateUploadPOSTParams($item, Zotero_StorageFileInfo $info, $useItemContentType=false) {
		self::checkUploadable($item, $info);
		$backend = Zotero_StorageBackends::get($info->backend);
		if ($backend->upload != 'post') {
			throw new Exception("Storage backend '{$backend->name}' does not accept form uploads");
		}
		$auth = $backend->uploadAuthorization($info, self::$s3PresignedRequestTTL);
		return $auth['params'];
	}
	
	
	private static function checkUploadable($item, Zotero_StorageFileInfo $info) {
		if (strlen($info->hash) != 32) {
			throw new Exception("Invalid MD5 hash '{$info->hash}'");
		}
		
		if (!$item->isAttachment()) {
			throw new Exception("Item $item->id is not an attachment");
		}
		$linkMode = $item->attachmentLinkMode;
		switch ($linkMode) {
		case "imported_file":
		case "imported_url":
		case "embedded_image":
			break;
		
		default:
			throw new Exception("Attachment with link mode $linkMode cannot be uploaded");
		}
	}
	
	
	/**
	 * Get quota and expiration date for a user
	 */
	public static function getUserValues($userID) {
		$sql = "SELECT quota, UNIX_TIMESTAMP(expiration) AS expiration FROM storageAccounts WHERE userID=?";
		return Zotero_DB::rowQuery($sql, $userID);
	}
	
	/**
	 * Set quota and expiration date for a user
	 */
	public static function setUserValues($userID, $quota, $expiration) {
		$cacheKey = "userStorageQuota_" . $userID;
		Z_Core::$MC->delete($cacheKey);
		
		if ($expiration == 0 && $quota == 0) {
			$sql = "DELETE FROM storageAccounts WHERE userID=?";
			Zotero_DB::query($sql, $userID);
			return;
		}
		
		// If changing quota, make sure it's not less than current usage
		$current = self::getUserValues($userID);
		$usage = self::getUserUsage($userID, 'mb');
		// Allow usage a bit above the quota, to account for upload race conditions that result in
		// a last file going above the quota
		$leeway = 10;
		if (($current['quota'] ?? 0) != $quota && ($quota + $leeway) < $usage['total']) {
			throw new Exception("Cannot set quota below current usage", Z_ERROR_GROUP_QUOTA_SET_BELOW_USAGE);
		}
		
		if ($expiration) {
			$sql = "INSERT INTO storageAccounts (userID, quota, expiration) VALUES (?,?,FROM_UNIXTIME(?))
					ON DUPLICATE KEY UPDATE quota=?, expiration=FROM_UNIXTIME(?)";
			Zotero_DB::query($sql, array($userID, $quota, $expiration, $quota, $expiration));
		}
		else {
			$sql = "INSERT INTO storageAccounts (userID, quota, expiration) VALUES (?,?,NULL)
					ON DUPLICATE KEY UPDATE quota=?, expiration=NULL";
			Zotero_DB::query($sql, array($userID, $quota, $quota));
		}
	}
	
	public static function getInstitutionalUserQuota($userID) {
		// TODO: config
		$dev = Z_ENV_TESTING_SITE ? "_dev" : "";
		$databaseName = "zotero_www{$dev}";
		
		// Get maximum institutional quota by e-mail domain
		$sql = "SELECT IFNULL(MAX(storageQuota), 0) FROM $databaseName.users_email "
			. "JOIN $databaseName.storage_institutions "
			. "ON (domain != '' "
				// Domain is treated as a fully matching regexp with an implied optional
				// subdomain prefix. 'mail.school.edu' will match 'school.edu' or
				// '(school.edu|school.org)', but 'abcd.edu' won't match 'bcd.edu'.
				. "AND SUBSTRING_INDEX(email, '@', -1) REGEXP CONCAT('^(.+\\\.)?', domain, '$')"
				// Email doesn't match blacklist if one exists for domain
				. "AND (domainBlacklist = '' "
					. "OR SUBSTRING_INDEX(email, '@', -1) NOT REGEXP domainBlacklist)"
			. ") WHERE userID=? AND validated=1";
		try {
			$institutionalDomainQuota = Zotero_WWW_DB_2::valueQuery($sql, $userID);
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$institutionalDomainQuota = Zotero_WWW_DB_1::valueQuery($sql, $userID);
		}
		
		// Get maximum institutional quota by e-mail address
		$sql = "SELECT IFNULL(MAX(storageQuota), 0) FROM $databaseName.users_email
				JOIN $databaseName.storage_institution_email USING (email)
				JOIN $databaseName.storage_institutions USING (institutionID)
				WHERE userID=? AND validated=1";
		try {
			$institutionalEmailQuota = Zotero_WWW_DB_2::valueQuery($sql, $userID);
		}
		catch (Exception $e) {
			Z_Core::logError("WARNING: $e -- retrying on primary");
			$institutionalEmailQuota = Zotero_WWW_DB_1::valueQuery($sql, $userID);
		}
		
		$quota = max($institutionalDomainQuota, $institutionalEmailQuota);
		return $quota ? $quota : false;
	}
	
	public static function getEffectiveUserQuota($userID) {
		$cacheKey = "userStorageQuota_" . $userID;
		
		$quota = Z_Core::$MC->get($cacheKey);
		if ($quota) {
			return $quota;
		}
		
		$personalQuota = self::getUserValues($userID);
		if ($personalQuota && $personalQuota['expiration'] < time()) {
			$personalQuota = false;
		}
		$personalQuota = $personalQuota ? $personalQuota['quota'] : 0;
		
		$instQuota = self::getInstitutionalUserQuota($userID);
		if (!$instQuota) {
			$instQuota = 0;
		}
		
		$quota = max($personalQuota, $instQuota);
		$quota = $quota ? $quota : self::$defaultQuota;
		
		Z_Core::$MC->set($cacheKey, $quota, 60);
		
		return $quota;
	}
	
	public static function getUserUsage($userID, $unit = 'b', $uncached = false) {
		$cacheKey = "userStorageUsageBytes_" . $userID;
		if (!$uncached) {
			$usage = Z_Core::$MC->get($cacheKey);
			if ($usage) {
				$usage = self::usageToUnit($usage, $unit);
				return $usage;
			}
		}
		
		$usage = [];
		$libraryID = Zotero_Users::getLibraryIDFromUserID($userID);
		
		$sql = "SELECT storageUsage FROM shardLibraries WHERE libraryID=?";
		$libraryBytes = Zotero_DB::valueQuery($sql, $libraryID, Zotero_Shards::getByLibraryID($libraryID));
		$usage['library'] = $libraryBytes;
		
		$groupBytes = 0;
		$usage['groups'] = array();
		
		$ownedLibraries = Zotero_Groups::getUserOwnedGroupLibraries($userID);
		if ($ownedLibraries) {
			$shardIDs = Zotero_Groups::getUserGroupShards($userID);
			
			foreach ($shardIDs as $shardID) {
				$sql = "SELECT libraryID, storageUsage AS `bytes` FROM shardLibraries
					WHERE libraryID IN
					(" . implode(', ', array_fill(0, sizeOf($ownedLibraries), '?')) . ")";
				$libraries = Zotero_DB::query($sql, $ownedLibraries, $shardID);
				if ($libraries) {
					foreach ($libraries as $library) {
						$usage['groups'][] = [
							'id' => Zotero_Groups::getGroupIDFromLibraryID($library['libraryID']),
							'usage' => $library['bytes']
						];
						$groupBytes += $library['bytes'];
					}
				}
			}
		}
		
		$usage['total'] = $libraryBytes + $groupBytes;
		
		Z_Core::$MC->set($cacheKey, $usage, 1200);
		
		$usage = self::usageToUnit($usage, $unit);
		return $usage;
	}
	
	
	public static function clearUserUsage($userID) {
		$cacheKey = "userStorageUsageBytes_" . $userID;
		Z_Core::$MC->delete($cacheKey);
	}
	
	
	private static function updateLastAdded($storageFileID) {
		$sql = "UPDATE storageFiles SET lastAdded=NOW() WHERE storageFileID=?";
		Zotero_DB::query($sql, $storageFileID);
	}
	
	
	private static function usageToUnit($usage, $unit) {
		if ($unit == 'b') {
			return $usage;
		}
		if ($unit == 'mb') {
			$divisor = 1024 * 1024;
		}
		else {
			throw new Exception("Invalid unit $unit");
		}
		$usage['library'] = round($usage['library'] / $divisor, 1);
		foreach ($usage['groups'] as &$value) {
			$value['usage'] = round($value['usage'] / $divisor, 1);
		}
		$usage['total'] = round($usage['total'] / $divisor, 1);
		return $usage;
	}
	
	
	private static function getHash($stringToSign) {
		return base64_encode(hash_hmac('sha1', $stringToSign, Z_CONFIG::$AWS_SECRET_KEY, true));
	}
}
?>
