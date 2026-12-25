<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Unit export to CSV in the import format (UnitImport::columns()): download, edit in Excel, upload back.
 *
 * A file uploaded unchanged gives only updates with no data changes. Semicolon, UTF-8 with BOM,
 * type / status as names, numbers with a decimal comma depending on the site language.
 */
final class UnitExport
{
    const STATUSES = array('publish', 'draft', 'pending', 'private', 'future');

    /** Columns always exported – they tell the import which unit is which. */
    const IDENTITY = array('unit_id', 'building', 'level', 'number');

    /**
     * Columns of the file: the identity columns + the chosen ones, in the order of UnitImport::columns().
     *
     * @param string[] $keys chosen columns; empty = all
     */
    public static function columns(array $keys = array()): array
    {
        $all = UnitImport::columns();
        return $keys ? array_intersect_key($all, array_flip(array_merge(self::IDENTITY, $keys))) : $all;
    }

    /**
     * @param int      $building_id 0 = all buildings
     * @param int      $floor_id    0 = all floors (only with a building)
     * @param string[] $keys        columns besides the identity ones; empty = all
     */
    public static function csv(int $building_id = 0, int $floor_id = 0, array $keys = array()): string
    {
        return UnitImport::to_csv(wp_list_pluck(self::columns($keys), 0), self::rows($building_id, $floor_id, $keys));
    }

    /**
     * The same as an Excel workbook ('' when the server cannot create it – then CSV).
     */
    public static function xlsx(int $building_id = 0, int $floor_id = 0, array $keys = array()): string
    {
        $columns = self::columns($keys);
        $numeric = array_keys(array_intersect(array_keys($columns), UnitImport::NUMERIC));
        return Spreadsheet::write(_x('units', 'sheet name', 'building-explorer'), wp_list_pluck($columns, 0), self::rows($building_id, $floor_id, $keys), $numeric);
    }

    /**
     * Export rows (column order as in UnitImport::columns()), sorted: building, storey, number.
     *
     * @return array<int, string[]>
     */
    public static function rows(int $building_id = 0, int $floor_id = 0, array $keys = array()): array
    {
        $buildings = get_posts(array(
            'post_type'      => PostTypes::BUILDING,
            'post_status'    => self::STATUSES,
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        ));

        // A building whose name is also used by another building is written as its ID (import recognizes both).
        $names = array_count_values(array_map(function ($post) {
            return UnitImport::norm(html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8'));
        }, $buildings));

        $fields  = Fields::definitions(PostTypes::UNIT);
        $columns = self::columns($keys);
        $types   = UnitTypes::options();
        $rows    = array();

        foreach ($buildings as $building) {
            if ($building_id && $building->ID !== $building_id) {
                continue;
            }
            $title         = html_entity_decode($building->post_title, ENT_QUOTES, 'UTF-8');
            $building_cell = ($names[UnitImport::norm($title)] ?? 0) > 1 || $title === '' ? (string) $building->ID : $title;

            // Unit parents: the building (without storeys) and its floors.
            $levels = array($building->ID => '');
            foreach (Levels::floors($building->ID) as $level => $floor) {
                $levels[$floor->ID] = (string) $level;
            }

            $units = get_posts(array(
                'post_type'       => PostTypes::UNIT,
                'post_parent__in' => $floor_id && isset($levels[$floor_id]) ? array($floor_id) : array_keys($levels),
                'post_status'     => self::STATUSES,
                'posts_per_page'  => -1,
                'no_found_rows'   => true,
            ));
            update_meta_cache('post', wp_list_pluck($units, 'ID'));

            $numbers       = array(); // unit ID -> number (for "belongs to")
            $building_rows = array();
            foreach ($units as $unit) {
                $numbers[$unit->ID] = (string) get_post_meta($unit->ID, 'bexp_number', true);
            }

            foreach ($units as $unit) {
                $row = array();
                foreach ($columns as $key => $column) {
                    switch ($key) {
                        case 'building':
                            $value = $building_cell;
                            break;
                        case 'level':
                            $value = $levels[$unit->post_parent] ?? '';
                            break;
                        case 'title':
                            $value = html_entity_decode($unit->post_title, ENT_QUOTES, 'UTF-8');
                            break;
                        case 'type':
                            $value = $types[UnitTypes::of($unit->ID)] ?? '';
                            break;
                        case 'description':
                            $value = $unit->post_content;
                            break;
                        case 'belongs_to':
                            // Only a main unit in the same building – the import accepts it the same way.
                            $owner = Accessories::owner($unit->ID);
                            $value = $owner ? ($numbers[$owner] ?? '') : '';
                            break;
                        default:
                            // status: the one the site shows (no value saved = the default status) – an empty cell
                            // made units created with "Add several units" look status-less in the export
                            $raw   = $column[1] === 'bexp_status' ? UnitData::status_key($unit->ID) : get_post_meta($unit->ID, $column[1], true);
                            $value = self::meta_value($fields[$column[1]], $raw);
                    }
                    $row[] = self::safe_cell($key, (string) $value);
                }
                $building_rows[] = array(
                    'level'  => $levels[$unit->post_parent] === '' ? 0 : (int) $levels[$unit->post_parent],
                    'number' => $numbers[$unit->ID],
                    'row'    => $row,
                );
            }

            usort($building_rows, function ($a, $b) {
                return ($a['level'] <=> $b['level']) ?: strnatcasecmp($a['number'], $b['number']);
            });
            foreach ($building_rows as $item) {
                $rows[] = $item['row'];
            }
        }

        return $rows;
    }

    /**
     * Field value -> cell text in the format the import accepts.
     */
    public static function meta_value(array $field, $value): string
    {
        if ($value === '' || $value === null || $value === array()) {
            return '';
        }
        switch ($field['type']) {
            case 'number':
                return self::number((float) $value);
            case 'integer':
                return (string) (int) $value;
            case 'select':
                return (string) ($field['options'][$value] ?? $value);
            case 'multicheck':
                return implode(' ', array_intersect(array_keys($field['options']), (array) $value));
            case 'completion':
                return Completion::label((string) $value); // the import reads the label back
        }
        return is_scalar($value) ? (string) $value : '';
    }

    /** 45.5 -> "45,5" (comma depending on the site language), no thousands separator. */
    private static function number(float $value): string
    {
        global $wp_locale;

        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        $sep  = isset($wp_locale) ? $wp_locale->number_format['decimal_point'] : '.';
        return $sep === ',' ? str_replace('.', ',', $text) : $text;
    }

    /**
     * Protection against Excel formulas: a text cell starting with = + - @ gets an apostrophe
     * (the import strips it – UnitImport::parse()). Numbers (e.g. storey -1) stay unchanged.
     */
    public static function safe_cell(string $key, string $value): string
    {
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false && !preg_match('/^-?\d+([.,]\d+)?$/', $value)) {
            return "'" . $value;
        }
        return $value;
    }
}
