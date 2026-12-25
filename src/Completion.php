<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Completion date of a building or unit: "ready" (ready to move in) or a quarter, stored as "YYYY-Q" (e.g. "2027-4").
 * A unit without its own value takes the building's.
 */
final class Completion
{
    const META  = 'bexp_completion';
    const READY = 'ready';

    /**
     * Any input → stored code ('' = none). Accepts the meta box array {mode, q, y}, stored codes and what people type
     * in CSV files: "ready", "Ready to move in" (also translated), "Q4 2027", "4 kw. 2027", "IV kw. 2027", "4/2027", "2027 Q4".
     */
    public static function normalize($value): string
    {
        if (is_array($value)) {
            $mode = (string) ($value['mode'] ?? '');
            if ($mode === self::READY) {
                return self::READY;
            }
            if ($mode !== 'date') {
                return '';
            }
            return self::code((int) ($value['y'] ?? 0), (int) ($value['q'] ?? 0));
        }

        $raw = trim(wp_strip_all_tags((string) $value));
        if ($raw === '') {
            return '';
        }
        $lower = mb_strtolower($raw);
        foreach (array(self::READY, 'ready to move in', 'gotowe', 'gotowe do odbioru', mb_strtolower(self::label(self::READY))) as $word) {
            if ($lower === $word) {
                return self::READY;
            }
        }
        // Roman quarter numbers ("IV kw. 2027") → digits.
        $lower = preg_replace_callback('/\b(iv|iii|ii|i)\b/u', function ($m) {
            return (string) array('i' => 1, 'ii' => 2, 'iii' => 3, 'iv' => 4)[$m[1]];
        }, $lower);
        // Quarter first: "q4 2027", "4 kw. 2027", "4/2027", "q4'2027".
        if (preg_match('/^q?\s*([1-4])\D+(\d{4})$/u', $lower, $m)) {
            return self::code((int) $m[2], (int) $m[1]);
        }
        // Year first: "2027-4" (stored code), "2027 q4", "2027/4".
        if (preg_match('/^(\d{4})\s*[-\/ ]\s*q?\s*([1-4])$/u', $lower, $m)) {
            return self::code((int) $m[1], (int) $m[2]);
        }
        return '';
    }

    private static function code(int $year, int $quarter): string
    {
        return ($year >= 1990 && $year <= 2100 && $quarter >= 1 && $quarter <= 4) ? $year . '-' . $quarter : '';
    }

    /** Code → [year, quarter] (null for "ready" / none). */
    public static function parts(string $code): ?array
    {
        return preg_match('/^(\d{4})-([1-4])$/', $code, $m) ? array((int) $m[1], (int) $m[2]) : null;
    }

    /** Text shown on the site and in the panel. */
    public static function label(string $code): string
    {
        if ($code === self::READY) {
            return __('Ready to move in', 'building-explorer');
        }
        $parts = self::parts($code);
        /* translators: 1: quarter number (1–4), 2: year – completion date, e.g. Q4 2027 */
        return $parts ? sprintf(__('Q%1$d %2$d', 'building-explorer'), $parts[1], $parts[0]) : '';
    }

    /** Sort key: ready first, then by date. */
    public static function order(string $code): ?int
    {
        if ($code === self::READY) {
            return 0;
        }
        $parts = self::parts($code);
        return $parts ? $parts[0] * 10 + $parts[1] : null;
    }

    /** The unit's own value, otherwise the building's (unit → floor → building). */
    public static function for_unit(int $unit_id): string
    {
        $id = $unit_id;
        for ($i = 0; $i < 3 && $id; $i++) {
            $code = (string) get_post_meta($id, self::META, true);
            if ($code !== '') {
                return $code;
            }
            if (get_post_type($id) === PostTypes::BUILDING) {
                break;
            }
            $id = (int) get_post_field('post_parent', $id);
        }
        return '';
    }
}
