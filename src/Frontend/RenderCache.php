<?php

namespace Bexp\Frontend;

use Bexp\Availability;
use Bexp\Settings;

defined('ABSPATH') || exit;

/**
 * Ready HTML of the plan / units list for guests (large developments: a list of 500 units = ~1.5 s of rendering).
 *
 * - Guests only: logged-in users get e.g. "Edit" links, and the Appearance preview changes settings on the fly.
 * - Key: kind + block arguments, data version (Availability::VERSION_OPTION – bumped on every
 *   change of units / floors / buildings / estates, import, outlines), plugin settings,
 *   language, site URL, plugin version and the template files used (also overridden in the theme – path + modification time).
 * - Instance numbers in the HTML (bexp-viewer-N, bexp-units-N) are replaced on read – the same block can be
 *   on the page a second time or next to another one.
 * - Stored in a transient, compressed (HTML ~10× smaller). Invalidation deletes old entries from the database (flush()).
 * - Disable: add_filter('bexp_render_cache', '__return_false');
 */
final class RenderCache
{
    const PREFIX = 'bexp_html_';
    const TTL    = DAY_IN_SECONDS;

    public static function enabled(): bool
    {
        return !is_user_logged_in() && !is_admin() && !is_customize_preview() && (bool) apply_filters('bexp_render_cache', true);
    }

    /**
     * Returns HTML from the cache or renders and stores it.
     *
     * @param string   $kind      e.g. viewer, units
     * @param array    $args      everything the result depends on (block arguments)
     * @param string[] $templates names of the templates used for rendering (e.g. viewer.php)
     * @param array    $ids       [id prefix => instance number in this request], e.g. ['bexp-viewer' => 2]
     * @param callable $render    render without the cache (called when there is no entry)
     * @param callable|null $on_hit side effects of the skipped render (e.g. enqueuing the list scripts)
     */
    public static function remember(string $kind, array $args, array $templates, array $ids, callable $render, ?callable $on_hit = null): string
    {
        if (!self::enabled()) {
            return $render();
        }

        $key    = self::key($kind, $args, $templates);
        $cached = get_transient($key);
        if (is_array($cached) && isset($cached['html'], $cached['ids'])) {
            $html = self::unpack((string) $cached['html']);
            if ($html !== null) {
                if ($on_hit) {
                    $on_hit();
                }
                return self::renumber($html, (array) $cached['ids'], $ids);
            }
        }

        $html = $render();
        if ($html !== '') {
            set_transient($key, array('html' => self::pack($html), 'ids' => $ids), self::TTL);
        }
        return $html;
    }

    /**
     * Deletes stored HTML from the database (the version in the key invalidates it anyway – this only frees space).
     * With an external object cache the entries expire by themselves (TTL).
     */
    public static function purge(): void
    {
        global $wpdb;
        if (wp_using_ext_object_cache()) {
            return;
        }
        $like = $wpdb->esc_like('_transient_' . self::PREFIX) . '%';
        $time = $wpdb->esc_like('_transient_timeout_' . self::PREFIX) . '%';
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $like, $time)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    private static function key(string $kind, array $args, array $templates): string
    {
        $files = array();
        foreach ($templates as $name) {
            $file          = Templates::locate($name);
            $files[$name]  = array($file, is_readable($file) ? (int) filemtime($file) : 0);
        }

        $parts = array(
            $kind,
            $args,
            (int) get_option(Availability::VERSION_OPTION, 0),
            get_option(Settings::OPTION),
            determine_locale(),
            home_url('/'),
            (string) get_option('permalink_structure'),
            BEXP_VERSION,
            $files,
        );
        
        return self::PREFIX . md5(serialize($parts)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
    }

    /**
     * bexp-viewer-3 from the stored entry → bexp-viewer-1 in this request (only prefixes and numbers from the entry).
     */
    private static function renumber(string $html, array $stored, array $current): string
    {
        $map = array();
        foreach ($stored as $prefix => $number) {
            if (isset($current[$prefix]) && (int) $current[$prefix] !== (int) $number) {
                $map[$prefix . '-' . (int) $number] = $prefix . '-' . (int) $current[$prefix];
            }
        }
        if (!$map) {
            return $html;
        }
        $pattern = '/(?<![\w-])(' . implode('|', array_map(function ($from) {
            return preg_quote($from, '/');
        }, array_keys($map))) . ')(?!\d)/';
        return (string) preg_replace_callback($pattern, function ($m) use ($map) {
            return $map[$m[1]];
        }, $html);
    }

    /**
     * Compressed HTML is binary – base64 keeps it safe in the options table (this is cached markup, not code).
     */
    private static function pack(string $html): string
    {
        return function_exists('gzcompress') ? 'z:' . base64_encode(gzcompress($html, 6)) : 'p:' . $html;
    }

    private static function unpack(string $data): ?string
    {
        if (strpos($data, 'p:') === 0) {
            return substr($data, 2);
        }
        if (strpos($data, 'z:') === 0 && function_exists('gzuncompress')) {
            $html = gzuncompress((string) base64_decode(substr($data, 2), true));
            return $html === false ? null : $html;
        }
        return null;
    }
}
