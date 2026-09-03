<?php
/**
 * External database connection object.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A wpdb instance that reports connection failures instead of killing the request.
 *
 * wpdb::__construct() connects with $allow_bail = true, which renders the
 * "Error establishing a database connection" screen and terminates as soon as
 * WP_DEBUG_DISPLAY is on. Since the credentials here are typed by an
 * administrator and are expected to be wrong sometimes, the failure has to come
 * back as a return value.
 */
class Secufor_FSQL_Connection extends wpdb {

	/**
	 * Connect without bailing out on failure.
	 *
	 * @param bool $allow_bail Ignored on purpose.
	 * @return bool Whether the connection succeeded.
	 */
	public function db_connect( $allow_bail = true ) {
		$this->hide_errors();
		$this->suppress_errors( true );

		return parent::db_connect( false );
	}
}

/**
 * Open a connection to an external database.
 *
 * @param array $database Database definition with a plaintext password.
 * @return Secufor_FSQL_Connection|null Null when the connection failed.
 */
function secuforfsql_open_connection( $database ) {
	if ( empty( $database['dbType'] ) || 'mysql' !== $database['dbType'] ) {
		return null;
	}

	$connection = new Secufor_FSQL_Connection(
		isset( $database['user'] ) ? $database['user'] : '',
		isset( $database['password'] ) ? $database['password'] : '',
		isset( $database['database'] ) ? $database['database'] : '',
		isset( $database['server'] ) ? $database['server'] : ''
	);

	if ( empty( $connection->has_connected ) ) {
		return null;
	}

	return $connection;
}
