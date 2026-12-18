<?php
/**
 * Invoice links of the customer emails (HTML), for the NF-e and the NFS-e.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 *
 * @var string $number_text        "NF-e number 123, series 1" or "NFS-e number 41".
 * @var string $pdf_label          "DANFE (PDF)" or "Invoice PDF (DANFSe)" (not used here).
 * @var string $pdf_download_label "Download the DANFE (PDF)" or "Download the invoice PDF (DANFSe)".
 * @var string $pdf_url            Customer download of the PDF.
 * @var string $xml_url            Customer download of the XML.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="infixs-squidcore-email-invoice" style="margin-bottom: 40px;">
	<h2><?php esc_html_e( 'Invoice', 'infixs-squidcore-erp' ); ?></h2>
	<p><?php echo esc_html( $number_text ); ?></p>
	<p>
		<a href="<?php echo esc_url( $pdf_url ); ?>"><?php echo esc_html( $pdf_download_label ); ?></a>
		&nbsp;|&nbsp;
		<a href="<?php echo esc_url( $xml_url ); ?>"><?php esc_html_e( 'Download the XML', 'infixs-squidcore-erp' ); ?></a>
	</p>
</div>
