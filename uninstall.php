<?php
/**
 * Uninstall routine.
 *
 * Runs when the plugin is deleted from the Plugins screen, not when it is
 * merely deactivated.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$secuforfsql_options = array(
	'secuforfsql_login_token',
	'secuforfsql_user_login',
	// Legacy options from earlier versions, removed here so nothing is left behind.
	'secuforfsql_is_installed',
	'secuforfsql_is_alone',
	'secuforfsql_dbs',
	'secuforfsql_modules_names',
	'secuforfsql_active_modules_names',
	'secuforfsql_standard_db',
	'secuforfsql_save_in_exention',
	'secuforfsql_nb_db',
	'secuforfsql_error',
	'secuforfsql_fallback_key',
	'secuforfsql_credentials_encrypted',
	'secuforfsql_forminator_form_before_handle_submit',
);

foreach ( array( 'forminator', 'formidable_forms', 'wpforms', 'gravity_forms' ) as $secuforfsql_module ) {
	$secuforfsql_options[] = 'secuforfsql_' . $secuforfsql_module . '_dbs';
	$secuforfsql_options[] = 'secuforfsql_' . $secuforfsql_module . '_delete_old_data';
}

foreach ( $secuforfsql_options as $secuforfsql_option ) {
	delete_option( $secuforfsql_option );
}

// Drop the mirror tables created inside the WordPress database.
global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall routine over the plugin's own tables.
$secuforfsql_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', 'secuforfsql_standard_' . $wpdb->esc_like( $wpdb->prefix ) . '%' ) );

foreach ( (array) $secuforfsql_tables as $secuforfsql_table ) {
	$secuforfsql_quoted = '`' . preg_replace( '/[^A-Za-z0-9_]/', '_', $secuforfsql_table ) . '`';

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Identifier comes from SHOW TABLES and is whitelisted; identifiers cannot be bound.
	$wpdb->query( "DROP TABLE IF EXISTS {$secuforfsql_quoted}" );
}

// Legacy transient from earlier versions.
delete_transient( 'secuforfsql_install_check' );

unset( $secuforfsql_options, $secuforfsql_option, $secuforfsql_module, $secuforfsql_tables, $secuforfsql_table, $secuforfsql_quoted );
