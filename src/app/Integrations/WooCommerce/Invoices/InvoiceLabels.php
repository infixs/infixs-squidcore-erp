<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

defined( 'ABSPATH' ) || exit;

/**
 * Texts of the invoice states and attention reasons, and the ones that change between the NF-e and the NFS-e (the
 * authority, the PDF, the cancellation window), shared by notes, screens, emails and the REST API.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 */
class InvoiceLabels {

	public static function state( string $state ): string {
		switch ( $state ) {
			case InvoiceRecord::SCHEDULED:
				return __( 'Scheduled', 'infixs-squidcore-erp' );
			case InvoiceRecord::EMITTING:
				return __( 'Sending', 'infixs-squidcore-erp' );
			case InvoiceRecord::PROCESSING:
				return __( 'Processing', 'infixs-squidcore-erp' );
			case InvoiceRecord::AUTHORIZED:
				return __( 'Authorized', 'infixs-squidcore-erp' );
			case InvoiceRecord::BLOCKED:
				return __( 'Pending items', 'infixs-squidcore-erp' );
			case InvoiceRecord::ERROR:
				return __( 'Rejected', 'infixs-squidcore-erp' );
			case InvoiceRecord::DENIED:
				return __( 'Denied', 'infixs-squidcore-erp' );
			case InvoiceRecord::FAILED:
				return __( 'Failed', 'infixs-squidcore-erp' );
			case InvoiceRecord::CANCELLED:
				return __( 'Cancelled', 'infixs-squidcore-erp' );
			case InvoiceRecord::SKIPPED:
				return __( 'Not issued', 'infixs-squidcore-erp' );
		}

		return __( 'No invoice', 'infixs-squidcore-erp' );
	}

	/**
	 * Date and time in the format and time zone of the site.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function dateTime( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * When the invoice moved to its state, for the states that wait for the store owner ("Failed on 14/11/2026
	 * 21:30"); blank for the others. The admin app has the same sentences in its translations.
	 *
	 * @param int $timestamp Unix time of the change.
	 */
	public static function stateSince( string $state, int $timestamp ): string {
		$when = self::dateTime( $timestamp );

		switch ( $state ) {
			case InvoiceRecord::BLOCKED:
				/* translators: %s: date and time. */
				return sprintf( __( 'Pending items since %s', 'infixs-squidcore-erp' ), $when );
			case InvoiceRecord::ERROR:
				/* translators: %s: date and time. */
				return sprintf( __( 'Rejected on %s', 'infixs-squidcore-erp' ), $when );
			case InvoiceRecord::DENIED:
				/* translators: %s: date and time. */
				return sprintf( __( 'Denied on %s', 'infixs-squidcore-erp' ), $when );
			case InvoiceRecord::FAILED:
				/* translators: %s: date and time. */
				return sprintf( __( 'Failed on %s', 'infixs-squidcore-erp' ), $when );
		}

		return '';
	}

	/**
	 * The number of the invoice as the customer reads it: "NF-e number 123, series 1", or "NFS-e number 41" (the
	 * series of an NFS-e belongs to its DPS, not to the invoice).
	 */
	public static function number( DocumentType $document, string $number, string $series ): string {
		if ( $document->isNfse() ) {
			/* translators: %s: invoice number. */
			return sprintf( __( 'NFS-e number %s', 'infixs-squidcore-erp' ), $number );
		}

		/* translators: 1: invoice number, 2: invoice series. */
		return sprintf( __( 'NF-e number %1$s, series %2$s', 'infixs-squidcore-erp' ), $number, $series );
	}

	/**
	 * Name of the PDF of the invoice: the DANFE of the NF-e, the DANFSe of the NFS-e.
	 */
	public static function pdf( DocumentType $document ): string {
		return $document->isNfse()
			? __( 'Invoice PDF (DANFSe)', 'infixs-squidcore-erp' )
			: __( 'DANFE (PDF)', 'infixs-squidcore-erp' );
	}

	/**
	 * Link to download the PDF of the invoice, in the customer emails.
	 */
	public static function pdfDownload( DocumentType $document ): string {
		return $document->isNfse()
			? __( 'Download the invoice PDF (DANFSe)', 'infixs-squidcore-erp' )
			: __( 'Download the DANFE (PDF)', 'infixs-squidcore-erp' );
	}

	/**
	 * What the order box tells while the authority processes the invoice: SEFAZ for the NF-e, the national issuer for
	 * the NFS-e.
	 *
	 * @param bool $stalled The status checks ran out and the invoice is still being processed.
	 */
	public static function processing( DocumentType $document, bool $stalled ): string {
		if ( $document->isNfse() ) {
			return $stalled
				? __( 'The national issuer is taking longer than usual. Click "Refresh" to check again.', 'infixs-squidcore-erp' )
				: __( 'Waiting for the national issuer to authorize the NFS-e.', 'infixs-squidcore-erp' );
		}

		return $stalled
			? __( 'SEFAZ is taking longer than usual. Click "Refresh" to check again.', 'infixs-squidcore-erp' )
			: __( 'Waiting for SEFAZ to authorize the invoice.', 'infixs-squidcore-erp' );
	}

	/**
	 * Label of the cancellation reason, which goes to the authority.
	 */
	public static function cancellationReason( DocumentType $document ): string {
		return $document->isNfse()
			? __( 'Reason for the cancellation (sent to the national issuer)', 'infixs-squidcore-erp' )
			: __( 'Reason for the cancellation (sent to SEFAZ)', 'infixs-squidcore-erp' );
	}

	/**
	 * Until when an authorized invoice can be cancelled, or what to do once it can no longer be. The NF-e has 24
	 * hours and then a return invoice; the NFS-e has the window of the municipality and no return invoice.
	 *
	 * @param bool   $canCancel Whether the invoice can still be cancelled.
	 * @param string $deadline  Last moment to cancel it, formatted; blank when unknown (the NFS-e of a municipality
	 *                          SquidCore has no window for).
	 */
	public static function cancelWindow( DocumentType $document, bool $canCancel, string $deadline ): string {
		if ( $canCancel && $deadline !== '' ) {
			/* translators: %s: date and time. */
			return sprintf( __( 'Can be cancelled until %s.', 'infixs-squidcore-erp' ), $deadline );
		}

		if ( $document->isNfse() ) {
			return $canCancel
				? __( 'Can be cancelled within the cancellation window of the municipality.', 'infixs-squidcore-erp' )
				: __( 'The cancellation window of the municipality for this NFS-e has ended. Outside it, the correction is made with the city hall.', 'infixs-squidcore-erp' );
		}

		return __( 'The cancellation window has ended. To undo it, issue a return invoice (NF-e de devolução) in SquidCore.', 'infixs-squidcore-erp' );
	}

	/**
	 * Why the order goes without an invoice when the store owner chose "Ignore": the order note and the message of the
	 * record.
	 *
	 * @param string $by        Name of who ignored it.
	 * @param int    $timestamp Unix time.
	 */
	public static function ignored( string $by, int $timestamp ): string {
		return sprintf(
			/* translators: 1: name of the user, 2: date and time. */
			__( 'Invoice ignored by %1$s on %2$s. To issue it later, click "Issue now".', 'infixs-squidcore-erp' ),
			$by,
			self::dateTime( $timestamp )
		);
	}

	/**
	 * What the store owner has to do about an authorized invoice.
	 *
	 * @param DocumentType|null $document Document of the invoice; null is the NF-e.
	 */
	public static function attention( string $reason, ?DocumentType $document = null ): string {
		if ( $document !== null && $document->isNfse() ) {
			return self::nfseAttention( $reason );
		}

		switch ( $reason ) {
			case InvoiceRecord::ATTENTION_ORDER_CANCELLED:
				return __( 'The order was cancelled but its invoice is authorized. Cancel the invoice (up to 24 hours after the authorization) or issue a return invoice (NF-e de devolução) in SquidCore.', 'infixs-squidcore-erp' );
			case InvoiceRecord::ATTENTION_ORDER_REFUNDED:
				return __( 'The order was refunded but its invoice is authorized. Cancel the invoice (up to 24 hours after the authorization) or issue a return invoice (NF-e de devolução) in SquidCore.', 'infixs-squidcore-erp' );
			case InvoiceRecord::ATTENTION_PARTIAL_REFUND:
				return __( 'The order was partially refunded. Issue a partial return invoice (NF-e de devolução) in SquidCore.', 'infixs-squidcore-erp' );
			case InvoiceRecord::ATTENTION_PREPOST_USES_CANCELLED_INVOICE:
				return __( 'The Correios pre-posting of this order was created with the invoice that was cancelled. Cancel the pre-posting in Correios Automático and create it again with the new invoice.', 'infixs-squidcore-erp' );
		}

		return '';
	}

	/**
	 * What the store owner has to do about the invoice of an order, for every reason it has (the order cancelled and
	 * two valid NFS-e, say); blank when none.
	 */
	public static function attentionOf( InvoiceRecord $record ): string {
		return implode( ' ', array_map( function ( $reason ) use ( $record ) {
			return self::attention( $reason, $record->documentType() );
		}, $record->attentions() ) );
	}

	/**
	 * What the store owner has to do about an authorized NFS-e. There is no return invoice for a service: the NFS-e
	 * is cancelled within the window of the municipality.
	 */
	private static function nfseAttention( string $reason ): string {
		switch ( $reason ) {
			case InvoiceRecord::ATTENTION_ORDER_CANCELLED:
				return __( 'The order was cancelled but its service invoice (NFS-e) is authorized. Cancel the NFS-e within the cancellation window of the municipality.', 'infixs-squidcore-erp' );
			case InvoiceRecord::ATTENTION_ORDER_REFUNDED:
				return __( 'The order was refunded but its service invoice (NFS-e) is authorized. Cancel the NFS-e within the cancellation window of the municipality.', 'infixs-squidcore-erp' );
			case InvoiceRecord::ATTENTION_PARTIAL_REFUND:
				return __( 'The order was partially refunded and its service invoice (NFS-e) keeps the full amount. If it must change, cancel the NFS-e and issue it again.', 'infixs-squidcore-erp' );
			case InvoiceRecord::ATTENTION_LATE_AUTHORIZATION:
				return __( 'This order has two valid service invoices (NFS-e): the national issuer authorized one of them after the other. Cancel one of them in SquidCore.', 'infixs-squidcore-erp' );
		}

		return '';
	}

	/**
	 * Notice for the result of filling the missing NCM with AI.
	 *
	 * @param array $result {filled: array, failed: array, retried: bool}
	 *
	 * @return array{type: string, message: string}
	 */
	public static function ncmFillResult( array $result ): array {
		$filled = count( (array) ( $result['filled'] ?? [] ) );
		$failed = count( (array) ( $result['failed'] ?? [] ) );

		if ( $filled === 0 ) {
			return [
				'type' => 'error',
				'message' => __( 'The AI could not suggest an NCM for the products. Fill it in SquidCore and try again.', 'infixs-squidcore-erp' ),
			];
		}

		$message = sprintf(
			/* translators: %d: number of products. */
			_n( 'NCM filled by AI for %d product. Review it in SquidCore.', 'NCM filled by AI for %d products. Review them in SquidCore.', $filled, 'infixs-squidcore-erp' ),
			$filled
		);

		if ( ! empty( $result['retried'] ) ) {
			$message .= ' ' . __( 'The invoice was requested again.', 'infixs-squidcore-erp' );
		}

		if ( $failed > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of products. */
				_n( '%d product is still without NCM: fill it in SquidCore, then click "Try again".', '%d products are still without NCM: fill them in SquidCore, then click "Try again".', $failed, 'infixs-squidcore-erp' ),
				$failed
			);
		}

		return [
			'type' => $failed > 0 ? 'warning' : 'success',
			'message' => $message,
		];
	}

	/**
	 * Order note listing the products that got an NCM from the AI of SquidCore, blank when none.
	 *
	 * @param array[] $filled Products filled by the AI ({wcProductId, ncm, descricao}).
	 */
	public static function ncmFilledNote( array $filled ): string {
		$lines = [];

		foreach ( $filled as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$ncm = sanitize_text_field( (string) ( $item['ncm'] ?? '' ) );

			if ( $ncm === '' ) {
				continue;
			}

			$product_id = (int) ( $item['wcProductId'] ?? 0 );
			$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
			$name = $product instanceof \WC_Product ? sanitize_text_field( $product->get_name() ) : ( $product_id > 0 ? '#' . $product_id : __( 'Product', 'infixs-squidcore-erp' ) );
			$description = sanitize_text_field( (string) ( $item['descricao'] ?? '' ) );

			$lines[] = $description !== ''
				/* translators: 1: product name, 2: NCM code, 3: NCM description. */
				? sprintf( __( '%1$s: NCM %2$s (%3$s)', 'infixs-squidcore-erp' ), $name, $ncm, $description )
				/* translators: 1: product name, 2: NCM code. */
				: sprintf( __( '%1$s: NCM %2$s', 'infixs-squidcore-erp' ), $name, $ncm );
		}

		if ( ! $lines ) {
			return '';
		}

		return __( 'SquidCore: NCM filled by AI (review it in SquidCore):', 'infixs-squidcore-erp' ) . "\n- " . implode( "\n- ", $lines );
	}
}
