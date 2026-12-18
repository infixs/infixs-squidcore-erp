<?php
/**
 * Email to the customer: the service invoice (NFS-e) of the order is available (plain text).
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/service-invoice-available-plain.php.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 *
 * @var \WC_Order $order              Order.
 * @var string    $email_heading      Heading of the email.
 * @var string    $additional_content Text the store owner added in the email settings.
 * @var bool      $sent_to_admin      Always false.
 * @var bool      $plain_text         Always true.
 * @var \WC_Email $email              The email.
 * @var string    $number_text        "NFS-e number 41".
 * @var string    $pdf_label          "Invoice PDF (DANFSe)".
 * @var string    $pdf_download_label Link text of the PDF in the HTML email (not used here).
 * @var string    $pdf_url            Customer download of the PDF.
 * @var string    $xml_url            Customer download of the XML.
 */

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( $order->get_billing_first_name() !== '' ) {
	/* translators: %s: first name of the customer. */
	echo esc_html( sprintf( __( 'Hi %s,', 'infixs-squidcore-erp' ), $order->get_billing_first_name() ) ) . "\n\n";
} else {
	echo esc_html__( 'Hi,', 'infixs-squidcore-erp' ) . "\n\n";
}

/* translators: %s: order number. */
echo esc_html( sprintf( __( 'The service invoice (NFS-e) of your order #%s is available.', 'infixs-squidcore-erp' ), $order->get_order_number() ) ) . "\n\n";
echo esc_html( $number_text ) . "\n";
echo esc_html( $pdf_label ) . ': ' . esc_url( $pdf_url ) . "\n";
echo esc_html__( 'XML', 'infixs-squidcore-erp' ) . ': ' . esc_url( $xml_url ) . "\n\n";

echo "----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the footer text of the WooCommerce emails.
