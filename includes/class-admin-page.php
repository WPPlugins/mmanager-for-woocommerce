<?php
/**
 * Settings and queue screen.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → m'Manager: the connection, the invoicing rules, and the
 * documents waiting or in error.
 */
final class Admin_Page {

	public const SLUG = 'mmanager-wc';

	/** Who may see the screen and run the queue. */
	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * Who may change the settings: the address and the key decide where the
	 * store's invoices and the key itself are sent.
	 */
	private const SETTINGS_CAPABILITY = 'manage_options';

	/** Beyond this, a pending document means the queue is not running. */
	public const LATE_AFTER = 15 * MINUTE_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_post_mmanager_wc_save', array( self::class, 'save' ) );
		add_action( 'admin_post_mmanager_wc_queue', array( self::class, 'queue_action' ) );
		add_action( 'admin_post_mmanager_wc_confirm_site', array( self::class, 'confirm_site' ) );
		add_action( 'admin_notices', array( self::class, 'woocommerce_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MMANAGER_WC_FILE ), array( self::class, 'action_links' ) );
	}

	/**
	 * Adds the screen under WooCommerce.
	 */
	public static function menu(): void {
		add_submenu_page( 'woocommerce', __( 'm\'Manager', 'mmanager-for-woocommerce' ), __( 'm\'Manager', 'mmanager-for-woocommerce' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * "Settings" link on the plugins screen.
	 *
	 * @param array<string,string> $links Links.
	 * @return array<string,string>
	 */
	public static function action_links( $links ) {
		return array( 'settings' => '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'mmanager-for-woocommerce' ) . '</a>' ) + $links;
	}

	/**
	 * The screen address.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Saves the settings, then tests the connection if asked.
	 */
	public static function save(): void {
		if ( ! current_user_can( self::SETTINGS_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'mmanager-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'mmanager_wc_save' );

		$url           = rtrim( sanitize_text_field( wp_unslash( $_POST['url'] ?? '' ) ), '/' );
		$key           = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
		$establishment = preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['establishment'] ?? '' ) ) ) ?? '';
		$nature        = 'services' === sanitize_key( wp_unslash( $_POST['nature'] ?? '' ) ) ? 'services' : 'goods';
		$store_id      = sanitize_text_field( wp_unslash( $_POST['store_id'] ?? '' ) );
		$errors        = array();

		// The stored key only ever goes to the address it was entered for:
		// whatever happens below, it never survives a change of origin unless
		// a valid key comes with the new address.
		$url_valid = Settings::url_from_constant() || '' === $url || Settings::is_url( $url );
		if ( Settings::url_from_constant() ) {
			$url = Settings::url();
		} elseif ( ! $url_valid ) {
			$errors[] = __( 'The m\'Manager address must be a public https:// address, with no path.', 'mmanager-for-woocommerce' );
		} else {
			if ( self::origin( $url ) !== self::origin( Settings::url() ) && ! Settings::is_key( $key )
				&& ! Settings::key_from_constant() && '' !== (string) get_option( Settings::KEY, '' ) ) {
				delete_option( Settings::KEY );
				$errors[] = __( 'The m\'Manager address changed: the integration key was removed. Enter it again.', 'mmanager-for-woocommerce' );
			}
			update_option( Settings::URL, $url, false );
		}

		if ( '' !== $key && ! $url_valid ) {
			$errors[] = __( 'The integration key was not saved: correct the address first.', 'mmanager-for-woocommerce' );
		} elseif ( '' !== $key ) {
			if ( Settings::is_key( $key ) ) {
				Settings::store_key( $key );
			} else {
				$errors[] = __( 'This is not an m\'Manager integration key (it starts with mmi_).', 'mmanager-for-woocommerce' );
			}
		}

		if ( '' !== $establishment && 1 !== preg_match( '/^\d{14}$/', $establishment ) ) {
			$errors[] = __( 'The establishment SIRET must be 14 digits.', 'mmanager-for-woocommerce' );
		} else {
			update_option( Settings::ESTABLISHMENT, $establishment, false );
		}

		update_option( Settings::NATURE, $nature, false );

		// The store id is part of every reference: it only changes while
		// nothing has been recorded under the current one, and never to empty.
		if ( ! self::has_documents() && '' !== $store_id ) {
			if ( Settings::is_store_id( $store_id ) ) {
				update_option( Settings::STORE_ID, $store_id, false );
			} else {
				$errors[] = __( 'The store identifier may only contain letters, digits, dots, dashes and underscores.', 'mmanager-for-woocommerce' );
			}
		}

		foreach ( $errors as $error ) {
			self::flash( 'error', $error );
		}
		if ( ! $errors ) {
			self::flash( 'success', __( 'Settings saved.', 'mmanager-for-woocommerce' ) );
		}

		if ( isset( $_POST['test'] ) ) {
			self::test_connection();
		}

		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Runs the queue now, or puts the documents in error back in it.
	 */
	public static function queue_action(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to send these documents.', 'mmanager-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'mmanager_wc_queue' );

		if ( isset( $_POST['retry_all'] ) ) {
			$count = Queue::retry_all();
			/* translators: %d: number of documents. */
			self::flash( 'success', sprintf( _n( '%d document is back in the queue.', '%d documents are back in the queue.', $count, 'mmanager-for-woocommerce' ), $count ) );
		}

		// A few documents while the screen waits; the rest goes in the
		// background run that follows right after.
		$result = array(
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => true,
		);
		Documents::guard(
			static function () use ( &$result ): void {
				$result = Queue::process( 10 );
			}
		);
		Queue::schedule_soon();

		if ( $result['skipped'] ) {
			self::flash( 'warning', __( 'A run is already in progress, or the connection is not set up.', 'mmanager-for-woocommerce' ) );
		} else {
			self::flash(
				'success',
				sprintf(
					/* translators: 1: number of documents sent, 2: number of documents still waiting or in error. */
					__( 'Sent: %1$d. Waiting or in error: %2$d.', 'mmanager-for-woocommerce' ),
					$result['sent'],
					$result['failed']
				)
			);
		}

		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Confirms the connection for the site's new address.
	 */
	public static function confirm_site(): void {
		if ( ! current_user_can( self::SETTINGS_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'mmanager-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'mmanager_wc_confirm_site' );

		Settings::confirm_site();
		Queue::schedule_soon();
		self::flash( 'success', __( 'Sending resumes from this address.', 'mmanager-for-woocommerce' ) );

		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Why no document can be sent, or null when the connection is usable.
	 */
	public static function unusable_reason(): ?string {
		if ( Settings::moved() ) {
			return __( 'The site address changed since the connection to m\'Manager was set up. Sending is suspended until an administrator confirms the new address in the plugin settings.', 'mmanager-for-woocommerce' );
		}
		if ( Settings::key_unreadable() ) {
			return __( 'The saved key can no longer be read, probably because the site\'s security keys changed. Enter it again.', 'mmanager-for-woocommerce' );
		}
		if ( '' === Settings::url() || '' === Settings::key() ) {
			return __( 'The connection to m\'Manager is not set up.', 'mmanager-for-woocommerce' );
		}

		return null;
	}

	/**
	 * On the WooCommerce screens: documents wait and cannot leave.
	 */
	public static function woocommerce_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( null === $screen || ! current_user_can( self::CAPABILITY ) || ! in_array( $screen->id, wc_get_screen_ids(), true ) || str_ends_with( $screen->id, self::SLUG ) ) {
			return;
		}

		$reason = self::unusable_reason();
		if ( null === $reason || null === Queue::oldest_pending() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html__( 'm\'Manager: invoices are waiting.', 'mmanager-for-woocommerce' ),
			esc_html( $reason ),
			esc_url( self::url() ),
			esc_html__( 'Open the settings', 'mmanager-for-woocommerce' )
		);
	}

	/**
	 * A read call with the key: 404 for an unknown reference means the key is
	 * recognised and may read; 401 and 403 tell what is missing.
	 */
	private static function test_connection(): void {
		$client = Client::from_settings();
		if ( null === $client && Settings::moved() ) {
			self::flash( 'error', __( 'Confirm the site\'s new address first.', 'mmanager-for-woocommerce' ) );

			return;
		}
		if ( null === $client ) {
			self::flash( 'error', __( 'Enter the address and the key, then test again.', 'mmanager-for-woocommerce' ) );

			return;
		}

		$response = $client->send( 'GET', '/api/invoices/by-reference?externalReference=' . rawurlencode( 'wc:' . Settings::store_id() . ':connection-test' ) );

		// Only m'Manager's own "no invoice for this reference" proves the key:
		// any website answers 404, and a mistyped address must not pass.
		$status = $response['status'];
		if ( 404 === $status && ! is_string( $response['body']['error'] ?? null ) ) {
			$status = -1;
		}

		switch ( $status ) {
			case 404:
				self::flash( 'success', __( 'Connected: m\'Manager recognises the key.', 'mmanager-for-woocommerce' ) );
				break;
			case 401:
				self::flash( 'error', __( 'Key refused: it is unknown or revoked, or its company is closed.', 'mmanager-for-woocommerce' ) );
				break;
			case 403:
				self::flash( 'error', __( 'Key recognised, but without the "read invoices" scope. The plugin needs all three scopes.', 'mmanager-for-woocommerce' ) );
				break;
			case 0:
				/* translators: %s: network error. */
				self::flash( 'error', sprintf( __( 'm\'Manager is unreachable: %s', 'mmanager-for-woocommerce' ), (string) $response['error'] ) );
				break;
			case -1:
				self::flash( 'error', __( 'This address does not answer like m\'Manager. Check it: it is the address of your m\'Manager space.', 'mmanager-for-woocommerce' ) );
				break;
			default:
				/* translators: %d: HTTP status. */
				self::flash( 'error', sprintf( __( 'Unexpected response from m\'Manager (HTTP %d).', 'mmanager-for-woocommerce' ), $response['status'] ) );
		}
	}

	/**
	 * The screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$counts = Queue::counts();
		$locked = self::has_documents();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'm\'Manager e-invoicing', 'mmanager-for-woocommerce' ); ?></h1>
			<?php self::notices(); ?>

			<?php if ( current_user_can( self::SETTINGS_CAPABILITY ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mmanager_wc_save">
				<?php wp_nonce_field( 'mmanager_wc_save' ); ?>

				<h2><?php esc_html_e( 'Connection', 'mmanager-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mmanager-wc-url"><?php esc_html_e( 'm\'Manager address', 'mmanager-for-woocommerce' ); ?></label></th>
						<td>
							<?php if ( Settings::url_from_constant() ) : ?>
								<p><code><?php echo esc_html( Settings::url() ); ?></code></p>
								<p class="description"><?php esc_html_e( 'Set in wp-config.php (MMANAGER_WC_URL).', 'mmanager-for-woocommerce' ); ?></p>
							<?php else : ?>
								<input type="url" id="mmanager-wc-url" name="url" class="regular-text" value="<?php echo esc_attr( Settings::url() ); ?>" placeholder="https://facture.mmanager.fr" required>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mmanager-wc-key"><?php esc_html_e( 'Integration key', 'mmanager-for-woocommerce' ); ?></label></th>
						<td>
							<?php if ( Settings::key_from_constant() ) : ?>
								<p><?php esc_html_e( 'Set in wp-config.php (MMANAGER_WC_API_KEY).', 'mmanager-for-woocommerce' ); ?></p>
							<?php else : ?>
								<input type="password" id="mmanager-wc-key" name="key" class="regular-text" value="" autocomplete="new-password" spellcheck="false">
								<p class="description">
									<?php
									echo '' !== Settings::key()
										? esc_html__( 'A key is saved. Leave empty to keep it.', 'mmanager-for-woocommerce' )
										: esc_html__( 'Create it in m\'Manager (Settings → Account → Integrations) with all three scopes: invoices:write, payments:write, invoices:read.', 'mmanager-for-woocommerce' );

									if ( '' === Settings::key() ) {
										echo ' ';
										printf(
											/* translators: %s: link to the m'Manager website. */
											esc_html__( 'The key requires an m\'Manager subscription: %s', 'mmanager-for-woocommerce' ),
											'<a href="https://mmanager.fr/" target="_blank" rel="noopener noreferrer">mmanager.fr</a>'
										);
									}
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mmanager-wc-establishment"><?php esc_html_e( 'Issuing establishment (SIRET)', 'mmanager-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="mmanager-wc-establishment" name="establishment" class="regular-text" inputmode="numeric" value="<?php echo esc_attr( Settings::establishment() ); ?>">
							<p class="description"><?php esc_html_e( 'If the company has several establishments in m\'Manager: the one for this store. Its invoices use its numbering series and SIRET.', 'mmanager-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Invoicing', 'mmanager-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="mmanager-wc-nature"><?php esc_html_e( 'What the store sells', 'mmanager-for-woocommerce' ); ?></label></th>
						<td>
							<select id="mmanager-wc-nature" name="nature">
								<option value="goods" <?php selected( Settings::nature(), 'goods' ); ?>><?php esc_html_e( 'Goods', 'mmanager-for-woocommerce' ); ?></option>
								<option value="services" <?php selected( Settings::nature(), 'services' ); ?>><?php esc_html_e( 'Services', 'mmanager-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="mmanager-wc-store-id"><?php esc_html_e( 'Store identifier', 'mmanager-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="mmanager-wc-store-id" name="store_id" class="small-text" value="<?php echo esc_attr( Settings::store_id() ); ?>" required <?php disabled( $locked ); ?>>
							<p class="description">
								<?php
								printf(
									/* translators: %s: example of external reference. */
									esc_html__( 'Part of the reference of each document in m\'Manager, such as %s. Change it only if several stores issue in the same m\'Manager company.', 'mmanager-for-woocommerce' ),
									'<code>' . esc_html( Mapper::order_reference( 123 ) ) . '</code>'
								);
								if ( $locked ) {
									echo ' ' . esc_html__( 'Documents have been recorded under it: it can no longer change.', 'mmanager-for-woocommerce' );
								}
								?>
							</p>
						</td>
					</tr>
				</table>

				<p class="submit">
					<?php submit_button( __( 'Save changes', 'mmanager-for-woocommerce' ), 'primary', 'submit', false ); ?>
					<?php submit_button( __( 'Save and test the connection', 'mmanager-for-woocommerce' ), 'secondary', 'test', false ); ?>
				</p>
			</form>
			<?php else : ?>
				<?php // Shop managers see the connection, administrators change it. ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'm\'Manager address', 'mmanager-for-woocommerce' ); ?></th>
					<td><code><?php echo esc_html( '' !== Settings::url() ? Settings::url() : '—' ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Integration key', 'mmanager-for-woocommerce' ); ?></th>
					<td><?php echo '' !== Settings::key() ? esc_html__( 'Saved.', 'mmanager-for-woocommerce' ) : esc_html__( 'Not set.', 'mmanager-for-woocommerce' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Store identifier', 'mmanager-for-woocommerce' ); ?></th>
					<td><code><?php echo esc_html( Settings::store_id() ); ?></code></td>
				</tr>
			</table>
			<p class="description"><?php esc_html_e( 'Only administrators can change the connection.', 'mmanager-for-woocommerce' ); ?></p>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Documents', 'mmanager-for-woocommerce' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: 1: issued, 2: waiting, 3: in error. */
					esc_html__( 'Issued: %1$d. Waiting: %2$d. In error: %3$d.', 'mmanager-for-woocommerce' ),
					(int) ( $counts[ Queue::STATE_DONE ] ?? 0 ),
					(int) ( $counts[ Queue::STATE_PENDING ] ?? 0 ),
					(int) ( $counts[ Queue::STATE_ERROR ] ?? 0 )
				);
				$last = (int) get_option( Settings::LAST_RUN, 0 );
				if ( $last > 0 ) {
					echo ' ';
					/* translators: %s: date and time. */
					printf( esc_html__( 'Last run: %s.', 'mmanager-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) ) );
				}
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="mmanager_wc_queue">
				<?php wp_nonce_field( 'mmanager_wc_queue' ); ?>
				<?php submit_button( __( 'Send now', 'mmanager-for-woocommerce' ), 'secondary', 'run', false ); ?>
				<?php if ( ! empty( $counts[ Queue::STATE_ERROR ] ) ) : ?>
					<?php submit_button( __( 'Retry all documents in error', 'mmanager-for-woocommerce' ), 'secondary', 'retry_all', false ); ?>
				<?php endif; ?>
			</form>
			<?php self::errors_table(); ?>
		</div>
		<?php
	}

	/**
	 * The latest documents in error.
	 */
	private static function errors_table(): void {
		$rows = Queue::errors();
		if ( ! $rows ) {
			return;
		}
		?>
		<table class="widefat striped" style="margin-top:1em">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Order', 'mmanager-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Document', 'mmanager-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reason', 'mmanager-for-woocommerce' ); ?></th>
					<th scope="col"></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php $order = wc_get_order( (int) $row['order_id'] ); ?>
					<tr>
						<td>
							<?php if ( $order ) : ?>
								<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><?php echo esc_html( '#' . $order->get_order_number() ); ?></a>
							<?php else : ?>
								<?php echo esc_html( '#' . $row['order_id'] ); ?>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( Order_Screen::kind_label( (string) $row['kind'] ) ); ?><br><code><?php echo esc_html( (string) $row['external_reference'] ); ?></code></td>
						<td><?php echo esc_html( (string) $row['last_error'] ); ?></td>
						<td><a class="button" href="<?php echo esc_url( Order_Screen::retry_url( (int) $row['id'] ) ); ?>"><?php esc_html_e( 'Retry', 'mmanager-for-woocommerce' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Messages of the last action, and what needs attention.
	 */
	private static function notices(): void {
		$messages = self::take_flash();

		if ( Settings::url_from_constant() && '' === Settings::url() ) {
			$messages[] = array( 'error', __( 'The address set in wp-config.php with MMANAGER_WC_URL is refused: it must start with https:// and have no path. Until it is corrected, invoices wait in the queue.', 'mmanager-for-woocommerce' ) );
		} elseif ( Settings::key_from_constant() && ! Settings::url_from_constant() ) {
			$messages[] = array( 'error', __( 'The integration key is set in wp-config.php: define the m\'Manager address there too, with MMANAGER_WC_URL. Until then, invoices wait in the queue.', 'mmanager-for-woocommerce' ) );
		} elseif ( '' === Settings::url() || '' === Settings::key() ) {
			$messages[] = array(
				'warning',
				current_user_can( self::SETTINGS_CAPABILITY )
					? __( 'Enter the m\'Manager address and the integration key: until then, invoices wait in the queue.', 'mmanager-for-woocommerce' )
					: __( 'The connection to m\'Manager is not set up: until an administrator enters it, invoices wait in the queue.', 'mmanager-for-woocommerce' ),
			);
		}

		if ( Settings::key_unreadable() ) {
			$messages[] = array( 'error', __( 'The saved key can no longer be read, probably because the site\'s security keys changed. Enter it again.', 'mmanager-for-woocommerce' ) );
		}

		if ( ! wc_tax_enabled() ) {
			$messages[] = array( 'error', __( 'WooCommerce taxes are disabled. Every invoice needs its VAT rate: orders will stay in error until taxes are enabled and set up.', 'mmanager-for-woocommerce' ) );
		}

		if ( 'EUR' !== get_woocommerce_currency() ) {
			/* translators: %s: currency code. */
			$messages[] = array( 'warning', sprintf( __( 'The store currency is %s. m\'Manager only invoices in euros: orders in another currency stay in error and must be invoiced by hand.', 'mmanager-for-woocommerce' ), get_woocommerce_currency() ) );
		}

		// m'Manager computes the VAT once per rate, on the sum of the line nets
		// (EN 16931). Rounded line by line, WooCommerce may end a cent away,
		// and the customer then pays a cent more or less than the invoice.
		if ( wc_tax_enabled() && 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal', 'no' ) ) {
			$messages[] = array( 'warning', __( 'WooCommerce rounds the tax line by line. m\'Manager rounds it once per rate, as the e-invoicing standard requires, so an order may differ from its invoice by a cent. Tick "Round tax at subtotal level, instead of rounding per line" under WooCommerce → Settings → Tax.', 'mmanager-for-woocommerce' ) );
		}

		if ( 'hidden' === get_option( 'woocommerce_checkout_company_field', 'optional' ) ) {
			$messages[] = array( 'warning', __( 'The checkout hides the company name field: a business that gives its SIREN is then invoiced under the name of the person ordering. Show it under Appearance → Customize → WooCommerce → Checkout.', 'mmanager-for-woocommerce' ) );
		}

		foreach ( Conflicts::active() as $plugin ) {
			if ( true === $plugin['numbering'] ) {
				/* translators: %s: plugin name. */
				$messages[] = array( 'error', sprintf( __( '%s issues its own invoices. Turn its invoice document off: a sale must carry a single invoice number, the m\'Manager one. Packing slips can stay.', 'mmanager-for-woocommerce' ), $plugin['name'] ) );
			} else {
				/* translators: %s: plugin name. */
				$messages[] = array( 'warning', sprintf( __( '%s is active. If it numbers invoices, turn its invoice numbering off: a sale must carry a single invoice number, the m\'Manager one.', 'mmanager-for-woocommerce' ), $plugin['name'] ) );
			}
		}

		$oldest = Queue::oldest_pending();
		if ( null !== $oldest && strtotime( $oldest . ' UTC' ) < time() - self::LATE_AFTER ) {
			$messages[] = array(
				'warning',
				sprintf(
					/* translators: %s: date and time. */
					__( 'Documents have been waiting since %s. Check the connection, then the scheduled actions (WooCommerce → Status → Scheduled Actions, group mmanager-wc): WP-Cron must run.', 'mmanager-for-woocommerce' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( $oldest . ' UTC' ) )
				),
			);
		}

		foreach ( $messages as list( $type, $text ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
		}

		if ( Settings::moved() ) {
			self::moved_notice();
		}
	}

	/**
	 * The site moved: what that means, and the confirmation.
	 */
	private static function moved_notice(): void {
		?>
		<div class="notice notice-error">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: address the connection was set up for, 2: current address. */
						__( 'The connection to m\'Manager was set up for %1$s, and this site is now %2$s. Sending is suspended: a copy of the site (staging, clone, restored backup) must not issue invoices under the store\'s name.', 'mmanager-for-woocommerce' ),
						Settings::confirmed_site(),
						Settings::site()
					)
				);
				?>
			</p>
			<p><?php esc_html_e( 'If this is the store itself at its new address, confirm. If this is a copy, give it its own integration key and store identifier instead, or none.', 'mmanager-for-woocommerce' ); ?></p>
			<?php if ( current_user_can( self::SETTINGS_CAPABILITY ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="mmanager_wc_confirm_site">
					<?php wp_nonce_field( 'mmanager_wc_confirm_site' ); ?>
					<p><?php submit_button( __( 'This is the store: resume sending', 'mmanager-for-woocommerce' ), 'primary', 'confirm', false ); ?></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Scheme, host and port of an address, lowercased, with the default port
	 * made explicit; an empty string for an empty address.
	 *
	 * @param string $url Address.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( $parts['scheme'] ?? '' );
		$port   = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	/**
	 * Whether any document was recorded.
	 */
	private static function has_documents(): bool {
		return array_sum( Queue::counts() ) > 0;
	}

	/**
	 * Keeps a message for the next screen of the current user.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message Text.
	 */
	public static function flash( string $type, string $message ): void {
		$key        = 'mmanager_wc_flash_' . get_current_user_id();
		$messages   = get_transient( $key );
		$messages   = is_array( $messages ) ? $messages : array();
		$messages[] = array( $type, $message );

		set_transient( $key, $messages, MINUTE_IN_SECONDS );
	}

	/**
	 * Takes the messages kept for the current user.
	 *
	 * @return list<array{0:string,1:string}>
	 */
	public static function take_flash(): array {
		$key      = 'mmanager_wc_flash_' . get_current_user_id();
		$messages = get_transient( $key );
		delete_transient( $key );

		return is_array( $messages ) ? $messages : array();
	}
}
