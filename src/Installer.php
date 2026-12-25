<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Activation, deactivation and database migrations.
 */
final class Installer
{
    const DB_VERSION = '4'; // 4: estates / buildings without pages – rebuild the URL rules
    const DB_VERSION_OPTION = 'bexp_db_version';

    public static function activate(): void
    {
        // First install (before create_tables) – "What's new" is shown only after later updates.
        if (get_option(self::DB_VERSION_OPTION) === false) {
            add_option(Admin\WhatsNew::FIRST, BEXP_VERSION, '', false);
        }

        self::create_tables();

        // Default settings saved in the site language (URL slugs do not change when the language changes). The contact mode
        // and text are not saved: Settings::get() picks them by Contact Form 7 (none = a ready contact text with the site
        // e-mail) until the owner saves the settings.
        if (get_option(Settings::OPTION) === false) {
            add_option(Settings::OPTION, array_diff_key(Settings::defaults(), array_flip(array('contact_mode', 'contact_text'))));
        }

        // One-time redirect to the "Get started" screen (Admin\Wizard::maybe_redirect – only when there are no buildings yet).
        update_option(Admin\Wizard::REDIRECT, 1, false);

        (new PostTypes())->register();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        
        flush_rewrite_rules();
    }

    public static function maybe_upgrade(): void
    {
        if (get_option(self::DB_VERSION_OPTION) !== self::DB_VERSION) {
            self::create_tables();
            delete_option('rewrite_rules'); // WP rebuilds them (e.g. without /osiedle/ and /budynek/)
        }
    }

    private static function create_tables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table   = PriceHistory::table();
        $charset = $wpdb->get_charset_collate();

        // History of a unit's price / area / status (basis for price transparency).
        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            unit_id bigint(20) unsigned NOT NULL,
            price decimal(14,2) NULL,
            area decimal(10,2) NULL,
            price_m2 decimal(14,2) NULL,
            currency char(3) NOT NULL DEFAULT '',
            status varchar(32) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT '',
            ref varchar(64) NOT NULL DEFAULT '',
            changed_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY unit_changed (unit_id, changed_at)
        ) {$charset};");

        // v3: source (''/import…) + ref (run ID) – where the change came from.
        // v2: currency column – older entries were in the currency from the settings.
        $wpdb->query($wpdb->prepare("UPDATE %i SET currency = %s WHERE currency = ''", $table, Currencies::current())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table, one-time upgrade

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }
}
