<?php
/**
 * Interactive view of the development.
 *
 * Override in the theme: building-explorer/viewer.php
 * Variables: $args['id'] (HTML element id), $args['root'] (WP_Post), $args['data'] (data for JS).
 * Elements with bexp-viewer__* classes are filled by assets/front/viewer.js – keep them when overriding.
 *
 * @package Bexp
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Templates::render(), variables are local

defined('ABSPATH') || exit;

$nodes = $args['data']['nodes'];
?>
<div class="bexp-viewer <?php echo esc_attr(\Bexp\Frontend\Viewer::look_classes()); ?>" id="<?php echo esc_attr($args['id']); ?>" data-root="<?php echo (int) $args['root']->ID; ?>">
    <script type="application/json" class="bexp-viewer__data"><?php echo wp_json_encode($args['data'], JSON_HEX_TAG | JSON_HEX_AMP); ?></script>

    <div class="bexp-viewer__canvas">
        <div class="bexp-viewer__stage"></div>

        <?php /* Layer above the plan: back, breadcrumbs, name, floor up / down, legend. */ ?>
        <div class="bexp-viewer__overlay">
            <div class="bexp-viewer__nav">
                <button type="button" class="bexp-viewer__back" hidden></button>
                <div class="bexp-viewer__heading">
                    <nav class="bexp-viewer__crumbs" aria-label="<?php echo esc_attr__('Navigation', 'building-explorer'); ?>"></nav>
                    <h2 class="bexp-viewer__title"><?php echo esc_html(get_the_title($args['root'])); ?></h2>
                    <p class="bexp-viewer__counts"></p>
                </div>
            </div>
            <div class="bexp-viewer__floornav"></div>
            <ul class="bexp-viewer__legend" hidden></ul>
            <?php if (\Bexp\Plugin::show_credit()) : ?>
                <?php // Plugin icon with a link (turned on in Settings › General › Display). ?>
                <a class="bexp-viewer__credit" href="<?php echo esc_url('https://getbuildingexplorer.com/?utm_source=plugin&utm_medium=plan-icon'); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr__('Interactive plan: Building Explorer', 'building-explorer'); ?>">
                    <svg viewBox="0 0 224 152" width="22" height="15" aria-hidden="true" focusable="false"><path fill="currentColor" d="M0 142H224V152H0ZM18 142V65L60 42V142ZM70 142V23L112 0V142ZM122 0L152 14.64V38.5L122 26ZM122 36L206 71V91L122 62ZM122 72L206 101V121L122 98ZM122 108L206 131V142H122Z"/></svg>
                    <span class="bexp-viewer__credit-text"><?php echo esc_html__('Interactive plan: Building Explorer', 'building-explorer'); ?></span>
                </a>
            <?php endif; ?>
        </div>

        <div class="bexp-viewer__tip" role="tooltip" hidden></div>
    </div>

    <?php // List of items – only for a level without an image (otherwise navigation only by clicking an outline). ?>
    <ul class="bexp-viewer__list" hidden></ul>

    <noscript>
        <?php // Without JS (and for search engines): a plain list of units with links. ?>
        <ul class="bexp-viewer__fallback">
            <?php foreach ($nodes as $node) : ?>
                <?php if ($node['type'] === 'unit') : ?>
                    <li><a href="<?php echo esc_url($node['url']); ?>"><?php echo esc_html($node['title']); ?></a></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    </noscript>

    <dialog class="bexp-viewer__modal" aria-labelledby="<?php echo esc_attr($args['id']); ?>-modal-title">
        <div class="bexp-viewer__modal-inner">
            <button type="button" class="bexp-viewer__close" aria-label="<?php echo esc_attr__('Close', 'building-explorer'); ?>">&times;</button>
            <div class="bexp-viewer__modal-body" id="<?php echo esc_attr($args['id']); ?>-modal-title"></div>
        </div>
    </dialog>
</div>
