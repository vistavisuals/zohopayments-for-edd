<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (!function_exists('zoho_edd_purge_site')) {
    function zoho_edd_purge_site(): void {
        global $wpdb;

        delete_option('zoho_edd_oauth_tokens');
        delete_option('zoho_edd_tlock');

        $zoho_edd_owned_keys = [
            'zoho_payments_edition',
            'zoho_payments_sandbox_mode',
            'zoho_payments_account_id',
            'zoho_payments_client_id',
            'zoho_payments_client_secret',
            'zoho_payments_api_key',
            'zoho_payments_webhook_secret',
        ];

        $zoho_edd_settings = get_option('edd_settings', []);
        if (is_array($zoho_edd_settings)) {
            $zoho_edd_changed = false;
            foreach ($zoho_edd_owned_keys as $zoho_edd_key) {
                if (array_key_exists($zoho_edd_key, $zoho_edd_settings)) {
                    unset($zoho_edd_settings[$zoho_edd_key]);
                    $zoho_edd_changed = true;
                }
            }
            if (isset($zoho_edd_settings['gateways']) && is_array($zoho_edd_settings['gateways']) && array_key_exists('zoho_payments', $zoho_edd_settings['gateways'])) {
                unset($zoho_edd_settings['gateways']['zoho_payments']);
                $zoho_edd_changed = true;
            }
            if ($zoho_edd_changed) {
                update_option('edd_settings', $zoho_edd_settings);
            }
        }

        // Remove only this plugin's OAuth state transients via prepared LIKE query and delete_transient()
        // so persistent object caches remain consistent without flushing the entire cluster cache.
        $zoho_edd_state_like         = $wpdb->esc_like('_transient_zoho_edd_oauth_state_') . '%';
        $zoho_edd_state_timeout_like = $wpdb->esc_like('_transient_timeout_zoho_edd_oauth_state_') . '%';
        $zoho_edd_lock_like          = $wpdb->esc_like('zoho_edd_wlock_') . '%';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup of dynamic transient keys.
        $zoho_edd_state_rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                $zoho_edd_state_like,
                $zoho_edd_state_timeout_like
            )
        );
        if (is_array($zoho_edd_state_rows)) {
            $zoho_edd_seen_transients = [];
            foreach ($zoho_edd_state_rows as $zoho_edd_option_name) {
                $zoho_edd_name = (string) $zoho_edd_option_name;
                if (strpos($zoho_edd_name, '_transient_timeout_') === 0) {
                    $zoho_edd_transient = substr($zoho_edd_name, strlen('_transient_timeout_'));
                } else {
                    $zoho_edd_transient = substr($zoho_edd_name, strlen('_transient_'));
                }
                if ($zoho_edd_transient !== '' && !isset($zoho_edd_seen_transients[$zoho_edd_transient])) {
                    $zoho_edd_seen_transients[$zoho_edd_transient] = true;
                    delete_transient($zoho_edd_transient);
                }
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin uninstall cleanup of transient webhook lock options.
        $zoho_edd_lock_rows = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $zoho_edd_lock_like
            )
        );
        if (is_array($zoho_edd_lock_rows)) {
            foreach ($zoho_edd_lock_rows as $zoho_edd_lock_name) {
                delete_option((string) $zoho_edd_lock_name);
            }
        }
    }
}

if (is_multisite()) {
    $zoho_edd_site_ids = get_sites(['fields' => 'ids', 'number' => 0]);
    foreach ($zoho_edd_site_ids as $zoho_edd_blog_id) {
        switch_to_blog((int) $zoho_edd_blog_id);
        zoho_edd_purge_site();
        restore_current_blog();
    }
} else {
    zoho_edd_purge_site();
}
