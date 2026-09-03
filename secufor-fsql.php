<?php
/**
 * Plugin Name:       Secufor FSQL
 * Plugin URI:        https://secufor.net
 * Description:       Send WordPress form submissions (Forminator, Formidable Forms, WPForms, Gravity Forms) straight to an external or internal database.
 * Version:           1.0.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Secufor
 * Author URI:        https://secufor.net/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       secufor-fsql
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SECUFORFSQL_VERSION', '1.0.1' );
define( 'SECUFORFSQL_FILE', __FILE__ );
define( 'SECUFORFSQL_DIR', plugin_dir_path( __FILE__ ) );
define( 'SECUFORFSQL_URL', plugin_dir_url( __FILE__ ) );
define( 'SECUFORFSQL_API_BASE', 'https://secufor.net' );
define( 'SECUFORFSQL_MENU_SLUG', 'secufor-fsql' );

require_once SECUFORFSQL_DIR . 'includes/secuforfsql-crypto.php';
require_once SECUFORFSQL_DIR . 'includes/secuforfsql-connection.php';
require_once SECUFORFSQL_DIR . 'secuforfsql_modules.php';
require_once SECUFORFSQL_DIR . 'secuforfsql_db_connect.php';
require_once SECUFORFSQL_DIR . 'secuforfsql_user_help.php';
require_once SECUFORFSQL_DIR . 'secuforfsql_login.php';
require_once SECUFORFSQL_DIR . 'secuforfsql_enqueue_handler.php';
require_once SECUFORFSQL_DIR . 'Modules/secuforfsql_forminator_module.php';
require_once SECUFORFSQL_DIR . 'Modules/secuforfsql_formidableforms_module.php';
require_once SECUFORFSQL_DIR . 'Modules/secuforfsql_wpforms_module.php';
require_once SECUFORFSQL_DIR . 'Modules/secuforfsql_gravity_module.php';

/**
 * Describe the form plugins this plugin can bridge.
 *
 * @return array Module definitions keyed by module id.
 */
function secuforfsql_module_registry() {
	return array(
		'forminator'       => array(
			'label'     => __( 'Forminator', 'secufor-fsql' ),
			'page'      => 'secufor-fsql-forminator',
			'callback'  => 'secuforfsql_forminator_menu',
			'basenames' => array( 'forminator/forminator.php' ),
		),
		'formidable_forms' => array(
			'label'     => __( 'Formidable Forms', 'secufor-fsql' ),
			'page'      => 'secufor-fsql-formidableforms',
			'callback'  => 'secuforfsql_formidable_forms_menu',
			'basenames' => array( 'formidable/formidable.php' ),
		),
		'wpforms'          => array(
			'label'     => __( 'WPForms', 'secufor-fsql' ),
			'page'      => 'secufor-fsql-wpforms',
			'callback'  => 'secuforfsql_wpforms_menu',
			'basenames' => array( 'wpforms-lite/wpforms.php', 'wpforms/wpforms.php' ),
		),
		'gravity_forms'    => array(
			'label'     => __( 'Gravity Forms', 'secufor-fsql' ),
			'page'      => 'secufor-fsql-gravity',
			'callback'  => 'secuforfsql_gravity_menu',
			'basenames' => array( 'gravityforms/gravityforms.php' ),
		),
	);
}

/**
 * Whether at least one of the given plugin basenames is active.
 *
 * @param array $basenames Plugin basenames to test.
 * @return bool
 */
function secuforfsql_is_any_plugin_active( $basenames ) {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	foreach ( $basenames as $basename ) {
		if ( is_plugin_active( $basename ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Register the admin menu and its submenus.
 *
 * @return void
 */
function secuforfsql_main_menu() {
	add_menu_page(
		__( 'Secufor FSQL', 'secufor-fsql' ),
		__( 'Secufor FSQL', 'secufor-fsql' ),
		'manage_options',
		SECUFORFSQL_MENU_SLUG,
		'secuforfsql_menu',
		'dashicons-database'
	);

	add_submenu_page(
		SECUFORFSQL_MENU_SLUG,
		__( 'Secufor Account', 'secufor-fsql' ),
		__( 'Secufor Account', 'secufor-fsql' ),
		'manage_options',
		'secufor-fsql-login',
		'secuforfsql_login_page'
	);

	$module_names = array_keys( secuforfsql_module_registry() );

	if ( get_option( 'secuforfsql_modules_names' ) !== $module_names ) {
		update_option( 'secuforfsql_modules_names', $module_names, false );
	}

	$active_module_names = array();

	foreach ( secuforfsql_module_registry() as $module_id => $module ) {
		if ( secuforfsql_is_any_plugin_active( $module['basenames'] ) ) {
			add_submenu_page(
				SECUFORFSQL_MENU_SLUG,
				$module['label'],
				$module['label'],
				'manage_options',
				$module['page'],
				$module['callback']
			);

			$active_module_names[] = $module_id;
		}
	}

	if ( get_option( 'secuforfsql_active_modules_names' ) !== $active_module_names ) {
		update_option( 'secuforfsql_active_modules_names', $active_module_names, false );
	}

	add_submenu_page(
		SECUFORFSQL_MENU_SLUG,
		__( 'Database connection', 'secufor-fsql' ),
		__( 'Database connection', 'secufor-fsql' ),
		'manage_options',
		'secufor-fsql-db-conn',
		'secuforfsql_db_connect_menu'
	);
}
add_action( 'admin_menu', 'secuforfsql_main_menu' );

/**
 * Count the module submenus currently registered.
 *
 * @return int
 */
function secuforfsql_count_submenu() {
	global $submenu;

	$count = 0;

	if ( isset( $submenu[ SECUFORFSQL_MENU_SLUG ] ) && is_array( $submenu[ SECUFORFSQL_MENU_SLUG ] ) ) {
		$count = count( $submenu[ SECUFORFSQL_MENU_SLUG ] );
	}

	// Subtract the home, account and database-connection entries.
	return max( 0, $count - 3 );
}

/**
 * Whether every active module has at least one database selected.
 *
 * @return bool
 */
function secuforfsql_check_extension_db_nb() {
	$active_module_names = get_option( 'secuforfsql_active_modules_names', array() );

	if ( empty( $active_module_names ) || ! is_array( $active_module_names ) ) {
		return false;
	}

	foreach ( $active_module_names as $module_name ) {
		$databases = get_option( 'secuforfsql_' . $module_name . '_dbs', array() );

		if ( empty( $databases ) ) {
			return false;
		}
	}

	return true;
}

/**
 * Handle the settings form on the plugin home screen.
 *
 * @return void
 */
function secuforfsql_handle_settings_submit() {
	if ( ! isset( $_POST['secuforfsql_submit_settings'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to change these settings.', 'secufor-fsql' ) );
	}

	check_admin_referer( 'secuforfsql_settings_action', 'secuforfsql_settings_nonce' );

	$use_standard_db    = isset( $_POST['standard_db'] );
	$save_in_extensions = isset( $_POST['in_extension'] );

	update_option( 'secuforfsql_save_in_exention', $save_in_extensions, false );
	update_option( 'secuforfsql_standard_db', $use_standard_db, false );

	if ( $use_standard_db ) {
		secuforfsql_standard_db_update();
	}

	add_settings_error( 'secuforfsql', 'secuforfsql_saved', __( 'Settings saved.', 'secufor-fsql' ), 'success' );
}

/**
 * Render the plugin home screen.
 *
 * @return void
 */
function secuforfsql_menu() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	secuforfsql_handle_settings_submit();

	// Make sure submissions always have a destination before rendering the form.
	if ( ! secuforfsql_use_standard_db() && ! secuforfsql_check_extension_db_nb() ) {
		update_option( 'secuforfsql_standard_db', true, false );
		add_settings_error(
			'secuforfsql',
			'secuforfsql_fallback_db',
			__( 'No destination database was selected, so the WordPress database has been enabled to avoid losing submissions.', 'secufor-fsql' ),
			'warning'
		);
	}

	$use_standard_db    = (bool) get_option( 'secuforfsql_standard_db' );
	$save_in_extensions = (bool) get_option( 'secuforfsql_save_in_exention' );
	$module_registry    = secuforfsql_module_registry();
	?>
	<div class="wrap">
		<?php settings_errors( 'secuforfsql' ); ?>
		<div class="secuforfsql_header">
			<h1 class="secuforfsql_home_title"><?php esc_html_e( 'Secufor FSQL', 'secufor-fsql' ); ?></h1>
			<p class="secuforfsql_subtitle"><?php esc_html_e( 'Welcome to Secufor FSQL', 'secufor-fsql' ); ?></p>
		</div>

		<div class="secuforfsql_section">
			<h2 class="secuforfsql_section-title"><?php esc_html_e( 'Settings', 'secufor-fsql' ); ?></h2>
			<form method="post" class="secuforfsql_form">
				<?php wp_nonce_field( 'secuforfsql_settings_action', 'secuforfsql_settings_nonce' ); ?>
				<label class="secuforfsql_label">
					<input type="checkbox" name="standard_db" class="secuforfsql_checkbox" <?php checked( $use_standard_db ); ?>>
					<?php esc_html_e( 'Use the WordPress database as well', 'secufor-fsql' ); ?>
				</label>
				<br>
				<label class="secuforfsql_label">
					<input type="checkbox" name="in_extension" class="secuforfsql_checkbox" <?php checked( $save_in_extensions ); ?>>
					<?php esc_html_e( 'Also keep the entries inside the form plugin (not recommended)', 'secufor-fsql' ); ?>
				</label>
				<br>
				<p>
					<input type="submit" name="secuforfsql_submit_settings" value="<?php esc_attr_e( 'Save', 'secufor-fsql' ); ?>" class="button button-primary" id="secuforfsql_settings-save">
				</p>
			</form>
		</div>

		<div class="secuforfsql_section">
			<h2 class="secuforfsql_section-title"><?php esc_html_e( 'Overview', 'secufor-fsql' ); ?></h2>
			<p class="secuforfsql_active-menu-count">
				<?php
				printf(
					/* translators: %d: number of active form-plugin modules. */
					esc_html__( 'Active modules: %d', 'secufor-fsql' ),
					(int) secuforfsql_count_submenu()
				);
				?>
			</p>
			<div class="secuforfsql_module-info">
				<?php foreach ( $module_registry as $module ) : ?>
					<?php $is_active = secuforfsql_is_any_plugin_active( $module['basenames'] ); ?>
					<p class="secuforfsql_module-status">
						<?php echo esc_html( $module['label'] ); ?>:
						<span class="secuforfsql_module-status-secuforfsql <?php echo esc_attr( $is_active ? 'secuforfsql_active-secuforfsql' : 'secuforfsql_inactive-secuforfsql' ); ?>">
							<?php echo $is_active ? esc_html__( 'Active', 'secufor-fsql' ) : esc_html__( 'Inactive', 'secufor-fsql' ); ?>
						</span>
					</p>
				<?php endforeach; ?>
			</div>
		</div>
	</div>
	<?php
}
