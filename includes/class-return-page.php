<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MXP_SLP_Return_Page {

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_shortcode( 'slp_return_page', [ $this, 'render_shortcode' ] );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	public function register_routes(): void {
		register_rest_route( 'mxp-cf7-slp/v1', '/order-status', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'handle_order_status' ],
			'permission_callback' => '__return_true',
			'args'                => [
				'token' => [ 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
			],
		] );

		register_rest_route( 'mxp-cf7-slp/v1', '/retry-payment', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle_retry' ],
			'permission_callback' => '__return_true',
			'args'                => [
				'token' => [ 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ],
			],
		] );
	}

	public function render_shortcode(): string {
		wp_enqueue_script(
			'mxp-cf7-slp-return-page',
			MXP_SLP_PLUGIN_URL . '/assets/js/return-page.js',
			[],
			MXP_SLP_VERSION,
			[ 'in_footer' => true ]
		);

		wp_localize_script( 'mxp-cf7-slp-return-page', 'slpReturnPage', [
			'apiRoot' => esc_url_raw( rest_url() ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
		] );

		wp_enqueue_style( 'mxp-cf7-slp-frontend', MXP_SLP_PLUGIN_URL . '/assets/css/frontend.css', [], MXP_SLP_VERSION );

		return '<div class="slp-return-page" id="slp-return-page"><div class="slp-loading">載入中...</div></div>';
	}

	public function handle_order_status( \WP_REST_Request $request ): \WP_REST_Response {
		$token = (string) $request->get_param( 'token' );
		if ( ! MXP_SLP_Security::is_valid_order_token( $token ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$rate_key = ( $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1' ) . ':order-status:' . $token;
		if ( ! MXP_SLP_Security::check_rate_limit( $rate_key, 30, 60 ) ) {
			return new \WP_REST_Response( [ 'error' => 'rate_limited' ], 429 );
		}

		$order_id = MXP_SLP_Order::find_by_token( $token );
		if ( ! $order_id ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$status = get_post_meta( $order_id, '_slp_status', true );
		$trade_order_id = get_post_meta( $order_id, '_slp_trade_order_id', true );

		// SDK 交易以 trade webhook 為準；導轉交易可主動查詢 session 補足 webhook 延遲。
		if ( in_array( $status, [ 'CREATED', 'PENDING' ], true ) && ! $trade_order_id ) {
			$session_id = get_post_meta( $order_id, '_slp_session_id', true );
			$api = MXP_SLP_API::get_instance();
			$session = $session_id && $api->has_credentials() ? $api->query_session( $session_id ) : false;

			if ( $session ) {
				$slp_status = $session['status'] ?? '';
				$details = $session['paymentDetails'][0] ?? [];

				if ( $details ) {
					if ( ! empty( $details['tradeOrderId'] ) ) {
						$trade_order_id = sanitize_text_field( $details['tradeOrderId'] );
						update_post_meta( $order_id, '_slp_trade_order_id', $trade_order_id );
					}
					if ( ! empty( $details['paymentMethod'] ) ) {
						update_post_meta( $order_id, '_slp_payment_method', sanitize_text_field( $details['paymentMethod'] ) );
					}
				}

				if ( 'SUCCEEDED' === $slp_status ) {
					MXP_SLP_Order::update_status( $order_id, 'SUCCEEDED' );
					$status = 'SUCCEEDED';
					MXP_SLP_Mail_Handler::send_payment_confirmation( $token );
				} elseif ( 'EXPIRED' === $slp_status ) {
					MXP_SLP_Order::update_status( $order_id, 'EXPIRED' );
					$status = 'EXPIRED';
				} elseif ( 'PENDING' === $slp_status ) {
					MXP_SLP_Order::update_status( $order_id, 'PENDING' );
					$status = 'PENDING';
				}
			}
		}

		$amount = (int) get_post_meta( $order_id, '_slp_amount', true );
		$email  = '';
		$posted = get_post_meta( $order_id, '_slp_posted_data', true );
		if ( is_array( $posted ) ) {
			$mapping = MXP_SLP_Request_Builder::auto_detect_mapping( 0, $posted );
			$email = $mapping['email'] ?? '';
		}

		$response = [
			'status'                => $status,
			'amount'                => $amount,
			'currency'              => 'TWD',
			'form_title'            => get_the_title( (int) get_post_meta( $order_id, '_slp_form_id', true ) ) ?: '',
			'order_number'          => get_the_title( $order_id ),
			'customer_email_masked' => $email ? self::mask_email( $email ) : '',
			'payment_method'        => MXP_SLP_Request_Builder::get_method_label( get_post_meta( $order_id, '_slp_payment_method', true ) ?: '' ),
			'virtual_account'       => null,
			'referer_url'           => get_post_meta( $order_id, '_slp_referer_url', true ) ?: '',
			'error_message'         => get_post_meta( $order_id, '_slp_error_msg', true ) ?: '',
		];

		$payment_method = get_post_meta( $order_id, '_slp_payment_method', true );
		$trade_order_id = get_post_meta( $order_id, '_slp_trade_order_id', true );
		if ( 'VirtualAccount' === $payment_method && $trade_order_id && in_array( $status, [ 'CREATED', 'PENDING' ], true ) ) {
			$trade = MXP_SLP_API::get_instance()->query_payment( $trade_order_id );
			if ( $trade && ! empty( $trade['payment']['virtualAccount'] ) ) {
				$va = $trade['payment']['virtualAccount'];
				$response['virtual_account'] = [
					'bank_code'      => $va['recipientBankCode'] ?? '',
					'account_number' => $va['recipientAccountNum'] ?? '',
					'due_date'       => $va['dueDate'] ?? '',
					'due_date_desc'  => $va['dueDateDesc'] ?? '',
				];
			}
		}

		return new \WP_REST_Response( $response, 200 );
	}

	public function handle_retry( \WP_REST_Request $request ): \WP_REST_Response {
		$token = (string) $request->get_param( 'token' );
		if ( ! MXP_SLP_Security::is_valid_order_token( $token ) ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$rate_key = ( $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1' ) . ':retry-payment:' . $token;
		if ( ! MXP_SLP_Security::check_rate_limit( $rate_key, 5, 300 ) ) {
			return new \WP_REST_Response( [ 'error' => 'rate_limited' ], 429 );
		}

		$order_id = MXP_SLP_Order::find_by_token( $token );
		if ( ! $order_id ) {
			return new \WP_REST_Response( [ 'error' => 'not_found' ], 404 );
		}

		$lock_key = 'retry-payment:' . $order_id;
		$lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 45 );
		if ( false === $lock_token ) {
			return new \WP_REST_Response( [ 'error' => 'retry_in_progress' ], 409 );
		}

		try {
			$status = get_post_meta( $order_id, '_slp_status', true );
			if ( ! in_array( $status, [ 'EXPIRED', 'FAILED' ], true ) ) {
				return new \WP_REST_Response( [ 'error' => 'invalid_status' ], 409 );
			}

			$retry_count = (int) get_post_meta( $order_id, '_slp_retry_count', true );
			if ( $retry_count >= 3 ) {
				return new \WP_REST_Response( [ 'error' => 'max_retries' ], 400 );
			}

			$form_id     = (int) get_post_meta( $order_id, '_slp_form_id', true );
			$posted_data = get_post_meta( $order_id, '_slp_posted_data', true );
			$amount      = (int) get_post_meta( $order_id, '_slp_amount', true );
			if ( ! $form_id || ! is_array( $posted_data ) || ! MXP_SLP_Security::validate_amount( $amount ) ) {
				return new \WP_REST_Response( [ 'error' => 'invalid_order_data' ], 400 );
			}

			$api = MXP_SLP_API::get_instance();
			if ( ! $api->has_credentials() ) {
				return new \WP_REST_Response( [ 'error' => 'payment_not_configured' ], 503 );
			}

			$new_token = MXP_SLP_Security::generate_order_token();
			$return_page = get_page_by_path( 'slp-payment-return' );
			$return_url = $return_page
				? add_query_arg( 'token', $new_token, get_permalink( $return_page ) )
				: home_url( '/?slp_return=1&token=' . $new_token );

			$new_order_id = MXP_SLP_Order::create( [
				'token'           => $new_token,
				'session_id'      => '',
				'reference_id'    => $new_token,
				'form_id'         => $form_id,
				'posted_data'     => $posted_data,
				'amount'          => $amount,
				'currency'        => 'TWD',
				'status'          => 'CREATED',
				'mail_sent'       => false,
				'retry_count'     => 0,
				'parent_order_id' => $order_id,
				'referer_url'     => get_post_meta( $order_id, '_slp_referer_url', true ),
				'amount_source'   => get_post_meta( $order_id, '_slp_amount_source', true ),
				'amount_field'    => get_post_meta( $order_id, '_slp_amount_field', true ),
			] );
			if ( ! $new_order_id ) {
				return new \WP_REST_Response( [ 'error' => 'order_create_failed' ], 500 );
			}

			update_post_meta( $order_id, '_slp_retry_count', $retry_count + 1 );
			$request_body = MXP_SLP_Request_Builder::build_session_request( $form_id, $posted_data, $new_token, $return_url, $amount );
			$result = $api->create_session( $request_body );

			if ( ! $result || empty( $result['sessionId'] ) || empty( $result['sessionUrl'] ) ) {
				MXP_SLP_Order::update_status( $new_order_id, 'FAILED' );
				update_post_meta( $new_order_id, '_slp_error_code', 'RETRY_SESSION_CREATE_FAILED' );
				return new \WP_REST_Response( [ 'error' => 'api_failed' ], 502 );
			}

			update_post_meta( $new_order_id, '_slp_session_id', sanitize_text_field( $result['sessionId'] ) );

			return new \WP_REST_Response( [
				'session_url' => esc_url_raw( $result['sessionUrl'] ),
				'new_token'   => $new_token,
			], 200 );
		} finally {
			MXP_SLP_Security::release_lock( $lock_key, $lock_token );
		}
	}

	private static function mask_email( string $email ): string {
		$parts = explode( '@', $email );
		if ( count( $parts ) !== 2 ) {
			return '***';
		}
		$local = $parts[0];
		$masked = substr( $local, 0, 1 ) . str_repeat( '*', max( 1, strlen( $local ) - 2 ) ) . substr( $local, -1 );
		return $masked . '@' . $parts[1];
	}
}

MXP_SLP_Return_Page::get_instance();
