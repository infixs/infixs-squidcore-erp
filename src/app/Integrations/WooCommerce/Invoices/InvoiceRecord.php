<?php

namespace Infixs\SquidCore\Integrations\WooCommerce\Invoices;

defined( 'ABSPATH' ) || exit;

/**
 * Summary of the invoice of an order (NF-e or NFS-e, see documentType()), as the store keeps it.
 *
 * SquidCore owns the invoice; this record holds the local state of the emission and the last answer of SquidCore,
 * so screens and emails never call the API.
 *
 * The document is the one the store chose (InvoiceSettings::documentType()) while no invoice of SquidCore holds the
 * order, and stays the one of that invoice while it does (processing or authorized). Records saved before the NFS-e
 * existed are NF-e.
 *
 * @package Infixs\SquidCore
 * @since   1.0.0
 */
class InvoiceRecord {

	public const SCHEDULED = 'scheduled';
	public const EMITTING = 'emitting';
	public const PROCESSING = 'processing';
	public const AUTHORIZED = 'authorized';
	public const BLOCKED = 'blocked';
	public const ERROR = 'error';
	public const DENIED = 'denied';
	public const FAILED = 'failed';
	public const CANCELLED = 'cancelled';
	public const SKIPPED = 'skipped';

	public const ATTENTION_ORDER_CANCELLED = 'order_cancelled';
	public const ATTENTION_ORDER_REFUNDED = 'order_refunded';
	public const ATTENTION_PARTIAL_REFUND = 'partial_refund';
	public const ATTENTION_PREPOST_USES_CANCELLED_INVOICE = 'prepost_uses_cancelled_invoice';

	/**
	 * Two NFS-e of the order are valid at the authority: one of them was authorized after another one took its place
	 * (SquidCore marks it LATE_AUTHORIZATION). One has to be cancelled. Kept apart from the attention of the order
	 * (hasTwoValidInvoices()), so neither hides the other.
	 */
	public const ATTENTION_LATE_AUTHORIZATION = 'late_authorization';

	/**
	 * Attention SquidCore gives an NFS-e authorized after another invoice of the same order.
	 */
	public const REMOTE_LATE_AUTHORIZATION = 'LATE_AUTHORIZATION';

	/**
	 * Why a failed emission failed, when the store owner can do something about it for every order at once: the
	 * invoice limit of the SquidCore plan was reached (402 PLAN_LIMIT_REACHED).
	 */
	public const FAILURE_PLAN_LIMIT = 'plan_limit';

	/**
	 * Why a failed emission failed: SquidCore refused every invoice of the account (any other 402: the subscription
	 * suspended or restricted for a pending payment, a plan without invoices).
	 */
	public const FAILURE_ACCOUNT = 'account';

	/**
	 * Hours after the authorization in which SEFAZ accepts the cancellation of an NF-e. The window of an NFS-e is the
	 * one of the municipality, given by SquidCore.
	 */
	public const CANCEL_WINDOW_HOURS = 24;

	/**
	 * An emission still running after this many seconds is taken as interrupted and may start again.
	 */
	public const EMITTING_STALE_AFTER = 600;

	/**
	 * Local state for each status of the invoice in SquidCore.
	 */
	private const REMOTE_STATES = [
		'DRAFT' => self::PROCESSING,
		'PROCESSING' => self::PROCESSING,
		'AUTHORIZED' => self::AUTHORIZED,
		'ERROR' => self::ERROR,
		'DENIED' => self::DENIED,
		'CANCELLED' => self::CANCELLED,
	];

	private const DEFAULTS = [
		'documentType' => DocumentType::NFE,
		'state' => '',
		'attention' => '',
		'twoValidInvoices' => false,
		'pendingAttention' => '',
		'id' => '',
		'status' => '',
		'number' => '',
		'series' => '',
		'key' => '',
		'environment' => '',
		'total' => 0,
		'issuedAt' => '',
		'authorizedAt' => '',
		'cancelledAt' => '',
		'cancellableUntil' => '',
		'sefazStatus' => '',
		'sefazMessage' => '',
		'verificationCode' => '',
		'competenceDate' => '',
		'dpsNumber' => '',
		'remoteAttention' => '',
		'authorityHint' => '',
		'fixTarget' => '',
		'warnings' => [],
		'message' => '',
		'reasons' => [],
		'aiNcmAvailable' => false,
		'aiRetried' => false,
		'productsPushed' => false,
		'transient' => false,
		'failureCode' => '',
		'planLimit' => [],
		'scheduledAt' => 0,
		'emitAttempts' => 0,
		'pollAttempt' => 0,
		'stalled' => false,
		'stateChangedAt' => 0,
		'updatedAt' => 0,
	];

	/**
	 * @var array
	 */
	private $data;

	public function __construct( array $data = [] ) {
		$this->data = array_merge( self::DEFAULTS, array_intersect_key( $data, self::DEFAULTS ) );

		// The attention meta holds the late authorization when it is the only attention of the order (attention()).
		if ( $this->data['attention'] === self::ATTENTION_LATE_AUTHORIZATION ) {
			$this->data['attention'] = '';
			$this->data['twoValidInvoices'] = true;
		}
	}

	public function toArray(): array {
		return $this->data;
	}

	/**
	 * The 44 digits of an NF-e access key. It may come with the "NFe" prefix of the XML Id attribute ("NFe4126...");
	 * Correios, the order notes and the screens take the digits alone. See DocumentType::accessKey() for the NFS-e.
	 *
	 * @param mixed $value Access key as received.
	 */
	public static function accessKey( $value ): string {
		return DocumentType::nfe()->accessKey( $value );
	}

	/**
	 * Document of the invoice: the one SquidCore issued, or the one the emission was started for.
	 */
	public function documentType(): DocumentType {
		return DocumentType::from( $this->data['documentType'] );
	}

	/**
	 * The document of the invoice of the order: the one of the invoice holding the order (holdsDocumentType()),
	 * otherwise the one the store chose, which the next emission is for.
	 *
	 * @param DocumentType $configured Document the store issues now (InvoiceSettings::documentType()).
	 */
	public function documentTypeFor( DocumentType $configured ): DocumentType {
		return $this->holdsDocumentType() ? $this->documentType() : $configured;
	}

	/**
	 * The document the record tells about: the one of its last emission, whose state, message and pending items it
	 * keeps after the store changes the document it issues; before any emission (none yet, or one scheduled), the one
	 * the next emission is for (documentTypeFor()).
	 *
	 * @param DocumentType $configured Document the store issues now (InvoiceSettings::documentType()).
	 */
	public function shownDocumentType( DocumentType $configured ): DocumentType {
		return $this->is( '', self::SCHEDULED ) ? $this->documentTypeFor( $configured ) : $this->documentType();
	}

	/**
	 * Takes the document the store chose, unless an invoice of SquidCore holds the order.
	 *
	 * @param DocumentType $configured Document the store issues now (InvoiceSettings::documentType()).
	 */
	public function adoptDocumentType( DocumentType $configured ): self {
		return $this->setDocumentType( $this->documentTypeFor( $configured ) );
	}

	/**
	 * The document of an invoice of SquidCore the record takes (one of another document already holding the order).
	 */
	public function setDocumentType( DocumentType $document ): self {
		$this->data['documentType'] = $document->value();

		return $this;
	}

	/**
	 * Whether the document of the record stays, whatever the store issues now: an invoice of SquidCore holds the
	 * order (being processed, or authorized, the one authorized late included) or an emission is on its way. A
	 * rejected, denied or cancelled invoice holds nothing: the next one is of the document the store issues.
	 */
	public function holdsDocumentType(): bool {
		return $this->is( self::EMITTING ) || ( $this->id() !== '' && $this->is( self::PROCESSING, self::AUTHORIZED ) );
	}

	public function state(): string {
		return (string) $this->data['state'];
	}

	public function is( string ...$states ): bool {
		return in_array( $this->state(), $states, true );
	}

	/**
	 * Moves to a state. Leaving a state forgets what only made sense there (the message, the blocking reasons, why the
	 * emission failed).
	 */
	public function setState( string $state, string $message = '' ): self {
		if ( $state !== $this->state() ) {
			$this->data['stateChangedAt'] = time();
			$this->data['authorityHint'] = '';
			$this->data['fixTarget'] = '';
		}

		$this->data['state'] = $state;
		$this->data['message'] = $message;
		$this->data['transient'] = false;
		$this->data['failureCode'] = '';
		$this->data['planLimit'] = [];

		if ( $state !== self::BLOCKED ) {
			$this->data['reasons'] = [];
		}

		if ( $state !== self::PROCESSING ) {
			$this->data['stalled'] = false;
		}

		return $this->touch();
	}

	/**
	 * Applies an invoice of the SquidCore API and moves to the matching state.
	 *
	 * An NFS-e authorized after another invoice of the order took its place (attention LATE_AUTHORIZATION) keeps the
	 * status it had in SquidCore, but it is valid at the authority: it counts as authorized.
	 *
	 * @param array $invoice InvoiceView of the NF-e (id, status, numero, serie, chaveNfe, valorTotal, dataEmissao,
	 *                       cancelledAt, statusSefaz, mensagemSefaz, cancellableUntil, environment) or of the NFS-e
	 *                       (the same keys, with accessKey, authorityCode and authorityMessage in place of chaveNfe,
	 *                       statusSefaz and mensagemSefaz, plus documentType, dpsNumber, verificationCode,
	 *                       competenceDate and attention). A rejection of the NFS-e may bring `hint` and `target`
	 *                       (setFix()), which stay while the invoice and its state do.
	 */
	public function applyRemote( array $invoice ): self {
		$status = strtoupper( (string) ( $invoice['status'] ?? '' ) );
		$id = (string) ( $invoice['id'] ?? '' );

		// A new invoice (after an error or a cancellation) starts its own authorization and its own rejection.
		if ( $id !== '' && $id !== $this->id() ) {
			$this->data['authorizedAt'] = '';
			$this->data['authorityHint'] = '';
			$this->data['fixTarget'] = '';
		}

		if ( DocumentType::isValid( $invoice['documentType'] ?? null ) ) {
			$this->data['documentType'] = (string) $invoice['documentType'];
		}

		$this->data['id'] = $id !== '' ? $id : $this->id();
		$this->data['status'] = $status;
		$this->data['number'] = $this->text( $invoice['numero'] ?? '' );
		$this->data['series'] = $this->text( $invoice['serie'] ?? '' );
		$this->data['key'] = $this->documentType()->accessKey( $invoice['accessKey'] ?? ( $invoice['chaveNfe'] ?? '' ) );
		$this->data['environment'] = $this->text( $invoice['environment'] ?? '' );
		$this->data['total'] = (int) ( $invoice['valorTotal'] ?? 0 );
		$this->data['issuedAt'] = $this->text( $invoice['dataEmissao'] ?? '' );
		$this->data['cancelledAt'] = $this->text( $invoice['cancelledAt'] ?? '' );
		$this->data['cancellableUntil'] = $this->text( $invoice['cancellableUntil'] ?? '' );
		$this->data['sefazStatus'] = $this->text( $invoice['authorityCode'] ?? ( $invoice['statusSefaz'] ?? '' ) );
		$this->data['sefazMessage'] = $this->text( $invoice['authorityMessage'] ?? ( $invoice['mensagemSefaz'] ?? '' ) );
		$this->data['verificationCode'] = $this->text( $invoice['verificationCode'] ?? '' );
		$this->data['competenceDate'] = $this->text( $invoice['competenceDate'] ?? '' );
		$this->data['dpsNumber'] = $this->text( $invoice['dpsNumber'] ?? '' );
		$this->data['remoteAttention'] = $this->text( $invoice['attention'] ?? '' );

		$state = self::REMOTE_STATES[ $status ] ?? self::PROCESSING;

		if ( $state !== self::CANCELLED && $this->isLateAuthorization() ) {
			$state = self::AUTHORIZED;
		}

		// The authorization time of the tax authority when SquidCore sends it; otherwise the emission time stands in.
		$remote_authorized = $this->text( $invoice['authorizedAt'] ?? '' );
		if ( $state === self::AUTHORIZED && $remote_authorized !== '' ) {
			$this->data['authorizedAt'] = $remote_authorized;
		}
		if ( $state === self::AUTHORIZED && $this->data['authorizedAt'] === '' ) {
			$this->data['authorizedAt'] = $this->data['issuedAt'] !== '' ? $this->data['issuedAt'] : gmdate( 'c' );
		}

		$message = in_array( $state, [ self::ERROR, self::DENIED ], true ) ? $this->data['sefazMessage'] : '';
		$this->setState( $state, $message );

		if ( array_key_exists( 'hint', $invoice ) || array_key_exists( 'target', $invoice ) ) {
			$this->setFix( $this->text( $invoice['target'] ?? '' ), $this->text( $invoice['hint'] ?? '' ) );
		}

		return $this;
	}

	public function setBlocked( string $message, array $reasons, bool $aiNcmAvailable ): self {
		$this->setState( self::BLOCKED, $message );
		$this->data['reasons'] = array_values( array_map( [ $this, 'sanitizeReason' ], array_filter( $reasons, 'is_array' ) ) );
		$this->data['aiNcmAvailable'] = $aiNcmAvailable;

		return $this;
	}

	/**
	 * @param bool $transient Whether the same request may succeed later.
	 */
	public function setFailed( string $message, bool $transient = false ): self {
		$this->setState( self::FAILED, $message );
		$this->data['transient'] = $transient;

		return $this;
	}

	/**
	 * The emission failed because the invoice limit of the SquidCore plan was reached. Keeps what the 402 told (the
	 * metric, the limit and the use of the period) for the texts.
	 *
	 * @param array $denial Body of the 402 (EntitlementDeniedBody): metric, limit (null: no limit), used.
	 */
	public function setPlanLimitFailure( string $message, array $denial ): self {
		$this->setFailed( $message );
		$this->data['failureCode'] = self::FAILURE_PLAN_LIMIT;
		$this->data['planLimit'] = [
			'metric' => is_string( $denial['metric'] ?? null ) ? (string) preg_replace( '/[^A-Za-z0-9_]/', '', $denial['metric'] ) : '',
			'limit' => isset( $denial['limit'] ) && is_numeric( $denial['limit'] ) ? (int) $denial['limit'] : null,
			'used' => isset( $denial['used'] ) && is_numeric( $denial['used'] ) ? (int) $denial['used'] : null,
		];

		return $this;
	}

	/**
	 * The emission failed because SquidCore refused every invoice of the account (FAILURE_ACCOUNT).
	 */
	public function setAccountFailure( string $message ): self {
		$this->setFailed( $message );
		$this->data['failureCode'] = self::FAILURE_ACCOUNT;

		return $this;
	}

	public function setScheduled( int $timestamp ): self {
		$this->setState( self::SCHEDULED );
		$this->data['scheduledAt'] = $timestamp;

		return $this;
	}

	public function message(): string {
		return (string) $this->data['message'];
	}

	/**
	 * @return array[] Blocking reasons (NfeBlockingReason) of the last attempt.
	 */
	public function reasons(): array {
		return (array) $this->data['reasons'];
	}

	/**
	 * Whether SquidCore can fill the missing NCM of the blocking reasons with AI.
	 */
	public function hasAiFillableReasons(): bool {
		foreach ( $this->reasons() as $reason ) {
			if ( ! empty( $reason['aiFillable'] ) ) {
				return true;
			}
		}

		return false;
	}

	public function aiNcmAvailable(): bool {
		return (bool) $this->data['aiNcmAvailable'];
	}

	public function aiRetried(): bool {
		return (bool) $this->data['aiRetried'];
	}

	public function setAiRetried( bool $retried ): self {
		$this->data['aiRetried'] = $retried;

		return $this;
	}

	/**
	 * Whether the last attempt came right after sending again the products of the blocking reasons.
	 */
	public function productsPushed(): bool {
		return (bool) $this->data['productsPushed'];
	}

	public function setProductsPushed( bool $pushed ): self {
		$this->data['productsPushed'] = $pushed;

		return $this;
	}

	public function isTransientFailure(): bool {
		return $this->is( self::FAILED ) && (bool) $this->data['transient'];
	}

	/**
	 * Why the emission failed (FAILURE_PLAN_LIMIT, FAILURE_ACCOUNT), blank for any other failure and outside the
	 * failed state.
	 */
	public function failureCode(): string {
		return $this->is( self::FAILED ) ? (string) $this->data['failureCode'] : '';
	}

	public function isPlanLimitFailure(): bool {
		return $this->failureCode() === self::FAILURE_PLAN_LIMIT;
	}

	public function isAccountFailure(): bool {
		return $this->failureCode() === self::FAILURE_ACCOUNT;
	}

	/**
	 * What the 402 of the plan limit told, empty unless the emission failed for it.
	 *
	 * @return array{metric: string, limit: int|null, used: int|null}|array{}
	 */
	public function planLimit(): array {
		return $this->isPlanLimitFailure() && is_array( $this->data['planLimit'] ) ? $this->data['planLimit'] : [];
	}

	/**
	 * What the store owner has to do about the invoice, in one reason: the one of the order (cancelled, refunded,
	 * pre-posting...), otherwise the two valid NFS-e of the order; blank when none. See attentions() for both.
	 */
	public function attention(): string {
		if ( $this->data['attention'] !== '' ) {
			return (string) $this->data['attention'];
		}

		return $this->hasTwoValidInvoices() ? self::ATTENTION_LATE_AUTHORIZATION : '';
	}

	/**
	 * Every reason the store owner has to look at the invoice: the one of the order, then the two valid NFS-e.
	 *
	 * @return string[]
	 */
	public function attentions(): array {
		return array_values( array_filter( [
			(string) $this->data['attention'],
			$this->hasTwoValidInvoices() ? self::ATTENTION_LATE_AUTHORIZATION : '',
		] ) );
	}

	/**
	 * The attention of the order (cancelled, refunded, partially refunded, a pre-posting with the cancelled invoice);
	 * blank drops it. The two valid NFS-e have a flag of their own (setTwoValidInvoices()).
	 */
	public function setAttention( string $reason ): self {
		$this->data['attention'] = $reason;

		return $this->touch();
	}

	/**
	 * Whether two NFS-e of the order are valid at the authority (one authorized late), so one has to be cancelled.
	 */
	public function hasTwoValidInvoices(): bool {
		return (bool) $this->data['twoValidInvoices'];
	}

	public function setTwoValidInvoices( bool $twoValid ): self {
		$this->data['twoValidInvoices'] = $twoValid;

		return $this->touch();
	}

	/**
	 * Attention to raise once the invoice is authorized: the order was cancelled or refunded while it was issued.
	 */
	public function pendingAttention(): string {
		return (string) $this->data['pendingAttention'];
	}

	public function setPendingAttention( string $reason ): self {
		$this->data['pendingAttention'] = $reason;

		return $this;
	}

	public function id(): string {
		return (string) $this->data['id'];
	}

	public function number(): string {
		return (string) $this->data['number'];
	}

	public function series(): string {
		return (string) $this->data['series'];
	}

	public function key(): string {
		// Records saved before the key was normalized may still hold the "NFe" prefix.
		return $this->documentType()->accessKey( $this->data['key'] );
	}

	public function environment(): string {
		return (string) $this->data['environment'];
	}

	/**
	 * Amount of the invoice in cents, as SquidCore told it (the NFS-e: the amount left after the refunds); 0 when
	 * unknown.
	 */
	public function total(): int {
		return (int) $this->data['total'];
	}

	/**
	 * Code of the last answer of the authority (SEFAZ status, or the official rule of an NFS-e rejection, e.g.
	 * "E0207"), blank when none.
	 */
	public function authorityCode(): string {
		return (string) $this->data['sefazStatus'];
	}

	/**
	 * Message of the last answer of the authority, as SquidCore wrote it; blank when none.
	 */
	public function authorityMessage(): string {
		return (string) $this->data['sefazMessage'];
	}

	/**
	 * Verification code of an authorized NFS-e; blank for the NF-e, and when it only repeats the access key.
	 */
	public function verificationCode(): string {
		return $this->documentType()->verificationCode( $this->data['verificationCode'], $this->key() );
	}

	/**
	 * Date of competence of the NFS-e (YYYY-MM-DD); blank for the NF-e.
	 */
	public function competenceDate(): string {
		return (string) $this->data['competenceDate'];
	}

	/**
	 * How SquidCore says to fix the rejection of the NFS-e ("Confira o CPF ou CNPJ no cadastro do cliente..."); blank
	 * when it told none.
	 */
	public function authorityHint(): string {
		return (string) $this->data['authorityHint'];
	}

	/**
	 * The hint to tell after the message of the rejection; blank when there is none, or when the message already ends
	 * with it: SquidCore writes the rejection of an NFS-e of the order ending in its hint ("... Confira o CPF ou CNPJ
	 * no pedido e emita de novo."). Compared without the spaces and the punctuation at the end.
	 */
	public function authorityHintAfterMessage(): string {
		$hint = $this->authorityHint();
		$tail = $this->endingText( $hint );

		if ( $tail === '' ) {
			return '';
		}

		return substr( $this->endingText( $this->message() ), -strlen( $tail ) ) === $tail ? '' : $hint;
	}

	/**
	 * Where the store owner fixes what kept the NFS-e from going out (NfseFixAdvice::TARGET_*); blank when unknown.
	 */
	public function fixTarget(): string {
		return (string) $this->data['fixTarget'];
	}

	/**
	 * How and where to fix what kept the NFS-e from going out, as SquidCore told it; kept until the state changes.
	 *
	 * @param string $target Where it is fixed (NfseFixAdvice::TARGET_*).
	 * @param string $hint   How, in the words of SquidCore.
	 */
	public function setFix( string $target, string $hint = '' ): self {
		$this->data['fixTarget'] = sanitize_key( $target );
		$this->data['authorityHint'] = sanitize_text_field( $hint );

		return $this;
	}

	/**
	 * Whether SquidCore told the NFS-e was authorized after another invoice of the order took its place, so the
	 * order has two valid invoices.
	 */
	public function isLateAuthorization(): bool {
		return $this->data['remoteAttention'] === self::REMOTE_LATE_AUTHORIZATION;
	}

	/**
	 * What SquidCore warned about the last emission (the invoice went out anyway), as texts.
	 *
	 * @return string[]
	 */
	public function warnings(): array {
		return array_values( array_filter( (array) $this->data['warnings'], 'is_string' ) );
	}

	/**
	 * @param array $warnings Warnings of the emission: texts (NF-e) or {code, path, target, message} (NFS-e).
	 */
	public function setWarnings( array $warnings ): self {
		$texts = [];

		foreach ( $warnings as $warning ) {
			$text = is_array( $warning ) ? ( $warning['message'] ?? '' ) : $warning;
			$text = is_scalar( $text ) ? sanitize_text_field( (string) $text ) : '';

			if ( $text !== '' ) {
				$texts[] = $text;
			}
		}

		$this->data['warnings'] = array_values( array_unique( $texts ) );

		return $this;
	}

	/**
	 * The rejection of SEFAZ the store owner can fix (e.g. a number another system already used), read from the last
	 * answer of SquidCore. Null unless the NF-e was rejected or denied with one of the known causes.
	 */
	public function rejection(): ?SefazRejection {
		if ( ! $this->is( self::ERROR, self::DENIED ) || ! $this->documentType()->isNfe() ) {
			return null;
		}

		return SefazRejection::classify( (string) $this->data['sefazStatus'], (string) $this->data['sefazMessage'] );
	}

	public function authorizedAt(): string {
		return (string) $this->data['authorizedAt'];
	}

	public function scheduledAt(): int {
		return (int) $this->data['scheduledAt'];
	}

	public function emitAttempts(): int {
		return (int) $this->data['emitAttempts'];
	}

	public function countEmitAttempt(): self {
		$this->data['emitAttempts'] = $this->emitAttempts() + 1;

		return $this;
	}

	public function resetEmitAttempts(): self {
		$this->data['emitAttempts'] = 0;

		return $this;
	}

	public function pollAttempt(): int {
		return (int) $this->data['pollAttempt'];
	}

	public function setPollAttempt( int $attempt ): self {
		$this->data['pollAttempt'] = max( 0, $attempt );

		return $this;
	}

	public function isStalled(): bool {
		return (bool) $this->data['stalled'];
	}

	public function setStalled( bool $stalled ): self {
		$this->data['stalled'] = $stalled;

		return $this->touch();
	}

	/**
	 * Whether an emission is running, or was interrupted long enough ago to start again.
	 */
	public function isEmittingStale( int $now ): bool {
		return $this->is( self::EMITTING ) && $now - (int) $this->data['stateChangedAt'] > self::EMITTING_STALE_AFTER;
	}

	/**
	 * Last moment to cancel the invoice: the deadline given by SquidCore, otherwise (NF-e) 24 hours after the
	 * authorization. An NFS-e without a deadline has the window of a municipality SquidCore does not know: SquidCore
	 * decides on the cancellation.
	 *
	 * @return int|null Unix time, null when the invoice is not authorized or the deadline is unknown.
	 */
	public function cancelDeadline(): ?int {
		if ( ! $this->is( self::AUTHORIZED ) ) {
			return null;
		}

		$until = strtotime( (string) $this->data['cancellableUntil'] );

		if ( $until ) {
			return $until;
		}

		if ( $this->documentType()->isNfse() ) {
			return null;
		}

		$authorized = strtotime( $this->authorizedAt() );

		return $authorized ? $authorized + self::CANCEL_WINDOW_HOURS * HOUR_IN_SECONDS : null;
	}

	public function canCancel( int $now ): bool {
		if ( ! $this->is( self::AUTHORIZED ) ) {
			return false;
		}

		$deadline = $this->cancelDeadline();

		if ( $deadline === null ) {
			return $this->documentType()->isNfse();
		}

		return $now < $deadline;
	}

	/**
	 * Whether a new emission may start now: never started, or ended without an active invoice.
	 */
	public function canEmit( int $now ): bool {
		return $this->is( '', self::SCHEDULED, self::BLOCKED, self::ERROR, self::DENIED, self::FAILED, self::CANCELLED, self::SKIPPED )
			|| $this->isEmittingStale( $now );
	}

	/**
	 * Whether the store owner may leave the order without an invoice of SquidCore ("Ignore"): the invoice waits for
	 * them (InvoiceService::STATES_NEEDING_ACTION) and has no attention, which tells of an authorized invoice still to
	 * cancel or return.
	 */
	public function canIgnore(): bool {
		return $this->is( ...InvoiceService::STATES_NEEDING_ACTION ) && $this->attention() === '';
	}

	/**
	 * Unix time the invoice moved to its state; the last change of the record when that moment was not kept, 0 when
	 * neither is known.
	 */
	public function stateChangedAt(): int {
		$changed = (int) $this->data['stateChangedAt'];

		return $changed > 0 ? $changed : (int) $this->data['updatedAt'];
	}

	/**
	 * Whether SquidCore may have news about the invoice: it has an invoice there, or the emission is on its way or
	 * failed (the request may have gone through without its answer).
	 */
	public function canRefresh(): bool {
		return $this->id() !== '' || $this->is( self::PROCESSING, self::FAILED );
	}

	private function touch(): self {
		$this->data['updatedAt'] = time();

		return $this;
	}

	/**
	 * @param mixed $value Field of the answer of SquidCore.
	 */
	private function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A text as its ending is compared: the spaces collapsed, without the spaces and the punctuation at the end.
	 */
	private function endingText( string $text ): string {
		return rtrim( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), ' .!?;:' );
	}

	/**
	 * Keeps only the known fields of a blocking reason (NfeBlockingReason), as plain text. Any code is accepted:
	 * the message comes ready from SquidCore.
	 */
	private function sanitizeReason( array $reason ): array {
		$clean = [
			'code' => sanitize_text_field( (string) ( $reason['code'] ?? '' ) ),
			'target' => sanitize_key( (string) ( $reason['target'] ?? '' ) ),
			'message' => sanitize_text_field( (string) ( $reason['message'] ?? '' ) ),
			'aiFillable' => ! empty( $reason['aiFillable'] ),
		];

		if ( isset( $reason['entityLabel'] ) ) {
			$clean['entityLabel'] = sanitize_text_field( (string) $reason['entityLabel'] );
		}

		if ( isset( $reason['wcProductId'] ) ) {
			$clean['wcProductId'] = (int) $reason['wcProductId'];
		}

		// SquidCore writes the text of every code, the new ones included; the code is shown only when it does not.
		if ( $clean['message'] === '' ) {
			/* translators: %s: code of the pending item, e.g. "woo_order.item_zero_price". */
			$clean['message'] = sprintf( __( 'SquidCore reported a pending item (%s). Check the order in SquidCore.', 'infixs-squidcore-erp' ), $clean['code'] !== '' ? $clean['code'] : '?' );
		}

		return $clean;
	}
}
