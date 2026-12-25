<?php

namespace Bexp\Admin;

use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * "Where will it show up": a small drawing under fields whose name alone does not tell it. Only while the field is empty
 * (assets/admin/admin.js initFieldHints() hides it as soon as something is filled in or chosen). Obvious fields (area,
 * rooms, price, number, status…) have none.
 */
final class FieldHints
{
    public static function get(string $key, string $post_type): string
    {
        $hint = self::hint($key, $post_type);
        if (!$hint) {
            return '';
        }
        return '<div class="bexp-hint" data-bexp-hint>' . self::drawing($hint[0]) . '<span><b>' . esc_html__('On the site', 'building-explorer') . '</b>' . esc_html($hint[1]) . '</span></div>';
    }

    /** [drawing, caption] or null. */
    private static function hint(string $key, string $post_type): ?array
    {
        $unit = $post_type === PostTypes::UNIT;
        switch ($key) {
            case 'bexp_plan_note':
                return array('tooltip', __('A text in the tooltip, when the mouse is over this area on the plan.', 'building-explorer'));
            case 'bexp_plan_lock':
                return array('lock', __('A locked building is visible on the plan, but a click does nothing.', 'building-explorer'));
            case 'bexp_video_url':
                return $unit
                    ? array('video', __('A player in the unit details.', 'building-explorer'))
                    : array('tour', __('A button in the top right corner of the plan.', 'building-explorer'));
            case 'bexp_prospectus_pdf':
            case 'bexp_card_pdf':
                return array('pdf', __('A document to open in the unit details.', 'building-explorer'));
            case 'bexp_plan_image':
                return $unit ? array('unitplan', __('A large drawing at the top of the unit details.', 'building-explorer')) : null; // other levels: Sample::example()
            case 'bexp_gallery':
                return array('gallery', __('Small pictures under the main one in the unit details.', 'building-explorer'));
            case 'bexp_investment_page':
                return array('back', __('A “back to the development” link on the unit page.', 'building-explorer'));
            case 'bexp_price_promo':
                return array('promoprice', __('The new price, with the regular one crossed out.', 'building-explorer'));
            case 'bexp_promo':
            case 'bexp_promo_label':
                return array('badge', __('A badge on the unit in the list and in its details.', 'building-explorer'));
            case 'bexp_price_lowest':
                return array('info', __('An (i) next to the price with this amount.', 'building-explorer'));
            case 'bexp_standards':
                return array('standards', __('A section with the finish options in the unit details.', 'building-explorer'));
            case 'bexp_sellers':
                return array('seller', __('The contact person at the bottom of the unit details.', 'building-explorer'));
        }
        return null;
    }

    /** Fixed SVG: grey = the page, blue = the thing this field adds. */
    private static function drawing(string $name): string
    {
        $window = '<path d="M18 8h60v48H18z" fill="#fff" stroke="#8c8f94"/>';
        $photo  = '<path d="M24 14h48v22H24z" fill="#dcdcde"/>';
        $lines  = '<path d="M24 42h30M24 48h22" stroke="#c3c4c7" stroke-width="3"/>';
        $house  = '<path d="M22 20h30v36H22z" fill="#c3c4c7"/>';
        $blue   = 'fill="#2271b1"';
        $soft   = 'fill="#2271b1" fill-opacity=".25" stroke="#2271b1"';
        $art    = array(
            'tooltip'    => $house . '<path d="M22 32h30v12H22z" ' . $soft . '/><path d="M46 8h42v20H62l-8 8v-8h-8z" ' . $blue . '/><path d="M52 15h30M52 21h20" stroke="#fff" stroke-width="2"/>',
            'lock'       => $house . '<path d="M58 30h24v20H58z" ' . $blue . '/><path d="M63 30v-6a7 7 0 0114 0v6" fill="none" stroke="#2271b1" stroke-width="3"/><circle cx="70" cy="40" r="3" fill="#fff"/>',
            'tour'       => '<path d="M10 10h76v46H10z" fill="#dcdcde"/><path d="M52 15h29v11H52z" ' . $blue . '/><path d="M57 18l5 3-5 2z" fill="#fff"/><path d="M65 21h12" stroke="#fff" stroke-width="2"/>',
            'video'      => $window . '<path d="M24 14h48v30H24z" ' . $soft . '/><path d="M43 22l14 7-14 7z" ' . $blue . '/>',
            'pdf'        => $window . $photo . '<path d="M24 41h34v10H24z" ' . $blue . '/><path d="M29 46h14M50 43v6m-3-3l3 3 3-3" fill="none" stroke="#fff" stroke-width="2"/>',
            'unitplan'   => $window . '<path d="M24 14h48v28H24zM44 14v18M24 32h28" fill="none" stroke="#2271b1" stroke-width="2"/><path d="M24 48h30" stroke="#c3c4c7" stroke-width="3"/>',
            'gallery'    => $window . $photo . '<path d="M24 40h14v11H24zM41 40h14v11H41zM58 40h14v11H58z" ' . $soft . '/>',
            'back'       => $window . '<path d="M24 18h26" stroke="#2271b1" stroke-width="3"/><path d="M29 13l-5 5 5 5" fill="none" stroke="#2271b1" stroke-width="2"/><path d="M24 28h48v16H24z" fill="#dcdcde"/><path d="M24 50h28" stroke="#c3c4c7" stroke-width="3"/>',
            'promoprice' => $window . $photo . '<path d="M24 45h18" stroke="#8c8f94" stroke-width="5"/><path d="M22 45h22" stroke="#1d2327" stroke-width="1.5"/><path d="M48 45h24" stroke="#2271b1" stroke-width="7"/>',
            'badge'      => $window . $photo . '<path d="M24 14h28v11H24z" ' . $blue . '/><path d="M29 20h18" stroke="#fff" stroke-width="2"/>' . $lines,
            'info'       => $window . $photo . '<path d="M24 46h28" stroke="#8c8f94" stroke-width="6"/><circle cx="62" cy="46" r="7" ' . $blue . '/><path d="M62 45v5M62 42v1.5" stroke="#fff" stroke-width="2"/>',
            'standards'  => $window . '<path d="M24 14h48" stroke="#c3c4c7" stroke-width="3"/><path d="M24 22h22v28H24zM50 22h22v28H50z" ' . $soft . '/>',
            'seller'     => $window . '<path d="M24 14h48v14H24z" fill="#dcdcde"/><circle cx="34" cy="40" r="7" ' . $blue . '/><path d="M46 37h26M46 44h18" stroke="#2271b1" stroke-width="3"/>',
        );
        return '<svg viewBox="0 0 96 64" width="96" height="64" aria-hidden="true" focusable="false"><rect x="1" y="1" width="94" height="62" rx="3" fill="#f6f7f7" stroke="#dcdcde"/>' . $art[$name] . '</svg>';
    }
}
