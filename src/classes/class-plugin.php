<?php
/**
 * Main plugin controller.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\BuildScheduler;
use Staticberg\Build\RenderRequest;
use Staticberg\Source\DocsPostType;
use Staticberg\Source\GeneratedPages;
use Staticberg\Source\GitHubUpdates;
use Staticberg\Source\SitePlugins;
use Staticberg\Source\SiteTheme;
use Staticberg\Traits\Singleton;

/**
 * Coordinates plugin startup.
 */
final class Plugin {
	use Singleton;

	/**
	 * Registers plugin integrations.
	 */
	public function init(): void {
		Admin::get_instance()->init();
		Alerts::get_instance()->init();
		CodeBlocks::get_instance()->init();
		Editor::get_instance()->init();
		CLI::get_instance()->init();
		BuildRestApi::get_instance()->init();
		SourceRestApi::get_instance()->init();
		ImportRestApi::get_instance()->init();
		PluginRestApi::get_instance()->init();
		HighlightRestApi::get_instance()->init();
		BuildScheduler::get_instance()->init();
		GeneratedPages::get_instance()->init();
		DocsPostType::get_instance()->init();
		RenderRequest::get_instance()->register_hooks();
		( new GitHubUpdates( 'theme' ) )->register_hooks();
		( new GitHubUpdates( 'plugin' ) )->register_hooks();
		add_action( 'deleted_plugin', array( new SitePlugins(), 'forget' ), 10, 2 );
		add_action( 'deleted_theme', array( new SiteTheme(), 'forget' ), 10, 2 );
		add_filter( 'pre_handle_404', array( $this, 'keep_sitemap_status' ), 10, 2 );
	}

	/**
	 * Stops WordPress answering sitemap requests with "404 Not Found" on a site without posts.
	 *
	 * WordPress judges the request by its main query, which lists posts, although the sitemap also lists
	 * pages. A documentation site has no posts, so its export would lose the sitemap. A sitemap that
	 * does not exist still gets a 404 from WordPress's sitemap renderer.
	 *
	 * @param bool      $preempt Whether 404 handling has already been taken over.
	 * @param \WP_Query $query   Main query.
	 * @return bool True to leave the status alone.
	 */
	public function keep_sitemap_status( bool $preempt, \WP_Query $query ): bool {
		return $preempt || '' !== (string) $query->get( 'sitemap' );
	}
}
