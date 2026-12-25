<?php

namespace Bexp\Admin;

use Bexp\Hierarchy;
use Bexp\Outlines;
use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Outline editor on the parent's screen (estate / building / floor):
 * the parent's plan + outlines of all child items.
 */
final class OutlineEditor
{
    const BOX = 'bexp_outlines';
    const INPUT = 'bexp_outlines_json';

    public function hooks(): void
    {
        // Priority 5 – the meta box lands above "Details".
        add_action('add_meta_boxes', array($this, 'register'), 5, 2);
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
        foreach (array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR) as $post_type) {
            add_action('save_post_' . $post_type, array($this, 'save'), 10, 2);
        }
    }

    public function register(string $post_type, $post): void
    {
        if (PostTypes::child_type($post_type) === '') {
            return;
        }
        add_meta_box(self::BOX, $this->title($post_type), array($this, 'render'), $post_type, 'normal', 'high');
    }

    private function title(string $post_type): string
    {
        switch ($post_type) {
            case PostTypes::ESTATE:
                return __('Building outlines', 'building-explorer');
            case PostTypes::BUILDING:
                return __('Floor outlines', 'building-explorer');
            default:
                return __('Unit outlines', 'building-explorer');
        }
    }

    /**
     * Link to a child item (separate strings – Polish inflects them: to a building / floor / unit).
     */
    private function open_label(string $post_type): string
    {
        switch ($post_type) {
            case PostTypes::ESTATE:
                return __('Go to building', 'building-explorer');
            case PostTypes::BUILDING:
                return __('Go to floor', 'building-explorer');
            default:
                return __('Go to unit', 'building-explorer');
        }
    }

    /**
     * Hint texts at the icons (separate sentences – Polish inflects unit / floor / building).
     */
    private function tips(string $post_type): array
    {
        switch ($post_type) {
            case PostTypes::ESTATE:
                return array(
                    'edit'    => __('Edit the outline on this plan. The building and its data stay unchanged.', 'building-explorer'),
                    'remove'  => __('Remove only the outline from this plan. The building and its data are kept.', 'building-explorer'),
                    'confirm' => __('Remove the outline from the plan? The building itself and its data will not be deleted.', 'building-explorer'),
                );
            case PostTypes::BUILDING:
                return array(
                    'edit'    => __('Edit the outline on this plan. The floor and its data stay unchanged.', 'building-explorer'),
                    'remove'  => __('Remove only the outline from this plan. The floor and its data are kept.', 'building-explorer'),
                    'confirm' => __('Remove the outline from the plan? The floor itself and its data will not be deleted.', 'building-explorer'),
                );
            default:
                return array(
                    'edit'    => __('Edit the outline on this plan. The unit and its data stay unchanged.', 'building-explorer'),
                    'remove'  => __('Remove only the outline from this plan. The unit and its data are kept.', 'building-explorer'),
                    'confirm' => __('Remove the outline from the plan? The unit itself and its data will not be deleted.', 'building-explorer'),
                );
        }
    }

    private function add_label(string $post_type): string
    {
        switch ($post_type) {
            case PostTypes::ESTATE:
                return __('Add a building to this estate', 'building-explorer');
            case PostTypes::BUILDING:
                return __('Add a floor to this building', 'building-explorer');
            default:
                return __('Add a unit to this floor', 'building-explorer');
        }
    }

    private function image(int $post_id): ?array
    {
        $id  = (int) get_post_meta($post_id, 'bexp_plan_image', true);
        $src = $id ? wp_get_attachment_image_src($id, 'full') : false;
        return $src ? array('url' => $src[0], 'width' => (int) $src[1], 'height' => (int) $src[2]) : null;
    }

    public function render(\WP_Post $post): void
    {
        if (!$this->image($post->ID)) {
            $this->render_placeholder($post);
            return;
        }
        ?>
        <input type="hidden" name="<?php echo esc_attr(self::INPUT); ?>" id="bexp-outlines-json" value="">
        <div id="bexp-outline-editor" class="bexp-oe" tabindex="-1"></div>
        <?php
    }

    /**
     * No plan image yet: the floor bar still works (switching floors) + a placeholder asking for the image.
     * "Select image" opens the media library right here (admin.js initPlanPicker() – the same field as in
     * "Plans & media"); after the choice: "Save and draw outlines" (the outlines need the saved image).
     */
    private function render_placeholder(\WP_Post $post): void
    {
        $title = array(
            PostTypes::ESTATE   => __('No view of the estate yet', 'building-explorer'),
            PostTypes::BUILDING => __('No picture of the building yet', 'building-explorer'),
        )[$post->post_type] ?? __('No plan image yet', 'building-explorer');
        $draft = in_array($post->post_status, array('auto-draft', 'draft', 'pending'), true);
        ?>
        <div class="bexp-oe bexp-oe--empty">
            <?php $this->render_building_links($post); ?>
            <?php $this->render_floor_links($post); ?>
            <div class="bexp-oe__placeholder">
                <span class="dashicons dashicons-format-image" aria-hidden="true"></span>
                <strong data-bexp-plan-title><?php echo esc_html($title); ?></strong>
                <p data-bexp-plan-text data-chosen="<?php echo esc_attr__('Image chosen. Save to start drawing the outlines on it.', 'building-explorer'); ?>"><?php echo esc_html__('Choose the image – you will draw the outlines on it.', 'building-explorer'); ?></p>
                <img class="bexp-oe__placeholder-preview" alt="" hidden data-bexp-plan-preview>
                <p class="bexp-oe__placeholder-actions">
                    <button type="button" class="button button-primary button-hero" data-bexp-plan-pick><?php echo esc_html__('Select image', 'building-explorer'); ?></button>
                    <button type="button" class="button button-primary button-hero" data-bexp-plan-save="<?php echo $draft ? 'save-post' : 'publish'; ?>" hidden><?php echo esc_html__('Save and draw outlines', 'building-explorer'); ?></button>
                    <a class="button button-link" href="#bexp_media" data-bexp-flash="media"><?php echo esc_html__('Go to “Plans & media”', 'building-explorer'); ?></a>
                </p>
            </div>
        </div>
        <?php
    }

    /** Building bar without JavaScript (the same markup as in outline-editor.js). */
    private function render_building_links(\WP_Post $post): void
    {
        $buildings = $this->buildings($post);
        if (!$buildings) {
            return;
        }
        ?>
        <div class="bexp-oe__floors bexp-oe__buildings">
            <nav class="bexp-oe__floor-list" aria-label="<?php echo esc_attr__('Buildings of this estate', 'building-explorer'); ?>">
                <span class="bexp-oe__bar-label"><?php echo esc_html__('Buildings', 'building-explorer'); ?></span>
                <?php foreach ($buildings as $building) : ?>
                    <?php if ($building['current']) : ?>
                        <span class="button bexp-oe__floor is-current" aria-current="page"><?php echo esc_html($building['title']); ?></span>
                    <?php else : ?>
                        <a class="button bexp-oe__floor" href="<?php echo esc_url($building['url']); ?>"><?php echo esc_html($building['title']); ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
        </div>
        <?php
    }

    /** Floor bar without JavaScript (the same markup as in outline-editor.js): plain links to the floors of the building. */
    private function render_floor_links(\WP_Post $post): void
    {
        $floors = $this->floors($post);
        if (!$floors) {
            return;
        }
        ?>
        <div class="bexp-oe__floors">
            <nav class="bexp-oe__floor-list" aria-label="<?php echo esc_attr__('Floors of this building', 'building-explorer'); ?>">
                <span class="bexp-oe__bar-label"><?php echo esc_html__('Floors', 'building-explorer'); ?></span>
                <?php foreach ($floors as $floor) : ?>
                    <?php
                    $state = $floor['drawn'] === 0 ? 'is-none' : ($floor['drawn'] >= $floor['total'] ? 'is-all' : 'is-some');
                    $tip   = sprintf(/* translators: 1: floor name, 2: units with an outline, 3: all units */ __('%1$s – outlines: %2$s of %3$s units', 'building-explorer'), $floor['title'], $floor['drawn'], $floor['total']);
                    ?>
                    <?php if ($floor['current']) : ?>
                        <span class="button bexp-oe__floor is-current" aria-current="page" title="<?php echo esc_attr($tip); ?>"><span class="bexp-oe__dot <?php echo esc_attr($state); ?>" aria-hidden="true"></span><?php echo esc_html($floor['title']); ?></span>
                    <?php else : ?>
                        <a class="button bexp-oe__floor" href="<?php echo esc_url($floor['url']); ?>" title="<?php echo esc_attr($tip); ?>"><span class="bexp-oe__dot <?php echo esc_attr($state); ?>" aria-hidden="true"></span><?php echo esc_html($floor['title']); ?></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
        </div>
        <?php
    }

    public function enqueue(): void
    {
        $screen = get_current_screen();
        if (!$screen || $screen->base !== 'post' || PostTypes::child_type((string) $screen->post_type) === '') {
            return;
        }

        $post  = get_post();
        $css   = 'assets/admin/outline-editor.css';
        $js    = 'assets/admin/outline-editor.js';
        // The styles also serve the placeholder shown when there is no plan image.
        wp_enqueue_style('bexp-outline-editor', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        $image = $post ? $this->image($post->ID) : null;
        if (!$image) {
            return;
        }

        wp_enqueue_script('bexp-outline-editor', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);

        $child_type = PostTypes::child_type($post->post_type);
        $add_url    = current_user_can(get_post_type_object($child_type)->cap->create_posts)
            ? add_query_arg(array('post_type' => $child_type, Hierarchy::FIELD => $post->ID), admin_url('post-new.php'))
            : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects an item in the editor
        $select = isset($_GET['bexp_select']) ? absint($_GET['bexp_select']) : 0;

        wp_localize_script('bexp-outline-editor', 'bexpOutlineEditor', array(
            'parentId' => $post->ID,
            'image'    => $image,
            'items'    => array_map(array(Outlines::class, 'item'), Outlines::children($post->ID)),
            'select'   => $select,
            'floors'   => $this->floors($post),
            'buildings' => $this->buildings($post),
            'rest'     => array(
                'outlines' => esc_url_raw(rest_url('bexp/v1/outlines/' . $post->ID)),
                'nonce'    => wp_create_nonce('wp_rest'),
            ),
            // A new item is created in the full form (with the parent chosen); the outline is drawn afterwards.
            'addUrl'   => $add_url ? esc_url_raw($add_url) : '',
            'i18n'     => array(
                'draw'          => __('Draw outline', 'building-explorer'),
                'editOutline'   => __('Edit outline', 'building-explorer'),
                'editing'       => __('Editing outline', 'building-explorer'),
                'remove'        => __('Remove outline', 'building-explorer'),
                'cancel'        => __('Cancel', 'building-explorer'),
                'changed'       => __('Unsaved changes', 'building-explorer'),
                'drawing'       => __('Drawing outline', 'building-explorer'),
                'add'           => $this->add_label($post->post_type),
                // Hints: the actions apply to the outline, not to the unit / floor / building itself.
                'editTip'       => $this->tips($post->post_type)['edit'],
                'removeTip'     => $this->tips($post->post_type)['remove'],
                'confirmRemove' => $this->tips($post->post_type)['confirm'],
                'save'          => __('Save', 'building-explorer'),
                'saving'        => __('Saving…', 'building-explorer'),
                'saved'         => __('Outline saved.', 'building-explorer'),
                'error'         => __('Saving failed. Try again.', 'building-explorer'),
                'undo'          => __('Undo', 'building-explorer'),
                'zoomIn'        => __('Zoom in', 'building-explorer'),
                'zoomOut'       => __('Zoom out', 'building-explorer'),
                'zoomFit'       => __('Fit', 'building-explorer'),
                'hand'          => __('Move the view (hand tool). You can also drag an empty area, hold Space or use the middle mouse button.', 'building-explorer'),
                'fullscreen'    => __('Full screen – more room for the plan.', 'building-explorer'),
                'fullscreenExit' => __('Exit full screen (Esc).', 'building-explorer'),
                'panHint'       => __('To move the zoomed plan, drag an empty area or use the hand tool.', 'building-explorer'),
                'noOutline'     => __('no outline', 'building-explorer'),
                'hasOutline'    => __('outline drawn', 'building-explorer'),
                'advanced'      => __('For advanced users: outline points as numbers', 'building-explorer'),
                'coords'        => __('Coordinates', 'building-explorer'),
                'coordsEmpty'   => __('Select or draw an outline to see its points.', 'building-explorer'),
                'coordsUnit'    => __('In image pixels (x, y).', 'building-explorer'),
                'paste'         => __('Enter coordinates', 'building-explorer'),
                'pasteHelp'     => __('Points in pixels, one “x, y” position per line.', 'building-explorer'),
                'pasteApply'    => __('Apply', 'building-explorer'),
                'pasteError'    => __('Enter at least 3 points: two numbers (x, y) each.', 'building-explorer'),
                'pasteDone'     => __('Coordinates applied – save the outline.', 'building-explorer'),
                'floorsNav'     => __('Floors of this building', 'building-explorer'),
                'floorsLabel'   => __('Floors', 'building-explorer'),
                'buildingsNav'  => __('Buildings of this estate', 'building-explorer'),
                'buildingsLabel' => __('Buildings', 'building-explorer'),
                'floorTip'      => /* translators: 1: floor name, 2: units with an outline, 3: all units */ __('%1$s – outlines: %2$s of %3$s units', 'building-explorer'),
                'leaveDirty'    => __('You have unsaved outline changes. Leave this floor without saving?', 'building-explorer'),
                'copyLabel'     => __('Copy outlines from', 'building-explorer'),
                'copySelect'    => __('— floor —', 'building-explorer'),
                'copyApply'     => __('Copy', 'building-explorer'),
                'copyTip'       => __('Units are matched by their last number (A.1.03 → A.2.03). The result is a draft – check it and save.', 'building-explorer'),
                'copyNone'      => __('No matching units – nothing copied.', 'building-explorer'),
                'copyDone'      => /* translators: 1: number of units copied, 2: number of units */ __('Copied outlines for %1$s of %2$s units – check them and save.', 'building-explorer'),
                'copyConfirm'   => __('Replace the existing outlines of matching units on this floor?', 'building-explorer'),
                'cursor'        => __('Cursor', 'building-explorer'),
                /* translators: short abbreviation of "points", e.g. "6 pts" */
                'pointsShort'   => __('pts', 'building-explorer'),
                'draft'         => __('draft', 'building-explorer'),
                'open'          => $this->open_label($post->post_type),
                'openTitle'     => __('Leaves the outline editor and opens this element.', 'building-explorer'),
                'empty'         => __('No elements yet – add one first, then draw its outline here.', 'building-explorer'),
                'drawHint'      => __('Click to add points. Close the shape by clicking the first point, pressing Enter or double-clicking. Backspace removes the last point, Esc cancels. Shift disables snapping.', 'building-explorer'),
                'editHint'      => __('Drag points to move them, drag the shape to move it, drag a midpoint to add a point. Alt+click or right-click a point removes it. Shift disables snapping. Space + drag pans the view. Enter saves the outline.', 'building-explorer'),
                // Short hints next to the animation (the long ones above stay folded under "Shortcuts and more").
                'drawShort'     => __('Click the corners one by one. Finish by clicking the first point.', 'building-explorer'),
                'editShort'     => __('Drag the points to change the shape, then save.', 'building-explorer'),
                'idleShort'     => __('Pick an element on the list and click “Draw outline” – or click an outline on the plan to change it.', 'building-explorer'),
                'hintMore'      => __('Shortcuts and more', 'building-explorer'),
                'idleHint'      => __('Use “Draw outline” for an element without an outline, or “Edit outline” (or click it on the plan) to change an existing one. To draw it again, remove it first.', 'building-explorer'),
            ),
        ));
    }

    /**
     * Buildings of the same estate for the quick switch above the outline editor (floor and building screens).
     * On a floor screen a chip leads to the floor of the other building with the same name (e.g. "Floor 2"),
     * else to its lowest floor, else to the building itself; on a building screen – to the building.
     */
    private function buildings(\WP_Post $post): array
    {
        $building = $post->post_type === PostTypes::FLOOR ? get_post((int) $post->post_parent) : $post;
        if (!$building || $building->post_type !== PostTypes::BUILDING || !$building->post_parent) {
            return array();
        }

        $siblings = array_values(array_filter(Outlines::children((int) $building->post_parent), function ($item) {
            return $item->post_type === PostTypes::BUILDING;
        }));
        if (count($siblings) < 2) {
            return array();
        }

        $result = array();
        foreach ($siblings as $item) {
            $url = get_edit_post_link($item->ID, 'raw');
            if ($post->post_type === PostTypes::FLOOR && $item->ID !== $building->ID) {
                $floors = array_values(array_filter(Outlines::children($item->ID), function ($floor) {
                    return $floor->post_type === PostTypes::FLOOR;
                }));
                $target = null;
                foreach ($floors as $floor) {
                    if ($floor->post_title === $post->post_title) {
                        $target = $floor;
                        break;
                    }
                }
                $target = $target ?: ($floors ? end($floors) : null); // floors are from the highest – the last is the lowest
                if ($target) {
                    $url = get_edit_post_link($target->ID, 'raw');
                }
            }
            $result[] = array(
                'id'      => $item->ID,
                'title'   => html_entity_decode(get_the_title($item), ENT_QUOTES, 'UTF-8'),
                'url'     => $url,
                'current' => $item->ID === $building->ID,
            );
        }

        return $result;
    }

    /**
     * Floors of the same building (from the lowest) for the floor bar and copying outlines.
     * Only on a floor screen; units of the other floors only as title + outline.
     */
    private function floors(\WP_Post $post): array
    {
        if ($post->post_type !== PostTypes::FLOOR || !$post->post_parent) {
            return array();
        }

        $floors = array_filter(Outlines::children((int) $post->post_parent), function ($floor) {
            return $floor->post_type === PostTypes::FLOOR;
        });

        $result = array();
        foreach (array_reverse(array_values($floors)) as $floor) {
            $units = array_values(array_filter(Outlines::children($floor->ID), function ($unit) {
                return $unit->post_type === PostTypes::UNIT;
            }));
            $drawn = array();
            foreach ($units as $unit) {
                $item = Outlines::item($unit);
                if ($item['polygon']) {
                    $drawn[] = array('title' => $item['title'], 'polygon' => $item['polygon']);
                }
            }
            $result[] = array(
                'id'      => $floor->ID,
                'title'   => html_entity_decode(get_the_title($floor), ENT_QUOTES, 'UTF-8'),
                'url'     => get_edit_post_link($floor->ID, 'raw'),
                'current' => $floor->ID === $post->ID,
                'total'   => count($units),
                'drawn'   => count($drawn),
                'units'   => $floor->ID === $post->ID ? array() : $drawn,
            );
        }

        return count($result) > 1 ? $result : array();
    }

    /**
     * Saving outlines together with the post form (when someone clicks "Update" instead of "Save outlines").
     */
    public function save(int $post_id, \WP_Post $post): void
    {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || empty($_POST[self::INPUT])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
            return;
        }
        if (!Hierarchy::is_form_request($post_id) || !current_user_can('edit_post', $post_id)) {
            return;
        }

        $outlines = Outlines::from_json(sanitize_text_field(wp_unslash($_POST[self::INPUT]))); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
        if ($outlines) {
            Outlines::save($post_id, $outlines);
        }
    }
}
