<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Uninstall clean-up – called by Freemius after the plugin is deleted (bexp_fs()->add_action('after_uninstall'), main file).
 * There is no uninstall.php: Freemius needs its own uninstall hook (it reports the uninstall, then fires after_uninstall).
 * Data is removed only when "Delete all data on uninstall" is ticked in the settings.
 *
 * Everything the plugin stores (tools/test-uninstall.php checks the list):
 * - posts of the plugin's types (estates, buildings, floors, units, finish standards, sellers) with their meta;
 * - the price history table {prefix}bexp_price_history;
 * - options: bexp_settings, bexp_db_version, bexp_counts_version, bexp_first_version, bexp_start_redirect, bexp_contact_checked,
 *   bexp_consents,
 *   bexp_sync_report_<run>, bexp_import_run_<user> (+ _lock);
 * - transients bexp_* (availability counts, cached HTML, import steps, notices);
 * - user meta bexp_whatsnew_seen; attachment meta _bexp_vox_src (the files themselves stay in the media library);
 * Freemius removes its own data (fs_* options) itself.
 */
final class Uninstall
{
    const OPTIONS = array('bexp_settings', 'bexp_db_version', 'bexp_counts_version', 'bexp_start_redirect', 'bexp_first_version', 'bexp_consents', 'bexp_contact_checked');

    public static function run(): void
    {
        $settings = get_option('bexp_settings', array());
        if (empty($settings['delete_data'])) {
            return;
        }
        global $wpdb;

        // Every status: "any" skips the trash and auto-drafts.
        $posts = get_posts(array(
            'post_type'      => array('bexp_estate', 'bexp_building', 'bexp_floor', 'bexp_unit', 'bexp_standard', 'bexp_seller'),
            'post_status'    => array_keys(get_post_stati()),
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ));
        foreach ($posts as $post_id) {
            wp_delete_post($post_id, true);
        }

        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}bexp_price_history"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange

        delete_metadata('user', 0, 'bexp_whatsnew_seen', '', true);

        foreach (self::OPTIONS as $option) {
            delete_option($option);
        }
        // Per-run / per-user options: import runs and their locks.
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'bexp\\_import\\_run\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_bexp\\_%' OR option_name LIKE '\\_transient\\_timeout\\_bexp\\_%'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        
    }

    
}
