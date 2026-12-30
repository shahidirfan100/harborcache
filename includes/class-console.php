<?php
/** HarborCache administration, protected admin actions and lifecycle controls. */
namespace HarborCache;

defined( 'ABSPATH' ) || exit;

// Enabling and saving settings must also work before the drop-in is installed.
require_once __DIR__ . '/ch-codec.php';
require_once __DIR__ . '/class-analytics.php';
require_once __DIR__ . '/class-dropin-writer.php';
require_once __DIR__ . '/class-status.php';
require_once __DIR__ . '/class-commands.php';

final class Console {
	private static $dropin_recovery_failed = false;
	private static $probe_cache;
	private static $probe_loaded = false;
	public static function reset_dropin_state() { Status::reset(); }
	private static function connection_check() { require_once __DIR__ . '/class-connection-check.php'; }
	public static function capability() {
		if ( defined( 'WP_REDIS_MANAGER_CAPABILITY' ) && WP_REDIS_MANAGER_CAPABILITY ) { return WP_REDIS_MANAGER_CAPABILITY; }
		$default = is_multisite() ? 'manage_network_options' : 'manage_options';
		$capability = apply_filters( 'redis_cache_manager_capability', $default );
		return apply_filters( 'harborcache_manager_capability', $capability );
	}
	public static function allowed() { return current_user_can( self::capability() ); }
	public static function can_manage_network() { return ! is_multisite() || is_super_admin() || current_user_can( 'manage_network_options' ); }
	public static function cache() { return isset( $GLOBALS['wp_object_cache'] ) && $GLOBALS['wp_object_cache'] instanceof \HarborCache_Advanced_Cache ? $GLOBALS['wp_object_cache'] : null; }

	public static function boot() {
		$config = Config::load();
		add_action( 'admin_post_harborcache_action', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_harborcache_probe', array( __CLASS__, 'ajax_probe' ) );
		add_action( 'admin_notices', array( __CLASS__, 'client_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 30 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 30 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'adminbar' ), 998 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_update_owned_dropin' ), 30 );
		add_action( 'admin_notices', array( __CLASS__, 'dropin_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'dropin_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'runtime_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'runtime_notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'endpoint_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'endpoint_notice' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'integrations' ), 30 );
		add_action( 'deactivate_plugin', array( __CLASS__, 'deactivate' ) );
		add_action( 'plugins_loaded', array( __CLASS__, 'migrate_legacy_metrics_cron' ), 20 );
		add_filter( 'site_status_tests', array( __CLASS__, 'health' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug_info' ) );
		add_filter( 'cron_schedules', static function ( $schedules ) { $schedules['harborcache_minute'] = array( 'interval' => 60, 'display' => __( 'Every minute (HarborCache)', 'harborcache-object-cache-with-redis' ) ); return $schedules; } );
		add_action( 'init', static function () { $config = Config::load(); if ( $config['query_maintenance'] && self::cache() && ! wp_next_scheduled( 'harborcache_queries' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'harborcache_queries' ); } elseif ( ! $config['query_maintenance'] && wp_next_scheduled( 'harborcache_queries' ) ) { wp_clear_scheduled_hook( 'harborcache_queries' ); } } );
		add_action( 'harborcache_queries', static function () { try { if ( self::cache() ) { self::cache()->maintain_queries(); } } catch ( \Throwable $error ) { Observer::log( Config::load(), 'warning', 'Optional query maintenance could not reach Redis; entries retain their TTL.' ); } } );
		add_action( 'harborcache_cleanup', static function () { if ( self::cache() ) { self::cache()->cleanup( 3 ); $queue = self::cache()->cleanup_status(); if ( ! $queue['pending'] && ! $queue['inflight'] ) { wp_clear_scheduled_hook( 'harborcache_cleanup' ); } } } );
		if ( defined( 'WP_CLI' ) && WP_CLI ) { add_action( 'plugins_loaded', static function () { \WP_CLI::add_command( 'harborcache', '\HarborCache\Commands' ); }, 40 ); }
	}

	public static function integrations() {
		$plugin = Core\Plugin::instance();
		if ( ! self::cache() || ! self::cache()->redis_status() ) {
			remove_filter( 'perflab_disable_object_cache_dropin', '__return_true' );
			remove_filter( 'w3tc_config_item_objectcache.enabled', '__return_false' );
			remove_action( 'litespeed_init', array( $plugin, 'litespeed_disable_objectcache' ) );
		}
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'widget' ) );
		add_action( 'wp_network_dashboard_setup', array( __CLASS__, 'widget' ) );
		if ( class_exists( '\Debug_Bar_Panel' ) ) {
			require_once __DIR__ . '/class-debug-panel.php';
			add_filter( 'debug_bar_panels', static function ( $panels ) { $panels[] = new \HarborCache_Debug_Panel(); return $panels; } );
		}
	}

	public static function assets( $hook = '' ) {
		if ( ! self::allowed() ) { return; }
		if ( ! is_admin() && ! is_admin_bar_showing() ) { return; }
		$console_page     = in_array( $hook, array( 'settings_page_harborcache', 'settings_page_harborcache-network' ), true );
		$dashboard_widget = 'index.php' === $hook && self::dashboard_widget_visible();
		$chart_page        = $console_page || $dashboard_widget;
		$asset_version     = HARBORCACHE_VERSION . '.' . max(
			(int) @filemtime( HARBORCACHE_PLUGIN_PATH . '/assets/css/console.css' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			(int) @filemtime( HARBORCACHE_PLUGIN_PATH . '/assets/css/chart.css' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			(int) @filemtime( HARBORCACHE_PLUGIN_PATH . '/assets/js/console.js' ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			(int) @filemtime( HARBORCACHE_PLUGIN_PATH . '/assets/js/adminbar.js' ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		);
		$ui_data           = array( 'endpoint' => admin_url( 'admin-post.php' ), 'nonce' => wp_create_nonce( 'harborcache_action' ), 'ajax' => admin_url( 'admin-ajax.php' ), 'probeNonce' => wp_create_nonce( 'harborcache_probe' ), 'confirm' => __( 'Clear the selected cache scope? Cached entries will be rebuilt by subsequent requests.', 'harborcache-object-cache-with-redis' ), 'testing' => __( 'Testing the connection. This can take up to 5 seconds.', 'harborcache-object-cache-with-redis' ), 'probeFailed' => __( 'The connection check could not run. Reload the page and try again.', 'harborcache-object-cache-with-redis' ), 'copied' => __( 'Diagnostics copied.', 'harborcache-object-cache-with-redis' ), 'selected' => __( 'Report selected. Press Ctrl+C or Command+C to copy.', 'harborcache-object-cache-with-redis' ), 'flushing' => __( 'Clearing cache…', 'harborcache-object-cache-with-redis' ), 'done' => __( 'Cache cleared.', 'harborcache-object-cache-with-redis' ), 'failed' => __( 'The cache action failed. Open Diagnostics for details.', 'harborcache-object-cache-with-redis' ) );
		if ( $console_page ) { wp_enqueue_style( 'harborcache-console', plugins_url( 'assets/css/console.css', HARBORCACHE_FILE ), array(), $asset_version ); }
		if ( $chart_page ) {
			wp_enqueue_style( 'harborcache-chart', plugins_url( 'assets/css/chart.css', HARBORCACHE_FILE ), array(), $asset_version );
			wp_enqueue_script( 'harborcache-console', plugins_url( 'assets/js/console.js', HARBORCACHE_FILE ), array(), $asset_version, true );
			wp_localize_script( 'harborcache-console', 'harborcacheUI', $ui_data );
		}
		if ( is_admin_bar_showing() ) {
			wp_enqueue_script( 'harborcache-adminbar', plugins_url( 'assets/js/adminbar.js', HARBORCACHE_FILE ), array(), $asset_version, true );
			wp_localize_script( 'harborcache-adminbar', 'harborcacheUI', $ui_data );
		}
	}

	private static function dashboard_widget_visible() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'dashboard-network' ), true ) ) { return false; }
		$hidden = get_user_option( 'metaboxhidden_' . $screen->id );
		return ! is_array( $hidden ) || ! in_array( 'harborcache_status', $hidden, true );
	}

	public static function migrate_legacy_metrics_cron() {
		$marker = 'harborcache_metrics_cron_migrated';
		if ( get_option( $marker ) ) { return; }
		wp_clear_scheduled_hook( 'rediscache_discard_metrics' );
		add_option( $marker, 1, '', true );
	}

	public static function adminbar( $bar ) {
		if ( ! self::allowed() || ( defined( 'WP_REDIS_DISABLE_ADMINBAR' ) && WP_REDIS_DISABLE_ADMINBAR ) ) { return; }
		$bar->add_node( array( 'id' => 'harborcache', 'title' => 'HarborCache', 'href' => self::url() ) );
		$bar->add_node( array( 'id' => 'harborcache-settings', 'parent' => 'harborcache', 'title' => esc_html__( 'Cache dashboard', 'harborcache-object-cache-with-redis' ), 'href' => self::url() ) );
		if ( self::cache() && self::cache()->redis_status() ) { $bar->add_node( array( 'id' => 'harborcache-flush', 'parent' => 'harborcache', 'title' => esc_html__( 'Clear cache', 'harborcache-object-cache-with-redis' ), 'href' => self::url( 'cache' ) ) ); }
	}

	public static function url( $tab = 'overview' ) { return add_query_arg( array( 'page' => 'harborcache', 'view' => $tab ), network_admin_url( is_multisite() ? 'settings.php' : 'options-general.php' ) ); }

	private static function filesystem() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! wp_is_file_mod_allowed( 'harborcache' ) || ! WP_Filesystem() ) { throw new \RuntimeException( esc_html__( 'WordPress could not open the filesystem. Configure filesystem access and try again.', 'harborcache-object-cache-with-redis' ) ); }
		return $GLOBALS['wp_filesystem'];
	}

	public static function owns_dropin() {
		return Status::owns_dropin();
	}

	public static function dropin_current() {
		return Status::dropin_current();
	}

	public static function maybe_update_owned_dropin() {
		$file = Paths::content( 'object-cache.php' );
		$backup = $file . '.harborcache-backup.php';
		if ( self::allowed() && file_exists( $backup ) ) {
			try {
				if ( Dropin_Writer::recover( self::filesystem(), $file, HARBORCACHE_PLUGIN_PATH . '/includes/object-cache.php' ) ) {
					self::reset_dropin_state();
					if ( function_exists( 'wp_opcache_invalidate' ) ) { wp_opcache_invalidate( $file, true ); }
				} else {
					self::$dropin_recovery_failed = true;
					error_log( '[HarborCache] Drop-in recovery could not verify or restore the saved copy. Preserve both drop-in files and check wp-content filesystem access.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				}
			} catch ( \Throwable $error ) {
				self::$dropin_recovery_failed = true;
				// Do not log connection data or file contents. This is a file-lifecycle failure only.
				error_log( '[HarborCache] Drop-in recovery could not complete. Preserve the recovery backup and check wp-content filesystem access.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
		if ( ! self::allowed() || ! Config::load()['auto_update_dropin'] || ! self::owns_dropin() || self::dropin_current() ) { return; }
		try { self::dropin( true ); } catch ( \Throwable $error ) {
			// Keep an actionable notice on the HarborCache screen; no endpoint or credential details are logged.
			self::$dropin_recovery_failed = true;
			error_log( '[HarborCache] Automatic drop-in refresh failed. Check the HarborCache admin notice and wp-content filesystem access.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	public static function dropin_notice() {
		if ( ! self::is_console_screen() ) { return; }
		$backup = Paths::content( 'object-cache.php.harborcache-backup.php' );
		if ( self::allowed() && ( self::$dropin_recovery_failed || ( file_exists( $backup ) && ! self::owns_dropin() ) ) ) {
			$message = Dropin_Writer::error_message();
			if ( ! $message ) { $message = __( 'HarborCache retained a drop-in recovery copy but could not safely complete recovery. Preserve object-cache.php and object-cache.php.harborcache-backup.php, check wp-content permissions, then retry.', 'harborcache-object-cache-with-redis' ); }
			echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
			return;
		}
		if ( ! self::allowed() || ! self::owns_dropin() || self::dropin_current() ) { return; }
		$message = Dropin_Writer::error_message();
		if ( ! $message ) { $message = __( 'HarborCache could not refresh its cache drop-in. Check Redis connectivity and wp-content permissions, then update it below.', 'harborcache-object-cache-with-redis' ); }
		echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p>';
		self::button( 'update', __( 'Update drop-in', 'harborcache-object-cache-with-redis' ) );
		echo '</div>';
	}

	/** Show a persistent, actionable warning when caching is not actually ready. */
	public static function runtime_notice() {
		if ( ! self::allowed() || self::is_console_screen() ) { return; }
		$status = self::status();
		if ( ! in_array( $status['state'], array( 'degraded', 'unreachable' ), true ) ) { return; }
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HarborCache:', 'harborcache-object-cache-with-redis' ) . '</strong> ' . esc_html( self::state_label( $status ) . '. ' . self::state_explanation( $status ) ) . ' <a href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Open diagnostics', 'harborcache-object-cache-with-redis' ) . '</a></p></div>';
	}

	/** Warn when a remote Redis endpoint is unencrypted or unauthenticated. */
	public static function endpoint_notice() {
		if ( ! self::allowed() ) { return; }
		$gaps = Config::endpoint_warnings( Config::load() );
		if ( ! $gaps ) { return; }
		$parts = array();
		if ( in_array( 'tls', $gaps, true ) ) { $parts[] = __( 'the connection is not encrypted with TLS', 'harborcache-object-cache-with-redis' ); }
		if ( in_array( 'password', $gaps, true ) ) { $parts[] = __( 'no password is set', 'harborcache-object-cache-with-redis' ); }
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'HarborCache:', 'harborcache-object-cache-with-redis' ) . '</strong> ' . esc_html( sprintf( /* translators: %s: list of trust gaps. */ __( 'This remote Redis endpoint is not fully trusted: %s. Cached object values are unserialized, so use TLS and authentication or keep Redis on a private, trusted network.', 'harborcache-object-cache-with-redis' ), implode( ', ', $parts ) ) ) . '</p></div>';
	}

	public static function is_console_screen( $screen_id = null ) {
		if ( null === $screen_id ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$screen_id = $screen ? $screen->id : '';
		}
		return is_string( $screen_id ) && in_array( $screen_id, array( 'settings_page_harborcache', 'settings_page_harborcache-network' ), true );
	}

	public static function dropin( $enable ) {
		$fs = self::filesystem();
		self::reset_dropin_state();
		$file = Paths::content( 'object-cache.php' );
		if ( $fs->exists( $file ) && ! self::owns_dropin() ) { throw new \RuntimeException( esc_html__( 'Another object-cache.php is installed. Disable its owning plugin before enabling HarborCache.', 'harborcache-object-cache-with-redis' ) ); }
		if ( $enable ) {
			$config = Config::load();
			self::connection_check();
			new Codec( $config );
			if ( ( 'phpredis' === $config['client'] && ! class_exists( '\Redis' ) ) || ( 'relay' === $config['client'] && ! class_exists( '\Relay\Relay' ) ) ) { throw new \RuntimeException( esc_html__( 'Install the selected PHP Redis client extension before enabling this connection.', 'harborcache-object-cache-with-redis' ) ); }
			if ( defined( 'WP_REDIS_DISABLED' ) && WP_REDIS_DISABLED ) { throw new \RuntimeException( esc_html__( 'Remove the disabled configuration flag before enabling the cache.', 'harborcache-object-cache-with-redis' ) ); }
			$probe = Connection_Check::run( $config, 'enable' );
			if ( empty( $probe['ok'] ) ) { throw new \RuntimeException( esc_html( $probe['message'] ) ); }
			self::store_probe( $probe );
			if ( ! self::owns_dropin() ) {
				$rotation = Connection_Check::rotate( $config );
				if ( empty( $rotation['ok'] ) ) {
					throw new \RuntimeException( esc_html( $rotation['message'] ) );
				}
			}
			$ok = Dropin_Writer::replace( $fs, HARBORCACHE_PLUGIN_PATH . '/includes/object-cache.php', $file );
		} else { $ok = Dropin_Writer::remove( $fs, $file ); }
		self::reset_dropin_state();
		if ( ! $ok ) {
			error_log( '[HarborCache] Drop-in operation failed (' . sanitize_key( Dropin_Writer::last_error() ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			throw new \InvalidArgumentException( esc_html( Dropin_Writer::error_message() ?: __( 'The drop-in could not be written. Check wp-content permissions.', 'harborcache-object-cache-with-redis' ) ) );
		}
		if ( function_exists( 'wp_opcache_invalidate' ) ) { wp_opcache_invalidate( $file, true ); }
		return true;
	}

	public static function deactivate( $plugin ) {
		if ( ! defined( 'HARBORCACHE_BASENAME' ) || HARBORCACHE_BASENAME !== $plugin ) { return; }
		wp_clear_scheduled_hook( 'harborcache_metrics_discard' );
		wp_clear_scheduled_hook( 'rediscache_discard_metrics' ); // Remove the event name used by earlier HarborCache builds.
		wp_clear_scheduled_hook( 'harborcache_cleanup' );
		wp_clear_scheduled_hook( 'harborcache_queries' );
		if ( self::owns_dropin() ) { try { self::dropin( false ); } catch ( \Throwable $error ) { /* The drop-in also checks whether the installation remains readable. */ } }
	}

	public static function status( $detailed = false ) {
		$status = Status::read( $detailed );
		$probe  = self::stored_probe();
		if ( $probe ) {
			$status['checked_at'] = (int) $probe['checked_at'];
		}
		return $status;
	}

	public static function state_label( array $status ) {
		return Status::label( $status );
	}

	public static function state_explanation( array $status ) {
		return Status::explain( $status );
	}

	private static function health_panel( array $status ) {
		$config  = Config::load();
		$ready   = ! empty( $status['ready'] );
		$loaded  = ! empty( $status['loaded'] );
		$chip    = $ready ? __( 'Ready', 'harborcache-object-cache-with-redis' ) : self::state_label( $status );
		$endpoint = (string) ( $status['endpoint'] ?? ( 'unix' === ( $config['scheme'] ?? 'tcp' ) ? $config['path'] : $config['host'] . ':' . $config['port'] ) );
		$client   = (string) ( $status['client'] ?? $config['client'] );
		$redis    = (string) ( $status['redis'] ?? '' );
		$namespace = (string) ( $status['namespace'] ?? 'unknown' );
		$namespace_labels = array(
			'owned'     => __( 'Owned by this installation', 'harborcache-object-cache-with-redis' ),
			'legacy'    => __( 'Legacy owner, migrates on the next request', 'harborcache-object-cache-with-redis' ),
			'unclaimed' => __( 'Not claimed yet', 'harborcache-object-cache-with-redis' ),
			'conflict'  => __( 'Owned by another installation', 'harborcache-object-cache-with-redis' ),
			'unknown'   => __( 'Unknown', 'harborcache-object-cache-with-redis' ),
		);
		$namespace_details = array(
			'owned'     => __( 'The cache prefix is isolated to this installation.', 'harborcache-object-cache-with-redis' ),
			'legacy'    => __( 'The legacy owner migrates to the current identity on the next request.', 'harborcache-object-cache-with-redis' ),
			'unclaimed' => __( 'The cache claims this prefix when persistent caching is enabled.', 'harborcache-object-cache-with-redis' ),
			'conflict'  => __( 'Another installation owns this prefix. Reclaim only after the old site is gone.', 'harborcache-object-cache-with-redis' ),
			'unknown'   => __( 'Prefix ownership could not be read.', 'harborcache-object-cache-with-redis' ),
		);
		$dropin = (string) ( $status['dropin'] ?? 'missing' );
		$dropin_details = array(
			'current'  => __( 'The installed drop-in matches this plugin.', 'harborcache-object-cache-with-redis' ) . ( defined( 'HARBORCACHE_VERSION' ) ? ' · ' . HARBORCACHE_VERSION : '' ),
			'outdated' => __( 'The installed drop-in differs from this plugin. Update it from the Status screen.', 'harborcache-object-cache-with-redis' ),
			'missing'  => __( 'No HarborCache drop-in is installed yet.', 'harborcache-object-cache-with-redis' ),
			'foreign'  => __( 'Another plugin owns object-cache.php.', 'harborcache-object-cache-with-redis' ),
		);
		$transport_ok      = 'connected' === ( $status['transport'] ?? '' );
		$namespace_ok      = in_array( $namespace, array( 'owned', 'legacy', 'unclaimed' ), true );
		$codec_ok          = 'ok' === ( $status['codec'] ?? '' );
		$items = array(
			array(
				'label'   => __( 'Transport', 'harborcache-object-cache-with-redis' ),
				'value'   => $transport_ok ? __( 'Redis answered', 'harborcache-object-cache-with-redis' ) : ( $loaded ? __( 'Not reachable', 'harborcache-object-cache-with-redis' ) : __( 'Not checked', 'harborcache-object-cache-with-redis' ) ),
				'detail'  => $loaded ? trim( $client . ( '' !== $redis ? ' · Redis ' . $redis : '' ) . ' · ' . $endpoint, ' ·' ) : __( 'The drop-in is not loaded for this request.', 'harborcache-object-cache-with-redis' ),
				'ok'      => $transport_ok,
				'neutral' => ! $loaded,
			),
			array(
				'label'   => __( 'Namespace', 'harborcache-object-cache-with-redis' ),
				'value'   => $loaded ? ( $namespace_labels[ $namespace ] ?? $namespace ) : __( 'Not checked', 'harborcache-object-cache-with-redis' ),
				'detail'  => $loaded ? ( $namespace_details[ $namespace ] ?? __( 'Prefix ownership is unknown.', 'harborcache-object-cache-with-redis' ) ) : __( 'Enable the cache to claim the namespace.', 'harborcache-object-cache-with-redis' ),
				'ok'      => $loaded && $namespace_ok,
				'neutral' => ! $loaded || 'unknown' === $namespace,
			),
			array(
				'label'   => __( 'Value codec', 'harborcache-object-cache-with-redis' ),
				'value'   => $loaded ? ( $codec_ok ? __( 'Round trip passed', 'harborcache-object-cache-with-redis' ) : __( 'Round trip failed', 'harborcache-object-cache-with-redis' ) ) : __( 'Not checked', 'harborcache-object-cache-with-redis' ),
				'detail'  => (string) ( $status['serializer'] ?? $config['serializer'] ) . ' / ' . (string) ( $status['compression'] ?? $config['compression'] ),
				'ok'      => $loaded && $codec_ok,
				'neutral' => ! $loaded || 'unknown' === ( $status['codec'] ?? 'unknown' ),
			),
			array(
				'label'   => __( 'Drop-in', 'harborcache-object-cache-with-redis' ),
				'value'   => 'current' === $dropin ? __( 'Current', 'harborcache-object-cache-with-redis' ) : ucfirst( $dropin ),
				'detail'  => $dropin_details[ $dropin ] ?? __( 'Drop-in state is unknown.', 'harborcache-object-cache-with-redis' ),
				'ok'      => 'current' === $dropin,
				'neutral' => false,
			),
		);

		echo '<section class="ch-panel ch-health"><div class="ch-health-head"><div><h2>' . esc_html__( 'Readiness', 'harborcache-object-cache-with-redis' ) . '</h2><p>' . esc_html( self::state_explanation( $status ) ) . '</p></div><span class="ch-health-chip ' . esc_attr( Status::css_class( $status ) ) . '">' . esc_html( $chip ) . '</span></div>';
		echo '<ul class="ch-health-grid">';
		foreach ( $items as $item ) {
			$item_class = ! empty( $item['neutral'] ) ? 'is-neutral' : ( $item['ok'] ? 'is-ok' : 'is-bad' );
			echo '<li class="ch-health-item ' . esc_attr( $item_class ) . '"><span class="ch-health-dot" aria-hidden="true"></span><div><span class="ch-health-label">' . esc_html( $item['label'] ) . '</span><strong>' . esc_html( $item['value'] ) . '</strong><small>' . esc_html( $item['detail'] ) . '</small></div></li>';
		}
		echo '</ul><div class="ch-actions">';
		if ( 'not-installed' === $status['state'] ) {
			self::button( 'enable', __( 'Connect to Redis', 'harborcache-object-cache-with-redis' ), true );
		} elseif ( 'not-loaded' === $status['state'] ) {
			echo '<a class="button button-primary" href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Reload now', 'harborcache-object-cache-with-redis' ) . '</a>';
		} elseif ( 'connected' === $status['state'] ) {
			self::button( 'flush', __( 'Clear cache', 'harborcache-object-cache-with-redis' ), true );
			self::button( 'self-test', __( 'Run cache self-test', 'harborcache-object-cache-with-redis' ) );
		} else {
			if ( 'namespace-conflict' === ( $status['reason'] ?? '' ) ) {
				self::button( 'reclaim-namespace', __( 'Reclaim namespace', 'harborcache-object-cache-with-redis' ), false, '', __( 'Only reclaim if this installation is the rightful owner and the old site is gone. Other installations sharing this prefix will start reading your cache data.', 'harborcache-object-cache-with-redis' ), true );
			}
			self::button( 'self-test', __( 'Run cache self-test', 'harborcache-object-cache-with-redis' ) );
			self::button( 'disable', __( 'Disconnect', 'harborcache-object-cache-with-redis' ) );
		}
		echo '</div></section>';
	}

	private static function probe_section( array $status, $probe, $heading = true ) {
		if ( $heading ) {
			echo '<section class="ch-panel ch-probe-panel"><h2>' . esc_html__( 'Last manual test', 'harborcache-object-cache-with-redis' ) . '</h2>';
		}
		echo '<div id="ch-probe-result" aria-live="polite">';
		if ( is_array( $probe ) ) {
			echo Connection_Check::render( $probe ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The renderer escapes every field.
			$age = time() - (int) ( $probe['checked_at'] ?? 0 );
			if ( $age > 600 ) {
				$age_label = function_exists( 'human_time_diff' ) ? human_time_diff( (int) ( $probe['checked_at'] ?? time() ), time() ) : ( $age . ' s' );
				echo '<p class="description ch-probe-age">' . esc_html( sprintf(
					/* translators: %s: human-readable age, for example "18 mins". */
					__( 'This result is %s old. Run the test again for the saved settings.', 'harborcache-object-cache-with-redis' ),
					$age_label
				) ) . '</p>';
			}
			if ( ! empty( $status['ready'] ) && isset( $probe['namespace'] ) && in_array( $probe['namespace'], array( 'conflict', 'unclaimed' ), true ) ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The live cache and this saved test disagree about the cache namespace. Reload the page after saving, then run the test again.', 'harborcache-object-cache-with-redis' ) . '</p></div>';
			}
		} else {
			echo '<p class="description">' . esc_html__( 'No manual test yet. The test uses the configured timeout, checks namespace ownership and round-trips a value through the active codec.', 'harborcache-object-cache-with-redis' ) . '</p>';
		}
		echo '</div>';
		if ( $heading ) {
			echo '</section>';
		}
	}

	private static function stored_probe() {
		if ( self::$probe_loaded ) { return self::$probe_cache; }
		self::$probe_loaded = true;
		$probe = get_user_meta( get_current_user_id(), '_harborcache_connection_probe', true );
		if ( ! is_array( $probe ) || empty( $probe['checked_at'] ) || time() - (int) $probe['checked_at'] > HOUR_IN_SECONDS ) {
			return self::$probe_cache = null;
		}
		return self::$probe_cache = $probe;
	}

	private static function store_probe( array $probe ) {
		self::$probe_cache  = $probe;
		self::$probe_loaded = true;
		update_user_meta( get_current_user_id(), '_harborcache_connection_probe', $probe );
	}

	private static function store_draft( array $input ) {
		$keys = array( 'host', 'port', 'database', 'username', 'prefix', 'client', 'serializer', 'compression', 'network_flush', 'backoff', 'group_flush', 'pattern_flush', 'failure_mode', 'timeout', 'read_timeout', 'maxttl', 'queryttl', 'retry_interval', 'retries', 'gc_budget_ms', 'gc_batch_size', 'global_groups', 'non_persistent_groups', 'non_prefetchable_groups', 'sample_rate', 'retention' );
		$draft = array();
		foreach ( $keys as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ) {
				$draft[ $key ] = (string) $input[ $key ];
			}
		}
		update_user_meta( get_current_user_id(), '_harborcache_draft', $draft );
	}

	private static function set_notice( $type, $message ) {
		update_user_meta( get_current_user_id(), '_harborcache_notice', array( $type, $message, time() ) );
	}

	private static function probe_notice( array $probe ) {
		if ( ! empty( $probe['ok'] ) ) {
			return sprintf(
				/* translators: %s: elapsed time in milliseconds. */
				__( 'Connected in %s ms.', 'harborcache-object-cache-with-redis' ),
				number_format_i18n( (float) $probe['elapsed_ms'], 1 )
			);
		}
		return sprintf(
			/* translators: %s: reason the connection failed. */
			__( 'Not connected: %s', 'harborcache-object-cache-with-redis' ),
			$probe['message']
		);
	}

	private static function success_message( $operation ) {
		if ( 0 === strpos( $operation, 'flush' ) || 'cleanup' === $operation || 'query-maintenance' === $operation ) {
			return __( 'Cache cleared. Old entries expire within the configured maximum TTL.', 'harborcache-object-cache-with-redis' );
		}
		if ( 'enable' === $operation ) {
			return __( 'Object cache enabled.', 'harborcache-object-cache-with-redis' );
		}
		if ( 'disable' === $operation ) {
			return __( 'Object cache disabled. Connection settings were kept.', 'harborcache-object-cache-with-redis' );
		}
		if ( 'update' === $operation ) {
			return __( 'Drop-in updated.', 'harborcache-object-cache-with-redis' );
		}
		return __( 'Action completed.', 'harborcache-object-cache-with-redis' );
	}

	public static function ajax_probe() {
		check_ajax_referer( 'harborcache_probe' );
		nocache_headers();

		if ( ! self::allowed() ) {
			wp_send_json( array( 'ok' => false, 'html' => '<div class="ch-probe is-failed" role="status">' . esc_html__( 'You do not have permission to test this connection.', 'harborcache-object-cache-with-redis' ) . '</div>' ) );
		}

		$lock = 'harborcache_probe_' . get_current_user_id();
		if ( get_transient( $lock ) ) {
			wp_send_json( array( 'ok' => false, 'html' => '<div class="ch-probe is-failed" role="status">' . esc_html__( 'A check just ran. Wait a moment, then try again.', 'harborcache-object-cache-with-redis' ) . '</div>' ) );
		}
		set_transient( $lock, 1, 2 );
		self::connection_check();

		try {
			$probe = Connection_Check::run( Config::load(), 'manual' );
		} catch ( \Throwable $error ) {
			wp_send_json( array( 'ok' => false, 'html' => '<div class="ch-probe is-failed" role="status">' . esc_html__( 'The saved configuration could not be loaded. Open Settings and save it again.', 'harborcache-object-cache-with-redis' ) . '</div>' ) );
		}
		self::store_probe( $probe );
		wp_send_json( array( 'ok' => ! empty( $probe['ok'] ), 'html' => Connection_Check::render( $probe ), 'message' => $probe['message'] ) );
	}

	public static function client_notice() {
		if ( ! self::is_console_screen() || ! self::allowed() ) {
			return;
		}
		$config = Config::load();
		if ( 'predis' !== $config['client'] || ! class_exists( '\Redis' ) || ( defined( 'WP_REDIS_CLIENT' ) && ! defined( 'HARBORCACHE_CLIENT_FROM_CONFIG' ) ) ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'PhpRedis is installed on this server. It avoids the pure-PHP client and is usually faster.', 'harborcache-object-cache-with-redis' ) . '</p>';
		self::button( 'use-phpredis', __( 'Switch to PhpRedis', 'harborcache-object-cache-with-redis' ) );
		echo '</div>';
	}

	public static function execute( $operation, array $args = array() ) {
		if ( 'enable' === $operation || 'update' === $operation ) { return self::dropin( true ); }
		if ( 'disable' === $operation ) { return self::dropin( false ); }
		$cache = self::cache();
		$status = self::status();
		if ( ! $cache ) { throw new \RuntimeException( esc_html( self::state_explanation( $status ) ) ); }
		if ( empty( $status['ready'] ) ) { throw new \RuntimeException( esc_html( self::state_label( $status ) . '. ' . self::state_explanation( $status ) ) ); }
		switch ( $operation ) {
			case 'flush': return $cache->flush();
			case 'flush-runtime': return $cache->flush_runtime();
			case 'cleanup': return $cache->cleanup( 3 );
			case 'query-maintenance': return $cache->maintain_queries();
			case 'flush-group': return $cache->flush_group( $args['group'] ?? 'default' );
			case 'flush-pattern': return $cache->flush_pattern( $args['group'] ?? '*' );
			case 'flush-site':
				$site = ! empty( $args['site'] ) ? absint( $args['site'] ) : get_current_blog_id();
				if ( $site !== get_current_blog_id() && ! self::can_manage_network() ) { throw new \InvalidArgumentException( esc_html__( 'Only a network administrator can flush another site.', 'harborcache-object-cache-with-redis' ) ); }
				return $cache->flush_scope( 'site-' . $site );
			case 'flush-global':
				if ( ! self::can_manage_network() ) { throw new \InvalidArgumentException( esc_html__( 'Only a network administrator can flush global cache groups.', 'harborcache-object-cache-with-redis' ) ); }
				return $cache->flush_scope( 'global' );
			case 'reset-slowlog':
			case 'reset-commands':
				if ( empty( $cache->ch_config['allow_server_controls'] ) ) { throw new \RuntimeException( esc_html__( 'Server-wide reset controls require allow_server_controls in configuration.', 'harborcache-object-cache-with-redis' ) ); }
				return $cache->ch_command( 'reset-slowlog' === $operation ? array( 'SLOWLOG', 'RESET' ) : array( 'CONFIG', 'RESETSTAT' ) );
			default: throw new \InvalidArgumentException( esc_html__( 'Unknown cache action.', 'harborcache-object-cache-with-redis' ) );
		}
	}

	public static function save_config( array $input ) {
		$old = Config::load();
		$saved = is_readable( Paths::content( 'harborcache-config.php' ) ) ? include Paths::content( 'harborcache-config.php' ) : array();
		$saved = array_replace( Config::defaults(), is_array( $saved ) ? $saved : array() );
		foreach ( $input as $value ) { if ( ! is_scalar( $value ) && null !== $value ) { throw new \InvalidArgumentException( esc_html__( 'Settings must contain scalar values.', 'harborcache-object-cache-with-redis' ) ); } }
		foreach ( array( 'username', 'client', 'serializer', 'compression', 'network_flush', 'prefix', 'backoff', 'group_flush', 'pattern_flush', 'failure_mode' ) as $key ) { if ( isset( $input[ $key ] ) ) { $saved[ $key ] = sanitize_text_field( $input[ $key ] ); } }
		if ( isset( $input['host'] ) ) { $saved = Config::apply_host( $saved, sanitize_text_field( $input['host'] ) ); }
		foreach ( array( 'port', 'database', 'maxttl', 'queryttl', 'retry_interval', 'retries', 'gc_batch_size', 'gc_budget_ms' ) as $key ) { if ( isset( $input[ $key ] ) ) { if ( false === filter_var( $input[ $key ], FILTER_VALIDATE_INT ) ) { throw new \InvalidArgumentException( esc_html__( 'Port, database, retry interval and TTL must be whole numbers.', 'harborcache-object-cache-with-redis' ) ); } $saved[ $key ] = (int) $input[ $key ]; } }
		foreach ( array( 'timeout', 'read_timeout' ) as $key ) { if ( isset( $input[ $key ] ) ) { $saved[ $key ] = (float) $input[ $key ]; } }
		foreach ( array( 'split_alloptions', 'prefetch', 'debug', 'save_commands', 'persistent', 'shared', 'async_flush', 'strict', 'auto_update_dropin', 'query_maintenance' ) as $key ) { $saved[ $key ] = ! empty( $input[ $key ] ); }
		foreach ( array( 'global_groups', 'non_persistent_groups', 'non_prefetchable_groups' ) as $key ) { $saved[ $key ] = array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', $input[ $key ] ?? '' ) ) ) ); }
		// A blank field keeps the settings file value; a wp-config constant is never copied into wp-content.
		$saved['password'] = ! empty( $input['clear_password'] ) ? '' : ( isset( $input['password'] ) && '' !== (string) $input['password'] ? (string) $input['password'] : $saved['password'] );
		$saved['analytics'] = array_replace( $saved['analytics'], array( 'enabled' => ! empty( $input['analytics'] ), 'retention' => max( 60, min( 86400, absint( $input['retention'] ?? 7200 ) ) ), 'sample_rate' => max( 0, min( 100, (float) ( $input['sample_rate'] ?? 10 ) ) ) ) );
		if ( $saved['port'] < 1 || $saved['port'] > 65535 || $saved['database'] > 65535 || $saved['maxttl'] < 1 || $saved['maxttl'] > 2592000 || $saved['queryttl'] < 1 || $saved['queryttl'] > 2592000 ) { throw new \InvalidArgumentException( esc_html__( 'Check port, database and TTL values.', 'harborcache-object-cache-with-redis' ) ); }
		foreach ( array( 'timeout', 'read_timeout' ) as $key ) { if ( $saved[ $key ] <= 0 || $saved[ $key ] > 30 ) { throw new \InvalidArgumentException( esc_html__( 'Timeouts must be above zero and at most 30 seconds.', 'harborcache-object-cache-with-redis' ) ); } }
		if ( ! in_array( $saved['client'], array( 'predis', 'phpredis', 'relay', 'credis' ), true ) || ! in_array( $saved['network_flush'], array( 'all', 'site', 'global' ), true ) ) { throw new \InvalidArgumentException( esc_html__( 'Unknown connection or flush mode.', 'harborcache-object-cache-with-redis' ) ); }
		$exportable = static function ( $value ) use ( &$exportable ) { if ( is_object( $value ) || is_resource( $value ) ) { return false; } if ( is_array( $value ) ) { foreach ( $value as $entry ) { if ( ! $exportable( $entry ) ) { return false; } } } return true; };
		if ( ! $exportable( $saved ) ) { throw new \InvalidArgumentException( esc_html__( 'Put callback and object configuration in HARBORCACHE_CONFIG; the settings file accepts scalar values and arrays.', 'harborcache-object-cache-with-redis' ) ); }
		Config::validate( $saved );
		new Codec( array_replace( $old, $saved ) );
		self::connection_check();
		$probe = Connection_Check::run( $saved, 'save' );
		self::store_probe( $probe );
		if ( empty( $probe['ok'] ) ) {
			self::store_draft( $input );
			throw new \InvalidArgumentException( esc_html__( 'The new connection failed, so the previous configuration was kept. The result above shows the reason.', 'harborcache-object-cache-with-redis' ) );
		}
		self::write_config( $saved );
		return array( 'probe' => $probe );
	}

	private static function write_config( array $saved ) {
		$saved = Config::validate( $saved );
		new Codec( $saved );
		$fs = self::filesystem();
		$path = Paths::content( 'harborcache-config.php' );
		if ( is_link( $path ) ) { throw new \RuntimeException( esc_html__( 'Refusing to replace a linked configuration file.', 'harborcache-object-cache-with-redis' ) ); }
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Generate the guarded PHP configuration, not debug output.
		$contents = "<?php\n// HarborCache configuration. Credentials are never sent to an external service.\ndefined( 'ABSPATH' ) || exit;\nreturn " . var_export( $saved, true ) . ";\n";
		$temp = $path . '.' . wp_generate_password( 12, false ) . '.php';
		if ( ! $fs->put_contents( $temp, $contents, 0600 ) || ! $fs->move( $temp, $path, true ) ) { $fs->delete( $temp ); throw new \RuntimeException( esc_html__( 'Could not save configuration in wp-content.', 'harborcache-object-cache-with-redis' ) ); }
		if ( method_exists( $fs, 'chmod' ) ) { $fs->chmod( $path, 0600 ); }
		if ( function_exists( 'wp_opcache_invalidate' ) ) { wp_opcache_invalidate( $path, true ); }
		return $saved;
	}

	/** Limit delegated multisite managers to the current site and read-only reports. */
	private static function site_action_allowed( $operation, array $input ) {
		switch ( $operation ) {
			case 'flush-runtime':
			case 'export-analytics':
			case 'test-connection':
			case 'self-test':
				return true;
			case 'inspect-group':
				return in_array( $input['scope'] ?? '', array( 'global', 'site-' . get_current_blog_id() ), true );
			case 'flush-site':
				return ! isset( $input['site'] ) || (string) get_current_blog_id() === $input['site'];
			case 'flush':
				return 'site' === Config::load()['network_flush'];
			case 'flush-group':
				$cache = self::cache();
				$group = sanitize_text_field( $input['group'] ?? '' );
				return $cache && '' !== $group && 'full' !== $cache->ch_config['group_flush'] && 'global' !== $cache->group_scope( $group );
		}
		return false;
	}

	public static function handle() {
		if ( ! self::allowed() ) { wp_die( esc_html__( 'You do not have permission to manage HarborCache.', 'harborcache-object-cache-with-redis' ), '', array( 'response' => 403 ) ); }
		check_admin_referer( 'harborcache_action' );
		$input = wp_unslash( $_POST );
		$operation = isset( $input['operation'] ) && is_string( $input['operation'] ) ? sanitize_key( $input['operation'] ) : '';
		if ( ! self::can_manage_network() && ! self::site_action_allowed( $operation, $input ) ) {
			wp_die( esc_html__( 'This action requires network administrator access.', 'harborcache-object-cache-with-redis' ), '', array( 'response' => 403 ) );
		}
		if ( in_array( $operation, array( 'test-connection', 'use-phpredis' ), true ) ) { self::connection_check(); }
		try {
			if ( 'export-analytics' === $operation ) { nocache_headers(); header( 'Content-Type: text/csv; charset=utf-8' ); header( 'Content-Disposition: attachment; filename=harborcache-analytics.csv' ); echo Analytics::csv( Core\Metrics::get( Analytics::window( $input['window'] ?? 7200 ), 1000 ) ); exit; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Numeric CSV generated internally.
			if ( in_array( $operation, array( 'inspect-group', 'inspect-nodes', 'inspect-relay' ), true ) ) {
				$cache = self::cache(); if ( ! $cache || ! $cache->redis_status() ) { throw new \RuntimeException( 'Cache is disconnected.' ); }
				$report = 'inspect-group' === $operation ? $cache->group_diagnostics( sanitize_text_field( $input['scope'] ?? '' ), sanitize_text_field( $input['group'] ?? '' ), ! empty( $input['memory'] ) ) : ( 'inspect-nodes' === $operation ? $cache->node_diagnostics() : $cache->relay_diagnostics( sanitize_text_field( $input['key'] ?? '' ), sanitize_text_field( $input['group'] ?? 'default' ) ) );
				update_user_meta( get_current_user_id(), '_harborcache_probe', array( 'operation' => $operation, 'created' => time(), 'data' => $report ) );
				wp_safe_redirect( self::url( 'inspect-group' === $operation ? 'cache' : 'diagnostics' ) ); exit;
			}
			if ( 'test-connection' === $operation ) {
				$probe = Connection_Check::run( Config::load(), 'manual' );
				self::store_probe( $probe );
				self::set_notice( ! empty( $probe['ok'] ) ? 'success' : 'error', self::probe_notice( $probe ) );
				wp_safe_redirect( self::url( 'connection' ) ); exit;
			}
			if ( 'self-test' === $operation ) {
				require_once __DIR__ . '/class-self-test.php';
				$result = Self_Test::run();
				update_user_meta( get_current_user_id(), '_harborcache_selftest', $result );
				self::set_notice( ! empty( $result['ok'] ) ? 'success' : 'error', ! empty( $result['ok'] ) ? __( 'Cache self-test passed: WordPress wrote, read and deleted a value through Redis.', 'harborcache-object-cache-with-redis' ) : __( 'Cache self-test did not pass. Review the checklist on the Status tab.', 'harborcache-object-cache-with-redis' ) );
				wp_safe_redirect( self::url( 'overview' ) ); exit;
			}
			if ( 'reclaim-namespace' === $operation ) {
				if ( empty( $input['confirm'] ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Confirm the namespace reclaim from the HarborCache dashboard.', 'harborcache-object-cache-with-redis' ) );
				}
				self::connection_check();
				$result = Connection_Check::reclaim( Config::load() );
				self::set_notice( ! empty( $result['ok'] ) ? 'success' : 'error', $result['message'] );
				wp_safe_redirect( self::url( 'connection' ) ); exit;
			}
			if ( 'use-phpredis' === $operation ) {
				$candidate = Config::load();
				$candidate['client'] = 'phpredis';
				$probe = Connection_Check::run( $candidate, 'manual' );
				self::store_probe( $probe );
				if ( ! empty( $probe['ok'] ) ) {
					self::write_config( $candidate );
					self::set_notice( 'success', __( 'Switched to PhpRedis and saved. The next request will use it.', 'harborcache-object-cache-with-redis' ) );
				} else {
					self::set_notice( 'error', sprintf( /* translators: %s: reason the connection failed. */ __( 'PhpRedis did not connect, so the current client was kept: %s', 'harborcache-object-cache-with-redis' ), $probe['message'] ) );
				}
				wp_safe_redirect( self::url( 'connection' ) ); exit;
			}
			if ( 'flush-selected-site' === $operation ) {
				$raw_id  = $input['site'] ?? '';
				$site_id = is_string( $raw_id ) ? filter_var( $raw_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
				$site    = null;
				if ( is_multisite() && self::can_manage_network() && $site_id && (string) $site_id === $raw_id ) {
					$site = get_site( $site_id );
				}
				if ( ! $site || (int) $site->network_id !== get_current_network_id() || $site->deleted || $site->archived || $site->spam ) {
					throw new \InvalidArgumentException( esc_html__( 'Enter the ID of an active site in this network.', 'harborcache-object-cache-with-redis' ) );
				}
				$operation = 'flush-site';
			}
			$result = 'save' === $operation ? self::save_config( $input ) : self::execute( $operation, array( 'group' => sanitize_text_field( $input['group'] ?? '' ), 'site' => absint( $input['site'] ?? 0 ) ) );
			if ( false === $result ) { throw new \RuntimeException( esc_html__( 'The operation did not succeed.', 'harborcache-object-cache-with-redis' ) ); }
			if ( is_array( $result ) && isset( $result['probe'] ) ) {
				$probe = $result['probe'];
				self::set_notice(
					! empty( $probe['ok'] ) ? 'success' : 'error',
					! empty( $probe['ok'] )
						? sprintf( /* translators: %s: elapsed time in milliseconds. */ __( 'Settings saved. The saved connection answered in %s ms.', 'harborcache-object-cache-with-redis' ), number_format_i18n( (float) $probe['elapsed_ms'], 1 ) )
						: sprintf( /* translators: %s: reason the connection failed. */ __( 'Settings saved, but the connection failed: %s', 'harborcache-object-cache-with-redis' ), $probe['message'] )
				);
			} elseif ( isset( $site_id ) ) {
				/* translators: %d: WordPress site ID. */
				self::set_notice( 'success', sprintf( __( 'Cleared the local cache for site %d. Global groups were kept.', 'harborcache-object-cache-with-redis' ), $site_id ) );
			} else {
				self::set_notice( 'success', self::success_message( $operation ) );
			}
		} catch ( \Throwable $error ) {
			if ( 'save' === $operation ) { self::store_draft( $input ); }
			self::set_notice( 'error', $error instanceof \InvalidArgumentException ? $error->getMessage() : __( 'Action failed. Open Diagnostics for details.', 'harborcache-object-cache-with-redis' ) );
		}
		wp_safe_redirect( self::url( 'save' === $operation || 'test-connection' === $operation || 'use-phpredis' === $operation ? 'connection' : ( 0 === strpos( $operation, 'flush' ) ? 'cache' : 'overview' ) ) );
		exit;
	}

	/** Cache optional server diagnostics briefly instead of querying on every render. */
	private static function server_stats() {
		$cached = get_transient( 'harborcache_server_stats' );
		if ( is_array( $cached ) && isset( $cached['commands'], $cached['slowlog'] ) ) {
			return $cached;
		}
		try {
			$cached = array( 'commands' => self::read( 'commands' ), 'slowlog' => self::read( 'slowlog' ) );
		} catch ( \Throwable $error ) {
			return array( 'commands' => array(), 'slowlog' => array() );
		}
		set_transient( 'harborcache_server_stats', $cached, MINUTE_IN_SECONDS );
		return $cached;
	}

	private static function capacity() {
		$cached = get_transient( 'harborcache_capacity' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$cached = self::read( 'capacity' );
		set_transient( 'harborcache_capacity', $cached, MINUTE_IN_SECONDS );
		return $cached;
	}

	public static function read( $name ) {
		if ( 'status' === $name ) { return self::status(); }
		$config = Config::load();
		if ( 'options' === $name ) { foreach ( array( 'password', 'username', 'host', 'path', 'cluster', 'servers', 'sentinels', 'tls_options', 'logger', 'tracer', 'connector', 'cache' ) as $private ) { unset( $config[ $private ] ); } return $config; }
		$cache = self::cache();
		if ( ! $cache || ! $cache->redis_status() ) { return array(); }
		if ( 'groups' === $name ) {
			$groups = $cache->ch_groups();
			if ( self::can_manage_network() ) { return $groups; }
			$current = 'site-' . get_current_blog_id();
			return array_values( array_filter( $groups, static function ( $row ) use ( $current ) {
				return 'global' === $row['scope'] || $current === $row['scope'];
			} ) );
		}
		if ( 'capacity' === $name ) { return $cache->storage_summary(); }
		if ( 'analytics' === $name ) { return Core\Metrics::get( $config['analytics']['retention'], 1000 ); }
		if ( 'latency' === $name ) { $start = microtime( true ); $cache->ch_command( array( 'PING' ) ); return array( 'milliseconds' => round( ( microtime( true ) - $start ) * 1000, 3 ) ); }
		if ( 'commands' === $name ) { return array( 'scope' => $config['shared'] ? 'shared-server' : 'dedicated-server', 'info' => $cache->ch_command( array( 'INFO', 'commandstats' ) ) ); }
		if ( 'slowlog' === $name ) {
			$rows = $cache->ch_command( array( 'SLOWLOG', 'GET', 25 ) );
			return array_map( static function ( $row ) { return array( 'id' => $row[0], 'timestamp' => $row[1], 'microseconds' => $row[2], 'command' => strtoupper( $row[3][0] ?? '' ) ); }, (array) $rows );
		}
		return array();
	}

	public static function health( $tests ) {
		$areas = array(
			'connection' => __( 'HarborCache connection', 'harborcache-object-cache-with-redis' ),
			'server'     => __( 'HarborCache Redis server', 'harborcache-object-cache-with-redis' ),
			'dropin'     => __( 'HarborCache drop-in', 'harborcache-object-cache-with-redis' ),
			'cron'       => __( 'HarborCache cron schedules', 'harborcache-object-cache-with-redis' ),
		);
		foreach ( $areas as $area => $label ) {
			$tests['direct'][ 'harborcache_' . $area ] = array(
				'label' => $label,
				'test'  => array( __CLASS__, 'health_' . $area ),
			);
		}
		return $tests;
	}

	public static function health_connection() { return self::health_test( 'connection' ); }
	public static function health_server() { return self::health_test( 'server' ); }
	public static function health_dropin() { return self::health_test( 'dropin' ); }
	public static function health_cron() { return self::health_test( 'cron' ); }

	private static function health_test( $area ) {
		$health = Status::health_facts();
		$check  = $health['checks'][ $area ] ?? array( 'label' => __( 'HarborCache health', 'harborcache-object-cache-with-redis' ), 'status' => 'recommended', 'description' => __( 'The health result is unavailable.', 'harborcache-object-cache-with-redis' ) );
		return array(
			'label'       => $check['label'],
			'status'      => $check['status'],
			'badge'       => array( 'label' => __( 'Performance', 'harborcache-object-cache-with-redis' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html( $check['description'] ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Open HarborCache readiness', 'harborcache-object-cache-with-redis' ) . '</a></p>',
			'test'        => 'harborcache_' . $area,
		);
	}

	/** Combined result kept for integrations that call the old single test. */
	public static function health_result() {
		$health = Status::health_facts();
		$issues = array_column( $health['issues'], 'message' );
		return array(
			'label'       => $issues ? __( 'HarborCache needs attention', 'harborcache-object-cache-with-redis' ) : __( 'HarborCache is connected and current', 'harborcache-object-cache-with-redis' ),
			'status'      => $health['status'],
			'badge'       => array( 'label' => __( 'Performance', 'harborcache-object-cache-with-redis' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html( $issues ? implode( ' ', $issues ) : __( 'The transport, namespace, codec, drop-in and schedule checks passed.', 'harborcache-object-cache-with-redis' ) ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Open HarborCache readiness', 'harborcache-object-cache-with-redis' ) . '</a></p>',
			'test'        => 'harborcache',
		);
	}

	public static function debug_info( $info ) {
		$status = self::status(); unset( $status['endpoint'] );
		$fields = array(); foreach ( $status as $key => $value ) { $fields[ $key ] = array( 'label' => $key, 'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : $value ); }
		$info['harborcache'] = array( 'label' => 'HarborCache', 'fields' => $fields ); return $info;
	}

	public static function widget() {
		if ( self::allowed() ) { wp_add_dashboard_widget( 'harborcache_status', 'HarborCache', array( __CLASS__, 'render_widget' ) ); }
	}

	public static function render_widget() {
		if ( ! self::allowed() ) { return; }
		$status = self::status();
		echo '<div class="ch-connection-controls"><strong class="' . ( 'connected' === ( $status['state'] ?? '' ) ? 'ch-connected' : 'ch-disconnected' ) . '">' . esc_html( self::state_label( $status ) ) . '</strong>';
		if ( 'not-installed' === $status['state'] ) {
			self::button( 'enable', __( 'Connect', 'harborcache-object-cache-with-redis' ) );
		} elseif ( 'connected' === $status['state'] ) {
			self::button( 'disable', __( 'Disconnect', 'harborcache-object-cache-with-redis' ) );
		} else {
			self::button( 'test-connection', __( 'Test connection', 'harborcache-object-cache-with-redis' ) );
		}
		echo '</div><p class="description">' . esc_html( self::state_explanation( $status ) ) . '</p>';
		if ( ! empty( $status['ready'] ) ) {
			$samples = Core\Metrics::get( null, 100 );
			echo '<div class="ch-widget-summary">';
			foreach ( array(
				'ratio'        => array( __( 'Hit ratio', 'harborcache-object-cache-with-redis' ), '%', 1 ),
				'milliseconds' => array( __( 'Redis time', 'harborcache-object-cache-with-redis' ), ' ms', 1 ),
				'calls'        => array( __( 'Commands', 'harborcache-object-cache-with-redis' ), '', 0 ),
				'entries'      => array( __( 'Runtime entries', 'harborcache-object-cache-with-redis' ), '', 0 ),
			) as $key => $metric ) {
				echo '<div><span>' . esc_html( $metric[0] ) . '</span><strong>' . esc_html( number_format_i18n( (float) ( $status[ $key ] ?? 0 ), $metric[2] ) . $metric[1] ) . '</strong></div>';
			}
			echo '</div>';
			self::chart( $samples, true );
			echo '<details class="ch-request-details"><summary>' . esc_html__( 'Current dashboard request', 'harborcache-object-cache-with-redis' ) . '</summary><div class="ch-table-scroll"><table class="widefat striped"><tbody>';
			$rows = array(
				'ratio'        => array( __( 'Hit ratio', 'harborcache-object-cache-with-redis' ), '%', 1 ),
				'runtime_hits' => array( __( 'From request memory', 'harborcache-object-cache-with-redis' ), '', 0 ),
				'store_hits'   => array( __( 'From Redis', 'harborcache-object-cache-with-redis' ), '', 0 ),
				'store_misses' => array( __( 'Redis misses', 'harborcache-object-cache-with-redis' ), '', 0 ),
				'entries'      => array( __( 'Runtime entries', 'harborcache-object-cache-with-redis' ), '', 0 ),
				'calls'        => array( __( 'Redis commands', 'harborcache-object-cache-with-redis' ), '', 0 ),
				'milliseconds' => array( __( 'Redis time', 'harborcache-object-cache-with-redis' ), ' ms', 1 ),
			);
			foreach ( $rows as $key => $row ) {
				echo '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . esc_html( number_format_i18n( (float) ( $status[ $key ] ?? 0 ), $row[2] ) . $row[1] ) . '</td></tr>';
			}
			echo '</tbody></table></div></details>';
			if ( $samples ) {
				$hits = 0; $misses = 0; $seconds = 0; $commands = 0;
				foreach ( $samples as $sample ) { $hits += $sample->hits; $misses += $sample->misses; $seconds += $sample->time; $commands += $sample->calls; }
				echo '<p>' . esc_html( sprintf(
					/* translators: 1: sample count, 2: hit ratio, 3: Redis command count, 4: average Redis time in milliseconds. */
					__( 'Latest %1$s sampled requests: %2$s%% hit ratio, %3$s Redis commands, %4$s ms average Redis time.', 'harborcache-object-cache-with-redis' ),
					number_format_i18n( count( $samples ) ),
					number_format_i18n( $hits + $misses > 0 ? 100 * $hits / ( $hits + $misses ) : 100, 1 ),
					number_format_i18n( $commands ),
					number_format_i18n( 1000 * $seconds / count( $samples ), 1 )
				) ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'No recent samples. Analytics must be enabled; samples appear after one minute.', 'harborcache-object-cache-with-redis' ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'Request measurements include request-memory hits and are not server-wide totals.', 'harborcache-object-cache-with-redis' ) . '</p>';
		}
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open cache dashboard', 'harborcache-object-cache-with-redis' ) . '</a> · <a href="' . esc_url( self::url( 'analytics' ) ) . '">' . esc_html__( 'View analytics', 'harborcache-object-cache-with-redis' ) . '</a></p>';
	}

	public static function chart( array $samples, $compact = false ) {
		if ( ! $samples ) { return; }
		$metrics = array(
			'time'  => array( __( 'Redis time', 'harborcache-object-cache-with-redis' ), __( 'Redis time', 'harborcache-object-cache-with-redis' ), 'ms', 1000 ),
			'bytes' => array( __( 'Size', 'harborcache-object-cache-with-redis' ), __( 'Runtime size (estimated)', 'harborcache-object-cache-with-redis' ), 'KiB', 1 / 1024 ),
			'ratio' => array( __( 'Hit ratio', 'harborcache-object-cache-with-redis' ), __( 'Cache hit ratio', 'harborcache-object-cache-with-redis' ), '%', 1 ),
			'calls' => array( __( 'Commands', 'harborcache-object-cache-with-redis' ), __( 'Cache operations', 'harborcache-object-cache-with-redis' ), '', 1 ),
		);
		$first = (int) $samples[0]->timestamp; $last = (int) end( $samples )->timestamp;
		$id = wp_unique_id( 'ch-chart-' );
		echo '<section class="ch-chart' . ( $compact ? ' is-compact' : '' ) . '" aria-label="' . esc_attr__( 'Sampled cache performance', 'harborcache-object-cache-with-redis' ) . '"><div class="ch-chart-toolbar"><div class="ch-chart-controls" role="group" aria-label="' . esc_attr__( 'Chart metric', 'harborcache-object-cache-with-redis' ) . '">';
		foreach ( $metrics as $key => $metric ) { echo '<button type="button" data-ch-metric="' . esc_attr( $key ) . '" aria-controls="' . esc_attr( $id . $key ) . '" aria-pressed="' . ( 'time' === $key ? 'true' : 'false' ) . '">' . esc_html( $metric[0] ) . '</button>'; }
		echo '</div><a href="' . esc_url( self::url( 'connection' ) ) . '">' . esc_html__( 'Settings', 'harborcache-object-cache-with-redis' ) . '</a></div>';
		foreach ( $metrics as $key => $metric ) {
			$values = array_map( static function ( $sample ) use ( $key, $metric ) { return max( 0, (float) $sample->$key * $metric[3] ); }, $samples );
			$peak = max( $values ); $average = array_sum( $values ) / count( $values );
			$max = self::axis_max( $peak, 'ratio' === $key );
			$points = array();
			foreach ( $samples as $i => $sample ) { $points[] = array( round( 100 + 486 * ( $last > $first ? ( $sample->timestamp - $first ) / ( $last - $first ) : .5 ), 2 ), round( 212 - 176 * min( 1, $values[ $i ] / $max ), 2 ) ); }
			$line = implode( ' ', array_map( static function ( $point ) { return implode( ',', $point ); }, $points ) );
			echo '<div id="' . esc_attr( $id . $key ) . '" class="ch-chart-panel" data-ch-panel="' . esc_attr( $key ) . '"' . ( 'time' === $key ? '' : ' hidden' ) . '><svg viewBox="0 0 610 250" data-single="' . ( 1 === count( $samples ) ? 'true' : 'false' ) . '" role="img" aria-labelledby="' . esc_attr( $id . $key . '-title' ) . '"><title id="' . esc_attr( $id . $key . '-title' ) . '">' . esc_html( $metric[1] . ' (' . $metric[2] . ')' ) . '</title>';
			echo '<text x="100" y="22" text-anchor="start">' . esc_html( $metric[2] ) . '</text>';
			$decimals = $max < 4 ? 1 : 0;
			for ( $tick = 0; $tick <= 5; ++$tick ) { $y = 212 - ( 176 * $tick / 5 ); $value = $max * $tick / 5; $label = $value >= 10000 ? number_format_i18n( $value / 1000, 0 ) . 'k' : number_format_i18n( $value, $decimals ); echo '<line class="ch-chart-grid" x1="100" x2="586" y1="' . esc_attr( (string) $y ) . '" y2="' . esc_attr( (string) $y ) . '"/><text x="92" y="' . esc_attr( (string) ( $y + 4 ) ) . '" text-anchor="end">' . esc_html( $label ) . '</text>'; }
			echo '<polygon class="ch-chart-area" points="' . esc_attr( $points[0][0] . ',212 ' . $line . ' ' . end( $points )[0] . ',212' ) . '"/><polyline class="ch-chart-line" points="' . esc_attr( $line ) . '"/>';
			// Only the visible panel needs hover points; hidden panels keep the line and table values.
			if ( 'time' === $key ) {
				foreach ( $points as $i => $point ) { echo '<circle class="ch-chart-point" cx="' . esc_attr( (string) $point[0] ) . '" cy="' . esc_attr( (string) $point[1] ) . '" r="3"><title>' . esc_html( wp_date( 'H:i:s', $samples[ $i ]->timestamp ) . ': ' . number_format_i18n( $values[ $i ], 2 ) . ' ' . $metric[2] ) . '</title></circle>'; }
			}
			foreach ( array( 0, .5, 1 ) as $position ) { echo '<text x="' . esc_attr( (string) ( 100 + 486 * $position ) ) . '" y="238" text-anchor="' . ( 0 === $position ? 'start' : ( 1 === $position ? 'end' : 'middle' ) ) . '">' . esc_html( wp_date( 'H:i', (int) ( $first + ( $last - $first ) * $position ) ) ) . '</text>'; }
			echo '</svg><dl class="ch-chart-summary">';
			foreach ( array( __( 'Latest', 'harborcache-object-cache-with-redis' ) => end( $values ), __( 'Average', 'harborcache-object-cache-with-redis' ) => $average, __( 'Peak', 'harborcache-object-cache-with-redis' ) => $peak ) as $label => $value ) { echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( number_format_i18n( $value, 'calls' === $key ? 0 : 1 ) . ' ' . $metric[2] ) . '</dd></div>'; }
			echo '</dl></div>';
		}
		echo '<details class="ch-request-details"><summary>' . esc_html__( 'View chart data', 'harborcache-object-cache-with-redis' ) . '</summary><div class="ch-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Time', 'harborcache-object-cache-with-redis' ) . '</th><th scope="col">ms</th><th scope="col">KiB</th><th scope="col">%</th><th scope="col">' . esc_html__( 'Operations', 'harborcache-object-cache-with-redis' ) . '</th></tr></thead><tbody>';
		foreach ( $samples as $sample ) { echo '<tr><th scope="row">' . esc_html( wp_date( 'H:i:s', $sample->timestamp ) ) . '</th><td>' . esc_html( number_format_i18n( $sample->time * 1000, 2 ) ) . '</td><td>' . esc_html( number_format_i18n( $sample->bytes / 1024, 1 ) ) . '</td><td>' . esc_html( number_format_i18n( $sample->ratio, 1 ) ) . '</td><td>' . esc_html( number_format_i18n( $sample->calls ) ) . '</td></tr>'; }
		echo '</tbody></table></div></details>';
		/* translators: 1: sample count, 2: configured sampling percentage, 3: last sample date and time. */
		echo '<p class="ch-chart-caption">' . esc_html( sprintf( __( '%1$s recent sampled requests · %2$s%% sampling · Last sample: %3$s · Samples are delayed by one minute. Site timezone.', 'harborcache-object-cache-with-redis' ), number_format_i18n( count( $samples ) ), number_format_i18n( Config::load()['analytics']['sample_rate'], 1 ), wp_date( 'M j, H:i:s', $last ) ) ) . '</p><noscript><p>' . esc_html__( 'Enable JavaScript to switch chart metrics. The Time chart and request details remain available.', 'harborcache-object-cache-with-redis' ) . '</p></noscript></section>';
	}

	private static function axis_max( $peak, $ratio = false ) {
		if ( $ratio ) { return 100; }
		$peak   = max( 0.0, (float) $peak );
		$step   = self::nice_step( $peak > 0 ? $peak / 5 : 0.2 );
		return max( $step * 5, $step );
	}

	private static function nice_step( $value ) {
		$value = max( (float) $value, 1e-9 );
		$base  = pow( 10, floor( log10( $value ) ) );
		$n     = $value / $base;
		foreach ( array( 1, 2, 2.5, 5, 10 ) as $nice ) {
			if ( $n <= $nice ) { return $nice * $base; }
		}
		return 10 * $base;
	}

	private static function button( $operation, $label, $primary = false, $group = '', $confirm = '', $server_confirm = false ) {
		if ( 0 === strpos( $operation, 'flush' ) && 'flush-runtime' !== $operation ) {
			if ( 'flush-group' === $operation ) {
				$confirm = sprintf( /* translators: %s: cache group name. */ __( 'Clear the "%s" group in the scope shown in this row? Cached entries will be rebuilt.', 'harborcache-object-cache-with-redis' ), $group );
			} elseif ( 'flush-global' === $operation ) {
				$confirm = __( 'Clear all global cache groups for this network? Cached entries will be rebuilt.', 'harborcache-object-cache-with-redis' );
			} else {
				$confirm = __( 'Clear HarborCache entries for the configured scope? Old entries expire within the maximum TTL.', 'harborcache-object-cache-with-redis' );
			}
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ch-action">';
		wp_nonce_field( 'harborcache_action' );
		echo '<input type="hidden" name="action" value="harborcache_action"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="group" value="' . esc_attr( $group ) . '">';
		if ( $server_confirm ) {
			echo '<input type="hidden" name="confirm" value="1">';
		}
		echo '<button class="button ' . ( $primary ? 'button-primary' : '' ) . '" type="submit"' . ( '' !== $confirm ? ' data-ch-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	public static function render() {
		if ( ! self::allowed() ) { return; }

		$tabs = array(
			'overview'    => __( 'Status', 'harborcache-object-cache-with-redis' ),
			'connection'  => __( 'Settings', 'harborcache-object-cache-with-redis' ),
			'cache'       => __( 'Cache', 'harborcache-object-cache-with-redis' ),
			'analytics'   => __( 'Analytics', 'harborcache-object-cache-with-redis' ),
			'diagnostics' => __( 'Diagnostics', 'harborcache-object-cache-with-redis' ),
		);
		$view = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		if ( 'groups' === $view || 'tools' === $view ) { $view = 'cache'; }
		if ( ! isset( $tabs[ $view ] ) ) { $view = 'overview'; }

		$status = self::status();
		$config = Config::load();
		$probe  = self::stored_probe();
		if ( $probe ) { self::connection_check(); }
		$state  = $status['state'];
		$label  = self::state_label( $status );

		echo '<div id="harborcache" class="wrap ch-console"><h1 class="ch-page-title">' . esc_html__( 'HarborCache – Object Cache with Redis', 'harborcache-object-cache-with-redis' ) . '</h1><header class="ch-header"><div class="ch-identity"><img src="' . esc_url( plugins_url( 'assets/brand/icon.svg', HARBORCACHE_FILE ) ) . '" alt="" width="44" height="44"><p>' . esc_html__( 'Persistent object caching for WordPress', 'harborcache-object-cache-with-redis' ) . '</p></div><div class="ch-connection-controls"><span class="ch-status ' . esc_attr( Status::css_class( $status ) ) . '" role="status" title="' . esc_attr( self::state_explanation( $status ) ) . '">' . esc_html( $label ) . '</span>';
		if ( 'not-installed' === $state ) {
			self::button( 'enable', __( 'Connect', 'harborcache-object-cache-with-redis' ), true );
		} elseif ( 'not-loaded' === $state ) {
			echo '<a class="button" href="' . esc_url( self::url( 'overview' ) ) . '">' . esc_html__( 'Reload now', 'harborcache-object-cache-with-redis' ) . '</a>';
		} elseif ( 'connected' === $state ) {
			self::button( 'disable', __( 'Disconnect', 'harborcache-object-cache-with-redis' ) );
		} elseif ( 'degraded' === $state && 'namespace-conflict' === ( $status['reason'] ?? '' ) ) {
			self::button( 'reclaim-namespace', __( 'Reclaim namespace', 'harborcache-object-cache-with-redis' ), true, '', __( 'Only reclaim if this installation is the rightful owner and the old site is gone. Other installations sharing this prefix will start reading your cache data.', 'harborcache-object-cache-with-redis' ), true );
		} else {
			self::button( 'test-connection', __( 'Test connection', 'harborcache-object-cache-with-redis' ), true );
		}
		echo '</div></header>';

		$notice = get_user_meta( get_current_user_id(), '_harborcache_notice', true );
		if ( is_array( $notice ) ) { delete_user_meta( get_current_user_id(), '_harborcache_notice' ); if ( isset( $notice[2] ) && time() - $notice[2] < 60 ) { echo '<div class="notice notice-' . esc_attr( $notice[0] ) . '"><p>' . esc_html( $notice[1] ) . '</p></div>'; } }

		echo '<nav class="ch-tabs" aria-label="' . esc_attr__( 'Cache dashboard', 'harborcache-object-cache-with-redis' ) . '">';
		foreach ( $tabs as $slug => $tab_label ) { echo '<a href="' . esc_url( self::url( $slug ) ) . '" ' . ( $view === $slug ? 'aria-current="page"' : '' ) . '>' . esc_html( $tab_label ) . '</a>'; }
		echo '</nav><main class="ch-main">';

		if ( 'overview' === $view ) {
			self::health_panel( $status );
			if ( $probe ) {
				self::probe_section( $status, $probe );
			}
			$selftest = get_user_meta( get_current_user_id(), '_harborcache_selftest', true );
			if ( is_array( $selftest ) && time() - (int) ( $selftest['checked_at'] ?? 0 ) < 300 ) {
				require_once __DIR__ . '/class-self-test.php';
				echo '<section class="ch-panel"><h2>' . esc_html__( 'Last self-test', 'harborcache-object-cache-with-redis' ) . '</h2>' . Self_Test::render( $selftest ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The renderer escapes every field.
			}

			if ( 'connected' === $state ) {
				echo '<div class="ch-metrics">';
				foreach ( array( 'ratio' => __( 'Cache hit ratio', 'harborcache-object-cache-with-redis' ), 'calls' => __( 'Redis commands', 'harborcache-object-cache-with-redis' ), 'milliseconds' => __( 'Redis time', 'harborcache-object-cache-with-redis' ), 'entries' => __( 'Cache entries', 'harborcache-object-cache-with-redis' ) ) as $key => $metric_label ) {
					if ( 'milliseconds' === $key ) {
						$value = number_format_i18n( (float) $status[ $key ], 1 ) . ' ms';
					} elseif ( 'ratio' === $key ) {
						$value = number_format_i18n( (float) $status[ $key ], 1 ) . '%';
					} else {
						$value = number_format_i18n( (int) $status[ $key ] );
					}
					echo '<div><span>' . esc_html( $metric_label ) . '</span><strong>' . esc_html( $value ) . '</strong></div>';
				}
				echo '</div><p class="description">' . esc_html( sprintf(
					/* translators: 1: request-memory hits, 2: Redis hits, 3: Redis misses. */
					__( 'This request: %1$s from memory, %2$s from Redis, %3$s missed.', 'harborcache-object-cache-with-redis' ),
					number_format_i18n( (int) ( $status['runtime_hits'] ?? 0 ) ),
					number_format_i18n( (int) ( $status['store_hits'] ?? 0 ) ),
					number_format_i18n( (int) ( $status['store_misses'] ?? 0 ) )
				) ) . '</p><p class="description">' . esc_html__( 'Cache entries count this request’s runtime objects. Exact memory is measured in Diagnostics.', 'harborcache-object-cache-with-redis' ) . '</p>';
				self::chart( Core\Metrics::get( null, 100 ) );
			}

			echo '<section class="ch-panel"><h3>' . esc_html__( 'Connection summary', 'harborcache-object-cache-with-redis' ) . '</h3><dl class="ch-details">';
			foreach ( array( __( 'Transport', 'harborcache-object-cache-with-redis' ) => $status['client'] ?? $config['client'], __( 'Database', 'harborcache-object-cache-with-redis' ) => $status['database'] ?? $config['database'], __( 'Serializer', 'harborcache-object-cache-with-redis' ) => $status['serializer'] ?? $config['serializer'], __( 'Compression', 'harborcache-object-cache-with-redis' ) => $status['compression'] ?? $config['compression'], __( 'Maximum TTL', 'harborcache-object-cache-with-redis' ) => self::ttl_label( $status['max_ttl'] ?? $config['maxttl'] ) ) as $detail_label => $detail_value ) {
				echo '<div><dt>' . esc_html( $detail_label ) . '</dt><dd>' . esc_html( (string) $detail_value ) . '</dd></div>';
			}
			echo '<div><dt>' . esc_html__( 'Redis allocation', 'harborcache-object-cache-with-redis' ) . '</dt><dd>' . esc_html( $config['shared'] ? __( 'Shared server', 'harborcache-object-cache-with-redis' ) : __( 'Dedicated server', 'harborcache-object-cache-with-redis' ) ) . '</dd></div></dl>';
			if ( ! $config['shared'] && ! empty( $status['ready'] ) ) {
				try {
					$capacity = self::capacity();
					echo '<p>' . esc_html( sprintf(
						/* translators: 1: memory in bytes across primary nodes, 2: key count in the selected database. */
						__( 'Redis primary nodes: %1$s bytes used, %2$s keys in the selected database.', 'harborcache-object-cache-with-redis' ),
						number_format_i18n( $capacity['memory_bytes'] ),
						number_format_i18n( $capacity['keys'] )
					) ) . '</p>';
				} catch ( \Throwable $ignored ) { echo '<p>' . esc_html__( 'Server capacity information is unavailable.', 'harborcache-object-cache-with-redis' ) . '</p>'; }
			}
			echo '</section>';
		} elseif ( 'connection' === $view ) {
			self::connection_form( $config, $probe );
		} elseif ( 'cache' === $view ) {
			echo '<section class="ch-panel"><h3>' . esc_html__( 'Clear cache', 'harborcache-object-cache-with-redis' ) . '</h3><p>' . esc_html( sprintf(
				/* translators: %s: maximum cache lifetime, for example "1 day". */
				__( 'Clearing starts a new cache generation. Old entries expire within %s.', 'harborcache-object-cache-with-redis' ),
				self::ttl_label( $config['maxttl'] )
			) ) . '</p><div class="ch-actions">';
			self::button( 'flush', sprintf( /* translators: %s: cache scope, for example "this site". */ __( 'Clear all HarborCache entries for %s', 'harborcache-object-cache-with-redis' ), self::scope_label( $config ) ), true );
			self::button( 'flush-global', __( 'Clear global cache groups', 'harborcache-object-cache-with-redis' ) );
			self::button( 'flush-runtime', __( 'Clear this request’s memory', 'harborcache-object-cache-with-redis' ) );
			if ( $config['async_flush'] ) { self::button( 'cleanup', __( 'Delete expired entries now', 'harborcache-object-cache-with-redis' ) ); }
			if ( $config['query_maintenance'] ) { self::button( 'query-maintenance', __( 'Recycle query cache batch', 'harborcache-object-cache-with-redis' ) ); }
			echo '</div></section>';

			if ( is_multisite() && self::can_manage_network() ) {
				echo '<section class="ch-panel"><h3>' . esc_html__( 'Clear one site', 'harborcache-object-cache-with-redis' ) . '</h3>';
				echo '<p id="ch-site-help">' . esc_html__( 'Find the ID under Network Admin → Sites. Other sites and global cache groups keep their entries.', 'harborcache-object-cache-with-redis' ) . '</p>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ch-actions" id="ch-clear-site">';
				wp_nonce_field( 'harborcache_action' );
				echo '<input type="hidden" name="action" value="harborcache_action"><input type="hidden" name="operation" value="flush-selected-site">';
				echo '<label for="ch-site-id">' . esc_html__( 'Site ID', 'harborcache-object-cache-with-redis' ) . '</label>';
				echo '<input type="number" class="small-text" id="ch-site-id" name="site" min="1" required aria-describedby="ch-site-help">';
				/* translators: %d: WordPress site ID entered in the form. */
				echo '<button type="submit" class="button" data-site-confirm="' . esc_attr__( 'Clear the local cache for site %d only?', 'harborcache-object-cache-with-redis' ) . '">' . esc_html__( 'Clear site cache', 'harborcache-object-cache-with-redis' ) . '</button></form></section>';
			}

			$groups = self::read( 'groups' );
			$group_total = count( $groups );
			if ( $group_total > 100 ) { $groups = array_slice( $groups, 0, 100 ); }
			echo '<section class="ch-panel"><h3>' . esc_html__( 'Cache groups', 'harborcache-object-cache-with-redis' ) . '</h3>';
			if ( ! $groups ) {
				echo '<div class="ch-empty"><p>' . esc_html__( 'No cache groups have been written yet. Browse the site, then return here.', 'harborcache-object-cache-with-redis' ) . '</p></div>';
			} else {
				echo '<div class="ch-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Group', 'harborcache-object-cache-with-redis' ) . '</th><th scope="col">' . esc_html__( 'Scope', 'harborcache-object-cache-with-redis' ) . '</th><th scope="col">' . esc_html__( 'Action', 'harborcache-object-cache-with-redis' ) . '</th></tr></thead><tbody>';
				foreach ( $groups as $row ) {
					echo '<tr><td><code>' . esc_html( $row['group'] ) . '</code></td><td>' . esc_html( $row['scope'] ) . '</td><td>';
					// Group clears use the current blog. Only inspection accepts a different site's scope.
					$local = ( 'site-' . get_current_blog_id() ) === $row['scope'];
					if ( 'full' !== $config['group_flush'] && ( $local || ( 'global' === $row['scope'] && self::can_manage_network() ) ) ) {
						self::button( 'flush-group', __( 'Clear this group', 'harborcache-object-cache-with-redis' ), false, $row['group'] );
					}
					self::group_probe_form( $row );
					echo '</td></tr>';
				}
				echo '</tbody></table></div>';
				if ( $group_total > count( $groups ) ) {
					echo '<p class="description">' . esc_html( sprintf(
						/* translators: 1: shown groups, 2: total groups. */
						__( 'Showing the first %1$s of %2$s groups. Use WP-CLI for the rest.', 'harborcache-object-cache-with-redis' ),
						number_format_i18n( count( $groups ) ),
						number_format_i18n( $group_total )
					) ) . '</p>';
				}
			}
			echo '</section>';
			self::probe_result( 'inspect-group' );
		} elseif ( 'analytics' === $view ) {
			$window_input = isset( $_GET['window'] ) && is_scalar( $_GET['window'] ) ? absint( wp_unslash( (string) $_GET['window'] ) ) : 7200; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only time filter.
			$window       = Analytics::window( $window_input );
			$rows = Core\Metrics::get( $window, 1000 );
			self::analytics_controls( $window, $rows );
			echo '<p>' . esc_html__( 'Sampled requests, shown after one minute. Percentiles describe sampled requests, not individual commands.', 'harborcache-object-cache-with-redis' ) . '</p>';
			if ( ! $rows ) { echo '<div class="ch-empty"><h3>' . esc_html__( 'No measurements yet', 'harborcache-object-cache-with-redis' ) . '</h3><p>' . esc_html__( 'Enable caching and analytics, then browse the site. Return after one minute.', 'harborcache-object-cache-with-redis' ) . '</p></div>'; }
			else { echo '<div class="ch-table-scroll"><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Time', 'harborcache-object-cache-with-redis' ) . '</th><th scope="col">' . esc_html__( 'Hit ratio', 'harborcache-object-cache-with-redis' ) . '</th><th scope="col">' . esc_html__( 'Commands', 'harborcache-object-cache-with-redis' ) . '</th><th scope="col">' . esc_html__( 'Redis time (ms)', 'harborcache-object-cache-with-redis' ) . '</th></tr></thead><tbody>'; foreach ( array_reverse( $rows ) as $row ) { echo '<tr><td>' . esc_html( wp_date( 'H:i:s', $row->timestamp ) ) . '</td><td><span class="ch-bar" style="--ch-ratio:' . esc_attr( (string) max( 0, min( 100, $row->ratio ) ) ) . '%"></span>' . esc_html( $row->ratio . '%' ) . '</td><td>' . esc_html( (string) $row->calls ) . '</td><td>' . esc_html( (string) round( $row->time * 1000, 1 ) ) . '</td></tr>'; } echo '</tbody></table></div>'; }
		} else {
			if ( 'connected' !== $state ) {
				echo '<div class="ch-empty"><h3>' . esc_html( $label ) . '</h3><p>' . esc_html( self::state_explanation( $status ) ) . '</p>';
				if ( 'not-installed' === $state ) { self::button( 'enable', __( 'Connect to Redis', 'harborcache-object-cache-with-redis' ), true ); }
				echo '</div>';
			}
			self::probe_controls();
			echo '<section class="ch-panel"><h3>' . esc_html__( 'Server observability', 'harborcache-object-cache-with-redis' ) . '</h3><p>' . esc_html__( 'Command statistics describe the Redis server. Slow-log output omits keys and values.', 'harborcache-object-cache-with-redis' ) . '</p>';
			if ( ! empty( $status['ready'] ) ) {
				$stats    = self::server_stats();
				$commands = $stats['commands'];
				$slowlog  = $stats['slowlog'];
				echo '<div class="ch-table-scroll"><table class="widefat striped"><tbody><tr><th scope="row">' . esc_html__( 'Command statistics', 'harborcache-object-cache-with-redis' ) . '</th><td><details><summary>' . esc_html__( 'Show', 'harborcache-object-cache-with-redis' ) . '</summary><pre>' . esc_html( wp_json_encode( $commands, JSON_PRETTY_PRINT ) ) . '</pre></details></td></tr><tr><th scope="row">' . esc_html__( 'Slow commands', 'harborcache-object-cache-with-redis' ) . '</th><td><details><summary>' . esc_html__( 'Show', 'harborcache-object-cache-with-redis' ) . '</summary><pre>' . esc_html( wp_json_encode( $slowlog, JSON_PRETTY_PRINT ) ) . '</pre></details></td></tr></tbody></table></div>';
			} else {
				echo '<p class="description">' . esc_html__( 'Server statistics are available when the cache is ready.', 'harborcache-object-cache-with-redis' ) . '</p>';
			}
			echo '</section>';
			$runtime = self::status( true ); unset( $runtime['endpoint'] );
			$report_probe = is_array( $probe ) ? $probe : null;
			if ( is_array( $report_probe ) ) { unset( $report_probe['host'], $report_probe['detail'] ); }
			$report = array( 'runtime' => $runtime, 'options' => self::read( 'options' ), 'probe' => $report_probe, 'php' => PHP_VERSION, 'wordpress' => get_bloginfo( 'version' ) );
			echo '<section class="ch-panel"><h3>' . esc_html__( 'Report', 'harborcache-object-cache-with-redis' ) . '</h3><p>' . esc_html__( 'This report leaves out passwords, hosts, cached keys and values.', 'harborcache-object-cache-with-redis' ) . '</p><details><summary>' . esc_html__( 'Show raw report', 'harborcache-object-cache-with-redis' ) . '</summary><pre id="ch-diagnostics">' . esc_html( wp_json_encode( $report, JSON_PRETTY_PRINT ) ) . '</pre></details><button type="button" class="button" id="ch-copy">' . esc_html__( 'Copy report', 'harborcache-object-cache-with-redis' ) . '</button><p id="ch-feedback" role="status"></p></section>';
		}

		echo '</main><footer class="ch-footer">HarborCache ' . esc_html( HARBORCACHE_VERSION ) . '</footer></div>';
	}

	private static function scope_label( array $config ) {
		if ( 'all' === $config['network_flush'] ) {
			return is_multisite() ? __( 'all sites in this network', 'harborcache-object-cache-with-redis' ) : __( 'this site', 'harborcache-object-cache-with-redis' );
		}
		if ( 'global' === $config['network_flush'] ) {
			return __( 'global cache groups', 'harborcache-object-cache-with-redis' );
		}
		return __( 'this site', 'harborcache-object-cache-with-redis' );
	}

	private static function ttl_label( $seconds ) {
		$seconds = max( 1, (int) $seconds );
		if ( 0 === $seconds % DAY_IN_SECONDS ) {
			/* translators: %s: number of days. */
			return sprintf( _n( '%s day', '%s days', $seconds / DAY_IN_SECONDS, 'harborcache-object-cache-with-redis' ), number_format_i18n( $seconds / DAY_IN_SECONDS ) );
		}
		if ( 0 === $seconds % HOUR_IN_SECONDS ) {
			/* translators: %s: number of hours. */
			return sprintf( _n( '%s hour', '%s hours', $seconds / HOUR_IN_SECONDS, 'harborcache-object-cache-with-redis' ), number_format_i18n( $seconds / HOUR_IN_SECONDS ) );
		}
		/* translators: %s: number of seconds. */
		return sprintf( _n( '%s second', '%s seconds', $seconds, 'harborcache-object-cache-with-redis' ), number_format_i18n( $seconds ) );
	}

	private static function available_option( $key, $option ) {
		if ( 'client' === $key ) { return 'phpredis' === $option ? class_exists( '\Redis' ) : ( 'relay' !== $option || class_exists( '\Relay\Relay' ) ); }
		if ( 'serializer' === $key && 'igbinary' === $option ) { return function_exists( 'igbinary_serialize' ) && function_exists( 'igbinary_unserialize' ); }
		if ( 'compression' === $key && 'none' !== $option ) { return function_exists( $option . '_compress' ) && function_exists( 'lzf' === $option ? 'lzf_decompress' : $option . '_uncompress' ); }
		return true;
	}

	private static function connection_form( array $config, $probe = null ) {
		$draft = get_user_meta( get_current_user_id(), '_harborcache_draft', true );
		delete_user_meta( get_current_user_id(), '_harborcache_draft' );
		if ( is_array( $draft ) ) {
			foreach ( $draft as $key => $value ) {
				if ( 'sample_rate' === $key || 'retention' === $key ) {
					$config['analytics'][ $key ] = $value;
				} elseif ( array_key_exists( $key, $config ) ) {
					$config[ $key ] = $value;
				}
			}
		}
		$status = self::status();
		echo '<p>' . esc_html__( 'The connection is stored in a guarded PHP file in wp-content. Constants in wp-config.php take precedence. Save checks the new connection before it replaces the live settings.', 'harborcache-object-cache-with-redis' ) . '</p>';
		$config_file = Paths::content( 'harborcache-config.php' );
		$config_perms = is_readable( $config_file ) ? fileperms( $config_file ) : false;
		if ( false !== $config_perms && ( $config_perms & 0044 ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved connection file is readable by group or other users. Move the credentials to wp-config.php or fix wp-content permissions.', 'harborcache-object-cache-with-redis' ) . '</p></div>';
		}
		if ( ! $status['ready'] ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html( self::state_label( $status ) ) . '.</strong> ' . esc_html( self::state_explanation( $status ) ) . '</p></div>';
		}
		self::probe_section( $status, $probe );
		if ( defined( 'WP_REDIS_CLIENT' ) && ! defined( 'HARBORCACHE_CLIENT_FROM_CONFIG' ) ) {
			echo '<p class="description">' . esc_html__( 'The client is fixed by WP_REDIS_CLIENT in wp-config.php.', 'harborcache-object-cache-with-redis' ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ch-settings" id="ch-settings-form">';
		wp_nonce_field( 'harborcache_action' );
		echo '<input type="hidden" name="action" value="harborcache_action"><input type="hidden" name="operation" value="save">';

		echo '<section class="ch-settings-section" aria-labelledby="ch-settings-connection"><h3 id="ch-settings-connection">' . esc_html__( 'Connection', 'harborcache-object-cache-with-redis' ) . '</h3><div class="ch-form-grid">';
		echo '<label for="ch-client">' . esc_html__( 'Client', 'harborcache-object-cache-with-redis' ) . '<select name="client" id="ch-client">';
		foreach ( array( 'predis', 'phpredis', 'relay', 'credis' ) as $option ) {
			$available = self::available_option( 'client', $option );
			echo '<option value="' . esc_attr( $option ) . '" ' . selected( $config['client'], $option, false ) . ( $available || $config['client'] === $option ? '' : ' disabled' ) . '>' . esc_html( $option . ( $available ? '' : ': ' . __( 'extension unavailable', 'harborcache-object-cache-with-redis' ) ) ) . '</option>';
		}
		echo '</select></label>';
		$required = array(
			'host'     => __( 'Redis host or socket', 'harborcache-object-cache-with-redis' ),
			'port'     => __( 'Port', 'harborcache-object-cache-with-redis' ),
			'database' => __( 'Database', 'harborcache-object-cache-with-redis' ),
			'username' => __( 'ACL username', 'harborcache-object-cache-with-redis' ),
			'password' => __( 'Password (blank keeps current)', 'harborcache-object-cache-with-redis' ),
			'prefix'   => __( 'Installation prefix', 'harborcache-object-cache-with-redis' ),
		);
		foreach ( $required as $key => $label ) {
			$value = 'password' === $key ? '' : ( is_array( $config[ $key ] ) ? implode( ', ', $config[ $key ] ) : $config[ $key ] );
			echo '<label for="ch-' . esc_attr( $key ) . '">' . esc_html( $label ) . '<input id="ch-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="' . ( 'password' === $key ? 'password' : 'text' ) . '" value="' . esc_attr( (string) $value ) . '" autocomplete="' . ( 'password' === $key ? 'new-password' : 'off' ) . '"></label>';
		}
		echo '</div><label class="ch-check"><input type="checkbox" name="clear_password" value="1">' . esc_html__( 'Clear saved password', 'harborcache-object-cache-with-redis' ) . '</label></section>';

		echo '<details class="ch-settings-section ch-advanced"><summary>' . esc_html__( 'Advanced settings', 'harborcache-object-cache-with-redis' ) . '</summary><div class="ch-form-grid">';
		$advanced = array(
			'timeout'                => __( 'Connect timeout (seconds)', 'harborcache-object-cache-with-redis' ),
			'read_timeout'           => __( 'Read timeout (seconds)', 'harborcache-object-cache-with-redis' ),
			'maxttl'                 => __( 'Maximum TTL (seconds, 86400 = 1 day)', 'harborcache-object-cache-with-redis' ),
			'queryttl'               => __( 'Query TTL (seconds)', 'harborcache-object-cache-with-redis' ),
			'retry_interval'         => __( 'Retry interval (milliseconds)', 'harborcache-object-cache-with-redis' ),
			'retries'                => __( 'Safe read retries (0-5)', 'harborcache-object-cache-with-redis' ),
			'gc_budget_ms'           => __( 'Cleanup time budget (milliseconds)', 'harborcache-object-cache-with-redis' ),
			'gc_batch_size'          => __( 'Cleanup keys per batch (1-1000)', 'harborcache-object-cache-with-redis' ),
			'global_groups'          => __( 'Extra global groups (comma separated)', 'harborcache-object-cache-with-redis' ),
			'non_persistent_groups'  => __( 'Non-persistent groups (supports *)', 'harborcache-object-cache-with-redis' ),
			'non_prefetchable_groups' => __( 'Non-prefetchable groups', 'harborcache-object-cache-with-redis' ),
		);
		foreach ( $advanced as $key => $label ) {
			$value = is_array( $config[ $key ] ) ? implode( ', ', $config[ $key ] ) : $config[ $key ];
			echo '<label for="ch-' . esc_attr( $key ) . '">' . esc_html( $label ) . '<input id="ch-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="text" value="' . esc_attr( (string) $value ) . '" autocomplete="off"></label>';
		}
		foreach ( array( 'serializer' => array( 'php', 'igbinary' ), 'compression' => array( 'none', 'lzf', 'lz4', 'zstd' ), 'network_flush' => array( 'all', 'site', 'global' ), 'backoff' => array( 'none', 'constant', 'exponential', 'smart' ), 'group_flush' => array( 'atomic', 'scan', 'incremental', 'keys', 'full' ), 'pattern_flush' => array( 'scan', 'incremental', 'keys' ), 'failure_mode' => array( 'silent', 'strict', 'debug' ) ) as $key => $options ) {
			echo '<label for="ch-' . esc_attr( $key ) . '">' . esc_html( ucwords( str_replace( '_', ' ', $key ) ) ) . '<select name="' . esc_attr( $key ) . '" id="ch-' . esc_attr( $key ) . '">';
			foreach ( $options as $option ) {
				$available = self::available_option( $key, $option );
				echo '<option value="' . esc_attr( $option ) . '" ' . selected( $config[ $key ], $option, false ) . ( $available || $config[ $key ] === $option ? '' : ' disabled' ) . '>' . esc_html( $option . ( $available ? '' : ': ' . __( 'extension unavailable', 'harborcache-object-cache-with-redis' ) ) ) . '</option>';
			}
			echo '</select></label>';
		}
		echo '</div>';

		$checks = array( 'shared' => __( 'Redis is shared with other applications', 'harborcache-object-cache-with-redis' ), 'auto_update_dropin' => __( 'Automatically refresh HarborCache’s owned drop-in after upgrades', 'harborcache-object-cache-with-redis' ), 'query_maintenance' => __( 'Recycle query cache groups whose data changed (hourly)', 'harborcache-object-cache-with-redis' ), 'strict' => __( 'Protect this installation’s cache prefix ownership', 'harborcache-object-cache-with-redis' ), 'async_flush' => __( 'Reclaim invalidated entries in background batches', 'harborcache-object-cache-with-redis' ), 'persistent' => __( 'Reuse persistent connections where supported by the client', 'harborcache-object-cache-with-redis' ), 'split_alloptions' => __( 'Split autoloaded options (hash or Relay option strings)', 'harborcache-object-cache-with-redis' ), 'prefetch' => __( 'Enable registered key prefetching', 'harborcache-object-cache-with-redis' ), 'debug' => __( 'Enable debug mode', 'harborcache-object-cache-with-redis' ), 'save_commands' => __( 'Keep command names and timings for diagnostics', 'harborcache-object-cache-with-redis' ), 'analytics' => __( 'Collect local request analytics', 'harborcache-object-cache-with-redis' ) );
		$sections = array(
			__( 'Cache safety', 'harborcache-object-cache-with-redis' ) => array( 'shared', 'auto_update_dropin', 'strict' ),
			__( 'Performance and maintenance', 'harborcache-object-cache-with-redis' ) => array( 'persistent', 'split_alloptions', 'prefetch', 'async_flush', 'query_maintenance' ),
			__( 'Diagnostics and analytics', 'harborcache-object-cache-with-redis' ) => array( 'debug', 'save_commands', 'analytics' ),
		);
		foreach ( $sections as $heading => $keys ) {
			echo '<fieldset class="ch-settings-section"><legend>' . esc_html( $heading ) . '</legend><div class="ch-check-list">';
			foreach ( $keys as $key ) { $checked = 'analytics' === $key ? $config['analytics']['enabled'] : $config[ $key ]; echo '<label class="ch-check"><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( $checked, true, false ) . '>' . esc_html( $checks[ $key ] ) . '</label>'; }
			echo '</div></fieldset>';
		}
		echo '<fieldset class="ch-settings-section"><legend>' . esc_html__( 'Analytics sampling', 'harborcache-object-cache-with-redis' ) . '</legend><div class="ch-form-grid ch-measurement-fields"><label for="ch-sample-rate">' . esc_html__( 'Sample rate (%)', 'harborcache-object-cache-with-redis' ) . ' <input id="ch-sample-rate" name="sample_rate" type="number" min="0" max="100" value="' . esc_attr( (string) $config['analytics']['sample_rate'] ) . '"></label><label for="ch-retention">' . esc_html__( 'Retention (seconds)', 'harborcache-object-cache-with-redis' ) . ' <input id="ch-retention" name="retention" type="number" min="60" max="86400" value="' . esc_attr( (string) $config['analytics']['retention'] ) . '"></label></div></fieldset>';
		echo '</details></form>';

		echo '<div class="ch-actions ch-settings-actions"><button class="button button-primary" type="submit" form="ch-settings-form">' . esc_html__( 'Save and test', 'harborcache-object-cache-with-redis' ) . '</button><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ch-test-form" id="ch-test-form">';
		wp_nonce_field( 'harborcache_action' );
		echo '<input type="hidden" name="action" value="harborcache_action"><input type="hidden" name="operation" value="test-connection"><button class="button" type="submit">' . esc_html__( 'Test saved connection', 'harborcache-object-cache-with-redis' ) . '</button><span class="ch-test-status" id="ch-test-status" role="status" aria-live="polite"></span></form>';
		self::button( 'self-test', __( 'Run cache self-test', 'harborcache-object-cache-with-redis' ) );
		echo '</div>';
	}

	private static function analytics_controls( $window, array $rows ) {
		echo '<form method="get" class="ch-analytics-filter"><input type="hidden" name="page" value="harborcache"><input type="hidden" name="view" value="analytics"><label for="ch-window">' . esc_html__( 'Time window', 'harborcache-object-cache-with-redis' ) . '</label><select id="ch-window" name="window">';
		foreach ( array( 900 => __( '15 minutes', 'harborcache-object-cache-with-redis' ), 3600 => __( '1 hour', 'harborcache-object-cache-with-redis' ), 7200 => __( '2 hours', 'harborcache-object-cache-with-redis' ), 21600 => __( '6 hours', 'harborcache-object-cache-with-redis' ), 86400 => __( '24 hours', 'harborcache-object-cache-with-redis' ) ) as $seconds => $label ) { echo '<option value="' . esc_attr( (string) $seconds ) . '" ' . selected( $window, $seconds, false ) . '>' . esc_html( $label ) . '</option>'; }
		echo '</select><button class="button" type="submit">' . esc_html__( 'Show', 'harborcache-object-cache-with-redis' ) . '</button></form><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ch-action">';
		wp_nonce_field( 'harborcache_action' );
		echo '<input type="hidden" name="action" value="harborcache_action"><input type="hidden" name="operation" value="export-analytics"><input type="hidden" name="window" value="' . esc_attr( (string) $window ) . '"><button class="button" type="submit">' . esc_html__( 'Export samples (CSV)', 'harborcache-object-cache-with-redis' ) . '</button></form>';
		$summary = Analytics::summarize( $rows );
		if ( $rows ) {
			self::chart( array_slice( $rows, -100 ) );
			echo '<p>' . esc_html( sprintf( /* translators: 1: median time, 2: p95 time. */ __( 'Sampled request Redis time: median %1$s ms; 95th percentile %2$s ms.', 'harborcache-object-cache-with-redis' ), number_format_i18n( $summary['median_ms'], 3 ), number_format_i18n( $summary['p95_ms'], 3 ) ) ) . '</p><details class="ch-request-details"><summary>' . esc_html__( 'Five-minute summaries', 'harborcache-object-cache-with-redis' ) . '</summary><div class="ch-table-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'harborcache-object-cache-with-redis' ) . '</th><th>' . esc_html__( 'Samples', 'harborcache-object-cache-with-redis' ) . '</th><th>' . esc_html__( 'Hit ratio', 'harborcache-object-cache-with-redis' ) . '</th><th>' . esc_html__( 'Median ms', 'harborcache-object-cache-with-redis' ) . '</th><th>' . esc_html__( 'P95 ms', 'harborcache-object-cache-with-redis' ) . '</th></tr></thead><tbody>';
			foreach ( $summary['buckets'] as $bucket ) { echo '<tr><td>' . esc_html( wp_date( 'H:i', $bucket['timestamp'] ) ) . '</td><td>' . esc_html( (string) $bucket['samples'] ) . '</td><td>' . esc_html( (string) $bucket['ratio'] ) . '%</td><td>' . esc_html( (string) $bucket['median_ms'] ) . '</td><td>' . esc_html( (string) $bucket['p95_ms'] ) . '</td></tr>'; }
			echo '</tbody></table></div></details>';
		}
	}

	private static function group_probe_form( array $row ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="ch-action">'; wp_nonce_field( 'harborcache_action' );
		echo '<input type="hidden" name="action" value="harborcache_action"><input type="hidden" name="operation" value="inspect-group"><input type="hidden" name="scope" value="' . esc_attr( $row['scope'] ) . '"><input type="hidden" name="group" value="' . esc_attr( $row['group'] ) . '"><label><input type="checkbox" name="memory" value="1">' . esc_html__( 'Include memory', 'harborcache-object-cache-with-redis' ) . '</label> <button class="button" type="submit">' . esc_html__( 'Inspect group', 'harborcache-object-cache-with-redis' ) . '</button></form>';
	}

	private static function probe_controls() {
		$config = Config::load();
		echo '<section class="ch-panel"><h3>' . esc_html__( 'Connection diagnostics', 'harborcache-object-cache-with-redis' ) . '</h3><p>' . esc_html__( 'Run checks on demand. Group inspection stops at 500 keys, 20 scan pages or 200 ms; results after that point are partial, not totals.', 'harborcache-object-cache-with-redis' ) . '</p><div class="ch-actions">';
		self::button( 'inspect-nodes', __( 'Test Redis nodes', 'harborcache-object-cache-with-redis' ) );
		if ( 'relay' === $config['client'] ) {
			self::button( 'inspect-relay', __( 'Inspect Relay adaptive cache', 'harborcache-object-cache-with-redis' ) );
		}
		echo '</div>'; self::probe_result( 'inspect-nodes' ); self::probe_result( 'inspect-relay' ); echo '</section>';
	}

	private static function probe_result( $operation ) {
		$probe = get_user_meta( get_current_user_id(), '_harborcache_probe', true );
		if ( is_array( $probe ) && $operation === ( $probe['operation'] ?? '' ) && time() - ( $probe['created'] ?? 0 ) < 300 ) { echo '<pre class="ch-probe-result">' . esc_html( wp_json_encode( $probe['data'], JSON_PRETTY_PRINT ) ) . '</pre>'; }
	}
}
