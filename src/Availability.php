<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Unit counters ("X of Y left") for an estate / building / floor.
 * Cached in versioned transients – every unit change bumps the version.
 */
final class Availability
{
    const VERSION_OPTION = 'bexp_counts_version';

    public function hooks(): void
    {
        add_action('save_post_' . PostTypes::UNIT, array(__CLASS__, 'flush'));
        add_action('save_post_' . PostTypes::FLOOR, array(__CLASS__, 'flush'));
        add_action('save_post_' . PostTypes::BUILDING, array(__CLASS__, 'flush'));
        add_action('save_post_' . PostTypes::ESTATE, array(__CLASS__, 'flush'));
        add_action('transition_post_status', array($this, 'flush_on_transition'), 10, 3);
        add_action('deleted_post', array($this, 'flush_on_delete'), 10, 2);
        add_action('updated_post_meta', array($this, 'flush_on_meta'), 10, 3);
        add_action('added_post_meta', array($this, 'flush_on_meta'), 10, 3);
        add_action('deleted_post_meta', array($this, 'flush_on_meta_delete'), 10, 3);
        // Settings change the cached HTML key by themselves – here only cleanup of old entries.
        add_action('update_option_' . Settings::OPTION, array(Frontend\RenderCache::class, 'purge'));
    }

    /** Publishing / unpublishing (also scheduled – without save_post). */
    public function flush_on_transition(string $new, string $old, $post): void
    {
        if ($new !== $old && $post && in_array($post->post_type, PostTypes::all(), true)) {
            self::flush();
        }
    }

    /** Bulk save (import): counters invalidated once, at the end – see pause(). */
    private static $paused = false;
    private static $pending = false;

    public static function pause(bool $paused): void
    {
        self::$paused = $paused;
        if (!$paused && self::$pending) {
            self::$pending = false;
            self::flush();
        }
    }

    public static function flush(): void
    {
        if (self::$paused) {
            self::$pending = true;
            return;
        }
        update_option(self::VERSION_OPTION, (int) get_option(self::VERSION_OPTION, 0) + 1, false);
        // Old cached HTML (RenderCache) – once per request, at the end (saving a unit = a dozen fields).
        if (!has_action('shutdown', array(Frontend\RenderCache::class, 'purge'))) {
            add_action('shutdown', array(Frontend\RenderCache::class, 'purge'));
        }
    }

    public function flush_on_delete(int $post_id, $post): void
    {
        if ($post && in_array($post->post_type, PostTypes::all(), true)) {
            self::flush();
        }
    }

    /**
     * Any plugin field (price, status, outline, plan…) changed outside a post save – e.g. import, REST.
     */
    public function flush_on_meta($meta_id, $post_id, $meta_key): void
    {
        $meta_key = (string) $meta_key;
        if ((strpos($meta_key, 'bexp_') === 0 || strpos($meta_key, '_bexp_') === 0) && in_array(get_post_type((int) $post_id), PostTypes::all(), true)) {
            self::flush();
        }
    }

    /** deleted_post_meta: $meta_ids to tablica. */
    public function flush_on_meta_delete($meta_ids, $post_id, $meta_key): void
    {
        $this->flush_on_meta(0, $post_id, $meta_key);
    }

    /**
     * @return array{total:int, available:int, by_status:array<string,int>}
     */
    public static function counts(int $parent_id): array
    {
        $key    = 'bexp_counts_m' . (int) get_option(self::VERSION_OPTION, 0) . '_' . $parent_id;
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }

        // Main units (apartments, commercial…) and accessory units (garages, parking spaces, storage) counted apart:
        // a buyer reads "available 20 of 32" as apartments – 24 garages on level -1 made it "39 of 64".
        // Accessory units count only where there are no main units (a garage level, an outdoor car park).
        $empty    = array('total' => 0, 'available' => 0, 'by_status' => array());
        $parts    = array('main' => $empty, 'accessory' => $empty);
        $statuses = Statuses::all();
        $extra    = UnitTypes::accessory_types();

        foreach (self::unit_ids($parent_id) as $unit_id) {
            $status_key = (string) get_post_meta($unit_id, 'bexp_status', true);
            $status_key = isset($statuses[$status_key]) ? $status_key : Statuses::DEFAULT;
            $status     = $statuses[$status_key];

            if (empty($status['public'])) {
                continue;
            }
            $part = in_array(UnitTypes::of($unit_id), $extra, true) ? 'accessory' : 'main';
            $parts[$part]['total']++;
            $parts[$part]['by_status'][$status_key] = ($parts[$part]['by_status'][$status_key] ?? 0) + 1;
            if (!empty($status['available'])) {
                $parts[$part]['available']++;
            }
        }
        $counts = $parts['main']['total'] > 0 ? $parts['main'] : $parts['accessory'];

        set_transient($key, $counts, DAY_IN_SECONDS);
        return $counts;
    }

    /**
     * Published units in the item's subtree (down to 3 levels).
     */
    private static function unit_ids(int $parent_id): array
    {
        $units   = array();
        $parents = array($parent_id);

        for ($depth = 0; $depth < 3 && $parents; $depth++) {
            $children = get_posts(array(
                'post_type'       => PostTypes::all(),
                'post_parent__in' => $parents,
                'post_status'     => 'publish',
                'posts_per_page'  => -1,
                'no_found_rows'   => true,
            ));

            $parents = array();
            foreach ($children as $child) {
                if ($child->post_type === PostTypes::UNIT) {
                    $units[] = $child->ID;
                } else {
                    $parents[] = $child->ID;
                }
            }
        }

        return $units;
    }
}
