<?php

namespace Bexp\Frontend;

use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Plugin templates that can be overridden in the theme (like in WooCommerce):
 * theme/building-explorer/<name>.php  ->  plugin/templates/<name>.php
 */
final class Templates
{
    const THEME_DIR = 'building-explorer';

    public function hooks(): void
    {
        add_action('template_redirect', array($this, 'hide_private_units'));
        add_action('template_redirect', array($this, 'old_urls'));
        add_filter('template_include', array($this, 'single_unit'));
    }

    /**
     * A unit with a non-public status ("Hidden") has no page – 404 for visitors.
     */
    public function hide_private_units(): void
    {
        if (!is_singular(PostTypes::UNIT) || current_user_can('edit_post', get_queried_object_id())) {
            return;
        }
        if (!\Bexp\UnitData::is_public(get_queried_object_id())) {
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
        }
    }

    /**
     * Old estate and building URLs (/osiedle/…, /budynek/… – until 2026-12-02 they had their own empty pages): 301 to the
     * "Development page" (field in the building, then in the estate), for a building straight to that building on the plan (#prefix-ID).
     * Without a page set – stays 404. URL prefixes from the settings (estate_slug / building_slug) and the defaults.
     */
    public function old_urls(): void
    {
        // URLs without pretty permalinks: ?bexp_estate=… / ?bexp_building=… (today WP ignores them and shows the front page).
        foreach (array(PostTypes::ESTATE, PostTypes::BUILDING) as $type) {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- redirect only
            if (isset($_GET[$type]) && is_string($_GET[$type])) {
                $this->redirect_old($type, sanitize_title(wp_unslash($_GET[$type])));
                // phpcs:enable
                return;
            }
        }
        if (!is_404()) {
            return;
        }
        global $wp;
        $parts = explode('/', trim((string) $wp->request, '/'));
        if (count($parts) !== 2) {
            return;
        }
        $settings = \Bexp\Settings::get();
        $defaults = \Bexp\Settings::defaults();
        $types    = array(
            PostTypes::ESTATE   => array($settings['estate_slug'] ?? '', $defaults['estate_slug'], 'estate'),
            PostTypes::BUILDING => array($settings['building_slug'] ?? '', $defaults['building_slug'], 'building'),
        );
        foreach ($types as $type => $prefixes) {
            if (!in_array($parts[0], array_filter($prefixes), true)) {
                continue;
            }
            $this->redirect_old($type, sanitize_title($parts[1]));
            return;
        }
    }

    /** 301 to the "Development page" (building: straight to it on the plan); no post / page – nothing (404 or the front page). */
    private function redirect_old(string $type, string $name): void
    {
        $posts = $name !== '' ? get_posts(array('post_type' => $type, 'name' => $name, 'post_status' => 'publish', 'numberposts' => 1)) : array();
        $url   = $posts ? self::investment_page($posts[0]) : '';
        if ($url !== '') {
            wp_safe_redirect($url . ($type === PostTypes::BUILDING ? '#' . \Bexp\Settings::hash_prefix() . '-' . $posts[0]->ID : ''), 301);
            exit;
        }
    }

    /**
     * Small (i) with the text in a tooltip – on hover / keyboard focus, a tap on touch screens (viewer.js initInfo) – e.g. the lowest price in the 30 days before a reduction.
     * The same markup is built by units-list.js infoHtml(). The button's label carries the whole text (screen readers, no JS).
     */
    public static function info(string $text): string
    {
        ob_start();
        self::print_info($text);
        return (string) ob_get_clean();
    }

    /** info() printed in place (escaped here – used in the loops of the units list, no wp_kses() per row). */
    public static function print_info(string $text): void
    {
        echo '<span class="bexp-info"><button type="button" class="bexp-info__btn" aria-label="' . esc_attr($text) . '">'
            . '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="8.25" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10 9v5.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="10" cy="6.2" r="1.1" fill="currentColor"/></svg>'
            . '</button><span class="bexp-info__pop" popover="manual" aria-hidden="true">' . esc_html($text) . '</span></span>';
    }

    /**
     * "Price history" button: opens the window with the price changes (viewer.js initPriceHistory(), any [data-bexp-history]).
     * $labelled = false: icon only (unit list column – same markup as units-list.js historyHtml());
     * true: icon + "Price history" (unit window / page).
     */
    public static function history_button(int $id, string $title, bool $labelled = false): string
    {
        ob_start();
        self::print_history_button($id, $title, $labelled);
        return (string) ob_get_clean();
    }

    /** history_button() printed in place (escaped here – used in the loops of the units list, no wp_kses() per row). */
    public static function print_history_button(int $id, string $title, bool $labelled = false): void
    {
        /* translators: %s: unit name */
        $label = sprintf(__('Price history: %s', 'building-explorer'), $title);
        if ($labelled) {
            echo '<button type="button" class="bexp-unit__history" data-bexp-history="' . (int) $id . '" data-title="' . esc_attr($title) . '">';
            self::print_history_icon();
            echo '<span>' . esc_html__('Price history', 'building-explorer') . '</span></button>';
            return;
        }
        echo '<button type="button" class="bexp-units__history" data-bexp-history="' . (int) $id . '" data-title="' . esc_attr($title) . '" aria-label="' . esc_attr($label) . '" title="' . esc_attr($label) . '">';
        self::print_history_icon();
        echo '</button>';
    }

    private static function print_history_icon(): void
    {
        echo '<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 3v14h14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M6 13l3.2-3.6 2.6 2.2L16 6.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    }

    /** "Development page" of an estate / building (building, then its estate); '' = none. */
    public static function investment_page(\WP_Post $post): string
    {
        foreach (array_merge(array($post->ID), get_post_ancestors($post)) as $id) {
            $page = (int) get_post_meta($id, 'bexp_investment_page', true);
            if ($page && get_post_status($page) === 'publish') {
                return (string) get_permalink($page);
            }
        }
        return '';
    }

    public static function locate(string $name): string
    {
        $theme = locate_template(self::THEME_DIR . '/' . $name);
        $file  = $theme ? $theme : BEXP_DIR . 'templates/' . $name;
        return (string) apply_filters('bexp_template', $file, $name);
    }

    /**
     * Renders a template with variables (available in the template as $args).
     */
    public static function render(string $name, array $args = array()): string
    {
        $file = self::locate($name);
        if (!is_readable($file)) {
            return '';
        }
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }

    /**
     * Prints a template in place (render() returns it as a string – for shortcodes and REST). The template escapes
     * everything it echoes; use this where a page prints the plugin markup itself (unit page, previews in Settings).
     */
    public static function output(string $name, array $args = array()): void
    {
        $file = self::locate($name);
        if (is_readable($file)) {
            include $file;
        }
    }

    /**
     * Unit page – the theme template building-explorer/single-unit.php or the plugin's.
     * A theme can also have its own single-bexp_unit.php (the standard WP hierarchy takes precedence).
     */
    public function single_unit(string $template): string
    {
        if (!is_singular(PostTypes::UNIT)) {
            return $template;
        }
        if (basename($template) === 'single-' . PostTypes::UNIT . '.php') {
            return $template;
        }
        // a block theme with its own block template for units (Site Editor: "single-bexp_unit")
        global $_wp_current_template_id;
        if (is_string($_wp_current_template_id) && substr($_wp_current_template_id, -strlen('//single-' . PostTypes::UNIT)) === '//single-' . PostTypes::UNIT) {
            return $template;
        }
        return self::locate('single-unit.php');
    }
}
