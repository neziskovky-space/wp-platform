<?php
// Run: php tests/nz-cache-test.php
define('ABSPATH', '/');
define('WP_CONTENT_DIR', '/wp');
function add_action() {}
function add_filter() {}
require __DIR__ . '/../mu-plugins/nz-cache.php';

$d = '/wp/cache/nz';
assert(nz_cache_file('Example.SK', '/') === "$d/example.sk/index.html");
assert(nz_cache_file('example.sk', '/o-nas/') === "$d/example.sk/o-nas/index.html");
assert(nz_cache_file('example.sk', '/%C5%A1pit%C3%A1l/') === "$d/example.sk/špitál/index.html");
assert(nz_cache_file('example.sk', '/o-nas/?utm=1') === null);
assert(nz_cache_file('example.sk', '/o-nas') === null);
assert(nz_cache_file('example.sk', '/../etc/') === null);
assert(nz_cache_file('example.sk', '/%2e%2e/etc/') === null);
assert(nz_cache_file('example.sk', '//evil/') === null);
assert(nz_cache_file('ex/ample.sk', '/') === null);
assert(nz_cache_file('', '/') === null);

$ok = '<html></html>';
assert(nz_cache_storable(200, ['Content-Type: text/html; charset=UTF-8'], $ok));
assert(!nz_cache_storable(404, [], $ok));
assert(!nz_cache_storable(200, [], '<html>truncated'));
assert(!nz_cache_storable(200, ['Set-Cookie: wp_woocommerce_session_x=1'], $ok));
assert(!nz_cache_storable(200, ['Cache-Control: no-cache, must-revalidate, max-age=0'], $ok));
assert(!nz_cache_storable(200, ['Content-Type: application/json'], $ok));

// Lazyload: first two <img> untouched (logo / LCP), later ones lazy, iframes always lazy, existing loading kept.
$in = '<img src="a"><img src="b"><img src="c"><img loading="eager" src="d"><IMG src="e"><iframe src="v"></iframe>';
$out = nz_cache_optimize_html($in);
assert($out === '<img src="a"><img src="b"><img loading="lazy" src="c"><img loading="eager" src="d"><IMG loading="lazy" src="e"><iframe loading="lazy" src="v"></iframe>');
assert(nz_cache_optimize_html($out) === $out); // idempotent

// Preconnect: added once after <head>, only when Google Fonts is used.
$gf = '<html><head lang="sk"><link href="https://fonts.googleapis.com/css?family=X" rel="stylesheet"></head></html>';
$pc = '<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>';
assert(nz_cache_optimize_html($gf) === str_replace('<head lang="sk">', '<head lang="sk">' . $pc, $gf));
assert(nz_cache_optimize_html(nz_cache_optimize_html($gf)) === nz_cache_optimize_html($gf));
assert(nz_cache_optimize_html('<html><head></head></html>') === '<html><head></head></html>');

// Optimizer switches: each feature can be turned off on its own.
assert(nz_cache_optimize_html($in, false, true) === $in);
assert(nz_cache_optimize_html($gf, true, false) === $gf);

// Settings: per-site on/off wins, else the network value, else on.
assert(nz_cache_resolve([], [], 'lazyload') === true);
assert(nz_cache_resolve(['lazyload' => false], [], 'lazyload') === false);
assert(nz_cache_resolve(['lazyload' => false], ['lazyload' => 'inherit'], 'lazyload') === false);
assert(nz_cache_resolve(['lazyload' => false], ['lazyload' => 'on'], 'lazyload') === true);
assert(nz_cache_resolve(['lazyload' => true], ['lazyload' => 'off'], 'lazyload') === false);
assert(nz_cache_resolve([], ['lazyload' => 'junk'], 'lazyload') === true);

assert(nz_cache_code_changed(['action' => 'update', 'type' => 'plugin', 'plugins' => ['elementor/elementor.php']]));
assert(nz_cache_code_changed(['action' => 'install', 'type' => 'plugin'])); // rollback by reinstall
assert(nz_cache_code_changed(['action' => 'update', 'type' => 'core']));
assert(!nz_cache_code_changed(['action' => 'update', 'type' => 'translation']));
assert(!nz_cache_code_changed([]));
assert(!nz_cache_code_changed(null));

echo "ok\n";
