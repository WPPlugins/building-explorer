<?php

namespace Bexp\Frontend;

use Bexp\Accessories;
use Bexp\Completion;
use Bexp\Fields;
use Bexp\Format;
use Bexp\Hierarchy;
use Bexp\Levels;
use Bexp\Plugin;
use Bexp\PostTypes;
use Bexp\Settings;
use Bexp\Statuses;
use Bexp\UnitData;
use Bexp\UnitTypes;

defined('ABSPATH') || exit;

/**
 * Units list with filters: shortcode [building_explorer_units id="…"] and block.
 * The table is rendered on the server (works without JS and for search engines); filters / sorting / paging in
 * assets/front/units-list.js.
 *
 * - A new column / element = three places: templates/units-list.php, the same HTML in units-list.js (rowHtml() /
 *   historyHtml() / lowestHtml()) and CSS in assets/front/viewer.css.
 * - paging(): {mode: more|pages|none, per} from list_pagination / list_per_page; only the first page is in the HTML,
 *   the rest comes from the JSON in JS.
 * - filters() / filter_options() / column_options() from list_filters / list_columns; ranges range_value();
 *   multi-choice filters features / exposure / completion; promo filter and sort promo-desc.
 * - Sorting: sort_options(), effective_sort() (what the site really uses – also for the block editor summary),
 *   front_sort_options() (no price sorting when prices are hidden).
 * - Filters in the URL (?<hash>_rooms=2,3…, only differences, only the first list on a page) – initUrl() / writeUrl() in JS.
 * - reserve(): side effects of rendering that RenderCache replays on a cache hit (on_hit) – add new ones there too.
 */
final class UnitsList
{
    const SHORTCODE = 'building_explorer_units';
    const PER_PAGE  = 30; // default (list_per_page setting)
    const MAX_PER_PAGE = 500;
    const PAGINATIONS  = array('more', 'pages', 'none');
    const DEFAULT_SORT = 'price-asc'; // when no sort order was chosen in the block / shortcode

    private static $instances = 0;

    public function hooks(): void
    {
        add_shortcode(self::SHORTCODE, array($this, 'shortcode'));
        add_action('wp_enqueue_scripts', array($this, 'register_assets'), 20);
    }

    public function register_assets(): void
    {
        if (!wp_script_is('bexp-viewer', 'registered')) {
            (new Viewer())->register_assets();
        }
        $js = 'assets/front/units-list.js';
        // Depends on bexp-viewer: shared styles, the unit window from REST and the gallery lightbox.
        // Area range slider: noUiSlider 15.8.1 (MIT, assets/vendor/nouislider – the unminified version and its licence file next to it).
        wp_register_script('bexp-nouislider', BEXP_URL . 'assets/vendor/nouislider/nouislider.min.js', array(), '15.8.1', array('in_footer' => true, 'strategy' => 'defer'));
        wp_register_style('bexp-nouislider', BEXP_URL . 'assets/vendor/nouislider/nouislider.min.css', array(), '15.8.1');
        wp_register_script('bexp-units', BEXP_URL . $js, array('bexp-viewer', 'bexp-nouislider'), (string) filemtime(BEXP_DIR . $js), array('in_footer' => true, 'strategy' => 'defer'));
        $data = array(
            'unitUrl'     => esc_url_raw(rest_url('bexp/v1/units/')), // + <id> (details), + <id>/prices (price history)
            'displayMode' => Settings::get()['display_mode'],
            'number'      => Format::separators(), // thousands / decimal separators (General › Number format)
            'copyLink'    => !empty(Settings::get()['list_copy_link']), // "Copy link to results" button
            'hash'        => Settings::hash_prefix(), // prefix of the filter parameters in the URL (?bexp_rooms=2,3)
            'i18n'        => array(
                /* translators: %d: number of units */
                'count'     => __('Units: %d', 'building-explorer'),
                'loading'   => __('Loading…', 'building-explorer'),
                'loadError' => __('Could not load the details. Try again.', 'building-explorer'),
                /* translators: %s: name of the unit this accessory belongs to */
                'belongsTo' => __('Belongs to: %s', 'building-explorer'),
                /* translators: %s: price */
                'lowest'    => UnitData::lowest_label(true),
                'lowestRecent' => UnitData::lowest_label(false), // mode "always", unit without a reduction
                'details'   => __('Details', 'building-explorer'),
                /* translators: %s: unit name */
                'history'   => __('Price history: %s', 'building-explorer'),
                'prevPage'  => __('Previous page', 'building-explorer'),
                'nextPage'  => __('Next page', 'building-explorer'),
                /* translators: %d: page number */
                'page'      => __('Page %d', 'building-explorer'),
                /* translators: %s: column name, e.g. Price */
                'sortAsc'   => __('%s: ascending', 'building-explorer'),
                /* translators: %s: column name, e.g. Price */
                'sortDesc'  => __('%s: descending', 'building-explorer'),
                // Area slider handles (screen readers).
                'areaFrom'  => __('Area from', 'building-explorer'),
                'areaTo'    => __('Area to', 'building-explorer'),
                'priceFrom' => __('Price from', 'building-explorer'),
                'priceTo'   => __('Price to', 'building-explorer'),
                /* translators: %s: active filter, e.g. Type: Apartment */
                'removeFilter' => __('Remove filter: %s', 'building-explorer'),
                'allValues' => __('All', 'building-explorer'),
                // Range button (area, price) – full range and the fields in the popup.
                'anyRange'  => __('Any', 'building-explorer'),
                // Link do przefiltrowanej listy (filtry w adresie strony).
                'copyLink'   => __('Copy link to these results', 'building-explorer'),
                'linkCopied' => __('Link copied', 'building-explorer'),
                'rangeFrom' => _x('from', 'range', 'building-explorer'),
                'rangeTo'   => _x('to', 'range', 'building-explorer'),
            ),
        );
        
        wp_localize_script('bexp-units', 'bexpUnits', $data);

        $post = is_singular() ? get_post() : null;
        if ($post && (has_shortcode($post->post_content, self::SHORTCODE) || has_block('building-explorer/units', $post))) {
            wp_enqueue_style('bexp-viewer');
            wp_enqueue_style('bexp-nouislider');
        }
    }

    public static function enqueue(): void
    {
        if (!wp_script_is('bexp-units', 'registered')) {
            (new self())->register_assets();
        }
        wp_enqueue_style('bexp-viewer');
        wp_enqueue_style('bexp-nouislider');
        wp_enqueue_script('bexp-units');
    }

    public function shortcode($atts): string
    {
        $given = (array) $atts;
        $atts = shortcode_atts(array('id' => 0, 'types' => '', 'statuses' => '', 'default_type' => '', 'default_sort' => '', 'default_area' => '', 'default_price' => '', 'default_status' => '', 'pagination' => '', 'per_page' => ''), $atts, self::SHORTCODE);
        $layout = '';
        
        return self::render((int) $atts['id'], self::keys($atts['types']), '', self::keys($atts['statuses']), sanitize_key($atts['default_type']), (string) $atts['default_sort'], self::ranges($atts['default_area'], $atts['default_price'], $atts['default_status']), $layout, self::paging($atts['pagination'], $atts['per_page']));
    }

    /**
     * List of keys from a shortcode ("apartment,garage") or from a block attribute (array).
     *
     * @param string|array $value
     */
    public static function keys($value): array
    {
        $list = is_array($value) ? $value : explode(',', (string) $value);
        return array_values(array_filter(array_map('sanitize_key', array_map('trim', $list))));
    }

    /**
     * Range from a shortcode ("40-70", "300000-", "-700000") or from a block ([from, to]) → [from|null, to|null]; nothing = null.
     *
     * @param string|array|null $value
     */
    public static function range_value($value): ?array
    {
        if (is_array($value)) {
            $parts = array_values($value);
        } else {
            $parts = explode('-', preg_replace('/\s+/', '', (string) $value), 2);
        }
        $num = function ($v) {
            return (is_numeric($v) && (float) $v > 0) ? (float) $v : null;
        };
        $range = array($num($parts[0] ?? null), $num($parts[1] ?? null));
        return ($range[0] === null && $range[1] === null) ? null : $range;
    }

    /** Starting filters for render(): area and price ranges + status selected at start (e.g. available; empty = All). */
    public static function ranges($area, $price, $status = ''): array
    {
        return array('area' => self::range_value($area), 'price' => self::range_value($price), 'status' => sanitize_key((string) $status));
    }

    /**
     * Default range clipped to the slider bounds; no bounds (slider not visible), reversed or full range = null.
     */
    private static function clamp_range(?array $range, ?array $bounds): ?array
    {
        if (!$range || !$bounds) {
            return null;
        }
        $from = $range[0] === null ? $bounds[0] : max($bounds[0], min($bounds[1], $range[0]));
        $to   = $range[1] === null ? $bounds[1] : max($bounds[0], min($bounds[1], $range[1]));
        if ($from >= $to || ($from <= $bounds[0] && $to >= $bounds[1])) {
            return null;
        }
        return array((float) $from, (float) $to);
    }

    /**
     * Sort orders (value = "column-asc|desc", as in units-list.js). No "by location" sorting (decision 2026-12-01).
     * The first six are always in the "Sort by" field, the others are added when they are the default or after a header click.
     */
    public static function sort_options(): array
    {
        return array(
            'price-asc'   => __('Price: lowest first', 'building-explorer'),
            'price-desc'  => __('Price: highest first', 'building-explorer'),
            'area-asc'    => __('Area: smallest first', 'building-explorer'),
            'area-desc'   => __('Area: largest first', 'building-explorer'),
            'rooms-asc'   => __('Rooms: fewest first', 'building-explorer'),
            'rooms-desc'  => __('Rooms: most first', 'building-explorer'),
            'title-asc'   => __('Unit: A–Z', 'building-explorer'),
            'title-desc'  => __('Unit: Z–A', 'building-explorer'),
            'level-asc'   => __('Storey: lowest first', 'building-explorer'),
            'level-desc'  => __('Storey: highest first', 'building-explorer'),
            'promo-desc'  => __('Promotions first', 'building-explorer'), // in the list only when a unit is highlighted (UnitData::promo)
            'status-asc'  => __('Status: available first', 'building-explorer'),
            'status-desc' => __('Status: sold first', 'building-explorer'),
        );
    }

    /** The sort order the site really uses for $sort (a price order while prices are hidden → the default, else A–Z). */
    public static function effective_sort(string $sort): string
    {
        $front = self::front_sort_options();
        return isset($front[$sort]) ? $sort : (isset($front[self::DEFAULT_SORT]) ? self::DEFAULT_SORT : 'title-asc');
    }

    /** Sort orders offered on the site: without the price ones while prices are not shown. */
    public static function front_sort_options(): array
    {
        $options = self::sort_options();
        if (!UnitData::prices_public()) {
            unset($options['price-asc'], $options['price-desc']);
        }
        return $options;
    }

    /**
     * Statuses the list can show (public and visible) – the "Show statuses" options.
     */
    public static function status_options(): array
    {
        $options = array();
        foreach (Statuses::all() as $key => $status) {
            if (!empty($status['public']) && !empty($status['visible'])) {
                $options[$key] = $status['label'];
            }
        }
        return $options;
    }

    /**
     * Units list HTML for a scope: estate / building / floor or 0 = all units.
     *
     * @param string[] $types  limit to unit types (empty = all)
     * @param string   $viewer HTML id of the plan the list is linked to (list below the plan, list="1")
     * @param string[] $statuses shown statuses, e.g. available, reserved (empty = all visible)
     * @param string   $default_type type selected at start in the "Type" filter (e.g. apartment; empty = from the settings, 'all' = All)
     * @param string   $default_sort starting sort order, e.g. price-asc (empty = from the settings; unknown = DEFAULT_SORT)
     * @param array    $default_ranges starting filters: ['area' => [from, to], 'price' => [from, to]] (null = no limit on that side), 'status' => status key selected at start
     */
    public static function render(int $root_id = 0, array $types = array(), string $viewer = '', array $statuses = array(), string $default_type = '', string $default_sort = '', array $default_ranges = array(), string $layout = '', array $paging = array(), bool $cache = true): string
    {
        if (Settings::is_preview()) {
            return ''; // Plan tab preview shows the plan only (the list has its own sketch in Settings › Units list)
        }
        
        $layout = $layout ?: 'table';
        // Not set in the block / shortcode ('') – the defaults from Settings › Appearance; 'all' = explicitly none.
        $settings     = Settings::get();
        $default_type = $default_type === '' ? (string) ($settings['list_default_type'] ?? '') : $default_type;
        $default_type = $default_type === 'all' ? '' : $default_type;
        $default_sort = $default_sort === '' ? (string) ($settings['list_default_sort'] ?? '') : $default_sort;
        $status       = (string) ($default_ranges['status'] ?? '');
        $status       = $status === '' ? (string) ($settings['list_default_status'] ?? '') : $status;
        $default_ranges['status'] = $status === 'all' ? '' : $status;
        $paging = self::paging($paging['mode'] ?? '', $paging['per'] ?? 0);
        if ($cache && RenderCache::enabled()) {
            // Root check before the cache: the error message depends on permissions, and the list scripts must be enqueued.
            if ($root_id) {
                $root = get_post($root_id);
                if (!$root || !\Bexp\Hierarchy::is_live($root->ID) || !in_array($root->post_type, array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR), true)) {
                    return '';
                }
            }
            $number = self::next_instance();
            return RenderCache::remember(
                'units',
                array($root_id, $types, $viewer, $statuses, $default_type, $default_sort, $default_ranges, $layout, $paging),
                array('units-list.php'),
                array('bexp-units' => $number),
                function () use ($root_id, $types, $viewer, $statuses, $default_type, $default_sort, $default_ranges, $layout, $paging) {
                    return self::render($root_id, $types, $viewer, $statuses, $default_type, $default_sort, $default_ranges, $layout, $paging, false);
                },
                array(self::class, 'reserve')
            );
        }

        if ($root_id) {
            $root = get_post($root_id);
            if (!$root || !\Bexp\Hierarchy::is_live($root->ID) || !in_array($root->post_type, array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR), true)) {
                return Viewer::root_error($root_id, __('Building Explorer: select a published estate, building or floor (or leave it empty for all units).', 'building-explorer'));
            }
        }

        self::enqueue();
        self::$instances++;
        Contact::require_dialog();

        $rows = array_map(function ($unit) use ($layout) {
            $row = self::row($unit);
            
            return $row;
        }, self::units($root_id, $types, $statuses));
        usort($rows, array(self::class, 'default_order'));

        // Linked with a plan: JS shows the building filter only at the estate level, the storey filter – only at the building level.
        $filters = self::filters($rows);
        // Default type only when the type filter exists and has this value.
        $filters['defaultType'] = isset($filters['types'][$default_type]) ? $default_type : '';
        $filters['defaultSort'] = self::effective_sort((string) $default_sort);
        // Default slider ranges – clipped to the range of units on the list; outside it / reversed = none.
        $filters['defaultArea']  = self::clamp_range($default_ranges['area'] ?? null, $filters['area']);
        $filters['defaultPrice'] = self::clamp_range($default_ranges['price'] ?? null, $filters['price']);
        // Default status only when the status filter exists and has this value.
        $default_status = (string) ($default_ranges['status'] ?? '');
        $filters['defaultStatus'] = isset($filters['statuses'][$default_status]) ? $default_status : '';
        $filters = self::drop_single($filters);

        return Templates::render('units-list.php', array(
            'id'       => 'bexp-units-' . self::$instances,
            'viewer'   => $viewer,
            'rows'     => $rows,
            'filters'  => $filters,
            'perPage'  => $paging['per'], // 0 = all (no splitting)
            'pagination' => $paging['mode'],
            'layout'   => $layout,
            'currency' => \Bexp\Currencies::current(),
        ));
    }

    

    

    /** Ways of splitting the list (list_pagination setting, block, shortcode pagination="…"). */
    public static function pagination_options(): array
    {
        return array(
            'more'  => __('“Show more” button', 'building-explorer'),
            'pages' => __('Page numbers', 'building-explorer'),
            'none'  => __('All units at once', 'building-explorer'),
        );
    }

    /** Units per page: 1–MAX_PER_PAGE; any other value – 0 (= from the settings). */
    public static function per_page($value): int
    {
        $value = (int) $value;
        return $value > 0 ? min($value, self::MAX_PER_PAGE) : 0;
    }

    /**
     * List splitting from the block / shortcode (empty = from the Units list settings).
     *
     * @return array{mode: string, per: int} per = 0 with "all at once"
     */
    public static function paging($mode = '', $per = 0): array
    {
        $settings = Settings::get();
        $mode     = in_array($mode, self::PAGINATIONS, true) ? $mode : (in_array($settings['list_pagination'] ?? '', self::PAGINATIONS, true) ? $settings['list_pagination'] : 'more');
        $per      = self::per_page($per) ?: (self::per_page($settings['list_per_page'] ?? 0) ?: self::PER_PAGE);
        return array('mode' => $mode, 'per' => $mode === 'none' ? 0 : $per);
    }

    

    

    /** Number the next list on the page will get (id bexp-units-N). */
    public static function next_instance(): int
    {
        return self::$instances + 1;
    }

    /** Side effects of a list render taken from the cache (RenderCache): scripts, instance number, enquiry window. */
    public static function reserve(): void
    {
        self::enqueue();
        self::$instances++;
        Contact::require_dialog();
    }

    // ---------- Dane ----------

    /**
     * Opublikowane, widoczne na stronie lokale w zakresie (z opublikowanymi rodzicami).
     *
     * @return \WP_Post[]
     */
    private static function units(int $root_id, array $types, array $statuses = array()): array
    {
        $parents = self::published_parents($root_id);
        if (!$parents) {
            return array();
        }

        $units = get_posts(array(
            'post_type'       => PostTypes::UNIT,
            'post_status'     => 'publish',
            'post_parent__in' => $parents,
            'posts_per_page'  => -1,
            'no_found_rows'   => true,
        ));

        return array_values(array_filter($units, function ($unit) use ($types, $statuses) {
            if (!UnitData::is_public($unit->ID) || empty(UnitData::status($unit->ID)['visible'])) {
                return false;
            }
            if ($statuses && !in_array(UnitData::status_key($unit->ID), $statuses, true)) {
                return false;
            }
            return !$types || in_array(UnitTypes::of($unit->ID), $types, true);
        }));
    }

    /**
     * IDs of buildings and floors (published, with published ancestors) in which units are looked up.
     */
    private static function published_parents(int $root_id): array
    {
        $statuses = array('post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => -1, 'no_found_rows' => true);

        if ($root_id === 0) {
            // All: buildings without an estate or in a published estate.
            $estates   = get_posts(array_merge($statuses, array('post_type' => PostTypes::ESTATE)));
            $buildings = array_filter(get_posts(array_merge($statuses, array('post_type' => PostTypes::BUILDING))), function ($id) use ($estates) {
                $parent = (int) get_post_field('post_parent', $id);
                return $parent === 0 || in_array($parent, $estates, true);
            });
        } elseif (get_post_type($root_id) === PostTypes::ESTATE) {
            $buildings = get_posts(array_merge($statuses, array('post_type' => PostTypes::BUILDING, 'post_parent' => $root_id)));
        } elseif (get_post_type($root_id) === PostTypes::BUILDING) {
            $buildings = array($root_id);
        } else {
            return array($root_id); // floor
        }

        $buildings = array_values($buildings);
        $floors    = $buildings ? get_posts(array_merge($statuses, array('post_type' => PostTypes::FLOOR, 'post_parent__in' => $buildings))) : array();
        return array_merge($buildings, $floors);
    }

    /**
     * Wiersz listy (dane do szablonu i do JS).
     */
    private static function row(\WP_Post $unit): array
    {
        $status   = UnitData::status($unit->ID);
        $status_k = UnitData::status_key($unit->ID);
        $parent   = (int) $unit->post_parent;
        $floor    = get_post_type($parent) === PostTypes::FLOOR ? $parent : 0;
        $building = $floor ? (int) get_post_field('post_parent', $floor) : $parent;
        $level    = $floor ? get_post_meta($floor, 'bexp_level', true) : '';
        $area     = (float) get_post_meta($unit->ID, 'bexp_area', true);
        $price    = (float) UnitData::public_price($unit->ID); // null when the price of a sold unit is hidden
        $rooms    = UnitTypes::uses($unit->ID, 'bexp_rooms') ? get_post_meta($unit->ID, 'bexp_rooms', true) : '';
        $type     = UnitTypes::of($unit->ID);
        $owner    = Accessories::owner($unit->ID);
        $owner    = ($owner && UnitData::is_public($owner)) ? $owner : 0;
        // Features (outdoor areas the unit type uses and has), exposure and completion – for the filters.
        $features = array();
        foreach (array_keys(self::feature_options()) as $feature) {
            $meta = 'bexp_' . $feature . '_area';
            if (UnitTypes::uses($unit->ID, $meta) && (float) get_post_meta($unit->ID, $meta, true) > 0) {
                $features[] = $feature;
            }
        }
        $exposure   = UnitTypes::uses($unit->ID, 'bexp_exposure')
            ? array_values(array_intersect(array_keys(self::exposure_options()), (array) get_post_meta($unit->ID, 'bexp_exposure', true)))
            : array();
        $completion = Completion::for_unit($unit->ID);

        return array(
            'id'          => $unit->ID,
            'title'       => html_entity_decode(get_the_title($unit), ENT_QUOTES, 'UTF-8'),
            'number'      => (string) get_post_meta($unit->ID, 'bexp_number', true),
            'type'        => $type,
            'typeLabel'   => UnitTypes::options()[$type] ?? '',
            'status'      => $status_k,
            'statusLabel' => $status['label'],
            'statusColor' => $status['color'],
            // Order of statuses from the settings (available → reserved → sold) – for sorting by the column.
            'statusOrder' => (int) array_search($status_k, array_keys(Statuses::all()), true),
            'available'   => !empty($status['available']),
            'clickable'   => !empty($status['clickable']),
            'building'    => $building,
            'buildingName' => $building ? html_entity_decode(get_the_title($building), ENT_QUOTES, 'UTF-8') : '',
            'level'       => $level === '' ? null : (int) $level,
            // Storey in the table and filter: the number alone (1, 0, -1) or the full name (Settings › Units list).
            'levelLabel'  => $level === '' ? '' : (Settings::get()['list_level'] === 'name' ? Levels::label((int) $level) : (string) (int) $level),
            'rooms'       => $rooms === '' ? null : (int) $rooms,
            'area'        => $area ?: null,
            'areaText'    => $area ? Format::area($area) : '',
            'price'       => $price ?: null,
            'priceText'   => $price ? Format::price($price) : '',
            'priceOldText' => ($old = UnitData::public_old_price($unit->ID)) ? Format::price($old) : '', // struck through during a promotion
            'promo'       => UnitData::promo($unit->ID), // badge text, '' = not highlighted
            'priceLowestText' => ($lowest = UnitData::public_lowest($unit->ID)) ? Format::price($lowest['price']) : '',
            'lowestReduced' => $lowest ? $lowest['reduced'] : false, // (i) text: before the reduction / in the last 30 days
            'priceM2Text' => ($price && $area) ? Format::price($price / $area, 2) : '', // full value with the decimals, as in the unit window (user 2026-12-09)
            // "Price history" button: openable unit with a visible price, setting on (REST units/<id>/prices checks the same).
            'history'     => $price && !empty($status['clickable']) && !empty(Settings::get()['price_history_public']),
            'features'    => $features,
            'exposure'    => $exposure,
            'completion'  => $completion !== '' ? $completion : null,
            'completionText'  => Completion::label($completion),
            'completionOrder' => Completion::order($completion),
            'url'         => get_permalink($unit),
            // Garage / storage room assigned to an apartment – a click opens the apartment.
            'owner'       => $owner ? array('id' => $owner, 'title' => html_entity_decode(get_the_title($owner), ENT_QUOTES, 'UTF-8'), 'url' => get_permalink($owner)) : null,
        );
    }

    /** "Features" filter: outdoor areas (key = bexp_<key>_area). */
    public static function feature_options(): array
    {
        return array(
            'balcony' => __('Balcony', 'building-explorer'),
            'terrace' => __('Terrace', 'building-explorer'),
            'garden'  => __('Garden', 'building-explorer'),
        );
    }

    /** Exposure options in compass order (from the unit field). */
    public static function exposure_options(): array
    {
        static $options = null;
        if ($options === null) {
            $options = Fields::definitions(PostTypes::UNIT)['bexp_exposure']['options'];
        }
        return $options;
    }

    /** Default order: building, storey from the lowest, number. */
    private static function default_order(array $a, array $b): int
    {
        return strnatcasecmp($a['buildingName'], $b['buildingName'])
            ?: (($a['level'] ?? 0) <=> ($b['level'] ?? 0))
            ?: strnatcasecmp($a['number'] !== '' ? $a['number'] : $a['title'], $b['number'] !== '' ? $b['number'] : $b['title']);
    }

    /**
     * Filters that can be enabled / disabled in the Settings ("Units list" section).
     */
    public static function filter_options(): array
    {
        $options = array(
            'type'      => __('Type', 'building-explorer'),
            'building'  => __('Building', 'building-explorer'),
            'level'     => __('Storey', 'building-explorer'),
            'rooms'     => __('Rooms', 'building-explorer'),
            'features'  => __('Features', 'building-explorer'),
            'exposure'  => __('Exposure', 'building-explorer'),
            'completion' => __('Completion', 'building-explorer'),
            'area'      => __('Area', 'building-explorer'),
            'price'     => __('Price', 'building-explorer'),
            'status'    => __('Status', 'building-explorer'),
            'promo'     => __('Promotions', 'building-explorer'),
            'sort'      => __('Sort by', 'building-explorer'),
        );
        
        return $options;
    }

    /**
     * Table columns to enable / disable (the unit name is always there).
     */
    public static function column_options(): array
    {
        return array(
            'building' => __('Building', 'building-explorer'),
            'level'    => __('Storey', 'building-explorer'),
            'type'     => __('Type', 'building-explorer'),
            'rooms'    => __('Rooms', 'building-explorer'),
            'area'     => __('Area', 'building-explorer'),
            'completion' => __('Completion', 'building-explorer'),
            'price'    => __('Price', 'building-explorer'),
            'history'  => __('Price history', 'building-explorer'), // only with "Show the price history of units on the site"
            'status'   => __('Status', 'building-explorer'),
        );
    }

    /**
     * Filters / columns enabled in the settings (null = all – the state after installation).
     */
    public static function enabled(string $setting, array $all): array
    {
        $value = Settings::get()[$setting] ?? null;
        return is_array($value) ? array_values(array_intersect(array_keys($all), $value)) : array_keys($all);
    }

    /**
     * Select lists with only one value to choose (e.g. "Type" when all units are apartments) – nothing to filter, so
     * the field is left out (user 2026-12-09: less to scroll on a phone). Kept when the block / shortcode starts with
     * that value (the field shows the starting filter and "Clear filters" goes back to it). Building and storey stay
     * even with one value – they follow the plan (linked list: building at the estate level, storey at the building level).
     */
    private static function drop_single(array $filters): array
    {
        $defaults = array('types' => 'defaultType', 'statuses' => 'defaultStatus');
        foreach (array('types', 'rooms', 'features', 'exposure', 'completion', 'statuses') as $key) {
            $kept = isset($defaults[$key]) && ($filters[$defaults[$key]] ?? '') !== '';
            if (!$kept && count($filters[$key] ?? array()) < 2) {
                $filters[$key] = array();
            }
        }
        return $filters;
    }

    /**
     * Filters and columns enabled in the settings, with the values present on the list (drop_single() then leaves out
     * select lists with one value). Sliders – when there is a range (min < max).
     */
    private static function filters(array $rows): array
    {
        $types = $buildings = $levels = $rooms = array();
        $areas = $prices = array();
        $features = $exposure = $completion = array();
        foreach ($rows as $row) {
            $features = $features + array_flip($row['features']);
            $exposure = $exposure + array_flip($row['exposure']);
            if ($row['completion'] !== null) {
                $completion[$row['completion']] = $row['completionOrder'];
            }
            $types[$row['type']] = $row['typeLabel'];
            if ($row['building']) {
                $buildings[$row['building']] = $row['buildingName'];
            }
            if ($row['level'] !== null) {
                $levels[$row['level']] = $row['levelLabel'];
            }
            if ($row['rooms'] !== null) {
                $rooms[$row['rooms']] = true;
            }
            if ($row['area']) {
                $areas[] = $row['area'];
            }
            if ($row['price']) {
                $prices[] = $row['price'];
            }
        }
        asort($buildings, SORT_NATURAL | SORT_FLAG_CASE);
        $present  = array_flip(array_column($rows, 'status'));
        $statuses = array_intersect_key(self::status_options(), $present);
        ksort($levels);
        ksort($rooms);
        asort($completion);
        $completion = array_combine(array_keys($completion), array_map(array(Completion::class, 'label'), array_map('strval', array_keys($completion))));

        $on   = array_flip(self::enabled('list_filters', self::filter_options()));
        $cols = array_flip(self::enabled('list_columns', self::column_options()));

        return array(
            'types'     => isset($on['type']) ? $types : array(),
            'buildings' => isset($on['building']) ? $buildings : array(),
            'levels'    => isset($on['level']) ? $levels : array(),
            'rooms'     => isset($on['rooms']) ? array_keys($rooms) : array(),
            // Multiple choice, only values present on the list (in a fixed order).
            'features'  => isset($on['features']) ? array_intersect_key(self::feature_options(), $features) : array(),
            'exposure'  => isset($on['exposure']) ? array_intersect_key(self::exposure_options(), $exposure) : array(),
            'completion' => isset($on['completion']) ? $completion : array(),
            // Area slider – when there is a range to choose.
            'area'      => (isset($on['area']) && $areas && floor(min($areas)) < ceil(max($areas))) ? array((int) floor(min($areas)), (int) ceil(max($areas))) : null,
            // Price slider – step 1000, bounds rounded to whole thousands.
            'price'     => (isset($on['price']) && $prices && floor(min($prices) / 1000) < ceil(max($prices) / 1000)) ? array((int) floor(min($prices) / 1000) * 1000, (int) ceil(max($prices) / 1000) * 1000) : null,
            // Status: statuses present on the list in the order from the settings.
            'statuses'  => isset($on['status']) ? $statuses : array(),
            'promo'     => isset($on['promo']) && array_filter(array_column($rows, 'promo')), // "Only promotions" – when a unit is highlighted
            'hasPromo'  => (bool) array_filter(array_column($rows, 'promo')), // "Promotions first" in the sort list
            'sort'      => isset($on['sort']),
            // The "Unit" column shown or only for screen readers.
            'titleHidden' => empty(Settings::get()['list_col_title']),
            // Columns enabled in the settings (building – when the units have a building).
            'columns'   => array_keys(array_filter(array(
                'building' => isset($cols['building']) && $buildings,
                'level'    => isset($cols['level']),
                'type'     => isset($cols['type']),
                'rooms'    => isset($cols['rooms']),
                'area'     => isset($cols['area']),
                'completion' => isset($cols['completion']) && $completion,
                'price'    => isset($cols['price']) && UnitData::prices_public(),
                'history'  => isset($cols['history']) && !empty(Settings::get()['price_history_public']) && UnitData::prices_public(),
                'status'   => isset($cols['status']),
            ))),
        );
    }
}
