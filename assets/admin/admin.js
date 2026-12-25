/* Building Explorer – media fields in the meta boxes (image, file, gallery). */
(function () {
    init()
})()

function init() {
    initMediaFields()
    initPlanPicker()
    initPriceM2()
    initLevelSelect()
    initPackagePrice()
    initAccessorySearch()
    initMultiselect()
    initLinkMode()
    initCompletion()
    initHistoryForm()
    initTypeFields()
    initPromoFields()
    initParentLink()
    initFieldHints()
}

/* Unit editing: fields not used by the chosen type (e.g. rooms of a garage) are hidden – data-bexp-hide-for from PHP. */
/* Location: link to the selected parent (floor / building / estate) in a new tab – follows the select. */
function initParentLink() {
    const parent = document.getElementById('bexp_parent')
    const link = document.querySelector('.bexp-parent-open')
    if (!parent || !link) {
        return
    }
    parent.addEventListener('change', function () {
        const id = parseInt(parent.value, 10)
        link.hidden = !id
        if (id) {
            link.href = link.dataset.url + id
        }
    })
}

function initTypeFields() {
    const select = document.getElementById('bexp-bexp_unit_type')
    if (!select) {
        return
    }
    const update = function () {
        document.querySelectorAll('[data-bexp-hide-for]').forEach(function (field) {
            field.hidden = field.getAttribute('data-bexp-hide-for').split(' ').indexOf(select.value) !== -1
        })
        syncParts()
    }
    select.addEventListener('change', update)
    update()
}

/* A part of a box (heading + fields) with no visible field is hidden – e.g. "Commercial unit" of a flat. */
function syncParts() {
    document.querySelectorAll('[data-bexp-part]').forEach(function (part) {
        const fields = part.querySelectorAll('.bexp-field')
        if (fields.length) {
            part.hidden = !Array.prototype.some.call(fields, function (field) { return !field.hidden })
        }
    })
}

/* Unit promotion: the badge text only when the unit is highlighted (a promotional price with "Automatically", or "Yes"),
   the lowest price of the 30 days only with a promotional price. Hidden fields keep their values. */
function initPromoFields() {
    const price = document.getElementById('bexp-bexp_price_promo')
    const mode = document.getElementById('bexp-bexp_promo')
    if (!price || !mode) {
        return
    }
    const update = function () {
        const hasPrice = price.value.trim() !== ''
        const highlighted = mode.value === 'on' || (mode.value !== 'off' && hasPrice)
        document.querySelectorAll('[data-bexp-promo-dep]').forEach(function (field) {
            if (field.hasAttribute('data-bexp-hide-for') && field.getAttribute('data-bexp-hide-for').split(' ').indexOf((document.getElementById('bexp-bexp_unit_type') || {}).value) !== -1) {
                return // hidden by the unit type
            }
            field.hidden = field.dataset.bexpPromoDep === 'lowest' ? !hasPrice : !highlighted
        })
    }
    price.addEventListener('input', update)
    mode.addEventListener('change', update)
    update()
}

/* "WP page or custom URL" field: the switch shows only the chosen part (the other is hidden, not just disabled). */
function initLinkMode() {
    document.querySelectorAll('[data-bexp-link-mode]').forEach(function (switcher) {
        const control = switcher.closest('.bexp-control')
        const update = function () {
            const checked = switcher.querySelector('input:checked')
            const mode = checked ? checked.value : 'page'
            control.querySelectorAll('[data-bexp-link-part]').forEach(function (part) {
                part.hidden = part.getAttribute('data-bexp-link-part') !== mode
            })
        }
        switcher.addEventListener('change', update)
        update()
    })
}

/* Completion field: quarter and year only for "Quarter and year". */
function initCompletion() {
    document.querySelectorAll('[data-bexp-completion]').forEach(function (root) {
        const mode = root.querySelector('select')
        const date = root.querySelector('[data-bexp-completion-date]')
        const update = function () { date.hidden = mode.value !== 'date' }
        mode.addEventListener('change', update)
        update()
    })
}

/* "Price history" box: add an entry by hand / remove a manual one (AJAX, MetaBoxes::ajax_history()) – the table is refreshed. */
function initHistoryForm() {
    const box = document.querySelector('[data-bexp-history-box]')
    if (!box) {
        return
    }
    const msg = box.querySelector('.bexp-history-add__msg')
    const field = function (name) { return box.querySelector('[data-field="' + name + '"]') }
    const send = function (action, data, button) {
        const body = new FormData()
        body.append('action', action)
        body.append('unit', box.dataset.unit)
        body.append('nonce', box.dataset.nonce)
        Object.keys(data).forEach(function (k) { body.append(k, data[k]) })
        button.disabled = true
        return fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (res) { return res.json() })
            .then(function (res) {
                msg.textContent = (res.data && res.data.message) || ''
                msg.classList.toggle('is-error', !res.success)
                if (res.success) {
                    box.querySelector('[data-bexp-history-table]').innerHTML = res.data.html
                }
                return res.success
            })
            .catch(function () {
                msg.textContent = (window.bexpAdmin && bexpAdmin.i18n.error) || 'Error'
                msg.classList.add('is-error')
                return false
            })
            .finally(function () { button.disabled = false })
    }
    box.querySelector('[data-bexp-history-add]').addEventListener('click', function (e) {
        const date = field('date'), price = field('price')
        // Native validation messages (the fields are not in a form of their own).
        if (!date.reportValidity() || !price.reportValidity()) {
            return
        }
        send('bexp_history_add', { date: date.value, price: price.value, area: field('area').value, status: field('status').value }, e.currentTarget).then(function (ok) {
            if (ok) {
                date.value = ''
                price.value = ''
                field('area').value = field('area').defaultValue // back to the current area
                field('status').value = ''
            }
        })
    })
    // Enter in a field adds the entry instead of submitting the whole post.
    box.querySelector('.bexp-history-add__fields').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.matches('input')) {
            e.preventDefault()
            box.querySelector('[data-bexp-history-add]').click()
        }
    })
    box.addEventListener('click', function (e) {
        const del = e.target.closest('[data-bexp-history-delete]')
        if (del && window.confirm((window.bexpAdmin && bexpAdmin.i18n.historyDelete) || '')) {
            send('bexp_history_delete', { entry: del.dataset.bexpHistoryDelete }, del)
        }
    })
}

/* Multiple-choice list (e.g. exposure): chosen items as chips, a dropdown list with checkboxes. */
function initMultiselect() {
    document.querySelectorAll('.bexp-multiselect').forEach(function (root) {
        const control = root.querySelector('.bexp-multiselect__control')
        const toggle = root.querySelector('.bexp-multiselect__toggle')
        const chips = root.querySelector('.bexp-multiselect__chips')
        const panel = root.querySelector('.bexp-multiselect__panel')
        const inputs = root.querySelectorAll('.bexp-multiselect__option input')

        control.hidden = false
        panel.hidden = true
        root.classList.add('is-ready')

        function open(state) {
            panel.hidden = !state
            toggle.setAttribute('aria-expanded', state ? 'true' : 'false')
            root.classList.toggle('is-open', state)
        }

        function render() {
            chips.innerHTML = ''
            const selected = Array.prototype.filter.call(inputs, function (input) { return input.checked })
            if (!selected.length) {
                const empty = document.createElement('span')
                empty.className = 'bexp-multiselect__placeholder'
                empty.textContent = root.dataset.placeholder
                chips.appendChild(empty)
                return
            }
            selected.forEach(function (input) {
                const label = input.parentNode.textContent.trim()
                const chip = document.createElement('span')
                chip.className = 'bexp-multiselect__chip'
                chip.textContent = label
                const remove = document.createElement('button')
                remove.type = 'button'
                remove.className = 'bexp-multiselect__remove'
                remove.setAttribute('aria-label', root.dataset.remove + ': ' + label)
                remove.textContent = '×'
                remove.dataset.value = input.value
                chip.appendChild(remove)
                chips.appendChild(chip)
            })
        }

        function unselect(value) {
            const input = root.querySelector('.bexp-multiselect__option input[value="' + value + '"]')
            if (input) {
                input.checked = false
                render()
            }
        }

        // A click in the field (outside "×") opens / closes the list.
        control.addEventListener('click', function (e) {
            const remove = e.target.closest('.bexp-multiselect__remove')
            if (remove) {
                unselect(remove.dataset.value)
                return
            }
            open(panel.hidden)
        })
        root.addEventListener('change', render)
        root.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && !panel.hidden) {
                e.preventDefault()
                open(false)
                toggle.focus()
            }
        })
        document.addEventListener('click', function (e) {
            // e.target.isConnected: a removed chip ("×") is no longer in the document – that is not a click outside the field.
            if (e.target.isConnected && !root.contains(e.target)) {
                open(false)
            }
        })

        render()
    })
}

/*
 * Accessory units: search (name, number, ID, type, location – without diacritics), type filter, "Only selected" and a
 * counter. Hidden rows keep their checkboxes – the choice is saved as it is.
 */
function initAccessorySearch() {
    const bar = document.querySelector('[data-bexp-accessories-search]')
    const list = document.querySelector('.bexp-accessories')
    if (!bar || !list) {
        return
    }
    bar.hidden = false
    const q = bar.querySelector('[data-q]')
    const type = bar.querySelector('[data-type-filter]')
    const only = bar.querySelector('[data-only-selected]')
    const count = bar.querySelector('[data-count]')
    const none = list.parentNode.querySelector('.bexp-accessories__none')
    const items = Array.prototype.slice.call(list.children)
    const norm = function (s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/ł/g, 'l') }
    items.forEach(function (li) { li.dataset.norm = norm(li.dataset.search) })
    const i18n = (window.bexpAdmin && bexpAdmin.i18n) || {}

    function update() {
        const words = norm(q.value).split(/\s+/).filter(Boolean)
        let shown = 0
        let selected = 0
        items.forEach(function (li) {
            const checked = li.querySelector('input[type="checkbox"]').checked
            if (checked) {
                selected++
            }
            const ok = words.every(function (w) { return li.dataset.norm.indexOf(w) !== -1 }) &&
                (!type || !type.value || li.dataset.type === type.value) &&
                (!only.checked || checked)
            li.hidden = !ok
            if (ok) {
                shown++
            }
        })
        if (none) {
            none.hidden = shown > 0
        }
        count.textContent = (i18n.accShown || '%1$d of %2$d').replace('%1$d', shown).replace('%2$d', items.length) +
            ' · ' + (i18n.accSelected || 'selected: %d').replace('%d', selected)
    }
    q.addEventListener('input', update)
    // Enter in the search does not submit (save) the whole post.
    q.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault()
        }
    })
    if (type) {
        type.addEventListener('change', update)
    }
    only.addEventListener('change', update)
    list.addEventListener('change', update)
    update()
}

/* Accessory units: package price recalculated when ticking / unticking and when the unit price changes. */
function initPackagePrice() {
    const list = document.querySelector('.bexp-accessories')
    const box = document.querySelector('.bexp-package')
    if (!box) {
        return
    }
    const total = box.querySelector('.bexp-package__total')
    const note = box.querySelector('.bexp-package__note')
    const priceInput = document.getElementById('bexp-bexp_price')
    // Thousands separator from the settings (General › Number format) – like prices printed by PHP.
    const sep = window.bexpAdmin && window.bexpAdmin.number ? window.bexpAdmin.number.thousands : ' '
    const format = { format: function (v) { return String(Math.round(v)).replace(/\B(?=(\d{3})+(?!\d))/g, sep) } }

    function update() {
        const raw = priceInput ? priceInput.value.replace(/\s/g, '').replace(',', '.') : (list ? list.dataset.unitPrice : '')
        let complete = raw !== ''
        let sum = raw !== '' ? parseFloat(raw) || 0 : 0
        let count = 0

        if (list) {
            list.querySelectorAll('input[type="checkbox"]:checked').forEach(function (input) {
                count++
                if (input.dataset.price === '') {
                    complete = false
                } else {
                    sum += parseFloat(input.dataset.price) || 0
                }
            })
        }

        total.textContent = (raw === '' && !count) ? '—' : format.format(sum) + ' ' + box.dataset.currency
        note.hidden = complete || !count
    }

    document.addEventListener('change', function (e) {
        if (e.target.closest('.bexp-accessories')) {
            update()
        }
    })
    if (priceInput) {
        priceInput.addEventListener('input', update)
    }
}

/* Floor: the list of storeys depends on the chosen building; the name is suggested from the storey. */
function initLevelSelect() {
    const select = document.querySelector('.bexp-level-select')
    const parent = document.getElementById('bexp_parent')
    const title = document.getElementById('title')
    if (!select) {
        return
    }

    const map = JSON.parse(select.dataset.levels || '{}')
    let autoTitle = ''

    function labelOf(value) {
        const option = select.querySelector('option[value="' + value + '"]')
        return option ? option.dataset.label || option.textContent.trim() : ''
    }

    function fillTitle() {
        if (!title || select.value === '') {
            return
        }
        // We only overwrite an empty name or the one we suggested earlier.
        if (title.value.trim() === '' || title.value === autoTitle) {
            autoTitle = labelOf(select.value)
            title.value = autoTitle
            const prompt = document.getElementById('title-prompt-text')
            if (prompt) {
                prompt.classList.add('screen-reader-text')
            }
        }
    }

    function rebuild() {
        const levels = map[parent.value] || []
        const current = select.value
        select.innerHTML = ''

        if (!levels.length) {
            select.appendChild(new Option(select.dataset.empty, ''))
            return
        }

        let firstFree = null
        levels.forEach(function (level) {
            const taken = level[2] !== ''
            // "Floor 1 – taken"; the name of the floor that took it only when it says something else
            const by = taken && level[2].trim().toLowerCase() !== String(level[1]).toLowerCase() ? ': ' + level[2] : ''
            const option = new Option(level[1] + (taken ? ' – ' + select.dataset.taken + by : ''), String(level[0]))
            option.dataset.label = level[1]
            option.disabled = taken
            select.appendChild(option)
            if (!taken && (firstFree === null || Math.abs(level[0]) < Math.abs(firstFree))) {
                firstFree = level[0]
            }
        })

        if (firstFree === null) {
            select.insertBefore(new Option(select.dataset.full, ''), select.firstChild)
        }

        const keep = select.querySelector('option[value="' + current + '"]:not([disabled])')
        select.value = keep ? current : (firstFree !== null ? String(firstFree) : '')
        fillTitle()
    }

    Array.prototype.forEach.call(select.options, function (option) {
        option.dataset.label = option.textContent.replace(/ – .*$/, '').trim()
    })

    if (parent) {
        parent.addEventListener('change', rebuild)
    }
    select.addEventListener('change', fillTitle)
    fillTitle()
}

function initMediaFields() {
    document.addEventListener('click', function (e) {
        const select = e.target.closest('.bexp-media__select')
        const remove = e.target.closest('.bexp-media__remove')

        if (select) {
            e.preventDefault()
            openFrame(select.closest('.bexp-media'))
        } else if (remove) {
            e.preventDefault()
            const field = remove.closest('.bexp-media')
            remove.closest('.bexp-media__item').remove()
            syncInput(field)
        }
    })
}

/**
 * Outline editor without an image: "Select image" opens the library for the plan image field of "Plans & media";
 * after the choice a preview and "Save and draw outlines" (save draft for a draft – never publishes by itself).
 */
function initPlanPicker() {
    document.addEventListener('click', function (e) {
        const pick = e.target.closest('[data-bexp-plan-pick]')
        const save = e.target.closest('[data-bexp-plan-save]')
        if (save) {
            const target = document.getElementById(save.dataset.bexpPlanSave) || document.getElementById('publish')
            if (target) {
                target.click()
            }
            return
        }
        const input = document.getElementById('bexp-bexp_plan_image')
        if (!pick || !input) {
            return
        }
        const box = pick.closest('.bexp-oe__placeholder')
        openFrame(input.closest('.bexp-media'), function (attachment) {
            const sizes = attachment.sizes || {}
            const preview = box.querySelector('[data-bexp-plan-preview]')
            const text = box.querySelector('[data-bexp-plan-text]')
            preview.src = (sizes.medium || sizes.full || attachment).url
            preview.hidden = false
            text.textContent = text.dataset.chosen
            pick.classList.remove('button-primary', 'button-hero')
            box.querySelector('[data-bexp-plan-save]').hidden = false
        })
    })
}

/** Unit: "Price per m²" follows the price and area fields while they are typed (before: only after saving). */
function initPriceM2() {
    const out = document.querySelector('[data-bexp-price-m2]')
    const price = document.getElementById('bexp-bexp_price')
    const area = document.getElementById('bexp-bexp_area')
    if (!out || !price || !area) {
        return
    }
    const num = function (input) {
        return parseFloat(String(input.value).replace(/\s/g, '').replace(',', '.'))
    }
    const format = function (value) {
        const parts = value.toFixed(2).split('.')
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, out.dataset.thousands)
        return parts.join(out.dataset.decimal) + '\u00A0' + out.dataset.currency
    }
    const update = function () {
        const p = num(price)
        const a = num(area)
        out.textContent = p > 0 && a > 0 ? format(p / a) : '—'
    }
    price.addEventListener('input', update)
    area.addEventListener('input', update)
}

function openFrame(field, onChosen) {
    const kind = field.dataset.kind
    const i18n = window.bexpAdmin.i18n
    const library = kind === 'file' ? (field.dataset.mime ? { type: field.dataset.mime } : {}) : { type: 'image' }

    const frame = wp.media({
        title: kind === 'gallery' ? i18n.selectGallery : (kind === 'file' ? i18n.selectFile : i18n.selectImage),
        button: { text: i18n.use },
        library: library,
        multiple: kind === 'gallery' ? 'add' : false
    })

    frame.on('select', function () {
        const preview = field.querySelector('.bexp-media__preview')
        const selection = frame.state().get('selection').toJSON()

        if (kind !== 'gallery') {
            preview.innerHTML = ''
        }
        const existing = currentIds(field)

        selection.forEach(function (attachment) {
            if (kind === 'gallery' && existing.indexOf(attachment.id) !== -1) {
                return
            }
            preview.appendChild(buildItem(kind, attachment, i18n))
        })
        syncInput(field)
        if (onChosen && selection[0]) {
            onChosen(selection[0])
        }
    })

    frame.open()
}

function buildItem(kind, attachment, i18n) {
    const item = document.createElement('span')
    item.className = 'bexp-media__item'
    item.dataset.id = attachment.id

    if (kind === 'file') {
        const link = document.createElement('a')
        link.href = attachment.url
        link.target = '_blank'
        link.rel = 'noopener'
        link.textContent = attachment.filename
        item.appendChild(link)
    } else {
        const sizes = attachment.sizes || {}
        const size = kind === 'gallery' ? (sizes.thumbnail || sizes.full) : (sizes.medium || sizes.full)
        const img = document.createElement('img')
        img.src = size ? size.url : attachment.url
        img.alt = ''
        item.appendChild(img)
    }

    const remove = document.createElement('button')
    remove.type = 'button'
    remove.className = 'bexp-media__remove'
    remove.setAttribute('aria-label', i18n.remove)
    remove.textContent = '×'
    item.appendChild(remove)

    return item
}

function currentIds(field) {
    return Array.prototype.map.call(field.querySelectorAll('.bexp-media__item'), function (item) {
        return parseInt(item.dataset.id, 10)
    })
}

function syncInput(field) {
    field.querySelector('.bexp-media__input').value = currentIds(field).join(',')
}


/* "On the site" drawing under a field (Admin\FieldHints): only while nothing is filled in or chosen. */
function initFieldHints() {
    const empty = ['', '0', 'auto'] // default values of the selects
    document.querySelectorAll('[data-bexp-hint]').forEach(function (hint) {
        const field = hint.closest('.bexp-field')
        const update = function () {
            const filled = !!field.querySelector('.bexp-media__preview > *') ||
                Array.prototype.some.call(field.querySelectorAll('input, select, textarea'), function (el) {
                    if (el.type === 'checkbox') {
                        return el.checked
                    }
                    if (el.type === 'radio' || el.type === 'hidden' || el.type === 'search' || el.type === 'button') {
                        return false
                    }
                    return empty.indexOf(el.value) === -1
                })
            hint.hidden = filled
        }
        field.addEventListener('input', update)
        field.addEventListener('change', update)
        // chosen files and chips are added by scripts, without form events
        new MutationObserver(update).observe(field, { childList: true, subtree: true })
        update()
    })
}