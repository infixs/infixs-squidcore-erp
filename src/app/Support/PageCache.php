<?php

namespace Infixs\SquidCore\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the answer to the current request out of the page caches.
 *
 * Page cache plugins keep front URLs, query strings included, and may ignore the Cache-Control header of the answer:
 * LiteSpeed Cache tells the LiteSpeed server what to keep in its own X-LiteSpeed-Cache-Control header. The
 * DONOTCACHEPAGE constant is honored by LiteSpeed Cache, WP Rocket, W3 Total Cache and WP Super Cache; LiteSpeed Cache
 * also gets its own action, and the browser and any proxy get the no-cache headers of WordPress.
 *
 * @package Infixs\SquidCore
 * @since   1.8.0
 */
class PageCache {

	/**
	 * Marks the current request as not cacheable. Call it before the answer is sent: LiteSpeed Cache settles its header
	 * when its output buffer closes, and headers only go out while nothing was printed.
	 *
	 * @param string $reason Written to the debug log of LiteSpeed Cache.
	 */
	public static function disable( string $reason ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant the page cache plugins read.
		}

		do_action( 'litespeed_control_set_nocache', $reason ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- hook of LiteSpeed Cache.

		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}
}
