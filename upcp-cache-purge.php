<?php
/**
 * Plugin Name: NGINX Cache Purge
 * Description: Auto-purge individual pages on update and add quick admin bar links to purge cache instantly.
 * Author: UnicornPanel.net
 * Version: 1.2
 */

if (!defined('ABSPATH')) exit;

// --- CONFIG ---
define('NGINX_PURGE_BASE', home_url('/purge'));

/**
 * Core purge function
 * @param string $url The URL to purge.
 * @return array ['code'=>int,'body'=>string]
 */
function UnicornPanel_NGINX_Cache_Purge($url) {
	if (empty($url)) return ['code' => 0, 'body' => 'Empty URL'];

	$endpoint = trailingslashit(NGINX_PURGE_BASE) . ltrim(parse_url($url, PHP_URL_PATH), '/');

	$ch = curl_init($endpoint);
	curl_setopt_array($ch, [
		CURLOPT_CUSTOMREQUEST => 'PURGE',
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_HEADER => true,
		CURLOPT_TIMEOUT => 10,
	]);
	$response = curl_exec($ch);
	$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$header_size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
	curl_close($ch);

	$body = substr($response, $header_size);
	error_log("[NGINX PURGE] HTTP {$code} -> {$endpoint}");

	return ['code' => $code, 'body' => $body];
}

/**
 * Automatically purge cache when a post/page/media is updated.
 */
add_action('save_post', function ($post_id) {
	if (wp_is_post_revision($post_id)) return;

	$url = get_permalink($post_id);
	if ($url) UnicornPanel_NGINX_Cache_Purge($url);

	// Purge homepage too
	UnicornPanel_NGINX_Cache_Purge(home_url('/'));
});

/**
 * Purge all cache when menus, widgets, theme, or plugin changes occur.
 */
add_action('wp_update_nav_menu', function () {
    UnicornPanel_NGINX_Cache_Purge('*');
});

add_action('update_option_sidebars_widgets', function () {
    UnicornPanel_NGINX_Cache_Purge('*');
});

add_action('customize_save_after', function () {
    UnicornPanel_NGINX_Cache_Purge('*');
});

add_action('upgrader_process_complete', function ($upgrader_object, $options) {
    if (!empty($options['action']) && in_array($options['action'], ['update', 'install', 'delete'])) {
        UnicornPanel_NGINX_Cache_Purge('*');
    }
}, 10, 2);

/**
 * Add admin bar dropdown with instant purge actions.
 */
add_action('admin_bar_menu', function ($wp_admin_bar) {
	if (!current_user_can('manage_options')) return;

	$wp_admin_bar->add_node([
		'id'    => 'nginx-cache',
		'title' => 'Cache',
		'href'  => '#',
	]);

	// Purge All
	$wp_admin_bar->add_node([
		'id'     => 'nginx-cache-purge-all',
		'parent' => 'nginx-cache',
		'title'  => 'Purge All',
		'href'   => wp_nonce_url(add_query_arg('nginx_purge', 'all'), 'nginx_purge'),
	]);

	// Purge This Page (frontend only)
	if (!is_admin() && is_user_logged_in()) {
		global $wp;
		$current_url = home_url(add_query_arg([], $wp->request));

		$wp_admin_bar->add_node([
			'id'     => 'nginx-cache-purge-this',
			'parent' => 'nginx-cache',
			'title'  => 'Purge This Page',
			'href'   => wp_nonce_url(add_query_arg([
				'nginx_purge' => 'this',
				'url' => urlencode($current_url),
			]), 'nginx_purge'),
		]);
	}
}, 100);

/**
 * Handle purge actions triggered via query (?nginx_purge=all/this)
 */
add_action('init', function () {
	if (!is_user_logged_in() || !current_user_can('manage_options')) return;
	if (!isset($_GET['nginx_purge']) || !wp_verify_nonce($_GET['_wpnonce'] ?? '', 'nginx_purge')) return;

	$action = sanitize_text_field($_GET['nginx_purge']);
	$result = null;

	if ($action === 'all') {
		$result = UnicornPanel_NGINX_Cache_Purge('*');
	} elseif ($action === 'this' && !empty($_GET['url'])) {
		$url = esc_url_raw($_GET['url']);
		$result = UnicornPanel_NGINX_Cache_Purge($url);
	}

	if ($result) {
		if ($result['code'] == 200) {
			// Success: frontend + backend visual with fade-out
			$fade_js = "<script>
				setTimeout(() => {
					const el = document.querySelector('#upcp-cache-purged');
					if (el) el.style.opacity = '0';
					setTimeout(()=>el?.remove(), 1000);
				}, 5000);
			</script>";

			add_action('wp_footer', function () use ($fade_js) {
				echo '<div id="upcp-cache-purged" style="position:fixed;bottom:20px;right:20px;background:#1d2327;color:#fff;padding:10px 20px;border-radius:6px;z-index:9999;font-size:14px;transition:opacity 1s;">✅ Cache Purged</div>' . $fade_js;
			});

			add_action('admin_notices', function () use ($fade_js) {
				echo '<div id="upcp-cache-purged" class="notice notice-success is-dismissible" style="transition:opacity 1s;"><p><strong>✅ Cache Purged</strong></p></div>' . $fade_js;
			});
		} else {
			// Error: show returned body
			add_action('wp_footer', function () use ($result) {
				echo '<pre style="position:fixed;bottom:10px;right:10px;max-width:600px;max-height:400px;overflow:auto;background:#111;color:#eee;padding:10px;border-radius:8px;z-index:9999;font-size:12px;white-space:pre-wrap;">';
				echo '⚠️ Purge Error (HTTP ' . esc_html($result['code']) . ")\n\n";
				echo esc_html($result['body']);
				echo '</pre>';
			});
			add_action('admin_notices', function () use ($result) {
				echo '<div class="notice notice-error"><p><strong>Cache Purge Failed (HTTP ' . esc_html($result['code']) . ')</strong></p><pre style="white-space:pre-wrap;">' . esc_html($result['body']) . '</pre></div>';
			});
		}
	}
});
