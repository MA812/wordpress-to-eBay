<?php
/**
 * Settings screen: WooCommerce > Export to eBay.
 *
 * @package WC_eBay_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin settings page and its form handlers.
 */
class WCEC_Admin_Settings {

	const PAGE = 'wcec';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		foreach ( array( 'save', 'connect', 'disconnect', 'refresh_account', 'opt_in', 'create_location', 'import_now', 'test', 'debug_report', 'refresh_limits' ) as $action ) {
			add_action( 'admin_post_wcec_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
	}

	/**
	 * URL of the settings page.
	 *
	 * @param string $tab Tab.
	 * @return string
	 */
	public static function url( $tab = '' ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		return $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
	}

	/**
	 * Add the submenu under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', 'Export to eBay', 'Export to eBay', 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Admin CSS/JS (settings, product and order screens).
	 *
	 * @param string $hook Current screen hook.
	 */
	public static function assets( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$ours   = false !== strpos( (string) $hook, self::PAGE ) || ( $screen && in_array( $screen->id, array( 'product', 'edit-product', 'edit-product_cat', 'shop_order', 'woocommerce_page_wc-orders' ), true ) );
		if ( ! $ours ) {
			return;
		}
		wp_enqueue_style( 'wcec-admin', WCEC_URL . 'assets/admin.css', array(), WCEC_VERSION );
		wp_enqueue_script( 'wcec-admin', WCEC_URL . 'assets/admin.js', array( 'jquery' ), WCEC_VERSION, true );
		wp_localize_script(
			'wcec-admin',
			'wcecAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wcec_ajax' ),
				'i18n'    => array(
					'searching'    => __( 'Searching…', 'wc-ebay-connector' ),
					'noResult'     => __( 'No suggestion.', 'wc-ebay-connector' ),
					'loading'      => __( 'Loading…', 'wc-ebay-connector' ),
					'working'      => __( 'Sending to eBay…', 'wc-ebay-connector' ),
					'needCategory' => __( 'Enter an eBay category number first.', 'wc-ebay-connector' ),
					'required'     => __( 'required', 'wc-ebay-connector' ),
					'remove'       => __( 'Remove', 'wc-ebay-connector' ),
					'confirmEnd'   => __( 'End this listing on eBay?', 'wc-ebay-connector' ),
					'copied'       => __( 'Copied!', 'wc-ebay-connector' ),
					'chars'        => __( 'characters', 'wc-ebay-connector' ),
					'anyway'       => __( 'Publish anyway', 'wc-ebay-connector' ),
				),
			)
		);
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'connection', 'listings', 'sync', 'debug' ), true ) ? $tab : 'connection';
	}

	/**
	 * Render the page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$tab  = self::current_tab();
		$tabs = array(
			'connection' => __( 'Connection', 'wc-ebay-connector' ),
			'listings'   => __( 'Listings', 'wc-ebay-connector' ),
			'sync'       => __( 'Sync & orders', 'wc-ebay-connector' ),
			'debug'      => __( 'Debugging', 'wc-ebay-connector' ),
		);
		echo '<div class="wrap wcec-settings"><h1>' . esc_html( 'Export to eBay' ) . '</h1>';
		self::oauth_notice();
		if ( 'debug' !== $tab && WCEC_Debug::is_on() ) {
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html( WCEC_Debug::status_text() ),
				esc_url( self::url( 'debug' ) ),
				esc_html__( 'Debugging settings', 'wc-ebay-connector' )
			);
		}
		echo '<nav class="nav-tab-wrapper woo-nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab %s">%s</a>', esc_url( self::url( $key ) ), $key === $tab ? 'nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'render_' . $tab ) );
		echo '</div>';
	}

	/**
	 * Result of the OAuth redirect.
	 */
	private static function oauth_notice() {
		$result = isset( $_GET['wcec_oauth'] ) ? sanitize_key( wp_unslash( $_GET['wcec_oauth'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $result ) {
			return;
		}
		$messages = array(
			'connected' => array( 'success', __( 'Your eBay account is connected. Go to the “Listings” tab to choose your policies and location.', 'wc-ebay-connector' ) ),
			'declined'  => array( 'warning', __( 'Authorization was declined on eBay.', 'wc-ebay-connector' ) ),
			'bad_state' => array( 'error', __( 'Connection link expired or invalid. Click “Connect to eBay” again.', 'wc-ebay-connector' ) ),
			'error'     => array( 'error', (string) get_transient( 'wcec_oauth_error' ) ),
		);
		if ( isset( $messages[ $result ] ) && '' !== $messages[ $result ][1] ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $messages[ $result ][0] ), esc_html( $messages[ $result ][1] ) );
		}
	}

	/**
	 * Hidden fields + nonce for an admin-post form.
	 *
	 * @param string $action Action suffix.
	 * @param string $tab    Tab to return to.
	 */
	private static function form_fields( $action, $tab ) {
		echo '<input type="hidden" name="action" value="wcec_' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( 'wcec_' . $action );
	}

	/**
	 * Small inline form with one button.
	 *
	 * @param string $action Action suffix.
	 * @param string $tab    Tab.
	 * @param string $label  Button label.
	 * @param string $class  Button class.
	 */
	private static function button_form( $action, $tab, $label, $class = 'button' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcec-inline-form">';
		self::form_fields( $action, $tab );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * <select> helper.
	 *
	 * @param string $name     Field name.
	 * @param array  $options  value => label.
	 * @param string $selected Selected value.
	 * @param string $empty    Label of an empty first option ('' for none).
	 */
	private static function select( $name, array $options, $selected, $empty = '' ) {
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $name ) . '">';
		if ( '' !== $empty ) {
			echo '<option value="">' . esc_html( $empty ) . '</option>';
		}
		foreach ( $options as $value => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $value ), selected( (string) $selected, (string) $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Yes/no checkbox helper.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 */
	private static function checkbox( $key, $label ) {
		printf(
			'<label><input type="checkbox" name="%1$s" value="yes" %2$s> %3$s</label>',
			esc_attr( $key ),
			checked( WCEC_Settings::is_yes( $key ), true, false ),
			esc_html( $label )
		);
	}

	/**
	 * Date and time of the last connection check, with its result.
	 */
	private static function render_last_check() {
		$last = WCEC_Auth::last_check();
		if ( ! $last ) {
			echo '<p class="wcec-last-check">' . esc_html__( 'Last connection check: none yet.', 'wc-ebay-connector' ) . '</p>';
			return;
		}
		$when    = sprintf(
			/* translators: 1: date, 2: time. */
			__( '%1$s at %2$s', 'wc-ebay-connector' ),
			wp_date( get_option( 'date_format' ), $last['time'] ),
			wp_date( get_option( 'time_format' ), $last['time'] )
		);
		$sources = array(
			'manual'  => __( 'manual test', 'wc-ebay-connector' ),
			'connect' => __( 'when connecting', 'wc-ebay-connector' ),
			'auto'    => __( 'automatic, during an exchange with eBay', 'wc-ebay-connector' ),
		);
		$source  = isset( $sources[ $last['source'] ] ) ? $sources[ $last['source'] ] : $sources['auto'];
		if ( $last['ok'] ) {
			echo '<p class="wcec-last-check">';
			printf(
				/* translators: 1: date and time, 2: how the check was made. */
				esc_html__( 'Last connection check: %1$s – connection OK (%2$s).', 'wc-ebay-connector' ),
				esc_html( $when ),
				esc_html( $source )
			);
		} else {
			echo '<p class="wcec-last-check wcec-ko">';
			printf(
				/* translators: 1: date and time, 2: how the check was made, 3: error message. */
				esc_html__( 'Last connection check: %1$s – failed (%2$s): %3$s', 'wc-ebay-connector' ),
				esc_html( $when ),
				esc_html( $source ),
				esc_html( $last['message'] )
			);
		}
		echo '</p>';
	}

	/**
	 * Connection tab.
	 */
	private static function render_connection() {
		$s      = WCEC_Settings::get();
		$creds  = WCEC_Settings::credentials();
		$status = WCEC_Auth::status();
		$https  = 0 === strpos( WCEC_Auth::callback_url(), 'https://' );
		?>
		<div class="wcec-card">
			<h2><?php esc_html_e( 'Connection status', 'wc-ebay-connector' ); ?></h2>
			<?php if ( $status['connected'] ) : ?>
				<p class="wcec-ok">
					<?php
					printf(
						/* translators: 1: environment, 2: date. */
						esc_html__( 'Connected to eBay (%1$s) since %2$s.', 'wc-ebay-connector' ),
						esc_html( 'production' === $status['env'] ? 'production' : 'sandbox' ),
						esc_html( wp_date( get_option( 'date_format' ), $status['connected_at'] ) )
					);
					if ( $status['refresh_expires_at'] ) {
						echo ' ';
						printf(
							/* translators: %s: date. */
							esc_html__( 'Authorization valid until %s (remember to reconnect before then).', 'wc-ebay-connector' ),
							esc_html( wp_date( get_option( 'date_format' ), $status['refresh_expires_at'] ) )
						);
					}
					?>
				</p>
				<?php self::render_last_check(); ?>
				<p>
					<?php self::button_form( 'test', 'connection', __( 'Test connection', 'wc-ebay-connector' ) ); ?>
					<?php self::button_form( 'connect', 'connection', __( 'Reconnect', 'wc-ebay-connector' ) ); ?>
					<?php self::button_form( 'disconnect', 'connection', __( 'Disconnect', 'wc-ebay-connector' ), 'button button-link-delete' ); ?>
				</p>
			<?php else : ?>
				<p class="wcec-ko"><?php esc_html_e( 'Not connected.', 'wc-ebay-connector' ); ?></p>
				<?php
				if ( WCEC_Auth::last_check() ) {
					self::render_last_check();
				}
				?>
				<?php if ( WCEC_Settings::has_credentials() ) : ?>
					<p><?php self::button_form( 'connect', 'connection', __( 'Connect to eBay', 'wc-ebay-connector' ), 'button button-primary' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'First save the credentials of your eBay application below.', 'wc-ebay-connector' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::form_fields( 'save', 'connection' ); ?>
			<h2><?php esc_html_e( 'eBay application', 'wc-ebay-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Create an application on developer.ebay.com (free), then copy its keys here. Sandbox and Production keys are different.', 'wc-ebay-connector' ); ?>
			</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="environment"><?php esc_html_e( 'Environment', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php
						self::select(
							'environment',
							array(
								'sandbox'    => __( 'Sandbox (tests, no real sales)', 'wc-ebay-connector' ),
								'production' => __( 'Production (real listings)', 'wc-ebay-connector' ),
							),
							$s['environment']
						);
						?>
						<p class="description"><?php esc_html_e( 'Changing the environment requires reconnecting.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="client_id"><?php esc_html_e( 'App ID (Client ID)', 'wc-ebay-connector' ); ?></label></th>
					<td><input type="text" class="regular-text code" name="client_id" id="client_id" value="<?php echo esc_attr( $creds['client_id'] ); ?>" autocomplete="off"></td>
				</tr>
				<tr>
					<th scope="row"><label for="client_secret"><?php esc_html_e( 'Cert ID (Client Secret)', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<input type="password" class="regular-text code" name="client_secret" id="client_secret" value="" autocomplete="new-password" placeholder="<?php echo $creds['client_secret'] ? esc_attr__( '•••••••• (saved)', 'wc-ebay-connector' ) : ''; ?>">
						<?php if ( $creds['client_secret'] ) : ?>
							<p class="description"><?php esc_html_e( 'Leave empty to keep the saved key.', 'wc-ebay-connector' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="ru_name"><?php esc_html_e( 'RuName (eBay Redirect URL name)', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<input type="text" class="regular-text code" name="ru_name" id="ru_name" value="<?php echo esc_attr( $creds['ru_name'] ); ?>" autocomplete="off">
						<p class="description"><?php esc_html_e( 'On developer.ebay.com: User Tokens > “Get a Token from eBay via Your Application” > add a Redirect URL. Its name looks like “First_Last-App-SBX-abcdef”.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Your auth accepted URL', 'wc-ebay-connector' ); ?></th>
					<td>
						<input type="text" readonly class="large-text code wcec-copy" value="<?php echo esc_attr( WCEC_Auth::callback_url() ); ?>">
						<p class="description"><?php esc_html_e( 'Paste into the “Your auth accepted URL” field of the Redirect URL (RuName) on eBay. Click the field to copy.', 'wc-ebay-connector' ); ?></p>
						<?php if ( ! $https ) : ?>
							<p class="wcec-ko"><?php esc_html_e( 'Warning: eBay requires an HTTPS address. Enable SSL on your site.', 'wc-ebay-connector' ); ?></p>
						<?php endif; ?>
						<?php if ( '' === (string) get_option( 'permalink_structure' ) ) : ?>
							<p class="wcec-ko"><?php esc_html_e( 'Warning: enable “pretty” permalinks (Settings > Permalinks, e.g. “Post name”) to get an address without “?”, which eBay accepts.', 'wc-ebay-connector' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Your auth declined URL', 'wc-ebay-connector' ); ?></th>
					<td><input type="text" readonly class="large-text code wcec-copy" value="<?php echo esc_attr( add_query_arg( 'wcec_oauth', 'declined', self::url( 'connection' ) ) ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Your privacy policy URL', 'wc-ebay-connector' ); ?></th>
					<td><input type="text" readonly class="large-text code wcec-copy" value="<?php echo esc_attr( get_privacy_policy_url() ? get_privacy_policy_url() : home_url( '/' ) ); ?>"></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'wc-ebay-connector' ) ); ?>
		</form>

		<div class="wcec-card">
			<h2><?php esc_html_e( 'Account deletion notifications (required in production)', 'wc-ebay-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'eBay only activates production keys once this address is validated. On developer.ebay.com: Application Keys > Notifications (Alerts & Notifications) > “Marketplace account deletion”: choose “Notifications”, enter an email address, then paste these two values and save. The plugin answers eBay’s test automatically and anonymises the orders of buyers who close their account.', 'wc-ebay-connector' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Marketplace account deletion notification endpoint', 'wc-ebay-connector' ); ?></th>
					<td><input type="text" readonly class="large-text code wcec-copy" value="<?php echo esc_attr( WCEC_Account_Deletion::endpoint_url() ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Verification token', 'wc-ebay-connector' ); ?></th>
					<td><input type="text" readonly class="large-text code wcec-copy" value="<?php echo esc_attr( WCEC_Account_Deletion::token() ); ?>"></td>
				</tr>
			</table>
		</div>
		<?php
	}

	/**
	 * Selling limits box at the top of the Listings tab.
	 */
	private static function render_limits() {
		$limits = WCEC_Limits::get();
		$market = WCEC_Settings::marketplace();
		$site   = WCEC_Settings::is_sandbox() ? 'www.sandbox.ebay.com' : $market['site'];
		if ( is_wp_error( $limits ) ) {
			$class = 'notice-warning';
			$text  = sprintf(
				/* translators: %s: error message. */
				__( 'Selling limits could not be read from eBay: %s', 'wc-ebay-connector' ),
				$limits->get_error_message()
			);
		} else {
			$low   = ( null !== $limits['qty_left'] && null !== $limits['qty_limit'] && $limits['qty_left'] <= 0.2 * $limits['qty_limit'] )
				|| ( null !== $limits['amount_left'] && null !== $limits['amount_limit'] && $limits['amount_left'] <= 0.2 * $limits['amount_limit'] );
			$class = $low ? 'notice-warning' : 'notice-info';
			$text  = WCEC_Limits::describe( $limits );
		}
		?>
		<div class="notice inline <?php echo esc_attr( $class ); ?> wcec-limits">
			<p>
				<strong><?php esc_html_e( 'eBay selling limits:', 'wc-ebay-connector' ); ?></strong>
				<?php echo esc_html( $text ); ?>
				<?php if ( ! is_wp_error( $limits ) ) : ?>
					<span class="description">
						<?php
						printf(
							/* translators: %s: time. */
							esc_html__( '(read from eBay at %s)', 'wc-ebay-connector' ),
							esc_html( wp_date( get_option( 'time_format' ), $limits['time'] ) )
						);
						?>
					</span>
				<?php endif; ?>
			</p>
			<?php if ( ! is_wp_error( $limits ) && WCEC_Limits::has_limit( $limits ) ) : ?>
				<p class="description"><?php esc_html_e( 'eBay counts every unit offered in your live listings plus the units sold this month. Before a publication that would go over, Export to eBay warns you.', 'wc-ebay-connector' ); ?></p>
			<?php endif; ?>
			<?php if ( ! is_wp_error( $limits ) && '' !== $limits['error'] ) : ?>
				<p class="description wcec-warn"><?php echo esc_html( $limits['error'] ); ?></p>
			<?php endif; ?>
			<p>
				<?php self::button_form( 'refresh_limits', 'listings', __( 'Refresh', 'wc-ebay-connector' ), 'button button-small' ); ?>
				<a href="<?php echo esc_url( 'https://' . $site . '/mys/overview' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See or raise your limits on eBay', 'wc-ebay-connector' ); ?> ↗</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Listings tab.
	 */
	private static function render_listings() {
		$s         = WCEC_Settings::get();
		$connected = WCEC_Auth::is_connected();
		$market    = WCEC_Settings::marketplace();
		$policies  = array();
		$locations = array();
		$errors    = array();
		if ( $connected ) {
			foreach ( array( 'fulfillment', 'payment', 'return' ) as $type ) {
				$list = WCEC_Account::policies( $type );
				if ( is_wp_error( $list ) ) {
					$errors[ $list->get_error_message() ] = true;
					$list                                = array();
				}
				$policies[ $type ] = $list;
			}
			$locations = WCEC_Account::locations();
			if ( is_wp_error( $locations ) ) {
				$errors[ $locations->get_error_message() ] = true;
				$locations                                = array();
			}
		}
		$store_currency = get_woocommerce_currency();
		?>
		<?php if ( ! $connected ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'First connect the store to eBay (Connection tab) to load your policies and locations.', 'wc-ebay-connector' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $errors ) : ?>
			<div class="notice notice-error inline">
				<p><strong><?php esc_html_e( 'eBay answered:', 'wc-ebay-connector' ); ?></strong> <?php echo esc_html( implode( ' | ', array_keys( $errors ) ) ); ?></p>
				<p><?php esc_html_e( 'If your business policies are not enabled, click below, then create them in My eBay > Account > Business policies.', 'wc-ebay-connector' ); ?></p>
				<p><?php self::button_form( 'opt_in', 'listings', __( 'Enable business policies on my eBay account', 'wc-ebay-connector' ) ); ?></p>
			</div>
		<?php endif; ?>

		<?php
		if ( $connected ) {
			self::render_limits();
		}
		?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::form_fields( 'save', 'listings' ); ?>
			<h2><?php esc_html_e( 'eBay site and policies', 'wc-ebay-connector' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="marketplace"><?php esc_html_e( 'eBay site', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php self::select( 'marketplace', wp_list_pluck( WCEC_Settings::marketplaces(), 'label' ), $s['marketplace'] ); ?>
						<p class="description">
							<?php
							printf(
								/* translators: 1: currency, 2: language. */
								esc_html__( 'Listing currency: %1$s – language: %2$s.', 'wc-ebay-connector' ),
								esc_html( $market['currency'] ),
								esc_html( $market['lang'] )
							);
							?>
						</p>
					</td>
				</tr>
				<?php
				$labels = array(
					'fulfillment' => __( 'Shipping policy', 'wc-ebay-connector' ),
					'payment'     => __( 'Payment policy', 'wc-ebay-connector' ),
					'return'      => __( 'Return policy', 'wc-ebay-connector' ),
				);
				foreach ( $labels as $type => $label ) :
					$key = $type . '_policy';
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td>
							<?php if ( ! empty( $policies[ $type ] ) ) : ?>
								<?php self::select( $key, $policies[ $type ], $s[ $key ], __( '— Choose —', 'wc-ebay-connector' ) ); ?>
							<?php else : ?>
								<input type="text" class="regular-text code" name="<?php echo esc_attr( $key ); ?>" id="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $s[ $key ] ); ?>" placeholder="<?php esc_attr_e( 'Policy ID', 'wc-ebay-connector' ); ?>">
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><label for="location_key"><?php esc_html_e( 'Inventory location', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php if ( $locations ) : ?>
							<?php self::select( 'location_key', $locations, $s['location_key'], __( '— Choose —', 'wc-ebay-connector' ) ); ?>
						<?php else : ?>
							<input type="text" class="regular-text code" name="location_key" id="location_key" value="<?php echo esc_attr( $s['location_key'] ); ?>">
							<p class="description"><?php esc_html_e( 'No location found: create one with the form further down.', 'wc-ebay-connector' ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Listing defaults', 'wc-ebay-connector' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="default_category"><?php esc_html_e( 'Default eBay category', 'wc-ebay-connector' ); ?></label></th>
					<td>
						 <input type="text" class="code wcec-num" name="default_category" id="default_category" value="<?php echo esc_attr( $s['default_category'] ); ?>">
						<p class="description"><?php esc_html_e( 'Category number used when neither the product nor its WooCommerce category has one. You can also link an eBay category to each WooCommerce category (Products > Categories).', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_condition"><?php esc_html_e( 'Default condition', 'wc-ebay-connector' ); ?></label></th>
					<td><?php self::select( 'default_condition', WCEC_Settings::conditions(), $s['default_condition'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Manufacturer part number', 'wc-ebay-connector' ); ?></th>
					<td>
						<?php self::checkbox( 'mpn_from_sku', __( 'Use the product SKU as the manufacturer part number when none is entered', 'wc-ebay-connector' ) ); ?>
						<p class="description">
							<?php
							printf(
								/* translators: %s: name of the item specific on the selected eBay site. */
								esc_html__( 'Fills the “%s” item specific, which eBay shows to buyers and uses in search. A part number typed in the product’s eBay tab always wins. Live listings receive it at their next full update (“Update on eBay” button or bulk action).', 'wc-ebay-connector' ),
								esc_html( $market['mpn'] )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="rate_mode"><?php esc_html_e( 'Exchange rate', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php
						$rate_auto = 'auto' === $s['rate_mode'];
						$rate_info = WCEC_Rates::info();
						self::select(
							'rate_mode',
							array(
								'auto'   => __( 'Automatic – ECB reference rate, updated every day', 'wc-ebay-connector' ),
								'manual' => __( 'Manual – I enter the rate myself', 'wc-ebay-connector' ),
							),
							$s['rate_mode']
						);
						?>
						<p>
							<?php
							printf(
								/* translators: 1: store currency, 2: input, 3: eBay currency. */
								esc_html__( '1 %1$s = %2$s %3$s', 'wc-ebay-connector' ),
								esc_html( $store_currency ),
								'<input type="text" class="wcec-num" name="price_multiplier" id="price_multiplier" value="' . esc_attr( $s['price_multiplier'] ) . '"' . ( $rate_auto && WCEC_Rates::needed() ? ' readonly' : '' ) . '>',
								esc_html( $market['currency'] )
							);
							?>
							<?php if ( WCEC_Rates::needed() ) : ?>
								<button type="submit" class="button" name="wcec_rate_now" value="1"><?php esc_html_e( 'Download today’s ECB rate', 'wc-ebay-connector' ); ?></button>
							<?php endif; ?>
						</p>
						<?php if ( ! WCEC_Rates::needed() ) : ?>
							<p class="description"><?php esc_html_e( 'Your store and eBay use the same currency: no conversion is needed.', 'wc-ebay-connector' ); ?></p>
						<?php else : ?>
							<p class="description">
								<?php
								printf(
									/* translators: %s: link to the ECB XML file. */
									esc_html__( 'Source: %s', 'wc-ebay-connector' ),
									'<a href="' . esc_url( WCEC_Rates::source_url() ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( WCEC_Rates::source_url() ) . '</code></a>'
								);
								?>
							</p>
							<?php if ( $rate_info['rate'] > 0 && $rate_info['from'] === $store_currency && $rate_info['to'] === $market['currency'] ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: 1: ECB date, 2: store currency, 3: rate, 4: eBay currency, 5: download date and time. */
										esc_html__( 'ECB rate of %1$s: 1 %2$s = %3$s %4$s (downloaded on %5$s).', 'wc-ebay-connector' ),
										esc_html( wp_date( get_option( 'date_format' ), strtotime( $rate_info['date'] . ' 12:00:00 UTC' ) ) ),
										esc_html( $store_currency ),
										esc_html( number_format_i18n( $rate_info['rate'], 4 ) ),
										esc_html( $market['currency'] ),
										esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $rate_info['fetched_at'] ) )
									);
									?>
								</p>
							<?php endif; ?>
							<?php if ( '' !== $rate_info['error'] ) : ?>
								<p class="description wcec-warn">
									<?php
									printf(
										/* translators: 1: date and time, 2: error message. */
										esc_html__( 'Last download failed (%1$s): %2$s The previous rate is kept.', 'wc-ebay-connector' ),
										esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $rate_info['error_at'] ) ),
										esc_html( $rate_info['error'] )
									);
									?>
								</p>
							<?php endif; ?>
							<p class="description">
								<?php
								if ( $rate_auto ) {
									$next_rate = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( WCEC_Rates::HOOK ) : false;
									esc_html_e( 'The rate is downloaded every day from the European Central Bank (published around 4 pm CET). eBay prices are recalculated when it moves by 1% or more.', 'wc-ebay-connector' );
									echo ' ';
									esc_html_e( 'The button downloads it right away.', 'wc-ebay-connector' );
									if ( is_int( $next_rate ) ) {
										echo ' ' . esc_html(
											sprintf(
												/* translators: %s: date and time. */
												__( 'Next update: %s.', 'wc-ebay-connector' ),
												wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_rate )
											)
										);
									}
								} else {
									esc_html_e( 'Enter the rate yourself, or click the button to fill in today’s ECB rate. Update it from time to time.', 'wc-ebay-connector' );
								}
								?>
							</p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="price_markup"><?php esc_html_e( 'eBay price markup', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<input type="text" class="small-text" name="price_markup" id="price_markup" value="<?php echo esc_attr( $s['price_markup'] ); ?>"> %
						<p class="description"><?php esc_html_e( 'For example 12 to cover eBay fees. An eBay price entered on a product replaces this calculation.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="price_rounding"><?php esc_html_e( 'Rounding', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php
						self::select(
							'price_rounding',
							array(
								'none' => __( 'None', 'wc-ebay-connector' ),
								'up99' => __( 'End in .99 (e.g. 24.37 → 24.99)', 'wc-ebay-connector' ),
							),
							$s['price_rounding']
						);
						?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="qty_unmanaged"><?php esc_html_e( 'Quantity when stock is not managed', 'wc-ebay-connector' ); ?></label></th>
					<td><input type="number" min="1" class="small-text" name="qty_unmanaged" id="qty_unmanaged" value="<?php echo esc_attr( $s['qty_unmanaged'] ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="qty_max"><?php esc_html_e( 'Maximum quantity shown', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<input type="number" min="0" class="small-text" name="qty_max" id="qty_max" value="<?php echo esc_attr( $s['qty_max'] ); ?>">
						<p class="description"><?php esc_html_e( '0 = no limit. Useful to show only a few units at a time.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Description template (in English)', 'wc-ebay-connector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'HTML allowed. Scripts and links to other websites are removed automatically (eBay rules). Variables:', 'wc-ebay-connector' ); ?>
				<?php foreach ( WCEC_Template::placeholders() as $tag => $label ) : ?>
					<code title="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( $tag ); ?></code>
				<?php endforeach; ?>
			</p>
			<textarea name="description_template" rows="14" class="large-text code"><?php echo esc_textarea( $s['description_template'] ); ?></textarea>
			<p><label><input type="checkbox" name="reset_template" value="1"> <?php esc_html_e( 'Restore the default template when saving', 'wc-ebay-connector' ); ?></label></p>

			<h2><?php esc_html_e( 'Attribute translation', 'wc-ebay-connector' ); ?></h2>
			<p class="description"><?php esc_html_e( 'One match per line, “WooCommerce text = eBay text”. Applied to attribute names and values (e.g. “Couleur = Color”, “Rouge = Red”), essential for variations on eBay.com.', 'wc-ebay-connector' ); ?></p>
			<textarea name="aspect_mapping" rows="8" class="large-text code"><?php echo esc_textarea( $s['aspect_mapping'] ); ?></textarea>

			<?php submit_button( __( 'Save', 'wc-ebay-connector' ) ); ?>
		</form>

		<?php if ( $connected ) : ?>
			<div class="wcec-card">
				<h2><?php esc_html_e( 'Create an inventory location', 'wc-ebay-connector' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Address your parcels ship from (shown to buyers as city/country).', 'wc-ebay-connector' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcec-location-form">
					<?php self::form_fields( 'create_location', 'listings' ); ?>
					<p>
						<label><?php esc_html_e( 'ID', 'wc-ebay-connector' ); ?> <input type="text" name="loc_key" value="main-warehouse" required pattern="[A-Za-z0-9_\-]+"></label>
						<label><?php esc_html_e( 'Name', 'wc-ebay-connector' ); ?> <input type="text" name="loc_name" value="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>"></label>
					</p>
					<p>
						<label><?php esc_html_e( 'Address', 'wc-ebay-connector' ); ?> <input type="text" name="loc_address" value="<?php echo esc_attr( get_option( 'woocommerce_store_address' ) ); ?>"></label>
						<label><?php esc_html_e( 'Postcode', 'wc-ebay-connector' ); ?>  <input type="text" name="loc_postcode" class="wcec-num" value="<?php echo esc_attr( get_option( 'woocommerce_store_postcode' ) ); ?>"></label>
						<label><?php esc_html_e( 'City', 'wc-ebay-connector' ); ?> <input type="text" name="loc_city" value="<?php echo esc_attr( get_option( 'woocommerce_store_city' ) ); ?>"></label>
						<label><?php esc_html_e( 'Country (2-letter code)', 'wc-ebay-connector' ); ?> <input type="text" name="loc_country" class="small-text" maxlength="2" value="<?php echo esc_attr( substr( (string) get_option( 'woocommerce_default_country' ), 0, 2 ) ); ?>"></label>
					</p>
					<button type="submit" class="button"><?php esc_html_e( 'Create location', 'wc-ebay-connector' ); ?></button>
				</form>
				<p><?php self::button_form( 'refresh_account', 'listings', __( 'Reload policies and locations from eBay', 'wc-ebay-connector' ), 'button-link' ); ?></p>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Sync & orders tab.
	 */
	private static function render_sync() {
		$s        = WCEC_Settings::get();
		$last_run = (int) get_option( WCEC_Orders::LAST_RUN, 0 );
		$next     = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( 'wcec_import_orders' ) : false;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::form_fields( 'save', 'sync' ); ?>
			<h2><?php esc_html_e( 'Products', 'wc-ebay-connector' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Stock and price', 'wc-ebay-connector' ); ?></th>
					<td><?php self::checkbox( 'sync_stock_price', __( 'Automatically update stock and price on eBay when they change in WooCommerce', 'wc-ebay-connector' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Content', 'wc-ebay-connector' ); ?></th>
					<td>
						<?php self::checkbox( 'sync_full_on_save', __( 'Update the whole listing (title, description, photos…) every time the product is saved', 'wc-ebay-connector' ) ); ?>
						<p class="description"><?php esc_html_e( 'Otherwise, use the product’s “Update on eBay” button. eBay allows 250 revisions per listing per day.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Deletion', 'wc-ebay-connector' ); ?></th>
					<td><?php self::checkbox( 'end_on_trash', __( 'End the eBay listing when the product is moved to the trash', 'wc-ebay-connector' ) ); ?></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'eBay orders', 'wc-ebay-connector' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Import', 'wc-ebay-connector' ); ?></th>
					<td>
						<?php self::checkbox( 'orders_import', __( 'Import eBay orders into WooCommerce', 'wc-ebay-connector' ) ); ?>
						<p>
							<label for="orders_interval"><?php esc_html_e( 'Every', 'wc-ebay-connector' ); ?></label>
							<input type="number" min="5" max="1440" class="small-text" name="orders_interval" id="orders_interval" value="<?php echo esc_attr( $s['orders_interval'] ); ?>">
							<?php esc_html_e( 'minutes', 'wc-ebay-connector' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="orders_since"><?php esc_html_e( 'Ignore orders placed before', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<input type="date" name="orders_since" id="orders_since" value="<?php echo esc_attr( $s['orders_since'] ); ?>">
						<p class="description"><?php esc_html_e( 'Empty = date you connected to eBay. Avoids importing (and destocking) old sales.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="orders_status_new"><?php esc_html_e( 'Status of new orders', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php
						self::select(
							'orders_status_new',
							array(
								'processing' => wc_get_order_status_name( 'processing' ),
								'on-hold'    => wc_get_order_status_name( 'on-hold' ),
							),
							$s['orders_status_new']
						);
						?>
						<p class="description"><?php esc_html_e( 'WooCommerce stock is reduced on import, then sent back to eBay.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Emails', 'wc-ebay-connector' ); ?></th>
					<td><?php self::checkbox( 'orders_customer_emails', __( 'Also send WooCommerce emails to the eBay buyer (eBay already notifies them)', 'wc-ebay-connector' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Shipping', 'wc-ebay-connector' ); ?></th>
					<td>
						<?php self::checkbox( 'orders_push_tracking', __( 'When an eBay order is set to “Completed”, mark it as shipped on eBay with the tracking number', 'wc-ebay-connector' ) ); ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_carrier"><?php esc_html_e( 'Default carrier', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<input type="text" name="default_carrier" id="default_carrier" value="<?php echo esc_attr( $s['default_carrier'] ); ?>" list="wcec-carriers">
						<?php self::carrier_datalist(); ?>
						<p class="description"><?php esc_html_e( 'eBay carrier code used when the order does not specify one (e.g. Colissimo, LaPoste, Chronopost, DHL, UPS, FedEx, USPS).', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'wc-ebay-connector' ) ); ?>
		</form>

		<div class="wcec-card">
			<h2><?php esc_html_e( 'Manual import', 'wc-ebay-connector' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					$last_run
						/* translators: %s: date and time. */
						? sprintf( __( 'Last import: %s.', 'wc-ebay-connector' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_run ) )
						: __( 'No import yet.', 'wc-ebay-connector' )
				);
				if ( is_int( $next ) ) {
					echo ' ' . esc_html(
						/* translators: %s: date and time. */
						sprintf( __( 'Next automatic import: %s.', 'wc-ebay-connector' ), wp_date( get_option( 'time_format' ), $next ) )
					);
				}
				?>
			</p>
			<?php
			$import_error = WCEC_Orders::last_error();
			if ( $import_error ) {
				$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
				echo '<p class="wcec-ko">' . esc_html(
					sprintf(
						/* translators: 1: date and time, 2: eBay error message. */
						__( 'Last import attempt failed (%1$s): %2$s', 'wc-ebay-connector' ),
						wp_date( $format, $import_error['time'] ),
						$import_error['message']
					)
				);
				if ( $import_error['since'] < $import_error['time'] - MINUTE_IN_SECONDS ) {
					echo ' ' . esc_html(
						/* translators: %s: date and time. */
						sprintf( __( 'Imports have been failing since %s.', 'wc-ebay-connector' ), wp_date( $format, $import_error['since'] ) )
					);
				}
				echo '</p>';
			}
			?>
			<p><?php self::button_form( 'import_now', 'sync', __( 'Import orders now', 'wc-ebay-connector' ) ); ?></p>
			<p>
				<a href="<?php echo esc_url( WCEC_Log::viewer_url() ); ?>"><?php esc_html_e( 'View the plugin log', 'wc-ebay-connector' ); ?></a> ·
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=wcec&status=pending' ) ); ?>"><?php esc_html_e( 'Pending tasks', 'wc-ebay-connector' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Debugging tab.
	 */
	private static function render_debug() {
		$on       = WCEC_Debug::is_on();
		$until    = (int) WCEC_Settings::get( 'debug_until' );
		$duration = (string) DAY_IN_SECONDS;
		if ( $on && $until <= 0 ) {
			$duration = '0';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::form_fields( 'save', 'debug' ); ?>
			<h2><?php esc_html_e( 'Debug mode', 'wc-ebay-connector' ); ?></h2>
			<p class="<?php echo $on ? 'wcec-ok' : 'description'; ?>"><?php echo esc_html( WCEC_Debug::status_text() ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Debug mode', 'wc-ebay-connector' ); ?></th>
					<td>
						<label><input type="checkbox" name="debug_mode" value="yes" <?php checked( $on ); ?>> <?php esc_html_e( 'Log every exchange with eBay and the ECB in detail', 'wc-ebay-connector' ); ?></label>
						<p class="description"><?php esc_html_e( 'Each request and response is written to a separate log, with its duration and HTTP status, along with order import decisions and background jobs. Keys, tokens and buyers’ personal data (names, addresses, emails, phone numbers) are masked.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="debug_duration"><?php esc_html_e( 'Turn off automatically after', 'wc-ebay-connector' ); ?></label></th>
					<td>
						<?php self::select( 'debug_duration', WCEC_Debug::durations(), $duration ); ?>
						<p class="description"><?php esc_html_e( 'The detailed log grows quickly: leave debug mode on only while you look into a problem.', 'wc-ebay-connector' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'wc-ebay-connector' ) ); ?>
		</form>

		<div class="wcec-card">
			<h2><?php esc_html_e( 'Logs and diagnostics', 'wc-ebay-connector' ); ?></h2>
			<p>
				<a class="button" href="<?php echo esc_url( WCEC_Debug::viewer_url() ); ?>"><?php esc_html_e( 'View the debug log', 'wc-ebay-connector' ); ?></a>
				<a class="button" href="<?php echo esc_url( WCEC_Log::viewer_url() ); ?>"><?php esc_html_e( 'View the plugin log', 'wc-ebay-connector' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=wcec' ) ); ?>"><?php esc_html_e( 'Pending tasks', 'wc-ebay-connector' ); ?></a>
			</p>
			<p class="description"><?php esc_html_e( 'The diagnostic report gathers versions, settings (without keys or tokens), connection state, scheduled jobs, recent errors and the last log lines in one text file, ready to send to whoever helps you.', 'wc-ebay-connector' ); ?></p>
			<?php self::button_form( 'debug_report', 'debug', __( 'Download the diagnostic report', 'wc-ebay-connector' ), 'button button-primary' ); ?>
		</div>
		<?php
	}

	/**
	 * Send the diagnostic report as a text file.
	 */
	public static function handle_debug_report() {
		self::guard( 'debug_report' );
		$report = WCEC_Debug::report();
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="wc-ebay-connector-diagnostic-' . gmdate( 'Ymd-His' ) . '.txt"' );
		header( 'Content-Length: ' . strlen( $report ) );
		echo $report; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text download.
		exit;
	}

	/**
	 * Common eBay carrier codes.
	 */
	public static function carrier_datalist() {
		echo '<datalist id="wcec-carriers">';
		foreach ( array( 'Colissimo', 'LaPoste', 'Chronopost', 'MondialRelay', 'DPD', 'GLS', 'DHL', 'UPS', 'FedEx', 'USPS', 'RoyalMail', 'TNT', 'Other' ) as $carrier ) {
			echo '<option value="' . esc_attr( $carrier ) . '"></option>';
		}
		echo '</datalist>';
	}

	/**
	 * Common guard for form handlers.
	 *
	 * @param string $action Action suffix.
	 * @return string Tab to go back to.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Access denied.', 'wc-ebay-connector' ), 403 );
		}
		check_admin_referer( 'wcec_' . $action );
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'connection';
		return in_array( $tab, array( 'connection', 'listings', 'sync', 'debug' ), true ) ? $tab : 'connection';
	}

	/**
	 * Redirect back to a tab.
	 *
	 * @param string $tab Tab.
	 */
	private static function back( $tab ) {
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * Read a text field from $_POST.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function post_text( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Save a settings tab.
	 */
	public static function handle_save() {
		$tab    = self::guard( 'save' );
		$values = array();

		if ( 'connection' === $tab ) {
			$old_env = WCEC_Settings::get( 'environment' );
			$env     = 'production' === self::post_text( 'environment' ) ? 'production' : 'sandbox';
			$old     = WCEC_Settings::credentials();
			$new_id  = self::post_text( 'client_id' );
			WCEC_Settings::save_credentials( $new_id, isset( $_POST['client_secret'] ) ? trim( wp_unslash( $_POST['client_secret'] ) ) : '', self::post_text( 'ru_name' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Nonce checked in guard(); the secret is stored encrypted as typed.
			$values['environment'] = $env;
			if ( $env !== $old_env || $new_id !== $old['client_id'] ) {
				WCEC_Auth::disconnect();
			}
		}

		if ( 'listings' === $tab ) {
			$markets = WCEC_Settings::marketplaces();
			$market  = self::post_text( 'marketplace' );
			if ( isset( $markets[ $market ] ) && WCEC_Settings::get( 'marketplace' ) !== $market ) {
				// Policies belong to one marketplace: they must be chosen again.
				$values['fulfillment_policy'] = '';
				$values['payment_policy']     = '';
				$values['return_policy']      = '';
			}
			$values['marketplace'] = isset( $markets[ $market ] ) ? $market : 'EBAY_US';
			foreach ( array( 'fulfillment_policy', 'payment_policy', 'return_policy', 'location_key' ) as $key ) {
				if ( ! isset( $values[ $key ] ) ) {
					$values[ $key ] = self::post_text( $key );
				}
			}
			$values['default_category']  = preg_replace( '/\D/', '', self::post_text( 'default_category' ) );
			$condition                   = self::post_text( 'default_condition' );
			$values['default_condition'] = array_key_exists( $condition, WCEC_Settings::conditions() ) ? $condition : 'NEW';
			$values['rate_mode']         = 'manual' === self::post_text( 'rate_mode' ) ? 'manual' : 'auto';
			$multiplier                  = WCEC_Product_Data::to_float( self::post_text( 'price_multiplier' ) );
			// In automatic mode the rate belongs to the daily job: a form opened earlier must not overwrite it.
			if ( 'manual' === $values['rate_mode'] || ! WCEC_Rates::is_auto() ) {
				$values['price_multiplier'] = $multiplier > 0 ? (string) $multiplier : '1';
			}
			$values['price_markup']      = (string) WCEC_Product_Data::to_float( self::post_text( 'price_markup' ) );
			$values['price_rounding']    = 'up99' === self::post_text( 'price_rounding' ) ? 'up99' : 'none';
			$values['qty_unmanaged']     = (string) max( 1, (int) self::post_text( 'qty_unmanaged' ) );
			$values['qty_max']           = (string) max( 0, (int) self::post_text( 'qty_max' ) );
			$values['mpn_from_sku']      = isset( $_POST['mpn_from_sku'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
			// Same rules as post content; scripts are stripped again when rendering.
			$values['description_template'] = isset( $_POST['description_template'] ) ? wp_kses_post( wp_unslash( $_POST['description_template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! empty( $_POST['reset_template'] ) || '' === trim( $values['description_template'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$values['description_template'] = WCEC_Settings::default_template();
			}
			$values['aspect_mapping']       = isset( $_POST['aspect_mapping'] ) ? sanitize_textarea_field( wp_unslash( $_POST['aspect_mapping'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		if ( 'sync' === $tab ) {
			foreach ( array( 'sync_stock_price', 'sync_full_on_save', 'end_on_trash', 'orders_import', 'orders_customer_emails', 'orders_push_tracking' ) as $key ) {
				$values[ $key ] = isset( $_POST[ $key ] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
			$values['orders_interval']   = (string) min( 1440, max( 5, (int) self::post_text( 'orders_interval' ) ) );
			$since                       = self::post_text( 'orders_since' );
			$values['orders_since']      = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $since ) ? $since : '';
			$values['orders_status_new'] = 'on-hold' === self::post_text( 'orders_status_new' ) ? 'on-hold' : 'processing';
			$values['default_carrier']   = self::post_text( 'default_carrier' );
		}

		if ( 'debug' === $tab ) {
			$values['debug_mode'] = isset( $_POST['debug_mode'] ) ? 'yes' : 'no'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
			$duration             = self::post_text( 'debug_duration' );
			$duration             = array_key_exists( $duration, WCEC_Debug::durations() ) ? (int) $duration : DAY_IN_SECONDS;
			$values['debug_until'] = ( 'yes' === $values['debug_mode'] && $duration > 0 ) ? (string) ( time() + $duration ) : '0';
			if ( 'yes' === $values['debug_mode'] && ! WCEC_Settings::is_yes( 'debug_mode' ) ) {
				WCEC_Log::info( __( 'Debug mode turned on.', 'wc-ebay-connector' ) );
			} elseif ( 'no' === $values['debug_mode'] && WCEC_Settings::is_yes( 'debug_mode' ) ) {
				WCEC_Log::info( __( 'Debug mode turned off.', 'wc-ebay-connector' ) );
			}
		}

		$before = WCEC_Settings::get();
		WCEC_Settings::update( $values );
		WCEC_Plugin::maybe_schedule_import( true );
		WCEC_Notices::add( __( 'Settings saved.', 'wc-ebay-connector' ) );
		if ( 'listings' === $tab ) {
			self::resync_after_save( $before );
		}

		// Download the ECB rate now when asked, or when automatic mode was just switched on
		// or the eBay currency changed.
		if ( 'listings' === $tab && WCEC_Rates::needed() ) {
			$asked    = ! empty( $_POST['wcec_rate_now'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
			$switched = WCEC_Rates::is_auto() && ( 'auto' !== $before['rate_mode'] || $before['marketplace'] !== WCEC_Settings::get( 'marketplace' ) );
			if ( $asked || $switched ) {
				$rate = WCEC_Rates::update( true );
				if ( is_wp_error( $rate ) ) {
					WCEC_Notices::add( $rate->get_error_message(), 'error' );
				} else {
					WCEC_Notices::add(
						sprintf(
							/* translators: 1: ECB date, 2: store currency, 3: rate, 4: eBay currency. */
							__( 'ECB rate of %1$s applied: 1 %2$s = %3$s %4$s.', 'wc-ebay-connector' ),
							$rate['date'],
							$rate['from'],
							number_format_i18n( $rate['rate'], 4 ),
							$rate['to']
						) . ( $rate['resync'] ? ' ' . __( 'eBay prices are being updated in the background.', 'wc-ebay-connector' ) : '' )
					);
				}
			}
		}
		self::back( $tab );
	}

	/**
	 * Price and quantity settings changed: bring live listings up to date.
	 *
	 * @param array $before Settings before saving.
	 */
	private static function resync_after_save( array $before ) {
		$after   = WCEC_Settings::get();
		$changed = false;
		foreach ( array( 'price_multiplier', 'price_markup', 'price_rounding', 'qty_unmanaged', 'qty_max' ) as $key ) {
			if ( (string) $before[ $key ] !== (string) $after[ $key ] ) {
				$changed = true;
			}
		}
		// Listings belong to one eBay site: after a site change they are not touched.
		if ( ! $changed || $before['marketplace'] !== $after['marketplace'] || ! WCEC_Auth::is_connected() ) {
			return;
		}
		$ids = WCEC_Sync::live_ids();
		if ( ! $ids ) {
			return;
		}
		if ( ! WCEC_Settings::is_yes( 'sync_stock_price' ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			WCEC_Notices::add( __( 'Your live eBay listings keep their current price and quantity: automatic updates are turned off (Sync & orders tab). Use the bulk action “Publish / update on eBay” to apply the new settings.', 'wc-ebay-connector' ), 'info' );
			return;
		}
		WCEC_Sync::queue_resync( 'settings' );
		WCEC_Notices::add(
			sprintf(
				/* translators: %d: number of listings. */
				_n( '%d eBay listing is being updated in the background with the new price and quantity settings.', '%d eBay listings are being updated in the background with the new price and quantity settings.', count( $ids ), 'wc-ebay-connector' ),
				count( $ids )
			),
			'info'
		);
		$warning = WCEC_Limits::warning( $ids );
		if ( '' !== $warning ) {
			WCEC_Notices::add( $warning, 'warning' );
		}
	}

	/**
	 * Read the selling limits from eBay again.
	 */
	public static function handle_refresh_limits() {
		$tab    = self::guard( 'refresh_limits' );
		$limits = WCEC_Limits::get( true );
		if ( is_wp_error( $limits ) ) {
			WCEC_Notices::add( $limits->get_error_message(), 'error' );
		}
		self::back( $tab );
	}

	/**
	 * Start OAuth.
	 */
	public static function handle_connect() {
		$tab = self::guard( 'connect' );
		$url = WCEC_Auth::authorize_url();
		if ( is_wp_error( $url ) ) {
			WCEC_Notices::add( $url->get_error_message(), 'error' );
			self::back( $tab );
		}
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- eBay consent page.
		exit;
	}

	/**
	 * Forget tokens.
	 */
	public static function handle_disconnect() {
		$tab = self::guard( 'disconnect' );
		WCEC_Auth::disconnect();
		WCEC_Plugin::maybe_schedule_import( true );
		WCEC_Notices::add( __( 'Store disconnected from eBay. Existing listings stay online.', 'wc-ebay-connector' ), 'warning' );
		self::back( $tab );
	}

	/**
	 * Clear cached policies/locations.
	 */
	public static function handle_refresh_account() {
		$tab = self::guard( 'refresh_account' );
		WCEC_Account::clear_cache();
		WCEC_Notices::add( __( 'Data reloaded from eBay.', 'wc-ebay-connector' ) );
		self::back( $tab );
	}

	/**
	 * Opt in to business policies.
	 */
	public static function handle_opt_in() {
		$tab    = self::guard( 'opt_in' );
		$result = WCEC_Account::opt_in_business_policies();
		WCEC_Account::clear_cache();
		if ( is_wp_error( $result ) ) {
			WCEC_Notices::add( $result->get_error_message(), 'error' );
		} else {
			WCEC_Notices::add( __( 'Business policies enabled. Now create your shipping, payment and return policies in My eBay (they may take a few minutes to appear).', 'wc-ebay-connector' ) );
		}
		self::back( $tab );
	}

	/**
	 * Create an inventory location.
	 */
	public static function handle_create_location() {
		$tab    = self::guard( 'create_location' );
		$key    = self::post_text( 'loc_key' );
		$result = WCEC_Account::create_location(
			$key,
			array(
				'name'          => self::post_text( 'loc_name' ),
				'address_line1' => self::post_text( 'loc_address' ),
				'city'          => self::post_text( 'loc_city' ),
				'postal_code'   => self::post_text( 'loc_postcode' ),
				'country'       => self::post_text( 'loc_country' ),
			)
		);
		if ( is_wp_error( $result ) ) {
			WCEC_Notices::add( $result->get_error_message(), 'error' );
		} else {
			WCEC_Settings::update( array( 'location_key' => preg_replace( '/[^A-Za-z0-9_\-]/', '', $key ) ) );
			WCEC_Notices::add( __( 'Location created and selected.', 'wc-ebay-connector' ) );
		}
		self::back( $tab );
	}

	/**
	 * Import orders now.
	 */
	public static function handle_import_now() {
		$tab    = self::guard( 'import_now' );
		$result = WCEC_Orders::import();
		if ( is_wp_error( $result ) ) {
			WCEC_Notices::add( $result->get_error_message(), 'error' );
		} else {
			WCEC_Notices::add(
				sprintf(
					/* translators: 1: created, 2: updated, 3: errors. */
					__( 'Import finished: %1$d order(s) created, %2$d updated, %3$d error(s).', 'wc-ebay-connector' ),
					$result['created'],
					$result['updated'],
					$result['errors']
				),
				$result['errors'] ? 'warning' : 'success'
			);
		}
		self::back( $tab );
	}

	/**
	 * Test the connection.
	 */
	public static function handle_test() {
		$tab      = self::guard( 'test' );
		$programs = WCEC_Account::opted_in_programs();
		WCEC_Auth::record_check( ! is_wp_error( $programs ), is_wp_error( $programs ) ? $programs->get_error_message() : '', 'manual' );
		if ( is_wp_error( $programs ) ) {
			WCEC_Notices::add( $programs->get_error_message(), 'error' );
		} elseif ( in_array( 'SELLING_POLICY_MANAGEMENT', $programs, true ) ) {
			WCEC_Notices::add( __( 'Connection OK. Business policies are enabled on the account.', 'wc-ebay-connector' ) );
		} else {
			WCEC_Notices::add( __( 'Connection OK, but business policies are not enabled: use the button in the Listings tab.', 'wc-ebay-connector' ), 'warning' );
		}
		self::back( $tab );
	}
}
