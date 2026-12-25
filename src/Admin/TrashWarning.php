<?php

namespace Bexp\Admin;

use Bexp\Hierarchy;
use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Warning before an estate / building / floor goes to the trash (or is deleted permanently) together with everything below it.
 * The messages are built here and put on the links as data-bexp-trash; assets/admin/trash-warning.js asks for confirmation
 * (row link, "Move to Trash" on the edit screen, bulk action).
 */
final class TrashWarning
{
    public function hooks(): void
    {
        add_filter('post_row_actions', array($this, 'row_actions'), 10, 2);
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
    }

    /**
     * "Building A" contains 3 floors, 48 units. – '' when there is nothing below.
     */
    public static function message(int $post_id, bool $permanent = false): string
    {
        $counts = Hierarchy::descendant_counts($post_id, $permanent);
        $parts  = array();
        if (!empty($counts[PostTypes::BUILDING])) {
            /* translators: %d: number of buildings */
            $parts[] = sprintf(_n('%d building', '%d buildings', $counts[PostTypes::BUILDING], 'building-explorer'), $counts[PostTypes::BUILDING]);
        }
        if (!empty($counts[PostTypes::FLOOR])) {
            /* translators: %d: number of floors */
            $parts[] = sprintf(_n('%d floor', '%d floors', $counts[PostTypes::FLOOR], 'building-explorer'), $counts[PostTypes::FLOOR]);
        }
        if (!empty($counts[PostTypes::UNIT])) {
            /* translators: %d: number of units */
            $parts[] = sprintf(_n('%d unit', '%d units', $counts[PostTypes::UNIT], 'building-explorer'), $counts[PostTypes::UNIT]);
        }
        if (!$parts) {
            return '';
        }
        $title = get_post_field('post_title', $post_id, 'raw');
        $title = $title !== '' ? $title : __('(no title)', 'building-explorer');
        return $permanent
            /* translators: 1: estate / building / floor name, 2: list of counts, e.g. "3 floors, 48 units" */
            ? sprintf(__('Deleting “%1$s” permanently also deletes %2$s moved to the trash together with it. This cannot be undone.', 'building-explorer'), $title, implode(', ', $parts))
            /* translators: 1: estate / building / floor name, 2: list of counts, e.g. "3 floors, 48 units" */
            : sprintf(__('“%1$s” contains %2$s. They will be moved to the trash together with it – restoring it from the trash restores them too.', 'building-explorer'), $title, implode(', ', $parts));
    }

    public function row_actions(array $actions, \WP_Post $post): array
    {
        if (!in_array($post->post_type, Hierarchy::CONTAINERS, true)) {
            return $actions;
        }
        foreach (array('trash' => false, 'delete' => true) as $key => $permanent) {
            if (empty($actions[$key]) || ($permanent && $post->post_status !== 'trash')) {
                continue;
            }
            $message = self::message($post->ID, $permanent);
            if ($message !== '') {
                $actions[$key] = preg_replace('/<a /', '<a data-bexp-trash="' . esc_attr($message) . '" ', $actions[$key], 1);
            }
        }
        return $actions;
    }

    public function enqueue(): void
    {
        $screen = get_current_screen();
        if (!$screen || !in_array($screen->post_type, Hierarchy::CONTAINERS, true) || !in_array($screen->base, array('edit', 'post'), true)) {
            return;
        }
        $js = 'assets/admin/trash-warning.js';
        wp_enqueue_script('bexp-trash-warning', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);

        $post    = $screen->base === 'post' ? get_post() : null;
        $message = $post && $post->post_status !== 'auto-draft' ? self::message($post->ID) : '';
        wp_localize_script('bexp-trash-warning', 'bexpTrash', array(
            'edit'  => $message,
            'bulk'  => __('Some of the selected items contain other items:', 'building-explorer'),
            'sure'  => __('Continue?', 'building-explorer'),
        ));
    }
}
