<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Reading the plugin settings (option bexp_settings; the form is Admin\Settings).
 *
 * - Always read through saved() / get(), never get_option(self::OPTION) in loops: WP unpacks the ~12 KB option on every call.
 *   saved() = the raw saved array (cached until the option changes); get() = saved + defaults() + migrations + plan
 *   limits, cached per context (plan preview overrides, language, user).
 * - get() also: show_prices missing in an old save = true (new installs default to false);
 * - preview_overrides(): `bexp_plan[…]` in the URL changes settings for the admin preview only (bexp_preview=1 +
 *   manage_options), nothing is saved.
 * - hash_prefix(): the URL hash prefix (#<prefix>-ID); the old #bexp- is always read too – keep it.
 * - lowest_price_mode() ('' | reduction | always; old true / false = reduction / ''), plan_highlight(), show_counts(),
 *   sample_contact_text() (enquiry text with the admin e-mail, used while nothing is saved).
 */
final class Settings
{
    const OPTION = 'bexp_settings';

    public static function defaults(): array
    {
        $defaults = self::shared_defaults();
        
        return $defaults;
    }

    

    private static function shared_defaults(): array
    {
        return array(
            'display_mode'  => 'modal', // modal | page
            'show_counts'   => true, // availability counters in the tooltips on the site (always in the admin)
            'credit_link'   => false, // plugin icon with a link in the corner of the plan (opt-in – wp.org guideline 10)
            'price_history_public' => false, // "Price history" column in the unit list + window with the price changes (REST units/<id>/prices)
            'show_lowest_price' => 'reduction', // (i) with the lowest price in 30 days: '' = off | reduction = next to a reduced price (EU minimum) | always = next to every price; old saves: true / false (lowest_price_mode())
            'show_prices'      => false, // prices on the site: off on a new install (Settings › Prices asks for a confirmation); a site saved before the setting existed keeps them on (see get())
            'hide_sold_prices' => false, // prices of sold units do not reach the site (UnitData::public_price)
            'list_filters'  => null, // filtry listy lokali (Frontend\UnitsList::filter_options); null = wszystkie
            'list_col_title' => true, // "Unit" column (name) in the table; off = the name stays only for screen readers (the row still opens the unit)
            'list_columns'  => null, // kolumny listy lokali (Frontend\UnitsList::column_options); null = wszystkie
            'list_pagination' => 'more', // units list splitting: more = "Show more" | pages = page numbers | none = all at once (a block can override)
            'list_follow_plan' => false, // list below the plan: false = always all units of the embed | true = only the building / floor open on the plan (block / shortcode can override)
            'list_copy_link' => true, // "Copy link to results" button next to active filters (filters in the URL work without it)
            'list_per_page' => 30, // units per page / per one "Show more"
            // Defaults of every list (blocks / shortcodes inherit them unless they set their own – Settings › Appearance):
            'list_default_sort' => 'price-asc', // starting sort order (UnitsList::sort_options)
            'list_default_type' => '', // type selected at start in the "Type" filter; '' = All
            'list_default_status' => '', // status selected at start in the "Status" filter; '' = All
            'list_level'    => 'number', // storey in the units list: number = 1, 0, -1 | name = Floor 1, Ground floor, Storey -1
            'area_color'    => '#1c1c1c', // color of the outlines / highlight of buildings and floors
            'area_coloring' => 'uniform', // legacy (before plan_highlight[…][status]) – uniform | availability; saving keeps it compatible
            'floor_nav'     => 'buttons', // floor navigation: buttons = ▲▼ floor up / down | dots = vertical dots on the image | elevator = list of floors | tabs = floor tabs at the top | select = drop-down
            // Plan navigation look (Appearance::LOOK_OPTIONS; part of the templates): top navigation, its alignment, shape and size
            // of the navigation elements, side of the floor navigation, legend alignment (the legend is free to change).
            'nav_style'     => 'panel', // panel | bar = full-width bar | pill = compact "‹ parent" button | above = above the image
            'nav_align'     => 'left', // left | center | full (full = the whole width of the plan)
            'nav_shape'     => 'square', // square | rounded | pill
            'nav_size'      => 'medium', // medium | small | large
            'floor_nav_side' => 'right', // right | left
            'floor_nav_size' => 'medium', // medium | small | large (the floor navigation; nav_size = top navigation and legend)
            'floor_dot_shape' => 'round', // round | square (the "dots" floor navigation)
            'floor_nav_pos' => 'auto', // top | middle | bottom; auto = by the look (Appearance::floor_pos())
            'legend_align'  => 'left', // left | center | right (bottom of the plan)
            'legend_style'  => 'panel', // panel | chips = a badge per status | column = vertical list | below = under the image
            'dot_color'     => '#1c1c1c', // kolor kropek (tryb „kropki”) – zmienna --bexp-dot
            // Area highlighting on the plan separately for buildings (estate view), floors (building view) and units (floor plan):
            // on = always visible (otherwise only on hover), fill = opacity in % (hover is always stronger),
            // status = color by availability / status (otherwise one area_color – also for units), line = outline stroke.
            'plan_highlight' => self::HIGHLIGHT_DEFAULTS,
            'currency'      => 'PLN',
            'admin_language' => '', // language of the plugin texts in the admin (Language) – '' = as in WordPress (user profile)
            'front_language' => '', // language of the plugin texts on the site – '' = as in WordPress (site language)
            'number_thousands' => '', // thousands separator (Format::THOUSANDS: space | dot | comma | apostrophe | none) – '' = default for the plugin language
            'number_decimal'   => '', // decimal separator (comma | dot) – '' = default for the plugin language
            'estate_slug'   => sanitize_title(_x('estate', 'URL slug', 'building-explorer')),
            'building_slug' => sanitize_title(_x('building', 'URL slug', 'building-explorer')),
            'unit_slug'     => sanitize_title(_x('unit', 'URL slug', 'building-explorer')),
            'url_hash'      => 'bexp', // prefix in the level / unit URL: #bexp-90 (the old #bexp-… always works – Settings::hash_prefix())
            'statuses'      => array(),
            'contact_shortcode' => '', // unit enquiry form (e.g. [contact-form-7 id="…"]) – empty = no button
            'contact_reserved'  => false, // enquiry button also for reserved units (never for sold ones) – off by default since 2026-12-08
            'unit_sellers'      => true, // salespeople (contact cards) in the unit window / page – off = not shown anywhere
            'unit_standards'    => true, // finish options (standards) in the unit window / page – off = not shown anywhere
            'contact_mode'      => 'form', // form = the form above | text = contact text instead of a form (contact_text)
            'contact_text'      => '', // HTML (wp_kses_post); {unit} = unit name, {link} = unit page; empty = no button
            'appearance'    => array(), // Settings › Appearance: changed --bexp-* variables (Appearance)
            'appearance_template'  => 'graphite', // active appearance template (built-in key or "custom"; old "user-…" = custom)
            'embed_hosts'   => array(), // extra 360° tour domains to embed (Embed) – besides YouTube, Vimeo, Matterport, Kuula, 3D Estate
            'delete_data'   => false,
        );
    }

    /** Przedrostek w adresie (#przedrostek-ID poziomu / lokalu). */
    const HASH_LEGACY = 'bexp';

    public static function hash_prefix(): string
    {
        $prefix = sanitize_title((string) (self::get()['url_hash'] ?? ''));
        return $prefix !== '' ? $prefix : self::HASH_LEGACY;
    }

    /**
     * Default area highlighting: buildings and floors subtle (12%), units stronger (30%) – as before the setting.
     * hover = opacity on hover (always at least 20 points above "fill"), line = outline width in px: 0 none, 1 thin, 2 normal.
     */
    const HIGHLIGHT_DEFAULTS = array(
        'building' => array('on' => true, 'fill' => 12, 'hover' => 50, 'status' => false, 'line' => 2),
        'floor'    => array('on' => true, 'fill' => 12, 'hover' => 50, 'status' => false, 'line' => 2),
        'unit'     => array('on' => true, 'fill' => 30, 'hover' => 50, 'status' => true, 'line' => 2),
    );
    const OUTLINE_WIDTHS = array(0, 1, 2);

    /**
     * Area highlighting (plan_highlight) completed and checked:
     * [building|floor|unit => [on => bool, fill => 0–100, hover => 0–100, status => bool, line => 0|1|2 (px; legacy true = 2, false = 0),
     * counts => bool (availability in the tooltip; buildings / floors only, units always false)]].
     * No "counts" = the legacy show_counts setting (one for both).
     * No "status" for buildings / floors = the legacy
     * area_coloring setting (availability = by availability). Used on save (sanitize) and on the site (Viewer).
     */
    public static function plan_highlight($value = null): array
    {
        $settings = $value === null ? self::get() : null;
        $value    = $settings !== null ? ($settings['plan_highlight'] ?? array()) : $value;
        $value    = is_array($value) ? $value : array();
        $legacy   = ($settings ?? self::get())['area_coloring'] === 'availability';
        $clean    = array();
        foreach (self::HIGHLIGHT_DEFAULTS as $type => $default) {
            $default['status'] = $type === 'unit' ? true : $legacy;
            $default['counts'] = $type !== 'unit' && !empty(($settings ?? self::get())['show_counts']);
            $row          = isset($value[$type]) && is_array($value[$type]) ? $value[$type] + $default : $default;
            $fill         = is_numeric($row['fill']) ? (int) round((float) $row['fill']) : $default['fill'];
            $hover        = is_numeric($row['hover']) ? (int) round((float) $row['hover']) : $default['hover'];
            $line         = is_bool($row['line']) ? ($row['line'] ? 2 : 0) : (int) $row['line'];
            $clean[$type] = array(
                'on'     => !empty($row['on']),
                'fill'   => max(0, min(100, $fill)),
                'hover'  => max(0, min(100, $hover)),
                'status' => !empty($row['status']),
                'line'   => in_array($line, self::OUTLINE_WIDTHS, true) ? $line : $default['line'],
                'counts' => $type !== 'unit' && !empty($row['counts']),
            );
        }
        return $clean;
    }

    /**
     * Availability counters in the tooltip of an area of this type (Plan › Buildings / Floors windows): building | floor;
     * '' = for any of them (the plan needs the counters at all).
     */
    public static function show_counts(string $type = ''): bool
    {
        $highlight = self::plan_highlight();
        if ($type === 'building' || $type === 'floor') {
            return $highlight[$type]['counts'];
        }
        return $highlight['building']['counts'] || $highlight['floor']['counts'];
    }

    /** Whether buildings / floors are colored by availability anywhere (availability data in the plan is needed). */
    public static function areas_by_availability(): bool
    {
        $highlight = self::plan_highlight();
        return $highlight['building']['status'] || $highlight['floor']['status'];
    }

    /**
     * Lowest price in 30 days (Settings › Prices): '' = off, 'reduction' = only next to a reduced price, 'always' = next to every
     * price. Old saves had true / false.
     */
    public static function lowest_price_mode(): string
    {
        $value = self::get()['show_lowest_price'];
        if ($value === 'always' || $value === 'reduction') {
            return $value;
        }
        return ($value === true || $value === 1 || $value === '1') ? 'reduction' : '';
    }

    /**
     * The saved option as an array. get_option() unserializes the whole option on every call (~0.1 ms) – here only when its
     * stored text changes (autoloaded and not filtered; otherwise plain get_option()).
     */
    public static function saved(): array
    {
        static $raw_memo = null;
        static $value_memo = array();
        $all = wp_load_alloptions();
        if (isset($all[self::OPTION]) && !has_filter('pre_option_' . self::OPTION) && !has_filter('option_' . self::OPTION) && !has_filter('pre_option')) {
            $raw = $all[self::OPTION];
            if ($raw !== $raw_memo) {
                $value      = maybe_unserialize($raw);
                $value_memo = is_array($value) ? $value : array();
                $raw_memo   = $raw;
            }
            return $value_memo;
        }
        $saved = get_option(self::OPTION, array());
        return is_array($saved) ? $saved : array();
    }

    /**
     * Ready contact text with the site e-mail ({unit} = the unit name on the site) – the default without Contact Form 7 and
     * the start of an empty contact text field in the settings. '' when the site has no e-mail.
     */
    public static function sample_contact_text(): string
    {
        $email = sanitize_email((string) get_option('admin_email'));
        if ($email === '') {
            return '';
        }
        return '<p>' . sprintf(
            /* translators: %s: e-mail address (link); {unit} stays as it is – it becomes the unit name */
            __('Interested in {unit}? Write to us at %s – we will send you the details and arrange a visit.', 'building-explorer'),
            '<a href="mailto:' . esc_attr($email) . '">' . esc_html($email) . '</a>'
        ) . '</p>';
    }

    public static function get(): array
    {
        $saved = self::saved();
        // Called hundreds of times per page (every unit, price, status): the result is kept while the saved option and
        // what it depends on (plan, language, user, preview parameters) stay the same.
        static $memo = null;
        $context = array(get_locale(), get_current_user_id(), did_action('init'), isset($_GET['bexp_preview']) ? map_deep(wp_unslash($_GET['bexp_preview']), 'sanitize_text_field') : null, isset($_GET['bexp_plan']) ? map_deep(wp_unslash($_GET['bexp_plan']), 'sanitize_text_field') : null); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- cache key only
        
        if ($memo !== null && $memo[0] === $saved && $memo[1] === $context) {
            return $memo[2];
        }
        $merged = array_merge(self::defaults(), is_array($saved) ? $saved : array());
        // Sites saved before the "show_prices" setting existed show their prices as before; a new install saves the key off (Installer).
        if ($saved && !array_key_exists('show_prices', $saved)) {
            $merged['show_prices'] = true;
        }
        // No Contact Form 7, no form shortcode and no choice saved yet: the contact text is the default.
        if (!isset($saved['contact_mode']) && trim((string) $merged['contact_shortcode']) === '' && !\Bexp\Admin\ContactForms::cf7_active()) {
            $merged['contact_mode'] = 'text';
            // … with a ready text (the site e-mail), so "Ask about this unit" works at once – the owner only corrects it.
            if (trim(wp_strip_all_tags((string) $merged['contact_text'])) === '' && !isset($saved['contact_text']) && did_action('init')) {
                $merged['contact_text'] = self::sample_contact_text();
            }
        }
        
        $settings = self::preview_overrides($merged);
        $memo     = array($saved, $context, $settings);
        return $settings;
    }

    /**
     * Page shown in the Plan tab preview frame (?bexp_preview=1, administrator only) – the frame shows only the plan:
     * no units list (also the one below the plan).
     */
    public static function is_preview(): bool
    {
        return !empty($_GET['bexp_preview']) && did_action('init') && current_user_can('manage_options'); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preview view only, nothing saved
    }

    /**
     * Preview in Settings › Appearance (?bexp_preview=1, administrator only): unsaved plan settings from the URL
     * (bexp_plan[floor_nav|status_building|status_floor|status_unit|counts_building|counts_floor]) – the frame reloads after they change. Nothing is saved.
     */
    private static function preview_overrides(array $settings): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- preview view only, nothing saved
        if (empty($_GET['bexp_preview']) || empty($_GET['bexp_plan']) || !is_array($_GET['bexp_plan']) || !did_action('init') || !current_user_can('manage_options')) {
            return $settings;
        }
        $plan = map_deep(wp_unslash($_GET['bexp_plan']), 'sanitize_text_field');
        // phpcs:enable
        foreach (Appearance::LOOK_OPTIONS as $key => $allowed) {
            if (in_array($plan[$key] ?? '', $allowed, true)) {
                $settings[$key] = $plan[$key];
            }
        }
        if (isset($plan['unit_sellers'])) {
            $settings['unit_sellers'] = $plan['unit_sellers'] === '1';
        }
        if (isset($plan['unit_standards'])) {
            $settings['unit_standards'] = $plan['unit_standards'] === '1';
        }
        foreach (array_keys(self::HIGHLIGHT_DEFAULTS) as $type) {
            if (isset($plan['status_' . $type])) {
                $highlight = is_array($settings['plan_highlight'] ?? null) ? $settings['plan_highlight'] : array();
                $row       = isset($highlight[$type]) && is_array($highlight[$type]) ? $highlight[$type] : self::HIGHLIGHT_DEFAULTS[$type];
                $row['status'] = $plan['status_' . $type] === '1';
                $highlight[$type] = $row;
                $settings['plan_highlight'] = $highlight;
            }
        }
        foreach (array('building', 'floor') as $type) {
            if (isset($plan['counts_' . $type])) {
                // Not plan_highlight() here – it reads get(), which comes through this function.
                $highlight = is_array($settings['plan_highlight'] ?? null) ? $settings['plan_highlight'] : array();
                $row       = isset($highlight[$type]) && is_array($highlight[$type]) ? $highlight[$type] : self::HIGHLIGHT_DEFAULTS[$type];
                $row['counts'] = $plan['counts_' . $type] === '1';
                $highlight[$type] = $row;
                $settings['plan_highlight'] = $highlight;
            }
        }
        return $settings;
    }
}
