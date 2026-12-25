<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Unit types. The "accessory" flag = the unit can be permanently assigned to another unit
 * (e.g. a garage / storage room to an apartment) – see Accessories.
 */
final class UnitTypes
{
    const DEFAULT = 'apartment';

    /**
     * Fields not used by accessory units (parking space, garage, storage room): hidden in the editor and skipped on the site.
     * A type can have its own list under the 'hidden_fields' key (bexp_unit_types filter).
     */
    const ACCESSORY_HIDDEN = array('bexp_rooms', 'bexp_balcony_area', 'bexp_terrace_area', 'bexp_garden_area', 'bexp_exposure', 'bexp_standards');

    /** Fields used only by commercial units (shop, office, service point) – hidden for the other types. */
    const COMMERCIAL_ONLY = array('bexp_offer', 'bexp_rent', 'bexp_service_charge', 'bexp_use', 'bexp_ceiling', 'bexp_power', 'bexp_delivery', 'bexp_features');

    /** Residential fields a commercial unit does not use. */
    const COMMERCIAL_HIDDEN = array('bexp_rooms', 'bexp_balcony_area', 'bexp_terrace_area', 'bexp_garden_area');

    public static function all(): array
    {
        return apply_filters('bexp_unit_types', array(
            'apartment'  => array('label' => __('Apartment', 'building-explorer'), 'accessory' => false),
            'commercial' => array('label' => __('Commercial unit', 'building-explorer'), 'accessory' => false),
            'parking'    => array('label' => __('Outdoor parking space', 'building-explorer'), 'accessory' => true),
            'garage'     => array('label' => __('Garage', 'building-explorer'), 'accessory' => true),
            'storage'    => array('label' => __('Storage room', 'building-explorer'), 'accessory' => true),
        ));
    }

    public static function options(): array
    {
        return wp_list_pluck(self::all(), 'label');
    }

    /**
     * Types that can be assigned to another unit.
     */
    public static function accessory_types(): array
    {
        return array_keys(array_filter(self::all(), function ($type) {
            return !empty($type['accessory']);
        }));
    }

    /** Fields (meta keys) not used by the type. */
    public static function hidden_fields(string $type): array
    {
        $types = self::all();
        if (isset($types[$type]['hidden_fields'])) {
            return array_values((array) $types[$type]['hidden_fields']);
        }
        if (!empty($types[$type]['accessory'])) {
            return array_merge(self::ACCESSORY_HIDDEN, self::COMMERCIAL_ONLY);
        }
        return $type === 'commercial' ? self::COMMERCIAL_HIDDEN : self::COMMERCIAL_ONLY;
    }

    /** Whether the unit (by its type) uses the field – e.g. a garage has no rooms. */
    public static function uses(int $unit_id, string $meta_key): bool
    {
        return !in_array($meta_key, self::hidden_fields(self::of($unit_id)), true);
    }

    /** [meta key => types that do not use it] – for toggling fields in the unit editor. */
    public static function hidden_map(): array
    {
        $map = array();
        foreach (array_keys(self::all()) as $type) {
            foreach (self::hidden_fields($type) as $meta_key) {
                $map[$meta_key][] = $type;
            }
        }
        return $map;
    }

    public static function of(int $unit_id): string
    {
        $type = (string) get_post_meta($unit_id, 'bexp_unit_type', true);
        return array_key_exists($type, self::all()) ? $type : self::DEFAULT;
    }

    public static function is_accessory(int $unit_id): bool
    {
        return in_array(self::of($unit_id), self::accessory_types(), true);
    }

    public static function label(int $unit_id): string
    {
        return self::options()[self::of($unit_id)];
    }
}
