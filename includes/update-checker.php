<?php
/**
 * GitHub Release 更新通道
 *
 * 不依赖第三方更新库，使用 WordPress HTTP API + GitHub REST API。
 * 配置方式（可写入 wp-config.php）：
 *   define( 'BE_OPTIN_UPDATE_REPO', '你的用户名/你的仓库名' );
 *   define( 'BE_OPTIN_UPDATE_TOKEN', 'ghp_xxx' ); // 私有仓库可选
 */

defined( 'ABSPATH' ) || exit;

/**
 * 仓库标识，格式：owner/repo。
 */
function beoptin_update_repo() {
	$repo = defined( 'BE_OPTIN_UPDATE_REPO' ) ? BE_OPTIN_UPDATE_REPO : 'lkdeer/wp-be-optin';

	return apply_filters( 'beoptin_update_repo', $repo );
}

/**
 * 私有仓库访问令牌。
 */
function beoptin_update_token() {
	$token = defined( 'BE_OPTIN_UPDATE_TOKEN' ) ? BE_OPTIN_UPDATE_TOKEN : '';

	return apply_filters( 'beoptin_update_token', $token );
}

/**
 * 请求 GitHub Releases。
 */
function beoptin_update_fetch_release( $force = false ) {
	$cache_key = 'beoptin_update_release';
	if ( ! $force ) {
		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}
	}

	$repo = beoptin_update_repo();
	if ( ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
		return false;
	}

	$url     = 'https://api.github.com/repos/' . $repo . '/releases/latest';
	$headers = array(
		'Accept'     => 'application/vnd.github+json',
		'User-Agent' => 'BE-Opt-In-Update-Checker',
	);

	$token = beoptin_update_token();
	if ( '' !== $token ) {
		$headers['Authorization'] = 'Bearer ' . $token;
	}

	$response = wp_remote_get(
		$url,
		array(
			'headers' => $headers,
			'timeout' => 12,
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return false;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $body ) || empty( $body['tag_name'] ) ) {
		return false;
	}

	set_transient( $cache_key, $body, 6 * HOUR_IN_SECONDS );

	return $body;
}

/**
 * 获取更新包地址。优先使用 Release 中的 ZIP 附件，否则使用源码归档。
 */
function beoptin_update_package_url( $release ) {
	$repo = beoptin_update_repo();

	if ( ! empty( $release['assets'] ) && is_array( $release['assets'] ) ) {
		foreach ( $release['assets'] as $asset ) {
			if ( empty( $asset['name'] ) || empty( $asset['browser_download_url'] ) ) {
				continue;
			}
			if ( '.zip' === strtolower( substr( $asset['name'], -4 ) ) ) {
				return $asset['browser_download_url'];
			}
		}
	}

	$tag = isset( $release['tag_name'] ) ? $release['tag_name'] : '';

	return 'https://github.com/' . $repo . '/archive/refs/tags/' . rawurlencode( $tag ) . '.zip';
}

/**
 * 给 WordPress 插件更新检查器返回更新信息。
 */
function beoptin_update_plugins_filter( $update, $plugin_data, $plugin_file, $locales ) {
	$our_file = plugin_basename( BE_OPTIN_PLUGIN_FILE );
	if ( $plugin_file !== $our_file ) {
		return $update;
	}

	$release = beoptin_update_fetch_release();
	if ( ! $release ) {
		return $update;
	}

	$tag     = $release['tag_name'];
	$version = ltrim( $tag, 'v' );
	if ( ! version_compare( $version, BE_OPTIN_PLUGIN_VERSION, '>' ) ) {
		return $update;
	}

	$repo = beoptin_update_repo();

	return array(
		'id'          => $tag,
		'slug'        => BE_OPTIN_PLUGIN_SLUG,
		'plugin'      => $plugin_file,
		'new_version' => $version,
		'url'         => 'https://github.com/' . $repo,
		'package'     => beoptin_update_package_url( $release ),
		'icons'       => array(),
		'banners'     => array(),
		'tested'      => get_bloginfo( 'version' ),
		'requires'    => '5.9',
		'requires_php'=> '7.4',
	);
}
add_filter( 'update_plugins_github.com', 'beoptin_update_plugins_filter', 10, 4 );

/**
 * 插件详情弹窗信息。
 */
function beoptin_plugins_api( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || empty( $args->slug ) || BE_OPTIN_PLUGIN_SLUG !== $args->slug ) {
		return $result;
	}

	$release = beoptin_update_fetch_release();
	if ( ! $release ) {
		return $result;
	}

	$repo    = beoptin_update_repo();
	$version = ltrim( $release['tag_name'], 'v' );
	$body    = isset( $release['body'] ) ? (string) $release['body'] : '';

	return (object) array(
		'name'            => 'BE Opt-in Compliance',
		'slug'            => BE_OPTIN_PLUGIN_SLUG,
		'version'         => $version,
		'author'          => '<a href="https://github.com/' . esc_attr( $repo ) . '">BE</a>',
		'homepage'        => 'https://github.com/' . $repo,
		'short_description'=> __( 'Cookie Opt-in 合规弹窗、严格拦截与同意记录审计。', 'be-optin' ),
		'download_link'   => beoptin_update_package_url( $release ),
		'sections'        => array(
			'description' => __( '原生 WordPress 实现，无第三方 Cookie 插件依赖。', 'be-optin' ),
			'changelog'   => nl2br( esc_html( $body ) ),
		),
	);
}
add_filter( 'plugins_api', 'beoptin_plugins_api', 10, 3 );

/**
 * GitHub 源码归档解压后目录名通常是 wp-be-optin-1.0.0，
 * WordPress 插件升级需要目录名保持 be-opt-in，这里统一重命名。
 */
function beoptin_upgrader_source_selection( $source, $remote_source, $upgrader, $hook_extra ) {
	if ( ! isset( $hook_extra['plugin'] ) || plugin_basename( BE_OPTIN_PLUGIN_FILE ) !== $hook_extra['plugin'] ) {
		return $source;
	}

	$basename = basename( $source );
	if ( BE_OPTIN_PLUGIN_SLUG === $basename ) {
		return $source;
	}

	$target = dirname( $source ) . '/' . BE_OPTIN_PLUGIN_SLUG;
	if ( $target === $source ) {
		return $source;
	}

	if ( @rename( $source, $target ) ) {
		return $target;
	}

	return $source;
}
add_filter( 'upgrader_source_selection', 'beoptin_upgrader_source_selection', 10, 4 );
