<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Building storeys: number above ground (with the ground floor) and below ground -> list of levels
 * (…, -1, 0 = ground floor, 1, 2, …) to choose from when editing a floor.
 */
final class Levels
{
    public static function label(int $level): string
    {
        if ($level === 0) {
            return __('Ground floor', 'building-explorer');
        }
        if ($level < 0) {
            /* translators: %d: underground level number, e.g. -1 */
            return sprintf(__('Level %d', 'building-explorer'), $level);
        }
        /* translators: %d: floor number above ground floor */
        return sprintf(__('Floor %d', 'building-explorer'), $level);
    }

    /**
     * Existing floors of the building: [level => WP_Post].
     */
    /** Floor of the building at the given level – existing or new ("Floor 3", no plan image). 0 = error. */
    public static function ensure_floor(int $building, int $level): int
    {
        $floors = self::floors($building);
        if (isset($floors[$level])) {
            return (int) $floors[$level]->ID;
        }
        $floor = wp_insert_post(array(
            'post_type'   => PostTypes::FLOOR,
            'post_title'  => self::label($level),
            'post_status' => 'publish',
            'post_parent' => $building,
            'menu_order'  => -$level,
        ), true);
        if (is_wp_error($floor)) {
            return 0;
        }
        update_post_meta($floor, 'bexp_level', $level);
        return (int) $floor;
    }

    public static function floors(int $building_id): array
    {
        $floors = array();
        foreach (get_posts(array(
            'post_type'      => PostTypes::FLOOR,
            'post_parent'    => $building_id,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => -1,
        )) as $floor) {
            $level = get_post_meta($floor->ID, 'bexp_level', true);
            if ($level !== '' && !isset($floors[(int) $level])) {
                $floors[(int) $level] = $floor;
            }
        }
        krsort($floors);
        return $floors;
    }

    /**
     * Whether the building has floors (storeys). Such a building cannot have units attached directly –
     * every unit (also e.g. a ground-level parking space) must have a storey. Units directly in a building
     * only in buildings without floors (e.g. houses).
     */
    public static function has_floors(int $building_id): bool
    {
        return (bool) get_posts(array(
            'post_type'      => PostTypes::FLOOR,
            'post_parent'    => $building_id,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ));
    }

    /**
     * Whether a unit can be attached to this parent (floor – always; building – only without floors).
     */
    public static function unit_parent_allowed(int $parent_id): bool
    {
        return get_post_type($parent_id) !== PostTypes::BUILDING || !self::has_floors($parent_id);
    }

    /**
     * Building levels (from the highest). No storey count = inferred from the existing floors.
     * Existing floors outside the range are on the list too, so their level is not lost.
     */
    public static function for_building(int $building_id): array
    {
        $above    = (int) get_post_meta($building_id, 'bexp_floors_above', true);
        $below    = (int) get_post_meta($building_id, 'bexp_floors_below', true);
        $existing = array_keys(self::floors($building_id));

        if ($above < 1) {
            $above = $existing ? max(0, max($existing)) + 1 : 1;
        }

        $levels = range($above - 1, -$below);
        $levels = array_unique(array_merge($levels, $existing));
        rsort($levels);

        return $levels;
    }

    /**
     * Data for the level select when editing a floor: [building ID => [[level, label, taken by], …]].
     */
    public static function options_map(int $exclude_floor = 0): array
    {
        $map = array();
        foreach (get_posts(array(
            'post_type'      => PostTypes::BUILDING,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => -1,
            'fields'         => 'ids',
        )) as $building_id) {
            $floors = self::floors($building_id);
            $map[$building_id] = array_map(function ($level) use ($floors, $exclude_floor) {
                $taken = isset($floors[$level]) && $floors[$level]->ID !== $exclude_floor ? get_the_title($floors[$level]) : '';
                return array($level, self::label($level), $taken);
            }, self::for_building($building_id));
        }
        return $map;
    }

    /**
     * Missing levels within the declared storeys.
     */
    public static function missing(int $building_id): array
    {
        $floors = self::floors($building_id);
        return array_values(array_filter(self::for_building($building_id), function ($level) use ($floors) {
            return !isset($floors[$level]);
        }));
    }

    /**
     * Creates the missing floors (published, name = level label). Returns the number created.
     */
    public static function generate(int $building_id): int
    {
        $created = 0;
        foreach (self::missing($building_id) as $level) {
            $id = wp_insert_post(array(
                'post_type'   => PostTypes::FLOOR,
                'post_title'  => self::label($level),
                'post_status' => 'publish',
                'post_parent' => $building_id,
                'menu_order'  => -$level,
            ));
            if ($id && !is_wp_error($id)) {
                update_post_meta($id, 'bexp_level', $level);
                $created++;
            }
        }
        return $created;
    }
}
