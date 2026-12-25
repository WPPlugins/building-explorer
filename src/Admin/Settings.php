<?php

namespace Bexp\Admin;

use Bexp\Appearance;
use Bexp\Consent;
use Bexp\Currencies;
use Bexp\Frontend\UnitsList;
use Bexp\Plugin;
use Bexp\PostTypes;
use Bexp\PriceHistory;
use Bexp\Settings as Options;
use Bexp\Statuses;
use Bexp\UnitImport;

defined('ABSPATH') || exit;

/**
 * Settings page: Building Explorer → Settings (page bexp-settings, &tab=<key>).
 *
 * Rules:
 * - ONE options.php form holds the fields of all settings tabs; inactive tabs are only `hidden` (removing them would
 *   erase their settings on save). Import renders OUTSIDE that form (own forms / actions) and
 *   is visible to editors (Import::can()), the rest needs manage_options.
 * - The first submit button of the form is an invisible "Save changes" – Enter in a text field must never hit another button.
 * - Saving: sanitize() = the only gate. It keeps the saved value for fields the form does not show
 *   (language switcher), enforces consents (Consent – without the checkbox the old value stays) and applies
 *   template presets to list_* (Appearance). Style WP buttons as `.wp-core-ui .button.…` (core wins otherwise).
 * - Old tab keys are mapped in render(): urls / uninstall → advanced, plan → appearance.
 *
 * Tabs (render(), one <div class="bexp-settings__tab"> each):
 * - Top: Start (menu on the left, $start_menu: Settings / Data / Other), plan = `appearance`, list = `table`,
 *   unit card = `unit`, at the end `pro` = Admin\ProInfo (the only page about the Pro plugin).
 * - first-steps (first item of Start, the landing tab): Wizard::banner() + Setup::card() ("Your plan, step by step"), outside the
 *   settings form. general: cards Display, Language and format, Unit enquiries.
 * - statuses, prices (prices on the site, history, currency, lowest price in 30 days), advanced (URLs, speed-up plugins,
 *   uninstall), import → Import::render_tab().
 * - style → render_style() (color template cards), appearance → render_appearance() + render_highlight(),
 *   table → render_list_preview(), unit → render_unit_card().
 *
 * Building blocks:
 * - card_open() / card_close(): cards .bexp-card in a .bexp-cards grid, fields .bexp-field (no form-table).
 * - Previews: render_preview() = iframe /?bexp_preview=1&bexp_view=plan|unit (Appearance::render_preview(), sample estate);
 *   render_spots() / render_spot_items() = color dots (targets in SPOTS; main colors on top, `data-bexp-main`);
 *   option_open() … option_close() collect the gear-dot windows, render_options(group) prints them;
 *   bar_toggles() = preview bar
 *   (eye, Colors, Options); template_picker() = template choice from the bar. Do not move an <iframe> in the DOM
 *   (it reloads); zoom = class is-zoomed on the same frame.
 * - delete_data_action() = admin_post_bexp_delete_data: Advanced › Uninstall – "delete data with the plugin" is switched
 *   on / off by its own button with a question (saved at once); the settings form only carries the stored value (hidden).
 * - JS: assets/admin/settings.js, appearance.js, list-preview.js.
 */
final class Settings
{
    const PAGE = 'bexp-settings';

    public function hooks(): void
    {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_init', array($this, 'register'));
        
        add_action('admin_post_bexp_delete_data', array($this, 'delete_data_action'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        // URL slugs changed -> rules rebuilt on the next request.
        add_action('update_option_' . Options::OPTION, array($this, 'maybe_flush'), 10, 2);
    }

    public function menu(): void
    {
        // An editor (without manage_options) sees only the import here (Import::can()).
        $capability = current_user_can('manage_options') ? 'manage_options' : Import::capability();
        add_submenu_page(PostTypes::MENU, __('Building Explorer settings', 'building-explorer'), _x('Start', 'settings menu', 'building-explorer'), $capability, self::PAGE, array($this, 'render'));
    }

    /**
     * Settings page only: "Select / Deselect all" in the checklists (assets/admin/settings.js) and the admin styles.
     */
    public function assets(string $hook): void
    {
        if (strpos($hook, self::PAGE) === false) {
            return;
        }
        $css = 'assets/admin/admin.css';
        $js  = 'assets/admin/settings.js';
        wp_enqueue_style('bexp-admin', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        wp_enqueue_script('bexp-settings', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        $lp = 'assets/admin/list-preview.js'; // "Units list" tab: live sketch of the filters and columns
        wp_enqueue_script('bexp-list-preview', BEXP_URL . $lp, array(), (string) filemtime(BEXP_DIR . $lp), true);
        // "Appearance" tab: live preview in a frame with the page (assets/admin/appearance.js).
        $preview = 'assets/admin/appearance.js';
        wp_enqueue_script('bexp-appearance', BEXP_URL . $preview, array(), (string) filemtime(BEXP_DIR . $preview), true);
    }

    public function register(): void
    {
        register_setting('bexp_settings_group', Options::OPTION, array(
            'type'              => 'array',
            'sanitize_callback' => array($this, 'sanitize'),
            'default'           => Options::defaults(),
        ));
    }

    /** Advanced › Uninstall: switch "delete all data when the plugin is deleted" on / off (button + question). */
    public function delete_data_action(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'building-explorer'), '', array('response' => 403));
        }
        check_admin_referer('bexp_delete_data');
        $on  = isset($_GET['on']) && $_GET['on'] === '1';
        $raw = get_option(Options::OPTION, array());
        $raw = is_array($raw) ? $raw : array();
        $raw['delete_data'] = $on;
        remove_all_filters('sanitize_option_' . Options::OPTION);
        update_option(Options::OPTION, $raw);
        wp_safe_redirect(add_query_arg(array('page' => self::PAGE, 'tab' => 'advanced', 'bexp_del' => $on ? 'on' : 'off'), admin_url('admin.php')) . '#bexp-uninstall');
        exit;
    }

    /** Example of a name from another system, per status (user 2026-12-09: "e.g. Wolne, Free" stood also at "Sold"). */
    private static function alias_example(string $status): string
    {
        $examples = array(
            'available'   => __('e.g. free, vacant', 'building-explorer'),
            'reserved'    => __('e.g. booked, on hold', 'building-explorer'),
            'sold'        => __('e.g. contract signed', 'building-explorer'),
            'unavailable' => __('e.g. withdrawn', 'building-explorer'),
            'hidden'      => __('e.g. not for sale yet', 'building-explorer'),
        );
        return $examples[$status] ?? __('e.g. a name from your file', 'building-explorer');
    }

    public function sanitize($input): array
    {
        $input    = is_array($input) ? $input : array();
        $defaults = Options::defaults();
        $clean    = array();

        $clean['display_mode'] = (isset($input['display_mode']) && $input['display_mode'] === 'page') ? 'page' : 'modal';
        $clean['hide_sold_prices'] = !empty($input['hide_sold_prices']);
        $clean['show_lowest_price'] = (isset($input['show_lowest_price']) && in_array($input['show_lowest_price'], array('', 'reduction', 'always'), true)) ? (string) $input['show_lowest_price'] : 'reduction';
        $clean['price_history_public'] = !empty($input['price_history_public']);
        $clean['show_prices']          = !empty($input['show_prices']);
        // Making prices more public needs a confirmation (Consent): without it the previous value stays and a notice explains why.
        $before   = Options::get();
        $consents = isset($input['consent']) && is_array($input['consent']) ? $input['consent'] : array();
        $gates    = array(
            'prices'        => array('show_prices', true),
            'price_history' => array('price_history_public', true),
            'sold_prices'   => array('hide_sold_prices', false),
        );
        foreach ($gates as $consent_key => $gate) {
            list($field, $public_when) = $gate;
            $was_public = $field === 'hide_sold_prices' ? empty($before[$field]) : !empty($before[$field]);
            $is_public  = $field === 'hide_sold_prices' ? empty($clean[$field]) : !empty($clean[$field]);
            if (!$is_public || $was_public) {
                continue;
            }
            if (!empty($consents[$consent_key])) {
                Consent::record($consent_key);
                continue;
            }
            $clean[$field] = !empty($before[$field]);
            add_settings_error(
                Options::OPTION,
                'bexp_consent_' . $consent_key,
                sprintf(
                    /* translators: %s: name of the setting that was not changed */
                    __('"%s" was not switched on: the confirmation was missing.', 'building-explorer'),
                    Consent::items()[$consent_key][0]
                ),
                'warning'
            );
        }
        // Plan navigation look (part of the template); a field not sent keeps the saved value.
        $current = Options::get();
        foreach (Appearance::LOOK_OPTIONS as $key => $allowed) {
            $value       = isset($input[$key]) ? (string) $input[$key] : (string) ($current[$key] ?? '');
            $clean[$key] = in_array($value, $allowed, true) ? $value : $allowed[0];
        }
        // Units list: ticked filters and columns (nothing ticked = empty list – the form always sends them).
        foreach (array('list_filters' => UnitsList::filter_options(), 'list_columns' => UnitsList::column_options()) as $key => $all) {
            $chosen      = isset($input[$key]) && is_array($input[$key]) ? array_map('sanitize_key', $input[$key]) : array();
            $clean[$key] = array_values(array_intersect(array_keys($all), $chosen));
        }
        $clean['list_col_title'] = !empty($input['list_col_title']);
        // "Price history on the site" just switched on: its column appears in the list (it can be unticked later).
        if ($clean['price_history_public'] && empty(Options::get()['price_history_public']) && !in_array('history', $clean['list_columns'], true)) {
            $at = array_search('price', $clean['list_columns'], true);
            array_splice($clean['list_columns'], $at === false ? count($clean['list_columns']) : $at + 1, 0, 'history');
        }
        $clean['list_pagination'] = isset($input['list_pagination']) && in_array($input['list_pagination'], UnitsList::PAGINATIONS, true) ? $input['list_pagination'] : $defaults['list_pagination'];
        $clean['list_per_page']   = isset($input['list_per_page']) ? UnitsList::per_page($input['list_per_page']) : $defaults['list_per_page'];
        $clean['list_copy_link'] = !empty($input['list_copy_link']);
        $clean['list_follow_plan'] = !empty($input['list_follow_plan']);
        $clean['credit_link']    = !empty($input['credit_link']);
        // List defaults (Appearance tab) – inherited by blocks / shortcodes that do not set their own.
        $clean['list_default_sort'] = isset($input['list_default_sort']) && isset(UnitsList::sort_options()[$input['list_default_sort']]) ? (string) $input['list_default_sort'] : $defaults['list_default_sort'];
        $type                       = isset($input['list_default_type']) ? sanitize_key($input['list_default_type']) : '';
        $clean['list_default_type'] = isset(\Bexp\UnitTypes::options()[$type]) ? $type : '';
        $status                       = isset($input['list_default_status']) ? sanitize_key($input['list_default_status']) : '';
        $clean['list_default_status'] = isset(UnitsList::status_options()[$status]) ? $status : '';
        $clean['list_level'] = (isset($input['list_level']) && $input['list_level'] === 'name') ? 'name' : 'number';
        // Highlighting: the form always sends the opacity, and the checkboxes (visible, color by status) only when ticked.
        $highlight = isset($input['plan_highlight']) && is_array($input['plan_highlight']) ? $input['plan_highlight'] : null;
        if ($highlight !== null) {
            foreach (array_keys(Options::HIGHLIGHT_DEFAULTS) as $type) {
                $highlight[$type] = array(
                    'on'     => !empty($highlight[$type]['on']),
                    'fill'   => $highlight[$type]['fill'] ?? null,
                    'hover'  => $highlight[$type]['hover'] ?? null,
                    'status' => !empty($highlight[$type]['status']),
                    'line'   => isset($highlight[$type]['line']) ? (int) $highlight[$type]['line'] : 0,
                    'counts' => !empty($highlight[$type]['counts']),
                );
            }
        }
        $clean['plan_highlight'] = Options::plan_highlight($highlight ?? $defaults['plan_highlight']);
        // Legacy setting (replaced by the "color by availability" field for buildings / floors) – kept in line with the new one.
        $clean['area_coloring'] = ($clean['plan_highlight']['building']['status'] || $clean['plan_highlight']['floor']['status']) ? 'availability' : 'uniform';
        // Legacy setting (replaced by "availability in the tooltip" for buildings / floors) – kept in line with the new ones.
        $clean['show_counts'] = $clean['plan_highlight']['building']['counts'] || $clean['plan_highlight']['floor']['counts'];
        $currency              = isset($input['currency']) ? strtoupper(sanitize_text_field($input['currency'])) : '';
        $clean['currency']     = array_key_exists($currency, Currencies::all()) ? $currency : $defaults['currency'];
        // The dashboard language is changed with the flags in the header (not a form field) – the form keeps the saved one.
        foreach (array('admin_language', 'front_language') as $key) {
            if ($key === 'admin_language' && !isset($input[$key])) {
                $clean[$key] = (string) (Options::saved()[$key] ?? '');
                continue;
            }
            $locale      = isset($input[$key]) ? sanitize_text_field(wp_unslash($input[$key])) : '';
            $clean[$key] = isset(\Bexp\Language::available()[$locale]) ? $locale : '';
        }
        foreach (array('number_thousands' => \Bexp\Format::THOUSANDS, 'number_decimal' => \Bexp\Format::DECIMALS) as $key => $choices) {
            $value       = isset($input[$key]) ? sanitize_key($input[$key]) : '';
            $clean[$key] = isset($choices[$value]) ? $value : '';
        }

        // Estates / buildings no longer have pages – their old prefixes stay in the settings (redirects), without a form field.
        $stored = Options::get();
        foreach (array('estate_slug', 'building_slug', 'unit_slug') as $key) {
            $slug        = isset($input[$key]) ? sanitize_title($input[$key]) : (string) ($stored[$key] ?? '');
            $clean[$key] = $slug !== '' ? $slug : $defaults[$key];
        }
        // Prefix in the plan / unit URL (#prefix-90): lowercase letters, digits, hyphen; empty = bexp.
        $hash              = trim(mb_substr(sanitize_title((string) ($input['url_hash'] ?? '')), 0, 30), '-');
        $clean['url_hash'] = $hash !== '' ? $hash : $defaults['url_hash'];

        $clean['statuses'] = array();
        $alias_owner       = array(); // name (normalized) -> status – the same name cannot point to two statuses
        foreach (Statuses::defaults() as $key => $status) {
            $alias_owner[UnitImport::norm($key)]             = $key;
            $alias_owner[UnitImport::norm($status['label'])] = $key;
        }
        $old_statuses    = (array) (Options::get()['statuses'] ?? array());
        $rows            = array();
        $carry           = array(); // previous custom label → to the names in other systems (old CSV files keep working)
        $alias_conflicts = array();
        $label_conflicts = array();
        // 1. Custom labels (before the names in other systems – they take precedence, conflicts detected both ways).
        foreach (Statuses::defaults() as $key => $status) {
            $row         = isset($input['statuses'][$key]) && is_array($input['statuses'][$key]) ? $input['statuses'][$key] : array();
            $rows[$key]  = $row;
            $label       = mb_substr(trim(sanitize_text_field(wp_unslash((string) ($row['label'] ?? '')))), 0, 40);
            $norm        = UnitImport::norm($label);
            if ($norm !== '' && $norm === UnitImport::norm($status['label'])) {
                $label = ''; // same as the default name – stays translated
            } elseif ($norm !== '' && isset($alias_owner[$norm]) && $alias_owner[$norm] !== $key) {
                $label_conflicts[] = $label;
                $label             = (string) ($old_statuses[$key]['label'] ?? '');
            }
            if ($label !== '') {
                $alias_owner[UnitImport::norm($label)] = $key;
            }
            $previous = (string) ($old_statuses[$key]['label'] ?? '');
            if ($previous !== '' && UnitImport::norm($previous) !== UnitImport::norm($label)) {
                $carry[$key] = $previous;
            }
            $clean['statuses'][$key] = array('label' => $label);
        }
        // 2. Kolor, flagi i nazwy w innych systemach.
        foreach (array_keys(Statuses::defaults()) as $key) {
            $row   = $rows[$key];
            $color = isset($row['color']) ? sanitize_hex_color($row['color']) : null;
            $clean['statuses'][$key] += array(
                'visible'   => !empty($row['visible']),
                'clickable' => !empty($row['clickable']),
            );
            if ($color) {
                $clean['statuses'][$key]['color'] = $color;
            }
            // Names of this status in other systems (price list files) – comma-separated or on separate lines.
            $raw     = $row['aliases'] ?? '';
            $raw     = is_array($raw) ? implode(',', $raw) : (string) $raw;
            $list    = preg_split('/[,;\n]+/', (string) wp_unslash($raw));
            if (isset($carry[$key])) {
                $list[] = $carry[$key];
            }
            $aliases = array();
            foreach ($list as $alias) {
                $alias = mb_substr(trim(sanitize_text_field($alias)), 0, 60);
                $norm  = UnitImport::norm($alias);
                if ($norm === '' || count($aliases) >= 20) {
                    continue;
                }
                if (isset($alias_owner[$norm]) && $alias_owner[$norm] !== $key) {
                    if (!isset($carry[$key]) || $alias !== $carry[$key]) {
                        $alias_conflicts[] = $alias;
                    }
                    continue;
                }
                if ($norm === UnitImport::norm($clean['statuses'][$key]['label'])) {
                    continue; // the custom label is recognized anyway
                }
                if (!isset($alias_owner[$norm]) || !in_array($alias, $aliases, true)) {
                    $alias_owner[$norm] = $key;
                    $aliases[]            = $alias;
                }
            }
            $clean['statuses'][$key]['aliases'] = array_values(array_unique($aliases));
        }
        // A save without the status fields at all (not the settings form – e.g. a one-field update) must not switch every
        // status to hidden / not clickable: the saved statuses stay (none saved = defaults).
        if (!isset($input['statuses']) || !is_array($input['statuses'])) {
            $saved_statuses = Options::saved()['statuses'] ?? null;
            if (is_array($saved_statuses)) {
                $clean['statuses'] = $saved_statuses;
            } else {
                unset($clean['statuses']);
            }
            $label_conflicts = array();
            $alias_conflicts = array();
        }

        if ($label_conflicts) {
            /* translators: %s: list of status names */
            add_settings_error(Options::OPTION, 'bexp_label_conflict', sprintf(__('These labels already belong to another status and were not saved: %s', 'building-explorer'), implode(', ', array_unique($label_conflicts))), 'warning');
        }

        if ($alias_conflicts) {
            /* translators: %s: list of status names */
            add_settings_error(Options::OPTION, 'bexp_alias_conflict', sprintf(__('These names already belong to another status and were skipped: %s', 'building-explorer'), implode(', ', array_unique($alias_conflicts))), 'warning');
        }

        // Enquiry form: shortcode only (e.g. [contact-form-7 id="…"]) – no HTML; empty = no button.
        $contact = isset($input['contact_shortcode']) ? trim(sanitize_text_field($input['contact_shortcode'])) : '';
        $clean['contact_reserved']  = !empty($input['contact_reserved']);
        $clean['embed_hosts']       = \Bexp\Embed::sanitize_hosts($input['embed_hosts'] ?? '');
        $clean['contact_shortcode'] = preg_match('/^\[[a-zA-Z0-9_-]+(?:\s[^\[\]]*)?\]$/', $contact) ? $contact : '';
        $clean['unit_standards'] = !empty($input['unit_standards']);
        $clean['unit_sellers']   = !empty($input['unit_sellers']);
        // Or a contact text instead of the form (e-mail, phone…) – the same window with the unit details.
        $clean['contact_mode'] = (isset($input['contact_mode']) && $input['contact_mode'] === 'text') ? 'text' : 'form';
        $clean['contact_text'] = isset($input['contact_text']) ? trim(wp_kses_post((string) $input['contact_text'])) : '';

        $clean['delete_data'] = !empty($input['delete_data']);
        // Saved values without a field in this form stay as they are.
        $clean += array_diff_key(Options::saved(), Options::defaults());
        
        // Appearance: template + values (plan colors area_color / dot_color from here too) – Appearance::save().
        $old      = Options::get();
        $saved    = Appearance::save($input, $old, array_intersect_key($clean, array_flip(Appearance::template_keys())));
        $clean = array_merge($clean, $saved);

        return $clean;
    }

    public function maybe_flush($old, $new): void
    {
        $old = is_array($old) ? $old : array();

        if (($old['currency'] ?? Options::defaults()['currency']) !== ($new['currency'] ?? '')) {
            PriceHistory::record_all();
        }

        foreach (array('estate_slug', 'building_slug', 'unit_slug') as $key) {
            if (($old[$key] ?? '') !== ($new[$key] ?? '')) {
                delete_option('rewrite_rules');
                return;
            }
        }
    }

    public function render(): void
    {
        $admin  = current_user_can('manage_options');
        $import = Import::can();
        if (!$admin && !$import) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.', 'building-explorer'), 403);
        }
        $settings = Options::get();
        $name     = Options::OPTION;
        // Tabs: one form with the fields of all tabs (an inactive one is only hidden) – saving one
        // does not erase the settings of another. After saving, options.php returns to the URL with &tab=.
        $tabs = array(
            'first-steps' => __('First steps', 'building-explorer'), // "Quick start" (wizard) + "Your plan, step by step" – the landing item of Start
            'general'    => __('General', 'building-explorer'),
            'statuses'   => __('Statuses', 'building-explorer'),
            'prices'     => __('Prices', 'building-explorer'),
            'style'      => __('Color templates', 'building-explorer'), // color templates (choice of a template)
            'appearance' => _x('Plan', 'settings tab', 'building-explorer'), // look of the interactive plan (key kept for old URLs)
            'table'      => __('Units list', 'building-explorer'),
            'unit'       => __('Unit card', 'building-explorer'), // unit window / page: colors on the preview
            Import::TAB  => __('Import / export', 'building-explorer'),
            'advanced'   => __('Advanced', 'building-explorer'),
            'pro'        => __('Pro version', 'building-explorer'), // one page about the Pro plugin (Admin\ProInfo)
        );
        $data_tabs = array(Import::TAB => 'media-spreadsheet'); // tabs with own forms, also for the editor: key => icon
        $ends      = array('pro' => 'star-filled'); // tabs of their own at the end: key => icon
        
        // Data tabs: Import::can() (editor and administrator); other tabs: administrator only.
        foreach (array_keys($tabs) as $key) {
            if (isset($data_tabs[$key]) ? !$import : !$admin) {
                unset($tabs[$key]);
            }
        }
        $first = (string) array_key_first(array_diff_key($tabs, $ends) ?: $tabs);
        $tab  = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : $first; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only
        $tab  = in_array($tab, array('urls', 'uninstall'), true) ? 'advanced' : ($tab === 'plan' ? 'appearance' : $tab); // old tabs (Plan – in Appearance since 2026-12-02)
        $tab  = isset($tabs[$tab]) ? $tab : $first;
        $this->tab_now = $tab;
        // Top tabs: "Start" + what visitors see (plan, units list, unit card). Start = the other tabs in a menu on the left
        // (grouped); the tab keys / URLs (&tab=…) stay as they were.
        $start_tabs = array_diff_key($tabs, self::MAIN_TABS + $ends);
        $in_start   = $start_tabs && isset($start_tabs[$tab]);
        $start_menu = array(
            '' => array('first-steps' => 'flag'), // on its own at the top, without a group heading
            __('Settings', 'building-explorer') => array('general' => 'admin-generic', 'statuses' => 'tag', 'prices' => 'money-alt', 'style' => 'art'),
            __('Data', 'building-explorer')     => $data_tabs,
            _x('Other', 'settings menu', 'building-explorer') => array('advanced' => 'admin-tools'),
        );
        ?>
        <div class="wrap bexp-settings">
            <?php // The plugin logo (brand SVG, letters as paths) in place of the title text; the text stays for screen readers. ?>
            <div class="bexp-settings__head">
            <h1 class="wp-heading-inline bexp-settings__title">
                <img class="bexp-settings__logo" src="<?php echo esc_url(BEXP_URL . 'assets/admin/brand/logo-horizontal.svg'); ?>" alt="" width="168" height="28">
                <span class="screen-reader-text"><?php echo esc_html__('Building Explorer settings', 'building-explorer'); ?></span>
            </h1>
            <?php echo wp_kses(WhatsNew::link(), \Bexp\Html::allowed()); ?>
            <div class="bexp-settings__tools">
            <?php echo wp_kses(\Bexp\Language::switcher(), \Bexp\Html::allowed()); ?>
            <?php  ?>
            </div>
            </div>
            <hr class="wp-header-end">
            <?php // A page outside the WP "Settings" – save messages (e.g. "Settings saved", template limit) have to be printed by us. ?>
            <?php settings_errors(); ?>
            <nav class="nav-tab-wrapper" aria-label="<?php echo esc_attr__('Settings sections', 'building-explorer'); ?>">
                <?php if ($start_tabs) : ?>
                    <a href="<?php echo esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => (string) array_key_first($start_tabs)), admin_url('admin.php'))); ?>" class="nav-tab bexp-nav-start<?php echo $in_start ? ' nav-tab-active' : ''; ?>"<?php echo $in_start ? ' aria-current="page"' : ''; ?>><span class="dashicons dashicons-admin-home" aria-hidden="true"></span> <?php echo esc_html_x('Start', 'settings tab', 'building-explorer'); ?></a>
                <?php endif; ?>
                <?php foreach (array_intersect_key($tabs, self::MAIN_TABS) as $key => $label) : ?>
                    <?php // What visitors see (plan, units list, unit card) – highlighted in blue with an icon. ?>
                    <a href="<?php echo esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => $key), admin_url('admin.php'))); ?>" class="nav-tab bexp-nav-main<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><span class="dashicons dashicons-<?php echo esc_attr(self::MAIN_TABS[$key]); ?>" aria-hidden="true"></span> <?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
                <?php foreach (array_intersect_key($tabs, $ends) as $key => $label) : ?>
                    <a href="<?php echo esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => $key), admin_url('admin.php'))); ?>" class="nav-tab bexp-nav-end<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>"<?php echo $tab === $key ? ' aria-current="page"' : ''; ?>><span class="dashicons dashicons-<?php echo esc_attr($ends[$key]); ?>" aria-hidden="true"></span> <?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if ($in_start) : ?>
                <div class="bexp-start">
                    <nav class="bexp-start__menu" aria-label="<?php echo esc_attr_x('Start', 'settings tab', 'building-explorer'); ?>">
                        <?php foreach ($start_menu as $group => $items) : ?>
                            <?php $items = array_intersect_key($items, $start_tabs); ?>
                            <?php if (!$items) { continue; } ?>
                            <?php if ($group !== '') : ?>
                                <p class="bexp-start__group"><?php echo esc_html($group); ?></p>
                            <?php endif; ?>
                            <ul>
                                <?php foreach ($items as $key => $icon) : ?>
                                    <li><a href="<?php echo esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => $key), admin_url('admin.php'))); ?>" class="bexp-start__item<?php  ?><?php echo $key === $tab ? ' is-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><span class="dashicons dashicons-<?php echo esc_attr($icon); ?>" aria-hidden="true"></span> <?php echo esc_html($start_tabs[$key]); ?><?php  ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endforeach; ?>
                    </nav>
                    <div class="bexp-start__body">
            <?php endif; ?>
            <?php
            // First steps: the wizard banner and the plan – nothing to save, so without the settings form (no "Save changes").
            if ($tab === 'first-steps') {
                $plan = Setup::card();
                echo wp_kses('<div class="bexp-first-steps">' . Wizard::banner(true) . $plan, \Bexp\Html::allowed());
                echo wp_kses(self::embed_card(), \Bexp\Html::allowed());
                if ($plan === '' && Wizard::has_buildings()) {
                    echo '<p class="bexp-first-steps__done"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__('Everything from the plan is done – the steps come back here when something is missing.', 'building-explorer') . '</p>';
                }
                echo '</div>' . ($in_start ? '</div></div>' : '') . '</div>';
                return;
            }
            if ($tab === 'pro') {
                ProInfo::render();
                echo '</div>';
                return;
            }
            // The data tabs have their own forms and actions – without the settings form (options.php).
            if (isset($data_tabs[$tab])) {
                echo '<div class="bexp-import">';
                if ($tab === Import::TAB) {
                    (new Import())->render_tab();
                }
                
                echo '</div>' . ($in_start ? '</div></div>' : '') . '</div>';
                return;
            }
            ?>
            <form method="post" action="options.php">
                <?php settings_fields('bexp_settings_group'); ?>
                <?php
                // Enter in a text field "clicks" the FIRST submit button of the form – also in a hidden tab (it once hit
                // "Delete template" in Appearance). This invisible button = "Save changes" is always first.
                ?>
                <button type="submit" name="submit" value="1" class="bexp-settings__enter" tabindex="-1" aria-hidden="true"></button>

                <?php
                
                ?>
                <div class="bexp-settings__tab"<?php echo $tab !== 'general' ? ' hidden' : ''; ?>>
                <div class="bexp-cards bexp-cards--general">
                    <?php $this->card_open('visibility', __('Display', 'building-explorer'), '', true); ?>
                        <fieldset class="bexp-field bexp-segment-field">
                            <legend class="bexp-field__label"><?php echo esc_html__('Unit details', 'building-explorer'); ?></legend>
                            <div class="bexp-segment">
                                <label><input type="radio" id="bexp-display-modal" name="<?php echo esc_attr($name); ?>[display_mode]" value="modal" <?php checked($settings['display_mode'], 'modal'); ?>><span><?php echo esc_html__('Modal window', 'building-explorer'); ?></span></label>
                                <label><input type="radio" id="bexp-display-page" name="<?php echo esc_attr($name); ?>[display_mode]" value="page" <?php checked($settings['display_mode'], 'page'); ?>><span><?php echo esc_html__('Separate page', 'building-explorer'); ?></span></label>
                            </div>
                            <?php // Pictures of both choices (walkthrough 2026-12-11): the chosen one highlighted (CSS :has), a click on a picture chooses it. ?>
                            <div class="bexp-dispart" aria-hidden="true">
                                <label class="bexp-dispart__item is-modal" for="bexp-display-modal">
                                    <span class="bexp-dispart__screen">
                                        <span class="bexp-dispart__bar"><i></i><i></i><i></i></span>
                                        <span class="bexp-dispart__page"><span class="bexp-dispart__plan"></span></span>
                                        <span class="bexp-dispart__modal"><span class="bexp-dispart__img"></span><span class="bexp-dispart__line"></span><span class="bexp-dispart__line is-short"></span></span>
                                    </span>
                                    <span class="bexp-dispart__caption"><?php echo esc_html__('Modal window', 'building-explorer'); ?></span>
                                </label>
                                <label class="bexp-dispart__item is-page" for="bexp-display-page">
                                    <span class="bexp-dispart__screen">
                                        <span class="bexp-dispart__bar"><i></i><i></i><i></i><b></b></span>
                                        <span class="bexp-dispart__unitpage"><span class="bexp-dispart__img"></span><span class="bexp-dispart__col"><span class="bexp-dispart__line"></span><span class="bexp-dispart__line"></span><span class="bexp-dispart__line is-short"></span></span></span>
                                    </span>
                                    <span class="bexp-dispart__caption"><?php echo esc_html__('Separate page', 'building-explorer'); ?></span>
                                </label>
                            </div>
                        </fieldset>

                        <?php // Always off until the owner turns it on (wp.org guideline 10 – never compulsory). ?>
                            <div class="bexp-field bexp-credit">
                                <span class="bexp-field__label"><?php echo esc_html__('Support the plugin', 'building-explorer'); ?></span>
                                <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[credit_link]" value="1" <?php checked($settings['credit_link']); ?>> <?php echo esc_html__('Show a small Building Explorer icon in the corner of the plan, linking to the plugin site', 'building-explorer'); ?></label>
                                <p class="bexp-credit__ask"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span><?php echo esc_html__('Off by default. Thank you if you turn it on – it helps others find the plugin.', 'building-explorer'); ?></span></p>
                                <?php // Shown instead of the note above while the box is ticked (CSS :has – no JS). ?>
                                <p class="bexp-credit__thanks"><span class="dashicons dashicons-heart" aria-hidden="true"></span><span><strong><?php echo esc_html__('Thank you!', 'building-explorer'); ?></strong> <?php echo esc_html__('The small icon helps other developers find Building Explorer – and helps us keep improving it.', 'building-explorer'); ?></span></p>
                            </div>
                        <?php echo wp_kses($this->more_open(), \Bexp\Html::allowed()); ?>
                        <?php // The built-in list = Embed::embed() (keep both in step). ?>
                        <div class="bexp-embed-info">
                            <span class="dashicons dashicons-video-alt3" aria-hidden="true"></span>
                            <div>
                                <p class="bexp-embed-info__title"><?php echo esc_html__('Films and 360° tours in the unit details', 'building-explorer'); ?></p>
                                <p><?php echo esc_html__('A link in the “Video / 360° tour URL” field becomes a player in the unit details – for these services:', 'building-explorer'); ?></p>
                                <ul>
                                    <li><strong>YouTube</strong> – <code>youtube.com/watch?v=…</code>, <code>youtu.be/…</code>, <code>youtube.com/shorts/…</code> <span class="description"><?php echo esc_html__('(played without tracking cookies)', 'building-explorer'); ?></span></li>
                                    <li><strong>Vimeo</strong> – <code>vimeo.com/…</code><?php echo esc_html__(', also unlisted videos', 'building-explorer'); ?></li>
                                    <li><strong>Matterport</strong> – <code>my.matterport.com/show/?m=…</code></li>
                                    <li><strong>Kuula</strong> – <code>kuula.co/share/…</code></li>
                                    <li><strong>3D Estate</strong> – <code>tours.3destate.pl/…</code></li>
                                </ul>
                                <p><?php echo esc_html__('The player loads only after the visitor clicks it – until then the page does not connect to the service. Links to other sites stay a normal link (unless you add the domain below).', 'building-explorer'); ?></p>
                            </div>
                        </div>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-embed-hosts"><?php echo esc_html__('Embedded tours and videos', 'building-explorer'); ?></label>
                            <textarea id="bexp-embed-hosts" class="large-text code" rows="3" name="<?php echo esc_attr($name); ?>[embed_hosts]" placeholder="tours.example.com"><?php echo esc_textarea(implode("\n", (array) $settings['embed_hosts'])); ?></textarea>
                            <p class="description"><?php echo esc_html__('Other trusted domains. One per line (e.g. your own tour hosting). Subdomains are included. Only https links are embedded.', 'building-explorer'); ?></p>
                        </div>
                        </details>
                    <?php $this->card_close(); ?>

                    <?php
                    
                    ?>

                    <?php $this->card_open('translation', __('Language and format', 'building-explorer')); ?>
                        <h3 class="bexp-card__sub"><?php echo esc_html__('Language', 'building-explorer'); ?></h3>
                        <?php
                        $languages = \Bexp\Language::available();
                        $language_fields = array(
                            'front_language' => array(__('Website language', 'building-explorer'), __('As in WordPress (site language)', 'building-explorer')),
                        );
                        ?>
                        <?php foreach ($language_fields as $key => $labels) : ?>
                            <div class="bexp-field">
                                <label class="bexp-field__label" for="bexp-<?php echo esc_attr($key); ?>"><?php echo esc_html($labels[0]); ?></label>
                                <select id="bexp-<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($name); ?>[<?php echo esc_attr($key); ?>]">
                                    <option value=""><?php echo esc_html($labels[1]); ?></option>
                                    <?php foreach ($languages as $code => $label) : ?>
                                        <option value="<?php echo esc_attr($code); ?>" lang="<?php echo esc_attr(str_replace('_', '-', $code)); ?>" <?php selected($settings[$key], $code); ?>><?php echo esc_html($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        <?php endforeach; ?>
                        <p class="description"><?php echo esc_html__('Applies only to Building Explorer texts (buttons, labels, filters, unit details). Content entered in the panel, such as names, descriptions etc., is shown as entered.', 'building-explorer'); ?></p>
                    
                    <?php
                    // Number format: empty = default for the plugin language. Default separators of every language from the "Site language" list
                    // go to JS (settings.js labels "As in the language…" and the example after the language / separators change).
                    $number_defaults = array('' => \Bexp\Format::language_default(get_locale()));
                    foreach (array_keys($languages) as $code) {
                        $number_defaults[$code] = \Bexp\Format::language_default($code);
                    }
                    $number_labels = array(
                        'number_thousands' => array(
                            __('Thousands separator', 'building-explorer'),
                            array('space' => __('Space', 'building-explorer'), 'dot' => __('Dot', 'building-explorer'), 'comma' => __('Comma', 'building-explorer'), 'apostrophe' => __('Apostrophe', 'building-explorer'), 'none' => __('None', 'building-explorer')),
                            \Bexp\Format::THOUSANDS,
                        ),
                        'number_decimal' => array(
                            __('Decimal separator', 'building-explorer'),
                            array('comma' => __('Comma', 'building-explorer'), 'dot' => __('Dot', 'building-explorer')),
                            \Bexp\Format::DECIMALS,
                        ),
                    );
                    $front_default = $number_defaults[$settings['front_language']] ?? $number_defaults[''];
                    ?>
                        <?php echo wp_kses($this->more_open(), \Bexp\Html::allowed()); ?>
                    <h3 class="bexp-card__sub"><?php echo esc_html__('Number format', 'building-explorer'); ?></h3>
                        <div class="bexp-number-format" data-bexp-number-format="<?php echo esc_attr(wp_json_encode($number_defaults)); ?>" data-currency="<?php echo esc_attr(Currencies::current()); ?>">
                            <?php foreach ($number_labels as $key => $field) : ?>
                                <?php $is_thousands = $key === 'number_thousands'; ?>
                                <div class="bexp-field">
                                    <label class="bexp-field__label" for="bexp-<?php echo esc_attr($key); ?>"><?php echo esc_html($field[0]); ?></label>
                                    <select id="bexp-<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($name); ?>[<?php echo esc_attr($key); ?>]" data-bexp-number="<?php echo $is_thousands ? 'thousands' : 'decimal'; ?>">
                                        <?php /* translators: %s: example number in the default format of the website language, e.g. 548 250 */ ?>
                                        <option value="" data-template="<?php echo esc_attr__('As in the website language (%s)', 'building-explorer'); ?>"><?php echo esc_html(sprintf(__('As in the website language (%s)', 'building-explorer'), $is_thousands ? number_format(548250, 0, '.', $front_default['thousands']) : number_format(54.3, 2, $front_default['decimal'], ''))); ?></option>
                                        <?php foreach ($field[1] as $value => $label) : ?>
                                            <option value="<?php echo esc_attr($value); ?>" data-char="<?php echo esc_attr($field[2][$value]); ?>" <?php selected($settings[$key], $value); ?>><?php echo esc_html($label . ' (' . ($is_thousands ? number_format(548250, 0, '.', $field[2][$value]) : number_format(54.3, 2, $field[2][$value], '')) . ')'); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php endforeach; ?>
                            <?php $sep = \Bexp\Format::separators($settings['front_language'] !== '' ? $settings['front_language'] : get_locale()); ?>
                            <p class="bexp-number-format__example">
                                <?php echo esc_html__('Example:', 'building-explorer'); ?>
                                <strong data-bexp-number-example><?php echo esc_html(number_format(548250.5, 2, $sep['decimal'], $sep['thousands']) . ' ' . Currencies::current() . ' · ' . number_format(54.3, 2, $sep['decimal'], $sep['thousands']) . ' m²'); ?></strong>
                            </p>
                        </div>
                        </details>
                    <?php $this->card_close(); ?>

                    <?php
                    // Unit enquiries: choice of a CF7 form from the list (fills the shortcode field – only that is saved),
                    // "Create the form for me", notes on the saved form, templates to copy, other plugins.
                    $cf7_forms   = ContactForms::cf7_forms();
                    $shortcode   = (string) $settings['contact_shortcode'];
                    $is_cf7_pick = $cf7_forms && ($shortcode === '' || isset($cf7_forms[$shortcode]));
                    $cf7_issues  = ContactForms::issues($shortcode);
                    $cf7_edit    = ContactForms::edit_url($shortcode);
                    $cf7_status  = isset($_GET['bexp_cf7']) ? sanitize_key(wp_unslash($_GET['bexp_cf7'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
                    ?>
                    <?php $this->card_open('email', __('Unit enquiries', 'building-explorer'), '', true); ?>
                        <?php if ($cf7_status === 'created') : ?>
                            <div class="notice notice-success inline"><p>
                                <?php echo esc_html__('The form was created in Contact Form 7 and set as the enquiry form. Enquiries go to the site administrator’s email – you can change the recipient in the form’s Mail tab.', 'building-explorer'); ?>
                                <?php if ($cf7_edit) : ?><a href="<?php echo esc_url($cf7_edit); ?>"><?php echo esc_html__('Edit the form', 'building-explorer'); ?></a><?php endif; ?>
                            </p></div>
                        <?php elseif ($cf7_status === 'error') : ?>
                            <div class="notice notice-error inline"><p><?php echo esc_html__('The form could not be created. Please create it in Contact Form 7 and choose it here.', 'building-explorer'); ?></p></div>
                        <?php endif; ?>

                        <?php // Important for sales, so first – above the mode switch (applies to both modes) – off by default since 2026-12-08. ?>
                        <?php // In a frame with a picture (walkthrough 2026-12-11): a reserved unit without and with the button; the current choice is highlighted (CSS :has). ?>
                        <div class="bexp-field bexp-contact-reserved">
                            <div class="bexp-contact-reserved__text">
                                <span class="bexp-field__label"><?php echo esc_html__('Reserved units', 'building-explorer'); ?></span>
                                <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[contact_reserved]" value="1" <?php checked($settings['contact_reserved']); ?>> <?php echo esc_html__('Show the button also for reserved units', 'building-explorer'); ?></label>
                                <p class="description"><?php echo esc_html__('Off: a reserved unit has no button – visitors ask only about units that can be bought. On: they can ask e.g. to be told if the reservation falls through. Sold units never have the button.', 'building-explorer'); ?></p>
                            </div>
                            <div class="bexp-contact-reserved__art" aria-hidden="true">
                                <?php $art = Statuses::get('reserved'); ?>
                                <?php foreach (array('off' => __('Off', 'building-explorer'), 'on' => __('On', 'building-explorer')) as $art_mode => $art_label) : ?>
                                    <figure class="bexp-unit-mini is-<?php echo esc_attr($art_mode); ?>">
                                        <figcaption><?php echo esc_html($art_label); ?></figcaption>
                                        <span class="bexp-unit-mini__status"><i style="background:<?php echo esc_attr($art['color']); ?>"></i><?php echo esc_html($art['label']); ?></span>
                                        <span class="bexp-unit-mini__line"></span>
                                        <span class="bexp-unit-mini__line is-short"></span>
                                        <span class="bexp-unit-mini__btn"><?php echo esc_html__('Ask about this unit', 'building-explorer'); ?></span>
                                    </figure>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <?php $contact_mode = ($settings['contact_mode'] ?? 'form') === 'text' ? 'text' : 'form'; ?>
                        <?php // Everything about the form / contact text in one frame: the switch + what each choice needs. ?>
                        <div class="bexp-contact-box" id="bexp-focus-contact">
                        <fieldset class="bexp-field bexp-contact-mode">
                            <legend class="bexp-field__label"><?php echo esc_html__('After “Ask about this unit”', 'building-explorer'); ?></legend>
                            <div class="bexp-contact-mode__row">
                            <div class="bexp-segment">
                                <label><input type="radio" id="bexp-contact-mode-form" name="<?php echo esc_attr($name); ?>[contact_mode]" value="form" <?php checked($contact_mode, 'form'); ?>><span><?php echo esc_html__('Enquiry form', 'building-explorer'); ?></span></label>
                                <label><input type="radio" id="bexp-contact-mode-text" name="<?php echo esc_attr($name); ?>[contact_mode]" value="text" <?php checked($contact_mode, 'text'); ?>><span><?php echo esc_html__('Contact text', 'building-explorer'); ?></span></label>
                            </div>
                            <?php // Pictures of both choices on the right (walkthrough 2026-12-11), like "Unit details": the unit window over the dimmed page,
                            // the chosen one highlighted, a click chooses it. ?>
                            <div class="bexp-dispart bexp-dispart--contact" aria-hidden="true">
                                <label class="bexp-dispart__item is-form" for="bexp-contact-mode-form">
                                    <span class="bexp-dispart__screen bexp-dispart__screen--contact"><span class="bexp-dispart__win">
                                        <span class="bexp-dispart__head"></span>
                                        <span class="bexp-dispart__input"></span>
                                        <span class="bexp-dispart__input"></span>
                                        <span class="bexp-dispart__input is-area"></span>
                                        <span class="bexp-dispart__send"></span>
                                    </span></span>
                                    <span class="bexp-dispart__caption"><?php echo esc_html__('Enquiry form', 'building-explorer'); ?></span>
                                </label>
                                <label class="bexp-dispart__item is-text" for="bexp-contact-mode-text">
                                    <span class="bexp-dispart__screen bexp-dispart__screen--contact"><span class="bexp-dispart__win">
                                        <span class="bexp-dispart__head"></span>
                                        <span class="bexp-dispart__line"></span>
                                        <span class="bexp-dispart__line is-short"></span>
                                        <span class="bexp-dispart__contact"><span class="dashicons dashicons-phone"></span><span class="bexp-dispart__line"></span></span>
                                        <span class="bexp-dispart__contact"><span class="dashicons dashicons-email"></span><span class="bexp-dispart__line"></span></span>
                                    </span></span>
                                    <span class="bexp-dispart__caption"><?php echo esc_html__('Contact text', 'building-explorer'); ?></span>
                                </label>
                            </div>
                            </div>
                        </fieldset>

                        <div class="bexp-field bexp-contact-text" data-bexp-contact-when="text"<?php echo $contact_mode === 'text' ? '' : ' hidden'; ?>>
                            <label class="bexp-field__label" for="bexp-contact-text"><?php echo esc_html__('Contact text', 'building-explorer'); ?></label>
                            <?php
                            // An empty field starts with a ready text – the owner corrects it instead of writing from scratch.
                            $contact_text = (string) ($settings['contact_text'] ?? '');
                            if (trim(wp_strip_all_tags($contact_text)) === '') {
                                $contact_text = \Bexp\Settings::sample_contact_text();
                            }
                            $is_sample = $contact_text !== '' && $contact_text === \Bexp\Settings::sample_contact_text();
                            wp_editor($contact_text, 'bexp-contact-text', array(
                                'textarea_name' => $name . '[contact_text]',
                                'textarea_rows' => 7,
                                'media_buttons' => false,
                                'teeny'         => true,
                                'quicktags'     => array('buttons' => 'strong,em,link,ul,li'),
                            ));
                            ?>
                            <?php if ($is_sample) : // where the e-mail of the sample text comes from ?>
                                <p class="bexp-contact-sample"><?php
                                    echo wp_kses(sprintf(
                                        /* translators: 1: e-mail address, 2: link to Settings › General */
                                        __('Sample text – the e-mail %1$s is the administration e-mail address of WordPress (%2$s). If enquiries should go elsewhere, change the address in the text above and save.', 'building-explorer'),
                                        '<strong>' . esc_html((string) get_option('admin_email')) . '</strong>',
                                        '<a href="' . esc_url(admin_url('options-general.php')) . '">' . esc_html__('Settings › General', 'building-explorer') . '</a>'
                                    ), array('strong' => array(), 'a' => array('href' => array())));
                                ?></p>
                            <?php endif; ?>
                            <p class="description"><?php echo esc_html__('Visitors see this text instead of a form – e.g. your phone number and e-mail address.', 'building-explorer'); ?></p>
                            <div class="bexp-contact-text__tags">
                                <p><?php echo esc_html__('You can use in the text:', 'building-explorer'); ?></p>
                                <ul>
                                    <li><?php echo wp_kses(__('<code>{unit}</code> – the unit name is put in its place, e.g. “A.1.3”', 'building-explorer'), array('code' => array())); ?></li>
                                    <li><?php echo wp_kses(__('<code>{link}</code> – a link to the unit page', 'building-explorer'), array('code' => array())); ?></li>
                                </ul>
                                <p><?php echo wp_kses(__('It also works inside links – an e-mail with a ready subject: <code>mailto:office@example.com?subject=Enquiry {unit}</code>', 'building-explorer'), array('code' => array())); ?></p>
                            </div>
                            <?php
                            // Folded "Ask AI": a polite contact text as HTML with {unit} / {link} kept – pasted straight into the field above.
                            AiHint::render(
                                __('I sell apartments on a real estate developer website. Next to every apartment, instead of a form, I show a short text inviting people to get in touch. My details: phone [write it], e-mail [write it], sales office [address and opening hours – or delete this]. Write this text: 2–3 short sentences, polite and to the point, without exclamation marks. Use exactly the tag {unit} (the name of the apartment) in it and make the e-mail address a mailto link with {unit} in its subject and {link} (the address of the apartment page) in its body. Give the result as HTML (a paragraph and links), without any other comments.', 'building-explorer'),
                                'bexp-contact-text-ai',
                                __('Help me write the contact text', 'building-explorer'),
                                false,
                                __('Paste the answer into the “Text” tab of the field above and save – the plugin replaces {unit} and {link} itself.', 'building-explorer')
                            );
                            ?>
                        </div>

                        <div class="bexp-field bexp-contact-form" data-bexp-contact-form data-bexp-contact-when="form"<?php echo $contact_mode === 'form' ? '' : ' hidden'; ?>>
                            <?php if ($cf7_forms) : ?>
                                <label class="bexp-field__label" for="bexp-contact-pick"><?php echo esc_html__('Enquiry form', 'building-explorer'); ?></label>
                                <select id="bexp-contact-pick" class="bexp-contact-form__pick">
                                    <option value=""><?php echo esc_html__('— No form (no “Ask” button) —', 'building-explorer'); ?></option>
                                    <optgroup label="Contact Form 7">
                                        <?php foreach ($cf7_forms as $code => $form) : ?>
                                            <option value="<?php echo esc_attr($code); ?>" data-ok="<?php echo $form['ok'] ? '1' : ''; ?>" <?php selected($shortcode, $code); ?>><?php echo esc_html($form['ok'] ? $form['title'] : sprintf(/* translators: %s: form title */ __('%s (no bexp-unit field)', 'building-explorer'), $form['title'])); ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <option value="custom" <?php selected(!$is_cf7_pick); ?>><?php echo esc_html__('Other form plugin – enter a shortcode', 'building-explorer'); ?></option>
                                </select>
                                <p class="bexp-warning bexp-contact-form__nofield" hidden><?php echo esc_html__('This form has no bexp-unit field – enquiries will not say which unit they are about. Add the field (see the template below) or create a ready form.', 'building-explorer'); ?></p>
                            <?php endif; ?>
                            <div class="bexp-contact-form__custom"<?php echo $is_cf7_pick ? ' hidden' : ''; ?>>
                                <label class="bexp-field__label" for="bexp-contact-shortcode"><?php echo esc_html($cf7_forms ? __('Form shortcode', 'building-explorer') : __('Enquiry form', 'building-explorer')); ?></label>
                                <input type="text" id="bexp-contact-shortcode" class="large-text code" name="<?php echo esc_attr($name); ?>[contact_shortcode]" value="<?php echo esc_attr($shortcode); ?>" placeholder="[contact-form-7 id=&quot;…&quot; title=&quot;…&quot;]">
                                <p class="description"><?php echo esc_html__('Paste the shortcode from your form plugin – e.g. Contact Form 7, WPForms, Gravity Forms, Fluent Forms. Empty field = no button.', 'building-explorer'); ?></p>
                            </div>
                            <div class="bexp-contact-form__how">
                                <span class="dashicons dashicons-format-chat" aria-hidden="true"></span>
                                <div>
                                    <p class="bexp-contact-form__how-title"><?php echo esc_html__('How it works on your website', 'building-explorer'); ?></p>
                                    <ul>
                                        <li><?php echo esc_html__('Unit details get the “Ask about this unit” button.', 'building-explorer'); ?></li>
                                        <li><?php echo esc_html__('The button opens your form in a window – the unit name is filled in by itself.', 'building-explorer'); ?></li>
                                        <li><?php echo esc_html__('Sold and unavailable units do not show the button.', 'building-explorer'); ?></li>
                                    </ul>
                                </div>
                            </div>

                            <?php // The notes concern the SAVED form – settings.js hides them after the choice changes. ?>
                            <div class="bexp-contact-form__issues">
                                <?php if ($shortcode !== '' && !shortcode_exists(preg_replace('/^\[([a-zA-Z0-9_-]+).*$/s', '$1', $shortcode))) : ?>
                                    <p class="bexp-warning"><?php echo esc_html__('This shortcode is not available – is the form plugin active? The button is hidden until it is.', 'building-explorer'); ?></p>
                                <?php elseif (!empty($cf7_issues['missing'])) : ?>
                                    <p class="bexp-warning"><?php echo esc_html__('This Contact Form 7 form does not exist (deleted?). Choose another form or create a ready one.', 'building-explorer'); ?></p>
                                <?php else : ?>
                                    <?php if (!empty($cf7_issues['no_field'])) : ?>
                                        <p class="bexp-warning"><?php echo wp_kses(__('The form has no <code>[hidden bexp-unit]</code> field – enquiries will not say which unit they are about.', 'building-explorer'), array('code' => array())); ?></p>
                                    <?php endif; ?>
                                    <?php if (!empty($cf7_issues['no_mail_tag'])) : ?>
                                        <p class="bexp-warning"><?php echo wp_kses(__('The form’s email has no <code>[bexp-unit]</code> tag – add it in the Mail tab, otherwise the unit is not in the email.', 'building-explorer'), array('code' => array())); ?></p>
                                    <?php endif; ?>
                                    <?php if ($cf7_issues && $cf7_edit) : ?>
                                        <p><a href="<?php echo esc_url($cf7_edit); ?>"><?php echo esc_html__('Edit the form in Contact Form 7', 'building-explorer'); ?> →</a></p>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>

                            <?php if (ContactForms::can_create()) : ?>
                                <p class="bexp-contact-form__create">
                                    <a class="button" href="<?php echo esc_url(ContactForms::create_url()); ?>"><?php echo esc_html__('Create a ready form for me', 'building-explorer'); ?></a>
                                    <span class="description"><?php echo esc_html__('A new Contact Form 7 form with name, email, phone, message, consent and the unit field – set here right away. Unsaved changes on this page are lost.', 'building-explorer'); ?></span>
                                </p>
                            <?php elseif (!ContactForms::cf7_active()) : ?>
                                <?php // Only a link to the WP plugin search – the plugin never installs anything by itself. ?>
                                <div class="bexp-contact-form__tip">
                                    <span class="dashicons dashicons-lightbulb" aria-hidden="true"></span>
                                    <p><strong><?php echo esc_html__('Tip', 'building-explorer'); ?></strong><br>
                                        <?php echo esc_html__('With the free Contact Form 7 plugin active you can choose a form from a list or create a ready one with one click.', 'building-explorer'); ?>
                                        <?php if (current_user_can('install_plugins')) : ?>
                                            <a href="<?php echo esc_url(admin_url('plugin-install.php?s=contact+form+7&tab=search&type=term')); ?>"><?php echo esc_html__('Find Contact Form 7', 'building-explorer'); ?> &rarr;</a>
                                        <?php endif; ?>
                                    </p>
                                </div>
                            <?php endif; ?>
                        </div>

                        <details class="bexp-contact-help" data-bexp-contact-when="form"<?php echo $contact_mode === 'form' ? '' : ' hidden'; ?>>
                            <summary><?php echo esc_html__('Contact Form 7 template to copy', 'building-explorer'); ?></summary>
                            <p class="description"><?php echo wp_kses(__('For your own form: the hidden field <code>[hidden bexp-unit]</code> receives the unit name, location, price and link; put <code>[bexp-unit]</code> in the email body.', 'building-explorer'), array('code' => array())); ?></p>
                            <?php
                            $templates = array(
                                'form' => array(__('Form', 'building-explorer'), ContactForms::form_template(), 9),
                                'mail' => array(__('Email body (Mail tab)', 'building-explorer'), ContactForms::mail_template(), 9),
                            );
                            ?>
                            <?php foreach ($templates as $key => $template) : ?>
                                <div class="bexp-copy">
                                    <label class="bexp-field__label" for="bexp-cf7-<?php echo esc_attr($key); ?>"><?php echo esc_html($template[0]); ?></label>
                                    <textarea id="bexp-cf7-<?php echo esc_attr($key); ?>" class="large-text code bexp-copy__text" rows="<?php echo (int) $template[2]; ?>" readonly><?php echo esc_textarea($template[1]); ?></textarea>
                                    <button type="button" class="button bexp-copy__button" data-copied="<?php echo esc_attr__('Copied', 'building-explorer'); ?>"><?php echo esc_html__('Copy', 'building-explorer'); ?></button>
                                </div>
                            <?php endforeach; ?>
                            <?php AiHint::render(__('My WordPress website has a Contact Form 7 form. I need to add the hidden field [hidden bexp-unit] to it (another plugin fills in the name of the apartment by itself) and put the tag [bexp-unit] in the email body in the “Mail” tab. Explain to me step by step where to paste it in the Contact Form 7 form editor and how to send a test enquiry. I am not a programmer.', 'building-explorer'), 'bexp-cf7-ai', __('How to add the unit field to my Contact Form 7 form?', 'building-explorer')); ?>
                        </details>

                        <details class="bexp-contact-help" data-bexp-contact-when="form"<?php echo $contact_mode === 'form' ? '' : ' hidden'; ?>>
                            <summary><?php echo esc_html__('Other form plugins (WPForms, Gravity Forms, Fluent Forms, Elementor…)', 'building-explorer'); ?></summary>
                            <ol>
                                <li><?php echo esc_html__('Add a hidden field to the form.', 'building-explorer'); ?></li>
                                <li><?php echo wp_kses(__('Give it the field name <code>bexp-unit</code> or the CSS class <code>bexp-unit</code> (on the field or on its wrapper) – the plugin fills it in when the form opens.', 'building-explorer'), array('code' => array())); ?></li>
                                <li><?php echo esc_html__('Add that field to the notification email.', 'building-explorer'); ?></li>
                                <li><?php echo esc_html__('Paste the form shortcode above (option “Other form plugin”).', 'building-explorer'); ?></li>
                            </ol>
                            <p class="description"><?php echo esc_html__('Tested with Contact Form 7. With other plugins check one test enquiry before going live.', 'building-explorer'); ?></p>
                            <?php AiHint::render(__('My WordPress website has a form made with [write the plugin: WPForms / Gravity Forms / Fluent Forms / Elementor]. I need to add a hidden field with the field name bexp-unit (or with the CSS class bexp-unit) – another plugin fills in the name of the apartment when the form opens – and add this field to the notification email. Then I need the shortcode of this form. Explain to me step by step how to do it in this plugin. I am not a programmer.', 'building-explorer'), 'bexp-forms-ai', __('How to do it in my form plugin?', 'building-explorer')); ?>
                        </details>
                        </div>

                    <?php $this->card_close(); ?>

                </div>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'statuses' ? ' hidden' : ''; ?>>
                <div class="bexp-cards">
                    <?php $this->card_open('tag', __('Statuses', 'building-explorer'), __('Colors are used on the plan, in the list and in unit details. A hidden status is never shown on the site.', 'building-explorer'), true); ?>
                        <?php echo wp_kses(self::status_art(), \Bexp\Html::allowed()); ?>
                        <table class="widefat striped bexp-statuses">
                            <thead>
                                <tr>
                                    <th><?php echo esc_html__('Status', 'building-explorer'); ?></th>
                                    <th><?php echo esc_html__('Own label', 'building-explorer'); ?></th>
                                    <th><?php echo esc_html__('Color', 'building-explorer'); ?></th>
                                    <th><?php echo esc_html__('Visible on plan', 'building-explorer'); ?></th>
                                    <th><?php echo esc_html__('Clickable', 'building-explorer'); ?></th>
                                    <th><?php echo esc_html__('Names in other systems', 'building-explorer'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                
                                ?>
                                <?php foreach (Statuses::all() as $key => $status) : ?>
                                    <?php $field = $name . '[statuses][' . $key . ']'; ?>
                                    <tr>
                                        <td><span class="bexp-dot" style="background:<?php echo esc_attr($status['color']); ?>" aria-hidden="true"></span><?php echo esc_html($status['default_label'] ?? $status['label']); ?></td>
                                        <td><input type="text" class="regular-text" maxlength="40" name="<?php echo esc_attr($field); ?>[label]" value="<?php echo esc_attr($status['label'] !== ($status['default_label'] ?? $status['label']) ? $status['label'] : ''); ?>" placeholder="<?php echo esc_attr($status['default_label'] ?? $status['label']); ?>" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: status name */ __('Own label of the status “%s”', 'building-explorer'), $status['default_label'] ?? $status['label'])); ?>"></td>
                                        <td><input type="color" name="<?php echo esc_attr($field); ?>[color]" value="<?php echo esc_attr($status['color']); ?>" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: status name */ __('Color of the status “%s”', 'building-explorer'), $status['default_label'] ?? $status['label'])); ?>"></td>
                                        <td><input type="checkbox" name="<?php echo esc_attr($field); ?>[visible]" value="1" <?php checked($status['visible']); ?> <?php disabled(!$status['public']); ?>></td>
                                        <td><input type="checkbox" name="<?php echo esc_attr($field); ?>[clickable]" value="1" <?php checked($status['clickable']); ?> <?php disabled(!$status['public']); ?>></td>
                                        <td>
                                            <?php $aliases = (array) ($status['aliases'] ?? array()); ?>
                                            <?php $status_name = $status['default_label'] ?? $status['label']; ?>
                                            <?php $alias_hint = self::alias_example($key); ?>
                                            <?php  ?>
                                            <?php
                                            // Custom names (CSV files): tags with ✕ (hidden fields [aliases][]) + an "Add" field – assets/admin/settings.js.
                                            // Without JS the add field also has name=[aliases][] – the typed name is saved with the form.
                                            ?>
                                            <div class="bexp-aliases" data-remove-label="<?php /* translators: %s: status name used in another system */ echo esc_attr__('Remove “%s”', 'building-explorer'); ?>">
                                                <p class="bexp-status-names bexp-aliases__own"<?php echo $aliases ? '' : ' hidden'; ?>>
                                                    <span class="bexp-source-badge is-own"><?php echo esc_html_x('Own', 'status names', 'building-explorer'); ?></span>
                                                    <?php foreach ($aliases as $alias) : ?>
                                                        <span class="bexp-status-names__chip is-own"><?php echo esc_html($alias); ?><input type="hidden" name="<?php echo esc_attr($field); ?>[aliases][]" value="<?php echo esc_attr($alias); ?>"><button type="button" class="bexp-aliases__remove" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: name */ __('Remove “%s”', 'building-explorer'), $alias)); ?>">×</button></span>
                                                    <?php endforeach; ?>
                                                </p>
                                                <span class="bexp-aliases__add">
                                                    <input type="text" class="bexp-aliases__input" name="<?php echo esc_attr($field); ?>[aliases][]" data-name="<?php echo esc_attr($field); ?>[aliases][]" maxlength="60" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: status name */ __('Names of the status “%s” in other systems', 'building-explorer'), $status_name)); ?>" placeholder="<?php echo esc_attr($alias_hint); ?>">
                                                    <button type="button" class="button bexp-aliases__button" hidden><?php echo esc_html__('Add', 'building-explorer'); ?></button>
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php // What the columns mean – a short explanation per column under the table (user 2026-12-09: simple, one line each: “Column – what it does”, not two columns). ?>
                        <div class="bexp-embed-info bexp-status-explain">
                            <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                            <div>
                                <p class="bexp-embed-info__title"><?php echo esc_html__('What the columns mean', 'building-explorer'); ?></p>
                                <ul class="bexp-status-explain__list">
                                    <li><strong><?php echo esc_html__('Own label', 'building-explorer'); ?></strong> – <?php echo esc_html__('Your name instead of the default one, e.g. “Free” instead of “Available”. Empty = the default name.', 'building-explorer'); ?></li>
                                    <li><strong><?php echo esc_html__('Color', 'building-explorer'); ?></strong> – <?php echo esc_html__('The color of the status on the plan, in the list and in the unit details.', 'building-explorer'); ?></li>
                                    <li><strong><?php echo esc_html__('Visible on plan', 'building-explorer'); ?></strong> – <?php echo esc_html__('The outline of such a unit is drawn on the plan.', 'building-explorer'); ?></li>
                                    <li><strong><?php echo esc_html__('Clickable', 'building-explorer'); ?></strong> – <?php echo esc_html__('A click on the unit opens its details. Usually off for sold units.', 'building-explorer'); ?></li>
                                    <li><strong><?php echo esc_html__('Names in other systems', 'building-explorer'); ?></strong> – <?php echo esc_html__('How this status is called in your Excel file or sales system, e.g. “free” or “preliminary reservation”. Type the name and press Add – the import will then recognize it.', 'building-explorer'); ?></li>
                                </ul>
                                <?php  ?>
                                <p class="bexp-status-explain__note"><?php echo esc_html__('After changing an own label, the previous one is kept among the names in other systems – files exported earlier keep working.', 'building-explorer'); ?></p>
                            </div>
                        </div>
                        <?php
                        // Folded "Ask AI": which of our statuses the names from a price list / another system belong to.
                        $status_names = implode(', ', array_map(function ($s) {
                            return $s['label'];
                        }, Statuses::all()));
                        AiHint::render(
                            sprintf(
                                /* translators: %s: the statuses of the site, comma-separated */
                                __('In my price list file (or in my sales system) the apartments have these status names: [paste all names from the status column]. My website has only these statuses: %s. Assign each of my names to one of them, according to what the name means for a client (whether the apartment can still be bought). Give the result as a list: status on the website – my names separated by commas. List the names you are not sure about separately, with a short question.', 'building-explorer'),
                                $status_names
                            ),
                            'bexp-statuses-ai',
                            __('Which status should my names belong to?', 'building-explorer'),
                            false,
                            __('Enter the names in the “Names in other systems” column next to the right status (Add or Enter) and save.', 'building-explorer')
                        );
                        ?>
                    <?php $this->card_close(); ?>

                </div>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'prices' ? ' hidden' : ''; ?>>
                <div class="bexp-cards">
                    <?php $this->card_open('visibility', __('Prices on the site', 'building-explorer'), '', true); // full width – the tip sits beside the switch ?>
                        <?php // The switch + on the right, while prices are off, a tip to check them on an unpublished page first (walkthrough 2026-12-11; CSS :has). ?>
                        <div class="bexp-prices-row">
                        <div class="bexp-field" id="bexp-focus-prices">
                            <span class="bexp-field__label"><?php echo esc_html__('Prices on the site', 'building-explorer'); ?></span>
                            <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[show_prices]" value="1" data-bexp-consent="prices" <?php checked($settings['show_prices']); ?>> <?php echo esc_html__('Show unit prices on the site', 'building-explorer'); ?></label>
                            <p class="description"><?php echo esc_html__('Off by default: prices stay in the admin panel only. When you switch it on you confirm that you are responsible for the published data.', 'building-explorer'); ?></p>
                            <p class="bexp-consent-note" data-bexp-consent-off<?php echo $settings['show_prices'] ? ' hidden' : ''; ?>><?php echo esc_html__('Prices are hidden everywhere on the site: plan, unit details, list, REST API.', 'building-explorer'); ?></p>
                        </div>
                        <aside class="bexp-prices-tip">
                            <span class="dashicons dashicons-lightbulb" aria-hidden="true"></span>
                            <div>
                                <p class="bexp-prices-tip__title"><?php echo esc_html__('Tip: check first, then publish', 'building-explorer'); ?></p>
                                <p><?php echo esc_html__('Before visitors see the prices, check them on a draft: keep the page with the plan unpublished, switch prices on and look at it in the preview. Do the prices, prices per m² and promotions match your price list? Only then publish the page.', 'building-explorer'); ?></p>
                                <p class="bexp-prices-tip__note"><?php echo esc_html__('If the page with the plan is already published, the prices appear on it as soon as you save.', 'building-explorer'); ?></p>
                            </div>
                        </aside>
                        </div>
                        <?php // Folded "Ask AI": which prices the law requires – depends on the country, the plugin does not decide it. Under the info box of the price switch – seen before prices are switched on (user 2026-12-09). ?>
                        <?php AiHint::render(__('I am a real estate developer and I sell apartments in [write the country]. On my WordPress website I show apartment prices, promotional prices, the lowest price in the 30 days before a promotion and the price history. Explain to me in simple words which rules in my country apply to showing apartment prices on a developer\'s website (e.g. price transparency, price per m², the lowest price before a reduction), what I must show, what I do not have to show and what to watch out for with promotions. Say clearly that this is not legal advice and what is worth checking with a lawyer. I am not a lawyer.', 'building-explorer'), 'bexp-prices-law-ai', __('Which prices do I have to show on the website?', 'building-explorer')); ?>
                    <?php $this->card_close(); ?>

                    <div class="bexp-consent-deps" data-bexp-consent-deps<?php echo $settings['show_prices'] ? '' : ' hidden'; ?>>
                    <?php $this->card_open('chart-line', __('Price history on the site', 'building-explorer')); ?>
                        <div class="bexp-field">
                            <span class="bexp-field__label"><?php echo esc_html__('Price history on the site', 'building-explorer'); ?></span>
                            <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[price_history_public]" value="1" data-bexp-consent="price_history" <?php checked($settings['price_history_public']); ?>> <?php echo esc_html__('Show the price history of units on the site', 'building-explorer'); ?></label>
                            <p class="description"><?php echo esc_html__('Adds the “Price history” column to the unit list – its icon opens a window with the price changes of the unit (date, price, price per m²). Hidden prices of sold units stay hidden. You can switch the column off in Settings › Units list.', 'building-explorer'); ?></p>
                        </div>
                    <?php $this->card_close(); ?>

                    <?php $this->card_open('money-alt', __('Sales currency', 'building-explorer')); ?>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-currency"><?php echo esc_html__('Sales currency', 'building-explorer'); ?></label>
                            <select id="bexp-currency" name="<?php echo esc_attr($name); ?>[currency]">
                                <?php foreach (Currencies::all() as $code => $label) : ?>
                                    <option value="<?php echo esc_attr($code); ?>" <?php selected(Currencies::current(), $code); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description"><?php echo esc_html__('Used for all unit prices. Changing it is recorded in the price history of every unit.', 'building-explorer'); ?></p>
                        </div>
                        <?php echo wp_kses($this->more_open(), \Bexp\Html::allowed()); ?>
                        <div class="bexp-field">
                            <span class="bexp-field__label"><?php echo esc_html__('Prices of sold units', 'building-explorer'); ?></span>
                            <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[hide_sold_prices]" value="1" data-bexp-consent="sold_prices" data-bexp-consent-when="off" <?php checked($settings['hide_sold_prices']); ?>> <?php echo esc_html__('Hide prices of sold units on the site', 'building-explorer'); ?></label>
                            <p class="description"><?php echo esc_html__('Applies everywhere on the site: unit details and unit page, list, plan tooltips, accessory unit prices and the REST API. Prices stay in the admin panel and in the price history.', 'building-explorer'); ?></p>
                        </div>
                        </details>
                    <?php $this->card_close(); ?>

                    <?php // Not "Promotions": the promotion itself is set per unit (bexp_promo) – this card only adds the lowest-price note. ?>
                    <?php $this->card_open('tag', __('Lowest price in 30 days', 'building-explorer')); ?>
                        <?php $lowest_mode = Options::lowest_price_mode(); ?>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-lowest-price"><?php echo esc_html__('Lowest price in 30 days', 'building-explorer'); ?></label>
                            <select id="bexp-lowest-price" name="<?php echo esc_attr($name); ?>[show_lowest_price]">
                                <option value="" <?php selected($lowest_mode, ''); ?>><?php echo esc_html__('Do not show', 'building-explorer'); ?></option>
                                <option value="reduction" <?php selected($lowest_mode, 'reduction'); ?>><?php echo esc_html__('Only next to a reduced price (EU minimum)', 'building-explorer'); ?></option>
                                <option value="always" <?php selected($lowest_mode, 'always'); ?>><?php echo esc_html__('Always next to the price', 'building-explorer'); ?></option>
                            </select>
                            <p class="description"><?php echo esc_html__('An (i) next to the price – in the unit details, on the unit page and in the list. With a reduced price: the lowest price in the 30 days before the reduction (from the price history; the field in the unit overrides it; without history – the regular price). “Always”: units without a reduction show the lowest price in the last 30 days. EU rules require it only with a price reduction – check the rules of your country.', 'building-explorer'); ?></p>
                        </div>
                    <?php $this->card_close(); ?>

                    </div>

                </div>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'table' ? ' hidden' : ''; ?>>
                <?php // The list options open from dots on the sketch (option_open() collects them, render_spots() prints them). ?>
                    <?php
                    $groups = array(
                        'list_filters' => array(__('Filters', 'building-explorer'), UnitsList::filter_options(), 'filter'),
                        'list_columns' => array(__('Columns', 'building-explorer'), UnitsList::column_options(), 'columns'),
                    );
                    ?>
                    <?php foreach ($groups as $key => $group) : ?>
                        <?php $enabled = UnitsList::enabled($key, $group[1]); ?>
                        <?php $this->option_open($key, $group[0], $group[2]); ?>
                            <fieldset class="bexp-settings-checks">
                                <legend class="screen-reader-text"><?php echo esc_html($group[0]); ?></legend>
                                <div class="bexp-settings-checks__list">
                                    <?php if ($key === 'list_columns') : ?>
                                        <?php  ?>
                                        <div class="bexp-settings-checks__item"><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[list_col_title]" value="1" aria-describedby="bexp-col-title-note" <?php checked($settings['list_col_title']); ?>> <?php echo esc_html__('Unit', 'building-explorer'); ?></label></div>
                                    <?php endif; ?>
                                    <?php foreach ($group[1] as $item => $label) : ?>
                                        <?php if ($key === 'list_columns' && $item === 'history' && empty($settings['price_history_public'])) : // the column needs "Price history on the site" (Prices tab) – hidden, choice kept ?>
                                            <?php if (in_array($item, $enabled, true)) : ?>
                                                <input type="hidden" name="<?php echo esc_attr($name); ?>[<?php echo esc_attr($key); ?>][]" value="<?php echo esc_attr($item); ?>">
                                            <?php endif; ?>
                                            <?php continue; ?>
                                        <?php endif; ?>
                                        <div class="bexp-settings-checks__item">
                                            <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[<?php echo esc_attr($key); ?>][]" value="<?php echo esc_attr($item); ?>" <?php checked(in_array($item, $enabled, true)); ?>> <?php echo esc_html($label); ?></label>
                                            <?php if ($key === 'list_columns' && $item === 'level') : // storey format – also used by the storey filter ?>
                                                <select class="bexp-settings-checks__option" name="<?php echo esc_attr($name); ?>[list_level]" aria-label="<?php echo esc_attr__('Storey format', 'building-explorer'); ?>" title="<?php echo esc_attr__('Storey format – also in the storey filter', 'building-explorer'); ?>">
                                                    <option value="number" <?php selected($settings['list_level'], 'number'); ?>><?php echo esc_html__('Number – 1, 0, -1', 'building-explorer'); ?></option>
                                                    <option value="name" <?php selected($settings['list_level'], 'name'); ?>><?php echo esc_html(\Bexp\Levels::label(1) . ', ' . \Bexp\Levels::label(0) . ', ' . \Bexp\Levels::label(-1)); ?></option>
                                                </select>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <?php // Select / deselect all – small text links below the boxes (assets/admin/settings.js; without JS hidden). ?>
                                <p class="bexp-settings-checks__all" hidden>
                                    <button type="button" class="button-link" data-bexp-check="all"><?php echo esc_html__('Select all', 'building-explorer'); ?></button>
                                    <span aria-hidden="true">·</span>
                                    <button type="button" class="button-link" data-bexp-check="none"><?php echo esc_html__('Deselect all', 'building-explorer'); ?></button>
                                </p>
                                <?php if ($key === 'list_columns') : ?>
                                    <?php  ?>
                                    <div class="notice notice-info inline bexp-settings-note" id="bexp-col-title-note">
                                        <p><span class="dashicons dashicons-info-outline" aria-hidden="true"></span> <span><strong><?php echo esc_html__('Unit', 'building-explorer'); ?></strong> – <?php echo esc_html__('without this column the name stays for screen readers and a click on the row still opens the unit.', 'building-explorer'); ?></span></p>
                                    </div>
                                <?php endif; ?>
                            </fieldset>
                        <?php $this->option_close(); ?>
                    <?php endforeach; ?>

                    <?php // Defaults of every units list – a block / shortcode overrides them only when it sets its own value ("As in settings"). Each at its part of the sketch. ?>
                    <?php
                    
                    ?>
                    <?php $this->option_open('list_more', __('More options', 'building-explorer'), 'admin-generic'); ?>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-list-sort"><?php echo esc_html__('Default sorting', 'building-explorer'); ?></label>
                            <select id="bexp-list-sort" name="<?php echo esc_attr($name); ?>[list_default_sort]">
                                <?php foreach (UnitsList::sort_options() as $value => $label) : ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['list_default_sort'], $value); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-list-type"><?php echo esc_html__('Type selected by default', 'building-explorer'); ?></label>
                            <select id="bexp-list-type" name="<?php echo esc_attr($name); ?>[list_default_type]">
                                <option value=""><?php echo esc_html__('All', 'building-explorer'); ?></option>
                                <?php foreach (\Bexp\UnitTypes::options() as $value => $label) : ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['list_default_type'], $value); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-list-status"><?php echo esc_html__('Status selected by default', 'building-explorer'); ?></label>
                            <select id="bexp-list-status" name="<?php echo esc_attr($name); ?>[list_default_status]">
                                <option value=""><?php echo esc_html__('All', 'building-explorer'); ?></option>
                                <?php foreach (UnitsList::status_options() as $value => $label) : ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected($settings['list_default_status'], $value); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <p class="bexp-field__label"><?php echo esc_html__('Splitting the list', 'building-explorer'); ?></p>
                        <fieldset class="bexp-field">
                            <legend class="screen-reader-text"><?php echo esc_html__('Splitting the list', 'building-explorer'); ?></legend>
                            <?php foreach (UnitsList::pagination_options() as $mode => $label) : ?>
                                <label><input type="radio" name="<?php echo esc_attr($name); ?>[list_pagination]" value="<?php echo esc_attr($mode); ?>" data-bexp-pagination <?php checked($settings['list_pagination'], $mode); ?>> <?php echo esc_html($label); ?></label>
                            <?php endforeach; ?>
                        </fieldset>
                        <div class="bexp-field" data-bexp-per-page<?php echo $settings['list_pagination'] === 'none' ? ' hidden' : ''; ?>>
                            <label class="bexp-field__label" for="bexp-list-per-page"><?php echo esc_html__('Units per page', 'building-explorer'); ?></label>
                            <input type="number" class="small-text" id="bexp-list-per-page" name="<?php echo esc_attr($name); ?>[list_per_page]" value="<?php echo (int) $settings['list_per_page']; ?>" min="1" max="<?php echo (int) UnitsList::MAX_PER_PAGE; ?>" step="1">
                            <p class="description"><?php echo esc_html__('How many units are shown at first and on each page (or added by “Show more”). Only these are in the page HTML – the page loads faster with long lists.', 'building-explorer'); ?></p>
                        </div>
                        <div class="bexp-field">
                            <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[list_follow_plan]" value="1" <?php checked(!empty($settings['list_follow_plan'])); ?>> <?php echo esc_html__('The list below the plan follows the plan', 'building-explorer'); ?></label>
                            <p class="description"><?php echo esc_html__('On: the list shows only the units of the building or floor open on the plan. Off: the list always shows all units, with the Building and Storey filters.', 'building-explorer'); ?></p>
                        </div>
                        <div class="bexp-field">
                            <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[list_copy_link]" value="1" <?php checked($settings['list_copy_link']); ?>> <?php echo esc_html__('Show the “Copy link to results” button', 'building-explorer'); ?></label>
                            <p class="description"><?php echo esc_html__('The button appears when a visitor filters the list. The filters are kept in the page address also without it.', 'building-explorer'); ?></p>
                        </div>
                        <p class="description"><?php echo esc_html__('Default for every list; a block or shortcode can set its own.', 'building-explorer'); ?></p>
                    <?php $this->option_close(); ?>
                <?php $this->render_list_preview($settings); ?>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'style' ? ' hidden' : ''; ?>>
                <?php $this->render_style(); ?>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'appearance' ? ' hidden' : ''; ?>>
                <?php $this->render_appearance($settings); ?>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'unit' ? ' hidden' : ''; ?>>
                <?php $this->render_unit_card(); ?>
                </div>

                <div class="bexp-settings__tab"<?php echo $tab !== 'advanced' ? ' hidden' : ''; ?>>
                <div class="bexp-cards">
                    <?php $this->card_open('admin-links', __('URLs', 'building-explorer'), '', true); ?>
                        <div class="bexp-url-cols"><?php // the two addresses side by side (walkthrough 2026-12-11) ?>
                        <?php
                        // Only a unit has its own page (estates and buildings – the plan is on the "Development page").
                        $slugs = array(
                            'unit_slug' => __('Unit base', 'building-explorer'),
                        );
                        foreach ($slugs as $key => $label) :
                            ?>
                            <div class="bexp-field">
                                <label class="bexp-field__label" for="bexp-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                                <span class="bexp-field__url"><code><?php echo esc_html(home_url('/')); ?></code><input type="text" id="bexp-<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($name); ?>[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($settings[$key]); ?>" class="regular-text" aria-describedby="bexp-<?php echo esc_attr($key); ?>-note"><code>/…</code></span>
                                <div class="bexp-embed-info bexp-url-hash-info" id="bexp-<?php echo esc_attr($key); ?>-note">
                                    <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                    <div>
                                        <p><?php echo esc_html__('Every unit has its own page on your site (with photos, the plan and the enquiry button). Its address is made of this word and the name of the unit.', 'building-explorer'); ?></p>
                                        <p class="bexp-url-hash-info__example"><?php echo esc_html__('Example:', 'building-explorer'); ?> <code><?php echo esc_html(home_url('/')); ?><strong><?php echo esc_html($settings[$key]); ?></strong>/a-1-4/</code></p>
                                        <ul>
                                            <li><?php echo wp_kses(__('<strong>You do not have to change anything</strong> – the default word works. Change it only if you want a different one, e.g. “apartments” or “offer”.', 'building-explorer'), array('strong' => array())); ?></li>
                                            <li><?php echo esc_html__('Best set it once, before you share the links. After a change, old links to unit pages (sent to clients or found in Google) may stop working.', 'building-explorer'); ?></li>
                                            <li><?php echo esc_html__('Do not use a word that is already the address of another page on your site.', 'building-explorer'); ?></li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <div class="bexp-field">
                            <label class="bexp-field__label" for="bexp-url_hash"><?php echo esc_html__('Plan and unit address', 'building-explorer'); ?></label>
                            <span class="bexp-field__url"><code><?php echo esc_html(home_url('/…/#')); ?></code><input type="text" id="bexp-url_hash" name="<?php echo esc_attr($name); ?>[url_hash]" value="<?php echo esc_attr($settings['url_hash'] ?? 'bexp'); ?>" class="regular-text" maxlength="30" placeholder="bexp" aria-describedby="bexp-url_hash-note"><code>-90</code></span>
                            <div class="bexp-embed-info bexp-url-hash-info" id="bexp-url_hash-note">
                                <span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
                                <div>
                                    <p><?php echo esc_html__('When a visitor clicks a building, floor or unit on the plan, an ending is added to the page address. Thanks to it, a link copied from the browser opens the plan in the same place – e.g. a specific apartment.', 'building-explorer'); ?></p>
                                    <p class="bexp-url-hash-info__example"><?php echo esc_html__('Example:', 'building-explorer'); ?> <code><?php echo esc_html(home_url('/investment/')); ?>#<mark class="bexp-urlpart is-word"><?php echo esc_html($settings['url_hash'] ?? 'bexp'); ?></mark>-<mark class="bexp-urlpart is-num">90</mark></code></p>
                                    <ul>
                                        <?php // The two parts coloured like in the example above (walkthrough 2026-12-11). ?>
                                        <li class="bexp-urlpart-note is-word"><?php echo wp_kses(__('<strong>The word before the number</strong> is what you set here – e.g. “plan” or “apartment” instead of “bexp”. Only lowercase letters, digits and hyphens.', 'building-explorer'), array('strong' => array())); ?></li>
                                        <li class="bexp-urlpart-note is-num"><?php echo wp_kses(__('<strong>The number</strong> is set by the plugin itself (it is the number of the building, floor or unit in WordPress) – you do not change it.', 'building-explorer'), array('strong' => array())); ?></li>
                                        <li><?php echo esc_html__('Links with “bexp” sent earlier keep working after a change.', 'building-explorer'); ?></li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        </div>
                    <?php $this->card_close(); ?>

                    <?php // Speed-up / cache plugins delay or combine scripts and keep old copies of pages – the most common "the plan stopped working". ?>
                    <?php $this->card_open('performance', __('Plugins that speed up the site', 'building-explorer'), '', true); ?>
                        <div class="bexp-embed-info bexp-cache-info">
                            <span class="dashicons dashicons-warning" aria-hidden="true"></span>
                            <div>
                                <p class="bexp-embed-info__title"><?php echo esc_html__('Does the plan not react to clicks or show old prices?', 'building-explorer'); ?></p>
                                <p><?php echo esc_html__('Plugins that speed up the site (WP Rocket, LiteSpeed Cache, Autoptimize, W3 Total Cache, SiteGround Optimizer, Cloudflare) can delay or combine scripts and keep old copies of pages. Then the plan may not react to clicks, the list may not filter, or the site may show old prices and statuses.', 'building-explorer'); ?></p>
                                <p class="bexp-embed-info__title"><?php echo esc_html__('What usually helps:', 'building-explorer'); ?></p>
                                <ul>
                                    <li><?php
                                        /* translators: %s: the plugin folder */
                                        echo wp_kses(sprintf(esc_html__('in the speed-up plugin, exclude scripts from the folder %s from delaying and combining,', 'building-explorer'), '<code>wp-content/plugins/building-explorer/</code>'), \Bexp\Html::allowed());
                                    ?></li>
                                    <li><?php echo esc_html__('clear the cache in that plugin after a bigger change of prices or statuses.', 'building-explorer'); ?></li>
                                </ul>
                            </div>
                        </div>
                        <?php
                        AiHint::render(__('My WordPress website uses a plugin that speeds up the site: [write its name: WP Rocket / LiteSpeed Cache / Autoptimize / W3 Total Cache / SiteGround Optimizer / Cloudflare]. I also have the Building Explorer plugin with an interactive plan of apartments (shortcode [building_explorer]). With the optimization turned on, the plan [describe: does not react to clicks / the list does not filter / shows old prices or statuses]. Explain to me step by step how to exclude the scripts from the folder wp-content/plugins/building-explorer/ from delaying and combining in this plugin, and how to clear its cache after I change prices. I am not a programmer.', 'building-explorer'), 'bexp-cache-ai', __('How to set it up in my speed-up plugin?', 'building-explorer'));
                        ?>
                    <?php $this->card_close(); ?>

                    <?php $this->card_open('trash', __('Uninstall', 'building-explorer')); ?>
                        <?php
                        // Switched only by its own button with a question (delete_data_action); the form keeps the stored value.
                        $delete_on = !empty($settings['delete_data']);
                        $del_done  = isset($_GET['bexp_del']) ? sanitize_key(wp_unslash($_GET['bexp_del'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a message only
                        $del_url   = wp_nonce_url(add_query_arg(array('action' => 'bexp_delete_data', 'on' => $delete_on ? '0' : '1'), admin_url('admin-post.php')), 'bexp_delete_data');
                        ?>
                        <input type="hidden" name="<?php echo esc_attr($name); ?>[delete_data]" value="<?php echo $delete_on ? '1' : ''; ?>">
                        <div class="bexp-uninstall" id="bexp-uninstall">
                            <?php if (in_array($del_done, array('on', 'off'), true)) : ?>
                                <div class="notice notice-success inline"><p><?php echo esc_html($del_done === 'on' ? __('Saved: the data will be deleted together with the plugin.', 'building-explorer') : __('Saved: the data will be kept when the plugin is deleted.', 'building-explorer')); ?></p></div>
                            <?php endif; ?>
                            <p class="bexp-uninstall__state<?php echo $delete_on ? ' is-on' : ''; ?>">
                                <span class="dashicons dashicons-<?php echo $delete_on ? 'warning' : 'shield'; ?>" aria-hidden="true"></span>
                                <?php echo esc_html($delete_on ? __('When you delete the plugin, all estates, buildings, floors, units and price history will be deleted too.', 'building-explorer') : __('When you delete the plugin, your estates, buildings, floors, units and price history stay in the database – after installing it again everything is back.', 'building-explorer')); ?>
                            </p>
                            <div class="bexp-embed-info bexp-uninstall__info">
                                <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                                <div>
                                    <p><?php echo esc_html__('Deactivating the plugin never deletes anything – this concerns only deleting it in Plugins.', 'building-explorer'); ?></p>
                                    <p><a href="<?php echo esc_url(admin_url('plugins.php')); ?>"><?php echo esc_html__('Go to installed plugins', 'building-explorer'); ?> &rarr;</a></p>
                                </div>
                            </div>
                            <?php if ($delete_on) : ?>
                                <a class="button" href="<?php echo esc_url($del_url); ?>" data-bexp-confirm-link="<?php echo esc_attr__('Keep the data when the plugin is deleted?', 'building-explorer'); ?>"><?php echo esc_html__('Keep the data', 'building-explorer'); ?></a>
                            <?php else : ?>
                                <a class="button bexp-uninstall__danger" href="<?php echo esc_url($del_url); ?>" data-bexp-confirm-link="<?php echo esc_attr__('Are you sure? When you delete the plugin, all estates, buildings, floors, units and price history will be deleted for good. This cannot be undone.', 'building-explorer'); ?>"><?php echo esc_html__('Delete the data together with the plugin', 'building-explorer'); ?></a>
                            <?php endif; ?>
                        </div>
                    <?php $this->card_close(); ?>
                </div>
                </div>

                <?php // Save is active only after a change (settings.js: initDirtyState) – the status next to it says why. ?>
                <div class="bexp-settings__save" data-bexp-save-bar>
                    <?php submit_button(null, 'primary', 'submit', false); ?>
                    <span class="bexp-settings__dirty" data-bexp-dirty-label data-clean="<?php echo esc_attr__('No changes to save', 'building-explorer'); ?>" data-dirty="<?php echo esc_attr__('You have unsaved changes', 'building-explorer'); ?>"></span>
                </div>
            </form>
            <?php // Confirmation window (Consent): opened by checkboxes with data-bexp-consent – assets/admin/settings.js. ?>
            <dialog class="bexp-consent" id="bexp-consent" data-need-tick="<?php echo esc_attr__('Tick the box above to confirm.', 'building-explorer'); ?>">
                <h2 class="bexp-consent__title"></h2>
                <p class="bexp-consent__text"></p>
                <label class="bexp-consent__check"><input type="checkbox" id="bexp-consent-check" aria-describedby="bexp-consent-error"> <?php echo esc_html(Consent::label()); ?></label>
                <div class="bexp-consent__buttons">
                    <button type="button" class="button" data-bexp-consent-cancel><?php echo esc_html__('Cancel', 'building-explorer'); ?></button>
                    <button type="button" class="button button-primary" data-bexp-consent-ok aria-disabled="true"><?php echo esc_html__('Confirm', 'building-explorer'); ?></button>
                </div>
                <p class="bexp-consent__error" id="bexp-consent-error" role="alert"></p>
            </dialog>
            <script type="application/json" id="bexp-consent-texts"><?php echo wp_json_encode(Consent::items(), JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
            <?php if ($in_start) : ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Settings card (General / Statuses / Prices / Units list / Advanced tabs) – the same look as the cards
     * in the settings: icon, title, optional description; cards in the .bexp-cards grid (2 columns, $wide = full width).
     */
    /** Highlighted tabs (tab key => dashicon): what visitors see – the plan, the units list, the unit card. */
    const MAIN_TABS = array('appearance' => 'location-alt', 'table' => 'list-view', 'unit' => 'id-alt');

    /**
     * Two animated pictures above the statuses table (walkthrough 2026-12-11): what "Visible on plan" changes –
     * the outline on the floor plan and the row in the tooltip. The "Unavailable" unit appears and disappears
     * together with a ticking box; real labels and colors of the statuses.
     */
    private static function status_art(): string
    {
        $all   = \Bexp\Statuses::all();
        $shown = array('available' => 12, 'reserved' => 3, 'sold' => 8);
        $rows  = '';
        foreach ($shown as $key => $count) {
            $rows .= '<span class="bexp-statart__row"><i style="background:' . esc_attr($all[$key]['color']) . '"></i>' . esc_html($all[$key]['label']) . '<b>' . (int) $count . '</b></span>';
        }
        $rows .= '<span class="bexp-statart__row is-toggled"><i style="background:' . esc_attr($all['unavailable']['color']) . '"></i>' . esc_html($all['unavailable']['label']) . '<b>2</b></span>';

        $fill = function (string $key): string {
            return esc_attr(\Bexp\Statuses::get($key)['color']);
        };
        $plan = '<svg class="bexp-statart__plan" viewBox="0 0 200 110">'
            . '<rect x="4" y="4" width="192" height="102" rx="3" fill="#fff" stroke="#8c8f94" stroke-width="2"/>'
            . '<rect x="8" y="8" width="58" height="56" fill="' . $fill('available') . '" fill-opacity=".45" stroke="' . $fill('available') . '" stroke-width="2"/>'
            . '<rect x="70" y="8" width="58" height="56" fill="' . $fill('reserved') . '" fill-opacity=".45" stroke="' . $fill('reserved') . '" stroke-width="2"/>'
            . '<rect x="132" y="8" width="60" height="56" fill="' . $fill('sold') . '" fill-opacity=".45" stroke="' . $fill('sold') . '" stroke-width="2"/>'
            . '<rect x="8" y="76" width="120" height="26" fill="#f0f0f1"/>'
            . '<rect class="is-toggled" x="132" y="68" width="60" height="34" fill="' . $fill('unavailable') . '" fill-opacity=".45" stroke="' . $fill('unavailable') . '" stroke-width="2"/>'
            . '</svg>';

        // A drawn checkbox with an animated cursor clicking it – clearly a demo, not a control (walkthrough 2026-12-11).
        $toggle = '<span class="bexp-statart__toggle"><span class="bexp-statart__box"><svg viewBox="0 0 16 16"><path d="M3 8.5l3 3 7-7" fill="none" stroke="#fff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            . '<svg class="bexp-statart__cursor" viewBox="0 0 24 24" width="20" height="20"><path d="M5 2l14 11.5-6.3.8 3.7 7.4-2.9 1.4-3.6-7.5L5 20z" fill="#1d2327" stroke="#fff" stroke-width="1.4" stroke-linejoin="round"/></svg></span>'
            . esc_html($all['unavailable']['label']) . ' – ' . esc_html__('Visible on plan', 'building-explorer') . '</span>';

        // One box for both pictures (walkthrough 2026-12-11: the same switch twice made no sense).
        return '<div class="bexp-statart" aria-hidden="true">' . $toggle
            . '<div class="bexp-statart__items">'
            . '<figure class="bexp-statart__item"><span class="bexp-statart__stage">' . $plan . '</span>'
            . '<figcaption>' . esc_html__('On the plan – the outline of the unit', 'building-explorer') . '</figcaption></figure>'
            . '<figure class="bexp-statart__item"><span class="bexp-statart__stage is-tooltip"><span class="bexp-statart__tip"><span class="bexp-statart__tiphead"></span>' . $rows . '</span></span>'
            . '<figcaption>' . esc_html__('In the tooltip – a row with the number of units', 'building-explorer') . '</figcaption></figure>'
            . '</div></div>';
    }

    

    

    private function card_open(string $icon, string $title, string $intro = '', bool $wide = false): void
    {
        ?>
        <section class="bexp-card<?php echo $wide ? ' is-wide' : ''; ?>">
            <header class="bexp-card__head">
                <span class="dashicons dashicons-<?php echo esc_attr($icon); ?>" aria-hidden="true"></span>
                <h2><?php echo esc_html($title); ?></h2>
            </header>
            <div class="bexp-card__body">
            <?php if ($intro !== '') : ?>
                <p class="bexp-card__intro"><?php echo esc_html($intro); ?></p>
            <?php endif; ?>
        <?php
    }

    /**
     * "Units list" tab: full-width sketch of the list with sample data. It follows the form live (assets/admin/list-preview.js):
     * ticked filters and columns, storey format, the default type, status and sorting
     * (rows outside the default type / status are hidden, rows are sorted) and the filter panel color.
     * Elements: data-bexp-pf="<filter>" / data-bexp-pc="<column>"; always-on ones have no attribute.
     */
    /**
     * Note above a preview (Lista lokali / Rzut / Karta lokalu) while prices are hidden on the site (Settings › Prices).
     * The previews show the prices dimmed; settings.js syncPrices() toggles the note and the dimming live.
     */
    private function prices_off_note(): string
    {
        $link = '<a href="' . esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => 'prices'), admin_url('admin.php'))) . '">' . esc_html__('Settings › Prices', 'building-explorer') . '</a>';
        /* translators: %s: link to the Prices tab of the settings. */
        $text = sprintf(esc_html__('Prices are turned off on the site (%s). Here they are greyed out, only so you can set their look.', 'building-explorer'), $link);
        return '<p class="bexp-lp-prices-note" data-bexp-prices-off' . (Options::get()['show_prices'] ? ' hidden' : '') . '><span class="dashicons dashicons-hidden" aria-hidden="true"></span><span>' . $text . '</span></p>';
    }

    private function render_list_preview(array $settings): void
    {
        $cur    = \Bexp\Currencies::current();
        $select = static function (string $key, string $label, string $value, string $role = '') {
            return '<div class="bexp-lp__field" data-bexp-pf="' . esc_attr($key) . '"><span>' . esc_html($label) . '</span><div class="bexp-lp__select"' . ($role !== '' ? ' data-lp-value="' . esc_attr($role) . '"' : '') . '>' . esc_html($value) . '</div></div>';
        };
        // Toggle field as on the site: an icon and the text in a frame.
        $toggle = static function (string $key, string $label, string $text, string $icon) {
            return '<div class="bexp-lp__field" data-bexp-pf="' . esc_attr($key) . '"><span>' . esc_html($label) . '</span><div class="bexp-lp__toggle">' . $icon . '<em>' . esc_html($text) . '</em></div></div>';
        };
        $tag   = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 12.6V4.5a1 1 0 0 1 1-1h8.1l8 8a1.4 1.4 0 0 1 0 2l-7 7a1.4 1.4 0 0 1-2 0z"/><circle cx="8.2" cy="8.2" r="1.4"/></svg>';
        
        $chart = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 20h18M4 16l5-5 4 3 7-8" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>';
        $range = static function (string $key, string $label, string $value) {
            return '<div class="bexp-lp__field" data-bexp-pf="' . esc_attr($key) . '"><span>' . esc_html($label) . '</span><div class="bexp-lp__select bexp-lp__range">' . esc_html($value) . '</div></div>';
        };
        $all = __('All', 'building-explorer');

        $columns = array(
            'building'   => __('Building', 'building-explorer'),
            'level'      => __('Storey', 'building-explorer'),
            'type'       => __('Type', 'building-explorer'),
            'rooms'      => __('Rooms', 'building-explorer'),
            'area'       => __('Area', 'building-explorer'),
            'completion' => __('Completion', 'building-explorer'),
            'price'      => __('Price', 'building-explorer'),
            'history'    => __('Price history', 'building-explorer'),
            'status'     => __('Status', 'building-explorer'),
        );
        // Labels and colors as set in the Statuses tab.
        $status = array();
        foreach (array('available', 'reserved', 'sold') as $key) {
            $data         = \Bexp\Statuses::get($key);
            $status[$key] = array($data['label'], $data['color']);
        }
        $types = \Bexp\UnitTypes::options();
        // Sample units: title, building, storey, type, rooms, area, completion, price, status, old price (promotion).
        $rows = array(
            array('A.1.03', 'A', 1, 'apartment', 2, 38.4, 'Q4 2027', 412000, 'available', 0),
            array('A.2.07', 'A', 2, 'apartment', 3, 61.2, 'Q4 2027', 684500, 'reserved', 0),
            array('B.3.11', 'B', 3, 'apartment', 4, 84.9, 'Q2 2028', 931000, 'available', 989000),
            array('B.4.02', 'B', 4, 'apartment', 3, 57.5, 'Q2 2028', 642000, 'sold', 0),
            array('G.07', 'A', -1, 'garage', 0, 14.0, 'Q4 2027', 45000, 'available', 0),
        );
        $price = static function ($value) use ($cur) {
            return \Bexp\Format::number((float) $value, 0) . ' ' . $cur;
        };
        $level = static function (int $value) use ($settings) {
            return $settings['list_level'] === 'name' ? \Bexp\Levels::label($value) : (string) $value;
        };
        ?>
        <div class="bexp-lp-wrap" data-bexp-list-preview data-bexp-history-public="<?php echo !empty($settings['price_history_public']) ? '1' : '0'; ?>"<?php  ?>>
            <section class="bexp-card is-wide">
                <header class="bexp-card__head">
                    <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                    <h2><?php echo esc_html__('Preview', 'building-explorer'); ?></h2>
                </header>
                <div class="bexp-card__body">
                    <?php echo wp_kses($this->prices_off_note(), \Bexp\Html::allowed()); ?>
                    <?php $look = Appearance::current(); ?>
                    <?php // Zoom like the Plan / Unit card previews (appearance.js): the sketch as a layer above the screen. ?>
                    <div class="bexp-lp-zoom" data-label="<?php echo esc_attr__('Preview', 'building-explorer'); ?>">
                    <div class="bexp-appearance__bar">
                        <?php // The same label as in the Plan / Unit card previews (walkthrough 2026-12-11). ?>
                        <span class="bexp-appearance__bar-label"><?php echo esc_html__('Sample estate – the global settings apply everywhere the plugin is shown', 'building-explorer'); ?></span>
                        <?php echo wp_kses($this->template_picker(), \Bexp\Html::allowed()); ?>
                        <?php echo wp_kses($this->bar_toggles('list'), \Bexp\Html::allowed()); ?>
                        <button type="button" class="button bexp-appearance__zoom" data-bexp-preview-zoom aria-expanded="false" title="<?php echo esc_attr__('Enlarge the preview', 'building-explorer'); ?>">
                            <svg class="bexp-appearance__zoom-icon" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M1.5 6V1.5H6M10 1.5h4.5V6M14.5 10v4.5H10M6 14.5H1.5V10" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            <span class="screen-reader-text"><?php echo esc_html__('Enlarge the preview', 'building-explorer'); ?></span>
                        </button>
                        <button type="button" class="button bexp-appearance__close" data-bexp-preview-close hidden>
                            <span aria-hidden="true">✕</span> <?php echo esc_html__('Close', 'building-explorer'); ?>
                        </button>
                    </div>
                    <div class="bexp-lp<?php echo !empty($settings['show_prices']) ? '' : ' is-prices-off'; ?>" aria-hidden="true" style="<?php echo esc_attr(Appearance::declarations($look, 'list')); ?>">
                        <div class="bexp-lp__filters">
                            <?php
                            echo wp_kses($select('type', __('Type', 'building-explorer'), $all, 'type'), \Bexp\Html::allowed());
                            echo wp_kses($select('building', __('Building', 'building-explorer'), $all), \Bexp\Html::allowed());
                            echo wp_kses($select('level', __('Storey', 'building-explorer'), $all), \Bexp\Html::allowed());
                            echo wp_kses($select('rooms', __('Rooms', 'building-explorer'), $all), \Bexp\Html::allowed());
                            echo wp_kses($select('features', __('Features', 'building-explorer'), $all), \Bexp\Html::allowed());
                            echo wp_kses($select('exposure', __('Exposure', 'building-explorer'), $all), \Bexp\Html::allowed());
                            echo wp_kses($select('completion', __('Completion', 'building-explorer'), $all), \Bexp\Html::allowed());
                            echo wp_kses($range('area', __('Area', 'building-explorer'), '14 – 85 m²'), \Bexp\Html::allowed());
                            echo wp_kses($range('price', __('Price', 'building-explorer'), \Bexp\Format::number(45000, 0) . ' – ' . $price(931000)), \Bexp\Html::allowed());
                            echo wp_kses($select('status', __('Status', 'building-explorer'), $all, 'status'), \Bexp\Html::allowed());
                            echo wp_kses($toggle('promo', __('Promotions', 'building-explorer'), __('Only promotions', 'building-explorer'), $tag), \Bexp\Html::allowed());
                            
                            ?>
                            <?php // Row of active filters as on the site: labels of the default type / status ("Type: Apartment ×"), "Copy link", "Clear filters" (list-preview.js). ?>
                            <div class="bexp-lp__active" data-lp-active hidden>
                                <div class="bexp-lp__chips" data-lp-chips></div>
                                <span class="bexp-lp__link" data-lp-copy><?php echo esc_html__('Copy link to these results', 'building-explorer'); ?></span>
                                <span class="bexp-lp__link"><?php echo esc_html__('Clear filters', 'building-explorer'); ?></span>
                            </div>
                        </div>
                        <?php // Above the list as on the site: number of units and "Sort by". ?>
                        <div class="bexp-lp__bar">
                            <span class="bexp-lp__count" data-lp-count="<?php echo /* translators: %d: number of units */ esc_attr__('Units: %d', 'building-explorer'); ?>"><?php echo esc_html(sprintf(/* translators: %d: number of units */ __('Units: %d', 'building-explorer'), count($rows))); ?></span>
                            <?php  ?>
                            <div class="bexp-lp__sortby" data-bexp-pf="sort">
                                <span><?php echo esc_html__('Sort by', 'building-explorer'); ?></span>
                                <div class="bexp-lp__select" data-lp-value="sort"><?php echo esc_html__('Price: lowest first', 'building-explorer'); ?></div>
                            </div>
                        </div>
                        <div class="bexp-lp__scroll" data-lp-layout="table">
                            <table class="bexp-lp__table">
                                <thead>
                                    <tr>
                                        <?php  ?>
                                        <th data-bexp-pc="title"><?php echo esc_html__('Unit', 'building-explorer'); ?></th>
                                        <?php foreach ($columns as $key => $label) : ?>
                                            <th data-bexp-pc="<?php echo esc_attr($key); ?>" class="is-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody data-lp-items>
                                    <?php foreach ($rows as $row) : ?>
                                        <tr data-lp-unit data-type="<?php echo esc_attr($row[3]); ?>" data-status="<?php echo esc_attr($row[8]); ?>" data-title="<?php echo esc_attr($row[0]); ?>" data-level="<?php echo (int) $row[2]; ?>" data-rooms="<?php echo (int) $row[4]; ?>" data-area="<?php echo esc_attr((string) $row[5]); ?>" data-price="<?php echo (int) $row[7]; ?>" data-promo="<?php echo $row[9] ? '1' : '0'; ?>">
                                            <?php  ?>
                                            <td data-bexp-pc="title" class="is-title"><?php echo esc_html($row[0]); ?><?php if ($row[9]) : ?> <em class="bexp-lp__promo"><?php echo esc_html__('Promotion', 'building-explorer'); ?></em><?php endif; ?></td>
                                            <td data-bexp-pc="building"><?php echo esc_html($row[1]); ?></td>
                                            <td data-bexp-pc="level" class="is-level" data-number="<?php echo esc_attr((string) $row[2]); ?>" data-name="<?php echo esc_attr(\Bexp\Levels::label($row[2])); ?>"><?php echo esc_html($level($row[2])); ?></td>
                                            <td data-bexp-pc="type"><?php echo esc_html($types[$row[3]] ?? $row[3]); ?></td>
                                            <td data-bexp-pc="rooms"><?php echo $row[4] ? (int) $row[4] : '—'; ?></td>
                                            <td data-bexp-pc="area"><?php echo esc_html(\Bexp\Format::number($row[5], 1) . ' m²'); ?></td>
                                            <td data-bexp-pc="completion"><?php echo esc_html($row[6]); ?></td>
                                            <td data-bexp-pc="price"><?php if ($row[9]) : ?><s><?php echo esc_html($price($row[9])); ?></s> <?php endif; ?><?php echo esc_html($price($row[7])); ?></td>
                                            <td data-bexp-pc="history" class="is-history"><span class="bexp-lp__history"><?php echo wp_kses($chart, \Bexp\Html::allowed()); ?></span></td>
                                            <td data-bexp-pc="status" class="is-status"><span class="bexp-lp__status" style="--c: <?php echo esc_attr($status[$row[8]][1]); ?>"><?php echo esc_html($status[$row[8]][0]); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php  ?>
                        <p class="bexp-lp__empty" data-lp-empty hidden><?php echo esc_html__('No units match the default filters.', 'building-explorer'); ?></p>
                        <?php // Splitting the list as on the site (list-preview.js shows the chosen one): page numbers or "Show more". ?>
                        <div class="bexp-lp__pages" data-lp-paging="pages" hidden>
                            <span class="bexp-lp__page">‹</span><span class="bexp-lp__page is-current">1</span><span class="bexp-lp__page">2</span><span class="bexp-lp__page">3</span><span class="bexp-lp__page">›</span>
                        </div>
                        <div class="bexp-lp__pages" data-lp-paging="more" hidden><span class="bexp-lp__more"><?php echo esc_html__('Show more', 'building-explorer'); ?></span></div>
                    </div>
                    </div>
                    <?php $this->render_spots('list'); ?>
                </div>
            </section>
        </div>
        <?php
    }

    private function card_close(): void
    {
        echo '</div></section>';
    }

    /** Option windows (settings at a dot on a preview): key => [title, dashicon, HTML]; printed by render_options(). */
    private $options = array();
    /** The tab shown (render()) – the preview frames of the other tabs are not loaded. */
    private $tab_now = '';
    private $option_key = '';

    /**
     * Starts an option window: the settings between option_open() and option_close() go to a window opened from a dot
     * on the preview (target in SPOTS) or from its name below the preview, instead of a card.
     */
    private function option_open(string $key, string $title, string $icon): void
    {
        $this->option_key     = $key;
        $this->options[$key]  = array($title, $icon, '');
        ob_start();
    }

    /**
     * Template picker in the preview bar (next to the eyes and the zoom): the same choice as the cards in the Templates
     * tab – appearance.js ticks the matching radio there (confirmation, values, save).
     */
    private function template_picker(): string
    {
        $templates = Appearance::templates();
        $active    = Appearance::active_template(Options::get());
        $active    = isset($templates[$active]) ? $active : (string) key($templates);
        $swatches  = function (array $values) {
            $out = '';
            foreach (array('surface', 'list_tint', 'text_strong', 'accent', 'area_color') as $key) {
                $out .= '<span style="background:' . esc_attr($values[$key]) . '"></span>';
            }
            return $out;
        };
        $items = '';
        foreach ($templates as $key => $template) {
            $items .= '<li role="option" tabindex="-1" data-key="' . esc_attr((string) $key) . '" aria-selected="' . ($key === $active ? 'true' : 'false') . '">'
                . '<span class="bexp-tplpick__sw" aria-hidden="true">' . $swatches($template['values']) . '</span>'
                . '<span class="bexp-tplpick__name">' . esc_html($template['label']) . '</span>'
                . '</li>';
        }
        $label = esc_attr__('Template', 'building-explorer');
        return '<div class="bexp-tplpick" data-bexp-tplpick>'
            . '<button type="button" class="button bexp-tplpick__btn" aria-haspopup="listbox" aria-expanded="false" title="' . $label . '">'
            . '<span class="bexp-tplpick__sw" aria-hidden="true">' . $swatches($templates[$active]['values']) . '</span>'
            . '<span class="bexp-tplpick__name">' . esc_html($templates[$active]['label']) . '</span>'
            . '<svg class="bexp-tplpick__caret" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M2.5 4.5L6 8l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            . '<span class="screen-reader-text">' . $label . '</span></button>'
            . '<ul class="bexp-tplpick__list" role="listbox" aria-label="' . $label . '" hidden>' . $items . '</ul>'
            . '<span class="bexp-tplpick__status" role="status" aria-live="polite"></span></div>';
    }

    /** Start of a folded "More options" part (rarely changed settings) – close it with </details>. */
    /**
     * Switches on the preview bar (also in the enlarged preview), one group: the eye (all dots off – the preview as visitors
     * see it; the other switches are then dimmed), "Colors" (dots of single elements), "Options" (dots of the setting
     * windows). appearance.js.
     */
    private function bar_toggles(string $group): string
    {
        $hide = esc_attr__('Hide the dots', 'building-explorer');
        $show = esc_attr__('Show the dots', 'building-explorer');
        $eye  = '<path d="M1.2 8S3.6 3.5 8 3.5 14.8 8 14.8 8 12.4 12.5 8 12.5 1.2 8 1.2 8z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><circle cx="8" cy="8" r="2.1" fill="none" stroke="currentColor" stroke-width="1.5"/>';
        return '<span class="bexp-appearance__toggles" role="group" aria-label="' . esc_attr__('Dots on the preview', 'building-explorer') . '">'
            . '<button type="button" class="button bexp-appearance__pins" data-bexp-pins-toggle aria-pressed="false" title="' . $hide . '" data-show="' . $show . '" data-hide="' . $hide . '">'
            . '<svg class="bexp-appearance__zoom-icon is-hide" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false" hidden>' . $eye . '<path d="M2.5 14L13.5 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>'
            . '<svg class="bexp-appearance__zoom-icon is-show" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false">' . $eye . '</svg>'
            . '<span class="screen-reader-text">' . $hide . '</span></button>'
            . $this->more_toggle($group)
            . '<button type="button" class="button bexp-appearance__more" data-bexp-options-toggle aria-pressed="true" title="' . esc_attr__('Show / hide the dots of the setting windows', 'building-explorer') . '">'
            . '<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>' . esc_html_x('Options', 'preview bar button: dots of the setting windows', 'building-explorer') . '</button>'
            . '</span>';
    }
    /**
     * Button on the preview bar (also in the enlarged preview): shows / hides the colors of single elements – the same
     * as opening "More options" below the preview (appearance.js keeps both in step).
     */
    private function more_toggle(string $group): string
    {
        return '<button type="button" class="button bexp-appearance__more" data-bexp-more-toggle="' . esc_attr($group) . '" aria-pressed="false" title="' . esc_attr__('Show the colors of single elements (dots on the preview)', 'building-explorer') . '">'
            . '<span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span>' . esc_html_x('Colors', 'preview bar button: colors of single elements', 'building-explorer') . '</button>';
    }

    /**
     * Start › First steps: how to put the plan on a page – the block (WordPress editor) or the shortcode (Elementor, Divi
     * and other page builders), with three ready shortcodes + "Copy" for every estate and building (plan with list /
     * plan only / list only = UnitsList), a "Good to know" box (the list="1" parameter, Investment page, blocks) and "Ask AI".
     */
    private static function embed_card(): string
    {
        $items = get_posts(array(
            'post_type'      => array(PostTypes::ESTATE, PostTypes::BUILDING),
            'post_status'    => array('publish', 'draft', 'pending', 'private'),
            'posts_per_page' => 50,
            'orderby'        => array('post_type' => 'DESC', 'title' => 'ASC'),
            'no_found_rows'  => true,
        ));
        if (!$items) {
            return '';
        }
        ob_start();
        ?>
        <section class="bexp-card is-wide bexp-embed-card">
            <header class="bexp-card__head">
                <span class="dashicons dashicons-welcome-add-page" aria-hidden="true"></span>
                <h2><?php echo esc_html__('How to put the plan on your website', 'building-explorer'); ?></h2>
            </header>
            <div class="bexp-card__body">
            <div class="bexp-embed-card__ways">
                <div class="bexp-embed-card__way">
                    <span class="dashicons dashicons-block-default" aria-hidden="true"></span>
                    <h3><?php echo esc_html__('WordPress editor (blocks)', 'building-explorer'); ?></h3>
                    <p><?php echo esc_html__('Edit the page, click + and add the “Building Explorer” block. Choose the estate or building in the block settings on the right.', 'building-explorer'); ?></p>
                </div>
                <div class="bexp-embed-card__way">
                    <span class="dashicons dashicons-layout" aria-hidden="true"></span>
                    <h3><?php echo esc_html__('Elementor, Divi or another page builder', 'building-explorer'); ?></h3>
                    <p><?php echo esc_html__('Add a “Shortcode” element and paste the code of your estate or building:', 'building-explorer'); ?></p>
                </div>
            </div>
            <table class="widefat striped bexp-embed-card__codes">
                <tbody>
                    <?php foreach ($items as $item) : ?>
                        <?php
                        // Three codes per estate / building: the plan with the list, the plan alone, the list alone (UnitsList).
                        $codes = array(
                            'bexp-shortcode-' . $item->ID      => array(__('Plan with list', 'building-explorer'), '[' . \Bexp\Frontend\Viewer::SHORTCODE . ' id="' . $item->ID . '" list="1"]'),
                            'bexp-shortcode-plan-' . $item->ID => array(__('Plan only', 'building-explorer'), '[' . \Bexp\Frontend\Viewer::SHORTCODE . ' id="' . $item->ID . '"]'),
                            'bexp-shortcode-list-' . $item->ID => array(__('List only', 'building-explorer'), '[' . \Bexp\Frontend\UnitsList::SHORTCODE . ' id="' . $item->ID . '"]'),
                        );
                        ?>
                        <tr>
                            <td><span class="bexp-embed-card__type"><?php echo esc_html(get_post_type_object($item->post_type)->labels->singular_name); ?></span> <?php echo esc_html(get_the_title($item)); ?></td>
                            <td>
                                <?php foreach ($codes as $code_id => $code) : ?>
                                    <div class="bexp-embed-card__code"><span class="bexp-embed-card__label"><?php echo esc_html($code[0]); ?></span><span class="bexp-codecopy"><code id="<?php echo esc_attr($code_id); ?>"><?php echo esc_html($code[1]); ?></code> <button type="button" class="button button-small" data-bexp-copy-from="<?php echo esc_attr($code_id); ?>" data-bexp-copied="<?php echo esc_attr__('Copied', 'building-explorer'); ?>"><?php echo esc_html__('Copy', 'building-explorer'); ?></button></span></div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div class="bexp-embed-info bexp-embed-card__info">
                <span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
                <div>
                    <p class="bexp-embed-info__title"><?php echo esc_html__('Good to know', 'building-explorer'); ?></p>
                    <ul>
                        <li><?php
                            /* translators: %s: the shortcode parameter list="1" */
                            echo wp_kses(sprintf(esc_html__('The %s parameter adds the list of units below the plan. Remove it from the code if you want the plan alone.', 'building-explorer'), '<code class="bexp-embed-card__param">list="1"</code>'), \Bexp\Html::allowed());
                        ?></li>
                        <li><?php echo esc_html__('Then set this page as the “Investment page” of the estate or building – the unit pages will link back to it.', 'building-explorer'); ?></li>
                        <li><?php echo esc_html__('In the block editor you will also find separate blocks: the plan and the list of units alone.', 'building-explorer'); ?></li>
                    </ul>
                </div>
            </div>
            <?php
            AiHint::render(__('My WordPress website is built with [write the page builder: Elementor / Divi / WPBakery / Beaver Builder / Bricks / the theme builder]. I need to put a shortcode like [building_explorer id="123" list="1"] on a page – it shows an interactive plan of apartments with a list. Explain to me step by step how to add a shortcode element in this page builder, how to make the section full width so the plan has enough room, and how to check it on a phone. I am not a programmer.', 'building-explorer'), 'bexp-embed-ai', __('How to add it in my page builder?', 'building-explorer'));
            ?>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    private function more_open(): string
    {
        return '<details class="bexp-more"><summary>' . esc_html__('More options', 'building-explorer') . '</summary>';
    }

    private function option_close(): void
    {
        $this->options[$this->option_key][2] = (string) ob_get_clean();
    }

    /**
     * The collected option windows of a preview (the keys whose dot target is in that preview).
     */
    private function render_options(string $group): void
    {
        $keys = array(
            'plan' => array('nav_style', 'floor_nav', 'legend_align'),
            'list' => array('list_filters', 'list_columns', 'list_more'),
            'unit' => array('unit_standards', 'unit_sellers'),
        );
        
        $items = array_intersect_key($this->options, array_flip($keys[$group] ?? array()));
        if (!$items) {
            return;
        }
        $legend = __('Settings', 'building-explorer');
        ?>
        <p class="bexp-spots__intro is-layers"><?php echo esc_html($legend); ?>:</p>
        <ul class="bexp-spots__list">
            <?php foreach ($items as $key => $item) : ?>
                <?php
                $target = self::SPOTS[$key] ?? array('.bexp-lp__count', 'corner');
                
                ?>
                <li class="bexp-spot is-option" data-spot="<?php echo esc_attr($key); ?>" data-label="<?php echo esc_attr($item[0]); ?>" data-target="<?php echo esc_attr($target[0]); ?>" data-anchor="<?php echo esc_attr($target[1]); ?>">
                    <button type="button" class="bexp-spot__chip" aria-expanded="false" aria-controls="bexp-spot-<?php echo esc_attr($key); ?>">
                        <span class="bexp-spot__swatch is-option" aria-hidden="true"></span>
                        <span class="bexp-spot__name"><?php echo esc_html($item[0]); ?></span>
                    </button>
                    <div class="bexp-spot__pop bexp-option" id="bexp-spot-<?php echo esc_attr($key); ?>" role="dialog" aria-label="<?php echo esc_attr($item[0]); ?>" hidden>
                        <p class="bexp-option__title"><span class="dashicons dashicons-<?php echo esc_attr($item[1]); ?>" aria-hidden="true"></span> <strong><?php echo esc_html($item[0]); ?></strong></p>
                        <?php echo wp_kses($item[2], \Bexp\Html::allowed()); ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }

    /**
     * Color dots on the previews: field key => [CSS selector of the element in the preview (first visible one), placement:
     * corner = the dot on its top left corner, center = in the middle (outlines on the plan)]. assets/admin/appearance.js.
     */
    const SPOTS = array(
        // Plan – the frame with a page with the plan.
        'plan_accent'      => array('.bexp-viewer__dot-link.is-active, .bexp-viewer__item-arrow, .bexp-viewer__floor-btn', 'corner'),
        'plan_text_strong' => array('.bexp-viewer__legend, .bexp-viewer__title', 'corner'),
        'plan_muted'       => array('.bexp-viewer__crumbs a, .bexp-viewer__counts', 'corner'),
        'plan_border'      => array('.bexp-viewer__back, .bexp-viewer__item-btn, .bexp-viewer__floor-btn', 'corner'),
        'plan_surface'     => array('.bexp-viewer__back, .bexp-viewer__item-btn, .bexp-viewer__floor-btn', 'corner'),
        'area_color'       => array('.bexp-viewer__shape', 'center'),
        'dot_color'        => array('.bexp-viewer__dots', 'corner'),
        // Highlight layers – an area of the type in view (buildings: estate, floors: building, units: floor plan), next to the "Highlight color" dot.
        'highlight_building' => array('.bexp-viewer__shape.is-building', 'center'),
        'highlight_floor'    => array('.bexp-viewer__shape.is-floor', 'center'),
        'highlight_unit'     => array('.bexp-viewer__shape.is-unit', 'center'),
        // Option windows (render_options) – at the part of the preview they change.
        'floor_nav'          => array('.bexp-viewer__floornav:not(:empty), .bexp-viewer__dots', 'corner'),
        'nav_style'          => array('.bexp-viewer__nav:not([hidden])', 'corner'),
        'legend_align'       => array('.bexp-viewer__legend:not([hidden])', 'corner'),
        'unit_standards'     => array('.bexp-unit__standards', 'corner'),
        'unit_sellers'       => array('.bexp-unit__sellers', 'corner'),
        'list_filters'       => array('.bexp-lp__filters', 'corner'),
        'list_columns'       => array('.bexp-lp__table thead tr', 'corner'),
        'list_more'          => array('.bexp-lp__sortby, .bexp-lp__count', 'corner'),
        // Units list and unit card colors: the dot target is in Appearance::fields() (target).
    );

    /**
     * "Color templates" tab: color templates. Choosing another template replaces
     * all values – after a confirmation, saved at once (appearance.js). Single colors: on the previews in Plan / Units list /
     * Unit card – any change there saves the one custom template.
     */
    private function render_style(): void
    {
        $option    = Options::OPTION;
        $name      = $option . '[appearance]';
        $templates = Appearance::templates();
        $active    = Appearance::active_template();
        // Template data for appearance.js (the choice fills in all values, "↺" at a color restores the template value).
        $data = array_map(function ($template) {
            return array('label' => $template['label'], 'builtin' => $template['builtin'], 'values' => $template['values'], 'list' => $template['list'] ?? null);
        }, $templates);
        $restore = Appearance::changed() && !empty($templates[$active]['builtin']);
        $tab_link = function (string $tab, string $label) {
            return '<a href="' . esc_url(add_query_arg(array('page' => self::PAGE, 'tab' => $tab), admin_url('admin.php'))) . '">' . esc_html($label) . '</a>';
        };
        /* translators: %s: template name */
        $confirm = __('The colors and the units list setup (filters, columns, sorting, splitting) will be replaced with the template “%s”. Continue?', 'building-explorer');
        ?>
        <div class="bexp-look" data-scopes="<?php echo esc_attr(wp_json_encode(Appearance::scopes())); ?>" data-confirm="<?php echo esc_attr($confirm); ?>" data-undo-label="<?php echo esc_attr__('Restore the template value', 'building-explorer'); ?>" data-saving="<?php echo esc_attr__('Saving…', 'building-explorer'); ?>" data-saved="<?php echo esc_attr__('Saved', 'building-explorer'); ?>" data-save-error="<?php echo esc_attr__('Not saved – use “Save changes”.', 'building-explorer'); ?>">
            <script type="application/json" class="bexp-look__templates"><?php echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
            <?php
            
            ?>
            <?php
            // Folded "Ask AI": colors that match the brand, with readable contrast – entered at the color dots of the previews.
            AiHint::render(
                __('I have a real estate developer website: [write the address of the website]. The colors of my brand: [write the color codes or describe them, e.g. navy blue and gold]. On the website I have an interactive plan of apartments with a list of units. Suggest colors as HEX codes for: the leading color (buttons, active elements), strong text (titles), secondary text, borders and lines, the background of buttons, and the color of the unit outlines on the floor plan (clearly visible on a light drawing). Text must have good contrast with its background (at least 4.5:1 according to WCAG AA). Give the result in a table: name – HEX code – where to use it.', 'building-explorer'),
                'bexp-style-ai',
                __('Match the colors to my brand', 'building-explorer'),
                false,
                __('You enter the colors at the color dots on the previews in the Plan, Units list and Unit card tabs.', 'building-explorer')
            );
            ?>
            <div class="bexp-cards">
                <?php $this->card_open('art', __('Template', 'building-explorer'), '', true); ?>
                    <fieldset class="bexp-templates">
                        <legend class="screen-reader-text"><?php echo esc_html__('Template', 'building-explorer'); ?></legend>
                        <?php $own_no = 0; ?>
                        <?php foreach ($templates as $key => $template) : ?>
                            <div class="bexp-template-item">
                            <label class="bexp-template<?php echo $key === $active ? ' is-active' : ''; ?>">
                                <input type="radio" name="<?php echo esc_attr($option); ?>[appearance_template]" value="<?php echo esc_attr($key); ?>" <?php checked($active, $key); ?>>
                                <span class="bexp-template__swatches" aria-hidden="true">
                                    <?php foreach (array('surface', 'list_tint', 'text_strong', 'accent', 'area_color') as $swatch) : ?>
                                        <span style="background: <?php echo esc_attr($template['values'][$swatch]); ?>"></span>
                                    <?php endforeach; ?>
                                </span>
                                <span class="bexp-template__title">
                                    <?php if ($template['builtin']) : ?>
                                        <span class="bexp-template__name"><?php echo esc_html($template['label']); ?></span>
                                    <?php endif; ?>
                                    <?php  ?>
                                </span>
                                <span class="bexp-template__note"><?php echo esc_html($template['note'] ?? ''); ?></span>
                                <?php if (isset($template['list'])) : ?>
                                    <span class="bexp-template__facts">
                                        <?php
                                        echo esc_html(sprintf(
                                            /* translators: 1: number of filters, 2: number of columns */
                                            __('Filters: %1$d · columns: %2$d', 'building-explorer'),
                                            count($template['list']['list_filters']),
                                            count($template['list']['list_columns'])
                                        ));
                                        
                                        ?>
                                    </span>
                                    <?php  ?>
                                <?php endif; ?>
                            </label>
                            <?php if ($restore && $key === $active) : // the colors or the list setup were changed ?>
                                <div class="bexp-template-actions">
                                    <button type="submit" class="button-link bexp-template-actions__link" name="<?php echo esc_attr($option); ?>[appearance_reset]" value="1" data-bexp-confirm="<?php echo esc_attr__('Restore the colors and the units list setup of this template? Your changes will be lost.', 'building-explorer'); ?>"><?php echo esc_html__('Restore the template', 'building-explorer'); ?></button>
                                </div>
                            <?php endif; ?>
                            <?php
                            
                            ?>
                            </div>
                        <?php endforeach; ?>
                    </fieldset>
                    <div class="bexp-templates__notes">
                        <p><?php
                            echo wp_kses(sprintf(
                                /* translators: 1: link to the Plan tab, 2: link to the Units list tab, 3: link to the Unit card tab, 4: link to the Statuses tab */
                                __('Detailed color and display options are in the next tabs: %1$s, %2$s, %3$s and %4$s.', 'building-explorer'),
                                $tab_link('appearance', _x('Plan', 'settings tab', 'building-explorer')),
                                $tab_link('table', __('Units list', 'building-explorer')),
                                $tab_link('unit', __('Unit card', 'building-explorer')),
                                $tab_link('statuses', __('Statuses', 'building-explorer'))
                            ), array('a' => array('href' => array())));
                        ?></p>
                    </div>
                <?php $this->card_close(); ?>

            </div>
        </div>
        <?php
    }

    /**
     * Preview card (Plan / Unit card): a frame with the sample estate (Appearance::render_preview – the plugin view only,
     * global settings, "locked"), zoom, and below it the color dots of the part ($group).
     */
    private function render_preview(string $group): void
    {
        $this->card_open('visibility', __('Preview and colors', 'building-explorer'), '', true);
        $url = add_query_arg(array('bexp_preview' => '1', 'bexp_view' => $group), home_url('/'));
        ?>
            <?php echo wp_kses($this->prices_off_note(), \Bexp\Html::allowed()); ?>
            <div class="bexp-appearance__preview" data-bexp-preview="<?php echo esc_attr($group); ?>">
                <div class="bexp-appearance__bar">
                    <span class="bexp-appearance__bar-label"><?php echo esc_html__('Sample estate – the global settings apply everywhere the plugin is shown', 'building-explorer'); ?></span>
                    <?php // Zoom: the same frame as a layer above the screen (no reload – the changes stay). ?>
                    <?php echo wp_kses($this->template_picker(), \Bexp\Html::allowed()); ?>
                    <?php echo wp_kses($this->bar_toggles($group), \Bexp\Html::allowed()); ?>
                    <button type="button" class="button bexp-appearance__zoom" data-bexp-preview-zoom aria-expanded="false" title="<?php echo esc_attr__('Enlarge the preview', 'building-explorer'); ?>">
                        <svg class="bexp-appearance__zoom-icon" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M1.5 6V1.5H6M10 1.5h4.5V6M14.5 10v4.5H10M6 14.5H1.5V10" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <span class="screen-reader-text"><?php echo esc_html__('Enlarge the preview', 'building-explorer'); ?></span>
                    </button>
                    <button type="button" class="button bexp-appearance__close" data-bexp-preview-close hidden>
                        <span aria-hidden="true">✕</span> <?php echo esc_html__('Close', 'building-explorer'); ?>
                    </button>
                </div>
                <?php // Only the frame of the tab shown loads (the other tabs open as their own pages) – a faster page. ?>
                <?php $shown = $this->tab_now === ($group === 'plan' ? 'appearance' : 'unit'); ?>
                <iframe class="bexp-appearance__frame" <?php echo $shown ? 'src' : 'data-src'; ?>="<?php echo esc_url($url); ?>" title="<?php echo esc_attr__('Appearance preview', 'building-explorer'); ?>"></iframe>
                <?php // Shown over the frame while it (re)loads – appearance.js setLoading(). ?>
                <div class="bexp-appearance__loading is-on" role="status" aria-live="polite">
                    <span class="spinner is-active"></span>
                    <span class="bexp-appearance__loading-text"><?php echo esc_html__('Loading the preview…', 'building-explorer'); ?></span>
                </div>
            </div>
            <?php
        $this->render_spots($group);
        $this->card_close();
    }

    /**
     * Color dots of one part (unit | plan | list): a list of names with a swatch below the preview; appearance.js puts a dot
     * on the matching element of the preview too. Both open the same small window with the color field (the field stays
     * in the form – saved with the other settings).
     */
    private function render_spots(string $group): void
    {
        $values = Appearance::current();
        $name   = Options::OPTION;
        $spots  = array();
        $hidden = array();
        // Main colors on top (a few base colors of the part); every element color under "More options".
        $prefix = $group === 'unit' ? '' : $group . '_';
        $mains  = array(
            'accent'      => array(__('Accent', 'building-explorer'), __('Buttons, ticked boxes, the current page and floor.', 'building-explorer')),
            'text_strong' => array(__('Main text', 'building-explorer'), __('Names, values, prices.', 'building-explorer')),
            'muted'       => array(__('Secondary text', 'building-explorer'), __('Labels, notes, links.', 'building-explorer')),
            'surface'     => array(__('Background', 'building-explorer'), __('Fields, buttons, windows.', 'building-explorer')),
            'tint'        => array(__('Panels background', 'building-explorer'), __('Filters panel, price box.', 'building-explorer')),
            'border'      => array(__('Lines', 'building-explorer'), __('Borders and dividing lines.', 'building-explorer')),
        );
        if ($group === 'plan') {
            unset($mains['tint']);
        }
        $main_keys = array();
        foreach ($mains as $base => $main) {
            $main_keys[$prefix . $base] = $main;
        }
        $follows = __('Changing it changes every element of this color too (except those changed one by one under “More options”).', 'building-explorer');
        foreach (Appearance::fields() as $key => $field) {
            if ($field['group'] !== $group) {
                continue;
            }
            $attrs = array('data-bexp-var' => $field['var'], 'data-bexp-scope' => $group, 'data-key' => $key);
            if (isset($main_keys[$key])) {
                $spots[$key] = array($name . '[appearance][' . $key . ']', $main_keys[$key][0], $main_keys[$key][1] . ' ' . $follows, $attrs + array('data-bexp-main' => '1'), '', true);
                continue;
            }
            if (!empty($field['hidden'])) {
                $hidden[$key] = $field; // other base colors: set by the template only – a hidden field (live preview, template choice, saving)
                continue;
            }
            if (isset($field['inherit'])) {
                $attrs['data-bexp-inherit'] = $field['inherit'];
            }
            $spots[$key] = array($name . '[appearance][' . $key . ']', $field['label'], $field['description'], $attrs, $field['target'] ?? null);
        }
        if ($group === 'plan') {
            foreach (Appearance::plan_fields() as $key => $field) {
                $spots[$key] = array($name . '[' . $key . ']', $field[0], $field[1], array('data-bexp-root-var' => $field[2], 'data-key' => $key), null, $key === 'area_color');
            }
        }
        // Main ones first (in the order of $mains, the highlight color first on the plan).
        $order = array_merge(array('area_color' => 0), array_flip(array_keys($main_keys)));
        $main_spots = array_intersect_key($spots, array_filter($spots, function ($spot) { return !empty($spot[5]); }));
        uksort($main_spots, function ($a, $b) use ($order) { return ($order[$a] ?? 99) <=> ($order[$b] ?? 99); });
        $detail_spots = array_diff_key($spots, $main_spots);
        ?>
        <div class="bexp-spots" data-bexp-spots="<?php echo esc_attr($group); ?>">
            <?php foreach ($hidden as $key => $field) : ?>
                <input type="hidden" id="bexp-appearance-<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($name . '[appearance][' . $key . ']'); ?>" value="<?php echo esc_attr((string) $values[$key]); ?>" data-bexp-var="<?php echo esc_attr($field['var']); ?>" data-bexp-scope="<?php echo esc_attr($group); ?>" data-key="<?php echo esc_attr($key); ?>">
            <?php endforeach; ?>
            <p class="bexp-spots__intro"><?php echo esc_html__('Main colors – each one changes all elements of that color:', 'building-explorer'); ?></p>
            <ul class="bexp-spots__list is-main">
                <?php $this->render_spot_items($main_spots, $values); ?>
            </ul>
            <details class="bexp-more bexp-spots__more">
                <summary><?php echo esc_html(sprintf(/* translators: %d: number of colors */ __('More options: colors of single elements (%d)', 'building-explorer'), count($detail_spots))); ?></summary>
                <p class="bexp-spots__intro"><?php echo esc_html__('Click a dot on the preview or a name below:', 'building-explorer'); ?></p>
                <ul class="bexp-spots__list">
                    <?php $this->render_spot_items($detail_spots, $values); ?>
                </ul>
            </details>
            <?php
            if ($group === 'plan') {
                $this->render_highlight(Options::get());
            }
            $this->render_options($group);
            ?>
            <?php
            // Changes relative to the chosen template – appearance.js.
            $note_builtin = __('Some colors differ from the template. “↺” next to a color restores the value of the template.', 'building-explorer');
            $note_custom  = $note_builtin;
            
            ?>
            <p class="bexp-spots__changes" hidden data-builtin="<?php echo esc_attr($note_builtin); ?>" data-custom="<?php echo esc_attr($note_custom); ?>"></p>
        </div>
        <?php
    }

    /** Color names with a swatch and their window (render_spots): main colors and colors of single elements. */
    private function render_spot_items(array $spots, array $values): void
    {
        ?>
                <?php foreach ($spots as $key => $spot) : ?>
                    <?php $target = isset($spot[4]) ? array($spot[4], 'corner') : (self::SPOTS[$key] ?? array('', 'corner')); ?>
                    <li class="bexp-spot" data-target="<?php echo esc_attr($target[0]); ?>" data-anchor="<?php echo esc_attr($target[1]); ?>">
                        <button type="button" class="bexp-spot__chip" aria-expanded="false" aria-controls="bexp-spot-<?php echo esc_attr($key); ?>">
                            <span class="bexp-spot__swatch" aria-hidden="true" style="background: <?php echo esc_attr((string) $values[$key]); ?>"></span>
                            <span class="bexp-spot__name"><?php echo esc_html($spot[1]); ?></span>
                        </button>
                        <div class="bexp-spot__pop" id="bexp-spot-<?php echo esc_attr($key); ?>" role="dialog" aria-label="<?php echo esc_attr($spot[1]); ?>" hidden>
                            <?php $this->color_row('bexp-appearance-' . $key, $spot[0], (string) $values[$key], $spot[1], $spot[2], $spot[3]); ?>
                            <?php if ($key === 'area_color') : // shown when the areas under the dot are colored by status (appearance.js) ?>
                                <p class="bexp-spot__inactive"><?php echo esc_html__('Not used here – these areas are colored by availability / status (their highlight window).', 'building-explorer'); ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
        <?php
    }

    /**
     * "Plan" tab: preview of a page with the plan (only the plan – Settings::is_preview()) with the plan colors on it,
     * floor navigation, availability in tooltips and highlighting.
     *
     * Floor navigation, show_counts and color by status in highlighting are separate settings, not part of the template;
     * the preview reloads with them (bexp_plan[…]).
     */
    private function render_appearance(array $settings): void
    {
        $main = Options::OPTION;
        ?>
        <div class="bexp-appearance">
            <p class="bexp-import__intro"><?php echo esc_html__('The look and behaviour of the interactive plan. The preview shows changes live; they are applied on the site after saving.', 'building-explorer'); ?></p>
                <?php
                // Plan navigation – set by the template, every part can be changed.
                // Height of the floor navigation: "auto" (older settings) = the height it gives, so one of the choices is marked
                // (before the closures below – they take $settings as it is now).
                $settings['floor_nav_pos'] = Appearance::floor_pos((string) ($settings['floor_nav'] ?? ''), (string) ($settings['floor_nav_pos'] ?? ''));
                // A choice as pictures with a sketch (variants) …
                $pictures = function (string $key, string $title, array $choices) use ($main, $settings) {
                    $out = '<fieldset class="bexp-field"><legend class="bexp-field__label">' . esc_html($title) . '</legend><div class="bexp-looks">';
                    foreach ($choices as $value => $choice) {
                        $out .= '<label class="bexp-looks__item" title="' . esc_attr($choice[1]) . '">'
                            . '<input type="radio" class="bexp-looks__input" name="' . esc_attr($main . '[' . $key . ']') . '" value="' . esc_attr($value) . '" data-bexp-preview-setting="' . esc_attr($key) . '"' . checked($settings[$key] ?? '', $value, false) . '>'
                            . '<span class="bexp-looks__sketch">' . $choice[2] . '</span>'
                            . '<span class="bexp-looks__name">' . esc_html($choice[0]) . '</span></label>';
                    }
                    return $out . '</div></fieldset>';
                };
                // … and short choices as one segmented switch.
                $segment = function (string $key, string $title, array $choices) use ($main, $settings) {
                    $out = '<fieldset class="bexp-field"><legend class="bexp-field__label">' . esc_html($title) . '</legend><div class="bexp-segment">';
                    foreach ($choices as $value => $label) {
                        $out .= '<label><input type="radio" name="' . esc_attr($main . '[' . $key . ']') . '" value="' . esc_attr($value) . '" data-bexp-preview-setting="' . esc_attr($key) . '"' . checked($settings[$key] ?? '', $value, false) . '><span>' . esc_html($label) . '</span></label>';
                    }
                    return $out . '</div></fieldset>';
                };
                $sides = array('left' => __('Left', 'building-explorer'), 'right' => __('Right', 'building-explorer'));
                ?>
                <?php $this->option_open('floor_nav', __('Floor navigation', 'building-explorer'), 'sort'); ?>
                    <?php
                    echo wp_kses($pictures('floor_nav', __('Look', 'building-explorer'), array(
                        'buttons'  => array(__('Buttons', 'building-explorer'), __('“Floor up” / “Floor down” above the plan', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="44" y="5" width="11" height="6" rx="1" fill="currentColor"/><rect x="44" y="13" width="11" height="6" rx="1" fill="currentColor" opacity=".45"/></svg>'),
                        'dots'     => array(__('Dots', 'building-explorer'), __('A row of dots on the side of the image, the floor name on hover', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><circle cx="52" cy="12" r="2" fill="currentColor"/><circle cx="52" cy="18" r="2" fill="none" stroke="currentColor"/><circle cx="52" cy="24" r="2" fill="none" stroke="currentColor"/><circle cx="52" cy="30" r="2" fill="none" stroke="currentColor"/></svg>'),
                        'elevator' => array(__('Elevator', 'building-explorer'), __('A column of floor numbers – a click jumps to the floor', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="46" y="5" width="9" height="30" rx="1" fill="#fff" stroke="#c3c4c7"/><rect x="48" y="8" width="5" height="5" fill="#c3c4c7"/><rect x="48" y="15" width="5" height="5" fill="currentColor"/><rect x="48" y="22" width="5" height="5" fill="#c3c4c7"/><rect x="48" y="29" width="5" height="4" fill="#c3c4c7"/></svg>'),
                        'tabs'     => array(__('Tabs', 'building-explorer'), __('A row of floor names at the top', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="22" y="5" width="9" height="6" rx="1" fill="#c3c4c7"/><rect x="33" y="5" width="9" height="6" rx="1" fill="currentColor"/><rect x="44" y="5" width="11" height="6" rx="1" fill="#c3c4c7"/></svg>'),
                        'select'   => array(__('Drop-down', 'building-explorer'), __('One field with all floors', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="34" y="5" width="21" height="8" rx="1" fill="#fff" stroke="currentColor"/><path d="M49 8l2 2 2-2" fill="none" stroke="currentColor"/></svg>'),
                    )), \Bexp\Html::allowed());
                    echo wp_kses($this->more_open(), \Bexp\Html::allowed());
                    // Side and height next to each other.
                    echo '<div class="bexp-option__row">';
                    echo wp_kses($segment('floor_nav_side', __('Side', 'building-explorer'), $sides), \Bexp\Html::allowed());
                    echo wp_kses($segment('floor_nav_pos', __('Height', 'building-explorer'), array('top' => __('Top', 'building-explorer'), 'middle' => __('Middle', 'building-explorer'), 'bottom' => __('Bottom', 'building-explorer'))), \Bexp\Html::allowed());
                    echo '</div>';
                    echo wp_kses($segment('floor_nav_size', __('Size', 'building-explorer'), array('small' => __('Small', 'building-explorer'), 'medium' => __('Medium', 'building-explorer'), 'large' => __('Large', 'building-explorer'))), \Bexp\Html::allowed());
                    // Shape of the dots – only for the "Dots" look (hidden for the others, appearance.js), free to change.
                    echo wp_kses('<div data-bexp-if-floor-nav="dots">' . $segment('floor_dot_shape', __('Shape of the dots', 'building-explorer'), array('round' => _x('Round', 'dot shape', 'building-explorer'), 'square' => _x('Square', 'dot shape', 'building-explorer'))) . '</div>', \Bexp\Html::allowed());
                    echo '</details>';
                    ?>
                <?php $this->option_close(); ?>
                <?php $this->option_open('nav_style', __('Top navigation', 'building-explorer'), 'menu'); ?>
                    <?php
                    echo wp_kses($pictures('nav_style', __('Look', 'building-explorer'), array(
                        'panel' => array(__('Panel', 'building-explorer'), __('Back button, breadcrumbs and name in the corner of the plan', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="5" y="5" width="22" height="11" rx="1" fill="#fff" stroke="currentColor"/><rect x="8" y="8" width="4" height="5" fill="currentColor"/><rect x="14" y="8" width="10" height="2" fill="currentColor" opacity=".5"/><rect x="14" y="11" width="8" height="2" fill="currentColor"/></svg>'),
                        'bar'   => array(__('Bar', 'building-explorer'), __('One line across the whole width of the plan', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="5" y="5" width="50" height="7" rx="1" fill="#fff" stroke="currentColor"/><rect x="8" y="7" width="3" height="3" fill="currentColor"/><rect x="13" y="7.5" width="22" height="2" fill="currentColor"/></svg>'),
                        'pill'  => array(__('Compact', 'building-explorer'), __('Only “‹ Building A” and the current name', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="1" y="1" width="58" height="38" rx="2" fill="#f0f0f1" stroke="#dcdcde"/><rect x="5" y="5" width="20" height="7" rx="3.5" fill="#fff" stroke="currentColor"/><rect x="9" y="7.5" width="12" height="2" fill="currentColor"/></svg>'),
                        'above' => array(__('Above the plan', 'building-explorer'), __('A heading above the image – nothing covers the plan', 'building-explorer'), '<svg viewBox="0 0 60 40" width="60" height="40" aria-hidden="true" focusable="false"><rect x="3" y="3" width="4" height="5" fill="currentColor"/><rect x="9" y="3" width="20" height="2" fill="currentColor" opacity=".5"/><rect x="9" y="6" width="14" height="2" fill="currentColor"/><rect x="1" y="12" width="58" height="27" rx="2" fill="#f0f0f1" stroke="#dcdcde"/></svg>'),
                    )), \Bexp\Html::allowed());
                    echo wp_kses($segment('nav_align', __('Alignment', 'building-explorer'), array('left' => __('Left', 'building-explorer'), 'center' => __('Center', 'building-explorer'), 'full' => __('Full width', 'building-explorer'))), \Bexp\Html::allowed());
                    echo wp_kses($segment('nav_shape', __('Shape (navigation, floors, legend)', 'building-explorer'), array('square' => __('Sharp corners', 'building-explorer'), 'rounded' => __('Rounded', 'building-explorer'), 'pill' => __('Pills', 'building-explorer'))), \Bexp\Html::allowed());
                    echo wp_kses($segment('nav_size', __('Size (navigation and legend)', 'building-explorer'), array('small' => __('Small', 'building-explorer'), 'medium' => __('Medium', 'building-explorer'), 'large' => __('Large', 'building-explorer'))), \Bexp\Html::allowed());
                    ?>
                <?php $this->option_close(); ?>
                <?php $this->option_open('legend_align', __('Availability legend', 'building-explorer'), 'editor-ul'); ?>
                    <p class="description"><?php echo esc_html__('The legend shows where the areas have colors: units on the floor plan. Buildings and floors get it only with “Color by availability” switched on in their windows.', 'building-explorer'); ?></p>
                    <?php
                    echo wp_kses($pictures('legend_style', __('Look', 'building-explorer'), array(
                        'panel'  => array(__('Panel', 'building-explorer'), __('All statuses in one panel on the plan', 'building-explorer'), '<svg viewBox=\'0 0 60 40\' width=\'60\' height=\'40\' aria-hidden=\'true\' focusable=\'false\'><rect x=\'1\' y=\'1\' width=\'58\' height=\'38\' rx=\'2\' fill=\'#f0f0f1\' stroke=\'#dcdcde\'/><rect x=\'5\' y=\'28\' width=\'34\' height=\'8\' rx=\'1\' fill=\'#fff\' stroke=\'currentColor\'/><circle cx=\'9\' cy=\'32\' r=\'1.6\' fill=\'currentColor\'/><rect x=\'12\' y=\'31\' width=\'7\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/><circle cx=\'23\' cy=\'32\' r=\'1.6\' fill=\'currentColor\' opacity=\'.5\'/><rect x=\'26\' y=\'31\' width=\'9\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/></svg>'),
                        'chips'  => array(__('Badges', 'building-explorer'), __('Every status as its own badge', 'building-explorer'), '<svg viewBox=\'0 0 60 40\' width=\'60\' height=\'40\' aria-hidden=\'true\' focusable=\'false\'><rect x=\'1\' y=\'1\' width=\'58\' height=\'38\' rx=\'2\' fill=\'#f0f0f1\' stroke=\'#dcdcde\'/><rect x=\'5\' y=\'28\' width=\'15\' height=\'8\' rx=\'4\' fill=\'#fff\' stroke=\'currentColor\'/><circle cx=\'9\' cy=\'32\' r=\'1.6\' fill=\'currentColor\'/><rect x=\'12\' y=\'31\' width=\'5\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/><rect x=\'22\' y=\'28\' width=\'17\' height=\'8\' rx=\'4\' fill=\'#fff\' stroke=\'currentColor\'/><circle cx=\'26\' cy=\'32\' r=\'1.6\' fill=\'currentColor\' opacity=\'.5\'/><rect x=\'29\' y=\'31\' width=\'7\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/></svg>'),
                        'column' => array(__('Column', 'building-explorer'), __('Statuses one under another', 'building-explorer'), '<svg viewBox=\'0 0 60 40\' width=\'60\' height=\'40\' aria-hidden=\'true\' focusable=\'false\'><rect x=\'1\' y=\'1\' width=\'58\' height=\'38\' rx=\'2\' fill=\'#f0f0f1\' stroke=\'#dcdcde\'/><rect x=\'5\' y=\'18\' width=\'18\' height=\'18\' rx=\'1\' fill=\'#fff\' stroke=\'currentColor\'/><circle cx=\'9\' cy=\'23\' r=\'1.6\' fill=\'currentColor\'/><rect x=\'12\' y=\'22\' width=\'8\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/><circle cx=\'9\' cy=\'27.5\' r=\'1.6\' fill=\'currentColor\' opacity=\'.5\'/><rect x=\'12\' y=\'26.5\' width=\'6\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/><circle cx=\'9\' cy=\'32\' r=\'1.6\' fill=\'currentColor\' opacity=\'.3\'/><rect x=\'12\' y=\'31\' width=\'8\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/></svg>'),
                        'below'  => array(__('Below the plan', 'building-explorer'), __('Under the image – nothing covers the plan', 'building-explorer'), '<svg viewBox=\'0 0 60 40\' width=\'60\' height=\'40\' aria-hidden=\'true\' focusable=\'false\'><rect x=\'1\' y=\'1\' width=\'58\' height=\'29\' rx=\'2\' fill=\'#f0f0f1\' stroke=\'#dcdcde\'/><circle cx=\'5\' cy=\'35\' r=\'1.6\' fill=\'currentColor\'/><rect x=\'8\' y=\'34\' width=\'8\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/><circle cx=\'20\' cy=\'35\' r=\'1.6\' fill=\'currentColor\' opacity=\'.5\'/><rect x=\'23\' y=\'34\' width=\'10\' height=\'2\' fill=\'currentColor\' opacity=\'.5\'/></svg>'),
                    )), \Bexp\Html::allowed());
                    echo wp_kses($segment('legend_align', __('Alignment', 'building-explorer'), array('left' => __('Left', 'building-explorer'), 'center' => __('Center', 'building-explorer'), 'right' => __('Right', 'building-explorer'))), \Bexp\Html::allowed());
                    ?>
                <?php $this->option_close(); ?>
            <?php $this->render_preview('plan'); ?>
        </div>
        <?php
    }

    /**
     * Plan highlighting (in the window of the "Highlight color" dot on the Plan preview): separately for buildings, floors
     * and units – always visible + opacity, on hover, color by availability / status, outline. Not part of the template.
     */
    private function render_highlight(array $settings): void
    {
        $main = Options::OPTION;
        // Highlighting – separately for buildings, floors and units: always visible + opacity (hidden when only on hover),
        // opacity on hover, color by availability / status (unticked = one area_color, also for units), outline.
        $highlight = Options::plan_highlight($settings['plan_highlight'] ?? null);
        $levels    = array(
            'building' => array(__('Buildings', 'building-explorer'), __('estate view', 'building-explorer'), __('Color by availability', 'building-explorer')),
            'floor'    => array(__('Floors', 'building-explorer'), __('building view', 'building-explorer'), __('Color by availability', 'building-explorer')),
            'unit'     => array(__('Units', 'building-explorer'), __('floor plan', 'building-explorer'), __('Color by status', 'building-explorer')),
        );
        $legend = __('Highlight on the plan', 'building-explorer');
        ?>
        <p class="bexp-spots__intro is-layers"><?php echo esc_html($legend); ?>:</p>
        <ul class="bexp-spots__list">
            <?php foreach ($levels as $type => $level) : ?>
                <?php
                $key    = 'highlight_' . $type;
                $base   = $main . '[plan_highlight][' . $type . ']';
                $id     = 'bexp-highlight-' . $type;
                $target = self::SPOTS[$key];
                ?>
                <li class="bexp-spot is-layer" data-spot="<?php echo esc_attr($key); ?>" data-label="<?php echo esc_attr($legend . ': ' . $level[0]); ?>" data-target="<?php echo esc_attr($target[0]); ?>" data-anchor="<?php echo esc_attr($target[1]); ?>">
                    <button type="button" class="bexp-spot__chip" aria-expanded="false" aria-controls="bexp-spot-<?php echo esc_attr($key); ?>">
                        <span class="bexp-spot__swatch is-layer" aria-hidden="true"></span>
                        <span class="bexp-spot__name"><?php echo esc_html($level[0]); ?></span>
                    </button>
                    <?php // "Always visible" off – "only on hover" instead of the opacity (appearance.js); the first checkbox = "on". ?>
                    <div class="bexp-spot__pop bexp-layer" id="bexp-spot-<?php echo esc_attr($key); ?>" role="dialog" aria-label="<?php echo esc_attr($legend . ': ' . $level[0]); ?>" data-bexp-highlight="<?php echo esc_attr($type); ?>" hidden>
                        <p class="bexp-layer__head"><strong><?php echo esc_html($level[0]); ?></strong> <span><?php echo esc_html($level[1]); ?></span></p>
                        <div class="bexp-layer__group">
                            <p class="bexp-layer__heading"><?php echo esc_html__('Color and tooltip', 'building-explorer'); ?></p>
                            <label class="bexp-toggle">
                                <span class="bexp-toggle__text"><?php echo esc_html($level[2]); ?><small><?php echo esc_html(array('building' => __('Off – one plan color for all buildings', 'building-explorer'), 'floor' => __('Off – one plan color for all floors', 'building-explorer'), 'unit' => __('Off – one plan color for all units', 'building-explorer'))[$type]); ?></small></span>
                                <input type="checkbox" class="bexp-toggle__input" name="<?php echo esc_attr($base); ?>[status]" value="1" data-bexp-preview-setting="status_<?php echo esc_attr($type); ?>" <?php checked($highlight[$type]['status']); ?>>
                            </label>
                            <?php if ($type !== 'unit') : // availability numbers in the tooltip – buildings and floors separately ?>
                                <label class="bexp-toggle">
                                    <span class="bexp-toggle__text"><?php echo esc_html__('Availability in the tooltip', 'building-explorer'); ?><small><?php echo esc_html__('e.g. “Available: 3 of 10”', 'building-explorer'); ?></small></span>
                                    <input type="checkbox" class="bexp-toggle__input" name="<?php echo esc_attr($base); ?>[counts]" value="1" data-bexp-preview-setting="counts_<?php echo esc_attr($type); ?>" <?php checked($highlight[$type]['counts']); ?>>
                                </label>
                            <?php endif; ?>
                        </div>
                        <?php echo wp_kses($this->more_open(), \Bexp\Html::allowed()); ?>
                        <div class="bexp-layer__group">
                            <p class="bexp-layer__heading"><?php echo esc_html__('Fill', 'building-explorer'); ?></p>
                            <label class="bexp-toggle">
                                <span class="bexp-toggle__text"><?php echo esc_html__('Always visible', 'building-explorer'); ?><small><?php echo esc_html__('Off – the area shows only on hover', 'building-explorer'); ?></small></span>
                                <input type="checkbox" class="bexp-toggle__input" name="<?php echo esc_attr($base); ?>[on]" value="1" data-bexp-root-var="--bexp-show-<?php echo esc_attr($type); ?>" <?php checked($highlight[$type]['on']); ?>>
                            </label>
                            <div class="bexp-layer__slider">
                                <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html__('Opacity', 'building-explorer'); ?></label>
                                <span class="bexp-highlight__fill"<?php echo $highlight[$type]['on'] ? '' : ' hidden'; ?>>
                                    <input type="range" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($base); ?>[fill]" value="<?php echo (int) $highlight[$type]['fill']; ?>" min="0" max="100" step="1" data-bexp-root-var="--bexp-fill-<?php echo esc_attr($type); ?>" data-scale="0.01">
                                    <output class="bexp-appearance__value" for="<?php echo esc_attr($id); ?>"><?php echo (int) $highlight[$type]['fill']; ?> %</output>
                                </span>
                                <span class="bexp-highlight__off"<?php echo $highlight[$type]['on'] ? ' hidden' : ''; ?>><?php echo esc_html__('only on hover', 'building-explorer'); ?></span>
                            </div>
                            <div class="bexp-layer__slider">
                                <label for="<?php echo esc_attr($id); ?>-hover"><?php echo esc_html__('On hover', 'building-explorer'); ?></label>
                                <span class="bexp-highlight__fill">
                                    <input type="range" id="<?php echo esc_attr($id); ?>-hover" name="<?php echo esc_attr($base); ?>[hover]" value="<?php echo (int) $highlight[$type]['hover']; ?>" min="0" max="100" step="1" data-bexp-root-var="--bexp-hover-<?php echo esc_attr($type); ?>" data-scale="0.01">
                                    <output class="bexp-appearance__value" for="<?php echo esc_attr($id); ?>-hover"><?php echo (int) $highlight[$type]['hover']; ?> %</output>
                                </span>
                            </div>
                        </div>
                        <div class="bexp-layer__group">
                            <p class="bexp-layer__heading" id="<?php echo esc_attr($id); ?>-line-label"><?php echo esc_html__('Outline', 'building-explorer'); ?></p>
                            <?php // The saved field is the select (hidden); the segment only mirrors it (form="" – not sent), appearance.js keeps both in step. ?>
                            <select id="<?php echo esc_attr($id); ?>-line" name="<?php echo esc_attr($base); ?>[line]" data-bexp-root-var="--bexp-line-<?php echo esc_attr($type); ?>" hidden>
                                <option value="0" <?php selected($highlight[$type]['line'], 0); ?>><?php echo esc_html_x('None', 'outline', 'building-explorer'); ?></option>
                                <option value="1" <?php selected($highlight[$type]['line'], 1); ?>><?php echo esc_html_x('Thin', 'outline', 'building-explorer'); ?></option>
                                <option value="2" <?php selected($highlight[$type]['line'], 2); ?>><?php echo esc_html_x('Normal', 'outline', 'building-explorer'); ?></option>
                            </select>
                            <div class="bexp-segment" role="radiogroup" aria-labelledby="<?php echo esc_attr($id); ?>-line-label" data-bexp-mirror="<?php echo esc_attr($id); ?>-line">
                                <?php foreach (array(0 => _x('None', 'outline', 'building-explorer'), 1 => _x('Thin', 'outline', 'building-explorer'), 2 => _x('Normal', 'outline', 'building-explorer')) as $width => $width_label) : ?>
                                    <label><input type="radio" form="bexp-none" name="bexp-line-<?php echo esc_attr($type); ?>" value="<?php echo (int) $width; ?>" <?php checked((int) $highlight[$type]['line'], $width); ?>><span><?php echo esc_html($width_label); ?></span></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        </details>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }
    /**
     * "Unit card" tab: preview of a unit page (the same content as the unit window) with the colors of the unit card –
     * also used by the enquiry window, and the photo gallery.
     */
    private function render_unit_card(): void
    {
        $settings = Options::get();
        $this->option_open('unit_standards', __('Finish options', 'building-explorer'), 'admin-appearance');
        ?>
        <label class="bexp-option__toggle">
            <input type="hidden" name="<?php echo esc_attr(Options::OPTION); ?>[unit_standards]" value="0">
            <input type="checkbox" name="<?php echo esc_attr(Options::OPTION); ?>[unit_standards]" value="1" data-bexp-preview-setting="unit_standards" <?php checked(!empty($settings['unit_standards'])); ?>>
            <?php echo esc_html__('Show finish options in the unit card', 'building-explorer'); ?>
        </label>
        <p class="description"><?php echo esc_html__('Finish standards assigned to the unit or its building (cards with the extra charge and the estimated price). Off – the section is hidden in the unit window and on the unit page; the standards stay in the admin.', 'building-explorer'); ?></p>
        <?php
        $this->option_close();
        $this->option_open('unit_sellers', __('Salespeople', 'building-explorer'), 'businessperson');
        ?>
        <label class="bexp-option__toggle">
            <input type="hidden" name="<?php echo esc_attr(Options::OPTION); ?>[unit_sellers]" value="0">
            <input type="checkbox" name="<?php echo esc_attr(Options::OPTION); ?>[unit_sellers]" value="1" data-bexp-preview-setting="unit_sellers" <?php checked(!empty($settings['unit_sellers'])); ?>>
            <?php echo esc_html__('Show the salespeople in the unit card', 'building-explorer'); ?>
        </label>
        <p class="description"><?php echo esc_html__('Contact cards (photo, name, position, phone, e-mail) of the salespeople assigned to the unit, its building or its estate. Off – the section is hidden everywhere.', 'building-explorer'); ?></p>
        <?php
        $this->option_close();
        ?>
        <div class="bexp-appearance bexp-appearance--unit">
            <?php $this->render_preview('unit'); ?>
        </div>
        <?php
    }

    /**
     * Compact color row (grid in Appearance): swatch (color field), name + short description, value; "↺" is added by
     * appearance.js after the value.
     */
    private function color_row(string $id, string $name, string $value, string $label, string $description, array $attrs): void
    {
        ?>
        <div class="bexp-color">
            <input type="color" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>"<?php foreach ($attrs as $attr => $attr_value) { echo ' ' . esc_attr($attr) . '="' . esc_attr($attr_value) . '"'; } ?>>
            <span class="bexp-color__text">
                <label for="<?php echo esc_attr($id); ?>" class="bexp-color__label"><?php echo esc_html($label); ?></label>
                <?php if ($description !== '') : ?>
                    <span class="bexp-color__desc"><?php echo esc_html($description); ?></span>
                <?php endif; ?>
            </span>
            <code class="bexp-appearance__value"><?php echo esc_html($value); ?></code>
        </div>
        <?php
    }

    

    

    

    

    
}
