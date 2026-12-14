<?php
/**
 * Patches CartFlows' compiled admin apps at runtime.
 *
 * CartFlows ships its admin screens as minified React bundles. Some of their screens hide
 * features behind "Upgrade to Pro" panels; this add-on implements those features itself,
 * so the panels are swapped for the real settings. The bundles are not edited on disk:
 * the stock file is read, a list of small find/replace patches is applied, and the result
 * is cached in uploads/fefc-cache/ and served instead of the original.
 *
 * Every patch is a regular expression anchored on code that rarely changes (strings,
 * option names, CSS classes). Minified variable names are captured, never hard-coded,
 * so a new CartFlows release usually still matches. A patch that does not match exactly
 * once is skipped (never half-applied) and reported on Tools > Funnel Extras.
 *
 * This class has no WordPress dependency in apply(), so the patches can be tested from
 * the command line (see tools/test-patches.php).
 *
 * @package FunnelExtrasForCartFlows
 */

if ( ! class_exists( 'FEFC_Bundle_Patcher' ) ) {

	/**
	 * Bundle patcher.
	 */
	class FEFC_Bundle_Patcher {

		/**
		 * Bundles we patch: key => [ script handle, path inside the CartFlows plugin, patch file ].
		 *
		 * @var array
		 */
		const BUNDLES = array(
			'editor-app'   => array(
				'handle' => 'wcf-editor-app',
				'path'   => 'admin-core/assets/build/editor-app.js',
			),
			'settings-app' => array(
				'handle' => 'wcf-react-settings',
				'path'   => 'admin-core/assets/build/settings-app.js',
			),
		);

		/**
		 * Option holding the last build report.
		 */
		const REPORT_OPTION = 'fefc_patch_report';

		/**
		 * Built-in patch: webpack works out its public path (used for images) from the
		 * script URL. Point it back at CartFlows' build folder, since the patched copy
		 * is served from uploads.
		 *
		 * @var array
		 */
		const PUBLIC_PATH_PATCH = array(
			'id'      => 'public-path',
			'find'    => ',"/"\),([\w$]+)\.p=([\w$]+)\}\)\(\)',
			'replace' => ',"/"),${1}.p=window.fefcBuildUrl||${2}})()',
		);

		/**
		 * Apply a patch set to a bundle's source.
		 *
		 * @param string $source  stock bundle source.
		 * @param array  $set     decoded patch file: [ symbols => [name => regex], patches => [ [id, find, replace] ] ].
		 * @return array [ 'source' => string, 'applied' => string[], 'failed' => [ id => reason ] ]
		 */
		public static function apply( $source, $set ) {

			$applied = array();
			$failed  = array();

			// Resolve the names of components / helpers the injected code calls.
			$symbols = array();
			if ( ! empty( $set['symbols'] ) ) {
				foreach ( $set['symbols'] as $name => $regex ) {
					if ( preg_match( '~' . $regex . '~', $source, $m ) && isset( $m[1] ) ) {
						$symbols[ $name ] = $m[1];
					}
				}
			}

			$patches   = isset( $set['patches'] ) ? $set['patches'] : array();
			$patches[] = self::PUBLIC_PATH_PATCH;

			foreach ( $patches as $patch ) {

				$replace = $patch['replace'];

				// Fill {{symbol}} placeholders; skip the patch if one could not be resolved.
				if ( preg_match_all( '~\{\{([\w$]+)\}\}~', $replace, $needed ) ) {
					$missing = array_diff( array_unique( $needed[1] ), array_keys( $symbols ) );
					if ( $missing ) {
						$failed[ $patch['id'] ] = 'symbol not found: ' . implode( ', ', $missing );
						continue;
					}
					foreach ( array_unique( $needed[1] ) as $name ) {
						// Symbol values are identifiers and may contain "$": escape for preg_replace.
						$replace = str_replace( '{{' . $name . '}}', str_replace( '$', '\\$', $symbols[ $name ] ), $replace );
					}
				}

				$pattern = '~' . $patch['find'] . '~';
				$count   = preg_match_all( $pattern, $source );

				if ( false === $count ) {
					$failed[ $patch['id'] ] = 'regex error ' . preg_last_error();
					continue;
				}

				if ( 1 !== $count ) {
					$failed[ $patch['id'] ] = 0 === $count ? 'code not found (CartFlows changed this part)' : 'matched ' . $count . ' places, skipped to be safe';
					continue;
				}

				$new = preg_replace( $pattern, $replace, $source, 1 );

				if ( null === $new ) {
					$failed[ $patch['id'] ] = 'replace error ' . preg_last_error();
					continue;
				}

				$source    = $new;
				$applied[] = $patch['id'];
			}

			return array(
				'source'  => $source,
				'applied' => $applied,
				'failed'  => $failed,
			);
		}

		/**
		 * Hook into WordPress.
		 */
		public function init() {
			add_filter( 'script_loader_src', array( $this, 'swap_src' ), 20, 2 );
			add_action( 'admin_enqueue_scripts', array( $this, 'add_build_url' ), 9999 );
		}

		/**
		 * Uploads cache dir / url.
		 *
		 * @return array|false [ dir, url ]
		 */
		public static function cache_location() {
			$uploads = wp_upload_dir( null, false );
			if ( ! empty( $uploads['error'] ) ) {
				return false;
			}
			return array(
				'dir' => trailingslashit( $uploads['basedir'] ) . 'fefc-cache/',
				'url' => trailingslashit( $uploads['baseurl'] ) . 'fefc-cache/',
			);
		}

		/**
		 * Tell the patched bundles where CartFlows' own build folder is (for images).
		 */
		public function add_build_url() {
			foreach ( self::BUNDLES as $bundle ) {
				if ( wp_script_is( $bundle['handle'], 'enqueued' ) || wp_script_is( $bundle['handle'], 'registered' ) ) {
					wp_add_inline_script( $bundle['handle'], 'window.fefcBuildUrl=' . wp_json_encode( CARTFLOWS_URL . 'admin-core/assets/build/' ) . ';', 'before' );
				}
			}
		}

		/**
		 * Serve the patched copy in place of CartFlows' bundle.
		 *
		 * @param string $src    script url.
		 * @param string $handle script handle.
		 * @return string
		 */
		public function swap_src( $src, $handle ) {

			foreach ( self::BUNDLES as $key => $bundle ) {
				if ( $bundle['handle'] !== $handle ) {
					continue;
				}

				// Only swap our own target: another plugin may have replaced the script already.
				if ( false === strpos( (string) $src, $bundle['path'] ) ) {
					return $src;
				}

				$url = $this->get_patched_url( $key );

				return $url ? $url : $src;
			}

			return $src;
		}

		/**
		 * URL of the patched bundle, building it when the cache is missing or stale.
		 *
		 * @param string $key bundle key.
		 * @return string|false
		 */
		public function get_patched_url( $key ) {

			$bundle = self::BUNDLES[ $key ];
			$stock  = CARTFLOWS_DIR . $bundle['path'];
			$set    = FEFC_DIR . 'patches/' . $key . '.json';
			$cache  = self::cache_location();

			if ( ! $cache || ! is_readable( $stock ) || ! is_readable( $set ) ) {
				return false;
			}

			// Any change to CartFlows, the patches or this add-on gives a new file name.
			$hash = substr( md5( md5_file( $stock ) . md5_file( $set ) . FEFC_VER ), 0, 12 );
			$file = $key . '-' . $hash . '.js';

			if ( ! file_exists( $cache['dir'] . $file ) && ! $this->build( $key, $stock, $set, $cache['dir'], $file ) ) {
				return false;
			}

			return $cache['url'] . $file;
		}

		/**
		 * Build and cache a patched bundle.
		 *
		 * @param string $key   bundle key.
		 * @param string $stock stock file.
		 * @param string $set   patch file.
		 * @param string $dir   cache dir.
		 * @param string $file  cache file name.
		 * @return bool
		 */
		public function build( $key, $stock, $set, $dir, $file ) {

			$source  = file_get_contents( $stock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$patches = json_decode( file_get_contents( $set ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			if ( false === $source || ! is_array( $patches ) ) {
				return false;
			}

			// Big bundles: give PCRE room.
			@ini_set( 'pcre.backtrack_limit', '10000000' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky

			$result = self::apply( $source, $patches );

			$report         = get_option( self::REPORT_OPTION, array() );
			$report         = is_array( $report ) ? $report : array();
			$report[ $key ] = array(
				'cartflows' => defined( 'CARTFLOWS_VER' ) ? CARTFLOWS_VER : '',
				'built'     => time(),
				'total'     => count( $patches['patches'] ) + 1,
				'applied'   => $result['applied'],
				'failed'    => $result['failed'],
				'file'      => $file,
			);
			update_option( self::REPORT_OPTION, $report, false );

			if ( ! wp_mkdir_p( $dir ) ) {
				return false;
			}

			// Drop older builds of this bundle.
			foreach ( (array) glob( $dir . $key . '-*.js' ) as $old ) {
				wp_delete_file( $old );
			}

			$header = '/* ' . $key . ' from CartFlows ' . ( defined( 'CARTFLOWS_VER' ) ? CARTFLOWS_VER : '' ) . ', patched by Funnel Extras for CartFlows ' . FEFC_VER . ': ' . count( $result['applied'] ) . ' applied, ' . count( $result['failed'] ) . " skipped. */\n";

			return false !== file_put_contents( $dir . $file, $header . $result['source'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		/**
		 * Remove all cached builds (they are rebuilt on the next admin page load).
		 */
		public static function clear_cache() {
			$cache = self::cache_location();
			if ( $cache ) {
				foreach ( (array) glob( $cache['dir'] . '*.js' ) as $file ) {
					wp_delete_file( $file );
				}
			}
			delete_option( self::REPORT_OPTION );
		}
	}
}
