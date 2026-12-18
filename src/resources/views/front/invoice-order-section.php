<?php
/**
 * Invoice section of the order details (My Account and thank-you page), for the NF-e and the NFS-e.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 *
 * @var string $number_text        "NF-e number 123, series 1" or "NFS-e number 41".
 * @var string $pdf_label          "DANFE (PDF)" or "Invoice PDF (DANFSe)".
 * @var string $pdf_download_label Link text of the PDF in the emails (not used here).
 * @var string $pdf_url            Customer download of the PDF.
 * @var string $xml_url            Customer download of the XML.
 */

defined( 'ABSPATH' ) || exit;

// Block themes style buttons through their own class, as the WooCommerce templates do.
$infixs_squidcore_button_class = function_exists( 'wc_wp_theme_get_element_class_name' ) && wc_wp_theme_get_element_class_name( 'button' )
	? ' ' . wc_wp_theme_get_element_class_name( 'button' )
	: '';
?>
<section class="woocommerce-order-invoice infixs-squidcore-order-invoice">
	<h2 class="woocommerce-order-invoice__title"><?php esc_html_e( 'Invoice', 'infixs-squidcore-erp' ); ?></h2>
	<p><?php echo esc_html( $number_text ); ?></p>
	<p class="infixs-squidcore-order-invoice__actions" style="display: flex; flex-wrap: wrap; gap: 0.5em;">
		<a class="woocommerce-button button<?php echo esc_attr( $infixs_squidcore_button_class ); ?>" href="<?php echo esc_url( $pdf_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $pdf_label ); ?></a>
		<a class="woocommerce-button button<?php echo esc_attr( $infixs_squidcore_button_class ); ?>" href="<?php echo esc_url( $xml_url ); ?>" rel="noreferrer"><?php esc_html_e( 'XML', 'infixs-squidcore-erp' ); ?></a>
	</p>
</section>
