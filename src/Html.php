<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Late escaping of markup built by the plugin (wordpress.org rule: everything is escaped where it is echoed).
 *
 * Helpers return HTML strings (buttons, icons, table cells, whole admin screens); the place that echoes them passes the
 * string through wp_kses() with the list of tags and attributes the plugin uses:
 *
 *     echo wp_kses($html, Html::allowed());   // plugin markup: HTML, form controls, inline SVG
 *     echo wp_kses($form, Html::form());      // form of another plugin (Contact Form 7): post HTML + form controls
 *
 * Every tag gets the global attributes (class, id, style, hidden, role, aria-*, data-*…). A new tag or attribute in the
 * plugin markup must be added here, otherwise wp_kses() silently drops it – tools/kses-audit.php (run with test-all)
 * reports every tag / attribute dropped on the tested screens.
 *
 * Not for JSON in <script> (wp_json_encode() with JSON_HEX_TAG is echoed as is) and not for file downloads (CSV / XLSX
 * are written to php://output, they are not HTML).
 */
final class Html
{
    /** @var array|null */
    private static $allowed = null;

    /** @var array|null */
    private static $form = null;

    /** Attributes allowed on every tag (data-* is a wp_kses() wildcard). */
    const GLOBAL_ATTRS = array(
        'class', 'id', 'style', 'title', 'role', 'hidden', 'tabindex', 'lang', 'dir', 'inert', 'popover', 'data-*',
        'aria-controls', 'aria-current', 'aria-describedby', 'aria-disabled', 'aria-expanded', 'aria-haspopup',
        'aria-hidden', 'aria-label', 'aria-labelledby', 'aria-live', 'aria-pressed', 'aria-selected', 'aria-modal',
        'aria-checked', 'aria-busy', 'aria-atomic', 'aria-invalid', 'aria-required', 'aria-valuenow', 'aria-valuemin',
        'aria-valuemax', 'aria-valuetext', 'aria-orientation', 'aria-roledescription', 'aria-sort', 'aria-owns',
    );

    /** Tags of the plugin markup => their own attributes (on top of GLOBAL_ATTRS). */
    const TAGS = array(
        // Text and structure.
        'a'          => array('href', 'target', 'rel', 'download', 'hreflang', 'type'),
        'abbr'       => array(),
        'article'    => array(),
        'aside'      => array(),
        'b'          => array(),
        'br'         => array(),
        'code'       => array(),
        'del'        => array('datetime'),
        'details'    => array('open', 'name'),
        'dialog'     => array('open'),
        'div'        => array(),
        'dl'         => array(),
        'dt'         => array(),
        'dd'         => array(),
        'em'         => array(),
        'figure'     => array(),
        'figcaption' => array(),
        'footer'     => array(),
        'h1'         => array(),
        'h2'         => array(),
        'h3'         => array(),
        'h4'         => array(),
        'h5'         => array(),
        'h6'         => array(),
        'header'     => array(),
        'hr'         => array(),
        'i'          => array(),
        'img'        => array('src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority'),
        'kbd'        => array(),
        'li'         => array('value'),
        'main'       => array(),
        'mark'       => array(),
        'nav'        => array(),
        'ol'         => array('start', 'reversed', 'type'),
        'p'          => array(),
        'progress'   => array('max', 'value'),
        's'          => array(),
        'section'    => array(),
        'small'      => array(),
        'span'       => array(),
        'strong'     => array(),
        'sub'        => array(),
        'summary'    => array(),
        'sup'        => array(),
        'template'   => array(),
        'time'       => array('datetime'),
        'u'          => array(),
        'ul'         => array(),
        // Tables.
        'table'      => array(),
        'caption'    => array(),
        'colgroup'   => array('span'),
        'col'        => array('span'),
        'thead'      => array(),
        'tbody'      => array(),
        'tfoot'      => array(),
        'tr'         => array(),
        'th'         => array('scope', 'colspan', 'rowspan', 'headers', 'abbr'),
        'td'         => array('colspan', 'rowspan', 'headers'),
        // Forms.
        'form'       => array('action', 'method', 'enctype', 'novalidate', 'autocomplete', 'target', 'name', 'accept-charset'),
        'fieldset'   => array('disabled', 'form', 'name'),
        'legend'     => array(),
        'label'      => array('for', 'form'),
        'input'      => array(
            'type', 'name', 'value', 'checked', 'disabled', 'readonly', 'required', 'placeholder', 'min', 'max', 'step',
            'maxlength', 'minlength', 'size', 'pattern', 'inputmode', 'autocomplete', 'list', 'multiple', 'accept',
            'form', 'autofocus', 'src', 'alt', 'width', 'height', 'spellcheck',
        ),
        'select'     => array('name', 'disabled', 'required', 'multiple', 'size', 'form', 'autocomplete', 'autofocus'),
        'optgroup'   => array('label', 'disabled'),
        'option'     => array('value', 'selected', 'disabled', 'label'),
        'textarea'   => array('name', 'rows', 'cols', 'disabled', 'readonly', 'required', 'placeholder', 'maxlength', 'minlength', 'form', 'wrap', 'autocomplete', 'spellcheck', 'autofocus'),
        'button'     => array('type', 'name', 'value', 'disabled', 'form', 'formaction', 'formnovalidate', 'popovertarget', 'popovertargetaction', 'autofocus'),
        'output'     => array('for', 'form', 'name'),
        'datalist'   => array(),
        // Inline SVG (icons, sketches). Attribute names are compared in lower case (viewBox → viewbox), browsers restore the case.
        'svg'        => array('viewbox', 'width', 'height', 'xmlns', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'focusable', 'preserveaspectratio', 'x', 'y', 'opacity'),
        'g'          => array('fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'transform', 'opacity', 'fill-opacity', 'stroke-dasharray'),
        'path'       => array('d', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'fill-opacity', 'fill-rule', 'clip-rule', 'opacity', 'transform', 'vector-effect'),
        'rect'       => array('x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'stroke-dasharray', 'fill-opacity', 'opacity', 'transform', 'vector-effect'),
        'circle'     => array('cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'stroke-dasharray', 'fill-opacity', 'opacity', 'transform', 'vector-effect'),
        'ellipse'    => array('cx', 'cy', 'rx', 'ry', 'fill', 'stroke', 'stroke-width', 'fill-opacity', 'opacity', 'transform'),
        'line'       => array('x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-dasharray', 'opacity', 'transform'),
        'polyline'   => array('points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'opacity', 'transform'),
        'polygon'    => array('points', 'fill', 'stroke', 'stroke-width', 'stroke-linejoin', 'stroke-dasharray', 'fill-opacity', 'opacity', 'transform', 'vector-effect'),
        'text'       => array('x', 'y', 'dx', 'dy', 'fill', 'font-size', 'font-weight', 'text-anchor', 'dominant-baseline', 'transform'),
        'tspan'      => array('x', 'y', 'dx', 'dy', 'fill', 'font-size', 'font-weight'),
        'title'      => array(),
        'defs'       => array(),
        'image'      => array('href', 'x', 'y', 'width', 'height', 'preserveaspectratio', 'opacity'),
    );

    /** Plugin markup: HTML of the plugin screens and front, form controls, inline SVG. */
    public static function allowed(): array
    {
        if (self::$allowed === null) {
            self::$allowed = self::build(self::TAGS);
        }
        return self::$allowed;
    }

    /**
     * A form of another plugin (Contact Form 7 shortcode output): post HTML plus form controls. Filter
     * "bexp_form_allowed_html" for fields of add-ons that use other tags.
     */
    public static function form(): array
    {
        if (self::$form === null) {
            $form  = array_intersect_key(self::TAGS, array_flip(array('form', 'fieldset', 'legend', 'label', 'input', 'select', 'optgroup', 'option', 'textarea', 'button', 'output', 'datalist', 'progress', 'svg', 'g', 'path', 'rect', 'circle')));
            $merge = wp_kses_allowed_html('post');
            foreach (self::build($form) as $tag => $attrs) {
                $merge[$tag] = array_merge($merge[$tag] ?? array(), $attrs);
            }
            // Our global attributes on every tag too (CF7: <p role="status" aria-live="polite" aria-atomic="true">).
            $global = array_fill_keys(self::GLOBAL_ATTRS, true);
            foreach ($merge as $tag => $attrs) {
                $merge[$tag] = is_array($attrs) ? array_merge($global, $attrs) : $global;
            }
            self::$form = (array) apply_filters('bexp_form_allowed_html', $merge);
        }
        return self::$form;
    }

    /** Tag => attribute list to the wp_kses() format (attribute => true), with the global attributes. */
    private static function build(array $tags): array
    {
        $out = array();
        foreach ($tags as $tag => $attrs) {
            $out[$tag] = array_fill_keys(array_merge(self::GLOBAL_ATTRS, $attrs), true);
        }
        return $out;
    }
}
