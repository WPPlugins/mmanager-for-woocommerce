<?php
/**
 * Stored settings.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin options.
 *
 * The integration key is the only secret. It is stored encrypted with a key
 * derived from the site's salts, so that a copy of the options table does not
 * reveal it, and it is never displayed again once saved. Defining
 * MMANAGER_WC_API_KEY in wp-config.php keeps it out of the database entirely;
 * the address then comes from wp-config.php too (MMANAGER_WC_URL), so that
 * nobody can send that key elsewhere from the settings screen.
 */
final class Settings {

	public const URL           = 'mmanager_wc_url';
	public const KEY           = 'mmanager_wc_key';
	public const ESTABLISHMENT = 'mmanager_wc_establishment';
	public const NATURE        = 'mmanager_wc_nature';
	public const STORE_ID      = 'mmanager_wc_store_id';
	public const LAST_RUN      = 'mmanager_wc_last_run';
	public const DB_VERSION    = 'mmanager_wc_db_version';
	public const SINCE         = 'mmanager_wc_since';
	public const SITE          = 'mmanager_wc_site';

	/** Every option the plugin writes, for uninstall. */
	public const ALL = array(
		self::URL,
		self::KEY,
		self::ESTABLISHMENT,
		self::NATURE,
		self::STORE_ID,
		self::LAST_RUN,
		self::DB_VERSION,
		self::SINCE,
		self::SITE,
	);

	/** Constant that takes precedence over the stored key. */
	private const KEY_CONSTANT = 'MMANAGER_WC_API_KEY';

	/** Constant that takes precedence over the stored address. */
	private const URL_CONSTANT = 'MMANAGER_WC_URL';

	/**
	 * The m'Manager address, without trailing slash.
	 */
	public static function url(): string {
		if ( self::url_from_constant() ) {
			// The form's shape: https, no path. Only the shape, read on every
			// request; the host itself is checked when a request leaves.
			$url = rtrim( trim( (string) constant( self::URL_CONSTANT ) ), '/' );

			return self::is_local_url( $url ) || 1 === preg_match( '#^https://[a-z0-9.-]+(:\d+)?$#i', $url ) ? $url : '';
		}

		// A key from wp-config.php only goes to an address from wp-config.php.
		return self::key_from_constant() ? '' : rtrim( (string) get_option( self::URL, '' ), '/' );
	}

	/**
	 * The address of this site, as the connection was confirmed for.
	 *
	 * Read from the option, not through home_url(), which plugins filter.
	 * Without the scheme: moving to https is not moving the store.
	 */
	public static function site(): string {
		return strtolower( rtrim( (string) preg_replace( '#^https?://#i', '', (string) get_option( 'home' ) ), '/' ) );
	}

	/**
	 * Whether the site moved since the connection was set up.
	 *
	 * A copy of the site (staging, a clone, a restored backup elsewhere) keeps
	 * the key, the store identifier and the queue: it would issue invoices
	 * under the real store's references for orders nobody placed. Sending
	 * stops there until an administrator confirms the new address.
	 */
	public static function moved(): bool {
		$confirmed = (string) get_option( self::SITE, '' );

		if ( '' === $confirmed ) {
			// Set up before this check existed: this address is the store's.
			if ( '' !== self::key() ) {
				self::confirm_site();
			}

			return false;
		}

		return ! hash_equals( $confirmed, self::site() );
	}

	/**
	 * The address the connection was confirmed for, or an empty string.
	 */
	public static function confirmed_site(): string {
		return (string) get_option( self::SITE, '' );
	}

	/**
	 * Confirms the connection for the current address of the site.
	 */
	public static function confirm_site(): void {
		update_option( self::SITE, self::site(), false );
	}

	/**
	 * Whether the address comes from wp-config.php.
	 */
	public static function url_from_constant(): bool {
		return defined( self::URL_CONSTANT );
	}

	/**
	 * The integration key in clear, or an empty string.
	 */
	public static function key(): string {
		if ( defined( self::KEY_CONSTANT ) ) {
			return trim( (string) constant( self::KEY_CONSTANT ) );
		}

		$stored = (string) get_option( self::KEY, '' );
		if ( '' === $stored ) {
			return '';
		}

		try {
			$raw = sodium_base642bin( $stored, SODIUM_BASE64_VARIANT_ORIGINAL );
		} catch ( \SodiumException $e ) {
			return '';
		}
		if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}

		$clear = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::cipher_key()
		);

		// False when the salts changed since the key was saved: it must be entered again.
		return false === $clear ? '' : $clear;
	}

	/**
	 * Whether a key is stored but can no longer be decrypted.
	 */
	public static function key_unreadable(): bool {
		return ! self::key_from_constant() && '' !== (string) get_option( self::KEY, '' ) && '' === self::key();
	}

	/**
	 * Whether the key comes from wp-config.php.
	 */
	public static function key_from_constant(): bool {
		return defined( self::KEY_CONSTANT );
	}

	/**
	 * Encrypts and stores the integration key.
	 *
	 * @param string $key Key in clear.
	 */
	public static function store_key( string $key ): void {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		update_option(
			self::KEY,
			sodium_bin2base64( $nonce . sodium_crypto_secretbox( $key, $nonce, self::cipher_key() ), SODIUM_BASE64_VARIANT_ORIGINAL ),
			false
		);

		// A key typed on this site is meant for this site.
		self::confirm_site();
	}

	/**
	 * Whether a string has the shape of an integration key.
	 *
	 * @param string $key Candidate.
	 */
	public static function is_key( string $key ): bool {
		return 1 === preg_match( '/^mmi_[A-Za-z0-9_-]{20,}$/', $key );
	}

	/**
	 * Whether an address is acceptable: a public HTTPS host, or plain HTTP on
	 * this machine while WordPress runs as a local or development install.
	 *
	 * A public host is checked by wp_http_validate_url(): it must resolve
	 * outside loopback and private ranges, on a standard port. That function
	 * lets the site's own host through, so it is refused here: the setting
	 * cannot point the store at itself or at its own network.
	 *
	 * @param string $url Address without trailing slash.
	 */
	public static function is_url( string $url ): bool {
		if ( self::is_local_url( $url ) ) {
			return true;
		}
		if ( 1 !== preg_match( '#^https://([a-z0-9.-]+)(:\d+)?$#i', $url, $parts ) ) {
			return false;
		}
		$own_host = strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );

		return strtolower( trim( $parts[1], '.' ) ) !== $own_host && false !== wp_http_validate_url( $url );
	}

	/**
	 * Whether an address is an m'Manager running on this machine, accepted on a
	 * local or development install only.
	 *
	 * @param string $url Address without trailing slash.
	 */
	public static function is_local_url( string $url ): bool {
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			&& 1 === preg_match( '#^http://(localhost|127\.0\.0\.1|host\.docker\.internal)(:\d+)?$#', $url );
	}

	/**
	 * Issuing establishment (SIRET), or an empty string.
	 */
	public static function establishment(): string {
		return (string) get_option( self::ESTABLISHMENT, '' );
	}

	/**
	 * What the store sells: goods or services.
	 */
	public static function nature(): string {
		return 'services' === get_option( self::NATURE ) ? 'services' : 'goods';
	}

	/**
	 * The store's part of the external references (wc:{store}:order:{id}).
	 *
	 * Drawn at random on installation (Plugin::upgrade()): two stores issuing
	 * in the same m'Manager company must never share references, or one would
	 * take the other's documents for its own. A copy of the site keeps the
	 * option, and must be given its own before it issues anything.
	 */
	public static function store_id(): string {
		return (string) get_option( self::STORE_ID, '' );
	}

	/**
	 * When the plugin started invoicing (Unix time); orders paid before are
	 * left alone. Zero for an installation that predates this rule.
	 */
	public static function since(): int {
		return (int) get_option( self::SINCE, 0 );
	}

	/**
	 * Whether a store id is acceptable inside an external reference.
	 *
	 * @param string $id Candidate.
	 */
	public static function is_store_id( string $id ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._-]{1,40}$/', $id );
	}

	/**
	 * The secretbox key, derived from the site's salts.
	 */
	private static function cipher_key(): string {
		return sodium_crypto_generichash( wp_salt( 'secure_auth' ) . '|mmanager-for-woocommerce', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
