<?php

namespace Bexp\Admin;

use Bexp\Currencies;
use Bexp\Format;
use Bexp\PostTypes;
use Bexp\Fields;
use Bexp\Levels;
use Bexp\Statuses;
use Bexp\UnitData;
use Bexp\UnitExport;
use Bexp\UnitImport;
use Bexp\UnitTypes;

defined('ABSPATH') || exit;

/**
 * Settings › "Import / export" tab (tab=import): three steps one under another – 1 download a file (sample for new
 * units or an export of your units with filters), 2 fill it in Excel (example table + rules), 3 upload and check.
 * Logic in Bexp\UnitImport / UnitExport.
 *
 * - render_tab() → render_upload() (steps; no building = notice with the wizard link) / render_preview() (tables:
 *   errors, changes in existing units, new units; changes() / changes_fields() = "old → new") / render_progress() /
 *   render_interrupted() / render_done().
 * - Export filters: building chips with unit counts (chip(), unit_counts()), floors of the chosen building
 *   (floor_counts()), columns (column_sets() / set_columns(): all / status / prices = status + price + promo price /
 *   custom). Building, level, number and unit ID are always in the file; columns missing from a file are not changed.
 * - download_sample() / download_export() / send_file(): .xlsx by default, &format=csv = CSV (format_label()).
 * - Uploaded files are never stored: read from PHP's temp file; parsed rows in a transient (ROWS_TTL 30 min, deleted
 *   when leaving the preview); an interrupted run is kept UnitImport::RUN_TTL.
 * - Saving: AJAX bexp_import_start|step|cancel in batches (assets/admin/import.js, progress bar); without JS
 *   handle_import() saves everything in one request. Button text: save_label().
 * - The old URL edit.php?…&page=bexp-import redirects (redirect_old_page()).
 */
final class Import
{
    const TAB      = 'import';       // tab in the Settings (Admin\Settings)
    const OLD_PAGE = 'bexp-import';  // dawny osobny ekran – przekierowanie

    public function hooks(): void
    {
        add_action('admin_page_access_denied', array($this, 'redirect_old_page'));
        add_action('wp_admin_page_not_found', array($this, 'redirect_old_page')); // WP 7.2+: an unregistered page is reported here (404)
        add_action('admin_post_bexp_import_sample', array($this, 'download_sample'));
        add_action('admin_post_bexp_export', array($this, 'download_export'));
        add_action('admin_post_bexp_import_preview', array($this, 'handle_upload'));
        add_action('admin_post_bexp_import_run', array($this, 'handle_import'));
        add_action('wp_ajax_bexp_import_start', array($this, 'ajax_start'));
        add_action('wp_ajax_bexp_import_step', array($this, 'ajax_step'));
        add_action('wp_ajax_bexp_import_cancel', array($this, 'ajax_cancel'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
    }

    /**
     * Capability for the menu item. Full check – can().
     */
    public static function capability(): string
    {
        return get_post_type_object(PostTypes::UNIT)->cap->edit_others_posts;
    }

    /**
     * Import and export change / reveal all units (also others', hidden ones, with hidden prices)
     * and publish new ones – so only an editor or administrator: editing others' + publishing units.
     * (Previously edit_posts was enough – a contributor could publish via import and export hidden prices.)
     */
    public static function can(): bool
    {
        $cap = get_post_type_object(PostTypes::UNIT)->cap;
        return current_user_can($cap->edit_others_posts) && current_user_can($cap->publish_posts) && current_user_can($cap->create_posts);
    }

    /** Rows of the uploaded file are kept only between the preview and the import (the file itself is never stored). */
    const ROWS_TTL = 30 * MINUTE_IN_SECONDS;

    private static function transient(string $name): string
    {
        return 'bexp_import_' . $name . '_' . get_current_user_id();
    }

    private static function url(array $args = array()): string
    {
        return add_query_arg(array_merge(array('page' => Settings::PAGE, 'tab' => self::TAB), $args), admin_url('admin.php'));
    }

    /**
     * The old separate import screen (edit.php?…&page=bexp-import, until 2026-12-02) – the tabs are now in the Settings.
     * The page is no longer in the menu, so WP denies access – before the message we redirect to the new place.
     */
    public function redirect_old_page(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view redirect only
        if (sanitize_key(wp_unslash($_GET['page'] ?? '')) !== self::OLD_PAGE || !self::can()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $url = self::url();
        
        wp_safe_redirect($url);
        exit;
    }

    public function enqueue(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen choice only
        $tab = sanitize_key(wp_unslash($_GET['tab'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tabs = array(self::TAB);
        
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen is open, read only
        if (sanitize_key(wp_unslash($_GET['page'] ?? '')) !== Settings::PAGE || !in_array($tab, $tabs, true) || !self::can()) {
            return;
        }
        $js = 'assets/admin/import.js';
        wp_enqueue_script('bexp-import', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        wp_localize_script('bexp-import', 'bexpImport', array(
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('bexp_import'),
            'i18n'  => array(
                'error'  => __('Something went wrong. Reload the page and try again.', 'building-explorer'),
                'leave'  => __('The import is still running. Leave the page anyway?', 'building-explorer'),
                'cancel' => __('Stop the import? Units saved so far stay changed.', 'building-explorer'),
                /* translators: 1: processed rows, 2: all rows */
                'count'  => __('%1$d of %2$d rows', 'building-explorer'),
            ),
        ));
    }

    // ---------- Akcje ----------

    private function ajax_guard(): void
    {
        if (!self::can() || !check_ajax_referer('bexp_import', 'nonce', false)) {
            wp_send_json_error(array('message' => __('You are not allowed to import units.', 'building-explorer')), 403);
        }
    }

    /** Start of the import of a checked file (from the preview). */
    public function ajax_start(): void
    {
        $this->ajax_guard();
        $stored = get_transient(self::transient('rows'));
        if (!is_array($stored)) {
            wp_send_json_error(array('message' => __('The uploaded file has expired. Upload it again.', 'building-explorer')));
        }
        $run = UnitImport::start_run($stored['rows'], (string) $stored['file']);
        delete_transient(self::transient('rows'));
        wp_send_json_success(array('run' => $run['id'], 'done' => 0, 'total' => $run['total']));
    }

    public function ajax_step(): void
    {
        $this->ajax_guard();
        $id  = sanitize_text_field(wp_unslash($_POST['run'] ?? '')); // phpcs:ignore WordPress.Security.NonceVerification -- ajax_guard()
        $run = UnitImport::step_run($id);
        if (isset($run['busy'])) {
            wp_send_json_success(array('busy' => true));
        }
        // The run was finished meanwhile by a batch still in progress when the page was left ("Continue" after a reload) –
        // the result is ready: go to it instead of an error.
        $result = isset($run['error']) ? get_transient(self::transient('result')) : false;
        if (is_array($result) && ($result['run'] ?? '') === $id && $id !== '') {
            wp_send_json_success(array('done' => $result['done'], 'total' => $result['total'], 'status' => 'done', 'url' => self::url(array('step' => 'done'))));
        }
        if (isset($run['error'])) {
            wp_send_json_error(array('message' => $run['error']));
        }
        $data = array('done' => $run['done'], 'total' => $run['total'], 'status' => $run['status']);
        if ($run['status'] === 'done') {
            $data['url'] = self::finish($run);
        }
        wp_send_json_success($data);
    }

    public function ajax_cancel(): void
    {
        $this->ajax_guard();
        $run = UnitImport::cancel_run();
        if (isset($run['busy'])) {
            wp_send_json_success(array('busy' => true)); // batch in progress – the browser retries
        }
        wp_send_json_success(array('url' => $run ? self::finish($run) : self::url()));
    }

    /** End of the run (finished or stopped): result for the "done" screen, run removed. Returns the result URL. */
    private static function finish(array $run): string
    {
        $result = $run['result'];
        $result['cancelled'] = $run['status'] !== 'done';
        $result['done']      = $run['done'];
        $result['total']     = $run['total'];
        $result['run']       = $run['id'];
        set_transient(self::transient('result'), $result, HOUR_IN_SECONDS);
        UnitImport::clear_run();
        return self::url(array('step' => 'done'));
    }

    public function download_sample(): void
    {
        if (!self::can()) {
            wp_die(esc_html__('You are not allowed to import units.', 'building-explorer'), 403);
        }
        check_admin_referer('bexp_import_sample');

        $csv = self::wants_csv();
        self::send_file(_x('units-sample', 'CSV file name', 'building-explorer'), $csv ? '' : UnitImport::sample_xlsx(), function () {
            return UnitImport::sample();
        });
    }

    /** ?format=csv – otherwise an Excel workbook. */
    private static function wants_csv(): bool
    {
        return isset($_GET['format']) && sanitize_key(wp_unslash($_GET['format'])) === 'csv'; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce is checked by the caller
    }

    /**
     * Sends the Excel workbook, or CSV when $xlsx is empty (CSV asked for, or the server cannot create zip files).
     */
    private static function send_file(string $name, string $xlsx, callable $csv): void
    {
        nocache_headers();
        if ($xlsx !== '') {
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '.xlsx"');
            header('Content-Length: ' . strlen($xlsx));
            \Bexp\Spreadsheet::send($xlsx);
            exit;
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($name) . '.csv"');
        \Bexp\Spreadsheet::send($csv());
        exit;
    }

    /**
     * Export of the current units in the import format (whole file or one building).
     */
    public function download_export(): void
    {
        if (!self::can()) {
            wp_die(esc_html__('You are not allowed to export units.', 'building-explorer'), 403);
        }
        check_admin_referer('bexp_export');

        $building = isset($_GET['building']) ? absint($_GET['building']) : 0;
        if ($building && get_post_type($building) !== PostTypes::BUILDING) {
            $building = 0;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked above
        $floor = $building && isset($_GET['floor'][$building]) && is_scalar($_GET['floor'][$building]) ? absint($_GET['floor'][$building]) : 0;
        if ($floor && (int) get_post_field('post_parent', $floor) !== $building) {
            $floor = 0;
        }
        $keys = self::set_columns(sanitize_key(wp_unslash($_GET['columns'] ?? 'all')), array_map('sanitize_key', (array) wp_unslash($_GET['cols'] ?? array())));
        // phpcs:enable
        $name = _x('units', 'CSV file name', 'building-explorer')
            . ($building ? '-' . sanitize_title(get_the_title($building)) : '')
            . ($floor ? '-' . sanitize_title(get_the_title($floor)) : '')
            . '-' . wp_date('Y-m-d');

        self::send_file($name, self::wants_csv() ? '' : UnitExport::xlsx($building, $floor, $keys), function () use ($building, $floor, $keys) {
            return UnitExport::csv($building, $floor, $keys);
        });
    }

    public function handle_upload(): void
    {
        if (!self::can()) {
            wp_die(esc_html__('You are not allowed to import units.', 'building-explorer'), 403);
        }
        check_admin_referer('bexp_import_preview');

        // Each part of the upload is cleaned at once; the content is cleaned cell by cell in UnitImport::parse().
        $name  = isset($_FILES['bexp_csv']['name']) ? sanitize_file_name(wp_unslash($_FILES['bexp_csv']['name'])) : '';
        $path  = isset($_FILES['bexp_csv']['tmp_name']) ? sanitize_text_field($_FILES['bexp_csv']['tmp_name']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- a path from PHP: unslashing breaks it on Windows
        $size  = isset($_FILES['bexp_csv']['size']) ? absint($_FILES['bexp_csv']['size']) : 0;
        $code  = isset($_FILES['bexp_csv']['error']) ? absint($_FILES['bexp_csv']['error']) : UPLOAD_ERR_NO_FILE;
        $type  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $error = '';

        if ($name === '' || $code !== UPLOAD_ERR_OK || !is_uploaded_file($path)) {
            $error = __('Choose a file to upload (Excel or CSV).', 'building-explorer');
        } elseif ($size > UnitImport::MAX_BYTES) {
            $error = __('The file is too large (max. 2 MB).', 'building-explorer');
        } elseif (!in_array($type, UnitImport::EXTENSIONS, true)) {
            $error = __('Upload an Excel file (.xlsx) or a CSV file. In another program use “Save as” and choose one of these formats.', 'building-explorer');
        }

        if ($error === '') {
            $raw = (string) file_get_contents($path);
            if ($type === 'xlsx' && !\Bexp\Spreadsheet::is_zip($raw) && !\Bexp\Spreadsheet::is_old_office($raw)) {
                $error = __('The file name ends with .xlsx, but it is not an Excel workbook (it was probably renamed). Open it in Excel and use “Save as” › “Excel workbook (.xlsx)” or “CSV”.', 'building-explorer');
            }
        }
        if ($error === '') {
            $parsed = UnitImport::parse($raw);
            if ($parsed['error'] !== '' && !$parsed['rows']) {
                $error = $parsed['error'];
            } else {
                set_transient(self::transient('rows'), array(
                    'file'    => $name,
                    'rows'    => $parsed['rows'],
                    'unknown' => $parsed['unknown'],
                    'warning' => $parsed['error'],
                ), self::ROWS_TTL);
            }
        }

        if ($error !== '') {
            set_transient(self::transient('error'), $error, 60);
            wp_safe_redirect(self::url());
            exit;
        }
        wp_safe_redirect(self::url(array('step' => 'preview')));
        exit;
    }

    public function handle_import(): void
    {
        if (!self::can()) {
            wp_die(esc_html__('You are not allowed to import units.', 'building-explorer'), 403);
        }
        check_admin_referer('bexp_import_run');

        $stored = get_transient(self::transient('rows'));
        if (!is_array($stored)) {
            set_transient(self::transient('error'), __('The uploaded file has expired. Upload it again.', 'building-explorer'), 60);
            wp_safe_redirect(self::url());
            exit;
        }

        // Plan computed again – the data may have changed since the preview.
        $result = UnitImport::apply(UnitImport::plan($stored['rows']));
        delete_transient(self::transient('rows'));
        set_transient(self::transient('result'), $result, HOUR_IN_SECONDS);

        wp_safe_redirect(self::url(array('step' => 'done')));
        exit;
    }

    // ---------- Widok ----------

    /** Content of the Settings › Import / export tab (called from Admin\Settings::render()). */
    public function render_tab(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only
        $step  = isset($_GET['step']) ? sanitize_key($_GET['step']) : '';
        $error = get_transient(self::transient('error'));
        if ($error) {
            delete_transient(self::transient('error'));
            echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }
        $run = UnitImport::run();
        if ($run && $run['status'] !== 'running') {
            // Run finished, but the result did not reach the browser (e.g. closed tab) – show the result.
            self::finish($run);
            $step = 'done';
        } elseif ($run && $step !== 'done') {
            $this->render_interrupted($run);
            return;
        }
        if ($step === 'preview') {
            $this->render_preview();
        } elseif ($step === 'done') {
            $this->render_done();
        } else {
            delete_transient(self::transient('rows')); // back from a preview ("Upload another file", the tab) – its rows are not needed
            $this->render_upload();
        }
    }

    /**
     * Units in each building (on its floors or directly in it), all statuses the export includes.
     *
     * @param \WP_Post[] $buildings
     * @return array<int, int> building ID => number of units
     */
    private function unit_counts(array $buildings): array
    {
        $counts = array();
        foreach ($buildings as $building) {
            $parents = array_merge(array($building->ID), wp_list_pluck(Levels::floors($building->ID), 'ID'));
            $counts[$building->ID] = count(get_posts(array(
                'post_type'       => PostTypes::UNIT,
                'post_parent__in' => $parents,
                'post_status'     => UnitExport::STATUSES,
                'posts_per_page'  => -1,
                'fields'          => 'ids',
                'no_found_rows'   => true,
            )));
        }
        return $counts;
    }

    /** Column sets to download: key => label. */
    private static function column_sets(): array
    {
        return array(
            'all'    => __('All', 'building-explorer'),
            'status' => __('Status only', 'building-explorer'),
            'prices' => __('Prices and status', 'building-explorer'),
            'custom' => __('Choose…', 'building-explorer'),
        );
    }

    /** Columns of a set (besides building, level and number); empty = all. */
    private static function set_columns(string $set, array $custom): array
    {
        switch ($set) {
            case 'status':
                return array('status');
            case 'prices':
                return array('status', 'price', 'price_promo'); // the rest (net price, promotion badge…) – "Choose…"
            case 'custom':
                return array_values(array_intersect(array_keys(UnitImport::columns()), $custom));
        }
        return array();
    }

    /** A chip (radio) with an optional count badge; a choice with 0 units cannot be chosen. */
    private function chip(string $name, string $value, string $label, ?int $count, bool $checked, array $attrs = array()): void
    {
        ?>
        <label class="bexp-import__building<?php echo $count !== null ? ' has-count' : ''; ?><?php echo $count === 0 ? ' is-empty' : ''; ?>">
            <input type="radio" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>"<?php checked($checked); ?><?php disabled($count === 0); ?><?php foreach ($attrs as $attr => $attr_value) { echo ' ' . esc_attr($attr) . '="' . esc_attr((string) $attr_value) . '"'; } ?>>
            <span><?php echo esc_html($label); ?></span>
            <?php if ($count !== null) : ?>
                <span class="bexp-import__count" title="<?php echo esc_attr(sprintf(/* translators: %d: number of units */ _n('%d unit', '%d units', $count, 'building-explorer'), $count)); ?>"><?php echo (int) $count; ?></span>
            <?php endif; ?>
        </label>
        <?php
    }

    /**
     * Floors of a building with their units, from the lowest: floor ID => [name, count].
     */
    private function floor_counts(int $building_id): array
    {
        $out = array();
        $floors = Levels::floors($building_id);
        ksort($floors);
        foreach ($floors as $floor) {
            $out[$floor->ID] = array(
                'name'  => get_the_title($floor),
                'count' => count(get_posts(array(
                    'post_type'      => PostTypes::UNIT,
                    'post_parent'    => $floor->ID,
                    'post_status'    => UnitExport::STATUSES,
                    'posts_per_page' => -1,
                    'fields'         => 'ids',
                    'no_found_rows'  => true,
                ))),
            );
        }
        return $out;
    }

    /** One choice in the „Download” menu: the format and who it is for. */
    public static function format_label(bool $csv): void
    {
        if ($csv) {
            echo '<strong>' . esc_html__('CSV', 'building-explorer') . '</strong><span>' . esc_html__('plain text – for other programs or your sales system', 'building-explorer') . '</span>';
            return;
        }
        echo '<strong>' . esc_html__('Excel (.xlsx)', 'building-explorer') . ' <em>' . esc_html__('recommended', 'building-explorer') . '</em></strong><span>' . esc_html__('opens in Excel, Google Sheets, Numbers', 'building-explorer') . '</span>';
    }

    private function render_upload(): void
    {
        $sample    = wp_nonce_url(admin_url('admin-post.php?action=bexp_import_sample'), 'bexp_import_sample');
        $buildings = get_posts(array(
            'post_type'      => PostTypes::BUILDING,
            'post_status'    => UnitExport::STATUSES,
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ));
        ?>
        <p class="bexp-import__intro"><?php echo esc_html__('Load many units at once or only the ones you want to update. Don’t worry – before anything is saved you see what changes will be made.', 'building-explorer'); ?></p>
        <?php if (!$buildings) : // the import fills existing buildings – without one, the steps would only lead to errors ?>
            <div class="notice notice-warning inline bexp-import__first">
                <p><strong><?php echo esc_html__('First create a building', 'building-explorer'); ?></strong></p>
                <p><?php echo esc_html__('The import adds units to buildings you already have – it does not create buildings. Create your building with its floors first (the wizard takes a minute), then come back here: the sample file will already contain its name and floors.', 'building-explorer'); ?></p>
                <p><a class="button button-primary" href="<?php echo esc_url(Wizard::url()); ?>"><?php echo esc_html__('Create a building', 'building-explorer'); ?></a></p>
            </div>
            <?php
            return;
        endif;
        ?>

        <div class="bexp-import__steps">
            <div class="bexp-import__step">
                <h2><span>1</span> <?php echo esc_html__('Download a file', 'building-explorer'); ?></h2>
                <?php
                $counts = $this->unit_counts($buildings);
                $total  = array_sum($counts);
                ?>
                <?php if ($total) : // nothing to download and change while the buildings are empty ?>
                    <p class="bexp-import__pick"><?php echo esc_html__('Do one of the two – depending on what you want to do:', 'building-explorer'); ?></p>
                <?php endif; ?>
                <div class="bexp-import__choices">
                <div class="bexp-import__choice">
                    <span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
                    <div>
                        <strong><?php echo esc_html__('Sample units', 'building-explorer'); ?></strong>
                        <details class="bexp-import__download">
                            <summary class="button"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php echo esc_html__('Download a sample', 'building-explorer'); ?><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></summary>
                            <div class="bexp-import__formats">
                                <a href="<?php echo esc_url($sample); ?>"><?php self::format_label(false); ?></a>
                                <a href="<?php echo esc_url(add_query_arg('format', 'csv', $sample)); ?>"><?php self::format_label(true); ?></a>
                            </div>
                        </details>
                    </div>
                </div>
                <?php if ($total) : ?>
                    <span class="bexp-import__or"><?php echo esc_html__('or', 'building-explorer'); ?></span>
                    <form method="get" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="bexp-import__choice bexp-import__export">
                        <span class="dashicons dashicons-update" aria-hidden="true"></span>
                        <div>
                            <strong><?php echo esc_html__('Changes to your units', 'building-explorer'); ?></strong>
                            <p><?php echo esc_html__('Your current units – change e.g. prices or statuses. New rows can be added too.', 'building-explorer'); ?></p>
                            <input type="hidden" name="action" value="bexp_export">
                            <?php wp_nonce_field('bexp_export', '_wpnonce', false); ?>
                            <div class="bexp-import__filters">
                                <?php if (count($buildings) > 1) : ?>
                                    <fieldset class="bexp-import__filter">
                                        <legend><?php echo esc_html__('Building', 'building-explorer'); ?></legend>
                                        <div class="bexp-import__chips">
                                            <?php foreach (array(0 => __('All buildings', 'building-explorer')) + wp_list_pluck($buildings, 'post_title', 'ID') as $id => $name) : ?>
                                                <?php $this->chip('building', (string) $id, $id ? get_the_title($id) : $name, $id ? ($counts[$id] ?? 0) : $total, $id === 0, $id ? array('data-bexp-building' => $id) : array()); ?>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                <?php else : ?>
                                    <input type="hidden" name="building" value="<?php echo (int) $buildings[0]->ID; ?>">
                                <?php endif; ?>
                                <?php foreach ($buildings as $building) : ?>
                                    <?php
                                    $floors = $this->floor_counts($building->ID);
                                    if (count($floors) < 2) {
                                        continue; // one floor (or none) – nothing to choose
                                    }
                                    ?>
                                    <fieldset class="bexp-import__filter" data-bexp-floors="<?php echo (int) $building->ID; ?>"<?php echo count($buildings) > 1 ? ' hidden' : ''; ?>>
                                        <legend><?php echo esc_html__('Floor', 'building-explorer'); ?></legend>
                                        <div class="bexp-import__chips">
                                            <?php $this->chip('floor[' . $building->ID . ']', '0', __('All floors', 'building-explorer'), $counts[$building->ID] ?? 0, true); ?>
                                            <?php foreach ($floors as $floor_id => $floor) : ?>
                                                <?php $this->chip('floor[' . $building->ID . ']', (string) $floor_id, $floor['name'], $floor['count'], false); ?>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                <?php endforeach; ?>
                                <fieldset class="bexp-import__filter">
                                    <legend><?php echo esc_html__('Columns', 'building-explorer'); ?></legend>
                                    <div class="bexp-import__chips">
                                        <?php foreach (self::column_sets() as $set => $label) : ?>
                                            <?php $this->chip('columns', $set, $label, null, $set === 'all'); ?>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="bexp-import__cols">
                                        <?php foreach (array_diff_key(UnitImport::columns(), array_flip(UnitExport::IDENTITY)) as $key => $column) : ?>
                                            <label><input type="checkbox" name="cols[]" value="<?php echo esc_attr($key); ?>"<?php checked(in_array($key, array('status', 'price'), true)); ?>> <?php echo esc_html($column[0]); ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="bexp-import__cols-empty" hidden><?php echo esc_html__('Tick at least one column to download.', 'building-explorer'); ?></p>
                                    <p class="description"><?php echo esc_html__('Building, level and number are always in the file – by them the import knows which unit is which. Columns missing from the file stay unchanged.', 'building-explorer'); ?></p>
                                </fieldset>
                            </div>
                            <details class="bexp-import__download">
                                <summary class="button"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php echo esc_html__('Download current units', 'building-explorer'); ?><span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span></summary>
                                <div class="bexp-import__formats">
                                    <button type="submit" name="format" value="xlsx"><?php self::format_label(false); ?></button>
                                    <button type="submit" name="format" value="csv"><?php self::format_label(true); ?></button>
                                </div>
                            </details>
                        </div>
                    </form>
                <?php endif; ?>
                </div>
            </div>
            <div class="bexp-import__step">
                <h2><span>2</span> <?php echo esc_html__('Fill it in a spreadsheet', 'building-explorer'); ?></h2>
                <?php $example = $buildings ? get_the_title($buildings[0]) : __('Building A', 'building-explorer'); // the user's own first building, as in the sample file ?>
                <?php
                $types    = UnitTypes::options();
                $statuses = Statuses::options();
                $columns  = array('building', 'level', 'number', 'type', 'area', 'rooms', 'price', 'price_promo', 'status', 'belongs_to');
                $rows     = array(
                    array($example, '0', 'A1', $types['apartment'] ?? '', '45,50', '2', '500000', '', $statuses['available'] ?? '', ''),
                    array($example, '1', 'A5', $types['apartment'] ?? '', '62,30', '3', '640000', '599000', $statuses['reserved'] ?? '', ''),
                    array($example, '-1', 'G1', $types['garage'] ?? '', '18', '', '40000', '', $statuses['sold'] ?? '', 'A1'),
                );
                ?>
                <div class="bexp-import__drawing-wrap">
                    <table class="bexp-import__drawing" aria-label="<?php echo esc_attr__('Example of the file', 'building-explorer'); ?>">
                        <tr><?php foreach ($columns as $key) : ?><th><?php echo esc_html(UnitImport::columns()[$key][0]); ?></th><?php endforeach; ?></tr>
                        <?php foreach ($rows as $row) : ?>
                            <tr><?php foreach ($row as $cell) : ?><td><?php echo esc_html($cell); ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                    </table>
                </div>
                <ul class="bexp-import__rules">
                    <li><?php echo esc_html__('1 row = 1 unit', 'building-explorer'); ?></li>
                    <li><?php echo esc_html__('Level: 0 = ground floor, -1 = underground', 'building-explorer'); ?></li>
                    <li><?php echo esc_html__('“belongs to” = number of the apartment a garage or storage room goes with', 'building-explorer'); ?></li>
                    <li><?php echo esc_html__('More columns (balcony, exposure, description…):', 'building-explorer'); ?> <a href="#bexp-import-columns" data-bexp-open-columns><?php echo esc_html__('All columns the file can have', 'building-explorer'); ?></a></li>
                    <li><?php echo esc_html__('A file from Excel or Google Sheets – save it as .xlsx or CSV', 'building-explorer'); ?></li>
                </ul>
                <?php
                // Own price list in another layout – a ready question for an AI assistant with this site's names and values.
                AiHint::render(sprintf(
                    /* translators: 1: column names, 2: building names, 3: statuses, 4: unit types */
                    __('I have a price list of apartments in Excel with my own columns. I need to turn it into a file for importing to my website. The first row must have these headers: %1$s. Rules: 1 row = 1 unit; level is a number (0 = ground floor, 1 = first floor, -1 = underground); building is one of: %2$s; status is one of: %3$s; type is one of: %4$s; prices and areas are plain numbers without currency or m². Explain to me step by step how to change my file in Excel (or Google Sheets) to follow these rules, and how to save it as .xlsx at the end.', 'building-explorer'),
                    implode(', ', array_map(function ($key) {
                        return UnitImport::columns()[$key][0];
                    }, $columns)),
                    implode(', ', wp_list_pluck($buildings, 'post_title')),
                    implode(', ', $statuses),
                    implode(', ', $types)
                ), 'bexp-import-ai', __('How to turn my own price list into this file?', 'building-explorer'));
                ?>
            </div>
            <div class="bexp-import__step">
                <h2><span>3</span> <?php echo esc_html__('Upload and check', 'building-explorer'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="bexp_import_preview">
                    <?php wp_nonce_field('bexp_import_preview'); ?>
                    <p><input type="file" name="bexp_csv" accept=".xlsx,.csv,.txt,.xls,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required></p>
                    <p><button type="submit" class="button button-primary"><?php echo esc_html__('Check the file', 'building-explorer'); ?></button></p>
                    <p class="description"><?php echo esc_html__('Nothing is saved yet – first you will see what will be added and changed.', 'building-explorer'); ?></p>
                </form>
            </div>
        </div>

        <details class="bexp-card is-wide bexp-import__columns-card" id="bexp-import-columns">
            <summary class="bexp-card__head">
                <span class="dashicons dashicons-editor-table" aria-hidden="true"></span>
                <h2><?php echo esc_html__('All columns the file can have', 'building-explorer'); ?></h2>
            </summary>
            <div class="bexp-card__body">
                <table class="widefat striped bexp-import__columns">
                    <thead><tr><th><?php echo esc_html__('Column', 'building-explorer'); ?></th><th><?php echo esc_html__('What to enter', 'building-explorer'); ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($this->column_help() as $key => $help) : ?>
                            <tr>
                                <td><code><?php echo esc_html(UnitImport::columns()[$key][0]); ?></code><?php echo in_array($key, array('building', 'number'), true) ? ' <strong>*</strong>' : ''; ?></td>
                                <td><?php echo esc_html($help); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="description"><?php echo esc_html__('* required for new units and when there is no unit ID. Plans, galleries, PDF cards and outlines are added in the panel after the import.', 'building-explorer'); ?></p>
            </div>
        </details>
        <?php
    }

    private function column_help(): array
    {
        return array(
            'unit_id'     => __('Optional. ID of the unit in an external system (e.g. VOX). If a unit with this ID exists, it is updated – the building, level and number can then be left empty. Otherwise the ID is saved for the unit found by building and number.', 'building-explorer'),
            'building'    => __('Building name as in the panel, e.g. “Building A” (or its ID).', 'building-explorer'),
            'level'       => __('0 = ground floor, 1, 2… floors, -1 underground (or e.g. “Ground floor”, “Floor 2”). The floor must already exist in the building – the import does not create floors. Leave empty only in buildings without floors (houses).', 'building-explorer'),
            'number'      => __('Unit number, e.g. A1. Together with the building it identifies the unit.', 'building-explorer'),
            'title'       => __('Optional. By default: type + number, e.g. “Apartment A1”.', 'building-explorer'),
            /* translators: %s: list of unit types */
            'type'        => sprintf(__('One of: %s.', 'building-explorer'), implode(', ', UnitTypes::options())),
            /* translators: %s: list of statuses */
            'status'      => sprintf(__('One of: %s.', 'building-explorer'), implode(', ', Statuses::options())),
            'area'        => __('In m², decimal comma or point, e.g. 45,50.', 'building-explorer'),
            'rooms'       => __('Whole number.', 'building-explorer'),
            /* translators: %s: currency code */
            'price'       => sprintf(__('In %s, e.g. 500000 or 500 000.', 'building-explorer'), Currencies::current()),
            'price_promo' => __('Optional. Promotional price – shown on the site instead of the price, with the regular price crossed out. Empty cell = no change; to end a promotion, enter 0.', 'building-explorer'),
            'price_net'   => __('Optional. Net price – kept with the unit (e.g. from your sales system); the site shows the gross price from the “price” column.', 'building-explorer'),
            'price_lowest' => __('Optional. The lowest price from the 30 days before a price reduction (required by law to be shown during a promotion). Empty = taken from the price history.', 'building-explorer'),
            'promo'       => __('Optional. Highlight the unit as a promotion: “yes”, “no” or “auto” (= when there is a promotional price; also when empty).', 'building-explorer'),
            'promo_label' => __('Optional. Text on the promotion badge, e.g. “-10%”. Empty = “Promotion”.', 'building-explorer'),
            'balcony'     => __('Balcony area in m².', 'building-explorer'),
            'terrace'     => __('Terrace area in m².', 'building-explorer'),
            'garden'      => __('Garden area in m².', 'building-explorer'),
            'exposure'    => __('Sides of the world separated by a space: N, NE, E, SE, S, SW, W, NW, e.g. “S W” (Polish abbreviations work too: Pn, Pd, Wsch, Zach, Pd-Zach).', 'building-explorer'),
            'completion'  => __('Optional. Completion date of this unit, e.g. “Q4 2027”, “IV kw. 2027” or “Ready to move in”. Empty = the date of the building.', 'building-explorer'),
            'video'       => __('Link to a video or 360° tour.', 'building-explorer'),
            'note'        => __('Optional. Shown in the tooltip over this unit on the plan, e.g. “Suitable for a café – separate entrance”.', 'building-explorer'),
            'description' => __('Description of the unit.', 'building-explorer'),
            'belongs_to'  => __('Garage, parking space or storage room: number of the apartment in the same building it belongs to (or the unit ID of that apartment). The number must be used by only one unit in the building.', 'building-explorer'),
        );
    }

    private function render_preview(): void
    {
        $stored = get_transient(self::transient('rows'));
        if (!is_array($stored)) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('The uploaded file has expired. Upload it again.', 'building-explorer') . '</p></div>';
            $this->render_upload();
            return;
        }

        $plan   = UnitImport::plan($stored['rows']);
        $counts = array('create' => 0, 'update' => 0, 'error' => 0);
        $odd    = 0;
        $same   = 0;
        foreach ($plan as $line => $item) {
            $counts[$item['action']]++;
            if ($item['action'] === 'update') {
                $plan[$line]['changes'] = $this->changes($item);
                $odd += count(array_filter($plan[$line]['changes'], function ($c) {
                    return $c[3];
                }));
                $same += $plan[$line]['changes'] ? 0 : 1;
            }
        }
        $counts['update'] -= $same; // "updates" = units that really change; the rest is counted as "already the same"
        $importable        = $counts['create'] + $counts['update'];
        ?>
        <p>
            <?php
            /* translators: %s: file name */
            echo wp_kses(sprintf(esc_html__('File: %s', 'building-explorer'), '<strong>' . esc_html($stored['file']) . '</strong>'), \Bexp\Html::allowed());
            ?>
        </p>
        <ul class="bexp-import__summary">
            <?php if ($counts['create']) : ?><li class="is-create"><?php echo esc_html(sprintf(/* translators: %d: number of units */ _n('%d new unit', '%d new units', $counts['create'], 'building-explorer'), $counts['create'])); ?></li><?php endif; ?>
            <?php if ($counts['update']) : ?><li class="is-update"><?php echo esc_html(sprintf(/* translators: %d: number of units */ _n('%d update', '%d updates', $counts['update'], 'building-explorer'), $counts['update'])); ?></li><?php endif; ?>
            <?php if ($counts['error']) : ?><li class="is-error"><?php echo esc_html(sprintf(/* translators: %d: number of rows */ _n('%d row with errors (will be skipped)', '%d rows with errors (will be skipped)', $counts['error'], 'building-explorer'), $counts['error'])); ?></li><?php endif; ?>
        </ul>

        <?php $is_sample = $counts['create'] && UnitImport::looks_like_sample($stored['rows']); ?>
        <?php if ($is_sample) : ?>
            <div class="notice notice-warning inline"><p><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php echo esc_html__('This is the unchanged sample file – importing it adds example units (A1, U1, G1…) to your building. Enter your own units in the file first, or delete the example rows.', 'building-explorer'); ?></p></div>
        <?php endif; ?>
        <?php if ($stored['unknown']) : ?>
            <div class="notice notice-warning inline"><p>
                <?php
                /* translators: %s: list of column names */
                printf(esc_html__('Unknown columns (skipped): %s', 'building-explorer'), esc_html(implode(', ', $stored['unknown'])));
                ?>
            </p></div>
        <?php endif; ?>
        <?php if ($odd) : ?>
            <div class="notice notice-warning inline"><p><span class="dashicons dashicons-warning" aria-hidden="true"></span> <?php echo esc_html(sprintf(/* translators: %d: number of changes */ _n('%d change of a price or area looks like a mistake (zero, or more than half up or down) – marked in red. Check the file before you import.', '%d changes of prices or areas look like a mistake (zero, or more than half up or down) – marked in red. Check the file before you import.', $odd, 'building-explorer'), $odd)); ?></p></div>
        <?php endif; ?>
        <?php if ($same) : ?>
            <div class="notice notice-info inline"><p><?php echo esc_html(sprintf(/* translators: %d: number of units */ _n('%d unit in the file already has these values – nothing changes there.', '%d units in the file already have these values – nothing changes there.', $same, 'building-explorer'), $same)); ?></p>
                <?php foreach ($plan as $item) : // why a value from the file is not taken (e.g. the status of a garage follows its apartment) ?>
                    <?php if ($item['action'] === 'update' && !$item['changes'] && $item['notes']) : ?>
                        <p><strong><?php echo esc_html($item['number']); ?></strong>: <?php echo esc_html(implode(' ', $item['notes'])); ?></p>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php
        $has_prices = false;
        foreach ($plan as $item) {
            $has_prices = $has_prices || array_intersect_key($item['meta'], array_flip(array('bexp_price', 'bexp_price_net', 'bexp_price_promo', 'bexp_price_lowest')));
        }
        ?>
        <?php if ($has_prices && !UnitData::prices_public()) : ?>
            <div class="notice notice-info inline"><p><?php echo esc_html__('Prices are hidden on your website – they will be saved, but visitors will not see them.', 'building-explorer'); ?>
                <?php if (current_user_can('manage_options')) : ?><a href="<?php echo esc_url(add_query_arg(array('page' => Settings::PAGE, 'tab' => 'prices'), admin_url('admin.php'))); ?>"><?php echo esc_html__('Show prices', 'building-explorer'); ?></a><?php endif; ?></p></div>
        <?php endif; ?>
        <?php if ($stored['warning']) : ?>
            <div class="notice notice-warning inline"><p><?php echo esc_html($stored['warning']); ?></p></div>
        <?php endif; ?>

        <?php
        // One list per kind: what is skipped (errors), what changes, what is added – unchanged units only in the count above.
        $groups = array(
            'error'  => array(__('Rows with errors – they will be skipped', 'building-explorer'), array()),
            'update' => array(__('Changes in existing units', 'building-explorer'), array()),
            'create' => array(__('New units', 'building-explorer'), array()),
        );
        foreach ($plan as $line => $item) {
            if ($item['action'] === 'update' && !$item['changes'] && empty($item['errors'])) {
                continue;
            }
            $groups[$item['action']][1][$line] = $item;
        }
        ?>
        <?php foreach ($groups as $action => $group) : ?>
            <?php if (!$group[1]) {
                continue;
            } ?>
            <h3 class="bexp-import__group is-<?php echo esc_attr($action); ?>"><?php echo esc_html($group[0]); ?> <span class="bexp-import__count"><?php echo (int) count($group[1]); ?></span></h3>
            <table class="widefat striped bexp-import__preview">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Row', 'building-explorer'); ?></th>
                        <th><?php echo esc_html__('Unit', 'building-explorer'); ?></th>
                        <th><?php echo esc_html__('Location', 'building-explorer'); ?></th>
                        <th><?php echo esc_html($action === 'update' ? __('What changes', 'building-explorer') : __('Data', 'building-explorer')); ?></th>
                        <th><?php echo esc_html__('Notes', 'building-explorer'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($group[1] as $line => $item) : ?>
                        <tr class="is-<?php echo esc_attr($item['action']); ?>">
                            <td><?php echo (int) $line; ?></td>
                            <td><strong><?php echo esc_html($item['number']); ?></strong><?php echo $item['title'] !== '' && $item['title'] !== $item['number'] ? ' – ' . esc_html($item['title']) : ''; // name = number: shown once ?></td>
                            <td><?php echo esc_html($item['location']); ?></td>
                            <td>
                                <?php foreach ($item['invalid'] ?? array() as $key => $raw) : ?>
                                    <div class="bexp-import__invalid"><?php echo esc_html(UnitImport::columns()[$key][0] ?? $key); ?>: <mark><?php echo esc_html($raw); ?></mark></div>
                                <?php endforeach; ?>
                                <?php if (isset($item['changes'])) : ?>
                                    <?php foreach ($item['changes'] as $change) : ?>
                                        <div class="bexp-change<?php echo $change[3] ? ' bexp-suspicious' : ''; ?>"><?php echo esc_html($change[0]); ?>: <del><?php echo esc_html($change[1]); ?></del> <span class="bexp-change__arrow" aria-hidden="true">→</span><span class="screen-reader-text"><?php echo esc_html_x('to', 'old value → new value', 'building-explorer'); ?></span> <strong><?php echo esc_html($change[2]); ?></strong></div>
                                    <?php endforeach; ?>
                                    <?php if (!$item['changes']) : ?>
                                        <span class="description"><?php echo esc_html__('No changes', 'building-explorer'); ?></span>
                                    <?php endif; ?>
                                <?php elseif (empty($item['invalid'])) : ?>
                                    <?php echo esc_html($this->summary($item)); ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php foreach ($item['errors'] as $message) : ?>
                                    <div class="bexp-import__msg is-error"><?php echo esc_html($message); ?></div>
                                <?php endforeach; ?>
                                <?php foreach ($item['notes'] as $message) : ?>
                                    <div class="bexp-import__msg is-note"><?php echo esc_html($message); ?></div>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endforeach; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="bexp-import__actions">
            <input type="hidden" name="action" value="bexp_import_run">
            <?php wp_nonce_field('bexp_import_run'); ?>
            <?php if (!$importable) : ?>
                <p class="description bexp-import__nothing"><?php echo esc_html__('Nothing to save – this file does not add or change anything.', 'building-explorer'); ?></p>
            <?php else : ?>
            <?php
            // Always asked before saving (user 2026-12-09): what will happen, in numbers; + the sample file / suspicious changes.
            $confirm = array(__('Save now? The changes will be saved on your website:', 'building-explorer'));
            if ($counts['create']) {
                /* translators: %d: number of units */
                $confirm[] = '– ' . sprintf(_n('%d new unit will be created', '%d new units will be created', $counts['create'], 'building-explorer'), $counts['create']);
            }
            if ($counts['update']) {
                /* translators: %d: number of units */
                $confirm[] = '– ' . sprintf(_n('%d unit will be updated', '%d units will be updated', $counts['update'], 'building-explorer'), $counts['update']);
            }
            if ($is_sample) {
                $confirm[] = "\n" . __('This is the sample file – import the example units into your building anyway?', 'building-explorer');
            } elseif ($odd) {
                $confirm[] = "\n" . __('Some changes look like a mistake (marked in red). Import them anyway?', 'building-explorer');
            }
            ?>
            <button type="submit" class="button button-primary" data-bexp-import-start data-total="<?php echo (int) count($plan); ?>" data-bexp-confirm-start="<?php echo esc_attr(implode("\n", $confirm)); ?>">
                <?php echo esc_html(self::save_label($counts['update'], $counts['create'])); ?>
            </button>
            <?php endif; ?>
            <a class="button" href="<?php echo esc_url(self::url()); ?>" data-bexp-import-other><?php echo esc_html__('Upload another file', 'building-explorer'); ?></a>
        </form>
        <?php $this->render_progress(0, count($plan), '', false); ?>
        <?php
    }

    /**
     * Import progress bar. Non-empty $run_id = interrupted run ("Continue" button).
     */
    private function render_progress(int $done, int $total, string $run_id, bool $visible): void
    {
        ?>
        <div class="bexp-run__progress bexp-import__progress" data-bexp-import-progress <?php echo $visible ? '' : 'hidden'; ?>>
            <progress max="<?php echo (int) $total; ?>" value="<?php echo (int) $done; ?>"></progress>
            <p class="bexp-run__count" data-bexp-import-count><?php echo esc_html(sprintf(/* translators: 1: processed rows, 2: all rows */ __('%1$d of %2$d rows', 'building-explorer'), $done, $total)); ?></p>
            <p>
                <?php if ($run_id !== '') : ?>
                    <button type="button" class="button button-primary" data-bexp-import-continue="<?php echo esc_attr($run_id); ?>"><?php echo esc_html__('Continue', 'building-explorer'); ?></button>
                <?php endif; ?>
                <button type="button" class="button" data-bexp-import-cancel><?php echo esc_html__('Stop', 'building-explorer'); ?></button>
            </p>
        </div>
        <?php
    }

    /** Import interrupted (closed tab, network error) – finish or stop. */
    private function render_interrupted(array $run): void
    {
        ?>
        <div class="notice notice-warning inline"><p>
            <?php echo esc_html(sprintf(
                /* translators: 1: file name, 2: processed rows, 3: all rows */
                __('The import of %1$s was interrupted (e.g. the page was closed): %2$d of %3$d rows saved. Units saved so far are already changed. You can continue within 24 hours – then the data of the file is deleted.', 'building-explorer'),
                $run['file'],
                $run['done'],
                $run['total']
            )); ?>
        </p></div>
        <?php
        $this->render_progress($run['done'], $run['total'], $run['id'], true);
    }

    /** The save button says what it does: changes, new units or both. */
    private static function save_label(int $updates, int $new): string
    {
        /* translators: %d: number of units */
        $changes = sprintf(_n('%d change', '%d changes', $updates, 'building-explorer'), $updates);
        /* translators: %d: number of units */
        $added = sprintf(_n('%d new unit', '%d new units', $new, 'building-explorer'), $new);
        if ($updates && $new) {
            /* translators: 1: e.g. 2 changes, 2: e.g. 3 new units */
            return sprintf(__('Save: %1$s and %2$s', 'building-explorer'), $changes, $added);
        }
        if ($new) {
            /* translators: %d: number of units */
            return sprintf(_n('Add %d new unit', 'Add %d new units', $new, 'building-explorer'), $new);
        }
        /* translators: %d: number of units */
        return sprintf(_n('Save changes in %d unit', 'Save changes in %d units', $updates, 'building-explorer'), $updates);
    }

    /**
     * What an update changes: [label, before, after, looks like a mistake] – only values that differ.
     */
    private function changes(array $item): array
    {
        $out = $this->changes_fields($item);
        if (isset($item['owner_from'])) {
            $out[] = array(__('Belongs to', 'building-explorer'), $item['owner_from'] !== '' ? $item['owner_from'] : '—', $item['belongs_to'] . (!empty($item['owner_label']) ? ' (' . $item['owner_label'] . ')' : ''), false);
        }
        return $out;
    }

    private function changes_fields(array $item): array
    {
        $fields = Fields::definitions(PostTypes::UNIT);
        $out    = array();
        $keys   = array_flip(array_map(function ($column) {
            return $column[1];
        }, UnitImport::columns()));
        $show   = function (string $meta_key, $value) use ($fields): string {
            $field = $fields[$meta_key] ?? array('type' => 'text');
            if ($value === '' || $value === null || $value === array()) {
                return '—';
            }
            if ($field['type'] === 'select') {
                return (string) ($field['options'][$value] ?? $value);
            }
            if ($field['type'] === 'number') {
                if (in_array($meta_key, array('bexp_price', 'bexp_price_net', 'bexp_price_promo', 'bexp_price_lowest'), true)) {
                    return Format::price((float) $value);
                }
                if (in_array($meta_key, array('bexp_area', 'bexp_balcony_area', 'bexp_terrace_area', 'bexp_garden_area'), true)) {
                    return Format::area((float) $value);
                }
                return Format::number((float) $value, floor((float) $value) == (float) $value ? 0 : 2); // phpcs:ignore Universal.Operators.StrictComparisons
            }
            return is_array($value) ? implode(', ', $value) : (string) $value;
        };
        foreach ($item['meta'] as $meta_key => $value) {
            $old = get_post_meta($item['unit_id'], $meta_key, true);
            if ($old === '' && isset($fields[$meta_key]['default'])) {
                $old = $fields[$meta_key]['default'];
            }
            if (isset($fields[$meta_key]) && \Bexp\UnitExport::meta_value($fields[$meta_key], $old) === \Bexp\UnitExport::meta_value($fields[$meta_key], $value)) {
                continue;
            }
            $key   = $keys[$meta_key] ?? '';
            $out[] = array($fields[$meta_key]['label'] ?? $meta_key, $show($meta_key, $old), $show($meta_key, $value), $key !== '' && UnitImport::looks_wrong($key, (int) $item['unit_id'], $value));
        }
        if ($item['parent_id'] && (int) get_post_field('post_parent', $item['unit_id']) !== (int) $item['parent_id']) {
            $out[] = array(__('Floor', 'building-explorer'), get_the_title((int) get_post_field('post_parent', $item['unit_id'])), get_the_title((int) $item['parent_id']), false);
        }
        // Description: the same rule as UnitImport::apply_items() (empty cell = no change), shortened.
        $content = trim((string) $item['content']);
        if ($content !== '' && $content !== trim((string) get_post_field('post_content', $item['unit_id'], 'raw'))) {
            $current = wp_strip_all_tags((string) get_post_field('post_content', $item['unit_id'], 'raw'));
            $out[]   = array(__('Description', 'building-explorer'), $current !== '' ? wp_trim_words($current, 8) : '—', wp_trim_words(wp_strip_all_tags($content), 8), false);
        }
        $moved = ($item['parent_id'] && (int) get_post_field('post_parent', $item['unit_id']) !== (int) $item['parent_id']);
        if ($moved && get_post_meta($item['unit_id'], 'bexp_polygon', true)) {
            // UnitImport::apply_items() removes the outline – it was drawn on the previous floor's plan.
            $out[] = array(__('Outline on the plan', 'building-explorer'), __('drawn', 'building-explorer'), __('removed – draw it on the new floor', 'building-explorer'), false);
        }
        if ($item['title'] !== html_entity_decode((string) get_post_field('post_title', $item['unit_id'], 'raw'), ENT_QUOTES, 'UTF-8')) {
            $out[] = array(__('Name', 'building-explorer'), get_the_title($item['unit_id']), $item['title'], false);
        }
        return $out;
    }

    /** Short description of the row data: type · status · area · price. */
    private function summary(array $item): string
    {
        $meta  = $item['meta'];
        $parts = array();
        if (isset($meta['bexp_unit_type'])) {
            $parts[] = UnitTypes::options()[$meta['bexp_unit_type']] ?? '';
        }
        if (isset($meta['bexp_status'])) {
            $parts[] = Statuses::options()[$meta['bexp_status']] ?? '';
        }
        if (isset($meta['bexp_area'])) {
            $parts[] = Format::area((float) $meta['bexp_area']);
        }
        if (isset($meta['bexp_price'])) {
            $parts[] = Format::price((float) $meta['bexp_price']);
        }
        if (!empty($meta['bexp_price_promo'])) {
            /* translators: %s: price */
            $parts[] = sprintf(__('promotion %s', 'building-explorer'), Format::price((float) $meta['bexp_price_promo']));
        }
        if ($item['belongs_to'] !== '') {
            /* translators: %s: unit number */
            $parts[] = sprintf(__('belongs to %s', 'building-explorer'), $item['belongs_to']) . (!empty($item['owner_label']) ? ' (' . $item['owner_label'] . ')' : '');
        }
        return implode(' · ', array_filter($parts));
    }

    private function render_done(): void
    {
        $result = get_transient(self::transient('result'));
        if (!is_array($result)) {
            $this->render_upload();
            return;
        }
        $units = admin_url('edit.php?post_type=' . PostTypes::UNIT);
        ?>
        <?php if (!empty($result['cancelled'])) : ?>
            <div class="notice notice-warning inline"><p>
                <?php echo esc_html(sprintf(
                    /* translators: 1: processed rows, 2: all rows */
                    __('Import stopped: %1$d of %2$d rows processed. The remaining rows were not imported – upload the file again to finish (rows already saved are simply updated).', 'building-explorer'),
                    $result['done'],
                    $result['total']
                )); ?>
            </p></div>
        <?php endif; ?>
        <div class="notice notice-success inline"><p>
            <?php echo esc_html(sprintf(
                empty($result['cancelled'])
                    /* translators: 1: created units, 2: updated units, 3: skipped rows */
                    ? __('Import finished: %1$d new, %2$d updated, %3$d skipped (errors).', 'building-explorer') . (!empty($result['same']) ? ' ' . sprintf(/* translators: %d: number of units */ _n('%d unit already had these values.', '%d units already had these values.', count($result['same']), 'building-explorer'), count($result['same'])) : '')
                    /* translators: 1: created units, 2: updated units, 3: skipped rows */
                    : __('Saved before stopping: %1$d new, %2$d updated, %3$d skipped (errors).', 'building-explorer'),
                count($result['created']),
                count($result['updated']),
                $result['skipped']
            )); ?>
        </p></div>
        <?php if ($result['failed']) : ?>
            <div class="notice notice-error inline"><ul>
                <?php foreach ($result['failed'] as $message) : ?>
                    <li><?php echo esc_html($message); ?></li>
                <?php endforeach; ?>
            </ul></div>
        <?php endif; ?>

        <?php if (!empty($result['moved'])) : ?>
            <p><?php echo esc_html__('Units moved to another floor lost their outline – draw them on the new floor:', 'building-explorer'); ?></p>
            <p class="bexp-import__draw">
                <?php foreach (array_unique($result['moved']) as $floor) : ?>
                    <?php $building = (int) get_post_field('post_parent', $floor); ?>
                    <a class="button" href="<?php echo esc_url(Setup::fix_url($floor, 'outlines')); ?>"><span class="dashicons dashicons-edit" aria-hidden="true"></span> <?php echo esc_html(($building ? get_the_title($building) . ' › ' : '') . get_the_title($floor)); ?></a>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if ($result['created']) : ?>
            <?php
            // New units as a table (walkthrough 2026-12-11; the "Next: draw the outlines" box was removed at the user's request).
            $place = function (int $floor): string {
                $building = (int) get_post_field('post_parent', $floor);
                return ($building && get_post_type($building) === PostTypes::BUILDING ? get_the_title($building) . ' › ' : '') . get_the_title($floor);
            };
            ?>
            <h2 class="bexp-import__done-title"><?php echo esc_html__('New units', 'building-explorer'); ?> <span class="count">(<?php echo (int) count($result['created']); ?>)</span></h2>
            <table class="widefat striped bexp-import__done-table">
                <thead><tr>
                    <th><?php echo esc_html__('Unit', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Building › storey', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Type', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Status', 'building-explorer'); ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($result['created'] as $id) : ?>
                        <?php $status = \Bexp\Statuses::get((string) get_post_meta($id, 'bexp_status', true)); ?>
                        <tr>
                            <td><a class="row-title" href="<?php echo esc_url(get_edit_post_link($id)); ?>"><?php echo esc_html(get_the_title($id)); ?></a></td>
                            <td><?php echo esc_html($place((int) get_post_field('post_parent', $id))); ?></td>
                            <td><?php echo esc_html(\Bexp\UnitTypes::label($id)); ?></td>
                            <td><span class="bexp-import__status"><i style="background:<?php echo esc_attr($status['color']); ?>"></i><?php echo esc_html($status['label']); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

        <?php endif; ?>

        <p class="bexp-import__done-actions">
            <a class="button button-primary button-hero" href="<?php echo esc_url($units); ?>"><span class="dashicons dashicons-list-view" aria-hidden="true"></span> <?php echo esc_html__('Go to units', 'building-explorer'); ?></a>
            <a class="button button-hero" href="<?php echo esc_url(self::url()); ?>"><span class="dashicons dashicons-upload" aria-hidden="true"></span> <?php echo esc_html__('Import another file', 'building-explorer'); ?></a>
        </p>
        <?php
    }
}
