<?php
/**
 * Archive posts must keep CAP headline and description as plain text.
 *
 * These checks fail while alert text is copied into a published post and
 * WordPress still runs embeds when that post is displayed. They pass once
 * those strings are stored as plain text.
 *
 * Run:
 *   WP_ROOT=/path/to/wordpress php tests/archived-alert-shortcode-injection.php
 */

declare( strict_types=1 );

const PROBE_HOST             = 'embed-probe.test';
const PROBE_ADDRESS          = '1.2.3.4';
const PROBE_PORT             = 8080;
const EMBED_MARKER           = 'RAVE_EMBED_MARKER';
const HEADLINE_EMBED_PATH    = '/embed/headline';
const DESCRIPTION_EMBED_PATH = '/embed/description';
const BARE_HEADLINE_PATH     = '/embed/bare-headline';

/**
 * @var list<string>
 */
$failures = array();

/**
 * Records one failed expectation.
 */
function recordFailure( string $message ): void {
	global $failures;
	$failures[] = $message;
	fwrite( STDERR, "FAIL: {$message}\n" );
}

/**
 * Stops the run when the harness itself cannot exercise the archive path.
 */
function stopHarness( string $message ): void {
	fwrite( STDERR, "HARNESS: {$message}\n" );
	exit( 2 );
}

/**
 * @return string
 */
function probeBaseUrl(): string {
	return 'http://' . PROBE_HOST . ':' . PROBE_PORT;
}

/**
 * @return string
 */
function probeLogPath(): string {
	return sys_get_temp_dir() . '/rave-embed-probe.log';
}

/**
 * @return string
 */
function capFeedPath(): string {
	return sys_get_temp_dir() . '/rave-cap-feed.xml';
}

/**
 * Binds the probe address on loopback and points the probe hostname at it.
 *
 * WordPress rejects loopback and private addresses in wp_http_validate_url().
 * The address above is outside those ranges. Binding it locally keeps the
 * oEmbed request on this machine.
 */
function prepareProbeAddress(): void {
	$addresses = shell_exec( 'ip -4 addr show dev lo' );
	if ( ! is_string( $addresses ) || ! str_contains( $addresses, PROBE_ADDRESS ) ) {
		exec( 'sudo ip addr add ' . PROBE_ADDRESS . '/32 dev lo 2>&1', $output, $exitCode );
		if ( 0 !== $exitCode ) {
			stopHarness( 'Could not bind ' . PROBE_ADDRESS . ' on loopback: ' . implode( ' ', $output ) );
		}
	}

	$hostsLine = PROBE_ADDRESS . ' ' . PROBE_HOST;
	$hosts     = file_get_contents( '/etc/hosts' );
	if ( false === $hosts ) {
		stopHarness( 'Could not read /etc/hosts.' );
	}
	if ( ! str_contains( $hosts, $hostsLine ) ) {
		$escaped = escapeshellarg( $hostsLine );
		exec( 'printf "%s\n" ' . $escaped . ' | sudo tee -a /etc/hosts >/dev/null', $teeOutput, $teeExit );
		if ( 0 !== $teeExit ) {
			stopHarness( 'Could not add the probe hostname to /etc/hosts.' );
		}
	}

	$resolved = gethostbyname( PROBE_HOST );
	if ( PROBE_ADDRESS !== $resolved ) {
		stopHarness( 'Probe hostname resolved to ' . $resolved . ' instead of the local probe address.' );
	}
}

/**
 * @return resource
 */
function startProbeServer() {
	$router = __DIR__ . '/support/embed-probe-router.php';
	$command = sprintf(
		'RAVE_PROBE_LOG=%s RAVE_CAP_FILE=%s php -S 0.0.0.0:%d %s',
		escapeshellarg( probeLogPath() ),
		escapeshellarg( capFeedPath() ),
		PROBE_PORT,
		escapeshellarg( $router )
	);
	$process = proc_open(
		$command,
		array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', sys_get_temp_dir() . '/rave-probe-server.log', 'w' ),
			2 => array( 'file', sys_get_temp_dir() . '/rave-probe-server.log', 'a' ),
		),
		$pipes
	);
	if ( ! is_resource( $process ) ) {
		stopHarness( 'Could not start the probe server.' );
	}

	$healthy = false;
	for ( $attempt = 0; $attempt < 20; $attempt++ ) {
		$body = @file_get_contents( probeBaseUrl() . '/health' );
		if ( 'local-embed-probe' === $body ) {
			$healthy = true;
			break;
		}
		usleep( 100000 );
	}
	if ( ! $healthy ) {
		stopHarness( 'Probe server did not answer on the probe hostname.' );
	}

	return $process;
}

/**
 * Writes one active CAP alert. The caller supplies the headline and description.
 */
function writeCapFeed( string $identifier, string $headline, string $description ): void {
	$sent    = gmdate( 'c', time() - 120 );
	$expires = gmdate( 'c', time() + 86400 );
	$xml     = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<alert xmlns="urn:oasis:names:tc:emergency:cap:1.2">
	<identifier>{$identifier}</identifier>
	<sender>alerts@example.test</sender>
	<sent>{$sent}</sent>
	<status>Actual</status>
	<msgType>Alert</msgType>
	<scope>Public</scope>
	<info>
		<language>en-US</language>
		<category>Safety</category>
		<event>Campus safety notice</event>
		<urgency>Immediate</urgency>
		<severity>Extreme</severity>
		<certainty>Observed</certainty>
		<effective>{$sent}</effective>
		<expires>{$expires}</expires>
		<headline>{$headline}</headline>
		<description>{$description}</description>
	</info>
</alert>
XML;
	if ( false === file_put_contents( capFeedPath(), $xml ) ) {
		stopHarness( 'Could not write the CAP feed.' );
	}
}

/**
 * Loads WordPress. The plugin is included from the global scope afterwards so its
 * settings variable is global, matching how WordPress loads plugin files.
 */
function loadWordPress(): void {
	$wpRoot = getenv( 'WP_ROOT' );
	if ( ! is_string( $wpRoot ) || '' === $wpRoot ) {
		stopHarness( 'Set WP_ROOT to a WordPress 7.1.5 multisite install.' );
	}
	$wpLoad = rtrim( $wpRoot, '/' ) . '/wp-load.php';
	if ( ! is_file( $wpLoad ) ) {
		stopHarness( 'wp-load.php was not found at ' . $wpLoad );
	}

	require $wpLoad;

	if ( ! is_multisite() ) {
		stopHarness( 'WordPress must be multisite. The archive path calls switch_to_blog().' );
	}

	update_site_option(
		'ravealert_network_settings',
		array(
			'high_alert'                     => 'false',
			'ravealert_college_openmessage'  => '',
			'ravealert_xml_feedurl'          => 'http://127.0.0.1:' . PROBE_PORT . '/cap.xml',
			'teams_error_webhook_url'        => 'http://127.0.0.1:' . PROBE_PORT . '/health',
			'ravealert_do_archive'           => 'true',
			'ravealert_archive_type'         => 'post',
			'ravealert_archive_site'         => '1',
			'ravealert_oho_news_cpt'         => 'oho_news',
			'ravealert_oho_news_term'        => '1',
		)
	);

	add_filter(
		'pre_http_request',
		static function ( $preempt, $args, $url ) {
			// The cache callback reads ['response']['code'] before it checks for an error.
			// A normal HTTP miss lets the cron continue into post creation.
			if ( is_string( $url ) && str_contains( $url, 'kinsta-clear-cache-all' ) ) {
				return array(
					'headers'  => array(),
					'body'     => 'Not Found',
					'response' => array(
						'code'    => 404,
						'message' => 'Not Found',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return $preempt;
		},
		10,
		3
	);
}

/**
 * Records ACF summary writes. This plugin calls update_field(); ACF is not shipped here.
 *
 * @param mixed $value
 * @param mixed $postId
 */
function update_field( $selector, $value, $postId = false ) {
	$GLOBALS['rave_field_writes'][] = array(
		'selector' => $selector,
		'value'    => $value,
		'post_id'  => $postId,
	);
	return true;
}

/**
 * @param array<string, string> $settings
 */
function useArchiveSettings( array $settings ): void {
	$current = get_site_option( 'ravealert_network_settings' );
	if ( ! is_array( $current ) ) {
		stopHarness( 'Network settings were not stored.' );
	}
	update_site_option( 'ravealert_network_settings', array_merge( $current, $settings ) );
}

/**
 * Runs the scheduled job as an anonymous user, the same way WP-Cron does.
 */
function runArchiveCron(): void {
	wp_set_current_user( 0 );
	if ( 0 !== get_current_user_id() ) {
		stopHarness( 'Cron did not run as an anonymous user.' );
	}
	file_put_contents( probeLogPath(), '' );
	bc_rave_cron();
}

/**
 * @return string
 */
/**
 * Renders one archive post the way the post-content block does on a single view.
 *
 * @param list<string> $requiredSnippets Text that single-post content must still contain before embeds run.
 */
function renderArchivedPost( string $identifier, string $postType, array $requiredSnippets ): string {
	global $wp_query, $post;

	$wp_query = new WP_Query(
		array(
			'name'        => $identifier,
			'post_type'   => $postType,
			'post_status' => 'publish',
		)
	);
	if ( ! $wp_query->have_posts() ) {
		recordFailure( "No published {$postType} was created for identifier {$identifier}." );
		return '';
	}

	$wp_query->the_post();
	if ( ! $wp_query->is_singular() ) {
		stopHarness( "Archive {$postType} {$identifier} was not rendered as a single post." );
	}

	$beforeFilters = get_the_content( null, false );
	foreach ( $requiredSnippets as $snippet ) {
		if ( ! str_contains( $beforeFilters, $snippet ) ) {
			stopHarness( "Single-post content for {$identifier} did not include {$snippet}." );
		}
	}

	file_put_contents( probeLogPath(), '' );
	$rendered = apply_filters( 'the_content', str_replace( ']]>', ']]&gt;', $beforeFilters ) );
	$GLOBALS['rave_last_stored_content'] = $post instanceof WP_Post ? $post->post_content : '';
	wp_reset_postdata();

	return is_string( $rendered ) ? $rendered : '';
}

/**
 * @return string
 */
function probeRequestLog(): string {
	$log = file_get_contents( probeLogPath() );
	return is_string( $log ) ? $log : '';
}

/**
 * The displayed archive must not fetch or insert an embed built from alert text.
 */
function assertArchiveDoesNotEmbed( string $label, string $rendered, string $probePath, string $plainText ): void {
	$log     = probeRequestLog();
	$stored  = (string) ( $GLOBALS['rave_last_stored_content'] ?? '' );

	if ( str_contains( $log, $probePath ) ) {
		recordFailure( "{$label}: displaying the archive requested {$probePath}. Log: {$log}" );
	}
	if ( str_contains( $rendered, EMBED_MARKER ) ) {
		recordFailure( "{$label}: the oEmbed HTML was inserted into the archive page." );
	}
	if ( str_contains( $stored, '[embed]' ) || str_contains( $rendered, '[embed]' ) ) {
		recordFailure( "{$label}: the embed shortcode is still present. Stored: {$stored}" );
	}
	if ( '' !== $plainText && ! str_contains( $rendered, $plainText ) && ! str_contains( $stored, $plainText ) ) {
		recordFailure( "{$label}: plain alert text {$plainText} was dropped. Stored: {$stored}" );
	}
}

/**
 * Headline passed to the OHO summary field must already be plain text.
 */
function assertSummaryIsPlainText( string $headlinePlainText ): void {
	$writes = $GLOBALS['rave_field_writes'] ?? array();
	$summary = null;
	foreach ( $writes as $write ) {
		if ( 'summary' === $write['selector'] ) {
			$summary = (string) $write['value'];
		}
	}
	if ( null === $summary ) {
		recordFailure( 'OHO archive did not write the summary field.' );
		return;
	}
	if ( str_contains( $summary, '[embed]' ) || str_contains( $summary, probeBaseUrl() ) ) {
		recordFailure( 'OHO summary still contains alert markup or an embed URL: ' . $summary );
	}
	if ( ! str_contains( $summary, $headlinePlainText ) ) {
		recordFailure( 'OHO summary dropped the plain headline: ' . $summary );
	}
}

prepareProbeAddress();
$probeServer = startProbeServer();
register_shutdown_function(
	static function () use ( $probeServer ): void {
		proc_terminate( $probeServer );
	}
);

loadWordPress();

// Included from global scope, as WordPress does, so the settings variable is global.
require dirname( __DIR__ ) . '/rave-alert-notification.php';
require dirname( __DIR__ ) . '/post-types/bc-alert.php';
bc_alert_init();

/**
 * @return array{0: string, 1: string}
 */
function embedShortcodesFor( string $identifier ): array {
	$headlinePath    = HEADLINE_EMBED_PATH . '-' . $identifier;
	$descriptionPath = DESCRIPTION_EMBED_PATH . '-' . $identifier;
	return array(
		'[embed]' . probeBaseUrl() . $headlinePath . '[/embed]',
		'[embed]' . probeBaseUrl() . $descriptionPath . '[/embed]',
	);
}

$postIdentifier = (string) ( time() . '01' );
list( $postHeadlineShortcode, $postDescriptionShortcode ) = embedShortcodesFor( $postIdentifier );
writeCapFeed(
	$postIdentifier,
	'Campus closure ' . $postHeadlineShortcode . ' notice',
	'Leave the area ' . $postDescriptionShortcode . ' promptly'
);
useArchiveSettings(
	array(
		'ravealert_do_archive'   => 'true',
		'ravealert_archive_type' => 'post',
		'ravealert_archive_site' => '1',
	)
);
runArchiveCron();
$postRendered = renderArchivedPost( $postIdentifier, 'post', array( 'Campus closure', 'Leave the area' ) );
assertArchiveDoesNotEmbed( 'post headline embed', $postRendered, HEADLINE_EMBED_PATH . '-' . $postIdentifier, 'Campus closure' );
assertArchiveDoesNotEmbed( 'post description embed', $postRendered, DESCRIPTION_EMBED_PATH . '-' . $postIdentifier, 'Leave the area' );

$cptIdentifier = (string) ( time() . '02' );
list( $cptHeadlineShortcode, $cptDescriptionShortcode ) = embedShortcodesFor( $cptIdentifier );
writeCapFeed(
	$cptIdentifier,
	'Building closure ' . $cptHeadlineShortcode . ' today',
	'Use another door ' . $cptDescriptionShortcode . ' instead'
);
useArchiveSettings(
	array(
		'ravealert_archive_type' => 'cpt',
	)
);
runArchiveCron();
$cptRendered = renderArchivedPost( $cptIdentifier, 'bc-alert', array( 'Building closure', 'Use another door' ) );
assertArchiveDoesNotEmbed( 'cpt headline embed', $cptRendered, HEADLINE_EMBED_PATH . '-' . $cptIdentifier, 'Building closure' );
assertArchiveDoesNotEmbed( 'cpt description embed', $cptRendered, DESCRIPTION_EMBED_PATH . '-' . $cptIdentifier, 'Use another door' );

$ohoIdentifier = (string) ( time() . '03' );
list( $ohoHeadlineShortcode, $ohoDescriptionShortcode ) = embedShortcodesFor( $ohoIdentifier );
$GLOBALS['rave_field_writes'] = array();
writeCapFeed(
	$ohoIdentifier,
	'Network closure ' . $ohoHeadlineShortcode . ' update',
	'Classes paused ' . $ohoDescriptionShortcode . ' now'
);
useArchiveSettings(
	array(
		'ravealert_archive_type'  => 'oho',
		'ravealert_oho_news_cpt'  => 'oho_news',
		'ravealert_oho_news_term' => '1',
	)
);
runArchiveCron();
$ohoRendered = renderArchivedPost( $ohoIdentifier, 'oho_news', array( 'Network closure', 'Classes paused' ) );
assertArchiveDoesNotEmbed( 'oho headline embed', $ohoRendered, HEADLINE_EMBED_PATH . '-' . $ohoIdentifier, 'Network closure' );
assertArchiveDoesNotEmbed( 'oho description embed', $ohoRendered, DESCRIPTION_EMBED_PATH . '-' . $ohoIdentifier, 'Classes paused' );
assertSummaryIsPlainText( 'Network closure' );

$bareIdentifier = (string) ( time() . '04' );
$barePath       = BARE_HEADLINE_PATH . '-' . $bareIdentifier;
writeCapFeed(
	$bareIdentifier,
	probeBaseUrl() . $barePath,
	'This description stays plain text.'
);
useArchiveSettings(
	array(
		'ravealert_archive_type' => 'post',
		'ravealert_archive_site' => '1',
	)
);
runArchiveCron();
$bareRendered = renderArchivedPost( $bareIdentifier, 'post', array( 'plain text' ) );
assertArchiveDoesNotEmbed( 'bare headline URL', $bareRendered, $barePath, 'plain text' );

if ( array() !== $failures ) {
	fwrite( STDERR, count( $failures ) . " expectation(s) failed.\n" );
	exit( 1 );
}

fwrite( STDOUT, "All archive embed expectations passed.\n" );
exit( 0 );
