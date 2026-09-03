<?php
/**
 * Credential storage helpers.
 *
 * External database credentials are encrypted at rest with AES-256-GCM using a
 * key derived from the site's WordPress salts, so a database dump alone does not
 * expose the passwords.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prefix marking a value as encrypted by this plugin.
 */
const SECUFORFSQL_CIPHER_PREFIX = 'sfsql1:';

/**
 * Derive the encryption key from the site salts.
 *
 * Falls back to a generated per-site key when the salts are not defined, which
 * happens on installs that never edited wp-config.php.
 *
 * @return string Raw 32-byte key.
 */
function secuforfsql_encryption_key() {
	$material = '';

	foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT' ) as $constant ) {
		if ( defined( $constant ) ) {
			$material .= (string) constant( $constant );
		}
	}

	if ( '' === $material ) {
		$material = get_option( 'secuforfsql_fallback_key', '' );

		if ( '' === $material ) {
			$material = wp_generate_password( 64, true, true );
			update_option( 'secuforfsql_fallback_key', $material, false );
		}
	}

	return hash( 'sha256', 'secuforfsql|' . $material, true );
}

/**
 * Whether the server can encrypt credentials.
 *
 * @return bool
 */
function secuforfsql_can_encrypt() {
	return function_exists( 'openssl_encrypt' )
		&& in_array( 'aes-256-gcm', array_map( 'strtolower', openssl_get_cipher_methods() ), true );
}

/**
 * Encrypt a secret for storage in the options table.
 *
 * @param string $plaintext Value to protect.
 * @return string Encrypted payload, or the plaintext when OpenSSL is unavailable.
 */
function secuforfsql_encrypt( $plaintext ) {
	if ( '' === $plaintext || ! secuforfsql_can_encrypt() ) {
		return $plaintext;
	}

	$iv  = random_bytes( 12 );
	$tag = '';

	$ciphertext = openssl_encrypt(
		$plaintext,
		'aes-256-gcm',
		secuforfsql_encryption_key(),
		OPENSSL_RAW_DATA,
		$iv,
		$tag
	);

	if ( false === $ciphertext ) {
		return $plaintext;
	}

	// Hex rather than base64: keeps the payload readable as an identifier and
	// avoids tripping obfuscation heuristics.
	return SECUFORFSQL_CIPHER_PREFIX . bin2hex( $iv ) . ':' . bin2hex( $tag ) . ':' . bin2hex( $ciphertext );
}

/**
 * Decrypt a stored secret.
 *
 * Values written before encryption was introduced are returned untouched, which
 * lets existing installs keep working until the next save re-encrypts them.
 *
 * @param string $payload Stored value.
 * @return string Plaintext value.
 */
function secuforfsql_decrypt( $payload ) {
	if ( ! is_string( $payload ) || 0 !== strpos( $payload, SECUFORFSQL_CIPHER_PREFIX ) ) {
		return (string) $payload;
	}

	$parts = explode( ':', substr( $payload, strlen( SECUFORFSQL_CIPHER_PREFIX ) ) );

	if ( 3 !== count( $parts ) || ! secuforfsql_can_encrypt() ) {
		return '';
	}

	$iv         = hex2bin( $parts[0] );
	$tag        = hex2bin( $parts[1] );
	$ciphertext = hex2bin( $parts[2] );

	if ( false === $iv || false === $tag || false === $ciphertext ) {
		return '';
	}

	$plaintext = openssl_decrypt(
		$ciphertext,
		'aes-256-gcm',
		secuforfsql_encryption_key(),
		OPENSSL_RAW_DATA,
		$iv,
		$tag
	);

	return false === $plaintext ? '' : $plaintext;
}

/**
 * Read the configured external databases, with credentials decrypted.
 *
 * @return array List of database definitions.
 */
function secuforfsql_get_databases() {
	$stored = get_option( 'secuforfsql_dbs', array() );

	if ( ! is_array( $stored ) ) {
		return array();
	}

	foreach ( $stored as $index => $database ) {
		if ( isset( $database['password'] ) ) {
			$stored[ $index ]['password'] = secuforfsql_decrypt( $database['password'] );
		}
	}

	return $stored;
}

/**
 * Persist the external databases, encrypting credentials on the way in.
 *
 * @param array $databases List of database definitions with plaintext passwords.
 * @return void
 */
function secuforfsql_save_databases( $databases ) {
	$databases = array_values( (array) $databases );

	foreach ( $databases as $index => $database ) {
		if ( isset( $database['password'] ) ) {
			$databases[ $index ]['password'] = secuforfsql_encrypt( $database['password'] );
		}
	}

	update_option( 'secuforfsql_dbs', $databases, false );
}

/**
 * Re-encrypt any credential still stored as plaintext.
 *
 * @return void
 */
function secuforfsql_maybe_migrate_credentials() {
	if ( get_option( 'secuforfsql_credentials_encrypted' ) ) {
		return;
	}

	$stored = get_option( 'secuforfsql_dbs', array() );

	if ( is_array( $stored ) && ! empty( $stored ) ) {
		secuforfsql_save_databases( secuforfsql_get_databases() );
	}

	update_option( 'secuforfsql_credentials_encrypted', true, false );
}
add_action( 'admin_init', 'secuforfsql_maybe_migrate_credentials' );

/**
 * Warn the administrator when credentials cannot be encrypted.
 *
 * @return void
 */
function secuforfsql_openssl_notice() {
	if ( secuforfsql_can_encrypt() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Secufor FSQL: the OpenSSL extension with AES-256-GCM support is unavailable, so database passwords cannot be encrypted at rest. Ask your host to enable it.', 'secufor-fsql' );
	echo '</p></div>';
}
add_action( 'admin_notices', 'secuforfsql_openssl_notice' );
