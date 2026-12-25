<?php

namespace Bexp\Admin;

use Bexp\PostTypes;
use Bexp\UnitTypes;

defined('ABSPATH') || exit;

/**
 * "Add several units": a floor, a name pattern (A.1. + 1…8) and a type – the units are created at once. A separate screen
 * with its own form (the floor edit screen is already one form). Afterwards the units list opens (user 2026-12-11 – the floor
 * edit screen was confusing) with a notice and a link to outline the new units on the floor plan.
 */
final class BulkUnits
{
    const PAGE = 'bexp-bulk-units';
    const ACTION = 'bexp_bulk_units';
    const MAX = 50;

    public function hooks(): void
    {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_post_' . self::ACTION, array($this, 'handle'));
        add_action('admin_notices', array($this, 'notice'));
    }

    public static function url(int $floor_id): string
    {
        return add_query_arg(array('page' => self::PAGE, 'floor' => $floor_id), admin_url('admin.php'));
    }

    public static function can(int $floor_id): bool
    {
        return get_post_type($floor_id) === PostTypes::FLOOR
            && current_user_can('edit_post', $floor_id)
            && current_user_can(get_post_type_object(PostTypes::UNIT)->cap->create_posts);
    }

    public function menu(): void
    {
        // Not in the menu – opened from the floor and from the "To do" card.
        $hook = add_submenu_page('', __('Add several units', 'building-explorer'), __('Add several units', 'building-explorer'), get_post_type_object(PostTypes::UNIT)->cap->create_posts, self::PAGE, array($this, 'render'));
        // A page outside the menu has no title of its own: the browser tab was empty (and admin-header.php passed null
        // to strip_tags – a PHP notice). Set it before the header is printed.
        if ($hook) {
            add_action('load-' . $hook, function () {
                $GLOBALS['title'] = __('Add several units', 'building-explorer');
            });
        }
    }

    /** Names "prefix + number"; leading zeros of the first number are kept (01 → 01, 02…). */
    public static function names(string $prefix, string $first, int $count): array
    {
        $first = preg_match('/^\d{1,6}$/', $first) ? $first : '1';
        $names = array();
        for ($i = 0; $i < max(0, min(self::MAX, $count)); $i++) {
            $names[] = $prefix . str_pad((string) ((int) $first + $i), strlen($first), '0', STR_PAD_LEFT);
        }
        return $names;
    }

    /**
     * Creates the units; a name already used on this floor is skipped.
     *
     * @return array{created: int, skipped: int}
     */
    public static function create(int $floor_id, array $names, string $type, bool $publish): array
    {
        $taken = array();
        foreach (get_posts(array('post_type' => PostTypes::UNIT, 'post_parent' => $floor_id, 'post_status' => array('publish', 'draft', 'pending', 'private', 'future'), 'numberposts' => -1)) as $unit) {
            $taken[mb_strtolower($unit->post_title)] = true;
        }
        $type    = array_key_exists($type, UnitTypes::options()) ? $type : UnitTypes::DEFAULT;
        $publish = $publish && current_user_can(get_post_type_object(PostTypes::UNIT)->cap->publish_posts);
        $order   = count($taken);
        $result  = array('created' => 0, 'skipped' => 0);
        foreach ($names as $name) {
            if (isset($taken[mb_strtolower($name)])) {
                $result['skipped']++;
                continue;
            }
            $id = wp_insert_post(wp_slash(array(
                'post_type'   => PostTypes::UNIT,
                'post_title'  => $name,
                'post_status' => $publish ? 'publish' : 'draft',
                'post_parent' => $floor_id,
                'menu_order'  => $order++,
            )), true);
            if (is_wp_error($id) || !$id) {
                continue;
            }
            update_post_meta($id, 'bexp_number', wp_slash($name));
            update_post_meta($id, 'bexp_unit_type', $type);
            update_post_meta($id, 'bexp_status', \Bexp\Statuses::DEFAULT); // like a unit saved in its form
            $result['created']++;
        }
        return $result;
    }

    public function handle(): void
    {
        $floor = isset($_POST['floor']) ? absint($_POST['floor']) : 0;
        check_admin_referer(self::ACTION . '_' . $floor);
        if (!self::can($floor)) {
            wp_die(esc_html__('Sorry, you are not allowed to do that.', 'building-explorer'), 403);
        }
        $text   = function (string $key) {
            return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
        };
        $names  = self::names($text('prefix'), $text('first'), (int) $text('count'));
        $result = self::create($floor, $names, $text('type'), $text('publish') === '1');
        wp_safe_redirect(add_query_arg(array('post_type' => PostTypes::UNIT, 'bexp_added' => $result['created'], 'bexp_skipped' => $result['skipped'], 'bexp_floor' => $floor), admin_url('edit.php')));
        exit;
    }

    public function notice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
        if (!isset($_GET['bexp_added'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
        $added = absint($_GET['bexp_added']);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- message only
        $skipped = isset($_GET['bexp_skipped']) ? absint($_GET['bexp_skipped']) : 0;
        /* translators: %d: number of units */
        $text = sprintf(__('Units added: %d. Now draw their outlines and fill in the data.', 'building-explorer'), $added);
        if ($skipped) {
            /* translators: %d: number of names */
            $text .= ' ' . sprintf(__('Skipped (the name already exists on this floor): %d.', 'building-explorer'), $skipped);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- link only
        $floor = isset($_GET['bexp_floor']) ? absint($_GET['bexp_floor']) : 0;
        $link  = '';
        if ($added && get_post_type($floor) === PostTypes::FLOOR && current_user_can('edit_post', $floor)) {
            /* translators: %s: storey name */
            $link = ' <a class="button button-small" href="' . esc_url(get_edit_post_link($floor, 'raw') . '#' . OutlineEditor::BOX) . '">' . esc_html(sprintf(__('Outline them on the floor plan of “%s”', 'building-explorer'), get_post_field('post_title', $floor, 'raw'))) . '</a>';
        }
        echo wp_kses('<div class="notice notice-success is-dismissible"><p>' . esc_html($text) . $link . '</p></div>', \Bexp\Html::allowed());
    }

    public function render(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only
        $floor = isset($_GET['floor']) ? absint($_GET['floor']) : 0;
        if (!self::can($floor)) {
            echo '<div class="wrap"><p>' . esc_html__('Choose a floor first.', 'building-explorer') . '</p></div>';
            return;
        }
        $building = (int) wp_get_post_parent_id($floor);
        $where    = ($building ? get_post_field('post_title', $building, 'raw') . ' › ' : '') . get_post_field('post_title', $floor, 'raw');
        $js = 'assets/admin/bulk-units.js';
        wp_enqueue_script('bexp-bulk-units', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Add several units', 'building-explorer'); ?></h1>
            <p><strong><?php echo esc_html($where); ?></strong></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-bexp-bulk>
                <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
                <input type="hidden" name="floor" value="<?php echo (int) $floor; ?>">
                <?php wp_nonce_field(self::ACTION . '_' . $floor); ?>
                <table class="form-table" role="presentation">
                    <tr><th><label for="bexp-prefix"><?php echo esc_html__('Beginning of the name', 'building-explorer'); ?></label></th>
                        <td><input type="text" id="bexp-prefix" name="prefix" class="regular-text" value="A" maxlength="40"></td></tr>
                    <tr><th><label for="bexp-first"><?php echo esc_html__('First number', 'building-explorer'); ?></label></th>
                        <td><input type="text" id="bexp-first" name="first" class="small-text" value="1" inputmode="numeric" pattern="\d{1,6}" required></td></tr>
                    <tr><th><label for="bexp-count"><?php echo esc_html__('How many units', 'building-explorer'); ?></label></th>
                        <td><input type="number" id="bexp-count" name="count" class="small-text" value="8" min="1" max="<?php echo (int) self::MAX; ?>" required></td></tr>
                    <tr><th><label for="bexp-type"><?php echo esc_html__('Unit type', 'building-explorer'); ?></label></th>
                        <td><select id="bexp-type" name="type">
                            <?php foreach (UnitTypes::options() as $value => $label) : ?>
                                <option value="<?php echo esc_attr($value); ?>" <?php selected($value, UnitTypes::DEFAULT); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select></td></tr>
                    <tr><th><?php echo esc_html__('Visibility', 'building-explorer'); ?></th>
                        <td><label><input type="checkbox" name="publish" value="1"> <?php echo esc_html__('Publish right away', 'building-explorer'); ?></label>
                            <p class="description"><?php echo esc_html__('Otherwise the units are drafts, not visible on the site. Publish them in the units list (bulk actions) when the data is ready.', 'building-explorer'); ?></p></td></tr>
                </table>
                <p><?php echo esc_html__('Will be created:', 'building-explorer'); ?> <strong data-bexp-bulk-names><?php echo esc_html(implode(', ', self::names('A', '1', 8))); ?></strong></p>
                <?php submit_button(__('Add units', 'building-explorer')); ?>
            </form>
        </div>
        <?php
    }
}
