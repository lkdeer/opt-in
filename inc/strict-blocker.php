<?php
/**
 * Opt-in 严格合规自动拦截器
 *
 * 策略：默认拦截所有非本站外部资源与常见统计内联脚本；只放行本站域名和后台白名单域名。
 * 用户同意后，本拦截器不启动，页面按原始 HTML 输出，所有获准脚本正常加载。
 * 用户未选择或拒绝时，本拦截器在模板输出层统一改写 HTML，主题现有和后期新增资源会自动进入拦截。
 */

defined( 'ABSPATH' ) || exit;

/**
 * 是否启用严格自动拦截。
 */
function beoptin_strict_enabled() {
	$options = beoptin_options();

	return ! empty( $options['enabled'] ) && ! empty( $options['strict_mode'] );
}

/**
 * 清洗后台白名单域名，每行一个。
 */
function beoptin_sanitize_domains( $value ) {
	$value = is_string( $value ) ? $value : '';
	$lines = preg_split( '/\r\n|\r|\n/', $value );
	$clean = array();

	if ( ! is_array( $lines ) ) {
		return '';
	}

	foreach ( $lines as $line ) {
		$line = strtolower( trim( $line ) );
		if ( '' === $line ) {
			continue;
		}

		$line = preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $line );
		$line = trim( $line, "/ \t" );
		$host = parse_url( '//' . $line, PHP_URL_HOST );
		if ( $host ) {
			$line = $host;
		}
		$line = trim( $line, '.' );

		if ( '' === $line ) {
			continue;
		}

		if ( preg_match( '/^(\*\.)?([a-z0-9-]+\.)*[a-z0-9-]+$/i', $line ) ) {
			$clean[] = $line;
		}
	}

	return implode( "\n", array_unique( $clean ) );
}

/**
 * 获取白名单域名数组。
 */
function beoptin_allow_domains() {
	$options = beoptin_options();
	$value   = isset( $options['allow_domains'] ) ? $options['allow_domains'] : '';
	$value   = apply_filters( 'beoptin_allow_domains', $value, $options );
	$clean   = beoptin_sanitize_domains( $value );

	return '' === $clean ? array() : explode( "\n", $clean );
}

/**
 * 获取当前站点域名列表。
 */
function beoptin_site_hosts() {
	$hosts = array();
	$urls  = array( home_url(), site_url() );

	foreach ( $urls as $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host ) {
			$hosts[] = strtolower( $host );
		}
	}

	return apply_filters( 'beoptin_site_hosts', array_unique( $hosts ) );
}

/**
 * 域名匹配，支持 *.example.com。
 */
function beoptin_host_matches_pattern( $host, $pattern ) {
	$host    = strtolower( trim( $host ) );
	$pattern = strtolower( trim( $pattern ) );

	if ( '' === $host || '' === $pattern ) {
		return false;
	}

	if ( '*' === $pattern ) {
		return true;
	}

	if ( 0 === strpos( $pattern, '*.' ) ) {
		$suffix = substr( $pattern, 2 );
		return $host === $suffix || ( strlen( $host ) > strlen( $suffix ) && substr( $host, - strlen( $suffix ) - 1 ) === '.' . $suffix );
	}

	return $host === $pattern;
}

/**
 * URL 是否允许直接加载。
 */
function beoptin_is_allowed_url( $url ) {
	$url = trim( (string) $url );

	if ( '' === $url || 0 === strpos( $url, '#' ) ) {
		return true;
	}

	if ( preg_match( '#^about:blank$#i', $url ) || preg_match( '#^data:image/#i', $url ) ) {
		return true;
	}

	if ( preg_match( '#^(data|blob|javascript):#i', $url ) ) {
		return false;
	}

	$parsed = wp_parse_url( $url );
	if ( empty( $parsed['host'] ) ) {
		return true;
	}

	$host = strtolower( $parsed['host'] );

	foreach ( beoptin_site_hosts() as $site_host ) {
		if ( beoptin_host_matches_pattern( $host, $site_host ) ) {
			return true;
		}
	}

	foreach ( beoptin_allow_domains() as $allow_domain ) {
		if ( beoptin_host_matches_pattern( $host, $allow_domain ) ) {
			return true;
		}
	}

	return false;
}

/**
 * srcset 中是否存在未放行外部 URL。
 */
function beoptin_srcset_has_external( $srcset ) {
	$srcset = trim( (string) $srcset );
	if ( '' === $srcset ) {
		return false;
	}

	$candidates = preg_split( '/\s*,\s*/', $srcset );
	if ( ! is_array( $candidates ) ) {
		return false;
	}

	foreach ( $candidates as $candidate ) {
		$parts = preg_split( '/\s+/', trim( $candidate ) );
		if ( ! is_array( $parts ) || empty( $parts[0] ) ) {
			continue;
		}
		if ( ! beoptin_is_allowed_url( $parts[0] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * 读取标签属性，兼容单引号、双引号和无引号写法。
 */
function beoptin_get_tag_attr( $tag, $name ) {
	$name = preg_quote( $name, '/' );

	if ( preg_match( '/\b' . $name . '\s*=\s*"([^"]*)"/i', $tag, $matches ) ) {
		return $matches[1];
	}
	if ( preg_match( '/\b' . $name . "\s*=\s*'([^']*)'/i", $tag, $matches ) ) {
		return $matches[1];
	}
	if ( preg_match( '/\b' . $name . '\s*=\s*([^\s>]+)/i', $tag, $matches ) ) {
		return $matches[1];
	}

	return '';
}

/**
 * 重命名标签属性，保留原始属性值。
 */
function beoptin_rename_tag_attr( $tag, $old_name, $new_name ) {
	$old = preg_quote( $old_name, '/' );

	if ( preg_match( '/\b' . $old . '\s*=\s*"([^"]*)"/i', $tag ) ) {
		return preg_replace( '/\b' . $old . '\s*=\s*"([^"]*)"/i', $new_name . '="$1"', $tag, 1 );
	}
	if ( preg_match( '/\b' . $old . "\s*=\s*'([^']*)'/i", $tag ) ) {
		return preg_replace( '/\b' . $old . "\s*=\s*'([^']*)'/i", $new_name . "='\$1'", $tag, 1 );
	}
	if ( preg_match( '/\b' . $old . '\s*=\s*([^\s>]+)/i', $tag ) ) {
		return preg_replace( '/\b' . $old . '\s*=\s*([^\s>]+)/i', $new_name . '=$1', $tag, 1 );
	}

	return $tag;
}

/**
 * 写入或覆盖标签属性。
 */
function beoptin_set_tag_attr( $tag, $name, $value ) {
	$quoted = preg_quote( $name, '/' );
	$replacement = $name . '="' . esc_attr( $value ) . '"';
	$pattern = '/\b' . $quoted . '\s*=\s*(["\']).*?\\1/i';

	if ( preg_match( $pattern, $tag ) ) {
		return preg_replace( $pattern, $replacement, $tag, 1 );
	}

	$pattern = '/\b' . $quoted . '\s*=\s*[^\s>]+/i';
	if ( preg_match( $pattern, $tag ) ) {
		return preg_replace( $pattern, $replacement, $tag, 1 );
	}

	if ( preg_match( '/\s*\/?>$/', $tag ) ) {
		return preg_replace( '/\s*(\/?>)$/', ' ' . $replacement . ' $1', $tag, 1 );
	}

	return $tag . ' ' . $replacement;
}

/**
 * 常见统计 / 广告内联脚本特征。
 */
function beoptin_suspicious_inline_patterns() {
	$patterns = array(
		'googletagmanager\\.com',
		'google-analytics\\.com',
		'\\bgtag\\s*\\(',
		'\\bga\\s*\\(\\s*["\']UA-',
		'dataLayer\\s*=\\s*dataLayer',
		'adsbygoogle',
		'doubleclick\\.net',
		'connect\\.facebook\\.net',
		'fbevents\\s*\\(',
		'hm\\.baidu\\.com',
		'_hmt\\s*\\(',
		'cnzz\\.com',
		'umeng\\.com',
		'clarity\\.ms',
		'hotjar\\.com',
		'\\bhj\\s*\\(',
		'matomo',
		'piwik',
		'analytics\\.tiktok\\.com',
		'百度统计',
		'统计代码',
	);

	return apply_filters( 'beoptin_suspicious_script_patterns', $patterns );
}

/**
 * 判断内联脚本是否像统计 / 广告 / 追踪代码。
 */
function beoptin_is_suspicious_inline_script( $script ) {
	foreach ( beoptin_suspicious_inline_patterns() as $pattern ) {
		$pattern = str_replace( '#', '\\#', (string) $pattern );
		if ( '' === $pattern ) {
			continue;
		}
		if ( @preg_match( '#' . $pattern . '#i', $script ) ) {
			return true;
		}
	}

	return false;
}

/**
 * 将 script 标记为不执行。
 */
function beoptin_mark_script_blocked( $script, $reason ) {
	if ( ! preg_match( '/<script\b[^>]*>/i', $script, $matches ) ) {
		return $script;
	}

	$open = $matches[0];
	$open = beoptin_rename_tag_attr( $open, 'src', 'data-be-optin-src' );
	$open = beoptin_set_tag_attr( $open, 'type', 'text/plain' );
	$open = beoptin_set_tag_attr( $open, 'data-be-optin-blocked', $reason );

	return preg_replace_callback(
		'/<script\b[^>]*>/i',
		function ( $matches ) use ( $open ) {
			return $open;
		},
		$script,
		1
	);
}

/**
 * 拦截外部 script 与常见统计内联 script。
 */
function beoptin_block_script_tags( $html ) {
	return preg_replace_callback(
		'/<script\b[^>]*>.*?<\/script\s*>/is',
		function ( $matches ) {
			$script = $matches[0];
			$src    = beoptin_get_tag_attr( $script, 'src' );

			if ( '' !== $src && ! beoptin_is_allowed_url( $src ) ) {
				return beoptin_mark_script_blocked( $script, 'external' );
			}

			if ( '' === $src && beoptin_is_suspicious_inline_script( $script ) ) {
				return beoptin_mark_script_blocked( $script, 'inline' );
			}

			return $script;
		},
		$html
	);
}

/**
 * 拦截外部 link 资源，例如第三方 CSS、preconnect、preload。
 */
function beoptin_block_link_tags( $html ) {
	return preg_replace_callback(
		'/<link\b[^>]*>/i',
		function ( $matches ) {
			$tag  = $matches[0];
			$href = beoptin_get_tag_attr( $tag, 'href' );

			if ( '' !== $href && ! beoptin_is_allowed_url( $href ) ) {
				$tag = beoptin_rename_tag_attr( $tag, 'href', 'data-be-optin-href' );
				$tag = beoptin_set_tag_attr( $tag, 'data-be-optin-blocked', 'link' );
			}

			return $tag;
		},
		$html
	);
}

/**
 * 拦截 iframe / embed / object / video / audio / source。
 */
function beoptin_block_embed_tags( $html ) {
	return preg_replace_callback(
		'/<(iframe|embed|object|video|audio|source)\b[^>]*>/i',
		function ( $matches ) {
			$tag     = $matches[0];
			$blocked = false;

			$src = beoptin_get_tag_attr( $tag, 'src' );
			if ( '' !== $src && ! beoptin_is_allowed_url( $src ) ) {
				$tag     = beoptin_rename_tag_attr( $tag, 'src', 'data-be-optin-src' );
				$blocked = true;
			}

			$data = beoptin_get_tag_attr( $tag, 'data' );
			if ( '' !== $data && ! beoptin_is_allowed_url( $data ) ) {
				$tag     = beoptin_rename_tag_attr( $tag, 'data', 'data-be-optin-data' );
				$blocked = true;
			}

			$srcset = beoptin_get_tag_attr( $tag, 'srcset' );
			if ( '' !== $srcset && beoptin_srcset_has_external( $srcset ) ) {
				$tag     = beoptin_rename_tag_attr( $tag, 'srcset', 'data-be-optin-srcset' );
				$blocked = true;
			}

			if ( $blocked ) {
				$tag = beoptin_set_tag_attr( $tag, 'data-be-optin-blocked', 'embed' );
			}

			return $tag;
		},
		$html
	);
}

/**
 * 拦截外链图片与追踪像素。
 */
function beoptin_block_image_tags( $html ) {
	return preg_replace_callback(
		'/<img\b[^>]*>/i',
		function ( $matches ) {
			$tag     = $matches[0];
			$blocked = false;

			$src = beoptin_get_tag_attr( $tag, 'src' );
			if ( '' !== $src && ! beoptin_is_allowed_url( $src ) ) {
				$tag     = beoptin_rename_tag_attr( $tag, 'src', 'data-be-optin-src' );
				$blocked = true;
			}

			$srcset = beoptin_get_tag_attr( $tag, 'srcset' );
			if ( '' !== $srcset && beoptin_srcset_has_external( $srcset ) ) {
				$tag     = beoptin_rename_tag_attr( $tag, 'srcset', 'data-be-optin-srcset' );
				$blocked = true;
			}

			if ( $blocked ) {
				$tag = beoptin_set_tag_attr( $tag, 'data-be-optin-blocked', 'image' );
			}

			return $tag;
		},
		$html
	);
}

/**
 * 判断 CSS 中是否存在未放行外部 URL。
 */
function beoptin_style_has_external_url( $style ) {
	$style = (string) $style;
	if ( '' === $style ) {
		return false;
	}

	if ( preg_match_all( '/url\s*\(\s*(["\']?)(.*?)\1\s*\)/i', $style, $matches ) ) {
		foreach ( $matches[2] as $url ) {
			$url = trim( $url );
			if ( '' === $url ) {
				continue;
			}
			if ( ! beoptin_is_allowed_url( $url ) ) {
				return true;
			}
		}
	}

	if ( preg_match_all( '/@import\s+(["\'])(.*?)\1/i', $style, $matches ) ) {
		foreach ( $matches[2] as $url ) {
			$url = trim( $url );
			if ( '' !== $url && ! beoptin_is_allowed_url( $url ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * 拦截内联 style 中的外部 url / @import。
 */
function beoptin_block_inline_styles( $html ) {
	$pattern = '/<[^>]+style\s*=\s*(["\']).*?\\1[^>]*>/is';

	return preg_replace_callback(
		$pattern,
		function ( $matches ) {
			$tag   = $matches[0];
			$style = beoptin_get_tag_attr( $tag, 'style' );

			if ( '' !== $style && beoptin_style_has_external_url( $style ) ) {
				$tag = beoptin_rename_tag_attr( $tag, 'style', 'data-be-optin-style' );
				$tag = beoptin_set_tag_attr( $tag, 'data-be-optin-blocked', 'style' );
			}

			return $tag;
		},
		$html
	);
}

/**
 * 拦截 style 标签中的外部 url / @import。
 */
function beoptin_block_style_tags( $html ) {
	return preg_replace_callback(
		'/<style\b[^>]*>.*?<\/style\s*>/is',
		function ( $matches ) {
			$style = $matches[0];
			if ( ! beoptin_style_has_external_url( $style ) ) {
				return $style;
			}

			if ( ! preg_match( '/<style\b[^>]*>/i', $style, $open_matches ) ) {
				return $style;
			}

			$open = $open_matches[0];
			$open = beoptin_set_tag_attr( $open, 'media', 'not all' );
			$open = beoptin_set_tag_attr( $open, 'data-be-optin-blocked', 'style' );

			return preg_replace_callback(
				'/<style\b[^>]*>/i',
				function ( $matches ) use ( $open ) {
					return $open;
				},
				$style,
				1
			);
		},
		$html
	);
}

/**
 * 对最终 HTML 执行统一拦截。
 */
function beoptin_process_html( $html ) {
	if ( ! beoptin_strict_enabled() ) {
		return $html;
	}

	if ( 'accepted' === beoptin_current_consent() ) {
		return $html;
	}

	if ( '' === trim( (string) $html ) ) {
		return $html;
	}

	if ( ! preg_match( '/<html[\s>]/i', $html ) && ! preg_match( '/<body[\s>]/i', $html ) ) {
		return $html;
	}

	$html = beoptin_block_script_tags( $html );
	$html = beoptin_block_style_tags( $html );
	$html = beoptin_block_link_tags( $html );
	$html = beoptin_block_embed_tags( $html );
	$html = beoptin_block_image_tags( $html );
	$html = beoptin_block_inline_styles( $html );

	return apply_filters( 'beoptin_processed_html', $html );
}

/**
 * 是否启动 HTML 输出缓冲。
 */
function beoptin_should_start_buffer() {
	if ( is_admin() ) {
		return false;
	}

	if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		return false;
	}

	if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
		return false;
	}

	if ( is_feed() || is_robots() || is_trackback() ) {
		return false;
	}

	if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
		return false;
	}

	if ( function_exists( 'wp_is_xml_request' ) && wp_is_xml_request() ) {
		return false;
	}

	if ( ! beoptin_strict_enabled() ) {
		return false;
	}

	if ( 'accepted' === beoptin_current_consent() ) {
		return false;
	}

	return true;
}

/**
 * CSP 允许的来源。
 */
function beoptin_csp_allowed_sources() {
	$sources = array( "'self'" );
	$domains = array_merge( beoptin_site_hosts(), beoptin_allow_domains() );

	foreach ( $domains as $domain ) {
		$domain = strtolower( trim( (string) $domain ) );
		if ( '' === $domain || '*' === $domain ) {
			continue;
		}
		$sources[] = $domain;
	}

	return apply_filters( 'beoptin_csp_allowed_sources', array_values( array_unique( $sources ) ) );
}

/**
 * 发送严格 CSP，阻止 JS 运行时动态注入第三方资源。
 */
function beoptin_send_strict_csp() {
	if ( ! beoptin_should_start_buffer() || headers_sent() ) {
		return;
	}

	$sources = beoptin_csp_allowed_sources();

	$script_sources = array_values( array_unique( array_merge( array( "'self'", "'unsafe-inline'", "'unsafe-eval'" ), $sources ) ) );
	$style_sources  = array_values( array_unique( array_merge( array( "'self'", "'unsafe-inline'" ), $sources ) ) );
	$image_sources  = array_values( array_unique( array_merge( array( "'self'", 'data:', 'blob:' ), $sources ) ) );
	$font_sources   = array_values( array_unique( array_merge( array( "'self'", 'data:' ), $sources ) ) );
	$media_sources  = array_values( array_unique( array_merge( array( "'self'", 'blob:' ), $sources ) ) );

	$policy = sprintf(
		"default-src 'self'; base-uri 'self'; object-src 'none'; script-src %s; style-src %s; img-src %s; font-src %s; frame-src %s; child-src %s; connect-src %s; media-src %s; worker-src %s",
		implode( ' ', $script_sources ),
		implode( ' ', $style_sources ),
		implode( ' ', $image_sources ),
		implode( ' ', $font_sources ),
		implode( ' ', $sources ),
		implode( ' ', $sources ),
		implode( ' ', $sources ),
		implode( ' ', $media_sources ),
		implode( ' ', array_values( array_unique( array_merge( array( "'self'", 'blob:' ), $sources ) ) ) )
	);

	$policy = apply_filters( 'beoptin_csp_policy', $policy );
	if ( $policy ) {
		header( 'Content-Security-Policy: ' . $policy, false );
	}
}

/**
 * 在模板输出前启动缓冲，覆盖主题硬编码与后期新增资源。
 */
function beoptin_start_html_buffer() {
	static $started = false;

	if ( $started || ! beoptin_should_start_buffer() ) {
		return;
	}

	$started = true;
	ob_start( 'beoptin_process_html' );
}

add_action( 'template_redirect', 'beoptin_send_strict_csp', 1 );
add_action( 'template_redirect', 'beoptin_start_html_buffer', 0 );
