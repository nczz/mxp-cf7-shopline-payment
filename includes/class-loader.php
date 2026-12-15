<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MXP_SLP_Loader {

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', [ $this, 'init' ], 20 );
		register_activation_hook( MXP_SLP_PLUGIN_FILE, [ $this, 'activate' ] );
		register_deactivation_hook( MXP_SLP_PLUGIN_FILE, [ $this, 'deactivate' ] );
	}

	public function init(): void {
		if ( ! $this->check_dependencies() ) {
			return;
		}

		$this->maybe_migrate_settings();
		$this->maybe_upgrade();
		$this->load_textdomain();
		$this->load_includes();

		add_action( 'mxp_slp_cleanup_events', [ $this, 'cleanup_expired_orders' ] );

		if ( is_admin() ) {
			$this->load_admin();
		}
	}

	private function check_dependencies(): bool {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			add_action( 'admin_notices', [ $this, 'notice_cf7_missing' ] );
			return false;
		}

		if ( version_compare( WPCF7_VERSION, '5.9', '<' ) ) {
			add_action( 'admin_notices', [ $this, 'notice_cf7_version' ] );
			return false;
		}

		return true;
	}

	/**
	 * 舊版 bug 可能將 production 金鑰存為 production_* 而非 live_*，
	 * 此方法在升級時自動遷移，使用者不需重新儲存。
	 */
	private function maybe_migrate_settings(): void {
		$settings = get_option( 'mxp_slp_settings', [] );

		if ( empty( $settings ) || ! empty( $settings['_migrated_live_keys'] ) ) {
			return;
		}

		$migrated = false;
		$map = [
			'production_merchant_id' => 'live_merchant_id',
			'production_api_key'     => 'live_api_key',
			'production_sign_key'    => 'live_sign_key',
			'production_client_key'  => 'live_client_key',
		];

		foreach ( $map as $old_key => $new_key ) {
			if ( ! empty( $settings[ $old_key ] ) && empty( $settings[ $new_key ] ) ) {
				$settings[ $new_key ] = $settings[ $old_key ];
				$migrated = true;
			}
			unset( $settings[ $old_key ] );
		}

		$settings['_migrated_live_keys'] = true;
		update_option( 'mxp_slp_settings', $settings );

		if ( $migrated && is_admin() ) {
			add_action( 'admin_notices', fn() => printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html__( 'SHOPLINE Payments：已自動遷移正式環境金鑰設定。', 'mxp-cf7-slp' )
			) );
		}
	}

	private function maybe_upgrade(): void {
		$installed_version = (string) get_option( 'mxp_slp_version', '' );
		if ( MXP_SLP_VERSION === $installed_version ) {
			return;
		}

		if ( ! wp_next_scheduled( 'mxp_slp_cleanup_events' ) ) {
			wp_schedule_event( time(), 'hourly', 'mxp_slp_cleanup_events' );
		}

		if ( version_compare( $installed_version ?: '0.0.0', '1.2.1', '<' ) ) {
			$this->migrate_optional_amount_forms();
		}

		update_option( 'mxp_slp_version', MXP_SLP_VERSION );
	}

	/**
	 * Existing user-input forms historically treated an empty amount as a normal CF7
	 * submission. Preserve that contract on upgrade; new forms default to payment-only.
	 */
	private function migrate_optional_amount_forms(): void {
		$form_ids = get_posts( [
			'post_type'      => 'wpcf7_contact_form',
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'no_found_rows'  => true,
		] );

		foreach ( $form_ids as $form_id ) {
			$settings = get_post_meta( $form_id, '_slp_payment_settings', true );
			if (
				! is_array( $settings )
				|| 'user_input' !== ( $settings['amount_mode'] ?? '' )
				|| array_key_exists( 'allow_unpaid_submission', $settings )
			) {
				continue;
			}

			$settings['allow_unpaid_submission'] = true;
			update_post_meta( $form_id, '_slp_payment_settings', $settings );
		}
	}

	private function load_textdomain(): void {
		load_plugin_textdomain(
			'mxp-cf7-slp',
			false,
			dirname( MXP_SLP_PLUGIN_BASENAME ) . '/languages/'
		);
	}

	private function load_includes(): void {
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-security.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-api.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-order.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-request-builder.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-webhook.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-mail-handler.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-form-tag.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-form-handler.php';
		require_once MXP_SLP_PLUGIN_DIR . '/includes/class-return-page.php';

		MXP_SLP_Order::get_instance();

		// Admin REST routes 需要在所有環境註冊（REST 請求不走 is_admin）
		add_action( 'rest_api_init', [ $this, 'register_admin_routes' ] );
	}

	public function register_admin_routes(): void {
		register_rest_route( 'mxp-cf7-slp/v1', '/admin/test-connection', [
			'methods'             => 'POST',
			'callback'            => function() {
				$api = MXP_SLP_API::get_instance();
				$success = $api->test_connection();
				return new \WP_REST_Response( [
					'success' => $success,
					'message' => $success ? __( '連線成功', 'mxp-cf7-slp' ) : __( '連線失敗', 'mxp-cf7-slp' ),
				] );
			},
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
		] );

		register_rest_route( 'mxp-cf7-slp/v1', '/admin/refund', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'handle_refund' ],
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
		] );

		register_rest_route( 'mxp-cf7-slp/v1', '/admin/export-csv', [
			'methods'             => 'GET',
			'callback'            => [ $this, 'export_csv' ],
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
		] );

		register_rest_route( 'mxp-cf7-slp/v1', '/admin/resend-mail', [
			'methods'             => 'POST',
			'callback'            => function( $request ) {
				$token = sanitize_text_field( $request->get_param( 'token' ) );
				if ( ! $token ) {
					return new \WP_REST_Response( [ 'success' => false, 'message' => '缺少 token' ], 400 );
				}
				$order_id = MXP_SLP_Order::find_by_token( $token );
				if ( ! $order_id ) {
					return new \WP_REST_Response( [ 'success' => false, 'message' => '找不到訂單' ], 404 );
				}
				update_post_meta( $order_id, '_slp_mail_sent', false );
				$sent = MXP_SLP_Mail_Handler::send_payment_confirmation( $token );
				return new \WP_REST_Response( [ 'success' => $sent ] );
			},
			'permission_callback' => fn() => current_user_can( 'manage_options' ),
		] );
	}

	public function handle_refund( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id_param = $request->get_param( 'order_id' );
		$amount_param = $request->get_param( 'amount' );
		$order_id = ( is_int( $order_id_param ) || is_string( $order_id_param ) )
			? filter_var( $order_id_param, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] )
			: false;
		$amount = ( is_int( $amount_param ) || is_string( $amount_param ) )
			? filter_var( $amount_param, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] )
			: false;
		$reason = sanitize_text_field( $request->get_param( 'reason' ) ?: '' );

		if ( ! $order_id || ! $amount || 'slp_order' !== get_post_type( $order_id ) ) {
			return new \WP_REST_Response( [ 'success' => false, 'message' => '參數錯誤' ], 400 );
		}

		$lock_key = 'refund:' . $order_id;
		$lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 45 );
		if ( false === $lock_token ) {
			return new \WP_REST_Response( [ 'success' => false, 'message' => '退款正在處理中' ], 409 );
		}

		try {
			$status = get_post_meta( $order_id, '_slp_status', true );
			if ( ! in_array( $status, [ 'SUCCEEDED', 'PARTIALLY_REFUNDED' ], true ) ) {
				return new \WP_REST_Response( [ 'success' => false, 'message' => '此訂單目前不可退款' ], 400 );
			}

			$trade_id = get_post_meta( $order_id, '_slp_trade_order_id', true );
			if ( ! $trade_id ) {
				return new \WP_REST_Response( [ 'success' => false, 'message' => '無付款交易 ID' ], 400 );
			}

			$order_amount = (int) get_post_meta( $order_id, '_slp_amount', true );
			$refunded_amount = (int) get_post_meta( $order_id, '_slp_refunded_amount', true );
			$remaining_amount = max( 0, $order_amount - $refunded_amount );
			if ( $amount > $remaining_amount ) {
				return new \WP_REST_Response( [ 'success' => false, 'message' => '退款金額不可超過剩餘可退金額' ], 400 );
			}

			update_post_meta( $order_id, '_slp_pending_refund_amount', $amount );
			update_post_meta( $order_id, '_slp_pre_refund_status', $status );
			if ( ! MXP_SLP_Order::update_status( $order_id, 'REFUND_PENDING' ) ) {
				return new \WP_REST_Response( [ 'success' => false, 'message' => '訂單狀態更新失敗' ], 409 );
			}

			$result = MXP_SLP_API::get_instance()->create_refund( $trade_id, $amount * 100, $reason );
			if ( ! $result ) {
				update_post_meta( $order_id, '_slp_status', $status, 'REFUND_PENDING' );
				delete_post_meta( $order_id, '_slp_pending_refund_amount' );
				delete_post_meta( $order_id, '_slp_pre_refund_status' );
				return new \WP_REST_Response( [ 'success' => false, 'message' => '退款建立失敗' ], 502 );
			}

			if ( 'REFUND_PENDING' === get_post_meta( $order_id, '_slp_status', true ) ) {
				update_post_meta( $order_id, '_slp_pending_refund_order_id', sanitize_text_field( $result['refundOrderId'] ?? '' ) );
			}

			return new \WP_REST_Response( [
				'success' => true,
				'message' => '退款已送出，等待金流確認',
			], 202 );
		} finally {
			MXP_SLP_Security::release_lock( $lock_key, $lock_token );
		}
	}

	public function export_csv(): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="slp-orders-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			wp_die( esc_html__( '無法建立 CSV 輸出', 'mxp-cf7-slp' ) );
		}

		fprintf( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) );
		fputcsv( $out, [ '訂單', '金額', '狀態', '付款方式', 'Email', '日期' ] );

		$page = 1;
		do {
			$order_ids = get_posts( [
				'post_type'           => 'slp_order',
				'post_status'         => 'any',
				'posts_per_page'      => 200,
				'paged'               => $page,
				'orderby'             => 'date',
				'order'               => 'DESC',
				'fields'              => 'ids',
				'ignore_sticky_posts' => true,
			] );

			foreach ( $order_ids as $order_id ) {
				$posted = get_post_meta( $order_id, '_slp_posted_data', true );
				$email = is_array( $posted ) ? ( MXP_SLP_Request_Builder::auto_detect_mapping( 0, $posted )['email'] ?? '' ) : '';
				fputcsv( $out, [
					get_the_title( $order_id ),
					get_post_meta( $order_id, '_slp_amount', true ),
					get_post_meta( $order_id, '_slp_status', true ),
					get_post_meta( $order_id, '_slp_payment_method', true ),
					$email,
					get_the_date( 'Y-m-d H:i', $order_id ),
				] );
			}

			$page++;
		} while ( 200 === count( $order_ids ) );

		fclose( $out );
		exit;
	}

	public function cleanup_expired_orders(): void {
		global $wpdb;

		$expired_ids = get_posts( [
			'post_type'   => 'slp_order',
			'numberposts' => 50,
			'fields'      => 'ids',
			'meta_query'  => [
				[ 'key' => '_slp_status', 'value' => 'CREATED' ],
			],
			'date_query'  => [
				[ 'before' => '24 hours ago' ],
			],
		] );

		foreach ( $expired_ids as $order_id ) {
			MXP_SLP_Order::update_status( $order_id, 'EXPIRED' );
		}

		$webhook_event_cutoff = time() - ( 90 * DAY_IN_SECONDS );
		$old_event_keys = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 500",
			$wpdb->esc_like( '_slp_evt_' ) . '%',
			$webhook_event_cutoff
		) );

		foreach ( $old_event_keys as $old_event_key ) {
			delete_option( $old_event_key );
		}

		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
			$wpdb->esc_like( '_slp_lock_' ) . '%',
			time()
		) );
	}

	private function load_admin(): void {
		require_once MXP_SLP_PLUGIN_DIR . '/admin/class-settings.php';
		require_once MXP_SLP_PLUGIN_DIR . '/admin/class-payment-panel.php';
		require_once MXP_SLP_PLUGIN_DIR . '/admin/class-service.php';
		require_once MXP_SLP_PLUGIN_DIR . '/admin/class-onboarding.php';
	}

	public function activate(): void {
		$this->create_return_page();
		if ( ! wp_next_scheduled( 'mxp_slp_cleanup_events' ) ) {
			wp_schedule_event( time(), 'hourly', 'mxp_slp_cleanup_events' );
		}
		update_option( 'mxp_slp_version', MXP_SLP_VERSION );
	}

	public function deactivate(): void {
		wp_clear_scheduled_hook( 'mxp_slp_cleanup_events' );
	}

	private function create_return_page(): void {
		$existing = get_page_by_path( 'slp-payment-return' );
		if ( $existing ) {
			return;
		}

		wp_insert_post( [
			'post_title'   => __( '付款結果', 'mxp-cf7-slp' ),
			'post_name'    => 'slp-payment-return',
			'post_content' => '[slp_return_page]',
			'post_status'  => 'publish',
			'post_type'    => 'page',
		] );
	}

	public function notice_cf7_missing(): void {
		$install_url = wp_nonce_url(
			admin_url( 'plugin-install.php?s=contact+form+7&tab=search&type=term' ),
			'install-plugin_contact-form-7'
		);
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'MXP CF7 Shopline Payment 需要 Contact Form 7 才能運作。', 'mxp-cf7-slp' ),
			esc_url( $install_url ),
			esc_html__( '安裝 Contact Form 7', 'mxp-cf7-slp' )
		);
	}

	public function notice_cf7_version(): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'MXP CF7 Shopline Payment 需要 Contact Form 7 5.9 或更新版本。', 'mxp-cf7-slp' )
		);
	}
}

MXP_SLP_Loader::get_instance();
