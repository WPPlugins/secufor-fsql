<?php
/**
 * Admin asset loading.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the current admin screen belongs to this plugin.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return bool
 */
function secuforfsql_is_plugin_screen( $hook_suffix ) {
	return false !== strpos( (string) $hook_suffix, SECUFORFSQL_MENU_SLUG );
}

/**
 * Enqueue the plugin scripts on its own screens only.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function secuforfsql_enqueue_javascript( $hook_suffix ) {
	if ( ! secuforfsql_is_plugin_screen( $hook_suffix ) ) {
		return;
	}

	wp_enqueue_script(
		'secuforfsql-login',
		SECUFORFSQL_URL . 'javascript/login.js',
		array(),
		SECUFORFSQL_VERSION,
		true
	);

	wp_localize_script(
		'secuforfsql-login',
		'secuforfsqlLogin',
		array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( 'secuforfsql_unregister_action' ),
			'errorMessage' => __( 'An error occurred. Please try again.', 'secufor-fsql' ),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'secuforfsql_enqueue_javascript' );

/**
 * Enqueue the plugin styles on its own screens only.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function secuforfsql_enqueue_styles( $hook_suffix ) {
	if ( ! secuforfsql_is_plugin_screen( $hook_suffix ) ) {
		return;
	}

	$stylesheets = array(
		'secuforfsql-home'     => 'css/homePage.css',
		'secuforfsql-login'    => 'css/loginPage.css',
		'secuforfsql-module'   => 'css/modulePage.css',
		'secuforfsql-database' => 'css/databasePage.css',
		'secuforfsql-help'     => 'css/userHelp.css',
	);

	foreach ( $stylesheets as $handle => $relative_path ) {
		wp_enqueue_style( $handle, SECUFORFSQL_URL . $relative_path, array(), SECUFORFSQL_VERSION );
	}
}
add_action( 'admin_enqueue_scripts', 'secuforfsql_enqueue_styles' );
