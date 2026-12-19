<?php
/**
 * The shop manager emails about an m'Manager outage.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Two WooCommerce emails sharing this class: documents are waiting, then
 * they are all sent. Each can be turned off, and sent elsewhere than the site
 * address, under WooCommerce → Settings → Emails.
 */
abstract class Outage_Email extends \WC_Email {

	public const BACKLOG   = 'backlog';
	public const RECOVERED = 'recovered';

	/**
	 * Values for the templates.
	 *
	 * @var array<string,mixed>
	 */
	private array $facts = array();

	/**
	 * Constructor.
	 *
	 * @param string $kind self::BACKLOG or self::RECOVERED.
	 */
	protected function __construct( private string $kind ) {
		$this->id             = 'mmanager_wc_' . $kind;
		$this->customer_email = false;
		$this->template_base  = MMANAGER_WC_DIR . 'templates/';
		$this->template_html  = 'emails/mmanager-wc-outage.php';
		$this->template_plain = 'emails/plain/mmanager-wc-outage.php';
		$this->placeholders   = array( '{count}' => '' );

		if ( self::BACKLOG === $kind ) {
			$this->title       = __( 'm\'Manager: documents waiting', 'mmanager-for-woocommerce' );
			$this->description = __( 'Sent to the shop manager when documents have been waiting for m\'Manager for more than an hour. Once per outage.', 'mmanager-for-woocommerce' );
		} else {
			$this->title       = __( 'm\'Manager: documents sent', 'mmanager-for-woocommerce' );
			$this->description = __( 'Sent to the shop manager once the documents that were waiting during an outage have all left.', 'mmanager-for-woocommerce' );
		}

		parent::__construct();

		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	/**
	 * Settings, with the recipient.
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		$this->form_fields = array_merge(
			array_slice( $this->form_fields, 0, 1, true ),
			array(
				'recipient' => array(
					'title'       => __( 'Recipient(s)', 'mmanager-for-woocommerce' ),
					'type'        => 'text',
					/* translators: %s: site admin email. */
					'description' => sprintf( __( 'Separate addresses with commas. Defaults to %s.', 'mmanager-for-woocommerce' ), '<code>' . esc_html( get_option( 'admin_email' ) ) . '</code>' ),
					'placeholder' => '',
					'default'     => '',
					'desc_tip'    => true,
				),
			),
			array_slice( $this->form_fields, 1, null, true )
		);
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject() {
		return self::BACKLOG === $this->kind
			? __( '[{site_title}] m\'Manager: documents waiting to be sent ({count})', 'mmanager-for-woocommerce' )
			: __( '[{site_title}] m\'Manager: the waiting documents have been sent', 'mmanager-for-woocommerce' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading() {
		return self::BACKLOG === $this->kind
			? __( 'Documents waiting for m\'Manager', 'mmanager-for-woocommerce' )
			: __( 'Documents sent to m\'Manager', 'mmanager-for-woocommerce' );
	}

	/**
	 * Documents have been waiting for an hour or more.
	 *
	 * @param int    $count  Pending documents.
	 * @param int    $since  Creation time of the oldest one.
	 * @param string $reason Last answer, or error, for it.
	 * @return bool Whether the email went out.
	 */
	public function send_backlog( int $count, int $since, string $reason ): bool {
		return $this->deliver(
			array(
				'count'  => $count,
				'since'  => $since,
				'reason' => $reason,
			)
		);
	}

	/**
	 * The documents of the outage are gone.
	 *
	 * @param int $errors Documents in error, waiting for a decision.
	 * @return bool Whether the email went out.
	 */
	public function send_recovered( int $errors ): bool {
		return $this->deliver( array( 'errors' => $errors ) );
	}

	/**
	 * Sends the email.
	 *
	 * @param array<string,mixed> $facts Values for the templates.
	 */
	private function deliver( array $facts ): bool {
		if ( ! $this->get_recipient() ) {
			return false;
		}

		// The shop manager reads the site's language, whoever runs the queue.
		wc_switch_to_site_locale();
		$this->setup_locale();

		try {
			$this->facts                   = $facts;
			$this->placeholders['{count}'] = (string) ( $facts['count'] ?? '' );

			return $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), array() );
		} finally {
			$this->restore_locale();
			wc_restore_locale();
		}
	}

	/**
	 * Sample values for the WooCommerce preview.
	 */
	public function prepare_preview(): void {
		$this->facts                   = array(
			'count'  => 3,
			'since'  => time() - 2 * HOUR_IN_SECONDS,
			/* translators: %s: network error. */
			'reason' => sprintf( __( 'm\'Manager is unreachable: %s', 'mmanager-for-woocommerce' ), __( 'no response', 'mmanager-for-woocommerce' ) ),
			'errors' => 0,
		);
		$this->placeholders['{count}'] = '3';
	}

	/**
	 * HTML content.
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain text content.
	 */
	public function get_content_plain() {
		// Plain text: escaped in the template like the others, then decoded,
		// or WooCommerce drops the apostrophes it does not recognise as
		// entities.
		return wp_specialchars_decode( wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base ), ENT_QUOTES );
	}

	/**
	 * Template arguments.
	 *
	 * @param bool $plain_text Plain text email.
	 * @return array<string,mixed>
	 */
	private function template_args( bool $plain_text ): array {
		return array(
			'kind'               => $this->kind,
			'count'              => (int) ( $this->facts['count'] ?? 0 ),
			'since'              => (int) ( $this->facts['since'] ?? 0 ),
			'reason'             => (string) ( $this->facts['reason'] ?? '' ),
			'errors'             => (int) ( $this->facts['errors'] ?? 0 ),
			'settings_url'       => Admin_Page::url(),
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => true,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}
}
