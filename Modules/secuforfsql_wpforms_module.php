<?php
/**
 * WPForms bridge.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the WPForms settings screen.
 *
 * @return void
 */
function secuforfsql_wpforms_menu() {
	secuforfsql_module_menu( 'wpforms', 'secuforfsql_delete_old_forms_data_wpforms' );
}

/**
 * Remove every entry stored by WPForms.
 *
 * @return void
 */
function secuforfsql_delete_old_forms_data_wpforms() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off maintenance action on another plugin's table; there is no API for a bulk purge.
	$wpdb->query( "DELETE FROM {$wpdb->prefix}wpforms_entries" );
}

/**
 * WPForms submission hook.
 *
 * Runs on wpforms_process_complete rather than wpforms_process: only the former
 * receives the real entry id. On wpforms_process the entry is not stored yet and
 * $entry['id'] holds the form id, so deleting by it would remove an unrelated
 * submission.
 *
 * @param array $fields    Submitted fields.
 * @param array $entry     Raw entry.
 * @param array $form_data Form definition.
 * @param int   $entry_id  Stored entry id, 0 when WPForms Lite did not store one.
 * @return void
 */
function secuforfsql_save_form_entry_wpforms( $fields, $entry, $form_data, $entry_id = 0 ) {
	global $wpdb;

	$table_name   = 'form_' . $form_data['id'];
	$table_keys   = array();
	$table_values = array();

	foreach ( (array) $fields as $field ) {
		$table_keys[]   = isset( $field['name'] ) ? $field['name'] : '';
		$table_values[] = isset( $field['value'] ) ? $field['value'] : '';
	}

	if ( empty( $table_keys ) ) {
		return;
	}

	secuforfsql_create_table_on_db( $table_name, $table_keys, 'wpforms' );
	secuforfsql_insert_data_on_db( $table_name, $table_keys, $table_values, $entry_id, 'wpforms' );

	if ( ! get_option( 'secuforfsql_save_in_exention' ) && $entry_id ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing the copy WPForms just stored; wpdb::delete() prepares the values.
		$wpdb->delete( $wpdb->prefix . 'wpforms_entries', array( 'entry_id' => $entry_id ), array( '%d' ) );
	}
}
add_action( 'wpforms_process_complete', 'secuforfsql_save_form_entry_wpforms', 10, 4 );
