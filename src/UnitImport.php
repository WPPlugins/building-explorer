<?php

namespace Bexp;

defined('ABSPATH') || exit;

/**
 * Unit import from CSV / Excel: reading the file -> plan (new / updates / errors) -> saving (also the engine of UnitSync).
 *
 * Matching a row to a saved unit (plan()):
 * - by unit ID (bexp_external_id) when the file has one; otherwise by building + number (units_by_number();
 *   a number used twice in the building = -1 → find_by_location() with the floor; never "the first match");
 *   a unit without a number – by name.
 * - Empty cell = no change. Values go through value() + Fields::sanitize() (as in the form); promo price 0 = delete.
 *   Numbers through decimal() ("455,000" / "455.000" in prices = thousands). Price / status changes reach
 *   PriceHistory by themselves (it reacts to meta saves).
 * - "Belongs to" (belongs_to): resolve_owner() – the number of an apartment in the same building or its unit ID;
 *   ambiguous / missing / itself / accessory type = error. Item keys: owner (id:N | line:N), owner_label, owner_from.
 * - Every bad value is kept in the item's `invalid` (shown in the preview with the raw value).
 *
 * Steps: parse() (detects the format by bytes: zip = .xlsx via Spreadsheet::read(); old .xls, password, web page =
 * messages; both go through parse_table(); HEADER_ALIASES / VALUE_ALIASES) → plan() (cache self::$cache) → apply()
 * (one request, no JS) or start_run() / step_run() / cancel_run() in batches of BATCH (option bexp_import_run_<user>,
 * lock …_lock, kept RUN_TTL) → link_accessories() after the last batch.
 * Other: columns() (all import columns), numeric_columns(), sample() / sample_xlsx() / looks_like_sample()
 * (the untouched sample file gets a warning in the preview), to_csv(), external_ids(), EXTENSIONS.
 * Tests: tools/test-import-batches.php, test-load.php, e2e-import.mjs.
 */
final class UnitImport
{
    // Technical limits of ONE file (PHP memory and time), the same in every version; a longer list = more files.
    const MAX_BYTES = 2097152; // 2 MB
    const MAX_ROWS  = 2000;
    /** Accepted file extensions (.xls only to show a clear message – UnitImport::parse()). */
    const EXTENSIONS = array('xlsx', 'csv', 'txt', 'xls');
    /** Other header names for the columns – what exports and hand-made sheets usually call them. */
    const HEADER_ALIASES = array(
        'unit_id'     => array('id', 'unit_id', 'external_id', 'crm_id', 'id_crm', 'nr_id', 'identyfikator'),
        'building'    => array('budynek', 'bud', 'building', 'block', 'blok', 'klatka', 'etap', 'stage'),
        'level'       => array('pietro', 'pietra', 'kondygnacja', 'kond', 'floor', 'storey', 'story', 'level', 'poziom'),
        'number'      => array('nr', 'numer', 'nr_lokalu', 'numer_lokalu', 'lokal', 'nr_mieszkania', 'numer_mieszkania', 'mieszkanie', 'unit', 'unit_no', 'unit_number', 'no', 'number', 'apartment', 'flat'),
        'title'       => array('nazwa', 'name', 'title'),
        'type'        => array('typ', 'rodzaj', 'typ_lokalu', 'rodzaj_lokalu', 'type', 'unit_type', 'kind'),
        'status'      => array('status', 'stan', 'dostepnosc', 'availability', 'state'),
        'area'        => array('powierzchnia', 'pow', 'metraz', 'powierzchnia_uzytkowa', 'pu', 'm2', 'area', 'size', 'sqm', 'usable_area', 'floor_area'),
        'rooms'       => array('pokoje', 'liczba_pokoi', 'ilosc_pokoi', 'pokoi', 'rooms', 'bedrooms', 'number_of_rooms'),
        'price'       => array('cena', 'cena_brutto', 'cena_calkowita', 'wartosc', 'price', 'gross_price', 'total_price'),
        'price_net'   => array('cena_netto', 'net_price', 'netto'),
        'price_promo' => array('cena_promocyjna', 'promocja_cena', 'promo_price', 'sale_price', 'promotional_price'),
        'balcony'     => array('balkon', 'pow_balkonu', 'balcony'),
        'terrace'     => array('taras', 'pow_tarasu', 'terrace'),
        'garden'      => array('ogrodek', 'ogrod', 'pow_ogrodka', 'garden'),
        'exposure'    => array('ekspozycja', 'strony_swiata', 'exposure', 'orientation'),
        'video'       => array('film', 'spacer', 'spacer_3d', 'video', 'tour', 'virtual_tour'),
        'description' => array('opis', 'description'),
        'belongs_to'  => array('przynalezy_do', 'do_mieszkania', 'belongs_to'),
    );

    /** Common words for types and statuses in other systems (the user's own names: Settings › Statuses). */
    const VALUE_ALIASES = array(
        'type'   => array(
            'apartment'  => array('m', 'mieszkanie', 'mieszkalny', 'lokal_mieszkalny', 'apartament', 'apartment', 'flat', 'dom', 'house', 'segment'),
            'commercial' => array('u', 'lu', 'uslugowy', 'lokal_uslugowy', 'lokal_uzytkowy', 'uzytkowy', 'commercial', 'retail', 'office', 'biuro', 'sklep'),
            'parking'    => array('mp', 'p', 'parking', 'miejsce_postojowe', 'miejsce_parkingowe', 'parking_space'),
            'garage'     => array('g', 'garaz', 'miejsce_garazowe', 'miejsce_w_garazu', 'hala_garazowa', 'garage'),
            'storage'    => array('k', 'kl', 'komorka', 'komorka_lokatorska', 'piwnica', 'schowek', 'storage', 'storage_room'),
        ),
        'status' => array(
            'available'   => array('wolne', 'wolny', 'wolna', 'dostepny', 'dostepna', 'w_sprzedazy', 'na_sprzedaz', 'available', 'free', 'for_sale', 'open'),
            'reserved'    => array('rezerwacja', 'zarezerwowany', 'zarezerwowana', 'umowa_rezerwacyjna', 'reserved', 'reservation', 'on_hold', 'hold'),
            'sold'        => array('sprzedany', 'sprzedana', 'sprzedaz', 'umowa_deweloperska', 'sold'),
            'unavailable' => array('niedostepny', 'niedostepna', 'zablokowany', 'zablokowane', 'wstrzymany', 'blocked', 'unavailable', 'not_available'),
        ),
    );

    /** Sides of the world as written in Polish files (norm()): Pn / Płn, Pd / Płd, Wsch, Zach and pairs like "Pd-Zach". */
    const EXPOSURE_ALIASES = array(
        'pn' => 'N', 'pln' => 'N', 'polnoc' => 'N', 'polnocna' => 'N',
        'pd' => 'S', 'pld' => 'S', 'poludnie' => 'S', 'poludniowa' => 'S',
        'wsch' => 'E', 'wschod' => 'E', 'wschodnia' => 'E',
        'zach' => 'W', 'zachod' => 'W', 'zachodnia' => 'W',
        'pn_wsch' => 'NE', 'pln_wsch' => 'NE', 'pnwsch' => 'NE', 'polnocny_wschod' => 'NE', 'polnocno_wschodnia' => 'NE',
        'pn_zach' => 'NW', 'pln_zach' => 'NW', 'pnzach' => 'NW', 'polnocny_zachod' => 'NW', 'polnocno_zachodnia' => 'NW',
        'pd_wsch' => 'SE', 'pld_wsch' => 'SE', 'pdwsch' => 'SE', 'poludniowy_wschod' => 'SE', 'poludniowo_wschodnia' => 'SE',
        'pd_zach' => 'SW', 'pld_zach' => 'SW', 'pdzach' => 'SW', 'poludniowy_zachod' => 'SW', 'poludniowo_zachodnia' => 'SW',
    );
    const MONEY = array('price', 'price_net', 'price_promo', 'price_lowest'); // columns holding an amount

    /** Cache for the duration of one plan / save (fields, building floors, external unit IDs). */
    private static $cache = array();

    /**
     * Columns: key => [header in the file (translated), meta field or ''].
     * Headers recognized case-insensitively and without Polish diacritics, also by the English key.
     */
    public static function columns(): array
    {
        return array(
            'unit_id'     => array(_x('unit ID', 'CSV column', 'building-explorer'), 'bexp_external_id'),
            'building'    => array(_x('building', 'CSV column', 'building-explorer'), ''),
            'level'       => array(_x('level', 'CSV column', 'building-explorer'), ''),
            'number'      => array(_x('number', 'CSV column', 'building-explorer'), 'bexp_number'),
            'title'       => array(_x('name', 'CSV column', 'building-explorer'), ''),
            'type'        => array(_x('type', 'CSV column', 'building-explorer'), 'bexp_unit_type'),
            'status'      => array(_x('status', 'CSV column', 'building-explorer'), 'bexp_status'),
            'area'        => array(_x('area', 'CSV column', 'building-explorer'), 'bexp_area'),
            'rooms'       => array(_x('rooms', 'CSV column', 'building-explorer'), 'bexp_rooms'),
            'price'       => array(_x('price', 'CSV column', 'building-explorer'), 'bexp_price'),
            'price_net'   => array(_x('net price', 'CSV column', 'building-explorer'), 'bexp_price_net'),
            'price_promo' => array(_x('promotional price', 'CSV column', 'building-explorer'), 'bexp_price_promo'),
            'price_lowest' => array(_x('lowest price in 30 days', 'CSV column', 'building-explorer'), 'bexp_price_lowest'),
            'promo'       => array(_x('promotion', 'CSV column', 'building-explorer'), 'bexp_promo'),
            'promo_label' => array(_x('promotion badge', 'CSV column', 'building-explorer'), 'bexp_promo_label'),
            'balcony'     => array(_x('balcony', 'CSV column', 'building-explorer'), 'bexp_balcony_area'),
            'terrace'     => array(_x('terrace', 'CSV column', 'building-explorer'), 'bexp_terrace_area'),
            'garden'      => array(_x('garden', 'CSV column', 'building-explorer'), 'bexp_garden_area'),
            'exposure'    => array(_x('exposure', 'CSV column', 'building-explorer'), 'bexp_exposure'),
            'completion'  => array(_x('completion', 'CSV column', 'building-explorer'), 'bexp_completion'),
            'video'       => array(_x('video', 'CSV column', 'building-explorer'), 'bexp_video_url'),
            'note'        => array(_x('additional information', 'CSV column', 'building-explorer'), 'bexp_plan_note'),
            'description' => array(_x('description', 'CSV column', 'building-explorer'), ''),
            'belongs_to'  => array(_x('belongs to', 'CSV column', 'building-explorer'), ''),
        );
    }

    // ---------- Reading the file ----------

    /**
     * @return array{rows: array<int, array<string, string>>, unknown: string[], error: string}
     *         rows: [row number in the file => [column key => value]]
     */
    public static function parse(string $raw): array
    {
        $result = array('rows' => array(), 'unknown' => array(), 'error' => '');

        // Excel workbook (.xlsx) – read its first sheet; old .xls and other files get their own message.
        if (Spreadsheet::is_zip($raw)) {
            $sheet = Spreadsheet::read($raw);
            if ($sheet['error'] !== '') {
                $result['error'] = $sheet['error'];
                return $result;
            }
            return self::parse_table($sheet['rows']);
        }
        if (Spreadsheet::is_old_office($raw)) {
            $result['error'] = __('This is an old Excel file (.xls) or a file protected with a password. In Excel choose “Save as” › “Excel workbook (.xlsx)” (without a password) or “CSV” and use the new file.', 'building-explorer');
            return $result;
        }
        if (preg_match('/^(\xEF\xBB\xBF)?\s*<(!doctype|html|head|body|\?xml)/i', $raw)) {
            $result['error'] = __('This is a web page, not an Excel or CSV file. If it comes from an address, the address must download the file directly, without logging in.', 'building-explorer');
            return $result;
        }

        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw); // BOM
        if (!mb_check_encoding($raw, 'UTF-8')) {
            // Excel on a Polish Windows saves CSV in Windows-1250.
            $converted = function_exists('iconv') ? @iconv('CP1250', 'UTF-8//IGNORE', $raw) : false;
            $raw       = $converted !== false ? $converted : mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-2');
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($raw));
        if (!$lines || trim($lines[0]) === '') {
            $result['error'] = __('The file is empty.', 'building-explorer');
            return $result;
        }

        $delimiter = self::delimiter($lines[0]);
        // phpcs:disable WordPress.WP.AlternativeFunctions -- in-memory stream (php://temp) for fputcsv / fgetcsv; nothing is written to disk.
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, implode("\n", $lines));
        rewind($handle);
        $table = array();
        $line  = 0;
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $table[++$line] = $cells;
            if ($line > self::MAX_ROWS * 5) {
                break; // the row limit message comes from parse_table()
            }
        }
        fclose($handle);
        // phpcs:enable WordPress.WP.AlternativeFunctions
        return self::parse_table($table);
    }

    /**
     * Rows of cells (CSV or Excel sheet, first row = header) -> parse() result.
     *
     * @param array<int, array> $table [row number in the file => cells]
     */
    private static function parse_table(array $table): array
    {
        $result = array('rows' => array(), 'unknown' => array(), 'error' => '');

        // Rows above the header that are empty (e.g. a sheet starting lower) are skipped.
        $header = array();
        while ($table && !$header) {
            $first  = array_key_first($table);
            $header = array_filter(array_map('strval', (array) $table[$first]), function ($c) { return trim($c) !== ''; }) ? (array) $table[$first] : array();
            unset($table[$first]);
        }
        if (!$header) {
            $result['error'] = __('The file is empty.', 'building-explorer');
            return $result;
        }
        $map = self::map_header(array_map(function ($name) { return sanitize_text_field((string) $name); }, $header));
        $result['unknown'] = $map['unknown'];

        $has_location = in_array('building', $map['columns'], true) && in_array('number', $map['columns'], true);
        if (!$has_location && !in_array('unit_id', $map['columns'], true)) {
            $result['error'] = __('We cannot tell which unit is which: the file needs the columns “building” and “number” (or “unit ID”). Use the sample file as a template.', 'building-explorer')
                /* translators: %s: column names from the file */
                . ($map['unknown'] ? ' ' . sprintf(__('Columns we did not recognize: %s.', 'building-explorer'), implode(', ', array_slice($map['unknown'], 0, 8))) : '');
            return $result;
        }

        foreach ($table as $line => $cells) {
            if (count(array_filter((array) $cells, function ($c) { return trim((string) $c) !== ''; })) === 0) {
                continue; // pusty wiersz
            }
            if (count($result['rows']) >= self::MAX_ROWS) {
                /* translators: %d: maximum number of rows */
                $result['error'] = sprintf(__('The file has more than %d rows. Split it into smaller files.', 'building-explorer'), self::MAX_ROWS);
                break;
            }
            $row = array();
            foreach ($map['columns'] as $index => $key) {
                if ($key !== '') {
                    $value = self::clean_cell($key, (string) ($cells[$index] ?? ''));
                    // The apostrophe before = + - @ is added by the export (protection against Excel formulas).
                    $row[$key] = preg_match("/^'[=+\\-@]/", $value) ? substr($value, 1) : $value;
                }
            }
            $result['rows'][$line] = $row;
        }

        if (!$result['rows'] && $result['error'] === '') {
            $result['error'] = __('The file has no rows with units.', 'building-explorer');
        }
        return $result;
    }

    /** A cell of an uploaded file, cleaned as soon as it is read (plan() and Fields::sanitize() validate it later). */
    private static function clean_cell(string $key, string $value): string
    {
        if ($key === 'description') {
            return trim(wp_kses_post($value));
        }
        if ($key === 'video') {
            return trim(wp_strip_all_tags($value)); // sanitize_text_field() would cut %20 out of a link
        }
        return sanitize_text_field($value);
    }

    private static function delimiter(string $header): string
    {
        $counts = array(';' => substr_count($header, ';'), ',' => substr_count($header, ','), "\t" => substr_count($header, "\t"));
        arsort($counts);
        return (string) key($counts);
    }

    /**
     * File headers -> column keys ('' = unknown column, skipped).
     */
    private static function map_header(array $header): array
    {
        $aliases = array();
        foreach (self::columns() as $key => $column) {
            $aliases[self::norm($key)]       = $key;
            $aliases[self::norm($column[0])] = $key;
        }
        foreach (self::HEADER_ALIASES as $key => $names) {
            foreach ($names as $name) {
                $aliases[$name] = $aliases[$name] ?? $key;
            }
        }

        $columns = array();
        $unknown = array();
        foreach ($header as $index => $name) {
            $norm = self::norm((string) $name);
            $key  = $aliases[$norm] ?? '';
            // The same column twice – the first one counts.
            if ($key !== '' && in_array($key, $columns, true)) {
                $key = '';
            }
            $columns[$index] = $key;
            if ($key === '' && $norm !== '') {
                $unknown[] = (string) $name;
            }
        }
        return array('columns' => $columns, 'unknown' => $unknown);
    }

    /** "Przynależy do" -> "przynalezy_do". */
    public static function norm(string $text): string
    {
        $text = remove_accents(mb_strtolower(trim($text), 'UTF-8'));
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', $text), '_');
    }

    // ---------- Plan importu ----------

    /**
     * Checking the rows and matching them to existing units.
     *
     * @return array<int, array> file row => [action: create|update|error, errors, notes, unit_id, parent_id,
     *                                          building_id, number, title, location, meta, content, belongs_to]
     */
    public static function plan(array $rows): array
    {
        self::$cache = array('fields' => Fields::definitions(PostTypes::UNIT), 'floors' => array(), 'external' => self::external_ids());
        $plan      = array();
        $seen      = array(); // budynek|numer -> wiersz pliku (duplikaty w pliku)
        $seen_ids  = array(); // ID lokalu -> wiersz pliku
        $buildings = self::buildings();
        $units     = array(); // cache: building -> [number => ID or -1]
        $location_cache = array(); // find_by_location() between rows

        foreach ($rows as $line => $row) {
            $item = array(
                'action'      => 'create',
                'errors'      => array(),
                'notes'       => array(),
                'unit_id'     => 0,
                'parent_id'   => 0,
                'building_id' => 0,
                'number'      => $row['number'] ?? '',
                'title'       => $row['title'] ?? '',
                'location'    => '',
                'meta'        => array(),
                'content'     => $row['description'] ?? '',
                'belongs_to'  => $row['belongs_to'] ?? '',
                'external_id' => $row['unit_id'] ?? '',
                'invalid'     => array(), // column => the wrong value from the file
            );

            // Unit ID (from an external system): unique within the file.
            $external = $item['external_id'];
            if ($external !== '') {
                if (isset($seen_ids[$external])) {
                    /* translators: %d: row number in the file */
                    $item['errors'][] = sprintf(__('The same unit ID already appears in row %d.', 'building-explorer'), $seen_ids[$external]);
                }
                $seen_ids[$external] = $line;
            }
            $by_id = $external !== '' ? (self::$cache['external'][$external] ?? 0) : 0;
            $by_title = 0;

            if ($by_id) {
                // Aktualizacja po ID lokalu – budynek, kondygnacja i numer opcjonalne (podane = przeniesienie / zmiana numeru).
                $item['action']      = 'update';
                $item['unit_id']     = $by_id;
                $item['building_id'] = self::building_of($by_id);

                if (($row['building'] ?? '') !== '') {
                    $building_id = self::find_building($row['building'], $buildings, $item['errors']);
                    if (!$building_id) {
                        $item['invalid']['building'] = $row['building'];
                    }
                    if ($building_id) {
                        $errors_before       = count($item['errors']);
                        $item['building_id'] = $building_id;
                        $item['parent_id']   = self::find_parent($building_id, $row['level'] ?? '', $item['errors']);
                        if (count($item['errors']) > $errors_before && ($row['level'] ?? '') !== '') {
                            $item['invalid']['level'] = $row['level'];
                        }
                    }
                } elseif (($row['level'] ?? '') !== '' && $item['building_id']) {
                    $errors_before     = count($item['errors']);
                    $item['parent_id'] = self::find_parent($item['building_id'], $row['level'], $item['errors']);
                    if (count($item['errors']) > $errors_before) {
                        $item['invalid']['level'] = $row['level'];
                    }
                }

                if ($item['number'] === '') {
                    $item['number'] = (string) get_post_meta($by_id, 'bexp_number', true);
                }
                if ($item['title'] === '') {
                    $item['title'] = self::raw_title($by_id);
                }
            } else {
                // Building: name (case-insensitive) or ID.
                $item['building_id'] = self::find_building($row['building'] ?? '', $buildings, $item['errors']);
                if (!$item['building_id'] && ($row['building'] ?? '') !== '') {
                    $item['invalid']['building'] = $row['building'];
                }
                if ($item['number'] === '') {
                    // A unit without a number (e.g. a garage named only "Garage G1") – an existing one is recognized by name.
                    $by_title = ($item['building_id'] && $item['title'] !== '') ? self::find_by_title($item['building_id'], $item['title'], $item['errors']) : 0;
                    if (!$by_title && !$item['errors']) {
                        $item['errors'][] = __('Missing unit number.', 'building-explorer');
                    }
                }
                // Storey -> floor (rule as in the form: a building with floors requires a floor).
                if ($item['building_id']) {
                    $errors_before     = count($item['errors']);
                    $item['parent_id'] = self::find_parent($item['building_id'], $row['level'] ?? '', $item['errors']);
                    if (count($item['errors']) > $errors_before && ($row['level'] ?? '') !== '') {
                        $item['invalid']['level'] = $row['level'];
                    }
                }
            }

            $building_id = $item['building_id'];
            if ($building_id) {
                if (!isset($units[$building_id])) {
                    $units[$building_id] = self::units_by_number($building_id);
                }
                $parent           = $item['parent_id'] ?: (int) get_post_field('post_parent', $item['unit_id']);
                $item['location'] = get_the_title($building_id) . ($parent && $parent !== $building_id ? ' › ' . get_the_title($parent) : '');

                if (mb_strlen($item['number']) > 40) {
                    $item['errors'][] = __('The unit number is too long (max. 40 characters).', 'building-explorer');
                }
                $key = $building_id . '|' . ($item['number'] !== '' ? mb_strtolower($item['number']) : '#' . $by_title);
                if (($item['number'] !== '' || $by_title) && isset($seen[$key])) {
                    /* translators: %d: row number in the file */
                    $item['errors'][] = sprintf(__('The same unit number already appears in row %d.', 'building-explorer'), $seen[$key]);
                }
                $seen[$key] = $line;

                $existing = $item['number'] !== '' ? ($units[$building_id][mb_strtolower($item['number'])] ?? 0) : $by_title;
                if ($existing === -1 && !$by_id) {
                    $existing = self::find_by_location($row, $location_cache, $item['errors']);
                } elseif ($existing === -1) {
                    $existing = 0;
                }
                if ($by_id) {
                    // Number changed to one taken by another unit in the building.
                    if ($existing && $existing !== $by_id) {
                        /* translators: 1: unit ID, 2: number of the unit with this ID, 3: number in the row */
                        $item['errors'][] = sprintf(__('The unit ID “%1$s” belongs to unit “%2$s”, but this row has number “%3$s” (also an existing unit). Fix the ID or the number.', 'building-explorer'), $external, (string) get_post_meta($by_id, 'bexp_number', true), $item['number']);
                    }
                } elseif ($existing) {
                    $item['action']  = 'update';
                    $item['unit_id'] = $existing;
                    if ($item['title'] === '') {
                        $item['title'] = self::raw_title($existing);
                    }
                    // An ID from an external system is never overwritten with another ID.
                    $current_id = (string) get_post_meta($existing, 'bexp_external_id', true);
                    if ($external !== '' && $current_id !== '' && $current_id !== $external) {
                        /* translators: 1: unit number, 2: its current unit ID */
                        $item['errors'][] = sprintf(__('Unit “%1$s” already has another unit ID (%2$s).', 'building-explorer'), $item['number'], $current_id);
                    }
                }

                if (!$item['errors'] && $item['unit_id'] && $item['parent_id'] && (int) get_post_field('post_parent', $item['unit_id']) !== $item['parent_id']) {
                    $item['notes'][] = __('Moves to another floor – its outline will be removed and has to be drawn on the new plan.', 'building-explorer');
                }
            }
            // Meta fields (empty = no change).
            foreach (self::columns() as $key => $column) {
                $meta_key = $column[1];
                if ($meta_key === '' || $meta_key === 'bexp_number' || !isset($row[$key]) || $row[$key] === '') {
                    continue;
                }
                $value = self::value($key, $row[$key], $item['errors']);
                if ($value !== null) {
                    $item['meta'][$meta_key] = $value;
                } else {
                    $item['invalid'][$key] = $row[$key]; // shown in the preview next to the error
                }
            }
            if ($item['action'] === 'create' || ($row['number'] ?? '') !== '') {
                $item['meta']['bexp_number'] = $item['number'];
            }

            // New unit without a name in the file: the name = its number, as in the file (user 2026-12-09 – like
            // "Add several units"; before: "Apartment A1").
            if ($item['action'] === 'create' && $item['title'] === '') {
                $item['title'] = $item['number'];
            }

            if ($item['belongs_to'] !== '' && !in_array($item['meta']['bexp_unit_type'] ?? ($item['unit_id'] ? UnitTypes::of($item['unit_id']) : UnitTypes::DEFAULT), UnitTypes::accessory_types(), true)) {
                $item['errors'][] = __('“Belongs to” is only for garages, parking spaces and storage rooms.', 'building-explorer');
            }

            if ($item['errors']) {
                $item['action'] = 'error';
            }
            $plan[$line] = $item;
        }

        // "Belongs to" – exactly one main unit: by its number in the same building (in the database or in this file)
        // or by its unit ID. The result is kept in 'owner' (id:N = saved unit, line:N = new unit from this file).
        foreach ($plan as $line => $item) {
            if ($item['action'] === 'error' || $item['belongs_to'] === '') {
                continue;
            }
            $error = self::resolve_owner($plan, $line, $units[$item['building_id']] ?? array());
            if ($error !== '') {
                $plan[$line]['invalid']['belongs_to'] = $item['belongs_to'];
                $plan[$line]['errors'][] = $error;
                $plan[$line]['action']   = 'error';
            }
        }

        self::owner_statuses($plan);

        return $plan;
    }

    /**
     * An accessory unit always has the status of the unit it belongs to (Accessories copies it on save), so the preview
     * shows that status instead of the one written in the file – what is shown is what gets saved.
     */
    private static function owner_statuses(array &$plan): void
    {
        $by_id = array(); // saved unit ID -> its row in this file
        foreach ($plan as $line => $item) {
            if ($item['action'] !== 'error' && $item['unit_id']) {
                $by_id[(int) $item['unit_id']] = $line;
            }
        }
        foreach ($plan as $line => $item) {
            if ($item['action'] === 'error') {
                continue;
            }
            $owner = $item['owner'] ?? '';
            if ($owner === '' && $item['belongs_to'] === '' && $item['unit_id'] && Accessories::owner((int) $item['unit_id'])) {
                $owner = 'id:' . Accessories::owner((int) $item['unit_id']); // already assigned, the file does not change it
            }
            if ($owner === '') {
                continue;
            }
            list($kind, $ref) = explode(':', $owner, 2);
            $owner_line = $kind === 'line' ? $ref : ($by_id[(int) $ref] ?? null);
            if ($owner_line !== null && isset($plan[$owner_line]['meta']['bexp_status'])) {
                $status = (string) $plan[$owner_line]['meta']['bexp_status'];
            } elseif ($kind === 'id') {
                $status = UnitData::status_key((int) $ref);
            } else {
                $status = Statuses::DEFAULT;
            }
            $written = $item['meta']['bexp_status'] ?? null;
            $plan[$line]['meta']['bexp_status'] = $status;
            if ($written !== null && $written !== $status) {
                $plan[$line]['notes'][] = sprintf(
                    /* translators: 1: number of the main unit, 2: status name */
                    __('Status as in %1$s: %2$s – a garage, parking space or storage room always has the status of the unit it belongs to.', 'building-explorer'),
                    $item['belongs_to'] !== '' ? $item['belongs_to'] : (string) get_post_meta(Accessories::owner((int) $item['unit_id']), 'bexp_number', true),
                    Statuses::all()[$status]['label'] ?? $status
                );
            }
        }

        // A main unit whose status changes takes its saved accessories along – said next to it. Accessories that are
        // rows of this file have their own row (and maybe a new owner), so only the others are named here.
        foreach ($plan as $line => $item) {
            if ($item['action'] !== 'update' || !isset($item['meta']['bexp_status']) || $item['meta']['bexp_status'] === UnitData::status_key((int) $item['unit_id'])) {
                continue;
            }
            $numbers = array();
            foreach (Accessories::of((int) $item['unit_id'], array('publish', 'draft', 'pending', 'private', 'future')) as $accessory) {
                if (!isset($by_id[$accessory->ID])) {
                    $number    = (string) get_post_meta($accessory->ID, 'bexp_number', true);
                    $numbers[] = $number !== '' ? $number : get_the_title($accessory);
                }
            }
            if ($numbers) {
                $status                 = $item['meta']['bexp_status'];
                $plan[$line]['notes'][] = sprintf(
                    /* translators: 1: list of unit numbers, e.g. "G1, K3", 2: status name */
                    __('%1$s (belongs to this unit) will also get the status: %2$s.', 'building-explorer'),
                    implode(', ', $numbers),
                    Statuses::all()[$status]['label'] ?? $status
                );
            }
        }
    }

    /**
     * The main unit of an accessory row ("belongs to"): sets $plan[$line]['owner'] and ['owner_label'],
     * or returns an error. Several units with this number = error (no guessing which one).
     */
    private static function resolve_owner(array &$plan, $line, array $numbers): string
    {
        $item       = $plan[$line];
        $wanted     = mb_strtolower($item['belongs_to']);
        $candidates = array();
        $ambiguous  = ($numbers[$wanted] ?? 0) === -1;
        if (($numbers[$wanted] ?? 0) > 0) {
            $candidates['id:' . $numbers[$wanted]] = $numbers[$wanted];
        }
        foreach ($plan as $other_line => $other) {
            if ($other['action'] !== 'error' && $other['building_id'] === $item['building_id'] && mb_strtolower($other['number']) === $wanted) {
                $candidates[$other['unit_id'] ? 'id:' . $other['unit_id'] : 'line:' . $other_line] = $other['unit_id'];
            }
        }
        if (!$candidates && !$ambiguous && isset(self::$cache['external'][$item['belongs_to']])) {
            $id = (int) self::$cache['external'][$item['belongs_to']];
            $candidates['id:' . $id] = $id;
        }
        if ($ambiguous || count($candidates) > 1) {
            /* translators: %s: unit number */
            return sprintf(__('More than one unit in this building has number “%s”, so it is not clear which one the unit belongs to. Give the units different numbers (or write the unit ID).', 'building-explorer'), $item['belongs_to']);
        }
        if (!$candidates) {
            /* translators: %s: unit number */
            return sprintf(__('Main unit “%s” was not found in this building.', 'building-explorer'), $item['belongs_to']);
        }
        $owner = (string) array_key_first($candidates);
        $id    = (int) $candidates[$owner];
        if ($owner === 'line:' . $line || ($id && $id === (int) $item['unit_id'])) {
            return __('A unit cannot belong to itself – write the number of the apartment.', 'building-explorer');
        }
        $owner_item = strpos($owner, 'line:') === 0 ? $plan[substr($owner, 5)] : null;
        foreach ($plan as $other) { // a saved unit whose type this file changes
            if ($id && (int) $other['unit_id'] === $id) {
                $owner_item = $other;
            }
        }
        $type = $owner_item['meta']['bexp_unit_type'] ?? ($id ? UnitTypes::of($id) : UnitTypes::DEFAULT);
        if (in_array($type, UnitTypes::accessory_types(), true)) {
            /* translators: 1: unit number, 2: unit type, e.g. Garage */
            return sprintf(__('“%1$s” is a unit of type “%2$s” – a garage, parking space or storage room belongs to an apartment or a commercial unit.', 'building-explorer'), $item['belongs_to'], UnitTypes::all()[$type]['label'] ?? $type);
        }
        $plan[$line]['owner'] = $owner;
        // A saved garage that belongs to another unit now (or to none): the change is shown and saved.
        $current = $item['unit_id'] ? Accessories::owner((int) $item['unit_id']) : 0;
        if ($item['unit_id'] && ($current !== $id || !$id)) {
            $plan[$line]['owner_from'] = $current ? (string) get_post_meta($current, 'bexp_number', true) : '';
        }
        if ($owner_item) {
            $plan[$line]['owner_label'] = $owner_item['location'];
        } else {
            $parent = (int) get_post_field('post_parent', $id);
            $building = self::building_of($id);
            $plan[$line]['owner_label'] = get_the_title($building) . ($parent && $parent !== $building ? ' › ' . get_the_title($parent) : '');
        }
        return '';
    }

    /**
     * Building of the unit (unit on a floor or directly in a building). 0 = none.
     */
    private static function building_of(int $unit_id): int
    {
        $parent = (int) get_post_field('post_parent', $unit_id);
        if (get_post_type($parent) === PostTypes::FLOOR) {
            $parent = (int) get_post_field('post_parent', $parent);
        }
        return get_post_type($parent) === PostTypes::BUILDING ? $parent : 0;
    }

    private static function buildings(): array
    {
        return get_posts(array(
            'post_type'      => PostTypes::BUILDING,
            'post_status'    => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page' => -1,
            'no_found_rows'  => true,
        ));
    }

    private static function find_building(string $value, array $buildings, array &$errors): int
    {
        if ($value === '') {
            $errors[] = __('Missing building.', 'building-explorer');
            return 0;
        }
        if (ctype_digit($value) && get_post_type((int) $value) === PostTypes::BUILDING) {
            return (int) $value;
        }
        $matches = array_filter($buildings, function ($post) use ($value) {
            return self::norm(html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8')) === self::norm($value);
        });
        if (count($matches) === 1) {
            return reset($matches)->ID;
        }
        $errors[] = count($matches) > 1
            /* translators: 1: building name, 2: list like "Green Estate: 17054, Hill Park: 17069" */
            ? sprintf(__('More than one building is named “%1$s” – write its ID instead of the name: %2$s.', 'building-explorer'), $value, implode(', ', array_map(function ($post) {
                $parent = (int) $post->post_parent;
                return ($parent ? get_the_title($parent) . ': ' : '') . $post->ID;
            }, $matches)))
            /* translators: %s: building name */
            : sprintf(__('Building “%s” was not found.', 'building-explorer'), $value);
        return 0;
    }

    /**
     * Parent of the unit: the floor by storey (a number, e.g. 0 / -1, or a level name, e.g. "Ground floor")
     * or the building itself when it has no floors (houses).
     */
    private static function find_parent(int $building_id, string $level, array &$errors): int
    {
        $floors = self::floors($building_id);

        if ($level === '') {
            if (self::floors($building_id) || Levels::has_floors($building_id)) {
                $errors[] = __('Missing level – the building has floors, so the unit must be assigned to one (e.g. 0 = ground floor).', 'building-explorer');
                return 0;
            }
            return $building_id;
        }

        $number = null;
        if (preg_match('/^-?\d+$/', $level)) {
            $number = (int) $level;
        } else {
            foreach ($floors as $value => $floor) {
                if (self::norm($level) === self::norm(Levels::label($value)) || self::norm($level) === self::norm(html_entity_decode($floor->post_title, ENT_QUOTES, 'UTF-8'))) {
                    $number = $value;
                }
            }
        }

        if ($number === null) {
            $norm = self::norm($level);
            if (in_array($norm, array('parter', 'p', 'gf', 'ground', 'ground_floor', 'pt'), true)) {
                $number = 0;
            } elseif (preg_match_all('/-?\d+/', str_replace(array('−', '–'), '-', $level), $found) === 1) {
                $number = (int) $found[0][0]; // "1 piętro", "Floor 2", "kondygnacja -1"
            }
        }
        if ($number !== null && isset($floors[$number])) {
            return $floors[$number]->ID;
        }
        // A building with floors, but not this one: the import never creates a floor for the user (decision 2026-12-08)
        // – the row is skipped; the floor is added in the building first (the same way as in the panel).
        if ($number !== null && $number >= -5 && $number <= 80 && ($floors || Levels::has_floors($building_id))) {
            $levels = Levels::for_building($building_id);
            if ((int) get_post_meta($building_id, 'bexp_floors_above', true) >= 1 && !in_array($number, $levels, true)) {
                $errors[] = sprintf(
                    /* translators: 1: building name, 2: lowest level, 3: highest level, 4: level from the file */
                    __('“%1$s” has levels from %2$d to %3$d, so level %4$d looks like a mistake. Correct the file – or, if the building is taller, change its number of storeys first.', 'building-explorer'),
                    get_the_title($building_id),
                    min($levels),
                    max($levels),
                    $number
                );
                return 0;
            }
            $errors[] = sprintf(
                /* translators: 1: building name, 2: floor name, e.g. Floor 2 */
                __('“%1$s” has no floor “%2$s” yet. Add it in the building first (“Create missing floors”), then upload the file again.', 'building-explorer'),
                get_the_title($building_id),
                Levels::label($number)
            );
            return 0;
        }

        $errors[] = $floors
            /* translators: 1: level, 2: building name */
            ? sprintf(__('Level “%1$s” in “%2$s” is not clear – enter a number from -5 to 80 (0 = ground floor, -1 = underground) or e.g. “Ground floor”, “Floor 2”.', 'building-explorer'), $level, get_the_title($building_id))
            /* translators: %s: building name */
            : sprintf(__('“%s” has no floors – leave the level empty.', 'building-explorer'), get_the_title($building_id));
        return 0;
    }

    /**
     * Units of the building (directly and on floors): [lowercase number => ID].
     */
    /** Units of the building: number (lower case) => ID, or -1 when several units have this number. */
    private static function units_by_number(int $building_id): array
    {
        $parents = array_merge(array($building_id), wp_list_pluck(self::floors($building_id), 'ID'));
        $map     = array();
        foreach (get_posts(array(
            'post_type'       => PostTypes::UNIT,
            'post_parent__in' => $parents,
            'post_status'     => array('publish', 'draft', 'pending', 'private', 'future'),
            'posts_per_page'  => -1,
            'fields'          => 'ids',
            'no_found_rows'   => true,
        )) as $unit_id) {
            $number = mb_strtolower(trim((string) get_post_meta($unit_id, 'bexp_number', true)));
            if ($number !== '') {
                $map[$number] = isset($map[$number]) ? -1 : $unit_id; // -1: the number is used more than once
            }
        }
        return $map;
    }

    /**
     * Unit name from the database without display filters (get_the_title() turns quotes into typographic entities,
     * which would end up in the database on save). HTML entities decoded – the same as in the export.
     */
    private static function raw_title(int $post_id): string
    {
        return html_entity_decode((string) get_post_field('post_title', $post_id, 'raw'), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Floors of the building (Levels::floors) – once per plan.
     */
    private static function floors(int $building_id): array
    {
        if (!isset(self::$cache['floors'][$building_id])) {
            self::$cache['floors'][$building_id] = Levels::floors($building_id);
        }
        return self::$cache['floors'][$building_id];
    }

    /**
     * All external unit IDs in one query: [ID from the file => unit ID].
     * Like UnitData::by_external_id(): only units not deleted, on a duplicate – the first one.
     */
    public static function external_ids(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one query for all unit IDs instead of a meta query per row; cached per request in plan()
            "SELECT m.meta_value AS external, p.ID AS id FROM {$wpdb->postmeta} m
             INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE m.meta_key = 'bexp_external_id' AND m.meta_value <> '' AND p.post_type = %s
               AND p.post_status IN ('publish', 'draft', 'pending', 'private', 'future')
             ORDER BY p.post_date DESC, p.ID DESC",
            PostTypes::UNIT
        ));
        $map = array();
        foreach ($rows as $row) {
            $key = trim($row->external);
            if (!isset($map[$key])) {
                $map[$key] = (int) $row->id;
            }
        }
        return $map;
    }

    /**
     * Existing unit of the building with this name (case-insensitive, without Polish diacritics). 0 = none or several.
     */
    private static function find_by_title(int $building_id, string $title, array &$errors): int
    {
        if (!isset(self::$cache['titles'][$building_id])) {
            self::$cache['titles'][$building_id] = get_posts(array(
                'post_type'       => PostTypes::UNIT,
                'post_parent__in' => array_merge(array($building_id), wp_list_pluck(self::floors($building_id), 'ID')),
                'post_status'     => array('publish', 'draft', 'pending', 'private', 'future'),
                'posts_per_page'  => -1,
                'no_found_rows'   => true,
            ));
        }
        $matches = array_filter(self::$cache['titles'][$building_id], function ($post) use ($title) {
            return self::norm(html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8')) === self::norm($title);
        });
        if (count($matches) > 1) {
            /* translators: %s: unit name */
            $errors[] = sprintf(__('More than one unit in this building is named “%s” – add unit numbers.', 'building-explorer'), $title);
            return 0;
        }
        return $matches ? reset($matches)->ID : 0;
    }

    /**
     * Number written in any common way -> "1234.5" (null = not a number or negative).
     * "455,000", "455.000", "455 000", "1.200.000,50", "$1,200,000.50" are all read correctly: with both separators
     * the last one is the decimal one; one separator followed by exactly three digits means thousands in prices
     * ($money – a price never has three decimals) and decimals elsewhere (e.g. area 45,125).
     */
    public static function decimal(string $raw, bool $money = false): ?string
    {
        $value = preg_replace('/[\s\x{00A0}\x{202F}\'’]+/u', '', $raw);
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/(m²|m2|sqm)$/iu', '', $value);
        // Currency before or after the number: symbol or up to three letters ("zł", "PLN", "Kč", "CHF").
        $value = preg_replace('/^(\p{Sc}|\p{L}{1,3}\.?)|(\p{Sc}|\p{L}{1,3}\.?)$/u', '', $value);
        $value = (string) preg_replace('/[,.]-+$/', '', (string) $value); // "450000,-"

        if (!preg_match('/^\d[\d.,]*$|^[.,]\d+$/', $value)) {
            return null;
        }
        $dot   = strrpos($value, '.');
        $comma = strrpos($value, ',');
        if ($dot !== false && $comma !== false) {
            $decimal   = $dot > $comma ? '.' : ',';
            $thousands = $decimal === '.' ? ',' : '.';
            $pattern   = '/^\d{1,3}(' . preg_quote($thousands, '/') . '\d{3})+' . preg_quote($decimal, '/') . '\d+$/';
            return preg_match($pattern, $value) ? str_replace(array($thousands, $decimal), array('', '.'), $value) : null;
        }
        $separator = $dot !== false ? '.' : ($comma !== false ? ',' : '');
        if ($separator === '') {
            return $value;
        }
        $grouped = (bool) preg_match('/^[1-9]\d{0,2}(' . preg_quote($separator, '/') . '\d{3})+$/', $value);
        if (substr_count($value, $separator) > 1) {
            return $grouped ? str_replace($separator, '', $value) : null;
        }
        if ($grouped && $money) {
            return str_replace($separator, '', $value);
        }
        $value = str_replace(',', '.', $value);
        return is_numeric($value) ? $value : null;
    }

    /**
     * A unit found by building + number (or name), for rows without a known unit ID.
     * Returns a unit only when exactly one fits; the level column narrows repeated numbers.
     *
     * @param array $cache kept between rows of one check; $cache['seen'] = buildings met in the file
     */
    public static function find_by_location(array $row, array &$cache, array &$errors): int
    {
        $number = trim((string) ($row['number'] ?? ''));
        $title  = trim((string) ($row['title'] ?? ''));
        if (($row['building'] ?? '') === '' || ($number === '' && $title === '')) {
            return 0;
        }
        if (!isset($cache['buildings'])) {
            $cache['buildings'] = self::buildings();
        }
        $building_id = self::find_building($row['building'], $cache['buildings'], $errors);
        if (!$building_id) {
            return 0;
        }
        $cache['seen'][$building_id] = true;
        if (!isset($cache['units'][$building_id])) {
            $floors  = Levels::floors($building_id);
            $levels  = array();
            foreach ($floors as $value => $floor) {
                $levels[$floor->ID] = array(
                    self::norm((string) $value),
                    self::norm(Levels::label($value)),
                    self::norm(html_entity_decode($floor->post_title, ENT_QUOTES, 'UTF-8')),
                );
            }
            $list = array();
            foreach (get_posts(array(
                'post_type'       => PostTypes::UNIT,
                'post_parent__in' => array_merge(array($building_id), wp_list_pluck($floors, 'ID')),
                'post_status'     => array('publish', 'draft', 'pending', 'private', 'future'),
                'posts_per_page'  => -1,
                'no_found_rows'   => true,
            )) as $post) {
                $list[] = array(
                    'id'     => $post->ID,
                    'number' => self::norm((string) get_post_meta($post->ID, 'bexp_number', true)),
                    'title'  => self::norm(html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8')),
                    'levels' => $levels[$post->post_parent] ?? array(),
                );
            }
            $cache['units'][$building_id] = $list;
        }
        $field = $number !== '' ? 'number' : 'title';
        $wanted = self::norm($number !== '' ? $number : $title);
        $matches = array_values(array_filter($cache['units'][$building_id], function ($unit) use ($field, $wanted) {
            return $unit[$field] === $wanted;
        }));
        if (count($matches) > 1 && ($row['level'] ?? '') !== '') {
            $level   = self::norm($row['level']);
            $matches = array_values(array_filter($matches, function ($unit) use ($level) {
                return in_array($level, $unit['levels'], true);
            }));
        }
        if (count($matches) === 1) {
            return (int) $matches[0]['id'];
        }
        $name = $number !== '' ? $number : $title;
        $errors[] = $matches
            /* translators: 1: unit number or name, 2: building name from the file */
            ? sprintf(__('More than one unit “%1$s” in “%2$s” – add the unit ID or the level column.', 'building-explorer'), $name, $row['building'])
            /* translators: 1: unit number or name, 2: building name from the file */
            : sprintf(__('There is no unit “%1$s” in “%2$s”.', 'building-explorer'), $name, $row['building']);
        return 0;
    }

    /**
     * Cell value -> field value (null = error, added to $errors). Also used by UnitSync.
     */
    public static function value(string $key, string $raw, array &$errors)
    {
        $fields  = self::$cache['fields'] ?? Fields::definitions(PostTypes::UNIT);
        $columns = self::columns();
        $field   = $fields[$columns[$key][1]];
        /* translators: 1: column name, 2: value from the file */
        $invalid = sprintf(__('Invalid value in column “%1$s”: %2$s', 'building-explorer'), $columns[$key][0], $raw);

        switch ($field['type']) {
            case 'number':
                $clean = self::decimal($raw, in_array($key, self::MONEY, true));
                if ($clean === null) {
                    $errors[] = $invalid;
                    return null;
                }
                if ($key === 'price_promo' && (float) $clean == 0) { // phpcs:ignore Universal.Operators.StrictComparisons
                    return ''; // 0 = end of the promotion: the promotional price is removed (not saved as 0)
                }
                return Fields::sanitize($field, $clean);

            case 'integer':
                if (!preg_match('/^\d+$/', $raw)) {
                    $errors[] = $invalid . ' ' . __('(a whole number, e.g. 3)', 'building-explorer');
                    return null;
                }
                return Fields::sanitize($field, $raw);

            case 'select':
                // Status: also names from other systems assigned in Settings › Statuses.
                if ($columns[$key][1] === 'bexp_status') {
                    $status = Statuses::match($raw);
                    if ($status !== '') {
                        return $status;
                    }
                    $errors[] = $invalid . ' (' . implode(', ', $field['options']) . ') – ' . __('you can assign names from other systems to statuses in Settings › Statuses.', 'building-explorer');
                    return null;
                }
                // Promotion: also yes / no (tak / nie, 1 / 0).
                if ($columns[$key][1] === 'bexp_promo') {
                    $yes_no = array('yes' => 'on', 'tak' => 'on', '1' => 'on', 'no' => 'off', 'nie' => 'off', '0' => 'off', 'auto' => 'auto');
                    if (isset($yes_no[self::norm($raw)])) {
                        return $yes_no[self::norm($raw)];
                    }
                }
                if ($columns[$key][1] === 'bexp_unit_type') {
                    foreach (self::VALUE_ALIASES['type'] as $type => $names) {
                        if (in_array(self::norm($raw), $names, true) && isset($field['options'][$type])) {
                            return $type;
                        }
                    }
                }
                // Key (e.g. available) or name (e.g. Available).
                foreach ($field['options'] as $option_key => $label) {
                    if (self::norm($raw) === self::norm($option_key) || self::norm($raw) === self::norm($label)) {
                        return $option_key;
                    }
                }
                $errors[] = $invalid . ' (' . implode(', ', $field['options']) . ')';
                return null;

            case 'multicheck':
                $values = array();
                foreach (preg_split('/[\s,\/|]+/', $raw) as $part) {
                    $match = $columns[$key][1] === 'bexp_exposure' ? (self::EXPOSURE_ALIASES[self::norm($part)] ?? '') : '';
                    foreach ($match === '' ? $field['options'] : array() as $option_key => $label) {
                        if (self::norm($part) === self::norm($option_key) || self::norm($part) === self::norm($label)) {
                            $match = $option_key;
                        }
                    }
                    if ($match === '') {
                        $errors[] = $invalid;
                        return null;
                    }
                    $values[] = $match;
                }
                return array_values(array_unique($values));

            case 'completion':
                // "Ready to move in" or a quarter, e.g. Q4 2027, IV kw. 2027, 4/2027.
                $code = Completion::normalize($raw);
                if ($code === '') {
                    $errors[] = $invalid . ' (' . __('e.g. Q4 2027 or “Ready to move in”', 'building-explorer') . ')';
                    return null;
                }
                return $code;

            case 'url':
                $url = Fields::sanitize($field, $raw);
                if ($url === '' || strpos((string) wp_parse_url($url, PHP_URL_HOST), '.') === false) { // "nie-link" would become http://nie-link
                    $errors[] = $invalid;
                    return null;
                }
                return $url;
        }

        return Fields::sanitize($field, $raw);
    }

    // ---------- Zapis ----------

    /**
     * Saving the plan in one request (rows with errors skipped). The admin saves in batches – start_run() / step_run();
     * this is used by the no-JS save and the tests.
     *
     * @return array{created: int[], updated: int[], skipped: int, failed: string[]}
     */
    public static function apply(array $plan): array
    {
        $result = self::empty_result();
        $saved  = array();
        if (function_exists('set_time_limit')) {
            @set_time_limit(0); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- long batch; some hosts disable the function
        }
        self::apply_items($plan, $result, $saved);
        self::link_accessories($plan, $saved);
        return $result;
    }

    private static function empty_result(): array
    {
        // same: units in the file that already had these values; moved: floors where moved units lost their outline
        return array('created' => array(), 'updated' => array(), 'same' => array(), 'moved' => array(), 'skipped' => 0, 'failed' => array());
    }

    /**
     * Saving part of the plan. $result and $saved (file row => unit ID) grow with every batch –
     * "belongs to" assignments only after all of them (link_accessories()).
     */
    private static function apply_items(array $items, array &$result, array &$saved): void
    {
        $unit_type = get_post_type_object(PostTypes::UNIT);
        PriceHistory::context('import');
        Availability::pause(true);
        wp_defer_term_counting(true);

        foreach ($items as $line => $item) {
            if ($item['action'] === 'error') {
                $result['skipped']++;
                continue;
            }

            if ($item['action'] === 'create') {
                if (!current_user_can($unit_type->cap->create_posts)) {
                    /* translators: %d: row number */
                    $result['failed'][] = sprintf(__('Row %d: you cannot create units.', 'building-explorer'), $line);
                    continue;
                }
                $unit_id = wp_insert_post(array(
                    'post_type'    => PostTypes::UNIT,
                    'post_title'   => $item['title'],
                    'post_content' => $item['content'],
                    'post_status'  => 'publish',
                    'post_parent'  => $item['parent_id'],
                ), true);
                if (is_wp_error($unit_id)) {
                    /* translators: 1: row number, 2: error message */
                    $result['failed'][] = sprintf(__('Row %1$d: %2$s', 'building-explorer'), $line, $unit_id->get_error_message());
                    continue;
                }
                $result['created'][] = $unit_id;
            } else {
                $unit_id = $item['unit_id'];
                if (get_post_type($unit_id) !== PostTypes::UNIT) {
                    /* translators: %d: row number */
                    $result['failed'][] = sprintf(__('Row %d: the unit no longer exists.', 'building-explorer'), $line);
                    continue;
                }
                if (!current_user_can('edit_post', $unit_id)) {
                    /* translators: %d: row number */
                    $result['failed'][] = sprintf(__('Row %d: you cannot edit this unit.', 'building-explorer'), $line);
                    continue;
                }
                // Anything really different? (otherwise counted as "already the same", not as updated)
                $changed = false;
                foreach ($item['meta'] as $meta_key => $value) {
                    $current = get_post_meta($unit_id, $meta_key, true);
                    $changed = $changed || (is_array($value) ? (array) $current != $value : (string) $current !== (string) $value); // phpcs:ignore Universal.Operators.StrictComparisons -- arrays compared by content
                }
                $update = array('ID' => $unit_id);
                if ($item['title'] !== self::raw_title($unit_id)) {
                    $update['post_title'] = $item['title'];
                }
                if ($item['content'] !== '' && trim($item['content']) !== trim((string) get_post_field('post_content', $unit_id, 'raw'))) {
                    $update['post_content'] = $item['content'];
                }
                if ($item['parent_id'] && (int) get_post_field('post_parent', $unit_id) !== $item['parent_id']) {
                    $update['post_parent'] = $item['parent_id'];
                    if (delete_post_meta($unit_id, 'bexp_polygon')) { // the outline was on the previous floor's plan
                        $result['moved'][] = (int) $item['parent_id'];
                    }
                }
                if (count($update) > 1) {
                    wp_update_post($update);
                    $changed = true;
                }
                if ($changed || isset($item['owner_from'])) { // "belongs to" is saved in link_accessories()
                    $result['updated'][] = $unit_id;
                } else {
                    $result['same'][] = $unit_id;
                }
            }

            foreach ($item['meta'] as $meta_key => $value) {
                if ($value === '') {
                    delete_post_meta($unit_id, $meta_key); // e.g. promotional price 0 = end of the promotion
                    continue;
                }
                update_post_meta($unit_id, $meta_key, $value);
            }
            $saved[$line] = $unit_id;
        }

        wp_defer_term_counting(false);
        Availability::flush(); // while paused – only marks; pause(false) invalidates once
        Availability::pause(false);
    }

    /** Accessory units (garage / storage room → apartment) – after all rows are saved. */
    private static function link_accessories(array $plan, array $saved): void
    {
        $numbers = array(); // building|number -> ID of the saved unit
        foreach ($plan as $line => $item) {
            if (isset($saved[$line]) && $item['number'] !== '') {
                $numbers[$item['building_id'] . '|' . mb_strtolower($item['number'])] = $saved[$line];
            }
        }
        foreach ($plan as $line => $item) {
            if ($item['action'] === 'error' || $item['belongs_to'] === '') {
                continue;
            }
            $accessory = $saved[$line] ?? 0;
            if (isset($item['owner'])) {
                list($kind, $ref) = explode(':', $item['owner'], 2);
                $owner = $kind === 'id' ? (int) $ref : (int) ($saved[$ref] ?? 0);
            } else {
                $owner = $numbers[$item['building_id'] . '|' . mb_strtolower($item['belongs_to'])] ?? max(0, self::units_by_number($item['building_id'])[mb_strtolower($item['belongs_to'])] ?? 0);
            }
            if ($accessory && $owner && $owner !== $accessory) {
                if (Accessories::owner($accessory) && Accessories::owner($accessory) !== $owner) {
                    delete_post_meta($accessory, Accessories::META); // moved to another unit (assign() offers only free accessories)
                }
                $current = wp_list_pluck(Accessories::of($owner, array('publish', 'draft', 'pending', 'private', 'future')), 'ID');
                Accessories::assign($owner, array_merge($current, array($accessory)));
            }
        }
    }

    // ---------- Saving in batches (admin: progress bar, interruption keeps the saved batches) ----------

    const BATCH = 50; // rows in one request

    const RUN_TTL = DAY_IN_SECONDS; // an interrupted import can be continued for a day, then its data is deleted

    /** Import run of the current user (option without autoload – a transient could vanish from the object cache). */
    private static function run_key(): string
    {
        return 'bexp_import_run_' . get_current_user_id();
    }

    /** @return array|null przebieg: id, file, plan, done, total, result, saved, status (running|done|cancelled), touched */
    public static function run(): ?array
    {
        $run = get_option(self::run_key());
        if (!is_array($run) || !isset($run['id'], $run['plan'])) {
            return null;
        }
        // The plan holds the rows of the file: an abandoned run is not kept longer than a day.
        if ((int) ($run['touched'] ?? 0) < time() - self::RUN_TTL) {
            self::clear_run();
            return null;
        }
        return $run;
    }

    /** A new run from the file rows – the plan computed again (the data may have changed since the preview). */
    public static function start_run(array $rows, string $file): array
    {
        $plan = self::plan($rows);
        $run  = array(
            'id'      => wp_generate_password(12, false),
            'file'    => $file,
            'plan'    => $plan,
            'total'   => count($plan),
            'done'    => 0,
            'result'  => self::empty_result(),
            'saved'   => array(),
            'status'  => 'running',
            'started' => time(),
            'touched' => time(),
        );
        update_option(self::run_key(), $run, false);
        return $run;
    }

    /**
     * Saving the next batch. After the last one – accessory unit assignments and status done (result in $run['result']).
     *
     * @return array the run or ['error' => …] / ['busy' => true]
     */
    public static function step_run(string $id): array
    {
        $run = self::run();
        if (!$run || $run['id'] !== $id || $run['status'] !== 'running') {
            return array('error' => __('This import is no longer available. Upload the file again.', 'building-explorer'));
        }
        // One batch at a time (e.g. two tabs or a retry after a network error).
        $lock = self::run_key() . '_lock';
        $held = (int) get_option($lock);
        if ($held && time() - $held < 120) {
            return array('busy' => true);
        }
        delete_option($lock);
        if (!add_option($lock, time(), '', false)) {
            return array('busy' => true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(120); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- long batch; some hosts disable the function
        }

        $batch = array_slice($run['plan'], $run['done'], self::BATCH, true); // klucze = numery wierszy pliku
        self::$cache = array('floors' => array());
        self::apply_items($batch, $run['result'], $run['saved']);
        $run['done']   += count($batch);
        $run['touched'] = time();
        if ($run['done'] >= $run['total']) {
            self::link_accessories($run['plan'], $run['saved']);
            $run['status'] = 'done';
        }
        update_option(self::run_key(), $run, false);
        delete_option($lock);
        return $run;
    }

    /**
     * Stopping: the saved batches stay (also accessory unit assignments from the saved rows).
     * A batch in progress – ['busy' => true] (the browser retries), otherwise its save would overwrite the stop.
     */
    public static function cancel_run(): ?array
    {
        $run = self::run();
        if (!$run) {
            return null;
        }
        $held = (int) get_option(self::run_key() . '_lock');
        if ($held && time() - $held < 120) {
            return array('busy' => true);
        }
        if ($run['status'] === 'running') {
            self::$cache = array('floors' => array());
            self::link_accessories(array_slice($run['plan'], 0, $run['done'], true), $run['saved']);
            $run['status'] = 'cancelled';
            update_option(self::run_key(), $run, false);
        }
        delete_option(self::run_key() . '_lock');
        return $run;
    }

    /** Removing the run (after the result is shown). */
    public static function clear_run(): void
    {
        delete_option(self::run_key());
        delete_option(self::run_key() . '_lock');
    }

    // ---------- Sample file ----------

    /**
     * Sample CSV (semicolon, UTF-8 with BOM – opens correctly in Excel).
     */
    public static function sample(): string
    {
        list($header, $rows) = self::sample_table();
        return self::to_csv($header, $rows);
    }

    /**
     * The uploaded rows are (mostly) the unchanged sample file – importing them would add example units.
     */
    public static function looks_like_sample(array $rows): bool
    {
        $key = function (array $row): string {
            return self::norm((string) ($row['number'] ?? '')) . '|' . (self::decimal((string) ($row['price'] ?? ''), true) ?? '') . '|' . (float) (self::decimal((string) ($row['area'] ?? '')) ?? 0);
        };
        $sample = array_map($key, self::parse(self::sample())['rows']);
        $found  = count(array_intersect(array_map($key, $rows), $sample));
        return $sample && $found >= count($sample) - 2;
    }

    /** Sample as an Excel workbook ('' when the server cannot create it – then CSV). */
    public static function sample_xlsx(): string
    {
        list($header, $rows) = self::sample_table();
        return Spreadsheet::write(_x('units', 'sheet name', 'building-explorer'), $header, $rows, self::numeric_columns());
    }

    /** Columns written as numbers in Excel files. */
    const NUMERIC = array('level', 'area', 'rooms', 'price', 'price_net', 'price_promo', 'price_lowest', 'balcony', 'terrace', 'garden');

    /** Indexes of the columns written as numbers in Excel files. */
    public static function numeric_columns(): array
    {
        return array_keys(array_intersect(array_keys(self::columns()), self::NUMERIC));
    }

    /** Header + rows -> CSV (semicolon, UTF-8 with BOM). */
    public static function to_csv(array $header, array $rows): string
    {
        // phpcs:disable WordPress.WP.AlternativeFunctions -- in-memory stream (php://temp) for fputcsv / fgetcsv; nothing is written to disk.
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $header, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ';', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        // phpcs:enable WordPress.WP.AlternativeFunctions
        return $csv;
    }

    /**
     * Sample rows: the user's first building with its real levels and free numbers.
     *
     * @return array{0: string[], 1: string[][]}
     */
    private static function sample_table(): array
    {
        $types    = UnitTypes::options();
        $statuses = Statuses::options();
        $header   = wp_list_pluck(self::columns(), 0);
        // The user's own first building with its real levels – the sample can be uploaded as it is.
        $buildings = self::buildings();
        usort($buildings, function ($a, $b) {
            return strcmp($a->post_title, $b->post_title);
        });
        $building_id = $buildings ? (int) $buildings[0]->ID : 0;
        $building    = $building_id ? html_entity_decode($buildings[0]->post_title, ENT_QUOTES, 'UTF-8') : __('Building A', 'building-explorer');
        // Same rule as the export: a name used by another building too is written as the building ID.
        if ($building_id && count(array_filter($buildings, function ($post) use ($building) {
            return self::norm(html_entity_decode($post->post_title, ENT_QUOTES, 'UTF-8')) === self::norm($building);
        })) > 1) {
            $building = (string) $building_id;
        }
        $levels      = $building_id ? array_keys(Levels::floors($building_id)) : array(0, 1, 2, -1);
        $level       = function (int $wanted) use ($levels, $building_id) {
            if ($building_id && !$levels) {
                return ''; // a building without floors (house)
            }
            if (in_array($wanted, $levels, true)) {
                return (string) $wanted;
            }
            $above = array_filter($levels, function ($l) use ($wanted) {
                return $wanted < 0 ? $l < 0 : $l >= 0;
            });
            if (!$above) {
                // No underground: garage / storage room on the ground floor (or the lowest storey), not on a floor above.
                return (string) (in_array(0, $levels, true) ? 0 : min($levels));
            }
            return (string) ($wanted < 0 ? min($above) : max(array_intersect($above, range(0, max(0, $wanted))) ?: array(min($above))));
        };
        $taken  = $building_id ? self::units_by_number($building_id) : array();
        $number = function (string $wanted) use ($taken) {
            $candidate = $wanted;
            for ($i = 2; isset($taken[mb_strtolower($candidate)]); $i++) {
                $candidate = $wanted . '-' . $i;
            }
            return $candidate;
        };
        $a1 = $number('A1');
        $a5 = $number('A5');
        $a9 = $number('A9');
        $rows = array(
            array('level' => $level(0), 'number' => $a1, 'type' => $types['apartment'], 'status' => $statuses['available'], 'area' => '45,50', 'rooms' => '2', 'price' => '500000', 'balcony' => '4,20', 'garden' => '30', 'exposure' => 'S W', 'description' => __('Apartment with a garden.', 'building-explorer')),
            array('level' => $level(1), 'number' => $a5, 'type' => $types['apartment'], 'status' => $statuses['reserved'], 'area' => '62,30', 'rooms' => '3', 'price' => '640000', 'balcony' => '6,50', 'exposure' => 'E S'),
            array('level' => $level(2), 'number' => $a9, 'type' => $types['apartment'], 'status' => $statuses['sold'], 'area' => '74,10', 'rooms' => '4', 'price' => '790000', 'terrace' => '12,00', 'exposure' => 'N E S'),
            array('level' => $level(0), 'number' => $number('U1'), 'type' => $types['commercial'], 'status' => $statuses['available'], 'area' => '58,00', 'price' => '690000', 'price_promo' => '650000', 'exposure' => 'W'),
            array('level' => $level(-1), 'number' => $number('G1'), 'type' => $types['garage'], 'status' => $statuses['available'], 'area' => '18,00', 'price' => '45000', 'belongs_to' => $a5),
            array('level' => $level(-1), 'number' => $number('K1'), 'type' => $types['storage'], 'status' => $statuses['available'], 'area' => '4,50', 'price' => '12000', 'belongs_to' => $a5),
            array('level' => $level(0), 'number' => $number('P1'), 'type' => $types['parking'], 'status' => $statuses['available'], 'area' => '12,50', 'price' => '15000'),
        );
        $rows = array_map(function ($row) use ($building) {
            $row['building'] = $building;
            $cells = array();
            foreach (array_keys(self::columns()) as $key) {
                $cells[] = $row[$key] ?? '';
            }
            return $cells;
        }, $rows);
        return array($header, $rows);
    }

    /**
     * A change that is probably a mistake in the file: the price (or area) drops to zero, falls by more than half
     * or grows by more than half (e.g. area 7050 instead of 70,50). Ending a promotion (promotional price 0) is normal.
     */
    public static function looks_wrong(string $key, int $unit_id, $value): bool
    {
        if ($key === 'area') {
            $old = (float) get_post_meta($unit_id, 'bexp_area', true);
            $new = (float) $value;
            return $old > 0 && ($new < $old * 0.5 || $new > $old * 1.5);
        }
        if (!in_array($key, array('price', 'price_net', 'price_promo'), true)) {
            return false;
        }
        $new = (float) $value;
        if ($key === 'price_promo') {
            $price = (float) get_post_meta($unit_id, 'bexp_price', true);
            return $new > 0 && $price > 0 && $new < $price * 0.5;
        }
        $old = (float) get_post_meta($unit_id, $key === 'price' ? 'bexp_price' : 'bexp_price_net', true);
        return $old > 0 && ($new < $old * 0.5 || $new > $old * 1.5);
    }
}
