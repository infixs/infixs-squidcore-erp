<?php

namespace Infixs\SquidCore\Integrations\WebmaniaBR;

use Infixs\SquidCore\Integrations\WooCommerce\Invoices\DocumentType;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps SquidCore from issuing a second invoice automatically for an order WebmaniaBR already invoiced with the same
 * document (an NF-e for the NF-e, an NFS-e for the NFS-e), both when the emission is queued and right before it runs.
 * The manual emission stays free: the store owner decides.
 *
 * @package Infixs\SquidCore
 * @since   1.3.0
 */
class WebmaniaInvoiceBridge {

	/**
	 * @var WebmaniaInvoiceHistory
	 */
	protected $history;

	public function __construct( WebmaniaInvoiceHistory $history ) {
		$this->history = $history;
	}

	public function register(): void {
		add_filter( 'infixs_squidcore_invoice_skip_reason', [ $this, 'skipReason' ], 10, 4 );
	}

	/**
	 * @param string|null $reason        Reason given by an earlier callback, kept as is.
	 * @param \WC_Order   $order
	 * @param string      $trigger       payment, correios or emit.
	 * @param string      $document_type Document of the emission: nfe or nfse.
	 *
	 * @return string|null Text of the order note, null when WebmaniaBR did not invoice the order.
	 */
	public function skipReason( $reason, $order, $trigger = '', $document_type = DocumentType::NFE ) {
		if ( $reason !== null || ! $order instanceof \WC_Order ) {
			return $reason;
		}

		$document = DocumentType::from( $document_type );
		$invoice = $this->history->blocksAutomaticEmission( $order, $document );

		if ( $invoice === null ) {
			return null;
		}

		if ( $document->isNfse() ) {
			return $invoice['number'] === ''
				? __( 'Automatic invoice skipped: this order already has an NFS-e issued by WebmaniaBR. To issue another one, use the Issue now button.', 'infixs-squidcore-erp' )
				/* translators: %s: NFS-e number. */
				: sprintf( __( 'Automatic invoice skipped: this order already has NFS-e no. %s issued by WebmaniaBR. To issue another one, use the Issue now button.', 'infixs-squidcore-erp' ), $invoice['number'] );
		}

		if ( $invoice['number'] === '' || $invoice['series'] === '' ) {
			return __( 'Automatic invoice skipped: this order already has an NF-e issued by WebmaniaBR. To issue another one, use the Issue now button.', 'infixs-squidcore-erp' );
		}

		return sprintf(
			/* translators: 1: NF-e number, 2: NF-e series. */
			__( 'Automatic invoice skipped: this order already has NF-e no. %1$s, series %2$s, issued by WebmaniaBR. To issue another one, use the Issue now button.', 'infixs-squidcore-erp' ),
			$invoice['number'],
			$invoice['series']
		);
	}
}
