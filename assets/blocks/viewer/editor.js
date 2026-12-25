/* Building Explorer – block in the editor: choice of estate / building / floor, unit list below the plan
 * and what that list shows (statuses, types). No build step, plain JS. */
(function (blocks, element, components, blockEditor, i18n) {
    const el = element.createElement
    const __ = i18n.__
    const data = window.bexpBlock || {}
    const options = data.options || []

    /**
     * List splitting: "As in settings (…)" / Show more / Page numbers / All at once + units per page
     * (empty = from the settings; hidden with "all at once"). modeKey / perKey – block attributes.
     */
    function pagingControls(a, setAttributes, modeKey, perKey) {
        const paging = data.paging || { mode: 'more', per: 30 }
        const names = {}
        ;(data.paginations || []).forEach(function (o) { names[o.value] = o.label })
        const mode = a[modeKey] || ''
        const effective = mode || paging.mode
        const inherited = paging.mode === 'none' ? names.none : (names[paging.mode] || '') + ', ' + paging.per
        return el(element.Fragment, null,
            el(components.SelectControl, {
                label: __('Splitting the list', 'building-explorer'),
                value: mode,
                options: [{ value: '', label: __('As in settings', 'building-explorer') + ' (' + inherited + ')' }].concat(data.paginations || []),
                onChange: function (v) { const o = {}; o[modeKey] = v; setAttributes(o) }
            }),
            effective === 'none' ? null : el(components.TextControl, {
                label: __('Units per page', 'building-explorer'),
                help: __('Empty = as in settings (Units list tab).', 'building-explorer'),
                type: 'number',
                min: 1,
                placeholder: String(paging.per || 30),
                value: a[perKey] ? String(a[perKey]) : '',
                onChange: function (v) { const o = {}; o[perKey] = Math.max(0, parseInt(v, 10) || 0); setAttributes(o) }
            })
        )
    }
    

    /**
     * Checklist: ticked = shown. An empty array in the attribute = all (also types / statuses added later).
     * The last ticked item cannot be unticked. (Same function as in the "Units list" block.)
     */
    function checklist(name, label, help, all, value, onChange) {
        const effective = value && value.length ? value : all.map(function (o) { return o.value })
        return el(components.BaseControl, { id: 'bexp-viewer-' + name, label: label, help: help },
            all.map(function (o) {
                const checked = effective.indexOf(o.value) !== -1
                return el(components.CheckboxControl, {
                    key: o.value,
                    label: o.label,
                    checked: checked,
                    disabled: checked && effective.length === 1,
                    onChange: function (on) {
                        const next = all.map(function (x) { return x.value }).filter(function (v) {
                            return v === o.value ? on : effective.indexOf(v) !== -1
                        })
                        onChange(next.length === all.length ? [] : next)
                    }
                })
            })
        )
    }

    /** Label of the inherited value for "As in settings (…)" (fallback when nothing is set there). */
    function inheritedLabel(all, value, fallback) {
        const o = (all || []).find(function (x) { return x.value === value })
        return o ? o.label : fallback
    }

    /** Starting sort order: '' = as in Settings › Appearance; the visitor can change it, "Clear filters" goes back to it. */
    function defaultSortSelect(a, setAttributes) {
        return el(components.SelectControl, {
            label: __('Default sorting', 'building-explorer'),
            value: a.defaultSort || '',
            options: [{ value: '', label: __('As in settings', 'building-explorer') + ' (' + inheritedLabel(data.sorts, (data.listDefaults || {}).sort, '') + ')' }].concat(data.sorts || []),
            onChange: function (value) { setAttributes({ defaultSort: value }) }
        })
    }

    /** Status selected at start in the "Status" filter: '' = as in settings, 'all' = All. */
    function defaultStatusControl(a, setAttributes) {
        return el(components.SelectControl, {
            label: __('Status selected by default', 'building-explorer'),
            value: a.defaultStatus || '',
            options: [
                { value: '', label: __('As in settings', 'building-explorer') + ' (' + inheritedLabel(data.statuses, (data.listDefaults || {}).status, __('All', 'building-explorer')) + ')' },
                { value: 'all', label: __('All', 'building-explorer') }
            ].concat(data.statuses || []),
            onChange: function (value) { setAttributes({ defaultStatus: value }) }
        })
    }

    /** Typ zaznaczony na start w filtrze „Typ” listy (jak w bloku „Lista lokali”). */
    function defaultTypeControl(a, setAttributes) {
        const types = (data.types || []).filter(function (o) { return !a.types || !a.types.length || a.types.indexOf(o.value) !== -1 })
        if (types.length < 2) {
            return null
        }
        return el(components.SelectControl, {
            label: __('Type selected by default', 'building-explorer'),
            help: __('The list starts filtered to this type; visitors can switch the filter to “All”.', 'building-explorer'),
            value: a.defaultType || '',
            options: [
                { value: '', label: __('As in settings', 'building-explorer') + ' (' + inheritedLabel(data.types, (data.listDefaults || {}).type, __('All', 'building-explorer')) + ')' },
                { value: 'all', label: __('All', 'building-explorer') }
            ].concat(types),
            onChange: function (value) { setAttributes({ defaultType: value }) }
        })
    }

    function typesChange(a, setAttributes) {
        return function (v) {
            const keep = !a.defaultType || !v.length || v.indexOf(a.defaultType) !== -1
            setAttributes(keep ? { types: v } : { types: v, defaultType: '' })
        }
    }

    /** Default list range: "from – to" (as in the "Units list" block); empty = no limit on that side. */
    function rangeControl(label, help, minKey, maxKey, a, setAttributes) {
        // Placeholders: the smallest / largest value among the units of the chosen estate / building / floor.
        const scope = (data.ranges || {})[a.id || 0] || {}
        const range = scope[minKey.indexOf('Area') !== -1 ? 'area' : 'price'] || null
        const field = function (key, text, hint) {
            return el('div', { style: { flex: '1 1 0' } }, el(components.TextControl, {
                label: text,
                type: 'number',
                min: 0,
                placeholder: hint === undefined ? '' : String(hint),
                value: a[key] ? String(a[key]) : '',
                onChange: function (value) {
                    const v = parseFloat(value)
                    const next = {}
                    next[key] = isNaN(v) || v < 0 ? 0 : v
                    setAttributes(next)
                }
            }))
        }
        return el(components.BaseControl, { id: 'bexp-viewer-' + minKey, label: label, help: help },
            el('div', { style: { display: 'flex', gap: '8px' } },
                field(minKey, __('from', 'building-explorer'), range ? range[0] : undefined),
                field(maxKey, __('to', 'building-explorer'), range ? range[1] : undefined)
            )
        )
    }

    /**
     * Summary of the list settings shown in the block box in the editor (the block itself is visible only on the page):
     * [label, value] rows – splitting, limits, defaults. keys – attribute names of this block.
     */
    function listSummary(a, keys) {
        const rows = []
        const label = function (all, value) { const o = (all || []).find(function (x) { return x.value === value }); return o ? o.label : value }
        
        const defaults = data.listDefaults || {}
        
        const paging = data.paging || { mode: 'more', per: 30 }
        const mode = a[keys.paging] || paging.mode
        const per = a[keys.per] || paging.per
        rows.push([__('Splitting the list', 'building-explorer'), label(data.paginations, mode) + (mode === 'none' ? '' : ' · ' + __('Units per page', 'building-explorer') + ': ' + per) +
            (!a[keys.paging] && !a[keys.per] ? ' (' + __('As in settings', 'building-explorer') + ')' : '')])
        const pick = function (all, value) { return all.filter(function (o) { return value.indexOf(o.value) !== -1 }).map(function (o) { return o.label }).join(', ') }
        if (a.statuses && a.statuses.length) {
            rows.push([__('Statuses', 'building-explorer'), pick(data.statuses || [], a.statuses)])
        }
        if (a.types && a.types.length) {
            rows.push([__('Unit types', 'building-explorer'), pick(data.types || [], a.types)])
        }
        const type = a.defaultType || defaults.type || ''
        if (type && type !== 'all') {
            rows.push([__('Type selected by default', 'building-explorer'), label(data.types, type) + (!a.defaultType ? ' (' + __('As in settings', 'building-explorer') + ')' : '')])
        }
        const status = a.defaultStatus || defaults.status || ''
        if (status && status !== 'all') {
            rows.push([__('Status selected by default', 'building-explorer'), label(data.statuses, status) + (!a.defaultStatus ? ' (' + __('As in settings', 'building-explorer') + ')' : '')])
        }
        // the order the page really uses: a price order while prices are hidden falls back like on the site (defaults.sort is already that)
        const sortValues = (data.sorts || []).map(function (o) { return o.value })
        let sort = a.defaultSort || defaults.sort || 'title-asc'
        if (sortValues.indexOf(sort) === -1) {
            sort = defaults.sort || 'title-asc'
        }
        rows.push([__('Default sorting', 'building-explorer'), label(data.sorts, sort) + (!a.defaultSort || sort !== a.defaultSort ? ' (' + __('As in settings', 'building-explorer') + ')' : '')])
        // Numbers with the plugin's separators (Format::separators) – not toLocaleString.
        const sep = data.number || { thousands: ' ', decimal: ',' }
        const num = function (v) {
            const parts = String(v).split('.')
            return parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, sep.thousands) + (parts[1] ? sep.decimal + parts[1] : '')
        }
        const range = function (min, max) {
            return [min ? __('from', 'building-explorer') + ' ' + num(min) : '', max ? __('to', 'building-explorer') + ' ' + num(max) : ''].filter(Boolean).join(' ')
        }
        if (a.defaultAreaMin || a.defaultAreaMax) {
            rows.push([__('Default area (m²)', 'building-explorer'), range(a.defaultAreaMin, a.defaultAreaMax)])
        }
        if (a.defaultPriceMin || a.defaultPriceMax) {
            rows.push([__('Default price range', 'building-explorer'), range(a.defaultPriceMin, a.defaultPriceMax)])
        }
        return rows
    }

    /** The rows as a compact list under the box title. */
    function summaryList(rows) {
        return el('ul', { className: 'bexp-block-summary', style: { width: '100%', margin: 0, padding: 0, listStyle: 'none', fontSize: '13px', lineHeight: 1.7 } },
            rows.map(function (r, i) {
                return el('li', { key: i }, el('span', { style: { color: '#757575' } }, r[0] + ': '), r[1])
            })
        )
    }

    blocks.registerBlockType('building-explorer/viewer', {
        edit: function (props) {
            const a = props.attributes
            const selected = options.find(function (o) { return o.value === a.id })
            const select = el(components.SelectControl, {
                label: __('Show', 'building-explorer'),
                value: a.id,
                options: [{ value: 0, label: __('— select —', 'building-explorer') }].concat(options),
                onChange: function (value) { props.setAttributes({ id: parseInt(value, 10) || 0 }) }
            })

            const listToggle = el(components.ToggleControl, {
                label: __('Unit list below the plan', 'building-explorer'),
                help: __('Units with filters below the plan. Hovering a row highlights the unit on the plan.', 'building-explorer'),
                checked: !!a.list,
                onChange: function (value) { props.setAttributes({ list: !!value }) }
            })

            // What the list below the plan shows – only when the list is enabled (the plan always shows all units).
            const listPanel = a.list ? el(components.PanelBody, { title: __('What the list shows', 'building-explorer') },
                el('p', { className: 'components-base-control__help' }, __('The plan always shows all units; these options limit only the list.', 'building-explorer')),
                el(components.SelectControl, {
                    label: __('The list follows the plan', 'building-explorer'),
                    help: __('Yes: only the units of the building or floor open on the plan. No: always all units.', 'building-explorer'),
                    value: a.listFollow || '',
                    options: [
                        { value: '', label: __('As in settings', 'building-explorer') + ' (' + ((data.listDefaults || {}).follow ? __('Yes', 'building-explorer') : __('No', 'building-explorer')) + ')' },
                        { value: 'yes', label: __('Yes', 'building-explorer') },
                        { value: 'no', label: __('No', 'building-explorer') }
                    ],
                    onChange: function (v) { props.setAttributes({ listFollow: v }) }
                }),
                
                pagingControls(a, props.setAttributes, 'listPagination', 'listPerPage'),
                checklist('statuses', __('Statuses', 'building-explorer'), __('E.g. untick “Sold” to list only units still on offer.', 'building-explorer'),
                    data.statuses || [], a.statuses, function (v) { props.setAttributes({ statuses: v }) }),
                checklist('types', __('Unit types', 'building-explorer'), __('E.g. only apartments, or a separate list of garages and storage rooms.', 'building-explorer'),
                    data.types || [], a.types, typesChange(a, props.setAttributes)),
                defaultTypeControl(a, props.setAttributes),
                defaultStatusControl(a, props.setAttributes),
                defaultSortSelect(a, props.setAttributes),
                rangeControl(__('Default area (m²)', 'building-explorer'), __('The list starts filtered to this range; visitors can change it. Leave empty for the full range.', 'building-explorer'), 'defaultAreaMin', 'defaultAreaMax', a, props.setAttributes),
                rangeControl(__('Default price range', 'building-explorer'), null, 'defaultPriceMin', 'defaultPriceMax', a, props.setAttributes)
            ) : null

            return el('div', blockEditor.useBlockProps(),
                el(blockEditor.InspectorControls, null,
                    el(components.PanelBody, { title: __('Settings', 'building-explorer') }, select, listToggle),
                    listPanel
                ),
                el(components.Placeholder, {
                    icon: 'building',
                    label: 'Building Explorer',
                    instructions: selected
                        ? selected.label
                        : __('Select the estate, building or floor to show. The interactive view is visible on the page.', 'building-explorer')
                }, selected
                    ? el('div', { style: { width: '100%' } },
                        // still picture of the plan – the interactive view (outlines, floors, windows) runs on the page
                        selected.image ? el('figure', { className: 'bexp-block-preview', style: { margin: '0 0 12px' } },
                            el('img', { src: selected.image, alt: '', style: { display: 'block', width: '100%', maxHeight: '360px', objectFit: 'contain', background: '#f0f0f1' } }),
                            el('figcaption', { style: { marginTop: '6px', color: '#757575', fontSize: '12px' } }, __('Preview of the picture – on the page it is interactive (outlines, floors, unit windows).', 'building-explorer'))
                        ) : null,
                        summaryList([[__('Unit list below the plan', 'building-explorer'), a.list ? __('Yes', 'building-explorer') : __('No', 'building-explorer')]].concat(
                            a.list ? listSummary(a, {  paging: 'listPagination', per: 'listPerPage' }) : []))
                    )
                    : select)
            )
        },
        save: function () {
            return null // renderowany po stronie serwera
        }
    })
})(window.wp.blocks, window.wp.element, window.wp.components, window.wp.blockEditor, window.wp.i18n)
