<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Sample estate for the previews in Settings (Plan, Unit card): the same look for everyone, also right after installing,
 * without any data of the site. Data and images in assets/sample/ (made by tools/export-sample.php): an estate with two
 * buildings, four floors each, eight apartments per floor.
 *
 * Nothing is saved: the items get IDs from a range no post uses (BASE…), the images too (IMAGE_BASE…) – the image_downsize
 * filter gives the file URL for them, so the templates (wp_get_attachment_image()) work unchanged. Names are built in the
 * site language; statuses, prices and highlighting follow the current settings.
 */
final class Sample
{
    /** "How such a picture looks": thumbnail of a sample image (click = full size) for the plan image of this post type. */
    public static function example(string $post_type): string
    {
        $files = array(PostTypes::ESTATE => 'estate.jpg', PostTypes::BUILDING => 'building-a.jpg', PostTypes::FLOOR => 'floor-plan-1.jpg');
        if (!isset($files[$post_type])) {
            return '';
        }
        $url = BEXP_URL . 'assets/sample/' . $files[$post_type];
        return '<a class="bexp-example" href="' . esc_url($url) . '" target="_blank" rel="noopener"><img src="' . esc_url($url) . '" alt="" width="110" loading="lazy">'
            . '<span><b>' . esc_html__('Example', 'building-explorer') . '</b>' . esc_html__('This is not your picture. Click to enlarge.', 'building-explorer') . '</span></a>';
    }

    /** IDs of the sample items: estate = BASE, buildings / floors BASE + 100 × building (+ floor), units from BASE + 10000. */
    const BASE = 1900000000;

    /** IDs of the sample images. */
    const IMAGE_BASE = 1900900000;

    /** @var array|null raw data from sample.json */
    private static $data = null;

    /** @var array<int, array> unit ID => unit data with its place (building letter, level) */
    private static $units = array();

    /** @var array<int, string> image ID => file name */
    private static $images = array();

    public function hooks(): void
    {
        add_filter('image_downsize', array(self::class, 'downsize'), 10, 2);
    }

    public static function is_unit(int $id): bool
    {
        self::load();
        return isset(self::$units[$id]);
    }

    /**
     * Sample image: the file URL and its size (all sizes = the same file, it is small enough).
     *
     * @param array|false $out
     * @return array|false
     */
    public static function downsize($out, $id)
    {
        $id = (int) $id;
        if ($id < self::IMAGE_BASE || $id >= self::IMAGE_BASE + 1000) {
            return $out;
        }
        self::load();
        $image = self::image($id);
        return $image ? array($image['url'], $image['width'], $image['height'], false) : $out;
    }

    /** The estate as a post for the viewer.php template (title and ID only). */
    public static function root(): \WP_Post
    {
        self::load();
        return new \WP_Post((object) array(
            'ID'          => self::BASE,
            'post_title'  => (string) self::$data['title'],
            'post_type'   => PostTypes::ESTATE,
            'post_status' => 'publish',
            'filter'      => 'raw',
        ));
    }

    /**
     * Nodes for viewer.js – the same shape as Viewer::tree().
     */
    public static function tree(): array
    {
        self::load();
        $nodes    = array();
        $statuses = Statuses::all();
        $by_avail = Settings::areas_by_availability();
        $estate   = array('id' => self::BASE, 'type' => 'estate', 'title' => (string) self::$data['title'], 'parent' => 0, 'children' => array());
        $estate  += self::image_node((string) self::$data['image']);
        $all      = array();

        foreach (self::$data['buildings'] as $b => $building) {
            $building_id = self::BASE + 100 * ($b + 1);
            $node        = array('id' => $building_id, 'type' => 'building', 'title' => self::building_title($building['letter']), 'parent' => self::BASE, 'polygon' => $building['polygon'], 'children' => array());
            $node       += self::image_node((string) $building['image']);
            $in_building = array();
            foreach ($building['floors'] as $f => $floor) {
                $floor_id = $building_id + $f + 1;
                $level    = (int) $floor['level'];
                $fnode    = array('id' => $floor_id, 'type' => 'floor', 'title' => Levels::label($level), 'parent' => $building_id, 'polygon' => $floor['polygon'], 'level' => $level, 'children' => array());
                $fnode   += self::image_node((string) $floor['image']);
                $in_floor = array();
                foreach (self::$units as $id => $unit) {
                    if ($unit['building'] !== $b || $unit['floor'] !== $f) {
                        continue;
                    }
                    $key    = isset($statuses[$unit['status']]) ? $unit['status'] : Statuses::DEFAULT;
                    $status = $statuses[$key];
                    if (empty($status['public'])) {
                        continue;
                    }
                    $in_floor[]          = $key;
                    $fnode['children'][] = $id;
                    $data                = self::unit($id);
                    $nodes[$id]          = array(
                        'id'        => $id,
                        'type'      => 'unit',
                        'title'     => $unit['number'],
                        'parent'    => $floor_id,
                        'polygon'   => $unit['polygon'],
                        'status'    => $key,
                        'visible'   => !empty($status['visible']),
                        'clickable' => !empty($status['clickable']),
                        'summary'   => array_values(array_filter(array($data['area'], $unit['rooms'] ? sprintf(/* translators: %d: number of rooms */ _n('%d room', '%d rooms', $unit['rooms'], 'building-explorer'), $unit['rooms']) : '', $data['price']))),
                        'params'    => array_values(array_filter(array(
                            array(__('Area', 'building-explorer'), $data['area']),
                            array(__('Rooms', 'building-explorer'), $data['rooms']),
                            array(__('Price', 'building-explorer'), $data['price'], 'price'), // key: dimmed while prices are hidden
                        ), function ($row) {
                            return $row[1] !== '';
                        })),
                        'url'       => '#',
                    );
                }
                self::add_state($fnode, $in_floor, $statuses, Settings::show_counts('floor'), $by_avail);
                $nodes[$floor_id]     = $fnode;
                $node['children'][]   = $floor_id;
                $in_building          = array_merge($in_building, $in_floor);
            }
            self::add_state($node, $in_building, $statuses, Settings::show_counts('building'), $by_avail);
            $nodes[$building_id]  = $node;
            $estate['children'][] = $building_id;
            $all                  = array_merge($all, $in_building);
        }
        self::add_state($estate, $all, $statuses, Settings::show_counts(), $by_avail);
        $nodes[self::BASE] = $estate;
        return $nodes;
    }

    /**
     * Unit for the Unit card preview: an available apartment with the most rooms (a full card), else the first one.
     */
    public static function card_unit(): int
    {
        self::load();
        $best = 0;
        foreach (self::$units as $id => $unit) {
            if ($unit['status'] === 'available' && $unit['type'] === 'apartment' && (!$best || $unit['rooms'] > self::$units[$best]['rooms'])) {
                $best = $id;
            }
        }
        return $best ?: (int) array_key_first(self::$units);
    }

    /**
     * Data for the unit-details.php template – the same keys as UnitData::get().
     */
    public static function unit(int $id): array
    {
        self::load();
        $unit     = self::$units[$id];
        $statuses = Statuses::all();
        $key      = isset($statuses[$unit['status']]) ? $unit['status'] : Statuses::DEFAULT;
        $types    = UnitTypes::options();
        $type     = isset($types[$unit['type']]) ? $unit['type'] : UnitTypes::DEFAULT;
        $hidden   = !empty(Settings::get()['hide_sold_prices']) && $key === 'sold';
        $price    = $hidden ? 0 : (int) $unit['price'];
        $area     = (float) $unit['area'];
        $building = self::building_title($unit['letter']);
        $level    = Levels::label($unit['level']);
        $location = self::$data['title'] . ' › ' . $building;
        static $exposure_options = array();
        $exp_opts = $exposure_options[get_locale()] ?? ($exposure_options[get_locale()] = Fields::definitions(PostTypes::UNIT)['bexp_exposure']['options']);
        $exposure = implode(', ', array_filter(array_map(function ($k) use ($exp_opts) {
            return $exp_opts[$k] ?? '';
        }, (array) $unit['exposure'])));

        $media = array();
        foreach (array($unit['plan'], self::$data['buildings'][$unit['building']]['image'], self::$data['image']) as $i => $file) {
            $image_id = array_search($file, self::$images, true);
            if ($image_id) {
                $media[] = array('id' => (int) $image_id, 'label' => $i === 0 ? _x('Plan', 'unit image', 'building-explorer') : '', 'plan' => $i === 0);
            }
        }

        $params = array_filter(array(
            __('Unit type', 'building-explorer')    => $types[$type],
            __('Location', 'building-explorer')     => $location . ' › ' . $level,
            __('Area', 'building-explorer')         => $area ? Format::area($area) : '',
            __('Rooms', 'building-explorer')        => $unit['rooms'] ? (string) $unit['rooms'] : '',
            __('Balcony area', 'building-explorer') => $unit['balcony'] ? Format::area((float) $unit['balcony']) : '',
            __('Exposure', 'building-explorer')     => $exposure,
            __('Price', 'building-explorer')        => $price ? Format::price($price) : '',
            __('Price per m²', 'building-explorer') => ($price && $area) ? Format::price($price / $area, 2) : '',
        ));
        $details = array_diff_key($params, array_flip(array(__('Unit type', 'building-explorer'), __('Location', 'building-explorer'), __('Area', 'building-explorer'), __('Rooms', 'building-explorer'), __('Price', 'building-explorer'), __('Price per m²', 'building-explorer'))));

        return array(
            'typeLabel'     => $types[$type],
            'location'      => $location,
            'level'         => $level,
            'area'          => $area ? Format::area($area) : '',
            'rooms'         => $unit['rooms'] ? (string) $unit['rooms'] : '',
            'price'         => $price ? Format::price($price) : '',
            'priceOld'      => '',
            'promo'         => '',
            'priceLowest'   => '',
            'priceLowestLabel' => '',
            'completion'    => '',
            'pricePerM2'    => ($price && $area) ? Format::price($price / $area, 2) : '',
            'priceHistory'  => false,
            'details'       => $details,
            'id'            => $id,
            'title'         => $unit['number'],
            'number'        => $unit['number'],
            'status'        => $statuses[$key],
            'statusKey'     => $key,
            'params'        => $params,
            'plan'          => $media ? $media[0]['id'] : 0,
            'gallery'       => array(),
            'pdf'           => '#', // "Download unit card" – a secondary button in the preview
            'prospectus'    => '',
            'investmentUrl' => '',
            'media'         => $media,
            'video'         => '',
            'tour'          => null,
            'content'       => '<p>' . esc_html__('Sample unit – the data and images only show how the card looks.', 'building-explorer') . '</p>',
            'permalink'     => '#',
            'package'       => array('items' => array(), 'total' => ''),
            'owner'         => null,
            'standards'     => !empty(Settings::get()['unit_standards']) ? self::standards($area, (float) $price) : array(),
            'sellers'       => !empty(Settings::get()['unit_sellers']) ? array(array('id' => 0, 'order' => 0, 'name' => __('Anna Kowalska', 'building-explorer'), 'photo' => 0, 'position' => __('Sales advisor', 'building-explorer'), 'phone' => '+48 000 000 000', 'phoneHref' => 'tel:+48000000000', 'email' => 'anna.kowalska@example.com', 'whatsapp' => '', 'hours' => __('Mon–Fri 9:00–17:00', 'building-explorer'), 'languages' => __('Polish, English', 'building-explorer'))) : array(),
        );
    }

    /** Sample finish options (no images) – so the unit card preview shows the section. */
    private static function standards(float $area, float $price): array
    {
        $out = array();
        foreach (array(array(__('Developer standard', 'building-explorer'), 0), array(__('Turnkey', 'building-explorer'), 1800)) as $i => $row) {
            $out[] = array(
                'id'        => 0,
                'order'     => $i,
                'title'     => $row[0],
                'content'   => '',
                'image'     => 0,
                'gallery'   => array(),
                'pdf'       => '',
                'page'      => '',
                'rate'      => $row[1] ? Format::price($row[1]) . '/m²' : '',
                'withPrice' => ($row[1] && $area && $price) ? Format::price($price + $row[1] * $area) : '',
                'included'  => !$row[1] && $area && $price,
            );
        }
        return $out;
    }

    private static function building_title(string $letter): string
    {
        return __('Building', 'building-explorer') . ' ' . $letter;
    }

    /**
     * Availability counters and the state for coloring – like Viewer::add_node(), from the statuses of the sample units.
     */
    private static function add_state(array &$node, array $keys, array $statuses, bool $counts, bool $by_avail): void
    {
        $by_status = array_count_values($keys);
        $available = count(array_filter($keys, function ($key) use ($statuses) {
            return !empty($statuses[$key]['available']);
        }));
        if ($counts) {
            $node['counts'] = array('available' => $available, 'total' => count($keys), 'byStatus' => (object) $by_status);
        }
        if ($by_avail) {
            $node['availability'] = !$keys ? '' : ($available ? 'available' : (!empty($by_status['reserved']) ? 'reserved' : 'sold'));
        }
    }

    private static function image_node(string $file): array
    {
        $id    = array_search($file, self::$images, true);
        $image = $id ? self::image((int) $id) : null;
        return $image ? array('image' => array('url' => $image['url'], 'width' => $image['width'], 'height' => $image['height'], 'srcset' => '', 'alt' => '')) : array();
    }

    private static function image(int $id): ?array
    {
        static $sizes = array();
        if (!isset(self::$images[$id])) {
            return null;
        }
        $file = self::$images[$id];
        if (!isset($sizes[$file])) {
            $size         = @getimagesize(BEXP_DIR . 'assets/sample/' . $file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file = no image
            $sizes[$file] = $size ? array((int) $size[0], (int) $size[1]) : array(0, 0);
        }
        return $sizes[$file][0] ? array('url' => BEXP_URL . 'assets/sample/' . $file, 'width' => $sizes[$file][0], 'height' => $sizes[$file][1]) : null;
    }

    private static function load(): void
    {
        if (self::$data !== null) {
            return;
        }
        $json       = file_get_contents(BEXP_DIR . 'assets/sample/sample.json'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file of the plugin
        $data       = $json ? json_decode($json, true) : null;
        self::$data = is_array($data) ? $data : array('title' => '', 'image' => '', 'buildings' => array());

        $files = array((string) self::$data['image']);
        $next  = self::BASE + 10000;
        foreach (self::$data['buildings'] as $b => $building) {
            $files[] = (string) $building['image'];
            foreach ($building['floors'] as $f => $floor) {
                $files[] = (string) $floor['image'];
                foreach ($floor['units'] as $unit) {
                    $files[] = (string) $unit['plan'];
                    self::$units[$next++] = $unit + array('building' => $b, 'floor' => $f, 'letter' => $building['letter'], 'level' => (int) $floor['level']);
                }
            }
        }
        foreach (array_values(array_unique(array_filter($files))) as $i => $file) {
            self::$images[self::IMAGE_BASE + $i] = $file;
        }
    }
}
