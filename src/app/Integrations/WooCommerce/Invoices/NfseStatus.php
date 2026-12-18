<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

use Infixs\SquidCore\Services\ConnectionService;
use Infixs\SquidCore\Support\ApiErrorMessage;
use Infixs\SquidCore\Support\SquidCoreUrls;

defined( 'ABSPATH' ) || exit;

/**
 * Situation of the NFS-e in SquidCore, for the invoice settings of the store: whether the account has it, whether the
 * company activated it and in which environment the next invoice goes, and the steps still missing, each with what to
 * do and where (SquidCore > Settings > NFS-e, the company, the product or the order). Read from SquidCore each time:
 * the settings screen asks once per visit.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class NfseStatus {

	public const REASON_ACCOUNT = 'account';

	public const REASON_ENVIRONMENT = 'environment';

	private const STEP_STATUSES = [ 'done', 'missing', 'warning' ];

	private const ENVIRONMENTS = [ 'production', 'homologation' ];

	/**
	 * @var InvoiceApi
	 */
	protected $api;

	/**
	 * @var ConnectionService
	 */
	protected $connection;

	/**
	 * @var SquidCoreUrls
	 */
	protected $urls;

	public function __construct( InvoiceApi $api, ConnectionService $connection, SquidCoreUrls $urls ) {
		$this->api = $api;
		$this->connection = $connection;
		$this->urls = $urls;
	}

	/**
	 * @return array|\WP_Error {available: bool, reason: string|null (account: not offered to the account, environment:
	 *                         not issued by SquidCore at the moment), activated: bool, environment: string|null
	 *                         (production, homologation), ready: bool, steps: {key, status (done, missing, warning),
	 *                         message: string|null, target}[], settingsUrl: string}
	 */
	public function current() {
		$status = $this->api->interactive()->nfseStatus();

		// A SquidCore without the NFS-e routes: the NFS-e is not offered to the account.
		if ( is_wp_error( $status ) && ApiErrorMessage::status( $status ) === 404 && ApiErrorMessage::code( $status ) === '' ) {
			$status = [ 'available' => false, 'reason' => self::REASON_ACCOUNT ];
		}

		if ( is_wp_error( $status ) ) {
			return ApiErrorMessage::invoiceError( $status, $this->connection->invoicePermission(), DocumentType::nfse() );
		}

		if ( empty( $status['available'] ) ) {
			return [
				'available' => false,
				'reason' => ( $status['reason'] ?? '' ) === self::REASON_ENVIRONMENT ? self::REASON_ENVIRONMENT : self::REASON_ACCOUNT,
				'activated' => false,
				'environment' => null,
				'ready' => false,
				'steps' => [],
				'settingsUrl' => $this->urls->nfseSettingsUrl(),
			];
		}

		$environment = $status['environment'] ?? null;

		return [
			'available' => true,
			'reason' => null,
			'activated' => ! empty( $status['activated'] ),
			'environment' => in_array( $environment, self::ENVIRONMENTS, true ) ? $environment : null,
			'ready' => ! empty( $status['ready'] ),
			'steps' => $this->steps( $status['steps'] ?? [] ),
			'settingsUrl' => $this->urls->nfseSettingsUrl(),
		];
	}

	/**
	 * The steps as the settings screen shows them, with the texts of SquidCore cleaned.
	 *
	 * @param mixed $steps
	 *
	 * @return array[]
	 */
	private function steps( $steps ): array {
		$result = [];

		foreach ( is_array( $steps ) ? $steps : [] as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}

			$status = (string) ( $step['status'] ?? '' );
			$message = $step['message'] ?? null;

			$result[] = [
				'key' => sanitize_text_field( (string) ( $step['key'] ?? '' ) ),
				'status' => in_array( $status, self::STEP_STATUSES, true ) ? $status : 'missing',
				'message' => is_string( $message ) && trim( $message ) !== '' ? sanitize_text_field( $message ) : null,
				'target' => sanitize_key( (string) ( $step['target'] ?? '' ) ),
			];
		}

		return $result;
	}
}
