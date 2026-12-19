<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

defined( 'ABSPATH' ) || exit;

/**
 * Texts of the order notes the invoice service writes, for the NF-e and for the NFS-e.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class InvoiceNotes {

	/**
	 * Note of the automatic emission queued.
	 *
	 * @param int $timestamp Unix time of the emission.
	 */
	public static function scheduled( DocumentType $document, int $timestamp ): string {
		$when = InvoiceLabels::dateTime( $timestamp );

		if ( $document->isNfse() ) {
			/* translators: %s: date and time of the emission. */
			return sprintf( __( 'SquidCore: service invoice (NFS-e) scheduled for %s.', 'infixs-squidcore-erp' ), $when );
		}

		/* translators: %s: date and time of the emission. */
		return sprintf( __( 'SquidCore: invoice (NF-e) scheduled for %s.', 'infixs-squidcore-erp' ), $when );
	}

	/**
	 * Note of the status checks of an invoice still being processed that ran out.
	 */
	public static function stalled( DocumentType $document ): string {
		return $document->isNfse()
			? __( 'SquidCore: the service invoice (NFS-e) is still being processed by the national issuer. Use "Refresh" on the order to check it again.', 'infixs-squidcore-erp' )
			: __( 'SquidCore: the invoice is still being processed by SEFAZ. Use "Refresh" on the order to check it again.', 'infixs-squidcore-erp' );
	}

	/**
	 * The invoice moved to its state, to follow "SquidCore: "; blank for the states without a note.
	 */
	public static function state( InvoiceRecord $record ): string {
		return $record->documentType()->isNfse() ? self::nfseState( $record ) : self::nfeState( $record );
	}

	/**
	 * Note of what SquidCore warned about the emission (the invoice went out anyway); blank without warnings.
	 */
	public static function warnings( InvoiceRecord $record ): string {
		$warnings = $record->warnings();

		if ( ! $warnings ) {
			return '';
		}

		return __( 'SquidCore: the invoice was issued with warnings:', 'infixs-squidcore-erp' ) . "\n- " . implode( "\n- ", $warnings );
	}

	private static function nfeState( InvoiceRecord $record ): string {
		switch ( $record->state() ) {
			case InvoiceRecord::PROCESSING:
				return __( 'invoice (NF-e) sent, waiting for SEFAZ.', 'infixs-squidcore-erp' );
			case InvoiceRecord::AUTHORIZED:
				/* translators: 1: invoice number, 2: series, 3: access key. */
				return sprintf( __( 'invoice (NF-e) number %1$s, series %2$s authorized. Access key: %3$s.', 'infixs-squidcore-erp' ), $record->number(), $record->series(), $record->key() );
			case InvoiceRecord::ERROR:
				/* translators: %s: message returned by SEFAZ. */
				return sprintf( __( 'the invoice (NF-e) was rejected. %s', 'infixs-squidcore-erp' ), $record->message() ) . self::rejectionLine( $record );
			case InvoiceRecord::DENIED:
				/* translators: %s: message returned by SEFAZ. */
				return sprintf( __( 'the invoice (NF-e) was denied by SEFAZ. %s', 'infixs-squidcore-erp' ), $record->message() ) . self::rejectionLine( $record );
			case InvoiceRecord::CANCELLED:
				/* translators: %s: invoice number. */
				return sprintf( __( 'invoice (NF-e) number %s cancelled.', 'infixs-squidcore-erp' ), $record->number() );
		}

		return '';
	}

	private static function nfseState( InvoiceRecord $record ): string {
		switch ( $record->state() ) {
			case InvoiceRecord::PROCESSING:
				return __( 'service invoice (NFS-e) sent, waiting for the national issuer.', 'infixs-squidcore-erp' );
			case InvoiceRecord::AUTHORIZED:
				if ( $record->verificationCode() === '' ) {
					/* translators: 1: invoice number, 2: access key. */
					return sprintf( __( 'service invoice (NFS-e) number %1$s authorized. Access key: %2$s.', 'infixs-squidcore-erp' ), $record->number(), $record->key() );
				}

				/* translators: 1: invoice number, 2: verification code, 3: access key. */
				return sprintf( __( 'service invoice (NFS-e) number %1$s authorized. Verification code: %2$s. Access key: %3$s.', 'infixs-squidcore-erp' ), $record->number(), $record->verificationCode(), $record->key() );
			case InvoiceRecord::ERROR:
				$hint = $record->authorityHintAfterMessage();

				return sprintf(
					/* translators: %s: message returned by the national issuer. */
					__( 'the service invoice (NFS-e) was rejected. %s', 'infixs-squidcore-erp' ),
					self::withAuthorityCode( $record )
				) . ( $hint !== '' ? "\n" . $hint : '' );
			case InvoiceRecord::DENIED:
				return sprintf(
					/* translators: %s: message returned by the national issuer. */
					__( 'the service invoice (NFS-e) was denied by the national issuer. %s', 'infixs-squidcore-erp' ),
					self::withAuthorityCode( $record )
				);
			case InvoiceRecord::CANCELLED:
				/* translators: %s: invoice number. */
				return sprintf( __( 'service invoice (NFS-e) number %s cancelled.', 'infixs-squidcore-erp' ), $record->number() );
		}

		return '';
	}

	/**
	 * The message of the rejection with the official rule it broke ("E0207"), when SquidCore told it.
	 */
	private static function withAuthorityCode( InvoiceRecord $record ): string {
		$code = $record->authorityCode();

		/* translators: 1: message returned by the national issuer, 2: code of the official rule, e.g. "E0207". */
		return $code !== '' ? sprintf( __( '%1$s (%2$s)', 'infixs-squidcore-erp' ), $record->message(), $code ) : $record->message();
	}

	/**
	 * What to do about a rejection the store owner can fix (a number another system used...), on a line of its own.
	 */
	private static function rejectionLine( InvoiceRecord $record ): string {
		$rejection = $record->rejection();

		return $rejection ? "\n" . SefazRejectionAdvice::noteLine( $rejection ) : '';
	}
}
