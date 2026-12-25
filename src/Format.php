<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Number formatting. Separators: custom from the settings (General › Number format: `number_thousands` / `number_decimal`),
 * and empty = default for the plugin language (admin: `admin_language`, site: `front_language`, '' = WordPress language).
 * Thousands separator same as the decimal one → non-breaking space (500 000,00).
 */
final class Format
{
    /** Setting values → character. Space = non-breaking (the number does not wrap). */
    public const THOUSANDS = array('space' => "\u{00A0}", 'dot' => '.', 'comma' => ',', 'apostrophe' => '\'', 'none' => '');
    public const DECIMALS  = array('comma' => ',', 'dot' => '.');

    /** Default separators [thousands, decimal part] by language (full code, then the language alone). */
    private const LANGUAGES = array(
        'de_CH' => array('apostrophe', 'dot'),
        'it_CH' => array('apostrophe', 'dot'),
        'fr_CH' => array('space', 'dot'),
        'es_MX' => array('comma', 'dot'),
        'en_ZA' => array('space', 'comma'),
        'pt_BR' => array('dot', 'comma'),
        // Spacja + przecinek.
        'pl' => array('space', 'comma'), 'cs' => array('space', 'comma'), 'sk' => array('space', 'comma'),
        'uk' => array('space', 'comma'), 'ru' => array('space', 'comma'), 'be' => array('space', 'comma'),
        'fr' => array('space', 'comma'), 'lt' => array('space', 'comma'), 'lv' => array('space', 'comma'),
        'et' => array('space', 'comma'), 'fi' => array('space', 'comma'), 'sv' => array('space', 'comma'),
        'nb' => array('space', 'comma'), 'nn' => array('space', 'comma'), 'hu' => array('space', 'comma'),
        'bg' => array('space', 'comma'), 'kk' => array('space', 'comma'), 'pt' => array('space', 'comma'),
        // Kropka + przecinek.
        'de' => array('dot', 'comma'), 'it' => array('dot', 'comma'), 'es' => array('dot', 'comma'),
        'nl' => array('dot', 'comma'), 'da' => array('dot', 'comma'), 'ro' => array('dot', 'comma'),
        'hr' => array('dot', 'comma'), 'sl' => array('dot', 'comma'), 'sr' => array('dot', 'comma'),
        'tr' => array('dot', 'comma'), 'id' => array('dot', 'comma'), 'el' => array('dot', 'comma'),
        'is' => array('dot', 'comma'),
        // Przecinek + kropka.
        'en' => array('comma', 'dot'), 'ja' => array('comma', 'dot'), 'zh' => array('comma', 'dot'),
        'ko' => array('comma', 'dot'), 'he' => array('comma', 'dot'), 'th' => array('comma', 'dot'),
        'hi' => array('comma', 'dot'), 'ms' => array('comma', 'dot'),
    );

    /** @var array<string, array{thousands: string, decimal: string}> */
    private static array $cache = array();

    public static function number(float $value, int $decimals = 2): string
    {
        $sep = self::separators();
        return apply_filters('bexp_format_number', number_format($value, $decimals, $sep['decimal'], $sep['thousands']), $value, $decimals);
    }

    public static function price(float $value, int $decimals = 0, ?string $currency = null): string
    {
        return self::number($value, $decimals) . "\u{00A0}" . ($currency ?? Currencies::current());
    }

    public static function area(float $value): string
    {
        return self::number($value, 2) . "\u{00A0}m²";
    }

    /**
     * Separators in the current view: {thousands, decimal} (characters) – also for JS.
     *
     * @return array{thousands: string, decimal: string}
     */
    public static function separators(?string $locale = null): array
    {
        $locale = $locale ?? self::locale();
        $t      = self::setting('number_thousands');
        $d      = self::setting('number_decimal');
        $key    = $locale . '|' . $t . '|' . $d;
        if (!isset(self::$cache[$key])) {
            $default   = self::language_default($locale);
            $thousands = self::THOUSANDS[$t] ?? $default['thousands'];
            $decimal   = self::DECIMALS[$d] ?? $default['decimal'];
            if ($thousands === $decimal) {
                $thousands = "\u{00A0}";
            }
            self::$cache[$key] = array('thousands' => $thousands, 'decimal' => $decimal);
        }
        return self::$cache[$key];
    }

    /**
     * Default separators of the language; a language not on the list – from the WordPress format (when it is the current language), otherwise 1,234.5.
     *
     * @return array{thousands: string, decimal: string}
     */
    public static function language_default(string $locale): array
    {
        $keys = self::language_keys($locale);
        if ($keys) {
            return array('thousands' => self::THOUSANDS[$keys[0]], 'decimal' => self::DECIMALS[$keys[1]]);
        }
        global $wp_locale;
        if (isset($wp_locale) && $locale === determine_locale()) {
            $decimal   = (string) $wp_locale->number_format['decimal_point'];
            $thousands = (string) $wp_locale->number_format['thousands_sep'];
            return array('thousands' => $thousands === $decimal ? "\u{00A0}" : $thousands, 'decimal' => $decimal);
        }
        return array('thousands' => ',', 'decimal' => '.');
    }

    /**
     * Setting keys [thousands, decimal] default for the language, or null (language not on the list).
     *
     * @return array{0: string, 1: string}|null
     */
    public static function language_keys(string $locale): ?array
    {
        return self::LANGUAGES[$locale] ?? self::LANGUAGES[strtolower((string) strtok($locale, '_-'))] ?? null;
    }

    /** Plugin language in the current view: chosen in the settings (admin / site) or the WordPress language. */
    public static function locale(): string
    {
        $locale = self::setting(is_admin() ? 'admin_language' : 'front_language');
        return $locale !== '' ? $locale : determine_locale();
    }

    /** A single setting straight from the option (without Settings::get() – called for every number); default ''. */
    private static function setting(string $key): string
    {
        $saved = Settings::saved();
        return isset($saved[$key]) && is_string($saved[$key]) ? $saved[$key] : '';
    }
}
