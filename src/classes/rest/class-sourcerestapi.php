<?php
/**
 * REST endpoints for downloading portable source.
 *
 * @package Staticberg
 */

namespace Staticberg;

use Staticberg\Build\RenderException;
use Staticberg\Build\SourceStore;
use Staticberg\Source\SitePlugins;
use Staticberg\Source\SiteTheme;
use Staticberg\Source\SourceException;
use Staticberg\Source\SourceExporter;
use Staticberg\Source\ThemeDeclaration;
use Staticberg\Traits\RestEndpoints;
use Staticberg\Traits\Singleton;

/**
 * Adapts {@see SourceExporter} to the admin screen's Source tab, with the permission the build endpoints need.
 */
final class SourceRestApi {
	use Singleton;
	use RestEndpoints;

	/** Workflow the GitHub Pages guide shows, relative to the plugin directory. */
	private const WORKFLOW = 'examples/github-pages/staticberg.yml';

	/**
	 * Registers the source endpoints.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'can_manage' );
		register_rest_route(
			self::NAMESPACE,
			'/source',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_source' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => $permission,
					'args'                => array(
						'theme' => array(
							'type'       => 'object',
							'properties' => array(
								'source'     => array( 'type' => 'string' ),
								'repository' => array( 'type' => 'string' ),
								'release'    => array( 'type' => 'string' ),
								'asset'      => array( 'type' => 'string' ),
							),
						),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/source/download',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'download' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Returns what the Source tab needs before anything is exported.
	 *
	 * @return \WP_REST_Response State.
	 */
	public function get_source(): \WP_REST_Response {
		return $this->respond();
	}

	/**
	 * Exports the site's source to a private ZIP, replacing the previous one.
	 *
	 * @param \WP_REST_Request $request Request with an optional `theme`: where the active theme comes from.
	 * @return \WP_REST_Response|\WP_Error State with counts and warnings, or why the export failed.
	 */
	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$store   = SourceStore::get_instance();
			$path    = $store->new_source_path();
			$summary = ( new SourceExporter() )->export( $path, $this->theme_request( $request['theme'] ) );
			$store->keep_source( $path, $summary );
		} catch ( SourceException $exception ) {
			return $this->refuse( $exception->get_error_code(), $exception->get_screen_message(), 422 );
		} catch ( RenderException $exception ) {
			return $this->refuse( $exception->get_error_code(), __( 'A private location for the download could not be created. Check that the uploads folder is writable.', 'staticberg' ), 500 );
		}

		return $this->respond();
	}

	/**
	 * Prepares the source ZIP for download; {@see BuildRestApi::send_file()} streams it.
	 *
	 * @return \WP_REST_Response|\WP_Error File response, or an error before an export.
	 */
	public function download(): \WP_REST_Response|\WP_Error {
		$path = SourceStore::get_instance()->source_path();
		if ( null === $path ) {
			return $this->refuse( 'no_source', __( 'There is no source to download yet.', 'staticberg' ), 404 );
		}

		return $this->file_response( $path, 'staticberg-source.zip' );
	}

	/**
	 * Builds the Source tab's state.
	 *
	 * @return \WP_REST_Response State.
	 */
	private function respond(): \WP_REST_Response {
		$store    = SourceStore::get_instance();
		$path     = $store->source_path();
		$workflow = dirname( __DIR__, 3 ) . '/' . self::WORKFLOW;

		return $this->respond_with(
			array(
				'theme'             => $this->theme_state(),
				'plugins'           => $this->plugin_state(),
				'canInstallPlugins' => PluginRestApi::get_instance()->can_install(),
				// Kept with the download, so its warnings are still shown when the tab is opened again.
				'summary'           => $store->source_summary(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a file shipped with the plugin.
				'workflow'          => is_file( $workflow ) ? (string) file_get_contents( $workflow ) : '',
				'download'          => null === $path ? null : array(
					'createdAt' => (int) filemtime( $path ),
					'url'       => $this->download_url( '/source/download' ),
				),
			)
		);
	}

	/**
	 * Tells whether export needs to be told where the theme comes from.
	 *
	 * @return array{name: string, needed: bool, message: string, recorded: array<string, string>|null} Theme name, whether to ask, why when there is a reason, and the answer export will use otherwise.
	 */
	private function theme_state(): array {
		$site  = new SiteTheme();
		$state = array(
			'name'     => (string) wp_get_theme()->get( 'Name' ),
			'needed'   => ! $site->has_saved(),
			'message'  => '',
			'recorded' => null,
		);
		try {
			if ( ! $state['needed'] ) {
				$site->declare( null );
			}
		} catch ( SourceException $exception ) {
			$state['message'] = $exception->get_screen_message();
		}
		// An answer that no longer applies is asked for again instead of being shown.
		if ( ! $state['needed'] ) {
			$state['recorded'] = $site->recorded();
		}

		return $state;
	}

	/**
	 * Lists the active plugins as export will record them.
	 *
	 * @return list<array{name: string, declaration: array<string, string>|null, warning: string}> One per plugin; a null declaration is left out, and `warning` says why or what was assumed.
	 */
	private function plugin_state(): array {
		return array_map(
			static fn( array $plugin ): array => array(
				'name'        => $plugin['name'],
				'declaration' => $plugin['declaration']?->to_array(),
				'warning'     => $plugin['warning'],
			),
			( new SitePlugins() )->describe()
		);
	}

	/**
	 * Keeps only the fields that belong to the chosen theme source.
	 *
	 * @param mixed $theme `theme` request parameter.
	 * @return array<string, string>|null Request for {@see SiteTheme::declare()}, or null to use what is recorded.
	 */
	private function theme_request( mixed $theme ): ?array {
		if ( ! is_array( $theme ) || empty( $theme['source'] ) ) {
			return null;
		}
		$request = array( 'source' => (string) $theme['source'] );
		if ( ThemeDeclaration::GITHUB === $request['source'] ) {
			foreach ( array( 'repository', 'release', 'asset' ) as $field ) {
				// Addresses copied from a browser can end in a slash.
				$value = rtrim( trim( (string) ( $theme[ $field ] ?? '' ) ), '/' );
				if ( '' !== $value ) {
					$request[ $field ] = $value;
				}
			}
		}

		return $request;
	}
}
