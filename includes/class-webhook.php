<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MXP_SLP_Webhook {

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		register_rest_route( 'mxp-cf7-slp/v1', '/webhook', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle' ],
			'permission_callback' => '__return_true',
		] );
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$body      = $request->get_body();
		$timestamp = $request->get_header( 'timestamp' );
		$sign      = $request->get_header( 'sign' );

		if ( strlen( $body ) > 1048576 ) {
			return new \WP_REST_Response( [ 'error' => 'payload too large' ], 413 );
		}
		if ( ! $timestamp || ! $sign ) {
			return new \WP_REST_Response( [ 'error' => 'missing signature' ], 401 );
		}
		if ( ! $this->verify_signature( $body, $timestamp, $sign ) ) {
			if ( WP_DEBUG ) {
				error_log( '[MXP_SLP] Webhook signature verification failed from ' . ( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
			}
			return new \WP_REST_Response( [ 'error' => 'invalid signature' ], 401 );
		}

		$ts_seconds = intval( $timestamp ) / 1000;
		if ( abs( time() - $ts_seconds ) > 300 ) {
			return new \WP_REST_Response( [ 'error' => 'timestamp expired' ], 401 );
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || empty( $data['id'] ) || empty( $data['type'] ) ) {
			return new \WP_REST_Response( [ 'error' => 'invalid payload' ], 400 );
		}

		$event_id = (string) $data['id'];
		$event_key = '_slp_evt_' . substr( md5( $event_id ), 0, 16 );
		if ( get_option( $event_key ) ) {
			return new \WP_REST_Response( [ 'status' => 'already_processed' ], 200 );
		}

		$lock_key = 'webhook:' . $event_id;
		$lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 60 );
		if ( false === $lock_token ) {
			return new \WP_REST_Response( [ 'error' => 'event in progress' ], 503 );
		}

		try {
			if ( get_option( $event_key ) ) {
				return new \WP_REST_Response( [ 'status' => 'already_processed' ], 200 );
			}

			$result = $this->route_event( (string) $data['type'], (array) ( $data['data'] ?? [] ) );
			if ( 'retry' === $result ) {
				return new \WP_REST_Response( [ 'error' => 'temporary processing failure' ], 503 );
			}

			add_option( $event_key, time(), '', false );
			update_option( '_slp_webhook_last_received', [
				'time'  => time(),
				'event' => $data['type'],
			], false );

			return new \WP_REST_Response( [ 'status' => $result ], 200 );
		} finally {
			MXP_SLP_Security::release_lock( $lock_key, $lock_token );
		}
	}

	private function verify_signature( string $body, string $timestamp, string $sign ): bool {
		$sign_key = MXP_SLP_API::get_instance()->get_sign_key();
		if ( empty( $sign_key ) ) {
			return false;
		}

		$payload  = $timestamp . '.' . $body;
		$expected = hash_hmac( 'sha256', $payload, $sign_key );

		return hash_equals( $expected, $sign );
	}

	private function route_event( string $type, array $event_data ): string {
		return match ( $type ) {
			'session.succeeded'      => $this->handle_session_succeeded( $event_data ),
			'session.expired'        => $this->handle_session_expired( $event_data ),
			'trade.succeeded'        => $this->handle_trade_succeeded( $event_data ),
			'trade.failed'           => $this->handle_trade_failed( $event_data ),
			'trade.refund.succeeded' => $this->handle_refund_succeeded( $event_data ),
			default                  => $this->handle_unknown( $type ),
		};
	}

	private function handle_session_succeeded( array $data ): string {
		$session_id = sanitize_text_field( $data['sessionId'] ?? '' );
		if ( ! $session_id ) {
			return 'ignored';
		}

		$order_id = MXP_SLP_Order::find_by_session_id( $session_id );
		if ( ! $order_id ) {
			return 'retry';
		}

		$previous_status = get_post_meta( $order_id, '_slp_status', true );
		$transitioned = MXP_SLP_Order::update_status( $order_id, 'SUCCEEDED' );

		$payment_details = $data['paymentDetails'][0] ?? [];
		if ( $payment_details ) {
			update_post_meta( $order_id, '_slp_trade_order_id', sanitize_text_field( $payment_details['tradeOrderId'] ?? '' ) );
			update_post_meta( $order_id, '_slp_payment_method', sanitize_text_field( $payment_details['paymentMethod'] ?? '' ) );
		}

		if ( $transitioned && 'SUCCEEDED' === get_post_meta( $order_id, '_slp_status', true ) && 'SUCCEEDED' !== $previous_status ) {
			$token = get_post_meta( $order_id, '_slp_token', true );
			register_shutdown_function( static function() use ( $token ) {
				MXP_SLP_Mail_Handler::send_payment_confirmation( $token );
			} );
		}

		return 'processed';
	}

	private function handle_session_expired( array $data ): string {
		$session_id = sanitize_text_field( $data['sessionId'] ?? '' );
		if ( ! $session_id ) {
			return 'ignored';
		}

		$order_id = MXP_SLP_Order::find_by_session_id( $session_id );
		if ( ! $order_id ) {
			return 'retry';
		}

		MXP_SLP_Order::update_status( $order_id, 'EXPIRED' );
		return 'processed';
	}

	private function handle_trade_succeeded( array $data ): string {
		$trade_order_id = sanitize_text_field( $data['tradeOrderId'] ?? '' );
		$reference_id = sanitize_text_field( $data['order']['referenceOrderId'] ?? ( $data['referenceOrderId'] ?? '' ) );
		if ( ! $trade_order_id || ! $reference_id ) {
			return 'ignored';
		}

		$order_id = MXP_SLP_Order::find_by_token( $reference_id );
		if ( ! $order_id ) {
			return 'retry';
		}

		$previous_status = get_post_meta( $order_id, '_slp_status', true );
		$transitioned = MXP_SLP_Order::update_status( $order_id, 'SUCCEEDED' );
		update_post_meta( $order_id, '_slp_trade_order_id', $trade_order_id );
		update_post_meta( $order_id, '_slp_payment_method', sanitize_text_field( $data['payment']['paymentMethod'] ?? '' ) );

		if ( $transitioned && 'SUCCEEDED' === get_post_meta( $order_id, '_slp_status', true ) && 'SUCCEEDED' !== $previous_status ) {
			$token = get_post_meta( $order_id, '_slp_token', true );
			register_shutdown_function( static function() use ( $token ) {
				MXP_SLP_Mail_Handler::send_payment_confirmation( $token );
			} );
		}

		return 'processed';
	}

	private function handle_trade_failed( array $data ): string {
		$reference_id = sanitize_text_field( $data['order']['referenceOrderId'] ?? ( $data['referenceOrderId'] ?? '' ) );
		if ( ! $reference_id ) {
			return 'ignored';
		}

		$order_id = MXP_SLP_Order::find_by_token( $reference_id );
		if ( ! $order_id ) {
			return 'retry';
		}

		if ( MXP_SLP_Order::update_status( $order_id, 'FAILED' ) ) {
			update_post_meta( $order_id, '_slp_error_code', sanitize_text_field( $data['paymentMsg']['code'] ?? '' ) );
			update_post_meta( $order_id, '_slp_error_msg', sanitize_text_field( $data['paymentMsg']['msg'] ?? '' ) );
		}

		return 'processed';
	}

	private function handle_refund_succeeded( array $data ): string {
		$trade_order_id = sanitize_text_field( $data['tradeOrderId'] ?? '' );
		if ( ! $trade_order_id ) {
			return 'ignored';
		}

		$order_id = MXP_SLP_Order::find_by_trade_order_id( $trade_order_id );
		if ( ! $order_id ) {
			return 'retry';
		}

		$lock_key = 'refund:' . $order_id;
		$lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 60 );
		if ( false === $lock_token ) {
			return 'retry';
		}

		try {
			$refund_order_id = sanitize_text_field( $data['refundOrderId'] ?? '' );
			$processed_refunds = (array) get_post_meta( $order_id, '_slp_processed_refund_ids', true );
			if ( $refund_order_id && in_array( $refund_order_id, $processed_refunds, true ) ) {
				return 'processed';
			}

			$refund_cents = absint( $data['amount']['value'] ?? 0 );
			$refund_amount = $refund_cents > 0
				? intdiv( $refund_cents, 100 )
				: (int) get_post_meta( $order_id, '_slp_pending_refund_amount', true );
			if ( $refund_amount <= 0 ) {
				return 'retry';
			}

			$status = get_post_meta( $order_id, '_slp_status', true );
			if ( in_array( $status, [ 'SUCCEEDED', 'PARTIALLY_REFUNDED' ], true ) ) {
				MXP_SLP_Order::update_status( $order_id, 'REFUND_PENDING' );
			}

			$order_amount = (int) get_post_meta( $order_id, '_slp_amount', true );
			$refunded_amount = (int) get_post_meta( $order_id, '_slp_refunded_amount', true );
			$new_refunded_amount = min( $order_amount, $refunded_amount + $refund_amount );
			$new_status = $new_refunded_amount >= $order_amount ? 'REFUNDED' : 'PARTIALLY_REFUNDED';

			if ( ! MXP_SLP_Order::update_status( $order_id, $new_status ) ) {
				return 'retry';
			}
			update_post_meta( $order_id, '_slp_refunded_amount', $new_refunded_amount );
			update_post_meta( $order_id, '_slp_refunded_at', time() );
			update_post_meta( $order_id, '_slp_refund_order_id', $refund_order_id );
			if ( $refund_order_id ) {
				$processed_refunds[] = $refund_order_id;
				update_post_meta( $order_id, '_slp_processed_refund_ids', array_values( array_unique( $processed_refunds ) ) );
			}
			delete_post_meta( $order_id, '_slp_pending_refund_amount' );
			delete_post_meta( $order_id, '_slp_pending_refund_order_id' );
			delete_post_meta( $order_id, '_slp_pre_refund_status' );

			return 'processed';
		} finally {
			MXP_SLP_Security::release_lock( $lock_key, $lock_token );
		}
	}

	private function handle_unknown( string $type ): string {
		if ( WP_DEBUG ) {
			error_log( '[MXP_SLP] Unknown webhook event type: ' . $type );
		}
		return 'ignored';
	}
}

MXP_SLP_Webhook::get_instance();
