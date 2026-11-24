<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices\PlanLimit;

use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceRecord;
use Infixs\SquidCore\Integrations\WooCommerce\Invoices\InvoiceRepository;
use Infixs\SquidCore\Support\SquidCoreUrls;

defined( 'ABSPATH' ) || exit;

/**
 * The invoice limit of the SquidCore plan as the admin app shows it: the orders left without an invoice by the limit,
 * the re-emission of them, the use of the month, whether the plan has invoices for them and the plans of the panel.
 * Never calls SquidCore (the use comes from its last read).
 *
 * @package Infixs\SquidCore
 * @since   1.5.0
 */
class PlanLimitStatus {

	/**
	 * @var InvoiceRepository
	 */
	protected $repository;

	/**
	 * @var PlanLimitRetry
	 */
	protected $retry;

	/**
	 * @var InvoiceUsage
	 */
	protected $usage;

	/**
	 * @var SquidCoreUrls
	 */
	protected $urls;

	public function __construct( InvoiceRepository $repository, PlanLimitRetry $retry, InvoiceUsage $usage, SquidCoreUrls $urls ) {
		$this->repository = $repository;
		$this->retry = $retry;
		$this->usage = $usage;
		$this->urls = $urls;
	}

	/**
	 * @return array{failed: int, plansUrl: string, retry: array, usage: array|null, room: string} `room`: see room().
	 */
	public function current(): array {
		return $this->with( $this->usage->current() );
	}

	/**
	 * The status with the use read from SquidCore now ("Refresh").
	 *
	 * @return array See current().
	 */
	public function refreshUsage(): array {
		return $this->with( $this->usage->refreshNow() );
	}

	/**
	 * How far the plan goes for the orders the limit refused, the same for the WordPress notice and the admin app:
	 * InvoiceUsage::room(), but ROOM_NONE once SquidCore stopped a re-emission by refusing the whole account
	 * (subscription, payment), which is settled in SquidCore whatever invoices the plan has left.
	 *
	 * @param int   $orders Orders the limit refused.
	 * @param array $retry  PlanLimitRetry::status().
	 */
	public function room( int $orders, array $retry ): string {
		if ( $retry['status'] === PlanLimitRetry::STOPPED && $retry['stoppedBy'] === PlanLimitRetry::STOPPED_ACCOUNT ) {
			return InvoiceUsage::ROOM_NONE;
		}

		return $this->usage->room( $orders );
	}

	/**
	 * @param array|null $usage InvoiceUsage::current().
	 *
	 * @return array See current().
	 */
	private function with( ?array $usage ): array {
		$failed = $this->repository->countByFailure( InvoiceRecord::FAILURE_PLAN_LIMIT );
		$retry = $this->retry->status();

		return [
			'failed' => $failed,
			'plansUrl' => $this->urls->plansUrl(),
			'retry' => $retry,
			'usage' => $usage,
			'room' => $this->room( $failed, $retry ),
		];
	}
}
