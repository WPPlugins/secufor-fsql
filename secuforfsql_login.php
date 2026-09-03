<?php
/**
 * Secufor account screen and remote API calls.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the Secufor account screen.
 *
 * @return void
 */
function secuforfsql_login_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$user_info = get_option( 'secuforfsql_user_login' );

	secuforfsql_user_login_help( ! empty( $user_info ) );
	?>
	<div class="wrap" id="secuforfsql-container">
		<h2><?php esc_html_e( 'Log in to Secufor', 'secufor-fsql' ); ?></h2>
		<form id="login-form" method="post" autocomplete="off">
			<?php wp_nonce_field( 'secuforfsql_login_nonce_action', 'secuforfsql_login_nonce' ); ?>
			<p>
				<label for="secuforfsql-username"><?php esc_html_e( 'Username', 'secufor-fsql' ); ?></label>
				<input type="text" id="secuforfsql-username" name="username" required />
			</p>
			<p>
				<label for="secuforfsql-password"><?php esc_html_e( 'Password', 'secufor-fsql' ); ?></label>
				<input type="password" id="secuforfsql-password" name="password" autocomplete="current-password" required />
			</p>
			<p>
				<input type="submit" class="button button-primary" value="<?php esc_attr_e( 'Log in', 'secufor-fsql' ); ?>" />
			</p>
		</form>

		<p>
			<a href="<?php echo esc_url( SECUFORFSQL_API_BASE ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create an account', 'secufor-fsql' ); ?></a>
		</p>

		<?php if ( ! empty( $user_info ) ) : ?>
			<p><button type="button" class="button" id="unregister-button"><?php esc_html_e( 'Disconnect', 'secufor-fsql' ); ?></button></p>
		<?php endif; ?>
	</div>

	<?php if ( ! empty( $user_info ) ) : ?>
		<div class="wrap" id="infoUser">
			<h2><?php esc_html_e( 'Connected account', 'secufor-fsql' ); ?></h2>
			<div id="divInfos">
				<p>
					<?php esc_html_e( 'Username:', 'secufor-fsql' ); ?>
					<?php echo isset( $user_info->name ) ? esc_html( $user_info->name ) : ''; ?>
				</p>
				<p>
					<?php esc_html_e( 'Email:', 'secufor-fsql' ); ?>
					<?php echo isset( $user_info->email ) ? esc_html( $user_info->email ) : ''; ?>
				</p>
			</div>
		</div>
	<?php endif; ?>

	<footer id="secuforfsql-footer">
		<a href="<?php echo esc_url( SECUFORFSQL_API_BASE . '/cgu' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms and conditions', 'secufor-fsql' ); ?></a>
	</footer>
	<?php
}

/**
 * Handle the Secufor login form.
 *
 * Runs on admin requests only and requires the settings capability, so the form
 * is never reachable from the front end.
 *
 * @return void
 */
function secuforfsql_handle_login() {
	if ( ! isset( $_POST['secuforfsql_login_nonce'] ) ) {
		return;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$nonce = sanitize_text_field( wp_unslash( $_POST['secuforfsql_login_nonce'] ) );

	if ( ! wp_verify_nonce( $nonce, 'secuforfsql_login_nonce_action' ) ) {
		return;
	}

	if ( ! isset( $_POST['username'], $_POST['password'] ) ) {
		return;
	}

	$username = sanitize_text_field( wp_unslash( $_POST['username'] ) );

	// The password is forwarded verbatim to the remote API and never rendered.
	$password = wp_unslash( $_POST['password'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Credential passed to the authentication endpoint as-is.

	$token = secuforfsql_login_get_token( $username, $password );

	if ( ! $token ) {
		update_option( 'secuforfsql_login_token', '', false );
		update_option( 'secuforfsql_user_login', '', false );

		add_action(
			'admin_notices',
			static function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Invalid username or password.', 'secufor-fsql' ) . '</p></div>';
			}
		);

		return;
	}

	update_option( 'secuforfsql_login_token', $token, false );
	update_option( 'secuforfsql_user_login', secuforfsql_get_user_info( $token ), false );
}
add_action( 'admin_init', 'secuforfsql_handle_login' );

/**
 * Exchange credentials for a JWT.
 *
 * @param string $username Account name.
 * @param string $password Account password.
 * @return string|false Token on success, false otherwise.
 */
function secuforfsql_login_get_token( $username, $password ) {
	$response = wp_remote_post(
		SECUFORFSQL_API_BASE . '/wp-json/jwt-auth/v1/token',
		array(
			'timeout' => 15,
			'body'    => array(
				'username' => $username,
				'password' => $password,
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return false;
	}

	$data = json_decode( wp_remote_retrieve_body( $response ) );

	if ( empty( $data->token ) ) {
		return false;
	}

	return $data->token;
}

/**
 * Fetch the profile attached to a token.
 *
 * @param string $token JWT.
 * @return object|false
 */
function secuforfsql_get_user_info( $token ) {
	$response = wp_remote_get(
		SECUFORFSQL_API_BASE . '/wp-json/wp/v2/users/me?context=edit',
		array(
			'timeout' => 15,
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
		)
	);

	if ( is_wp_error( $response ) ) {
		return false;
	}

	return json_decode( wp_remote_retrieve_body( $response ) );
}

/**
 * Clear the stored Secufor session.
 *
 * @return void
 */
function secuforfsql_unregister() {
	check_ajax_referer( 'secuforfsql_unregister_action', 'nonce' );

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( esc_html__( 'You are not allowed to do that.', 'secufor-fsql' ), 403 );
	}

	update_option( 'secuforfsql_login_token', '', false );
	update_option( 'secuforfsql_user_login', '', false );

	wp_send_json_success( esc_html__( 'Account disconnected.', 'secufor-fsql' ) );
}
add_action( 'wp_ajax_secuforfsql_unregister_action', 'secuforfsql_unregister' );
