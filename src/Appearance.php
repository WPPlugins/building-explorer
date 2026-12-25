<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Look without CSS: colors saved as --bexp-* variables, plus the plan navigation look (LOOK_OPTIONS).
 * Colors in three parts, each with its own values of the same variables (viewer.css is not changed) – SCOPES, css_for():
 * - unit:  unit window / unit page, enquiry, gallery (Settings › Unit card),
 * - plan:  the interactive plan – .bexp-viewer (Settings › Plan; + area_color / dot_color),
 * - list:  the units list – .bexp-units (Settings › Units list).
 * A plan / list color missing in a saved template or setting inherits the matching unit color (complete()).
 * Base colors are `hidden` (set only by a template); the panel shows element colors that inherit a base key.
 * Corner radius and labels are fixed in viewer.css (decision 2026-12-05).
 *
 * Templates: builtin_templates() = colors + `list` preset (LIST_KEYS) + `look`; template_keys() = LIST_KEYS + LOOK.
 * A template is a starting point: every color and list / navigation setting can be changed and is saved as it is in the
 * form (save()); changed() = differs from the template; apply(key) = values to save when a template is switched on.
 * A new list setting that depends on the template = add it to LIST_KEYS and to the presets.
 *
 * Only values different from the defaults are added after viewer.css (inline_style()). render_preview() =
 * the admin preview page (?bexp_preview=1, sample estate from Sample, no theme). Test: tools/test-appearance.php.
 */
final class Appearance
{
    /** Elements of each color part. The unit window (.bexp-viewer__modal) sits inside the plan / list, so it is listed in "unit". */
    const SCOPES = array(
        'unit'  => '.bexp-unit, .bexp-viewer__modal, .bexp-contact, .bexp-lightbox',
        'plan'  => '.bexp-viewer',
        'list'  => '.bexp-units',
    );

    /** SCOPES, complete. */
    public static function scopes(): array
    {
        $scopes = self::SCOPES;
        
        return $scopes;
    }

    /** Plan colors – separate settings (Viewer passes them to viewer.js), but part of every template. */
    const PLAN_KEYS = array('area_color', 'dot_color');

    /** Built-in template chosen at start (= the look from viewer.css). */
    const DEFAULT_TEMPLATE = 'graphite';

    public function hooks(): void
    {
        // After bexp-viewer is registered (Viewer::register_assets on wp_enqueue_scripts, default priority).
        add_action('wp_enqueue_scripts', array($this, 'inline_style'), 20);
        // Preview in Settings (frame with the page): without the admin bar.
        add_filter('show_admin_bar', array($this, 'preview_admin_bar'));
        // Previews in Settings (?bexp_preview=1&bexp_view=plan|unit): only the plugin view, without the theme.
        add_action('template_redirect', array($this, 'render_preview'), 0);
    }

    /**
     * Clean preview for the frames in Settings (Plan, Unit card), administrator only: the sample estate (Sample – the same
     * for everyone, also without any data) – only the plan or one unit card, no theme header, footer or CSS, only the
     * plugin styles with the global settings (the frame gets the unsaved colors live from appearance.js).
     */
    public function render_preview(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preview view only, nothing saved
        $view = isset($_GET['bexp_view']) ? sanitize_key(wp_unslash($_GET['bexp_view'])) : '';
        if (!in_array($view, array('plan', 'unit'), true) || !Settings::is_preview()) {
            return;
        }
        if ($view === 'plan') {
            $template = array('viewer.php', Frontend\Viewer::sample_args());
            // Plan only: a click on a unit does not open its window (the Unit card tab has its own preview).
            wp_add_inline_script('bexp-viewer', 'window.bexpViewer.noUnitWindow = true;', 'before');
        } else {
            Frontend\Viewer::enqueue();
            Frontend\Contact::require_dialog();
            $template = array('unit-details.php', array('unit' => Sample::unit(Sample::card_unit()), 'context' => 'page'));
        }

        $css = 'assets/admin/preview.css';
        wp_enqueue_style('bexp-preview', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        // Plugin assets only (+ Contact Form 7 for the enquiry window): the theme ones are dropped from the queues.
        do_action('wp_enqueue_scripts'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the core hook, fired for the preview page
        $own = function ($handle) {
            return strpos($handle, 'bexp') === 0 || strpos($handle, 'contact-form-7') === 0 || strpos($handle, 'wpcf7') === 0;
        };
        $styles  = array_values(array_filter(wp_styles()->queue, $own));
        $scripts = array_values(array_filter(wp_scripts()->queue, $own));
        nocache_headers();
        ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html__('Appearance preview', 'building-explorer'); ?></title>
<?php wp_print_styles($styles); ?>
</head>
<body class="bexp-preview<?php echo UnitData::prices_public() ? '' : ' is-prices-off'; ?>">
<?php
        // The template escapes what it prints (the plan data are JSON in <script type="application/json">).
        if ($view === 'plan') {
            Frontend\Templates::output($template[0], $template[1]);
        } else {
            echo '<div class="bexp-preview__unit">';
            Frontend\Templates::output($template[0], $template[1]);
            echo '</div>';
        }
        (new Frontend\Contact())->render_dialog();
        wp_print_scripts($scripts);
        ?>
</body>
</html>
        <?php
        exit;
    }

    public function preview_admin_bar($show)
    {
        return isset($_GET['bexp_preview']) && current_user_can('manage_options') ? false : $show; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preview appearance only
    }

    /**
     * Fields: key => CSS variable, type, default value (as in viewer.css), group (unit | plan | list), label, inherit (the key
     * a missing value is taken from), hidden (base colors – only templates set them, no dot), target (element of the preview
     * with the dot). Units list and unit card: one color per element (--bexp-list-… / --bexp-unit-…, in viewer.css with
     * the base variable as the fallback), each starting from a base color of the template.
     */
    public static function fields(): array
    {
        static $fields = null;
        if ($fields !== null && did_action('init')) {
            return $fields; // labels are translated – cache only once the language is loaded
        }
        $base = array(
            'accent' => '#1c1c1c', 'text_strong' => '#1c1c1c', 'muted' => '#7c7c78', 'line' => '#1c1c1c', 'border' => '#e3e2de',
            'surface' => '#ffffff', 'tint' => '#f1efea', 'soft' => '#f6f5f2', 'promo' => '#b5482b',
        );
        $out = array();
        // Base colors: set by the color templates, not shown in the panel (hidden) – every element color starts from one of them.
        $vars = array('accent' => '--bexp-accent', 'text_strong' => '--bexp-text-strong', 'muted' => '--bexp-muted', 'line' => '--bexp-line',
            'border' => '--bexp-border', 'surface' => '--bexp-surface', 'tint' => '--bexp-tint', 'soft' => '--bexp-soft');
        foreach ($vars as $key => $var) {
            $out[$key] = array('var' => $var, 'type' => 'color', 'default' => $base[$key], 'group' => 'unit', 'label' => $key, 'description' => '', 'hidden' => true);
        }
        $out['promo'] = array('var' => '--bexp-promo', 'type' => 'color', 'default' => $base['promo'], 'group' => 'unit', 'label' => __('Promotion', 'building-explorer'), 'description' => __('Promotion badge next to the price.', 'building-explorer'), 'target' => '.bexp-unit__price-promo');
        // Plan.
        $plan = array(
            'plan_accent'      => array('--bexp-accent', 'accent', __('Accent', 'building-explorer'), __('Arrows, buttons on hover, keyboard focus.', 'building-explorer')),
            'plan_text_strong' => array('--bexp-text-strong', 'text_strong', __('Main text', 'building-explorer'), __('Names, legend, tooltips, buttons.', 'building-explorer')),
            'plan_muted'       => array('--bexp-muted', 'muted', __('Secondary text', 'building-explorer'), __('Breadcrumbs, unit counts, tooltip details.', 'building-explorer')),
            'plan_border'      => array('--bexp-border', 'border', __('Dividing lines', 'building-explorer'), __('Button and tooltip borders.', 'building-explorer')),
            'plan_surface'     => array('--bexp-surface', 'surface', __('Buttons and tooltip background', 'building-explorer'), ''),
        );
        foreach ($plan as $key => $p) {
            $out[$key] = array('var' => $p[0], 'type' => 'color', 'default' => $base[$p[1]], 'group' => 'plan', 'label' => $p[2], 'description' => $p[3], 'inherit' => $p[1]);
        }
        // Units list: base colors of the list (hidden) …
        foreach ($vars as $key => $var) {
            $out['list_' . $key] = array('var' => $var, 'type' => 'color', 'default' => $base[$key], 'group' => 'list', 'label' => 'list_' . $key, 'description' => '', 'inherit' => $key, 'hidden' => true);
        }
        $out['list_promo'] = array('var' => '--bexp-promo', 'type' => 'color', 'default' => $base['promo'], 'group' => 'list', 'label' => __('Promotion', 'building-explorer'), 'description' => __('Badge and highlight of promotional units.', 'building-explorer'), 'inherit' => 'promo', 'target' => '.bexp-lp__promo');
        // … and one color per element (viewer.css: var(--bexp-list-…, var(<base>))). [variable, base key or #hex, label, dot on the sketch]
        $elements = array(
            // Plan navigation (top navigation, floors, legend) – viewer.css: var(--bexp-nav-…, panel / text / accent).
            'plan' => array(
                'nav_bg'          => array('nav-bg', 'plan_surface', __('Navigation – background', 'building-explorer'), '.bexp-viewer__nav:not([hidden]), .bexp-viewer__floors ol, .bexp-viewer__floors.is-select'),
                'nav_text'        => array('nav-text', 'plan_text_strong', __('Navigation – text', 'building-explorer'), '.bexp-viewer__title, .bexp-viewer__floors-item:not(.is-active)'),
                'nav_muted'       => array('nav-muted', 'plan_muted', __('Navigation – breadcrumbs', 'building-explorer'), '.bexp-viewer__crumbs:not([hidden]) a'),
                'nav_active'      => array('nav-active', 'plan_accent', __('Navigation – current floor', 'building-explorer'), '.bexp-viewer__floors-item.is-active'),
                'nav_active_text' => array('nav-active-text', '#ffffff', __('Navigation – current floor text', 'building-explorer'), ''),
            ),
            'list' => array(
                'list_filters_bg'       => array('list-filters-bg', 'list_tint', __('Filters – panel background', 'building-explorer'), '.bexp-lp__filters'),
                'list_label'            => array('list-label', 'list_muted', __('Filters – labels', 'building-explorer'), '.bexp-lp__field > span, .bexp-lp__sortby > span'),
                'list_field_bg'         => array('list-field-bg', 'list_surface', __('Fields – background', 'building-explorer'), '.bexp-lp__select, .bexp-lp__toggle'),
                'list_field_border'     => array('list-field-border', 'list_border', __('Fields – border', 'building-explorer'), '.bexp-lp__select, .bexp-lp__toggle'),
                'list_field_text'       => array('list-field-text', 'list_text_strong', __('Fields – text', 'building-explorer'), '.bexp-lp__select, .bexp-lp__toggle'),
                'list_field_hover'      => array('list-field-hover', 'list_muted', __('Fields – border on hover', 'building-explorer'), '.bexp-lp__select'),
                'list_field_focus'      => array('list-field-focus', 'list_line', __('Fields – active field and open list', 'building-explorer'), ''),
                'list_field_hover_bg'   => array('list-field-hover-bg', 'list_soft', __('Drop-down list – option on hover', 'building-explorer'), ''),
                'list_check'            => array('list-check', 'list_accent', __('Ticked boxes and switches', 'building-explorer'), ''),
                'list_check_text'       => array('list-check-text', '#ffffff', __('Switch on – text', 'building-explorer'), ''),
                'list_check_border'     => array('list-check-border', 'list_line', __('Tick boxes – border', 'building-explorer'), ''),
                'list_slider'           => array('list-slider', 'list_accent', __('Slider – chosen range', 'building-explorer'), ''),
                'list_slider_track'     => array('list-slider-track', 'list_border', __('Slider – track', 'building-explorer'), ''),
                'list_slider_handle'    => array('list-slider-handle', 'list_line', __('Slider – handle border', 'building-explorer'), ''),
                'list_slider_handle_bg' => array('list-slider-handle-bg', 'list_surface', __('Slider – handle', 'building-explorer'), ''),
                'list_chip_bg'          => array('list-chip-bg', 'list_surface', __('Active filters – background', 'building-explorer'), '.bexp-lp__chip'),
                'list_chip_border'      => array('list-chip-border', 'list_border', __('Active filters – border', 'building-explorer'), '.bexp-lp__chip'),
                'list_chip_text'        => array('list-chip-text', 'list_text_strong', __('Active filters – text', 'building-explorer'), '.bexp-lp__chip'),
                'list_link'             => array('list-link', 'list_muted', __('Links (copy link, clear filters)', 'building-explorer'), '.bexp-lp__link'),
                'list_count'            => array('list-count', 'list_muted', __('Number of units', 'building-explorer'), '.bexp-lp__count'),
                'list_th'               => array('list-th', 'list_muted', __('Column headings', 'building-explorer'), '.bexp-lp__table thead th:not([hidden])'),
                'list_th_line'          => array('list-th-line', 'list_line', __('Line below the headings', 'building-explorer'), '.bexp-lp__table thead th:not([hidden]) + th'),
                'list_row_line'         => array('list-row-line', 'list_border', __('Lines between rows', 'building-explorer'), '.bexp-lp__table tbody tr:not([hidden]) td + td'),
                'list_row_hover'        => array('list-row-hover', 'list_soft', __('Row under the mouse', 'building-explorer'), '.bexp-lp__table tbody tr:not([hidden])'),
                'list_row_bg'           => array('list-row-bg', 'list_surface', __('Rows on a phone – background', 'building-explorer'), ''),
                'list_title'            => array('list-title', 'list_text_strong', __('Unit name', 'building-explorer'), '.bexp-lp__table tbody .is-title'),
                'list_value'            => array('list-value', 'list_text_strong', __('Values in the table', 'building-explorer'), '.bexp-lp__table tbody td[data-bexp-pc="area"]'),
                'list_price'            => array('list-price', 'list_text_strong', __('Price', 'building-explorer'), '.bexp-lp__table tbody td[data-bexp-pc="price"]'),
                'list_old'              => array('list-old', 'list_muted', __('Old price (crossed out)', 'building-explorer'), '.bexp-lp s'),
                'list_m2'               => array('list-m2', 'list_muted', __('Price per m² and notes', 'building-explorer'), ''),
                'list_promo_text'       => array('list-promo-text', '#ffffff', __('Promotion – badge text', 'building-explorer'), '.bexp-lp__promo'),
                'list_btn_bg'           => array('list-btn-bg', 'list_surface', __('Buttons and page numbers – background', 'building-explorer'), '.bexp-lp__page:not(.is-current), .bexp-lp__more, .bexp-lp__history'),
                'list_btn_border'       => array('list-btn-border', 'list_border', __('Buttons and page numbers – border', 'building-explorer'), '.bexp-lp__page:not(.is-current), .bexp-lp__more'),
                'list_btn_text'         => array('list-btn-text', 'list_text_strong', __('Buttons and page numbers – text', 'building-explorer'), '.bexp-lp__page:not(.is-current), .bexp-lp__more, .bexp-lp__history'),
                'list_btn_hover'        => array('list-btn-hover', 'list_line', __('Page numbers – border on hover', 'building-explorer'), '.bexp-lp__page:not(.is-current)'),
                'list_btn_active'       => array('list-btn-active', 'list_accent', __('Current page and buttons on hover', 'building-explorer'), '.bexp-lp__page.is-current'),
                'list_btn_active_text'  => array('list-btn-active-text', '#ffffff', __('Current page – text', 'building-explorer'), '.bexp-lp__page.is-current'),
                'list_linked'           => array('list-linked', 'list_accent', __('Unit pointed on the plan', 'building-explorer'), ''),
            ),
            'unit' => array(
                'unit_window_bg'          => array('unit-window-bg', 'surface', __('Window – background', 'building-explorer'), ''),
                'unit_close_bg'           => array('unit-close-bg', 'surface', __('Window – close button', 'building-explorer'), ''),
                'unit_close_text'         => array('unit-close-text', 'text_strong', __('Window – close icon', 'building-explorer'), ''),
                'unit_header_line'        => array('unit-header-line', 'border', __('Header – line below', 'building-explorer'), '.bexp-unit__header'),
                'unit_eyebrow'            => array('unit-eyebrow', 'muted', __('Header – type and location', 'building-explorer'), '.bexp-unit__eyebrow'),
                'unit_title'              => array('unit-title', 'text_strong', __('Unit name', 'building-explorer'), '.bexp-unit__title'),
                'unit_status_border'      => array('unit-status-border', 'border', __('Status – border', 'building-explorer'), '.bexp-unit__status'),
                'unit_status_text'        => array('unit-status-text', 'text_strong', __('Status – text', 'building-explorer'), '.bexp-unit__status'),
                'unit_back'               => array('unit-back', 'muted', __('Link back to the investment', 'building-explorer'), '.bexp-unit__back'),
                'unit_price_bg'           => array('unit-price-bg', 'tint', __('Price box – background', 'building-explorer'), '.bexp-unit__price'),
                'unit_price_label'        => array('unit-price-label', 'muted', __('Price box – label', 'building-explorer'), '.bexp-unit__price-label'),
                'unit_price'              => array('unit-price', 'text_strong', __('Price', 'building-explorer'), '.bexp-unit__price-value'),
                'unit_price_old'          => array('unit-price-old', 'muted', __('Old price (crossed out)', 'building-explorer'), '.bexp-unit__price-old'),
                'unit_price_m2'           => array('unit-price-m2', 'muted', __('Price per m²', 'building-explorer'), '.bexp-unit__price-m2'),
                'unit_promo_text'         => array('unit-promo-text', '#ffffff', __('Promotion – badge text', 'building-explorer'), '.bexp-unit__price-promo'),
                'unit_fact_bg'            => array('unit-fact-bg', 'surface', __('Key parameters – background', 'building-explorer'), '.bexp-unit__fact'),
                'unit_fact_border'        => array('unit-fact-border', 'border', __('Key parameters – border', 'building-explorer'), '.bexp-unit__fact'),
                'unit_fact_label'         => array('unit-fact-label', 'muted', __('Key parameters – labels', 'building-explorer'), '.bexp-unit__fact dt'),
                'unit_fact_value'         => array('unit-fact-value', 'text_strong', __('Key parameters – values', 'building-explorer'), '.bexp-unit__fact dd'),
                'unit_param_label'        => array('unit-param-label', 'muted', __('Details – labels', 'building-explorer'), '.bexp-unit__param dt'),
                'unit_param_value'        => array('unit-param-value', 'text_strong', __('Details – values', 'building-explorer'), '.bexp-unit__param dd'),
                'unit_param_line'         => array('unit-param-line', 'border', __('Details – lines', 'building-explorer'), '.bexp-unit__param'),
                'unit_primary_bg'         => array('unit-primary-bg', 'accent', __('Main button – background', 'building-explorer'), '.bexp-unit__btn--primary'),
                'unit_primary_text'       => array('unit-primary-text', '#ffffff', __('Main button – text', 'building-explorer'), '.bexp-unit__btn--primary'),
                'unit_primary_hover_bg'   => array('unit-primary-hover-bg', 'surface', __('Main button – background on hover', 'building-explorer'), '.bexp-unit__btn--primary'),
                'unit_primary_hover_text' => array('unit-primary-hover-text', 'accent', __('Main button – text on hover', 'building-explorer'), '.bexp-unit__btn--primary'),
                'unit_btn_bg'             => array('unit-btn-bg', 'surface', __('Buttons – background', 'building-explorer'), '.bexp-unit__btn:not(.bexp-unit__btn--primary), .bexp-unit__history'),
                'unit_btn_border'         => array('unit-btn-border', 'line', __('Buttons – border', 'building-explorer'), '.bexp-unit__btn:not(.bexp-unit__btn--primary)'),
                'unit_btn_text'           => array('unit-btn-text', 'text_strong', __('Buttons – text', 'building-explorer'), '.bexp-unit__btn:not(.bexp-unit__btn--primary), .bexp-unit__history'),
                'unit_btn_hover_bg'       => array('unit-btn-hover-bg', 'accent', __('Buttons – background on hover', 'building-explorer'), '.bexp-unit__btn:not(.bexp-unit__btn--primary)'),
                'unit_btn_hover_text'     => array('unit-btn-hover-text', '#ffffff', __('Buttons – text on hover', 'building-explorer'), '.bexp-unit__btn:not(.bexp-unit__btn--primary)'),
                'unit_media_bg'           => array('unit-media-bg', 'soft', __('Images – background', 'building-explorer'), '.bexp-unit__stage, .bexp-unit__thumb'),
                'unit_thumb_active'       => array('unit-thumb-active', 'accent', __('Chosen thumbnail', 'building-explorer'), '.bexp-unit__thumb[aria-current="true"]'),
                'unit_caption_bg'         => array('unit-caption-bg', 'surface', __('Image captions – background', 'building-explorer'), '.bexp-unit__stage-caption, .bexp-unit__thumb-label'),
                'unit_caption_text'       => array('unit-caption-text', 'text_strong', __('Image captions – text', 'building-explorer'), '.bexp-unit__stage-caption, .bexp-unit__thumb-label'),
                'unit_section_title'      => array('unit-section-title', 'text_strong', __('Section titles', 'building-explorer'), '.bexp-unit__section-title, .bexp-unit__standard-title'),
                'unit_section_link'       => array('unit-section-link', 'muted', __('Section links', 'building-explorer'), '.bexp-unit__section-link'),
                'unit_section_link_strong' => array('unit-section-link-strong', 'text_strong', __('“Show more” link', 'building-explorer'), '.bexp-unit__more'),
                'unit_section_line'       => array('unit-section-line', 'border', __('Section lines', 'building-explorer'), '.bexp-unit__section, .bexp-unit__docs, .bexp-unit__footer'),
                'unit_doc_text'           => array('unit-doc-text', 'text_strong', __('Documents – names', 'building-explorer'), '.bexp-unit__doc'),
                'unit_doc_type'           => array('unit-doc-type', 'muted', __('Documents – file type', 'building-explorer'), '.bexp-unit__doc-type'),
                'unit_doc_hover'          => array('unit-doc-hover', 'soft', __('Documents – row on hover', 'building-explorer'), '.bexp-unit__doc'),
                'unit_note'               => array('unit-note', 'muted', __('Descriptions and notes', 'building-explorer'), '.bexp-unit__section-note, .bexp-unit__standard-text, .bexp-unit__owner'),
                'unit_standard_bg'        => array('unit-standard-bg', 'surface', __('Finish standards – background', 'building-explorer'), '.bexp-unit__standard'),
                'unit_standard_border'    => array('unit-standard-border', 'border', __('Finish standards – border', 'building-explorer'), '.bexp-unit__standard'),
                'unit_badge_bg'           => array('unit-badge-bg', 'tint', __('Finish standards – price badge', 'building-explorer'), '.bexp-unit__standard-rate'),
                'unit_badge_text'         => array('unit-badge-text', 'text_strong', __('Finish standards – badge text', 'building-explorer'), '.bexp-unit__standard-rate'),
                'unit_sold_bg'            => array('unit-sold-bg', 'tint', __('Sold unit notice – background', 'building-explorer'), '.bexp-unit__sold'),
                'unit_sold_text'          => array('unit-sold-text', 'text_strong', __('Sold unit notice – text', 'building-explorer'), '.bexp-unit__sold'),
                'unit_package_bg'         => array('unit-package-bg', 'soft', __('Accessory units – background', 'building-explorer'), '.bexp-unit__package'),
            ),
        );
        
        foreach ($elements as $group => $list) {
            foreach ($list as $key => $e) {
                $from  = $e[1];
                $field = array('var' => '--bexp-' . $e[0], 'type' => 'color', 'group' => $group, 'label' => $e[2], 'description' => '', 'target' => $e[3]);
                if ($from[0] === '#') {
                    $field['default'] = $from;
                } else {
                    $field['default'] = $out[$from]['default'];
                    $field['inherit'] = $from;
                }
                $out[$key] = $field;
            }
        }
        if (did_action('init')) {
            $fields = $out;
        }
        return $out;
    }

    /** Plan colors kept as their own settings: key => [label, description, variable on .bexp-viewer]. */
    public static function plan_fields(): array
    {
        return array(
            'area_color' => array(__('Highlight color', 'building-explorer'), __('Outlines and highlight of buildings, floors and units, when not colored by availability / status.', 'building-explorer'), '--bexp-area'),
            'dot_color'  => array(__('Dot color', 'building-explorer'), __('Floor dots (navigation “Dots”).', 'building-explorer'), '--bexp-dot'),
        );
    }

    /**
     * Full set of template values: appearance fields + plan colors.
     */
    public static function defaults(): array
    {
        $values = array_map(function ($field) {
            return $field['default'];
        }, self::fields());
        foreach (self::PLAN_KEYS as $key) {
            $values[$key] = Settings::defaults()[$key];
        }
        return $values;
    }

    /**
     * Partial values (template, saved setting) → full set: a missing plan / list color = the unit color of the same values
     * (templates and settings from before the split look the same), the rest – defaults.
     */
    public static function complete(array $values): array
    {
        foreach (self::fields() as $key => $field) {
            if (!array_key_exists($key, $values) && isset($field['inherit']) && array_key_exists($field['inherit'], $values)) {
                $values[$key] = $values[$field['inherit']];
            }
        }
        return array_intersect_key(array_merge(self::defaults(), $values), self::defaults());
    }

    /**
     * Plan navigation look – part of the templates too (key => allowed values, the first = default).
     */
    const LOOK_OPTIONS = array(
        'nav_style'      => array('panel', 'bar', 'pill', 'above'),
        'nav_align'      => array('left', 'center', 'full'),
        'nav_shape'      => array('square', 'rounded', 'pill'),
        'nav_size'       => array('medium', 'small', 'large'),
        'floor_nav'      => array('buttons', 'dots', 'elevator', 'tabs', 'select'),
        'floor_nav_side' => array('right', 'left'),
        'floor_nav_pos'  => array('auto', 'top', 'middle', 'bottom'),
        'floor_nav_size' => array('medium', 'small', 'large'),
        'floor_dot_shape' => array('round', 'square'),
        'legend_style'   => array('panel', 'chips', 'column', 'below'),
        'legend_align'   => array('left', 'center', 'right'),
    );
    /** Everything a template sets besides the colors: the units list setup and the plan navigation look. */
    public static function template_keys(): array
    {
        return array_merge(self::list_keys(), array_keys(self::LOOK_OPTIONS));
    }

    /**
     * Height of the floor navigation on the plan: top / middle / bottom; "auto" (saved before the setting existed) = by the
     * look – dots and the elevator in the middle, the others at the top.
     */
    public static function floor_pos(string $floor_nav, string $pos): string
    {
        if (in_array($pos, array('top', 'middle', 'bottom'), true)) {
            return $pos;
        }
        return in_array($floor_nav, array('dots', 'elevator'), true) ? 'middle' : 'top';
    }

    public static function list_keys(): array
    {
        $keys = self::LIST_KEYS;
        
        return $keys;
    }

    

    /** List settings that belong to a template (filters, columns, sorting…) – a template is the starting point, every one can be changed. */
    const LIST_KEYS = array('list_filters', 'list_columns', 'list_col_title', 'list_default_sort', 'list_pagination', 'list_per_page');

    /**
     * Built-in templates (read-only): colors + the units list setup (filters, columns, sorting, splitting).
     * Missing values = defaults. The presets follow what developer
     * sites do (research 2026-12-05, themes/plugintest/badanie-wyszukiwarek.md).
     */
    public static function builtin_templates(): array
    {
        // Built once per language (called many times per page: the cards, the pickers).
        static $memo = array();
        $lang = get_locale();
        
        if (isset($memo[$lang])) {
            return $memo[$lang];
        }
        $t = array(
            // Classic: type, rooms, area, price, status – the most common set on developer sites.
            'graphite'   => array(__('Graphite', 'building-explorer'), array(), array(
                'list_filters' => array('type', 'rooms', 'area', 'price', 'status', 'sort'),
                'list_columns' => array('level', 'rooms', 'area', 'price', 'status'),
                'list_default_sort' => 'price-asc', 'list_pagination' => 'more', 'list_per_page' => 30,
            ), __('Classic list: type, rooms, area, price and status filters; table.', 'building-explorer')),
            // Minimal: three filters (rooms, price, sorting) – small estates, as on the sites of big builders.
            'sand'       => array(__('Warm sand', 'building-explorer'), array(
                'accent' => '#8a6a3f', 'text_strong' => '#2b2622', 'muted' => '#8b8178', 'line' => '#2b2622', 'border' => '#e7e0d6',
                'surface' => '#fffdf9', 'tint' => '#f4ede2', 'soft' => '#f8f3ec',
                'area_color' => '#8a6a3f', 'dot_color' => '#8a6a3f',
            ), array(
                'list_filters' => array('rooms', 'price', 'sort'),
                'list_columns' => array('rooms', 'area', 'price', 'status'),
                'list_default_sort' => 'price-asc', 'list_pagination' => 'none', 'list_per_page' => 30,
            ), __('Minimal: only rooms, price and sorting; the whole list at once.', 'building-explorer')),
            // High end: no building / type clutter, the priciest first, no sorting field.
            'navy'       => array(__('Navy & gold', 'building-explorer'), array(
                'accent' => '#0f1b33', 'text_strong' => '#0f1b33', 'muted' => '#5f6672', 'line' => '#0f1b33', 'border' => '#e6e2da',
                'surface' => '#ffffff', 'tint' => '#f3eee4', 'soft' => '#f8f7f5',
                'area_color' => '#a18855', 'dot_color' => '#a18855',
            ), array(
                'list_filters' => array('rooms', 'area', 'price', 'status'),
                'list_columns' => array('level', 'rooms', 'area', 'price', 'status'),
                'list_default_sort' => 'price-desc', 'list_pagination' => 'none', 'list_per_page' => 30,
            ), __('High end: rooms, area, price and status; the most expensive units first.', 'building-explorer')),
            // Family: houses and flats with gardens, balconies, terraces.
            'forest'     => array(__('Forest', 'building-explorer'), array(
                'accent' => '#2f5d50', 'text_strong' => '#1e2b26', 'muted' => '#6f7c76', 'line' => '#2f5d50', 'border' => '#dde5e0',
                'surface' => '#ffffff', 'tint' => '#edf2ee', 'soft' => '#f3f6f3',
                'area_color' => '#2f5d50', 'dot_color' => '#2f5d50',
            ), array(
                'list_filters' => array('type', 'rooms', 'features', 'area', 'status', 'sort'),
                'list_columns' => array('type', 'rooms', 'area', 'completion', 'price', 'status'),
                'list_default_sort' => 'area-asc', 'list_pagination' => 'pages', 'list_per_page' => 20,
            ), __('Family: type, rooms, balcony / terrace / garden, area and status; page numbers.', 'building-explorer')),
            // Estate with several buildings: building, storey, promotions (Lokum, Marvipol, Archicom).
            'terracotta' => array(__('Terracotta', 'building-explorer'), array(
                'accent' => '#b5543a', 'text_strong' => '#2a211d', 'muted' => '#857870', 'line' => '#2a211d', 'border' => '#ebe2dc',
                'surface' => '#fffaf7', 'tint' => '#f6ece5', 'soft' => '#f9f2ed',
                'area_color' => '#b5543a', 'dot_color' => '#b5543a',
            ), array(
                'list_filters' => array('building', 'level', 'rooms', 'area', 'price', 'status', 'promo', 'sort'),
                'list_columns' => array('building', 'level', 'rooms', 'area', 'price', 'status'),
                'list_default_sort' => 'price-asc', 'list_pagination' => 'pages', 'list_per_page' => 20,
            ), __('Estate with several buildings: building, storey, promotions, price and area; page numbers.', 'building-explorer')),
            // Budget search (Robyg style): budget, size, rooms – no sorting field; status column (basic columns in every template – 2026-12-12).
            'slate'      => array(__('Slate', 'building-explorer'), array(
                'accent' => '#3b4a5c', 'text_strong' => '#1c2733', 'muted' => '#68778a', 'line' => '#8795a6', 'border' => '#dfe4ea',
                'surface' => '#ffffff', 'tint' => '#eef1f5', 'soft' => '#f5f7f9',
                'area_color' => '#3b4a5c', 'dot_color' => '#3b4a5c',
            ), array(
                'list_filters' => array('rooms', 'area', 'price'),
                'list_columns' => array('level', 'rooms', 'area', 'price', 'status'),
                'list_default_sort' => 'price-asc', 'list_pagination' => 'none', 'list_per_page' => 30,
            ), __('Budget search: rooms, area and price filters only.', 'building-explorer')),
            // Investor (Nickel style): exposure, completion date, price history – for buyers who compare numbers.
            'bordeaux'   => array(__('Bordeaux', 'building-explorer'), array(
                'accent' => '#7a2e3a', 'text_strong' => '#2a1a1d', 'muted' => '#86747a', 'line' => '#2a1a1d', 'border' => '#eadfe1',
                'surface' => '#ffffff', 'tint' => '#f6ecee', 'soft' => '#faf4f5',
                'area_color' => '#7a2e3a', 'dot_color' => '#7a2e3a',
            ), array(
                'list_filters' => array('building', 'level', 'exposure', 'completion', 'area', 'price', 'status'),
                'list_columns' => array('building', 'level', 'rooms', 'area', 'completion', 'price', 'history', 'status'),
                'list_default_sort' => 'level-asc', 'list_pagination' => 'pages', 'list_per_page' => 30,
            ), __('Investor: storey, exposure, completion date, price history; page numbers.', 'building-explorer')),
        );
        $list_defaults = array('list_col_title' => true) + array_intersect_key(Settings::defaults(), array_flip(self::template_keys()));
        
        // Plan navigation of each template: [top navigation, floor navigation, shape, size, alignment, floor side, legend, floor height,
        // floor size, legend style].
        $look = array(
            'graphite'   => array('panel', 'buttons', 'square', 'medium', 'left', 'right', 'left', 'top', 'medium', 'panel'),
            'sand'       => array('panel', 'dots', 'rounded', 'medium', 'left', 'right', 'left', 'middle', 'medium', 'chips'),
            'navy'       => array('above', 'elevator', 'square', 'medium', 'left', 'right', 'left', 'middle', 'medium', 'below'),
            'forest'     => array('pill', 'dots', 'pill', 'medium', 'left', 'right', 'left', 'middle', 'large', 'chips'),
            'terracotta' => array('bar', 'tabs', 'rounded', 'medium', 'left', 'right', 'left', 'top', 'medium', 'panel'),
            'slate'      => array('bar', 'select', 'square', 'small', 'left', 'right', 'right', 'top', 'small', 'column'),
            'bordeaux'   => array('panel', 'elevator', 'rounded', 'medium', 'left', 'left', 'right', 'middle', 'medium', 'column'),
        );
        
        $out = array();
        foreach ($t as $key => $template) {
            $out[$key] = array(
                'label'   => $template[0],
                'builtin' => true,
                'values'  => self::complete($template[1]),
                'list'    => array_merge($list_defaults, $template[2], isset($look[$key]) ? array_combine(array('nav_style', 'floor_nav', 'nav_shape', 'nav_size', 'nav_align', 'floor_nav_side', 'legend_align', 'floor_nav_pos', 'floor_nav_size', 'legend_style'), $look[$key]) : array()),
                'note'    => $template[3],
            );
        }
        return $memo[$lang] = $out;
    }

    /**
     * List setup of a template, complete (missing = defaults).
     */
    public static function complete_list(array $list): array
    {
        $defaults = array('list_col_title' => true) + array_intersect_key(Settings::defaults(), array_flip(self::template_keys()));
        
        $out = array_merge($defaults, array_intersect_key($list, $defaults));
        foreach (self::LOOK_OPTIONS as $key => $allowed) {
            $out[$key] = in_array($out[$key], $allowed, true) ? $out[$key] : $allowed[0];
        }
        // null = all (the state after installation); the order of the options – so two lists compare equal.
        foreach (array('list_filters' => \Bexp\Frontend\UnitsList::filter_options(), 'list_columns' => \Bexp\Frontend\UnitsList::column_options()) as $key => $all) {
            $out[$key] = is_array($out[$key]) ? array_values(array_intersect(array_keys($all), $out[$key])) : array_keys($all);
        }
        $out['list_per_page'] = (int) $out['list_per_page'];
        return $out;
    }

    /** The templates to choose from. */
    public static function templates(?array $settings = null): array
    {
        $templates = self::builtin_templates();
        
        return $templates;
    }

    /**
     * The settings to write when a template is switched on: its colors and its list setup.
     */
    public static function apply(string $key, ?array $settings = null): array
    {
        $template = self::templates($settings)[$key] ?? null;
        if (!$template) {
            return array();
        }
        $out = array('appearance_template' => $key, 'appearance' => array_intersect_key($template['values'], self::fields()));
        foreach (self::PLAN_KEYS as $plan) {
            $out[$plan] = $template['values'][$plan];
        }
        return array_merge($out, $template['list']);
    }
    /**
     * Active template (when the saved one is gone – the default).
     */
    public static function active_template(?array $settings = null): string
    {
        $settings = $settings ?? Settings::get();
        $key      = (string) ($settings['appearance_template'] ?? self::DEFAULT_TEMPLATE);
        
        return isset(self::templates($settings)[$key]) ? $key : self::DEFAULT_TEMPLATE;
    }

    /**
     * Current appearance (full set of values): saved fields + plan colors.
     */
    public static function current(?array $settings = null): array
    {
        $settings = $settings ?? Settings::get();
        $values   = self::complete(self::saved($settings));
        foreach (self::PLAN_KEYS as $key) {
            $values[$key] = $settings[$key] ?? $values[$key];
        }
        return $values;
    }

    /**
     * A single value (color or number) – cleaned; null = invalid.
     */
    private static function clean_value(string $key, $raw)
    {
        $fields = self::fields();
        if (isset($fields[$key]) && $fields[$key]['type'] === 'range') {
            $field = $fields[$key];
            return is_numeric($raw) ? round(min($field['max'], max($field['min'], (float) $raw)), 2) : null;
        }
        $color = sanitize_hex_color(strtolower(trim((string) $raw)));
        return $color ? $color : null;
    }

    /**
     * Full set of values from the form; missing / invalid ones – from $base.
     */
    public static function clean_values($input, array $base): array
    {
        $input  = is_array($input) ? $input : array();
        $values = array();
        foreach ($base as $key => $fallback) {
            $value        = array_key_exists($key, $input) ? self::clean_value($key, $input[$key]) : null;
            $values[$key] = $value ?? $fallback;
        }
        return $values;
    }

    public static function same(array $a, array $b): bool
    {
        foreach (self::defaults() as $key => $unused) {
            $x = $a[$key] ?? null;
            $y = $b[$key] ?? null;
            if (is_numeric($x) && is_numeric($y) ? abs((float) $x - (float) $y) > 0.0001 : strtolower((string) $x) !== strtolower((string) $y)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Saving the look (from Admin\Settings::sanitize). The form sends the chosen template and all values. The same template
     * as before = the colors and the list setup from the form (a template is only the starting point); another one switched
     * on, or "Restore the template" (appearance_reset) = the values of that template.
     * Returns the setting keys: appearance_template, appearance (all values – the CSS on the site gets only the differences
     * from the defaults), area_color, dot_color and the list / navigation setup (template_keys()).
     *
     * @param array $input form data (the whole bexp_settings array)
     * @param array $old   current settings
     * @param array $list  the list / navigation setup from the form (already validated)
     */
    public static function save(array $input, array $old, array $list = array()): array
    {
        $templates = self::templates($old);
        $active    = self::active_template($old);
        $key       = isset($input['appearance_template']) ? sanitize_key((string) $input['appearance_template']) : $active;
        $key       = isset($templates[$key]) ? $key : $active;
        $base      = $templates[$key]['values'];
        $base_list = self::complete_list($templates[$key]['list']);
        $reset     = $key !== $active || !empty($input['appearance_reset']);

        // Appearance fields are in bexp_settings[appearance][…], plan colors – in bexp_settings[area_color] / [dot_color].
        $raw = is_array($input['appearance'] ?? null) ? $input['appearance'] : array();
        foreach (self::PLAN_KEYS as $plan) {
            if (isset($input[$plan])) {
                $raw[$plan] = $input[$plan];
            }
        }
        $values   = $reset ? $base : self::clean_values($raw, self::current($old));
        $list_out = $reset ? $base_list : self::complete_list(array_merge($base_list, $list));
        $extra    = array();
        

        // All values (not only the changed ones): a plan / list color equal to the default must not inherit the unit color.
        return array_merge($list_out, $extra, array(
            'appearance_template' => $key,
            'appearance'          => array_intersect_key($values, self::fields()),
            'area_color'          => $values['area_color'],
            'dot_color'           => $values['dot_color'],
        ));
    }

    /** Whether the colors or the list / navigation setup saved now differ from the active template. */
    public static function changed(?array $settings = null): bool
    {
        $settings = $settings ?? Settings::get();
        $template = self::templates($settings)[self::active_template($settings)];
        return !self::same(self::current($settings), $template['values']) || self::complete_list($settings) !== self::complete_list($template['list']);
    }

    /**
     * Saved values – key => value (all of them since 2026-12-05; before – only the changed ones, the rest inherited / default).
     */
    public static function saved(?array $settings = null): array
    {
        $saved = ($settings ?? Settings::get())['appearance'] ?? array();
        return is_array($saved) ? array_intersect_key($saved, self::fields()) : array();
    }

    /**
     * Value to show in the admin (saved, inherited or default).
     */
    public static function value(string $key)
    {
        return self::current()[$key] ?? (self::fields()[$key]['default'] ?? '');
    }

    /**
     * Variable declarations for the given values (e.g. "--bexp-accent: #0a5; --bexp-promo: #c00;"). With $group – only the
     * fields of that part (one part = each variable once).
     */
    public static function declarations(array $values, string $group = ''): string
    {
        $fields = self::fields();
        $out    = array();
        foreach ($values as $key => $value) {
            if (!isset($fields[$key]) || ($group !== '' && $fields[$key]['group'] !== $group)) {
                continue;
            }
            $field = $fields[$key];
            $out[] = $field['var'] . ': ' . ($field['type'] === 'color' ? $value : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') . $field['unit']) . ';';
        }
        return implode(' ', $out);
    }

    /**
     * CSS of the given values: every part on its own elements, only values different from the defaults (viewer.css).
     */
    public static function css_for(array $values): string
    {
        $defaults = self::defaults();
        $fields   = self::fields();
        $changed  = array();
        foreach ($fields as $key => $field) {
            // An element color (own variable, the base one as the fallback in viewer.css) equal to its default is still written
            // when its base color changed – otherwise viewer.css would fall back to that base color. Plan / list base colors
            // have their own defaults in viewer.css – not affected.
            $base = isset($field['inherit'], $changed[$field['inherit']]) && $fields[$field['inherit']]['var'] !== $field['var'];
            if (isset($values[$key]) && ($base || !self::same(array($key => $values[$key]) + $defaults, $defaults))) {
                $changed[$key] = $values[$key];
            }
        }
        $css = array();
        foreach (self::scopes() as $group => $selector) {
            $declarations = self::declarations($changed, $group);
            if ($declarations !== '') {
                $css[] = $selector . ' { ' . $declarations . ' }';
            }
        }
        return implode("\n", $css);
    }

    public static function css(): string
    {
        return self::saved() ? self::css_for(self::current()) : '';
    }

    public function inline_style(): void
    {
        $css = self::css();
        if ($css !== '' && wp_style_is('bexp-viewer', 'registered')) {
            wp_add_inline_style('bexp-viewer', $css);
        }
    }
}
