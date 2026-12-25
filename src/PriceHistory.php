<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * History of a unit's price, area and status.
 * Collects meta changes during the request and at the end adds one row per unit –
 * only when the state differs from the last entry. A unit without a price and without history gets no entry
 * (the history starts with the first price). The history stays after the unit is deleted.
 */
final class PriceHistory
{
    const TRACKED = array('bexp_price', 'bexp_price_promo', 'bexp_area', 'bexp_status');

    /**
     * Changing the currency in the settings changes the meaning of all prices – we add an entry for every unit.
     */
    public static function record_all(): void
    {
        $history = new self();
        foreach (get_posts(array('post_type' => PostTypes::UNIT, 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids')) as $unit_id) {
            $history->dirty[(int) $unit_id] = true;
        }
        $history->record();
    }

    private $dirty = array();

    /** Source of changes in this request: '' = admin, 'import'; ref = run ID. */
    private static $source = '';
    private static $ref    = '';

    /**
     * Set by the import before saving – history entries written at "shutdown" get this source.
     */
    public static function context(string $source, string $ref = ''): void
    {
        self::$source = sanitize_key($source);
        self::$ref    = substr(sanitize_text_field($ref), 0, 64);
    }

    /** Source name for display ('' = none – change in the admin). */
    public static function source_label(string $source): string
    {
        $labels = array(
            'import'     => __('Import from a file', 'building-explorer'),
            self::MANUAL => __('Added manually', 'building-explorer'),
        );
        
        return $labels[$source] ?? '';
    }

    /** Source of entries added by hand in the "Price history" box (they can be removed there). */
    const MANUAL = 'manual';

    /**
     * Adds an entry by hand (e.g. prices from before the plugin): date (Y-m-d, site time zone, not in the future),
     * price > 0, area / status optional (empty = the unit's current ones). Returns the entry ID or an error.
     *
     * @return int|\WP_Error
     */
    public static function add_manual(int $unit_id, string $date, $price, $area = '', string $status = '')
    {
        global $wpdb;
        if (get_post_type($unit_id) !== PostTypes::UNIT) {
            return new \WP_Error('bexp_history_unit', __('Unit not found.', 'building-explorer'));
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, wp_timezone());
        if (!$day || $day->format('Y-m-d') !== $date || (int) $day->format('Y') < 1990) {
            return new \WP_Error('bexp_history_date', __('Enter a valid date.', 'building-explorer'));
        }
        if ($day->format('Y-m-d') > wp_date('Y-m-d')) {
            return new \WP_Error('bexp_history_future', __('The date cannot be in the future.', 'building-explorer'));
        }
        $price = is_numeric($price) ? round((float) $price, 2) : 0.0;
        if ($price <= 0) {
            return new \WP_Error('bexp_history_price', __('Enter a price greater than zero.', 'building-explorer'));
        }
        if ($area === '' || $area === null) {
            $area = get_post_meta($unit_id, 'bexp_area', true);
        }
        $area = is_numeric($area) && (float) $area > 0 ? round((float) $area, 2) : null;
        if ($status === '' || !isset(Statuses::all()[$status])) {
            $status = (string) get_post_meta($unit_id, 'bexp_status', true);
        }
        // Noon of that day in the site time zone – the entry lands on the same date in every view.
        $at = $day->setTime(12, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $wpdb->insert(self::table(), array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table
            'unit_id'    => $unit_id,
            'price'      => $price,
            'area'       => $area,
            'price_m2'   => $area ? round($price / $area, 2) : null,
            'status'     => $status,
            'currency'   => Currencies::current(),
            'user_id'    => get_current_user_id(),
            'source'     => self::MANUAL,
            'ref'        => '',
            'changed_at' => $at,
        ));
        return (int) $wpdb->insert_id;
    }

    /** Removes an entry added by hand (other entries stay – they are the record of real changes). */
    public static function delete_manual(int $entry_id, int $unit_id): bool
    {
        global $wpdb;
        return (bool) $wpdb->delete(self::table(), array('id' => $entry_id, 'unit_id' => $unit_id, 'source' => self::MANUAL)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'bexp_price_history';
    }

    public function hooks(): void
    {
        add_action('added_post_meta', array($this, 'mark'), 10, 3);
        add_action('updated_post_meta', array($this, 'mark'), 10, 3);
        add_action('deleted_post_meta', array($this, 'mark_deleted'), 10, 3);
        add_action('shutdown', array($this, 'record'));
        add_action('deleted_post', array($this, 'purge'), 10, 2);
    }

    /** A unit deleted for good takes its history with it (no orphaned rows). */
    public function purge(int $post_id, $post = null): void
    {
        global $wpdb;
        if ($post instanceof \WP_Post && $post->post_type !== PostTypes::UNIT) {
            return;
        }
        unset($this->dirty[$post_id]);
        $wpdb->delete(self::table(), array('unit_id' => $post_id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table
    }

    public function mark($meta_id, $post_id, $meta_key): void
    {
        if (in_array($meta_key, self::TRACKED, true) && get_post_type($post_id) === PostTypes::UNIT) {
            $this->dirty[(int) $post_id] = true;
        }
    }

    public function mark_deleted($meta_ids, $post_id, $meta_key): void
    {
        $this->mark(0, $post_id, $meta_key);
    }

    public function record(): void
    {
        global $wpdb;

        foreach (array_keys($this->dirty) as $unit_id) {
            // Unit deleted in this request (deleting meta marks it too) – we do not add an empty entry.
            if (get_post_type($unit_id) !== PostTypes::UNIT) {
                continue;
            }
            // Current price (with promotion) – the one the customer saw (price transparency).
            $current = UnitData::current_price($unit_id);
            $price   = $current === null ? '' : $current;
            $area   = get_post_meta($unit_id, 'bexp_area', true);
            $row    = array(
                'price'    => $price === '' ? null : round((float) $price, 2),
                'area'     => $area === '' ? null : round((float) $area, 2),
                'price_m2' => ($price !== '' && (float) $area > 0) ? round((float) $price / (float) $area, 2) : null,
                'status'   => (string) get_post_meta($unit_id, 'bexp_status', true),
                'currency' => Currencies::current(),
            );

            $last = self::latest($unit_id);
            // No price yet and no history – nothing to record (user 2026-12-09: a new unit got an empty "— — —" row).
            // Once the unit had a price, removing it is a change and is recorded.
            if (!$last && $row['price'] === null) {
                continue;
            }
            if ($last && self::same($last, $row)) {
                continue;
            }

            $wpdb->insert(self::table(), array_merge($row, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table
                'unit_id'    => $unit_id,
                'user_id'    => get_current_user_id(),
                'source'     => self::$source,
                'ref'        => self::$ref,
                'changed_at' => current_time('mysql', true),
            )));
        }

        $this->dirty = array();
    }

    public static function latest(int $unit_id): ?array
    {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE unit_id = %d ORDER BY changed_at DESC, id DESC LIMIT 1', $table, $unit_id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table, always fresh (compared on save)
        return $row ?: null;
    }

    /**
     * Price changes for the site (newest first). Only entries with a price; one per day (the last price of that day –
     * the window shows dates only); a day with the same price and currency as the one before (e.g. only the status
     * changed) skipped. Amounts in the currency recorded with the entry. [['date' => text, 'price' => text, 'priceM2' => text], …]
     */
    public static function public_rows(int $unit_id, int $limit = 200): array
    {
        $days = array();
        foreach (array_reverse(self::for_unit($unit_id, $limit)) as $row) { // oldest first
            if ($row['price'] !== null) {
                $days[wp_date('Y-m-d', strtotime($row['changed_at'] . ' UTC'))] = $row; // a later entry of the day wins
            }
        }
        $out  = array();
        $last = null;
        foreach ($days as $row) {
            $currency = $row['currency'] ?: null;
            $key      = round((float) $row['price'], 2) . '|' . $currency;
            if ($key === $last) {
                continue;
            }
            $last  = $key;
            $out[] = array(
                'date'    => wp_date(get_option('date_format'), strtotime($row['changed_at'] . ' UTC')),
                'price'   => Format::price((float) $row['price'], 0, $currency),
                'priceM2' => $row['price_m2'] !== null ? Format::price((float) $row['price_m2'], 2, $currency) : '', // full value (user 2026-12-09)
            );
        }
        return array_reverse($out);
    }

    public static function for_unit(int $unit_id, int $limit = 50): array
    {
        global $wpdb;
        $table = self::table();
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE unit_id = %d ORDER BY changed_at DESC, id DESC LIMIT %d', $table, $unit_id, $limit), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin's own price history table
    }

    private static function same(array $last, array $row): bool
    {
        foreach (array('price', 'area', 'price_m2') as $key) {
            $a = $last[$key] === null ? null : round((float) $last[$key], 2);
            if ($a !== $row[$key]) {
                return false;
            }
        }
        return $last['status'] === $row['status'] && $last['currency'] === $row['currency'];
    }
}
