<?php

namespace Bexp\Admin;

use Bexp\Plugin;

defined('ABSPATH') || exit;

/**
 * Settings › Pro version: the only place in the Free plugin that tells about Building Explorer Pro – what the separate Pro plugin does and two links. No locked fields, badges or samples elsewhere:
 * a function that is not in this plugin is not shown in its settings at all.
 */
final class ProInfo
{
    public static function render(): void
    {
        $functions = array(
            array('update', __('Synchronization', 'building-explorer'), __('Prices and statuses update by themselves every day – from a file, a link (Google Sheets, OneDrive) or the VOX sales system, with a preview and a history.', 'building-explorer')),
            array('heart', __('Favourites and comparison', 'building-explorer'), __('Visitors save units, compare them side by side and share the list with a link.', 'building-explorer')),
            array('chart-bar', __('Estate management', 'building-explorer'), __('The state of every estate, building and floor in one place, and a selection of units sent to a client as one link.', 'building-explorer')),
            array('grid-view', __('Tiles view', 'building-explorer'), __('The units list as tiles with plans or photos, with a switch between the table and the tiles.', 'building-explorer')),
            array('art', __('Own templates', 'building-explorer'), __('Several looks saved under your own names, and three more ready templates for the tiles view.', 'building-explorer')),
            array('sos', __('Support', 'building-explorer'), __('Direct help from the authors of the plugin.', 'building-explorer')),
        );
        ?>
        <div class="bexp-pro-info">
            <div class="bexp-pro-info__head">
                <h2><?php echo esc_html__('Building Explorer Pro', 'building-explorer'); ?></h2>
                <p><?php echo esc_html__('A separate plugin for sales teams. Everything in this plugin is free and works without limits – Pro adds more functions:', 'building-explorer'); ?></p>
            </div>
            <ul class="bexp-pro-info__perks">
                <?php foreach ($functions as $function) : ?>
                    <li><span class="dashicons dashicons-<?php echo esc_attr($function[0]); ?>" aria-hidden="true"></span><div><strong><?php echo esc_html($function[1]); ?></strong><span><?php echo esc_html($function[2]); ?></span></div></li>
                <?php endforeach; ?>
            </ul>
            <div class="bexp-pro-info__cta">
                <a class="button button-primary" href="<?php echo esc_url(Plugin::pro_info_url()); ?>" target="_blank" rel="noopener"><?php echo esc_html__('See what Pro does', 'building-explorer'); ?></a>
                <a href="<?php echo esc_url(Plugin::upgrade_url()); ?>"><?php echo esc_html__('Prices', 'building-explorer'); ?></a>
            </div>
        </div>
        <?php
    }
}
