<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MXP_SLP_Order {

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register_post_type' ] );

		if ( is_admin() ) {
			add_filter( 'manage_slp_order_posts_columns', [ $this, 'custom_columns' ] );
			add_action( 'manage_slp_order_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
			add_filter( 'manage_edit-slp_order_sortable_columns', [ $this, 'sortable_columns' ] );
			add_filter( 'post_row_actions', [ $this, 'remove_row_actions' ], 10, 2 );
			add_filter( 'posts_clauses', [ $this, 'filter_search_clauses' ], 10, 2 );
			add_action( 'restrict_manage_posts', [ $this, 'status_filter_dropdown' ] );
			add_action( 'pre_get_posts', [ $this, 'filter_by_status' ] );
			add_action( 'pre_get_posts', [ $this, 'handle_orderby' ] );
			add_action( 'pre_get_posts', [ $this, 'extend_search' ] );
			add_action( 'add_meta_boxes', [ $this, 'add_detail_meta_box' ] );
		}
	}

	public function register_post_type(): void {
		register_post_type( 'slp_order', [
			'labels' => [
				'name'               => __( '付款訂單', 'mxp-cf7-slp' ),
				'singular_name'      => __( '付款訂單', 'mxp-cf7-slp' ),
				'all_items'          => __( '所有訂單', 'mxp-cf7-slp' ),
				'search_items'       => __( '搜尋訂單', 'mxp-cf7-slp' ),
				'not_found'          => __( '找不到訂單', 'mxp-cf7-slp' ),
			],
			'public'       => false,
			'show_ui'      => true,
			'show_in_menu' => mxp_slp_cf7_admin_parent_slug(),
			'supports'     => [],
			'capabilities' => [
				'edit_post'              => 'manage_options',
				'read_post'              => 'manage_options',
				'delete_post'            => 'do_not_allow',
				'edit_posts'             => 'manage_options',
				'edit_others_posts'      => 'manage_options',
				'publish_posts'          => 'do_not_allow',
				'read_private_posts'     => 'manage_options',
				'delete_posts'           => 'do_not_allow',
				'delete_private_posts'   => 'do_not_allow',
				'delete_published_posts' => 'do_not_allow',
				'delete_others_posts'    => 'do_not_allow',
				'edit_private_posts'     => 'manage_options',
				'edit_published_posts'   => 'manage_options',
				'create_posts'           => 'do_not_allow',
			],
			'map_meta_cap' => false,
		] );
	}

	public function custom_columns( array $columns ): array {
		return [
			'title'          => __( '訂單', 'mxp-cf7-slp' ),
			'slp_customer'   => __( '顧客', 'mxp-cf7-slp' ),
			'slp_amount'     => __( '金額', 'mxp-cf7-slp' ),
			'slp_status'     => __( '狀態', 'mxp-cf7-slp' ),
			'slp_method'     => __( '付款方式', 'mxp-cf7-slp' ),
			'date'           => __( '日期', 'mxp-cf7-slp' ),
		];
	}

	public function render_column( string $column, int $post_id ): void {
		match ( $column ) {
			'slp_customer' => $this->render_customer_column( $post_id ),
			'slp_amount'   => printf( 'NT$%s', esc_html( number_format( (int) get_post_meta( $post_id, '_slp_amount', true ) ) ) ),
			'slp_status'   => $this->render_status_badge( $post_id ),
			'slp_method'   => printf( '%s', esc_html( MXP_SLP_Request_Builder::get_method_label( get_post_meta( $post_id, '_slp_payment_method', true ) ?: '-' ) ) ),
			default        => null,
		};
	}

	private function render_customer_column( int $post_id ): void {
		$posted = get_post_meta( $post_id, '_slp_posted_data', true );
		if ( ! is_array( $posted ) ) { echo '-'; return; }
		$mapping = MXP_SLP_Request_Builder::auto_detect_mapping( 0, $posted );
		$name = $mapping['name'] ?? '';
		$email = $mapping['email'] ?? '';
		if ( $name ) {
			echo esc_html( $name );
			if ( $email ) { echo '<br><small style="color:#666;">' . esc_html( $email ) . '</small>'; }
		} else {
			echo esc_html( $email ?: '-' );
		}
	}

	private function render_status_badge( int $post_id ): void {
		$status = get_post_meta( $post_id, '_slp_status', true );
		$styles = [
			'SUCCEEDED'          => 'background:#d4edda;color:#155724;',
			'CREATED'            => 'background:#fff3cd;color:#856404;',
			'PENDING'            => 'background:#fff3cd;color:#856404;',
			'EXPIRED'            => 'background:#f8d7da;color:#721c24;',
			'FAILED'             => 'background:#f8d7da;color:#721c24;',
			'REFUND_PENDING'     => 'background:#fff3cd;color:#856404;',
			'PARTIALLY_REFUNDED' => 'background:#cfe2ff;color:#084298;',
			'REFUNDED'           => 'background:#cfe2ff;color:#084298;',
		];
		$style = $styles[ $status ] ?? 'background:#e2e3e5;color:#383d41;';
		printf( '<span style="padding:2px 8px;border-radius:3px;font-size:12px;%s">%s</span>', esc_attr( $style ), esc_html( $status ) );
	}



	public function sortable_columns( array $columns ): array {
		$columns['slp_amount'] = 'slp_amount';
		return $columns;
	}

	public function remove_row_actions( array $actions, \WP_Post $post ): array {
		return 'slp_order' === $post->post_type ? [] : $actions;
	}

	public function handle_orderby( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) return;
		if ( 'slp_amount' === $query->get( 'orderby' ) ) {
			$query->set( 'meta_key', '_slp_amount' );
			$query->set( 'orderby', 'meta_value_num' );
		}
	}

	public function status_filter_dropdown( string $post_type ): void {
		if ( 'slp_order' !== $post_type ) {
			return;
		}
		$current = $_GET['slp_status'] ?? '';
		$statuses = [ 'CREATED', 'PENDING', 'SUCCEEDED', 'REFUND_PENDING', 'PARTIALLY_REFUNDED', 'REFUNDED', 'EXPIRED', 'FAILED' ];
		echo '<select name="slp_status">';
		echo '<option value="">' . esc_html__( '所有狀態', 'mxp-cf7-slp' ) . '</option>';
		foreach ( $statuses as $s ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $s ), selected( $current, $s, false ), esc_html( $s ) );
		}
		echo '</select>';
	}

	public function filter_by_status( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( ( $query->get( 'post_type' ) ?? '' ) !== 'slp_order' ) {
			return;
		}
		$status = sanitize_text_field( wp_unslash( $_GET['slp_status'] ?? '' ) );
		if ( $status && in_array( $status, [ 'CREATED', 'PENDING', 'SUCCEEDED', 'REFUND_PENDING', 'PARTIALLY_REFUNDED', 'REFUNDED', 'EXPIRED', 'FAILED' ], true ) ) {
			$query->set( 'meta_key', '_slp_status' );
			$query->set( 'meta_value', $status );
		}
	}

	public function extend_search( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'slp_order' !== $query->get( 'post_type' ) ) {
			return;
		}

		$search = trim( (string) $query->get( 's' ) );
		if ( '' === $search ) {
			return;
		}

		$query->set( 's', '' );
		$query->set( 'mxp_slp_search', $search );
	}

	public function filter_search_clauses( array $clauses, \WP_Query $query ): array {
		global $wpdb;

		$search = (string) $query->get( 'mxp_slp_search' );
		if ( '' === $search || 'slp_order' !== $query->get( 'post_type' ) ) {
			return $clauses;
		}

		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$clauses['where'] .= $wpdb->prepare(
			" AND ({$wpdb->posts}.post_title LIKE %s OR EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} AS slp_search_meta
				WHERE slp_search_meta.post_id = {$wpdb->posts}.ID
				AND slp_search_meta.meta_key IN ('_slp_session_id', '_slp_posted_data', '_slp_token', '_slp_trade_order_id')
				AND slp_search_meta.meta_value LIKE %s
			))",
			$like,
			$like
		);

		return $clauses;
	}

	public function add_detail_meta_box(): void {
		remove_meta_box( 'submitdiv', 'slp_order', 'side' );
		add_meta_box(
			'slp_order_detail',
			__( '訂單詳情', 'mxp-cf7-slp' ),
			[ $this, 'render_detail_meta_box' ],
			'slp_order',
			'normal',
			'high'
		);
	}

	public function render_detail_meta_box( \WP_Post $post ): void {
		$order_id = $post->ID;
		$status   = get_post_meta( $order_id, '_slp_status', true );
		$amount   = (int) get_post_meta( $order_id, '_slp_amount', true );
		$method   = get_post_meta( $order_id, '_slp_payment_method', true );
		$trade_id = get_post_meta( $order_id, '_slp_trade_order_id', true );
		$session  = get_post_meta( $order_id, '_slp_session_id', true );
		$posted   = get_post_meta( $order_id, '_slp_posted_data', true );
		$error    = get_post_meta( $order_id, '_slp_error_msg', true );
		$amount_source = get_post_meta( $order_id, '_slp_amount_source', true );
		$amount_field  = get_post_meta( $order_id, '_slp_amount_field', true );
		$refunded_amount = (int) get_post_meta( $order_id, '_slp_refunded_amount', true );
		$pending_refund_amount = (int) get_post_meta( $order_id, '_slp_pending_refund_amount', true );
		$remaining_amount = max( 0, $amount - $refunded_amount );
		?>
		<style>.slp-detail-table td,.slp-detail-table th{padding:6px 12px;border-bottom:1px solid #eee;}.slp-detail-table th{text-align:left;width:120px;color:#666;}</style>

		<h4><?php esc_html_e( '付款資訊', 'mxp-cf7-slp' ); ?></h4>
		<table class="slp-detail-table">
			<tr><th><?php esc_html_e( '狀態', 'mxp-cf7-slp' ); ?></th><td><?php $this->render_status_badge( $order_id ); ?></td></tr>
			<tr><th><?php esc_html_e( '金額', 'mxp-cf7-slp' ); ?></th><td>NT$ <?php echo esc_html( number_format( $amount ) ); ?></td></tr>
			<?php if ( $refunded_amount > 0 ) : ?>
			<tr><th><?php esc_html_e( '已退款', 'mxp-cf7-slp' ); ?></th><td>NT$ <?php echo esc_html( number_format( $refunded_amount ) ); ?></td></tr>
			<?php endif; ?>
			<?php if ( $pending_refund_amount > 0 ) : ?>
			<tr><th><?php esc_html_e( '退款處理中', 'mxp-cf7-slp' ); ?></th><td>NT$ <?php echo esc_html( number_format( $pending_refund_amount ) ); ?></td></tr>
			<?php endif; ?>
			<tr><th><?php esc_html_e( '金額來源', 'mxp-cf7-slp' ); ?></th><td><?php echo esc_html( $this->get_amount_source_label( $amount_source ) ); ?><?php echo $amount_field ? ' <code>' . esc_html( $amount_field ) . '</code>' : ''; ?></td></tr>
			<tr><th><?php esc_html_e( '付款方式', 'mxp-cf7-slp' ); ?></th><td><?php echo esc_html( MXP_SLP_Request_Builder::get_method_label( $method ?: '-' ) ); ?></td></tr>
			<tr><th>Session ID</th><td><code><?php echo esc_html( $session ); ?></code></td></tr>
			<?php if ( $trade_id ) : ?>
			<tr><th>Trade Order ID</th><td><code><?php echo esc_html( $trade_id ); ?></code></td></tr>
			<?php endif; ?>
			<?php if ( $error ) : ?>
			<tr><th><?php esc_html_e( '錯誤', 'mxp-cf7-slp' ); ?></th><td style="color:#d63638;"><?php echo esc_html( $error ); ?></td></tr>
			<?php endif; ?>
		</table>

		<?php if ( in_array( $status, [ 'SUCCEEDED', 'PARTIALLY_REFUNDED', 'REFUND_PENDING', 'REFUNDED' ], true ) ) : ?>
		<p style="margin-top:12px;">
			<?php if ( $trade_id && $remaining_amount > 0 && in_array( $status, [ 'SUCCEEDED', 'PARTIALLY_REFUNDED' ], true ) ) : ?>
			<button type="button" class="button" id="slp-refund-btn" data-order="<?php echo esc_attr( $order_id ); ?>" data-amount="<?php echo esc_attr( $remaining_amount ); ?>">
				<?php esc_html_e( '退款', 'mxp-cf7-slp' ); ?>
			</button>
			<?php endif; ?>
			<button type="button" class="button" id="slp-resend-btn" data-token="<?php echo esc_attr( get_post_meta( $order_id, '_slp_token', true ) ); ?>">
				<?php esc_html_e( '重發通知信', 'mxp-cf7-slp' ); ?>
			</button>
			<a href="https://login.shoplinepayments.com/" target="_blank" rel="noopener noreferrer" class="button"><?php esc_html_e( '前往 SLP 後台', 'mxp-cf7-slp' ); ?></a>
		</p>
		<script>
		document.getElementById('slp-refund-btn')?.addEventListener('click', function() {
			var amt = prompt('<?php echo esc_js( __( '請輸入退款金額（元）：', 'mxp-cf7-slp' ) ); ?>', this.dataset.amount);
			if (!amt || !Number.isInteger(Number(amt)) || Number(amt) <= 0 || Number(amt) > Number(this.dataset.amount)) return;
			if (!confirm('確定退款 NT$ ' + amt + '？')) return;
			this.disabled = true; this.textContent = '處理中...';
			fetch('<?php echo esc_url( rest_url( 'mxp-cf7-slp/v1/admin/refund' ) ); ?>', {
				method: 'POST',
				headers: {'Content-Type':'application/json','X-WP-Nonce':'<?php echo wp_create_nonce( 'wp_rest' ); ?>'},
				credentials: 'same-origin',
				body: JSON.stringify({order_id: <?php echo $order_id; ?>, amount: Number(amt), reason: '後台退款'})
			}).then(r=>r.json()).then(d=>{
				alert(d.success ? (d.message || '退款已送出') : '退款失敗：' + (d.message || ''));
				if (d.success) location.reload();
				else { this.disabled=false; this.textContent='退款'; }
			}).catch(()=>{ alert('網路錯誤'); this.disabled=false; this.textContent='退款'; });
		});
		document.getElementById('slp-resend-btn')?.addEventListener('click', function() {
			if (!confirm('確定重新發送通知信？')) return;
			this.disabled = true; this.textContent = '發送中...';
			fetch('<?php echo esc_url( rest_url( 'mxp-cf7-slp/v1/admin/resend-mail' ) ); ?>', {
				method: 'POST',
				headers: {'Content-Type':'application/json','X-WP-Nonce':'<?php echo wp_create_nonce( 'wp_rest' ); ?>'},
				credentials: 'same-origin',
				body: JSON.stringify({token: this.dataset.token})
			}).then(r=>r.json()).then(d=>{
				alert(d.success ? '郵件已重新發送' : '發送失敗：' + (d.message||''));
				this.disabled=false; this.textContent='重發通知信';
			}).catch(()=>{ alert('網路錯誤'); this.disabled=false; this.textContent='重發通知信'; });
		});
		</script>
		<?php endif; ?>

		<?php if ( is_array( $posted ) && ! empty( $posted ) ) : ?>
		<h4 style="margin-top:20px;"><?php esc_html_e( '表單資料', 'mxp-cf7-slp' ); ?></h4>
		<table class="slp-detail-table">
			<?php foreach ( $posted as $key => $value ) : ?>
			<tr>
				<th><?php echo esc_html( $key ); ?></th>
				<td><?php echo esc_html( is_array( $value ) ? implode( ', ', $value ) : $value ); ?></td>
			</tr>
			<?php endforeach; ?>
		</table>
		<?php endif;
	}

	// --- Static methods (unchanged from Phase 1) ---

	private function get_amount_source_label( string $source ): string {
		return match ( $source ) {
			'user_input'    => __( '顧客自填', 'mxp-cf7-slp' ),
			'field_mapping' => __( '表單欄位', 'mxp-cf7-slp' ),
			default         => __( '固定金額', 'mxp-cf7-slp' ),
		};
	}

	public static function create( array $data ): int|false {
		$order_id = wp_insert_post( [
			'post_type'   => 'slp_order',
			'post_title'  => 'SLP-pending',
			'post_status' => 'publish',
		], true );

		if ( is_wp_error( $order_id ) || ! $order_id ) {
			return false;
		}

		$updated = wp_update_post( [
			'ID'         => $order_id,
			'post_title' => 'SLP-' . str_pad( (string) $order_id, 6, '0', STR_PAD_LEFT ),
		], true );
		if ( is_wp_error( $updated ) ) {
			wp_delete_post( $order_id, true );
			return false;
		}

		$meta_fields = [
			'_slp_token', '_slp_session_id', '_slp_reference_id',
			'_slp_form_id', '_slp_posted_data', '_slp_amount',
			'_slp_currency', '_slp_status', '_slp_payment_method',
			'_slp_trade_order_id', '_slp_mail_sent', '_slp_retry_count',
			'_slp_referer_url', '_slp_error_code', '_slp_error_msg',
			'_slp_amount_source', '_slp_amount_field', '_slp_parent_order_id',
			'_slp_refunded_amount', '_slp_pending_refund_amount',
			'_slp_pending_refund_order_id', '_slp_refund_order_id',
		];

		foreach ( $meta_fields as $key ) {
			$field = str_replace( '_slp_', '', $key );
			if ( isset( $data[ $field ] ) ) {
				update_post_meta( $order_id, $key, $data[ $field ] );
			}
		}

		return $order_id;
	}

	public static function find_by_token( string $token ): ?int {
		$posts = get_posts( [
			'post_type'   => 'slp_order',
			'meta_key'    => '_slp_token',
			'meta_value'  => $token,
			'numberposts' => 1,
			'fields'      => 'ids',
		] );
		return $posts[0] ?? null;
	}

	public static function find_by_session_id( string $session_id ): ?int {
		$posts = get_posts( [
			'post_type'   => 'slp_order',
			'meta_key'    => '_slp_session_id',
			'meta_value'  => $session_id,
			'numberposts' => 1,
			'fields'      => 'ids',
		] );
		return $posts[0] ?? null;
	}

	public static function find_by_trade_order_id( string $trade_order_id ): ?int {
		$posts = get_posts( [
			'post_type'   => 'slp_order',
			'post_status' => 'any',
			'meta_key'    => '_slp_trade_order_id',
			'meta_value'  => $trade_order_id,
			'numberposts' => 1,
			'fields'      => 'ids',
		] );
		return $posts[0] ?? null;
	}

	public static function update_status( int $order_id, string $new_status ): bool {
		$current = get_post_meta( $order_id, '_slp_status', true );
		$allowed = [
			'CREATED'            => [ 'PENDING', 'SUCCEEDED', 'EXPIRED', 'FAILED' ],
			'PENDING'            => [ 'SUCCEEDED', 'EXPIRED', 'FAILED' ],
			'SUCCEEDED'          => [ 'REFUND_PENDING' ],
			'PARTIALLY_REFUNDED' => [ 'REFUND_PENDING' ],
			'REFUND_PENDING'     => [ 'PARTIALLY_REFUNDED', 'REFUNDED' ],
		];

		if ( isset( $allowed[ $current ] ) && in_array( $new_status, $allowed[ $current ], true ) ) {
			$updated = update_post_meta( $order_id, '_slp_status', $new_status, $current );
			return false !== $updated || $new_status === get_post_meta( $order_id, '_slp_status', true );
		}

		return $current === $new_status;
	}
}
