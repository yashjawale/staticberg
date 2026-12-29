<?php
/**
 * Plugin Name: Staticberg pull request preview
 * Description: Imports a pull request's source into the disposable WordPress that previews it.
 *
 * Installed as a must-use plugin by the preview blueprint only. It is not part of the released plugin.
 *
 * @package Staticberg
 */

use Staticberg\Build\SiteSearch;
use Staticberg\Source\PluginDeclaration;
use Staticberg\Source\PluginInstaller;
use Staticberg\Source\SitePlugins;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceFilesystem;
use Staticberg\Source\SourceImporter;
use Staticberg\Source\ThemeDeclaration;
use Staticberg\Source\ThemeInstaller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_notices', 'staticberg_preview_notice' );

/**
 * Runs one step of the import. The blueprint calls this in its own request for each step.
 *
 * A source that cannot be imported is reported on the admin screens rather than failing the blueprint, so the
 * reviewer sees what is wrong with it.
 *
 * @param string $step   "theme" to install and activate the declared theme and plugins, or "import".
 * @param string $source Directory holding the source.
 */
function staticberg_preview_run( string $step, string $source ): void {
	$administrators = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) $administrators[0] );

	try {
		if ( 'theme' === $step ) {
			delete_option( 'staticberg_preview_error' );
			$declared = ( new SourceImporter() )->check( $source );
			staticberg_preview_remove_bundled_theme( $declared['theme'] );
			( new ThemeInstaller() )->install( $source, true );
			staticberg_preview_remove_bundled_plugins( $declared['plugins'] );
			( new PluginInstaller() )->install( $declared['plugins'], true );
		} elseif ( ! get_option( 'staticberg_preview_error' ) ) {
			// The site is new, so its sample content is nobody's work.
			( new SourceImporter() )->import( $source, true );
		}
	} catch ( SourceException $exception ) {
		update_option( 'staticberg_preview_error', $exception->getMessage(), false );
	}
}

/**
 * Removes Playground's own copy of the declared theme when it is not the declared one.
 *
 * Playground ships the default themes, often newer than the version a source pins, and the installer refuses to
 * replace a theme that differs.
 *
 * @param ThemeDeclaration $theme Theme the source declares.
 */
function staticberg_preview_remove_bundled_theme( ThemeDeclaration $theme ): void {
	$installed = wp_get_theme( $theme->slug );
	$matches   = ThemeDeclaration::WORDPRESS_ORG === $theme->source && (string) $installed->get( 'Version' ) === $theme->version;
	if ( $installed->exists() && ! $matches ) {
		SourceFilesystem::remove_tree( get_theme_root() . '/' . $theme->slug );
		wp_clean_themes_cache();
	}
}

/**
 * Removes Playground's own copy of a declared plugin when it is not the declared one.
 *
 * @param PluginDeclaration[] $plugins Plugins the source declares.
 */
function staticberg_preview_remove_bundled_plugins( array $plugins ): void {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';

	$site = new SitePlugins();
	foreach ( $plugins as $plugin ) {
		$file = $site->main_file( $plugin->slug );
		if ( '' !== $file && ( PluginDeclaration::WORDPRESS_ORG !== $plugin->source || $site->version( $file ) !== $plugin->version ) ) {
			deactivate_plugins( $file, true );
			SourceFilesystem::remove_tree( WP_PLUGIN_DIR . '/' . $plugin->slug );
			wp_clean_plugins_cache( false );
		}
	}
}

/**
 * Says that this is a preview, or why the source could not be imported into it.
 */
function staticberg_preview_notice(): void {
	$error = (string) get_option( 'staticberg_preview_error', '' );
	if ( '' !== $error ) {
		wp_admin_notice(
			/* translators: %s: why the import failed. */
			esc_html( sprintf( __( 'The preview could not import this source: %s', 'staticberg' ), $error ) ),
			array( 'type' => 'error' )
		);
		return;
	}
	if ( ! in_array( get_current_screen()?->id, array( 'dashboard', 'toplevel_page_staticberg-export' ), true ) ) {
		return;
	}

	$message = __( 'This is a preview of a pull request. Nothing you change here is saved to the repository.', 'staticberg' );
	if ( SiteSearch::is_enabled() ) {
		// Worded so it stays true if the reviewer turns search off without reloading the screen.
		$message .= ' ' . __( 'A build with search on fails here, because Playground cannot run the search indexer. The static preview includes search.', 'staticberg' );
	}
	wp_admin_notice( esc_html( $message ), array( 'type' => 'info' ) );
}
