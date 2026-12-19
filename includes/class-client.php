<?php
/**
 * HTTP client for the m'Manager integration API.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over the WordPress HTTP API.
 *
 * TLS is always verified and redirects are never followed: the key travels in
 * every request and must not be replayed to another host. Requests go through
 * wp_safe_remote_request(), which refuses loopback and private addresses. On a
 * local or development install, an m'Manager on this machine is let through
 * for the duration of the request, by host and port. Timeouts are short
 * because a call can happen while a shop manager waits on an order screen.
 * Responses are capped in size: a document is a few hundred kilobytes, an
 * answer in JSON a few kilobytes, and anything beyond is refused unread.
 */
final class Client {

	/** Largest PDF accepted. */
	private const MAX_PDF = 10 * MB_IN_BYTES;

	/** Largest JSON answer accepted. */
	private const MAX_JSON = 256 * KB_IN_BYTES;

	/**
	 * Constructor.
	 *
	 * @param string $base_url m'Manager address, without trailing slash.
	 * @param string $key      Integration key (mmi_…).
	 */
	public function __construct(
		private readonly string $base_url,
		private readonly string $key,
	) {
	}

	/**
	 * The configured client, or null while the address or the key is missing.
	 */
	public static function from_settings(): ?self {
		$url = Settings::url();
		$key = Settings::key();

		return '' === $url || '' === $key || Settings::moved() ? null : new self( $url, $key );
	}

	/**
	 * Sends a request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $path   Path under the m'Manager address.
	 * @param string|null $body   Body already encoded as JSON, byte for byte the
	 *                            same on every retry so the server recognises a replay.
	 * @param string      $accept Expected media type.
	 * @param int         $timeout Seconds to wait.
	 * @return array{status:int, body:array<string,mixed>|null, raw:string, headers:array<string,string>, error:string|null}
	 */
	public function send( string $method, string $path, ?string $body = null, string $accept = 'application/json', int $timeout = 20 ): array {
		$limit   = 'application/pdf' === $accept ? self::MAX_PDF : self::MAX_JSON;
		$headers = array(
			'Authorization' => 'Bearer ' . $this->key,
			'Accept'        => $accept,
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}

		$local = Settings::is_local_url( $this->base_url ) ? wp_parse_url( $this->base_url ) : null;
		if ( null !== $local ) {
			$external = static fn ( $is_external, $host ) => $is_external || $host === $local['host'];
			$ports    = static fn ( $allowed ) => array_merge( (array) $allowed, array( (int) ( $local['port'] ?? 80 ) ) );
			add_filter( 'http_request_host_is_external', $external, 10, 2 );
			add_filter( 'http_allowed_safe_ports', $ports );
		}

		try {
			$response = wp_safe_remote_request(
				$this->base_url . $path,
				array(
					'method'              => $method,
					'headers'             => $headers,
					'body'                => $body,
					'timeout'             => $timeout,
					'redirection'         => 0,
					'limit_response_size' => $limit + 1,
					'sslverify'           => true,
					'user-agent'          => 'mmanager-for-woocommerce/' . MMANAGER_WC_VERSION,
				)
			);
		} finally {
			if ( null !== $local ) {
				remove_filter( 'http_request_host_is_external', $external, 10 );
				remove_filter( 'http_allowed_safe_ports', $ports );
			}
		}

		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 0,
				'body'    => null,
				'raw'     => '',
				'headers' => array(),
				'error'   => $response->get_error_message(),
			);
		}

		$raw    = (string) wp_remote_retrieve_body( $response );
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( strlen( $raw ) > $limit ) {
			// A refusal keeps its status, and stays a refusal: only an answer
			// that should have been read counts as a failed exchange.
			return array(
				'status'  => $status >= 400 && $status < 500 ? $status : 0,
				'body'    => null,
				'raw'     => '',
				'headers' => array(),
				'error'   => __( 'The m\'Manager answer is too large.', 'mmanager-for-woocommerce' ),
			);
		}

		$decoded = null;
		$type    = (string) wp_remote_retrieve_header( $response, 'content-type' );

		if ( '' !== $raw && str_starts_with( $type, 'application/json' ) ) {
			$json    = json_decode( $raw, true );
			$decoded = is_array( $json ) ? $json : null;
		}

		$flat = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$flat[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		return array(
			'status'  => $status,
			'body'    => $decoded,
			'raw'     => $raw,
			'headers' => $flat,
			'error'   => null,
		);
	}

	/**
	 * The invoice issued under an external reference, or null when there is none.
	 *
	 * This is how a store that lost a response finds out whether its previous
	 * attempt went through, before deciding to send again.
	 *
	 * @param string $reference External reference.
	 * @return array{id:string, number:string}|null
	 */
	public function find( string $reference ): ?array {
		$response = $this->send( 'GET', '/api/invoices/by-reference?externalReference=' . rawurlencode( $reference ) );

		$id     = $response['body']['id'] ?? null;
		$number = $response['body']['number'] ?? null;

		if ( 200 !== $response['status'] || ! is_string( $id ) || ! self::is_id( $id ) || ! is_string( $number ) || '' === $number ) {
			return null;
		}

		$total = $response['body']['grandTotal'] ?? null;

		return array(
			'id'         => $id,
			'number'     => $number,
			'grandTotal' => is_int( $total ) || is_float( $total ) ? (float) $total : null,
		);
	}

	/**
	 * The archived Factur-X of an invoice, or null.
	 *
	 * @param string $invoice_id m'Manager invoice id.
	 */
	public function pdf( string $invoice_id ): ?string {
		if ( ! self::is_id( $invoice_id ) ) {
			return null;
		}

		$response = $this->send( 'GET', '/api/invoices/' . $invoice_id . '/pdf', null, 'application/pdf' );

		return 200 === $response['status']
			&& str_starts_with( strtolower( $response['headers']['content-type'] ?? '' ), 'application/pdf' )
			&& str_starts_with( $response['raw'], '%PDF' )
			? $response['raw'] : null;
	}

	/**
	 * The network status of an invoice, or null when it cannot be read.
	 *
	 * @param string $invoice_id m'Manager invoice id.
	 * @return array<string,mixed>|null
	 */
	public function transmission( string $invoice_id ): ?array {
		if ( ! self::is_id( $invoice_id ) ) {
			return null;
		}

		// Read while the order screen is displayed: a short wait.
		$response = $this->send( 'GET', '/api/invoices/' . $invoice_id . '/transmission', null, 'application/json', 8 );

		return 200 === $response['status'] && is_array( $response['body'] ) ? $response['body'] : null;
	}

	/**
	 * Whether a string looks like an m'Manager document id (a UUID).
	 *
	 * @param string $id Candidate.
	 */
	public static function is_id( string $id ): bool {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id );
	}
}
