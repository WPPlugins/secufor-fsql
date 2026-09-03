<?php
/**
 * Gravity Forms bridge.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Gravity Forms settings screen.
 *
 * @return void
 */
function secuforfsql_gravity_menu() {
	secuforfsql_module_menu( 'gravity_forms', 'secuforfsql_delete_old_forms_data_gravity' );
}

/**
 * Remove every entry stored by Gravity Forms.
 *
 * @return void
 */
function secuforfsql_delete_old_forms_data_gravity() {
	if ( ! class_exists( 'GFAPI' ) ) {
		return;
	}

	foreach ( (array) GFAPI::get_forms() as $form ) {
		if ( GFAPI::count_entries( $form['id'] ) < 1 ) {
			continue;
		}

		foreach ( (array) GFAPI::get_entries( $form['id'] ) as $entry ) {
			GFAPI::delete_entry( $entry['id'] );
		}
	}
}

/**
 * Gravity Forms submission hook.
 *
 * @param array $entry Entry data.
 * @param array $form  Form definition.
 * @return void
 */
function secuforfsql_save_form_entry_gravity( $entry, $form ) {
	$table_name   = 'gravity_' . $form['id'];
	$table_keys   = array();
	$table_values = array();
	$entry_id     = isset( $entry['id'] ) ? $entry['id'] : 0;

	foreach ( (array) $entry as $key => $value ) {
		$table_keys[]   = $key;
		$table_values[] = $value;
	}

	if ( empty( $table_keys ) ) {
		return;
	}

	secuforfsql_create_table_on_db( $table_name, $table_keys, 'gravity_forms' );
	secuforfsql_insert_data_on_db( $table_name, $table_keys, $table_values, $entry_id, 'gravity_forms' );
}
add_action( 'gform_after_submission', 'secuforfsql_save_form_entry_gravity', 10, 2 );
