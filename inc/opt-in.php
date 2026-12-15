<?php
/**
 * Opt-in 合规弹窗子模块
 *
 * 纯主题层实现，不依赖第三方 Cookie 插件。
 * 配置存入 wp_options（option key: beoptin_options）；审计模块独立使用 wp_optin_consent_log。
 *
 * 模块结构：
 * - 后台独立菜单与设置页
 * - 前端弹窗 HTML / CSS / JS 按需加载
 * - 追踪脚本按 Cookie 状态挂载
 *
 * 多语言预留：默认文案使用 __()，可接入 WPML / Polylang 或使用 beoptin_options 过滤。
 *
 * 扩展点：
 * - beoptin_options                 覆盖配置（适合多语言 / 分站）
 * - beoptin_frontend_config         覆盖前端 JS 配置
 * - beoptin_tracking_scripts_raw    覆盖追踪脚本文本
 * - beoptin_allowed_script_html     扩展脚本白名单
 * - beoptin_before_dialog / beoptin_after_dialog 在弹窗前后注入内容
 * - beoptin_allow_domains             覆盖必要第三方域名白名单
 * - beoptin_suspicious_script_patterns 覆盖统计内联脚本识别特征
 * - beoptin_site_hosts                覆盖本站域名列表
 * - beoptin_processed_html            拦截处理完成后再次改写 HTML
 * - beoptin_csp_allowed_sources       覆盖 CSP 放行来源
 * - beoptin_csp_policy                覆盖最终 CSP 策略
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/strict-blocker.php';
require_once __DIR__ . '/audit.php';

/**
 * 静态资源版本号：按文件修改时间自动破缓存。
 */
function beoptin_asset_version( $relative_path ) {
	$file = BE_OPTIN_PLUGIN_DIR . '/' . ltrim( $relative_path, '/' );

	return file_exists( $file ) ? (string) filemtime( $file ) : '1.0.0';
}

/**
 * 颜色清洗：支持 #hex / rgb() / rgba()。
 */
function beoptin_sanitize_color( $color ) {
	$color = trim( (string) $color );
	$hex   = sanitize_hex_color( $color );
	if ( $hex ) {
		return $hex;
	}

	if ( preg_match( '/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}\s*(,\s*(0|1|0?\.\d+)\s*)?\)$/i', $color ) ) {
		return $color;
	}

	return '';
}

/**
 * 默认配置
 */
function beoptin_defaults() {
	return array(
		'enabled'          => 0,
		'strict_mode'      => 1,
		'allow_domains'    => '',
		'title'            => __( '我们重视您的隐私', 'be-optin' ),
		'content'          => __( "本网站仅启用维持网站正常运行所必需的 Cookie。如需使用访问统计、用户行为分析等追踪技术，需要获得您的明确同意。\n\n若您同意，我们将收集相关访问信息用于站点优化；您有权拒绝，拒绝不会影响网站基础浏览功能。您可随时调整偏好设置。", 'be-optin' ),
		'email_consent_text' => __( '我已阅读并同意接收营销邮件，并同意', 'be-optin' ),
		'accept_text'      => __( '同意', 'be-optin' ),
		'reject_text'      => __( '拒绝', 'be-optin' ),
		'days'             => 180,
		'privacy_page'     => 0,
		'cookie_page'      => 0,
		'combined_policy_page' => 0,
		'policy_version'   => 8,
		'position'         => 'banner',
		'primary'          => '#00a3ff',
		'text'             => '#ffffff',
		'background'       => 'rgba(0, 72, 180, 0.52)',
		'tracking_scripts' => '',
	);
}

/**
 * 读取配置并合并默认值
 */
function beoptin_options() {
	$options = wp_parse_args( get_option( 'beoptin_options', array() ), beoptin_defaults() );

	return apply_filters( 'beoptin_options', $options );
}

/**
 * 后台保存时的数据校验与清洗
 */
function beoptin_sanitize_options( $input ) {
	$defaults = beoptin_defaults();
	$input    = is_array( $input ) ? wp_unslash( $input ) : array();
	$out      = array();

	$out['enabled']      = ! empty( $input['enabled'] ) ? 1 : 0;
	$out['strict_mode']  = ! empty( $input['strict_mode'] ) ? 1 : 0;
	$out['allow_domains'] = isset( $input['allow_domains'] ) ? beoptin_sanitize_domains( $input['allow_domains'] ) : '';
	$out['title']        = isset( $input['title'] ) ? sanitize_text_field( $input['title'] ) : $defaults['title'];
	$out['content']      = isset( $input['content'] ) ? wp_kses_post( $input['content'] ) : $defaults['content'];
	$out['email_consent_text'] = isset( $input['email_consent_text'] ) ? wp_kses_post( $input['email_consent_text'] ) : $defaults['email_consent_text'];
	$out['accept_text']  = isset( $input['accept_text'] ) ? sanitize_text_field( $input['accept_text'] ) : $defaults['accept_text'];
	$out['reject_text']  = isset( $input['reject_text'] ) ? sanitize_text_field( $input['reject_text'] ) : $defaults['reject_text'];
	$out['days']         = isset( $input['days'] ) ? min( 3650, max( 1, absint( $input['days'] ) ) ) : $defaults['days'];
	$out['privacy_page'] = isset( $input['privacy_page'] ) ? absint( $input['privacy_page'] ) : 0;
	$out['cookie_page']  = isset( $input['cookie_page'] ) ? absint( $input['cookie_page'] ) : 0;
	$out['combined_policy_page'] = isset( $input['combined_policy_page'] ) ? absint( $input['combined_policy_page'] ) : 0;
	$out['policy_version'] = isset( $input['policy_version'] ) ? absint( $input['policy_version'] ) : $defaults['policy_version'];

	$position       = isset( $input['position'] ) ? sanitize_key( $input['position'] ) : 'banner';
	$out['position'] = in_array( $position, array( 'banner', 'modal' ), true ) ? $position : 'banner';

	$out['primary']    = isset( $input['primary'] ) ? sanitize_hex_color( $input['primary'] ) : $defaults['primary'];
	$out['text']       = isset( $input['text'] ) ? sanitize_hex_color( $input['text'] ) : $defaults['text'];
	$out['background'] = isset( $input['background'] ) ? beoptin_sanitize_color( $input['background'] ) : $defaults['background'];

	if ( ! $out['primary'] ) {
		$out['primary'] = $defaults['primary'];
	}
	if ( ! $out['text'] ) {
		$out['text'] = $defaults['text'];
	}
	if ( ! $out['background'] ) {
		$out['background'] = $defaults['background'];
	}

	// 追踪脚本允许管理员（unfiltered_html）原样保存；其他角色降级为 wp_kses_post。
	if ( isset( $input['tracking_scripts'] ) ) {
		$out['tracking_scripts'] = current_user_can( 'unfiltered_html' )
			? $input['tracking_scripts']
			: wp_kses_post( $input['tracking_scripts'] );
	} else {
		$out['tracking_scripts'] = $defaults['tracking_scripts'];
	}

	return $out;
}

/**
 * 允许输出到页面的追踪脚本标签白名单
 */
function beoptin_allowed_script_html() {
	return apply_filters(
		'beoptin_allowed_script_html',
		array(
			'script'   => array(
				'type'      => true,
				'src'       => true,
				'async'     => true,
				'defer'     => true,
				'id'        => true,
				'class'     => true,
				'data-*'    => true,
			),
			'noscript' => array(),
			'img'      => array(
				'src'   => true,
				'alt'   => true,
				'width' => true,
				'height' => true,
				'style' => true,
			),
			'iframe'   => array(
				'src'             => true,
				'width'           => true,
				'height'          => true,
				'frameborder'     => true,
				'allow'           => true,
				'allowfullscreen' => true,
				'title'           => true,
				'loading'         => true,
			),
			'div'      => array(
				'id'    => true,
				'class' => true,
				'style' => true,
			),
		)
	);
}

/**
 * 获取经过白名单过滤的追踪脚本
 */
function beoptin_get_tracking_scripts() {
	$options = beoptin_options();
	$scripts = apply_filters( 'beoptin_tracking_scripts_raw', $options['tracking_scripts'], $options );

	return wp_kses( $scripts, beoptin_allowed_script_html() );
}

/**
 * 当前访客的同意状态：accepted / rejected / ''
 */
function beoptin_current_consent() {
	if ( ! isset( $_COOKIE['beoptin_consent'] ) ) {
		return '';
	}

	$value = sanitize_key( wp_unslash( $_COOKIE['beoptin_consent'] ) );

	return in_array( $value, array( 'accepted', 'rejected' ), true ) ? $value : '';
}

/**
 * 管理员前台强制预览弹窗：?beoptin_preview=1
 */
function beoptin_force_preview() {
	return isset( $_GET['beoptin_preview'] ) && current_user_can( 'manage_options' );
}

/**
 * 前台重新打开偏好设置：?beoptin_reopen=1
 */
function beoptin_force_reopen() {
	return isset( $_GET['beoptin_reopen'] ) && '1' === (string) sanitize_text_field( wp_unslash( $_GET['beoptin_reopen'] ) );
}

/**
 * 无 JS 兜底：通过 URL 参数写入同意 Cookie。
 */
function beoptin_handle_query_consent() {
	if ( is_admin() || ! isset( $_GET['beoptin_action'] ) ) {
		return;
	}

	$action = sanitize_key( wp_unslash( $_GET['beoptin_action'] ) );
	if ( ! in_array( $action, array( 'accept', 'reject' ), true ) ) {
		return;
	}

	$options = beoptin_options();
	if ( empty( $options['enabled'] ) ) {
		return;
	}

	$value = 'accept' === $action ? 'accepted' : 'rejected';
	$days  = absint( $options['days'] );

	setcookie( 'beoptin_consent', $value, time() + ( $days * DAY_IN_SECONDS ), '/', '', is_ssl(), false );
	$_COOKIE['beoptin_consent'] = $value;

	if ( function_exists( 'beoptin_log_cookie_consent' ) ) {
		$version = function_exists( 'beoptin_audit_current_text_version' ) ? beoptin_audit_current_text_version( 'cookie' ) : '';
		$scope   = 'accepted' === $value ? array( 'analytics', 'marketing' ) : array();
		beoptin_log_cookie_consent( $value, $scope, $version, 'accept' === $action ? 'accept' : 'reject' );
	}

	wp_safe_redirect( remove_query_arg( array( 'beoptin_action', 'beoptin_reopen' ) ) );
	exit;
}

/**
 * 修复伪静态未启用时政策 slug 返回 404 的问题。
 */
function beoptin_redirect_policy_slugs() {
	if ( ! is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}

	$path = parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
	$slug = trim( (string) $path, '/' );

	$map = array(
		'privacy-policy'         => 'privacy_page',
		'cookie-policy'          => 'cookie_page',
		'privacy-cookie-policy'  => 'combined_policy_page',
	);

	if ( ! isset( $map[ $slug ] ) ) {
		return;
	}

	$options = beoptin_options();
	$page_id = absint( $options[ $map[ $slug ] ] );
	if ( ! $page_id ) {
		return;
	}

	wp_safe_redirect( get_permalink( $page_id ), 301 );
	exit;
}

/**
 * 政策页面默认内容。
 */
function beoptin_policy_page_content( $type ) {
	if ( 'cookie' === $type ) {
		return '<h2>Cookie 政策</h2>
<p>本网站使用 Cookie 维持基础功能，并在您明确同意后使用可选 Cookie 进行访问统计、用户行为分析与站点优化。</p>
<h3>1. 必要 Cookie</h3>
<p>必要 Cookie 用于保持登录状态、记住基础偏好、保障安全与防止滥用。此类 Cookie 不用于广告或用户画像，关闭后可能影响网站基础功能。</p>
<h3>2. 可选 Cookie</h3>
<p>可选 Cookie 仅在您点击“同意”后启用，用于了解访问来源、页面浏览情况与功能使用情况。您拒绝后，我们不会加载相关追踪技术。</p>
<h3>3. 如何管理 Cookie</h3>
<p>您可以点击页面右下角的“Cookie设置”随时重新选择同意或拒绝。您也可以通过浏览器设置清除或屏蔽 Cookie。</p>
<h3>4. 第三方服务</h3>
<p>若本站接入第三方统计、嵌入内容或服务，相关内容仅在您同意后加载。第三方服务可能按其自身政策处理数据。</p>
<h3>5. 更新说明</h3>
<p>本政策可能随网站功能调整而更新。更新后会在本页面公布。</p>';
	}

	return '<h2>隐私政策</h2>
<p>本网站重视您的隐私。我们仅在必要范围内处理和使用您的信息，并遵循最小化原则。</p>
<h3>1. 我们收集的信息</h3>
<p>基础浏览通常不需要您提供个人信息。为维持网站正常运行，我们可能使用必要 Cookie 记录基础状态；访问统计、用户行为分析等可选技术，仅在您明确同意后启用。</p>
<h3>2. 信息用途</h3>
<p>我们可能使用已收集的信息用于网站运行、安全维护、故障排查、访问统计和站点优化。我们不会将相关信息用于违法、欺诈或未经授权的目的。</p>
<h3>3. 同意与选择</h3>
<p>您有权同意或拒绝可选追踪技术。拒绝不会影响网站基础浏览功能。您可以随时通过页面右下角的“Cookie设置”调整偏好。</p>
<h3>4. 信息保存</h3>
<p>我们仅在实现相关目的所必需的期限内保存信息。Cookie 的保存期限以您在 Cookie 政策中看到的有效期或浏览器设置为准。</p>
<h3>5. 第三方服务</h3>
<p>本站使用的第三方统计、嵌入内容或其他服务，仅在您同意后加载。相关服务可能按照其隐私政策处理数据。</p>
<h3>6. 联系方式</h3>
<p>如您对本政策有疑问，可通过本站提供的联系方式与我们联系。</p>';
}

/**
 * 合并政策页面内容。
 */
function beoptin_combined_policy_page_content() {
	return beoptin_policy_page_content( 'privacy' ) . '<hr />' . beoptin_policy_page_content( 'cookie' );
}

/**
 * 创建或获取政策页面 ID。
 */
function beoptin_ensure_policy_page( $slug, $title, $content ) {
	$page = get_page_by_path( $slug, OBJECT, 'page' );
	if ( $page && 'trash' !== $page->post_status ) {
		return absint( $page->ID );
	}

	$page_id = wp_insert_post(
		array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'post_title'     => $title,
			'post_name'      => sanitize_title( $slug ),
			'post_content'   => $content,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		),
		true
	);

	return is_wp_error( $page_id ) ? 0 : absint( $page_id );
}

/**
 * 确保隐私政策和 Cookie 政策页面存在。
 */
function beoptin_ensure_policy_pages() {
	return array(
		'privacy'  => beoptin_ensure_policy_page( 'privacy-policy', __( '隐私政策', 'be-optin' ), beoptin_policy_page_content( 'privacy' ) ),
		'cookie'   => beoptin_ensure_policy_page( 'cookie-policy', __( 'Cookie 政策', 'be-optin' ), beoptin_policy_page_content( 'cookie' ) ),
		'combined' => beoptin_ensure_policy_page( 'privacy-cookie-policy', __( '隐私及Cookie政策', 'be-optin' ), beoptin_combined_policy_page_content() ),
	);
}

/**
 * 升级旧配置：更新文案、半透明底色并回填政策页面。
 */
function beoptin_maybe_migrate_options() {
	$stored  = get_option( 'beoptin_options', array() );
	$stored  = is_array( $stored ) ? $stored : array();
	$defaults = beoptin_defaults();
	$changed  = false;

	$version = absint( isset( $stored['policy_version'] ) ? $stored['policy_version'] : 0 );

	if ( $version < 2 ) {
		if ( empty( $stored['content'] ) || false !== strpos( $stored['content'], '本站使用必要 Cookie 保证基础功能' ) ) {
			$stored['content'] = $defaults['content'];
		}
		if ( empty( $stored['background'] ) || '#ffffff' === strtolower( trim( $stored['background'] ) ) ) {
			$stored['background'] = $defaults['background'];
		}
		$version = 2;
		$changed = true;
	}

	if ( $version < 3 ) {
		if ( empty( $stored['content'] ) || false !== strpos( $stored['content'], '详情参见' ) || false !== strpos( $stored['content'], '本站使用必要 Cookie 保证基础功能' ) ) {
			$stored['content'] = $defaults['content'];
		}
		$old_background = strtolower( trim( isset( $stored['background'] ) ? $stored['background'] : '' ) );
		if ( empty( $old_background ) || in_array( $old_background, array( '#ffffff', 'rgba(255, 255, 255, 0.92)' ), true ) ) {
			$stored['background'] = $defaults['background'];
		}
		$version = 3;
		$stored['policy_version'] = 3;
		$changed = true;
	}

	if ( $version < 4 ) {
		$old_background = strtolower( trim( isset( $stored['background'] ) ? $stored['background'] : '' ) );
		if ( in_array( $old_background, array( '#ffffff', 'rgba(255, 255, 255, 0.92)', 'rgba(34, 113, 177, 0.16)' ), true ) ) {
			$stored['background'] = $defaults['background'];
		}
		$version = 4;
		$stored['policy_version'] = 4;
		$changed = true;
	}

	if ( $version < 5 ) {
		$old_primary = strtolower( trim( isset( $stored['primary'] ) ? $stored['primary'] : '' ) );
		if ( empty( $old_primary ) || in_array( $old_primary, array( '#2271b1', '#175b91' ), true ) ) {
			$stored['primary'] = $defaults['primary'];
		}

		$old_text = strtolower( trim( isset( $stored['text'] ) ? $stored['text'] : '' ) );
		if ( empty( $old_text ) || '#1d2327' === $old_text ) {
			$stored['text'] = $defaults['text'];
		}

		$old_background = strtolower( trim( isset( $stored['background'] ) ? $stored['background'] : '' ) );
		if ( empty( $old_background ) || in_array( $old_background, array( '#ffffff', 'rgba(255, 255, 255, 0.92)', 'rgba(34, 113, 177, 0.16)', 'rgba(34, 113, 177, 0.38)' ), true ) ) {
			$stored['background'] = $defaults['background'];
		}

		$version = 5;
		$stored['policy_version'] = 5;
		$changed = true;
	}

	if ( $version < 6 ) {
		$old_background = strtolower( trim( isset( $stored['background'] ) ? $stored['background'] : '' ) );
		if ( in_array( $old_background, array( '#ffffff', 'rgba(255, 255, 255, 0.92)', 'rgba(34, 113, 177, 0.16)', 'rgba(34, 113, 177, 0.38)', 'rgba(0, 95, 200, 0.92)' ), true ) ) {
			$stored['background'] = $defaults['background'];
		}
		$version = 6;
		$stored['policy_version'] = 6;
		$changed = true;
	}

	if ( $version < 7 ) {
		$old_background = strtolower( trim( isset( $stored['background'] ) ? $stored['background'] : '' ) );
		if ( 'rgba(0, 72, 180, 0.88)' === $old_background ) {
			$stored['background'] = $defaults['background'];
		}
		$version = 7;
		$stored['policy_version'] = 7;
		$changed = true;
	}

	if ( $version < 8 ) {
		$old_background = strtolower( trim( isset( $stored['background'] ) ? $stored['background'] : '' ) );
		if ( 'rgba(0, 72, 180, 0.72)' === $old_background ) {
			$stored['background'] = $defaults['background'];
		}
		$version = 8;
		$stored['policy_version'] = 8;
		$changed = true;
	}

	$pages = beoptin_ensure_policy_pages();
	if ( $pages['privacy'] && empty( $stored['privacy_page'] ) ) {
		$stored['privacy_page'] = $pages['privacy'];
		$changed = true;
	}
	if ( $pages['cookie'] && empty( $stored['cookie_page'] ) ) {
		$stored['cookie_page'] = $pages['cookie'];
		$changed = true;
	}
	if ( $pages['combined'] && empty( $stored['combined_policy_page'] ) ) {
		$stored['combined_policy_page'] = $pages['combined'];
		$changed = true;
	}

	if ( $changed ) {
		update_option( 'beoptin_options', $stored );
	}
}

/**
 * 政策页面 URL。
 */
function beoptin_policy_url( $type ) {
	$options = beoptin_options();

	if ( 'combined' === $type ) {
		$slug    = 'privacy-cookie-policy';
		$page_id = $options['combined_policy_page'];
	} elseif ( 'cookie' === $type ) {
		$slug    = 'cookie-policy';
		$page_id = $options['cookie_page'];
	} else {
		$slug    = 'privacy-policy';
		$page_id = $options['privacy_page'];
	}

	return $page_id ? get_permalink( absint( $page_id ) ) : home_url( '/' . $slug . '/' );
}

/**
 * 政策页面链接。
 */
function beoptin_policy_link_html( $type ) {
	$label = 'cookie' === $type ? __( 'Cookie 政策', 'be-optin' ) : __( '隐私政策', 'be-optin' );

	return '<a class="be-optin-policy-link" href="' . esc_url( beoptin_policy_url( $type ) ) . '">' . esc_html( $label ) . '</a>';
}

/**
 * 弹窗正文短代码。
 */
function beoptin_privacy_link_shortcode() {
	return beoptin_policy_link_html( 'privacy' );
}

function beoptin_cookie_link_shortcode() {
	return beoptin_policy_link_html( 'cookie' );
}

add_shortcode( 'beoptin_privacy_link', 'beoptin_privacy_link_shortcode' );
add_shortcode( 'beoptin_cookie_link', 'beoptin_cookie_link_shortcode' );

/**
 * 渲染弹窗正文。
 */
function beoptin_render_content( $options ) {
	$content = wp_kses_post( $options['content'] );
	$content = wpautop( do_shortcode( $content ) );

	return wp_kses_post( $content );
}

/**
 * 后台独立菜单
 */
function beoptin_admin_menu() {
	add_menu_page(
		__( 'Opt-in 合规设置', 'be-optin' ),
		__( 'Opt-in 合规设置', 'be-optin' ),
		'manage_options',
		'be-opt-in',
		'beoptin_admin_page',
		'dashicons-privacy',
		86
	);
}

/**
 * 后台资源：取色器 + 调试脚本
 */
function beoptin_admin_assets( $hook ) {
	if ( 'toplevel_page_be-opt-in' !== $hook ) {
		return;
	}

	wp_enqueue_style( 'wp-color-picker' );
	wp_enqueue_script(
		'be-opt-in-admin',
		BE_OPTIN_PLUGIN_URL . '/assets/js/admin.js',
		array( 'jquery', 'wp-color-picker' ),
		beoptin_asset_version( 'assets/js/admin.js' ),
		true
	);
	wp_localize_script(
		'be-opt-in-admin',
		'beOptInAdmin',
		array(
			'cookieName' => 'beoptin_consent',
			'cleared'    => __( '已清除当前浏览器中的测试 Cookie，仅对当前域名生效。', 'be-optin' ),
		)
	);
}

/**
 * 后台设置页：保存 + 表单
 */
function beoptin_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '权限不足。', 'be-optin' ) );
	}

	$options = beoptin_options();
	$notice  = '';

	if ( isset( $_POST['beoptin_nonce'] ) ) {
		check_admin_referer( 'beoptin_save', 'beoptin_nonce' );

		$old_options = beoptin_options();
		$raw_input   = isset( $_POST['beoptin'] ) ? $_POST['beoptin'] : array();
		$options     = beoptin_sanitize_options( $raw_input );
		update_option( 'beoptin_options', $options );

		$note = isset( $_POST['beoptin_snapshot_note'] ) ? sanitize_text_field( wp_unslash( $_POST['beoptin_snapshot_note'] ) ) : '';
		if ( function_exists( 'beoptin_audit_sync_snapshots' ) ) {
			beoptin_audit_sync_snapshots( $old_options, $options, $note );
		}

		$notice = '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Opt-in 设置已保存。', 'be-optin' ) . '</p></div>';
	}
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'Opt-in 合规设置', 'be-optin' ); ?></h1>
		<?php echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 上方已自行转义 ?>

		<p class="description">
			<?php echo esc_html__( '关闭总开关后，前端不会输出任何 Opt-in 相关的 JS / CSS / 弹窗 HTML，也不会加载追踪脚本。', 'be-optin' ); ?>
		</p>

		<form method="post" action="">
			<?php wp_nonce_field( 'beoptin_save', 'beoptin_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( '总开关', 'be-optin' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="beoptin[enabled]" value="1" <?php checked( 1, $options['enabled'] ); ?> />
								<?php echo esc_html__( '开启 Opt-in 合规弹窗', 'be-optin' ); ?>
							</label>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '严格合规自动拦截', 'be-optin' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="beoptin[strict_mode]" value="1" <?php checked( 1, $options['strict_mode'] ); ?> />
								<?php echo esc_html__( '自动拦截所有第三方资源与常见统计脚本', 'be-optin' ); ?>
							</label>
							<p class="description">
								<?php echo esc_html__( '未同意前默认拦截页面内所有非本站外链脚本、样式、iframe、图片像素以及常见统计内联代码；用户同意后自动恢复。主题现有和后期新增资源都会自动进入拦截。', 'be-optin' ); ?>
							</p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '必要第三方白名单', 'be-optin' ); ?></th>
						<td>
							<textarea name="beoptin[allow_domains]" rows="5" class="large-text code"><?php echo esc_textarea( $options['allow_domains'] ); ?></textarea>
							<p class="description"><?php echo esc_html__( '每行一个域名，支持 *.example.com。仅限确认为必要功能且无需同意的第三方域名，例如支付回调、必要登录服务等。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '弹窗标题', 'be-optin' ); ?></th>
						<td>
							<input type="text" class="regular-text" name="beoptin[title]" value="<?php echo esc_attr( $options['title'] ); ?>" />
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '弹窗正文', 'be-optin' ); ?></th>
						<td>
							<?php
							wp_editor(
								$options['content'],
								'beoptin_content',
								array(
									'textarea_name' => 'beoptin[content]',
									'textarea_rows' => 5,
									'media_buttons' => false,
									'teeny'         => true,
								)
							);
							?>
							<p class="description"><?php echo esc_html__( '支持文字与简单链接，可放隐私政策 / Cookie 政策跳转。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '邮件订阅同意文案', 'be-optin' ); ?></th>
						<td>
							<textarea name="beoptin[email_consent_text]" rows="3" class="large-text"><?php echo esc_textarea( $options['email_consent_text'] ); ?></textarea>
							<p class="description"><?php echo esc_html__( '用于邮件表单营销订阅勾选框；政策链接会自动附在文案后。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '本次文案版本备注', 'be-optin' ); ?></th>
						<td>
							<input type="text" class="regular-text" name="beoptin_snapshot_note" value="" />
							<p class="description"><?php echo esc_html__( '仅在本次修改了弹窗正文或邮件订阅文案时生成新版本快照。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '按钮文字', 'be-optin' ); ?></th>
						<td>
							<label><?php echo esc_html__( '同意按钮', 'be-optin' ); ?><br />
								<input type="text" class="regular-text" name="beoptin[accept_text]" value="<?php echo esc_attr( $options['accept_text'] ); ?>" />
							</label>
							<br /><br />
							<label><?php echo esc_html__( '拒绝按钮', 'be-optin' ); ?><br />
								<input type="text" class="regular-text" name="beoptin[reject_text]" value="<?php echo esc_attr( $options['reject_text'] ); ?>" />
							</label>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( 'Cookie 有效期（天）', 'be-optin' ); ?></th>
						<td>
							<input type="number" min="1" max="3650" name="beoptin[days]" value="<?php echo esc_attr( absint( $options['days'] ) ); ?>" />
							<p class="description"><?php echo esc_html__( '默认 180 天。用户重新选择后会重新写入 Cookie。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '隐私政策页面', 'be-optin' ); ?></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'beoptin[privacy_page]',
									'selected'          => absint( $options['privacy_page'] ),
									'show_option_none'  => __( '不选择', 'be-optin' ),
									'option_none_value' => 0,
								)
							);
							?>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( 'Cookie 政策页面', 'be-optin' ); ?></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'beoptin[cookie_page]',
									'selected'          => absint( $options['cookie_page'] ),
									'show_option_none'  => __( '不选择', 'be-optin' ),
									'option_none_value' => 0,
								)
							);
							?>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '隐私及Cookie政策页面', 'be-optin' ); ?></th>
						<td>
							<?php
							wp_dropdown_pages(
								array(
									'name'              => 'beoptin[combined_policy_page]',
									'selected'          => absint( $options['combined_policy_page'] ),
									'show_option_none'  => __( '不选择', 'be-optin' ),
									'option_none_value' => 0,
								)
							);
							?>
							<p class="description"><?php echo esc_html__( '该页面用于弹窗中的“隐私及Cookie政策”按钮。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '弹窗位置', 'be-optin' ); ?></th>
						<td>
							<select name="beoptin[position]">
								<option value="banner" <?php selected( 'banner', $options['position'] ); ?>><?php echo esc_html__( '底部横幅', 'be-optin' ); ?></option>
								<option value="modal" <?php selected( 'modal', $options['position'] ); ?>><?php echo esc_html__( '居中弹窗', 'be-optin' ); ?></option>
							</select>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '弹窗配色', 'be-optin' ); ?></th>
						<td>
							<label><?php echo esc_html__( '主色', 'be-optin' ); ?> <input type="text" class="be-opt-in-color" name="beoptin[primary]" value="<?php echo esc_attr( $options['primary'] ); ?>" /></label>
							<br /><br />
							<label><?php echo esc_html__( '文字色', 'be-optin' ); ?> <input type="text" class="be-opt-in-color" name="beoptin[text]" value="<?php echo esc_attr( $options['text'] ); ?>" /></label>
							<br /><br />
							<label><?php echo esc_html__( '背景色', 'be-optin' ); ?> <input type="text" class="regular-text" name="beoptin[background]" value="<?php echo esc_attr( $options['background'] ); ?>" /></label>
							<p class="description"><?php echo esc_html__( '支持 #ffffff 或 rgba(255, 255, 255, 0.92) 等半透明值。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '追踪 / 第三方脚本', 'be-optin' ); ?></th>
						<td>
							<textarea name="beoptin[tracking_scripts]" rows="10" class="large-text code"><?php echo esc_textarea( $options['tracking_scripts'] ); ?></textarea>
							<p class="description"><?php echo esc_html__( '粘贴 Google Analytics、广告等第三方代码。仅在用户同意后输出；需要 unfiltered_html 权限才能保存 script 标签。', 'be-optin' ); ?></p>
						</td>
					</tr>

					<tr>
						<th scope="row"><?php echo esc_html__( '调试', 'be-optin' ); ?></th>
						<td>
							<button type="button" class="button" id="be-opt-in-clear-cookie"><?php echo esc_html__( '清除本地测试 Cookie', 'be-optin' ); ?></button>
							<span id="be-opt-in-clear-cookie-result" class="description"></span>
						</td>
					</tr>
				</tbody>
			</table>

			<?php submit_button( __( '保存设置', 'be-optin' ) ); ?>
		</form>
	</div>
	<?php
}

/**
 * 前端资源按需加载
 */
function beoptin_frontend_assets() {
	if ( is_admin() ) {
		return;
	}

	$options = beoptin_options();
	if ( ! $options['enabled'] ) {
		return;
	}

	$handle = 'be-opt-in';
	wp_enqueue_style(
		$handle,
		BE_OPTIN_PLUGIN_URL . '/assets/css/opt-in.css',
		array(),
		beoptin_asset_version( 'assets/css/opt-in.css' )
	);

	$css = sprintf(
		':root{--be-optin-primary:%s;--be-optin-text:%s;--be-optin-bg:%s;}',
		sanitize_hex_color( $options['primary'] ),
		sanitize_hex_color( $options['text'] ),
		beoptin_sanitize_color( $options['background'] )
	);
	wp_add_inline_style( $handle, $css );

	wp_enqueue_script(
		$handle,
		BE_OPTIN_PLUGIN_URL . '/assets/js/opt-in.js',
		array(),
		beoptin_asset_version( 'assets/js/opt-in.js' ),
		true
	);

	wp_enqueue_script(
		$handle . '-audit',
		BE_OPTIN_PLUGIN_URL . '/assets/js/audit.js',
		array( $handle ),
		beoptin_asset_version( 'assets/js/audit.js' ),
		true
	);

	$config = apply_filters(
		'beoptin_frontend_config',
		array(
			'cookieName'   => 'beoptin_consent',
			'days'         => absint( $options['days'] ),
			'current'      => beoptin_current_consent(),
			'preview'      => ( beoptin_force_preview() || beoptin_force_reopen() ) ? 1 : 0,
			'auditNonce'   => wp_create_nonce( 'beoptin_audit' ),
			'auditRestUrl' => rest_url( 'be-optin/v1/consent' ),
			'auditVersion' => function_exists( 'beoptin_audit_current_text_version' ) ? beoptin_audit_current_text_version( 'cookie' ) : '',
			'auditScopes'  => array( 'analytics', 'marketing' ),
		),
		$options
	);

	wp_localize_script( $handle, 'beOptIn', $config );
}

/**
 * 已同意时，在服务端输出追踪脚本
 */
function beoptin_output_tracking_scripts() {
	if ( is_admin() ) {
		return;
	}

	$options = beoptin_options();
	if ( ! $options['enabled'] || 'accepted' !== beoptin_current_consent() ) {
		return;
	}

	echo beoptin_get_tracking_scripts(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已通过 wp_kses 白名单过滤
}

/**
 * 输出弹窗 HTML 与页脚“Cookie设置”入口
 */
function beoptin_output_frontend() {
	if ( is_admin() ) {
		return;
	}

	$options = beoptin_options();
	if ( ! $options['enabled'] ) {
		return;
	}

	$show_dialog = '' === beoptin_current_consent() || beoptin_force_preview() || beoptin_force_reopen();
	$classes     = 'be-optin be-optin-' . $options['position'] . ( $show_dialog ? ' is-open' : '' );

	do_action( 'beoptin_before_dialog', $options );
	?>
	<div
		id="be-optin-dialog"
		class="<?php echo esc_attr( trim( $classes ) ); ?>"
		role="dialog"
		aria-modal="<?php echo 'modal' === $options['position'] ? 'true' : 'false'; ?>"
		aria-labelledby="be-optin-title"
		aria-hidden="<?php echo $show_dialog ? 'false' : 'true'; ?>"
	>
		<div class="be-optin-panel" role="document">
			<h2 id="be-optin-title" class="be-optin-title"><?php echo esc_html( $options['title'] ); ?></h2>
			<div class="be-optin-content">
				<?php echo beoptin_render_content( $options ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 内部已完成 wp_kses_post 与 esc_url ?>
			</div>
			<div class="be-optin-actions">
				<a class="be-optin-button be-optin-accept" href="<?php echo esc_url( add_query_arg( 'beoptin_action', 'accept' ) ); ?>"><?php echo esc_html( $options['accept_text'] ); ?></a>
				<a class="be-optin-button be-optin-reject" href="<?php echo esc_url( add_query_arg( 'beoptin_action', 'reject' ) ); ?>"><?php echo esc_html( $options['reject_text'] ); ?></a>
				<a class="be-optin-button be-optin-policy" href="<?php echo esc_url( beoptin_policy_url( 'combined' ) ); ?>"><?php echo esc_html__( '隐私及Cookie政策', 'be-optin' ); ?></a>
			</div>
		</div>
	</div>

	<a href="<?php echo esc_url( add_query_arg( 'beoptin_reopen', '1' ) ); ?>" id="be-optin-settings-link" class="be-optin-settings-link">
		<?php echo esc_html__( 'Cookie设置', 'be-optin' ); ?>
	</a>
	<?php
	do_action( 'beoptin_after_dialog', $options );
}

add_action( 'init', 'beoptin_handle_query_consent', 0 );
add_action( 'template_redirect', 'beoptin_redirect_policy_slugs', -1 );
add_action( 'admin_init', 'beoptin_maybe_migrate_options' );
add_action( 'admin_menu', 'beoptin_admin_menu' );
add_action( 'admin_enqueue_scripts', 'beoptin_admin_assets' );
add_action( 'wp_enqueue_scripts', 'beoptin_frontend_assets' );
add_action( 'wp_footer', 'beoptin_output_tracking_scripts', 1 );
add_action( 'wp_footer', 'beoptin_output_frontend', 20 );
