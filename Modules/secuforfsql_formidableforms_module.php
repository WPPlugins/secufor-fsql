<?php
/**
 * Formidable Forms bridge.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Formidable Forms settings screen.
 *
 * @return void
 */
function secuforfsql_formidable_forms_menu() {
	secuforfsql_module_menu( 'formidable_forms', 'secuforfsql_delete_old_forms_data_formidable' );
}

/**
 * Copy a Formidable entry to the configured databases.
 *
 * @param int $form_id  Form id.
 * @param int $entry_id Entry id.
 * @return void
 */
function secuforfsql_save_form_data_formidable( $form_id, $entry_id ) {
	if ( ! class_exists( 'FrmEntryMeta' ) ) {
		return;
	}

	$entry_data   = FrmEntryMeta::getAll( array( 'it.item_id' => $entry_id ) );
	$table_keys   = array();
	$table_values = array();

	foreach ( (array) $entry_data as $data ) {
		$table_keys[]   = $data->field_name . '_' . $data->field_id;
		$table_values[] = $data->meta_value;
	}

	if ( empty( $table_keys ) ) {
		return;
	}

	secuforfsql_create_table_on_db( 'form_' . $form_id, $table_keys, 'formidable_forms' );
	secuforfsql_insert_data_on_db( 'form_' . $form_id, $table_keys, $table_values, $entry_id, 'formidable_forms' );

	if ( ! get_option( 'secuforfsql_save_in_exention' ) && class_exists( 'FrmEntry' ) ) {
		FrmEntry::destroy( $entry_id );
	}
}

/**
 * Remove every entry stored by Formidable Forms.
 *
 * @return void
 */
function secuforfsql_delete_old_forms_data_formidable() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off maintenance action on another plugin's tables; there is no API for a bulk purge.
	$wpdb->query( "DELETE FROM {$wpdb->prefix}frm_item_metas" );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
	$wpdb->query( "DELETE FROM {$wpdb->prefix}frm_items" );
}

/**
 * Formidable submission hook.
 *
 * @param int $entry_id Entry id.
 * @param int $form_id  Form id.
 * @return void
 */
function secuforfsql_formidable_handle_data( $entry_id, $form_id ) {
	secuforfsql_save_form_data_formidable( $form_id, $entry_id );
}
add_action( 'frm_after_create_entry', 'secuforfsql_formidable_handle_data', 30, 2 );
add_action( 'frm_after_update_entry', 'secuforfsql_formidable_handle_data', 30, 2 );
