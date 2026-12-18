<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

use Infixs\SquidCore\Support\SquidCoreUrls;

defined( 'ABSPATH' ) || exit;

/**
 * Where the store owner fixes what keeps an NFS-e from going out, from the place SquidCore names (`target`): the
 * NFS-e settings or the company of SquidCore, or the order itself (the customer of the NFS-e is the buyer). Gives the
 * link of each pending item and the advice of a rejection, with the hint SquidCore wrote for it.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class NfseFixAdvice {

	/**
	 * SquidCore > Settings > NFS-e: the activation, the service, the numbering of the DPS.
	 */
	public const TARGET_NFSE_SETTINGS = 'org-nfse-settings';

	/**
	 * SquidCore > Settings > Company: the issuer and its certificate.
	 */
	public const TARGET_COMPANY = 'company';

	/**
	 * The order of the store: the billing details of the buyer, the customer of the NFS-e.
	 */
	public const TARGET_ORDER = 'woo-order';

	/**
	 * Kind of the advice, beside the ones of SEFAZ (SefazRejection).
	 */
	public const KIND = 'nfse_fix';

	/**
	 * @var SquidCoreUrls
	 */
	protected $urls;

	public function __construct( SquidCoreUrls $urls ) {
		$this->urls = $urls;
	}

	/**
	 * Where a pending item or a rejection is fixed: a screen of SquidCore (url and its label), or the order itself
	 * (no url: the store owner is on it, or has its link beside).
	 *
	 * @param string $target Place SquidCore names (TARGET_*); any other has no link.
	 *
	 * @return array{url: string, label: string} Blank when the place has nothing to link.
	 */
	public function link( string $target ): array {
		switch ( $target ) {
			case self::TARGET_NFSE_SETTINGS:
				return [
					'url' => $this->urls->nfseSettingsUrl(),
					'label' => __( 'Open the NFS-e settings in SquidCore', 'infixs-squidcore-erp' ),
				];
			case self::TARGET_COMPANY:
				return [
					'url' => $this->urls->companySettingsUrl(),
					'label' => __( 'Open the company settings in SquidCore', 'infixs-squidcore-erp' ),
				];
			case self::TARGET_ORDER:
				return [
					'url' => '',
					'label' => __( 'Fix it in the billing details of the order, then try again.', 'infixs-squidcore-erp' ),
				];
		}

		return [
			'url' => '',
			'label' => '',
		];
	}

	/**
	 * Advice for an NFS-e rejected, denied or not issued, when SquidCore told how to fix it (its hint) or where.
	 *
	 * @return array|null The shape of SefazRejectionAdvice::build(), of KIND; the message of the record is the cause,
	 *                    told apart. Null for the NF-e, the other states, and when nothing tells how to fix it.
	 */
	public function forRecord( InvoiceRecord $record ): ?array {
		if ( ! $record->documentType()->isNfse() || ! $record->is( InvoiceRecord::ERROR, InvoiceRecord::DENIED, InvoiceRecord::FAILED ) ) {
			return null;
		}

		$link = $this->link( $record->fixTarget() );
		$steps = array_values( array_filter( [ $record->authorityHint(), $link['url'] === '' ? $link['label'] : '' ] ) );

		if ( ! $steps && $link['url'] === '' ) {
			return null;
		}

		return [
			'kind' => self::KIND,
			'title' => __( 'How to fix this NFS-e', 'infixs-squidcore-erp' ),
			'cause' => '',
			'steps' => $steps,
			'summary' => '',
			'summarySteps' => $steps,
			'actionUrl' => $link['url'],
			'actionLabel' => $link['url'] !== '' ? $link['label'] : '',
		];
	}
}
