<?php

namespace Bexp\Admin;

use Bexp\Accessories;
use Bexp\Format;
use Bexp\Hierarchy;
use Bexp\PostTypes;
use Bexp\UnitTypes;

defined('ABSPATH') || exit;

/**
 * "Accessory units" box in the unit editor:
 * - apartment / commercial unit: choice of garages, parking spaces, storage rooms + package price,
 * - garage / parking space / storage room: which unit it is assigned to.
 */
final class AccessoriesBox
{
    const FIELD = 'bexp_accessories';
    /** Search, type filter and "Only selected" above the list from this many free units up. */
    const SEARCH_FROM = 6;

    public function hooks(): void
    {
        add_action('add_meta_boxes_' . PostTypes::UNIT, array($this, 'register'));
        // After the unit fields are saved (priority 10) – the unit type is already stored.
        add_action('save_post_' . PostTypes::UNIT, array($this, 'save'), 20, 2);
    }

    public function register(\WP_Post $post): void
    {
        add_meta_box('bexp_accessories', __('Accessory units', 'building-explorer'), array($this, 'render'), PostTypes::UNIT, 'normal', 'default');
    }

    public function render(\WP_Post $post): void
    {
        if (UnitTypes::is_accessory($post->ID)) {
            $this->render_owner($post);
            return;
        }

        $candidates = Accessories::candidates($post->ID);
        $assigned   = wp_list_pluck(Accessories::of($post->ID, 'any'), 'ID');
        $unit_price = get_post_meta($post->ID, 'bexp_price', true);
        ?>
        <input type="hidden" name="<?php echo esc_attr(self::FIELD); ?>_present" value="1">
        <p class="description"><?php echo esc_html__('Garages, parking spaces and storage rooms assigned permanently to this unit. An accessory unit can belong to one unit only.', 'building-explorer'); ?></p>

        <?php if (!$candidates) : ?>
            <p><em><?php echo esc_html__('No free garages, parking spaces or storage rooms. Add them as units of that type first.', 'building-explorer'); ?></em></p>
        <?php else : ?>
            <?php
            // Assigned ones first (then by type and name, as candidates() sorts) – visible without scrolling.
            usort($candidates, function ($a, $b) use ($assigned) {
                return (int) in_array($b->ID, $assigned, true) - (int) in_array($a->ID, $assigned, true);
            });
            $types = array_intersect_key(UnitTypes::options(), array_flip(array_unique(array_map(function ($c) { return UnitTypes::of($c->ID); }, $candidates))));
            ?>
            <?php if (count($candidates) > self::SEARCH_FROM) : // search only for longer lists (admin.js initAccessorySearch) ?>
                <div class="bexp-accessories-search" data-bexp-accessories-search hidden>
                    <label class="screen-reader-text" for="bexp-accessories-q"><?php echo esc_html__('Search accessory units', 'building-explorer'); ?></label>
                    <input type="search" id="bexp-accessories-q" class="regular-text" placeholder="<?php echo esc_attr__('Search by name, number or location…', 'building-explorer'); ?>" data-q>
                    <?php if (count($types) > 1) : ?>
                        <label class="screen-reader-text" for="bexp-accessories-type"><?php echo esc_html__('Type', 'building-explorer'); ?></label>
                        <select id="bexp-accessories-type" data-type-filter>
                            <option value=""><?php echo esc_html__('All types', 'building-explorer'); ?></option>
                            <?php foreach ($types as $key => $label) : ?>
                                <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                    <label><input type="checkbox" data-only-selected> <?php echo esc_html__('Only selected', 'building-explorer'); ?></label>
                    <span class="bexp-accessories-search__count" aria-live="polite" data-count></span>
                </div>
            <?php endif; ?>
            <ul class="bexp-accessories" data-unit-price="<?php echo esc_attr($unit_price === '' ? '' : (float) $unit_price); ?>">
                <?php foreach ($candidates as $candidate) : ?>
                    <?php
                    $price    = get_post_meta($candidate->ID, 'bexp_price', true);
                    $location = Hierarchy::location_label($candidate->ID);
                    ?>
                    <li data-type="<?php echo esc_attr(UnitTypes::of($candidate->ID)); ?>" data-search="<?php echo esc_attr(implode(' ', array_filter(array(get_the_title($candidate), get_post_meta($candidate->ID, 'bexp_number', true), get_post_meta($candidate->ID, 'bexp_external_id', true), UnitTypes::label($candidate->ID), $location)))); ?>">
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr(self::FIELD); ?>[]" value="<?php echo (int) $candidate->ID; ?>" data-price="<?php echo esc_attr($price === '' ? '' : (float) $price); ?>" <?php checked(in_array($candidate->ID, $assigned, true)); ?>>
                            <strong><?php echo esc_html(get_the_title($candidate)); ?></strong>
                            <span class="bexp-accessories__meta">
                                <?php echo esc_html(UnitTypes::label($candidate->ID) . ($location !== '' ? ' · ' . $location : '')); ?>
                                <?php echo $candidate->post_status !== 'publish' ? ' · ' . esc_html__('draft', 'building-explorer') : ''; ?>
                            </span>
                            <span class="bexp-accessories__price"><?php echo $price === '' ? '<span class="bexp-warning">' . esc_html__('no price', 'building-explorer') . '</span>' : esc_html(Format::price((float) $price)); ?></span>
                        </label>
                        <a href="<?php echo esc_url(get_edit_post_link($candidate->ID)); ?>" class="bexp-accessories__edit" aria-label="<?php echo esc_attr(sprintf(/* translators: %s: unit name */ __('Edit %s', 'building-explorer'), get_the_title($candidate))); ?>">↗</a>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="bexp-accessories__none" hidden><?php echo esc_html__('No accessory units match.', 'building-explorer'); ?></p>
        <?php endif; ?>

        <?php $this->render_package($post->ID); ?>
        <?php
    }

    /**
     * Package price (recalculated live in admin.js when ticking / unticking).
     */
    private function render_package(int $unit_id): void
    {
        $package = Accessories::package($unit_id, 'any');
        ?>
        <div class="bexp-package" data-currency="<?php echo esc_attr(\Bexp\Currencies::current()); ?>">
            <span class="bexp-package__label"><?php echo esc_html__('Package price (unit + accessory units)', 'building-explorer'); ?></span>
            <strong class="bexp-package__total"><?php echo $package['total'] !== null ? esc_html(Format::price($package['total'])) : '—'; ?></strong>
            <span class="bexp-package__note bexp-warning" <?php echo $package['complete'] || !$package['items'] ? 'hidden' : ''; ?>><?php echo esc_html__('Incomplete – some units have no price.', 'building-explorer'); ?></span>
        </div>
        <?php
    }

    private function render_owner(\WP_Post $post): void
    {
        $owner = Accessories::owner($post->ID);
        if ($owner) {
            ?>
            <p>
                <?php echo esc_html__('Assigned permanently to:', 'building-explorer'); ?>
                <a href="<?php echo esc_url(get_edit_post_link($owner)); ?>"><strong><?php echo esc_html(get_the_title($owner)); ?></strong></a>
                <?php $location = Hierarchy::location_label($owner); ?>
                <?php if ($location !== '') : ?><span class="description">(<?php echo esc_html($location); ?>)</span><?php endif; ?>
            </p>
            <p class="description"><?php echo esc_html__('To change it, edit the unit this one belongs to.', 'building-explorer'); ?></p>
            <?php
        } else {
            ?>
            <p><?php echo esc_html__('Not assigned to any unit – it can be sold separately.', 'building-explorer'); ?></p>
            <p class="description"><?php echo esc_html__('To assign it, edit an apartment or commercial unit and select it in “Accessory units”.', 'building-explorer'); ?></p>
            <?php
        }
    }

    public function save(int $post_id, \WP_Post $post): void
    {
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id)) {
            return;
        }
        if (!Hierarchy::is_form_request($post_id) || !current_user_can('edit_post', $post_id) || empty($_POST[self::FIELD . '_present'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
            return;
        }

        // A unit changed into a garage / storage room cannot have its own accessory units.
        $ids = UnitTypes::is_accessory($post_id) || !isset($_POST[self::FIELD]) ? array() : array_map('absint', (array) wp_unslash($_POST[self::FIELD])); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in Hierarchy::is_form_request()
        Accessories::assign($post_id, $ids);
    }
}
