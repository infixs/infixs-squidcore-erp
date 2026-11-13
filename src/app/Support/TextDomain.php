<?php

namespace Infixs\SquidCore\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the pt-BR translation shipped in languages/ while the WordPress.org language pack is not approved.
 *
 * The text domain is the plugin slug (infixs-squidcore-erp), not the AvelPress app id the framework loader uses, so
 * `app.enable_translation` is off and the plugin loads the translation itself. A language pack installed by
 * WordPress (wp-content/languages/plugins) still wins over the bundled files, so nothing changes for a store once
 * the pack exists; the bundled files and this loader leave the plugin then.
 *
 * @package Infixs\SquidCore
 * @since   1.7.1
 */
class TextDomain {

	public const DOMAIN = 'infixs-squidcore-erp';

	/**
	 * @var string Folder of the .mo files, relative to the plugins folder.
	 */
	protected $relativePath;

	public function __construct( string $relativePath ) {
		$this->relativePath = $relativePath;
	}

	public function register(): void {
		add_action( 'init', [ $this, 'load' ] );
	}

	public function load(): void {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Bundled pt-BR until the WordPress.org language pack is approved.
		load_plugin_textdomain( self::DOMAIN, false, $this->relativePath );
	}
}
