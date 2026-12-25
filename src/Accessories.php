<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Accessory units: garage / parking space / storage room permanently assigned to an apartment (or a commercial unit).
 * The assignment is stored in the accessory unit (meta bexp_belongs_to = main unit ID),
 * so one accessory unit can belong to only one unit.
 */
final class Accessories
{
    const META = 'bexp_belongs_to';

    public function hooks(): void
    {
        add_action('before_delete_post', array($this, 'release'));
        // The main unit's status passes to its accessory units (sold as a package).
        add_action('added_post_meta', array($this, 'sync_status'), 10, 4);
        add_action('updated_post_meta', array($this, 'sync_status'), 10, 4);
        // An accessory unit always has its main unit's status (even when someone saves a different one).
        add_action('save_post_' . PostTypes::UNIT, array($this, 'enforce_status'), 30);
    }

    public function sync_status($meta_id, $post_id, $meta_key, $value): void
    {
        if ($meta_key !== 'bexp_status' || get_post_type($post_id) !== PostTypes::UNIT) {
            return;
        }
        foreach (self::of((int) $post_id, 'any') as $accessory) {
            if ((string) get_post_meta($accessory->ID, 'bexp_status', true) !== (string) $value) {
                update_post_meta($accessory->ID, 'bexp_status', $value);
            }
        }
    }

    public function enforce_status(int $post_id): void
    {
        $owner = self::owner($post_id);
        if ($owner) {
            self::copy_status($owner, $post_id);
        }
    }

    private static function copy_status(int $owner_id, int $accessory_id): void
    {
        $status = (string) get_post_meta($owner_id, 'bexp_status', true);
        $status = $status !== '' ? $status : Statuses::DEFAULT;
        if ((string) get_post_meta($accessory_id, 'bexp_status', true) !== $status) {
            update_post_meta($accessory_id, 'bexp_status', $status);
        }
    }

    /**
     * Deleting a main unit releases its accessory units.
     */
    public function release(int $post_id): void
    {
        if (get_post_type($post_id) !== PostTypes::UNIT) {
            return;
        }
        foreach (self::of($post_id, 'any') as $accessory) {
            self::detach($accessory->ID);
        }
    }

    /**
     * Detaching an accessory unit – it goes back on sale separately as "available".
     */
    private static function detach(int $accessory_id): void
    {
        delete_post_meta($accessory_id, self::META);
        update_post_meta($accessory_id, 'bexp_status', Statuses::DEFAULT);
    }

    /**
     * Accessory units of a unit.
     *
     * @return \WP_Post[]
     */
    public static function of(int $unit_id, $status = 'publish'): array
    {
        if (!$unit_id) {
            return array();
        }
        $posts = get_posts(array(
            'post_type'      => PostTypes::UNIT,
            'post_status'    => $status,
            'posts_per_page' => -1,
            'meta_key'       => self::META,
            'meta_value'     => $unit_id,
            'no_found_rows'  => true,
        ));
        usort($posts, function ($a, $b) {
            return strnatcasecmp($a->post_title, $b->post_title);
        });
        return $posts;
    }

    /**
     * Main unit the accessory unit is assigned to (0 = none).
     */
    public static function owner(int $accessory_id): int
    {
        $owner = (int) get_post_meta($accessory_id, self::META, true);
        return ($owner && get_post_type($owner) === PostTypes::UNIT && get_post_status($owner) !== 'trash') ? $owner : 0;
    }

    /**
     * Accessory units to choose from for a unit: free ones + those already assigned to it.
     *
     * @return \WP_Post[]
     */
    public static function candidates(int $unit_id): array
    {
        $types = UnitTypes::accessory_types();
        $posts = get_posts(array(
            'post_type'      => PostTypes::UNIT,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => -1,
            'meta_query'     => array(array('key' => 'bexp_unit_type', 'value' => $types, 'compare' => 'IN')),
            'no_found_rows'  => true,
        ));

        $posts = array_filter($posts, function ($post) use ($unit_id) {
            $owner = self::owner($post->ID);
            return $post->ID !== $unit_id && (!$owner || $owner === $unit_id);
        });
        usort($posts, function ($a, $b) {
            return strcmp(UnitTypes::of($a->ID), UnitTypes::of($b->ID)) ?: strnatcasecmp($a->post_title, $b->post_title);
        });
        return array_values($posts);
    }

    /**
     * Saving assignments: ticked accessory units -> to the unit; unticked -> released.
     */
    public static function assign(int $unit_id, array $ids): void
    {
        $ids     = array_map('absint', $ids);
        $allowed = wp_list_pluck(self::candidates($unit_id), 'ID');

        foreach ($allowed as $accessory_id) {
            $selected = in_array($accessory_id, $ids, true);
            $current  = self::owner($accessory_id) === $unit_id;
            if ($selected && !$current && current_user_can('edit_post', $accessory_id)) {
                update_post_meta($accessory_id, self::META, $unit_id);
                self::copy_status($unit_id, $accessory_id);
            } elseif (!$selected && $current && current_user_can('edit_post', $accessory_id)) {
                self::detach($accessory_id);
            }
        }
    }

    /**
     * Package price: unit + accessory units.
     *
     * @return array{unit: ?float, items: array<int, array{id:int, title:string, type:string, price:?float}>, total: ?float, complete: bool}
     */
    public static function package(int $unit_id, $status = 'publish'): array
    {
        $unit_price = UnitData::current_price($unit_id); // with promotion
        $items      = array();
        $complete   = $unit_price !== null;
        $total      = (float) $unit_price;

        foreach (self::of($unit_id, $status) as $accessory) {
            $price = UnitData::current_price($accessory->ID);
            if ($price === null) {
                $complete = false;
            } else {
                $total += $price;
            }
            $items[] = array(
                'id'    => $accessory->ID,
                'title' => get_the_title($accessory),
                'type'  => UnitTypes::label($accessory->ID),
                'price' => $price,
            );
        }

        return array(
            'unit'     => $unit_price,
            'items'    => $items,
            'total'    => $items ? $total : $unit_price,
            'complete' => $complete,
        );
    }
}
