<?php

namespace Bexp\Frontend;

use Bexp\Hierarchy;
use Bexp\PostTypes;
use Bexp\Settings;

defined('ABSPATH') || exit;

/**
 * Unit enquiry: a button in the unit details + one window with the form (shortcode from the settings, e.g. Contact Form 7).
 *
 * The form is rendered once per page in the footer (CF7 scripts initialize it normally); the button only opens it
 * and writes the unit data into the `bexp-unit` field (in CF7: [hidden bexp-unit], in the mail body: [bexp-unit]).
 */
final class Contact
{
    /** Form field that receives the unit's name, location and URL. */
    const FIELD = 'bexp-unit';

    private static $needed = false;

    public function hooks(): void
    {
        add_action('wp_footer', array($this, 'render_dialog'), 5);
    }

    public static function shortcode(): string
    {
        return trim((string) Settings::get()['contact_shortcode']);
    }

    /** form = the enquiry form | text = a contact text (e-mail, phone…) in the same window instead of the form. */
    public static function mode(): string
    {
        return (Settings::get()['contact_mode'] ?? 'form') === 'text' ? 'text' : 'form';
    }

    /** The contact text (HTML), '' = none – only text without any visible content counts as empty. */
    public static function text(): string
    {
        $text = trim((string) (Settings::get()['contact_text'] ?? ''));
        return trim(wp_strip_all_tags($text)) === '' ? '' : $text;
    }

    /**
     * Formularz ustawiony, a jego shortcode istnieje (wtyczka formularzy aktywna).
     */
    public static function enabled(): bool
    {
        if (self::mode() === 'text') {
            return self::text() !== '';
        }
        $shortcode = self::shortcode();
        return $shortcode !== '' && preg_match('/^\[([a-zA-Z0-9_-]+)/', $shortcode, $m) && shortcode_exists($m[1]);
    }

    /**
     * A page where the unit window can open – the form window goes into the footer.
     */
    public static function require_dialog(): void
    {
        if (self::enabled()) {
            self::$needed = true;
        }
    }

    /**
     * Whether to show "Ask about this unit" for a unit with this status: never for sold and unavailable ones,
     * for reserved ones – depending on the `contact_reserved` setting.
     */
    public static function allowed_for(string $status): bool
    {
        if ($status === 'sold' || $status === 'unavailable') {
            return false;
        }
        return $status !== 'reserved' || !empty(Settings::get()['contact_reserved']);
    }

    /**
     * "Ask about this unit" button (empty when the form is not set or the unit status excludes it).
     *
     * @param array $unit data from UnitData::get()
     */
    public static function button(array $unit, string $class = ''): string
    {
        if (!self::enabled() || !self::allowed_for((string) $unit['statusKey'])) {
            return '';
        }
        self::require_dialog();

        $info = self::info($unit);
        $text = function (string $value): string {
            return html_entity_decode($value, ENT_QUOTES, 'UTF-8');
        };

        // Form field content (goes into the mail), e.g.: "Development: Test estate | Unit: Apartment A1 | Number: A1 |
        // ID lokalu: 1024 | Budynek A, Parter | 45,50 m², 2 pokoje | Cena: 500 000 PLN | https://…”.
        $where   = implode(', ', array_filter(array($info['building'], $info['level'])));
        $details = implode(', ', array_filter(array($info['area'], $info['rooms'])));
        $summary = implode(' | ', array_filter(array(
            $info['investment'] !== '' ? __('Investment', 'building-explorer') . ': ' . $info['investment'] : '',
            __('Unit', 'building-explorer') . ': ' . $info['title'],
            $info['number'] !== '' ? __('Number', 'building-explorer') . ': ' . $info['number'] : '',
            $info['externalId'] !== '' ? __('Unit ID', 'building-explorer') . ': ' . $info['externalId'] : '',
            $where,
            $details,
            $info['price'] !== '' ? __('Price', 'building-explorer') . ': ' . $info['price'] : '',
            $unit['permalink'],
        )));

        return '<button type="button" class="' . esc_attr(trim('bexp-unit__contact ' . $class)) . '"'
            . ' data-bexp-contact="' . (int) $unit['id'] . '"'
            . ' data-title="' . esc_attr($text($info['title'])) . '"'
            . ' data-info="' . esc_attr((string) wp_json_encode(array_map($text, $info))) . '"'
            . ' data-summary="' . esc_attr($text($summary)) . '">'
            . esc_html__('Ask about this unit', 'building-explorer')
            . '</button>';
    }

    /**
     * Unit data for the enquiry window header: development (estate, without one the building), building, floor, type,
     * area, rooms, price, status and a thumbnail of the main image.
     */
    private static function info(array $unit): array
    {
        $investment = '';
        $building   = '';
        foreach (Hierarchy::ancestors($unit['id']) as $post) {
            if ($post->post_type === PostTypes::ESTATE) {
                $investment = get_the_title($post);
            } elseif ($post->post_type === PostTypes::BUILDING) {
                $building = get_the_title($post);
            }
        }
        if ($investment === '') { // a building without an estate is a development in itself
            $investment = $building;
            $building   = '';
        }
        $main = $unit['media'][0] ?? null;

        return array(
            'investment' => $investment,
            'title'      => $unit['title'],
            'number'     => (string) ($unit['number'] ?? ''),
            'externalId' => (string) get_post_meta($unit['id'], 'bexp_external_id', true),
            'type'       => $unit['typeLabel'] ?? '',
            'building'   => $building,
            'level'      => $unit['level'] ?? '',
            'area'       => $unit['area'] ?? '',
            'rooms'      => ($unit['rooms'] ?? '') !== '' ? sprintf(
                /* translators: %d: number of rooms */
                _n('%d room', '%d rooms', (int) $unit['rooms'], 'building-explorer'),
                (int) $unit['rooms']
            ) : '',
            'roomsCount' => (string) ($unit['rooms'] ?? ''),
            'price'      => $unit['price'] ?? '',
            'status'     => $unit['status']['label'] ?? '',
            'image'      => $main ? (string) wp_get_attachment_image_url($main['id'], 'medium') : '',
            'plan'       => $main && $main['plan'] ? '1' : '',
            'link'       => (string) ($unit['permalink'] ?? ''),
        );
    }

    public function render_dialog(): void
    {
        if (!self::$needed || is_admin()) {
            return;
        }
        // Contact text: the placeholders {unit} / {link} are filled by viewer.js (contactModal) from the <template> for each unit.
        $text = self::mode() === 'text' ? self::text() : '';
        $form = $text === '' ? do_shortcode(self::shortcode()) : '';
        if (trim($form) === '' && $text === '') {
            return;
        }
        ?>
        <dialog class="bexp-contact" aria-labelledby="bexp-contact-title">
            <div class="bexp-contact__inner">
                <button type="button" class="bexp-contact__close" aria-label="<?php echo esc_attr__('Close', 'building-explorer'); ?>">&times;</button>
                <?php // The header is filled by viewer.js (contactModal) with the unit data from the button (data-info). ?>
                <header class="bexp-contact__header">
                    <p class="bexp-contact__eyebrow"><?php echo esc_html__('Ask about the unit', 'building-explorer'); ?></p>
                    <div class="bexp-contact__unit">
                        <figure class="bexp-contact__image" hidden><img src="data:," alt=""></figure>
                        <div class="bexp-contact__unit-text">
                            <p class="bexp-contact__investment"></p>
                            <h2 class="bexp-contact__title" id="bexp-contact-title"></h2>
                            <p class="bexp-contact__location"></p>
                        </div>
                    </div>
                    <dl class="bexp-contact__facts">
                        <div data-key="area"><dt><?php echo esc_html__('Area', 'building-explorer'); ?></dt><dd></dd></div>
                        <div data-key="rooms"><dt><?php echo esc_html__('Rooms', 'building-explorer'); ?></dt><dd></dd></div>
                        <div data-key="level"><dt><?php echo esc_html__('Floor', 'building-explorer'); ?></dt><dd></dd></div>
                        <div data-key="price"><dt><?php echo esc_html__('Price', 'building-explorer'); ?></dt><dd></dd></div>
                    </dl>
                </header>
                <?php if ($text !== '') : ?>
                    <div class="bexp-contact__text" aria-live="polite"></div>
                    <template class="bexp-contact__text-src"><?php echo wp_kses_post(wpautop($text)); ?></template>
                <?php else : ?>
                    <div class="bexp-contact__form">
                        <?php echo wp_kses($form, \Bexp\Html::form()); ?>
                    </div>
                <?php endif; ?>
            </div>
        </dialog>
        <?php
    }
}
