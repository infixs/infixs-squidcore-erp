<?php
/**
 * Email to the customer: the service invoice (NFS-e) of the order is available (HTML).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/service-invoice-available.php.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 *
 * @var \WC_Order $order              Order.
 * @var string    $email_heading      Heading of the email.
 * @var string    $additional_content Text the store owner added in the email settings.
 * @var bool      $sent_to_admin      Always false.
 * @var bool      $plain_text         Always false.
 * @var \WC_Email $email              The email.
 * @var string    $number_text        "NFS-e number 41".
 * @var string    $pdf_label          "Invoice PDF (DANFSe)" (not used here).
 * @var string    $pdf_download_label "Download the invoice PDF (DANFSe)".
 * @var string    $pdf_url            Customer download of the PDF.
 * @var string    $xml_url            Customer download of the XML.
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the header of the WooCommerce emails.
?>

<p>
	<?php
	if ( $order->get_billing_first_name() !== '' ) {
		/* translators: %s: first name of the customer. */
		echo esc_html( sprintf( __( 'Hi %s,', 'infixs-squidcore-erp' ), $order->get_billing_first_name() ) );
	} else {
		esc_html_e( 'Hi,', 'infixs-squidcore-erp' );
	}
	?>
</p>
<p>
	<?php
	/* translators: %s: order number. */
	echo esc_html( sprintf( __( 'The service invoice (NFS-e) of your order #%s is available.', 'infixs-squidcore-erp' ), $order->get_order_number() ) );
	?>
</p>
<p><?php echo esc_html( $number_text ); ?></p>
<p>
	<a href="<?php echo esc_url( $pdf_url ); ?>"><?php echo esc_html( $pdf_download_label ); ?></a>
	&nbsp;|&nbsp;
	<a href="<?php echo esc_url( $xml_url ); ?>"><?php esc_html_e( 'Download the XML', 'infixs-squidcore-erp' ); ?></a>
</p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the footer of the WooCommerce emails.
