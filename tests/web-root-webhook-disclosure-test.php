<?php
/**
 * The Teams webhook URL saved in network settings must not be readable from
 * the WordPress document root after a Kinsta cache-clear failure.
 *
 * Run from the repository root:
 *   php tests/web-root-webhook-disclosure-test.php
 *
 * Covers every bc_rave_log() call that asks for a webhook notification:
 * a transport failure, a non-200 response, and a 200 response whose body is
 * missing the cache-cleared marker. The successful clear is included so a
 * passing clear does not start disclosing the URL.
 */

declare(strict_types=1);

const WEBHOOK_PLACEHOLDER = 'https://example.test/teams-webhook-placeholder';
const CACHE_CLEARED_MARKER = 'Cache has been cleared';
const SERVER_START_TIMEOUT_SECONDS = 3;
const LOG_URL_PATH = '/wp-content/rave-alert.log';

if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "Run this file with the PHP CLI.\n");
	exit(1);
}

initializeFixtureSettings();
require dirname(__DIR__) . '/rave-alert-notification.php';

if (($argv[1] ?? '') === '--transport-error') {
	runTransportError($argv[2] ?? '', $argv[3] ?? '');
	exit(0);
}

$failures = array();
$workspace = makeWorkspace();
$server = startDocumentRootServer($workspace['webroot']);

try {
	checkCacheClearCase(
		'non-200 cache response',
		$workspace['webroot'],
		$server,
		cacheHttpResponse(503, 'Service Unavailable', 'unavailable'),
		$failures
	);
	checkCacheClearCase(
		'200 cache response without the success marker',
		$workspace['webroot'],
		$server,
		cacheHttpResponse(200, 'OK', 'cache still present'),
		$failures
	);
	checkCacheClearCase(
		'cache cleared',
		$workspace['webroot'],
		$server,
		cacheHttpResponse(200, 'OK', CACHE_CLEARED_MARKER),
		$failures
	);
	checkTransportErrorCase($workspace, $server, $failures);
} finally {
	stopDocumentRootServer($server);
	removeWorkspace($workspace['root']);
}

if ($failures !== array()) {
	foreach ($failures as $failure) {
		fwrite(STDERR, "FAIL {$failure}\n");
	}
	exit(1);
}

echo "PASS\n";
exit(0);

/**
 * Settings the plugin reads at load time.
 *
 * This file includes the plugin from the top level, as WordPress does, so the
 * assignments in that file are globals.
 */
function initializeFixtureSettings(): void {
	define('RAVE_DEBUG', true);

	$settings = array(
		'ravealert_xml_feedurl' => 'https://example.test/cap',
		'teams_error_webhook_url' => WEBHOOK_PLACEHOLDER,
		'ravealert_do_archive' => 'false',
		'ravealert_archive_type' => 'post',
		'ravealert_archive_site' => '',
		'high_alert' => 'false',
		'ravealert_college_openmessage' => '',
	);

	$GLOBALS['rave_test_settings'] = $settings;
	$GLOBALS['cache_clear_response'] = null;
	$GLOBALS['remote_get_count'] = 0;
}

/**
 * @return array{root: string, webroot: string, result: string}
 */
function makeWorkspace(): array {
	$root = sys_get_temp_dir() . '/rave-disclosure-' . bin2hex(random_bytes(4));
	$webroot = $root . '/webroot';
	if (!mkdir($webroot . '/wp-content', 0777, true) && !is_dir($webroot . '/wp-content')) {
		throw new RuntimeException('Could not create the test document root.');
	}

	return array(
		'root' => $root,
		'webroot' => $webroot,
		'result' => $root . '/store-result.txt',
	);
}

function removeWorkspace(string $root): void {
	if (!is_dir($root)) {
		return;
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ($iterator as $entry) {
		if ($entry->isDir()) {
			rmdir($entry->getPathname());
			continue;
		}
		unlink($entry->getPathname());
	}
	rmdir($root);
}

/**
 * @return array<string, mixed>
 */
function cacheHttpResponse(int $statusCode, string $reason, string $body): array {
	return array(
		'headers' => array(),
		'body' => $body,
		'response' => array(
			'code' => $statusCode,
			'message' => $reason,
		),
		'cookies' => array(),
		'filename' => null,
	);
}

/**
 * @param array<string, mixed>|WP_Error $cacheResponse
 */
function runCacheClear(string $webroot, array|WP_Error $cacheResponse): string {
	$GLOBALS['cache_clear_response'] = $cacheResponse;
	$GLOBALS['remote_get_count'] = 0;
	chdir($webroot);

	$alert = new CAP_Alert();
	$result = $alert->store_db_alert(array('identifier' => 'alert-under-test'));

	return is_string($result) ? $result : '';
}

/**
 * @param array{process: resource, port: int}|null $server
 * @param array<int, string> $failures
 * @param array<string, mixed> $cacheResponse
 */
function checkCacheClearCase(
	string $caseName,
	string $webroot,
	?array $server,
	array $cacheResponse,
	array &$failures
): void {
	deleteWebRootLog($webroot);
	$result = runCacheClear($webroot, $cacheResponse);
	assertCacheClearRan($caseName, $result, $failures);
	assertWebhookHidden($caseName, $webroot, $server, $failures);
}

/**
 * @param array{root: string, webroot: string, result: string} $workspace
 * @param array{process: resource, port: int}|null $server
 * @param array<int, string> $failures
 */
function checkTransportErrorCase(array $workspace, ?array $server, array &$failures): void {
	deleteWebRootLog($workspace['webroot']);
	if (is_file($workspace['result'])) {
		unlink($workspace['result']);
	}

	$command = array(
		PHP_BINARY,
		__FILE__,
		'--transport-error',
		$workspace['webroot'],
		$workspace['result'],
	);
	$process = proc_open($command, array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($process)) {
		$failures[] = 'transport failure: could not start the cache-clear process';
		return;
	}
	proc_close($process);

	if (!is_file($workspace['result'])) {
		$failures[] = 'transport failure: cache-clear path did not run';
	}
	assertWebhookHidden('transport failure', $workspace['webroot'], $server, $failures);
}

function runTransportError(string $webroot, string $resultPath): void {
	try {
		$result = runCacheClear($webroot, new WP_Error('http_request_failed', 'transport down'));
		file_put_contents($resultPath, $result);
	} catch (Throwable $error) {
		file_put_contents($resultPath, 'threw ' . $error::class);
	}
}

/**
 * @param array<int, string> $failures
 */
function assertCacheClearRan(string $caseName, string $result, array &$failures): void {
	if ($GLOBALS['remote_get_count'] !== 1) {
		$failures[] = "{$caseName}: cache clear did not request the Kinsta endpoint";
	}
	if ($result !== 'Option Created') {
		$failures[] = "{$caseName}: store_db_alert did not finish the save path";
	}
}

/**
 * @param array{process: resource, port: int}|null $server
 * @param array<int, string> $failures
 */
function assertWebhookHidden(string $caseName, string $webroot, ?array $server, array &$failures): void {
	if ($server === null) {
		$failures[] = "{$caseName}: document root server is not running";
		return;
	}

	$response = fetchWebRootPath($server['port'], LOG_URL_PATH);
	if (str_contains($response['body'], WEBHOOK_PLACEHOLDER)) {
		$failures[] = "{$caseName}: unauthenticated GET " . LOG_URL_PATH
			. " returned HTTP {$response['status']} and the webhook URL";
	}

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator($webroot, FilesystemIterator::SKIP_DOTS)
	);
	foreach ($iterator as $file) {
		if (!$file->isFile()) {
			continue;
		}
		$contents = file_get_contents($file->getPathname());
		if ($contents !== false && str_contains($contents, WEBHOOK_PLACEHOLDER)) {
			$relativePath = substr($file->getPathname(), strlen($webroot));
			$failures[] = "{$caseName}: {$relativePath} under the document root contains the webhook URL";
		}
	}
}

function deleteWebRootLog(string $webroot): void {
	$logPath = $webroot . LOG_URL_PATH;
	if (is_file($logPath)) {
		unlink($logPath);
	}
}

/**
 * @return array{process: resource, port: int}|null
 */
function startDocumentRootServer(string $webroot): ?array {
	$port = reserveLocalPort();
	$command = array(
		PHP_BINARY,
		'-S',
		'127.0.0.1:' . $port,
		'-t',
		$webroot,
		dirname(__FILE__) . '/support/document-root-router.php',
	);
	$process = proc_open(
		$command,
		array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')),
		$pipes
	);
	if (!is_resource($process)) {
		return null;
	}

	$deadline = microtime(true) + SERVER_START_TIMEOUT_SECONDS;
	while (microtime(true) < $deadline) {
		$socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorMessage, 0.2);
		if (is_resource($socket)) {
			fclose($socket);
			return array('process' => $process, 'port' => $port);
		}
		usleep(50000);
	}

	proc_terminate($process);
	proc_close($process);
	return null;
}

/**
 * @param array{process: resource, port: int}|null $server
 */
function stopDocumentRootServer(?array $server): void {
	if ($server === null) {
		return;
	}
	proc_terminate($server['process']);
	proc_close($server['process']);
}

function reserveLocalPort(): int {
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
	if ($socket === false) {
		throw new RuntimeException('Could not reserve a local port.');
	}
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	$colon = strrpos((string) $address, ':');
	if ($colon === false) {
		throw new RuntimeException('Could not read the reserved port.');
	}

	return (int) substr((string) $address, $colon + 1);
}

/**
 * @return array{status: int, body: string}
 */
function fetchWebRootPath(int $port, string $path): array {
	$url = 'http://127.0.0.1:' . $port . $path;
	$context = stream_context_create(array(
		'http' => array(
			'ignore_errors' => true,
			'timeout' => SERVER_START_TIMEOUT_SECONDS,
			'header' => "Accept: text/plain\r\n",
		),
	));
	$body = file_get_contents($url, false, $context);
	$status = 0;
	if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches) === 1) {
		$status = (int) $matches[1];
	}

	return array(
		'status' => $status,
		'body' => $body === false ? '' : $body,
	);
}

function get_site_option(string $name): mixed {
	return $GLOBALS['rave_test_settings'];
}

function is_main_site(): bool {
	return true;
}

function add_action(string $hook, mixed $callback, int $priority = 10, int $acceptedArgs = 1): void {
}

function add_filter(string $hook, mixed $callback, int $priority = 10, int $acceptedArgs = 1): mixed {
	return $callback;
}

function wp_next_scheduled(string $hook): bool {
	return true;
}

function wp_schedule_event(int $timestamp, string $recurrence, string $hook): bool {
	return true;
}

function network_site_url(string $path = ''): string {
	return 'https://example.test' . $path;
}

function is_wp_error(mixed $thing): bool {
	return $thing instanceof WP_Error;
}

function add_site_option(string $name, mixed $value): bool {
	return true;
}

function update_site_option(string $name, mixed $value): bool {
	return false;
}

/**
 * @param array<string, mixed> $args
 * @return array<string, mixed>|WP_Error
 */
function wp_remote_get(string $url, array $args = array()): array|WP_Error {
	$GLOBALS['remote_get_count']++;
	return $GLOBALS['cache_clear_response'];
}

/**
 * WordPress 6.8.3 WP_Http::request() returns this array, including http_response.
 * The nested Requests response stores the requested URL on public $url, so
 * print_r() of the return value contains that URL.
 *
 * @param array<string, mixed> $args
 * @return array<string, mixed>
 */
function wp_remote_post(string $url, array $args = array()): array {
	return array(
		'headers' => array(),
		'body' => '',
		'response' => array(
			'code' => 200,
			'message' => 'OK',
		),
		'cookies' => array(),
		'filename' => null,
		'http_response' => new WpHttpResponseCarrier($url),
	);
}

/**
 * Subset of WordPress 6.8.3 WP_Error. The plugin calls get_error_message()
 * after is_wp_error() reports a transport failure.
 */
class WP_Error {
	/** @var array<string|int, array<int, string>> */
	public array $errors = array();

	public function __construct(string|int $code = '', string $message = '') {
		if ($code === '' || $code === 0) {
			return;
		}
		$this->errors[$code][] = $message;
	}

	public function get_error_code(): string|int {
		if ($this->errors === array()) {
			return '';
		}
		return array_key_first($this->errors);
	}

	public function get_error_message(string|int $code = ''): string {
		if ($code === '') {
			$code = $this->get_error_code();
		}
		$messages = $this->errors[$code] ?? array();
		if ($messages === array()) {
			return '';
		}
		return $messages[0];
	}
}

/**
 * Shape logged by print_r() of a WordPress 6.8.3 HTTP response.
 * WP_HTTP_Requests_Response keeps the Requests response in $response, and that
 * object exposes the requested URL as public $url.
 */
class RequestsResponseCarrier {
	public string $url = '';
}

class WpHttpResponseCarrier {
	protected RequestsResponseCarrier $response;

	protected string $filename = '';

	public function __construct(string $url) {
		$this->response = new RequestsResponseCarrier();
		$this->response->url = $url;
	}
}
