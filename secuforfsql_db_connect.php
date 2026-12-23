<?php
/**
 * External database connection screen.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database engines the plugin can talk to.
 *
 * The plugin itself speaks MySQL only, because it routes queries through wpdb.
 *
 * @return array Engine identifiers.
 */
function secuforfsql_supported_db_types() {
	/**
	 * Filters the database engines offered on the connection screen.
	 *
	 * An extension adding an engine must also handle it through the
	 * secuforfsql_pre_test_connection, secuforfsql_pre_create_table,
	 * secuforfsql_pre_insert_entry and secuforfsql_pre_export_tables filters.
	 *
	 * @since 1.0.2
	 *
	 * @param array $types Engine identifiers.
	 */
	$types = apply_filters( 'secuforfsql_supported_db_types', array( 'mysql' ) );

	return array_values( array_unique( array_map( 'sanitize_key', (array) $types ) ) );
}

/**
 * Human-readable name of a database engine.
 *
 * @param string $type Engine identifier.
 * @return string
 */
function secuforfsql_db_type_label( $type ) {
	/**
	 * Filters the display names of the database engines.
	 *
	 * @since 1.0.2
	 *
	 * @param array $labels Engine identifier => display name.
	 */
	$labels = (array) apply_filters( 'secuforfsql_db_type_labels', array( 'mysql' => 'MySQL / MariaDB' ) );

	return isset( $labels[ $type ] ) ? (string) $labels[ $type ] : (string) $type;
}

/**
 * Open a connection to an external database and register it.
 *
 * @param string $server   Host name.
 * @param string $user     User name.
 * @param string $password Password.
 * @param string $database Database name.
 * @param string $db_type  Engine identifier.
 * @return string Empty string on success, a translated error message otherwise.
 */
function secuforfsql_db_connect( $server, $user, $password, $database, $db_type = 'mysql' ) {
	if ( ! in_array( $db_type, secuforfsql_supported_db_types(), true ) ) {
		return __( 'This database type is not supported.', 'secufor-fsql' );
	}

	if ( '' === $server || '' === $database ) {
		return __( 'The server and database name are both required.', 'secufor-fsql' );
	}

	$definition = array(
		'server'   => $server,
		'user'     => $user,
		'password' => $password,
		'database' => $database,
		'dbType'   => $db_type,
	);

	/**
	 * Short-circuits the connection test of a database being added.
	 *
	 * Return an empty string when the connection works, an error message when
	 * it does not, or null to let the plugin test a MySQL connection itself.
	 *
	 * @since 1.0.2
	 *
	 * @param null|string|WP_Error $result Null by default.
	 * @param array       $definition Database definition, plaintext password.
	 */
	$pre = apply_filters( 'secuforfsql_pre_test_connection', null, $definition );

	if ( is_wp_error( $pre ) ) {
		return $pre->get_error_message();
	}

	if ( null !== $pre ) {
		if ( '' !== (string) $pre ) {
			return (string) $pre;
		}
	} else {
		$connection = secuforfsql_open_connection( $definition );

		if ( ! $connection instanceof wpdb ) {
			return __( 'Could not connect to the database with these credentials.', 'secufor-fsql' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connectivity probe on a user-supplied external connection; there is nothing to cache.
		$probe = $connection->get_results( 'SHOW TABLES', ARRAY_A );

		if ( is_null( $probe ) ) {
			return __( 'Connected, but the table list could not be read. Check the user privileges.', 'secufor-fsql' );
		}
	}

	$databases   = secuforfsql_get_databases();
	$databases[] = $definition;

	secuforfsql_save_databases( $databases );

	return '';
}

/**
 * Read every table of an external database.
 *
 * @param array $database Database definition.
 * @return array Rows keyed by table name.
 */
function secuforfsql_export_tables_from_db( $database ) {
	/**
	 * Short-circuits the export of a database.
	 *
	 * Return the rows keyed by table name, or null to let the plugin read a
	 * MySQL database itself.
	 *
	 * @since 1.0.2
	 *
	 * @param null|array $tables   Null by default.
	 * @param array      $database Database definition, plaintext password.
	 */
	$pre = apply_filters( 'secuforfsql_pre_export_tables', null, $database );

	if ( is_array( $pre ) ) {
		return $pre;
	}

	$connection = secuforfsql_connect_to_db_module( $database );

	if ( ! $connection instanceof wpdb ) {
		return array();
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export routine on an external connection; caching would defeat the purpose.
	$tables   = $connection->get_col( 'SHOW TABLES' );
	$exported = array();

	foreach ( (array) $tables as $table_name ) {
		$table = '`' . str_replace( '`', '``', $table_name ) . '`';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table identifier comes from SHOW TABLES on the same connection and is backtick-escaped; identifiers cannot be bound as parameters.
		$exported[ $table_name ] = $connection->get_results( "SELECT * FROM {$table}", ARRAY_A );
	}

	return $exported;
}

/**
 * Stream the contents of an external database as a CSV download.
 *
 * @param array $database Database definition.
 * @return void
 */
function secuforfsql_export_db_csv( $database ) {
	$tables = secuforfsql_export_tables_from_db( $database );

	if ( empty( $tables ) ) {
		add_settings_error(
			'secuforfsql',
			'secuforfsql_export_empty',
			__( 'Nothing to export: the database could not be read or contains no table.', 'secufor-fsql' ),
			'error'
		);
		return;
	}

	$filename = sanitize_file_name( $database['server'] . '_' . $database['database'] . '_' . gmdate( 'Ymd-His' ) . '.csv' );

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

	// phpcs:ignore WordPress.WP.AlternativeFunctions -- Writing to the response body, not the filesystem; WP_Filesystem cannot stream a download.
	$output = fopen( 'php://output', 'w' );

	// phpcs:disable WordPress.WP.AlternativeFunctions -- Writing to the response body opened above, not to the filesystem.
	foreach ( $tables as $table_name => $rows ) {
		// Empty escape character: values are quoted the RFC 4180 way only, so that
		// a backslash followed by a quote cannot unbalance the file.
		fputcsv( $output, array( '# table', $table_name ), ',', '"', '' );

		if ( empty( $rows ) ) {
			fwrite( $output, "\n" );
			continue;
		}

		fputcsv( $output, array_keys( $rows[0] ), ',', '"', '' );

		foreach ( $rows as $row ) {
			fputcsv( $output, array_map( 'strval', $row ), ',', '"', '' );
		}

		fwrite( $output, "\n" );
	}

	fclose( $output );
	// phpcs:enable WordPress.WP.AlternativeFunctions
	exit;
}

/**
 * Handle the export button on the database screen.
 *
 * @return void
 */
function secuforfsql_post_export() {
	if ( ! isset( $_POST['secuforfsql_export_form'] ) ) {
		return;
	}

	if ( ! is_admin() ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to export these databases.', 'secufor-fsql' ) );
	}

	check_admin_referer( 'secuforfsql_form_action', 'secuforfsql_nonce' );

	$index     = isset( $_POST['secuforfsql_db_index'] ) ? absint( wp_unslash( $_POST['secuforfsql_db_index'] ) ) : -1;
	$databases = secuforfsql_get_databases();

	if ( ! isset( $databases[ $index ] ) ) {
		add_settings_error( 'secuforfsql', 'secuforfsql_export_unknown', __( 'Unknown database.', 'secufor-fsql' ), 'error' );
		return;
	}

	secuforfsql_export_db_csv( $databases[ $index ] );
}
// Hooked early: the CSV sets its own headers, so nothing may have been sent yet.
add_action( 'admin_init', 'secuforfsql_post_export' );

/**
 * Handle the "connect" form on the database screen.
 *
 * @return void
 */
function secuforfsql_post_connect() {
	if ( ! isset( $_POST['secuforfsql_submit_form'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to add a database.', 'secufor-fsql' ) );
	}

	check_admin_referer( 'secuforfsql_form_action', 'secuforfsql_nonce' );

	$server   = isset( $_POST['server'] ) ? sanitize_text_field( wp_unslash( $_POST['server'] ) ) : '';
	$user     = isset( $_POST['user'] ) ? sanitize_text_field( wp_unslash( $_POST['user'] ) ) : '';
	$database = isset( $_POST['database'] ) ? sanitize_text_field( wp_unslash( $_POST['database'] ) ) : '';
	$db_type  = isset( $_POST['db_type'] ) ? sanitize_key( wp_unslash( $_POST['db_type'] ) ) : 'mysql';

	// Passwords are only unslashed: sanitize_text_field() would silently strip
	// or mangle legitimate characters and break the connection.
	$password = isset( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Credential passed straight to the database driver, never rendered.

	$error = secuforfsql_db_connect( $server, $user, $password, $database, $db_type );

	if ( '' !== $error ) {
		// The message may carry a database driver error: settings_errors() does not escape it.
		add_settings_error( 'secuforfsql', 'secuforfsql_connect_failed', esc_html( $error ), 'error' );
		return;
	}

	add_settings_error( 'secuforfsql', 'secuforfsql_connect_ok', __( 'Database connected.', 'secufor-fsql' ), 'success' );
}

/**
 * Handle the "disconnect" form on the database screen.
 *
 * @return void
 */
function secuforfsql_post_disconnect() {
	if ( ! isset( $_POST['disconnect_form'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to remove a database.', 'secufor-fsql' ) );
	}

	check_admin_referer( 'secuforfsql_form_action', 'secuforfsql_nonce' );

	$raw = isset( $_POST['disconnect_servers'] ) ? wp_unslash( $_POST['disconnect_servers'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized on the next line once confirmed to be an array.

	if ( ! is_array( $raw ) || empty( $raw ) ) {
		return;
	}

	$to_remove = array_map( 'sanitize_text_field', $raw );
	$databases = secuforfsql_get_databases();

	$databases = array_filter(
		$databases,
		static function ( $database ) use ( $to_remove ) {
			return ! in_array( $database['server'], $to_remove, true );
		}
	);

	secuforfsql_save_databases( $databases );

	// Drop the server from every module selection, otherwise those modules keep
	// pointing at a database that no longer exists and stop writing anywhere.
	foreach ( (array) get_option( 'secuforfsql_modules_names', array() ) as $module_name ) {
		$option_name = 'secuforfsql_' . $module_name . '_dbs';
		$selection   = (array) get_option( $option_name, array() );
		$kept        = array_values( array_diff( $selection, $to_remove ) );

		if ( $kept === $selection ) {
			continue;
		}

		if ( empty( $kept ) ) {
			delete_option( $option_name );
		} else {
			update_option( $option_name, $kept, false );
		}
	}

	add_settings_error( 'secuforfsql', 'secuforfsql_disconnect_ok', __( 'Database removed.', 'secufor-fsql' ), 'success' );
}

/**
 * Render the database connection screen.
 *
 * @return void
 */
function secuforfsql_db_connect_menu() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	secuforfsql_post_connect();
	secuforfsql_post_disconnect();

	$databases = secuforfsql_get_databases();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Database connection', 'secufor-fsql' ); ?></h1>
		<?php settings_errors( 'secuforfsql' ); ?>

		<?php if ( ! empty( $databases ) ) : ?>
			<div class="secuforfsql_section">
				<h2 class="secuforfsql_section-title"><?php esc_html_e( 'Connected databases', 'secufor-fsql' ); ?></h2>
				<div class="secuforfsql_database-list">
					<?php foreach ( $databases as $index => $database ) : ?>
						<div class="secuforfsql_database-info">
							<p><strong><?php esc_html_e( 'Server:', 'secufor-fsql' ); ?></strong> <?php echo esc_html( $database['server'] ); ?></p>
							<p><strong><?php esc_html_e( 'User:', 'secufor-fsql' ); ?></strong> <?php echo esc_html( $database['user'] ); ?></p>
							<p><strong><?php esc_html_e( 'Database:', 'secufor-fsql' ); ?></strong> <?php echo esc_html( $database['database'] ); ?></p>
							<p><strong><?php esc_html_e( 'Type:', 'secufor-fsql' ); ?></strong> <?php echo esc_html( secuforfsql_db_type_label( $database['dbType'] ) ); ?></p>
							<form method="post">
								<?php wp_nonce_field( 'secuforfsql_form_action', 'secuforfsql_nonce' ); ?>
								<input type="hidden" name="secuforfsql_db_index" value="<?php echo esc_attr( $index ); ?>" />
								<p><input type="submit" name="secuforfsql_export_form" value="<?php esc_attr_e( 'Export as CSV', 'secufor-fsql' ); ?>" class="button secuforfsql_button" /></p>
							</form>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		<?php else : ?>
			<p><?php esc_html_e( 'No databases connected.', 'secufor-fsql' ); ?></p>
		<?php endif; ?>

		<form class="secuforfsql_section" method="post" autocomplete="off">
			<?php wp_nonce_field( 'secuforfsql_form_action', 'secuforfsql_nonce' ); ?>
			<h2 class="secuforfsql_section-title"><?php esc_html_e( 'Add a database', 'secufor-fsql' ); ?></h2>
			<div class="secuforfsql_inline-form">
				<p>
					<label for="db_type"><?php esc_html_e( 'Database type:', 'secufor-fsql' ); ?></label>
					<select name="db_type" id="db_type" class="secuforfsql_select-db-type">
						<?php foreach ( secuforfsql_supported_db_types() as $type ) : ?>
							<option value="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( secuforfsql_db_type_label( $type ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p><label for="server"><?php esc_html_e( 'Server:', 'secufor-fsql' ); ?></label><input type="text" name="server" id="server" class="secuforfsql_input" required /></p>
				<p><label for="user"><?php esc_html_e( 'User:', 'secufor-fsql' ); ?></label><input type="text" name="user" id="user" class="secuforfsql_input" autocomplete="off" /></p>
				<p><label for="password"><?php esc_html_e( 'Password:', 'secufor-fsql' ); ?></label><input type="password" name="password" id="password" class="secuforfsql_input" autocomplete="new-password" /></p>
				<p><label for="database"><?php esc_html_e( 'Database:', 'secufor-fsql' ); ?></label><input type="text" name="database" id="database" class="secuforfsql_input" required /></p>
				<?php
				/**
				 * Fires after the fields of the "Add a database" form.
				 *
				 * @since 1.0.2
				 */
				do_action( 'secuforfsql_db_form_after_fields' );
				?>
			</div>
			<p><input type="submit" name="secuforfsql_submit_form" value="<?php esc_attr_e( 'Connect', 'secufor-fsql' ); ?>" class="button button-primary secuforfsql_button" /></p>
		</form>

		<?php if ( ! empty( $databases ) ) : ?>
			<form class="secuforfsql_section" method="post">
				<?php wp_nonce_field( 'secuforfsql_form_action', 'secuforfsql_nonce' ); ?>
				<h2 class="secuforfsql_section-title"><?php esc_html_e( 'Disconnect databases', 'secufor-fsql' ); ?></h2>
				<?php foreach ( $databases as $database ) : ?>
					<label>
						<input type="checkbox" name="disconnect_servers[]" value="<?php echo esc_attr( $database['server'] ); ?>">
						<?php echo esc_html( $database['server'] ); ?>
					</label><br>
				<?php endforeach; ?>
				<p><input type="submit" name="disconnect_form" value="<?php esc_attr_e( 'Disconnect', 'secufor-fsql' ); ?>" class="button secuforfsql_button" /></p>
			</form>
		<?php endif; ?>
	</div>
	<?php
}
