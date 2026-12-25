/* Building Explorer – units list: filters, sorting, "Show more" and the unit window.
 * PHP prints the table (works without JS); the script filters the data from <script class="bexp-units__data">
 * and rebuilds the rows. A list linked with a plan (list="1", data-viewer) shows only the units
 * of the plan's current level and highlights units on the plan. Unit window – the shared window.bexpUnitModal (viewer.js). */

// Own scope – viewer.js (loaded earlier) has global constants with the same names.
(function () {
    // Filters with a list of values narrowed to the units of the plan's current level: form field → row key.
    // features / exposure: the row value is a list. Matching: features = all chosen, exposure / completion = any chosen.
    const SCOPED_SELECTS = { type: 'type', building: 'building', level: 'level', rooms: 'rooms', features: 'features', exposure: 'exposure', completion: 'completion', status: 'status' }

    // Sorting: column → row value (text compared naturally, "A2" before "A10"; the rest numerically).
    // "Sort by" field value = "column-asc|desc" (the existing price/area/rooms unchanged).
    const SORT_KEYS = {
        title: function (r) { return r.title }, // what is visible in the column
        building: function (r) { return r.buildingName || null },
        level: function (r) { return r.level },
        type: function (r) { return r.typeLabel || null },
        rooms: function (r) { return r.rooms },
        area: function (r) { return r.area },
        completion: function (r) { return r.completionOrder }, // ready first, then by quarter
        price: function (r) { return r.price },
        promo: function (r) { return r.promo ? 1 : 0 }, // "Promotions first" (promo-desc); ties by price, lowest first
        status: function (r) { return r.statusOrder }
    }
    let urlOwner = null // the list that writes the filters to the URL (the first on the page)
    const collator = window.Intl && Intl.Collator ? new Intl.Collator(document.documentElement.lang || undefined, { numeric: true, sensitivity: 'base' }) : null

    class BexpUnitsList {
        constructor(root, cfg) {
            const data = JSON.parse(root.querySelector('.bexp-units__data').textContent)
            this.root = root
            this.cfg = cfg
            this.t = cfg.i18n
            this.rows = data.rows
            this.columns = data.columns
            this.titleHidden = !!data.titleHidden // "Unit" column off – the cell only for screen readers (its link opens the unit)
            
            // Container (hidden when empty) + element with the rows.
            this.layout = this.layout || 'table'
            this.views = {}
            const tableWrap = root.querySelector('.bexp-units__table-wrap') || root.querySelector('.bexp-units__table') // older overridden templates without a container
            
            if (tableWrap) {
                this.views.table = { box: tableWrap, body: tableWrap.querySelector('tbody') }
            }
            
            this.fields = data.fields || [] // fields enabled in Settings › Units list
            // List splitting: more = "Show more", pages = page numbers, none = all (perPage 0).
            this.pagination = data.pagination === 'pages' || data.pagination === 'none' ? data.pagination : 'more'
            this.perPage = data.perPage > 0 ? data.perPage : Infinity
            this.resetPaging()
            this.scope = null // null = all units of the list; linked: { level, units: {id: true} }
            this.hiddenCols = {}
            this.defaults = data.defaults || {} // e.g. { type: 'apartment' } – selected at start ("Clear filters" clears them too)
            this.wanted = {} // values chosen by the visitor in the filters narrowed to the plan level
            this.multi = {} // multiple-choice lists (floor, rooms): field name → { refresh }

            this.el = {
                form: root.querySelector('.bexp-units__filters'),
                count: root.querySelector('.bexp-units__count'),
                table: this.views[this.layout] ? this.views[this.layout].box : null, // the container
                tbody: this.views[this.layout] ? this.views[this.layout].body : null, // … and the element with the rows
                empty: root.querySelector('.bexp-units__empty'),
                more: root.querySelector('.bexp-units__more'),
                chips: root.querySelector('.bexp-units__chips'),
                pages: root.querySelector('.bexp-units__pages')
            }

            // Column labels (for data-label in the card view on phones) – from the table header.
            this.labels = data.labels || {}
            root.querySelectorAll('thead th').forEach(function (th, i) {
                this.labels[this.columns[i]] = th.textContent.trim()
            }, this)
            this.initSortHeaders()

            // Original filter options – the linked list rebuilds them for every level.
            this.options = {}
            Object.keys(SCOPED_SELECTS).forEach(function (name) {
                const select = this.el.form.elements[name]
                if (select) {
                    this.options[name] = Array.prototype.map.call(select.options, function (o) {
                        return { value: o.value, label: o.textContent }
                    })
                }
            }, this)

            // Link with the plan (the same block / shortcode with list="1").
            const viewerEl = root.dataset.viewer ? document.getElementById(root.dataset.viewer) : null
            this.viewer = viewerEl && viewerEl.bexpViewer ? viewerEl.bexpViewer : null
            const self = this
            const dialog = root.querySelector('.bexp-viewer__modal')
            this.modalProvider = this.viewer ? this.viewer.modalProvider : (dialog ? {
                dialog: dialog,
                cfg: cfg,
                knows: function (id) {
                    return cfg.displayMode !== 'page' && self.rows.some(function (r) {
                        return r.id === id || (r.owner && r.owner.id === id)
                    })
                },
                returnUrl: function () { return window.location.pathname + window.location.search }
            } : null)

            this.bind()
            this.initSliders()
            this.initMultiselects()
            this.el.form.hidden = false
            // Phone: "Filters" button folds the fields (the button is visible only on narrow screens – viewer.css).
            const toggle = this.el.form.querySelector('.bexp-units__filters-toggle')
            if (toggle) {
                toggle.addEventListener('click', function () {
                    const open = self.el.form.classList.toggle('is-open')
                    toggle.setAttribute('aria-expanded', open ? 'true' : 'false')
                })
            }
            this.root.querySelectorAll('.bexp-units__sortby').forEach(function (el) { el.hidden = false }) // without JS sorting / the switch do nothing
            this.initUrl()
            this.ready = true // from now on every change redraws the list and writes the filters to the URL
            if (this.viewer) {
                this.viewer.attachList(this) // ustawia zakres i rysuje wiersze
            } else {
                this.update()
            }
            if (this.modalProvider && !this.viewer && window.bexpUnitModal) {
                window.bexpUnitModal.register(this.modalProvider) // opens the window from #bexp-ID, if nobody did earlier
            }
        }

        bind() {
            const self = this
            let timer = null

            

            this.el.form.addEventListener('submit', function (e) {
                e.preventDefault()
            })
            const onChange = function (e) {
                // The visitor's choice (also "All") stays when moving between plan levels
                // (type, rooms, status; building and storey depend on the plan level – they are reset).
                if (SCOPED_SELECTS[e.target.name] && e.target.name !== 'level' && e.target.name !== 'building') {
                    self.wanted[e.target.name] = e.target.multiple ? selectedValues(e.target) : e.target.value
                }
                self.resetPaging()
                self.update()
            }
            this.el.form.addEventListener('change', onChange)
            // "Sort by" is above the table, outside the <form> (belongs to it via the form attribute) – the change does not reach the form.
            const sortBy = this.root.querySelector('.bexp-units__sortby')
            if (sortBy) {
                sortBy.addEventListener('change', onChange)
            }
            // Pola liczbowe – po chwili od ostatniego wpisanego znaku.
            this.el.form.addEventListener('input', function (e) {
                if (e.target.type !== 'number') {
                    return
                }
                clearTimeout(timer)
                timer = setTimeout(function () {
                    self.resetPaging()
                    self.update()
                }, 300)
            })
            // "Clear filters" – instead of a form reset (it would go back to the block's starting settings) clears all filters.
            this.el.form.addEventListener('reset', function (e) {
                e.preventDefault()
                self.clearAll()
            })

            // × on an active filter label – removes only that filter; focus on the next label or the first field.
            if (this.el.chips) {
                this.el.chips.addEventListener('click', function (e) {
                    const chip = e.target.closest('[data-clear]')
                    if (!chip) {
                        return
                    }
                    const index = Array.prototype.indexOf.call(self.el.chips.children, chip)
                    self.clearFilter(chip.dataset.clear)
                    const next = self.el.chips.children[index] || self.el.chips.children[index - 1]
                    const target = next || self.el.form.querySelector('select, input:not([type="hidden"])')
                    if (target) {
                        target.focus()
                    }
                })
            }

            // Page numbers: go to the page, then to the top of the list and focus the first unit of the page.
            if (this.el.pages) {
                this.el.pages.addEventListener('click', function (e) {
                    const btn = e.target.closest('[data-page]')
                    if (!btn || btn.disabled) {
                        return
                    }
                    self.page = parseInt(btn.dataset.page, 10) || 1
                    self.update()
                    const top = self.root.querySelector('.bexp-units__bar') || self.root
                    if (top.getBoundingClientRect().top < 0) {
                        const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches
                        top.scrollIntoView({ block: 'start', behavior: reduce ? 'auto' : 'smooth' })
                    }
                    const link = self.el.tbody.querySelector('.bexp-units__open')
                    if (link) {
                        link.focus({ preventScroll: true })
                    }
                })
            }

            this.el.more.addEventListener('click', function () {
                const first = self.shown
                self.shown += self.perPage
                self.update()
                // Focus on the first new row – the screen reader does not stay at the end of the list.
                const row = self.el.tbody.children[first]
                const link = row && row.querySelector('a')
                if (link) {
                    link.focus()
                }
            })

            

            // A click on the name or anywhere in the row = the same.
            const bodies = Object.keys(this.views).map(function (k) { return this.views[k].body }, this)
            const onRowClick = function (e) {
                // "Price history" icon – the window opens from viewer.js (initPriceHistory).
                if (e.button !== 0 || e.target.closest('.bexp-info, .bexp-units__history')) {
                    return
                }
                const row = e.target.closest('.bexp-units__row')
                const link = row && row.querySelector('.bexp-units__open')
                if (!link) {
                    return
                }
                const onLink = !!e.target.closest('.bexp-units__open')
                const modifier = e.ctrlKey || e.metaKey || e.shiftKey || e.altKey
                if (!onLink) {
                    // Selecting text in a row (e.g. copying the price) is not a click.
                    const selection = window.getSelection ? String(window.getSelection()) : ''
                    if (selection) {
                        return
                    }
                    if (modifier) {
                        window.open(link.href, '_blank', 'noopener') // jak Ctrl/Cmd+klik w link
                        return
                    }
                }
                if (modifier) {
                    return // a click on the link itself with a modifier – the browser opens a tab
                }
                if (!self.modalProvider || !window.bexpUnitModal || self.cfg.displayMode === 'page') {
                    if (!onLink) {
                        window.location.href = link.href
                    }
                    return
                }
                e.preventDefault()
                window.bexpUnitModal.open(parseInt(link.dataset.id, 10), true, self.modalProvider, link)
            }
            bodies.forEach(function (body) { body.addEventListener('click', onRowClick) })

            // Row under the cursor / with focus → highlight on the plan.
            if (this.viewer) {
                const rowHover = function (on) {
                    return function (e) {
                        const row = e.target.closest('.bexp-units__row')
                        if (row && (!e.relatedTarget || !row.contains(e.relatedTarget))) {
                            self.viewer.highlightUnit(parseInt(row.dataset.id, 10), on)
                        }
                    }
                }
                bodies.forEach(function (body) {
                    body.addEventListener('mouseover', rowHover(true))
                    body.addEventListener('mouseout', rowHover(false))
                    body.addEventListener('focusin', rowHover(true))
                    body.addEventListener('focusout', rowHover(false))
                })
            }
        }

        // ---------- Range sliders (area, price) ----------

        /**
         * .bexp-units__range--slider fields: a button (label "Any" or "40 – 70 m²") in the row with the select lists,
         * after a click a popup with the noUiSlider slider (MIT, assets/vendor/nouislider) and from – to fields.
         * The chosen range goes into the hidden xMin / xMax fields – empty when the handle is at the end (no limit).
         */
        initSliders() {
            const self = this
            this.sliders = []
            this.root.querySelectorAll('.bexp-units__range--slider').forEach(function (fs) {
                if (!window.noUiSlider) {
                    fs.hidden = true // the library did not load – no range filter
                    return
                }
                const el = fs.querySelector('.bexp-units__slider')
                const inputs = fs.querySelectorAll('input[type="hidden"]')
                const name = inputs[0].name.replace('Min', '') // area | price
                const min = Number(fs.dataset.min)
                const max = Number(fs.dataset.max)
                const step = Number(fs.dataset.step) || 1
                // Default range from the block / shortcode settings (data-default="from,to") – slider start and the state after "Clear filters".
                const def = fs.dataset.default ? fs.dataset.default.split(',').map(Number) : null
                // Range snapped to the slider step (e.g. price every 1000) – the filter field = what the slider shows.
                const snap = function (v) { return Math.min(max, Math.max(min, min + Math.round((v - min) / step) * step)) }
                const start = def ? [snap(def[0]), snap(def[1])] : [min, max]
                const pop = createRangePopover(fs, self.t, function (lo, hi) {
                    // Typed into the from – to fields: snapped to the step and range, set on the slider and right away as the filter.
                    let a = isNaN(lo) ? min : snap(lo)
                    let b = isNaN(hi) ? max : snap(hi)
                    if (a > b) {
                        const tmp = a
                        a = b
                        b = tmp
                    }
                    el.noUiSlider.set([a, b])
                    apply([a, b])
                })
                inputs[0].value = start[0] > min ? start[0] : ''
                inputs[1].value = start[1] < max ? start[1] : ''
                inputs[0].dataset.start = inputs[0].value
                inputs[1].dataset.start = inputs[1].value
                window.noUiSlider.create(el, {
                    start: start,
                    connect: true,
                    step: step,
                    margin: step, // handles do not overlap
                    range: { min: min, max: max },
                    handleAttributes: [{ 'aria-label': self.t[name + 'From'] || '' }, { 'aria-label': self.t[name + 'To'] || '' }],
                    format: {
                        to: function (v) { return Math.round(v) },
                        from: function (v) { return Number(v) }
                    }
                })
                el.noUiSlider.on('update', function (values) {
                    self.renderRange(fs, values)
                    pop.setInputs(values)
                })
                // After releasing a handle / a key – filter (without recalculating the list at every pixel).
                const apply = function (values) {
                    const lo = Number(values[0])
                    const hi = Number(values[1])
                    inputs[0].value = lo > min ? lo : ''
                    inputs[1].value = hi < max ? hi : ''
                    self.resetPaging()
                    self.update()
                }
                el.noUiSlider.on('change', apply)
                self.sliders.push(el)
            })
        }

        // ---------- Multiple-choice lists (floor, rooms) ----------

        /** Every <select multiple> in the filters gets a dropdown list with checkboxes (the native field stays hidden). */
        initMultiselects() {
            const self = this
            this.el.form.querySelectorAll('select[multiple]').forEach(function (select) {
                self.multi[select.name] = createMultiSelect(select, self.t.allValues || '')
            }) // "Clear filters" refreshes the lists in clearAll()
        }

        // ---------- Aktywne filtry jako etykiety z × ----------

        /** Labels of active filters below the fields ("Type: Apartment ×"); sorting is not a filter – no label. */
        renderChips() {
            const box = this.el.chips
            if (!box) {
                return
            }
            const self = this
            const f = this.el.form.elements
            const v = this.values()
            const chips = []
            const labelOf = function (el) {
                const field = el.closest('.bexp-units__field, .bexp-units__check')
                const label = field && field.querySelector(':scope > span, :scope > legend')
                return label ? label.textContent.trim() : ''
            }
            Object.keys(SCOPED_SELECTS).forEach(function (name) {
                const el = f[name]
                if (el && el.multiple) {
                    if (v[name].length) {
                        chips.push({ key: name, text: labelOf(el) + ': ' + Array.prototype.map.call(el.selectedOptions, function (o) { return o.text }).join(', ') })
                    }
                    return
                }
                if (el && v[name] !== '' && el.selectedIndex >= 0) {
                    chips.push({ key: name, text: labelOf(el) + ': ' + el.options[el.selectedIndex].text })
                }
            })
            this.sliders.forEach(function (slider) {
                const fs = slider.closest('fieldset')
                const inputs = fs.querySelectorAll('input[type="hidden"]')
                if (!fs.closest('[hidden]') && (inputs[0].value !== '' || inputs[1].value !== '')) {
                    chips.push({ key: inputs[0].name.replace('Min', ''), text: labelOf(inputs[0]) + ': ' + self.rangeText(fs, slider.noUiSlider.get(true)) })
                }
            })
            if (v.promo) {
                chips.push({ key: 'promo', text: labelOf(f.promo) })
            }
            
            box.hidden = !chips.length
            // "Clear filters" – when anything narrows the list, also filters set in the block at start.
            const reset = this.el.form.querySelector('.bexp-units__reset')
            if (reset) {
                reset.hidden = !this.filterActive()
            }
            // The whole row only when there is something to show in it (no empty bar below the fields).
            const active = this.el.form.querySelector('.bexp-units__active')
            if (active) {
                active.hidden = box.hidden && (!reset || reset.hidden) && (!this.el.copy || this.el.copy.hidden)
            }
            box.innerHTML = chips.map(function (c) {
                return '<button type="button" class="bexp-units__chip" data-clear="' + esc(c.key) + '" aria-label="' + esc((self.t.removeFilter || '%s').replace('%s', c.text)) + '">' +
                    '<span>' + esc(c.text) + '</span><span class="bexp-units__chip-x" aria-hidden="true">×</span></button>'
            }).join('')
        }

        /**
         * "Clear filters": all select lists to "All", ranges full, checkboxes unticked – also those
         * set in the block at start. Sorting stays (it is not a filter). The "All" choice also stays after moving
         * to another plan level (the block's default type does not come back).
         */
        clearAll() {
            const f = this.el.form.elements
            Array.prototype.forEach.call(f, function (el) {
                if (!el.name || el.name === 'sort') {
                    return
                }
                if (el.tagName === 'SELECT' && el.multiple) {
                    Array.prototype.forEach.call(el.options, function (o) { o.selected = false })
                } else if (el.tagName === 'SELECT' || el.type === 'number') {
                    el.value = ''
                } else if (el.type === 'checkbox') {
                    el.checked = false
                }
            })
            this.wanted = {}
            Object.keys(SCOPED_SELECTS).forEach(function (name) {
                if (f[name]) {
                    this.wanted[name] = f[name].multiple ? [] : ''
                }
            }, this)
            this.sliders.forEach(function (slider) {
                const fs = slider.closest('fieldset')
                slider.noUiSlider.set([Number(fs.dataset.min), Number(fs.dataset.max)])
                fs.querySelectorAll('input[type="hidden"]').forEach(function (input) { input.value = '' })
                this.renderRange(fs, slider.noUiSlider.get(true))
            }, this)
            Object.keys(this.multi).forEach(function (name) { this.multi[name].refresh() }, this)
            this.resetPaging()
            this.update()
        }

        /** Removes one filter (click on the label's ×): select list → "All", slider → full range, tick box → unticked. */
        clearFilter(key) {
            const f = this.el.form.elements
            if ( key === 'promo' || (f[key] && f[key].tagName === 'SELECT')) {
                const el = f[key]
                if (el.type === 'checkbox') {
                    el.checked = false
                } else if (el.multiple) {
                    Array.prototype.forEach.call(el.options, function (o) { o.selected = false })
                } else {
                    el.value = ''
                }
                el.dispatchEvent(new Event('change', { bubbles: true })) // the same handler as for a manual change
                return
            }
            this.sliders.forEach(function (slider) {
                const fs = slider.closest('fieldset')
                const inputs = fs.querySelectorAll('input[type="hidden"]')
                if (inputs[0].name === key + 'Min') {
                    slider.noUiSlider.set([Number(fs.dataset.min), Number(fs.dataset.max)])
                    inputs[0].value = ''
                    inputs[1].value = ''
                }
            })
            this.resetPaging()
            this.update()
        }

        /** Range button label: "Any" for the full range, otherwise "45 – 76 m²". */
        renderRange(fs, values) {
            const full = Number(values[0]) <= Number(fs.dataset.min) && Number(values[1]) >= Number(fs.dataset.max)
            const text = full ? (this.t.anyRange || this.rangeText(fs, values)) : this.rangeText(fs, values)
            fs.querySelector('.bexp-units__range-value').textContent = text
            const wrap = fs.querySelector('.bexp-range')
            if (wrap) {
                wrap.classList.toggle('has-value', !full)
                const legend = fs.querySelector('legend')
                wrap.querySelector('.bexp-ms__button').setAttribute('aria-label', (legend ? legend.textContent + ': ' : '') + text)
            }
        }

        /** "45 – 76 m²", "500 000 – 799 000 PLN" (thousands separator from the settings / plugin language – like prices from PHP). */
        rangeText(fs, values) {
            const sep = (this.cfg.number && this.cfg.number.thousands !== undefined) ? this.cfg.number.thousands : '\u00a0'
            const fmt = function (v) {
                return String(Math.round(Number(v))).replace(/\B(?=(\d{3})+(?!\d))/g, sep)
            }
            return fmt(values[0]) + ' – ' + fmt(values[1]) + ' ' + (fs.dataset.unit || '')
        }

        // ---------- Sortowanie po kolumnach ----------

        /** Sortable column headers → buttons (without JS plain text stays). */
        initSortHeaders() {
            const self = this
            this.root.querySelectorAll('thead th').forEach(function (th, i) {
                const col = self.columns[i]
                if (!SORT_KEYS[col]) {
                    return
                }
                th.dataset.sort = col
                th.innerHTML = '<button type="button" class="bexp-units__sort">' + esc(self.labels[col]) +
                    '<span class="bexp-units__sort-icon" aria-hidden="true"></span></button>'
            })

            // Click: ascending ↔ descending (no sorting by location – decision 2026-12-01).
            const thead = this.root.querySelector('thead')
            if (!thead) {
                return // no column headers – sorting only with the "Sort by" field
            }
            thead.addEventListener('click', function (e) {
                const btn = e.target.closest('.bexp-units__sort')
                if (!btn) {
                    return
                }
                const col = btn.closest('th').dataset.sort
                const current = self.values().sort
                const next = current === col + '-asc' ? col + '-desc' : col + '-asc'
                self.setSort(next)
                self.resetPaging()
                self.update()
            })
        }

        /** Sets the "Sort by" field value; adds a missing option (e.g. "Unit: ascending"). */
        setSort(value) {
            const select = this.el.form.elements.sort
            if (select && select.tagName !== 'SELECT') {
                select.value = value // "Sort by" field disabled in the settings – hidden field
                return
            }
            if (!select) {
                return
            }
            if (value && !Array.prototype.some.call(select.options, function (o) { return o.value === value })) {
                const parts = value.split('-')
                const option = document.createElement('option')
                option.value = value
                option.textContent = (parts[1] === 'desc' ? this.t.sortDesc : this.t.sortAsc).replace('%s', this.labels[parts[0]] || parts[0])
                select.appendChild(option)
            }
            select.value = value
        }

        /** Header state: aria-sort and an arrow at the active column. */
        syncSortHeaders(sort) {
            const parts = sort ? sort.split('-') : []
            this.root.querySelectorAll('thead th[data-sort]').forEach(function (th) {
                const active = th.dataset.sort === parts[0]
                if (active) {
                    th.setAttribute('aria-sort', parts[1] === 'desc' ? 'descending' : 'ascending')
                } else {
                    th.removeAttribute('aria-sort')
                }
                th.classList.toggle('is-sorted', active)
            })
        }

        // ---------- Link with the plan ----------

        /** New plan level: units only from it, filters and columns adjusted to the level. */
        setScope(scope) {
            this.scope = scope
            this.root.dataset.level = scope.level
            // The building is visible from the plan navigation – column only at the estate level; storey – down to the building level.
            this.hiddenCols = {
                building: scope.level === 'building' || scope.level === 'floor',
                level: scope.level === 'floor'
            }
            this.root.querySelectorAll('thead th').forEach(function (th, i) {
                th.hidden = !!this.hiddenCols[this.columns[i]]
            }, this)
            // Many visible columns (9+): denser table – same rule as templates/units-list.php.
            const table = this.root.querySelector('.bexp-units__table')
            if (table) {
                table.classList.toggle('is-dense', this.columns.filter(function (c) { return !this.hiddenCols[c] }, this).length >= 9)
            }

            const rows = this.rows.filter(function (r) { return scope.units[r.id] })
            Object.keys(this.options).forEach(function (name) {
                // Building – only at the estate level, storey – only at the building level (lower down the plan chooses).
                const allowed = (name !== 'level' || scope.level === 'building') && (name !== 'building' || scope.level === 'estate')
                this.rebuildSelect(name, allowed ? rows : [])
            }, this)

            this.resetPaging()
            this.update()
        }

        /** Filter options only with values present in the level's units; fewer than 2 – field hidden and reset. */
        rebuildSelect(name, rows) {
            const select = this.el.form.elements[name]
            const key = SCOPED_SELECTS[name]
            const def = String(this.defaults[name] || '') // default value from the block settings (e.g. type "Apartment")
            const present = {}
            rows.forEach(function (r) {
                ;(Array.isArray(r[key]) ? r[key] : [r[key]]).forEach(function (value) {
                    if (value !== null && value !== undefined) {
                        present[String(value)] = true
                    }
                })
            })
            const options = this.options[name].filter(function (o) { return o.value === '' || present[o.value] })
            const wanted = Object.prototype.hasOwnProperty.call(this.wanted, name) ? this.wanted[name] : def
            select.innerHTML = options.map(function (o) {
                return '<option value="' + esc(o.value) + '"' + (o.value !== '' && o.value === def ? ' selected' : '') + '>' + esc(o.label) + '</option>'
            }).join('')
            if (select.multiple) {
                // Multiple choice: values present at this level stay selected; field hidden when there are no options.
                const keep = Array.isArray(wanted) ? wanted : []
                Array.prototype.forEach.call(select.options, function (o) { o.selected = keep.indexOf(o.value) !== -1 })
                select.closest('.bexp-units__field').hidden = options.length < 1
                if (this.multi[name]) {
                    this.multi[name].refresh()
                }
                return
            }
            select.value = present[wanted] ? wanted : '' // not at this level (e.g. a storey with garages) – "All"
            select.closest('.bexp-units__field').hidden = options.length < 2 // only "All" – nothing to choose from
        }

        /** Row highlighting (outline under the cursor on the plan). */
        mark(ids, on) {
            const tbody = this.el.tbody
            ids.forEach(function (id) {
                const row = tbody.querySelector('.bexp-units__row[data-id="' + parseInt(id, 10) + '"]')
                if (row) {
                    row.classList.toggle('is-hover', on)
                }
            })
        }

        // ---------- Filtry ----------

        values() {
            const f = this.el.form.elements
            const val = function (name) {
                return f[name] && !f[name].closest('[hidden]') ? f[name].value : ''
            }
            const multi = function (name) {
                return f[name] && !f[name].closest('[hidden]') ? selectedValues(f[name]) : []
            }
            const num = function (name) {
                const v = parseFloat(val(name))
                return isNaN(v) ? null : v
            }
            return {
                type: val('type'),
                building: val('building'),
                level: multi('level'), // multiple choice – array of values (empty = all)
                rooms: multi('rooms'),
                features: multi('features'),
                exposure: multi('exposure'),
                completion: multi('completion'),
                areaMin: num('areaMin'),
                areaMax: num('areaMax'),
                priceMin: num('priceMin'),
                priceMax: num('priceMax'),
                status: val('status'),
                available: !!(f.available && f.available.checked), // dawny checkbox (nadpisane szablony w motywach)
                
                promo: !!(f.promo && f.promo.checked), // "Only promotions"
                sort: val('sort')
            }
        }

        /** Whether the visitor (or the block's default settings) narrows the list – sorting alone does not count. */
        filterActive() {
            const v = this.values()
            return !!(v.type || v.building || v.level.length || v.rooms.length || v.features.length || v.exposure.length || v.completion.length || v.status || v.available ||  v.promo ||
                v.areaMin !== null || v.areaMax !== null || v.priceMin !== null || v.priceMax !== null)
        }

        /** Rows after the filters (sorted); ignoreScope = without narrowing to the plan level, without sorting (for highlights on the plan). */
        filtered(ignoreScope) {
            const v = this.values()
            
            const scope = ignoreScope ? null : this.scope
            const rows = this.rows.filter(function (r) {
                if (scope && !scope.units[r.id]) return false
                if (v.type && r.type !== v.type) return false
                if (v.building && String(r.building) !== v.building) return false
                if (v.level.length && v.level.indexOf(String(r.level)) === -1) return false
                if (v.rooms.length && v.rooms.indexOf(String(r.rooms)) === -1) return false
                if (v.features.length && !v.features.every(function (x) { return (r.features || []).indexOf(x) !== -1 })) return false
                if (v.exposure.length && !(r.exposure || []).some(function (x) { return v.exposure.indexOf(x) !== -1 })) return false
                if (v.completion.length && v.completion.indexOf(String(r.completion)) === -1) return false
                if (v.status && r.status !== v.status) return false
                if (v.available && !r.available) return false
                
                if (v.promo && !r.promo) return false
                // Area / price range: a unit without a value drops out only when the range is set.
                if (v.areaMin !== null && !(r.area >= v.areaMin)) return false
                if (v.areaMax !== null && !(r.area !== null && r.area <= v.areaMax)) return false
                if (v.priceMin !== null && !(r.price >= v.priceMin)) return false
                if (v.priceMax !== null && !(r.price !== null && r.price <= v.priceMax)) return false
                return true
            })

            const parts = v.sort && !ignoreScope ? v.sort.split('-') : []
            const get = SORT_KEYS[parts[0]]
            if (get) {
                const dir = parts[1] === 'desc' ? -1 : 1
                // "Promotions first": promotions on top, then each group by price (lowest first).
                const then = parts[0] === 'promo' ? SORT_KEYS.price : null
                // Stable sorting (ties in location order); units without a value (e.g. hidden price) always at the end.
                rows.sort(function (a, b) {
                    const first = compare(a, b)
                    if (first || !then) return first
                    const x = then(a)
                    const y = then(b)
                    if ((x === null || x === undefined) && (y === null || y === undefined)) return 0
                    if (x === null || x === undefined) return 1
                    if (y === null || y === undefined) return -1
                    return x - y
                })
                function compare(a, b) {
                    const x = get(a)
                    const y = get(b)
                    const nx = x === null || x === undefined
                    const ny = y === null || y === undefined
                    if (nx && ny) return 0
                    if (nx) return 1
                    if (ny) return -1
                    if (typeof x === 'string' || typeof y === 'string') {
                        return (collator ? collator.compare(String(x), String(y)) : String(x).localeCompare(String(y))) * dir
                    }
                    return (x - y) * dir
                }
            }
            return rows
        }

        /**
         * Number of columns of the filter row = number of visible fields (changes when moving around the plan):
         * --bexp-cols (wide – one row), --bexp-cols-mid (medium: up to 4 fields one row, more – two equal rows, e.g. 3 + 3). viewer.css.
         * Many fields (wide: more than 7, medium: more than 8) – rows of equal length, so no field gets too narrow.
         */
        layoutFields() {
            const grid = this.root.querySelector('.bexp-units__selects')
            if (!grid) {
                return
            }
            const n = grid.querySelectorAll(':scope > .bexp-units__field:not([hidden])').length || 1
            grid.style.setProperty('--bexp-cols', n <= 7 ? n : Math.ceil(n / 2))
            grid.style.setProperty('--bexp-cols-mid', n <= 4 ? n : (n <= 8 ? Math.ceil(n / 2) : Math.ceil(n / 3)))
        }

        
        /** Back to the start of the list (change of filters, sorting, plan level). */
        resetPaging() {
            this.shown = this.perPage
            this.page = 1
        }

        /**
         * Page numbers: ‹ 1 … 4 5 6 … 12 › (current ± 1, first and last always). One page – nothing.
         */
        renderPages(total) {
            const nav = this.el.pages
            if (!nav) {
                return
            }
            const pages = Math.max(1, Math.ceil(total / this.perPage))
            nav.hidden = pages <= 1
            if (pages <= 1) {
                nav.innerHTML = ''
                return
            }
            const page = this.page
            const t = this.t
            const list = []
            for (let p = 1; p <= pages; p++) {
                if (p === 1 || p === pages || Math.abs(p - page) <= 1 || (pages <= 7)) {
                    list.push(p)
                } else if (list[list.length - 1] !== '…') {
                    list.push('…')
                }
            }
            const arrow = function (to, label, text, off) {
                return '<button type="button" class="bexp-units__page is-arrow" data-page="' + to + '" aria-label="' + esc(label) + '"' + (off ? ' disabled' : '') + '>' + text + '</button>'
            }
            nav.innerHTML = arrow(page - 1, t.prevPage || '', '‹', page === 1) +
                list.map(function (p) {
                    if (p === '…') {
                        return '<span class="bexp-units__page-gap" aria-hidden="true">…</span>'
                    }
                    return '<button type="button" class="bexp-units__page" data-page="' + p + '"' +
                        (p === page ? ' aria-current="page"' : '') + ' aria-label="' + esc((t.page || '%d').replace('%d', p)) + '">' + p + '</button>'
                }).join('') +
                arrow(page + 1, t.nextPage || '', '›', page === pages)
        }

        update() {
            this.layoutFields()
            const rows = this.filtered()
            let visible
            if (this.pagination === 'pages') {
                // Page out of range (e.g. after a filter hiding units) – the last existing one.
                this.page = Math.min(this.page, Math.max(1, Math.ceil(rows.length / this.perPage)))
                visible = rows.slice((this.page - 1) * this.perPage, this.page * this.perPage)
            } else {
                visible = rows.slice(0, this.shown)
            }
            this.renderChips()

            // List below the plan: active filters narrow the plan too – outlines without matching units are dimmed.
            if (this.viewer) {
                let match = null
                if (this.filterActive()) {
                    match = {}
                    this.filtered(true).forEach(function (r) { match[r.id] = true })
                }
                this.viewer.setMatch(match)
            }

            let html = this.rowHtml
            
            this.el.tbody.innerHTML = visible.map(html, this).join('')
            this.el.count.textContent = this.t.count.replace('%d', rows.length)
            this.el.table.hidden = rows.length === 0
            this.el.empty.hidden = rows.length !== 0
            
            this.el.more.hidden = this.pagination !== 'more' || rows.length <= this.shown
            this.renderPages(rows.length)
            this.syncSortHeaders(this.values().sort)
            this.writeUrl()
        }

        // ---------- Filtry w adresie strony ----------

        /**
         * Filters, sorting and view in the URL parameters (?bexp_rooms=2,3&bexp_price=-600000&bexp_sort=price-asc),
         * so a link to the filtered list can be sent to a client. Only differences from the block's starting state
         * are saved – "all" = filter removed, although the block sets it at start. Prefix = Advanced › URLs.
         * Only the first list on the page handles the URL (two lists would overwrite each other's parameters).
         * List below the plan: without building and storey – those are chosen on the plan (#bexp-ID).
         */
        initUrl() {
            this.urlSync = !urlOwner && !!(window.history && window.history.replaceState && window.URLSearchParams)
            if (!this.urlSync) {
                return
            }
            urlOwner = this
            this.urlPrefix = (this.cfg.hash || 'bexp') + '_'
            const f = this.el.form.elements
            this.start = { sort: f.sort ? f.sort.value : '', ranges: {} }
            
            this.urlFields().forEach(function (name) {
                this.start[name] = f[name].multiple ? selectedValues(f[name]) : f[name].value // stan z HTML = ustawienia bloku
            }, this)
            this.sliders.forEach(function (slider) {
                const inputs = slider.closest('fieldset').querySelectorAll('input[type="hidden"]')
                this.start.ranges[inputs[0].name.replace('Min', '')] = [inputs[0].dataset.start || '', inputs[1].dataset.start || '']
            }, this)
            this.applyUrl(new URLSearchParams(window.location.search))
            this.initCopyLink()
        }

        /** Select lists saved in the URL (list below the plan – without building and storey). */
        urlFields() {
            const f = this.el.form.elements
            return Object.keys(SCOPED_SELECTS).filter(function (name) {
                return f[name] && f[name].tagName === 'SELECT' && !(this.viewer && (name === 'building' || name === 'level'))
            }, this)
        }

        /** Current select list value for the URL: the visitor's choice (stays between plan levels) or the field. */
        urlValue(name) {
            const el = this.el.form.elements[name]
            if (Object.prototype.hasOwnProperty.call(this.wanted, name)) {
                const w = this.wanted[name]
                return el.multiple ? (Array.isArray(w) ? w.map(String) : []) : String(w)
            }
            if (el.closest('[hidden]')) {
                return this.start[name] // field hidden at this plan level, the visitor did not touch it – no change
            }
            return el.multiple ? selectedValues(el) : el.value
        }

        /** URL parameters for the current state: { name: value } – only differences from the start. */
        urlParams() {
            const out = {}
            const p = this.urlPrefix
            this.urlFields().forEach(function (name) {
                const v = this.urlValue(name)
                const s = this.start[name]
                if (Array.isArray(v)) {
                    if (v.slice().sort().join(',') !== s.slice().sort().join(',')) {
                        out[p + name] = v.length ? v.join(',') : 'all'
                    }
                } else if (v !== s) {
                    out[p + name] = v !== '' ? v : 'all'
                }
            }, this)
            this.sliders.forEach(function (slider) {
                const fs = slider.closest('fieldset')
                const inputs = fs.querySelectorAll('input[type="hidden"]')
                const name = inputs[0].name.replace('Min', '')
                const s = this.start.ranges[name]
                if (fs.closest('[hidden]') || (inputs[0].value === s[0] && inputs[1].value === s[1])) {
                    return
                }
                out[p + name] = inputs[0].value === '' && inputs[1].value === '' ? 'all' : inputs[0].value + '-' + inputs[1].value
            }, this)
            if (this.el.form.elements.promo && this.el.form.elements.promo.checked) {
                out[p + 'promo'] = '1' // "Only promotions"
            }
            const sort = this.el.form.elements.sort ? this.el.form.elements.sort.value : ''
            if (sort && sort !== this.start.sort) {
                out[p + 'sort'] = sort
            }
            
            return out
        }

        /** Stan z adresu → pola formularza, suwaki, sortowanie, widok (przed pierwszym rysowaniem listy). */
        applyUrl(params) {
            const p = this.urlPrefix
            const f = this.el.form.elements
            this.urlFields().forEach(function (name) {
                if (!params.has(p + name)) {
                    return
                }
                const raw = params.get(p + name)
                const el = f[name]
                if (el.multiple) {
                    const list = raw === 'all' ? [] : raw.split(',').filter(Boolean)
                    Array.prototype.forEach.call(el.options, function (o) { o.selected = list.indexOf(o.value) !== -1 })
                    this.wanted[name] = list
                    if (this.multi[name]) {
                        this.multi[name].refresh()
                    }
                    return
                }
                const value = raw === 'all' ? '' : raw
                if (value !== '' && !Array.prototype.some.call(el.options, function (o) { return o.value === value })) {
                    return // the value is not on the list (e.g. units of this type disappeared) – the starting state stays
                }
                el.value = value
                if (name !== 'building' && name !== 'level') {
                    this.wanted[name] = value
                }
            }, this)
            this.sliders.forEach(function (slider) {
                const fs = slider.closest('fieldset')
                const inputs = fs.querySelectorAll('input[type="hidden"]')
                const raw = params.get(p + inputs[0].name.replace('Min', ''))
                const m = raw === 'all' ? ['', '', ''] : /^(\d*)-(\d*)$/.exec(raw || '')
                if (!m) {
                    return
                }
                const min = Number(fs.dataset.min)
                const max = Number(fs.dataset.max)
                let lo = m[1] === '' ? min : Math.min(max, Math.max(min, Number(m[1])))
                let hi = m[2] === '' ? max : Math.min(max, Math.max(min, Number(m[2])))
                if (lo > hi) {
                    const tmp = lo
                    lo = hi
                    hi = tmp
                }
                slider.noUiSlider.set([lo, hi])
                const values = slider.noUiSlider.get(true) // snapped to the slider step
                inputs[0].value = Number(values[0]) > min ? Math.round(values[0]) : ''
                inputs[1].value = Number(values[1]) < max ? Math.round(values[1]) : ''
                this.renderRange(fs, values)
            }, this)
            if (f.promo && params.get(p + 'promo') === '1') {
                f.promo.checked = true
            }
            const sort = params.get(p + 'sort')
            const parts = sort ? /^([a-z]+)-(asc|desc)$/.exec(sort) : null
            if (parts && SORT_KEYS[parts[1]]) {
                this.setSort(sort)
            }
            
        }

        /** Writing the state to the URL without a new history entry (Back does not step through every filter click). */
        writeUrl() {
            if (!this.urlSync || !this.ready) {
                return
            }
            const url = new URL(window.location.href)
            const p = this.urlPrefix
            // Only the list's own keys: the admin preview (bexp_preview, bexp_plan[…]) shares the prefix – removing them
            // made the Appearance preview reload in a loop.
            Array.from(url.searchParams.keys()).forEach(function (key) {
                const name = key.slice(p.length)
                if (key.indexOf(p) === 0 && /^[a-z0-9_-]+$/.test(name) && name !== 'preview') {
                    url.searchParams.delete(key)
                }
            })
            const params = this.urlParams()
            Object.keys(params).forEach(function (key) { url.searchParams.set(key, params[key]) })
            const next = url.pathname + url.search.replace(/%2C/gi, ',') + url.hash
            if (next !== window.location.pathname + window.location.search + window.location.hash) {
                window.history.replaceState(window.history.state, '', next)
            }
            this.shareable = Object.keys(params).length > 0
            this.renderCopyLink()
        }

        /** "Copy link" next to "Clear filters" – page URL with the current filters (created in JS, works in overridden templates too). */
        initCopyLink() {
            const active = this.root.querySelector('.bexp-units__active')
            if (!active || !this.t.copyLink || !this.cfg.copyLink) {
                return
            }
            const btn = document.createElement('button')
            btn.type = 'button'
            btn.className = 'bexp-units__copy'
            btn.hidden = true
            btn.textContent = this.t.copyLink
            const reset = active.querySelector('.bexp-units__reset')
            active.insertBefore(btn, reset)
            const self = this
            let timer = null
            btn.addEventListener('click', function () {
                const done = function (ok) {
                    btn.textContent = ok ? self.t.linkCopied : self.t.copyLink
                    if (!ok) {
                        window.prompt(self.t.copyLink, window.location.href) // no clipboard access – URL to copy manually
                    }
                    clearTimeout(timer)
                    timer = setTimeout(function () { btn.textContent = self.t.copyLink }, 2500)
                }
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(window.location.href).then(function () { done(true) }, function () { done(false) })
                } else {
                    done(false)
                }
            })
            this.el.copy = btn
        }

        /** Button visible when the URL differs from the starting one (there is something to send). */
        renderCopyLink() {
            if (!this.el.copy) {
                return
            }
            this.el.copy.hidden = !this.shareable
            const active = this.el.form.querySelector('.bexp-units__active')
            const reset = this.el.form.querySelector('.bexp-units__reset')
            if (active) {
                active.hidden = (!this.el.chips || this.el.chips.hidden) && (!reset || reset.hidden) && this.el.copy.hidden
            }
        }

        
        // (i) with the lowest price in 30 days (before the reduction / in the last 30 days – lowestReduced) – same markup as Templates::info().
        lowestHtml(r) {
            if (!r.priceLowestText) {
                return ''
            }
            const text = esc((r.lowestReduced || !this.t.lowestRecent ? this.t.lowest : this.t.lowestRecent).replace('%s', r.priceLowestText))
            return '<span class="bexp-info"><button type="button" class="bexp-info__btn" aria-label="' + text + '">' +
                '<svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true" focusable="false"><circle cx="10" cy="10" r="8.25" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M10 9v5.2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="10" cy="6.2" r="1.1" fill="currentColor"/></svg>' +
                '</button><span class="bexp-info__pop" popover="manual" aria-hidden="true">' + text + '</span></span>'
        }

        // "Price history" button – same markup as Templates::history_button() (opened by viewer.js initPriceHistory()).
        historyHtml(r) {
            if (!r.history) {
                return ''
            }
            const label = esc(this.t.history.replace('%s', r.title))
            return '<button type="button" class="bexp-units__history" data-bexp-history="' + r.id + '" data-title="' + esc(r.title) + '" aria-label="' + label + '" title="' + label + '">' +
                '<svg viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><path d="M3 3v14h14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M6 13l3.2-3.6 2.6 2.2L16 6.5" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>' +
                '</button>'
        }

        rowHtml(r) {
            const self = this
            const cells = {
                
                title: (r.clickable
                    ? '<a class="bexp-units__open" href="' + esc(r.url) + '" data-id="' + r.id + '">' + esc(r.title) + '</a>'
                    : '<span class="bexp-units__name">' + esc(r.title) + '</span>') +
                (r.promo ? ' <span class="bexp-units__promo">' + esc(r.promo) + '</span>' : '') +
                (r.owner ? '<small class="bexp-units__owner">' + esc(this.t.belongsTo.replace('%s', r.owner.title)) + '</small>' : ''),
                building: esc(r.buildingName || '—'),
                level: esc(r.levelLabel || '—'),
                type: esc(r.typeLabel),
                rooms: r.rooms !== null ? r.rooms : '—',
                area: esc(r.areaText || '—'),
                completion: esc(r.completionText || '—'),
                price: (r.priceOldText ? '<s class="bexp-units__old">' + esc(r.priceOldText) + '</s>' : '') + '<span class="bexp-units__price-now">' + esc(r.priceText || '—') + this.lowestHtml(r) + '</span>' + (r.priceM2Text ? '<small class="bexp-units__m2">' + esc(r.priceM2Text) + '/m²</small>' : ''),
                history: this.historyHtml(r) || '—',
                status: '<span class="bexp-units__status"><span class="bexp-viewer__dot" style="background:' + esc(r.statusColor) + '"></span>' + esc(r.statusLabel) + '</span>'
            }

            return '<tr class="bexp-units__row is-status-' + esc(r.status) + (r.clickable ? ' is-clickable' : '') + (r.promo ? ' is-promo' : '') + '" data-id="' + r.id + '">' +
                this.columns.map(function (col) {
                    if (self.hiddenCols[col]) {
                        return ''
                    }
                    
                    // Column class on the cell (e.g. bexp-units__col-level) – column styles, e.g. no wrapping of building / storey.
                    return '<td class="bexp-units__col-' + col + (col === 'title' && self.titleHidden ? ' bexp-units__sr-cell' : '') + '" data-label="' + esc(self.labels[col]) + '">' + cells[col] + '</td>'
                }).join('') +
                '</tr>'
        }
    }

    /** Values selected in a <select multiple>. */
    function selectedValues(select) {
        return Array.prototype.map.call(select.selectedOptions, function (o) { return o.value })
    }

    /**
     * Range as a button in the filter row + a popup with a slider and from – to fields (the same look as a select list).
     * Button label = <output class="bexp-units__range-value"> (moved into the button), slider moved into the popup.
     * onInput(lo, hi) – typed values (Enter / field change). Closing: Esc, click / tap outside, focus leaving.
     */
    function createRangePopover(fs, t, onInput) {
        const output = fs.querySelector('.bexp-units__range-value')
        const box = fs.querySelector('.bexp-units__slider-box')
        const unit = fs.dataset.unit || ''
        const wrap = document.createElement('div')
        wrap.className = 'bexp-ms bexp-range'
        wrap.innerHTML =
            '<button type="button" class="bexp-ms__button" aria-expanded="false"></button>' +
            '<div class="bexp-ms__panel bexp-range__panel" role="group" hidden>' +
                '<div class="bexp-range__inputs">' +
                    '<label><span>' + esc(t.rangeFrom || 'from') + '</span><input type="number" inputmode="numeric" class="bexp-range__from" min="' + esc(fs.dataset.min) + '" max="' + esc(fs.dataset.max) + '" step="' + esc(fs.dataset.step || 1) + '"></label>' +
                    '<span class="bexp-range__dash" aria-hidden="true">–</span>' +
                    '<label><span>' + esc(t.rangeTo || 'to') + '</span><input type="number" inputmode="numeric" class="bexp-range__to" min="' + esc(fs.dataset.min) + '" max="' + esc(fs.dataset.max) + '" step="' + esc(fs.dataset.step || 1) + '"></label>' +
                    '<span class="bexp-range__unit">' + esc(unit) + '</span>' +
                '</div>' +
            '</div>'
        const legend = fs.querySelector('legend')
        legend.insertAdjacentElement('afterend', wrap)
        const button = wrap.querySelector('.bexp-ms__button')
        const panel = wrap.querySelector('.bexp-range__panel')
        const from = panel.querySelector('.bexp-range__from')
        const to = panel.querySelector('.bexp-range__to')
        output.classList.add('bexp-ms__text')
        button.appendChild(output)
        panel.insertBefore(box, panel.firstChild)

        const open = function (on) {
            panel.hidden = !on
            button.setAttribute('aria-expanded', on ? 'true' : 'false')
            wrap.classList.toggle('is-open', on)
            wrap.classList.remove('is-right')
            if (on) {
                // Popup wider than the field – at the right edge of the filter panel it opens to the left.
                const limit = (fs.closest('.bexp-units__filters') || document.documentElement).getBoundingClientRect().right
                if (panel.getBoundingClientRect().right > limit) {
                    wrap.classList.add('is-right')
                }
            }
        }
        const submit = function () {
            onInput(from.value === '' ? NaN : Number(from.value), to.value === '' ? NaN : Number(to.value))
        }
        button.addEventListener('click', function () {
            open(panel.hidden)
        })
        // The from – to fields are not filter fields (filter = hidden xMin / xMax) – their events do not go to the form.
        ;['input', 'change'].forEach(function (type) {
            panel.addEventListener(type, function (e) {
                if (e.target === from || e.target === to) {
                    e.stopPropagation()
                    if (type === 'change') {
                        submit()
                    }
                }
            })
        })
        panel.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && (e.target === from || e.target === to)) {
                e.preventDefault()
                submit()
            }
        })
        wrap.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !panel.hidden) {
                e.preventDefault()
                e.stopPropagation()
                open(false)
                button.focus()
            }
        })
        wrap.addEventListener('focusout', function (e) {
            if (e.relatedTarget && !wrap.contains(e.relatedTarget)) {
                open(false)
            }
        })
        // pointerdown, not click: dragging a handle and releasing outside the popup must not close it.
        document.addEventListener('pointerdown', function (e) {
            if (!panel.hidden && !wrap.contains(e.target)) {
                open(false)
            }
        })

        return {
            /** Slider values in the from – to fields (without overwriting the field someone is typing in). */
            setInputs: function (values) {
                if (document.activeElement !== from) {
                    from.value = Math.round(values[0])
                }
                if (document.activeElement !== to) {
                    to.value = Math.round(values[1])
                }
            }
        }
    }

    /**
     * Dropdown list with checkboxes for a <select multiple>: button ("All" or "2, 3") + panel.
     * The native field holds the state (form reset, filtering); a checkbox change → change on the field (as with a plain list).
     * Closing: Esc (focus returns to the button), click outside, focus leaving the list.
     */
    function createMultiSelect(select, allText) {
        const labelId = select.getAttribute('aria-labelledby') || ''
        const wrap = document.createElement('div')
        wrap.className = 'bexp-ms'
        wrap.innerHTML =
            '<button type="button" class="bexp-ms__button" aria-expanded="false">' +
                '<span class="bexp-ms__text" id="' + esc(labelId) + '-value"></span></button>' +
            '<div class="bexp-ms__panel" role="group" hidden></div>'
        select.insertAdjacentElement('afterend', wrap)
        const button = wrap.querySelector('.bexp-ms__button')
        const text = wrap.querySelector('.bexp-ms__text')
        const panel = wrap.querySelector('.bexp-ms__panel')
        if (labelId) {
            button.setAttribute('aria-labelledby', labelId + ' ' + labelId + '-value')
            panel.setAttribute('aria-labelledby', labelId)
        }
        let internal = false

        const renderText = function () {
            const chosen = Array.prototype.map.call(select.selectedOptions, function (o) { return o.text })
            text.textContent = chosen.length ? chosen.join(', ') : allText
            wrap.classList.toggle('has-value', chosen.length > 0)
        }
        const refresh = function () {
            panel.innerHTML = Array.prototype.map.call(select.options, function (o) {
                return '<label class="bexp-ms__option"><input type="checkbox" value="' + esc(o.value) + '"' + (o.selected ? ' checked' : '') + '>' +
                    '<span>' + esc(o.text) + '</span></label>'
            }).join('')
            renderText()
        }
        const open = function (on) {
            panel.hidden = !on
            button.setAttribute('aria-expanded', on ? 'true' : 'false')
            wrap.classList.toggle('is-open', on)
        }

        button.addEventListener('click', function () {
            open(panel.hidden)
        })
        panel.addEventListener('change', function (e) {
            e.stopPropagation() // a list checkbox is not a filter field – the native field reports the change
            const option = Array.prototype.find.call(select.options, function (o) { return o.value === e.target.value })
            if (option) {
                option.selected = e.target.checked
                internal = true
                select.dispatchEvent(new Event('change', { bubbles: true }))
                internal = false
            }
        })
        // Change from outside (× on a filter label, plan navigation, tests) – redraw; own change – label only.
        select.addEventListener('change', function () {
            if (internal) {
                renderText()
            } else {
                refresh()
            }
        })
        wrap.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !panel.hidden) {
                e.preventDefault()
                e.stopPropagation()
                open(false)
                button.focus()
            }
        })
        // Close when focus moves to another element (Tab). Without relatedTarget (click on an option's text – the label
        // does not take focus; Safari does not focus checkboxes) we do NOT close – clicks outside are handled by document.click.
        wrap.addEventListener('focusout', function (e) {
            if (e.relatedTarget && !wrap.contains(e.relatedTarget)) {
                open(false)
            }
        })
        document.addEventListener('click', function (e) {
            if (!panel.hidden && !wrap.contains(e.target)) {
                open(false)
            }
        })

        refresh()
        return { refresh: refresh }
    }

    function esc(value) {
        return String(value === undefined || value === null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        })
    }

    if (window.bexpUnits) {
        document.querySelectorAll('.bexp-units').forEach(function (root) {
            if (root.querySelector('.bexp-units__data')) {
                new BexpUnitsList(root, window.bexpUnits)
            }
        })
    }
})()
