<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Plugin REST API (namespace bexp/v1):
 * - GET  units/{id}          – unit details for the unit window (UnitData::get()); only UnitData::is_openable() units.
 * - GET  units/{id}/prices   – public price history: only with the setting price_history_public, an openable unit and a
 *                              price that is not hidden; rows from PriceHistory::public_rows() (one per day, no repeats).
 * - POST outlines/{parent}   – the outline editor saves the outlines of existing child items. Items are never created
 *                              from an outline – first the unit / floor / building, then its outline.
 */
final class Rest
{
    const NS = 'bexp/v1';

    public function hooks(): void
    {
        add_action('rest_api_init', array($this, 'routes'));
        add_filter('rest_prepare_' . PostTypes::UNIT, array($this, 'hide_sold_price'), 10, 2);
    }

    /**
     * /wp/v2/bexp_unit: the hidden price of a sold unit does not leave in the meta (editors still see it).
     */
    public function hide_sold_price($response, $post)
    {
        if (!($response instanceof \WP_REST_Response) || current_user_can('edit_post', $post->ID) || !UnitData::price_hidden($post->ID)) {
            return $response;
        }
        $data = $response->get_data();
        if (isset($data['meta']) && is_array($data['meta'])) {
            foreach (array('bexp_price', 'bexp_price_promo', 'bexp_price_net') as $key) {
                if (array_key_exists($key, $data['meta'])) {
                    $data['meta'][$key] = null;
                }
            }
            $response->set_data($data);
        }
        return $response;
    }

    public function routes(): void
    {
        register_rest_route(self::NS, '/outlines/(?P<parent>\d+)', array(
            'methods'             => 'POST',
            'callback'            => array($this, 'save_outlines'),
            'permission_callback' => array($this, 'can_edit_parent'),
            'args'                => array(
                'outlines' => array('type' => 'object', 'required' => true),
            ),
        ));

        // Public, only with the setting "Show the price history of units on the site": price changes of an openable unit.
        register_rest_route(self::NS, '/units/(?P<id>\d+)/prices', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'prices'),
            'permission_callback' => '__return_true',
        ));

        // Public: unit details for the modal window (only units that can be opened: public and clickable).
        register_rest_route(self::NS, '/units/(?P<id>\d+)', array(
            'methods'             => 'GET',
            'callback'            => array($this, 'unit'),
            'permission_callback' => '__return_true',
        ));
    }

    public function unit(\WP_REST_Request $request)
    {
        $id = (int) $request['id'];
        // Sample estate (previews in Settings) – administrators only.
        if (Sample::is_unit($id) && current_user_can('manage_options')) {
            $unit = Sample::unit($id);
            return rest_ensure_response(array('id' => $id, 'title' => $unit['title'], 'url' => '#', 'html' => Frontend\Templates::render('unit-details.php', array('unit' => $unit, 'context' => 'modal'))));
        }
        if (!UnitData::is_openable($id)) {
            return new \WP_Error('bexp_not_found', __('Unit not found.', 'building-explorer'), array('status' => 404));
        }

        $unit = UnitData::get($id);
        return rest_ensure_response(array(
            'id'    => $id,
            'title' => html_entity_decode($unit['title'], ENT_QUOTES, 'UTF-8'),
            'url'   => $unit['permalink'],
            'html'  => Frontend\Templates::render('unit-details.php', array('unit' => $unit, 'context' => 'modal')),
        ));
    }

    public function prices(\WP_REST_Request $request)
    {
        $id = (int) $request['id'];
        if (empty(Settings::get()['price_history_public']) || !UnitData::is_openable($id) || UnitData::price_hidden($id)) {
            return new \WP_Error('bexp_not_found', __('Unit not found.', 'building-explorer'), array('status' => 404));
        }
        return rest_ensure_response(array(
            'id'    => $id,
            'title' => html_entity_decode(get_the_title($id), ENT_QUOTES, 'UTF-8'),
            'rows'  => PriceHistory::public_rows($id),
        ));
    }

    public function can_edit_parent(\WP_REST_Request $request): bool
    {
        $parent = get_post((int) $request['parent']);
        return $parent && in_array($parent->post_type, PostTypes::all(), true) && current_user_can('edit_post', $parent->ID);
    }

    public function save_outlines(\WP_REST_Request $request)
    {
        $saved = Outlines::save((int) $request['parent'], (array) $request['outlines']);
        return rest_ensure_response(array('saved' => $saved));
    }
}
