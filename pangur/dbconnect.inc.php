<?
// Every database on one MySQL server, reached with the container's environment.
function Zotero_dbConnectAuth($db) {
	$databases = [
		'master' => 'zotero_master',
		'admin' => 'zotero_master', // the scripts in misc/db-updates
		'shard' => 'zotero_shard_1',
		'id1' => 'zotero_ids',
		'id2' => 'zotero_ids',
		'www1' => 'zotero_www',
		'www2' => 'zotero_www'
	];
	if (!isset($databases[$db])) {
		throw new Exception("Invalid db '$db'");
	}
	return [
		'host' => getenv('MYSQL_HOST') ?: 'mysql',
		'replicas' => [],
		'port' => 3306,
		'db' => $databases[$db],
		'user' => getenv('MYSQL_USER') ?: 'root',
		'pass' => getenv('MYSQL_PASSWORD') ?: '',
		'charset' => '',
		'state' => 'up'
	];
}
?>
