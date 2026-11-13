<?php

namespace Sibooking\Admin;

use Sibooking\Includes\AiConnections;
use Sibooking\Model\Capabilities;
use Sibooking\Model\Mcp\Tools;

/**
 * Rentals > Settings > AI connections: the one switch for the public rental tools (Model\Mcp\Tools),
 * the address to paste into an AI app, and what the tools can do. A panel the settings shell mounts as
 * a tab (`.sib-extra-tab`, after Advanced, in the Advanced group of the grouped column).
 */
class AiConnectionsSettings {

	const TAB           = 'ai-connections';
	const NONCE         = 'sibooking_ai_connections';
	const SETTINGS_PAGE = 'sibooking-settings';

	public function init() {
		add_action( 'admin_footer', [ $this, 'settings_tab' ] );
		add_action( 'admin_post_' . self::NONCE, [ $this, 'save' ] );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::SETTINGS_PAGE . '&sib_tab=' . self::TAB );
	}

	private function on_settings_page() {
		// Read-only screen detection (which admin page this is, sanitised); nothing is saved.
		return isset( $_GET['page'] ) && sanitize_text_field( wp_unslash( $_GET['page'] ) ) === self::SETTINGS_PAGE; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
	}

	/** Printed at the foot of the Settings page; sibooking-admin.js mounts it as a tab. */
	public function settings_tab() {
		if ( ! $this->on_settings_page() || ! current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) ) {
			return;
		}
		echo '<div id="sib-ai-connections-tab" class="sib-extra-tab" data-slug="' . esc_attr( self::TAB ) . '" data-group="advanced" data-label="' . esc_attr__( 'AI connections', 'sales-igniter-rentals-bookings-lite' ) . '" data-after="' . esc_attr__( 'Advanced', 'sales-igniter-rentals-bookings-lite' ) . '">';
		$this->render();
		echo '</div>';
	}

	public function render() {
		$on    = Tools::publicEnabled();
		$tools = [];
		foreach ( Tools::storefrontTools() as $spec ) {
			$tools[] = $spec->title;
		}
		?>
		<div class="sib-ai-connections">
			<div class="sib-title-row">
				<div>
					<h2><?php esc_html_e( 'AI connections', 'sales-igniter-rentals-bookings-lite' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Let AI assistants such as Claude, ChatGPT and Copilot look up your rentals for the people who use them: find a rental, check free dates, give the exact price and hand over a link to book. They connect with MCP, the standard way AI apps talk to websites.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
				</div>
				<?php // Read-only: the flag save() redirects back with after its nonce check; it only picks a notice to show. ?>
				<?php if ( isset( $_GET['sib_saved'] ) && self::TAB === sanitize_key( wp_unslash( $_GET['sib_saved'] ) ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the "saved" flag save() redirects back with; it only picks a notice to show ?>
					<div class="notice notice-success is-dismissible sib-inline-notice"><p><?php esc_html_e( 'AI connections saved.', 'sales-igniter-rentals-bookings-lite' ); ?></p></div>
				<?php endif; ?>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::NONCE ); ?>" />
				<?php wp_nonce_field( self::NONCE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Public rental tools', 'sales-igniter-rentals-bookings-lite' ); ?></th>
						<td>
							<label><input type="checkbox" name="sibooking_ai_public_tools" value="yes" <?php checked( $on ); ?> /> <?php esc_html_e( 'Let AI assistants use your public rental tools', 'sales-igniter-rentals-bookings-lite' ); ?></label>
							<p class="description"><?php esc_html_e( 'They see only what any visitor of your shop sees: rental names, descriptions, prices, free dates and links. Never customers, orders or exact stock. Nothing is booked until the shopper checks out on your site.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="sib-ai-url"><?php esc_html_e( 'Connection address', 'sales-igniter-rentals-bookings-lite' ); ?></label></th>
						<td>
							<input type="text" id="sib-ai-url" class="large-text code" readonly="readonly" value="<?php echo esc_attr( AiConnections::url() ); ?>" />
							<p class="description">
								<?php if ( $on ) : ?>
									<?php esc_html_e( 'Paste this address where the AI app adds a custom connector (an MCP server). No sign-in is needed.', 'sales-igniter-rentals-bookings-lite' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'This address answers once the switch above is on and saved.', 'sales-igniter-rentals-bookings-lite' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'What they can do', 'sales-igniter-rentals-bookings-lite' ); ?></th>
						<td>
							<ul class="ul-disc">
								<?php foreach ( $tools as $title ) : ?>
									<li><?php echo esc_html( $title ); ?></li>
								<?php endforeach; ?>
							</ul>
							<p class="description"><?php esc_html_e( 'Each address may ask 60 times a minute and all assistants together 600 times an hour.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save AI connections', 'sales-igniter-rentals-bookings-lite' ); ?></button></p>
			</form>
			<?php
			/**
			 * After the AI connections form: add-ons print their own sections here, each with its own form
			 * and save handler. Back on this tab, `sib_saved=ai-connections` in the address shows the
			 * "AI connections saved." notice.
			 *
			 * @since 1.0.26
			 */
			do_action( 'sibooking_ai_connections_sections' );
			?>
		</div>
		<?php
	}

	public function save() {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$on = isset( $_POST['sibooking_ai_public_tools'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['sibooking_ai_public_tools'] ) );
		update_option( Tools::OPTION, $on ? 'yes' : 'no', true );
		wp_safe_redirect( add_query_arg( 'sib_saved', self::TAB, self::url() ) );
		exit;
	}
}
