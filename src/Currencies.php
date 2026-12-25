<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Sales currencies (ISO 4217 codes). One currency for the whole site – plugin settings.
 */
final class Currencies
{
    const DEFAULT = 'PLN';

    public static function all(): array
    {
        return apply_filters('bexp_currencies', array(
            'PLN' => __('Polish złoty (PLN)', 'building-explorer'),
            'EUR' => __('Euro (EUR)', 'building-explorer'),
            'USD' => __('US dollar (USD)', 'building-explorer'),
            'GBP' => __('Pound sterling (GBP)', 'building-explorer'),
            'CHF' => __('Swiss franc (CHF)', 'building-explorer'),
            'CZK' => __('Czech koruna (CZK)', 'building-explorer'),
            'HUF' => __('Hungarian forint (HUF)', 'building-explorer'),
            'RON' => __('Romanian leu (RON)', 'building-explorer'),
            'SEK' => __('Swedish krona (SEK)', 'building-explorer'),
            'NOK' => __('Norwegian krone (NOK)', 'building-explorer'),
            'DKK' => __('Danish krone (DKK)', 'building-explorer'),
            'UAH' => __('Ukrainian hryvnia (UAH)', 'building-explorer'),
        ));
    }

    public static function current(): string
    {
        $code = Settings::get()['currency'];
        return array_key_exists($code, self::all()) ? $code : self::DEFAULT;
    }
}
