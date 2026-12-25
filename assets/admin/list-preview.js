/* Settings › Units list: the sketch of the list follows the form live.
 * - filters / columns: checkboxes name="…[list_filters][]" / "…[list_columns][]" → [data-bexp-pf] / [data-bexp-pc]
 * - storey format (…[list_level]) → cells with data-number / data-name
 * - default type / status / sorting (…[list_default_*]) → values in the fields, units outside them hidden, order
 * - splitting the list (…[list_pagination]) → page numbers / "Show more"
 * - list colors ([data-bexp-scope="list"] – dots on the sketch, appearance.js) → CSS variables on the sketch */
;(function () {
    const root = document.querySelector('[data-bexp-list-preview]')
    if (!root) {
        return
    }
    const form = root.closest('form')
    if (!form) {
        return
    }
    const sketch = root.querySelector('.bexp-lp')
    const historyPublic = root.dataset.bexpHistoryPublic === '1'
    const allLabel = root.querySelector('[data-lp-value="type"]').textContent // "All" from the server (translated)

    function field(name) {
        return form.querySelector('[name$="[' + name + ']"]')
    }
    function optionText(name, fallback) {
        const select = field(name)
        const option = select && select.options ? select.options[select.selectedIndex] : null
        return option && option.value !== '' ? option.textContent : fallback
    }
    function checked(group) {
        const on = {}
        form.querySelectorAll('input[name$="[' + group + '][]"]').forEach(function (input) {
            if (input.type === 'hidden' || input.checked) {
                on[input.value] = true
            }
        })
        return on
    }

    // Comparators for the sort orders (UnitsList::sort_options); unknown – keep the order.
    const SORTS = {
        price: function (u) { return parseFloat(u.dataset.price) },
        area: function (u) { return parseFloat(u.dataset.area) },
        rooms: function (u) { return parseInt(u.dataset.rooms, 10) },
        level: function (u) { return parseInt(u.dataset.level, 10) },
        title: function (u) { return u.dataset.title },
        promo: function (u) { return u.dataset.promo === '1' ? 1 : 0 },
        status: function (u) { return ['available', 'reserved', 'sold'].indexOf(u.dataset.status) }
    }
    function sortUnits(container, sort) {
        const parts = String(sort || 'price-asc').split('-')
        const key = SORTS[parts[0]]
        if (!key) {
            return
        }
        const dir = parts[1] === 'desc' ? -1 : 1
        const units = Array.prototype.slice.call(container.querySelectorAll(':scope > [data-lp-unit]'))
        units.sort(function (a, b) {
            const x = key(a)
            const y = key(b)
            const diff = typeof x === 'string' ? x.localeCompare(y, undefined, { numeric: true }) : x - y
            return diff * dir || parseFloat(a.dataset.price) - parseFloat(b.dataset.price)
        })
        units.forEach(function (unit) { container.appendChild(unit) })
    }

    function update() {
        const filters = checked('list_filters')
        const columns = checked('list_columns')
        
        const colTitle = field('list_col_title')

        root.querySelectorAll('[data-bexp-pf]').forEach(function (el) {
            const key = el.dataset.bexpPf
            el.hidden = !filters[key]
        })
        root.querySelectorAll('[data-bexp-pc]').forEach(function (el) {
            const key = el.dataset.bexpPc
            
            if (key === 'title') {
                el.hidden = !!colTitle && !colTitle.checked
            } else if (key === 'history') {
                el.hidden = !columns.history || !historyPublic
            } else {
                el.hidden = !columns[key]
            }
        })

        // Storey format.
        const format = field('list_level')
        root.querySelectorAll('[data-number]').forEach(function (cell) {
            cell.textContent = format && format.value === 'name' ? cell.dataset.name : cell.dataset.number
        })

        

        // Defaults: values in the fields, units outside the default type / status hidden, sorting.
        const type = field('list_default_type') ? field('list_default_type').value : ''
        const status = field('list_default_status') ? field('list_default_status').value : ''
        const sort = field('list_default_sort') ? field('list_default_sort').value : 'price-asc'
        root.querySelector('[data-lp-value="type"]').textContent = optionText('list_default_type', allLabel)
        root.querySelector('[data-lp-value="status"]').textContent = optionText('list_default_status', allLabel)
        root.querySelector('[data-lp-value="sort"]').textContent = optionText('list_default_sort', '')
        // Labels of the active default filters (only when their field is on the list) – as units-list.js on the site.
        const chips = []
        ;[['type', type], ['status', status]].forEach(function (pair) {
            const box = root.querySelector('[data-bexp-pf="' + pair[0] + '"]')
            if (pair[1] !== '' && box && !box.hidden) {
                chips.push(box.querySelector(':scope > span').textContent + ': ' + box.querySelector('[data-lp-value]').textContent)
            }
        })
        root.querySelector('[data-lp-chips]').innerHTML = chips.map(function (text) {
            const chip = document.createElement('span')
            chip.className = 'bexp-lp__chip'
            chip.textContent = text
            return chip.outerHTML.replace('</span>', '<i aria-hidden="true">×</i></span>')
        }).join('')
        root.querySelector('[data-lp-active]').hidden = chips.length === 0
        const copy = form.querySelector('input[name$="[list_copy_link]"]')
        root.querySelector('[data-lp-copy]').hidden = !copy || !copy.checked

        let visible = 0
        root.querySelectorAll('[data-lp-items]').forEach(function (container) {
            sortUnits(container, sort)
            container.querySelectorAll(':scope > [data-lp-unit]').forEach(function (unit) {
                unit.hidden = (type !== '' && unit.dataset.type !== type) || (status !== '' && unit.dataset.status !== status)
            })
        })
        root.querySelectorAll('[data-lp-layout="table"] [data-lp-unit]').forEach(function (unit) {
            visible += unit.hidden ? 0 : 1
        })
        const count = root.querySelector('[data-lp-count]')
        count.textContent = count.dataset.lpCount.replace('%d', visible)
        root.querySelector('[data-lp-empty]').hidden = visible > 0

        // Columns of the filter row as on the site (units-list.js): up to 7 in one row, more – two equal rows.
        const grid = root.querySelector('.bexp-lp__filters')
        const n = grid.querySelectorAll(':scope > [data-bexp-pf]:not([hidden])').length
        grid.style.setProperty('--lp-cols', Math.max(1, n <= 7 ? n : Math.ceil(n / 2)))
        grid.style.setProperty('--lp-cols-mid', Math.max(1, n <= 4 ? n : (n <= 8 ? Math.ceil(n / 2) : Math.ceil(n / 3))))

        // Splitting the list (…[list_pagination]): page numbers / "Show more" below the list, nothing for "all at once".
        const paging = form.querySelector('input[name$="[list_pagination]"]:checked')
        root.querySelectorAll('[data-lp-paging]').forEach(function (el) {
            el.hidden = !paging || el.dataset.lpPaging !== paging.value
        })

        // List colors (dots on the sketch) – live on the sketch.
        form.querySelectorAll('[data-bexp-scope="list"]').forEach(function (input) {
            sketch.style.setProperty(input.dataset.bexpVar, input.type === 'range' ? parseFloat(input.value) + (input.dataset.unit || '') : input.value)
        })
    }

    form.addEventListener('change', update)
    // A list color while it is being changed: only its variable on the sketch (the whole sketch is redrawn on "change").
    form.addEventListener('input', function (e) {
        const input = e.target
        if (input.matches('[data-bexp-scope="list"]')) {
            sketch.style.setProperty(input.dataset.bexpVar, input.type === 'range' ? parseFloat(input.value) + (input.dataset.unit || '') : input.value)
        }
    })
    // "Select all" / "Deselect all" set the fields from a script (no change event); "↺" and a template choice send "input".
    form.addEventListener('click', function (e) {
        if (e.target.closest('[data-bexp-check]')) {
            window.setTimeout(update, 0)
        }
    })
    update()
})()
