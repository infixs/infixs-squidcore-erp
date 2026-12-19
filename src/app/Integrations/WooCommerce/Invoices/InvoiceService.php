<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

use Infixs\SquidCore\Integrations\WooCommerce\ActivityRepository;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\PlanLimit\PlanLimitLabels;
use Infixs\SquidCore\Integrations\WooCommerce\Products\NcmAi\ProductNcmWriter;
use Infixs\SquidCore\Integrations\WooCommerce\SyncDispatcher;
use Infixs\SquidCore\Services\ConnectionService;
use Infixs\SquidCore\Support\ApiErrorMessage;
use Infixs\SquidCore\Support\BackgroundQueue;
use Infixs\SquidCore\Support\OptionLock;
use Infixs\SquidCore\Support\SquidCoreUrls;

defined( 'ABSPATH' ) || exit;

/**
 * Issues, follows and cancels the invoice of an order through SquidCore: the NF-e, or the NFS-e when the store issues
 * service invoices (DocumentType). One invoice per order, under the same lock, whatever its document.
 *
 * Every change of the invoice record goes through here: it writes the order note and fires the public actions (the
 * NFS-e has actions of its own, so the listeners of the NF-e never see a service invoice).
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 */
class InvoiceService {

	public const TRIGGER_AUTOMATIC = 'automatic';

	public const TRIGGER_MANUAL = 'manual';

	/**
	 * Waits before each new automatic attempt after a temporary failure, in seconds.
	 */
	public const RETRY_DELAYS = [ 60, 300, 900, 3600 ];

	/**
	 * Waits between the status checks of an invoice the authority is still processing, in seconds (about two days in
	 * all).
	 */
	public const POLL_DELAYS = [ 30, 60, 120, 300, 600, 1800, 3600, 7200, 21600, 43200, 86400 ];

	/**
	 * States that wait for the store owner: pending items, rejected, denied or failed.
	 */
	public const STATES_NEEDING_ACTION = [ InvoiceRecord::BLOCKED, InvoiceRecord::ERROR, InvoiceRecord::DENIED, InvoiceRecord::FAILED ];

	/**
	 * States of an emission on its way.
	 */
	public const STATES_IN_PROGRESS = [ InvoiceRecord::SCHEDULED, InvoiceRecord::EMITTING, InvoiceRecord::PROCESSING ];

	public const JUSTIFICATION_MIN_LENGTH = 15;

	public const JUSTIFICATION_MAX_LENGTH = 255;

	/**
	 * A lock older than this (seconds) belongs to a request that died.
	 */
	private const LOCK_TTL = 120;

	/**
	 * @var InvoiceApi
	 */
	protected $api;

	/**
	 * @var InvoiceRepository
	 */
	protected $repository;

	/**
	 * @var InvoiceSettings
	 */
	protected $settings;

	/**
	 * @var InvoiceEligibility
	 */
	protected $eligibility;

	/**
	 * @var SyncDispatcher
	 */
	protected $dispatcher;

	/**
	 * @var ConnectionService
	 */
	protected $connection;

	/**
	 * @var BackgroundQueue
	 */
	protected $queue;

	/**
	 * @var InvoiceProductSync
	 */
	protected $productSync;

	/**
	 * @var ActivityRepository
	 */
	protected $activity;

	/**
	 * @var OptionLock
	 */
	protected $lock;

	/**
	 * @var SquidCoreUrls
	 */
	protected $urls;

	/**
	 * @var ProductNcmWriter
	 */
	protected $ncmWriter;

	/**
	 * @param ActivityRepository $activity Counters of the activity chart: the emissions that stop waiting on anyone
	 *                                     but the store owner, and the order pushes the emission gave up on.
	 * @param OptionLock         $lock     Per-order lock shared by every request that changes the invoice.
	 * @param SquidCoreUrls      $urls     The plans of the panel, linked from the note of an emission the plan limit
	 *                                     refused.
	 * @param ProductNcmWriter   $ncmWriter Brings the NCM the AI of SquidCore filled to the products of the store.
	 */
	public function __construct(
		InvoiceApi $api,
		InvoiceRepository $repository,
		InvoiceSettings $settings,
		InvoiceEligibility $eligibility,
		SyncDispatcher $dispatcher,
		ConnectionService $connection,
		BackgroundQueue $queue,
		InvoiceProductSync $productSync,
		ActivityRepository $activity,
		OptionLock $lock,
		SquidCoreUrls $urls,
		ProductNcmWriter $ncmWriter
	) {
		$this->api = $api;
		$this->repository = $repository;
		$this->settings = $settings;
		$this->eligibility = $eligibility;
		$this->dispatcher = $dispatcher;
		$this->connection = $connection;
		$this->queue = $queue;
		$this->productSync = $productSync;
		$this->activity = $activity;
		$this->lock = $lock;
		$this->urls = $urls;
		$this->ncmWriter = $ncmWriter;
	}

	public function find( \WC_Order $order ): ?InvoiceRecord {
		return $this->repository->find( $order );
	}

	/**
	 * Document of the invoice of the order: the one of the invoice SquidCore already has, otherwise the one the store
	 * issues now.
	 */
	public function documentTypeOf( ?InvoiceRecord $record ): DocumentType {
		$configured = $this->settings->documentType();

		return $record ? $record->documentTypeFor( $configured ) : $configured;
	}

	/**
	 * Local summary for the dashboard, with the document the store issues; never calls the API.
	 *
	 * @return array{documentType: string, enabled: bool, delayHours: int, waiting: int, inProgress: int}
	 */
	public function overview(): array {
		return [
			'documentType' => $this->settings->documentType()->value(),
			'enabled' => $this->settings->isEnabled(),
			'delayHours' => $this->settings->delayHours(),
			'waiting' => $this->repository->countPending( self::STATES_NEEDING_ACTION ),
			'inProgress' => $this->repository->countByStates( self::STATES_IN_PROGRESS ),
		];
	}

	/**
	 * Page of the invoices list of SquidCore.
	 *
	 * @param array             $params   page, perPage, status, search.
	 * @param DocumentType|null $document Document of the list; null is the one the store issues.
	 *
	 * @return array|\WP_Error {data, currentPage, perPage, total, lastPage}
	 */
	public function listRemote( array $params, ?DocumentType $document = null ) {
		$document = $document ?? $this->settings->documentType();
		$response = $this->api->forDocument( $document )->interactive()->list( $params );

		return is_wp_error( $response ) ? ApiErrorMessage::invoiceError( $response, $this->connection->invoicePermission(), $document ) : $response;
	}

	/**
	 * Most recent orders whose invoice waits for the store owner.
	 *
	 * @return \WC_Order[]
	 */
	public function ordersNeedingAction( int $limit ): array {
		return $this->repository->findPending( self::STATES_NEEDING_ACTION, $limit );
	}

	/**
	 * Queues the automatic emission.
	 *
	 * @param int $timestamp Unix time of the emission.
	 */
	public function schedule( \WC_Order $order, int $timestamp ): InvoiceRecord {
		$record = ( $this->repository->find( $order ) ?? new InvoiceRecord() )->setScheduled( $timestamp );
		$record->adoptDocumentType( $this->settings->documentType() );
		$this->repository->save( $order, $record );

		$this->queue->schedule( InvoiceJobs::EMIT_HOOK, [ $order->get_id() ], $timestamp, true );

		$order->add_order_note( InvoiceNotes::scheduled( $record->documentType(), $timestamp ) );

		/**
		 * Fires when the automatic emission of an order invoice is queued.
		 *
		 * @since 1.0.0
		 *
		 * @param int $order_id  Order id.
		 * @param int $timestamp Unix time of the emission.
		 */
		do_action( 'infixs_squidcore_invoice_scheduled', $order->get_id(), $timestamp );

		return $record;
	}

	/**
	 * Records that the order does not get an invoice automatically.
	 */
	public function skip( \WC_Order $order, string $reason ): InvoiceRecord {
		$this->queue->unschedule( InvoiceJobs::EMIT_HOOK, [ $order->get_id() ] );

		$record = ( $this->repository->find( $order ) ?? new InvoiceRecord() )->setState( InvoiceRecord::SKIPPED, $reason );
		$record->adoptDocumentType( $this->settings->documentType() );
		$this->repository->save( $order, $record );

		$order->add_order_note( 'SquidCore: ' . $reason );

		return $record;
	}

	/**
	 * "Ignore" of the invoices waiting for the store owner: the order goes without an invoice of SquidCore. The invoice
	 * leaves the pending ones (the ones the plan limit refused included) and nothing issues it on its own again;
	 * "Issue now" on the order still does. Only an invoice waiting for the store owner without an attention can be
	 * ignored (InvoiceRecord::canIgnore()): an attention tells of an authorized invoice still to cancel or return.
	 *
	 * @param string $by Name of who ignored it, for the order note.
	 *
	 * @return InvoiceRecord|\WP_Error
	 */
	public function ignore( \WC_Order $order, string $by ) {
		if ( ! $this->acquireLock( $order->get_id() ) ) {
			return new \WP_Error( 'invoice_locked', __( 'The invoice of this order is being updated. Wait a moment and refresh.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
		}

		try {
			$record = $this->repository->findFresh( $order );

			if ( ! $record || ! $record->canIgnore() ) {
				return new \WP_Error( 'invoice_not_ignorable', __( 'Only an invoice waiting for you can be ignored. Refresh to see it as it is now.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
			}

			return $this->skip( $order, InvoiceLabels::ignored( $by, time() ) );
		} finally {
			$this->releaseLock( $order->get_id() );
		}
	}

	/**
	 * Sends the order to SquidCore and asks for its invoice, of the document the store issues (the one of the invoice
	 * holding the order, when SquidCore has one). An emission blocked by an invoice of the other document holding the
	 * order (the store changed the document after an emission whose answer was lost) takes that invoice.
	 *
	 * An NF-e blocked by products SquidCore does not know yet (or sees without the NCM WooCommerce has) is tried once
	 * more right after sending those products. An NF-e blocked by missing NCM is tried once more letting the AI of
	 * SquidCore fill them, when the store allows it. The NFS-e has no NCM: neither applies.
	 *
	 * @param string        $trigger  TRIGGER_AUTOMATIC (background job, retried on temporary failures) or
	 *                                TRIGGER_MANUAL.
	 * @param callable|null $stillDue For a caller that chose the order from a record read earlier: asked with the
	 *                                record read under the lock, false leaves the invoice as it is now (error
	 *                                `invoice_moved_on`).
	 *
	 * @return InvoiceRecord|\WP_Error The record after the attempt (failures included), or an error when the
	 *                                 emission could not start.
	 */
	public function emit( \WC_Order $order, string $trigger, ?callable $stillDue = null ) {
		if ( ! $this->acquireLock( $order->get_id() ) ) {
			return new \WP_Error( 'invoice_locked', __( 'The invoice of this order is already being issued. Wait a moment and refresh.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
		}

		try {
			$record = $this->repository->findFresh( $order ) ?? new InvoiceRecord();

			if ( ! $record->canEmit( time() ) ) {
				return new \WP_Error( 'invoice_in_progress', __( 'This order already has an invoice being issued or authorized.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
			}

			if ( $stillDue !== null && ! $stillDue( $record ) ) {
				return new \WP_Error( 'invoice_moved_on', __( 'The invoice of this order changed meanwhile. Refresh to see it as it is now.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
			}

			$record->adoptDocumentType( $this->settings->documentType() );

			$manual = $trigger === self::TRIGGER_MANUAL;
			$api = $this->api->forDocument( $record->documentType() );
			$api = $manual ? $api->interactive() : $api;

			if ( $manual ) {
				$this->queue->unschedule( InvoiceJobs::EMIT_HOOK, [ $order->get_id() ] );
				$record->resetEmitAttempts();
			}

			$this->attempt( $order, $record, $trigger, $api );

			$stale_products = $this->productsToPushBeforeRetry( $record );

			if ( $stale_products ) {
				$this->productSync->push( $stale_products );
				$this->attempt( $order, $record, $trigger, $api, false, true );
			}

			if ( $this->willRetryWithAi( $record, $trigger ) ) {
				$this->attempt( $order, $record, $trigger, $api, true );
			}

			return $record;
		} finally {
			$this->releaseLock( $order->get_id() );
		}
	}

	/**
	 * Puts an order back among the ones the plan limit refused after a new attempt SquidCore did not answer about
	 * the order (it was unavailable, or refused the whole account), so the next "Issue the pending invoices" takes it
	 * again. The record gets back the reason and the message of the plan limit; the order note of the attempt stays.
	 * Nothing changes when the invoice moved on meanwhile.
	 *
	 * @param InvoiceRecord $refused The record as the plan limit left it, before the attempt.
	 */
	public function restorePlanLimitFailure( \WC_Order $order, InvoiceRecord $refused ): void {
		if ( ! $refused->isPlanLimitFailure() || ! $this->acquireLock( $order->get_id() ) ) {
			return;
		}

		try {
			$record = $this->repository->findFresh( $order );

			if ( ! $record || ! $record->is( InvoiceRecord::FAILED ) || $record->isPlanLimitFailure() ) {
				return;
			}

			$record->setPlanLimitFailure( $refused->message(), $refused->planLimit() );
			$this->repository->save( $order, $record );
		} finally {
			$this->releaseLock( $order->get_id() );
		}
	}

	/**
	 * Reads the invoice from SquidCore again, restarting the status checks when it is still processing.
	 *
	 * @return InvoiceRecord|\WP_Error
	 */
	public function refresh( \WC_Order $order ) {
		if ( ! $this->acquireLock( $order->get_id() ) ) {
			return new \WP_Error( 'invoice_locked', __( 'The invoice of this order is being updated. Wait a moment and refresh.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
		}

		try {
			$record = $this->repository->findFresh( $order );

			if ( ! $record ) {
				return new \WP_Error( 'invoice_not_found', __( 'This order has no invoice yet.', 'infixs-squidcore-erp' ), [ 'status' => 404 ] );
			}

			$response = $this->api->forDocument( $record->documentType() )->interactive()->show( $order->get_id() );

			if ( is_wp_error( $response ) ) {
				return ApiErrorMessage::invoiceError( $response, $this->connection->invoicePermission(), $record->documentType() );
			}

			if ( ! isset( $response['invoice'] ) || ! is_array( $response['invoice'] ) ) {
				return $record;
			}

			$was_processing = $record->is( InvoiceRecord::PROCESSING );

			$record->setPollAttempt( 0 )->setStalled( false );
			$this->applyRemoteWarnings( $record, $response );
			$this->applyInvoice( $order, $record, $response['invoice'], '', $this->history( $response ) );

			if ( $was_processing && $record->is( InvoiceRecord::PROCESSING ) ) {
				$this->schedulePoll( $order, 0 );
			}

			return $record;
		} finally {
			$this->releaseLock( $order->get_id() );
		}
	}

	/**
	 * Background status check of an invoice the authority is processing; queues the next check with a growing wait.
	 * Checks again later when another request is updating the invoice.
	 */
	public function poll( \WC_Order $order ): void {
		if ( ! $this->acquireLock( $order->get_id() ) ) {
			$record = $this->repository->find( $order );

			if ( $record && $record->is( InvoiceRecord::PROCESSING ) ) {
				$this->schedulePoll( $order, $record->pollAttempt() );
			}

			return;
		}

		try {
			$this->pollLocked( $order );
		} finally {
			$this->releaseLock( $order->get_id() );
		}
	}

	private function pollLocked( \WC_Order $order ): void {
		$record = $this->repository->findFresh( $order );

		if ( ! $record || ! $record->is( InvoiceRecord::PROCESSING ) ) {
			return;
		}

		$response = $this->api->forDocument( $record->documentType() )->show( $order->get_id() );

		if ( ! is_wp_error( $response ) && isset( $response['invoice'] ) && is_array( $response['invoice'] ) ) {
			$this->applyRemoteWarnings( $record, $response );
			$this->applyInvoice( $order, $record, $response['invoice'], '', $this->history( $response ) );
		}

		if ( ! $record->is( InvoiceRecord::PROCESSING ) ) {
			return;
		}

		$attempt = $record->pollAttempt() + 1;

		if ( $attempt >= count( $this->pollDelays() ) ) {
			$this->queue->unschedule( InvoiceJobs::POLL_HOOK, [ $order->get_id() ] );
			$record->setStalled( true );
			$this->repository->save( $order, $record );
			$order->add_order_note( InvoiceNotes::stalled( $record->documentType() ) );
			return;
		}

		$record->setPollAttempt( $attempt );
		$this->repository->save( $order, $record );
		$this->schedulePoll( $order, $attempt );
	}

	/**
	 * Cancels the authorized invoice: SEFAZ accepts the NF-e up to 24 hours after the authorization; the window of
	 * the NFS-e is the one of the municipality.
	 *
	 * Another NFS-e of the order valid at the authority (the one authorized late, listed beside the one of the record)
	 * is cancelled by its id; SquidCore takes only an id of the order and decides on its window.
	 *
	 * @param string $justification Reason sent to the authority, 15 to 255 characters.
	 * @param string $invoiceId     SquidCore id of the invoice to cancel; blank for the one of the record.
	 *
	 * @return InvoiceRecord|\WP_Error
	 */
	public function cancel( \WC_Order $order, string $justification, string $invoiceId = '' ) {
		$justification = trim( $justification );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $justification ) : strlen( $justification );

		if ( $length < self::JUSTIFICATION_MIN_LENGTH || $length > self::JUSTIFICATION_MAX_LENGTH ) {
			return new \WP_Error(
				'invalid_justification',
				/* translators: 1: minimum length, 2: maximum length. */
				sprintf( __( 'The cancellation reason must have between %1$d and %2$d characters.', 'infixs-squidcore-erp' ), self::JUSTIFICATION_MIN_LENGTH, self::JUSTIFICATION_MAX_LENGTH ),
				[ 'status' => 400 ]
			);
		}

		if ( ! $this->acquireLock( $order->get_id() ) ) {
			return new \WP_Error( 'invoice_locked', __( 'The invoice of this order is being updated. Wait a moment and refresh.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
		}

		try {
			$record = $this->repository->findFresh( $order );

			if ( $invoiceId !== '' && ( ! $record || $invoiceId !== $record->id() ) ) {
				return $this->cancelAnother( $order, $record, $justification, $invoiceId );
			}

			if ( ! $record || ! $record->is( InvoiceRecord::AUTHORIZED ) ) {
				return new \WP_Error( 'invoice_not_authorized', __( 'Only an authorized invoice can be cancelled.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
			}

			if ( ! $record->canCancel( time() ) ) {
				return new \WP_Error(
					'cancel_window_expired',
					$record->documentType()->isNfse()
						? __( 'The cancellation window of the municipality for this NFS-e has ended. Outside it, the correction is made with the city hall.', 'infixs-squidcore-erp' )
						: __( 'The 24-hour cancellation window has ended. Issue a return invoice (NF-e de devolução) in SquidCore.', 'infixs-squidcore-erp' ),
					[ 'status' => 422 ]
				);
			}

			$response = $this->api->forDocument( $record->documentType() )->interactive()->cancel( $order->get_id(), $justification, $record->id() );

			if ( is_wp_error( $response ) ) {
				return ApiErrorMessage::invoiceError( $response, $this->connection->invoicePermission(), $record->documentType() );
			}

			if ( isset( $response['invoice'] ) && is_array( $response['invoice'] ) ) {
				/* translators: %s: cancellation reason. */
				$this->applyInvoice( $order, $record, $response['invoice'], sprintf( __( 'Reason: %s', 'infixs-squidcore-erp' ), $justification ), $this->history( $response ) );
				$this->followCurrentInvoice( $order, $record, $response );
			}

			// Listeners of the cancellation may flag the record (a Correios pre-posting made with this invoice).
			return $this->repository->find( $order ) ?? $record;
		} finally {
			$this->releaseLock( $order->get_id() );
		}
	}

	/**
	 * Cancels another NFS-e of the order than the one of the record, by its id: the one authorized late, valid at the
	 * authority beside it. The record stays on its NFS-e, read again from the answer, and loses the flag of the two
	 * valid NFS-e.
	 *
	 * @return InvoiceRecord|\WP_Error
	 */
	private function cancelAnother( \WC_Order $order, ?InvoiceRecord $record, string $justification, string $invoiceId ) {
		if ( ! $record || ! $record->documentType()->isNfse() ) {
			return new \WP_Error( 'invoice_not_current', __( 'Only the invoice of the order can be cancelled. Refresh to see it as it is now.', 'infixs-squidcore-erp' ), [ 'status' => 409 ] );
		}

		$document = $record->documentType();
		$response = $this->api->forDocument( $document )->interactive()->cancel( $order->get_id(), $justification, $invoiceId );

		if ( is_wp_error( $response ) ) {
			return ApiErrorMessage::invoiceError( $response, $this->connection->invoicePermission(), $document );
		}

		if ( isset( $response['invoice'] ) && is_array( $response['invoice'] ) ) {
			$cancelled = ( new InvoiceRecord( [ 'documentType' => $document->value() ] ) )->applyRemote( $response['invoice'] );
			/* translators: %s: cancellation reason. */
			$order->add_order_note( 'SquidCore: ' . InvoiceNotes::state( $cancelled ) . ' ' . sprintf( __( 'Reason: %s', 'infixs-squidcore-erp' ), $justification ) );

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- infixs_squidcore_nfse_cancelled, from DocumentType.
			do_action( $document->cancelledAction(), $order->get_id(), $cancelled->toArray(), $order );
		}

		$current = $response['current'] ?? null;

		if ( is_array( $current ) && (string) ( $current['id'] ?? '' ) === $record->id() ) {
			$this->applyInvoice( $order, $record, $current, '', $this->history( $response ) );
		} else {
			$this->followLateAuthorization( $order, $record, $this->history( $response ) );
		}

		return $this->repository->find( $order ) ?? $record;
	}

	/**
	 * Asks the AI of SquidCore to fill the missing NCM of the order products, then goes on with the blocked invoice:
	 * when every product got its NCM the emission is tried again right away (as "Try again"); when only some did,
	 * the record keeps the pending items still open. The products of the store without NCM get the one filled.
	 *
	 * @param int[] $productIds WooCommerce product ids; empty means every line without NCM.
	 *
	 * @return array|\WP_Error {filled: array, failed: array, retried: bool}
	 */
	public function fillNcm( \WC_Order $order, array $productIds = [] ) {
		$response = $this->api->interactive()->fillNcm( $order->get_id(), $productIds );

		if ( is_wp_error( $response ) ) {
			return ApiErrorMessage::invoiceError( $response, $this->connection->invoicePermission() );
		}

		$filled = isset( $response['filled'] ) && is_array( $response['filled'] ) ? array_values( array_filter( $response['filled'], 'is_array' ) ) : [];
		$failed = isset( $response['failed'] ) && is_array( $response['failed'] ) ? array_values( $response['failed'] ) : [];

		$this->recordNcmFilled( $order, $filled );

		$retried = false;

		if ( $filled && ! $failed ) {
			$retried = $this->retryAfterNcmFill( $order, $filled );
		} elseif ( $filled ) {
			$this->dropFilledReasons( $order, $filled );
		}

		return [
			'filled' => $filled,
			'failed' => $failed,
			'retried' => $retried,
		];
	}

	/**
	 * Whether the order will get an NF-e automatically, issued or still to come. Answers for orders whose emission is
	 * not queued yet (other plugins may ask before the payment hooks run). Carriers wait only for an NF-e: a service
	 * invoice (NFS-e) never comes for them.
	 */
	public function expectsInvoice( \WC_Order $order ): bool {
		if ( ! $this->settings->isEnabled() ) {
			return false;
		}

		$record = $this->repository->find( $order );

		if ( ! $this->documentTypeOf( $record )->isNfe() ) {
			return false;
		}

		if ( $record && $record->is( InvoiceRecord::AUTHORIZED, InvoiceRecord::CANCELLED, InvoiceRecord::SKIPPED ) ) {
			return false;
		}

		return $this->eligibility->automaticSkipReason( $order, 'correios' ) === null;
	}

	/**
	 * Whether the customer may see and download the invoice of the order (My Account, emails). By default only
	 * authorized production invoices; homologation ones too on local and development sites.
	 */
	public function isVisibleToCustomer( \WC_Order $order ): bool {
		$record = $this->repository->find( $order );

		if ( ! $record || ! $record->is( InvoiceRecord::AUTHORIZED ) || $record->key() === '' ) {
			return false;
		}

		$visible = $this->isUsable( $record );

		/**
		 * Filters whether the customer may see and download the authorized invoice of an order.
		 *
		 * @since 1.0.0
		 *
		 * @param bool      $visible Whether the invoice is shown to the customer.
		 * @param \WC_Order $order   Order.
		 * @param array     $invoice Invoice record (number, series, key, environment...).
		 */
		return (bool) apply_filters( 'infixs_squidcore_invoice_visible_to_customer', $visible, $order, $record->toArray() );
	}

	/**
	 * Whether the invoice may stand for the order outside SquidCore (customer, carriers): production invoices, and
	 * test (homologation) ones only on local and development sites, since they have no fiscal value.
	 */
	public function isUsable( InvoiceRecord $record ): bool {
		return $record->environment() === 'production' || in_array( wp_get_environment_type(), [ 'local', 'development' ], true );
	}

	/**
	 * Flags an authorized invoice for the store owner (order cancelled or refunded, two valid NFS-e). The two valid
	 * NFS-e are kept apart from the attention of the order, so one never replaces the other.
	 */
	public function flagAttention( \WC_Order $order, InvoiceRecord $record, string $reason ): void {
		if ( $reason === InvoiceRecord::ATTENTION_LATE_AUTHORIZATION ) {
			$record->setTwoValidInvoices( true );
		} else {
			$record->setAttention( $reason )->setPendingAttention( '' );
		}

		$this->repository->save( $order, $record );

		$order->add_order_note( 'SquidCore: ' . InvoiceLabels::attention( $reason, $record->documentType() ) );

		/**
		 * Fires when an authorized invoice needs the store owner (e.g. the order was cancelled or refunded).
		 *
		 * @since 1.0.0
		 *
		 * @param int    $order_id Order id.
		 * @param string $reason   order_cancelled, order_refunded, partial_refund, prepost_uses_cancelled_invoice or
		 *                         late_authorization (two NFS-e of the order are valid).
		 */
		do_action( 'infixs_squidcore_invoice_attention', $order->get_id(), $reason );
	}

	/**
	 * The attention an authorized invoice gets from its order as it is now: cancelled, refunded, or partially refunded
	 * after the invoice took the amount (an NFS-e issued after the refund already has the amount left); blank when
	 * none. For an invoice the order gets without the order changing (the other NFS-e cancelled).
	 */
	public function attentionFromOrder( \WC_Order $order, InvoiceRecord $record ): string {
		if ( $order->has_status( 'cancelled' ) ) {
			return InvoiceRecord::ATTENTION_ORDER_CANCELLED;
		}

		if ( $order->has_status( 'refunded' ) ) {
			return InvoiceRecord::ATTENTION_ORDER_REFUNDED;
		}

		$refunded = (float) $order->get_total_refunded();
		$left = (int) round( ( (float) $order->get_total() - $refunded ) * 100 );

		return $refunded > 0 && $record->total() !== $left ? InvoiceRecord::ATTENTION_PARTIAL_REFUND : '';
	}

	/**
	 * Drops the attention of the order once the store owner took care of it.
	 */
	public function clearAttention( \WC_Order $order, InvoiceRecord $record ): void {
		$record->setAttention( '' );
		$this->repository->save( $order, $record );
	}

	/**
	 * Remembers an attention to raise once the invoice being issued is authorized.
	 */
	public function deferAttention( \WC_Order $order, InvoiceRecord $record, string $reason ): void {
		$record->setPendingAttention( $reason );
		$this->repository->save( $order, $record );
	}

	/**
	 * @return int[]
	 */
	public function pollDelays(): array {
		/**
		 * Filters the waits between the status checks of an invoice the authority is processing.
		 *
		 * @since 1.0.0
		 *
		 * @param int[] $delays Seconds before each check; after the last one the invoice is marked as stalled.
		 */
		$delays = array_values( array_filter( array_map( 'intval', (array) apply_filters( 'infixs_squidcore_invoice_poll_delays', self::POLL_DELAYS ) ), function ( $delay ) {
			return $delay > 0;
		} ) );

		return $delays ? $delays : self::POLL_DELAYS;
	}

	/**
	 * One emission request: counts the attempt, marks the record as being issued and sends it.
	 *
	 * @param InvoiceApi $api               Background or interactive API.
	 * @param bool       $autoFillNcmWithAi Lets the AI of SquidCore fill the missing NCM first.
	 * @param bool       $productsPushed    Comes right after sending again the products of the blocking reasons.
	 */
	private function attempt( \WC_Order $order, InvoiceRecord $record, string $trigger, InvoiceApi $api, bool $autoFillNcmWithAi = false, bool $productsPushed = false ): void {
		$record->countEmitAttempt()->setAiRetried( $autoFillNcmWithAi )->setProductsPushed( $productsPushed )->setWarnings( [] )->setState( InvoiceRecord::EMITTING );
		$this->repository->save( $order, $record );

		$this->send( $order, $record, $trigger, $autoFillNcmWithAi, $api );
	}

	/**
	 * Products to send again before one more attempt, when the block of an NF-e may come only from a product push
	 * that has not run yet. Empty once that attempt was made.
	 *
	 * @return int[] WooCommerce product ids.
	 */
	private function productsToPushBeforeRetry( InvoiceRecord $record ): array {
		if ( ! $record->documentType()->isNfe() || ! $record->is( InvoiceRecord::BLOCKED ) || $record->productsPushed() || $record->aiRetried() ) {
			return [];
		}

		return $this->productSync->staleProducts( $record->reasons() );
	}

	/**
	 * Tries the blocked emission again after the AI filled every missing NCM. When it cannot start (another request
	 * holds the invoice), the pending items of the filled products are dropped so the box does not offer them again.
	 *
	 * @param array[] $filled Products filled by the AI ({wcProductId, ncm...}).
	 *
	 * @return bool Whether the emission was tried again.
	 */
	private function retryAfterNcmFill( \WC_Order $order, array $filled ): bool {
		$record = $this->repository->findFresh( $order );

		if ( ! $record || ! $record->is( InvoiceRecord::BLOCKED ) ) {
			return false;
		}

		if ( ! is_wp_error( $this->emit( $order, self::TRIGGER_MANUAL ) ) ) {
			return true;
		}

		$this->dropFilledReasons( $order, $filled );

		return false;
	}

	/**
	 * Removes the missing-NCM items of the products the AI filled, keeping every other pending item.
	 *
	 * @param array[] $filled Products filled by the AI ({wcProductId, ncm...}).
	 */
	private function dropFilledReasons( \WC_Order $order, array $filled ): void {
		$record = $this->repository->findFresh( $order );

		if ( ! $record || ! $record->is( InvoiceRecord::BLOCKED ) ) {
			return;
		}

		$filled_ids = array_filter( array_map( function ( $item ) {
			return (int) ( $item['wcProductId'] ?? 0 );
		}, $filled ) );

		$remaining = array_values( array_filter( $record->reasons(), function ( $reason ) use ( $filled_ids ) {
			return ( $reason['code'] ?? '' ) !== InvoiceProductSync::MISSING_NCM
				|| ! in_array( (int) ( $reason['wcProductId'] ?? 0 ), $filled_ids, true );
		} ) );

		$record->setBlocked( $record->message(), $remaining, $record->aiNcmAvailable() );
		$this->repository->save( $order, $record );
	}

	/**
	 * The products that got an NCM from the AI of SquidCore: a private order note names them, and each one without a
	 * valid NCM in the store gets it too, so the store stops counting it as without NCM.
	 *
	 * @param mixed $filled Products filled by the AI ({wcProductId, ncm, descricao}).
	 */
	private function recordNcmFilled( \WC_Order $order, $filled ): void {
		$filled = is_array( $filled ) ? $filled : [];
		$note = InvoiceLabels::ncmFilledNote( $filled );

		if ( $note !== '' ) {
			$order->add_order_note( $note );
		}

		$this->ncmWriter->writeFilled( $filled );
	}

	/**
	 * One more attempt letting the AI of SquidCore fill the missing NCM, when the store allows it and SquidCore can:
	 * for the automatic emission and for "Issue now" / "Try again" alike, since the option reads as the way the store
	 * issues its invoices.
	 */
	private function willRetryWithAi( InvoiceRecord $record, string $trigger ): bool {
		return $record->documentType()->isNfe()
			&& in_array( $trigger, [ self::TRIGGER_AUTOMATIC, self::TRIGGER_MANUAL ], true )
			&& $record->is( InvoiceRecord::BLOCKED )
			&& ! $record->aiRetried()
			&& $record->hasAiFillableReasons()
			&& $this->settings->autoFillNcmWithAi();
	}

	/**
	 * @param InvoiceApi $api Background or interactive API.
	 *
	 * @return InvoiceRecord
	 */
	private function send( \WC_Order $order, InvoiceRecord $record, string $trigger, bool $autoFillNcmWithAi, InvoiceApi $api ): InvoiceRecord {
		if ( ! $this->connection->isConnected() ) {
			return $this->fail( $order, $record, __( 'SquidCore is not connected. Connect the store in the plugin settings and try again.', 'infixs-squidcore-erp' ), false );
		}

		$pushed = $this->dispatcher->pushNow( 'order.updated', $order->get_id() );

		if ( is_wp_error( $pushed ) && $pushed->get_error_code() === 'squidcore_sync_ignored' ) {
			$message = __( 'SquidCore is not accepting orders from this store. Enable receiving orders in the WooCommerce integration in SquidCore and try again.', 'infixs-squidcore-erp' );

			return $this->block( $order, $record, $message, [
				[
					'code' => 'ORDER_SYNC_IGNORED',
					'target' => 'company',
					'message' => $message,
				],
			], false, $trigger );
		}

		if ( is_wp_error( $pushed ) ) {
			$this->handleError( $order, $record, $pushed, $trigger );

			// The emission carries the order push: a new attempt pushes again, so the push is lost for good only when
			// no attempt follows. Counted here, not by pushNow(), which does not know the retry policy of its caller.
			if ( $record->is( InvoiceRecord::FAILED ) ) {
				$this->activity->increment( ActivityRepository::FAILED );
			}

			return $record;
		}

		$response = $api->emit( $order->get_id(), $autoFillNcmWithAi ? [ 'autoFillNcmWithAi' => true ] : [] );

		// The NCM the AI filled stays in SquidCore even when the emission does not go through.
		if ( $autoFillNcmWithAi ) {
			$this->recordNcmFilled( $order, is_wp_error( $response ) ? ( ApiErrorMessage::body( $response )['ncmFilled'] ?? [] ) : ( $response['ncmFilled'] ?? [] ) );
		}

		if ( is_wp_error( $response ) ) {
			return $this->handleError( $order, $record, $response, $trigger );
		}

		if ( ! isset( $response['invoice'] ) || ! is_array( $response['invoice'] ) ) {
			return $this->fail( $order, $record, __( 'SquidCore did not return the invoice. Refresh to check it.', 'infixs-squidcore-erp' ), false );
		}

		$record->setWarnings( isset( $response['warnings'] ) && is_array( $response['warnings'] ) ? $response['warnings'] : [] );
		$this->applyInvoice( $order, $record, $response['invoice'], '', null, $this->remoteOrderAttention( $response ) );

		$warnings = InvoiceNotes::warnings( $record );

		if ( $warnings !== '' ) {
			$order->add_order_note( $warnings );
		}

		return $record;
	}

	private function handleError( \WC_Order $order, InvoiceRecord $record, \WP_Error $error, string $trigger ): InvoiceRecord {
		$document = $record->documentType();
		$code = ApiErrorMessage::code( $error );
		$body = ApiErrorMessage::body( $error );
		$message = ApiErrorMessage::describeInvoice( $error, $this->connection->invoicePermission(), $document );

		if ( $code === $document->errorCode( 'BLOCKED' ) ) {
			$reasons = isset( $body['blockingReasons'] ) && is_array( $body['blockingReasons'] ) ? $body['blockingReasons'] : [];

			if ( $this->heldByOtherDocument( $document, $reasons ) && $this->adoptOtherDocument( $order, $record, $trigger ) ) {
				return $record;
			}

			return $this->block( $order, $record, $message, $reasons, ! empty( $body['aiNcmAvailable'] ), $trigger );
		}

		if ( $code === $document->errorCode( 'EMISSION_REJECTED' ) && isset( $body['invoice'] ) && is_array( $body['invoice'] ) ) {
			// The warnings stay on the record (order box, pending list); the order note of the warnings is only for
			// an invoice that went out.
			$this->applyRemoteWarnings( $record, $body );
			$this->applyInvoice( $order, $record, $document->isNfse() ? $this->rejectedServiceInvoice( $body ) : $body['invoice'] );

			return $record;
		}

		if ( $code === 'PLAN_LIMIT_REACHED' ) {
			return $this->failForPlanLimit( $order, $record, $message, $body );
		}

		// Any other 402 refuses every invoice of the account (subscription, plan without invoices), not this one.
		if ( ApiErrorMessage::status( $error ) === 402 ) {
			$record->setAccountFailure( $message );

			return $this->saveFailure( $order, $record, $this->failureNote( $message ) );
		}

		$transient = ApiErrorMessage::isTransient( $error );

		if ( $transient && $trigger === self::TRIGGER_AUTOMATIC && $record->emitAttempts() <= count( self::RETRY_DELAYS ) ) {
			$timestamp = time() + self::RETRY_DELAYS[ $record->emitAttempts() - 1 ];

			$record->setScheduled( $timestamp );
			$this->repository->save( $order, $record );

			// Queued from inside the running emission job, which still counts as a job with the same arguments.
			$this->queue->schedule( InvoiceJobs::EMIT_HOOK, [ $order->get_id() ], $timestamp );

			$order->add_order_note( sprintf(
				/* translators: 1: error message, 2: date and time of the next attempt. */
				__( 'SquidCore: the invoice could not be issued now (%1$s). New attempt on %2$s.', 'infixs-squidcore-erp' ),
				$message,
				InvoiceLabels::dateTime( $timestamp )
			) );

			return $record;
		}

		// The NFS-e not activated for the company is fixed in the NFS-e settings of SquidCore.
		return $this->fail( $order, $record, $message, $transient, $code === 'NFSE_NOT_ACTIVATED' ? NfseFixAdvice::TARGET_NFSE_SETTINGS : '' );
	}

	/**
	 * Whether the emission was blocked because an invoice of the other document holds the order (one invoice per
	 * order).
	 *
	 * @param array $reasons Blocking reasons of the emission.
	 */
	private function heldByOtherDocument( DocumentType $document, array $reasons ): bool {
		foreach ( $reasons as $reason ) {
			if ( is_array( $reason ) && ( $reason['code'] ?? '' ) === $document->heldByOtherReason() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Takes the invoice of the other document that holds the order (one the store issued before it changed the
	 * document, whose answer was lost, or one issued in SquidCore), so the order box, the customer and Correios get
	 * the invoice the order has instead of a block.
	 *
	 * @return bool Whether the record took it: false when SquidCore has none holding the order, or did not answer.
	 */
	private function adoptOtherDocument( \WC_Order $order, InvoiceRecord $record, string $trigger ): bool {
		$other = $record->documentType()->other();
		$api = $this->api->forDocument( $other );
		$response = ( $trigger === self::TRIGGER_MANUAL ? $api->interactive() : $api )->show( $order->get_id() );

		if ( is_wp_error( $response ) || ! isset( $response['invoice'] ) || ! is_array( $response['invoice'] ) ) {
			return false;
		}

		if ( ! ( new InvoiceRecord( [ 'documentType' => $other->value() ] ) )->applyRemote( $response['invoice'] )->holdsDocumentType() ) {
			return false;
		}

		$record->setDocumentType( $other );
		$this->applyRemoteWarnings( $record, $response );
		$this->applyInvoice( $order, $record, $response['invoice'], '', $this->history( $response ) );

		return true;
	}

	/**
	 * The NFS-e a rejected emission left, with the message and the official rule of the rejection (`message` and
	 * `officialCode` beside the invoice) when the invoice itself does not tell them, and how and where to fix it
	 * (`hint`, and `target`: woo-order for the data of the customer, the settings of SquidCore otherwise).
	 *
	 * @param array $body Body of the 422 NFSE_EMISSION_REJECTED, with the invoice.
	 */
	private function rejectedServiceInvoice( array $body ): array {
		$invoice = $body['invoice'];

		if ( empty( $invoice['authorityMessage'] ) && is_string( $body['message'] ?? null ) ) {
			$invoice['authorityMessage'] = $body['message'];
		}

		if ( empty( $invoice['authorityCode'] ) && is_string( $body['officialCode'] ?? null ) ) {
			$invoice['authorityCode'] = $body['officialCode'];
		}

		$invoice['hint'] = is_string( $body['hint'] ?? null ) ? $body['hint'] : '';
		$invoice['target'] = is_string( $body['target'] ?? null ) ? $body['target'] : '';

		return $invoice;
	}

	/**
	 * The failure action waits when the AI of SquidCore is about to try again, so listeners only hear of a block
	 * that stays.
	 *
	 * @param array[] $reasons Blocking reasons (NfeBlockingReason, or the pending items of the NFS-e).
	 */
	private function block( \WC_Order $order, InvoiceRecord $record, string $message, array $reasons, bool $aiNcmAvailable, string $trigger ): InvoiceRecord {
		$record->setBlocked( $message, $reasons, $aiNcmAvailable );
		$this->repository->save( $order, $record );

		// One more attempt follows right after sending the products: only its outcome is told.
		if ( $this->productsToPushBeforeRetry( $record ) ) {
			return $record;
		}

		$details = array_filter( array_map( function ( $reason ) {
			return $reason['message'];
		}, $record->reasons() ) );

		$order->add_order_note( 'SquidCore: ' . $message . ( $details ? "\n- " . implode( "\n- ", $details ) : '' ) );

		if ( ! $this->willRetryWithAi( $record, $trigger ) ) {
			$this->fireFailed( $order, $record );
		}

		return $record;
	}

	/**
	 * @param string $fixTarget Where the store owner fixes the failure (NfseFixAdvice::TARGET_*), blank when unknown.
	 */
	private function fail( \WC_Order $order, InvoiceRecord $record, string $message, bool $transient, string $fixTarget = '' ): InvoiceRecord {
		$record->setFailed( $message, $transient )->setFix( $fixTarget );

		return $this->saveFailure( $order, $record, $this->failureNote( $message ) );
	}

	/**
	 * The invoice limit of the plan was reached: the record keeps the reason, so the store sees every order it left
	 * without an invoice at once, and the note links to the plans.
	 *
	 * @param array $denial Body of the 402: metric, limit, used.
	 */
	private function failForPlanLimit( \WC_Order $order, InvoiceRecord $record, string $message, array $denial ): InvoiceRecord {
		$record->setPlanLimitFailure( $message, $denial );
		$this->saveFailure( $order, $record, $this->failureNote( $message ) . ' ' . PlanLimitLabels::plansLink( $this->urls->plansUrl() ) );

		/**
		 * Fires when SquidCore refuses the invoice of an order because the invoice limit of the plan was reached.
		 *
		 * @since 1.5.0
		 *
		 * @param int   $order_id Order id.
		 * @param array $limit    What SquidCore told: metric, limit (null: no limit) and used.
		 */
		do_action( 'infixs_squidcore_invoice_plan_limit_reached', $order->get_id(), $record->planLimit() );

		return $record;
	}

	private function failureNote( string $message ): string {
		/* translators: %s: error message. */
		return sprintf( __( 'SquidCore: the invoice was not issued. %s', 'infixs-squidcore-erp' ), $message );
	}

	private function saveFailure( \WC_Order $order, InvoiceRecord $record, string $note ): InvoiceRecord {
		$this->repository->save( $order, $record );
		$order->add_order_note( $note );
		$this->fireFailed( $order, $record );

		return $record;
	}

	/**
	 * Applies an invoice returned by SquidCore: saves it, notes the change of state and fires its action. Two NFS-e
	 * of the order valid at the authority (one authorized late) flag the record.
	 *
	 * @param array       $invoice        InvoiceView (NF-e) or WooServiceInvoiceView (NFS-e).
	 * @param string      $extraNote      Appended to the note of the new state.
	 * @param array|null  $history        Every invoice of the order, when SquidCore told it.
	 * @param string|null $orderAttention Attention of the whole order, when SquidCore told it without the history.
	 */
	private function applyInvoice( \WC_Order $order, InvoiceRecord $record, array $invoice, string $extraNote = '', ?array $history = null, ?string $orderAttention = null ): void {
		$previous_state = $record->state();
		$previous_id = $record->id();

		$record->applyRemote( $invoice );

		$changed = $record->state() !== $previous_state || $record->id() !== $previous_id;
		$attention = '';

		if ( ! $record->is( InvoiceRecord::PROCESSING ) ) {
			$this->queue->unschedule( InvoiceJobs::POLL_HOOK, [ $order->get_id() ] );
		}

		if ( $record->is( InvoiceRecord::AUTHORIZED ) && $changed ) {
			$attention = $record->pendingAttention();
		}

		if ( $record->is( InvoiceRecord::CANCELLED ) ) {
			$record->setAttention( '' )->setPendingAttention( '' );
		}

		$this->repository->save( $order, $record );

		if ( $record->is( InvoiceRecord::PROCESSING ) && $previous_state !== InvoiceRecord::PROCESSING ) {
			$record->setPollAttempt( 0 );
			$this->repository->save( $order, $record );
			$this->schedulePoll( $order, 0 );
		}

		if ( $changed ) {
			$this->announceState( $order, $record, $extraNote, $attention );
		}

		$this->followLateAuthorization( $order, $record, $history, $orderAttention );
	}

	/**
	 * Notes the new state of the invoice and fires its action: the ones of the NF-e, or the ones of the NFS-e.
	 *
	 * @param string $attention Attention to raise now that the invoice is authorized, blank when none.
	 */
	private function announceState( \WC_Order $order, InvoiceRecord $record, string $extraNote, string $attention ): void {
		$note = InvoiceNotes::state( $record );

		if ( $note !== '' ) {
			$order->add_order_note( 'SquidCore: ' . $note . ( $extraNote !== '' ? ' ' . $extraNote : '' ) );
		}

		switch ( $record->state() ) {
			case InvoiceRecord::AUTHORIZED:
				/**
				 * Fires once when the invoice of an order is authorized: infixs_squidcore_invoice_authorized for the
				 * NF-e (by SEFAZ), infixs_squidcore_nfse_authorized for the NFS-e (by the national issuer).
				 *
				 * @since 1.0.0
				 * @since 1.8.0 infixs_squidcore_nfse_authorized for the NFS-e.
				 *
				 * @param int       $order_id Order id.
				 * @param array     $invoice  Invoice record (documentType, number, series, key, environment,
				 *                            authorizedAt, verificationCode...).
				 * @param \WC_Order $order    Order, the same object the invoice was saved on.
				 */
				do_action( $record->documentType()->authorizedAction(), $order->get_id(), $record->toArray(), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- infixs_squidcore_invoice_* or infixs_squidcore_nfse_*, from DocumentType.

				if ( $attention !== '' ) {
					$this->flagAttention( $order, $record, $attention );
				}
				break;

			case InvoiceRecord::ERROR:
			case InvoiceRecord::DENIED:
				$this->fireFailed( $order, $record );
				break;

			case InvoiceRecord::CANCELLED:
				/**
				 * Fires when the invoice of an order is cancelled: infixs_squidcore_invoice_cancelled for the NF-e,
				 * infixs_squidcore_nfse_cancelled for the NFS-e.
				 *
				 * @since 1.0.0
				 * @since 1.8.0 infixs_squidcore_nfse_cancelled for the NFS-e.
				 *
				 * @param int       $order_id Order id.
				 * @param array     $invoice  Invoice record (documentType, number, series, key...).
				 * @param \WC_Order $order    Order, the same object the invoice was saved on.
				 */
				do_action( $record->documentType()->cancelledAction(), $order->get_id(), $record->toArray(), $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- infixs_squidcore_invoice_* or infixs_squidcore_nfse_*, from DocumentType.
				break;
		}
	}

	/**
	 * Flags the record while two NFS-e of the order are valid at the authority (one authorized after the other took
	 * its place), and drops the flag once SquidCore no longer tells so.
	 *
	 * With the history, both are read there: the NFS-e of the record valid, and another one of the order valid in
	 * the same environment, one of the two authorized late. Without it, the NFS-e of the record authorized late, or
	 * the attention of the order, tells it.
	 *
	 * @param array|null  $history        Every invoice of the order, when SquidCore told it.
	 * @param string|null $orderAttention Attention of the whole order (blank: none), when SquidCore told it.
	 */
	private function followLateAuthorization( \WC_Order $order, InvoiceRecord $record, ?array $history, ?string $orderAttention = null ): void {
		if ( ! $record->documentType()->isNfse() ) {
			return;
		}

		$late = $history !== null
			? $this->twoValidInHistory( $record, $history )
			: ( $record->isLateAuthorization() && $record->is( InvoiceRecord::AUTHORIZED ) ) || $orderAttention === InvoiceRecord::REMOTE_LATE_AUTHORIZATION;
		$flagged = $record->hasTwoValidInvoices();

		if ( $late && ! $flagged ) {
			$this->flagAttention( $order, $record, InvoiceRecord::ATTENTION_LATE_AUTHORIZATION );
			return;
		}

		if ( ! $late && $flagged && ( $history !== null || $orderAttention !== null ) ) {
			$record->setTwoValidInvoices( false );
			$this->repository->save( $order, $record );
		}
	}

	/**
	 * Whether the NFS-e of the record and another one of the order are both valid at the authority: the other one,
	 * not cancelled and of the same environment, authorized late, or authorized while the one of the record was
	 * authorized late. Once the other one is cancelled, the one of the record is the only valid NFS-e of the order.
	 *
	 * @param array $history Every invoice of the order.
	 */
	private function twoValidInHistory( InvoiceRecord $record, array $history ): bool {
		if ( ! $record->is( InvoiceRecord::AUTHORIZED ) ) {
			return false;
		}

		foreach ( $history as $invoice ) {
			if ( ! is_array( $invoice ) || (string) ( $invoice['id'] ?? '' ) === $record->id() ) {
				continue;
			}

			$status = strtoupper( (string) ( $invoice['status'] ?? '' ) );
			$environment = (string) ( $invoice['environment'] ?? '' );

			if ( $status === 'CANCELLED' || ( $environment !== '' && $record->environment() !== '' && $environment !== $record->environment() ) ) {
				continue;
			}

			if ( ( $invoice['attention'] ?? '' ) === InvoiceRecord::REMOTE_LATE_AUTHORIZATION || ( $status === 'AUTHORIZED' && $record->isLateAuthorization() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every invoice of the order in an answer of SquidCore, null when the answer does not tell them.
	 *
	 * @param array $response Answer of the invoice of the order ({invoice, history...}).
	 */
	private function history( array $response ): ?array {
		return isset( $response['history'] ) && is_array( $response['history'] ) ? $response['history'] : null;
	}

	/**
	 * The warnings of the emission an answer of SquidCore tells beside the invoice (the 422 of a rejected NFS-e, the
	 * status of the order): applied only when they come as a list. Null or absent (the NF-e, an NFS-e that kept none,
	 * an older SquidCore) keeps the ones of the record.
	 *
	 * @param array $response Answer with the invoice ({invoice, warnings...}).
	 */
	private function applyRemoteWarnings( InvoiceRecord $record, array $response ): void {
		if ( isset( $response['warnings'] ) && is_array( $response['warnings'] ) ) {
			$record->setWarnings( $response['warnings'] );
		}
	}

	/**
	 * The attention of the whole order in an answer of SquidCore (LATE_AUTHORIZATION while two NFS-e of it are valid
	 * at the authority): blank when it tells none, null when the answer does not tell it.
	 *
	 * @param array $response Answer of the emission ({created, invoice, attention...}).
	 */
	private function remoteOrderAttention( array $response ): ?string {
		return array_key_exists( 'attention', $response ) ? (string) ( $response['attention'] ?? '' ) : null;
	}

	/**
	 * After one of two NFS-e of the order valid at the authority is cancelled, the other one speaks for the order:
	 * the record follows it, so the order box, the customer and the email get the NFS-e that is still valid. The
	 * order is read again for it: cancelled or refunded, the NFS-e that stays is flagged once authorized (and the
	 * customer gets no email for it).
	 *
	 * @param array $response Answer of the cancellation ({invoice, current, attention, history}).
	 */
	private function followCurrentInvoice( \WC_Order $order, InvoiceRecord $record, array $response ): void {
		$current = $response['current'] ?? null;

		if ( ! $record->documentType()->isNfse() || ! is_array( $current ) || in_array( (string) ( $current['id'] ?? '' ), [ '', $record->id() ], true ) ) {
			return;
		}

		$following = ( new InvoiceRecord( [ 'documentType' => DocumentType::NFSE ] ) )->applyRemote( $current );

		if ( ! $following->is( InvoiceRecord::AUTHORIZED ) ) {
			return;
		}

		$record->setPendingAttention( $this->attentionFromOrder( $order, $following ) );
		$this->applyInvoice( $order, $record, $current, '', $this->history( $response ) );
	}

	/**
	 * Tells the listeners and the activity chart of a failure that stays: an interim block (products about to be
	 * pushed, AI about to fill the NCM) never gets here, so "needs you" counts what the store owner really has to see.
	 */
	private function fireFailed( \WC_Order $order, InvoiceRecord $record ): void {
		$this->activity->increment( ActivityRepository::INVOICES_NEEDING_ACTION );

		/**
		 * Fires when the invoice of an order could not be issued: blocked by pending items, rejected or denied by the
		 * authority, or the request failed. infixs_squidcore_invoice_failed for the NF-e,
		 * infixs_squidcore_nfse_failed for the NFS-e.
		 *
		 * @since 1.0.0
		 * @since 1.8.0 infixs_squidcore_nfse_failed for the NFS-e.
		 *
		 * @param int     $order_id Order id.
		 * @param string  $state    blocked, error, denied or failed.
		 * @param string  $message  Message for the store owner.
		 * @param array[] $reasons  Blocking reasons, when blocked.
		 */
		do_action( $record->documentType()->failedAction(), $order->get_id(), $record->state(), $record->message(), $record->reasons() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- infixs_squidcore_invoice_* or infixs_squidcore_nfse_*, from DocumentType.
	}

	/**
	 * @param int $attempt Index in pollDelays() of the wait before the check.
	 */
	private function schedulePoll( \WC_Order $order, int $attempt ): void {
		$delays = $this->pollDelays();
		$delay = $delays[ min( $attempt, count( $delays ) - 1 ) ];

		$this->queue->unschedule( InvoiceJobs::POLL_HOOK, [ $order->get_id() ] );
		$this->queue->schedule( InvoiceJobs::POLL_HOOK, [ $order->get_id() ], time() + $delay );
	}

	/**
	 * Per-order lock shared by every request that changes the invoice.
	 */
	private function acquireLock( int $orderId ): bool {
		return $this->lock->acquire( $this->lockName( $orderId ), self::LOCK_TTL );
	}

	private function releaseLock( int $orderId ): void {
		$this->lock->release( $this->lockName( $orderId ) );
	}

	private function lockName( int $orderId ): string {
		return 'infixs_squidcore_invoice_lock_' . $orderId;
	}
}
