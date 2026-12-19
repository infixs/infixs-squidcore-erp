<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

use Infixs\SquidCore\Support\SquidCoreClient;

defined( 'ABSPATH' ) || exit;

/**
 * Invoice endpoints of the SquidCore API for WooCommerce orders. Orders are identified by their WooCommerce id.
 *
 * Each instance talks about one document (DocumentType): the NF-e by default, forDocument() for the other. The same
 * routes exist for both under their own segment ("nfe" or "nfse"); the plan usage and the NCM filled by AI are of
 * the NF-e routes only.
 *
 * Every method returns the decoded `data` of the answer, or the WP_Error of the client (with the HTTP status and
 * the decoded error body, whose `code` tells what went wrong).
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 */
class InvoiceApi {

	private const BASE = 'integrations/apps/woocommerce';

	/**
	 * The PDF of the invoice: the DANFE of the NF-e, the DANFSe of the NFS-e.
	 */
	public const FILE_DANFE = 'danfe';

	public const FILE_XML = 'xml';

	/**
	 * XML of the cancellation event of a cancelled invoice (`xml?tipo=cancelamento`).
	 */
	public const FILE_CANCELLATION_XML = 'xml-cancelamento';

	/**
	 * @var SquidCoreClient
	 */
	protected $client;

	/**
	 * @var DocumentType
	 */
	protected $document;

	/**
	 * @param DocumentType|null $document Document of the routes; null is the NF-e.
	 */
	public function __construct( SquidCoreClient $client, ?DocumentType $document = null ) {
		$this->client = $client;
		$this->document = $document ?? DocumentType::nfe();
	}

	/**
	 * Same API for the routes of another document (the NF-e or the NFS-e).
	 */
	public function forDocument( DocumentType $document ): self {
		return new self( $this->client, $document );
	}

	/**
	 * Same API failing fast (one attempt per request), for calls a person is waiting for.
	 */
	public function interactive(): self {
		return new self( $this->client->withMaxAttempts( 1 ), $this->document );
	}

	/**
	 * Same API with a shorter wait for the file downloads.
	 */
	public function withDownloadTimeout( int $seconds ): self {
		return new self( $this->client->withDownloadTimeout( $seconds ), $this->document );
	}

	/**
	 * Issues the invoice of the order. Idempotent: an active invoice comes back with `created` false.
	 *
	 * @param array $body Optional `order`; for the NF-e also `items` and `autoFillNcmWithAi`.
	 *
	 * @return array|\WP_Error {created, invoice, warnings (NF-e: texts; NFS-e: {code, path, target, message}),
	 *                         nextPollAfterSeconds}
	 */
	public function emit( int $orderId, array $body = [] ) {
		return $this->data( $this->client->post( $this->orderPath( $orderId, $this->document->apiSegment() ), $body ) );
	}

	/**
	 * Current invoice of the order; SquidCore refreshes a pending one from the provider.
	 *
	 * @return array|\WP_Error {wcOrderId, invoice, history, nextPollAfterSeconds, ...}; the NFS-e also tells the
	 *                         `warnings` of the emission of `invoice` (null when it kept none)
	 */
	public function show( int $orderId ) {
		return $this->data( $this->client->get( $this->orderPath( $orderId, $this->document->apiSegment() ) ) );
	}

	/**
	 * @param array $params page, perPage, status, search, wcOrderId.
	 *
	 * @return array|\WP_Error The whole answer: {data, currentPage, perPage, total, lastPage}.
	 */
	public function list( array $params ) {
		return $this->client->get( self::BASE . '/' . $this->document->apiSegment(), array_filter( $params, function ( $value ) {
			return $value !== null && $value !== '';
		} ) );
	}

	/**
	 * Invoices (NF-e, NFC-e and production NFS-e) authorized in the current period against the limit of the plan, as
	 * the plan meter of SquidCore counts them. The same route for every document. A SquidCore version without the
	 * route answers 404.
	 *
	 * @return array|\WP_Error {metric, used, limit (null: no limit), enforcement (ENFORCED, SHADOW or OFF),
	 *                         periodStart, periodEnd}
	 */
	public function usage() {
		return $this->data( $this->client->get( self::BASE . '/nfe/usage' ) );
	}

	/**
	 * Situation of the NFS-e of the account and of the company: whether SquidCore offers it to the account, whether it
	 * was activated (and in which environment) and the steps still missing. NFS-e only; a SquidCore version without
	 * the NFS-e answers 404.
	 *
	 * @return array|\WP_Error {available, reason, message, activated, environment, ready, steps: {key, status, message,
	 *                         target}[]}
	 */
	public function nfseStatus() {
		return $this->data( $this->client->get( self::BASE . '/' . DocumentType::nfse()->apiSegment() . '/status' ) );
	}

	/**
	 * @param string $justificativa Reason sent to the authority (SEFAZ, the national issuer), 15 to 255 characters.
	 * @param string $invoiceId Blank cancels the current invoice of the order.
	 *
	 * @return array|\WP_Error {invoice}
	 */
	public function cancel( int $orderId, string $justificativa, string $invoiceId = '' ) {
		$body = [ 'justificativa' => $justificativa ];

		if ( $invoiceId !== '' ) {
			$body[ $this->document->invoiceIdField() ] = $invoiceId;
		}

		return $this->data( $this->client->post( $this->orderPath( $orderId, $this->document->apiSegment() . '/cancel' ), $body ) );
	}

	/**
	 * Asks the AI of SquidCore to fill the missing NCM of the order products (NF-e only).
	 *
	 * @param int[] $productIds WooCommerce product ids; empty means every line without NCM.
	 *
	 * @return array|\WP_Error {filled, failed}
	 */
	public function fillNcm( int $orderId, array $productIds = [] ) {
		$body = $productIds ? [ 'productIds' => array_values( array_map( 'intval', $productIds ) ) ] : [];

		return $this->data( $this->client->post( $this->orderPath( $orderId, 'nfe/fill-ncm' ), $body ) );
	}

	/**
	 * @param string $file FILE_DANFE, FILE_XML or FILE_CANCELLATION_XML.
	 * @param string $invoiceId Blank downloads the current invoice of the order (for the cancellation XML, its latest
	 *                          cancelled invoice).
	 *
	 * @return array{body: string, contentType: string, filename: string}|\WP_Error
	 */
	public function download( int $orderId, string $file, string $invoiceId = '' ) {
		$route = $this->document->fileRoute( $file );

		if ( $route === null ) {
			return new \WP_Error( 'invalid_invoice_file', __( 'Unknown invoice file.', 'infixs-squidcore-erp' ), [ 'status' => 400 ] );
		}

		[ $path, $query ] = $route;

		if ( $invoiceId !== '' ) {
			$query[ $this->document->invoiceIdField() ] = $invoiceId;
		}

		return $this->client->download( $this->orderPath( $orderId, $path ), $query );
	}

	private function orderPath( int $orderId, string $path ): string {
		return self::BASE . '/orders/' . $orderId . '/' . $path;
	}

	/**
	 * @param array|\WP_Error $response
	 *
	 * @return array|\WP_Error
	 */
	private function data( $response ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : [];
	}
}
