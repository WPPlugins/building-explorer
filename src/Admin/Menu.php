<?php

namespace Bexp\Admin;

use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Menu order: Estates > Buildings > Floors > Units > Finish standards > Settings (with the import),
 * without the "Add new building" item (adding is on the list screens).
 */
final class Menu
{
    public function hooks(): void
    {
        add_action('admin_menu', array($this, 'reorder'), 999);
        add_action('admin_enqueue_scripts', array($this, 'style'));
    }

    public function reorder(): void
    {
        global $submenu;

        if (empty($submenu[PostTypes::MENU])) {
            return;
        }

        $order = array(
            Settings::PAGE, // "Start" – first, highlighted (see style())
            'edit.php?post_type=' . PostTypes::ESTATE,
            'edit.php?post_type=' . PostTypes::BUILDING,
            'edit.php?post_type=' . PostTypes::FLOOR,
            'edit.php?post_type=' . PostTypes::UNIT,
            'edit.php?post_type=' . PostTypes::STANDARD,
            'edit.php?post_type=' . PostTypes::SELLER,
        );

        $items  = array();
        $others = array();
        foreach ($submenu[PostTypes::MENU] as $item) {
            if ($item[2] === 'post-new.php?post_type=' . PostTypes::BUILDING) {
                continue;
            }
            $position = array_search($item[2], $order, true);
            if ($position === false) {
                $others[] = $item;
            } else {
                $items[$position] = $item;
            }
        }
        ksort($items);

        // Indexes from 10 – WordPress treats position 0 as the menu's parent page.
        $submenu[PostTypes::MENU] = array();
        $index = 10;
        foreach (array_merge(array_values($items), $others) as $item) {
            $submenu[PostTypes::MENU][$index] = self::with_count($item);
            $index += 10;
        }
    }

    /** Number of entries (published and drafts, not in the trash) – a grey badge on the right of a list item. */
    private static function with_count(array $item): array
    {
        if (strpos($item[2], 'edit.php?post_type=') !== 0) {
            return $item;
        }
        $type = substr($item[2], strlen('edit.php?post_type='));
        if (!in_array($type, PostTypes::with_fields(), true) || !post_type_exists($type)) {
            return $item;
        }
        $counts = wp_count_posts($type);
        $total  = 0;
        foreach (array('publish', 'draft', 'pending', 'private', 'future') as $status) {
            $total += (int) ($counts->$status ?? 0);
        }
        $item[0] .= ' <span class="bexp-menu-count' . ($total ? '' : ' is-zero') . '">' . number_format_i18n($total) . '</span>';
        return $item;
    }

    /** Plugin menu styles (on every admin screen – the menu is everywhere): "Start" when open, numbers, the estate group. */
    public function style(): void
    {
        $css = 'assets/admin/menu.css';
        wp_enqueue_style('bexp-menu', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        // the menu icon: the mark as a mask filled with the icon colour of the admin colour scheme (like dashicons)
        wp_add_inline_style('bexp-menu', ':root{--bexp-menu-icon:url("' . esc_attr(PostTypes::menu_icon()) . '")}');
    }
}
