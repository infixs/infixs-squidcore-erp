<?php
/**
 * Invoice links of the customer emails (plain text), for the NF-e and the NFS-e.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 *
 * @var string $number_text        "NF-e number 123, series 1" or "NFS-e number 41".
 * @var string $pdf_label          "DANFE (PDF)" or "Invoice PDF (DANFSe)".
 * @var string $pdf_download_label Link text of the PDF in the HTML emails (not used here).
 * @var string $pdf_url            Customer download of the PDF.
 * @var string $xml_url            Customer download of the XML.
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Invoice', 'infixs-squidcore-erp' ) ) ) . "\n\n";
echo esc_html( $number_text ) . "\n";
echo esc_html( $pdf_label ) . ': ' . esc_url( $pdf_url ) . "\n";
echo esc_html__( 'XML', 'infixs-squidcore-erp' ) . ': ' . esc_url( $xml_url ) . "\n\n";
