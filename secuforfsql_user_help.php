<?php
/**
 * Onboarding message shown on the account screen.
 *
 * @package Secufor_FSQL
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Print the onboarding message for logged-out users.
 *
 * @param bool $is_logged Whether a Secufor account is already linked.
 * @return void
 */
function secuforfsql_user_login_help( $is_logged ) {
	if ( $is_logged ) {
		return;
	}
	?>
	<div class="secuforfsql-login-page">
		<p class="secuforfsql-login-message">
			<?php esc_html_e( 'Welcome to Secufor FSQL. This plugin connects your WordPress site to your Secufor account.', 'secufor-fsql' ); ?>
			<br>
			<?php esc_html_e( 'To get started, log in with your Secufor account below.', 'secufor-fsql' ); ?>
			<br>
			<a class="secuforfsql-create-account-link" href="<?php echo esc_url( SECUFORFSQL_API_BASE ); ?>" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Create an account', 'secufor-fsql' ); ?>
			</a>
		</p>
	</div>
	<?php
}
