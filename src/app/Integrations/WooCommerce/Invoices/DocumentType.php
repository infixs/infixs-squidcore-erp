<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

defined( 'ABSPATH' ) || exit;

/**
 * Kind of fiscal document the store issues for its orders: the NF-e (goods) or the NFS-e (services, e.g. software
 * licenses). One document per order.
 *
 * Tells what changes between the two in the SquidCore API (path segment, file routes, id field, error codes), in the
 * files (name prefix, length of the access key) and in the public actions of the plugin. Anything stored blank or
 * unknown is an NF-e: records saved before the NFS-e existed are NF-e.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
final class DocumentType {

	public const NFE = 'nfe';

	public const NFSE = 'nfse';

	/**
	 * What changes for each document:
	 * - segment: path of the document under `integrations/apps/woocommerce` (and under each order);
	 * - files: path under the order and query arguments of each file (InvoiceApi::FILE_*);
	 * - idField: query/body field naming one invoice of the order (downloads and cancellation);
	 * - errorPrefix: prefix of the error codes of SquidCore (NFE_BLOCKED, NFSE_BLOCKED...);
	 * - filePrefix: start of the name of the downloaded files;
	 * - keyLength: characters of the access key;
	 * - heldByOther: code of the pending item of an order an invoice of the other document holds;
	 * - actions: public actions fired when the invoice is authorized, cancelled or not issued.
	 */
	private const TYPES = [
		self::NFE => [
			'segment' => 'nfe',
			'files' => [
				InvoiceApi::FILE_DANFE => [ 'nfe/danfe', [] ],
				InvoiceApi::FILE_XML => [ 'nfe/xml', [] ],
				InvoiceApi::FILE_CANCELLATION_XML => [ 'nfe/xml', [ 'tipo' => 'cancelamento' ] ],
			],
			'idField' => 'nfeId',
			'errorPrefix' => 'NFE_',
			'filePrefix' => 'NFe-',
			'keyLength' => 44,
			'heldByOther' => 'order.has_service_invoice',
			'actions' => [
				'authorized' => 'infixs_squidcore_invoice_authorized',
				'cancelled' => 'infixs_squidcore_invoice_cancelled',
				'failed' => 'infixs_squidcore_invoice_failed',
			],
		],
		self::NFSE => [
			'segment' => 'nfse',
			'files' => [
				InvoiceApi::FILE_DANFE => [ 'nfse/pdf', [] ],
				InvoiceApi::FILE_XML => [ 'nfse/xml', [] ],
				InvoiceApi::FILE_CANCELLATION_XML => [ 'nfse/xml', [ 'tipo' => 'cancelamento' ] ],
			],
			'idField' => 'nfseId',
			'errorPrefix' => 'NFSE_',
			'filePrefix' => 'NFSe-',
			'keyLength' => 50,
			'heldByOther' => 'order.has_goods_invoice',
			'actions' => [
				'authorized' => 'infixs_squidcore_nfse_authorized',
				'cancelled' => 'infixs_squidcore_nfse_cancelled',
				'failed' => 'infixs_squidcore_nfse_failed',
			],
		],
	];

	/**
	 * Prefix of the `Id` of the NFS-e XML, which some sources keep before the access key.
	 */
	private const NFSE_ID_PREFIX = 'NFS';

	/**
	 * @var string
	 */
	private $value;

	private function __construct( string $value ) {
		$this->value = $value;
	}

	public static function nfe(): self {
		return new self( self::NFE );
	}

	public static function nfse(): self {
		return new self( self::NFSE );
	}

	/**
	 * The document of a stored or received value; blank and unknown values are the NF-e.
	 *
	 * @param mixed $value
	 */
	public static function from( $value ): self {
		return new self( self::isValid( $value ) ? (string) $value : self::NFE );
	}

	/**
	 * @param mixed $value
	 */
	public static function isValid( $value ): bool {
		return is_string( $value ) && isset( self::TYPES[ $value ] );
	}

	/**
	 * @return string[] nfe, nfse.
	 */
	public static function values(): array {
		return array_keys( self::TYPES );
	}

	public function value(): string {
		return $this->value;
	}

	public function isNfe(): bool {
		return $this->value === self::NFE;
	}

	public function isNfse(): bool {
		return $this->value === self::NFSE;
	}

	/**
	 * The other document: the NFS-e for the NF-e, the NF-e for the NFS-e.
	 */
	public function other(): self {
		return $this->isNfse() ? self::nfe() : self::nfse();
	}

	/**
	 * Code of the pending item SquidCore gives the emission of this document when an invoice of the other document
	 * holds the order (one invoice per order): "order.has_service_invoice" for the NF-e, "order.has_goods_invoice"
	 * for the NFS-e.
	 */
	public function heldByOtherReason(): string {
		return self::TYPES[ $this->value ]['heldByOther'];
	}

	/**
	 * Path of the document in the SquidCore API, under the integration and under each order: "nfe" or "nfse".
	 */
	public function apiSegment(): string {
		return self::TYPES[ $this->value ]['segment'];
	}

	/**
	 * Path under the order and query arguments of a file, null for an unknown file.
	 *
	 * @param string $file InvoiceApi::FILE_DANFE (the PDF), FILE_XML or FILE_CANCELLATION_XML.
	 *
	 * @return array{0: string, 1: array<string, string>}|null
	 */
	public function fileRoute( string $file ): ?array {
		return self::TYPES[ $this->value ]['files'][ $file ] ?? null;
	}

	/**
	 * Field naming one invoice of the order in the downloads and the cancellation: "nfeId" or "nfseId".
	 */
	public function invoiceIdField(): string {
		return self::TYPES[ $this->value ]['idField'];
	}

	/**
	 * Error code of SquidCore for this document, e.g. errorCode( 'BLOCKED' ): "NFE_BLOCKED" or "NFSE_BLOCKED".
	 */
	public function errorCode( string $name ): string {
		return self::TYPES[ $this->value ]['errorPrefix'] . $name;
	}

	/**
	 * Start of the name of the downloaded files: "NFe-" or "NFSe-".
	 */
	public function filePrefix(): string {
		return self::TYPES[ $this->value ]['filePrefix'];
	}

	/**
	 * Characters of the access key: 44 digits for the NF-e, 50 letters and digits for the NFS-e.
	 */
	public function keyLength(): int {
		return self::TYPES[ $this->value ]['keyLength'];
	}

	/**
	 * The access key as the store keeps it. NF-e: the digits alone (SquidCore may send the "NFe" prefix of the XML
	 * Id). NFS-e: the 50 letters and digits, without the "NFS" prefix of the XML Id. The length is not checked.
	 *
	 * @param mixed $value Access key as received.
	 */
	public function accessKey( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		if ( $this->isNfe() ) {
			return (string) preg_replace( '/\D+/', '', (string) $value );
		}

		$key = (string) preg_replace( '/[^0-9A-Z]+/', '', strtoupper( (string) $value ) );

		return strlen( $key ) === $this->keyLength() + strlen( self::NFSE_ID_PREFIX ) && strpos( $key, self::NFSE_ID_PREFIX ) === 0
			? substr( $key, strlen( self::NFSE_ID_PREFIX ) )
			: $key;
	}

	/**
	 * The verification code of an invoice, as the screens and the order notes tell it: blank when there is none, and
	 * when it only repeats the access key (the national issuer gives no code of its own then).
	 *
	 * @param mixed  $value Verification code as received.
	 * @param string $key   Access key of the invoice, as the store keeps it (accessKey()).
	 */
	public function verificationCode( $value, string $key ): string {
		$code = is_scalar( $value ) ? trim( (string) $value ) : '';

		return $code !== '' && $this->accessKey( $code ) !== $key ? $code : '';
	}

	/**
	 * The access key written somewhere in a text (a file name such as "NFSe-<key>-cancelamento.xml"), blank when the
	 * text has none of the right length.
	 */
	public function findAccessKey( string $text ): string {
		if ( $this->isNfe() ) {
			$key = $this->accessKey( $text );

			return strlen( $key ) === $this->keyLength() ? $key : '';
		}

		preg_match_all( '/[0-9A-Z]+/', $text, $runs );

		foreach ( $runs[0] as $run ) {
			$key = $this->accessKey( $run );

			if ( strlen( $key ) === $this->keyLength() ) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * Action fired once when the invoice of an order is authorized.
	 */
	public function authorizedAction(): string {
		return self::TYPES[ $this->value ]['actions']['authorized'];
	}

	/**
	 * Action fired when the invoice of an order is cancelled.
	 */
	public function cancelledAction(): string {
		return self::TYPES[ $this->value ]['actions']['cancelled'];
	}

	/**
	 * Action fired when the invoice of an order could not be issued (blocked, rejected, denied or failed).
	 */
	public function failedAction(): string {
		return self::TYPES[ $this->value ]['actions']['failed'];
	}
}
