<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Language of the plugin texts – separately in the admin and on the site (Settings › General › Language).
 *
 * Empty value = as in WordPress (admin: language from the user profile, site: site language – also from
 * multilingual plugins). The chosen language applies only to the plugin texts (building-explorer domain), not to content
 * entered in the admin, not to WordPress and not to other plugins. Available: English (source) + translations from the
 * plugin's languages/ and from wp-content/languages/plugins (translate.wordpress.org).
 * REST requests (unit window, block preview) are handled like the site – is_admin() = false.
 */
final class Language
{
    const DOMAIN = 'building-explorer';

    /** Language names in their own language (no connection to wordpress.org); not on the list = code. */
    const NAMES = array(
        'en_US' => 'English',
        'pl_PL' => 'Polski',
        'de_DE' => 'Deutsch',
        'cs_CZ' => 'Čeština',
        'sk_SK' => 'Slovenčina',
        'uk'    => 'Українська',
        'es_ES' => 'Español',
        'pt_PT' => 'Português',
        'fr_FR' => 'Français',
        'it_IT' => 'Italiano',
        'lt_LT' => 'Lietuvių',
    );

    public function hooks(): void
    {
        add_action('init', array($this, 'load_textdomain'), 0);
        add_filter('load_script_translation_file', array($this, 'script_translation_file'), 10, 3);
        add_action('admin_post_bexp_admin_language', array($this, 'handle_switch'));
    }

    /** Flag emoji of a language (regional indicator letters of the country). */
    private static function flag(string $code): string
    {
        $country = array('en_US' => 'GB', 'uk' => 'UA')[$code] ?? (strpos($code, '_') !== false ? substr($code, strpos($code, '_') + 1, 2) : strtoupper(substr($code, 0, 2)));
        $flag    = '';
        foreach (str_split(strtoupper($country)) as $letter) {
            $flag .= html_entity_decode('&#' . (0x1F1E6 + ord($letter) - 65) . ';', ENT_QUOTES, 'UTF-8'); // regional indicator letter (no mbstring needed)
        }
        return $flag;
    }

    /** Flags in the header of the settings: the language of the dashboard texts of the plugin (saved at once). */
    public static function switcher(): string
    {
        $languages = self::available();
        if (count($languages) < 2 || !current_user_can('manage_options')) {
            return '';
        }
        $active = self::override();
        if ($active === '') {
            $now    = (string) determine_locale();
            $active = isset($languages[$now]) ? $now : 'en_US';
        }
        $html = '<span class="bexp-langswitch" role="group" aria-label="' . esc_attr__('Dashboard language', 'building-explorer') . '">';
        foreach ($languages as $code => $label) {
            $url   = wp_nonce_url(add_query_arg(array('action' => 'bexp_admin_language', 'lang' => $code), admin_url('admin-post.php')), 'bexp_admin_language');
            $html .= '<a class="bexp-langswitch__flag' . ($code === $active ? ' is-active' : '') . '" href="' . esc_url($url) . '" title="' . esc_attr($label) . '" lang="' . esc_attr(str_replace('_', '-', $code)) . '"' . ($code === $active ? ' aria-current="true"' : '') . '>' . esc_html(self::flag($code)) . '<span class="screen-reader-text">' . esc_html($label) . '</span></a>';
        }
        return $html . '</span>';
    }

    public function handle_switch(): void
    {
        check_admin_referer('bexp_admin_language');
        $code = isset($_GET['lang']) ? sanitize_text_field(wp_unslash($_GET['lang'])) : '';
        if (!current_user_can('manage_options') || !isset(self::available()[$code])) {
            wp_die(esc_html__('You do not have permission to do this.', 'building-explorer'), 403);
        }
        $settings                   = Settings::saved();
        $settings['admin_language'] = $code;
        // One field of the saved settings – without the settings form's sanitize() (it expects the fields of all tabs).
        remove_all_filters('sanitize_option_' . Settings::OPTION);
        update_option(Settings::OPTION, $settings);
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=' . \Bexp\Admin\Settings::PAGE));
        exit;
    }

    /**
     * Available languages: code => name (English always, then by name).
     */
    public static function available(): array
    {
        $codes = array();
        foreach (array(BEXP_DIR . 'languages', WP_LANG_DIR . '/plugins') as $dir) {
            foreach ((array) glob($dir . '/' . self::DOMAIN . '-*') as $file) {
                if (preg_match('/^' . preg_quote(self::DOMAIN, '/') . '-([a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]+)?)\.(?:mo|l10n\.php)$/', basename((string) $file), $m)) {
                    $codes[$m[1]] = self::NAMES[$m[1]] ?? $m[1];
                }
            }
        }
        unset($codes['en_US']);
        asort($codes);
        return array('en_US' => self::NAMES['en_US']) + $codes;
    }

    /**
     * Language chosen for the current view (admin / site) or '' = as in WordPress.
     */
    public static function override(): string
    {
        $settings = Settings::get();
        $locale   = (string) (is_admin() ? $settings['admin_language'] : $settings['front_language']);
        return $locale !== '' && isset(self::available()[$locale]) ? $locale : '';
    }

    public function load_textdomain(): void
    {
        $chosen = self::override();
        $locale = $chosen !== '' ? $chosen : determine_locale();
        if ($locale !== determine_locale()) {
            unload_textdomain(self::DOMAIN); // texts in the WordPress language may be loaded already
        }
        if ($locale === 'en_US') {
            return; // the source texts
        }
        // First the translation from translate.wordpress.org (newer), then the one bundled with the plugin.
        foreach (array(WP_LANG_DIR . '/plugins', BEXP_DIR . 'languages') as $dir) {
            $mofile = $dir . '/' . self::DOMAIN . '-' . $locale . '.mo';
            if (is_readable($mofile) || is_readable(substr($mofile, 0, -3) . '.l10n.php')) {
                // Under the language WordPress looks up translations in (WP 6.5+: WP_Translation_Controller keeps them separately for
                // each language) – with the $locale chosen in the settings the texts stayed English when WP was in another language.
                load_textdomain(self::DOMAIN, $mofile, self::wp_locale());
                return;
            }
        }
    }

    /** The language WordPress translates texts in for this request (after switch_to_locale – the switched one). */
    private static function wp_locale(): string
    {
        if (class_exists('WP_Translation_Controller')) {
            return \WP_Translation_Controller::get_instance()->get_locale();
        }
        return determine_locale();
    }

    /**
     * JS translations (blocks in the editor): JSON file of the chosen language instead of the WordPress language.
     *
     * @param string|false $file
     * @return string|false
     */
    public function script_translation_file($file, $handle, $domain)
    {
        if ($domain !== self::DOMAIN || !is_string($file)) {
            return $file;
        }
        $locale = self::override();
        $wp     = determine_locale();
        if ($locale === '' || $locale === $wp) {
            return $file;
        }
        if ($locale === 'en_US') {
            return false;
        }
        $name = str_replace(self::DOMAIN . '-' . $wp . '-', self::DOMAIN . '-' . $locale . '-', basename($file));
        foreach (array(dirname($file), WP_LANG_DIR . '/plugins', BEXP_DIR . 'languages') as $dir) {
            if (is_readable($dir . '/' . $name)) {
                return $dir . '/' . $name;
            }
        }
        return false;
    }
}
