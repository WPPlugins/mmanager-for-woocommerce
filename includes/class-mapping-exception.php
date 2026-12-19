<?php
/**
 * Mapping failure.
 *
 * @package Mmanager\WooCommerce
 */

namespace Mmanager\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * An order that cannot be turned into a document without guessing.
 *
 * The message is shown as is to the shop manager: it says what is missing and
 * what to do.
 */
final class Mapping_Exception extends \RuntimeException {
}
