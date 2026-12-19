<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!function_exists('zpwc_purge_site')) {
    function zpwc_purge_site(): void {
        global $wpdb;

        delete_option('woocommerce_zoho_payments_settings');

        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook('zpwc_refresh_token');
            wp_clear_scheduled_hook('zpwc_hourly_token_refresh');
        }

        $prefix        = $wpdb->esc_like('zpwc_') . '%';
        $transient     = $wpdb->esc_like('_transient_zpwc_') . '%';
        $transient_ttl = $wpdb->esc_like('_transient_timeout_zpwc_') . '%';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup scoped exclusively to plugin-owned options.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
                $prefix,
                $transient,
                $transient_ttl
            )
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup scoped exclusively to plugin-owned user meta.
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
                $prefix
            )
        );
    }
}

zpwc_purge_site();

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids']) as $zpwc_blog_id) {
        switch_to_blog((int)$zpwc_blog_id);
        zpwc_purge_site();
        restore_current_blog();
    }

    global $wpdb;
    $zpwc_site_prefix        = $wpdb->esc_like('zpwc_') . '%';
    $zpwc_site_transient     = $wpdb->esc_like('_site_transient_zpwc_') . '%';
    $zpwc_site_transient_ttl = $wpdb->esc_like('_site_transient_timeout_zpwc_') . '%';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup scoped exclusively to plugin-owned network meta.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s",
            $zpwc_site_prefix,
            $zpwc_site_transient,
            $zpwc_site_transient_ttl
        )
    );
}
