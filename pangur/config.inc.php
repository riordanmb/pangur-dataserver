<?
// config.inc.php-sample, filled in from the container's environment (see
// pangur/.env.example). Nothing secret belongs in this file.
class Z_CONFIG {
	public static $API_ENABLED = true;
	public static $READ_ONLY = false;
	public static $MAINTENANCE_MESSAGE = 'Server updates in progress. Please try again in a few minutes.';
	public static $BACKOFF = 0;

	public static $TESTING_SITE = false;
	public static $DEV_SITE = false;
	
	public static $DEBUG_LOG = false;
	
	public static $BASE_URI = '';
	public static $API_BASE_URI = '';
	public static $WWW_BASE_URI = '';
	
	public static $AUTH_SALT = '';
	public static $API_SUPER_USERNAME = '';
	public static $API_SUPER_PASSWORD = '';
	
	public static $AWS_REGION = 'us-east-1';
	public static $AWS_ACCESS_KEY = ''; // leave credentials empty to use IAM role
	public static $AWS_SECRET_KEY = '';
	public static $S3_BUCKET = '';
	public static $S3_ENDPOINT = '';
	// Named storage backends, chosen per library (model/StorageBackends.inc.php)
	public static $STORAGE_BACKENDS = '';
	public static $STORAGE_DEFAULT_BACKEND = 'minio';
	public static $S3_BUCKET_CACHE = '';
	public static $S3_BUCKET_FULLTEXT = '';
	// DynamoDB on zotero.org; not used here
	public static $FULLTEXT_INDEXING_TABLE = '';
	public static $S3_BUCKET_ERRORS = '';
	public static $SNS_ALERT_TOPIC = '';

	public static $REDIS_HOSTS = [
		'default' => [
			'host' => 'redis'
		],
		'request-limiter' => [
			'host' => 'redis'
		],
		'notifications' => [
			'host' => 'redis'
		],
		'fulltext-migration' => [
			'host' => 'redis',
			'cluster' => false
		]
	];

	public static $REDIS_PREFIX = '';
	
	public static $MEMCACHED_ENABLED = true;
	public static $MEMCACHED_SERVERS = array(
		'memcached:11211:1'
	);
	
	public static $TRANSLATION_SERVERS = [
		"http://translation1.localdomain:1969"
	];
	
	public static $CITATION_SERVERS = array(
		"citeproc:8085"
	);
	
	public static $SEARCH_HOSTS = [];
	
	public static $GLOBAL_ITEMS_URL = '';
	
	public static $ATTACHMENT_PROXY_URL = "https://files.example.com/";
	public static $ATTACHMENT_PROXY_SECRET = "";
	
	public static $TTS_TABLE = '';
	public static $S3_BUCKET_TTS = '';
	public static $TTS_AUDIO_DOMAIN = '';
	public static $TTS_CREDIT_LIMITS = [
		'standard' => ['free' => 240, 'personal' => 999999, 'institutional' => 999999],
		'premium' => ['free' => 150, 'personal' => 3000, 'institutional' => 300],
	];
	public static $TTS_DAILY_LIMIT_MINUTES = 720; // 12 hours -- safety valve for runaway tabs

	public static $STATSD_ENABLED = false;
	public static $STATSD_PREFIX = "";
	public static $STATSD_HOST = "monitor.localdomain";
	public static $STATSD_PORT = 8125;
	
	public static $LOG_TO_SCRIBE = false;
	public static $LOG_ADDRESS = '';
	public static $LOG_PORT = 1463;
	public static $LOG_TIMEZONE = 'US/Eastern';
	public static $LOG_TARGET_DEFAULT = 'errors';
	
	public static $HTMLCLEAN_SERVER_URL = 'http://localhost:16342';
	
	// Set some things manually for running via command line
	public static $CLI_PHP_PATH = '/usr/bin/php';
	
	// Alternative to S3_BUCKET_ERRORS
	public static $ERROR_PATH = '/var/www/zotero/errors/';
	
	public static $CACHE_VERSION_ATOM_ENTRY = 1;
	public static $CACHE_VERSION_BIB = 1;
	public static $CACHE_VERSION_ITEM_DATA = 1;
	public static $CACHE_VERSION_RESPONSE_JSON_COLLECTION = 1;
	public static $CACHE_VERSION_RESPONSE_JSON_ITEM = 1;
	public static $CACHE_ENABLED_ITEM_RESPONSE_JSON = true;

	public static $REINDEX_QUEUE_URL = "";
}

// A static initialiser cannot call a function, so the environment is read here.
foreach ([
	'AUTH_SALT' => 'AUTH_SALT',
	'API_SUPER_USERNAME' => 'API_SUPER_USERNAME',
	'API_SUPER_PASSWORD' => 'API_SUPER_PASSWORD',
	'API_BASE_URI' => 'API_BASE_URI',
	'S3_ENDPOINT' => 'S3_ENDPOINT',
	'S3_ACCESS_KEY' => 'AWS_ACCESS_KEY',
	'S3_SECRET_KEY' => 'AWS_SECRET_KEY',
	'S3_BUCKET' => 'S3_BUCKET',
	'S3_BUCKET_FULLTEXT' => 'S3_BUCKET_FULLTEXT',
	'STORAGE_BACKENDS' => 'STORAGE_BACKENDS',
	'STORAGE_DEFAULT_BACKEND' => 'STORAGE_DEFAULT_BACKEND'
] as $env => $setting) {
	if (getenv($env)) {
		Z_CONFIG::$$setting = getenv($env);
	}
}
Z_CONFIG::$BASE_URI = rtrim(Z_CONFIG::$API_BASE_URI, '/');
Z_CONFIG::$WWW_BASE_URI = Z_CONFIG::$API_BASE_URI;
?>
