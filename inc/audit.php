<?php
/**
 * Cookie Opt-in 同意记录审计备查模块
 *
 * 目标：在不改动原有 Cookie 读写逻辑的前提下，记录两类独立同意：
 * - cookie：Cookie 弹窗中的非必要追踪同意 / 拒绝 / 修改偏好
 * - email_subscribe：邮件表单中的营销邮件订阅同意 / 退订撤回
 *
 * 合规约束：
 * - 不存储明文 IP，只存储加盐 SHA256 哈希
 * - 盐值独立存于 wp_options，不硬编码
 * - REST 接口使用 WordPress nonce + 频率限制
 * - 同意更新时旧记录标记撤回，新增记录，不覆盖历史
 * - 后台页面仅 manage_options 可访问，CSV 导出不公开
 */

defined( 'ABSPATH' ) || exit;

/**
 * 审计表名。
 */
function beoptin_audit_table() {
	global $wpdb;

	return $wpdb->prefix . 'optin_consent_log';
}

/**
 * 自动建表。主题启用时检测版本，不存在则创建。
 */
function beoptin_audit_install_table() {
	global $wpdb;

	$table = beoptin_audit_table();

	if ( '1.0.0' === get_option( 'beoptin_audit_db_version' ) ) {
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists === $table ) {
			return;
		}
	}

	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE {$table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
		consent_type VARCHAR(32) NOT NULL COMMENT 'cookie | email_subscribe',
		visitor_hash VARCHAR(64) NOT NULL COMMENT 'sha256(客户端标识+盐值), 不存明文IP',
		user_email VARCHAR(255) NULL DEFAULT NULL COMMENT '仅邮件订阅场景填写',
		consent_scope TEXT NOT NULL COMMENT '同意范围JSON字符串',
		consent_text_version VARCHAR(32) NOT NULL COMMENT '文案版本号',
		consent_time DATETIME(3) NOT NULL COMMENT 'UTC时间',
		consent_ip_hash VARCHAR(64) NULL DEFAULT NULL COMMENT 'IP哈希, 不存明文IP',
		user_agent TEXT NULL DEFAULT NULL COMMENT '浏览器UA',
		status TINYINT NOT NULL DEFAULT 1 COMMENT '1=同意, 0=拒绝, -1=撤回',
		revoke_time DATETIME(3) NULL DEFAULT NULL COMMENT '撤回UTC时间',
		revoke_ip_hash VARCHAR(64) NULL DEFAULT NULL COMMENT '撤回IP哈希',
		notes TEXT NULL DEFAULT NULL,
		INDEX idx_visitor_hash (visitor_hash),
		INDEX idx_email (user_email),
		INDEX idx_consent_type (consent_type),
		INDEX idx_consent_time (consent_time)
	) ENGINE=InnoDB {$charset_collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql );

	update_option( 'beoptin_audit_db_version', '1.0.0' );
	beoptin_audit_ensure_defaults();
	beoptin_audit_sync_cron();
}
add_action( 'after_setup_theme', 'beoptin_audit_install_table', 20 );

/**
 * 审计模块默认配置。
 */
function beoptin_audit_defaults() {
	return array(
		'cleanup_enabled'  => 1,
		'retention_months' => 12,
	);
}

/**
 * 获取审计模块配置。
 */
function beoptin_audit_settings() {
	return wp_parse_args( get_option( 'beoptin_audit_settings', array() ), beoptin_audit_defaults() );
}

/**
 * 初始化审计模块默认配置与初始快照。
 */
function beoptin_audit_ensure_defaults() {
	$settings = beoptin_audit_settings();
	if ( ! get_option( 'beoptin_audit_settings' ) ) {
		update_option( 'beoptin_audit_settings', $settings );
	}

	$options = function_exists( 'beoptin_options' ) ? beoptin_options() : array();
	if ( ! get_option( 'beoptin_cookie_text_version' ) && ! empty( $options['content'] ) ) {
		beoptin_audit_save_snapshot( 'cookie', $options['content'], __( '初始化 Cookie 弹窗文案快照', 'be-optin' ) );
	}
	if ( ! get_option( 'beoptin_email_text_version' ) ) {
		$email_text = isset( $options['email_consent_text'] ) ? $options['email_consent_text'] : __( '我已阅读并同意接收营销邮件，并同意', 'be-optin' );
		beoptin_audit_save_snapshot( 'email', $email_text, __( '初始化邮件订阅文案快照', 'be-optin' ) );
	}
}

/**
 * 独立盐值。首次使用自动生成并存入 wp_options。
 */
function beoptin_audit_salt() {
	$salt = get_option( 'beoptin_audit_salt' );
	if ( ! is_string( $salt ) || '' === $salt ) {
		$salt = wp_generate_password( 64, true, true );
		update_option( 'beoptin_audit_salt', $salt );
	}

	return $salt;
}

/**
 * 加盐 SHA256。
 */
function beoptin_audit_hash( $value ) {
	return hash( 'sha256', (string) $value . '|' . beoptin_audit_salt() );
}

/**
 * 当前请求 IP 哈希。只读取 REMOTE_ADDR，禁止使用可伪造的代理头。
 */
function beoptin_audit_ip_hash() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
	if ( '' === $ip ) {
		return null;
	}

	return beoptin_audit_hash( 'ip:' . $ip );
}

/**
 * UTC 时间，精确到毫秒。
 */
function beoptin_audit_now() {
	$time = microtime( true );
	$sec  = (int) $time;
	$ms   = (int) round( ( $time - $sec ) * 1000 );
	if ( $ms > 999 ) {
		++$sec;
		$ms = 0;
	}

	return gmdate( 'Y-m-d H:i:s', $sec ) . '.' . str_pad( (string) $ms, 3, '0', STR_PAD_LEFT );
}

/**
 * 清洗同意范围，只保留非必要追踪分类。
 */
function beoptin_audit_sanitize_scope( $scope ) {
	if ( is_string( $scope ) ) {
		$decoded = json_decode( $scope, true );
		$scope   = is_array( $decoded ) ? $decoded : array();
	}
	if ( ! is_array( $scope ) ) {
		return array();
	}

	$allowed = array( 'analytics', 'marketing', 'preferences' );
	$clean   = array();

	foreach ( $scope as $item ) {
		$item = sanitize_key( (string) $item );
		if ( in_array( $item, $allowed, true ) && ! in_array( $item, $clean, true ) ) {
			$clean[] = $item;
		}
	}

	return $clean;
}

/**
 * 写入审计日志。
 */
function beoptin_audit_insert_log( $args ) {
	global $wpdb;

	$defaults = array(
		'consent_type'        => 'cookie',
		'visitor_hash'        => '',
		'user_email'          => null,
		'consent_scope'       => array(),
		'consent_text_version' => '',
		'consent_time'        => beoptin_audit_now(),
		'consent_ip_hash'     => null,
		'user_agent'          => null,
		'status'              => 1,
		'revoke_time'         => null,
		'revoke_ip_hash'      => null,
		'notes'               => null,
	);

	$args = wp_parse_args( $args, $defaults );

	if ( '' === $args['visitor_hash'] || ! in_array( $args['consent_type'], array( 'cookie', 'email_subscribe' ), true ) ) {
		return new WP_Error( 'invalid_audit_log', __( '审计日志参数无效。', 'be-optin' ) );
	}

	$scope = beoptin_audit_sanitize_scope( $args['consent_scope'] );

	$result = $wpdb->insert(
		beoptin_audit_table(),
		array(
			'consent_type'         => sanitize_key( $args['consent_type'] ),
			'visitor_hash'         => sanitize_text_field( $args['visitor_hash'] ),
			'user_email'           => null !== $args['user_email'] ? sanitize_email( $args['user_email'] ) : null,
			'consent_scope'        => wp_json_encode( $scope ),
			'consent_text_version' => sanitize_text_field( $args['consent_text_version'] ),
			'consent_time'         => sanitize_text_field( $args['consent_time'] ),
			'consent_ip_hash'      => null !== $args['consent_ip_hash'] ? sanitize_text_field( $args['consent_ip_hash'] ) : null,
			'user_agent'           => null !== $args['user_agent'] ? sanitize_text_field( $args['user_agent'] ) : null,
			'status'               => (int) $args['status'],
			'revoke_time'          => null !== $args['revoke_time'] ? sanitize_text_field( $args['revoke_time'] ) : null,
			'revoke_ip_hash'       => null !== $args['revoke_ip_hash'] ? sanitize_text_field( $args['revoke_ip_hash'] ) : null,
			'notes'                => null !== $args['notes'] ? sanitize_text_field( $args['notes'] ) : null,
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
	);

	if ( false === $result ) {
		return new WP_Error( 'audit_db_error', __( '审计日志写入失败。', 'be-optin' ) );
	}

	return (int) $wpdb->insert_id;
}

/**
 * 将同一访客同一类型的历史有效记录标记为撤回，不覆盖旧记录。
 */
function beoptin_audit_revoke_active( $visitor_hash, $consent_type, $ip_hash = null, $time = null, $notes = null ) {
	global $wpdb;

	$data   = array(
		'status'         => -1,
		'revoke_time'    => null === $time ? beoptin_audit_now() : $time,
		'revoke_ip_hash' => $ip_hash,
	);
	$format = array( '%d', '%s', '%s' );

	if ( null !== $notes ) {
		$data['notes'] = sanitize_text_field( $notes );
		$format[]      = '%s';
	}

	return $wpdb->update(
		beoptin_audit_table(),
		$data,
		array(
			'visitor_hash' => sanitize_text_field( $visitor_hash ),
			'consent_type' => sanitize_key( $consent_type ),
			'status'       => 1,
		),
		$format,
		array( '%s', '%s', '%d' )
	);
}

/**
 * 频率限制：同一访客 60 秒内最多 10 次记录请求。
 */
function beoptin_audit_rate_allow( $visitor_hash ) {
	$keys = array( 'beoptin_audit_rate_v_' . substr( $visitor_hash, 0, 32 ) );

	$ip_hash = beoptin_audit_ip_hash();
	if ( $ip_hash ) {
		$keys[] = 'beoptin_audit_rate_i_' . substr( $ip_hash, 0, 32 );
	}

	foreach ( $keys as $key ) {
		if ( (int) get_transient( $key ) >= 10 ) {
			return false;
		}
	}

	foreach ( $keys as $key ) {
		set_transient( $key, (int) get_transient( $key ) + 1, MINUTE_IN_SECONDS );
	}

	return true;
}

/**
 * 内部封装：写入 Cookie 弹窗同意记录。
 * REST 与无 JS 兜底路径共用，避免统计口径不一致。
 */
function beoptin_log_cookie_consent( $consent, $scope = array(), $version = '', $action = 'change', $visitor_id = '' ) {
	$consent = in_array( $consent, array( 'accepted', 'rejected' ), true ) ? $consent : 'rejected';
	$scope   = beoptin_audit_sanitize_scope( $scope );

	// 必要 Cookie 不记录；同意但没有非必要范围时不写日志。
	if ( 'accepted' === $consent && empty( $scope ) ) {
		return 0;
	}

	if ( '' === $visitor_id && isset( $_COOKIE['beoptin_visitor_id'] ) ) {
		$visitor_id = sanitize_text_field( wp_unslash( $_COOKIE['beoptin_visitor_id'] ) );
	}
	if ( '' === $visitor_id ) {
		$visitor_id = 'server-' . beoptin_audit_ip_hash();
	}

	$visitor_hash = beoptin_audit_hash( 'visitor:' . $visitor_id );
	$ip_hash      = beoptin_audit_ip_hash();
	$now          = beoptin_audit_now();
	$user_agent   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

	beoptin_audit_revoke_active( $visitor_hash, 'cookie', $ip_hash, $now, __( '访客修改 Cookie 偏好，旧记录撤回', 'be-optin' ) );

	return beoptin_audit_insert_log(
		array(
			'consent_type'         => 'cookie',
			'visitor_hash'         => $visitor_hash,
			'consent_scope'        => $scope,
			'consent_text_version' => sanitize_text_field( $version ),
			'consent_time'         => $now,
			'consent_ip_hash'      => $ip_hash,
			'user_agent'           => $user_agent,
			'status'               => 'accepted' === $consent ? 1 : 0,
			'notes'                => sanitize_key( $action ),
		)
	);
}

/**
 * REST：Cookie 弹窗同意记录写入。
 */
function beoptin_audit_rest_consent( $request ) {
	$params = $request->get_json_params();
	if ( ! is_array( $params ) || empty( $params ) ) {
		$params = $request->get_params();
	}

	$nonce = '';
	if ( isset( $params['nonce'] ) ) {
		$nonce = sanitize_text_field( $params['nonce'] );
	} elseif ( ! empty( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
		$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) );
	}

	if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'beoptin_audit' ) ) {
		return new WP_Error( 'invalid_nonce', __( '安全校验失败。', 'be-optin' ), array( 'status' => 403 ) );
	}

	$visitor_id = isset( $params['visitor_id'] ) ? sanitize_text_field( $params['visitor_id'] ) : '';
	if ( '' === $visitor_id ) {
		return new WP_Error( 'invalid_visitor', __( '访客标识无效。', 'be-optin' ), array( 'status' => 400 ) );
	}

	$consent = isset( $params['consent'] ) ? sanitize_key( $params['consent'] ) : '';
	if ( ! in_array( $consent, array( 'accepted', 'rejected' ), true ) ) {
		return new WP_Error( 'invalid_consent', __( '同意状态无效。', 'be-optin' ), array( 'status' => 400 ) );
	}

	$scope        = beoptin_audit_sanitize_scope( isset( $params['consent_scope'] ) ? $params['consent_scope'] : array() );
	$visitor_hash = beoptin_audit_hash( 'visitor:' . $visitor_id );

	if ( ! beoptin_audit_rate_allow( $visitor_hash ) ) {
		return new WP_Error( 'too_many_requests', __( '请求过于频繁。', 'be-optin' ), array( 'status' => 429 ) );
	}

	$version = isset( $params['version'] ) ? sanitize_text_field( $params['version'] ) : '';
	$action  = isset( $params['action'] ) ? sanitize_key( $params['action'] ) : 'change';

	$log_id = beoptin_log_cookie_consent( $consent, $scope, $version, $action, $visitor_id );

	if ( is_wp_error( $log_id ) ) {
		return $log_id;
	}

	return rest_ensure_response(
		array(
			'ok'     => true,
			'logged' => (bool) $log_id,
			'id'     => $log_id ? $log_id : 0,
		)
	);
}

/**
 * 邮件订阅同意记录封装函数。表单在用户勾选营销邮件同意后调用。
 *
 * @param string       $email   订阅邮箱。
 * @param bool|int     $consent true/1 表示同意，false/0 表示拒绝。
 * @param array|string $scope   同意范围，默认 marketing。
 * @param string       $source  来源标识，便于审计。
 * @return int|WP_Error 日志 ID 或错误。
 */
function beoptin_log_email_consent( $email, $consent = true, $scope = array( 'marketing' ), $source = 'contact_form' ) {
	$email = sanitize_email( $email );
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', __( '邮箱地址无效。', 'be-optin' ) );
	}

	$scope        = beoptin_audit_sanitize_scope( $scope );
	$scope        = empty( $scope ) ? array( 'marketing' ) : $scope;
	$visitor_hash = beoptin_audit_hash( 'email:' . strtolower( $email ) );
	$ip_hash      = beoptin_audit_ip_hash();
	$now          = beoptin_audit_now();
	$version      = beoptin_audit_current_text_version( 'email' );
	$user_agent   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

	beoptin_audit_revoke_active( $visitor_hash, 'email_subscribe', $ip_hash, $now, __( '用户重新订阅，旧记录撤回', 'be-optin' ) );

	return beoptin_audit_insert_log(
		array(
			'consent_type'         => 'email_subscribe',
			'visitor_hash'         => $visitor_hash,
			'user_email'           => $email,
			'consent_scope'        => $scope,
			'consent_text_version' => $version,
			'consent_time'         => $now,
			'consent_ip_hash'      => $ip_hash,
			'user_agent'           => $user_agent,
			'status'               => $consent ? 1 : 0,
			'notes'                => sanitize_key( $source ),
		)
	);
}

/**
 * 生成退订 token。URL 中不暴露邮箱。
 */
function beoptin_audit_unsubscribe_token( $log_id, $email ) {
	$data = absint( $log_id ) . '|' . strtolower( sanitize_email( $email ) );
	$url  = rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );

	return $url . '.' . hash_hmac( 'sha256', $data, beoptin_audit_salt() );
}

/**
 * 获取退订链接。可放入营销邮件模板。
 */
function beoptin_get_unsubscribe_url( $log_id, $email ) {
	return add_query_arg(
		array(
			'token' => beoptin_audit_unsubscribe_token( $log_id, $email ),
		),
		rest_url( 'be-optin/v1/unsubscribe' )
	);
}

/**
 * REST：邮件退订链接触发撤回。
 */
function beoptin_audit_rest_unsubscribe( $request ) {
	$token = sanitize_text_field( $request->get_param( 'token' ) );
	if ( '' === $token ) {
		return new WP_Error( 'invalid_token', __( '退订链接无效。', 'be-optin' ), array( 'status' => 400 ) );
	}

	$parts = explode( '.', $token );
	if ( 2 !== count( $parts ) ) {
		return new WP_Error( 'invalid_token', __( '退订链接无效。', 'be-optin' ), array( 'status' => 400 ) );
	}

	$raw = base64_decode( strtr( $parts[0], '-_', '+/' ), true );
	if ( ! $raw || false === strpos( $raw, '|' ) ) {
		return new WP_Error( 'invalid_token', __( '退订链接无效。', 'be-optin' ), array( 'status' => 400 ) );
	}

	list( $log_id, $email ) = explode( '|', $raw, 2 );
	$data                   = absint( $log_id ) . '|' . strtolower( sanitize_email( $email ) );
	if ( ! hash_equals( hash_hmac( 'sha256', $data, beoptin_audit_salt() ), $parts[1] ) ) {
		return new WP_Error( 'invalid_token', __( '退订链接无效。', 'be-optin' ), array( 'status' => 400 ) );
	}

	global $wpdb;
	$result = $wpdb->update(
		beoptin_audit_table(),
		array(
			'status'         => -1,
			'revoke_time'    => beoptin_audit_now(),
			'revoke_ip_hash' => beoptin_audit_ip_hash(),
			'notes'          => __( '用户点击退订链接撤回', 'be-optin' ),
		),
		array(
			'id'           => absint( $log_id ),
			'consent_type' => 'email_subscribe',
			'user_email'   => sanitize_email( $email ),
		),
		array( '%d', '%s', '%s', '%s' ),
		array( '%d', '%s', '%s' )
	);

	if ( false === $result ) {
		return new WP_Error( 'audit_db_error', __( '撤回记录失败。', 'be-optin' ), array( 'status' => 500 ) );
	}

	return rest_ensure_response( array( 'ok' => true, 'status' => 'revoked' ) );
}

/**
 * 注册 REST 路由。
 */
function beoptin_audit_register_rest_routes() {
	register_rest_route(
		'be-optin/v1',
		'/consent',
		array(
			'methods'             => 'POST',
			'callback'            => 'beoptin_audit_rest_consent',
			'permission_callback' => '__return_true',
		)
	);

	register_rest_route(
		'be-optin/v1',
		'/unsubscribe',
		array(
			'methods'             => array( 'GET', 'POST' ),
			'callback'            => 'beoptin_audit_rest_unsubscribe',
			'permission_callback' => '__return_true',
		)
	);
}
add_action( 'rest_api_init', 'beoptin_audit_register_rest_routes' );

/**
 * 文案快照：当前版本号。
 */
function beoptin_audit_current_text_version( $type ) {
	$option = 'email' === $type ? 'beoptin_email_text_version' : 'beoptin_cookie_text_version';

	return (string) get_option( $option, '' );
}

/**
 * 保存一条文案快照并递增版本号。
 */
function beoptin_audit_save_snapshot( $type, $text, $note = '' ) {
	$type = in_array( $type, array( 'cookie', 'email' ), true ) ? $type : 'cookie';
	$option = 'email' === $type ? 'beoptin_email_snapshots' : 'beoptin_cookie_snapshots';
	$version_option = 'email' === $type ? 'beoptin_email_text_version' : 'beoptin_cookie_text_version';

	$snapshots = get_option( $option, array() );
	if ( ! is_array( $snapshots ) ) {
		$snapshots = array();
	}

	$max   = 0;
	foreach ( $snapshots as $snapshot ) {
		if ( isset( $snapshot['version'] ) && preg_match( '/^v(\d+)$/', $snapshot['version'], $matches ) ) {
			$max = max( $max, (int) $matches[1] );
		}
	}

	$version = 'v' . ( $max + 1 );
	$snapshots[] = array(
		'version' => $version,
		'text'    => (string) $text,
		'note'    => sanitize_text_field( $note ),
		'time'    => current_time( 'mysql' ),
	);

	if ( count( $snapshots ) > 100 ) {
		$snapshots = array_slice( $snapshots, -100 );
	}

	update_option( $option, $snapshots );
	update_option( $version_option, $version );

	return $version;
}

/**
 * 后台保存设置后，比较文案变化并自动生成新快照。
 */
function beoptin_audit_sync_snapshots( $old_options, $new_options, $note = '' ) {
	$old_options = is_array( $old_options ) ? $old_options : array();
	$new_options = is_array( $new_options ) ? $new_options : array();

	$old_cookie = isset( $old_options['content'] ) ? $old_options['content'] : '';
	$new_cookie = isset( $new_options['content'] ) ? $new_options['content'] : '';
	if ( $old_cookie !== $new_cookie ) {
		beoptin_audit_save_snapshot( 'cookie', $new_cookie, $note );
	}

	$old_email = isset( $old_options['email_consent_text'] ) ? $old_options['email_consent_text'] : '';
	$new_email = isset( $new_options['email_consent_text'] ) ? $new_options['email_consent_text'] : '';
	if ( $old_email !== $new_email ) {
		beoptin_audit_save_snapshot( 'email', $new_email, $note );
	}
}

/**
 * 后台菜单：在现有 Opt-in 合规设置下新增子页面。
 */
function beoptin_audit_admin_menu() {
	add_submenu_page(
		'be-opt-in',
		__( '同意记录审计日志', 'be-optin' ),
		__( '同意记录审计日志', 'be-optin' ),
		'manage_options',
		'be-optin-audit',
		'beoptin_audit_page'
	);

	add_submenu_page(
		'be-opt-in',
		__( '文案版本快照管理', 'be-optin' ),
		__( '文案版本快照管理', 'be-optin' ),
		'manage_options',
		'be-optin-snapshots',
		'beoptin_snapshots_page'
	);
}
add_action( 'admin_menu', 'beoptin_audit_admin_menu', 11 );

/**
 * $wpdb->prepare 柔化封装，支持参数数组。
 */
function beoptin_audit_prepare( $sql, $params ) {
	global $wpdb;

	if ( empty( $params ) ) {
		return $sql;
	}

	return call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $sql ), $params ) );
}

/**
 * 审计日志筛选条件。
 */
function beoptin_audit_get_filters() {
	$filters = array(
		'type'      => isset( $_GET['type'] ) ? sanitize_key( $_GET['type'] ) : '',
		'status'    => isset( $_GET['status'] ) ? sanitize_text_field( $_GET['status'] ) : '',
		'date_from' => isset( $_GET['date_from'] ) ? sanitize_text_field( $_GET['date_from'] ) : '',
		'date_to'   => isset( $_GET['date_to'] ) ? sanitize_text_field( $_GET['date_to'] ) : '',
	);

	if ( ! in_array( $filters['type'], array( 'cookie', 'email_subscribe' ), true ) ) {
		$filters['type'] = '';
	}
	if ( ! in_array( $filters['status'], array( '1', '0', '-1' ), true ) ) {
		$filters['status'] = '';
	}
	foreach ( array( 'date_from', 'date_to' ) as $key ) {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $filters[ $key ] ) ) {
			$filters[ $key ] = '';
		}
	}

	return $filters;
}

/**
 * 构建审计日志 WHERE 条件。
 */
function beoptin_audit_build_where( $filters ) {
	$where  = array( '1=1' );
	$params = array();

	if ( $filters['type'] ) {
		$where[]  = 'consent_type = %s';
		$params[] = $filters['type'];
	}
	if ( '' !== $filters['status'] ) {
		$where[]  = 'status = %d';
		$params[] = (int) $filters['status'];
	}
	if ( $filters['date_from'] ) {
		$where[]  = 'consent_time >= %s';
		$params[] = $filters['date_from'] . ' 00:00:00';
	}
	if ( $filters['date_to'] ) {
		$where[]  = 'consent_time <= %s';
		$params[] = $filters['date_to'] . ' 23:59:59';
	}

	return array( implode( ' AND ', $where ), $params );
}

/**
 * 状态文案。
 */
function beoptin_audit_status_label( $status ) {
	$status = (int) $status;
	if ( 1 === $status ) {
		return __( '同意', 'be-optin' );
	}
	if ( 0 === $status ) {
		return __( '拒绝', 'be-optin' );
	}
	if ( -1 === $status ) {
		return __( '撤回', 'be-optin' );
	}

	return __( '未知', 'be-optin' );
}

/**
 * 后台审计日志页面。
 */
function beoptin_audit_page() {
	global $wpdb;

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '权限不足。', 'be-optin' ) );
	}

	$notice = '';
	if ( isset( $_POST['beoptin_audit_settings_nonce'] ) ) {
		check_admin_referer( 'beoptin_audit_settings', 'beoptin_audit_settings_nonce' );
		$settings = array(
			'cleanup_enabled'  => ! empty( $_POST['cleanup_enabled'] ) ? 1 : 0,
			'retention_months' => min( 120, max( 1, absint( isset( $_POST['retention_months'] ) ? $_POST['retention_months'] : 12 ) ) ),
		);
		update_option( 'beoptin_audit_settings', $settings );
		beoptin_audit_sync_cron();
		$notice = '<div class="notice notice-success"><p>' . esc_html__( '自动清理设置已保存。', 'be-optin' ) . '</p></div>';
	}

	$filters = beoptin_audit_get_filters();
	list( $where, $params ) = beoptin_audit_build_where( $filters );
	$table   = beoptin_audit_table();

	$per_page = 20;
	$paged    = max( 1, absint( isset( $_GET['paged'] ) ? $_GET['paged'] : 1 ) );
	$offset   = ( $paged - 1 ) * $per_page;

	$total = (int) $wpdb->get_var( beoptin_audit_prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where}", $params ) );
	$rows  = $wpdb->get_results(
		beoptin_audit_prepare(
			"SELECT * FROM {$table} WHERE {$where} ORDER BY consent_time DESC LIMIT %d OFFSET %d",
			array_merge( $params, array( $per_page, $offset ) )
		),
		ARRAY_A
	);

	$settings    = beoptin_audit_settings();
	$next_run    = wp_next_scheduled( 'beoptin_audit_cleanup_event' );
	$export_args = array_merge( array( 'action' => 'beoptin_audit_export' ), $filters );
	$export_url  = wp_nonce_url( admin_url( 'admin-post.php?' . build_query( $export_args ) ), 'beoptin_audit_export' );
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( '同意记录审计日志', 'be-optin' ); ?></h1>
		<?php echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

		<h2><?php echo esc_html__( '自动清理设置', 'be-optin' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'beoptin_audit_settings', 'beoptin_audit_settings_nonce' ); ?>
			<label>
				<input type="checkbox" name="cleanup_enabled" value="1" <?php checked( 1, $settings['cleanup_enabled'] ); ?> />
				<?php echo esc_html__( '开启自动清理', 'be-optin' ); ?>
			</label>
			&nbsp;
			<label>
				<?php echo esc_html__( '保留月数', 'be-optin' ); ?>
				<input type="number" name="retention_months" min="1" max="120" value="<?php echo esc_attr( $settings['retention_months'] ); ?>" />
			</label>
			<?php submit_button( __( '保存清理设置', 'be-optin' ), 'secondary', 'submit', false ); ?>
			<p class="description">
				<?php echo esc_html__( '下次清理时间：', 'be-optin' ); ?>
				<?php echo $next_run ? esc_html( gmdate( 'Y-m-d H:i:s', $next_run ) . ' UTC' ) : esc_html__( '未安排', 'be-optin' ); ?>
			</p>
		</form>

		<h2><?php echo esc_html__( '筛选记录', 'be-optin' ); ?></h2>
		<form method="get">
			<input type="hidden" name="page" value="be-optin-audit" />
			<select name="type">
				<option value=""><?php echo esc_html__( '全部类型', 'be-optin' ); ?></option>
				<option value="cookie" <?php selected( 'cookie', $filters['type'] ); ?>>cookie</option>
				<option value="email_subscribe" <?php selected( 'email_subscribe', $filters['type'] ); ?>>email_subscribe</option>
			</select>
			<select name="status">
				<option value=""><?php echo esc_html__( '全部状态', 'be-optin' ); ?></option>
				<option value="1" <?php selected( '1', $filters['status'] ); ?>><?php echo esc_html__( '同意', 'be-optin' ); ?></option>
				<option value="0" <?php selected( '0', $filters['status'] ); ?>><?php echo esc_html__( '拒绝', 'be-optin' ); ?></option>
				<option value="-1" <?php selected( '-1', $filters['status'] ); ?>><?php echo esc_html__( '撤回', 'be-optin' ); ?></option>
			</select>
			<input type="date" name="date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>" />
			<input type="date" name="date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>" />
			<?php submit_button( __( '筛选', 'be-optin' ), 'secondary', 'submit', false ); ?>
			<a class="button" href="<?php echo esc_url( $export_url ); ?>"><?php echo esc_html__( '导出CSV', 'be-optin' ); ?></a>
		</form>

		<p class="description"><?php echo esc_html( sprintf( __( '共 %d 条记录', 'be-optin' ), $total ) ); ?></p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php echo esc_html__( '类型', 'be-optin' ); ?></th>
					<th><?php echo esc_html__( '邮箱', 'be-optin' ); ?></th>
					<th><?php echo esc_html__( 'UTC同意时间', 'be-optin' ); ?></th>
					<th><?php echo esc_html__( '状态', 'be-optin' ); ?></th>
					<th><?php echo esc_html__( '文案版本', 'be-optin' ); ?></th>
					<th><?php echo esc_html__( 'UA', 'be-optin' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="6"><?php echo esc_html__( '暂无记录。', 'be-optin' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['consent_type'] ); ?></td>
							<td><?php echo esc_html( $row['user_email'] ? $row['user_email'] : '—' ); ?></td>
							<td><?php echo esc_html( $row['consent_time'] ); ?></td>
							<td><?php echo esc_html( beoptin_audit_status_label( $row['status'] ) ); ?></td>
							<td><?php echo esc_html( $row['consent_text_version'] ); ?></td>
							<td title="<?php echo esc_attr( $row['user_agent'] ); ?>"><?php echo esc_html( wp_html_excerpt( (string) $row['user_agent'], 80, '…' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<?php
		$total_pages = ceil( $total / $per_page );
		if ( $total_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			for ( $i = 1; $i <= $total_pages; $i++ ) {
				$url = add_query_arg( array_merge( $filters, array( 'page' => 'be-optin-audit', 'paged' => $i ) ), admin_url( 'admin.php' ) );
				echo '<a class="button' . ( $i === $paged ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '">' . (int) $i . '</a> ';
			}
			echo '</div></div>';
		}
		?>
	</div>
	<?php
}

/**
 * CSV 单元格防注入。
 */
function beoptin_audit_csv_cell( $value ) {
	$value = (string) $value;
	if ( preg_match( '/^[=+\-@]/', $value ) ) {
		$value = "'" . $value;
	}

	return $value;
}

/**
 * 后台导出 CSV。非公开链接，需管理员权限和 nonce。
 */
function beoptin_audit_export_csv() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '权限不足。', 'be-optin' ) );
	}
	check_admin_referer( 'beoptin_audit_export' );

	global $wpdb;
	$filters = beoptin_audit_get_filters();
	list( $where, $params ) = beoptin_audit_build_where( $filters );
	$table   = beoptin_audit_table();
	$rows    = $wpdb->get_results( beoptin_audit_prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY consent_time DESC", $params ), ARRAY_A );

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename="optin-consent-log-' . gmdate( 'YmdHis' ) . '.csv"' );

	$handle = fopen( 'php://output', 'w' );
	fwrite( $handle, "\xEF\xBB\xBF" );
	fputcsv(
		$handle,
		array(
			__( '类型', 'be-optin' ),
			__( '邮箱', 'be-optin' ),
			__( 'UTC同意时间', 'be-optin' ),
			__( '状态', 'be-optin' ),
			__( '文案版本', 'be-optin' ),
			__( 'UA', 'be-optin' ),
			__( '撤回时间', 'be-optin' ),
		)
	);

	foreach ( $rows as $row ) {
		fputcsv(
			$handle,
			array(
				beoptin_audit_csv_cell( $row['consent_type'] ),
				beoptin_audit_csv_cell( $row['user_email'] ),
				beoptin_audit_csv_cell( $row['consent_time'] ),
				beoptin_audit_csv_cell( beoptin_audit_status_label( $row['status'] ) ),
				beoptin_audit_csv_cell( $row['consent_text_version'] ),
				beoptin_audit_csv_cell( $row['user_agent'] ),
				beoptin_audit_csv_cell( $row['revoke_time'] ),
			)
		);
	}

	fclose( $handle );
	exit;
}
add_action( 'admin_post_beoptin_audit_export', 'beoptin_audit_export_csv' );

/**
 * 文案版本快照管理页面。
 */
function beoptin_snapshots_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '权限不足。', 'be-optin' ) );
	}

	$notice = '';
	if ( isset( $_POST['beoptin_snapshot_nonce'] ) ) {
		check_admin_referer( 'beoptin_snapshot_note', 'beoptin_snapshot_nonce' );
		$type     = sanitize_key( $_POST['snapshot_type'] );
		$version  = sanitize_text_field( $_POST['snapshot_version'] );
		$note     = sanitize_text_field( $_POST['snapshot_note'] );
		$option   = 'email' === $type ? 'beoptin_email_snapshots' : 'beoptin_cookie_snapshots';
		$snapshots = get_option( $option, array() );

		if ( is_array( $snapshots ) ) {
			foreach ( $snapshots as $index => $snapshot ) {
				if ( isset( $snapshot['version'] ) && $snapshot['version'] === $version ) {
					$snapshots[ $index ]['note'] = $note;
					break;
				}
			}
			update_option( $option, $snapshots );
			$notice = '<div class="notice notice-success"><p>' . esc_html__( '版本备注已保存。', 'be-optin' ) . '</p></div>';
		}
	}

	$types = array(
		'cookie' => __( 'Cookie 弹窗文案', 'be-optin' ),
		'email'  => __( '邮件订阅表单文案', 'be-optin' ),
	);
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( '文案版本快照管理', 'be-optin' ); ?></h1>
		<?php echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<p class="description"><?php echo esc_html__( '每次修改文案都会自动生成新版本，记录用户同意当时看到的完整文本。', 'be-optin' ); ?></p>

		<?php foreach ( $types as $type => $label ) : ?>
			<?php
			$option    = 'email' === $type ? 'beoptin_email_snapshots' : 'beoptin_cookie_snapshots';
			$snapshots = get_option( $option, array() );
			$snapshots = is_array( $snapshots ) ? array_reverse( $snapshots ) : array();
			$current   = beoptin_audit_current_text_version( $type );
			?>
			<h2><?php echo esc_html( $label ); ?> <?php echo esc_html( sprintf( __( '（当前：%s）', 'be-optin' ), $current ) ); ?></h2>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php echo esc_html__( '版本', 'be-optin' ); ?></th>
						<th><?php echo esc_html__( '时间', 'be-optin' ); ?></th>
						<th><?php echo esc_html__( '备注', 'be-optin' ); ?></th>
						<th><?php echo esc_html__( '原文', 'be-optin' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $snapshots ) ) : ?>
						<tr><td colspan="4"><?php echo esc_html__( '暂无快照。', 'be-optin' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $snapshots as $snapshot ) : ?>
							<tr>
								<td><?php echo esc_html( $snapshot['version'] ); ?></td>
								<td><?php echo esc_html( $snapshot['time'] ); ?></td>
								<td>
									<form method="post">
										<?php wp_nonce_field( 'beoptin_snapshot_note', 'beoptin_snapshot_nonce' ); ?>
										<input type="hidden" name="snapshot_type" value="<?php echo esc_attr( $type ); ?>" />
										<input type="hidden" name="snapshot_version" value="<?php echo esc_attr( $snapshot['version'] ); ?>" />
										<input type="text" name="snapshot_note" value="<?php echo esc_attr( $snapshot['note'] ); ?>" />
										<?php submit_button( __( '保存备注', 'be-optin' ), 'small', 'submit', false ); ?>
									</form>
								</td>
								<td><pre style="white-space:pre-wrap;"><?php echo wp_kses_post( $snapshot['text'] ); ?></pre></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * WP Cron 清理：撤回超过保留期的记录自动删除。
 */
function beoptin_audit_cleanup() {
	global $wpdb;

	$settings = beoptin_audit_settings();
	if ( empty( $settings['cleanup_enabled'] ) ) {
		return;
	}

	$months = min( 120, max( 1, absint( $settings['retention_months'] ) ) );
	$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $months * MONTH_IN_SECONDS ) );

	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM " . beoptin_audit_table() . " WHERE status = -1 AND revoke_time IS NOT NULL AND revoke_time < %s",
			$cutoff
		)
	);
}
add_action( 'beoptin_audit_cleanup_event', 'beoptin_audit_cleanup' );

/**
 * 同步 Cron 计划。
 */
function beoptin_audit_sync_cron() {
	$settings = beoptin_audit_settings();
	$hook     = 'beoptin_audit_cleanup_event';

	if ( ! empty( $settings['cleanup_enabled'] ) ) {
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
		}
	} else {
		wp_clear_scheduled_hook( $hook );
	}
}
add_action( 'init', 'beoptin_audit_sync_cron' );
