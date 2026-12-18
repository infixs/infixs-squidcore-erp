<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices\Front\Emails;

use Infixs\SquidCore\Integrations\WooCommerce\Invoices\DocumentType;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceApi;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceLabels;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceRecord;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceService;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceUrls;

defined( 'ABSPATH' ) || exit;

/**
 * Email of the store to the customer once the service invoice (NFS-e) of the order is authorized, with the links of
 * its PDF (DANFSe) and XML. The store owner turns it on or off and edits it in WooCommerce > Settings > Emails.
 *
 * Sent only for an authorized NFS-e the customer may see (InvoiceService::isVisibleToCustomer()), so a homologation
 * invoice never reaches the customer of a live store, and never while the store owner may still cancel it (the order
 * cancelled or refunded, an attention on the invoice). The templates can be copied to the theme, in
 * woocommerce/emails/service-invoice-available.php and service-invoice-available-plain.php.
 *
 * Built only by the WooCommerce mailer (ServiceInvoiceMailer, through woocommerce_email_classes), when WC_Email
 * exists.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class ServiceInvoiceAvailableEmail extends \WC_Email {

	public const ID = ServiceInvoiceMailer::EMAIL_ID;

	/**
	 * Key of the email among the WooCommerce emails; its lowercase names the section of its settings.
	 */
	public const KEY = 'Infixs_SquidCore_Service_Invoice_Email';

	/**
	 * Number shown by the email preview of WooCommerce, whose sample order has no invoice.
	 */
	private const PREVIEW_NUMBER = '1';

	/**
	 * @var InvoiceService
	 */
	protected $invoices;

	/**
	 * The NFS-e of the order being sent.
	 *
	 * @var InvoiceRecord|null
	 */
	protected $record;

	public function __construct( InvoiceService $invoices ) {
		$this->invoices = $invoices;
		$this->id = self::ID;
		$this->customer_email = true;
		$this->title = __( 'Service invoice available (NFS-e)', 'infixs-squidcore-erp' );
		$this->description = __( 'Sent to the customer when the service invoice (NFS-e) of the order is authorized in production, with the links of its PDF and XML.', 'infixs-squidcore-erp' );
		$this->template_base = \INFIXS_SQUIDCORE_PLUGIN_PATH . 'src/resources/views/';
		$this->template_html = 'emails/service-invoice-available.php';
		$this->template_plain = 'emails/service-invoice-available-plain.php';
		$this->placeholders = [
			'{order_date}' => '',
			'{order_number}' => '',
			'{invoice_number}' => '',
		];

		// The groups of the email settings exist since WooCommerce 10.3.
		if ( property_exists( $this, 'email_group' ) ) {
			$this->email_group = 'order-updates';
		}

		parent::__construct();
	}

	/**
	 * Sends the email of the NFS-e of the order, when it is authorized, the customer may see it, the store owner has
	 * nothing to do about it (awaitsStoreOwner()) and the email is on.
	 *
	 * @param int             $orderId
	 * @param \WC_Order|false $order
	 */
	public function trigger( $orderId, $order = false ): void {
		$this->setup_locale();

		if ( $orderId && ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $orderId );
		}

		$record = $order instanceof \WC_Order ? $this->invoices->find( $order ) : null;

		if ( $record !== null && $record->documentType()->isNfse() && ! $this->awaitsStoreOwner( $order, $record ) && $this->invoices->isVisibleToCustomer( $order ) ) {
			$this->object = $order;
			$this->record = $record;
			$this->recipient = $order->get_billing_email();
			$this->placeholders['{order_date}'] = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{order_number}'] = $order->get_order_number();
			$this->placeholders['{invoice_number}'] = $record->number();

			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}
		}

		$this->restore_locale();
	}

	/**
	 * The NFS-e waits for the store owner, who may still cancel it: the order was cancelled or refunded, or the
	 * invoice has an attention (two valid NFS-e, a refund after it), raised or about to be raised.
	 *
	 * @param \WC_Order $order
	 */
	private function awaitsStoreOwner( $order, InvoiceRecord $record ): bool {
		return $order->has_status( [ 'cancelled', 'refunded' ] ) || $record->attention() !== '' || $record->pendingAttention() !== '';
	}

	public function get_default_subject() {
		return __( 'The service invoice of your order #{order_number} is available', 'infixs-squidcore-erp' );
	}

	public function get_default_heading() {
		return __( 'Your service invoice is available', 'infixs-squidcore-erp' );
	}

	public function get_default_additional_content() {
		return __( 'Thanks for shopping with us.', 'infixs-squidcore-erp' );
	}

	public function get_content_html() {
		return $this->object instanceof \WC_Order
			? wc_get_template_html( $this->template_html, $this->templateArgs( false ), '', $this->template_base )
			: '';
	}

	public function get_content_plain() {
		return $this->object instanceof \WC_Order
			? wc_get_template_html( $this->template_plain, $this->templateArgs( true ), '', $this->template_base )
			: '';
	}

	/**
	 * Arguments of the templates: the ones of the WooCommerce emails, the number of the NFS-e and the customer links
	 * of its files.
	 *
	 * @return array
	 */
	private function templateArgs( bool $plainText ): array {
		$order = $this->object;
		$document = DocumentType::nfse();
		$number = $this->record !== null ? $this->record->number() : self::PREVIEW_NUMBER;

		return [
			'order' => $order,
			'email_heading' => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin' => false,
			'plain_text' => $plainText,
			'email' => $this,
			'number_text' => InvoiceLabels::number( $document, $number, '' ),
			'pdf_label' => InvoiceLabels::pdf( $document ),
			'pdf_download_label' => InvoiceLabels::pdfDownload( $document ),
			'pdf_url' => InvoiceUrls::customerDownload( $order, InvoiceApi::FILE_DANFE ),
			'xml_url' => InvoiceUrls::customerDownload( $order, InvoiceApi::FILE_XML ),
		];
	}
}
