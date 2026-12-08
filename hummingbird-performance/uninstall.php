<?php
/**
 * Uninstall file.
 *
 * @package Hummingbird
 */

use Hummingbird\Core\Filesystem;
use Hummingbird\Core\Logger;
use Hummingbird\Core\Settings;

// If uninstall not called from WordPress exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit();
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	include_once ABSPATH . 'wp-admin/includes/plugin.php';
}

if ( class_exists( 'Hummingbird\\WP_Hummingbird' ) ) {
	return;
}

if ( ! class_exists( 'Hummingbird\\Core\\Settings' ) ) {
	/* @noinspection PhpIncludeInspection */
	include_once plugin_dir_path( __FILE__ ) . '/core/class-settings.php';
}

$settings        = Settings::get_settings( 'settings', 'wphb_settings' );
$remove_settings = ! empty( $settings['remove_settings'] );
$remove_data     = ! empty( $settings['remove_data'] );

if ( ! $remove_settings && ! $remove_data ) {
	return;
}

if ( ! class_exists( 'Hummingbird\\Core\\Filesystem' ) ) {
	/* @noinspection PhpIncludeInspection */
	include_once plugin_dir_path( __FILE__ ) . '/core/class-filesystem.php';
}

$fs = Filesystem::instance();

// Settings and flags. Every site keeps its own copy in wp_options; a network also has one in wp_sitemeta.
$settings_options = array(
	'wphb-caching-api-checked',
	'wphb-cloudflare-dash-notice',
	'wphb-deleted-hub-config-ids',
	'wphb-pending-hub-config-edits',
	'wphb-dismissed-notices',
	'wphb-free-install-date',
	'wphb-gzip-api-checked',
	'wphb_hide_ao_menu_status_animation',
	'wphb-hide-tutorials',
	'wphb-minification-files-scanned',
	'wphb-minification-show-advanced_modal',
	'wphb-minification-show-config_modal',
	'wphb-minify-server-errors',
	'wphb-notice-cache-cleaned-show',
	'wphb-notice-cache-global-cleared-show',
	'wphb-notice-connect-for-site-monitoring-show',
	'wphb-notice-free-deactivated-dismissed',
	'wphb-notice-free-deactivated-show',
	'wphb-notice-free-rated-show',
	'wphb-notice-free-rated-later_date',
	'wphb-notice-http2-info-show',
	'wphb-notice-minification-optimized-show',
	'wphb-notice-uptime-info-show',
	'wphb-preset_configs',
	'wphb_process_queue',
	'wphb-quick-setup',
	'wphb_run_onboarding',
	'wphb_scripts_collection',
	'wphb_settings',
	'wphb_page_cache_pages_cached',
	'wphb_show_connected_modal',
	'wphb-stop-report',
	'wphb_styles_collection',
	'wphb_version',
	'wphb_safe_mode_status',
	'wphb_safe_mode_settings',
	'wphb_safe_mode_intro_pending',
	'wphb_react_dismissed_inline_warnings',
	'wphb-notice-legacy-critical-css-show',
	'wphb-notice-free-rated-clock',
	'wphb-track-plugin-activation',
	'wphb_activation_redirect',
	'wphb_do_minification_upgrade',
	'wphb_show_upgrade_summary',
	'wphb-minification-scan-step',
	'wphb_local_minify_key',
);

// Reports, logs and queues. Written with update_option(), so they exist per site too.
$data_options = array(
	'wphb-caching-data',
	'wphb-gzip-data',
	'wphb_compression_type',
	'wphb_plugin_timestamps',
	'wphb-last-report',
	'wphb-notice-free-rated-last-score',
	'wphb_activity_log',
	'wphb_cs_process_queue',
	'wphb_critical_css_log',
	'wphb-minification-errors',
	'wpmudev_analytics_hummingbird_json_data',
);

// set_transient(): one row per site.
$data_transients = array(
	'wphb-processing',
	'wphb-minify-server-errors',
	'wphb-cs-processing',
	'wphb-minification-files-scanning',
	'wphb-doing-report',
	'wphb-last-report-time',
	'wphb-separate-comments',
	'wphb_infinite_loop_warning',
);

// set_site_transient(): one row per network (kept in wp_options on a single site).
$data_site_transients = array(
	'wphb-fast-cgi-enabled',
	'wphb_hosting_info',
	'wphb-uptime-remotely-enabled',
	'wphb-uptime-last-report',
	'wphb_cache_preload_process_lock',
	'wphb_cron_limit',
	'wphb_hc_site_syncing',
);


// Every cron hook the plugin schedules, plus two from older versions. wp_unschedule_hook() drops all of a hook's
// events whatever their arguments. The per-site health checks of both background processes are in the site clean-up.
$cron_hooks = array(
	'wphb_performance_report',
	'wphb_uptime_report',
	'wphb_database_report',
	'wphb_clear_logs',
	'wphb_get_delay_js_exclusion',
	'wphb_minify_clear_files',
	'wphb_minify_process_queue',
	'wphb_cs_process_queue_cron',
	'wphb_cs_ping_queue_cron',
	'wphb_hummingbird_cleanup',
	'wphb_load_exclusion_list_schedule_single_event',
	'wphb_ao_scan_files_process_cron',
	'wphb_cache_preload_cron',
	'wphb_database_cleanup',
);

/**
 * Remove everything the current site stores in its own wp_options table.
 */
$wphb_clean_site = static function () use ( $remove_settings, $remove_data, $settings_options, $data_options, $data_transients, $cron_hooks, $fs ) {
	// Both background processes (HB_Background_Process) are named per site on a network.
	$site_suffix = is_multisite() ? '_' . get_current_blog_id() : '';
	$processes   = array( 'wphb_cache_preload' . $site_suffix, 'wphb_ao_scan_files_process' . $site_suffix );

	if ( $remove_settings ) {
		foreach ( $settings_options as $option ) {
			delete_option( $option );
		}

		// Safe Mode keeps its pending changes in a transient until they are published or discarded.
		delete_transient( 'wphb_safe_mode_additional_settings' );
	}

	if ( $remove_data ) {
		foreach ( $data_options as $option ) {
			delete_option( $option );
		}

		foreach ( $data_transients as $transient ) {
			delete_transient( $transient );
		}

		// The CDN module caches one transient per stylesheet version (wphb_cdn_css_<hash>); sweep them by prefix.
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_wphb_cdn_css_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wphb_cdn_css_' ) . '%'
			)
		);

		// Each process keeps _queue, _active_instance, _process_id, _status (never cleared by the plugin) and _revival_count.
		foreach ( $processes as $process ) {
			foreach ( array( '_queue', '_active_instance', '_process_id', '_status', '_revival_count' ) as $suffix ) {
				delete_option( $process . $suffix );
				if ( is_multisite() ) {
					delete_site_option( $process . $suffix );
				}
			}
			delete_site_transient( $process . '_last_run' );
		}

		if ( ! is_wp_error( $fs->status ) ) {
			$fs->purge_ao_cache();
		}
	}

	foreach ( $cron_hooks as $hook ) {
		wp_unschedule_hook( $hook );
	}
	foreach ( $processes as $process ) {
		wp_unschedule_hook( $process . '_cron' );
	}
};

if ( is_multisite() && ! wp_is_large_network() ) {
	// Not `$blog_id`: at file scope that is WordPress' own global, and switch_to_blog() would see the site as current.
	$wphb_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $wphb_site_ids as $wphb_site_id ) {
		switch_to_blog( $wphb_site_id );
		$wphb_clean_site();
		restore_current_blog();
	}
} else {
	$wphb_clean_site();
}

// Network-wide rows: wp_sitemeta (the site loop above already covered wp_options on a single site) and user meta.
if ( $remove_settings ) {
	if ( is_multisite() ) {
		foreach ( $settings_options as $option ) {
			delete_site_option( $option );
		}
	}

	// The AO scan completion notice flag is a site transient.
	delete_site_transient( 'wphb-notice-ao-scan-completion-show' );

	// The dismissed React notices are also recorded per user. wp_usermeta is network-wide, so one call clears them all.
	delete_metadata( 'user', 0, 'wphb-dismissed-notices', '', true );

	// Per-notice dismissals written by Notices::dismiss_notice(): the 3.x ids and the Safe Mode banner.
	foreach ( array( 'upgrade-to-pro', 'plugin-compat', 'safe-mode-active' ) as $notice ) {
		delete_metadata( 'user', 0, 'wphb-' . $notice . '-dismissed', '', true );
	}
}

if ( $remove_data ) {
	if ( is_multisite() ) {
		foreach ( $data_options as $option ) {
			delete_site_option( $option );
		}
	}

	foreach ( $data_site_transients as $transient ) {
		delete_site_transient( $transient );
	}

	if ( ! is_wp_error( $fs->status ) ) {
		$fs->clean_up();
		$fs->purge_manual_critical_css();
	}

	if ( ! class_exists( 'Hummingbird\\Core\\Logger' ) ) {
		/* @noinspection PhpIncludeInspection */
		include_once plugin_dir_path( __FILE__ ) . '/core/class-logger.php';
	}
	Logger::cleanup();
}
