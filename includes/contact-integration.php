<?php
/**
 * 邮件表单集成
 *
 * 1. 为常见联系表单自动插入 Opt-in 勾选框（可选）
 * 2. 提供短代码，便于任意表单手动插入
 * 3. 捕获 be_ajax_send_mail 中的营销订阅选择并写入审计日志
 */

defined( 'ABSPATH' ) || exit;

/**
 * 通用隐私同意勾选框短代码：[beoptin_consent_checkbox]
 */
function beoptin_shortcode_consent_checkbox() {
	$options = beoptin_options();
	if ( empty( $options['enabled'] ) ) {
		return '';
	}

	$html  = '<div class="item item-consent">';
	$html .= '<label class="consent-caption" for="beoptin-consent">';
	$html .= '<input type="checkbox" id="beoptin-consent" class="consent" name="consent" value="1" required />';
	$html .= '<span>' . esc_html__( '我已阅读并同意', 'be-optin' ) . ' <a href="' . esc_url( beoptin_policy_url( 'combined' ) ) . '">' . esc_html__( '隐私及Cookie政策', 'be-optin' ) . '</a></span>';
	$html .= '</label></div>';

	return $html;
}
add_shortcode( 'beoptin_consent_checkbox', 'beoptin_shortcode_consent_checkbox' );

/**
 * 营销邮件订阅勾选框短代码：[beoptin_email_subscribe_checkbox]
 */
function beoptin_shortcode_subscribe_checkbox() {
	$options = beoptin_options();
	if ( empty( $options['enabled'] ) ) {
		return '';
	}

	$html  = '<div class="item item-subscribe">';
	$html .= '<label class="subscribe-caption" for="beoptin-subscribe">';
	$html .= '<input type="checkbox" id="beoptin-subscribe" class="subscribe" name="subscribe" value="1" />';
	$html .= '<span>' . wp_kses_post( $options['email_consent_text'] ) . ' <a href="' . esc_url( beoptin_policy_url( 'combined' ) ) . '">' . esc_html__( '隐私及Cookie政策', 'be-optin' ) . '</a></span>';
	$html .= '</label></div>';

	return $html;
}
add_shortcode( 'beoptin_email_subscribe_checkbox', 'beoptin_shortcode_subscribe_checkbox' );

/**
 * 自动注入前端脚本。
 */
function beoptin_contact_integration_assets() {
	if ( is_admin() ) {
		return;
	}

	$options = beoptin_options();
	if ( empty( $options['enabled'] ) ) {
		return;
	}

	$handle = 'beoptin-contact-integration';
	wp_enqueue_script(
		$handle,
		BE_OPTIN_PLUGIN_URL . 'assets/js/contact-integration.js',
		array(),
		beoptin_asset_version( 'assets/js/contact-integration.js' ),
		true
	);

	$config = array(
		'consentText'  => __( '我已阅读并同意', 'be-optin' ),
		'subscribeText'=> $options['email_consent_text'],
		'policyText'   => __( '隐私及Cookie政策', 'be-optin' ),
		'policyUrl'    => beoptin_policy_url( 'combined' ),
		'skipInject'   => function_exists( 'be_opt_in_contact_consent_field' ) || function_exists( 'beoptin_email_subscribe_field' ) ? 1 : 0,
	);

	wp_localize_script( $handle, 'beoptinContact', $config );
}
add_action( 'wp_enqueue_scripts', 'beoptin_contact_integration_assets' );

/**
 * 捕获现有主题 be_ajax_send_mail 的营销订阅选择。
 * 当前主题已自带日志写入时跳过，避免重复。
 */
function beoptin_capture_contact_subscribe() {
	if ( function_exists( 'be_optin_log_email_consent' ) ) {
		return;
	}
	if ( empty( $_POST['data'] ) ) {
		return;
	}

	$data = wp_unslash( $_POST['data'] );
	if ( ! is_array( $data ) || empty( $data['subscribe'] ) || empty( $data['email'] ) ) {
		return;
	}

	$email = sanitize_email( $data['email'] );
	if ( ! is_email( $email ) ) {
		return;
	}

	beoptin_log_email_consent( $email, true, array( 'marketing' ), 'contact_form_plugin' );
}
add_action( 'wp_ajax_be_ajax_send_mail', 'beoptin_capture_contact_subscribe', 5 );
add_action( 'wp_ajax_nopriv_be_ajax_send_mail', 'beoptin_capture_contact_subscribe', 5 );
