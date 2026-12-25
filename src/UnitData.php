<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Unit data prepared for display (formatted) – used by the plan, the unit window, the unit page and the list.
 *
 * - Visibility: is_public() (status flag public), is_openable() = public + clickable (the only check for plugin
 *   endpoints), private_ids(), status_key() (empty meta = default status).
 * - Prices – the ONLY gate: prices_public() / price_hidden() (setting show_prices, sold units, consent).
 *   Everything that prints a price goes through public_price() / public_old_price() / current_price().
 * - Lowest price in 30 days: public_lowest() = {price, reduced}; with a reduced price: field bexp_price_lowest →
 *   lowest_price_before_reduction() (price history) → the regular price; mode "always" without a reduction =
 *   lowest_price_recent(); text lowest_label(reduced). Same HTML on the site: Frontend\Templates::info() and
 *   lowestHtml() in units-list.js.
 * - promo(): bexp_promo auto / on / off + bexp_promo_label, only for status "available"; '' = none.
 * - get(): the whole payload of the unit window / page (params, media, tour, priceHistory, standards, sellers,
 *   package of accessories, priceLowestLabel…). tip_params() = rows of the plan tooltip, summary() = list text.
 * - Inheritance unit → floor → building → estate (first non-empty wins, published only): seller_ids(), standard_ids(),
 *   investment_page() / investment_url(), prospectus().
 * - commercial_params(): commercial-unit fields (rent and fees disappear together with prices).
 */
final class UnitData
{
    /**
     * Whether the unit can be shown publicly (published + "public" status).
     */
    /**
     * Unit with the given unit ID (from an external system). 0 = none.
     */
    public static function by_external_id(string $external_id, int $exclude = 0): int
    {
        $external_id = trim($external_id);
        if ($external_id === '') {
            return 0;
        }
        $ids = get_posts(array(
            'post_type'      => PostTypes::UNIT,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'post__not_in'   => $exclude ? array($exclude) : array(),
            'meta_query'     => array(array('key' => 'bexp_external_id', 'value' => $external_id)),
        ));
        return $ids ? (int) $ids[0] : 0;
    }

    public static function is_public(int $unit_id): bool
    {
        // Published AND every item above it published (a unit under a draft floor / building is not on the site).
        if (get_post_type($unit_id) !== PostTypes::UNIT || !Hierarchy::is_live($unit_id)) {
            return false;
        }
        return !empty(self::status($unit_id)['public']);
    }

    /**
     * A unit whose details can be shown (unit window, plugin REST): public and clickable.
     * The unit page works more broadly – for every public one (e.g. a sold one with a "sold" notice).
     */
    public static function is_openable(int $unit_id): bool
    {
        return self::is_public($unit_id) && !empty(self::status($unit_id)['clickable']);
    }

    /**
     * IDs of published units with a non-public status (e.g. "Hidden") – to exclude from the sitemap and search.
     */
    public static function private_ids(): array
    {
        $keys = array_keys(array_filter(Statuses::all(), function ($status) {
            return empty($status['public']);
        }));
        $hidden = Hierarchy::hidden_unit_ids(); // units under a draft estate / building / floor
        if (!$keys) {
            return $hidden;
        }
        $query = array(
            'key'     => 'bexp_status',
            'value'   => $keys,
            'compare' => 'IN',
        );
        if (in_array(Statuses::DEFAULT, $keys, true)) { // a unit without a status has the default status
            $query = array('relation' => 'OR', $query, array('key' => 'bexp_status', 'compare' => 'NOT EXISTS'));
        }
        return array_values(array_unique(array_merge($hidden, array_map('intval', get_posts(array(
            'post_type'        => PostTypes::UNIT,
            'post_status'      => 'publish',
            'fields'           => 'ids',
            'posts_per_page'   => -1,
            'no_found_rows'    => true,
            'meta_query'       => array($query), // phpcs:ignore WordPress.DB.SlowDBQuery -- sitemap / search only
        ))))));
    }

    public static function status_key(int $unit_id): string
    {
        $key = (string) get_post_meta($unit_id, 'bexp_status', true);
        return array_key_exists($key, Statuses::all()) ? $key : Statuses::DEFAULT;
    }

    public static function status(int $unit_id): array
    {
        return Statuses::get(self::status_key($unit_id));
    }

    /**
     * Whether the unit price is hidden on the site ("Hide prices of sold units" setting + "Sold" status).
     * The admin and the price history always see the price.
     */
    public static function price_hidden(int $unit_id): bool
    {
        return !self::prices_public() || (!empty(Settings::get()['hide_sold_prices']) && self::status_key($unit_id) === 'sold');
    }

    /**
     * Whether prices are shown on the site at all (Settings › Prices – off until the owner confirms the responsibility).
     * Every public place with a price asks UnitData::price_hidden() / public_price(), so this one switch covers them all.
     */
    public static function prices_public(): bool
    {
        return !empty(Settings::get()['show_prices']);
    }

    /**
     * Price to show on the site (null = none or hidden). Every public place with a price goes through this function.
     */
    public static function public_price(int $unit_id): ?float
    {
        return self::price_hidden($unit_id) ? null : self::current_price($unit_id);
    }

    /**
     * Current price: the promotional one when entered and lower than the regular one (or there is no regular one), otherwise the regular one.
     * Without hiding – for packages, price history and the admin.
     */
    public static function current_price(int $unit_id): ?float
    {
        $price = self::number_meta($unit_id, 'bexp_price');
        $promo = self::number_meta($unit_id, 'bexp_price_promo');
        if ($promo !== null && $promo > 0 && ($price === null || $promo < $price)) {
            return $promo;
        }
        return $price;
    }

    /** Regular price to strike through on the site during a promotion (null = no promotion or price hidden). */
    public static function public_old_price(int $unit_id): ?float
    {
        if (self::price_hidden($unit_id)) {
            return null;
        }
        $price   = self::number_meta($unit_id, 'bexp_price');
        $current = self::current_price($unit_id);
        return ($price !== null && $current !== null && $current < $price) ? $price : null;
    }

    /**
     * Promotion badge text, '' = the unit is not highlighted. Field bexp_promo: auto (default) = when a promotional price
     * is shown, on = always, off = never; only units with an "available" status. Text: bexp_promo_label or "Promotion".
     */
    public static function promo(int $unit_id): string
    {
        $mode = (string) get_post_meta($unit_id, 'bexp_promo', true);
        if ($mode === 'off' || empty(self::status($unit_id)['available'])) {
            return '';
        }
        if ($mode !== 'on' && self::public_old_price($unit_id) === null) {
            return '';
        }
        $label = trim((string) get_post_meta($unit_id, 'bexp_promo_label', true));
        return $label !== '' ? $label : __('Promotion', 'building-explorer');
    }

    /**
     * Lowest price in 30 days for the (i) next to the price: ['price' => float, 'reduced' => bool] or null (setting off,
     * price hidden / missing, or no reduction in the "reduction" mode). With a reduced price (reduced = true): the field
     * in the unit wins; otherwise the price history before the reduction; otherwise the regular price. Mode "always"
     * without a reduction (reduced = false): the lowest price in force in the last 30 days (current price without history).
     */
    public static function public_lowest(int $unit_id): ?array
    {
        $mode = Settings::lowest_price_mode();
        if ($mode === '' || self::price_hidden($unit_id)) {
            return null;
        }
        $old = self::public_old_price($unit_id);
        if ($old !== null) {
            $manual = self::number_meta($unit_id, 'bexp_price_lowest');
            return array('price' => ($manual !== null && $manual > 0) ? $manual : (self::lowest_price_before_reduction($unit_id) ?? $old), 'reduced' => true);
        }
        if ($mode !== 'always') {
            return null;
        }
        $recent = self::lowest_price_recent($unit_id);
        return $recent !== null ? array('price' => $recent, 'reduced' => false) : null;
    }

    /** Price only (see public_lowest()). */
    public static function public_lowest_price(int $unit_id): ?float
    {
        $lowest = self::public_lowest($unit_id);
        return $lowest ? $lowest['price'] : null;
    }

    /** Text of the (i): different with and without a reduction (%s = formatted price). */
    public static function lowest_label(bool $reduced): string
    {
        return $reduced
            /* translators: %s: price */
            ? __('Lowest price in the 30 days before the reduction: %s', 'building-explorer')
            /* translators: %s: price */
            : __('Lowest price in the last 30 days: %s', 'building-explorer');
    }

    /**
     * Lowest price in force at any moment of the last 30 days (with the current one); without history = the current price.
     * (Ready HTML is kept up to a day – RenderCache::TTL – so the window may lag behind by that much.)
     */
    public static function lowest_price_recent(int $unit_id, int $days = 30): ?float
    {
        $lowest = self::current_price($unit_id);
        if ($lowest === null) {
            return null;
        }
        $from = time() - $days * DAY_IN_SECONDS;
        foreach (PriceHistory::for_unit($unit_id, 500) as $row) { // newest first
            if ($row['price'] !== null && (float) $row['price'] > 0) {
                $lowest = min($lowest, (float) $row['price']);
            }
            if (strtotime($row['changed_at'] . ' UTC') <= $from) {
                break; // this entry was in force when the 30 days began – older ones do not count
            }
        }
        return $lowest;
    }

    /**
     * From the price history: the start of the current price (the most recent run of entries with it) is the reduction;
     * the result is the lowest price in force at any moment of the 30 days before it. Null = no usable history.
     */
    public static function lowest_price_before_reduction(int $unit_id, int $days = 30): ?float
    {
        $current = self::current_price($unit_id);
        if ($current === null) {
            return null;
        }
        $rows  = PriceHistory::for_unit($unit_id, 500); // newest first
        $start = null;
        $i     = 0;
        for (; $i < count($rows); $i++) {
            if ($rows[$i]['price'] === null || abs((float) $rows[$i]['price'] - $current) > 0.005) {
                break;
            }
            $start = strtotime($rows[$i]['changed_at'] . ' UTC');
        }
        if ($start === null || $i >= count($rows)) {
            return null; // no entry with the current price, or nothing recorded before it
        }
        $from   = $start - $days * DAY_IN_SECONDS;
        $lowest = null;
        for (; $i < count($rows); $i++) {
            $at = strtotime($rows[$i]['changed_at'] . ' UTC');
            if ($rows[$i]['price'] !== null) {
                $lowest = $lowest === null ? (float) $rows[$i]['price'] : min($lowest, (float) $rows[$i]['price']);
            }
            if ($at <= $from) {
                break; // this entry was in force when the 30 days began – older ones do not count
            }
        }
        return $lowest;
    }

    private static function number_meta(int $unit_id, string $key): ?float
    {
        $value = get_post_meta($unit_id, $key, true);
        return $value === '' ? null : (float) $value;
    }

    /**
     * Short summary for the tooltip on the plan.
     */
    public static function summary(int $unit_id): array
    {
        $area  = self::number_meta($unit_id, 'bexp_area');
        $price = self::public_price($unit_id);
        $rooms = UnitTypes::uses($unit_id, 'bexp_rooms') ? get_post_meta($unit_id, 'bexp_rooms', true) : '';

        return array_filter(array(
            'area'  => $area ? Format::area($area) : '',
            'rooms' => $rooms !== '' ? sprintf(
                /* translators: %d: number of rooms */
                _n('%d room', '%d rooms', (int) $rooms, 'building-explorer'),
                (int) $rooms
            ) : '',
            'price' => $price ? Format::price($price) : '',
        ));
    }

    /**
     * Parameters for the plan tooltip as a table: [[label, value], …] (area, rooms, price; empty ones skipped).
     */
    public static function tip_params(int $unit_id): array
    {
        $area  = self::number_meta($unit_id, 'bexp_area');
        $price = self::public_price($unit_id);
        $rooms = UnitTypes::uses($unit_id, 'bexp_rooms') ? get_post_meta($unit_id, 'bexp_rooms', true) : '';
        return array_values(array_filter(array(
            array(__('Area', 'building-explorer'), $area ? Format::area($area) : ''),
            array(__('Rooms', 'building-explorer'), $rooms !== '' ? (string) (int) $rooms : ''),
            array(__('Price', 'building-explorer'), $price ? Format::price($price) : '', 'price'), // 3rd = row key (the Appearance preview dims it)
        ), function ($row) {
            return $row[1] !== '';
        }));
    }

    /**
     * Full data for the unit details template.
     */
    public static function get(int $unit_id): array
    {
        $status   = self::status($unit_id);
        $types    = UnitTypes::options();
        $type     = (string) get_post_meta($unit_id, 'bexp_unit_type', true);
        $area     = self::number_meta($unit_id, 'bexp_area');
        $price    = self::public_price($unit_id);
        // Fields not used by the type (e.g. rooms of a garage) are skipped, even if something is left in the database (import).
        $rooms    = UnitTypes::uses($unit_id, 'bexp_rooms') ? get_post_meta($unit_id, 'bexp_rooms', true) : '';
        $exposure = UnitTypes::uses($unit_id, 'bexp_exposure') ? (array) get_post_meta($unit_id, 'bexp_exposure', true) : array();
        $exp_opts = Fields::definitions(PostTypes::UNIT)['bexp_exposure']['options'];

        // Parameters in display order: label => value (empty ones skipped in the template).
        $params = array(
            __('Unit type', 'building-explorer')    => $types[$type] ?? $types[UnitTypes::DEFAULT],
            __('Location', 'building-explorer')     => Hierarchy::location_label($unit_id),
            __('Area', 'building-explorer')         => $area ? Format::area($area) : '',
            __('Rooms', 'building-explorer')        => $rooms !== '' ? (string) (int) $rooms : '',
            __('Balcony area', 'building-explorer') => self::area_meta($unit_id, 'bexp_balcony_area'),
            __('Terrace area', 'building-explorer') => self::area_meta($unit_id, 'bexp_terrace_area'),
            __('Garden area', 'building-explorer')  => self::area_meta($unit_id, 'bexp_garden_area'),
            __('Exposure', 'building-explorer')     => implode(', ', array_filter(array_map(function ($key) use ($exp_opts) {
                return $exp_opts[$key] ?? '';
            }, $exposure))),
            __('Completion', 'building-explorer')   => Completion::label(Completion::for_unit($unit_id)),
        ) + self::commercial_params($unit_id) + array(
            __('Price', 'building-explorer')        => $price ? Format::price($price) : '',
            __('Price per m²', 'building-explorer') => ($price && $area) ? Format::price($price / $area, 2) : '',
        );

        $pdf = (int) get_post_meta($unit_id, 'bexp_card_pdf', true);

        // Location for the header: the storey separately (highlighted in the details), above it the building / estate.
        $parent = (int) get_post_field('post_parent', $unit_id);
        $floor  = get_post_type($parent) === PostTypes::FLOOR ? $parent : 0;

        // Parameters highlighted in the details (area, rooms, storey, price) – the rest in 'details'.
        $highlighted = array(
            __('Unit type', 'building-explorer'),
            __('Location', 'building-explorer'),
            __('Area', 'building-explorer'),
            __('Rooms', 'building-explorer'),
            __('Price', 'building-explorer'),
            __('Price per m²', 'building-explorer'),
        );

        return array(
            'typeLabel'  => $types[$type] ?? $types[UnitTypes::DEFAULT],
            'location'   => $floor ? Hierarchy::location_label($floor) : Hierarchy::location_label($unit_id),
            'level'      => $floor ? get_the_title($floor) : '',
            'area'       => $area ? Format::area($area) : '',
            'rooms'      => $rooms !== '' ? (string) (int) $rooms : '',
            'price'      => $price ? Format::price($price) : '',
            'priceOld'   => ($old = self::public_old_price($unit_id)) ? Format::price($old) : '', // struck through during a promotion
            'promo'      => self::promo($unit_id), // badge text, '' = not highlighted
            'priceLowest' => ($lowest = self::public_lowest($unit_id)) ? Format::price($lowest['price']) : '',
            'priceLowestLabel' => $lowest ? sprintf(self::lowest_label($lowest['reduced']), Format::price($lowest['price'])) : '', // text of the (i)
            'completion' => Completion::label(Completion::for_unit($unit_id)),
            'pricePerM2' => ($price && $area) ? Format::price($price / $area, 2) : '',
            // "Price history" button (viewer.js initPriceHistory; REST units/<id>/prices checks the same).
            'priceHistory' => $price && !empty(Settings::get()['price_history_public']) && self::is_openable($unit_id),
            'details'    => array_filter(array_diff_key($params, array_flip($highlighted)), function ($value) {
                return $value !== '' && $value !== null;
            }),
            'id'        => $unit_id,
            'title'     => get_the_title($unit_id),
            'number'    => (string) get_post_meta($unit_id, 'bexp_number', true),
            'status'    => $status,
            'statusKey' => self::status_key($unit_id),
            'params'    => array_filter($params, function ($value) {
                return $value !== '' && $value !== null;
            }),
            'plan'      => (int) get_post_meta($unit_id, 'bexp_plan_image', true),
            'gallery'   => array_filter(array_map('absint', (array) get_post_meta($unit_id, 'bexp_gallery', true))),
            'pdf'       => $pdf ? wp_get_attachment_url($pdf) : '',
            'prospectus' => self::prospectus($unit_id),
            'investmentUrl' => self::investment_url($unit_id),
            // Photos to browse in the details: first the plan, then the gallery (caption = attachment caption).
            'media'     => self::media((int) get_post_meta($unit_id, 'bexp_plan_image', true), array_filter(array_map('absint', (array) get_post_meta($unit_id, 'bexp_gallery', true)))),
            'video'     => (string) get_post_meta($unit_id, 'bexp_video_url', true),
            'tour'      => Embed::parse((string) get_post_meta($unit_id, 'bexp_video_url', true)), // null = plain link (or none)
            'content'   => get_post_field('post_content', $unit_id),
            'permalink' => get_permalink($unit_id),
            'package'   => self::package($unit_id),
            'owner'     => self::owner($unit_id),
            'standards' => !empty(Settings::get()['unit_standards']) ? self::standards($unit_id, $area, $price) : array(),
            'sellers'   => !empty(Settings::get()['unit_sellers']) ? self::sellers($unit_id) : array(),
        );
    }

    /**
     * Parameters of a commercial unit (label => value); empty for other types.
     * Rent and service charge are prices: hidden together with them.
     */
    private static function commercial_params(int $unit_id): array
    {
        if (UnitTypes::of($unit_id) !== 'commercial') {
            return array();
        }
        $definitions = Fields::definitions(PostTypes::UNIT);
        $labels      = function (string $key) use ($unit_id, $definitions): string {
            $options = $definitions[$key]['options'] ?? array();
            return implode(', ', array_filter(array_map(function ($value) use ($options) {
                return $options[$value] ?? '';
            }, (array) get_post_meta($unit_id, $key, true))));
        };
        $offer  = (string) get_post_meta($unit_id, 'bexp_offer', true);
        $rent   = self::price_hidden($unit_id) ? null : self::number_meta($unit_id, 'bexp_rent');
        $charge = self::price_hidden($unit_id) ? null : self::number_meta($unit_id, 'bexp_service_charge');
        $height = self::number_meta($unit_id, 'bexp_ceiling');
        $power  = self::number_meta($unit_id, 'bexp_power');
        $state  = (string) get_post_meta($unit_id, 'bexp_delivery', true);
        $month  = ' / ' . __('month', 'building-explorer');
        return array(
            __('Offer', 'building-explorer')           => $definitions['bexp_offer']['options'][$offer] ?? '',
            __('Monthly rent', 'building-explorer')    => $rent ? Format::price($rent) . $month : '',
            __('Service charge', 'building-explorer')  => $charge ? Format::price($charge) . $month : '',
            __('Intended use', 'building-explorer')    => $labels('bexp_use'),
            __('Ceiling height', 'building-explorer')  => $height ? Format::number($height, 2) . ' m' : '',
            __('Power connection', 'building-explorer') => $power ? Format::number($power, 1) . ' kW' : '',
            __('Delivery state', 'building-explorer')  => $definitions['bexp_delivery']['options'][$state] ?? '',
            __('Features', 'building-explorer')        => $labels('bexp_features'),
        );
    }

    /**
     * Salespeople of the unit: its own choice, otherwise of the building, otherwise of the estate (published ones only).
     */
    public static function seller_ids(int $unit_id): array
    {
        $chain = array($unit_id);
        $parent = (int) get_post_field('post_parent', $unit_id);
        while ($parent) {
            $chain[] = $parent;
            $parent  = (int) get_post_field('post_parent', $parent);
        }
        // Everything assigned on the way up counts (unit, floor, building, estate): removing a person from the estate removes them below too.
        $found = array();
        foreach ($chain as $id) {
            foreach ((array) get_post_meta($id, 'bexp_sellers', true) as $seller) {
                $seller = absint($seller);
                if ($seller && !in_array($seller, $found, true) && get_post_type($seller) === PostTypes::SELLER && get_post_status($seller) === 'publish') {
                    $found[] = $seller;
                }
            }
        }
        return $found;
    }

    /** Contact cards of the salespeople for the details template. */
    private static function sellers(int $unit_id): array
    {
        $cards = array();
        foreach (self::seller_ids($unit_id) as $id) {
            $phone    = (string) get_post_meta($id, 'bexp_phone', true);
            $whatsapp = preg_replace('/\D+/', '', (string) get_post_meta($id, 'bexp_whatsapp', true));
            $cards[]  = array(
                'id'        => $id,
                'order'     => (int) get_post_field('menu_order', $id),
                'name'      => get_the_title($id),
                'photo'     => (int) get_post_thumbnail_id($id),
                'position'  => (string) get_post_meta($id, 'bexp_position', true),
                'phone'     => $phone,
                'phoneHref' => $phone !== '' ? 'tel:' . preg_replace('/[^0-9+]/', '', $phone) : '',
                'email'     => (string) get_post_meta($id, 'bexp_email', true),
                'whatsapp'  => $whatsapp !== '' ? 'https://wa.me/' . $whatsapp : '',
                'hours'     => (string) get_post_meta($id, 'bexp_hours', true),
                'languages' => (string) get_post_meta($id, 'bexp_languages', true),
            );
        }
        usort($cards, function ($a, $b) { return $a['order'] <=> $b['order']; });
        return $cards;
    }

    /**
     * Finish standard IDs of the unit: its own choice or – for units other than a garage / storage room – from the building.
     */
    public static function standard_ids(int $unit_id): array
    {
        if (!UnitTypes::uses($unit_id, 'bexp_standards')) {
            return array(); // e.g. garage / storage room – no finish
        }
        // Everything assigned on the way up counts (unit, floor, building, estate); a garage / storage room only its own list.
        $chain = array($unit_id);
        if (!in_array(UnitTypes::of($unit_id), UnitTypes::accessory_types(), true)) {
            $parent = (int) get_post_field('post_parent', $unit_id);
            while ($parent) {
                $chain[] = $parent;
                $parent  = (int) get_post_field('post_parent', $parent);
            }
        }
        $ids = array();
        foreach ($chain as $id) {
            foreach ((array) get_post_meta($id, 'bexp_standards', true) as $standard) {
                $ids[] = absint($standard);
            }
        }
        $ids = array_values(array_unique($ids));
        return array_values(array_filter($ids, function ($id) {
            return $id && get_post_type($id) === PostTypes::STANDARD && get_post_status($id) === 'publish';
        }));
    }

    /**
     * Finish standards for the details template (order as in the standards list in the admin).
     */
    private static function standards(int $unit_id, ?float $area, ?float $price): array
    {
        $standards = array();
        foreach (self::standard_ids($unit_id) as $id) {
            $rate = self::number_meta($id, 'bexp_price_m2');
            $pdf  = (int) get_post_meta($id, 'bexp_card_pdf', true);
            $standards[] = array(
                'id'        => $id,
                'order'     => (int) get_post_field('menu_order', $id),
                'title'     => get_the_title($id),
                'content'   => get_post_field('post_content', $id),
                'image'     => (int) get_post_thumbnail_id($id),
                'gallery'   => array_filter(array_map('absint', (array) get_post_meta($id, 'bexp_gallery', true))),
                'pdf'       => $pdf ? wp_get_attachment_url($pdf) : '',
                'page'      => self::standard_page($id),
                'rate'      => $rate ? Format::price($rate) . '/m²' : '',
                // Approximate price with finishing – only when the price, area and rate are known.
                'withPrice' => ($rate && $area && $price) ? Format::price($price + $rate * $area) : '',
            );
        }
        // Comparing: a finish without an extra charge gets the price block too ("Included in the price"), so the cards look alike.
        $compare = $area && $price && count($standards) > 1 && array_filter(array_column($standards, 'rate'));
        foreach ($standards as $i => $standard) {
            $standards[$i]['included'] = $compare && $standard['withPrice'] === '';
        }
        usort($standards, function ($a, $b) {
            return $a['order'] <=> $b['order'] ?: strnatcasecmp($a['title'], $b['title']);
        });
        return $standards;
    }

    /**
     * Main unit the garage / storage room belongs to (null = free or not public).
     */
    private static function owner(int $unit_id): ?array
    {
        $owner = Accessories::owner($unit_id);
        return ($owner && self::is_public($owner)) ? array('id' => $owner, 'title' => get_the_title($owner), 'permalink' => get_permalink($owner)) : null;
    }

    /**
     * Accessory units (published) with prices and the package price – for the details template.
     * An empty 'items' array = the unit has no accessory units (or is a garage / storage room itself).
     */
    private static function package(int $unit_id): array
    {
        $package = Accessories::package($unit_id);
        $hidden  = self::price_hidden($unit_id);
        $items   = array_map(function ($item) use (&$hidden) {
            // Link to the garage / storage room details – only when it can be opened on the site.
            $open = self::is_openable($item['id']);
            $hide = self::price_hidden($item['id']);
            $hidden = $hidden || $hide;
            return array(
                'id'    => $item['id'],
                'url'   => $open ? get_permalink($item['id']) : '',
                'title' => $item['title'],
                'type'  => $item['type'],
                'price' => ($item['price'] !== null && !$hide) ? Format::price($item['price']) : '',
            );
        }, $package['items']);

        return array(
            'items' => $items,
            // The total is shown only when all prices are known and public – otherwise it would be misleading (or reveal a hidden price).
            'total' => ($items && $package['complete'] && !$hidden) ? Format::price((float) $package['total']) : '',
        );
    }

    /**
     * Development page ("Development page" field of the building, and when empty – of the estate) with the anchor of the unit's floor,
     * so the plan opens right on it. Empty = no link (we do not guess where the plan is).
     */
    /** Address of the page with the plan of the unit's building / estate (the "investment page"); '' = none set. */
    public static function investment_page(int $unit_id): string
    {
        foreach (array_reverse(Hierarchy::ancestors($unit_id)) as $post) {
            if (!in_array($post->post_type, array(PostTypes::BUILDING, PostTypes::ESTATE), true)) {
                continue;
            }
            $page = (int) get_post_meta($post->ID, 'bexp_investment_page', true);
            if ($page && get_post_status($page) === 'publish') {
                return (string) get_permalink($page);
            }
        }
        return '';
    }

    private static function investment_url(int $unit_id): string
    {
        $chain = Hierarchy::ancestors($unit_id);
        foreach (array_reverse($chain) as $post) {
            if (!in_array($post->post_type, array(PostTypes::BUILDING, PostTypes::ESTATE), true)) {
                continue;
            }
            $page = (int) get_post_meta($post->ID, 'bexp_investment_page', true);
            if (!$page || get_post_status($page) !== 'publish') {
                continue;
            }
            $parent = end($chain); // the unit's floor (or the building, when the unit is not on a floor)
            return get_permalink($page) . ($parent ? '#' . Settings::hash_prefix() . '-' . $parent->ID : '');
        }
        return '';
    }

    /**
     * Information prospectus: from the unit's building, and when there is none – from the estate. Empty = none.
     */
    private static function prospectus(int $unit_id): string
    {
        foreach (array_reverse(Hierarchy::ancestors($unit_id)) as $post) {
            if (!in_array($post->post_type, array(PostTypes::BUILDING, PostTypes::ESTATE), true)) {
                continue;
            }
            $file = (int) get_post_meta($post->ID, 'bexp_prospectus_pdf', true);
            $url  = $file ? wp_get_attachment_url($file) : '';
            if ($url) {
                return $url;
            }
        }
        return '';
    }

    /**
     * Unit photos: [['id', 'label', 'plan' => bool]] – plan (caption "Plan") and gallery photos.
     */
    private static function media(int $plan, array $gallery): array
    {
        $items = array();
        if ($plan && wp_attachment_is_image($plan)) {
            $items[] = array('id' => $plan, 'label' => _x('Plan', 'unit image', 'building-explorer'), 'plan' => true);
        }
        foreach ($gallery as $id) {
            if ($id !== $plan && wp_attachment_is_image($id)) {
                $items[] = array('id' => $id, 'label' => (string) wp_get_attachment_caption($id), 'plan' => false);
            }
        }
        return $items;
    }

    private static function area_meta(int $unit_id, string $key): string
    {
        $value = UnitTypes::uses($unit_id, $key) ? self::number_meta($unit_id, $key) : null;
        return $value ? Format::area($value) : '';
    }

    /**
     * Finish description page: a published WordPress page (bexp_page) or a custom URL (bexp_page_url).
     */
    private static function standard_page(int $standard_id): string
    {
        $page = (int) get_post_meta($standard_id, 'bexp_page', true);
        if ($page && get_post_status($page) === 'publish') {
            return (string) get_permalink($page);
        }
        return $page ? '' : esc_url_raw((string) get_post_meta($standard_id, 'bexp_page_url', true));
    }
}
