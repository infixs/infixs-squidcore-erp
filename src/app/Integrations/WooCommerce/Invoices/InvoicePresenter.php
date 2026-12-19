<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

use Infixs\SquidCore\Integrations\WooCommerce\Invoices\PlanLimit\InvoiceUsage;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\PlanLimit\PlanLimitLabels;

defined( 'ABSPATH' ) || exit;

/**
 * Invoice of an order as the admin screens and the REST API show it: the record, its texts and what can be done.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 */
class InvoicePresenter {

	/**
	 * @var InvoiceRepository
	 */
	protected $repository;

	/**
	 * @var SefazRejectionAdvice
	 */
	protected $advice;

	/**
	 * @var InvoiceUsage
	 */
	protected $usage;

	/**
	 * @var InvoiceSettings
	 */
	protected $settings;

	/**
	 * @var NfseFixAdvice
	 */
	protected $nfseFix;

	/**
	 * @param InvoiceUsage    $usage    The use of the month: an order the plan limit refused is told to try again once
	 *                                  the plan has invoices for it.
	 * @param InvoiceSettings $settings The document the store issues, for an order without invoice in SquidCore.
	 * @param NfseFixAdvice   $nfseFix  Where the NFS-e is fixed: the advice of its rejection and the link of each
	 *                                  pending item.
	 */
	public function __construct( InvoiceRepository $repository, SefazRejectionAdvice $advice, InvoiceUsage $usage, InvoiceSettings $settings, NfseFixAdvice $nfseFix ) {
		$this->repository = $repository;
		$this->advice = $advice;
		$this->usage = $usage;
		$this->settings = $settings;
		$this->nfseFix = $nfseFix;
	}

	/**
	 * `orderCreatedAt` and `stateChangedAt` (when the invoice moved to its state) tell how old an invoice waiting for
	 * the store owner is. `planLimit` is set only for an emission the plan limit refused: `hasRoom` once the plan has
	 * invoices for it, when the message kept ("Upgrade your plan...") gives way to one that tells to try again.
	 * `documentType` (nfe or nfse) is the document the record tells about (InvoiceRecord::shownDocumentType()): an NF-e
	 * rejected before the store moved to the NFS-e is shown as the NF-e it was, with its pending items, and only an
	 * NF-e has the AI of the NCM (`aiNcmAvailable`). `advice` tells how to fix a rejection only while the next emission
	 * is of the same document; `warnings` are what SquidCore told about the last emission.
	 *
	 * @return array
	 */
	public function present( \WC_Order $order, ?InvoiceRecord $record ): array {
		$record = $record ?? new InvoiceRecord();
		$configured = $this->settings->documentType();
		$document = $record->shownDocumentType( $configured );
		$next = $record->documentTypeFor( $configured );
		$now = time();
		$deadline = $record->cancelDeadline();
		$has_files = $record->is( InvoiceRecord::AUTHORIZED, InvoiceRecord::CANCELLED ) && $record->key() !== '';
		$created = $order->get_date_created();
		$state_changed = $record->stateChangedAt();
		$plan_room = $this->hasPlanRoom( $record );
		// The AI fills the NCM and issues the invoice again: only an NF-e whose next emission is an NF-e too, the same
		// rule as the order box, so filling never issues an NFS-e unconfirmed.
		$ncm_ai = $document->isNfe() && $next->isNfe();

		return [
			'orderId' => $order->get_id(),
			'orderNumber' => (string) $order->get_order_number(),
			'orderEditUrl' => $order->get_edit_order_url(),
			'customerName' => trim( $order->get_formatted_billing_full_name() ),
			'orderCreatedAt' => $created ? gmdate( 'c', $created->getTimestamp() ) : null,
			'documentType' => $document->value(),
			'state' => $record->state() !== '' ? $record->state() : 'none',
			'stateLabel' => InvoiceLabels::state( $record->state() ),
			'stateChangedAt' => $state_changed > 0 ? gmdate( 'c', $state_changed ) : null,
			'message' => $this->message( $record ),
			'planLimit' => $record->isPlanLimitFailure() ? [ 'hasRoom' => $plan_room ] : null,
			// The rejection of an NF-e says nothing about the NFS-e the store issues now, and the other way round.
			'advice' => $next->value() === $record->documentType()->value() ? ( $this->advice->forRecord( $record ) ?? $this->nfseFix->forRecord( $record ) ) : null,
			'reasons' => array_map( function ( $reason ) use ( $document, $ncm_ai ) {
				return $this->presentReason( $reason, $document, $ncm_ai );
			}, $record->reasons() ),
			'warnings' => $record->warnings(),
			'aiNcmAvailable' => $ncm_ai && $record->aiNcmAvailable(),
			'stalled' => $record->isStalled(),
			'attention' => $record->attention(),
			'attentionMessage' => InvoiceLabels::attentionOf( $record ),
			'scheduledAt' => $record->is( InvoiceRecord::SCHEDULED ) && $record->scheduledAt() ? gmdate( 'c', $record->scheduledAt() ) : null,
			'invoice' => $record->id() !== '' ? [
				'id' => $record->id(),
				'number' => $record->number(),
				'series' => $record->series(),
				'key' => $record->key(),
				'verificationCode' => $record->verificationCode(),
				'competenceDate' => $record->competenceDate() !== '' ? $record->competenceDate() : null,
				'environment' => $record->environment(),
				'authorizedAt' => $record->authorizedAt() !== '' ? $record->authorizedAt() : null,
			] : null,
			'cancelDeadline' => $deadline ? gmdate( 'c', $deadline ) : null,
			'canEmit' => $record->canEmit( $now ),
			'canRefresh' => $record->canRefresh(),
			'canCancel' => $record->canCancel( $now ),
			'canIgnore' => $record->canIgnore(),
			'downloads' => $has_files
				? $this->downloads( $order->get_id(), '', $record->is( InvoiceRecord::CANCELLED ) )
				: null,
		];
	}

	/**
	 * The message of the invoice on every screen (the order box, the pending list, the Invoice column, Correios
	 * Automático): the one kept on the record, but for an order the plan limit refused once the plan has invoices for
	 * it, which is told to try again instead of to change the plan.
	 */
	public function message( InvoiceRecord $record ): string {
		return $this->hasPlanRoom( $record ) ? PlanLimitLabels::refusedWithRoom() : $record->message();
	}

	/**
	 * An order the plan limit refused, and the plan has invoices for it now. The use is read only for those orders:
	 * reading it may queue a read of SquidCore.
	 */
	private function hasPlanRoom( InvoiceRecord $record ): bool {
		return $record->isPlanLimitFailure() && $this->usage->hasRoom();
	}

	/**
	 * Blocking reason with the name and edit link of its WooCommerce product, when it is about one (a variation
	 * links to its parent), and, for the NFS-e, where it is fixed (NfseFixAdvice::link()). The AI fills the NCM of an
	 * NF-e only.
	 *
	 * @param array $reason
	 *
	 * @return array The reason plus `productName` and `productEditUrl`, blank when not about a product, and `fixUrl`
	 *               and `fixLabel`, blank when the reason names no screen of SquidCore that fixes it.
	 */
	private function presentReason( array $reason, DocumentType $document, bool $ncm_ai ): array {
		$product = ! empty( $reason['wcProductId'] ) ? wc_get_product( (int) $reason['wcProductId'] ) : null;
		$fix = $document->isNfse() ? $this->nfseFix->link( (string) ( $reason['target'] ?? '' ) ) : [ 'url' => '', 'label' => '' ];

		$reason['aiFillable'] = $ncm_ai && ! empty( $reason['aiFillable'] );

		$reason['productName'] = $product ? $product->get_name() : '';
		$reason['productEditUrl'] = $product
			? (string) get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id(), 'raw' )
			: '';
		$reason['fixUrl'] = $fix['url'];
		$reason['fixLabel'] = $fix['label'];

		return $reason;
	}

	/**
	 * Invoice of the SquidCore list (InvoiceView of the NF-e or WooServiceInvoiceView of the NFS-e, with wcOrderId,
	 * orderNumber and recipientName), with the links of the store. The list keeps every invoice of an order; only the
	 * one the order holds now can be refreshed or issued again, since those actions act on the order, and only that
	 * one gets the advice on its rejection (NF-e only). `sefazMessage` is the message of the authority either way.
	 *
	 * An NFS-e authorized late (attention LATE_AUTHORIZATION, not cancelled) is valid at the authority: it is listed as
	 * authorized, with its files, the warning of the two valid NFS-e and, for an order whose invoice is an NFS-e, the
	 * cancellation by its own id (`canCancel`); any other row is cancelled only when it is the invoice of the order.
	 *
	 * @param array $row
	 *
	 * @return array
	 */
	public function presentRemote( array $row ): array {
		$order_id = (int) ( $row['wcOrderId'] ?? 0 );
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		$status = strtoupper( (string) ( $row['status'] ?? '' ) );
		$late = $status !== 'CANCELLED' && ( $row['attention'] ?? '' ) === InvoiceRecord::REMOTE_LATE_AUTHORIZATION;
		$status = $late ? 'AUTHORIZED' : $status;
		$invoice_id = (string) ( $row['id'] ?? '' );
		$has_files = $order_id > 0 && in_array( $status, [ 'AUTHORIZED', 'CANCELLED' ], true );
		$until = strtotime( (string) ( $row['cancellableUntil'] ?? '' ) );
		$record = $order instanceof \WC_Order ? $this->repository->find( $order ) : null;
		$current = $record !== null && $invoice_id !== '' && $record->id() === $invoice_id;
		$document = DocumentType::from( $row['documentType'] ?? null );
		$key = $document->accessKey( $row['accessKey'] ?? ( $row['chaveNfe'] ?? '' ) );
		// SquidCore takes the id of another NFS-e of the order only: that row is cancelled by it, not by the order.
		$by_id = $document->isNfse() && $record !== null && $record->documentType()->isNfse();

		return [
			'id' => $invoice_id,
			'documentType' => $document->value(),
			'status' => $status,
			'attention' => $late ? InvoiceRecord::ATTENTION_LATE_AUTHORIZATION : '',
			'attentionMessage' => $late ? InvoiceLabels::attention( InvoiceRecord::ATTENTION_LATE_AUTHORIZATION, $document ) : '',
			'number' => (string) ( $row['numero'] ?? '' ),
			'series' => (string) ( $row['serie'] ?? '' ),
			'key' => $key,
			'verificationCode' => $document->verificationCode( $row['verificationCode'] ?? '', $key ),
			'total' => (int) ( $row['valorTotal'] ?? 0 ),
			'issuedAt' => $row['dataEmissao'] ?? null,
			// When the authority authorized it: null before, and from a SquidCore that does not tell it.
			'authorizedAt' => $row['authorizedAt'] ?? null,
			'cancelledAt' => $row['cancelledAt'] ?? null,
			'cancellableUntil' => $row['cancellableUntil'] ?? null,
			'sefazMessage' => (string) ( $row['authorityMessage'] ?? ( $row['mensagemSefaz'] ?? '' ) ),
			// An older invoice of the order was already replaced: nothing left to fix there, only its SEFAZ message.
			'advice' => $current && $document->isNfe() ? $this->advice->forRemote( $row ) : null,
			'environment' => (string) ( $row['environment'] ?? '' ),
			'wcOrderId' => $order_id,
			'orderNumber' => (string) ( $row['orderNumber'] ?? $order_id ),
			'recipientName' => (string) ( $row['recipientName'] ?? '' ),
			'orderEditUrl' => $order instanceof \WC_Order ? $order->get_edit_order_url() : null,
			'canCancel' => $status === 'AUTHORIZED' && ( $current || $by_id ) && empty( $row['cancelWindowExpired'] ) && ( ! $until || time() < $until ),
			'canRefresh' => $current && in_array( $status, [ 'DRAFT', 'PROCESSING' ], true ),
			'canRetry' => $current && in_array( $status, [ 'ERROR', 'DENIED' ], true ) && $record->canEmit( time() ),
			'downloads' => $has_files ? $this->downloads( $order_id, $invoice_id, $status === 'CANCELLED', $document ) : null,
		];
	}

	/**
	 * Admin links of the invoice files; a cancelled invoice also has the XML of its cancellation event.
	 *
	 * @param string            $invoiceId SquidCore id of the invoice; blank for the current one of the order.
	 * @param DocumentType|null $document  Document of the invoice of a list row, which may not be the one of the order
	 *                                     record; null for the invoice of the order.
	 *
	 * @return array{danfe: string, xml: string, cancellationXml?: string}
	 */
	private function downloads( int $orderId, string $invoiceId, bool $cancelled, ?DocumentType $document = null ): array {
		$links = [
			'danfe' => InvoiceUrls::adminDownload( $orderId, InvoiceApi::FILE_DANFE, $invoiceId, $document ),
			'xml' => InvoiceUrls::adminDownload( $orderId, InvoiceApi::FILE_XML, $invoiceId, $document ),
		];

		if ( $cancelled ) {
			$links['cancellationXml'] = InvoiceUrls::adminDownload( $orderId, InvoiceApi::FILE_CANCELLATION_XML, $invoiceId, $document );
		}

		return $links;
	}
}
