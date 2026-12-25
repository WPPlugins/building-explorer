<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Getting along with popular plugins on the site (checked on a clean install 2026-12-10 – docs/testy.md › Zgodność).
 *
 * - Speed plugins that delay JavaScript until the first interaction (LiteSpeed Cache "Load JS Deferred: Delayed",
 *   WP Rocket "Delay JavaScript execution"): without this the plan stays empty until the visitor moves the mouse.
 *   Our scripts are small and need nothing else, so they get the "do not delay" marks: data-no-defer (LiteSpeed)
 *   and nowprocket (WP Rocket) – on the file and on its inline data (bexpViewer, bexpUnits …).
 * - Consent plugins that block scripts by their text (Complianz): the plan data (<script type="application/json">)
 *   contains the tour / video link, so it was taken for a YouTube script and broken. Our data scripts are whitelisted.
 *   Consent itself is respected in viewer.js (bexpConsent) – a tour / video loads only with consent.
 */
final class Compat
{
    /** Our front-end script handles. */
    const SCRIPTS = array('bexp-viewer', 'bexp-units', 'bexp-nouislider');

    public function hooks(): void
    {
        add_filter('script_loader_tag', array($this, 'no_delay'), 10, 2);
        add_filter('wp_inline_script_attributes', array($this, 'no_delay_inline'));
        add_filter('cmplz_whitelisted_script_tags', array($this, 'complianz'));
    }

    /** <script src> of our handles (with their before / after parts): not delayed. */
    public function no_delay($tag, $handle)
    {
        if (!in_array($handle, self::SCRIPTS, true) || strpos((string) $tag, 'data-no-defer') !== false) {
            return $tag;
        }
        return preg_replace('/<script\b/', '<script data-no-defer="1" nowprocket', (string) $tag);
    }

    /** Inline data of our handles (id "bexp-viewer-js-extra" …): not delayed either, the script needs it first. */
    public function no_delay_inline($attributes)
    {
        $id = (string) ($attributes['id'] ?? '');
        if (preg_match('/^(' . implode('|', array_map('preg_quote', self::SCRIPTS)) . ')-js-(extra|before|after|translations)$/', $id)) {
            $attributes['data-no-defer'] = '1';
            $attributes['nowprocket']    = true;
        }
        return $attributes;
    }

    /** Complianz: script tags containing one of these strings are never blocked. */
    public function complianz($tags)
    {
        $tags   = (array) $tags;
        $tags[] = 'bexp-viewer__data';
        $tags[] = 'bexp-units__data';
        return $tags;
    }
}
