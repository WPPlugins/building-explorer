<?php

namespace Bexp\Admin;

use Bexp\Accessories;
use Bexp\Fields;
use Bexp\PostTypes;
use Bexp\Statuses;
use Bexp\UnitData;

defined('ABSPATH') || exit;

/**
 * Quick Edit on the units list: area, price and status next to the title (before only the WordPress fields – changing
 * a price meant opening the unit). The row carries the raw values in a hidden span (column "Status"); the inline script
 * fills the fields when Quick Edit opens; saving goes through the same sanitizing as the unit form (Fields::sanitize()),
 * so the price history, availability counts and accessory statuses react as after a normal save.
 */
final class QuickEdit
{
    const KEYS = array('bexp_area', 'bexp_price', 'bexp_status');

    public function hooks(): void
    {
        add_action('quick_edit_custom_box', array($this, 'box'), 10, 2);
        add_action('manage_' . PostTypes::UNIT . '_posts_custom_column', array($this, 'data'), 20, 2);
        add_action('save_post_' . PostTypes::UNIT, array($this, 'save'), 20, 2);
        add_action('admin_enqueue_scripts', array($this, 'script'));
    }

    /** Raw values of the row for the script (one hidden span in the "Status" cell). */
    public function data(string $column, int $post_id): void
    {
        if ($column !== 'bexp_status') {
            return;
        }
        printf(
            '<span class="bexp-qe-data" hidden data-area="%s" data-price="%s" data-status="%s" data-owner="%d"></span>',
            esc_attr((string) get_post_meta($post_id, 'bexp_area', true)),
            esc_attr((string) get_post_meta($post_id, 'bexp_price', true)),
            esc_attr(UnitData::status_key($post_id)),
            (int) Accessories::owner($post_id)
        );
    }

    public function box(string $column, string $post_type): void
    {
        if ($post_type !== PostTypes::UNIT || $column !== 'bexp_status') {
            return;
        }
        ?>
        <fieldset class="inline-edit-col-right bexp-qe">
            <div class="inline-edit-col">
                <label>
                    <span class="title"><?php echo esc_html__('Area', 'building-explorer'); ?></span>
                    <span class="input-text-wrap"><input type="number" name="bexp_qe[bexp_area]" step="0.01" min="0" class="bexp-qe__area"> m²</span>
                </label>
                <label>
                    <span class="title"><?php echo esc_html__('Price', 'building-explorer'); ?></span>
                    <span class="input-text-wrap"><input type="number" name="bexp_qe[bexp_price]" step="0.01" min="0" class="bexp-qe__price"></span>
                </label>
                <label>
                    <span class="title"><?php echo esc_html__('Status', 'building-explorer'); ?></span>
                    <select name="bexp_qe[bexp_status]" class="bexp-qe__status">
                        <?php foreach (Statuses::options() as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p class="description bexp-qe__owned" hidden><?php echo esc_html__('The status comes from the main unit.', 'building-explorer'); ?></p>
            </div>
        </fieldset>
        <?php
    }

    public function save(int $post_id, \WP_Post $post): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_ajax_referer() below
        if (!wp_doing_ajax() || sanitize_key(wp_unslash($_POST['action'] ?? '')) !== 'inline-save' || !isset($_POST['bexp_qe']) || !is_array($_POST['bexp_qe'])) {
            return;
        }
        if (!check_ajax_referer('inlineeditnonce', '_inline_edit', false) || !current_user_can('edit_post', $post_id)) {
            return;
        }
        $input = wp_unslash($_POST['bexp_qe']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized per field in Fields::sanitize()
        // phpcs:enable
        $fields = Fields::definitions(PostTypes::UNIT);
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $input) || !isset($fields[$key])) {
                continue;
            }
            if ($key === 'bexp_status' && Accessories::owner($post_id)) {
                continue; // an accessory unit takes the status of its main unit
            }
            if (Fields::is_empty($input[$key])) {
                delete_post_meta($post_id, $key);
                continue;
            }
            $value = Fields::sanitize($fields[$key], $input[$key]);
            if ($value === '' || $value === null) {
                delete_post_meta($post_id, $key);
            } else {
                update_post_meta($post_id, $key, $value);
            }
        }
    }

    public function script(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'edit-' . PostTypes::UNIT) {
            return;
        }
        $js = 'assets/admin/quick-edit.js';
        wp_enqueue_script('bexp-quick-edit', BEXP_URL . $js, array('inline-edit-post'), (string) filemtime(BEXP_DIR . $js), true);
    }
}
