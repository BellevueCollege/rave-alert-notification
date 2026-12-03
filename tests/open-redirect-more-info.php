<?php
/**
 * Spec for the emergency-banner More Information link.
 *
 * These assertions fail while a CAP identifier can be concatenated into
 * more_info and sent to the browser as a protocol-relative URL. They pass
 * once only a numeric identifier is accepted and the href stays on the
 * college host.
 *
 * Run: php tests/open-redirect-more-info.php
 */

require __DIR__ . '/support/wordpress-stubs.php';

$wp_test_site_options['ravealert_network_settings'] = array(
	'ravealert_do_archive'   => 'false',
	'ravealert_archive_type' => 'post',
	'ravealert_archive_site' => '',
	'ravealert_xml_feedurl'  => 'cap://feed/alert.xml',
	'high_alert'             => 'false',
	'ravealert_college_openmessage' => '',
);

require dirname( __DIR__ ) . '/rave-alert-notification.php';

$failures = array();

/**
 * @param string $identifier CAP identifier element text.
 */
function test_cap_document( $identifier ) {
	$sent = '2020-01-01T00:00:00+00:00';
	$expires = '2099-01-01T00:00:00+00:00';
	Cap_Feed_Stream::$xml = '<alert>'
		. '<identifier>' . $identifier . '</identifier>'
		. '<msgType>Alert</msgType>'
		. '<sent>' . $sent . '</sent>'
		. '<info>'
		. '<event>Emergency</event>'
		. '<headline>Headline</headline>'
		. '<description>Description</description>'
		. '<severity>Extreme</severity>'
		. '<expires>' . $expires . '</expires>'
		. '</info></alert>';
}

/**
 * Store the feed through the minute cron, then read the public alerts payload.
 *
 * @param array $settings Network settings used by bc_rave_return_more_info_link().
 * @return mixed
 */
function publish_alert_and_read_api( $settings ) {
	global $bc_rave_network_settings, $wp_test_site_options;

	$settings['ravealert_xml_feedurl'] = 'cap://feed/alert.xml';
	$settings['high_alert'] = 'false';
	$settings['ravealert_college_openmessage'] = '';
	$wp_test_site_options['ravealert_network_settings'] = $settings;
	$bc_rave_network_settings = $settings;
	unset( $wp_test_site_options['bc_rave_alert'] );
	delete_transient( 'rave_alert_data' );

	bc_rave_cron();
	delete_transient( 'rave_alert_data' );
	return Rave_Alert_API::rave_check_for_alert();
}

/**
 * @param mixed  $result  Return value of rave_check_for_alert().
 * @param string $label   Case name.
 */
function assert_more_info_stays_on_college_host( $result, $label ) {
	global $failures, $wp_test_network_home;

	if ( false === $result || null === $result ) {
		return;
	}

	$more_info = '';
	if ( is_array( $result ) && isset( $result['message']['more_info'] ) ) {
		$more_info = (string) $result['message']['more_info'];
	}

	if ( '' === $more_info ) {
		return;
	}

	$college = wp_parse_url_host( $wp_test_network_home );
	$resolved = resolve_against_college( $more_info, $wp_test_network_home );
	if ( $resolved['protocol'] !== 'http:' && $resolved['protocol'] !== 'https:' ) {
		$failures[] = $label . ' more_info ' . json_encode( $more_info )
			. ' resolved to ' . $resolved['href'] . ' with protocol ' . $resolved['protocol'];
		return;
	}
	if ( $resolved['host'] !== $college ) {
		$failures[] = $label . ' more_info ' . json_encode( $more_info )
			. ' resolved to ' . $resolved['href'] . ' host ' . $resolved['host'];
	}
}

/**
 * @param string $identifier Identifier that is not a decimal id.
 * @param string $label      Case name.
 */
function assert_non_numeric_identifier_is_not_a_link( $result, $identifier, $label ) {
	global $failures;

	if ( false === $result || null === $result ) {
		return;
	}
	$more_info = '';
	if ( is_array( $result ) && isset( $result['message']['more_info'] ) ) {
		$more_info = (string) $result['message']['more_info'];
	}
	if ( '' !== $more_info ) {
		$failures[] = $label . ' built more_info ' . json_encode( $more_info )
			. ' from non-numeric identifier ' . json_encode( $identifier );
	}
}

/**
 * Host of an absolute college URL, without the port.
 *
 * @param string $absolute_url Absolute URL.
 * @return string
 */
function wp_parse_url_host( $absolute_url ) {
	$parts = parse_url( $absolute_url );
	return isset( $parts['host'] ) ? $parts['host'] : '';
}

/**
 * Resolve href the way the WHATWG URL parser does for an http(s) document.
 * Chrome and Node both send a leading double slash to another host. This
 * helper is only the PHP-side oracle; tests/client-more-info-link.mjs checks
 * the same strings in Chrome.
 *
 * @param string $href     Candidate more_info value.
 * @param string $base_url Document URL.
 * @return array{href:string,host:string,protocol:string}
 */
function resolve_against_college( $href, $base_url ) {
	$script = tempnam( sys_get_temp_dir(), 'url-resolve-' );
	file_put_contents(
		$script,
		'const href = process.argv[2]; const base = process.argv[3];'
		. 'const url = new URL(href, base);'
		. 'process.stdout.write(JSON.stringify({href:url.href,host:url.host,protocol:url.protocol}));'
	);
	$output = shell_exec(
		'node ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $href ) . ' ' . escapeshellarg( $base_url )
	);
	unlink( $script );
	$decoded = json_decode( (string) $output, true );
	if ( ! is_array( $decoded ) ) {
		return array(
			'href'     => (string) $output,
			'host'     => '',
			'protocol' => '',
		);
	}
	return $decoded;
}

global $wp_test_blog_paths;

$archive_off = array(
	'ravealert_do_archive'   => 'false',
	'ravealert_archive_type' => 'post',
	'ravealert_archive_site' => '',
);

$root_archive = array(
	'ravealert_do_archive'   => 'true',
	'ravealert_archive_type' => 'post',
	'ravealert_archive_site' => '1',
);
$wp_test_blog_paths['1'] = '/';

$cpt_archive = array(
	'ravealert_do_archive'   => 'true',
	'ravealert_archive_type' => 'cpt',
	'ravealert_archive_site' => '',
);

$oho_archive = array(
	'ravealert_do_archive'   => 'true',
	'ravealert_archive_type' => 'oho',
	'ravealert_archive_site' => '',
);

$malicious_identifiers = array(
	'/evil.example',
	'\\evil.example',
	'//evil.example',
	'evil.example',
	'https://evil.example/phish',
	'134744072/../../evil.example',
);

foreach ( array(
	'archive-off' => $archive_off,
	'archive-root-path' => $root_archive,
	'archive-cpt' => $cpt_archive,
	'archive-oho' => $oho_archive,
) as $mode => $settings ) {
	foreach ( $malicious_identifiers as $identifier ) {
		test_cap_document( $identifier );
		$result = publish_alert_and_read_api( $settings );
		$label = $mode . ' identifier ' . json_encode( $identifier );
		assert_non_numeric_identifier_is_not_a_link( $result, $identifier, $label );
		assert_more_info_stays_on_college_host( $result, $label );
	}
}

$numeric_cases = array(
	array( 'archive-off numeric', $archive_off, '1671661419000' ),
	array( 'archive-root numeric decimal-looking id', $root_archive, '134744072' ),
	array( 'archive-cpt numeric', $cpt_archive, '42' ),
	array( 'archive-oho numeric', $oho_archive, '42' ),
);

foreach ( $numeric_cases as $case ) {
	test_cap_document( $case[2] );
	$result = publish_alert_and_read_api( $case[1] );
	if ( ! is_array( $result ) || empty( $result['message']['more_info'] ) ) {
		$failures[] = $case[0] . ' removed the More Information link for a numeric identifier';
		continue;
	}
	assert_more_info_stays_on_college_host( $result, $case[0] );
}

if ( array() !== $failures ) {
	fwrite( STDERR, "FAIL open redirect more_info\n" );
	foreach ( $failures as $failure ) {
		fwrite( STDERR, ' - ' . $failure . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, "PASS open redirect more_info\n" );
exit( 0 );
