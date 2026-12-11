<?php
/**
 * Plugin Name: Devenia MCP Updater
 * Plugin URI: https://devenia.com
 * Description: Verified updates for Devenia plugins through WordPress, with automatic updates controlled by the site owner.
 * Version: 0.1.26
 * Author: basicus
 * Author URI: https://profiles.wordpress.org/basicus/
 * License: GPL-2.0+
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * Update URI: https://downloads.devenia.com/devenia-mcp-manifest.json
 *
 * @package Devenia_MCP_Updater
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/private-channel.php';

define( 'DEVENIA_MCP_UPDATER_VERSION', '0.1.26' );
define( 'DEVENIA_MCP_UPDATER_MANIFEST_URL', 'https://downloads.devenia.com/devenia-mcp-manifest.json' );
define( 'DEVENIA_MCP_UPDATER_TRANSIENT', 'devenia_mcp_updater_manifest_v2' );
if ( ! defined( 'DEVENIA_MCP_UPDATER_MANIFEST_PUBLIC_KEY' ) ) {
	define( 'DEVENIA_MCP_UPDATER_MANIFEST_PUBLIC_KEY', 'WIinfFgjeRtcWHSZavh6hQ2MfcUPKkuT9wCuyhuKbqg=' );
}
if ( ! defined( 'DEVENIA_MCP_UPDATER_MANIFEST_KEY_ID' ) ) {
	define( 'DEVENIA_MCP_UPDATER_MANIFEST_KEY_ID', '9735a17d2469b4c4' );
}
define( 'DEVENIA_MCP_UPDATER_STATUS_OPTION', 'devenia_mcp_updater_status' );
define( 'DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPTS_OPTION', 'devenia_mcp_updater_rollout_receipts' );
define( 'DEVENIA_MCP_UPDATER_ROLLOUT_PENDING_PREFIX', 'devenia_mcp_updater_rollout_pending_' );
define( 'DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPT_PREFIX', 'devenia_mcp_updater_rollout_receipt_' );
define( 'DEVENIA_MCP_UPDATER_LEGACY_RECONCILE_TRANSIENT', 'devenia_mcp_updater_legacy_reconcile_v1' );
define( 'DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_OPTION', 'devenia_mcp_updater_receipt_migration_v1' );
define( 'DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_LOCK_OPTION', 'devenia_mcp_updater_receipt_migration_lock_v1' );
define( 'DEVENIA_MCP_UPDATER_UPLOAD_GATE_RETIREMENT_OPTION', 'devenia_mcp_updater_upload_gate_retirement_v1' );

/** @var string[] Managed plugin files awaiting request-terminal rollout evidence. */
$GLOBALS['devenia_mcp_updater_rollout_changed'] = array();
$GLOBALS['devenia_mcp_updater_rollout_terminal_candidates'] = array();
$GLOBALS['devenia_mcp_updater_pending_upload_entry'] = null;
$GLOBALS['devenia_mcp_updater_rollback_in_progress'] = false;

/** One request-owned key prevents predecessor/successor pending replacement. */
function devenia_mcp_updater_rollout_pending_key( string $rollout_id ): string {
	return DEVENIA_MCP_UPDATER_ROLLOUT_PENDING_PREFIX . hash( 'sha256', $rollout_id );
}

/** One immutable terminal key makes the shared receipt list a read model only. */
function devenia_mcp_updater_rollout_receipt_key( string $rollout_id ): string {
	return DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPT_PREFIX . hash( 'sha256', $rollout_id );
}

/**
 * Fetch and cache the private MCP manifest.
 *
 * @param bool $force_refresh Whether to bypass the transient cache.
 * @return array<string,mixed>|WP_Error
 */
function devenia_mcp_updater_get_manifest( bool $force_refresh = false ) {
	if ( ! $force_refresh ) {
		$cached = get_site_transient( DEVENIA_MCP_UPDATER_TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
	}

	$response = wp_remote_get(
		DEVENIA_MCP_UPDATER_MANIFEST_URL,
		array(
			'timeout' => 15,
			'headers' => array(
				'Accept' => 'application/json',
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		devenia_mcp_updater_record_status( 'manifest_error', $response->get_error_message() );
		return $response;
	}

	$status = wp_remote_retrieve_response_code( $response );
	if ( 200 !== $status ) {
		$error = new WP_Error( 'devenia_mcp_manifest_http_error', 'Manifest request failed.', array( 'status' => $status ) );
		devenia_mcp_updater_record_status( 'manifest_error', 'Manifest request returned HTTP ' . $status );
		return $error;
	}

	$envelope = json_decode( wp_remote_retrieve_body( $response ), true );
	$manifest = devenia_mcp_updater_verified_manifest_payload( $envelope );
	if ( is_wp_error( $manifest ) ) {
		$error = $manifest;
		devenia_mcp_updater_record_status( 'manifest_error', $error->get_error_message() );
		return $error;
	}

	set_site_transient( DEVENIA_MCP_UPDATER_TRANSIENT, $manifest, 30 * MINUTE_IN_SECONDS );
	return $manifest;
}

/** Verify the signed manifest envelope and return only its authenticated payload. */
function devenia_mcp_updater_verified_manifest_payload( $envelope, string $public_key_base64 = DEVENIA_MCP_UPDATER_MANIFEST_PUBLIC_KEY ) {
	if (
		! is_array( $envelope )
		|| 2 !== (int) ( $envelope['schemaVersion'] ?? 0 )
		|| 'Ed25519' !== (string) ( $envelope['signature']['algorithm'] ?? '' )
		|| DEVENIA_MCP_UPDATER_MANIFEST_KEY_ID !== (string) ( $envelope['signature']['keyId'] ?? '' )
		|| ! is_string( $envelope['signedPayload'] ?? null )
		|| ! is_string( $envelope['signature']['value'] ?? null )
		|| ! function_exists( 'sodium_crypto_sign_verify_detached' )
	) {
		return new WP_Error( 'devenia_mcp_manifest_signature_invalid', 'Manifest signature envelope is invalid.' );
	}
	$payload_bytes = base64_decode( $envelope['signedPayload'], true );
	$signature     = base64_decode( $envelope['signature']['value'], true );
	$public_key    = base64_decode( $public_key_base64, true );
	if ( false === $payload_bytes || false === $signature || false === $public_key || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
		return new WP_Error( 'devenia_mcp_manifest_signature_invalid', 'Manifest signature material is invalid.' );
	}
	if ( ! sodium_crypto_sign_verify_detached( $signature, $payload_bytes, $public_key ) ) {
		return new WP_Error( 'devenia_mcp_manifest_signature_invalid', 'Manifest signature verification failed.' );
	}
	$payload = json_decode( $payload_bytes, true );
	if ( ! is_array( $payload ) || ! isset( $payload['plugins'] ) || ! is_array( $payload['plugins'] ) ) {
		return new WP_Error( 'devenia_mcp_manifest_invalid', 'Authenticated manifest payload is invalid.' );
	}
	return $payload;
}

/**
 * Store a compact update status record.
 *
 * @param string $state   Status state.
 * @param string $message Human-readable message.
 * @param array  $extra   Extra status data.
 * @return void
 */
function devenia_mcp_updater_record_status( string $state, string $message, array $extra = array() ): void {
	update_option(
		DEVENIA_MCP_UPDATER_STATUS_OPTION,
		array_merge(
			array(
				'state'      => $state,
				'message'    => $message,
				'checked_at' => gmdate( 'c' ),
				'version'    => DEVENIA_MCP_UPDATER_VERSION,
			),
			$extra
		),
		false
	);
}

/**
 * Check whether a manifest package URL belongs to the Devenia package channel.
 *
 * @param string $package Package URL.
 * @return bool
 */
function devenia_mcp_updater_is_allowed_package_url( string $package ): bool {
	$host = wp_parse_url( $package, PHP_URL_HOST );
	$path = wp_parse_url( $package, PHP_URL_PATH );

	if ( ! is_string( $host ) || ! is_string( $path ) || '.zip' !== substr( $path, -4 ) ) {
		return false;
	}

	return 'downloads.devenia.com' === $host && 1 === preg_match( '#^/(?:artifacts/[a-z0-9-]+/[a-f0-9]{64}/)?[A-Za-z0-9._-]+\.zip$#', $path );
}

/**
 * Normalize a plugin manifest entry.
 *
 * @param mixed $entry Raw manifest entry.
 * @param bool  $private Whether this entry came from site-authorized private delivery.
 * @return array<string,mixed>|null
 */
function devenia_mcp_updater_normalize_entry( $entry, bool $private = false ): ?array {
	if ( ! is_array( $entry ) ) {
		return null;
	}

	$slug    = isset( $entry['slug'] ) ? sanitize_key( (string) $entry['slug'] ) : '';
	$file    = isset( $entry['file'] ) ? sanitize_text_field( (string) $entry['file'] ) : '';
	$version = isset( $entry['version'] ) ? sanitize_text_field( (string) $entry['version'] ) : '';
	$package = isset( $entry['package'] ) ? esc_url_raw( (string) $entry['package'] ) : '';
	$sha256  = isset( $entry['sha256'] ) ? strtolower( preg_replace( '/[^a-f0-9]/', '', (string) $entry['sha256'] ) ) : '';

	if ( '' === $slug || '' === $file || '' === $version || '' === $package || 64 !== strlen( $sha256 ) ) {
		return null;
	}

	if ( ! $private && ! devenia_mcp_updater_is_allowed_package_url( $package ) ) {
		return null;
	}
	$expected_package = $private ? devenia_mcp_updater_private_package_url( $slug, $sha256 ) : sprintf( 'https://downloads.devenia.com/artifacts/%1$s/%2$s/%1$s.zip', $slug, $sha256 );
	if ( ! hash_equals( $expected_package, $package ) || 0 !== strpos( $file, $slug . '/' ) ) {
		return null;
	}

	$plugin_check = isset( $entry['pluginCheck'] ) && is_array( $entry['pluginCheck'] ) ? $entry['pluginCheck'] : array();
	$release_identity = isset( $entry['releaseIdentity'] ) && is_array( $entry['releaseIdentity'] ) ? $entry['releaseIdentity'] : array();
	$fingerprint = isset( $plugin_check['verificationFingerprint'] ) && is_array( $plugin_check['verificationFingerprint'] ) ? $plugin_check['verificationFingerprint'] : array();
	$strict_quality = 'strict-zero-finding' === (string) ( $plugin_check['qualityDecision'] ?? '' )
		&& 0 === (int) ( $plugin_check['errorCount'] ?? -1 )
		&& 0 === (int) ( $plugin_check['warningCount'] ?? -1 )
		&& empty( $plugin_check['policyException'] )
		&& 'wp-plugin-check-exit-zero-strict-json-or-native-empty-v1' === (string) ( $plugin_check['gateEvidence'] ?? '' );
	$exception_quality = 'approved-policy-exception' === (string) ( $plugin_check['qualityDecision'] ?? '' )
		&& devenia_mcp_updater_is_exact_quality_exception( $slug, $plugin_check, $private );
	if (
		'passed' !== ( $plugin_check['status'] ?? '' ) ||
		$sha256 !== strtolower( (string) ( $plugin_check['sha256'] ?? '' ) ) ||
		( ! $strict_quality && ! $exception_quality ) ||
		$sha256 !== strtolower( (string) ( $fingerprint['packageSha256'] ?? '' ) ) ||
		$version !== (string) ( $fingerprint['pluginVersion'] ?? '' ) ||
		! devenia_mcp_updater_fingerprint_is_valid( $fingerprint ) ||
		$sha256 !== strtolower( (string) ( $release_identity['sha256'] ?? '' ) ) ||
		$version !== (string) ( $release_identity['version'] ?? '' ) ||
		$file !== (string) ( $release_identity['mainFile'] ?? '' )
		|| $slug !== (string) ( $release_identity['slug'] ?? '' )
		|| ! devenia_mcp_updater_release_identity_provenance_is_valid( $release_identity )
	) {
		return null;
	}

	$entry['file']    = $file;
	$entry['version'] = $version;
	$entry['package'] = $package;
	$entry['sha256']  = $sha256;
	$entry['name']    = isset( $entry['name'] ) ? sanitize_text_field( (string) $entry['name'] ) : $file;

	return $entry;
}

/** Validate the signed receipt for a centrally approved Plugin Check exception. */
function devenia_mcp_updater_is_exact_quality_exception( string $slug, array $plugin_check, bool $private ): bool {
	$exception = $plugin_check['policyException'] ?? null;
	if ( ! is_array( $exception ) ) {
		return false;
	}

	if ( 'wp-plugin-check-exit-zero-approved-private-avtale-v1' === ( $plugin_check['gateEvidence'] ?? null ) ) {
		// The signed release gate has already matched every approved finding to this ZIP.
		$warnings = $plugin_check['warningCount'] ?? null;
		$errors   = $plugin_check['errorCount'] ?? null;
		return $private
			&& 'document-expiry-reminder' === $slug
			&& 3 === count( $exception )
			&& 'private-avtale-reviewed-findings' === ( $exception['status'] ?? null )
			&& is_int( $warnings ) && $warnings > 0
			&& $warnings === ( $exception['approvedWarningCount'] ?? null )
			&& in_array( $errors, array( 0, 1 ), true )
			&& $errors === ( $exception['approvedUpdateHeaderErrorCount'] ?? null );
	}

	$devenia_update_gate = 'wp-plugin-check-exit-zero-approved-devenia-update-v1' === ( $plugin_check['gateEvidence'] ?? null );
	$private_header = 'private-update-uri-protection' === ( $exception['status'] ?? null );
	$errors = $plugin_check['errorCount'] ?? null;
	$warnings = $plugin_check['warningCount'] ?? null;

	$approved = array(
		'static-publication' => array(
			'status' => 'atomic-database-waived',
			'reason' => 'Accepted atomic database exception: native option-row locks, durable event inventory, and cleanup require fresh database reads or conditional writes. Preserve these operations after native SEO and isolated checkpoint-concurrency tests pass; no other warning is accepted.',
			'allowedCodes' => array( 'WordPress.DB.DirectDatabaseQuery.DirectQuery', 'WordPress.DB.DirectDatabaseQuery.NoCaching' ),
			'requiredDetected' => array( 'Use of a direct database call is discouraged.', 'Direct database call without caching detected.' ),
		),
		'devenia-mcp-updater' => array(
			'status' => 'private-infrastructure-waived',
			'reason' => 'This bootstrap plugin owns the authenticated private updater channel and is intentionally not a WordPress.org-hosted updater.',
			'allowedCodes' => array( 'plugin_updater_detected', 'update_modification_detected' ),
			'requiredDetected' => array( 'site_transient_update_plugins', 'auto_update_plugin', 'pre_set_site_transient_update_plugins' ),
		),
		'mcp-expose-abilities' => array(
			'status' => 'plugin-management-waived',
			'reason' => 'This authenticated MCP plugin intentionally exposes policy-gated plugin installation operations outside WordPress.org distribution.',
			'allowedCodes' => array( 'PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite' ),
			'requiredDetected' => array( 'unzip_file', 'copy_dir', 'WP_PLUGIN_DIR' ),
		),
		'mcp-adapter' => array(
			'status' => 'upstream-release-metadata',
			'reason' => 'The upstream MCP Adapter 0.6.1 release has exactly two non-code Plugin Check metadata findings; its executable checks produced no errors.',
			'allowedCodes' => array( 'outdated_tested_upto_header', 'readme_reserved_contributors' ),
			'requiredDetected' => array( 'Tested up to: 7.0', 'wordpressdotorg' ),
		),
	);

	if ( 'devenia-mcp-updater' === $slug ) {
		if ( ! $devenia_update_gate || ! is_int( $errors ) || ! is_int( $warnings )
			|| $errors < 0 || $errors > 2 || $warnings < 0 || $warnings > 3 || 0 === ( $errors + $warnings ) ) {
			return false;
		}
		$descriptor = $approved[ $slug ];
	} elseif ( $private_header ) {
		if ( ! $private || ! $devenia_update_gate || 1 !== $errors || 0 !== $warnings ) {
			return false;
		}
		$descriptor = array(
			'status' => 'private-update-uri-protection',
			'reason' => 'WordPress Core update protection for a plugin delivered through the private Devenia Update channel.',
			'allowedCodes' => array( 'plugin_updater_detected' ),
			'requiredDetected' => array( 'Use of the Update URI header is not allowed in plugins hosted on WordPress.org.' ),
		);
	} else {
		if ( $devenia_update_gate || ! isset( $approved[ $slug ] )
			|| ( 'static-publication' === $slug && 0 !== (int) ( $errors ?? -1 ) ) ) {
			return false;
		}
		$descriptor = $approved[ $slug ];
	}

	if ( $devenia_update_gate && count( $exception ) !== count( $descriptor ) ) {
		return false;
	}
	foreach ( $descriptor as $key => $expected ) {
		$actual = $exception[ $key ] ?? null;
		if ( is_array( $expected ) ) {
			if ( $devenia_update_gate && ( ! is_array( $actual ) || array_values( $actual ) !== $actual ) ) {
				return false;
			}
			$actual = is_array( $actual ) ? array_values( $actual ) : array();
			sort( $actual );
			sort( $expected );
		}
		if ( $actual !== $expected ) {
			return false;
		}
	}
	return true;
}

/** Validate an authenticated adapter-specific source identity. */
function devenia_mcp_updater_release_identity_source_is_valid( array $source, int $schema_version ): bool {
	$adapter = (string) ( $source['adapter'] ?? '' );
	if ( 'wordpress-org-svn' === $adapter ) {
		$source_keys = array_keys( $source );
		sort( $source_keys );
		return ( 3 !== $schema_version || array( 'adapter', 'revision', 'url' ) === $source_keys )
			&& 1 === preg_match( '#^https://plugins\.svn\.wordpress\.org/[a-z0-9-]+/(?:trunk|tags/[^/]+)$#', (string) ( $source['url'] ?? '' ) )
			&& 1 === preg_match( '/^[1-9][0-9]*$/', (string) ( $source['revision'] ?? '' ) );
	}
	if ( 'local-filesystem' === $adapter ) {
		$source_keys = array_keys( $source );
		sort( $source_keys );
		return ( 3 !== $schema_version || array( 'adapter', 'snapshotSha256' ) === $source_keys )
			&& 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $source['snapshotSha256'] ?? '' ) );
	}
	if ( 'git' !== $adapter ) {
		return false;
	}
	if ( 3 === $schema_version ) {
		$source_keys = array_keys( $source );
		sort( $source_keys );
		if ( array( 'adapter', 'commit', 'path', 'tree' ) !== $source_keys ) {
			return false;
		}
	}
	$path         = (string) ( $source['path'] ?? '' );
	$legacy_remote = $source['remote'] ?? null;
	$remote_valid = 2 === $schema_version
		? is_string( $legacy_remote ) && '' !== $legacy_remote
		: 3 === $schema_version && ! array_key_exists( 'remote', $source );
	return $remote_valid
		&& 1 === preg_match( '/^[a-f0-9]{40,64}$/', (string) ( $source['commit'] ?? '' ) )
		&& 1 === preg_match( '/^[a-f0-9]{40,64}$/', (string) ( $source['tree'] ?? '' ) )
		&& 1 === preg_match( '#^(?!/)(?!.*(?:^|/)\.\.(?:/|$))(?!.*\\\\)[^:\x00]+$#', $path );
}

/** Read only exact identities already present in the signed pre-schema-3 manifest. */
function devenia_mcp_updater_legacy_release_identity_is_readable( array $identity ): bool {
	$historical_digests = array(
		'08226e0220c150c4f9eeeedcba42e40772fd51e9d7027de66d9c1350f92a09cf',
		'c01857481271ca3d753641c32a0966efeb8353d6949835c0e7f329a0078e806f',
		'3a521584104ba061e1e45e3828d299d3eb12fed0efc87d9bca76f2e68eb04896',
		'29ce781d647af803c021ccd1eeb084708e818fc09f12c0f58e7c0b8288ee6c9c',
		'fb25062cd8816a102e04126d63ea79c6d9676c45aac53953a18004ac02c8ba7a',
		'4591bd1d3b2522155e123029d4b3d13f7fc230011335a42faec33c270f7e336c',
		'25a8891cf47950630ca032da3176911e88d39d9f973fd17a95e4e92ce2e0b3a0',
		'fe9aaf7f29479e4a1d7e1b00b607e423c2e124c966e04664f763ea1cd72d790a',
		'3ec8d28035d60b0371777aba30bd948a49ce0074e460660a6e33cf63a747d40e',
		'00d180c72fa09d02716df4f74c0516c53dfcb38f75811ce3080ed0781e8ad94a',
		'a039fc59ecc51aa898f0ccfdf6cd77a8942f12028e931e92afaf4b27b094a25d',
		'a02cf62c7586a8cb13bdd47bff504d8b4045db5b023a1da0c694899f4fc7d1d2',
		'e8810b1df39deeb46bc2327a3f4cfad7d311ddd2555c19d39f38671a220fce53',
		'f2c4942e915746fb26b284b005b0a1cf005fe40713e8a186130368ec94d7ceff',
		'34c0254774c9c886c6373fdc9ea616176196c348238fdb64bc974a6e86610e1e',
		'3dc3362a50e9fdc74033d2765e6fa1f329dd092827b76dfcb87fdc72e7166a1e',
		'6e49b41fb0fc0fa31a836c14d4c58e44f599ad78b8979dafb2279b569e3baffe',
		'c10c174a02e6c2d11fa3b276e39e45ea05193db7f0c29ecf9a7b280192289e2f',
		'35c3462d220213fd1beb3b4cf7863154ad6426fdb7cf6153952412e8f76ebffb',
		'ca60db62f63f6876ee414005f4ce838c9c52fb564bb1605d4f1d1a7c0ed0edf5',
		'5f69b1d70938b0746e1ada46e6d4b7ea86f55402e88d1a3524fb6a3d54b7b361',
		'1a7e23d65432753473e9e77bb44050d1b26e491d13b1af49276f4a15f3da3c59',
		'bb9d764986565bfcfdd286880919282a0963613f91e0cfc7c41edff30905e7f7',
	);
	$digest = hash( 'sha256', (string) wp_json_encode( $identity, JSON_UNESCAPED_SLASHES ) );
	if ( in_array( $digest, $historical_digests, true ) ) {
		return true;
	}
	return false;
}

/** Validate authenticated release-source and member-manifest provenance fields. */
function devenia_mcp_updater_release_identity_provenance_is_valid( array $identity ): bool {
	if ( ! is_int( $identity['schemaVersion'] ?? null ) ) {
		return false;
	}
	$schema_version = $identity['schemaVersion'];
	$repository     = is_array( $identity['repository'] ?? null ) ? $identity['repository'] : array();
	$source         = is_array( $identity['source'] ?? null ) ? $identity['source'] : array();
	if ( 1 === $schema_version ) {
		if ( ! is_string( $repository['remote'] ?? null )
			|| '' === $repository['remote']
			|| 1 !== preg_match( '/^[a-f0-9]{40,64}$/', (string) ( $repository['commit'] ?? '' ) )
			|| 1 !== preg_match( '/^[a-f0-9]{40,64}$/', (string) ( $repository['tree'] ?? '' ) ) ) {
			return false;
		}
	} elseif ( 2 === $schema_version || 3 === $schema_version ) {
		if ( ! devenia_mcp_updater_release_identity_source_is_valid( $source, $schema_version ) ) {
			return false;
		}
	} else {
		return false;
	}
	$members = $identity['members'] ?? null;
	if ( ! is_array( $members ) || array() === $members || 1 !== preg_match( '/^[a-f0-9]{64}$/', (string) ( $identity['membersSha256'] ?? '' ) ) ) {
		return false;
	}
	foreach ( $members as $member ) {
		if ( ! is_array( $member ) || '' === (string) ( $member['path'] ?? '' ) || 0 > (int) ( $member['size'] ?? -1 ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', (string) ( $member['sha256'] ?? '' ) ) ) {
			return false;
		}
	}
	$canonical = (string) wp_json_encode( array_values( $members ), JSON_UNESCAPED_SLASHES );
	$members_sha256 = (string) $identity['membersSha256'];
	if ( ! hash_equals( hash( 'sha256', $canonical ), $members_sha256 ) ) {
		return false;
	}
	if ( 'local-filesystem' === (string) ( $source['adapter'] ?? '' ) && ! hash_equals( $members_sha256, (string) ( $source['snapshotSha256'] ?? '' ) ) ) {
		return false;
	}
	return 3 === $schema_version || devenia_mcp_updater_legacy_release_identity_is_readable( $identity );
}

/** Validate the complete canonical Plugin Check runtime fingerprint. */
function devenia_mcp_updater_fingerprint_is_valid( array $fingerprint ): bool {
	foreach ( array( 'packageSha256', 'pluginVersion', 'pluginCheckVersion', 'wordpressVersion', 'phpVersion', 'digest' ) as $key ) {
		if ( '' === (string) ( $fingerprint[ $key ] ?? '' ) ) {
			return false;
		}
	}
	if ( 1 !== (int) ( $fingerprint['schemaVersion'] ?? 0 ) || ! is_array( $fingerprint['policy'] ?? null ) ) {
		return false;
	}
	$actual = strtolower( (string) $fingerprint['digest'] );
	unset( $fingerprint['digest'] );
	$canonicalize = static function ( $value ) use ( &$canonicalize ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = $canonicalize( $item );
		}
		return $value;
	};
	$expected = hash( 'sha256', (string) wp_json_encode( $canonicalize( $fingerprint ), JSON_UNESCAPED_SLASHES ) );
	return hash_equals( $expected, $actual );
}

/**
 * Return manifest plugins indexed by plugin file.
 *
 * @param bool $force_refresh Whether to bypass the transient cache.
 * @return array<string,array<string,mixed>>
 */
function devenia_mcp_updater_manifest_plugins( bool $force_refresh = false ): array {
	$manifest = devenia_mcp_updater_get_manifest( $force_refresh );
	if ( is_wp_error( $manifest ) ) {
		$manifest = array( 'plugins' => array() );
	}

	$private_files = devenia_mcp_updater_private_scope()['files'] ?? array();
	$plugins = array();
	$slugs = array();
	$packages = array();
	foreach ( $manifest['plugins'] as $entry ) {
		$normalized = devenia_mcp_updater_normalize_entry( $entry );
		if ( null !== $normalized && ! in_array( $normalized['file'], $private_files, true ) ) {
			$slug = (string) $normalized['slug'];
			$package = (string) $normalized['package'];
			if ( isset( $plugins[ $normalized['file'] ] ) || isset( $slugs[ $slug ] ) || isset( $packages[ $package ] ) ) {
				return array();
			}
			$plugins[ $normalized['file'] ] = $normalized;
			$slugs[ $slug ] = true;
			$packages[ $package ] = true;
		}
	}

	foreach ( devenia_mcp_updater_private_plugins() as $file => $entry ) {
		if ( ! isset( $plugins[ $file ] ) && ! isset( $slugs[ $entry['slug'] ] ) ) {
			$plugins[ $file ] = $entry;
		}
	}
	return $plugins;
}

/**
 * Allow MCP Expose to update an exact manifest-gated package.
 *
 * MCP Expose owns only the neutral policy seam. This private updater Adapter
 * owns manifest, package, version, and update-offer identity.
 *
 * @param bool   $allowed     Existing policy decision.
 * @param string $plugin_file Canonical plugin file.
 */
function devenia_mcp_updater_allow_mcp_expose_plugin_update( bool $allowed, string $plugin_file ): bool {
	if ( $allowed ) {
		return true;
	}

	$manifest_plugins = devenia_mcp_updater_manifest_plugins( true );
	if ( ! isset( $manifest_plugins[ $plugin_file ] ) || ! is_array( $manifest_plugins[ $plugin_file ] ) ) {
		return false;
	}

	$manifest_entry = $manifest_plugins[ $plugin_file ];
	if ( empty( $manifest_entry['autoUpdate'] ) ) {
		return false;
	}

	$manifest_package = (string) ( $manifest_entry['package'] ?? '' );
	$manifest_version = (string) ( $manifest_entry['version'] ?? '' );
	if ( '' === $manifest_package || '' === $manifest_version ) {
		return false;
	}

	wp_clean_plugins_cache( true );
	wp_update_plugins();
	$updates = get_site_transient( 'update_plugins' );
	if ( ! is_object( $updates ) || empty( $updates->response ) || ! is_array( $updates->response ) || ! isset( $updates->response[ $plugin_file ] ) ) {
		return false;
	}

	$update_item = $updates->response[ $plugin_file ];
	return hash_equals( $manifest_package, (string) ( $update_item->package ?? '' ) )
		&& hash_equals( $manifest_version, (string) ( $update_item->new_version ?? '' ) );
}
add_filter( 'mcp_expose_plugin_update_allowed_by_policy', 'devenia_mcp_updater_allow_mcp_expose_plugin_update', 10, 2 );

/**
 * Allow exact signed uploads and exact retired-gate cleanup through MCP Expose.
 *
 * MCP Expose owns the neutral plugin-upload Interface. This updater Adapter
 * owns the authenticated Devenia package decision and the later hash check.
 *
 * @param bool                $allowed      Existing policy decision.
 * @param string              $ability_name Ability name currently being checked.
 * @param array<string,mixed> $input        Ability input.
 */
function devenia_mcp_updater_allow_mcp_expose_plugin_code_write( bool $allowed, string $ability_name, array $input ): bool {
	$GLOBALS['devenia_mcp_updater_pending_upload_entry'] = null;

	if ( $allowed ) {
		return true;
	}

	if ( 'plugins/delete' === $ability_name ) {
		return 'devenia-mcp-downloads-upload-gate/devenia-mcp-downloads-upload-gate.php' === (string) ( $input['plugin'] ?? '' );
	}

	if ( 'plugins/upload' !== $ability_name || ! isset( $input['url'] ) || ! is_string( $input['url'] ) ) {
		return false;
	}

	$package = $input['url'];
	foreach ( devenia_mcp_updater_manifest_plugins( true ) as $entry ) {
		if ( empty( $entry['autoUpdate'] ) ) {
			continue;
		}

		$manifest_package = (string) ( $entry['package'] ?? '' );
		if ( '' !== $manifest_package && hash_equals( $manifest_package, $package ) ) {
			$GLOBALS['devenia_mcp_updater_pending_upload_entry'] = $entry;
			return true;
		}
	}

	return false;
}
add_filter( 'mcp_expose_enable_plugin_code_write_ability', 'devenia_mcp_updater_allow_mcp_expose_plugin_code_write', 10, 3 );

/**
 * Load WordPress plugin-management helpers when they are not already loaded.
 *
 * @return void
 */
function devenia_mcp_updater_require_plugin_helpers(): void {
	if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'is_plugin_active' ) || ! function_exists( 'activate_plugin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( ! function_exists( 'delete_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
}

/**
 * Deactivate the superseded upload gate before control-plane deletion.
 *
 * The updater now owns the same MCP policy seam with signed manifest and hash
 * authority. Removing the old callbacks also closes their weaker root-URL
 * rule for the current request before the plugin files are deleted.
 *
 * @return array<string,mixed>
 */
function devenia_mcp_updater_retire_downloads_upload_gate(): array {
	$plugin_file = 'devenia-mcp-downloads-upload-gate/devenia-mcp-downloads-upload-gate.php';

	remove_filter( 'mcp_expose_enable_plugin_code_writes', 'devenia_mcp_downloads_upload_gate_filter_code_writes', 10 );
	remove_filter( 'mcp_expose_enable_plugin_code_write_ability', 'devenia_mcp_downloads_upload_gate_filter_code_write_ability', 10 );

	devenia_mcp_updater_require_plugin_helpers();
	$installed = get_plugins();
	if ( ! isset( $installed[ $plugin_file ] ) ) {
		return array(
			'checked' => true,
			'installed' => false,
			'prepared' => true,
			'errors'  => array(),
		);
	}

	$network_active = is_multisite() && is_plugin_active_for_network( $plugin_file );
	if ( is_plugin_active( $plugin_file ) || $network_active ) {
		deactivate_plugins( $plugin_file, true, $network_active );
	}

	if ( is_plugin_active( $plugin_file ) || ( is_multisite() && is_plugin_active_for_network( $plugin_file ) ) ) {
		return array(
			'checked' => true,
			'installed' => true,
			'prepared' => false,
			'errors'  => array( 'The superseded upload gate remained active after deactivation.' ),
		);
	}

	return array(
		'checked' => true,
		'installed' => true,
		'prepared' => true,
		'errors'  => array(),
	);
}

/** Retire the old upload-gate plugin once, with a terminal local result. */
function devenia_mcp_updater_maybe_retire_downloads_upload_gate(): void {
	$state = get_option( DEVENIA_MCP_UPDATER_UPLOAD_GATE_RETIREMENT_OPTION, array() );
	if ( is_array( $state ) && in_array( $state['status'] ?? '', array( 'complete', 'blocked' ), true ) ) {
		return;
	}

	$result = devenia_mcp_updater_retire_downloads_upload_gate();
	$errors = is_array( $result['errors'] ?? null ) ? $result['errors'] : array( 'Upload-gate retirement returned an invalid result.' );
	$status = array() !== $errors ? 'blocked' : ( empty( $result['installed'] ) ? 'complete' : 'awaiting_control_plane_cleanup' );
	$state  = array(
		'status'       => $status,
		'installed'    => ! empty( $result['installed'] ),
		'prepared'     => ! empty( $result['prepared'] ),
		'errors'       => $errors,
		'checked_at'   => gmdate( 'c' ),
		'version'      => DEVENIA_MCP_UPDATER_VERSION,
	);
	if ( in_array( $status, array( 'complete', 'blocked' ), true ) ) {
		$state['completed_at'] = $state['checked_at'];
	}
	update_option( DEVENIA_MCP_UPDATER_UPLOAD_GATE_RETIREMENT_OPTION, $state, false );

	if ( 'blocked' === $status ) {
		devenia_mcp_updater_record_status( 'upload_gate_retirement_blocked', implode( ' ', $errors ), array( 'retirement' => $state ) );
	} elseif ( 'complete' === $status ) {
		devenia_mcp_updater_record_status( 'upload_gate_retired', 'The superseded standalone upload gate was removed.', array( 'retirement' => $state ) );
	}
}
add_action( 'plugins_loaded', 'devenia_mcp_updater_maybe_retire_downloads_upload_gate', PHP_INT_MAX );

/**
 * Find stale duplicate folders for manifest-managed plugins.
 *
 * A stale duplicate is a plugin installed in a folder like `slug-master` with
 * the same main plugin filename as the canonical manifest entry. The updater
 * never treats arbitrary plugin folders as stale.
 *
 * @param array<string,array<string,string>> $installed Installed plugins from get_plugins().
 * @param array<string,array<string,mixed>>  $manifest_plugins Manifest plugins indexed by canonical plugin file.
 * @return array<int,array<string,string>>
 */
function devenia_mcp_updater_find_legacy_duplicates( array $installed, array $manifest_plugins ): array {
	$duplicates = array();

	foreach ( $manifest_plugins as $canonical_file => $entry ) {
		if ( ! isset( $installed[ $canonical_file ] ) ) {
			continue;
		}

		$canonical_dir      = dirname( $canonical_file );
		$canonical_basename = basename( $canonical_file );
		$legacy_prefix      = $canonical_dir . '-';

		foreach ( $installed as $installed_file => $plugin_data ) {
			if ( $canonical_file === $installed_file ) {
				continue;
			}

			$installed_dir      = dirname( $installed_file );
			$installed_basename = basename( $installed_file );

			if ( $canonical_basename !== $installed_basename ) {
				continue;
			}

			if ( 0 !== strpos( $installed_dir, $legacy_prefix ) ) {
				continue;
			}

			$duplicates[] = array(
				'canonical' => $canonical_file,
				'legacy'    => $installed_file,
			);
		}
	}

	return $duplicates;
}

/**
 * Restore the signed rollback package when an update leaves no loadable plugin.
 *
 * WordPress can finish an upgrader transaction while the destination contains
 * only a partial package. Restore the exact manifest-bound rollback package
 * through WordPress' own Plugin Upgrader before the next request.
 *
 * @param string              $plugin_file Canonical plugin file.
 * @param array<string,mixed> $prior       Captured pre-install state.
 * @param array<string,mixed> $entry       Current signed manifest entry.
 * @return array<string,mixed>
 */
function devenia_mcp_updater_restore_incomplete_rollout( string $plugin_file, array $prior, array $entry ): array {
	if ( ! empty( $GLOBALS['devenia_mcp_updater_rollback_in_progress'] ) ) {
		return array( 'success' => false, 'code' => 'rollback_reentrant' );
	}

	$rollback = is_array( $entry['rollback'] ?? null ) ? $entry['rollback'] : array();
	$package  = esc_url_raw( (string) ( $rollback['package'] ?? '' ) );
	$sha256   = strtolower( preg_replace( '/[^a-f0-9]/', '', (string) ( $rollback['sha256'] ?? '' ) ) );
	$slug     = dirname( $plugin_file );
	if (
		true !== ( $rollback['available'] ?? false )
		|| '' === $package
		|| 64 !== strlen( $sha256 )
		|| ! devenia_mcp_updater_is_allowed_package_url( $package )
		|| ! hash_equals( sprintf( 'https://downloads.devenia.com/artifacts/%1$s/%2$s/%1$s.zip', $slug, $sha256 ), $package )
	) {
		return array( 'success' => false, 'code' => 'rollback_authority_unavailable' );
	}

	if ( ! function_exists( 'download_url' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$downloaded = download_url( $package, 60 );
	if ( is_wp_error( $downloaded ) ) {
		return array( 'success' => false, 'code' => 'rollback_download_failed', 'message' => $downloaded->get_error_message() );
	}
	$verified = devenia_mcp_updater_verify_package_file(
		array( 'file' => $plugin_file, 'sha256' => $sha256 ),
		(string) $downloaded
	);
	if ( is_wp_error( $verified ) ) {
		return array( 'success' => false, 'code' => 'rollback_package_invalid', 'message' => $verified->get_error_message() );
	}

	if ( ! class_exists( 'Plugin_Upgrader', false ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
	}
	$GLOBALS['devenia_mcp_updater_rollback_in_progress'] = true;
	try {
		$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$result   = $upgrader->install( (string) $verified, array( 'overwrite_package' => true ) );
	} finally {
		$GLOBALS['devenia_mcp_updater_rollback_in_progress'] = false;
		wp_delete_file( (string) $verified );
	}

	if ( true !== $result ) {
		return array(
			'success' => false,
			'code'    => 'rollback_install_failed',
			'message' => is_wp_error( $result ) ? $result->get_error_message() : 'WordPress did not complete the rollback installation.',
		);
	}

	wp_clean_plugins_cache( true );
	$installed = get_plugins();
	if ( ! isset( $installed[ $plugin_file ] ) ) {
		return array( 'success' => false, 'code' => 'rollback_plugin_still_missing' );
	}
	if ( ! empty( $prior['active'] ) && ! devenia_mcp_updater_mark_plugin_active_for_next_request( $plugin_file ) ) {
		return array( 'success' => false, 'code' => 'rollback_activation_restore_failed' );
	}

	return array(
		'success'          => true,
		'plugin'           => $plugin_file,
		'rollback_version' => (string) ( $rollback['version'] ?? '' ),
		'package_sha256'   => $sha256,
	);
}

/**
 * Mark a canonical plugin file active without loading its PHP in this request.
 *
 * This is only used when replacing an already-loaded duplicate plugin copy.
 * Calling activate_plugin() in that situation can load a second copy of the
 * same functions and fatally redeclare them.
 *
 * @param string $canonical_file Canonical manifest plugin file.
 * @return bool
 */
function devenia_mcp_updater_mark_plugin_active_for_next_request( string $canonical_file ): bool {
	$active_plugins = (array) get_option( 'active_plugins', array() );
	if ( in_array( $canonical_file, $active_plugins, true ) ) {
		return true;
	}

	$active_plugins[] = $canonical_file;
	$active_plugins   = array_values( array_unique( $active_plugins ) );

	return update_option( 'active_plugins', $active_plugins );
}

/**
 * Reconcile stale duplicate folders against the manifest's canonical plugin files.
 *
 * If a stale duplicate is active, it is deactivated before the canonical plugin
 * is marked active for the next request. The canonical plugin is not loaded in
 * the current request because the duplicate copy may already have declared the
 * same PHP functions.
 *
 * @param bool $force Whether to ignore the reconciliation throttle.
 * @return array<string,mixed>
 */
function devenia_mcp_updater_reconcile_legacy_duplicates( bool $force = false ): array {
	if ( ! $force && get_site_transient( DEVENIA_MCP_UPDATER_LEGACY_RECONCILE_TRANSIENT ) ) {
		return array(
			'checked' => false,
			'reason'  => 'throttled',
		);
	}

	devenia_mcp_updater_require_plugin_helpers();

	$manifest_plugins = devenia_mcp_updater_manifest_plugins();
	if ( array() === $manifest_plugins ) {
		return array(
			'checked' => true,
			'reason'  => 'empty_manifest',
		);
	}

	$installed  = get_plugins();
	$duplicates = devenia_mcp_updater_find_legacy_duplicates( $installed, $manifest_plugins );
	$removed    = array();
	$activated  = array();
	$errors     = array();

	foreach ( $duplicates as $duplicate ) {
		$canonical_file = $duplicate['canonical'];
		$legacy_file    = $duplicate['legacy'];
		$legacy_active  = is_plugin_active( $legacy_file );

		if ( $legacy_active ) {
			deactivate_plugins( $legacy_file, true );
		}

		if ( is_plugin_active( $legacy_file ) ) {
			$errors[] = array(
				'plugin'  => $legacy_file,
				'action'  => 'deactivate_legacy',
				'message' => 'Legacy plugin remained active after deactivation attempt.',
			);
			continue;
		}

		if ( $legacy_active && ! is_plugin_active( $canonical_file ) ) {
			if ( ! devenia_mcp_updater_mark_plugin_active_for_next_request( $canonical_file ) ) {
				$errors[] = array(
					'plugin'  => $legacy_file,
					'action'  => 'mark_canonical_active',
					'message' => 'Could not mark canonical plugin active for the next request.',
				);
				continue;
			}

			$activated[] = $canonical_file;
		}

		$deleted = delete_plugins( array( $legacy_file ) );
		if ( is_wp_error( $deleted ) ) {
			$errors[] = array(
				'plugin'  => $legacy_file,
				'action'  => 'delete_legacy',
				'message' => $deleted->get_error_message(),
			);
			continue;
		}

		$removed[] = $legacy_file;
	}

	set_site_transient( DEVENIA_MCP_UPDATER_LEGACY_RECONCILE_TRANSIENT, 1, HOUR_IN_SECONDS );

	if ( array() !== $removed || array() !== $activated || array() !== $errors ) {
		devenia_mcp_updater_record_status(
			array() === $errors ? 'legacy_reconciled' : 'legacy_reconcile_error',
			array() === $errors ? 'Stale manifest-managed plugin folders were reconciled.' : 'Some stale manifest-managed plugin folders could not be reconciled.',
			array(
				'legacy_removed'      => $removed,
				'canonical_activated' => array_values( array_unique( $activated ) ),
				'legacy_errors'       => $errors,
			)
		);
	}

	return array(
		'checked'             => true,
		'duplicates_detected' => count( $duplicates ),
		'legacy_removed'      => $removed,
		'canonical_activated' => array_values( array_unique( $activated ) ),
		'errors'              => $errors,
	);
}

/**
 * Reconcile stale duplicate folders after plugin installs or updates.
 *
 * @param WP_Upgrader $upgrader Upgrader instance.
 * @param array       $hook_extra Upgrader hook context.
 * @return void
 */
function devenia_mcp_updater_after_plugin_upgrade( $upgrader, array $hook_extra ): void {
	unset( $upgrader );
	if ( 'plugin' !== ( $hook_extra['type'] ?? '' ) ) {
		return;
	}

	$plugin_files = array();
	if ( isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
		$plugin_files[] = $hook_extra['plugin'];
	}
	if ( isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
		$plugin_files = array_merge( $plugin_files, array_map( 'strval', $hook_extra['plugins'] ) );
	}
	if ( empty( $GLOBALS['devenia_mcp_updater_rollback_in_progress'] ) ) {
		devenia_mcp_updater_require_plugin_helpers();
		// Refresh installed headers without erasing offers for the remaining native updates.
		wp_clean_plugins_cache( false );
		$installed = get_plugins();
		$managed   = devenia_mcp_updater_manifest_plugins( true );
		foreach ( array_values( array_unique( $plugin_files ) ) as $plugin_file ) {
			$prior = is_array( $GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ] ?? null )
				? $GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ]
				: array();
			if ( isset( $installed[ $plugin_file ] ) || empty( $prior ) || ! isset( $managed[ $plugin_file ] ) ) {
				continue;
			}
			$recovery = devenia_mcp_updater_restore_incomplete_rollout( $plugin_file, $prior, $managed[ $plugin_file ] );
			if ( ! empty( $recovery['success'] ) ) {
				devenia_mcp_updater_record_status(
					'rollout_recovered',
					'An incomplete managed-plugin rollout was restored from its signed rollback package.',
					array( 'plugin' => $plugin_file, 'recovery' => $recovery )
				);
			} else {
				devenia_mcp_updater_record_status(
					'rollout_recovery_failed',
					'An incomplete managed-plugin rollout could not be restored automatically.',
					array( 'plugin' => $plugin_file, 'recovery' => $recovery )
				);
			}
		}
	}

	devenia_mcp_updater_reconcile_legacy_duplicates( true );
	devenia_mcp_updater_schedule_rollout_receipts( $hook_extra );
}
add_action( 'upgrader_process_complete', 'devenia_mcp_updater_after_plugin_upgrade', 10, 2 );

/**
 * Finalize one pending active-plugin rollout only after WordPress reactivation.
 *
 * Shutdown remains the fallback for plugins whose prior state was inactive.
 *
 * @param string $plugin_file Activated plugin file.
 * @param bool   $network_wide Whether network activation was requested.
 * @return void
 */
function devenia_mcp_updater_after_plugin_activation( string $plugin_file, bool $network_wide = false ): void {
	unset( $network_wide );
	$prior = $GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ] ?? null;
	if ( ! is_array( $prior ) || '' === (string) ( $prior['rolloutId'] ?? '' ) ) {
		return;
	}
	$finalized = devenia_mcp_updater_record_rollout_receipts( array( 'type' => 'plugin', 'plugin' => $plugin_file ) );
	if ( in_array( $plugin_file, $finalized, true ) ) {
		$GLOBALS['devenia_mcp_updater_rollout_changed'] = array_values(
			array_diff( (array) ( $GLOBALS['devenia_mcp_updater_rollout_changed'] ?? array() ), array( $plugin_file ) )
		);
	}
}
add_action( 'activated_plugin', 'devenia_mcp_updater_after_plugin_activation', PHP_INT_MAX, 2 );

/** Queue changed plugin files until callers have restored their activation state. */
function devenia_mcp_updater_schedule_rollout_receipts( array $hook_extra ): void {
	$changed = array();
	if ( isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
		$changed[] = $hook_extra['plugin'];
	}
	if ( isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
		$changed = array_merge( $changed, array_map( 'strval', $hook_extra['plugins'] ) );
	}
	$GLOBALS['devenia_mcp_updater_rollout_changed'] = array_values(
		array_unique( array_merge( (array) ( $GLOBALS['devenia_mcp_updater_rollout_changed'] ?? array() ), $changed ) )
	);
}

/**
 * Finalize durable rollout evidence owned by this exact update request.
 *
 * Durable pending rows from another request remain fail-closed; merging them
 * here would let an unrelated concurrent shutdown observe transient
 * deactivation and manufacture a false terminal receipt.
 */
function devenia_mcp_updater_flush_rollout_receipts( ?bool $health_request = null ): void {
	if ( devenia_mcp_updater_is_rollout_health_request( $health_request ) ) {
		return;
	}
	$changed = array_values( array_unique( array_map( 'strval', (array) ( $GLOBALS['devenia_mcp_updater_rollout_changed'] ?? array() ) ) ) );
	if ( empty( $changed ) ) {
		return;
	}
	$finalized = devenia_mcp_updater_record_rollout_receipts( array( 'type' => 'plugin', 'plugins' => $changed ) );
	$GLOBALS['devenia_mcp_updater_rollout_changed'] = array_values( array_diff( $changed, $finalized ) );
}
add_action( 'shutdown', 'devenia_mcp_updater_flush_rollout_receipts', PHP_INT_MAX );

/** Capture per-site prior identity and activation before WordPress replaces files. */
function devenia_mcp_updater_capture_preinstall( $response, array $hook_extra ) {
	if ( 'plugin' !== (string) ( $hook_extra['type'] ?? '' ) ) {
		return $response;
	}
	devenia_mcp_updater_require_plugin_helpers();
	$plugin_file = (string) ( $hook_extra['plugin'] ?? '' );
	$installed   = get_plugins();
	$managed     = devenia_mcp_updater_manifest_plugins();
	if ( '' !== $plugin_file && isset( $installed[ $plugin_file ], $managed[ $plugin_file ] ) ) {
		$prior = array(
			'rolloutId' => wp_generate_uuid4(),
			'version' => (string) ( $installed[ $plugin_file ]['Version'] ?? '' ),
			'active'  => is_plugin_active( $plugin_file ),
			'manifestEntry' => $managed[ $plugin_file ],
			'capturedAt' => gmdate( 'c' ),
		);
		$GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ] = $prior;
		update_option( devenia_mcp_updater_rollout_pending_key( (string) $prior['rolloutId'] ), $prior, false );
	}
	return $response;
}
add_filter( 'upgrader_pre_install', 'devenia_mcp_updater_capture_preinstall', 10, 2 );

/** Persist one request-owned terminal receipt before consuming pending authority. */
function devenia_mcp_updater_persist_terminal_receipt( array $receipt ): bool {
	$rollout_id = (string) ( $receipt['rolloutId'] ?? '' );
	if ( '' === $rollout_id ) {
		return false;
	}
	$key = devenia_mcp_updater_rollout_receipt_key( $rollout_id );
	$existing = get_option( $key );
	if ( false !== $existing ) {
		return $receipt === $existing;
	}
	add_option( $key, $receipt, '', false );
	return $receipt === get_option( $key );
}

/**
 * Record terminal rollout identity and health after a managed plugin update.
 *
 * @return string[] Exactly finalized plugin files.
 */
function devenia_mcp_updater_record_rollout_receipts( array $hook_extra ): array {
	devenia_mcp_updater_require_plugin_helpers();
	$changed = array();
	if ( isset( $hook_extra['plugin'] ) && is_string( $hook_extra['plugin'] ) ) {
		$changed[] = $hook_extra['plugin'];
	}
	if ( isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
		$changed = array_merge( $changed, array_map( 'strval', $hook_extra['plugins'] ) );
	}
	$changed   = array_values( array_unique( $changed ) );
	$installed = get_plugins();
	$health_response = wp_remote_get(
		add_query_arg( 'devenia_rollout_health', (string) time(), home_url( '/' ) ),
		array( 'timeout' => 10, 'redirection' => 2, 'headers' => array( 'Cache-Control' => 'no-cache' ) )
	);
	$health_code = is_wp_error( $health_response ) ? 0 : (int) wp_remote_retrieve_response_code( $health_response );
	$site_healthy = 200 <= $health_code && 400 > $health_code;
	$receipts  = get_option( DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPTS_OPTION, array() );
	$receipts  = is_array( $receipts ) ? $receipts : array();
	$finalized = array();
	foreach ( $changed as $plugin_file ) {
		$prior = is_array( $GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ] ?? null )
			? $GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ]
			: array();
		$rollout_id = (string) ( $prior['rolloutId'] ?? '' );
		$pending_key = devenia_mcp_updater_rollout_pending_key( $rollout_id );
		$pending = '' !== $rollout_id ? get_option( $pending_key ) : false;
		if ( ! is_array( $pending ) || $prior !== $pending ) {
			continue;
		}
		$entry = is_array( $prior['manifestEntry'] ?? null ) ? $prior['manifestEntry'] : array();
		if ( empty( $entry ) ) {
			continue;
		}
		$actual_version = (string) ( $installed[ $plugin_file ]['Version'] ?? '' );
		$active         = is_plugin_active( $plugin_file );
		$version_ok     = '' !== $actual_version && hash_equals( (string) $entry['version'], $actual_version );
		$prior_captured = array_key_exists( 'active', $prior ) && '' !== (string) ( $prior['version'] ?? '' );
		$activation_preserved = $prior_captured && (bool) $prior['active'] === $active;
		$receipt = $GLOBALS['devenia_mcp_updater_rollout_terminal_candidates'][ $plugin_file ] ?? null;
		if ( ! is_array( $receipt ) || $rollout_id !== (string) ( $receipt['rolloutId'] ?? '' ) ) {
			$receipt = array(
				'schemaVersion'   => 1,
				'rolloutId'       => $rollout_id,
				'site'            => home_url( '/' ),
				'plugin'          => $plugin_file,
				'priorVersion'    => (string) ( $prior['version'] ?? '' ),
				'newVersion'      => (string) $entry['version'],
				'actualVersion'   => $actual_version,
				'packageSha256'   => (string) $entry['sha256'],
				'active'          => $active,
				'priorActive'     => array_key_exists( 'active', $prior ) ? (bool) $prior['active'] : null,
				'activationPreserved' => $activation_preserved,
				'priorStateCaptured' => $prior_captured,
				'health'          => $version_ok && $prior_captured && $activation_preserved && $site_healthy ? 'plugin_identity_activation_and_live_site_health_passed' : 'prior_version_activation_or_live_site_invariant_failed',
				'healthHttpStatus' => $health_code,
				'rollback'        => is_array( $entry['rollback'] ?? null ) ? $entry['rollback'] : array( 'available' => false ),
				'status'          => $version_ok && $prior_captured && $activation_preserved && $site_healthy ? 'passed' : 'failed',
				'completedAt'     => gmdate( 'c' ),
			);
			$GLOBALS['devenia_mcp_updater_rollout_terminal_candidates'][ $plugin_file ] = $receipt;
		}
		if ( ! devenia_mcp_updater_persist_terminal_receipt( $receipt ) ) {
			continue;
		}
		$receipts[] = $receipt;
		delete_option( $pending_key );
		unset( $GLOBALS['devenia_mcp_updater_rollout_prior'][ $plugin_file ], $GLOBALS['devenia_mcp_updater_rollout_terminal_candidates'][ $plugin_file ] );
		$finalized[] = $plugin_file;
		devenia_mcp_updater_record_status( 'passed' === $receipt['status'] ? 'rollout_passed' : 'rollout_failed', 'Terminal managed-plugin rollout receipt recorded.', array( 'rollout' => $receipt ) );
	}
	update_option( DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPTS_OPTION, array_slice( $receipts, -100 ), false );
	return $finalized;
}

/**
 * Append a fresh terminal receipt when 0.1.9 observed an active plugin during
 * the upgrader hook before its update caller restored the prior active state.
 * The failed receipt remains immutable audit history; reconciliation requires
 * exact current manifest, package, version, activation, and live-site evidence.
 */
function devenia_mcp_updater_reconcile_activation_timing_receipts( string $claim_token ): bool {
	$receipts = get_option( DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPTS_OPTION, array() );
	$receipts = is_array( $receipts ) ? $receipts : array();
	if ( empty( $receipts ) ) {
		return true;
	}
	$candidates = array();
	$seen       = array();
	for ( $index = count( $receipts ) - 1; $index >= 0; $index-- ) {
		$receipt = $receipts[ $index ] ?? null;
		$plugin_file = is_array( $receipt ) ? (string) ( $receipt['plugin'] ?? '' ) : '';
		if ( '' === $plugin_file || isset( $seen[ $plugin_file ] ) ) {
			continue;
		}
		$seen[ $plugin_file ] = true;
		if (
			'failed' === (string) ( $receipt['status'] ?? '' )
			&& 'prior_version_activation_or_live_site_invariant_failed' === (string) ( $receipt['health'] ?? '' )
			&& true === ( $receipt['priorStateCaptured'] ?? null )
			&& true === ( $receipt['priorActive'] ?? null )
			&& false === ( $receipt['active'] ?? null )
			&& false === ( $receipt['activationPreserved'] ?? null )
			&& 200 <= (int) ( $receipt['healthHttpStatus'] ?? 0 )
			&& 400 > (int) ( $receipt['healthHttpStatus'] ?? 0 )
			&& '' !== (string) ( $receipt['newVersion'] ?? '' )
			&& hash_equals( (string) $receipt['newVersion'], (string) ( $receipt['actualVersion'] ?? '' ) )
		) {
			$candidates[] = $receipt;
		}
	}
	if ( empty( $candidates ) ) {
		return true;
	}
	$managed = devenia_mcp_updater_manifest_plugins();
	if ( empty( $managed ) ) {
		return false;
	}
	devenia_mcp_updater_require_plugin_helpers();
	wp_clean_plugins_cache( true );
	$installed = get_plugins();
	$eligible  = array();
	foreach ( $candidates as $receipt ) {
		$plugin_file = (string) $receipt['plugin'];
		$entry = is_array( $managed[ $plugin_file ] ?? null ) ? $managed[ $plugin_file ] : array();
		$current_version = (string) ( $installed[ $plugin_file ]['Version'] ?? '' );
		$current_active  = is_plugin_active( $plugin_file );
		if (
			(bool) $receipt['priorActive'] !== $current_active
			|| '' === $current_version
			|| ! hash_equals( (string) ( $receipt['newVersion'] ?? '' ), $current_version )
			|| ! hash_equals( (string) ( $entry['version'] ?? '' ), $current_version )
			|| ! hash_equals( (string) ( $receipt['packageSha256'] ?? '' ), (string) ( $entry['sha256'] ?? '' ) )
		) {
			continue;
		}
		$eligible[] = array( 'receipt' => $receipt, 'active' => $current_active );
	}
	if ( empty( $eligible ) ) {
		return true;
	}
	if ( ! devenia_mcp_updater_receipt_migration_claim_is_current( $claim_token ) ) {
		return false;
	}
	$health_response = wp_remote_get(
		add_query_arg( 'devenia_rollout_health', (string) time(), home_url( '/' ) ),
		array( 'timeout' => 10, 'redirection' => 2, 'headers' => array( 'Cache-Control' => 'no-cache' ) )
	);
	$health_code = is_wp_error( $health_response ) ? 0 : (int) wp_remote_retrieve_response_code( $health_response );
	if ( 200 > $health_code || 400 <= $health_code ) {
		return false;
	}
	if ( ! devenia_mcp_updater_receipt_migration_claim_is_current( $claim_token ) ) {
		return false;
	}
	foreach ( $eligible as $candidate ) {
		$prior = $candidate['receipt'];
		$rollout_id = 'reconciliation-' . hash(
			'sha256',
			implode( '|', array( (string) ( $prior['rolloutId'] ?? '' ), (string) ( $prior['plugin'] ?? '' ), (string) ( $prior['priorVersion'] ?? '' ), (string) ( $prior['newVersion'] ?? '' ), (string) ( $prior['packageSha256'] ?? '' ), (string) ( $prior['completedAt'] ?? '' ) ) )
		);
		$existing_reconciliation = get_option( devenia_mcp_updater_rollout_receipt_key( $rollout_id ) );
		if ( is_array( $existing_reconciliation ) ) {
			$reconciled = $existing_reconciliation;
			if (
				$rollout_id !== (string) ( $reconciled['rolloutId'] ?? '' )
				|| (string) ( $prior['plugin'] ?? '' ) !== (string) ( $reconciled['plugin'] ?? '' )
				|| (string) ( $prior['newVersion'] ?? '' ) !== (string) ( $reconciled['newVersion'] ?? '' )
				|| (string) ( $prior['packageSha256'] ?? '' ) !== (string) ( $reconciled['packageSha256'] ?? '' )
				|| (string) ( $prior['completedAt'] ?? '' ) !== (string) ( $reconciled['reconciledFromCompletedAt'] ?? '' )
				|| 'passed' !== (string) ( $reconciled['status'] ?? '' )
			) {
				return false;
			}
		} else {
			$reconciled = array_merge(
				$prior,
				array(
					'rolloutId'                 => $rollout_id,
					'active'                    => (bool) $candidate['active'],
					'activationPreserved'       => true,
					'health'                    => 'plugin_identity_activation_and_live_site_health_passed',
					'healthHttpStatus'          => $health_code,
					'status'                    => 'passed',
					'reconciledFromCompletedAt' => (string) ( $prior['completedAt'] ?? '' ),
					'completedAt'               => gmdate( 'c' ),
				)
			);
		}
		if ( ! devenia_mcp_updater_persist_terminal_receipt( $reconciled ) ) {
			return false;
		}
		$receipts[] = $reconciled;
		devenia_mcp_updater_record_status( 'rollout_passed', 'Terminal managed-plugin rollout receipt reconciled after caller activation.', array( 'rollout' => $reconciled ) );
	}
	update_option( DEVENIA_MCP_UPDATER_ROLLOUT_RECEIPTS_OPTION, array_slice( $receipts, -100 ), false );
	return true;
}

/** Whether the caller still owns the one non-expiring migration claim. */
function devenia_mcp_updater_receipt_migration_claim_is_current( string $claim_token ): bool {
	$lock = get_option( DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_LOCK_OPTION );
	return is_array( $lock ) && '' !== $claim_token && hash_equals( $claim_token, (string) ( $lock['token'] ?? '' ) );
}

/** Detect the updater's own same-site health request at every reentrant seam. */
function devenia_mcp_updater_is_rollout_health_request( ?bool $override = null ): bool {
	return null === $override
		? null !== filter_input( INPUT_GET, 'devenia_rollout_health' )
		: $override;
}

/**
 * Run the legacy receipt repair as one bounded, claimed migration. The optional
 * argument exists for the standalone contract; normal WordPress calls omit it.
 */
function devenia_mcp_updater_maybe_migrate_activation_timing_receipts( ?bool $health_request = null ): void {
	$state = get_option( DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_OPTION, array() );
	$state = is_array( $state ) ? $state : array();
	$now   = time();
	if (
		devenia_mcp_updater_is_rollout_health_request( $health_request )
		|| in_array( (string) ( $state['status'] ?? '' ), array( 'complete', 'blocked' ), true )
		|| $now < (int) ( $state['not_before'] ?? 0 )
	) {
		return;
	}
	$token = wp_generate_uuid4();
	$lock  = array( 'token' => $token, 'claimed_at' => gmdate( 'c', $now ) );
	if ( ! add_option( DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_LOCK_OPTION, $lock, '', false ) ) {
		return;
	}
	try {
		$state_after_claim = get_option( DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_OPTION, array() );
		$state_after_claim = is_array( $state_after_claim ) ? $state_after_claim : array();
		if (
			in_array( (string) ( $state_after_claim['status'] ?? '' ), array( 'complete', 'blocked' ), true )
			|| $now < (int) ( $state_after_claim['not_before'] ?? 0 )
		) {
			return;
		}
		$attempt = (int) ( $state_after_claim['attempts'] ?? 0 ) + 1;
		$passed  = devenia_mcp_updater_reconcile_activation_timing_receipts( $token );
		if ( ! devenia_mcp_updater_receipt_migration_claim_is_current( $token ) ) {
			return;
		}
		if ( $passed ) {
			update_option(
				DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_OPTION,
				array( 'status' => 'complete', 'attempts' => $attempt, 'completed_at' => gmdate( 'c', $now ) ),
				false
			);
		} else {
			$delays = array( 3600, 21600, 86400 );
			$blocked = 3 <= $attempt;
			update_option(
				DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_OPTION,
				array(
					'status'     => $blocked ? 'blocked' : 'retry_wait',
					'attempts'   => $attempt,
					'not_before' => $blocked ? 0 : $now + $delays[ min( $attempt - 1, count( $delays ) - 1 ) ],
					'updated_at' => gmdate( 'c', $now ),
				),
				false
			);
		}
	} finally {
		$current_lock = get_option( DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_LOCK_OPTION );
		if ( is_array( $current_lock ) && hash_equals( $token, (string) ( $current_lock['token'] ?? '' ) ) ) {
			delete_option( DEVENIA_MCP_UPDATER_RECEIPT_MIGRATION_LOCK_OPTION );
		}
	}
}
add_action( 'init', 'devenia_mcp_updater_maybe_migrate_activation_timing_receipts', 100 );

/**
 * Add private MCP plugin updates to WordPress' normal plugin update transient.
 *
 * @param object|mixed $transient Plugin update transient.
 * @return object|mixed
 */
function devenia_mcp_updater_filter_update_plugins( $transient ) {
	if ( ! is_object( $transient ) ) {
		return $transient;
	}

	if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
		$transient->response = array();
	}

	if ( ! isset( $transient->no_update ) || ! is_array( $transient->no_update ) ) {
		$transient->no_update = array();
	}

	// Only the private manifest may supply offers for explicitly configured plugin files.
	foreach ( devenia_mcp_updater_private_scope()['files'] ?? array() as $file ) {
		unset( $transient->response[ $file ], $transient->no_update[ $file ] );
	}

	$installed = get_plugins();
	$manifest_plugins = devenia_mcp_updater_manifest_plugins();
	$updates = 0;

	foreach ( $manifest_plugins as $file => $entry ) {
		if ( ! isset( $installed[ $file ] ) ) {
			continue;
		}

		$current_version = $installed[ $file ]['Version'] ?? '0';
		$item = (object) array(
			'id'          => $file,
			'slug'        => dirname( $file ),
			'plugin'      => $file,
			'new_version' => $entry['version'],
			'url'         => $entry['homepage'] ?? 'https://devenia.com',
			'package'     => $entry['package'],
			'icons'       => array(),
		);

		if ( version_compare( $current_version, $entry['version'], '<' ) ) {
			$transient->response[ $file ] = $item;
			unset( $transient->no_update[ $file ] );
			$updates++;
		} else {
			$transient->no_update[ $file ] = $item;
		}
	}

	devenia_mcp_updater_record_status(
		0 === $updates ? 'synced' : 'updates_available',
		0 === $updates ? 'MCP plugins are in sync.' : $updates . ' MCP plugin update(s) available.',
		array( 'updates_available' => $updates )
	);

	return $transient;
}
add_filter( 'pre_set_site_transient_update_plugins', 'devenia_mcp_updater_filter_update_plugins' );

/**
 * Verify one downloaded package file against its authenticated manifest entry.
 *
 * @param array<string,mixed> $entry Manifest entry.
 * @param string              $file  Local package path.
 * @return WP_Error|string
 */
function devenia_mcp_updater_verify_package_file( array $entry, string $file ) {
	$actual_hash = is_file( $file ) ? hash_file( 'sha256', $file ) : false;
	if ( ! is_string( $actual_hash ) || ! hash_equals( (string) $entry['sha256'], $actual_hash ) ) {
		wp_delete_file( $file );
		$error = new WP_Error( 'devenia_mcp_hash_mismatch', 'Private MCP package hash mismatch.' );
		devenia_mcp_updater_record_status( 'hash_mismatch', 'Package hash mismatch.', array( 'plugin' => $entry['file'] ) );
		return $error;
	}

	return $file;
}

/**
 * Verify private package hashes before WordPress installs them.
 *
 * @param false|WP_Error|string $reply   Existing response.
 * @param string                $package Package URL.
 * @return false|WP_Error|string
 */
function devenia_mcp_updater_verify_download( $reply, string $package ) {
	$pending_upload = $GLOBALS['devenia_mcp_updater_pending_upload_entry'] ?? null;
	$GLOBALS['devenia_mcp_updater_pending_upload_entry'] = null;
	if ( false !== $reply ) {
		return $reply;
	}

	if ( is_array( $pending_upload ) && is_file( $package ) ) {
		return devenia_mcp_updater_verify_package_file( $pending_upload, $package );
	}

	$entry = null;
	foreach ( devenia_mcp_updater_manifest_plugins() as $candidate ) {
		if ( $candidate['package'] === $package ) {
			$entry = $candidate;
			break;
		}
	}

	if ( null === $entry ) {
		return false;
	}

	if ( ! function_exists( 'download_url' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	if ( ! empty( $entry['private'] ) ) {
		return devenia_mcp_updater_private_download( $entry );
	}
	$tmp_file = download_url( $package, 60 );
	if ( is_wp_error( $tmp_file ) ) {
		devenia_mcp_updater_record_status( 'download_error', $tmp_file->get_error_message(), array( 'plugin' => $entry['file'] ) );
		return $tmp_file;
	}

	return devenia_mcp_updater_verify_package_file( $entry, $tmp_file );
}
add_filter( 'upgrader_pre_download', 'devenia_mcp_updater_verify_download', 10, 2 );

/**
 * Provide plugin details in the WP update modal.
 *
 * @param false|object|array $result Existing plugin info.
 * @param string            $action Plugin info action.
 * @param object            $args   Plugin info args.
 * @return false|object|array
 */
function devenia_mcp_updater_plugins_api( $result, string $action, $args ) {
	if ( 'plugin_information' !== $action || empty( $args->slug ) ) {
		return $result;
	}

	foreach ( devenia_mcp_updater_manifest_plugins() as $entry ) {
		if ( dirname( $entry['file'] ) !== $args->slug ) {
			continue;
		}

		return (object) array(
			'name'          => $entry['name'],
			'slug'          => dirname( $entry['file'] ),
			'version'       => $entry['version'],
			'author'        => 'Devenia',
			'homepage'      => $entry['homepage'] ?? 'https://devenia.com',
			'download_link' => $entry['package'],
			'sections'      => array(
				'description' => 'Private Devenia MCP update package.',
				'changelog'   => $entry['changelog'] ?? 'Managed by Devenia MCP Updater.',
			),
		);
	}

	return $result;
}
add_filter( 'plugins_api', 'devenia_mcp_updater_plugins_api', 10, 3 );

/**
 * Force a fresh private update check.
 *
 * @return void
 */
function devenia_mcp_updater_refresh(): void {
	delete_site_transient( DEVENIA_MCP_UPDATER_TRANSIENT );
	delete_site_transient( 'update_plugins' );
	delete_site_transient( DEVENIA_MCP_UPDATER_LEGACY_RECONCILE_TRANSIENT );
	wp_update_plugins();
	devenia_mcp_updater_reconcile_legacy_duplicates( true );
}

register_activation_hook( __FILE__, 'devenia_mcp_updater_refresh' );
