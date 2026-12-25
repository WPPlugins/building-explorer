<?php

namespace Bexp\Admin;

defined('ABSPATH') || exit;

/**
 * "The plugin is still being developed" – a small round icon in the bottom-left corner of every plugin screen
 * (WhatsNew::on_plugin_screen(); bottom-right is the selection bar of Estate management). A click opens a bubble:
 * we keep improving the plugin, sorry for any errors, report them (Plugin::support_url())
 * (Plugin::support_url()).
 * Nothing is sent by the plugin itself – only a link. JS: assets/admin/feedback.js; CSS: admin.css (.bexp-feedback).
 * Test: tools/test-wizard.php.
 */
final class Feedback
{

    public function hooks(): void
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
        add_action('admin_footer', array($this, 'render'));
    }

    public function enqueue(): void
    {
        if (!WhatsNew::on_plugin_screen()) {
            return;
        }
        $css = 'assets/admin/admin.css';
        $js  = 'assets/admin/feedback.js';
        wp_enqueue_style('bexp-admin', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        wp_enqueue_script('bexp-feedback', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
    }

    public function render(): void
    {
        if (!WhatsNew::on_plugin_screen()) {
            return;
        }
        ?>
        <div class="bexp-feedback">
            <button type="button" class="bexp-feedback__toggle" aria-expanded="false" aria-controls="bexp-feedback-panel" title="<?php echo esc_attr__('Found a problem? Let us know', 'building-explorer'); ?>">
                <span class="dashicons dashicons-format-status" aria-hidden="true"></span>
                <span class="screen-reader-text"><?php echo esc_html__('Found a problem? Let us know', 'building-explorer'); ?></span>
            </button>
            <div class="bexp-feedback__panel" id="bexp-feedback-panel" role="dialog" aria-labelledby="bexp-feedback-title" hidden>
                <button type="button" class="bexp-feedback__close" aria-label="<?php echo esc_attr__('Close', 'building-explorer'); ?>">&times;</button>
                <p class="bexp-feedback__title" id="bexp-feedback-title"><?php echo esc_html__('Building Explorer is still being developed', 'building-explorer'); ?></p>
                <p><?php echo esc_html__('We keep improving the plugin and adding new features. If something does not work as it should – we are sorry.', 'building-explorer'); ?></p>
                <p><?php echo esc_html__('Please let us know and describe step by step what happened. It helps us fix it quickly.', 'building-explorer'); ?></p>
                <a class="button button-primary bexp-feedback__cta" href="<?php echo esc_url(\Bexp\Plugin::support_url()); ?>" target="_blank" rel="noopener"><?php echo esc_html__('Report a problem or an idea', 'building-explorer'); ?> <span class="dashicons dashicons-external" aria-hidden="true"></span></a>
                <p class="bexp-feedback__version"><?php echo esc_html(sprintf(/* translators: %s: version number */ __('Version %s', 'building-explorer'), BEXP_VERSION)); ?></p>
            </div>
        </div>
        <?php
    }
}