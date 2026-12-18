<?php

namespace Infixs\SquidCore\Http\Controllers\Api\V1;

use Infixs\SquidCore\AvelPress\Routing\Controller;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\NfseStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Situation of the NFS-e in SquidCore, for the invoice settings of the dashboard.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class NfseStatusV1Controller extends Controller {

	public function show() {
		$status = \infixs_squidcore_app( NfseStatus::class )->current();

		if ( is_wp_error( $status ) ) {
			return $status;
		}

		return [
			'data' => $status,
		];
	}
}
