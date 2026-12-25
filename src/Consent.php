<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Confirmations the site owner gives before something sensitive goes public (prices, price history, prices of sold units) The texts are shown in a window in Settings; a confirmation is
 * required by the server too (Admin\Settings::sanitize()) and noted in a short log: who, when, plugin version, which text.
 * The plugin is a tool – the owner is responsible for what is published; this log only shows that the owner was informed.
 */
final class Consent
{
    const OPTION = 'bexp_consents';
    const MAX    = 100; // newest entries kept

    /** @var array<string,bool> keys noted during this request (the option sanitizer may run twice) */
    private static $noted = array();

    /**
     * Confirmation texts: key => [window title, text].
     */
    public static function items(): array
    {
        $tail = __('Building Explorer is a tool: it does not check or guarantee that the data you publish is correct or lawful, and its authors are not liable for the consequences of publishing it.', 'building-explorer');
        $items = array(
            'prices'        => array(
                __('Show prices on the site', 'building-explorer'),
                __('Unit prices will be visible to every visitor of your website. You are responsible for the prices and other data you publish and for compliance with the law that applies to you (for example the obligations to disclose the prices of dwellings).', 'building-explorer') . ' ' . $tail,
            ),
            'price_history' => array(
                __('Show the price history on the site', 'building-explorer'),
                __('The price history of every unit – dates and prices, including earlier ones – will be visible to every visitor of your website. You are responsible for the data you publish and for compliance with the law that applies to you.', 'building-explorer') . ' ' . $tail,
            ),
            'sold_prices'   => array(
                __('Show prices of sold units', 'building-explorer'),
                __('Prices of sold units will be visible again to every visitor of your website. You are responsible for the data you publish and for compliance with the law that applies to you.', 'building-explorer') . ' ' . $tail,
            ),
        );
        
        return $items;
    }

    /** Text of the checkbox the owner ticks in the window. */
    public static function label(): string
    {
        return __('I understand and I take responsibility for it', 'building-explorer');
    }

    /**
     * Notes a confirmation (who, when, plugin version, fingerprint of the text shown). Once per key and request.
     */
    public static function record(string $key): void
    {
        $items = self::items();
        if (!isset($items[$key]) || isset(self::$noted[$key])) {
            return;
        }
        self::$noted[$key] = true;
        $user = wp_get_current_user();
        $log  = self::log();
        $log[] = array(
            'key'     => $key,
            'user'    => (int) $user->ID,
            'login'   => (string) $user->user_login,
            'time'    => gmdate('Y-m-d H:i:s'),
            'version' => defined('BEXP_VERSION') ? BEXP_VERSION : '',
            'text'    => md5(wp_strip_all_tags($items[$key][1])), // the text shown at that moment (language of the dashboard)
        );
        update_option(self::OPTION, array_slice($log, -self::MAX), false);
    }

    /** The log, oldest first. */
    public static function log(): array
    {
        $log = get_option(self::OPTION, array());
        return is_array($log) ? $log : array();
    }
}
