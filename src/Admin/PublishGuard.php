<?php

namespace Bexp\Admin;

use Bexp\Hierarchy;
use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Publishing an estate / building / floor needs a confirmation that the data is ready.
 *
 * Why: a draft hides the item and everything below it (Hierarchy::is_live()); publishing makes all of it public at once.
 * - the edit screen: a checkbox “I confirm the data is ready” in the Publish box + a window (assets/admin/publish-confirm.js)
 *   that lists what becomes public and what looks unfinished (no images, no outlines),
 * - the server: a request from the admin screens (edit form, Quick Edit, bulk edit) that would publish a draft WITHOUT the
 *   confirmation saves it as a draft instead – so nothing goes live by a slip, a bulk action or a script that skips the window.
 * Programmatic creation (wizard, import, WP-CLI, REST) is not touched.
 */
final class PublishGuard
{
    const FIELD  = 'bexp_publish_confirm';
    const NOTICE = 'bexp_publish_blocked';

    public function hooks(): void
    {
        add_filter('wp_insert_post_data', array($this, 'guard'), 20, 2);
        add_action('post_submitbox_misc_actions', array($this, 'box'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
        add_action('admin_notices', array($this, 'notice'));
    }

    private static function guarded(string $post_type): bool
    {
        return in_array($post_type, Hierarchy::CONTAINERS, true);
    }

    /** A request from an admin screen where a person publishes (edit form, Quick Edit, bulk edit). */
    private static function from_screen(): bool
    {
        // phpcs:disable WordPress.Security.NonceVerification -- only recognizes the kind of request; WordPress checks the nonce of these actions itself
        if (!is_admin()) {
            return false;
        }
        $action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        return in_array($action, array('editpost', 'inline-save'), true) || isset($_REQUEST['bulk_edit']);
        // phpcs:enable
    }

    /**
     * A draft / pending / new item would be published without the confirmation → keep it as it was.
     */
    public function guard(array $data, array $postarr): array
    {
        if (!self::guarded((string) $data['post_type']) || $data['post_status'] !== 'publish' || !self::from_screen()) {
            return $data;
        }
        $id   = (int) ($postarr['ID'] ?? 0);
        $prev = $id ? (string) get_post_status($id) : '';
        if ($prev === 'publish') {
            return $data; // an update of a published item
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the edit form is verified by WordPress (check_admin_referer) before this
        $confirmed = isset($_POST[self::FIELD]) && sanitize_text_field(wp_unslash($_POST[self::FIELD])) === '1' && isset($_POST['action']) && sanitize_key(wp_unslash($_POST['action'])) === 'editpost';
        if ($confirmed) {
            return $data;
        }
        $data['post_status'] = $prev === 'pending' ? 'pending' : 'draft';
        set_transient(self::NOTICE . get_current_user_id(), (string) $data['post_title'], 5 * MINUTE_IN_SECONDS);
        return $data;
    }

    public function notice(): void
    {
        $key   = self::NOTICE . get_current_user_id();
        $title = get_transient($key);
        if ($title === false) {
            return;
        }
        delete_transient($key);
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(sprintf(
            /* translators: %s: name of the estate / building / floor */
            __('“%s” was not published: publishing needs a confirmation that the data is ready. Open it, tick the confirmation and publish it there.', 'building-explorer'),
            $title !== '' ? $title : __('(no title)', 'building-explorer')
        )) . '</p></div>';
    }

    /** Publish box: the confirmation tick (visible only while the item is not published) + where it is visible. */
    public function box(): void
    {
        $post = get_post();
        if (!$post || !self::guarded($post->post_type)) {
            return;
        }
        $above_hidden = $post->post_parent && !Hierarchy::is_live((int) $post->post_parent);
        if ($post->post_status === 'publish') {
            if ($above_hidden) {
                echo '<div class="misc-pub-section bexp-publish-note">' . esc_html__('Published, but hidden on the site: an item above it is not published.', 'building-explorer') . '</div>';
            }
            return;
        }
        ?>
        <div class="misc-pub-section bexp-publish-confirm">
            <p class="bexp-publish-confirm__lead"><span class="dashicons dashicons-hidden" aria-hidden="true"></span> <?php echo esc_html__('Not on the site (draft) – nobody sees it until you publish it.', 'building-explorer'); ?></p>
            <label>
                <input type="checkbox" name="<?php echo esc_attr(self::FIELD); ?>" value="1">
                <?php echo esc_html__('I confirm the data is ready to be public', 'building-explorer'); ?>
            </label>
        </div>
        <?php
    }

    /** What the window shows: what becomes public and what looks unfinished (state saved in the database). */
    private static function window_data(\WP_Post $post): array
    {
        $counts = Hierarchy::descendant_counts($post->ID);
        $has    = function (int $id, string $key): bool {
            $value = (string) get_post_meta($id, $key, true);
            return $value !== '' && $value !== '0';
        };
        $below = array();
        if (!empty($counts[PostTypes::BUILDING])) {
            /* translators: %d: number of buildings */
            $below[] = sprintf(_n('%d building', '%d buildings', $counts[PostTypes::BUILDING], 'building-explorer'), $counts[PostTypes::BUILDING]);
        }
        if (!empty($counts[PostTypes::FLOOR])) {
            /* translators: %d: number of floors */
            $below[] = sprintf(_n('%d floor', '%d floors', $counts[PostTypes::FLOOR], 'building-explorer'), $counts[PostTypes::FLOOR]);
        }
        if (!empty($counts[PostTypes::UNIT])) {
            /* translators: %d: number of units */
            $below[] = sprintf(_n('%d unit', '%d units', $counts[PostTypes::UNIT], 'building-explorer'), $counts[PostTypes::UNIT]);
        }

        $warnings = array();
        $kids     = Hierarchy::children($post->ID, array('post_status' => Hierarchy::LIVE));
        if ($post->post_type === PostTypes::ESTATE) {
            if (!$has($post->ID, 'bexp_plan_image')) {
                $warnings[] = __('The aerial view is not added.', 'building-explorer');
            }
            $without = count(array_filter($kids, function ($k) use ($has) { return $k->post_type === PostTypes::BUILDING && !$has($k->ID, 'bexp_polygon'); }));
            if ($without) {
                /* translators: %d: number of buildings */
                $warnings[] = sprintf(_n('%d building has no outline on the aerial view.', '%d buildings have no outline on the aerial view.', $without, 'building-explorer'), $without);
            }
        } elseif ($post->post_type === PostTypes::BUILDING) {
            if (!$has($post->ID, 'bexp_plan_image')) {
                $warnings[] = __('The elevation view is not added.', 'building-explorer');
            }
            if ($post->post_parent && !$has($post->ID, 'bexp_polygon')) {
                $warnings[] = __('The building has no outline on the aerial view of the estate.', 'building-explorer');
            }
            $without = count(array_filter($kids, function ($k) use ($has) { return $k->post_type === PostTypes::FLOOR && !$has($k->ID, 'bexp_polygon'); }));
            if ($without) {
                /* translators: %d: number of floors */
                $warnings[] = sprintf(_n('%d floor has no outline on the elevation.', '%d floors have no outline on the elevation.', $without, 'building-explorer'), $without);
            }
        } else {
            if (!$has($post->ID, 'bexp_plan_image')) {
                $warnings[] = __('The floor plan is not added.', 'building-explorer');
            }
            $units   = array_filter($kids, function ($k) { return $k->post_type === PostTypes::UNIT; });
            $without = count(array_filter($units, function ($k) use ($has) { return !$has($k->ID, 'bexp_polygon'); }));
            if (!$units) {
                $warnings[] = __('The floor has no units yet.', 'building-explorer');
            } elseif ($without) {
                /* translators: %d: number of units */
                $warnings[] = sprintf(_n('%d unit has no outline on the floor plan.', '%d units have no outline on the floor plan.', $without, 'building-explorer'), $without);
            }
        }

        $hidden_by = '';
        if ($post->post_parent && !Hierarchy::is_live((int) $post->post_parent)) {
            foreach (array_reverse(Hierarchy::ancestors($post->ID)) as $above) {
                if ($above->post_status !== 'publish') {
                    $hidden_by = get_the_title($above);
                }
            }
        }
        return array('below' => $below, 'warnings' => $warnings, 'hiddenBy' => $hidden_by);
    }

    public function enqueue(): void
    {
        $screen = get_current_screen();
        $post   = $screen && $screen->base === 'post' ? get_post() : null;
        if (!$post || !self::guarded($post->post_type) || $post->post_status === 'publish') {
            return;
        }
        $js = 'assets/admin/publish-confirm.js';
        wp_enqueue_script('bexp-publish-confirm', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        $data = self::window_data($post);
        wp_localize_script('bexp-publish-confirm', 'bexpPublish', array(
            'field'    => self::FIELD,
            'below'    => $data['below'],
            'warnings' => $data['warnings'],
            'hiddenBy' => $data['hiddenBy'],
            't'        => array(
                'title'    => __('Publish this item?', 'building-explorer'),
                'lead'     => __('After publishing, it becomes visible to everyone on the site.', 'building-explorer'),
                /* translators: %s: list like “2 floors, 12 units” */
                'includes' => __('Together with what is below it: %s (the items that are published themselves).', 'building-explorer'),
                /* translators: %s: name of the item above that is not published */
                'hidden'   => __('It will stay hidden anyway – “%s” above it is not published yet.', 'building-explorer'),
                'warnings' => __('Check before you publish – this looks unfinished:', 'building-explorer'),
                'confirm'  => __('I confirm the data is ready to be public', 'building-explorer'),
                'publish'  => __('Publish', 'building-explorer'),
                'cancel'   => __('Keep as draft', 'building-explorer'),
            ),
        ));
    }
}
