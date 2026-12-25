<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Unit statuses. Flags:
 * public    – the unit exists on the site (counted in "X of Y"),
 * visible   – outline visible on the plan,
 * clickable – outline clickable (opens the details),
 * available – counted as available.
 * match(): a status from a file by key, custom label, default name or alias (after a label change the old one is added
 * to the aliases).
 */
final class Statuses
{
    const DEFAULT = 'available';

    public static function defaults(): array
    {
        return array(
            'available' => array(
                'label'     => __('Available', 'building-explorer'),
                'color'     => '#5b8a6b',
                'public'    => true,
                'visible'   => true,
                'clickable' => true,
                'available' => true,
                'aliases'   => array(),
            ),
            'reserved'  => array(
                'label'     => __('Reserved', 'building-explorer'),
                'color'     => '#c4a052',
                'public'    => true,
                'visible'   => true,
                'clickable' => true,
                'available' => false,
                'aliases'   => array(),
            ),
            'sold'      => array(
                'label'     => __('Sold', 'building-explorer'),
                'color'     => '#a3564a',
                'public'    => true,
                'visible'   => true,
                'clickable' => false,
                'available' => false,
                'aliases'   => array(),
            ),
            // Held by the developer / blocked (e.g. "Blocked" in a sales system): not for sale and not clickable – unlike
            // "Hidden" (gone from the site) and "Sold" (does not count as a sale). Not visible on the plan by default
            // (no outline, legend or tooltip row, not in the list) – can be switched on in Settings › Statuses
            // (user 2026-12-11).
            'unavailable' => array(
                'label'     => __('Unavailable', 'building-explorer'),
                'color'     => '#6b7280',
                'public'    => true,
                'visible'   => false,
                'clickable' => false,
                'available' => false,
                'aliases'   => array(),
            ),
            'hidden'    => array(
                'label'     => __('Hidden', 'building-explorer'),
                'color'     => '#8c8f94',
                'public'    => false,
                'visible'   => false,
                'clickable' => false,
                'available' => false,
                'aliases'   => array(),
            ),
        );
    }

    /**
     * Statuses with overrides from the settings (custom label, color, visibility flags, names in other systems).
     * A custom label replaces the name everywhere (site, admin, CSV export); the default name stays in `default_label`
     * and is still recognized on import (match()).
     */
    public static function all(): array
    {
        $statuses  = self::defaults();
        $overrides = Settings::get()['statuses'];

        foreach ($statuses as $key => $status) {
            $statuses[$key]['default_label'] = $status['label'];
            if (empty($overrides[$key]) || !is_array($overrides[$key])) {
                continue;
            }
            if (isset($overrides[$key]['label']) && (string) $overrides[$key]['label'] !== '') {
                $statuses[$key]['label'] = (string) $overrides[$key]['label'];
            }
            foreach (array('color', 'visible', 'clickable', 'aliases') as $prop) {
                if (isset($overrides[$key][$prop])) {
                    $statuses[$key][$prop] = $overrides[$key][$prop];
                }
            }
        }

        return apply_filters('bexp_statuses', $statuses);
    }

    public static function get(string $key): array
    {
        $all = self::all();
        return $all[$key] ?? $all[self::DEFAULT];
    }

    public static function options(): array
    {
        return wp_list_pluck(self::all(), 'label');
    }

    /**
     * Status by a name from another system (price list import): key, custom label, default name
     * or one of the names assigned in Settings › Statuses ("Names in other systems"). '' = not recognized.
     */
    public static function match(string $value): string
    {
        $norm = UnitImport::norm($value);
        if ($norm === '') {
            return '';
        }
        foreach (self::all() as $key => $status) {
            $names = array_merge(array($key, $status['label'], $status['default_label'] ?? ''), (array) ($status['aliases'] ?? array()));
            foreach ($names as $name) {
                if (UnitImport::norm((string) $name) === $norm) {
                    return $key;
                }
            }
        }
        foreach (UnitImport::VALUE_ALIASES['status'] as $key => $names) {
            if (in_array($norm, $names, true) && isset(self::all()[$key])) {
                return $key;
            }
        }
        return '';
    }
}
