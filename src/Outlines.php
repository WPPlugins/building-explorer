<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Outlines of child items on the parent's plan (the child's bexp_polygon meta).
 */
final class Outlines
{
    const NEUTRAL_COLOR = '#2271b1';

    /**
     * Child items for the editor (all statuses except trash).
     *
     * @return \WP_Post[]
     */
    public static function children(int $parent_id): array
    {
        $children = Hierarchy::children($parent_id, array(
            'post_status' => array('publish', 'draft', 'pending', 'private', 'future'),
        ));

        // Floors from the lowest (read left to right / top to bottom – walkthrough 2026-12-11), units by number / title.
        usort($children, function ($a, $b) {
            if ($a->post_type === PostTypes::FLOOR && $b->post_type === PostTypes::FLOOR) {
                return (int) get_post_meta($a->ID, 'bexp_level', true) <=> (int) get_post_meta($b->ID, 'bexp_level', true);
            }
            return strnatcasecmp($a->post_title, $b->post_title);
        });

        return $children;
    }

    public static function item(\WP_Post $post): array
    {
        $polygon = json_decode((string) get_post_meta($post->ID, 'bexp_polygon', true), true);
        $color   = self::NEUTRAL_COLOR;
        $status  = '';

        if ($post->post_type === PostTypes::UNIT) {
            $data   = Statuses::get((string) get_post_meta($post->ID, 'bexp_status', true));
            $color  = $data['color'];
            $status = $data['label'];
        }

        return array(
            'id'      => $post->ID,
            'title'   => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
            'type'    => get_post_type_object($post->post_type)->labels->singular_name,
            'status'  => $status,
            'color'   => $color,
            'draft'   => $post->post_status !== 'publish',
            'polygon' => is_array($polygon) ? $polygon : null,
            'editUrl' => get_edit_post_link($post->ID, 'raw'),
        );
    }

    /**
     * Saving outlines: [child ID => list of points | null (removal)].
     * Skips items that are not children of the parent or that the user cannot edit.
     */
    public static function save(int $parent_id, array $outlines): int
    {
        $saved = 0;

        foreach ($outlines as $child_id => $points) {
            $child = get_post((int) $child_id);
            if (!$child || (int) $child->post_parent !== $parent_id || !in_array($child->post_type, PostTypes::all(), true) || !current_user_can('edit_post', $child->ID)) {
                continue;
            }

            // null = deliberate removal of the outline; invalid data is skipped (does not erase an existing outline).
            if ($points === null) {
                delete_post_meta($child->ID, 'bexp_polygon');
                $saved++;
                continue;
            }

            $polygon = Fields::sanitize_polygon($points);
            if ($polygon !== '') {
                update_post_meta($child->ID, 'bexp_polygon', $polygon);
                $saved++;
            }
        }

        if ($saved) {
            Availability::flush();
        }
        return $saved;
    }

    /**
     * Outlines sent by the editor as JSON: {"<entry ID>": [[x, y], …] | null}. Only IDs and numbers are taken over –
     * everything else is dropped (save() checks the rights and the polygon itself).
     *
     * @return array<int, array<int, float[]>|null>
     */
    public static function from_json(string $json): array
    {
        $outlines = array();
        foreach ((array) json_decode($json, true) as $id => $points) {
            $id = absint($id);
            if (!$id || ($points !== null && !is_array($points))) {
                continue;
            }
            $outlines[$id] = $points === null ? null : array_map(function ($point) {
                return is_array($point) ? array_map('floatval', array_values(array_filter($point, 'is_numeric'))) : array();
            }, array_values($points));
        }
        return $outlines;
    }

    public static function has_outline(int $post_id): bool
    {
        return (string) get_post_meta($post_id, 'bexp_polygon', true) !== '';
    }
}
