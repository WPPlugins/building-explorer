<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Post types: estate -> building -> floor -> unit (relations via post_parent), plus bexp_standard (finish standards)
 * and bexp_seller (sellers) outside the hierarchy.
 *
 * - Only a unit has its own page. Estate / building / floor are `public` false; their old URLs are redirected to the
 *   "Development page" by Frontend\Templates::old_urls().
 * - all(), parent_types(), child_type() describe the chain; with_fields() = types with plugin meta boxes / counters.
 * - No block editor for plugin types (disable_block_editor()); menu icon = CSS mask (menu_icon 'none').
 */
final class PostTypes
{
    const ESTATE   = 'bexp_estate';
    const BUILDING = 'bexp_building';
    const FLOOR    = 'bexp_floor';
    const UNIT     = 'bexp_unit';
    // Finish standard – outside the hierarchy (no parent, outlines or availability), assigned to buildings / units.
    const STANDARD = 'bexp_standard';
    const SELLER   = 'bexp_seller';

    const MENU = 'edit.php?post_type=bexp_building';

    /** Hierarchy types: estate -> building -> floor -> unit. */
    public static function all(): array
    {
        return array(self::ESTATE, self::BUILDING, self::FLOOR, self::UNIT);
    }

    /** Wszystkie typy z polami wtyczki (meta boxy, rejestracja meta, skrypty panelu). */
    public static function with_fields(): array
    {
        return array_merge(self::all(), array(self::STANDARD, self::SELLER));
    }

    /**
     * Allowed parent types for the given type (first = default).
     */
    public static function parent_types(string $post_type): array
    {
        $map = array(
            self::ESTATE   => array(),
            self::BUILDING => array(self::ESTATE),
            self::FLOOR    => array(self::BUILDING),
            self::UNIT     => array(self::FLOOR, self::BUILDING),
        );
        return $map[$post_type] ?? array();
    }

    /**
     * Typ tworzony z obrysu na planie danego typu ('' = brak).
     */
    public static function child_type(string $post_type): string
    {
        $map = array(
            self::ESTATE   => self::BUILDING,
            self::BUILDING => self::FLOOR,
            self::FLOOR    => self::UNIT,
        );
        return $map[$post_type] ?? '';
    }

    public function hooks(): void
    {
        add_action('init', array($this, 'register'));
        // Classic edit screen: large meta boxes + outline editor.
        add_filter('use_block_editor_for_post_type', array($this, 'disable_block_editor'), 10, 2);
    }

    public function disable_block_editor(bool $use, string $post_type): bool
    {
        return in_array($post_type, self::all(), true) ? false : $use;
    }

    /**
     * The Building Explorer mark as an SVG data URI – the shape of the menu icon (a CSS mask in Admin\Menu::style(), coloured
     * by the admin colour scheme like the dashicons: no recolouring by script, so no flash of another colour on load).
     */
    public static function menu_icon(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 224 224"><path fill="black" transform="translate(0 36)" d="'
            . 'M0 142H224V152H0ZM18 142V65L60 42V142ZM70 142V23L112 0V142ZM122 0L152 14.64V38.5L122 26ZM122 36L206 71V91L122 62Z'
            . 'M122 72L206 101V121L122 98ZM122 108L206 131V142H122Z"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- SVG data URI for menu_icon, as documented by WordPress.
    }

    public function register(): void
    {
        $settings = Settings::get();

        register_post_type(self::BUILDING, array(
            'labels'       => array(
                'name'          => __('Buildings', 'building-explorer'),
                'singular_name' => __('Building', 'building-explorer'),
                'menu_name'     => __('Building Explorer', 'building-explorer'),
                'all_items'     => __('Buildings', 'building-explorer'),
                'add_new_item'  => __('Add new building', 'building-explorer'),
                'edit_item'     => __('Edit building', 'building-explorer'),
                'search_items'  => __('Search buildings', 'building-explorer'),
                'not_found'     => __('No buildings found.', 'building-explorer'),
                'add_new'       => __('Add new', 'building-explorer'),
                'new_item'      => __('New building', 'building-explorer'),
                'view_item'     => __('View building', 'building-explorer'),
                'not_found_in_trash' => __('No buildings found in Trash.', 'building-explorer'),
            ),
            // No own page (since 2026-12-02): the plan is shown by a block / shortcode on a regular WP page ("Development page").
            // Dawne adresy /budynek/… przekierowuje Templates::old_urls().
            'public'       => false,
            'show_ui'      => true,
            'show_in_rest' => true,
            'menu_icon'    => 'none', // drawn by CSS (Admin\Menu::style(), self::menu_icon() as a mask)
            'menu_position' => 26,
            'supports'     => array('title'), // no description / featured image – nothing on the site uses them
        ));

        register_post_type(self::ESTATE, array(
            'labels'       => array(
                'name'          => __('Estates', 'building-explorer'),
                'singular_name' => __('Estate', 'building-explorer'),
                'add_new_item'  => __('Add new estate', 'building-explorer'),
                'edit_item'     => __('Edit estate', 'building-explorer'),
                'not_found'     => __('No estates found.', 'building-explorer'),
                'add_new'       => __('Add new', 'building-explorer'),
                'new_item'      => __('New estate', 'building-explorer'),
                'view_item'     => __('View estate', 'building-explorer'),
                'search_items'  => __('Search estates', 'building-explorer'),
                'all_items'     => __('Estates', 'building-explorer'),
                'not_found_in_trash' => __('No estates found in Trash.', 'building-explorer'),
            ),
            'public'       => false, // no own page – like a building
            'show_ui'      => true,
            'show_in_rest' => true,
            'show_in_menu' => self::MENU,
            'supports'     => array('title'), // no description / featured image – nothing on the site uses them
        ));

        register_post_type(self::FLOOR, array(
            'labels'             => array(
                'name'          => __('Floors', 'building-explorer'),
                'singular_name' => __('Floor', 'building-explorer'),
                'add_new_item'  => __('Add new floor', 'building-explorer'),
                'edit_item'     => __('Edit floor', 'building-explorer'),
                'not_found'     => __('No floors found.', 'building-explorer'),
                'add_new'       => __('Add new', 'building-explorer'),
                'new_item'      => __('New floor', 'building-explorer'),
                'view_item'     => __('View floor', 'building-explorer'),
                'search_items'  => __('Search floors', 'building-explorer'),
                'all_items'     => __('Floors', 'building-explorer'),
                'not_found_in_trash' => __('No floors found in Trash.', 'building-explorer'),
            ),
            'public'             => false,
            'show_ui'            => true,
            'show_in_rest'       => true,
            'show_in_menu'       => self::MENU,
            'supports'           => array('title'),
        ));

        register_post_type(self::UNIT, array(
            'labels'       => array(
                'name'          => __('Units', 'building-explorer'),
                'singular_name' => __('Unit', 'building-explorer'),
                'add_new_item'  => __('Add new unit', 'building-explorer'),
                'edit_item'     => __('Edit unit', 'building-explorer'),
                'search_items'  => __('Search units', 'building-explorer'),
                'not_found'     => __('No units found.', 'building-explorer'),
                'add_new'       => __('Add new', 'building-explorer'),
                'new_item'      => __('New unit', 'building-explorer'),
                'view_item'     => __('View unit', 'building-explorer'),
                'all_items'     => __('Units', 'building-explorer'),
                'not_found_in_trash' => __('No units found in Trash.', 'building-explorer'),
            ),
            'public'       => true,
            'has_archive'  => false,
            'show_in_rest' => true,
            'show_in_menu' => self::MENU,
            'supports'     => array('title'), // the description (shown in the unit details) is a small field in the details box (MetaBoxes); no featured image (plan / gallery are used)
            'rewrite'      => array('slug' => $settings['unit_slug'], 'with_front' => false),
        ));

        // Without REST = classic editor (description + meta boxes), no own URLs on the site.
        register_post_type(self::STANDARD, array(
            'labels'       => array(
                'name'          => __('Finish standards', 'building-explorer'),
                'singular_name' => __('Finish standard', 'building-explorer'),
                'add_new_item'  => __('Add new finish standard', 'building-explorer'),
                'edit_item'     => __('Edit finish standard', 'building-explorer'),
                'search_items'  => __('Search finish standards', 'building-explorer'),
                'not_found'     => __('No finish standards found.', 'building-explorer'),
                'add_new'       => __('Add new', 'building-explorer'),
                'new_item'      => __('New finish standard', 'building-explorer'),
                'all_items'     => __('Finish standards', 'building-explorer'),
                'not_found_in_trash' => __('No finish standards found in Trash.', 'building-explorer'),
            ),
            'public'       => false,
            'show_ui'      => true,
            'show_in_rest' => false,
            'show_in_menu' => self::MENU,
            'supports'     => array('title', 'editor', 'thumbnail', 'page-attributes'),
        ));

        // Salespeople: photo (featured image), name (title), position, contact details. Assigned to an estate / building / unit.
        register_post_type(self::SELLER, array(
            'labels'       => array(
                'name'          => __('Salespeople', 'building-explorer'),
                'singular_name' => __('Salesperson', 'building-explorer'),
                'add_new_item'  => __('Add new salesperson', 'building-explorer'),
                'edit_item'     => __('Edit salesperson', 'building-explorer'),
                'search_items'  => __('Search salespeople', 'building-explorer'),
                'not_found'     => __('No salespeople found.', 'building-explorer'),
                'add_new'       => __('Add new', 'building-explorer'),
                'new_item'      => __('New salesperson', 'building-explorer'),
                'all_items'     => __('Salespeople', 'building-explorer'),
                'featured_image'        => __('Photo', 'building-explorer'),
                'set_featured_image'    => __('Set photo', 'building-explorer'),
                'remove_featured_image' => __('Remove photo', 'building-explorer'),
                'use_featured_image'    => __('Use as photo', 'building-explorer'),
                'not_found_in_trash' => __('No salespeople found in Trash.', 'building-explorer'),
            ),
            'public'       => false,
            'show_ui'      => true,
            'show_in_rest' => false,
            'show_in_menu' => self::MENU,
            'supports'     => array('title', 'thumbnail', 'page-attributes'),
        ));
    }

    /** Published posts of a type with their own list order: ID => name (for the "posts" fields). */
    public static function options(string $post_type): array
    {
        $options = array();
        foreach (get_posts(array(
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => array('menu_order' => 'ASC', 'title' => 'ASC'),
        )) as $post) {
            $options[$post->ID] = get_the_title($post);
        }
        return $options;
    }
    /**
     * Published finish standards: ID => name (in the order from the "Order" field).
     */
    public static function standard_options(): array
    {
        $options = array();
        foreach (get_posts(array(
            'post_type'      => self::STANDARD,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => array('menu_order' => 'ASC', 'title' => 'ASC'),
        )) as $post) {
            $options[$post->ID] = get_the_title($post);
        }
        return $options;
    }
}
