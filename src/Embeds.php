<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Where the plan / units list of an estate, building or floor is embedded: pages and posts whose content has
 * the block (building-explorer/viewer, building-explorer/units) or the shortcode ([building_explorer],
 * [building_explorer_units]) with its ID. One query per request (the map is kept). Page builders that keep
 * the content outside post_content (e.g. in their own meta) are not found – the column then says nothing.
 */
final class Embeds
{
    const BLOCKS     = array('building-explorer/viewer', 'building-explorer/units');
    const SHORTCODES = array(Frontend\Viewer::SHORTCODE, Frontend\UnitsList::SHORTCODE);

    /** @var array<int, \WP_Post[]>|null item ID => posts embedding it */
    private static $map = null;

    /** @return \WP_Post[] pages / posts (published, drafts, private) that embed the item */
    public static function where(int $item_id): array
    {
        if (self::$map === null) {
            self::$map = self::build();
        }
        return self::$map[$item_id] ?? array();
    }

    /** For tests: forget the map. */
    public static function reset(): void
    {
        self::$map = null;
    }

    private static function build(): array
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one query per list screen
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status IN ('publish', 'draft', 'pending', 'private', 'future') AND post_type NOT IN ('revision', 'nav_menu_item') AND (post_content LIKE %s OR post_content LIKE %s)",
            '%' . $wpdb->esc_like('wp:building-explorer/') . '%',
            '%' . $wpdb->esc_like('[building_explorer') . '%'
        ));
        $map = array();
        foreach (array_map('intval', $ids) as $post_id) {
            $post = get_post($post_id);
            if (!$post || in_array($post->post_type, PostTypes::with_fields(), true)) {
                continue;
            }
            foreach (array_unique(self::item_ids($post->post_content)) as $item) {
                $map[$item][] = $post;
            }
        }
        return $map;
    }

    /** IDs from the blocks (also nested, e.g. in columns) and the shortcodes of a content. */
    public static function item_ids(string $content): array
    {
        $ids  = array();
        $walk = function (array $blocks) use (&$walk, &$ids) {
            foreach ($blocks as $block) {
                if (in_array($block['blockName'], self::BLOCKS, true) && !empty($block['attrs']['id'])) {
                    $ids[] = (int) $block['attrs']['id'];
                }
                $walk($block['innerBlocks'] ?? array());
            }
        };
        if (has_blocks($content)) {
            $walk(parse_blocks($content));
        }
        if (preg_match_all('/' . get_shortcode_regex(self::SHORTCODES) . '/', $content, $found, PREG_SET_ORDER)) {
            foreach ($found as $match) {
                $atts = shortcode_parse_atts($match[3]);
                if (is_array($atts) && !empty($atts['id'])) {
                    $ids[] = (int) $atts['id'];
                }
            }
        }
        return array_values(array_filter($ids));
    }
}
