<?php
/**
 * The customer email carrying the m'Manager invoice.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Sent once a document is issued in m'Manager, with its Factur-X attached.
 *
 * A WooCommerce email like the others: the shop manager turns it on or off,
 * and edits its subject and text, under WooCommerce → Settings → Emails.
 */
final class Invoice_Email extends \WC_Email {

	/**
	 * The document being sent, for the templates.
	 *
	 * @var array<string,mixed>
	 */
	private array $document = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = 'mmanager_wc_invoice';
		$this->customer_email = true;
		$this->title          = __( 'm\'Manager invoice', 'mmanager-for-woocommerce' );
		$this->description    = __( 'Sent to the customer once the invoice or credit note is issued in m\'Manager, with its Factur-X PDF attached.', 'mmanager-for-woocommerce' );
		$this->template_base  = MMANAGER_WC_DIR . 'templates/';
		$this->template_html  = 'emails/mmanager-wc-invoice.php';
		$this->template_plain = 'emails/plain/mmanager-wc-invoice.php';
		$this->placeholders   = array(
			'{order_number}'    => '',
			'{document_type}'   => '',
			'{document_number}' => '',
		);

		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return __( 'Your {document_type} {document_number} for order {order_number}', 'mmanager-for-woocommerce' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return __( 'Your {document_type}', 'mmanager-for-woocommerce' );
	}

	/**
	 * Default additional content.
	 */
	public function get_default_additional_content() {
		return __( 'Thank you for your order.', 'mmanager-for-woocommerce' );
	}

	/**
	 * Sends a document to the customer of an order.
	 *
	 * @param WC_Order            $order Order.
	 * @param array<string,mixed> $row   Queue document.
	 * @param string              $pdf   Factur-X PDF.
	 * @return bool Whether the email went out.
	 */
	public function send_document( WC_Order $order, array $row, string $pdf ): bool {
		$recipient = $order->get_billing_email();
		if ( ! is_email( $recipient ) ) {
			return false;
		}

		$this->setup_locale();
		$file = null;

		try {
			$this->object                            = $order;
			$this->recipient                         = $recipient;
			$this->document                          = $row;
			$this->placeholders['{order_number}']    = $order->get_order_number();
			$this->placeholders['{order_date}']      = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{document_number}'] = (string) $row['mm_number'];
			$this->placeholders['{document_type}']   = Queue::KIND_CREDIT_NOTE === $row['kind']
				? __( 'credit note', 'mmanager-for-woocommerce' )
				: __( 'invoice', 'mmanager-for-woocommerce' );

			if ( ! $this->get_recipient() ) {
				return false;
			}

			$file = self::temporary_pdf( (string) $row['mm_number'], $pdf );
			if ( null === $file ) {
				return false;
			}

			// Attachments other extensions add to WooCommerce emails go too.
			$attachments = array_merge( (array) $this->get_attachments(), array( $file ) );

			return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $attachments );
		} finally {
			// The PDF never stays on the server, whatever the mailer threw.
			if ( null !== $file ) {
				global $wp_filesystem;
				$wp_filesystem->delete( dirname( $file ), true );
			}
			$this->restore_locale();
		}
	}

	/**
	 * Sample values for the WooCommerce preview, which sets the order itself.
	 */
	public function prepare_preview(): void {
		$this->document                          = array(
			'kind'      => Queue::KIND_INVOICE,
			'mm_number' => 'FA-2026-000123',
		);
		$this->placeholders['{document_number}'] = 'FA-2026-000123';
		$this->placeholders['{document_type}']   = __( 'invoice', 'mmanager-for-woocommerce' );
	}

	/**
	 * HTML content.
	 */
	public function get_content_html() {
		return wc_get_template_html(
			$this->template_html,
			$this->template_args( false ),
			'',
			$this->template_base
		);
	}

	/**
	 * Plain text content.
	 */
	public function get_content_plain() {
		// Plain text: escaped in the template like the others, then decoded,
		// or WooCommerce drops the apostrophes it does not recognise as
		// entities.
		return wp_specialchars_decode(
			wc_get_template_html(
				$this->template_plain,
				$this->template_args( true ),
				'',
				$this->template_base
			),
			ENT_QUOTES
		);
	}

	/**
	 * Template arguments.
	 *
	 * @param bool $plain_text Plain text email.
	 * @return array<string,mixed>
	 */
	private function template_args( bool $plain_text ): array {
		return array(
			'order'              => $this->object,
			'document_number'    => (string) ( $this->document['mm_number'] ?? '' ),
			'is_credit_note'     => Queue::KIND_CREDIT_NOTE === ( $this->document['kind'] ?? '' ),
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}

	/**
	 * Writes the PDF where the mailer can attach it, under its own number.
	 *
	 * @param string $number Document number.
	 * @param string $pdf    PDF bytes.
	 * @return string|null Path, or null when it cannot be written.
	 */
	private static function temporary_pdf( string $number, string $pdf ): ?string {
		global $wp_filesystem;

		if ( ! self::can_attach() ) {
			return null;
		}

		$folder = trailingslashit( get_temp_dir() ) . 'mmanager-wc-' . wp_generate_password( 12, false );
		$name   = sanitize_file_name( $number ) ? sanitize_file_name( $number ) : 'invoice';
		$file   = $folder . '/' . $name . '.pdf';

		// Readable by the site's own user only: the temporary folder may be
		// shared with other accounts on the server.
		if ( ! wp_mkdir_p( get_temp_dir() ) || ! $wp_filesystem->mkdir( $folder, 0700 ) || ! $wp_filesystem->put_contents( $file, $pdf, 0600 ) ) {
			$wp_filesystem->delete( $folder, true );

			return null;
		}

		return $file;
	}

	/**
	 * Whether a PDF can be written to attach it. Asked before fetching any:
	 * on a host where it cannot, nothing is downloaded for nothing.
	 */
	public static function can_attach(): bool {
		global $wp_filesystem;

		require_once ABSPATH . 'wp-admin/includes/file.php';

		return WP_Filesystem() && 'direct' === $wp_filesystem->method;
	}
}
