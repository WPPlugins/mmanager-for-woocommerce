<?php
/**
 * Shop manager email: Documents have been waiting for m'Manager for an hour or more.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Documents have been waiting for m'Manager for an hour or more.
 *
 * A class of its own: WooCommerce tells its emails apart by class, in the
 * preview of the email settings among others.
 */
final class Outage_Backlog_Email extends Outage_Email {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( self::BACKLOG );
	}
}
