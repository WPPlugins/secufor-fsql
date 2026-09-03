<?php
/**
 * Forminator bridge.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Forminator settings screen.
 *
 * @return void
 */
function secuforfsql_forminator_menu() {
	secuforfsql_module_menu( 'forminator', 'secuforfsql_delete_old_forms_data_forminator' );
}

/**
 * Copy the latest Forminator entry of a form to the configured databases.
 *
 * @param int $module_id Forminator form id.
 * @return void
 */
function secuforfsql_save_form_data_forminator( $module_id ) {
	if ( ! class_exists( 'Forminator_API' ) ) {
		return;
	}

	$forms = Forminator_API::get_forms();

	foreach ( (array) $forms as $form ) {
		if ( (int) $form->id !== (int) $module_id ) {
			continue;
		}

		$entries = Forminator_API::get_entries( $form->id );

		if ( empty( $entries[0] ) ) {
			return;
		}

		$entry        = $entries[0];
		$table_name   = 'form_' . $form->id;
		$table_keys   = array();
		$table_values = array();
		$entry_id     = isset( $entry->entry_id ) ? $entry->entry_id : 0;

		if ( ! empty( $entry->meta_data ) && is_array( $entry->meta_data ) ) {
			foreach ( $entry->meta_data as $key => $value ) {
				$table_keys[]   = $key;
				$table_values[] = isset( $value['value'] ) ? $value['value'] : null;
			}
		}

		if ( empty( $table_keys ) ) {
			return;
		}

		secuforfsql_create_table_on_db( $table_name, $table_keys, 'forminator' );
		secuforfsql_insert_data_on_db( $table_name, $table_keys, $table_values, $entry_id, 'forminator' );

		// Only drop the source entry once the copy is on its way out.
		if ( ! get_option( 'secuforfsql_save_in_exention' ) ) {
			Forminator_API::delete_entries( $form->id, $entry_id );
		}

		return;
	}
}

/**
 * Remove every entry stored by Forminator.
 *
 * @return void
 */
function secuforfsql_delete_old_forms_data_forminator() {
	if ( ! class_exists( 'Forminator_API' ) ) {
		return;
	}

	foreach ( (array) Forminator_API::get_forms() as $form ) {
		if ( Forminator_API::count_entries( $form->id ) < 1 ) {
			continue;
		}

		foreach ( (array) Forminator_API::get_entries( $form->id ) as $entry ) {
			Forminator_API::delete_entries( $form->id, $entry->entry_id );
		}
	}
}

/**
 * Forminator submission hook.
 *
 * @param int $module_id Forminator form id.
 * @return void
 */
function secuforfsql_forminator_after_save_entry( $module_id ) {
	secuforfsql_save_form_data_forminator( $module_id );
}
add_action( 'forminator_form_after_save_entry', 'secuforfsql_forminator_after_save_entry', 10, 1 );
