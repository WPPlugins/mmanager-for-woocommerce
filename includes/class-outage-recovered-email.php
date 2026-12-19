<?php
/**
 * Shop manager email: The documents that waited during an outage have all left.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The documents that waited during an outage have all left.
 *
 * A class of its own: WooCommerce tells its emails apart by class, in the
 * preview of the email settings among others.
 */
final class Outage_Recovered_Email extends Outage_Email {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( self::RECOVERED );
	}
}
