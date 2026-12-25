<?php

namespace Bexp\Frontend;

use Bexp\Hierarchy;
use Bexp\PostTypes;

defined('ABSPATH') || exit;

/**
 * Blocks: "Building Explorer" (building-explorer/viewer), "Units list" (building-explorer/units).
 * In the editor the plan block shows the plan image (options.image) and the real sorting (UnitsList::effective_sort()).
 */
final class Block
{
    public function hooks(): void
    {
        add_action('init', array($this, 'register'));
        add_action('enqueue_block_editor_assets', array($this, 'editor_data'));
    }

    const BLOCKS = array('building-explorer/viewer', 'building-explorer/units');

    /**
     * Block wrapper: the width chosen in the editor (alignwide / alignfull) and the extra CSS classes reach the page
     * only through get_block_wrapper_attributes() – without it "Wide width" changed nothing.
     */
    private static function wrap(string $html): string
    {
        return $html === '' ? '' : '<div ' . get_block_wrapper_attributes() . '>' . $html . '</div>';
    }

    

    public function register(): void
    {
        
        $blocks = array(
            register_block_type(BEXP_DIR . 'assets/blocks/viewer', array(
                'render_callback' => function ($attributes) {
                    $layout = '';
                    
                    return self::wrap(Viewer::render(
                        (int) ($attributes['id'] ?? 0),
                        !empty($attributes['list']),
                        UnitsList::keys($attributes['types'] ?? array()),
                        UnitsList::keys($attributes['statuses'] ?? array()),
                        sanitize_key($attributes['defaultType'] ?? ''),
                        (string) ($attributes['defaultSort'] ?? ''),
                        UnitsList::ranges(
                            array($attributes['defaultAreaMin'] ?? 0, $attributes['defaultAreaMax'] ?? 0),
                            array($attributes['defaultPriceMin'] ?? 0, $attributes['defaultPriceMax'] ?? 0),
                            (string) ($attributes['defaultStatus'] ?? '')
                        ),
                        $layout,
                        UnitsList::paging($attributes['listPagination'] ?? '', $attributes['listPerPage'] ?? 0),
                        Viewer::follow_value($attributes['listFollow'] ?? '')
                    ));
                },
            )),
            register_block_type(BEXP_DIR . 'assets/blocks/units', array(
                'render_callback' => function ($attributes) {
                    $layout = '';
                    
                    return self::wrap(UnitsList::render(
                        (int) ($attributes['id'] ?? 0),
                        UnitsList::keys($attributes['types'] ?? array()),
                        '',
                        UnitsList::keys($attributes['statuses'] ?? array()),
                        sanitize_key($attributes['defaultType'] ?? ''),
                        (string) ($attributes['defaultSort'] ?? ''),
                        UnitsList::ranges(
                            array($attributes['defaultAreaMin'] ?? 0, $attributes['defaultAreaMax'] ?? 0),
                            array($attributes['defaultPriceMin'] ?? 0, $attributes['defaultPriceMax'] ?? 0),
                            (string) ($attributes['defaultStatus'] ?? '')
                        ),
                        $layout,
                        UnitsList::paging($attributes['pagination'] ?? '', $attributes['perPage'] ?? 0)
                    ));
                },
            )),
        );
        

        // JS translations of the blocks (languages/building-explorer-<locale>-<md5>.json from tools/i18n.php).
        foreach (array_filter($blocks) as $block) {
            foreach ($block->editor_script_handles as $handle) {
                wp_set_script_translations($handle, 'building-explorer', BEXP_DIR . 'languages');
            }
        }
    }

    /**
     * Area and price range of published units for each estate / building / floor (key = its ID, 0 = all units),
     * rounded like the list sliders (whole m², whole thousands). Only shown as hints in the block settings.
     */
    private static function ranges(): array
    {
        $raw = array();
        foreach (get_posts(array('post_type' => PostTypes::UNIT, 'post_status' => 'publish', 'posts_per_page' => -1, 'fields' => 'ids')) as $id) {
            $area  = (float) get_post_meta($id, 'bexp_area', true);
            $price = (float) \Bexp\UnitData::current_price($id);
            foreach (array_merge(array(0), get_post_ancestors($id)) as $scope) {
                if ($area > 0) {
                    $raw[$scope]['area'][] = $area;
                }
                if ($price > 0) {
                    $raw[$scope]['price'][] = $price;
                }
            }
        }
        $out = array();
        foreach ($raw as $scope => $values) {
            $out[$scope] = array(
                'area'  => empty($values['area']) ? null : array((int) floor(min($values['area'])), (int) ceil(max($values['area']))),
                'price' => empty($values['price']) ? null : array((int) floor(min($values['price']) / 1000) * 1000, (int) ceil(max($values['price']) / 1000) * 1000),
            );
        }
        return $out;
    }

    /**
     * Items to choose from in the block settings.
     */
    public function editor_data(): void
    {
        $options = array();
        foreach (array(PostTypes::ESTATE, PostTypes::BUILDING, PostTypes::FLOOR) as $post_type) {
            $type = get_post_type_object($post_type);
            foreach (get_posts(array(
                'post_type'      => $post_type,
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                'orderby'        => 'title',
                'order'          => 'ASC',
            )) as $post) {
                $location  = Hierarchy::location_label($post->ID);
                $image     = (int) get_post_meta($post->ID, 'bexp_plan_image', true);
                $options[] = array(
                    'value' => $post->ID,
                    'label' => $type->labels->singular_name . ': ' . ($location !== '' ? $location . ' › ' : '') . get_the_title($post),
                    // the plan picture as a still preview in the block box (the interactive plan runs on the page)
                    'image' => $image ? (string) wp_get_attachment_image_url($image, 'medium_large') : '',
                );
            }
        }

        // Unit list checklists: types and statuses (order as in the settings).
        $pairs  = function (array $map) {
            $out = array();
            foreach ($map as $value => $label) {
                $out[] = array('value' => (string) $value, 'label' => $label);
            }
            return $out;
        };
        $data = array(
            'options'  => $options,
            'types'    => $pairs(\Bexp\UnitTypes::options()),
            'statuses' => $pairs(UnitsList::status_options()),
            // as on the site: without price sorting while prices are hidden (the block said "Price" and the page sorted A–Z)
            'sorts'    => $pairs(UnitsList::front_sort_options()),
            // List splitting: options + the setting from Settings › Units list (label "As in settings (…)").
            'paginations' => $pairs(UnitsList::pagination_options()),
            'paging'   => UnitsList::paging(),
            // List defaults from Settings › Appearance – "As in settings (…)" in the block.
            'listDefaults' => array(
                'sort'   => UnitsList::effective_sort((string) (\Bexp\Settings::get()['list_default_sort'] ?? UnitsList::DEFAULT_SORT)),
                'type'   => \Bexp\Settings::get()['list_default_type'] ?? '',
                'status' => \Bexp\Settings::get()['list_default_status'] ?? '',
                'follow' => !empty(\Bexp\Settings::get()['list_follow_plan']),
            ),
            // Smallest / largest area and price per estate / building / floor (0 = all) – placeholders of the default ranges.
            'ranges'   => self::ranges(),
            'number'   => \Bexp\Format::separators(), // thousands / decimal separators for the summary in the block box
        );
        
        $script = 'window.bexpBlock = ' . wp_json_encode($data) . ';';
        foreach (self::BLOCKS as $name) {
            $block = \WP_Block_Type_Registry::get_instance()->get_registered($name);
            foreach ($block ? $block->editor_script_handles : array() as $handle) {
                wp_add_inline_script($handle, $script, 'before');
            }
        }
    }
}
