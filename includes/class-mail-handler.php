<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MXP_SLP_Mail_Handler {

	public static function send_payment_confirmation( string $order_token ): bool {
		$order_id = MXP_SLP_Order::find_by_token( $order_token );
		if ( ! $order_id || get_post_meta( $order_id, '_slp_mail_sent', true ) ) {
			return false;
		}

		$lock_key = 'mail:' . $order_id;
		$lock_token = MXP_SLP_Security::acquire_lock( $lock_key, 120 );
		if ( false === $lock_token ) {
			return false;
		}

		$tag_filter = null;
		$special_filter = null;

		try {
			if ( get_post_meta( $order_id, '_slp_mail_sent', true ) ) {
				return false;
			}

			$form_id     = (int) get_post_meta( $order_id, '_slp_form_id', true );
			$posted_data = get_post_meta( $order_id, '_slp_posted_data', true );
			if ( ! $form_id || ! is_array( $posted_data ) ) {
				return false;
			}

			$contact_form = wpcf7_contact_form( $form_id );
			if ( ! $contact_form ) {
				return false;
			}

			$slp_data = [
				'amount'         => get_post_meta( $order_id, '_slp_amount', true ),
				'order_number'   => get_the_title( $order_id ),
				'payment_method' => get_post_meta( $order_id, '_slp_payment_method', true ),
				'session_id'     => get_post_meta( $order_id, '_slp_session_id', true ),
				'trade_order_id' => get_post_meta( $order_id, '_slp_trade_order_id', true ),
			];

			$tag_filter = static function( $replaced, $submitted, $html, $mail_tag ) use ( $posted_data ) {
				if ( null === $replaced || '' === $replaced ) {
					$field_name = $mail_tag->field_name();
					if ( isset( $posted_data[ $field_name ] ) ) {
						$value = $posted_data[ $field_name ];
						if ( is_array( $value ) ) {
							$value = implode( ', ', $value );
						}
						return $html ? esc_html( $value ) : $value;
					}
				}
				return $replaced;
			};

			$special_filter = static function( $output, $name, $html, $mail_tag ) use ( $slp_data ) {
				return match ( $name ) {
					'_slp_amount'         => 'NT$ ' . number_format( (int) $slp_data['amount'] ),
					'_slp_order_number'   => $slp_data['order_number'],
					'_slp_payment_method' => MXP_SLP_Request_Builder::get_method_label( $slp_data['payment_method'] ),
					'_slp_session_id'     => $slp_data['session_id'],
					'_slp_trade_order_id' => $slp_data['trade_order_id'],
					default               => $output,
				};
			};

			add_filter( 'wpcf7_mail_tag_replaced', $tag_filter, 10, 4 );
			add_filter( 'wpcf7_special_mail_tags', $special_filter, 20, 4 );

			$settings = MXP_SLP_Request_Builder::get_form_settings( $form_id );
			$mail_prop = $contact_form->prop( 'mail' );
			if ( $mail_prop ) {
				$mail_prop = self::prepare_admin_mail( $mail_prop, $order_id, $form_id, $settings, $slp_data );
			}
			$sent = $mail_prop ? (bool) WPCF7_Mail::send( $mail_prop, 'mail' ) : false;

			$mail_2 = $contact_form->prop( 'mail_2' );
			if ( $mail_2 && ! empty( $mail_2['active'] ) ) {
				WPCF7_Mail::send( $mail_2, 'mail_2' );
			}

			if ( class_exists( 'Flamingo_Inbound_Message' ) ) {
				Flamingo_Inbound_Message::add( [
					'channel' => 'contact-form-7',
					'subject' => $contact_form->title(),
					'from'    => $posted_data['your-email'] ?? $posted_data['email'] ?? '',
					'fields'  => $posted_data,
					'meta'    => [
						'slp_order_number'   => get_the_title( $order_id ),
						'slp_amount'         => $slp_data['amount'],
						'slp_payment_method' => $slp_data['payment_method'],
						'slp_status'         => 'SUCCEEDED',
					],
				] );
			}

			do_action( 'mxp_slp_payment_confirmed', $order_token, $order_id );
			if ( $sent ) {
				update_post_meta( $order_id, '_slp_mail_sent', time() );
			}

			return $sent;
		} finally {
			if ( $tag_filter ) {
				remove_filter( 'wpcf7_mail_tag_replaced', $tag_filter, 10 );
			}
			if ( $special_filter ) {
				remove_filter( 'wpcf7_special_mail_tags', $special_filter, 20 );
			}
			MXP_SLP_Security::release_lock( $lock_key, $lock_token );
		}
	}

	public static function prepare_admin_mail(
		array $mail,
		int $order_id,
		int $form_id,
		array $settings,
		array $slp_data
	): array {
		if ( ! empty( $settings['add_payment_summary'] ) ) {
			$mail = self::add_payment_summary( $mail, $settings );
		}

		/**
		 * Filters the administrator email immediately before CF7 sends it.
		 *
		 * @param array $mail     CF7 mail properties.
		 * @param int   $order_id Payment order post ID.
		 * @param int   $form_id  Contact Form 7 form ID.
		 * @param array $settings Effective payment settings.
		 * @param array $slp_data Payment mail-tag values.
		 */
		$filtered = apply_filters( 'mxp_slp_admin_mail', $mail, $order_id, $form_id, $settings, $slp_data );

		return is_array( $filtered ) ? $filtered : $mail;
	}

	private static function add_payment_summary( array $mail, array $settings ): array {
		$prefix = trim( (string) ( $settings['payment_subject_prefix'] ?? '' ) );
		if ( '' !== $prefix ) {
			$original_subject = trim( (string) ( $mail['subject'] ?? '' ) );
			$mail['subject'] = '[' . $prefix . '] [_slp_order_number] [_slp_amount]';
			if ( '' !== $original_subject ) {
				$mail['subject'] .= ' — ' . $original_subject;
			}
		}

		$heading = esc_html__( '付款成功', 'mxp-cf7-slp' );
		$labels = [
			'order'   => esc_html__( '訂單編號', 'mxp-cf7-slp' ),
			'amount'  => esc_html__( '付款金額', 'mxp-cf7-slp' ),
			'method'  => esc_html__( '付款方式', 'mxp-cf7-slp' ),
			'trade'   => esc_html__( '交易編號', 'mxp-cf7-slp' ),
			'session' => esc_html__( 'Session ID', 'mxp-cf7-slp' ),
		];

		if ( ! empty( $mail['use_html'] ) ) {
			$summary = '<h2>' . $heading . '</h2>'
				. '<table role="presentation" style="border-collapse:collapse;margin:0 0 20px">'
				. '<tr><th style="padding:4px 16px 4px 0;text-align:left">' . $labels['order'] . '</th><td>[_slp_order_number]</td></tr>'
				. '<tr><th style="padding:4px 16px 4px 0;text-align:left">' . $labels['amount'] . '</th><td>[_slp_amount]</td></tr>'
				. '<tr><th style="padding:4px 16px 4px 0;text-align:left">' . $labels['method'] . '</th><td>[_slp_payment_method]</td></tr>'
				. '<tr><th style="padding:4px 16px 4px 0;text-align:left">' . $labels['trade'] . '</th><td>[_slp_trade_order_id]</td></tr>'
				. '<tr><th style="padding:4px 16px 4px 0;text-align:left">' . $labels['session'] . '</th><td>[_slp_session_id]</td></tr>'
				. '</table>';
		} else {
			$summary = wp_strip_all_tags( $heading ) . "\n"
				. wp_strip_all_tags( $labels['order'] ) . "：[_slp_order_number]\n"
				. wp_strip_all_tags( $labels['amount'] ) . "：[_slp_amount]\n"
				. wp_strip_all_tags( $labels['method'] ) . "：[_slp_payment_method]\n"
				. wp_strip_all_tags( $labels['trade'] ) . "：[_slp_trade_order_id]\n"
				. wp_strip_all_tags( $labels['session'] ) . '：[_slp_session_id]';
		}

		$original_body = trim( (string) ( $mail['body'] ?? '' ) );
		$mail['body'] = $summary . ( '' !== $original_body ? "\n\n" . $original_body : '' );

		/**
		 * Filters the generated payment-summary email.
		 *
		 * @param array $mail     CF7 mail properties with the summary prepended.
		 * @param array $settings Effective payment settings.
		 */
		$filtered = apply_filters( 'mxp_slp_payment_summary_mail', $mail, $settings );

		return is_array( $filtered ) ? $filtered : $mail;
	}
}
