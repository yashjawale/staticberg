<?php
/**
 * Offers GitHub releases through WordPress's own update screens.
 *
 * @package Staticberg
 */

namespace Staticberg\Source;

use Staticberg\Build\BackgroundBuild;

/**
 * Connects the themes or plugins Staticberg installed from GitHub to WordPress's updater.
 *
 * WordPress checks for updates, shows them, and replaces the files. This adds the newer releases to what it
 * found, applies the rules of `--replace` to the files, and records the release that was installed. Updates
 * always wait for a person, because one changes the code that source pins.
 */
final class GitHubUpdates {
	/** Tells a theme's details from those of a plugin in a directory of the same name. */
	private const THEME_DETAILS = 'staticberg-theme-';

	/**
	 * Install records of the themes or plugins.
	 *
	 * @var SiteTheme|SitePlugins
	 */
	private readonly SiteTheme|SitePlugins $site;

	/**
	 * What the update in progress installs, which is recorded once its files are in place.
	 *
	 * @var ThemeDeclaration|PluginDeclaration|null
	 */
	private ThemeDeclaration|PluginDeclaration|null $pending = null;

	/**
	 * Whether the plugin being updated was active before WordPress began.
	 *
	 * @var bool
	 */
	private bool $was_active = false;

	/**
	 * Whether GitHub failed to answer in this request, so that it is not waited for again.
	 *
	 * @var bool
	 */
	private bool $is_unreachable = false;

	/**
	 * Creates the connection for one kind of code.
	 *
	 * @param string $type `theme` or `plugin`, as WordPress's updater names them.
	 */
	public function __construct( private readonly string $type ) {
		$this->site = 'theme' === $type ? new SiteTheme() : new SitePlugins();
	}

	/**
	 * Registers the hooks into WordPress's updater.
	 */
	public function register_hooks(): void {
		add_filter( "pre_set_site_transient_update_{$this->type}s", array( $this, 'add_offers' ) );
		add_filter( "site_transient_update_{$this->type}s", array( $this, 'hide_other_offers' ) );
		// Last, so that a site-wide "update everything automatically" does not include these.
		add_filter( "auto_update_{$this->type}", array( $this, 'refuse_automatic' ), PHP_INT_MAX, 2 );
		add_filter( "site_option_auto_update_{$this->type}s", array( $this, 'unlist_automatic' ) );
		add_filter( 'plugins_api', array( $this, 'describe' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download' ), 10, 4 );
		// After WordPress's own checks, as for a first install.
		add_filter( 'upgrader_source_selection', array( $this, 'prepare' ), 20, 4 );
		add_filter( 'upgrader_install_package_result', array( $this, 'record' ), 10, 2 );
	}

	/**
	 * Adds newer releases to the result of WordPress's update check.
	 *
	 * @param mixed $updates Value about to be stored as the `update_themes` or `update_plugins` site transient.
	 * @return mixed The same value with the offers.
	 */
	public function add_offers( mixed $updates ): mixed {
		if ( ! is_object( $updates ) ) {
			return $updates;
		}
		foreach ( $this->site->from_github() as $key => $installed ) {
			unset( $updates->response[ $key ] );
			$newer = $this->newer( $installed );
			if ( null !== $newer ) {
				$updates->response[ $key ] = $this->offer( $key, $installed, $newer );
			}
		}

		return $updates;
	}

	/**
	 * Takes away every offer for a GitHub install that is not Staticberg's own for the installed release.
	 *
	 * WordPress matches by directory name, so it can offer wordpress.org's theme or plugin of the same name.
	 * Applying that would replace the pinned code. An offer from before a `--replace` is out of date.
	 *
	 * @param mixed $updates Value of the `update_themes` or `update_plugins` site transient.
	 * @return mixed The same value, without those offers.
	 */
	public function hide_other_offers( mixed $updates ): mixed {
		if ( ! is_object( $updates ) ) {
			return $updates;
		}
		foreach ( array( 'response', 'no_update' ) as $list ) {
			foreach ( (array) ( $updates->$list ?? array() ) as $key => $offer ) {
				$slug = $this->site->directory_of( (string) $key );
				if ( $this->site->is_from_github( $slug ) && ( ( (array) $offer )['staticberg_replaces'] ?? '' ) !== $this->site->package_hash( $slug ) ) {
					unset( $updates->$list[ $key ] );
				}
			}
		}

		return $updates;
	}

	/**
	 * Keeps WordPress from updating a GitHub install without anyone asking for it.
	 *
	 * @param mixed $update Whether WordPress would update it, or null when it only asks if that is fixed.
	 * @param mixed $item   Update offer.
	 * @return mixed False for a GitHub install, which also replaces the switch on WordPress's screens.
	 */
	public function refuse_automatic( mixed $update, mixed $item ): mixed {
		$key = (string) ( ( (array) $item )[ $this->type ] ?? '' );

		return '' !== $key && $this->site->is_from_github( $this->site->directory_of( $key ) ) ? false : $update;
	}

	/**
	 * Leaves GitHub installs out of the list of what a person switched to automatic updates.
	 *
	 * The bulk action on the Plugins screen can still add them, and WordPress would then announce an update
	 * that {@see self::refuse_automatic()} never lets run.
	 *
	 * @param mixed $keys Themes or plugins on the list.
	 * @return mixed The list without GitHub installs.
	 */
	public function unlist_automatic( mixed $keys ): mixed {
		return is_array( $keys )
			? array_values( array_filter( $keys, fn( mixed $key ): bool => ! $this->site->is_from_github( $this->site->directory_of( (string) $key ) ) ) )
			: $keys;
	}

	/**
	 * Answers WordPress's "View details" window, which would otherwise ask wordpress.org about the name.
	 *
	 * @param mixed  $result Answer so far, or false.
	 * @param string $action What is asked.
	 * @param object $args   Question, with the `slug` of the offer.
	 * @return mixed Description of the release for a GitHub install.
	 */
	public function describe( mixed $result, string $action, object $args ): mixed {
		$prefix = 'theme' === $this->type ? self::THEME_DETAILS : '';
		$asked  = (string) ( $args->slug ?? '' );
		if ( 'plugin_information' !== $action || ! str_starts_with( $asked, $prefix ) ) {
			return $result;
		}
		$slug  = substr( $asked, strlen( $prefix ) );
		$key   = $this->site->is_from_github( $slug ) ? $this->site->key_of( $slug ) : '';
		$offer = '' === $key ? null : $this->current_offer( $key );
		if ( null === $offer ) {
			return $result;
		}

		$name = 'theme' === $this->type ? wp_get_theme( $slug )->get( 'Name' ) : get_plugin_data( WP_PLUGIN_DIR . '/' . $key, false )['Name'];

		return (object) array(
			'name'     => esc_html( $name ),
			'slug'     => $asked,
			'version'  => $offer['new_version'],
			'external' => true,
			'sections' => array(
				'changelog' => sprintf(
					'<p>%1$s</p><p><a href="%2$s" target="_blank">%3$s</a></p>',
					sprintf(
						/* translators: 1: ZIP file name, 2: GitHub repository URL. */
						esc_html__( 'The update installs %1$s from %2$s. Its code runs on this site, so update only if you trust it. Afterwards, build the site again, and download the site source again if you keep it in Git.', 'staticberg' ),
						'<code>' . esc_html( $offer['staticberg_asset'] ) . '</code>',
						esc_html( $offer['id'] )
					),
					esc_url( $offer['staticberg_notes'] ),
					esc_html__( 'See the release notes on GitHub', 'staticberg' )
				),
			),
		);
	}

	/**
	 * Downloads the release WordPress is about to install, unless the installed files must stay.
	 *
	 * @param mixed        $reply      Path or error of an earlier filter, or false.
	 * @param string       $package    Address of the package.
	 * @param \WP_Upgrader $upgrader   WordPress's updater.
	 * @param array        $hook_extra What is being updated.
	 * @return mixed Path of the ZIP, an error that stops the update, or the reply for anything else.
	 */
	public function download( mixed $reply, string $package, \WP_Upgrader $upgrader, array $hook_extra ): mixed {
		$this->pending = null;
		$key           = (string) ( $hook_extra[ $this->type ] ?? '' );
		$installed     = '' === $key ? null : ( $this->site->from_github()[ $key ] ?? null );
		$offer         = null === $installed ? null : $this->current_offer( $key );
		if ( false !== $reply || null === $offer || $offer['package'] !== $package ) {
			return $reply;
		}
		if ( BackgroundBuild::get_instance()->is_running() ) {
			return new \WP_Error( 'staticberg_build_running', __( 'A build of the static site is using these files. Update again when it has finished.', 'staticberg' ) );
		}
		$root = 'theme' === $this->type ? get_theme_root( $installed->slug ) : WP_PLUGIN_DIR;
		if ( ! $this->site->can_replace( $installed->slug, $root . '/' . $installed->slug ) ) {
			return new \WP_Error( 'staticberg_conflict', __( 'Nothing was updated, because the folder is a symlink or holds files that updating would delete, such as a Git checkout.', 'staticberg' ) );
		}
		try {
			$path = SourcePackage::download( $package, $this->type . '_install_failed' );
		} catch ( SourceException $exception ) {
			return new \WP_Error( 'staticberg_' . $exception->get_error_code(), $exception->get_explanation() );
		}
		$this->was_active = 'plugin' === $this->type && is_plugin_active( $key );
		$this->pending    = $installed::from_array(
			array_merge(
				$installed->to_array(),
				array(
					'release' => $offer['staticberg_release'],
					'asset'   => $offer['staticberg_asset'],
					'sha256'  => (string) hash_file( 'sha256', $path ),
				)
			),
			''
		);

		return $path;
	}

	/**
	 * Checks the unpacked release and gives its folder the installed name.
	 *
	 * @param mixed        $source        Unpacked folder, or an error.
	 * @param string       $remote_source Directory the package was unpacked into.
	 * @param \WP_Upgrader $upgrader      WordPress's updater.
	 * @param array        $hook_extra    What is being updated.
	 * @return mixed Folder to install, or why the old version stays.
	 */
	public function prepare( mixed $source, string $remote_source, \WP_Upgrader $upgrader, array $hook_extra ): mixed {
		if ( ! $this->is_pending( $hook_extra ) || is_wp_error( $source ) ) {
			return $source;
		}
		// WordPress checks the required versions itself only when it updates several at once.
		$source = $upgrader->check_package( $source );
		if ( is_wp_error( $source ) ) {
			return $this->refuse( $source, $upgrader, $hook_extra );
		}
		$pending = $this->pending;
		$check   = static fn( string $directory ) => $pending instanceof ThemeDeclaration
			? ( new ThemeInstaller() )->check( $pending, $directory )
			: ( new PluginInstaller() )->check_replacement( $pending, $directory );
		try {
			return SourcePackage::prepare( $source, $remote_source, $pending->slug, $check );
		} catch ( SourceException $exception ) {
			return $this->refuse( new \WP_Error( 'staticberg_' . $exception->get_error_code(), $exception->get_explanation() ), $upgrader, $hook_extra );
		}
	}

	/**
	 * Puts the site back in service when the old version stays.
	 *
	 * Updating one item from a link without JavaScript, WordPress has already started maintenance mode for the
	 * active theme, or deactivated the plugin, and undoes that only after a success.
	 *
	 * @param \WP_Error    $error      Why the release is refused.
	 * @param \WP_Upgrader $upgrader   WordPress's updater.
	 * @param array        $hook_extra What is being updated.
	 * @return \WP_Error The same error.
	 */
	private function refuse( \WP_Error $error, \WP_Upgrader $upgrader, array $hook_extra ): \WP_Error {
		if ( empty( $upgrader->bulk ) ) {
			$upgrader->maintenance_mode( false );
			if ( $this->was_active ) {
				// Silent, as WordPress's deactivation was: to the plugin nothing has happened.
				activate_plugin( $hook_extra['plugin'], '', false, true );
			}
		}

		return $error;
	}

	/**
	 * Records the release once its files are in place, before WordPress checks for updates again.
	 *
	 * @param mixed $result     Result of the installation, or an error.
	 * @param array $hook_extra What was updated.
	 * @return mixed The same result.
	 */
	public function record( mixed $result, array $hook_extra ): mixed {
		if ( $this->is_pending( $hook_extra ) ) {
			if ( ! is_wp_error( $result ) ) {
				$this->site->save( $this->pending );
			}
			$this->pending = null;
		}

		return $result;
	}

	/**
	 * Tells whether WordPress is working on the release that was downloaded.
	 *
	 * @param array $hook_extra What is being updated.
	 * @return bool True for that theme or plugin.
	 */
	private function is_pending( array $hook_extra ): bool {
		return null !== $this->pending && isset( $hook_extra[ $this->type ] ) && $this->site->directory_of( $hook_extra[ $this->type ] ) === $this->pending->slug;
	}

	/**
	 * Gets Staticberg's stored offer for one theme or plugin.
	 *
	 * @param string $key Key WordPress uses.
	 * @return array<string, mixed>|null Offer, or null when there is none.
	 */
	private function current_offer( string $key ): ?array {
		// Reading it applies hide_other_offers(), so whatever is left is Staticberg's.
		$offer = get_site_transient( "update_{$this->type}s" )->response[ $key ] ?? null;

		return null === $offer ? null : (array) $offer;
	}

	/**
	 * Finds a newer release, keeping the answer for the checks that follow.
	 *
	 * WordPress limits how often it checks, but stores the result twice each time, and checks again after every
	 * install. Installing must not depend on GitHub's request limit, so the last answer is used then.
	 *
	 * @param ThemeDeclaration|PluginDeclaration $installed GitHub declaration of what is installed.
	 * @return array{release: string, asset: string}|null The release, or null when there is none or GitHub did not answer.
	 */
	private function newer( ThemeDeclaration|PluginDeclaration $installed ): ?array {
		$cache = "staticberg_{$this->type}_update_{$installed->slug}";
		$last  = get_transient( $cache );
		if ( ! is_array( $last ) || $last['replaces'] !== $installed->sha256 ) {
			$last = array(
				'newer' => null,
				'time'  => 0,
			);
		}
		if ( $this->is_unreachable || doing_action( 'upgrader_process_complete' ) || time() - $last['time'] < MINUTE_IN_SECONDS ) {
			return $last['newer'];
		}
		try {
			$newer = ( new GitHubReleases() )->newer( $installed->repository, $installed->release, $installed->asset, $installed->slug );
		} catch ( SourceException $exception ) {
			// An unreachable GitHub, or a used-up request limit, would fail for the others too.
			$this->is_unreachable = 'github_unreachable' === $exception->get_error_code();
			// As WordPress reports a failed check of its own: to developers, since the next one is hours away at most.
			wp_trigger_error( __METHOD__, $exception->getMessage() );

			return $last['newer'];
		}
		set_transient(
			$cache,
			array(
				'replaces' => $installed->sha256,
				'newer'    => $newer,
				'time'     => time(),
			),
			WEEK_IN_SECONDS
		);

		return $newer;
	}

	/**
	 * Words a release the way WordPress stores update offers.
	 *
	 * @param string                                $key       Key WordPress uses.
	 * @param ThemeDeclaration|PluginDeclaration    $installed GitHub declaration of what is installed.
	 * @param array{release: string, asset: string} $newer     Newer release.
	 * @return array<string, string>|object An array for a theme, an object for a plugin.
	 */
	private function offer( string $key, ThemeDeclaration|PluginDeclaration $installed, array $newer ): array|object {
		$is_theme = 'theme' === $this->type;
		$notes    = preg_replace( '/\.git$/', '', $installed->repository ) . '/releases/tag/' . implode( '/', array_map( 'rawurlencode', explode( '/', $newer['release'] ) ) );
		$offer    = array(
			'id'                  => $installed->repository,
			$this->type           => $key,
			'slug'                => $installed->slug,
			'new_version'         => ltrim( $newer['release'], 'v' ),
			// WordPress opens a theme's address in a frame, which GitHub refuses, so it gets the window plugins have.
			'url'                 => $is_theme ? self_admin_url( 'plugin-install.php?tab=plugin-information&section=changelog&plugin=' . self::THEME_DETAILS . $installed->slug ) : $notes,
			'package'             => GitHubPin::url( $installed->repository, $newer['release'], $newer['asset'] ),
			'staticberg_release'  => $newer['release'],
			'staticberg_asset'    => $newer['asset'],
			'staticberg_notes'    => $notes,
			// Ties the offer to the installed file, so it ends when another one takes its place.
			'staticberg_replaces' => $installed->sha256,
		);

		return $is_theme ? $offer : (object) $offer;
	}
}
