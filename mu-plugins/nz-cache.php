<?php
/**
 * Plugin Name: NZ Cache
 * Description: Static page cache for the neziskovky.space multisite. PHP writes HTML files, Apache serves them (see htaccess/nz-cache.conf).
 * License: GPL-2.0-or-later
 *
 * Files: wp-content/cache/nz/{host}/{path}/index.html
 * Cached: anonymous HTTPS GET, no query string, 200 text/html, no Set-Cookie / no-cache headers, no DONOTCACHEPAGE.
 * Purge: whole site on any content change, admin bar button, `wp nz-cache purge`. Expiry: cron (see README).
 * Inactive on sites where WP Rocket is still active, so sites can migrate one by one.
 */

defined('ABSPATH') || exit;

const NZ_CACHE_DIR = WP_CONTENT_DIR . '/cache/nz';
// Must match the cookie condition in htaccess/nz-cache.conf.
const NZ_CACHE_BYPASS_COOKIES = '/^(wordpress_logged_in_|wp-postpass_|comment_author_|woocommerce_items_in_cart|wp_woocommerce_session_)/';

/** Cache file for a host + raw request URI, or null when the URL must not be cached. Pure: tested in tests/. */
function nz_cache_file(string $host, string $uri): ?string {
	$host = strtolower($host);
	if (!preg_match('/^[a-z0-9.-]+$/', $host)) return null;
	if (str_contains($uri, '?')) return null;
	$path = rawurldecode($uri); // Apache's %{REQUEST_URI} is decoded, so files are stored decoded.
	if ($path === '' || $path[0] !== '/' || !str_ends_with($path, '/')) return null;
	if (str_contains($path, '..') || str_contains($path, "\0") || str_contains($path, '//')) return null;
	return NZ_CACHE_DIR . '/' . $host . $path . 'index.html';
}

/** Whether a finished response may be stored. Pure: tested in tests/. */
function nz_cache_storable(int $status, array $headers, string $html): bool {
	if ($status !== 200 || !str_contains($html, '</html>')) return false;
	foreach ($headers as $h) {
		if (stripos($h, 'set-cookie:') === 0) return false;
		if (stripos($h, 'cache-control:') === 0 && preg_match('/no-cache|no-store|private/i', $h)) return false;
		if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return false;
	}
	return true;
}

/** Front-end speed fixes applied to cached pages (WP Rocket's lazyload + preconnect). Pure: tested in tests/. */
function nz_cache_optimize_html(string $html, bool $lazyload = true, bool $preconnect = true): string {
	// Oxygen image elements don't get core's loading="lazy". Skip the first two <img>: logo and likely LCP image.
	$n = 0;
	if ($lazyload) $html = preg_replace_callback('/<(img|iframe)\b[^>]*>/i', function ($m) use (&$n) {
		$is_img = strtolower($m[1]) === 'img';
		if (($is_img && ++$n <= 2) || preg_match('/\sloading\s*=/i', $m[0])) return $m[0];
		return preg_replace('/^<(img|iframe)\b/i', '<$1 loading="lazy"', $m[0]);
	}, $html);
	if ($preconnect && str_contains($html, 'fonts.googleapis.com') &&!preg_match('/preconnect[^>]+fonts\.gstatic\.com/i', $html)) {
		$html = preg_replace('/<head\b[^>]*>/i', '$0<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>', $html, 1);
	}
	return $html;
}

// Features configurable in Network Admin > Settings > NZ Cache (defaults) and per site in Tools > NZ Cache (super admins).
const NZ_CACHE_FEATURES = [
	'cache' => 'Cache stránok',
	'lazyload' => 'Lazyload obrázkov a iframe',
	'preconnect' => 'Preconnect pre Google Fonts',
	'warm' => 'Predohriatie cache po vymazaní',
	'heartbeat' => 'Spomalený Heartbeat',
];

/** Per-site 'on'/'off' wins, else the network value, else on. Pure: tested in tests/. */
function nz_cache_resolve(array $network, array $site, string $feature): bool {
	$s = $site[$feature] ?? 'inherit';
	if ($s === 'on' || $s === 'off') return $s === 'on';
	return (bool) ($network[$feature] ?? true);
}

function nz_cache_network_options(): array {
	return (array) get_site_option('nz_cache_network', []);
}

function nz_cache_on(string $feature): bool {
	return nz_cache_resolve(nz_cache_network_options(), (array) get_option('nz_cache_site', []), $feature);
}

function nz_cache_active(): bool {
	return !defined('WP_ROCKET_VERSION') && nz_cache_on('cache');
}

function nz_cache_request_cacheable(): bool {
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !is_ssl()) return false;
	if (is_user_logged_in() || defined('DONOTCACHEPAGE')) return false;
	foreach (array_keys($_COOKIE) as $c) if (preg_match(NZ_CACHE_BYPASS_COOKIES, $c)) return false;
	if (is_search() || is_404() || is_feed() || is_preview() || is_trackback() || is_robots() || is_customize_preview()) return false;
	if (is_singular() && post_password_required()) return false;
	if (function_exists('is_woocommerce') && (is_cart() || is_checkout() || is_account_page())) return false;
	return true;
}

add_action('template_redirect', function () {
	if (!nz_cache_active() || !nz_cache_request_cacheable()) return;
	$file = nz_cache_file($_SERVER['HTTP_HOST'] ?? '', $_SERVER['REQUEST_URI'] ?? '');
	if (!$file) return;
	ob_start(function ($html) use ($file) {
		// DONOTCACHEPAGE can be defined late (e.g. by a shortcode while rendering).
		if (defined('DONOTCACHEPAGE') || !nz_cache_storable(http_response_code() ?: 200, headers_list(), $html)) return $html;
		$html = nz_cache_optimize_html($html, nz_cache_on('lazyload'), nz_cache_on('preconnect'));
		nz_cache_write($file, $html . "\n<!-- nz-cache " . gmdate('c') . ' -->');
		return $html;
	});
}, PHP_INT_MAX);

function nz_cache_write(string $file, string $html): void {
	$dir = dirname($file);
	// Group-writable so the expiry cron (run as a www-data group member) can delete files.
	if (!is_dir($dir)) {
		$umask = umask(0002); // mkdir() applies umask to every level it creates
		$ok = @mkdir($dir, 0775, true);
		umask($umask);
		if (!$ok && !is_dir($dir)) return;
	}
	$tmp = $file . '.' . getmypid() . '.tmp';
	if (@file_put_contents($tmp, $html) === false) return;
	@chmod($tmp, 0664);
	@rename($tmp, $file);
}

function nz_cache_rmdir(string $dir): void {
	if (!is_dir($dir)) return;
	$trash = $dir . '.purge-' . getmypid() . '-' . mt_rand(); // rename first so Apache never serves a half-deleted tree
	if (!@rename($dir, $trash)) return;
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($trash, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
	@rmdir($trash);
}

/** Purge the current site (both apex and www host) and flag it for scripts/nz-cache-warm.sh. */
function nz_cache_purge_site(): void {
	$host = strtolower((string) parse_url(home_url(), PHP_URL_HOST));
	if ($host === '') return;
	$bare = preg_replace('/^www\./', '', $host);
	foreach ([$bare, 'www.' . $bare] as $h) nz_cache_rmdir(NZ_CACHE_DIR . '/' . $h);
	if (nz_cache_active() && nz_cache_on('warm')) @file_put_contents(NZ_CACHE_DIR . '/.warm-' . $bare, home_url('/'));
}

function nz_cache_purge_all(): void {
	foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $id) {
		switch_to_blog($id);
		nz_cache_purge_site();
		restore_current_blog();
	}
}

// ponytail: whole-site purge on any change; sites are small. Per-URL purge if a site gets big.
// Publish / unpublish / trash in the WP editor.
add_action('transition_post_status', function ($new, $old, $post) {
	if (($new === 'publish' || $old === 'publish') && !wp_is_post_revision($post) && $post->post_type !== 'nav_menu_item') nz_cache_purge_site();
}, 10, 3);
// Updates to published content. Oxygen Builder saves pages and templates by writing post meta and firing only
// save_post (no transition_post_status), so this hook is what catches Oxygen edits. Drafts are skipped so
// editor autosaves don't keep emptying the cache.
add_action('save_post', function ($id, $post) {
	if ($post && $post->post_status === 'publish' && !wp_is_post_revision($id) && !wp_is_post_autosave($id) && $post->post_type !== 'nav_menu_item') nz_cache_purge_site();
}, 10, 2);
foreach (['deleted_post', 'edited_term', 'created_term', 'delete_term', 'wp_update_nav_menu', 'switch_theme', 'customize_save_after',
	'activated_plugin', 'deactivated_plugin', 'update_option_sidebars_widgets', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock'] as $hook) {
	add_action($hook, 'nz_cache_purge_site');
}
// Elementor deletes its generated CSS on updates, sometimes only on a site's next visit; cached pages still link to it.
add_action('elementor/core/files/clear_cache', 'nz_cache_purge_site');
/** New plugin, theme or core files? Installs count: a rollback is one. Translations don't. Pure: tested in tests/. */
function nz_cache_code_changed($extra): bool {
	return is_array($extra) && in_array($extra['type'] ?? '', ['plugin', 'theme', 'core'], true);
}
// Any site may use the updated code. Late priority: after the plugins' own cleanup.
add_action('upgrader_process_complete', function ($upgrader, $extra) {
	if (nz_cache_code_changed($extra)) nz_cache_purge_all();
}, 99, 2);
// Oxygen saves global styles (classes, selectors, stylesheets, colors, settings) as options.
add_action('updated_option', function ($name) {
	if (preg_match('/^(oxygen_vsb_|ct_global_settings|ct_style_|ct_components_classes|ct_custom_selectors)/', $name)) nz_cache_purge_site();
});

// WP Rocket "reduce Heartbeat": fewer uncached admin-ajax calls from open editor tabs. Post locking still works.
add_filter('heartbeat_settings', function ($s) {
	if (nz_cache_on('heartbeat')) $s['interval'] = (int) (nz_cache_network_options()['heartbeat_interval'] ?? 60);
	return $s;
});

// Network defaults: Network Admin > Settings > NZ Cache.
add_action('network_admin_menu', function () {
	add_submenu_page('settings.php', 'NZ Cache', 'NZ Cache', 'manage_network_options', 'nz-cache', function () {
		$o = nz_cache_network_options();
		echo '<div class="wrap"><h1>NZ Cache — predvolené pre všetky stránky</h1>';
		if (isset($_GET['updated'])) echo '<div class="notice notice-success"><p>Uložené, cache všetkých stránok vymazaná.</p></div>';
		echo '<p>Jednotlivé stránky môžu nastavenie prepísať v Nástroje → NZ Cache.</p>';
		echo '<form method="post" action="' . esc_url(network_admin_url('edit.php?action=nz_cache')) . '">';
		wp_nonce_field('nz_cache_network');
		echo '<table class="form-table">';
		foreach (NZ_CACHE_FEATURES as $f => $label) {
			printf('<tr><th>%s</th><td><label><input type="checkbox" name="nz[%s]" value="1"%s> zapnuté</label></td></tr>',
				esc_html($label), esc_attr($f), checked($o[$f] ?? true, true, false));
		}
		printf('<tr><th>Heartbeat interval (s)</th><td><input type="number" min="15" max="120" name="nz[heartbeat_interval]" value="%d"></td></tr>',
			(int) ($o['heartbeat_interval'] ?? 60));
		echo '</table>';
		submit_button('Uložiť a vymazať cache všetkých stránok');
		echo '</form></div>';
	});
});
add_action('network_admin_edit_nz_cache', function () {
	if (!current_user_can('manage_network_options')) wp_die('Forbidden', 403);
	check_admin_referer('nz_cache_network');
	$in = (array) wp_unslash($_POST['nz'] ?? []);
	$o = [];
	foreach (NZ_CACHE_FEATURES as $f => $_) $o[$f] = !empty($in[$f]);
	$o['heartbeat_interval'] = max(15, min(120, (int) ($in['heartbeat_interval'] ?? 60)));
	update_site_option('nz_cache_network', $o);
	nz_cache_purge_all(); // a feature switch changes every cached page
	wp_safe_redirect(add_query_arg(['page' => 'nz-cache', 'updated' => 1], network_admin_url('settings.php')));
	exit;
});

// Per-site override: Tools > NZ Cache, super admins only.
add_action('admin_menu', function () {
	add_management_page('NZ Cache', 'NZ Cache', 'manage_network_options', 'nz-cache', function () {
		$o = (array) get_option('nz_cache_site', []);
		$net = nz_cache_network_options();
		echo '<div class="wrap"><h1>NZ Cache — táto stránka</h1>';
		if (isset($_GET['updated'])) echo '<div class="notice notice-success"><p>Uložené, cache stránky vymazaná.</p></div>';
		echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="nz_cache_site">';
		wp_nonce_field('nz_cache_site');
		echo '<table class="form-table">';
		foreach (NZ_CACHE_FEATURES as $f => $label) {
			$cur = $o[$f] ?? 'inherit';
			echo '<tr><th>' . esc_html($label) . '</th><td>';
			foreach (['inherit' => 'ako sieť (' . (($net[$f] ?? true) ? 'zapnuté' : 'vypnuté') . ')', 'on' => 'zapnuté', 'off' => 'vypnuté'] as $v => $t) {
				printf('<label style="margin-right:1em"><input type="radio" name="nz[%s]" value="%s"%s> %s</label>',
					esc_attr($f), esc_attr($v), checked($cur, $v, false), esc_html($t));
			}
			echo '</td></tr>';
		}
		echo '</table>';
		submit_button('Uložiť a vymazať cache stránky');
		echo '</form></div>';
	});
});
add_action('admin_post_nz_cache_site', function () {
	if (!current_user_can('manage_network_options')) wp_die('Forbidden', 403);
	check_admin_referer('nz_cache_site');
	$in = (array) wp_unslash($_POST['nz'] ?? []);
	$o = [];
	foreach (NZ_CACHE_FEATURES as $f => $_) $o[$f] = in_array($in[$f] ?? '', ['on', 'off'], true) ? $in[$f] : 'inherit';
	update_option('nz_cache_site', $o);
	nz_cache_purge_site();
	wp_safe_redirect(add_query_arg(['page' => 'nz-cache', 'updated' => 1], admin_url('tools.php')));
	exit;
});

add_action('admin_bar_menu', function ($bar) {
	if (!nz_cache_active() || !current_user_can('edit_pages')) return;
	$bar->add_node(['id' => 'nz-cache-purge', 'title' => 'Vymazať cache',
		'href' => wp_nonce_url(admin_url('admin-post.php?action=nz_cache_purge'), 'nz_cache_purge')]);
}, 100);
add_action('admin_post_nz_cache_purge', function () {
	if (!current_user_can('edit_pages')) wp_die('Forbidden', 403);
	check_admin_referer('nz_cache_purge');
	nz_cache_purge_site();
	wp_safe_redirect(wp_get_referer() ?: admin_url());
	exit;
});

if (defined('WP_CLI') && WP_CLI) {
	/** Purge the page cache of the site given by --url. */
	WP_CLI::add_command('nz-cache purge', function () {
		nz_cache_purge_site();
		WP_CLI::success('Purged ' . home_url());
	});
}
