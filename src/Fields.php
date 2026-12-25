<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Field (meta) definitions for every type – one source for meta registration,
 * meta boxes and sanitization.
 *
 * Field types: text, url, number, integer, select, multicheck, image, file, gallery, posts (choice of posts of a type), polygon.
 * Groups (meta box): details, media, hidden (saved by the outline editor).
 */
final class Fields
{
    public function hooks(): void
    {
        add_action('init', array($this, 'register_meta'), 20);
    }

    public static function definitions(string $post_type): array
    {
        $polygon = array(
            'type'  => 'polygon',
            'label' => __('Outline on parent plan', 'building-explorer'),
            'group' => 'hidden',
        );

        switch ($post_type) {
            case PostTypes::ESTATE:
                return array(
                    'bexp_investment_page' => array(
                        'type'        => 'page',
                        'label'       => __('Investment page', 'building-explorer'),
                        'description' => __('The link to the page with the embedded estate is required, because unit pages link back to it.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_plan_image' => array(
                        'type'        => 'image',
                        'label'       => __('Aerial view', 'building-explorer'),
                        'description' => __('Buildings are outlined on this image.', 'building-explorer'),
                        'group'       => 'media',
                    ),
                    'bexp_prospectus_pdf' => array(
                        'type'        => 'file',
                        'label'       => __('Information prospectus (PDF)', 'building-explorer'),
                        'description' => __('Shown with every unit of the estate, unless its building has its own prospectus.', 'building-explorer'),
                        'mime'        => 'application/pdf',
                        'group'       => 'media',
                    ),
                    'bexp_video_url' => array(
                        'type'        => 'url',
                        'label'       => __('Video / 360° tour URL', 'building-explorer'),
                        'description' => __('A “360° tour” button above the plan.', 'building-explorer'),
                        'embed_hosts' => true,
                        'group'       => 'media',
                    ),
                    'bexp_sellers'    => array(
                        'type'        => 'posts',
                        'post_type'   => PostTypes::SELLER,
                        'label'       => __('Salespeople', 'building-explorer'),
                        'description' => __('Shown in the details of every unit of this estate, unless the building or the unit has its own selection.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                );

            case PostTypes::BUILDING:
                return array(
                    'bexp_floors_above' => array(
                        'type'        => 'integer',
                        'label'       => __('Above-ground storeys', 'building-explorer'),
                        'description' => __('Including the ground floor, e.g. 4 = ground floor + 3 floors.', 'building-explorer'),
                        'min'         => 1,
                        'group'       => 'details',
                    ),
                    'bexp_floors_below' => array(
                        'type'        => 'integer',
                        'label'       => __('Underground storeys', 'building-explorer'),
                        'description' => __('E.g. 1 for an underground garage.', 'building-explorer'),
                        'min'         => 0,
                        'group'       => 'details',
                    ),
                    'bexp_completion' => array(
                        'type'        => 'completion',
                        'label'       => __('Completion', 'building-explorer'),
                        'description' => __('Shown with every unit in this building, unless the unit has its own date.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    // On the plan: open (can be entered) or locked (shown, cannot be entered – e.g. a later stage).
                    'bexp_plan_lock'  => array(
                        'type'        => 'select',
                        'label'       => __('On the plan', 'building-explorer'),
                        'options'     => array(
                            ''       => __('Open – can be entered', 'building-explorer'),
                            'locked' => __('Locked – shown, cannot be entered', 'building-explorer'),
                        ),
                        'default'     => '',
                        'description' => __('A locked building stays on the plan, but clicking it does nothing – e.g. a stage not yet on sale. Add the reason in the information below.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_plan_note'  => array(
                        'type'        => 'text',
                        'label'       => __('Information on the plan', 'building-explorer'),
                        'description' => __('Shown in the tooltip over this building on the plan, e.g. “Available in the next stage”. Leave empty for none.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_investment_page' => array(
                        'type'        => 'page',
                        'label'       => __('Investment page', 'building-explorer'),
                        'description' => __('The page with the plan of this building. Unit pages have a link back – here you choose where it leads.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_plan_image' => array(
                        'type'        => 'image',
                        'label'       => __('Elevation view', 'building-explorer'),
                        'description' => __('Floors are outlined on this image.', 'building-explorer'),
                        'group'       => 'media',
                    ),
                    'bexp_prospectus_pdf' => array(
                        'type'        => 'file',
                        'label'       => __('Information prospectus (PDF)', 'building-explorer'),
                        'description' => __('Shown with every unit in this building.', 'building-explorer'),
                        'mime'        => 'application/pdf',
                        'group'       => 'media',
                    ),
                    'bexp_video_url' => array(
                        'type'        => 'url',
                        'label'       => __('Video / 360° tour URL', 'building-explorer'),
                        'description' => __('A “360° tour” button above the plan.', 'building-explorer'),
                        'embed_hosts' => true,
                        'group'       => 'media',
                    ),
                    'bexp_standards'  => array(
                        'type'        => 'posts',
                        'post_type'   => PostTypes::STANDARD,
                        'label'       => __('Finish standards', 'building-explorer'),
                        'description' => __('Shown with every apartment in this building, unless the unit has its own selection.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_sellers'    => array(
                        'type'        => 'posts',
                        'post_type'   => PostTypes::SELLER,
                        'label'       => __('Salespeople', 'building-explorer'),
                        'description' => __('Shown in the details of every unit in this building, unless the unit has its own selection. Empty = the salespeople of the estate.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_polygon'    => $polygon,
                );

            case PostTypes::FLOOR:
                return array(
                    'bexp_level'      => array(
                        'type'        => 'level',
                        'label'       => __('Storey', 'building-explorer'),
                        'description' => __('The list follows the number of storeys set in the building.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_plan_image' => array(
                        'type'        => 'image',
                        'label'       => __('Floor plan', 'building-explorer'),
                        'description' => __('Units are outlined on this image.', 'building-explorer'),
                        'group'       => 'media',
                    ),
                    'bexp_plan_note'  => array(
                        'type'        => 'text',
                        'label'       => __('Information on the plan', 'building-explorer'),
                        'description' => __('Shown in the tooltip over this floor on the plan, e.g. “Commercial units on the ground floor”. Leave empty for none.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_polygon'    => $polygon,
                );

            case PostTypes::UNIT:
                $currency = Currencies::current();
                return array(
                    'bexp_number'       => array(
                        'type'        => 'text',
                        'label'       => __('Unit number', 'building-explorer'),
                        'description' => __('Used to sort the units list (A2 before A10) and sent with enquiries. The name shown on the site is the title of this entry (at the top).', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    // ID from an external system (e.g. VOX) – optional, never assigned automatically, unique.
                    'bexp_external_id'  => array(
                        'type'        => 'text',
                        'label'       => __('Unit ID', 'building-explorer'),
                        'description' => __('Optional – ID of the unit in an external system (e.g. VOX), usually a number. Must be unique. The import uses it to find the unit.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_unit_type'    => array(
                        'type'    => 'select',
                        'label'   => __('Unit type', 'building-explorer'),
                        'options' => UnitTypes::options(),
                        'default' => UnitTypes::DEFAULT,
                        'group'   => 'details',
                    ),
                    'bexp_status'       => array(
                        'type'    => 'select',
                        'label'   => __('Status', 'building-explorer'),
                        'options' => Statuses::options(),
                        'default' => Statuses::DEFAULT,
                        'group'   => 'details',
                    ),
                    'bexp_area'         => array(
                        'type'   => 'number',
                        'label'  => __('Area', 'building-explorer'),
                        'suffix' => 'm²',
                        'group'  => 'details',
                    ),
                    'bexp_rooms'        => array(
                        'type'  => 'integer',
                        'label' => __('Rooms', 'building-explorer'),
                        'min'   => 0,
                        'group' => 'details',
                    ),
                    'bexp_price'        => array(
                        'type'   => 'number',
                        'label'  => __('Price', 'building-explorer'),
                        'suffix' => $currency,
                        'group'  => 'details',
                    ),
                    // Data only (import / export) – the site shows the gross price (bexp_price).
                    'bexp_price_net'    => array(
                        'type'        => 'number',
                        'label'       => __('Net price', 'building-explorer'),
                        'suffix'      => $currency,
                        'group'       => 'details',
                        'description' => __('Not shown on the site – the price above (gross) is shown.', 'building-explorer'),
                    ),
                    // Promotion: shown on the site instead of the price above, with the regular price struck through (UnitData::current_price()).
                    'bexp_price_promo'  => array(
                        'type'        => 'number',
                        'label'       => __('Promotional price', 'building-explorer'),
                        'suffix'      => $currency,
                        'group'       => 'details',
                        'description' => __('Shown on the site instead of the price, with the regular price crossed out. Leave empty when there is no promotion.', 'building-explorer'),
                    ),
                    // Highlight on the list / in the unit window (UnitData::promo()).
                    'bexp_promo'        => array(
                        'type'        => 'select',
                        'label'       => __('Promotion', 'building-explorer'),
                        'options'     => array(
                            'auto' => __('Automatically – when there is a promotional price', 'building-explorer'),
                            'on'   => __('Yes – highlight the unit', 'building-explorer'),
                            'off'  => __('No', 'building-explorer'),
                        ),
                        'default'     => 'auto',
                        'group'       => 'details',
                        'description' => __('A highlighted unit gets a badge and stands out on the unit list and in the unit details. Only available units are highlighted.', 'building-explorer'),
                    ),
                    'bexp_promo_label'  => array(
                        'type'        => 'text',
                        'label'       => __('Promotion badge text', 'building-explorer'),
                        'group'       => 'details',
                        'description' => __('E.g. “Last unit” or “−10%”. Leave empty for “Promotion”.', 'building-explorer'),
                    ),
                    // Shown next to a promotional price (information about the price reduction). Empty = from the price history.
                    'bexp_price_lowest' => array(
                        'type'        => 'number',
                        'label'       => __('Lowest price in the 30 days before the reduction', 'building-explorer'),
                        'suffix'      => $currency,
                        'group'       => 'details',
                        'description' => __('Shown with the promotional price. Leave empty to calculate it from the price history.', 'building-explorer'),
                    ),
                    'bexp_balcony_area' => array(
                        'type'   => 'number',
                        'label'  => __('Balcony area', 'building-explorer'),
                        'suffix' => 'm²',
                        'group'  => 'details',
                    ),
                    'bexp_terrace_area' => array(
                        'type'   => 'number',
                        'label'  => __('Terrace area', 'building-explorer'),
                        'suffix' => 'm²',
                        'group'  => 'details',
                    ),
                    'bexp_garden_area'  => array(
                        'type'   => 'number',
                        'label'  => __('Garden area', 'building-explorer'),
                        'suffix' => 'm²',
                        'group'  => 'details',
                    ),
                    'bexp_exposure'     => array(
                        'type'    => 'multicheck',
                        'label'   => __('Exposure', 'building-explorer'),
                        'options' => array(
                            'N'  => __('North', 'building-explorer'),
                            'NE' => __('North-east', 'building-explorer'),
                            'E'  => __('East', 'building-explorer'),
                            'SE' => __('South-east', 'building-explorer'),
                            'S'  => __('South', 'building-explorer'),
                            'SW' => __('South-west', 'building-explorer'),
                            'W'  => __('West', 'building-explorer'),
                            'NW' => __('North-west', 'building-explorer'),
                        ),
                        'group'   => 'details',
                    ),
                    'bexp_completion'   => array(
                        'type'        => 'completion',
                        'label'       => __('Completion', 'building-explorer'),
                        'description' => __('Leave empty to use the date of the building.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    // Extra information for a buyer / tenant (e.g. a commercial unit: what it can be used for).
                    'bexp_plan_note'    => array(
                        'type'        => 'text',
                        'label'       => __('Information on the plan', 'building-explorer'),
                        'description' => __('Shown in the tooltip over this unit on the plan, e.g. “Suitable for a café – separate entrance”. Leave empty for none.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_plan_image'   => array(
                        'type'  => 'image',
                        'label' => __('Unit plan', 'building-explorer'),
                        'group' => 'media',
                    ),
                    // Commercial units (shop, office, service point) – shown only for that unit type.
                    'bexp_offer'        => array(
                        'type'    => 'select',
                        'label'   => __('Offer', 'building-explorer'),
                        'options' => array('sale' => __('For sale', 'building-explorer'), 'rent' => __('For rent', 'building-explorer'), 'both' => __('For sale or rent', 'building-explorer')),
                        'default' => 'sale',
                        'group'   => 'details',
                    ),
                    'bexp_rent'         => array(
                        'type'        => 'number',
                        'label'       => __('Monthly rent', 'building-explorer'),
                        'suffix'      => Currencies::current() . '/' . __('month', 'building-explorer'),
                        'description' => __('Shown only when prices are shown on the site.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_service_charge' => array(
                        'type'   => 'number',
                        'label'  => __('Service charge', 'building-explorer'),
                        'suffix' => Currencies::current() . '/' . __('month', 'building-explorer'),
                        'group'  => 'details',
                    ),
                    'bexp_use'          => array(
                        'type'    => 'multicheck',
                        'label'   => __('Intended use', 'building-explorer'),
                        'options' => array(
                            'retail'   => __('Retail', 'building-explorer'),
                            'food'     => __('Food and drink', 'building-explorer'),
                            'office'   => __('Office', 'building-explorer'),
                            'medical'  => __('Medical', 'building-explorer'),
                            'services' => __('Services', 'building-explorer'),
                            'other'    => __('Other', 'building-explorer'),
                        ),
                        'group'   => 'details',
                    ),
                    'bexp_ceiling'      => array(
                        'type'   => 'number',
                        'label'  => __('Ceiling height', 'building-explorer'),
                        'suffix' => 'm',
                        'group'  => 'details',
                    ),
                    'bexp_power'        => array(
                        'type'   => 'number',
                        'label'  => __('Power connection', 'building-explorer'),
                        'suffix' => 'kW',
                        'group'  => 'details',
                    ),
                    'bexp_delivery'     => array(
                        'type'    => 'select',
                        'label'   => __('Delivery state', 'building-explorer'),
                        'options' => array('' => __('— not set —', 'building-explorer'), 'shell' => __('Shell and core', 'building-explorer'), 'fit-out' => __('Ready for fit-out', 'building-explorer'), 'turnkey' => __('Turnkey', 'building-explorer')),
                        'default' => '',
                        'group'   => 'details',
                    ),
                    'bexp_features'     => array(
                        'type'    => 'multicheck',
                        'label'   => __('Features', 'building-explorer'),
                        'options' => self::commercial_features(),
                        'group'   => 'details',
                    ),
                    'bexp_card_pdf'     => array(
                        'type'  => 'file',
                        'label' => __('Unit card (PDF)', 'building-explorer'),
                        'mime'  => 'application/pdf',
                        'group' => 'media',
                    ),
                    'bexp_gallery'      => array(
                        'type'  => 'gallery',
                        'label' => __('Gallery', 'building-explorer'),
                        'group' => 'media',
                    ),
                    'bexp_video_url'    => array(
                        'type'        => 'url',
                        'label'       => __('Video / 360° tour URL', 'building-explorer'),
                        'description' => __('YouTube, Vimeo, Matterport, Kuula or 3D Estate links are embedded in the unit details (loaded after a click); other links are shown as a link.', 'building-explorer'),
                        'embed_hosts' => true, // below the description: link to the setting with custom services (MetaBoxes)
                        'group'       => 'media',
                    ),
                    'bexp_standards'    => array(
                        'type'        => 'posts',
                        'post_type'   => PostTypes::STANDARD,
                        'label'       => __('Finish standards', 'building-explorer'),
                        'description' => __('Leave empty to use the standards of the building.', 'building-explorer'),
                        'group'       => 'media',
                    ),
                    'bexp_sellers'      => array(
                        'type'        => 'posts',
                        'post_type'   => PostTypes::SELLER,
                        'label'       => __('Salespeople', 'building-explorer'),
                        'description' => __('Leave empty to use the salespeople of the building (or of the estate).', 'building-explorer'),
                        'group'       => 'media',
                    ),
                    // Assignment of an accessory unit to a main unit (saved by the "Accessory units" box).
                    'bexp_belongs_to'   => array(
                        'type'  => 'relation',
                        'label' => __('Belongs to', 'building-explorer'),
                        'group' => 'hidden',
                    ),
                    'bexp_polygon'      => $polygon,
                );

            case PostTypes::SELLER:
                return array(
                    'bexp_position'  => array(
                        'type'        => 'text',
                        'label'       => __('Position', 'building-explorer'),
                        'description' => __('E.g. “Sales advisor”.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_phone'     => array(
                        'type'  => 'tel',
                        'label' => __('Phone', 'building-explorer'),
                        'group' => 'details',
                    ),
                    'bexp_email'     => array(
                        'type'  => 'email',
                        'label' => __('E-mail', 'building-explorer'),
                        'group' => 'details',
                    ),
                    'bexp_whatsapp'  => array(
                        'type'        => 'tel',
                        'label'       => __('WhatsApp / messenger number', 'building-explorer'),
                        'description' => __('Optional. Adds a chat button. Enter the number with the country code, e.g. +48 000 000 000.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_hours'     => array(
                        'type'        => 'text',
                        'label'       => __('Availability', 'building-explorer'),
                        'description' => __('Optional, e.g. “Mon–Fri 9:00–17:00”.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_languages' => array(
                        'type'        => 'text',
                        'label'       => __('Languages', 'building-explorer'),
                        'description' => __('Optional, e.g. “Polish, English”.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                );

            case PostTypes::STANDARD:
                return array(
                    'bexp_price_m2'  => array(
                        'type'        => 'number',
                        'label'       => __('Extra charge per m²', 'building-explorer'),
                        'suffix'      => Currencies::current() . '/m²',
                        'description' => __('Optional. If set, the unit shows an estimated price with this finish: unit price + area × extra charge.', 'building-explorer'),
                        'group'       => 'details',
                    ),
                    'bexp_card_pdf'  => array(
                        'type'  => 'file',
                        'label' => __('Specification (PDF)', 'building-explorer'),
                        'mime'  => 'application/pdf',
                        'group' => 'media',
                    ),
                    // Description page: a WordPress page by default, a custom URL as an option (saved in bexp_page_url).
                    'bexp_page'      => array(
                        'type'        => 'page',
                        'custom_url'  => 'bexp_page_url',
                        'label'       => __('Page with details', 'building-explorer'),
                        'description' => __('Optional page describing this finish – shown as a button next to the PDF download. Choose a page of your site or enter your own address.', 'building-explorer'),
                        'group'       => 'media',
                    ),
                    'bexp_gallery'   => array(
                        'type'  => 'gallery',
                        'label' => __('Gallery', 'building-explorer'),
                        'group' => 'media',
                    ),
                );
        }

        return array();
    }

    public function register_meta(): void
    {
        foreach (PostTypes::with_fields() as $post_type) {
            foreach (self::definitions($post_type) as $key => $field) {
                register_post_meta($post_type, $key, array_merge(
                    self::meta_schema($field['type']),
                    array(
                        'single'            => true,
                        'sanitize_callback' => function ($value) use ($field) {
                            return Fields::sanitize($field, $value);
                        },
                        'auth_callback'     => function ($allowed, $meta_key, $post_id) {
                            return current_user_can('edit_post', $post_id);
                        },
                    )
                ));
            }
        }
    }

    /** Features of a commercial unit (checklist). */
    public static function commercial_features(): array
    {
        return array(
            'shopfront'        => __('Shopfront', 'building-explorer'),
            'street_entrance'  => __('Entrance from the street', 'building-explorer'),
            'step_free'        => __('Step-free access', 'building-explorer'),
            'mezzanine'        => __('Mezzanine', 'building-explorer'),
            'wc'               => __('Own WC', 'building-explorer'),
            'ventilation'      => __('Ventilation / air conditioning', 'building-explorer'),
            'gastro_ready'     => __('Prepared for catering (extraction, grease trap)', 'building-explorer'),
            'three_phase'      => __('Three-phase power', 'building-explorer'),
            'customer_parking' => __('Customer parking', 'building-explorer'),
            'loading'          => __('Loading access', 'building-explorer'),
            'signage'          => __('Sign / advertising space', 'building-explorer'),
        );
    }

    private static function meta_schema(string $type): array
    {
        switch ($type) {
            case 'number':
                return array('type' => 'number', 'show_in_rest' => true);
            case 'integer':
            case 'level':
            case 'relation':
            case 'page':
            case 'image':
            case 'file':
                return array('type' => 'integer', 'show_in_rest' => true);
            case 'gallery':
            case 'posts':
                return array(
                    'type'         => 'array',
                    'show_in_rest' => array('schema' => array('type' => 'array', 'items' => array('type' => 'integer'))),
                );
            case 'multicheck':
                return array(
                    'type'         => 'array',
                    'show_in_rest' => array('schema' => array('type' => 'array', 'items' => array('type' => 'string'))),
                );
            default:
                return array('type' => 'string', 'show_in_rest' => true);
        }
    }

    /**
     * Whether a raw form value is "empty" (then the meta is deleted).
     * Note: "0" is not empty (e.g. ground floor = level 0).
     */
    public static function is_empty($raw): bool
    {
        if (is_array($raw)) {
            return count(array_filter($raw, 'strlen')) === 0;
        }
        return $raw === null || trim((string) $raw) === '';
    }

    public static function sanitize(array $field, $value)
    {
        switch ($field['type']) {
            case 'number':
                $value = str_replace(array(' ', ','), array('', '.'), (string) $value);
                return is_numeric($value) ? max(0, round((float) $value, 2)) : 0;

            case 'level':
                return (int) $value;

            case 'relation':
                return absint($value);

            case 'page':
                $id = absint($value);
                return ($id && get_post_type($id) === 'page') ? $id : 0;

            case 'posts':
                $ids = array_unique(array_filter(array_map('absint', (array) $value)));
                return array_values(array_filter($ids, function ($id) use ($field) {
                    return get_post_type($id) === $field['post_type'];
                }));

            case 'integer':
                $value = (int) $value;
                return isset($field['min']) ? max((int) $field['min'], $value) : $value;

            case 'select':
                $value = sanitize_key((string) $value);
                return array_key_exists($value, $field['options']) ? $value : (string) ($field['default'] ?? '');

            case 'multicheck':
                $value = array_map('sanitize_text_field', (array) $value);
                return array_values(array_intersect(array_keys($field['options']), $value));

            case 'image':
            case 'file':
                $id = absint($value);
                return ($id && get_post_type($id) === 'attachment') ? $id : 0;

            case 'gallery':
                $ids = is_array($value) ? $value : explode(',', (string) $value);
                $ids = array_unique(array_filter(array_map('absint', $ids)));
                return array_values(array_filter($ids, function ($id) {
                    return get_post_type($id) === 'attachment';
                }));

            case 'url':
                return esc_url_raw(trim((string) $value));

            case 'email':
                return sanitize_email(trim((string) $value));

            case 'tel':
                return trim(preg_replace('/[^0-9+()\-.\/ ]/', '', (string) $value));

            case 'completion':
                return Completion::normalize($value);

            case 'polygon':
                return self::sanitize_polygon($value);

            default:
                return sanitize_text_field((string) $value);
        }
    }

    /**
     * Outline = JSON with a list of points [x, y] normalized to 0–1 (min. 3 points).
     */
    public static function sanitize_polygon($value): string
    {
        $points = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($points)) {
            return '';
        }

        $clean = array();
        foreach ($points as $point) {
            if (!is_array($point) || count($point) !== 2 || !is_numeric($point[0]) || !is_numeric($point[1])) {
                return '';
            }
            $clean[] = array(
                round(min(1, max(0, (float) $point[0])), 5),
                round(min(1, max(0, (float) $point[1])), 5),
            );
        }

        return count($clean) >= 3 ? wp_json_encode($clean) : '';
    }
}
