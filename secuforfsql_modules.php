<?php
/**
 * Shared module plumbing: table creation, inserts and the per-module screen.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Columns this plugin manages itself and that a form may not override.
 */
const SECUFORFSQL_RESERVED_COLUMNS = array( 'id', 'entry_id', 'created_at' );

/**
 * Reduce a name to the character set allowed in an SQL identifier.
 *
 * Identifiers cannot be bound as prepared parameters, so they are whitelisted
 * instead.
 *
 * @param string $identifier Raw identifier.
 * @return string
 */
function secuforfsql_sanitize_identifier( $identifier ) {
	return preg_replace( '/[^A-Za-z0-9_]/', '_', (string) $identifier );
}

/**
 * Quote an SQL identifier.
 *
 * @param string $identifier Raw identifier.
 * @return string Backtick-quoted identifier.
 */
function secuforfsql_escape_identifier( $identifier ) {
	return '`' . secuforfsql_sanitize_identifier( $identifier ) . '`';
}

/**
 * Turn raw form field names into a usable, unique column list.
 *
 * Empty names get a positional fallback, reserved names are suffixed and
 * duplicates are numbered, so that CREATE TABLE never fails on a collision.
 *
 * @param array $columns Raw field names.
 * @return array Sanitized column names, keyed by their original position.
 */
function secuforfsql_normalize_columns( $columns ) {
	$normalized = array();
	$seen       = array();

	foreach ( array_values( (array) $columns ) as $index => $column ) {
		$name = secuforfsql_sanitize_identifier( $column );
		$name = trim( $name, '_' );

		if ( '' === $name || ctype_digit( $name ) ) {
			// MySQL rejects an unquoted all-digit identifier, and dbDelta strips
			// the quoting, so give those fields a textual name instead.
			$name = 'field_' . ( '' === $name ? $index : $name );
		}

		if ( ctype_digit( substr( $name, 0, 1 ) ) ) {
			$name = 'field_' . $name;
		}

		if ( in_array( strtolower( $name ), SECUFORFSQL_RESERVED_COLUMNS, true ) ) {
			$name .= '_field';
		}

		$candidate = $name;
		$suffix    = 2;

		while ( isset( $seen[ strtolower( $candidate ) ] ) ) {
			$candidate = $name . '_' . $suffix;
			++$suffix;
		}

		$seen[ strtolower( $candidate ) ] = true;
		$normalized[ $index ]             = $candidate;
	}

	return $normalized;
}

/**
 * Turn a submitted value into the string stored in the database.
 *
 * Multi-choice fields arrive as arrays; casting those to string would store the
 * literal word "Array".
 *
 * @param mixed $value Raw value.
 * @return string
 */
function secuforfsql_stringify_value( $value ) {
	if ( is_array( $value ) || is_object( $value ) ) {
		return (string) wp_json_encode( $value );
	}

	if ( is_bool( $value ) ) {
		return $value ? '1' : '0';
	}

	return null === $value ? '' : (string) $value;
}

/**
 * List the payload columns of the table that stores a form.
 *
 * @param array  $table_keys  Raw field names.
 * @param string $module_name Module identifier.
 * @param string $table_name  Form identifier.
 * @return array Column names, housekeeping columns excluded.
 */
function secuforfsql_table_columns( $table_keys, $module_name, $table_name ) {
	$columns = array_values( secuforfsql_normalize_columns( $table_keys ) );

	/**
	 * Filters the payload columns of the table that stores a form.
	 *
	 * Lets an extension add columns of its own. The housekeeping columns (id,
	 * entry_id, created_at) are always added separately and are ignored here.
	 *
	 * @since 1.0.2
	 *
	 * @param array  $columns     Column names.
	 * @param string $module_name Module identifier.
	 * @param string $table_name  Form identifier.
	 */
	$filtered = apply_filters( 'secuforfsql_table_columns', $columns, $module_name, $table_name );
	$result   = array();
	$seen     = array();

	foreach ( (array) $filtered as $column ) {
		$column = secuforfsql_sanitize_identifier( $column );
		$key    = strtolower( $column );

		if ( '' === $column || isset( $seen[ $key ] ) || in_array( $key, SECUFORFSQL_RESERVED_COLUMNS, true ) ) {
			continue;
		}

		$seen[ $key ] = true;
		$result[]     = $column;
	}

	return $result;
}

/**
 * Build the row written for a submission.
 *
 * The row is built once and the same values go to every destination.
 *
 * @param string $table_name   Form identifier.
 * @param array  $table_keys   Raw field names.
 * @param array  $table_values Raw field values, in the same order.
 * @param mixed  $entry_id     Source entry identifier.
 * @param string $module_name  Module identifier.
 * @return array Column => value, empty when the submission has no field.
 */
function secuforfsql_build_entry_values( $table_name, $table_keys, $table_values, $entry_id, $module_name ) {
	$values = array();

	foreach ( secuforfsql_normalize_columns( $table_keys ) as $index => $column ) {
		$values[ $column ] = isset( $table_values[ $index ] ) ? secuforfsql_stringify_value( $table_values[ $index ] ) : '';
	}

	if ( empty( $values ) ) {
		return array();
	}

	$values['entry_id']   = (string) $entry_id;
	$values['created_at'] = current_time( 'mysql', 1 );

	/**
	 * Filters the row written for a submission, before it reaches any database.
	 *
	 * Applied once per submission: the filtered row is what every destination
	 * receives, the WordPress database included. Added keys must be columns
	 * declared through the secuforfsql_table_columns filter.
	 *
	 * @since 1.0.2
	 *
	 * @param array  $values      Column => value.
	 * @param string $module_name Module identifier.
	 * @param string $table_name  Form identifier.
	 * @param mixed  $entry_id    Source entry identifier.
	 */
	$filtered = apply_filters( 'secuforfsql_entry_values', $values, $module_name, $table_name, $entry_id );

	return is_array( $filtered ) ? $filtered : $values;
}

/**
 * Add the columns a table is missing, so that new form fields do not make
 * every insert fail.
 *
 * @param wpdb   $connection Open connection.
 * @param string $table_name Unquoted table name.
 * @param array  $columns    Payload column names.
 * @return void
 */
function secuforfsql_add_missing_columns( $connection, $table_name, $columns ) {
	$table = secuforfsql_escape_identifier( $table_name );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema read on a user-configured connection; the identifier is whitelisted and cannot be bound.
	$existing = $connection->get_col( "SHOW COLUMNS FROM {$table}" );

	if ( empty( $existing ) ) {
		return;
	}

	$existing = array_map( 'strtolower', (array) $existing );

	foreach ( (array) $columns as $column ) {
		if ( in_array( strtolower( $column ), $existing, true ) ) {
			continue;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Adds a column for a new form field; identifiers are whitelisted and cannot be bound.
		$connection->query( "ALTER TABLE {$table} ADD COLUMN " . secuforfsql_escape_identifier( $column ) . ' text' );
	}
}

/**
 * Build the table name used for a given module and form.
 *
 * @param string $module_name Module identifier.
 * @param string $table_name  Form identifier.
 * @return string
 */
function secuforfsql_external_table_name( $module_name, $table_name ) {
	return secuforfsql_sanitize_identifier( 'secuforfsql_' . $module_name . '_' . $table_name );
}

/**
 * Build the table name used inside the WordPress database.
 *
 * @param string $module_name Module identifier.
 * @param string $table_name  Form identifier.
 * @return string
 */
function secuforfsql_standard_table_name( $module_name, $table_name ) {
	global $wpdb;

	return secuforfsql_sanitize_identifier( 'secuforfsql_standard_' . $wpdb->prefix . $module_name . '_' . $table_name );
}

/**
 * Open a connection to a configured external database.
 *
 * @param array $database Database definition with a plaintext password.
 * @return wpdb|null
 */
function secuforfsql_connect_to_db_module( $database ) {
	return secuforfsql_open_connection( $database );
}

/**
 * List the external databases a module should write to.
 *
 * An empty selection means "no external database", not "all of them".
 *
 * @param string $module_name Module identifier.
 * @return array
 */
function secuforfsql_databases_for_module( $module_name ) {
	$selected = (array) get_option( 'secuforfsql_' . $module_name . '_dbs', array() );

	if ( empty( $selected ) ) {
		return array();
	}

	$result = array();

	foreach ( secuforfsql_get_databases() as $database ) {
		if ( in_array( $database['server'], $selected, true ) ) {
			$result[] = $database;
		}
	}

	return $result;
}

/**
 * Whether submissions should also land in the WordPress database.
 *
 * @return bool
 */
function secuforfsql_use_standard_db() {
	return filter_var( get_option( 'secuforfsql_standard_db' ), FILTER_VALIDATE_BOOLEAN );
}

/**
 * Store the last error so it can be surfaced in the admin.
 *
 * @param string $message Error message.
 * @return void
 */
function secuforfsql_log_error( $message ) {
	update_option( 'secuforfsql_error', $message, false );
}

/**
 * Show and clear the last recorded error.
 *
 * @return void
 */
function secuforfsql_error_notice() {
	$message = get_option( 'secuforfsql_error' );

	if ( empty( $message ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	delete_option( 'secuforfsql_error' );

	echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
}
add_action( 'admin_notices', 'secuforfsql_error_notice' );

/**
 * Create the destination table on every database configured for a module.
 *
 * @param string $table_name  Form identifier.
 * @param array  $table_data  Column names.
 * @param string $module_name Module identifier.
 * @return void
 */
function secuforfsql_create_table_on_db( $table_name, $table_data, $module_name ) {
	$columns  = secuforfsql_table_columns( $table_data, $module_name, $table_name );
	$external = secuforfsql_external_table_name( $module_name, $table_name );

	foreach ( secuforfsql_databases_for_module( $module_name ) as $database ) {
		/**
		 * Short-circuits the table creation on one destination database.
		 *
		 * Lets an extension handle database types this plugin does not speak.
		 * Return true once handled, a WP_Error when handled but failed, or null
		 * to let the plugin use its own MySQL connection.
		 *
		 * @since 1.0.2
		 *
		 * @param null|true|WP_Error $handled     Null by default.
		 * @param array              $database    Database definition, plaintext password.
		 * @param string             $table       Unquoted table name.
		 * @param array              $columns     Payload column names.
		 * @param string             $module_name Module identifier.
		 */
		$handled = apply_filters( 'secuforfsql_pre_create_table', null, $database, $external, $columns, $module_name );

		if ( null !== $handled ) {
			if ( is_wp_error( $handled ) ) {
				secuforfsql_log_error( $handled->get_error_message() );
			}
			continue;
		}

		$connection = secuforfsql_connect_to_db_module( $database );

		if ( ! $connection instanceof wpdb ) {
			continue;
		}

		$table       = secuforfsql_escape_identifier( $external );
		$columns_sql = '`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT, `entry_id` varchar(255) DEFAULT NULL';

		foreach ( $columns as $column ) {
			$columns_sql .= ', ' . secuforfsql_escape_identifier( $column ) . ' text';
		}

		$columns_sql .= ', `created_at` datetime DEFAULT NULL, PRIMARY KEY (`id`)';

		$sql = "CREATE TABLE IF NOT EXISTS {$table} ({$columns_sql}) " . $connection->get_charset_collate();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema statement on a user-configured external connection; identifiers are whitelisted by secuforfsql_escape_identifier() and cannot be bound. dbDelta() does not accept a custom wpdb instance.
		$connection->query( $sql );

		secuforfsql_add_missing_columns( $connection, $external, $columns );
	}

	if ( secuforfsql_use_standard_db() ) {
		secuforfsql_create_table_on_standard_db( $table_name, $table_data, $module_name );
	}
}

/**
 * Insert a submission on every database configured for a module.
 *
 * @param string $table_name   Form identifier.
 * @param array  $table_keys   Column names.
 * @param array  $table_values Column values.
 * @param mixed  $entry_id     Source entry identifier.
 * @param string $module_name  Module identifier.
 * @return void
 */
function secuforfsql_insert_data_on_db( $table_name, $table_keys, $table_values, $entry_id, $module_name ) {
	$values = secuforfsql_build_entry_values( $table_name, $table_keys, $table_values, $entry_id, $module_name );

	if ( empty( $values ) ) {
		return;
	}

	$table = secuforfsql_external_table_name( $module_name, $table_name );

	foreach ( secuforfsql_databases_for_module( $module_name ) as $database ) {
		/**
		 * Short-circuits the insert of a submission on one destination database.
		 *
		 * Return true once handled, a WP_Error when handled but failed, or null
		 * to let the plugin use its own MySQL connection.
		 *
		 * @since 1.0.2
		 *
		 * @param null|true|WP_Error $handled     Null by default.
		 * @param array              $database    Database definition, plaintext password.
		 * @param string             $table       Unquoted table name.
		 * @param array              $values      Column => value.
		 * @param string             $module_name Module identifier.
		 */
		$handled = apply_filters( 'secuforfsql_pre_insert_entry', null, $database, $table, $values, $module_name );

		if ( null !== $handled ) {
			if ( is_wp_error( $handled ) ) {
				secuforfsql_log_error( $handled->get_error_message() );
			}
			continue;
		}

		$connection = secuforfsql_connect_to_db_module( $database );

		if ( ! $connection instanceof wpdb ) {
			continue;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to a user-configured external connection; wpdb::insert() prepares the values.
		if ( false === $connection->insert( $table, $values ) ) {
			secuforfsql_log_error(
				sprintf(
					/* translators: 1: table name, 2: database error message. */
					__( 'Insert failed on %1$s: %2$s', 'secufor-fsql' ),
					$table,
					$connection->last_error
				)
			);
		}
	}

	if ( secuforfsql_use_standard_db() ) {
		secuforfsql_insert_values_on_standard_db( $table_name, $values, $module_name );
	}
}

/**
 * Create the destination table inside the WordPress database.
 *
 * The layout mirrors the external tables so both destinations stay
 * interchangeable.
 *
 * @param string $table_name  Form identifier.
 * @param array  $table_data  Column names.
 * @param string $module_name Module identifier.
 * @return void
 */
function secuforfsql_create_table_on_standard_db( $table_name, $table_data, $module_name ) {
	global $wpdb;

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = secuforfsql_standard_table_name( $module_name, $table_name );
	$columns = secuforfsql_table_columns( $table_data, $module_name, $table_name );

	// dbDelta() parses one column definition per line and expects two spaces
	// before the primary key parenthesis.
	$lines = array( '`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,', '`entry_id` varchar(255) DEFAULT NULL,' );

	foreach ( $columns as $column ) {
		$lines[] = secuforfsql_escape_identifier( $column ) . ' text,';
	}

	// No DEFAULT clause: dbDelta cannot compare CURRENT_TIMESTAMP and would
	// replay an ALTER TABLE on every call. The inserts always set the value.
	$lines[] = '`created_at` datetime DEFAULT NULL,';
	$lines[] = 'PRIMARY KEY  (id)';

	$sql = 'CREATE TABLE ' . $table . " (\n\t" . implode( "\n\t", $lines ) . "\n) " . $wpdb->get_charset_collate() . ';';

	dbDelta( $sql );
}

/**
 * Insert a submission inside the WordPress database.
 *
 * @param string $table_name   Form identifier.
 * @param array  $table_keys   Column names.
 * @param array  $table_values Column values.
 * @param mixed  $entry_id     Source entry identifier.
 * @param string $module_name  Module identifier.
 * @return void
 */
function secuforfsql_insert_data_on_standard_db( $table_name, $table_keys, $table_values, $entry_id, $module_name ) {
	$values = secuforfsql_build_entry_values( $table_name, $table_keys, $table_values, $entry_id, $module_name );

	if ( ! empty( $values ) ) {
		secuforfsql_insert_values_on_standard_db( $table_name, $values, $module_name );
	}
}

/**
 * Insert an already built row inside the WordPress database.
 *
 * @param string $table_name  Form identifier.
 * @param array  $values      Column => value, as built by secuforfsql_build_entry_values().
 * @param string $module_name Module identifier.
 * @return void
 */
function secuforfsql_insert_values_on_standard_db( $table_name, $values, $module_name ) {
	global $wpdb;

	$table = secuforfsql_standard_table_name( $module_name, $table_name );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table; wpdb::insert() prepares the values and there is no cache to invalidate.
	if ( false === $wpdb->insert( $table, $values ) ) {
		secuforfsql_log_error(
			sprintf(
				/* translators: 1: table name, 2: database error message. */
				__( 'Insert failed on %1$s: %2$s', 'secufor-fsql' ),
				$table,
				$wpdb->last_error
			)
		);
	}
}

/**
 * Copy every plugin table from a connection into an array.
 *
 * @param wpdb   $connection  Open connection.
 * @param string $module_name Module identifier.
 * @return array Rows keyed by table name.
 */
function secuforfsql_read_module_tables( $connection, $module_name ) {
	$pattern = $connection->esc_like( 'secuforfsql_' . $module_name . '_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration read on a user-configured connection.
	$tables = $connection->get_col( $connection->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
	$result = array();

	foreach ( (array) $tables as $table_name ) {
		$table = secuforfsql_escape_identifier( $table_name );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Identifier comes from SHOW TABLES on the same connection and is whitelisted; identifiers cannot be bound.
		$result[ $table_name ] = $connection->get_results( "SELECT * FROM {$table}", ARRAY_A );
	}

	return $result;
}

/**
 * Drop every plugin table for a module on a connection.
 *
 * @param wpdb   $connection  Open connection.
 * @param string $module_name Module identifier.
 * @return void
 */
function secuforfsql_drop_module_tables( $connection, $module_name ) {
	$pattern = $connection->esc_like( 'secuforfsql_' . $module_name . '_' ) . '%';

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup read on a user-configured connection.
	$tables = $connection->get_col( $connection->prepare( 'SHOW TABLES LIKE %s', $pattern ) );

	foreach ( (array) $tables as $table_name ) {
		$table = secuforfsql_escape_identifier( $table_name );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Explicit user action to disconnect a database; identifier comes from SHOW TABLES and is whitelisted.
		$connection->query( "DROP TABLE IF EXISTS {$table}" );
	}
}

/**
 * Move existing rows when the set of databases selected for a module changes.
 *
 * @param string $module_name  Module identifier.
 * @param array  $selected_dbs Servers now selected.
 * @param array  $old_dbs      Servers previously selected.
 * @return void
 */
function secuforfsql_update_db_data( $module_name, $selected_dbs, $old_dbs ) {
	global $wpdb;

	$selected_dbs = (array) $selected_dbs;
	$old_dbs      = (array) $old_dbs;
	$added        = array_diff( $selected_dbs, $old_dbs );
	$removed      = array_diff( $old_dbs, $selected_dbs );
	$databases    = secuforfsql_get_databases();
	$table_data   = array();

	foreach ( $databases as $database ) {
		if ( in_array( $database['server'], $old_dbs, true ) && empty( $table_data ) ) {
			$connection = secuforfsql_connect_to_db_module( $database );

			if ( $connection instanceof wpdb ) {
				$table_data = secuforfsql_read_module_tables( $connection, $module_name );
			}
		}

		if ( in_array( $database['server'], $removed, true ) ) {
			$connection = secuforfsql_connect_to_db_module( $database );

			if ( $connection instanceof wpdb ) {
				secuforfsql_drop_module_tables( $connection, $module_name );
			}
		}
	}

	if ( empty( $table_data ) ) {
		$prefix = secuforfsql_standard_table_name( $module_name, '' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration read over custom plugin tables.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );

		foreach ( (array) $tables as $table_name ) {
			$table = secuforfsql_escape_identifier( $table_name );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Identifier comes from SHOW TABLES and is whitelisted; identifiers cannot be bound.
			$table_data[ $table_name ] = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A );
		}
	}

	if ( empty( $added ) || empty( $table_data ) ) {
		return;
	}

	foreach ( $databases as $database ) {
		if ( ! in_array( $database['server'], $added, true ) ) {
			continue;
		}

		$connection = secuforfsql_connect_to_db_module( $database );

		if ( $connection instanceof wpdb ) {
			secuforfsql_copy_tables_to( $connection, $table_data, $module_name );
		}
	}
}

/**
 * Recreate and fill a set of tables on a target connection.
 *
 * @param wpdb   $connection  Target connection.
 * @param array  $table_data  Rows keyed by source table name.
 * @param string $module_name Module identifier.
 * @return void
 */
function secuforfsql_copy_tables_to( $connection, $table_data, $module_name ) {
	$standard_prefix = secuforfsql_standard_table_name( $module_name, '' );

	foreach ( $table_data as $source_name => $rows ) {
		if ( empty( $rows ) || ! is_array( $rows[0] ) ) {
			continue;
		}

		$target_name = $source_name;

		if ( 0 === strpos( $source_name, $standard_prefix ) ) {
			$target_name = secuforfsql_external_table_name( $module_name, substr( $source_name, strlen( $standard_prefix ) ) );
		}

		$table = secuforfsql_escape_identifier( $target_name );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Schema statement on a user-configured connection; identifiers are whitelisted and cannot be bound.
		$connection->query( 'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . secuforfsql_columns_definition( array_keys( $rows[0] ) ) . ');' );

		foreach ( $rows as $row ) {
			if ( ! isset( $row['id'] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpdb::insert() prepares the values.
				$connection->insert( $target_name, $row );
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Identifier is whitelisted; the value is bound by wpdb::prepare().
			$exists = $connection->get_var( $connection->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $row['id'] ) );

			if ( $exists ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpdb::update() prepares the values.
				$connection->update( $target_name, $row, array( 'id' => $row['id'] ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpdb::insert() prepares the values.
				$connection->insert( $target_name, $row );
			}
		}
	}
}

/**
 * Build the column list of a mirrored table.
 *
 * Every payload column is kept as TEXT: the source values are arbitrary form
 * input and guessing a narrower type from the first row silently truncates or
 * rejects the rest.
 *
 * @param array $columns Column names, the first one being the primary key.
 * @return string
 */
function secuforfsql_columns_definition( $columns ) {
	$columns = array_values( (array) $columns );

	if ( empty( $columns ) ) {
		return '`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
	}

	$primary     = array_shift( $columns );
	$definitions = array( secuforfsql_escape_identifier( $primary ) . ' bigint(20) unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY' );

	// Keep the housekeeping columns identical to the dbDelta path, otherwise the
	// next dbDelta() run tries to convert them.
	$fixed_types = array(
		'entry_id'   => 'varchar(255) DEFAULT NULL',
		'created_at' => 'datetime DEFAULT NULL',
	);

	foreach ( $columns as $column ) {
		$type          = isset( $fixed_types[ $column ] ) ? $fixed_types[ $column ] : 'text';
		$definitions[] = secuforfsql_escape_identifier( $column ) . ' ' . $type;
	}

	return implode( ', ', $definitions );
}

/**
 * Mirror the external tables of every active module into the WordPress database.
 *
 * @return void
 */
function secuforfsql_standard_db_update() {
	global $wpdb;

	$active_modules = get_option( 'secuforfsql_active_modules_names', array() );

	foreach ( (array) $active_modules as $module_name ) {
		foreach ( secuforfsql_databases_for_module( $module_name ) as $database ) {
			$connection = secuforfsql_connect_to_db_module( $database );

			if ( ! $connection instanceof wpdb ) {
				continue;
			}

			$source_prefix = 'secuforfsql_' . $module_name . '_';

			foreach ( secuforfsql_read_module_tables( $connection, $module_name ) as $source_name => $rows ) {
				if ( empty( $rows ) || ! is_array( $rows[0] ) ) {
					continue;
				}

				$target_name = secuforfsql_standard_table_name( $module_name, substr( $source_name, strlen( $source_prefix ) ) );
				$table       = secuforfsql_escape_identifier( $target_name );

				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Custom plugin table built from whitelisted identifiers; dbDelta cannot express a dynamic column set.
				$wpdb->query( 'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . secuforfsql_columns_definition( array_keys( $rows[0] ) ) . ');' );

				foreach ( $rows as $row ) {
					if ( ! isset( $row['id'] ) ) {
						continue;
					}

					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Identifier is whitelisted; the value is bound by wpdb::prepare().
					$exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $row['id'] ) );

					if ( ! $exists ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wpdb::insert() prepares the values.
						$wpdb->insert( $target_name, $row );
					}
				}
			}
		}
	}
}

/**
 * Handle the submission of a per-module settings form.
 *
 * @param string   $module_name          Module identifier.
 * @param callable $delete_data_callback Callback clearing the form plugin data.
 * @return void
 */
function secuforfsql_handle_module_submit( $module_name, $delete_data_callback ) {
	$submit_field = 'secuforfsql_' . $module_name . '_submit';

	if ( ! isset( $_POST[ $submit_field ] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to change these settings.', 'secufor-fsql' ) );
	}

	check_admin_referer( 'secuforfsql_nonce_action', 'secuforfsql_nonce' );

	$delete_old_data = isset( $_POST['delete_old_data'] );

	update_option( 'secuforfsql_' . $module_name . '_delete_old_data', $delete_old_data, false );

	$raw_selection = isset( $_POST['selected_dbs'] ) ? wp_unslash( $_POST['selected_dbs'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized on the next line once confirmed to be an array.
	$selected      = is_array( $raw_selection ) ? array_map( 'sanitize_text_field', $raw_selection ) : array();

	if ( empty( $selected ) && ! secuforfsql_use_standard_db() ) {
		add_settings_error( 'secuforfsql', 'secuforfsql_no_db', __( 'Select at least one database, or enable the WordPress database on the main screen.', 'secufor-fsql' ), 'error' );
		return;
	}

	secuforfsql_update_db_data( $module_name, $selected, get_option( 'secuforfsql_' . $module_name . '_dbs', array() ) );

	if ( empty( $selected ) ) {
		delete_option( 'secuforfsql_' . $module_name . '_dbs' );
	} else {
		update_option( 'secuforfsql_' . $module_name . '_dbs', $selected, false );
	}

	if ( $delete_old_data && is_callable( $delete_data_callback ) ) {
		call_user_func( $delete_data_callback );
		add_settings_error( 'secuforfsql', 'secuforfsql_deleted', __( 'Old form data has been deleted.', 'secufor-fsql' ), 'success' );
	}

	add_settings_error( 'secuforfsql', 'secuforfsql_saved', __( 'Settings saved.', 'secufor-fsql' ), 'success' );
}

/**
 * Render a per-module settings screen.
 *
 * @param string   $module_name          Module identifier.
 * @param callable $delete_data_callback Callback clearing the form plugin data.
 * @return void
 */
function secuforfsql_module_menu( $module_name, $delete_data_callback ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	secuforfsql_handle_module_submit( $module_name, $delete_data_callback );

	$submit_field = 'secuforfsql_' . $module_name . '_submit';
	$databases    = secuforfsql_get_databases();
	$selected     = (array) get_option( 'secuforfsql_' . $module_name . '_dbs', array() );
	$delete_old   = (bool) get_option( 'secuforfsql_' . $module_name . '_delete_old_data' );
	$label        = ucwords( str_replace( '_', ' ', $module_name ) );
	?>
	<div class="wrap secuforfsql_module_container">
		<h1 class="secuforfsql_title">
			<?php
			printf(
				/* translators: %s: form plugin name. */
				esc_html__( '%s module', 'secufor-fsql' ),
				esc_html( $label )
			);
			?>
		</h1>

		<?php settings_errors( 'secuforfsql' ); ?>

		<div class="secuforfsql_manage_data">
			<h2><?php esc_html_e( 'Manage data', 'secufor-fsql' ); ?></h2>
			<form method="post" class="secuforfsql_form">
				<?php wp_nonce_field( 'secuforfsql_nonce_action', 'secuforfsql_nonce' ); ?>

				<p>
					<label>
						<input type="checkbox" name="delete_old_data" value="1" <?php checked( $delete_old ); ?>>
						<?php esc_html_e( 'Delete the entries stored by the form plugin', 'secufor-fsql' ); ?>
					</label>
				</p>

				<p><strong><?php esc_html_e( 'Destination databases', 'secufor-fsql' ); ?></strong></p>

				<?php if ( empty( $databases ) ) : ?>
					<p><em><?php esc_html_e( 'No external database configured yet.', 'secufor-fsql' ); ?></em></p>
				<?php else : ?>
					<?php foreach ( $databases as $database ) : ?>
						<label>
							<input type="checkbox" name="selected_dbs[]" value="<?php echo esc_attr( $database['server'] ); ?>" <?php checked( in_array( $database['server'], $selected, true ) ); ?>>
							<?php echo esc_html( $database['server'] . ' - ' . $database['database'] ); ?>
						</label><br>
					<?php endforeach; ?>
				<?php endif; ?>

				<p>
					<button type="submit" name="<?php echo esc_attr( $submit_field ); ?>" class="button button-primary secuforfsql_button_save_module">
						<?php esc_html_e( 'Save', 'secufor-fsql' ); ?>
					</button>
				</p>
			</form>
		</div>
	</div>
	<?php
}
