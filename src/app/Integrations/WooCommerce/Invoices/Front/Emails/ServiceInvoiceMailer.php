<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices\Front\Emails;

use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceService;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the "Service invoice available (NFS-e)" email to the WooCommerce emails and sends it once the NFS-e of an
 * order is authorized, unless the store turned it off in the invoice settings of the plugin. The email checks the
 * rest: an NFS-e the customer may see, and the email on in WooCommerce > Settings > Emails.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class ServiceInvoiceMailer {

	/**
	 * Id of the email. Kept here, not in the email: the email class needs WooCommerce loaded.
	 */
	public const EMAIL_ID = 'infixs_squidcore_service_invoice';

	/**
	 * Option where WooCommerce keeps the settings of the email (on, subject, heading...).
	 */
	public const EMAIL_SETTINGS_OPTION = 'woocommerce_' . self::EMAIL_ID . '_settings';

	/**
	 * @var InvoiceService
	 */
	protected $invoices;

	/**
	 * @var InvoiceSettings
	 */
	protected $settings;

	public function __construct( InvoiceService $invoices, InvoiceSettings $settings ) {
		$this->invoices = $invoices;
		$this->settings = $settings;
	}

	public function register(): void {
		add_filter( 'woocommerce_email_classes', [ $this, 'addEmail' ] );
		add_action( 'infixs_squidcore_nfse_authorized', [ $this, 'send' ], 10, 3 );
	}

	/**
	 * @param array|mixed $emails WooCommerce emails by class key.
	 *
	 * @return array
	 */
	public function addEmail( $emails ) {
		$emails = is_array( $emails ) ? $emails : [];
		$emails[ ServiceInvoiceAvailableEmail::KEY ] = new ServiceInvoiceAvailableEmail( $this->invoices );

		return $emails;
	}

	/**
	 * @param int             $orderId
	 * @param array           $invoice Invoice record (unused: the email reads the order again).
	 * @param \WC_Order|mixed $order
	 */
	public function send( $orderId, $invoice = [], $order = null ): void {
		if ( ! $this->settings->nfseCustomerEmail() || ! function_exists( 'WC' ) ) {
			return;
		}

		$email = WC()->mailer()->get_emails()[ ServiceInvoiceAvailableEmail::KEY ] ?? null;

		if ( $email instanceof ServiceInvoiceAvailableEmail ) {
			$email->trigger( (int) $orderId, $order instanceof \WC_Order ? $order : false );
		}
	}
}
