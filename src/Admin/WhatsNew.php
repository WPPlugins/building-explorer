<?php

namespace Bexp\Admin;

use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * "What's new" – a one-time window with the news after an update (content lives in the plugin code, no external servers).
 * Shown on plugin screens, once per user; reopen: "What's new" link next to the version in the Settings header (link()).
 * New release = new entry AT THE TOP of releases(), keyed with the same number as BEXP_VERSION, with its release date.
 */
final class WhatsNew
{
    const SEEN  = 'bexp_whatsnew_seen';  // user meta: last version seen
    const FIRST = 'bexp_first_version';  // version of the first install – nothing up to it is announced
    const NONCE = 'bexp_whatsnew';

    public function hooks(): void
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueue'));
        add_action('admin_footer', array($this, 'dialog'));
        add_action('wp_ajax_bexp_whatsnew_seen', array($this, 'ajax_seen'));
    }

    /** Version => ['date' => Y-m-d of the release, 'items' => list of changes] (newest first). */
    public static function releases(): array
    {
        return array(
            '1.0.0' => array(
                'date'  => '2026-12-12',
                'items' => array(
                __('Setup wizard: a new estate or building with storeys, images and a page with the plan – also from Settings › General.', 'building-explorer'),
                __('Units list as cards, besides the table.', 'building-explorer'),
                __('List filters are kept in the page address. The “Copy link to results” button can be switched off.', 'building-explorer'),
                __('360° tour of a whole building or estate.', 'building-explorer'),
                __('CSV import in batches, with a progress bar.', 'building-explorer'),
                ),
            ),
        );
    }

    /** "Version 1.0.0 · What's new" next to the Settings title – reopens the window (whatsnew.js). */
    public static function link(): string
    {
        return '<span class="bexp-version">' . esc_html(sprintf(/* translators: %s: version number */ __('Version %s', 'building-explorer'), BEXP_VERSION))
            . ' · <button type="button" class="button-link" data-bexp-whatsnew-open>' . esc_html__('What’s new', 'building-explorer') . '</button></span>';
    }

    /** Releases the current user has not seen yet. */
    public static function unseen(): array
    {
        $seen = (string) get_user_meta(get_current_user_id(), self::SEEN, true);
        $seen = $seen !== '' ? $seen : (string) get_option(self::FIRST, '0');
        return array_filter(self::releases(), function ($version) use ($seen) {
            return version_compare((string) $version, $seen, '>') && version_compare((string) $version, BEXP_VERSION, '<=');
        }, ARRAY_FILTER_USE_KEY);
    }

    /** A screen of the plugin (its post types or its pages) for someone who can edit units – also used by Feedback. */
    public static function on_plugin_screen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !current_user_can(get_post_type_object(PostTypes::UNIT)->cap->edit_posts)) {
            return false;
        }
        return strpos((string) $screen->post_type, 'bexp_') === 0 || strpos($screen->id, 'bexp') !== false;
    }

    public function enqueue(): void
    {
        if (!self::on_plugin_screen()) {
            return;
        }
        $css = 'assets/admin/admin.css';
        $js  = 'assets/admin/whatsnew.js';
        wp_enqueue_style('bexp-admin', BEXP_URL . $css, array(), (string) filemtime(BEXP_DIR . $css));
        wp_enqueue_script('bexp-whatsnew', BEXP_URL . $js, array(), (string) filemtime(BEXP_DIR . $js), true);
        wp_localize_script('bexp-whatsnew', 'bexpWhatsNew', array(
            'ajax'  => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
        ));
    }

    /** Window on plugin screens; opens by itself when something is unread (not on the "Get started" screen). */
    public function dialog(): void
    {
        if (!self::on_plugin_screen()) {
            return;
        }
        $unseen = self::unseen();
        $screen = get_current_screen();
        // Not over the wizard window that opens by itself (?bexp_wizard=1 – after activation, Wizard::url()).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view choice only
        $auto   = $unseen && strpos($screen->id, Wizard::PAGE) === false && empty($_GET['bexp_wizard']);
        ?>
        <dialog class="bexp-whatsnew" aria-labelledby="bexp-whatsnew-title"<?php echo $auto ? ' data-auto' : ''; ?>>
            <h2 id="bexp-whatsnew-title"><?php echo esc_html__('What’s new in Building Explorer', 'building-explorer'); ?></h2>
            <?php foreach ($unseen ?: array_slice(self::releases(), 0, 1, true) as $version => $release) : ?>
                <h3>
                    <?php echo esc_html(sprintf(/* translators: %s: version number */ __('Version %s', 'building-explorer'), $version)); ?>
                    <?php if (!empty($release['date'])) : ?>
                        <time class="bexp-whatsnew__date" datetime="<?php echo esc_attr($release['date']); ?>"><?php echo esc_html(wp_date(get_option('date_format'), strtotime($release['date'] . ' 12:00'))); ?></time>
                    <?php endif; ?>
                </h3>
                <ul>
                    <?php foreach ($release['items'] as $item) : ?>
                        <li><?php echo esc_html($item); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
            <p class="bexp-whatsnew__actions"><button type="button" class="button button-primary" data-bexp-whatsnew-close><?php echo esc_html__('Got it', 'building-explorer'); ?></button></p>
        </dialog>
        <?php
    }

    public function ajax_seen(): void
    {
        check_ajax_referer(self::NONCE, 'nonce');
        if (!current_user_can(get_post_type_object(PostTypes::UNIT)->cap->edit_posts)) {
            wp_send_json_error(null, 403);
        }
        update_user_meta(get_current_user_id(), self::SEEN, BEXP_VERSION);
        wp_send_json_success();
    }
}
