<?php
/**
 * Units list with filters.
 * Override in the theme: theme/building-explorer/units-list.php
 *
 * @var array $args id, viewer, rows, filters, perPage (0 = all), pagination (more | pages | none), currency,
 *
 * $args['viewer'] = id of the plan the list is linked to (list="1"): JS narrows it to the plan's current level,
 * and the unit window is shared with the plan (then no own <dialog>).
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- included inside Templates::render(), variables are local

defined('ABSPATH') || exit;


$filters = $args['filters'];
// Columns: name (always in the HTML; hidden = only for screen readers, $title_sr), the rest by Settings › Units list ($filters['columns']).
$on      = array_flip($filters['columns'] ?? array('building', 'level', 'type', 'rooms', 'area', 'price', 'status'));
$cols    = array(
    'title'    => __('Unit', 'building-explorer'),
    'building' => isset($on['building']) ? __('Building', 'building-explorer') : '',
    'level'    => isset($on['level']) ? __('Storey', 'building-explorer') : '',
    'type'     => isset($on['type']) ? __('Type', 'building-explorer') : '',
    'rooms'    => isset($on['rooms']) ? __('Rooms', 'building-explorer') : '',
    'area'     => isset($on['area']) ? __('Area', 'building-explorer') : '',
    'completion' => isset($on['completion']) ? __('Completion', 'building-explorer') : '',
    'price'    => isset($on['price']) ? __('Price', 'building-explorer') : '',
    'history'  => isset($on['history']) ? __('Price history', 'building-explorer') : '', // only with the setting "Show the price history of units on the site"
    'status'   => isset($on['status']) ? __('Status', 'building-explorer') : '',
);
$icon_cols = array(); // columns of icons

$cols    = array_filter($cols);
$title_sr = !empty($filters['titleHidden']) ? ' bexp-units__sr-cell' : ''; // "Unit" column off: the cell stays (link opening the unit), visually hidden
/* translators: %s: price */
$uid     = $args['id'];
$layout  = 'table';
$data    = array(); // more data for units-list.js
$switch  = '';
$table   = true;

// Lighter start: only the first page in the HTML (the rest – after filters, sorting, next pages – JS draws from the JSON data).
$per        = (int) ($args['perPage'] ?? 0);
$pagination = (string) ($args['pagination'] ?? 'more');
$first      = $per ? array_slice($args['rows'], 0, $per) : $args['rows'];
$viewer  = $args['viewer'] ?? '';
?>
<div class="bexp-units is-layout-<?php echo esc_attr($layout); ?><?php echo esc_attr($switch); ?><?php echo $viewer ? ' is-linked' : ''; ?>" id="<?php echo esc_attr($uid); ?>"<?php echo $viewer ? ' data-viewer="' . esc_attr($viewer) . '"' : ''; ?>>
    <?php if ($args['rows']) : ?>
        <form class="bexp-units__filters" id="<?php echo esc_attr($uid); ?>-filters" role="search" aria-label="<?php echo esc_attr__('Filter units', 'building-explorer'); ?>" hidden>
            <?php // Phone: the fields fold under this button (shown only on narrow screens – viewer.css; units-list.js opens them). ?>
            <button type="button" class="bexp-units__filters-toggle" aria-expanded="false" aria-controls="<?php echo esc_attr($uid); ?>-selects"><svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3 5h14M6 10h8M8.5 15h3" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg><span><?php echo esc_html__('Filters', 'building-explorer'); ?></span></button>
            <?php // One row of equal fields (as many columns as fields): select lists and ranges – a range is a button with a popup (slider + from–to, units-list.js). ?>
            <div class="bexp-units__selects" id="<?php echo esc_attr($uid); ?>-selects">
            <?php if ($filters['types']) : ?>
                <label class="bexp-units__field">
                    <span><?php echo esc_html__('Type', 'building-explorer'); ?></span>
                    <select name="type">
                        <option value=""><?php echo esc_html__('All', 'building-explorer'); ?></option>
                        <?php foreach ($filters['types'] as $key => $label) : ?>
                            <?php // Default type from the block / shortcode settings – "Clear filters" goes back to it. ?>
                            <option value="<?php echo esc_attr($key); ?>"<?php selected($key, $filters['defaultType'] ?? ''); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>

            <?php if ($filters['buildings']) : ?>
                <label class="bexp-units__field">
                    <span><?php echo esc_html__('Building', 'building-explorer'); ?></span>
                    <select name="building">
                        <option value=""><?php echo esc_html__('All', 'building-explorer'); ?></option>
                        <?php foreach ($filters['buildings'] as $id => $name) : ?>
                            <option value="<?php echo (int) $id; ?>"><?php echo esc_html($name); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>

            <?php if ($filters['levels']) : ?>
                <?php // Multiple choice: the native <select multiple> holds the values (form reset, filter), units-list.js draws a dropdown list with checkboxes. ?>
                <div class="bexp-units__field bexp-units__field--multi">
                    <span id="<?php echo esc_attr($uid); ?>-level-label"><?php echo esc_html__('Storey', 'building-explorer'); ?></span>
                    <select name="level" multiple class="bexp-ms__native" aria-labelledby="<?php echo esc_attr($uid); ?>-level-label">
                        <?php foreach ($filters['levels'] as $level => $label) : ?>
                            <option value="<?php echo (int) $level; ?>"><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php if ($filters['rooms']) : ?>
                <?php // Multiple choice: the native <select multiple> holds the values (form reset, filter), units-list.js draws a dropdown list with checkboxes. ?>
                <div class="bexp-units__field bexp-units__field--multi">
                    <span id="<?php echo esc_attr($uid); ?>-rooms-label"><?php echo esc_html__('Rooms', 'building-explorer'); ?></span>
                    <select name="rooms" multiple class="bexp-ms__native" aria-labelledby="<?php echo esc_attr($uid); ?>-rooms-label">
                        <?php foreach ($filters['rooms'] as $rooms) : ?>
                            <option value="<?php echo (int) $rooms; ?>"><?php echo (int) $rooms; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <?php
            // Features (balcony / terrace / garden – a unit must have all chosen), exposure and completion (any of the chosen).
            $multi_filters = array(
                'features'   => __('Features', 'building-explorer'),
                'exposure'   => __('Exposure', 'building-explorer'),
                'completion' => __('Completion', 'building-explorer'),
            );
            ?>
            <?php foreach ($multi_filters as $name => $label) : ?>
                <?php if (!empty($filters[$name])) : ?>
                    <div class="bexp-units__field bexp-units__field--multi">
                        <span id="<?php echo esc_attr($uid . '-' . $name); ?>-label"><?php echo esc_html($label); ?></span>
                        <select name="<?php echo esc_attr($name); ?>" multiple class="bexp-ms__native" aria-labelledby="<?php echo esc_attr($uid . '-' . $name); ?>-label">
                            <?php foreach ($filters[$name] as $value => $option) : ?>
                                <option value="<?php echo esc_attr($value); ?>"><?php echo esc_html($option); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if (!empty($filters['statuses'])) : ?>
                <?php // Status – only statuses present in the list (e.g. without "Sold" when the block does not show them). ?>
                <label class="bexp-units__field">
                    <span><?php echo esc_html__('Status', 'building-explorer'); ?></span>
                    <select name="status">
                        <option value=""><?php echo esc_html__('All', 'building-explorer'); ?></option>
                        <?php foreach ($filters['statuses'] as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>"<?php selected($key, $filters['defaultStatus'] ?? ''); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>

            <?php if ($filters['area']) : ?>
                <?php // Slider with two handles (noUiSlider in units-list.js); the chosen range goes into the hidden areaMin / areaMax fields (empty = no limit). ?>
                <fieldset class="bexp-units__field bexp-units__range bexp-units__range--slider" data-min="<?php echo (int) $filters['area'][0]; ?>" data-max="<?php echo (int) $filters['area'][1]; ?>" data-step="1" data-unit="m²"<?php if (!empty($filters['defaultArea'])) : ?> data-default="<?php echo esc_attr(implode(',', $filters['defaultArea'])); ?>"<?php endif; ?>>
                    <legend><?php echo esc_html__('Area', 'building-explorer'); ?></legend>
                    <div class="bexp-units__slider-box"><div class="bexp-units__slider"></div></div>
                    <?php // Wybrany zakres – napis na przycisku zakresu (units-list.js przenosi go do przycisku, suwak do okienka). ?>
                    <output class="bexp-units__range-value"><?php echo (int) $filters['area'][0]; ?> – <?php echo (int) $filters['area'][1]; ?> m²</output>
                    <input type="hidden" name="areaMin" value="">
                    <input type="hidden" name="areaMax" value="">
                </fieldset>
            <?php endif; ?>

            <?php if ($filters['price']) : ?>
                <fieldset class="bexp-units__field bexp-units__range bexp-units__range--slider" data-min="<?php echo (int) $filters['price'][0]; ?>" data-max="<?php echo (int) $filters['price'][1]; ?>" data-step="1000" data-unit="<?php echo esc_attr($args['currency']); ?>"<?php if (!empty($filters['defaultPrice'])) : ?> data-default="<?php echo esc_attr(implode(',', $filters['defaultPrice'])); ?>"<?php endif; ?>>
                    <legend><?php echo esc_html__('Price', 'building-explorer'); ?></legend>
                    <div class="bexp-units__slider-box"><div class="bexp-units__slider"></div></div>
                    <output class="bexp-units__range-value"><?php echo esc_html(\Bexp\Format::number((float) $filters['price'][0], 0) . ' – ' . \Bexp\Format::number((float) $filters['price'][1], 0) . ' ' . $args['currency']); ?></output>
                    <input type="hidden" name="priceMin" value="">
                    <input type="hidden" name="priceMax" value="">
                </fieldset>
            <?php endif; ?>

            <?php if (!empty($filters['promo'])) : ?>
                <?php // "Only promotions" – a toggle (highlighted units, UnitData::promo()). ?>
                <div class="bexp-units__field bexp-units__field--promo">
                    <span><?php echo esc_html__('Promotions', 'building-explorer'); ?></span>
                    <label class="bexp-units__toggle bexp-units__toggle--promo">
                        <input type="checkbox" name="promo" value="1">
                        <svg class="bexp-units__toggle-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M3.5 12.6V4.5a1 1 0 0 1 1-1h8.1l8 8a1.4 1.4 0 0 1 0 2l-7 7a1.4 1.4 0 0 1-2 0z"/><circle cx="8.2" cy="8.2" r="1.4"/></svg>
                        <span><?php echo esc_html__('Only promotions', 'building-explorer'); ?></span>
                    </label>
                </div>
            <?php endif; ?>
            <?php  ?>
            </div>

            <?php
            // Fixed options + the default sort order from the block / shortcode settings (selected; "Clear filters" goes back to it).
            $sorts        = \Bexp\Frontend\UnitsList::front_sort_options();
            $default_sort = $filters['defaultSort'] ?? 'price-asc';
            $sort_keys    = array_slice(array_keys($sorts), 0, 6);
            if (!empty($filters['hasPromo'])) {
                array_unshift($sort_keys, 'promo-desc'); // "Promotions first" – only when a unit is highlighted
            }
            if ($default_sort !== '' && !in_array($default_sort, $sort_keys, true)) {
                $sort_keys[] = $default_sort;
            }
            // Without column headers – the "Sort by" field always stays (otherwise the list could not be sorted).
            $show_sort = ($filters['sort'] ?? true) || $layout !== 'table' || $switch;
            ?>
            <?php // Row below the fields: labels of active filters with × (units-list.js) and "Clear filters" – visible only when there is something to show. ?>
            <div class="bexp-units__active" hidden>

                <div class="bexp-units__chips" hidden></div>
                <button type="reset" class="bexp-units__reset" hidden><?php echo esc_html__('Clear filters', 'building-explorer'); ?></button>
            </div>
            <?php if (!$show_sort) : ?>
                <?php // "Sort by" field disabled in the settings – the list still sorts by default (headers still work). ?>
                <input type="hidden" name="sort" value="<?php echo esc_attr($default_sort); ?>">
            <?php endif; ?>
        </form>

        <?php // Above the table: number of units and sorting (applies to the results, not the filters). The sort list belongs to the filter form (form attribute) – "Clear filters" also restores the default sorting. ?>
        <div class="bexp-units__bar">
            <p class="bexp-units__count" aria-live="polite"></p>
            <?php  ?>
            <?php if ($show_sort) : ?>
                <label class="bexp-units__sortby" hidden>
                    <span><?php echo esc_html__('Sort by', 'building-explorer'); ?></span>
                    <select name="sort" form="<?php echo esc_attr($uid); ?>-filters">
                        <?php foreach ($sort_keys as $key) : ?>
                            <option value="<?php echo esc_attr($key); ?>"<?php selected($key, $default_sort); ?>><?php echo esc_html($sorts[$key]); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
        </div>

        <?php  ?>
        <?php if ($table) : ?>
        <?php // Container: on medium screens a wide table scrolls horizontally instead of stretching the page. ?>
        <div class="bexp-units__table-wrap"<?php echo $layout !== 'table' ? ' hidden' : ''; ?>>
        <table class="bexp-units__table<?php echo count($cols) >= 9 ? ' is-dense' : ''; ?>">
            <thead>
                <tr>
                    <?php foreach ($cols as $key => $label) : ?>
                        <th scope="col" class="bexp-units__col-<?php echo esc_attr($key); ?><?php echo $key === 'title' ? esc_attr($title_sr) : ''; ?>">
                            <?php if (in_array($key, $icon_cols, true)) : // a column of icons: the header only for screen readers ?>
                                <span class="bexp-units__sr"><?php echo esc_html($label); ?></span>
                            <?php else : ?>
                                <?php echo esc_html($label); ?>
                            <?php endif; ?>
                        </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($layout === 'table' ? $first : array() as $row) : ?>
                    <tr class="bexp-units__row is-status-<?php echo esc_attr($row['status']); ?><?php echo $row['clickable'] ? ' is-clickable' : ''; ?><?php echo !empty($row['promo']) ? ' is-promo' : ''; ?>" data-id="<?php echo (int) $row['id']; ?>">
                        <?php  ?>
                        <td class="bexp-units__col-title<?php echo esc_attr($title_sr); ?>" data-label="<?php echo esc_attr($cols['title']); ?>">
                            <?php if ($row['clickable']) : ?><a class="bexp-units__open" href="<?php echo esc_url($row['url']); ?>" data-id="<?php echo (int) $row['id']; ?>"><?php echo esc_html($row['title']); ?></a><?php else : ?><span class="bexp-units__name"><?php echo esc_html($row['title']); ?></span><?php endif; ?><?php if (!empty($row['promo'])) : ?> <span class="bexp-units__promo"><?php echo esc_html($row['promo']); ?></span><?php endif; ?>
                            <?php if ($row['owner']) : ?>
                                <small class="bexp-units__owner"><?php echo esc_html(sprintf(/* translators: %s: unit name */ __('Belongs to: %s', 'building-explorer'), $row['owner']['title'])); ?></small>
                            <?php endif; ?>
                        </td>
                        <?php if (isset($cols['building'])) : ?>
                            <td class="bexp-units__col-building" data-label="<?php echo esc_attr($cols['building']); ?>"><?php echo esc_html($row['buildingName'] ?: '—'); ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['level'])) : ?>
                            <td class="bexp-units__col-level" data-label="<?php echo esc_attr($cols['level']); ?>"><?php echo esc_html($row['levelLabel'] !== '' ? $row['levelLabel'] : '—'); // "0" (ground floor) is a value too ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['type'])) : ?>
                            <td class="bexp-units__col-type" data-label="<?php echo esc_attr($cols['type']); ?>"><?php echo esc_html($row['typeLabel']); ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['rooms'])) : ?>
                            <td class="bexp-units__col-rooms" data-label="<?php echo esc_attr($cols['rooms']); ?>"><?php echo $row['rooms'] !== null ? (int) $row['rooms'] : '—'; ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['area'])) : ?>
                            <td class="bexp-units__col-area" data-label="<?php echo esc_attr($cols['area']); ?>"><?php echo esc_html($row['areaText'] ?: '—'); ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['completion'])) : ?>
                            <td class="bexp-units__col-completion" data-label="<?php echo esc_attr($cols['completion']); ?>"><?php echo esc_html(($row['completionText'] ?? '') ?: '—'); ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['price'])) : ?>
                            <td class="bexp-units__col-price" data-label="<?php echo esc_attr($cols['price']); ?>">
                                <?php if (!empty($row['priceOldText'])) : ?>
                                    <s class="bexp-units__old"><?php echo esc_html($row['priceOldText']); ?></s>
                                <?php endif; ?>
                                <span class="bexp-units__price-now"><?php echo esc_html($row['priceText'] ?: '—'); ?><?php if (!empty($row['priceLowestText'])) { \Bexp\Frontend\Templates::print_info(sprintf(\Bexp\UnitData::lowest_label(!empty($row['lowestReduced'])), $row['priceLowestText'])); } ?></span>
                                <?php if ($row['priceM2Text']) : ?>
                                    <small class="bexp-units__m2"><?php echo esc_html($row['priceM2Text']); ?>/m²</small>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <?php if (isset($cols['history'])) : ?>
                            <td class="bexp-units__col-history" data-label="<?php echo esc_attr($cols['history']); ?>"><?php if (!empty($row['history'])) { \Bexp\Frontend\Templates::print_history_button((int) $row['id'], $row['title']); } else { echo '—'; } ?></td>
                        <?php endif; ?>
                        <?php if (isset($cols['status'])) : ?>
                            <td class="bexp-units__col-status" data-label="<?php echo esc_attr($cols['status']); ?>">
                                <span class="bexp-units__status"><span class="bexp-viewer__dot" style="background:<?php echo esc_attr($row['statusColor']); ?>"></span><?php echo esc_html($row['statusLabel']); ?></span>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>

        <p class="bexp-units__empty" hidden><?php echo esc_html__('No units match the selected filters.', 'building-explorer'); ?></p>
        <p class="bexp-units__more-wrap"<?php echo $pagination !== 'more' ? ' hidden' : ''; ?>><button type="button" class="bexp-units__more" hidden><?php echo esc_html__('Show more', 'building-explorer'); ?></button></p>
        <?php if ($pagination === 'pages') : ?>
            <?php // Numery stron – przyciski buduje units-list.js (renderPages). ?>
            <nav class="bexp-units__pages" aria-label="<?php echo esc_attr__('Pages', 'building-explorer'); ?>" hidden></nav>
        <?php endif; ?>

        <?php if (!$viewer) : ?>
            <dialog class="bexp-viewer__modal" aria-labelledby="<?php echo esc_attr($uid); ?>-modal-title">
                <div class="bexp-viewer__modal-inner">
                    <button type="button" class="bexp-viewer__close" aria-label="<?php echo esc_attr__('Close', 'building-explorer'); ?>">×</button>
                    <div class="bexp-viewer__modal-body" id="<?php echo esc_attr($uid); ?>-modal-title"></div>
                </div>
            </dialog>
        <?php endif; ?>

        <script type="application/json" class="bexp-units__data"><?php echo wp_json_encode($data + array('rows' => $args['rows'], 'titleHidden' => !empty($filters['titleHidden']), 'perPage' => $per, 'pagination' => $pagination, 'columns' => array_keys($cols), 'labels' => $cols, 'fields' => array_keys($on), 'defaults' => array('type' => $filters['defaultType'] ?? '', 'status' => $filters['defaultStatus'] ?? '')), JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
    <?php else : ?>
        <p class="bexp-units__empty"><?php echo esc_html__('No units to show yet.', 'building-explorer'); ?></p>
    <?php endif; ?>
</div>
