<?php
/**
 * Local smoke checks for MXP CF7 Shopline Payment.
 *
 * Run from the project root:
 * ddev exec 'wp --path=/var/www/html/wordpress eval-file /var/www/html/repo/tests/smoke.php'
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$failures = [];

$assert = static function( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$assert( class_exists( 'MXP_SLP_Security' ), 'MXP_SLP_Security is loaded' );
$assert( class_exists( 'MXP_SLP_API' ), 'MXP_SLP_API is loaded' );
$assert( class_exists( 'MXP_SLP_Request_Builder' ), 'MXP_SLP_Request_Builder is loaded' );
$assert( class_exists( 'MXP_SLP_Order' ), 'MXP_SLP_Order is loaded' );

$secret = 'smoke-secret-' . wp_generate_password( 8, false, false );
$encrypted = MXP_SLP_Security::encrypt( $secret );
$assert( '' !== $encrypted && $encrypted !== $secret, 'secrets are encrypted at rest' );
$assert( $secret === MXP_SLP_Security::decrypt( $encrypted ), 'encrypted secrets decrypt correctly' );
$assert( '' === MXP_SLP_Security::decrypt( 'v2:not-base64' ), 'tampered v2 secrets fail closed' );
$assert( MXP_SLP_Security::is_valid_order_token( str_repeat( 'a', 32 ) ), '32-char order token is valid' );
$assert( ! MXP_SLP_Security::is_valid_order_token( str_repeat( 'a', 31 ) ), 'short order token is invalid' );
$assert( ! MXP_SLP_Security::is_valid_order_token( str_repeat( 'a', 31 ) . '-' ), 'non-alphanumeric order token is invalid' );
$assert( MXP_SLP_Security::validate_amount( 1 ), 'minimum positive amount is valid' );
$assert( ! MXP_SLP_Security::validate_amount( 0 ), 'zero amount is invalid' );
$assert( MXP_SLP_Security::check_rate_limit( 'smoke-' . wp_generate_uuid4(), 1, 60 ), 'rate limiter allows first hit' );

$lock_key = 'smoke-lock-' . wp_generate_uuid4();
$first_lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 30 );
$assert( is_string( $first_lock_token ), 'atomic lock allows first holder' );
$assert( false === MXP_SLP_Security::acquire_lock( $lock_key, 30 ), 'atomic lock rejects concurrent holder' );
update_option( '_slp_lock_' . md5( $lock_key ), ( time() - 1 ) . ':' . $first_lock_token, false );
$second_lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 30 );
$assert( is_string( $second_lock_token ), 'expired atomic lock can be reacquired' );
MXP_SLP_Security::release_lock( $lock_key, $first_lock_token );
$assert( false === MXP_SLP_Security::acquire_lock( $lock_key, 30 ), 'expired owner cannot release the new owner lock' );
MXP_SLP_Security::release_lock( $lock_key, $second_lock_token );
$third_lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 30 );
$assert( is_string( $third_lock_token ), 'current owner can release its atomic lock' );
MXP_SLP_Security::release_lock( $lock_key, $third_lock_token );

$fixed_amount = MXP_SLP_Request_Builder::resolve_amount( [], [
	'amount_mode' => 'fixed',
	'amount'      => 401,
	'amount_min'  => 1,
	'amount_max'  => 1000,
] );
$assert( 401 === $fixed_amount['amount'] && '' === $fixed_amount['error'], 'fixed amount resolves within range' );

$user_amount = MXP_SLP_Request_Builder::resolve_amount( [ 'slp_amount' => '1,200' ], [
	'amount_mode' => 'user_input',
	'amount_min'  => 100,
	'amount_max'  => 2000,
] );
$assert( 1200 === $user_amount['amount'] && 'user_input' === $user_amount['source'], 'user-input amount resolves with comma formatting' );

$field_amount = MXP_SLP_Request_Builder::resolve_amount( [ 'donation-amount' => '300' ], [
	'amount_mode'  => 'field_mapping',
	'amount_field' => 'donation-amount',
	'amount_min'   => 100,
	'amount_max'   => 500,
] );
$assert( 300 === $field_amount['amount'] && 'donation-amount' === $field_amount['field'], 'field-mapped amount resolves from configured CF7 field' );

$low_amount = MXP_SLP_Request_Builder::resolve_amount( [ 'slp_amount' => '99' ], [
	'amount_mode' => 'user_input',
	'amount_min'  => 100,
	'amount_max'  => 2000,
] );
$assert( '' !== $low_amount['error'], 'amount below minimum fails validation' );

$smoke_form = WPCF7_ContactForm::get_template( [
	'title' => 'MXP SLP Smoke ' . wp_generate_uuid4(),
] );
$smoke_properties = $smoke_form->get_properties();
$smoke_properties['form'] = '<label>Name [text your-name]</label>'
	. '<label>Email [email your-email]</label>'
	. '<label>Subject [text your-subject]</label>'
	. '<label>Message [textarea your-message]</label>'
	. '[shopline_payment][submit "Send"]';
$smoke_properties['mail']['subject'] = 'Smoke [your-subject]';
$smoke_properties['mail']['body'] = "Name: [your-name]\nEmail: [your-email]\nMessage: [your-message]";
$smoke_properties['mail']['use_html'] = false;
$smoke_properties['mail_2']['active'] = false;
$smoke_form->set_properties( $smoke_properties );
$smoke_form->save();
$smoke_form_id = (int) $smoke_form->id();
$assert( $smoke_form_id > 0, 'temporary CF7 form can be created for isolated smoke coverage' );

$payment_settings = [
	'enabled'                 => true,
	'amount_mode'             => 'fixed',
	'amount'                  => 401,
	'amount_min'              => 1,
	'amount_max'              => 10000000,
	'amount_field'            => '',
	'suggested_amounts'       => [ 300, 500 ],
	'currency'                => 'TWD',
	'payment_methods'         => [ 'CreditCard' ],
	'cc_installments'         => [ '0', '3', '6' ],
	'simple_mode'             => true,
	'button_text'             => '',
	'allow_unpaid_submission' => false,
	'unpaid_button_text'      => '',
	'add_payment_summary'     => false,
	'payment_subject_prefix'  => '',
];
update_post_meta( $smoke_form_id, '_slp_payment_settings', $payment_settings );

$GLOBALS['wpcf7_contact_form'] = $smoke_form;
$tag = new WPCF7_FormTag( [ 'type' => 'shopline_payment', 'name' => 'shopline_payment', 'raw_values' => [], 'values' => [] ] );
$fixed_payment_tag_html = mxp_slp_form_tag_handler( $tag );
unset( $GLOBALS['wpcf7_contact_form'] );
$assert( str_contains( $fixed_payment_tag_html, 'data-sdk-amount="40100"' ), 'fixed amount SDK widget exposes amount in cents' );
$assert( str_contains( $fixed_payment_tag_html, 'data-cc-installments="[&quot;0&quot;,&quot;3&quot;,&quot;6&quot;]"' ), 'payment widget exposes credit-card installments' );

$payment_settings['amount_mode'] = 'user_input';
$payment_settings['amount'] = 0;
update_post_meta( $smoke_form_id, '_slp_payment_settings', $payment_settings );

$GLOBALS['wpcf7_contact_form'] = $smoke_form;
$payment_tag_html = mxp_slp_form_tag_handler( $tag );
unset( $GLOBALS['wpcf7_contact_form'] );
$assert( str_contains( $payment_tag_html, 'data-allow-unpaid-submission="0"' ), 'new user-input forms require payment by default' );
$assert( str_contains( $payment_tag_html, 'name="slp_amount"' ) && str_contains( $payment_tag_html, ' required' ), 'payment-only amount input is required' );
$assert( str_contains( $payment_tag_html, 'data-cc-installments="[&quot;0&quot;,&quot;3&quot;,&quot;6&quot;]"' ), 'user-input widget preserves credit-card installments' );

$payment_settings['allow_unpaid_submission'] = true;
$payment_settings['unpaid_button_text'] = 'Contact first';
$payment_settings['add_payment_summary'] = true;
$payment_settings['payment_subject_prefix'] = 'Payment received';
update_post_meta( $smoke_form_id, '_slp_payment_settings', $payment_settings );
$GLOBALS['wpcf7_contact_form'] = $smoke_form;
$optional_payment_tag_html = mxp_slp_form_tag_handler( $tag );
unset( $GLOBALS['wpcf7_contact_form'] );
$assert( str_contains( $optional_payment_tag_html, 'data-allow-unpaid-submission="1"' ), 'optional payment is enabled only by explicit per-form setting' );
$assert( str_contains( $optional_payment_tag_html, 'data-unpaid-button-text="Contact first"' ), 'optional-payment native button label is configurable' );
$assert( ! preg_match( '/name="slp_amount"[^>]* required/', $optional_payment_tag_html ), 'optional-payment amount input is not required' );

$stored_data = MXP_SLP_Request_Builder::prepare_stored_posted_data( [
	'your-email'            => 'buyer@example.com',
	'_wpcf7'                => (string) $smoke_form_id,
	'_slp_form_payment'     => '1',
	'cf-turnstile-response' => 'temporary-token',
	'mxp_hp_pow'            => 'proof',
], $smoke_form_id );
$assert( [ 'your-email' => 'buyer@example.com' ] === $stored_data, 'order persistence removes transport and anti-spam fields' );

$storage_filter = static function( array $data ): array {
	unset( $data['site-decoy'] );
	return $data;
};
add_filter( 'mxp_slp_stored_posted_data', $storage_filter );
$site_filtered_data = MXP_SLP_Request_Builder::prepare_stored_posted_data( [
	'your-email' => 'buyer@example.com',
	'site-decoy' => 'bot@example.com',
], $smoke_form_id );
remove_filter( 'mxp_slp_stored_posted_data', $storage_filter );
$assert( ! isset( $site_filtered_data['site-decoy'] ), 'site code can minimize additional stored fields through the public filter' );

$base_mail = [
	'subject'  => 'Original subject',
	'body'     => 'Original body',
	'use_html' => false,
];
$plain_mail = MXP_SLP_Mail_Handler::prepare_admin_mail(
	$base_mail,
	0,
	$smoke_form_id,
	[ 'add_payment_summary' => false ],
	[]
);
$assert( $base_mail === $plain_mail, 'payment summary is opt-in and leaves existing CF7 mail unchanged by default' );

$html_summary_mail = MXP_SLP_Mail_Handler::prepare_admin_mail(
	[
		'subject'  => 'Original subject',
		'body'     => '<p>Original body</p>',
		'use_html' => true,
	],
	0,
	$smoke_form_id,
	[
		'add_payment_summary'    => true,
		'payment_subject_prefix' => 'Payment received',
	],
	[]
);
$assert( str_contains( $html_summary_mail['body'], '<table role="presentation"' ), 'HTML payment summaries use structured email-safe markup' );
$assert( str_contains( $html_summary_mail['body'], '[_slp_trade_order_id]' ), 'HTML payment summaries include transaction mail tags' );

$mail_token = MXP_SLP_Security::generate_order_token();
$mail_order_id = MXP_SLP_Order::create( [
	'token'          => $mail_token,
	'session_id'     => 'smoke-mail-session',
	'reference_id'   => $mail_token,
	'form_id'        => $smoke_form_id,
	'posted_data'    => [
		'your-name'    => '付款測試',
		'your-email'   => 'buyer@example.com',
		'your-subject' => '顧問需求',
		'your-message' => '測試付款通知',
	],
	'amount'         => 401,
	'currency'       => 'TWD',
	'status'         => 'SUCCEEDED',
	'payment_method' => 'CreditCard',
	'trade_order_id' => 'smoke-mail-trade',
	'mail_sent'      => false,
	'retry_count'    => 0,
	'referer_url'    => home_url( '/' ),
] );
if ( is_int( $mail_order_id ) && $mail_order_id > 0 ) {
	$captured_mail = null;
	$intercept_mail = static function( $return, array $attributes ) use ( &$captured_mail ) {
		$captured_mail ??= $attributes;
		return true;
	};
	$site_mail_filter = static function( array $mail ): array {
		$mail['body'] .= "\nSite hook marker";
		return $mail;
	};
	add_filter( 'pre_wp_mail', $intercept_mail, 10, 2 );
	add_filter( 'mxp_slp_admin_mail', $site_mail_filter );
	$mail_sent = MXP_SLP_Mail_Handler::send_payment_confirmation( $mail_token );
	remove_filter( 'mxp_slp_admin_mail', $site_mail_filter );
	remove_filter( 'pre_wp_mail', $intercept_mail, 10 );

	$captured_subject = (string) ( $captured_mail['subject'] ?? '' );
	$captured_message = (string) ( $captured_mail['message'] ?? '' );
	$assert( $mail_sent, 'paid order notification is sent through the configured CF7 mail' );
	$assert( str_contains( $captured_subject, '[Payment received]' ), 'configured paid-notification subject prefix is applied' );
	$assert( str_contains( $captured_subject, get_the_title( $mail_order_id ) ), 'paid order notification subject contains the order number' );
	$assert( str_contains( $captured_message, 'NT$ 401' ), 'paid order notification contains the payment amount' );
	$assert( str_contains( $captured_message, '信用卡' ), 'paid order notification contains the payment method' );
	$assert( str_contains( $captured_message, 'smoke-mail-trade' ), 'paid order notification contains the trade order ID' );
	$assert( str_contains( $captured_message, 'Site hook marker' ), 'site code can customize the administrator mail through the public filter' );
	wp_delete_post( $mail_order_id, true );
} else {
	$assert( false, 'paid order notification test order can be created' );
}

$normalized_installments = MXP_SLP_Request_Builder::normalize_settings( [
	'cc_installments' => [ 3, '6', 'invalid', '6' ],
] );
$assert( [ '3', '6' ] === $normalized_installments['cc_installments'], 'credit-card installments normalize to unique strings' );

$order_type = get_post_type_object( 'slp_order' );
$expected_menu_parent = version_compare( WPCF7_VERSION, '6.2', '>=' ) ? 'wpcf7-dashboard' : 'wpcf7';
$assert( $order_type && $expected_menu_parent === $order_type->show_in_menu, 'order menu follows the active CF7 admin parent slug' );
$assert( $order_type && 'manage_options' === $order_type->cap->edit_posts, 'order list requires administrator capability' );
$assert( $order_type && 'do_not_allow' === $order_type->cap->create_posts, 'orders cannot be manually created in wp-admin' );
$assert( $order_type && 'do_not_allow' === $order_type->cap->delete_posts, 'orders cannot be bulk deleted in wp-admin' );

require_once WP_PLUGIN_DIR . '/mxp-cf7-shopline-payment/admin/class-settings.php';
$sanitized_settings = MXP_SLP_Settings::get_instance()->sanitize_settings( [
	'environment'         => 'production',
	'sandbox_merchant_id' => 'sandbox-merchant',
	'sandbox_client_key'  => 'sandbox-client',
	'live_merchant_id'    => 'live-merchant',
	'live_client_key'     => 'live-client',
] );
$assert( 'sandbox-merchant' === $sanitized_settings['sandbox_merchant_id'], 'sandbox credentials survive an environment switch' );
$assert( 'live-merchant' === $sanitized_settings['live_merchant_id'], 'live credentials save independently' );
$assert( ! array_key_exists( 'default_payment_methods', $sanitized_settings ), 'unused global payment method setting is removed' );
$assert( true === $sanitized_settings['_migrated_live_keys'], 'credential migration marker survives settings saves' );

require_once WP_PLUGIN_DIR . '/mxp-cf7-shopline-payment/admin/class-payment-panel.php';
ob_start();
MXP_SLP_Payment_Panel::get_instance()->render_panel( $smoke_form );
$payment_panel_html = ob_get_clean();
$assert( false !== strpos( $payment_panel_html, 'value="3"  checked' ), 'payment panel restores checked 3-installment option' );
$assert( false !== strpos( $payment_panel_html, 'value="6"  checked' ), 'payment panel restores checked 6-installment option' );
$assert( str_contains( $payment_panel_html, 'name="slp_payment[allow_unpaid_submission]"' ), 'payment panel exposes explicit optional-payment capability' );
$assert( str_contains( $payment_panel_html, 'name="slp_payment[add_payment_summary]"' ), 'payment panel exposes opt-in mail summary setting' );

$api = MXP_SLP_API::get_instance();
$assert( is_bool( $api->has_credentials() ), 'credential readiness check returns a boolean' );

$request = MXP_SLP_Request_Builder::build_session_request(
	0,
	[
		'your-email' => 'buyer@example.com',
		'your-name'  => '王小明',
		'your-tel'   => '0912345678',
	],
	str_repeat( 'b', 32 ),
	home_url( '/slp-payment-return/?token=' . str_repeat( 'b', 32 ) )
);

$assert( [ 'CreditCard' ] === ( $request['allowPaymentMethodList'] ?? [] ), 'payment methods fall back to CreditCard' );
$assert( 0 === ( $request['amount']['value'] ?? null ), 'missing form amount remains explicit in request builder' );
$assert( '+886912345678' === ( $request['customer']['personalInfo']['phone'] ?? '' ), 'Taiwan mobile numbers are normalized' );

$order_id = MXP_SLP_Order::create( [
	'token'        => str_repeat( 'c', 32 ),
	'session_id'   => 'smoke-session',
	'reference_id' => str_repeat( 'c', 32 ),
	'form_id'      => 0,
	'posted_data'  => [ 'your-email' => 'buyer@example.com' ],
	'amount'       => 100,
	'currency'     => 'TWD',
	'status'       => 'CREATED',
	'mail_sent'    => false,
	'retry_count'  => 0,
	'referer_url'  => home_url( '/' ),
] );

$assert( is_int( $order_id ) && $order_id > 0, 'order can be created' );
if ( is_int( $order_id ) && $order_id > 0 ) {
	$assert( 'SLP-' . str_pad( (string) $order_id, 6, '0', STR_PAD_LEFT ) === get_the_title( $order_id ), 'order number is derived uniquely from post ID' );
	$assert( $order_id === MXP_SLP_Order::find_by_token( str_repeat( 'c', 32 ) ), 'order can be found by token' );
	$assert( $order_id === MXP_SLP_Order::find_by_session_id( 'smoke-session' ), 'order can be found by session id' );
	$assert( MXP_SLP_Order::update_status( $order_id, 'PENDING' ), 'order transitions from CREATED to PENDING' );
	$assert( MXP_SLP_Order::update_status( $order_id, 'SUCCEEDED' ), 'order transitions from PENDING to SUCCEEDED' );
	$assert( MXP_SLP_Order::update_status( $order_id, 'REFUND_PENDING' ), 'successful order transitions to refund pending' );
	$assert( MXP_SLP_Order::update_status( $order_id, 'PARTIALLY_REFUNDED' ), 'refund pending order supports partial refund completion' );
	$assert( ! MXP_SLP_Order::update_status( $order_id, 'FAILED' ), 'paid order does not regress to FAILED' );
	wp_delete_post( $order_id, true );
}

$old_event_key = '_slp_evt_' . substr( md5( 'old-smoke-event' ), 0, 16 );
update_option( $old_event_key, time() - ( 91 * DAY_IN_SECONDS ), false );
MXP_SLP_Loader::get_instance()->cleanup_expired_orders();
$assert( false === get_option( $old_event_key, false ), 'cleanup removes old webhook event dedupe records' );

if ( $smoke_form_id > 0 ) {
	wp_delete_post( $smoke_form_id, true );
}

if ( $failures ) {
	foreach ( $failures as $failure ) {
		WP_CLI::error( $failure, false );
	}
	WP_CLI::halt( 1 );
}

WP_CLI::success( 'MXP CF7 Shopline Payment smoke checks passed.' );
