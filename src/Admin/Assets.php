<?php

namespace Bexp\Admin;

use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Admin scripts / styles – only on the plugin's screens.
 */
final class Assets
{
    public function hooks(): void
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
    }

    public function enqueue(): void
    {
        $screen = get_current_screen();
        if (!$screen || !in_array($screen->post_type, PostTypes::with_fields(), true)) {
            return;
        }

        $css = 'assets/admin/admin.css';
        $js  = 'assets/admin/admin.js';

        wp_enqueue_style('bexp-admin', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));

        if ($screen->base === 'post') {
            wp_enqueue_media();
            wp_enqueue_script('bexp-admin', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
            wp_localize_script('bexp-admin', 'bexpAdmin', array(
                'number' => \Bexp\Format::separators(),
                'i18n' => array(
                    'selectImage'   => __('Select image', 'building-explorer'),
                    'selectFile'    => __('Select file', 'building-explorer'),
                    'selectGallery' => __('Add to gallery', 'building-explorer'),
                    'use'           => __('Use', 'building-explorer'),
                    'remove'        => __('Remove', 'building-explorer'),
                    'historyDelete' => __('Remove this price history entry?', 'building-explorer'),
                    'error'         => __('Something went wrong. Try again.', 'building-explorer'),
                    /* translators: 1: units shown, 2: all units */
                    'accShown'      => __('%1$d of %2$d', 'building-explorer'),
                    /* translators: %d: number of selected units */
                    'accSelected'   => __('selected: %d', 'building-explorer'),
                ),
            ));
        }
    }
}
