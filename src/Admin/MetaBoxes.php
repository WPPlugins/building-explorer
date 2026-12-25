<?php

namespace Bexp\Admin;

use Bexp\Accessories;
use Bexp\Availability;
use Bexp\Fields;
use Bexp\Format;
use Bexp\Hierarchy;
use Bexp\Levels;
use Bexp\Outlines;
use Bexp\PostTypes;
use Bexp\PriceHistory;
use Bexp\Statuses;
use Bexp\UnitData;

defined('ABSPATH') || exit;

/**
 * Edit screens of estates, buildings, floors, units, standards and sellers.
 *
 * - Top of the screen: render_type() (type badge + path above the title, edit_form_top; on a floor also the
 *   "Add several units" button), render_ready() / ready_steps() (unit readiness bar).
 * - Boxes: register() → render_location() (parent), render_group() for the Fields groups (layout() = parts
 *   [heading, keys, more]; render_part(), render_field() per field type), render_storeys() / render_level_select()
 *   (building storeys, floor level), render_media() / media_item(), render_availability(), render_price_history()
 *   (+ ajax_history(): manual entries, admin.js initHistoryForm()), render_outline_status().
 * - render_availability(): a bar in the status colours + legend (available first, bold) + total; empty: drafts count or
 *   "Add several units" (floor).
 * - render_outline_status(): where the item is drawn + "Draw the outline" / "First add …"; for a unit only when drawn
 *   (a missing outline is in the readiness bar).
 * - render_storeys(): each floor = name (storey in grey only when different), units count, outline ✓ or a red
 *   "no outline" leading to the building's plan with the floor selected.
 * - title_placeholder(): "Name of the building, e.g. Building A" instead of "Add title" (enter_title_here).
 * - A unit has no WP editor: its description is the bexp_content field (content_from_field() on wp_insert_post_data).
 * - Finish option: render_standard_ai() under the editor (edit_form_after_editor) – "Ask AI" for its description.
 * - save(): nonce once per request (nonce_once()), Fields::sanitize() for every field, external_id_notice().
 * - messages() / bulk_messages(): own notices after saving; published_message() says whether it is really on the site
 *   (or which item above is a draft; a standard / salesperson – whether assigned anywhere) + link to the unit page.
 * - Fields hidden for a unit type: UnitTypes::hidden_fields(); JS: admin.js syncParts(), initPromoFields(),
 *   initPriceM2() (render_price_m2() recalculated while price / area are typed).
 */
final class MetaBoxes
{
    public function hooks(): void
    {
        add_action('add_meta_boxes', array($this, 'register'), 10, 2);
        add_action('admin_notices', array($this, 'external_id_notice'));
        add_action('edit_form_top', array($this, 'render_type'));
        add_filter('enter_title_here', array($this, 'title_placeholder'), 10, 2);
        add_action('edit_form_after_title', array($this, 'render_ready'));
        add_action('edit_form_after_editor', array($this, 'render_standard_ai'));
        add_filter('wp_insert_post_data', array($this, 'content_from_field'), 10, 2);
        add_action('wp_ajax_bexp_history_add', array($this, 'ajax_history'));
        add_action('wp_ajax_bexp_history_delete', array($this, 'ajax_history'));
        foreach (PostTypes::with_fields() as $post_type) {
            add_action('save_post_' . $post_type, array($this, 'save'), 10, 2);
        }
        add_filter('post_updated_messages', array($this, 'messages'));
        add_filter('bulk_post_updated_messages', array($this, 'bulk_messages'), 10, 2);
        add_action('page_attributes_misc_attributes', array($this, 'order_hint'));
    }

    /** WordPress's "Attributes › Order" box of a salesperson / finish standard: what the number does (walkthrough 2026-12-11). */
    public function order_hint($post): void
    {
        if (!$post instanceof \WP_Post || !in_array($post->post_type, array(PostTypes::SELLER, PostTypes::STANDARD), true)) {
            return;
        }
        $text = $post->post_type === PostTypes::SELLER
            ? __('The order of the salespeople in the unit card – a lower number comes first (e.g. 1, 2, 3). The same numbers – alphabetically.', 'building-explorer')
            : __('The order of the finish standards in the unit card – a lower number comes first (e.g. 1, 2, 3). The same numbers – alphabetically.', 'building-explorer');
        echo '<p class="description">' . esc_html($text) . '</p>';
    }

    /**
     * Messages after saving an estate / building / floor / unit / standard / salesperson – instead of WordPress's
     * "Post published" / "Post updated" (about "posts", with a link to a page those types do not have). A unit gets
     * a link to its page once it is published.
     */
    public function messages(array $messages): array
    {
        $post = get_post();
        foreach (PostTypes::with_fields() as $type) {
            $view = '';
            if ($post && $type === PostTypes::UNIT && $post->post_type === $type && $post->post_status === 'publish') {
                $view = ' <a href="' . esc_url((string) get_permalink($post)) . '" target="_blank">' . esc_html__('View the unit page', 'building-explorer') . '</a>';
            }
            $saved = esc_html__('Changes saved.', 'building-explorer');
            $messages[$type] = array(
                0  => '',
                1  => $saved . $view,
                2  => $saved,
                3  => $saved,
                4  => $saved . $view,
                5  => esc_html__('Restored from an earlier version.', 'building-explorer'),
                6  => esc_html($post && $post->post_type === $type ? self::published_message($post) : __('Published – it is on the site.', 'building-explorer')) . $view,
                7  => $saved,
                8  => esc_html__('Sent for review – not on the site yet.', 'building-explorer'),
                9  => esc_html__('Scheduled – it goes on the site at the set time.', 'building-explorer'),
                10 => esc_html__('Draft saved – not on the site yet.', 'building-explorer'),
            );
        }
        return $messages;
    }

    /**
     * "Published" said exactly (user 2026-12-09 – it was "on the site (when everything above it is published too)" and
     * "on the site" for a finish standard that was not assigned anywhere):
     * estate / building / floor / unit – on the site, or which item above it is still a draft;
     * finish standard / salesperson – on the site only once assigned to an estate, building or unit.
     */
    public static function published_message(\WP_Post $post): string
    {
        if (in_array($post->post_type, array(PostTypes::STANDARD, PostTypes::SELLER), true)) {
            $meta = $post->post_type === PostTypes::STANDARD ? 'bexp_standards' : 'bexp_sellers';
            foreach (get_posts(array('post_type' => array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::UNIT), 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => $meta, 'no_found_rows' => true)) as $id) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once, after publishing
                if (in_array($post->ID, array_map('absint', (array) get_post_meta($id, $meta, true)), true)) {
                    return __('Published – it is on the site.', 'building-explorer');
                }
            }
            return $post->post_type === PostTypes::STANDARD
                ? __('Published. Assign it to a building or a unit to show it on the site.', 'building-explorer')
                : __('Published. Assign the salesperson to an estate, a building or a unit to show them on the site.', 'building-explorer');
        }
        $above = (int) $post->post_parent;
        $guard = 0;
        while ($above && $guard++ < 6) {
            if (get_post_status($above) !== 'publish') {
                /* translators: %s: name of the estate / building / floor above */
                return sprintf(__('Published, but not on the site yet: “%s” above it is not published.', 'building-explorer'), get_post_field('post_title', $above, 'raw'));
            }
            $above = (int) get_post_field('post_parent', $above);
        }
        return __('Published – it is on the site.', 'building-explorer');
    }

    public function bulk_messages(array $messages, array $counts): array
    {
        foreach (PostTypes::with_fields() as $type) {
            /* translators: %s: number of items */
            $messages[$type] = array(
                'updated'   => /* translators: %s: number of items */ _n('%s item updated.', '%s items updated.', $counts['updated'], 'building-explorer'),
                'locked'    => /* translators: %s: number of items */ _n('%s item not updated – someone is editing it.', '%s items not updated – someone is editing them.', $counts['locked'], 'building-explorer'),
                'deleted'   => /* translators: %s: number of items */ _n('%s item permanently deleted.', '%s items permanently deleted.', $counts['deleted'], 'building-explorer'),
                'trashed'   => /* translators: %s: number of items */ _n('%s item moved to the Trash.', '%s items moved to the Trash.', $counts['trashed'], 'building-explorer'),
                'untrashed' => /* translators: %s: number of items */ _n('%s item restored from the Trash.', '%s items restored from the Trash.', $counts['untrashed'], 'building-explorer'),
            );
        }
        return $messages;
    }

    /**
     * Edit screens of the plugin types, above the title: what is being edited (icon + type) and where it is
     * (estate › building › floor, links to their edit screens).
     */
    public function render_type(\WP_Post $post): void
    {
        $icons = array(
            PostTypes::ESTATE   => 'admin-multisite',
            PostTypes::BUILDING => 'building',
            PostTypes::FLOOR    => 'editor-table',
            PostTypes::UNIT     => 'admin-home',
            PostTypes::STANDARD => 'awards',
            PostTypes::SELLER   => 'businessperson',
        );
        $object = get_post_type_object($post->post_type);
        if (!isset($icons[$post->post_type]) || !$object) {
            return;
        }
        $path   = array();
        $parent = $post->post_parent;
        for ($i = 0; $parent && $i < 4; $i++) { // estate › building › floor at most
            $above = get_post($parent);
            if (!$above || !in_array($above->post_type, PostTypes::all(), true)) {
                break;
            }
            $title = get_the_title($above) !== '' ? get_the_title($above) : __('(no title)', 'building-explorer');
            $link  = current_user_can('edit_post', $above->ID) ? (string) get_edit_post_link($above->ID) : '';
            array_unshift($path, $link !== '' ? '<a href="' . esc_url($link) . '">' . esc_html($title) . '</a>' : esc_html($title));
            $parent = $above->post_parent;
        }
        ?>
        <div class="bexp-typebar">
            <span class="bexp-typebar__type"><span class="dashicons dashicons-<?php echo esc_attr($icons[$post->post_type]); ?>" aria-hidden="true"></span><?php echo esc_html($object->labels->singular_name); ?></span>
            <?php if ($path) : ?>
                <span class="bexp-typebar__path"><?php echo wp_kses(implode(' <span aria-hidden="true">›</span> ', $path), \Bexp\Html::allowed()); ?></span>
            <?php endif; ?>
            <?php if ($post->post_status !== 'auto-draft' && BulkUnits::can($post->ID)) : // floor: actions on its units (moved out of the plan box, where it did not belong) ?>
                <span class="bexp-typebar__actions"><a class="button" href="<?php echo esc_url(BulkUnits::url($post->ID)); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php echo esc_html__('Add several units', 'building-explorer'); ?></a></span>
            <?php endif; ?>
        </div>
        <?php
    }

    /** What a unit needs to be on the plan, with the state of each step (render_ready(), tests). */
    public static function ready_steps(\WP_Post $post): array
    {
        $parent    = $post->post_parent ? get_post($post->post_parent) : null;
        $placed    = $parent && in_array($parent->post_type, array(PostTypes::FLOOR, PostTypes::BUILDING), true);
        $has_image = $placed && (bool) get_post_meta($parent->ID, 'bexp_plan_image', true);
        $outline   = array(
            'key'      => 'outline',
            'label'    => __('Outline on the floor plan', 'building-explorer'),
            'done'     => Outlines::has_outline($post->ID),
            // garages and storage rooms do not have to be on the plan (they are found through the list and the main unit)
            'optional' => \Bexp\UnitTypes::is_accessory($post->ID),
            'url'      => '',
            'flash'    => '',
            'button'   => '',
        );
        if ($placed && current_user_can('edit_post', $parent->ID)) {
            $outline['url']    = $has_image ? Setup::fix_url($parent->ID, 'outlines', $post->ID) : Setup::fix_url($parent->ID, 'media');
            $outline['button'] = $has_image ? __('Draw', 'building-explorer') : __('Add the floor plan', 'building-explorer');
        }
        return array(
            array('key' => 'placed', 'label' => __('Assigned to a floor', 'building-explorer'), 'done' => $placed, 'optional' => false, 'url' => '#bexp_location', 'flash' => 'location', 'button' => __('Choose', 'building-explorer')),
            $outline,
            array('key' => 'published', 'label' => __('Published', 'building-explorer'), 'done' => $post->post_status === 'publish', 'optional' => false, 'url' => '#submitdiv', 'flash' => 'publish', 'button' => __('Publish', 'building-explorer')),
        );
    }

    /**
     * Unit edit, under the title: is the unit ready to be on the plan – assigned, outlined, published. Missing = "MISSING"
     * and a button that goes to the place and highlights it (Setup::flash). All done – one short green line.
     */
    public function render_ready(\WP_Post $post): void
    {
        if ($post->post_type !== PostTypes::UNIT) {
            return;
        }
        $steps   = self::ready_steps($post);
        $missing = array_filter($steps, function ($step) { return !$step['done'] && !$step['optional']; });
        if (!$missing) {
            echo '<p class="bexp-ready is-ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>' . esc_html__('The unit is ready – it is shown on the plan.', 'building-explorer') . '</p>';
            return;
        }
        ?>
        <div class="bexp-ready">
            <p class="bexp-ready__title"><?php echo esc_html__('For the unit to be shown on the plan:', 'building-explorer'); ?></p>
            <ul class="bexp-ready__list">
                <?php foreach ($steps as $step) : ?>
                    <?php $state = $step['done'] ? 'is-done' : ($step['optional'] ? 'is-optional' : 'is-missing'); ?>
                    <li class="bexp-ready__item <?php echo esc_attr($state); ?>">
                        <span class="bexp-ready__dot" aria-hidden="true"></span>
                        <span class="bexp-ready__label"><?php echo esc_html($step['label']); ?></span>
                        <?php if ($step['done']) : ?>
                            <span class="screen-reader-text"><?php echo esc_html__('Done', 'building-explorer'); ?></span>
                        <?php elseif ($step['optional']) : ?>
                            <span class="bexp-ready__opt"><?php echo esc_html__('optional', 'building-explorer'); ?></span>
                        <?php else : ?>
                            <span class="bexp-ready__missing"><?php echo esc_html(_x('Missing', 'state of a setup step', 'building-explorer')); ?></span>
                        <?php endif; ?>
                        <?php if (!$step['done'] && $step['url'] !== '') : ?>
                            <a class="button button-small" href="<?php echo esc_url($step['url']); ?>"<?php echo $step['flash'] !== '' ? ' data-bexp-flash="' . esc_attr($step['flash']) . '"' : ''; ?>><?php echo esc_html($step['button']); ?></a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /** The title field says what to write (instead of "Add title"). */
    public function title_placeholder(string $text, \WP_Post $post): string
    {
        $hints = array(
            PostTypes::ESTATE   => __('Name of the estate, e.g. Green Hill', 'building-explorer'),
            PostTypes::BUILDING => __('Name of the building, e.g. Building A', 'building-explorer'),
            PostTypes::FLOOR    => __('Name of the floor, e.g. Floor 1', 'building-explorer'),
            PostTypes::UNIT     => __('Name of the unit, e.g. A.1.05', 'building-explorer'),
            PostTypes::SELLER   => __('Full name, e.g. Anna Smith', 'building-explorer'),
            PostTypes::STANDARD => __('Name of the finish option, e.g. Turnkey', 'building-explorer'),
        );
        return $hints[$post->post_type] ?? $text;
    }

    public function register(string $post_type, $post): void
    {
        if (!in_array($post_type, PostTypes::with_fields(), true)) {
            return;
        }

        $fields = Fields::definitions($post_type);

        if (PostTypes::parent_types($post_type)) {
            add_meta_box('bexp_location', __('Location', 'building-explorer'), array($this, 'render_location'), $post_type, 'side', 'high');
        }
        if ($this->group($fields, 'details')) {
            add_meta_box('bexp_details', __('Details', 'building-explorer'), array($this, 'render_group'), $post_type, 'normal', 'high', array('group' => 'details'));
        }
        if ($this->group($fields, 'media')) {
            add_meta_box('bexp_media', $post_type === PostTypes::STANDARD ? __('Files & gallery', 'building-explorer') : __('Plans & media', 'building-explorer'), array($this, 'render_group'), $post_type, 'normal', 'default', array('group' => 'media'));
        }
        if (in_array($post_type, array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR), true)) {
            add_meta_box('bexp_availability', __('Availability', 'building-explorer'), array($this, 'render_availability'), $post_type, 'side', 'default');
        }
        if ($post_type === PostTypes::UNIT) {
            add_meta_box('bexp_price_history', __('Price history', 'building-explorer'), array($this, 'render_price_history'), $post_type, 'normal', 'low');
        }
    }

    private function group(array $fields, string $group): array
    {
        return array_filter($fields, function ($field) use ($group) {
            return $field['group'] === $group;
        });
    }

    public function render_location(\WP_Post $post): void
    {
        $this->nonce_once();
        $groups   = Hierarchy::parent_options($post->post_type, $post->ID);
        $required = $post->post_type === PostTypes::FLOOR || $post->post_type === PostTypes::UNIT;
        $current  = Hierarchy::current_parent($post);
        ?>
        <p class="bexp-parent-row">
            <label for="bexp_parent" class="screen-reader-text"><?php echo esc_html__('Parent', 'building-explorer'); ?></label>
            <select name="<?php echo esc_attr(Hierarchy::FIELD); ?>" id="bexp_parent" class="widefat">
                <option value="0"><?php echo $required ? esc_html__('— select —', 'building-explorer') : esc_html__('— none —', 'building-explorer'); ?></option>
                <?php foreach ($groups as $group => $options) : ?>
                    <optgroup label="<?php echo esc_attr($group); ?>">
                        <?php foreach ($options as $id => $label) : ?>
                            <?php
                            // Unit: a building with floors is unavailable – a storey must be chosen (the current assignment stays visible).
                            $blocked = $post->post_type === PostTypes::UNIT && !Levels::unit_parent_allowed((int) $id);
                            ?>
                            <option value="<?php echo (int) $id; ?>" <?php selected($current, $id); ?> <?php disabled($blocked && $current !== (int) $id); ?>><?php echo esc_html($label . ($blocked ? ' – ' . __('select a floor', 'building-explorer') : '')); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <?php /* Button next to the select: opens the selected parent (floor / building / estate) in a new tab. */ ?>
            <a class="button bexp-parent-open" href="<?php echo esc_url($current ? (string) get_edit_post_link($current, 'raw') : ''); ?>" target="_blank" rel="noopener" data-url="<?php echo esc_url(admin_url('post.php?action=edit&post=')); ?>" title="<?php echo esc_attr__('Open in a new tab', 'building-explorer'); ?>" aria-label="<?php echo esc_attr__('Open in a new tab', 'building-explorer'); ?>"<?php echo $current ? '' : ' hidden'; ?>>
                <span class="dashicons dashicons-external" aria-hidden="true"></span>
            </a>
        </p>
        <?php if ($post->post_type === PostTypes::UNIT) : ?>
            <p class="description"><?php echo esc_html__('Select a floor (level) – also for outdoor parking spaces, e.g. the ground floor. A building directly only when it has no floors (e.g. houses).', 'building-explorer'); ?></p>
            <?php if ($current && !Levels::unit_parent_allowed($current)) : ?>
                <p class="bexp-warning"><?php echo esc_html__('This building has floors – the unit is shown at the same level as the floors. Assign it to a floor (level).', 'building-explorer'); ?></p>
            <?php endif; ?>
        <?php elseif ($post->post_type === PostTypes::BUILDING) : ?>
            <p class="description"><?php echo esc_html__('Optional – only when the investment has several buildings.', 'building-explorer'); ?></p>
        <?php endif; ?>
        <?php if ($required && !$post->post_parent && $post->post_status !== 'auto-draft') : ?>
            <p class="bexp-warning"><?php echo esc_html__('Not assigned – it will not appear on any plan.', 'building-explorer'); ?></p>
        <?php endif; ?>
        <?php $this->render_outline_status($post); ?>
        <?php
    }

    /**
     * Stan obrysu elementu + link do edytora na planie rodzica.
     */
    private function render_outline_status(\WP_Post $post): void
    {
        $parent = $post->post_parent ? get_post($post->post_parent) : null;
        if (!$parent || PostTypes::child_type($parent->post_type) === '') {
            return;
        }

        $has_image = (bool) get_post_meta($parent->ID, 'bexp_plan_image', true);
        $drawn     = Outlines::has_outline($post->ID);
        // A unit without an outline: the bar above the title already says so (render_ready()) – not twice.
        if (!$drawn && $post->post_type === PostTypes::UNIT) {
            return;
        }
        $can_edit  = current_user_can('edit_post', $parent->ID);
        // Name the picture the outline is drawn on ("the parent plan" said nothing to people).
        $picture = array(
            PostTypes::ESTATE   => __('the view of the estate', 'building-explorer'),
            PostTypes::BUILDING => __('the picture of the building', 'building-explorer'),
            PostTypes::FLOOR    => __('the floor plan', 'building-explorer'),
        )[$parent->post_type] ?? __('the plan', 'building-explorer');
        $add = array(
            PostTypes::ESTATE   => __('First add the view of the estate', 'building-explorer'),
            PostTypes::BUILDING => __('First add the picture of the building', 'building-explorer'),
            PostTypes::FLOOR    => __('First add the floor plan', 'building-explorer'),
        )[$parent->post_type] ?? __('First add the picture', 'building-explorer');
        ?>
        <div class="bexp-outline-status<?php echo $drawn ? ' is-drawn' : ' is-missing'; ?>">
            <p>
                <span class="dashicons <?php echo $drawn ? 'dashicons-yes-alt' : 'dashicons-warning'; ?>" aria-hidden="true"></span>
                <?php
                echo esc_html($drawn
                    /* translators: 1: e.g. "the picture of the building", 2: its name */
                    ? sprintf(__('The outline is drawn on %1$s %2$s.', 'building-explorer'), $picture, '„' . get_the_title($parent) . '”')
                    /* translators: 1: e.g. "the picture of the building", 2: its name */
                    : sprintf(__('No outline on %1$s %2$s yet – visitors cannot click it on the plan.', 'building-explorer'), $picture, '„' . get_the_title($parent) . '”'));
                ?>
            </p>
            <?php if ($can_edit && !$has_image) : ?>
                <a class="button button-small" href="<?php echo esc_url(Setup::fix_url($parent->ID, 'media')); ?>"><?php echo esc_html($add); ?> →</a>
            <?php elseif ($can_edit) : ?>
                <a class="button button-small<?php echo $drawn ? '' : ' button-primary'; ?>" href="<?php echo esc_url(Setup::fix_url($parent->ID, 'outlines', $post->ID)); ?>"><?php echo esc_html($drawn ? __('Edit outline', 'building-explorer') : __('Draw the outline', 'building-explorer')); ?> →</a>
            <?php endif; ?>
        </div>
        <?php
    }

    public function render_group(\WP_Post $post, array $box): void
    {
        $this->nonce_once();
        $group  = $box['args']['group'];
        $all    = Fields::definitions($post->post_type);
        $fields = $this->group($all, $group);
        $layout = $this->layout($post->post_type, $group);
        if (!$layout) {
            // No own layout: the fields of the group one below the other.
            $layout = array(array('', array_keys($fields), false));
        }
        // Fields of the group the layout does not name – at the end of the first part (nothing gets lost).
        $named = array_merge(...array_column($layout, 1));
        $layout[0][1] = array_merge($layout[0][1], array_diff(array_keys($fields), $named));
        $main = array_filter($layout, function ($part) { return !$part[2]; });
        $more = array_filter($layout, function ($part) { return $part[2]; });
        ?>
        <div class="bexp-fields bexp-fields--<?php echo esc_attr($group); ?>">
            <?php foreach ($main as $part) : ?>
                <?php $this->render_part($part, $all, $post); ?>
            <?php endforeach; ?>
            <?php if ($more) : ?>
                <details class="bexp-more bexp-fields__more">
                    <summary><?php echo esc_html__('More options', 'building-explorer'); ?></summary>
                    <?php foreach ($more as $part) : ?>
                        <?php $this->render_part($part, $all, $post); ?>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Parts of a box: [heading ('' = none), field keys (and "@price_m2" / "@storeys"), under "More options"].
     * Unit details: basic data, price and promotion, a commercial unit, extra areas, others, "On the unit card"
     * (description, finish standards, salespeople – always visible: the description matters to visitors); rarely
     * needed fields (ID, net price, plan note) under "More options". Building: the plan lock under "More".
     */
    private function layout(string $post_type, string $group): array
    {
        if ($post_type === PostTypes::UNIT && $group === 'details') {
            return array(
                array(__('Basic data', 'building-explorer'), array('bexp_number', 'bexp_unit_type', 'bexp_status', 'bexp_area', 'bexp_rooms'), false),
                array(__('Price and promotion', 'building-explorer'), array('bexp_price', '@price_m2', 'bexp_price_promo', 'bexp_promo', 'bexp_promo_label', 'bexp_price_lowest'), false),
                array(__('Commercial unit', 'building-explorer'), array('bexp_offer', 'bexp_rent', 'bexp_service_charge', 'bexp_use', 'bexp_ceiling', 'bexp_power', 'bexp_delivery', 'bexp_features'), false),
                array(__('Extra areas', 'building-explorer'), array('bexp_balcony_area', 'bexp_terrace_area', 'bexp_garden_area'), false),
                array(__('Other', 'building-explorer'), array('bexp_exposure', 'bexp_completion'), false),
                array(__('On the unit card', 'building-explorer'), array('@content', 'bexp_standards', 'bexp_sellers'), false),
                array('', array('bexp_external_id', 'bexp_price_net', 'bexp_plan_note'), true),
            );
        }
        if ($post_type === PostTypes::UNIT && $group === 'media') {
            // Finish standards and salespeople are in the details ("On the unit card").
            return array(array('', array('bexp_plan_image', 'bexp_card_pdf', 'bexp_gallery', 'bexp_video_url'), false), array('', array('bexp_standards', 'bexp_sellers'), null));
        }
        if ($post_type === PostTypes::BUILDING && $group === 'details') {
            return array(
                array('', array('bexp_investment_page', 'bexp_floors_above', 'bexp_floors_below', '@storeys', 'bexp_completion', 'bexp_standards', 'bexp_sellers'), false),
                array('', array('bexp_plan_lock', 'bexp_plan_note'), true),
            );
        }
        return array();
    }

    /**
     * Finish option: folded "Ask AI" under the description – a description for clients from the contractor's list of
     * materials (name and extra charge per m² filled in when saved).
     */
    public function render_standard_ai(\WP_Post $post): void
    {
        if ($post->post_type !== PostTypes::STANDARD) {
            return;
        }
        $name  = trim(get_the_title($post));
        $rate  = (float) get_post_meta($post->ID, 'bexp_price_m2', true);
        $name  = $name !== '' ? $name : __('[name of the option]', 'building-explorer');
        $extra = $rate ? Format::price($rate) . '/m²' : __('[extra charge per m², or: included in the price]', 'building-explorer');
        echo '<div class="bexp-standard-ai">';
        AiHint::render(
            sprintf(
                /* translators: 1: name of the finish option, 2: extra charge per m² */
                __('I am a real estate developer. I offer my clients the apartment finish option “%1$s” (extra charge %2$s). This is what it includes according to the contractor: [paste the list of materials and works, e.g. from the contract or a PDF]. Write a description of it for clients on the website: 2 sentences of introduction, then a list of the most important elements grouped by room (floors, bathroom, kitchen, doors, walls), in plain language, without marketing exaggeration. Do not add anything that is not on the list.', 'building-explorer'),
                $name,
                $extra
            ),
            'bexp-standard-ai',
            __('Help me describe this finish option', 'building-explorer'),
            false,
            __('Paste the answer into the description above and save.', 'building-explorer')
        );
        echo '</div>';
    }

    /** Unit description (the entry content – shown in the unit details): a small field instead of the big WordPress editor. */
    private function render_content(\WP_Post $post): void
    {
        ?>
        <div class="bexp-field bexp-field--textarea">
            <label class="bexp-label" for="bexp-content"><?php echo esc_html__('Unit description', 'building-explorer'); ?></label>
            <div class="bexp-control">
                <textarea id="bexp-content" name="bexp_content" rows="5" class="large-text"><?php echo esc_textarea($post->post_content); ?></textarea>
                <p class="description"><?php echo esc_html__('Shown in the unit details under the parameters. Leave empty for none.', 'building-explorer'); ?></p>
                <?php
                // Folded "Ask AI": a description written from the saved data of this unit (the parameters shown on the site,
                // without prices; empty ones left out) – nothing is invented, nothing is sent anywhere by the plugin.
                $params = \Bexp\UnitData::get($post->ID)['params'];
                unset($params[__('Price', 'building-explorer')], $params[__('Price per m²', 'building-explorer')], $params[__('Monthly rent', 'building-explorer')], $params[__('Service charge', 'building-explorer')]);
                $lines = array();
                foreach ($params as $label => $value) {
                    $lines[] = '- ' . $label . ': ' . wp_strip_all_tags((string) $value);
                }
                $data = $lines ? implode("\n", $lines) : __('[write the data: type, rooms, area, floor, exposure, balcony…]', 'building-explorer');
                AiHint::render(
                    __('I am a real estate developer and I sell this unit on my website. Its data:', 'building-explorer') . "\n" . $data . "\n\n"
                    . __('Write a short description of it for the offer page (3–4 sentences, a calm tone, no exaggeration and no exclamation marks): what the strengths of this unit are and who it suits. Do not invent anything that is not in the data. At the end give a second, even shorter version (1 sentence).', 'building-explorer'),
                    'bexp-content-ai', __('Help me write the description of this unit', 'building-explorer'));
                ?>
            </div>
        </div>
        <?php
    }

    /** Saves the unit description field (render_content()) as the entry content – with the details form only (its nonce). */
    public function content_from_field(array $data, array $postarr): array
    {
        if (($data['post_type'] ?? '') !== PostTypes::UNIT || !isset($_POST['bexp_content'], $_POST['bexp_meta_nonce'])) {
            return $data;
        }
        if (!wp_verify_nonce(sanitize_key(wp_unslash($_POST['bexp_meta_nonce'])), 'bexp_save_meta') || !current_user_can('edit_post', (int) ($postarr['ID'] ?? 0))) {
            return $data;
        }
        // $data is slashed (wp_insert_post); HTML allowed as in posts
        $data['post_content'] = wp_slash(wp_kses_post(wp_unslash((string) $_POST['bexp_content']))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_kses_post
        return $data;
    }

    /** One part of a box (layout()): an optional heading and its fields; a part with no visible field is hidden (admin.js). */
    private function render_part(array $part, array $all, \WP_Post $post): void
    {
        if ($part[2] === null) {
            return; // listed only so that the fields are not added at the end (shown in another box)
        }
        $keys = array_values(array_filter($part[1], function ($key) use ($all) {
            return $key[0] === '@' || isset($all[$key]);
        }));
        if (!$keys) {
            return;
        }
        // Hidden for the current unit type (e.g. "Commercial unit" of a flat) when none of its fields is shown.
        $type    = $post->post_type === PostTypes::UNIT ? \Bexp\UnitTypes::of($post->ID) : '';
        $map     = $type !== '' ? \Bexp\UnitTypes::hidden_map() : array();
        $visible = array_filter($keys, function ($key) use ($map, $type) {
            return $key[0] === '@' || !in_array($type, $map[$key] ?? array(), true);
        });
        ?>
        <div class="bexp-fields__part" data-bexp-part<?php echo $visible ? '' : ' hidden'; ?>>
            <?php if ($part[0] !== '') : ?>
                <h3 class="bexp-fields__heading"><?php echo esc_html($part[0]); ?></h3>
            <?php endif; ?>
            <?php foreach ($keys as $key) : ?>
                <?php
                if ($key === '@price_m2') {
                    $this->render_price_m2($post->ID);
                    continue;
                }
                if ($key === '@storeys') {
                    $this->render_storeys($post);
                    continue;
                }
                if ($key === '@content') {
                    $this->render_content($post);
                    continue;
                }
                $this->render_field($key, $all[$key], $post->ID);
                ?>
                <?php if ($key === 'bexp_price' && empty(\Bexp\Settings::get()['show_prices'])) : ?>
                    <p class="bexp-price-off"><span class="dashicons dashicons-hidden" aria-hidden="true"></span> <?php echo esc_html__('Prices are hidden on the site.', 'building-explorer'); ?>
                        <?php if (current_user_can('manage_options')) : ?><a href="<?php echo esc_url(add_query_arg(array('page' => Settings::PAGE, 'tab' => 'prices'), admin_url('admin.php'))); ?>" target="_blank" rel="noopener"><?php echo esc_html__('Switch them on in Settings', 'building-explorer'); ?></a><?php endif; ?></p>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /**
     * Building: existing floors + a button creating the missing ones.
     */
    private function render_storeys(\WP_Post $post): void
    {
        $floors  = Levels::floors($post->ID);
        $missing = Levels::missing($post->ID);
        ?>
        <div class="bexp-field">
            <span class="bexp-label"><?php echo esc_html__('Floors', 'building-explorer'); ?></span>
            <div class="bexp-control">
                <?php if ($floors) : ?>
                    <ul class="bexp-storeys">
                        <?php foreach ($floors as $level => $floor) : ?>
                            <?php
                            // Name; the storey in grey only when the name says something else ("Floor 2" twice read as a mistake).
                            $label = Levels::label($level);
                            $same  = mb_strtolower(trim($floor->post_title)) === mb_strtolower($label);
                            $units = (int) (Hierarchy::descendant_counts($floor->ID)[PostTypes::UNIT] ?? 0);
                            ?>
                            <li>
                                <span class="bexp-storeys__name">
                                    <a href="<?php echo esc_url(get_edit_post_link($floor->ID)); ?>"><?php echo esc_html(get_the_title($floor)); ?></a>
                                    <?php if (!$same) : ?><span class="bexp-storeys__level"><?php echo esc_html($label); ?></span><?php endif; ?>
                                    <?php if ($floor->post_status !== 'publish') : ?><span class="bexp-storeys__draft"><?php echo esc_html__('draft', 'building-explorer'); ?></span><?php endif; ?>
                                </span>
                                <span class="bexp-storeys__units"><?php /* translators: %d: number of units */ echo esc_html(sprintf(_n('%d unit', '%d units', $units, 'building-explorer'), $units)); ?></span>
                                <span class="bexp-storeys__outline">
                                    <?php if (Outlines::has_outline($floor->ID)) : ?>
                                        <span class="dashicons dashicons-yes-alt" title="<?php echo esc_attr__('Outline is drawn.', 'building-explorer'); ?>"></span><span class="screen-reader-text"><?php echo esc_html__('Outline is drawn.', 'building-explorer'); ?></span>
                                    <?php else : ?>
                                        <a class="bexp-list-missing" href="<?php echo esc_url(Setup::fix_url($post->ID, 'outlines', $floor->ID)); ?>" title="<?php echo esc_attr__('Not marked on the plan yet – click to draw the outline.', 'building-explorer'); ?>"><?php echo esc_html__('no outline', 'building-explorer'); ?></a>
                                    <?php endif; ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($missing && $post->post_status !== 'auto-draft') : ?>
                    <p>
                        <?php
                        /* translators: %s: list of missing storeys */
                        printf(esc_html__('Missing: %s', 'building-explorer'), esc_html(implode(', ', array_map(array(Levels::class, 'label'), $missing))));
                        ?>
                    </p>
                    <button type="submit" name="bexp_generate_floors" value="1" class="button"><?php echo esc_html__('Create missing floors', 'building-explorer'); ?></button>
                <?php elseif (!$floors) : ?>
                    <p class="description"><?php echo esc_html__('Set the number of storeys and update – you will then be able to create all floors at once.', 'building-explorer'); ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Floor: choice of storey from the list derived from the building's storey count (switched with the building choice).
     */
    private function render_level_select(string $id, string $name, $value, int $post_id): void
    {
        $post     = get_post($post_id);
        $map      = Levels::options_map($post_id);
        $building = $post ? Hierarchy::current_parent($post) : 0;
        $options  = $map[$building] ?? array();

        // New floor: by default the lowest free level from the ground floor up.
        if ($value === '' && $options) {
            $free = array_filter($options, function ($o) {
                return $o[2] === '';
            });
            usort($free, function ($a, $b) {
                return (abs($a[0]) * 2 - ($a[0] >= 0 ? 1 : 0)) <=> (abs($b[0]) * 2 - ($b[0] >= 0 ? 1 : 0));
            });
            $value = $free ? $free[0][0] : '';
        }
        ?>
        <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" class="bexp-level-select"
            data-levels="<?php echo esc_attr(wp_json_encode($map)); ?>"
            data-taken="<?php echo esc_attr__('taken', 'building-explorer'); ?>"
            data-empty="<?php echo esc_attr__('— select a building first —', 'building-explorer'); ?>"
            data-full="<?php echo esc_attr__('— all storeys are taken – increase the number of storeys in the building —', 'building-explorer'); ?>">
            <?php if (!$options) : ?>
                <option value=""><?php echo esc_html__('— select a building first —', 'building-explorer'); ?></option>
            <?php elseif ($value === '') : ?>
                <option value=""><?php echo esc_html__('— all storeys are taken – increase the number of storeys in the building —', 'building-explorer'); ?></option>
            <?php endif; ?>
            <?php foreach ($options as $option) : ?>
                <option value="<?php echo (int) $option[0]; ?>" <?php selected((string) $value, (string) $option[0]); ?> <?php disabled($option[2] !== ''); ?>>
                    <?php
                    // "Floor 1 – taken"; the name of the floor that took it only when it is not the same words (admin.js does the same).
                    $by = $option[2] !== '' && mb_strtolower(trim($option[2])) !== mb_strtolower($option[1]) ? ': ' . $option[2] : '';
                    echo esc_html($option[1] . ($option[2] !== '' ? ' – ' . __('taken', 'building-explorer') . $by : ''));
                    ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    private function render_field(string $key, array $field, int $post_id): void
    {
        $value = get_post_meta($post_id, $key, true);
        $name  = 'bexp[' . $key . ']';
        $id    = 'bexp-' . $key;
        $type  = $field['type'];
        // A field not used by some unit types (e.g. rooms of a garage): hidden, toggled in admin.js when the type
        // changes; the value stays saved (switching back to the type restores it).
        $hide_for = get_post_type($post_id) === PostTypes::UNIT ? (\Bexp\UnitTypes::hidden_map()[$key] ?? array()) : array();
        $hidden   = $hide_for && in_array(\Bexp\UnitTypes::of($post_id), $hide_for, true);
        ?>
        <?php
        // Badge text and the lowest price: only with a promotion (admin.js initPromoFields; the values stay saved).
        $promo_dep = array('bexp_promo_label' => 'label', 'bexp_price_lowest' => 'lowest')[$key] ?? '';
        if ($promo_dep !== '' && !$hidden) {
            $promo_price = (string) get_post_meta($post_id, 'bexp_price_promo', true);
            $promo_mode  = (string) get_post_meta($post_id, 'bexp_promo', true);
            $hidden      = $promo_dep === 'lowest' ? $promo_price === '' : !($promo_mode === 'on' || ($promo_mode !== 'off' && $promo_price !== ''));
        }
        ?>
        <div class="bexp-field bexp-field--<?php echo esc_attr($type); ?>"<?php echo $hide_for ? ' data-bexp-hide-for="' . esc_attr(implode(' ', $hide_for)) . '"' : ''; ?><?php echo $promo_dep !== '' ? ' data-bexp-promo-dep="' . esc_attr($promo_dep) . '"' : ''; ?><?php echo $hidden ? ' hidden' : ''; ?>>
            <label class="bexp-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($field['label']); ?></label>
            <div class="bexp-control">
                <?php if ($key === 'bexp_plan_image') : ?>
                    <?php echo wp_kses(\Bexp\Sample::example((string) get_post_type($post_id)), \Bexp\Html::allowed()); ?>
                <?php endif; ?>
                <?php if ($type === 'level') : ?>
                    <?php $this->render_level_select($id, $name, $value, $post_id); ?>

                <?php elseif (in_array($type, array('text', 'url', 'email', 'tel'), true)) : ?>
                    <input type="<?php echo esc_attr($type); ?>" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>" class="regular-text">

                <?php elseif ($type === 'number' || $type === 'integer') : ?>
                    <input type="number" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>" step="<?php echo $type === 'number' ? '0.01' : '1'; ?>" <?php echo isset($field['min']) ? 'min="' . (int) $field['min'] . '"' : ($type === 'number' ? 'min="0"' : ''); ?> class="bexp-number">
                    <?php if (!empty($field['suffix'])) : ?><span class="bexp-suffix"><?php echo esc_html($field['suffix']); ?></span><?php endif; ?>

                <?php elseif ($type === 'page') : ?>
                    <?php
                    // A field with a custom URL as an option (e.g. finish description page): switch WP page / URL.
                    $url_key = $field['custom_url'] ?? '';
                    $url     = $url_key ? (string) get_post_meta($post_id, $url_key, true) : '';
                    $mode    = ($url !== '' && !(int) $value) ? 'url' : 'page';
                    ?>
                    <?php if ($url_key) : ?>
                        <span class="bexp-link-mode" data-bexp-link-mode>
                            <label><input type="radio" name="<?php echo esc_attr('bexp[' . $key . '__mode]'); ?>" value="page" <?php checked($mode, 'page'); ?>> <?php echo esc_html__('Page of this site', 'building-explorer'); ?></label>
                            <label><input type="radio" name="<?php echo esc_attr('bexp[' . $key . '__mode]'); ?>" value="url" <?php checked($mode, 'url'); ?>> <?php echo esc_html__('Own address', 'building-explorer'); ?></label>
                        </span>
                    <?php endif; ?>
                    <span class="bexp-link-part" data-bexp-link-part="page"<?php echo $mode === 'url' ? ' hidden' : ''; ?>>
                    <?php
                    // Drafts are listed too (the wizard creates the investment page as a draft): without them the first
                    // "Update" saved "— none —" and the link was lost. On the site the link works only once the page is published.
                    $status_note = static function ($title, $page) {
                        $status = get_post_status($page);
                        return in_array($status, array('draft', 'pending', 'future'), true)
                            ? $title . ' (' . get_post_status_object($status)->label . ')'
                            : $title;
                    };
                    add_filter('list_pages', $status_note, 10, 2);
                    wp_dropdown_pages(array(
                        'id'                => esc_attr($id),
                        'name'              => esc_attr($name),
                        'selected'          => (int) $value,
                        'show_option_none'  => esc_html__('— none —', 'building-explorer'),
                        'option_none_value' => '0',
                        'post_status'       => array('publish', 'private', 'draft', 'pending', 'future'),
                    ));
                    remove_filter('list_pages', $status_note, 10);
                    $page_status = (int) $value ? get_post_status((int) $value) : '';
                    ?>
                    <?php if ($page_status === 'publish') : ?>
                        <a class="bexp-page-link" href="<?php echo esc_url(get_permalink((int) $value)); ?>" target="_blank"><?php echo esc_html__('View page', 'building-explorer'); ?></a>
                    <?php elseif (in_array($page_status, array('draft', 'pending', 'future'), true)) : ?>
                        <span class="bexp-page-note notice notice-warning inline" role="status"><?php echo esc_html__('This page is not published yet – the link appears on the site once you publish it.', 'building-explorer'); ?>
                            <?php if (current_user_can('edit_post', (int) $value)) : ?><a href="<?php echo esc_url(get_edit_post_link((int) $value)); ?>" target="_blank"><?php echo esc_html__('Open the page', 'building-explorer'); ?></a><?php endif; ?></span>
                    <?php endif; ?>
                    </span>
                    <?php if ($url_key) : ?>
                        <span class="bexp-link-part" data-bexp-link-part="url"<?php echo $mode === 'page' ? ' hidden' : ''; ?>>
                            <input type="url" name="<?php echo esc_attr('bexp[' . $url_key . ']'); ?>" value="<?php echo esc_attr($url); ?>" class="regular-text" placeholder="https://" aria-label="<?php echo esc_attr__('Own address', 'building-explorer'); ?>">
                        </span>
                    <?php endif; ?>

                <?php elseif ($type === 'select') : ?>
                    <?php
                    $current = $value !== '' ? $value : ($field['default'] ?? '');
                    // An accessory unit's status is taken from the main unit – read-only field.
                    $owner = $key === 'bexp_status' ? Accessories::owner($post_id) : 0;
                    ?>
                    <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" <?php disabled((bool) $owner); ?>>
                        <?php foreach ($field['options'] as $option => $label) : ?>
                            <option value="<?php echo esc_attr($option); ?>" <?php selected($current, $option); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($owner) : ?>
                        <p class="description">
                            <?php
                            /* translators: %s: name of the unit this accessory belongs to */
                            echo wp_kses(sprintf(esc_html__('Taken over from %s (accessory unit).', 'building-explorer'), '<a href="' . esc_url(get_edit_post_link($owner)) . '">' . esc_html(get_the_title($owner)) . '</a>'), \Bexp\Html::allowed());
                            ?>
                        </p>
                    <?php endif; ?>

                <?php elseif ($type === 'posts' && !($field['options'] = PostTypes::options($field['post_type']))) : ?>
                    <?php // A warning notice (walkthrough 2026-12-11); "inline" keeps WP's common.js from moving it to the top. ?>
                    <div class="bexp-empty-options notice notice-warning inline"><p>
                        <?php echo esc_html($field['post_type'] === PostTypes::SELLER ? __('No salespeople yet.', 'building-explorer') : __('No finish standards yet.', 'building-explorer')); ?>
                        <a href="<?php echo esc_url(admin_url('post-new.php?post_type=' . $field['post_type'])); ?>"><?php echo esc_html($field['post_type'] === PostTypes::SELLER ? __('Add a salesperson', 'building-explorer') : __('Add a finish standard', 'building-explorer')); ?></a>
                    </p></div>

                <?php elseif ($type === 'multicheck' || $type === 'posts') : ?>
                    <?php // Multiple-choice list: chosen items as "chips", a dropdown list (admin.js). Without JS – plain checkboxes. ?>
                    <?php $value = $type === 'posts' ? array_map('intval', (array) $value) : $value; ?>
                    <div class="bexp-multiselect" data-placeholder="<?php echo esc_attr__('— select —', 'building-explorer'); ?>" data-remove="<?php echo esc_attr__('Remove', 'building-explorer'); ?>">
                        <input type="hidden" name="<?php echo esc_attr($name); ?>[]" value="">
                        <div class="bexp-multiselect__control" hidden>
                            <span class="bexp-multiselect__chips"></span>
                            <button type="button" class="bexp-multiselect__toggle" id="<?php echo esc_attr($id); ?>" aria-expanded="false" aria-label="<?php echo esc_attr($field['label']); ?>">
                                <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                            </button>
                        </div>
                        <div class="bexp-multiselect__panel">
                            <?php foreach ($field['options'] as $option => $label) : ?>
                                <label class="bexp-multiselect__option">
                                    <input type="checkbox" name="<?php echo esc_attr($name); ?>[]" value="<?php echo esc_attr($option); ?>" <?php checked(in_array($option, (array) $value, true)); ?>>
                                    <?php echo esc_html($label); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                <?php elseif ($type === 'completion') : ?>
                    <?php
                    // "Ready to move in" or a quarter; quarter and year shown only for "Date" (admin.js).
                    $parts = \Bexp\Completion::parts((string) $value);
                    $mode  = $value === \Bexp\Completion::READY ? 'ready' : ($parts ? 'date' : '');
                    ?>
                    <span class="bexp-completion" data-bexp-completion>
                        <select id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>[mode]">
                            <option value=""><?php echo esc_html(get_post_type($post_id) === PostTypes::UNIT ? __('— as the building —', 'building-explorer') : __('— none —', 'building-explorer')); ?></option>
                            <option value="ready" <?php selected($mode, 'ready'); ?>><?php echo esc_html__('Ready to move in', 'building-explorer'); ?></option>
                            <option value="date" <?php selected($mode, 'date'); ?>><?php echo esc_html__('Quarter and year', 'building-explorer'); ?></option>
                        </select>
                        <span class="bexp-completion__date" data-bexp-completion-date<?php echo $mode === 'date' ? '' : ' hidden'; ?>>
                            <select name="<?php echo esc_attr($name); ?>[q]" aria-label="<?php echo esc_attr__('Quarter', 'building-explorer'); ?>">
                                <?php for ($q = 1; $q <= 4; $q++) : ?>
                                    <option value="<?php echo (int) $q; ?>" <?php selected($parts ? $parts[1] : 0, $q); ?>>Q<?php echo (int) $q; ?></option>
                                <?php endfor; ?>
                            </select>
                            <input type="number" name="<?php echo esc_attr($name); ?>[y]" value="<?php echo esc_attr($parts ? $parts[0] : (int) wp_date('Y') + 1); ?>" min="1990" max="2100" step="1" class="bexp-number" aria-label="<?php echo esc_attr__('Year', 'building-explorer'); ?>">
                        </span>
                    </span>

                <?php elseif ($type === 'image' || $type === 'file' || $type === 'gallery') : ?>
                    <?php $this->render_media($type, $id, $name, $value, $field); ?>
                <?php endif; ?>

                <?php if (!empty($field['description'])) : ?>
                    <p class="description"><?php echo esc_html($field['description']); ?></p>
                <?php endif; ?>
                <?php echo wp_kses(FieldHints::get($key, (string) get_post_type($post_id)), \Bexp\Html::allowed()); ?>
                <?php if ($key === 'bexp_video_url') : // Folded "Ask AI": the right share link, unlisted videos, own domains (Settings › General) ?>
                    <?php AiHint::render(__('I have a video or a 360° tour of an apartment or building in [write where: YouTube / Vimeo / Matterport / Kuula / 3D Estate / from the company that made the tour]. On my WordPress website I paste a link to it into the “Video / 360° tour URL” field. For links from YouTube, Vimeo, Matterport, Kuula or 3D Estate the website embeds the player of that service (it loads after a click); other links are shown as a normal link. If the tour is on another service or on our own server, the administrator can add its domain in the plugin settings (General › Display › More options › “Embedded tours and videos”) – then it is embedded too, if that service allows embedding over https. Explain to me step by step how to copy the right share link (not a link to the admin panel or editing), how to make a video unlisted but available by link, and how to check whether my tour service allows embedding on another website. I am not a programmer.', 'building-explorer'), 'bexp-video-ai', __('Where do I get the link to a video or a 360° tour?', 'building-explorer')); ?>
                <?php endif; ?>
                <?php if (!empty($field['embed_hosts'])) : ?>
                    <?php $hosts = \Bexp\Embed::extra_hosts(); ?>
                    <p class="description bexp-embed-hosts-note">
                        <?php if ($hosts) : ?>
                            <?php echo esc_html(sprintf(/* translators: %s: list of domains */ __('Also embedded (your services): %s.', 'building-explorer'), implode(', ', $hosts))); ?>
                        <?php endif; ?>
                        <?php if (current_user_can('manage_options')) : ?>
                            <a href="<?php echo esc_url(add_query_arg(array('page' => Settings::PAGE, 'tab' => 'general'), admin_url('admin.php')) . '#bexp-embed-hosts'); ?>"><?php echo esc_html($hosts ? __('Change the list of your services', 'building-explorer') : __('Add your own services to embed (e.g. your tour hosting)', 'building-explorer')); ?> &rarr;</a>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private function render_media(string $type, string $id, string $name, $value, array $field): void
    {
        $ids = $type === 'gallery' ? array_filter(array_map('absint', (array) $value)) : array_filter(array(absint($value)));
        ?>
        <div class="bexp-media" data-kind="<?php echo esc_attr($type); ?>" data-mime="<?php echo esc_attr($field['mime'] ?? ''); ?>">
            <input type="hidden" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr(implode(',', $ids)); ?>" class="bexp-media__input">
            <div class="bexp-media__preview">
                <?php foreach ($ids as $attachment_id) : ?>
                    <?php echo wp_kses($this->media_item($type, $attachment_id), \Bexp\Html::allowed()); ?>
                <?php endforeach; ?>
            </div>
            <button type="button" class="button bexp-media__select">
                <?php
                if ($type === 'gallery') {
                    esc_html_e('Add images', 'building-explorer');
                } elseif ($type === 'file') {
                    esc_html_e('Select file', 'building-explorer');
                } else {
                    esc_html_e('Select image', 'building-explorer');
                }
                ?>
            </button>
        </div>
        <?php
    }

    private function media_item(string $type, int $attachment_id): string
    {
        if ($type === 'file') {
            $file = get_attached_file($attachment_id);
            $html = '<a href="' . esc_url(wp_get_attachment_url($attachment_id)) . '" target="_blank" rel="noopener">' . esc_html($file ? wp_basename($file) : '#' . $attachment_id) . '</a>';
        } else {
            $html = wp_get_attachment_image($attachment_id, $type === 'gallery' ? 'thumbnail' : 'medium');
        }

        return '<span class="bexp-media__item" data-id="' . (int) $attachment_id . '">' . $html
            . '<button type="button" class="bexp-media__remove" aria-label="' . esc_attr__('Remove', 'building-explorer') . '">×</button></span>';
    }

    private function render_price_m2(int $post_id): void
    {
        $price = (float) get_post_meta($post_id, 'bexp_price', true);
        $area  = (float) get_post_meta($post_id, 'bexp_area', true);
        ?>
        <div class="bexp-field">
            <span class="bexp-label"><?php echo esc_html__('Price per m²', 'building-explorer'); ?></span>
            <div class="bexp-control">
                <?php $sep = Format::separators(); // admin.js initPriceM2() recalculates it while price / area are typed ?>
                <strong data-bexp-price-m2 data-thousands="<?php echo esc_attr($sep['thousands']); ?>" data-decimal="<?php echo esc_attr($sep['decimal']); ?>" data-currency="<?php echo esc_attr(\Bexp\Currencies::current()); ?>"><?php echo ($price > 0 && $area > 0) ? esc_html(Format::price($price / $area, 2)) : '—'; ?></strong>
                <p class="description"><?php echo esc_html__('Calculated automatically from price and area.', 'building-explorer'); ?></p>
            </div>
        </div>
        <?php
    }

    public function render_availability(\WP_Post $post): void
    {
        $counts   = Availability::counts($post->ID);
        $statuses = Statuses::all();

        if (!$counts['total']) {
            // Nothing on the site: units only in drafts, or none at all (a floor gets the "Add several units" button).
            $all = (int) (Hierarchy::descendant_counts($post->ID)[PostTypes::UNIT] ?? 0);
            if ($all) {
                /* translators: %d: number of draft units */
                echo '<p class="bexp-availability-empty">' . esc_html(sprintf(_n('%d unit is a draft – publish it to show it on the site.', '%d units are drafts – publish them to show them on the site.', $all, 'building-explorer'), $all)) . '</p>';
            } else {
                echo '<p class="bexp-availability-empty">' . esc_html__('No units yet.', 'building-explorer') . '</p>';
                if ($post->post_type === PostTypes::FLOOR && $post->post_status !== 'auto-draft') {
                    echo '<a class="button" href="' . esc_url(BulkUnits::url($post->ID)) . '"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span> ' . esc_html__('Add several units', 'building-explorer') . '</a>';
                }
            }
            return;
        }
        $total = (int) $counts['total'];
        // Order of the statuses as in the settings; the available ones first in bold (they are what the box is about).
        $rows = array_intersect_key($statuses, $counts['by_status']);
        uasort($rows, function ($a, $b) { return (int) !empty($b['available']) - (int) !empty($a['available']); });
        ?>
        <div class="bexp-avail-bar" role="img" aria-label="<?php /* translators: 1: available units, 2: all units */ echo esc_attr(sprintf(__('%1$d of %2$d units available', 'building-explorer'), (int) $counts['available'], $total)); ?>">
            <?php foreach ($rows as $key => $status) : ?>
                <span style="width:<?php echo esc_attr(round(100 * $counts['by_status'][$key] / $total, 2)); ?>%;background:<?php echo esc_attr($status['color']); ?>"></span>
            <?php endforeach; ?>
        </div>
        <ul class="bexp-avail-legend">
            <?php foreach ($rows as $key => $status) : ?>
                <li<?php echo !empty($status['available']) ? ' class="is-available"' : ''; ?>><span class="bexp-dot" style="background:<?php echo esc_attr($status['color']); ?>"></span><span class="bexp-avail-legend__label"><?php echo esc_html($status['label']); ?></span><span class="bexp-avail-legend__n"><?php echo (int) $counts['by_status'][$key]; ?></span></li>
            <?php endforeach; ?>
        </ul>
        <p class="bexp-avail-total"><?php /* translators: %d: number of units */ echo esc_html(sprintf(_n('%d unit on the site', '%d units on the site', $total, 'building-explorer'), $total)); ?></p>
        <?php
    }

    /**
     * "Price history" box: recorded changes + "Add an entry" (by hand, e.g. prices from before the plugin). The form has
     * no name attributes (not saved with the post) – admin.js initHistoryForm() sends it to ajax_history(). The fields point to a
     * form that does not exist (form="bexp-history-add"), so their required / min / max never block saving the post itself.
     */
    public function render_price_history(\WP_Post $post): void
    {
        $nonce = wp_create_nonce('bexp_history_' . $post->ID);
        ?>
        <div class="bexp-history-box" data-bexp-history-box data-unit="<?php echo (int) $post->ID; ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
            <div data-bexp-history-table><?php $this->price_history_table($post->ID); ?></div>
            <details class="bexp-history-add">
                <summary><?php echo esc_html__('Add an entry', 'building-explorer'); ?></summary>
                <p class="description"><?php echo esc_html__('For prices from before the plugin was installed or changes made elsewhere. The entry counts like the others – also for the lowest price in the 30 days before a reduction and in the price history on the site.', 'building-explorer'); ?></p>
                <div class="bexp-history-add__fields">
                    <label><span><?php echo esc_html__('Date', 'building-explorer'); ?></span><input type="date" data-field="date" form="bexp-history-add" max="<?php echo esc_attr(wp_date('Y-m-d')); ?>" required></label>
                    <label><span><?php echo esc_html__('Price', 'building-explorer'); ?> (<?php echo esc_html(\Bexp\Currencies::current()); ?>)</span><input type="number" data-field="price" form="bexp-history-add" min="0" step="0.01" required></label>
                    <label><span><?php echo esc_html__('Area', 'building-explorer'); ?> (m²)</span><input type="number" data-field="area" form="bexp-history-add" min="0" step="0.01" value="<?php echo esc_attr(get_post_meta($post->ID, 'bexp_area', true)); ?>"></label><?php // prefilled with the current area; change it only for an older measurement ?>
                    <label><span><?php echo esc_html__('Status', 'building-explorer'); ?></span>
                        <select data-field="status" form="bexp-history-add">
                            <option value=""><?php echo esc_html__('— as now —', 'building-explorer'); ?></option>
                            <?php foreach (Statuses::all() as $key => $status) : ?>
                                <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($status['label']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="button" class="button" data-bexp-history-add><?php echo esc_html__('Add', 'building-explorer'); ?></button>
                </div>
                <p class="bexp-history-add__msg" role="status" aria-live="polite"></p>
            </details>
        </div>
        <?php
    }

    /** AJAX (bexp_history_add / bexp_history_delete): adds or removes a manual entry, returns the refreshed table. */
    public function ajax_history(): void
    {
        $unit = isset($_POST['unit']) ? (int) $_POST['unit'] : 0;
        if (!$unit || !check_ajax_referer('bexp_history_' . $unit, 'nonce', false) || !current_user_can('edit_post', $unit) || get_post_type($unit) !== PostTypes::UNIT) {
            wp_send_json_error(array('message' => __('You cannot edit this unit.', 'building-explorer')), 403);
        }
        if (current_action() === 'wp_ajax_bexp_history_delete') {
            if (!PriceHistory::delete_manual(isset($_POST['entry']) ? (int) $_POST['entry'] : 0, $unit)) {
                wp_send_json_error(array('message' => __('The entry could not be removed.', 'building-explorer')), 400);
            }
            $message = __('Entry removed.', 'building-explorer');
        } else {
            $result = PriceHistory::add_manual(
                $unit,
                sanitize_text_field(wp_unslash($_POST['date'] ?? '')),
                sanitize_text_field(wp_unslash($_POST['price'] ?? '')),
                sanitize_text_field(wp_unslash($_POST['area'] ?? '')),
                sanitize_key(wp_unslash($_POST['status'] ?? ''))
            );
            if (is_wp_error($result)) {
                wp_send_json_error(array('message' => $result->get_error_message()), 400);
            }
            $message = __('Entry added.', 'building-explorer');
        }
        \Bexp\Availability::flush(); // new data version: cached list / plan HTML (lowest price) is rebuilt
        ob_start();
        $this->price_history_table($unit);
        wp_send_json_success(array('html' => ob_get_clean(), 'message' => $message));
    }

    private function price_history_table(int $unit_id): void
    {
        $rows = PriceHistory::for_unit($unit_id);

        if (!$rows) {
            echo '<p>' . esc_html__('No changes recorded yet.', 'building-explorer') . '</p>';
            return;
        }
        ?>
        <table class="widefat striped bexp-history">
            <thead>
                <tr>
                    <th><?php echo esc_html__('Date', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Price', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Area', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Price per m²', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('Status', 'building-explorer'); ?></th>
                    <th><?php echo esc_html__('User / source', 'building-explorer'); ?></th>
                    <th><span class="screen-reader-text"><?php echo esc_html__('Actions', 'building-explorer'); ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row) : ?>
                    <?php
                    $user     = $row['user_id'] ? get_userdata((int) $row['user_id']) : null;
                    $currency = $row['currency'] !== '' ? $row['currency'] : null;
                    ?>
                    <tr>
                        <td><?php echo esc_html(get_date_from_gmt($row['changed_at'], get_option('date_format') . ' H:i')); ?></td>
                        <td><?php echo $row['price'] !== null ? esc_html(Format::price((float) $row['price'], 2, $currency)) : '—'; ?></td>
                        <td><?php echo $row['area'] !== null && (float) $row['area'] > 0 ? esc_html(Format::area((float) $row['area'])) : '—'; // 0 = no area (garage, parking space) ?></td>
                        <td><?php echo $row['price_m2'] !== null ? esc_html(Format::price((float) $row['price_m2'], 2, $currency)) : '—'; ?></td>
                        <td><?php echo esc_html($row['status'] !== '' ? Statuses::get($row['status'])['label'] : '—'); ?></td>
                        <td>
                            <?php echo esc_html($user ? $user->display_name : '—'); ?>
                            <?php if (!empty($row['source'])) : ?>
                                <br><small><?php echo esc_html(PriceHistory::source_label($row['source'])); ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($row['source'] === PriceHistory::MANUAL) : ?>
                                <button type="button" class="button-link button-link-delete" data-bexp-history-delete="<?php echo (int) $row['id']; ?>"><?php echo esc_html__('Remove', 'building-explorer'); ?></button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private function nonce_once(): void
    {
        static $done = false;
        if (!$done) {
            wp_nonce_field('bexp_save_meta', 'bexp_meta_nonce');
            $done = true;
        }
    }

    /**
     * Message after trying to save a unit ID that another unit already has.
     */
    public function external_id_notice(): void
    {
        $key   = 'bexp_external_id_taken_' . get_current_user_id();
        $taken = get_transient($key);
        if (!is_array($taken)) {
            return;
        }
        delete_transient($key);
        $link = '<a href="' . esc_url(get_edit_post_link($taken['unit'])) . '">' . esc_html(get_the_title($taken['unit'])) . '</a>';
        echo '<div class="notice notice-error is-dismissible"><p>';
        /* translators: 1: unit ID, 2: link to the unit that already has it */
        echo wp_kses(sprintf(esc_html__('Unit ID %1$s is already used by %2$s – it was not saved. Unit IDs must be unique.', 'building-explorer'), '<strong>' . esc_html($taken['id']) . '</strong>', $link), \Bexp\Html::allowed());
        echo '</p></div>';
    }

    public function save(int $post_id, \WP_Post $post): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id) || !Hierarchy::is_form_request($post_id) || !current_user_can('edit_post', $post_id)) {
            return;
        }

        // Raw values; each one is sanitized in Fields::sanitize() by field type.
        $input = isset($_POST['bexp']) && is_array($_POST['bexp']) ? wp_unslash($_POST['bexp']) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- sanitized per field type in Fields::sanitize(); nonce verified in Hierarchy::is_form_request()

        foreach (Fields::definitions($post->post_type) as $key => $field) {
            // Hidden fields (outline) are saved by the outline editor, not this form.
            if ($field['group'] === 'hidden' || !array_key_exists($key, $input)) {
                continue;
            }
            // WP page or custom URL (switch): only the chosen one is saved, the other is deleted.
            if (!empty($field['custom_url']) && array_key_exists($key . '__mode', $input)) {
                if ($input[$key . '__mode'] === 'url') {
                    $url = esc_url_raw(trim((string) ($input[$field['custom_url']] ?? '')), array('http', 'https'));
                    delete_post_meta($post_id, $key);
                    if ($url !== '') {
                        update_post_meta($post_id, $field['custom_url'], $url);
                    } else {
                        delete_post_meta($post_id, $field['custom_url']);
                    }
                    continue;
                }
                delete_post_meta($post_id, $field['custom_url']);
            }

            $raw = $input[$key];
            if ($field['type'] === 'completion' && is_array($raw) && (string) ($raw['mode'] ?? '') === '') {
                $raw = '';
            }
            if (Fields::is_empty($raw)) {
                delete_post_meta($post_id, $key);
                continue;
            }

            $value = Fields::sanitize($field, $raw);

            // The unit ID must be unique – a duplicate is not saved (the previous value stays).
            if ($key === 'bexp_external_id' && $value !== '' && ($taken = UnitData::by_external_id((string) $value, $post_id))) {
                set_transient('bexp_external_id_taken_' . get_current_user_id(), array('id' => (string) $value, 'unit' => $taken), 60);
                continue;
            }
            if ($value === '' || $value === array() || (in_array($field['type'], array('image', 'file', 'page'), true) && !$value)) {
                delete_post_meta($post_id, $key);
            } else {
                update_post_meta($post_id, $key, $value);
            }
        }

        // "Create missing floors" button in the building (after saving the storey count above).
        if ($post->post_type === PostTypes::BUILDING && !empty($_POST['bexp_generate_floors']) && current_user_can(get_post_type_object(PostTypes::FLOOR)->cap->create_posts)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
            Levels::generate($post_id);
        }
    }
}
