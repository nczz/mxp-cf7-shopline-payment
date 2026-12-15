<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wpcf7_before_send_mail', 'mxp_slp_handle_before_send_mail', 10, 3 );

function mxp_slp_handle_before_send_mail( $contact_form, &$abort, $submission ): void {
	// 檢查是否為付款表單
	$tags = $contact_form->scan_form_tags( [ 'type' => 'shopline_payment' ] );
	if ( empty( $tags ) ) {
		return;
	}

	$form_id = $contact_form->id();
	$settings = MXP_SLP_Request_Builder::get_form_settings( $form_id );

	if ( empty( $settings['enabled'] ) ) {
		return;
	}

	$posted_data = $submission->get_posted_data();
	$amount_data = MXP_SLP_Request_Builder::resolve_amount( $posted_data, $settings );

	// 顧客自填金額只有在表單明確允許時，空白或 0 才走一般 CF7 送出流程。
	if ( 'user_input' === $settings['amount_mode'] && $settings['allow_unpaid_submission'] ) {
		$raw = $posted_data['slp_amount'] ?? ( $posted_data['_slp_amount'] ?? '' );
		if ( '' === trim( (string) $raw ) || 0 === absint( $raw ) ) {
			return;
		}
	}

	if ( $amount_data['error'] ) {
		$abort = true;
		$submission->set_status( 'validation_failed' );
		$submission->set_response( $amount_data['error'] );
		return;
	}
	$amount = $amount_data['amount'];

	// Rate limit
	$ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
	if ( ! MXP_SLP_Security::check_rate_limit( $ip ) ) {
		$abort = true;
		$submission->set_status( 'validation_failed' );
		$submission->set_response( __( '請求過於頻繁，請稍後再試', 'mxp-cf7-slp' ) );
		return;
	}

	// 欄位驗證
	$validation_error = MXP_SLP_Request_Builder::validate_required_fields( $posted_data, $settings );
	if ( $validation_error ) {
		$abort = true;
		$submission->set_status( 'validation_failed' );
		$submission->set_response( $validation_error['message'] );
		return;
	}

	$token = MXP_SLP_Security::generate_order_token();
	$return_page = get_page_by_path( 'slp-payment-return' );
	$return_url = $return_page
		? add_query_arg( 'token', $token, get_permalink( $return_page ) )
		: home_url( '/?slp_return=1&token=' . $token );

	$request_body = MXP_SLP_Request_Builder::build_session_request(
		$form_id,
		$posted_data,
		$token,
		$return_url,
		$amount
	);

	$api = MXP_SLP_API::get_instance();
	if ( ! $api->has_credentials() ) {
		$abort = true;
		$submission->set_status( 'aborted' );
		$submission->set_response( __( '付款服務尚未完成設定，請聯繫網站管理員', 'mxp-cf7-slp' ) );
		return;
	}

	$order_id = MXP_SLP_Order::create( [
		'token'         => $token,
		'session_id'    => '',
		'reference_id'  => $token,
		'form_id'       => $form_id,
		'posted_data'   => MXP_SLP_Request_Builder::prepare_stored_posted_data( $posted_data, $form_id ),
		'amount'        => $amount,
		'currency'      => 'TWD',
		'status'        => 'CREATED',
		'mail_sent'     => false,
		'retry_count'   => 0,
		'referer_url'   => mxp_slp_get_submission_referer_url( $submission ),
		'amount_source' => $amount_data['source'],
		'amount_field'  => $amount_data['field'],
	] );

	if ( ! $order_id ) {
		$abort = true;
		$submission->set_status( 'aborted' );
		$submission->set_response( __( '無法建立付款訂單，請稍後再試', 'mxp-cf7-slp' ) );
		return;
	}

	$result = $api->create_session( $request_body );
	if ( ! $result || empty( $result['sessionId'] ) || empty( $result['sessionUrl'] ) ) {
		MXP_SLP_Order::update_status( $order_id, 'FAILED' );
		update_post_meta( $order_id, '_slp_error_code', 'SESSION_CREATE_FAILED' );
		$abort = true;
		$submission->set_status( 'aborted' );
		$submission->set_response( __( '付款服務暫時無法使用，請稍後再試', 'mxp-cf7-slp' ) );
		return;
	}

	update_post_meta( $order_id, '_slp_session_id', sanitize_text_field( $result['sessionId'] ) );

	$abort = true;
	$submission->set_status( 'payment_required' );
	$submission->set_response( __( '正在導向付款頁面...', 'mxp-cf7-slp' ) );
	$submission->add_result_props( [
		'shopline_payment' => [
			'session_url' => esc_url_raw( $result['sessionUrl'] ),
			'order_token' => $token,
		],
	] );
}

function mxp_slp_get_submission_referer_url( $submission ): string {
	$url = (string) $submission->get_meta( 'url' );
	$rest_base = untrailingslashit( rest_url() );
	$home = home_url( '/' );

	if ( $url && ! str_starts_with( $url, $rest_base ) && $home !== $url ) {
		return esc_url_raw( $url );
	}

	$container_post_id = (int) $submission->get_meta( 'container_post_id' );
	if ( $container_post_id ) {
		$permalink = get_permalink( $container_post_id );
		if ( $permalink ) {
			return esc_url_raw( $permalink );
		}
	}

	return home_url( '/' );
}

// SDK 模式的 create-payment REST endpoint
add_action( 'rest_api_init', function() {
	register_rest_route( 'mxp-cf7-slp/v1', '/create-payment', [
		'methods'             => 'POST',
		'callback'            => 'mxp_slp_handle_create_payment',
		'permission_callback' => '__return_true',
	] );
} );

function mxp_slp_handle_create_payment( WP_REST_Request $request ): WP_REST_Response {
	$token       = sanitize_text_field( $request->get_param( 'order_token' ) );
	$pay_session = $request->get_param( 'paySession' );

	if (
		! $token ||
		! MXP_SLP_Security::is_valid_order_token( $token ) ||
		! is_string( $pay_session ) ||
		'' === $pay_session ||
		strlen( $pay_session ) > 8192
	) {
		return new WP_REST_Response( [ 'error' => 'missing_params' ], 400 );
	}

	$order_id = MXP_SLP_Order::find_by_token( $token );
	if ( ! $order_id ) {
		return new WP_REST_Response( [ 'error' => 'order_not_found' ], 404 );
	}

	$ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
	if ( ! MXP_SLP_Security::check_rate_limit( $ip ) ) {
		return new WP_REST_Response( [ 'error' => 'rate_limited' ], 429 );
	}

	$lock_key = 'create-payment:' . $order_id;
	$lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 45 );
	if ( false === $lock_token ) {
		return new WP_REST_Response( [ 'error' => 'payment_in_progress' ], 409 );
	}

	try {
		if ( 'CREATED' !== get_post_meta( $order_id, '_slp_status', true ) ) {
			return new WP_REST_Response( [ 'error' => 'invalid_order_status' ], 409 );
		}

		$form_id     = (int) get_post_meta( $order_id, '_slp_form_id', true );
		$posted_data = get_post_meta( $order_id, '_slp_posted_data', true );
		$amount = (int) get_post_meta( $order_id, '_slp_amount', true );
		if ( ! is_array( $posted_data ) || ! MXP_SLP_Security::validate_amount( $amount ) ) {
			return new WP_REST_Response( [ 'error' => 'invalid_order_data' ], 400 );
		}
		$amount_cents = $amount * 100;

		$mapping = MXP_SLP_Request_Builder::auto_detect_mapping( $form_id, $posted_data );
		$email = $mapping['email'] ?? '';
		$name  = $mapping['name'] ?? '';
		[ $first_name, $last_name ] = MXP_SLP_Request_Builder::split_name( $name );
		$phone = MXP_SLP_Request_Builder::format_phone( $mapping['phone'] ?? '' );

		$personal_info = array_filter( [
			'firstName' => $first_name,
			'lastName'  => $last_name ?: $email,
			'email'     => $email,
			'phone'     => $phone,
		] );

		$return_page = get_page_by_path( 'slp-payment-return' );
		$return_url = $return_page
			? add_query_arg( 'token', $token, get_permalink( $return_page ) )
			: home_url( '/?slp_return=1&token=' . $token );

		$contact_form = wpcf7_contact_form( $form_id );
		$product_name = $contact_form ? $contact_form->title() : '商品';

		$body = [
			'acquirerType'     => 'SDK',
			'referenceOrderId' => $token,
			'amount'           => [ 'value' => $amount_cents, 'currency' => 'TWD' ],
			'language'         => 'zh-TW',
			'returnUrl'        => $return_url,
			'paySession'       => $pay_session,
			'confirm'          => [
				'paymentMethod'   => 'CreditCard',
				'paymentBehavior' => 'Regular',
				'autoCapture'     => true,
			],
			'order' => [
				'products' => [ [
					'id'       => (string) $form_id,
					'name'     => $product_name,
					'quantity' => 1,
					'amount'   => [ 'value' => $amount_cents, 'currency' => 'TWD' ],
				] ],
				'shipping' => [
					'shippingMethod' => '數位商品',
					'carrier'        => '電子郵件',
					'personalInfo'   => $personal_info,
					'address'        => [ 'countryCode' => 'TW', 'street' => '數位商品無需寄送' ],
				],
			],
			'customer' => [
				'referenceCustomerId' => $email ? md5( $email ) : 'guest_' . substr( $token, 0, 16 ),
				'personalInfo'        => $personal_info,
			],
			'client' => [ 'ip' => $ip ],
			'billing' => [
				'personalInfo' => $personal_info,
				'address'      => [ 'countryCode' => 'TW', 'street' => '線上交易' ],
			],
		];

		$api = MXP_SLP_API::get_instance();
		if ( ! $api->has_credentials() ) {
			return new WP_REST_Response( [ 'error' => 'payment_not_configured' ], 503 );
		}

		$data = $api->create_payment( $body );
		if ( ! $data || empty( $data['nextAction'] ) ) {
			return new WP_REST_Response( [ 'error' => 'payment_failed' ], 502 );
		}

		if ( ! empty( $data['tradeOrderId'] ) ) {
			update_post_meta( $order_id, '_slp_trade_order_id', sanitize_text_field( $data['tradeOrderId'] ) );
		}
		MXP_SLP_Order::update_status( $order_id, 'PENDING' );

		return new WP_REST_Response( [
			'nextAction'   => $data['nextAction'],
			'tradeOrderId' => $data['tradeOrderId'] ?? '',
		] );
	} finally {
		MXP_SLP_Security::release_lock( $lock_key, $lock_token );
	}
}

// Special Mail Tags — 在正常 submission 流程中也能使用
add_filter( 'wpcf7_special_mail_tags', 'mxp_slp_special_mail_tags', 20, 4 );

function mxp_slp_special_mail_tags( $output, $name, $html, $mail_tag = null ) {
	if ( ! str_starts_with( $name, '_slp_' ) ) {
		return $output;
	}

	$submission = WPCF7_Submission::get_instance();
	if ( ! $submission ) {
		return $output;
	}

	// 從 submission 的 result props 中取得（如果有的話）
	$result = $submission->get_result();
	$slp = $result['shopline_payment'] ?? null;

	if ( ! $slp ) {
		return $output;
	}

	return match ( $name ) {
		'_slp_order_token' => $slp['order_token'] ?? '',
		default            => $output,
	};
}
