<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices\Admin;

use Infixs\SquidCore\AvelPress\View\View;
use Infixs\SquidCore\Integrations\CorreiosAutomatico\CorreiosAutomatico;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\Danfe\DanfeSnapshotService;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\DocumentType;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceLabels;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoicePresenter;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceRecord;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceService;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\PlanLimit\PlanLimitLabels;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\SefazRejection;
use Infixs\SquidCore\Support\OrderScreen;
use Infixs\SquidCore\Support\SquidCoreUrls;

defined( 'ABSPATH' ) || exit;

/**
 * "Invoice" box on the order edit screen (with and without HPOS), for the NF-e and for the NFS-e.
 *
 * The box is rendered on the server; its script calls the order invoice REST routes, which answer with the box
 * rendered again, so an action never reloads the page (unsaved order changes are kept). The NFS-e has no NCM nor
 * simplified DANFE, tells the national issuer where the NF-e tells SEFAZ, and shows its verification code.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 */
class InvoiceMetaBox {

	public const ID = 'infixs-squidcore-invoice';

	private const ASSET_HANDLE = 'infixs-squidcore-order-invoice';

	/**
	 * Blocking reason of a product without NCM.
	 */
	private const NCM_REASON = 'product.fiscal.ncm';

	/**
	 * @var InvoiceService
	 */
	protected $service;

	/**
	 * @var InvoicePresenter
	 */
	protected $presenter;

	/**
	 * @var View
	 */
	protected $view;

	/**
	 * @var SquidCoreUrls
	 */
	protected $urls;

	/**
	 * @var DanfeSnapshotService
	 */
	protected $danfe;

	/**
	 * @var CorreiosAutomatico
	 */
	protected $correios;

	public function __construct( InvoiceService $service, InvoicePresenter $presenter, View $view, SquidCoreUrls $urls, DanfeSnapshotService $danfe, CorreiosAutomatico $correios ) {
		$this->service = $service;
		$this->presenter = $presenter;
		$this->view = $view;
		$this->urls = $urls;
		$this->danfe = $danfe;
		$this->correios = $correios;
	}

	public function register(): void {
		add_action( 'add_meta_boxes', [ $this, 'add' ], 10, 2 );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/**
	 * @param string $screenId Post type (posts storage) or screen id (HPOS).
	 * @param mixed  $object   WP_Post or WC_Order.
	 */
	public function add( $screenId, $object = null ): void {
		if ( $screenId !== OrderScreen::id() || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		add_meta_box( self::ID, __( 'Invoice', 'infixs-squidcore-erp' ), [ $this, 'render' ], OrderScreen::id(), 'side', 'default' );
	}

	/**
	 * @param \WP_Post|\WC_Order|mixed $object
	 */
	public function render( $object ): void {
		$order = $object instanceof \WC_Order ? $object : wc_get_order( isset( $object->ID ) ? (int) $object->ID : 0 );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		printf(
			'<div class="isq-invoice" data-isq-invoice data-order-id="%d" aria-live="polite">%s</div>',
			(int) $order->get_id(),
			$this->html( $order ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the template.
		);
	}

	/**
	 * Content of the box.
	 *
	 * @param array $notice Optional message on top: {type: success|error|info, message}.
	 */
	public function html( \WC_Order $order, array $notice = [] ): string {
		ob_start();
		$this->view->make( 'admin.invoice-meta-box', $this->viewData( $order, $notice ) );

		return (string) ob_get_clean();
	}

	public function enqueue(): void {
		if ( ! OrderScreen::isOrderEditScreen() || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$path = 'assets/admin/';

		wp_enqueue_style(
			self::ASSET_HANDLE,
			\INFIXS_SQUIDCORE_PLUGIN_URL . $path . 'css/order-invoice.css',
			[],
			(string) filemtime( \INFIXS_SQUIDCORE_PLUGIN_PATH . $path . 'css/order-invoice.css' )
		);

		wp_enqueue_script(
			self::ASSET_HANDLE,
			\INFIXS_SQUIDCORE_PLUGIN_URL . $path . 'js/order-invoice.js',
			[ 'wp-api-fetch' ],
			(string) filemtime( \INFIXS_SQUIDCORE_PLUGIN_PATH . $path . 'js/order-invoice.js' ),
			true
		);

		wp_localize_script( self::ASSET_HANDLE, 'infixsSquidCoreOrderInvoice', [
			'restPath' => '/infixs-squidcore/v1/orders/',
			'minLength' => InvoiceService::JUSTIFICATION_MIN_LENGTH,
			'maxLength' => InvoiceService::JUSTIFICATION_MAX_LENGTH,
			'i18n' => [
				'error' => __( 'The action could not be completed. Try again.', 'infixs-squidcore-erp' ),
			],
		] );
	}

	/**
	 * @return array
	 */
	private function viewData( \WC_Order $order, array $notice ): array {
		$record = $this->service->find( $order );
		$invoice = $this->presenter->present( $order, $record );
		// The document the box tells about (the one of the last emission), and the one the next emission is for.
		$document = DocumentType::from( $invoice['documentType'] );
		$next = $this->service->documentTypeOf( $record );
		$state = $record ? $record->state() : '';
		// A service has no NCM: the AI and the hint about it are offered for an NF-e the next emission issues again.
		$ncm = $document->isNfe() && $next->isNfe();
		$ai_fillable = $ncm && $record !== null && $record->hasAiFillableReasons();
		// The hint invites to connect an AI, so it only makes sense while the organization has none.
		$ncm_hint = $ncm && ! $ai_fillable && ! ( $record !== null && $record->aiNcmAvailable() ) && $this->hasNcmReason( $invoice['reasons'] );
		$scheduled_at = $invoice['scheduledAt'] ? strtotime( $invoice['scheduledAt'] ) : 0;
		$deadline = $invoice['cancelDeadline'] ? strtotime( $invoice['cancelDeadline'] ) : 0;
		$authorized_at = $invoice['invoice']['authorizedAt'] ?? null;
		$authorized_at = $authorized_at ? strtotime( $authorized_at ) : 0;
		$danfe_eligible = $record !== null && $this->danfe->isEligible( $record ) && $this->correios->supportsDanfe();

		return [
			'invoice' => $invoice,
			'is_nfse' => $document->isNfse(),
			'notice' => $notice,
			'is_new_order' => $order->get_status() === 'auto-draft',
			'emit_label' => $this->emitLabel( $state ),
			// SEFAZ may have authorized the very invoice it says it already received: refreshing comes before issuing.
			'refresh_first' => ( $invoice['advice']['kind'] ?? '' ) === SefazRejection::ALREADY_RECEIVED,
			'emit_confirm' => $this->emitConfirm( $state, $record !== null && $record->documentType()->value() !== $next->value() ? $next : null ),
			'scheduled_text' => $scheduled_at ? InvoiceLabels::dateTime( $scheduled_at ) : '',
			'processing_text' => InvoiceLabels::processing( $document, (bool) $invoice['stalled'] ),
			'cancel_window_text' => InvoiceLabels::cancelWindow( $document, (bool) $invoice['canCancel'], $deadline ? InvoiceLabels::dateTime( $deadline ) : '' ),
			'authorized_text' => $authorized_at ? InvoiceLabels::dateTime( $authorized_at ) : '',
			'state_since_text' => $record !== null && $record->stateChangedAt() > 0 ? InvoiceLabels::stateSince( $state, $record->stateChangedAt() ) : '',
			'key_text' => isset( $invoice['invoice']['key'] ) && $invoice['invoice']['key'] !== '' ? implode( ' ', str_split( $invoice['invoice']['key'], 4 ) ) : '',
			'reasons' => $invoice['reasons'],
			'ai_fillable' => $ai_fillable,
			'ncm_hint' => $ncm_hint,
			'ai_connect_url' => $ncm_hint ? $this->urls->appUrl() . '/integrations' : '',
			// Once the plan has invoices for it, the message itself tells to try again.
			'plans_url' => $invoice['planLimit'] !== null && ! $invoice['planLimit']['hasRoom'] ? $this->urls->plansUrl() : '',
			'plans_texts' => [
				'hint' => PlanLimitLabels::orderNextStep(),
				'label' => PlanLimitLabels::seePlans(),
			],
			'pdf_label' => $document->isNfse() ? InvoiceLabels::pdf( $document ) : __( 'DANFE', 'infixs-squidcore-erp' ),
			'justification_label' => InvoiceLabels::cancellationReason( $document ),
			'min_length' => InvoiceService::JUSTIFICATION_MIN_LENGTH,
			'max_length' => InvoiceService::JUSTIFICATION_MAX_LENGTH,
			'danfe_print_url' => $danfe_eligible ? $this->correios->danfePrintUrl( [ $order->get_id() ] ) : '',
			'danfe_status_text' => $danfe_eligible ? $this->danfeStatusText( $this->danfe->readiness( $order, $record ) ) : '',
		];
	}

	/**
	 * Whether the simplified DANFE of the invoice is ready to print with the Correios labels.
	 *
	 * @param string $readiness DanfeSnapshotService::READY, PENDING or UNAVAILABLE.
	 */
	private function danfeStatusText( string $readiness ): string {
		switch ( $readiness ) {
			case DanfeSnapshotService::READY:
				return __( 'Simplified DANFE ready: it prints with the Correios labels.', 'infixs-squidcore-erp' );
			case DanfeSnapshotService::PENDING:
				return __( 'Simplified DANFE being prepared: it prints with the Correios labels once ready.', 'infixs-squidcore-erp' );
			case DanfeSnapshotService::UNAVAILABLE:
				return __( 'The simplified DANFE could not be read from the invoice XML. Print the full DANFE instead.', 'infixs-squidcore-erp' );
		}

		return '';
	}

	/**
	 * What the store owner confirms before the emission: the document of the order changing, since the store now
	 * issues the other one, or a new invoice after a denied or cancelled one; blank for none.
	 *
	 * @param DocumentType|null $switchesTo Document the emission is for, when the invoice of the order was of the other.
	 */
	private function emitConfirm( string $state, ?DocumentType $switchesTo ): string {
		if ( $switchesTo !== null ) {
			return $switchesTo->isNfse()
				? __( 'The store now issues NFS-e: this order will get a service invoice (NFS-e), not an NF-e. Continue?', 'infixs-squidcore-erp' )
				: __( 'The store now issues NF-e: this order will get a product invoice (NF-e), not an NFS-e. Continue?', 'infixs-squidcore-erp' );
		}

		return in_array( $state, [ InvoiceRecord::DENIED, InvoiceRecord::CANCELLED ], true )
			? __( 'A new invoice will be issued for this order. Continue?', 'infixs-squidcore-erp' )
			: '';
	}

	private function emitLabel( string $state ): string {
		if ( in_array( $state, [ InvoiceRecord::DENIED, InvoiceRecord::CANCELLED ], true ) ) {
			return __( 'Issue a new invoice', 'infixs-squidcore-erp' );
		}

		if ( in_array( $state, [ InvoiceRecord::BLOCKED, InvoiceRecord::ERROR, InvoiceRecord::FAILED, InvoiceRecord::EMITTING ], true ) ) {
			return __( 'Try again', 'infixs-squidcore-erp' );
		}

		return __( 'Issue now', 'infixs-squidcore-erp' );
	}

	/**
	 * @param array[] $reasons
	 */
	private function hasNcmReason( array $reasons ): bool {
		foreach ( $reasons as $reason ) {
			if ( ( $reason['code'] ?? '' ) === self::NCM_REASON ) {
				return true;
			}
		}

		return false;
	}
}
