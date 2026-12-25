<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Embedded 360° tour / video: turns the link from the "Video / 360° tour" field into a frame (iframe) URL.
 *
 * Only trusted services are embedded (YouTube, Vimeo, Matterport, Kuula, 3D Estate) plus domains added in the settings
 * (`embed_hosts`); https only. Any other link stays a plain link. The frame loads only after a click
 * (viewer.js) – without a click the page does not connect to the external service.
 */
final class Embed
{
    /**
     * @return array{src: string, url: string, kind: string, provider: string}|null kind: tour | video
     */
    public static function parse(string $url): ?array
    {
        $url   = trim($url);
        $parts = wp_parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }
        $host  = strtolower(preg_replace('/^www\./', '', $parts['host']));
        $path  = $parts['path'] ?? '';
        $query = array();
        wp_parse_str($parts['query'] ?? '', $query);

        // YouTube: watch?v=, youtu.be/, shorts/, embed/ → youtube-nocookie (no tracking cookies before playback).
        $youtube = '';
        if (in_array($host, array('youtube.com', 'm.youtube.com', 'youtube-nocookie.com'), true)) {
            if (!empty($query['v'])) {
                $youtube = $query['v'];
            } elseif (preg_match('#^/(?:shorts|embed|live)/([\w-]{6,})#', $path, $m)) {
                $youtube = $m[1];
            }
        } elseif ($host === 'youtu.be' && preg_match('#^/([\w-]{6,})#', $path, $m)) {
            $youtube = $m[1];
        }
        if ($youtube !== '' && preg_match('/^[\w-]{6,20}$/', $youtube)) {
            return self::result('https://www.youtube-nocookie.com/embed/' . $youtube . '?autoplay=1&rel=0', $url, 'video', 'YouTube');
        }

        // Vimeo: vimeo.com/123, vimeo.com/123/hash (niepubliczne), player.vimeo.com/video/123.
        if (in_array($host, array('vimeo.com', 'player.vimeo.com'), true) && preg_match('#^/(?:video/)?(\d{5,})(?:/([a-f0-9]{6,}))?#', $path, $m)) {
            $src = 'https://player.vimeo.com/video/' . $m[1] . '?autoplay=1' . (!empty($m[2]) ? '&h=' . $m[2] : (!empty($query['h']) ? '&h=' . rawurlencode($query['h']) : ''));
            return self::result($src, $url, 'video', 'Vimeo');
        }

        // Matterport: my.matterport.com/show/?m=ID.
        if ($host === 'my.matterport.com' && !empty($query['m']) && preg_match('/^[\w-]{6,20}$/', $query['m'])) {
            return self::result('https://my.matterport.com/show/?m=' . $query['m'] . '&play=1', $url, 'tour', 'Matterport');
        }

        // Kuula: kuula.co/share/… (the share link is already the embed URL).
        if ($host === 'kuula.co' && strpos($path, '/share/') === 0) {
            return self::result($url, $url, 'tour', 'Kuula');
        }

        // 3D Estate (Polish tours of developer apartments, e.g. tours.3destate.pl/<investment>/<unit>.3d): the whole domain,
        // any subdomain – the tour address may change. Their server lets only the domains they add frame a tour
        // (frame-ancestors per client); otherwise the window has the "Open in a new window" link (checked 2026-12-11).
        if ($host === '3destate.pl' || substr($host, -strlen('.3destate.pl')) === '.3destate.pl') {
            return self::result($url, $url, 'tour', '3D Estate');
        }

        // Domains added in the settings (e.g. an own server with tours) – URL unchanged.
        foreach (self::extra_hosts() as $allowed) {
            if ($host === $allowed || substr($host, -strlen('.' . $allowed)) === '.' . $allowed) {
                return self::result($url, $url, 'tour', $allowed);
            }
        }
        return null;
    }

    /**
     * Extra domains from the settings (already cleaned on save).
     */
    public static function extra_hosts(): array
    {
        return array_values(array_filter((array) (Settings::get()['embed_hosts'] ?? array()), 'is_string'));
    }

    /**
     * Settings entry → list of domains: one per line, may be a full URL; without scheme, path and "www.".
     */
    public static function sanitize_hosts($raw): array
    {
        $hosts = array();
        if (is_array($raw)) { // already a list (the settings sanitizer can run twice on one save)
            $raw = implode("\n", array_map('strval', $raw));
        }
        foreach (preg_split('/[\s,]+/', (string) $raw) as $line) {
            $line = strtolower(trim($line));
            if ($line === '') {
                continue;
            }
            $host = wp_parse_url(strpos($line, '//') === false ? 'https://' . $line : $line, PHP_URL_HOST);
            $host = preg_replace('/^www\./', '', (string) $host);
            if (preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/', $host)) {
                $hosts[] = $host;
            }
        }
        return array_values(array_unique($hosts));
    }

    private static function result(string $src, string $url, string $kind, string $provider): array
    {
        return array('src' => $src, 'url' => $url, 'kind' => $kind, 'provider' => $provider);
    }
}
