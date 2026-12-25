/* Building Explorer – "first run" wizard (Admin\Wizard).
 * Window with steps: 0 path choice, 1 development, 2 buildings, 3 storeys, 4 images, 5 page, 6 summary, 7 done.
 * With an estate (new or existing) several buildings at once – storeys and images separately for each.
 * New estate: existing buildings without an estate can join it (attach[] checkboxes) – then a new building is optional
 * (a card without a name is left out; no new building = the Storeys step is skipped).
 * Nothing is saved before "Create" – then one AJAX request (bexp_wizard_create) creates everything.
 * The window is opened with dialog.show() (not showModal): the WP media library (wp.media) must appear ABOVE it,
 * and a modal <dialog> lives in the "top layer", which nothing can cover. The rest of the admin gets inert. */
(function () {
    const cfg = window.bexpWizard
    const dialog = document.querySelector('dialog.bexp-wizard')
    if (!cfg || !dialog) {
        return
    }
    const t = cfg.i18n
    const form = dialog.querySelector('.bexp-wizard__form')
    const STEPS = parseInt(dialog.dataset.steps, 10) || 6
    const DONE = STEPS + 1
    const el = {
        title: dialog.querySelector('#bexp-wizard-title'),
        progress: dialog.querySelector('.bexp-wizard__progress'),
        count: dialog.querySelector('.bexp-wizard__count'),
        error: dialog.querySelector('.bexp-wizard__error'),
        back: dialog.querySelector('[data-bexp-wizard-back]'),
        next: dialog.querySelector('[data-bexp-wizard-next]'),
        create: dialog.querySelector('[data-bexp-wizard-create]'),
        done: dialog.querySelector('[data-bexp-wizard-done]'),
        buildings: dialog.querySelector('.bexp-wizard__buildings'),
        add: dialog.querySelector('[data-bexp-add-building]'),
        floorGroups: dialog.querySelector('.bexp-wizard__floor-groups'),
        buildingImages: dialog.querySelector('.bexp-wizard__building-images'),
        summary: dialog.querySelector('.bexp-wizard__summary'),
        next_list: dialog.querySelector('.bexp-wizard__next'),
        existing: dialog.querySelector('.bexp-wizard__existing')
    }
    const tpl = {
        building: dialog.querySelector('template.bexp-wizard-tpl-building'),
        floors: dialog.querySelector('template.bexp-wizard-tpl-floors'),
        images: dialog.querySelector('template.bexp-wizard-tpl-images')
    }
    const wrap = document.getElementById('wpwrap')
    // admin_footer prints the window inside #wpwrap – inert on the admin would block the window too. Moved to <body>.
    document.body.appendChild(dialog)

    let step = 0
    let dirty = false // something typed – closing asks for confirmation
    let busy = false
    let opener = null
    let uid = 0
    // Buildings: { uid, name, above, below, floors: { level: { on, title } } } – storeys stay when going back to step 2.
    let buildings = []
    let images = {} // klucz (estate_image, b<uid>, b<uid>_f<poziom>) → { id, url }
    let pageTouched = false // page title changed manually – not overwritten with the building name
    let pageDefaultFor = null // estate for which the default page choice was set (existing estate with a page → "No page")

    function newBuilding(from) {
        return { uid: ++uid, name: '', above: from ? from.above : 4, below: from ? from.below : 0, floors: {} }
    }


    document.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-bexp-wizard-open]')
        if (btn) {
            e.preventDefault()
            // Straight to step 1: the path choice (step 0) had one option only – a question with one answer.
            open(1, btn)
        }
    })

    // ---------- Otwieranie / zamykanie ----------

    function open(start, from) {
        if (!dialog.open) {
            reset()
            opener = from || document.activeElement
            dialog.show()
            document.body.classList.add('bexp-wizard-open')
            if (wrap) {
                wrap.inert = true
            }
        }
        go(start)
    }

    function reset() {
        form.reset()
        uid = 0
        buildings = [newBuilding()]
        images = {}
        dirty = false
        pageTouched = false
        pageDefaultFor = null
        busy = false
        dialog.querySelectorAll('[data-bexp-image]').forEach(renderImage)
        el.error.hidden = true
        toggleWhen()
    }

    function close(force) {
        if (!force && dirty && step !== DONE && !window.confirm(t.closeAsk)) {
            return
        }
        dialog.close()
        document.body.classList.remove('bexp-wizard-open')
        if (wrap) {
            wrap.inert = false
        }
        if (step === DONE) {
            // Reload with a "created" notice (Wizard::created_notice()) – new items on the list and in the plan steps.
            const url = new URL(window.location.href)
            url.searchParams.delete('bexp_wizard')
            url.searchParams.set('bexp_created', '1')
            window.location.href = url.toString()
            return
        }
        if (opener && opener.focus) {
            opener.focus()
        }
    }

    dialog.querySelectorAll('[data-bexp-wizard-close]').forEach(function (btn) {
        btn.addEventListener('click', function () { close(false) })
    })
    dialog.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && zoomBox) {
            e.preventDefault()
            unzoom()
            return
        }
        if (e.key === 'Escape' && !busy) {
            e.preventDefault()
            close(false)
        }
    })

    // "Example" pictures (Sample::example()) enlarge over the wizard instead of opening a new tab (user 2026-12-11).
    let zoomBox = null
    let zoomFrom = null
    function unzoom() {
        if (zoomBox) {
            zoomBox.remove()
            zoomBox = null
            if (zoomFrom) {
                zoomFrom.focus()
            }
        }
    }
    dialog.addEventListener('click', function (e) {
        const example = e.target.closest('a.bexp-example')
        if (example) {
            e.preventDefault()
            unzoom()
            zoomFrom = example
            zoomBox = document.createElement('div')
            zoomBox.className = 'bexp-wizard__zoom'
            zoomBox.innerHTML = '<img src="' + esc(example.href) + '" alt=""><button type="button" class="bexp-wizard__zoom-close" aria-label="' + esc(t.close) + '"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
            dialog.appendChild(zoomBox)
            zoomBox.querySelector('button').focus()
            return
        }
        if (zoomBox && zoomBox.contains(e.target)) {
            unzoom() // a click anywhere on the enlarged picture closes it
        }
    })
    // Click on the dark backdrop (outside the panel) – like Esc.
    dialog.addEventListener('mousedown', function (e) {
        if (e.target === dialog && !busy) {
            close(false)
        }
    })

    // ---------- Kroki ----------

    function go(n) {
        // Only existing buildings joined (no new one): nothing for the Storeys step.
        if (n === 3 && !active().length) {
            n = step > 3 ? 2 : 4
        }
        step = n
        dialog.querySelectorAll('.bexp-wizard__step').forEach(function (s) {
            s.hidden = parseInt(s.dataset.step, 10) !== n
        })
        if (n === 2) {
            renderBuildings()
        } else if (n === 3) {
            buildFloors()
        } else if (n === 4) {
            buildPlans()
        } else if (n === 5) {
            preparePage()
        } else if (n === 6) {
            buildSummary()
        }
        const inFlow = n >= 1 && n <= STEPS
        el.progress.hidden = !inFlow && n !== DONE
        el.progress.querySelectorAll('li').forEach(function (li) {
            const i = parseInt(li.dataset.step, 10)
            li.classList.toggle('is-current', i === n)
            li.classList.toggle('is-done', i < n)
            if (i === n) {
                li.setAttribute('aria-current', 'step')
            } else {
                li.removeAttribute('aria-current')
            }
        })
        el.count.textContent = inFlow ? t.stepOf.replace('%1$d', n).replace('%2$d', STEPS) : ''
        el.back.hidden = !inFlow || n === 1 // nothing before step 1
        el.next.hidden = !inFlow || n === STEPS
        el.create.hidden = n !== STEPS
        el.done.hidden = n !== DONE
        el.error.hidden = true
        const body = dialog.querySelector('.bexp-wizard__body')
        body.scrollTop = 0
        // Focus: the first field of the step (a screen reader hears the new step), at the end "Close".
        const current = dialog.querySelector('.bexp-wizard__step[data-step="' + n + '"]')
        const target = n === DONE ? el.done : current.querySelector('input:not([type="hidden"]):not([disabled]), select, button')
        if (target) {
            target.focus({ preventScroll: true })
        }
    }

    el.back.addEventListener('click', function () {
        go(step > 1 ? step - 1 : 0)
    })

    form.addEventListener('submit', function (e) {
        e.preventDefault()
        if (busy) {
            return
        }
        if (step === STEPS) {
            create()
            return
        }
        if (step >= 1 && step < STEPS && validate(step)) {
            go(step + 1)
        }
    })

    form.addEventListener('input', function (e) {
        dirty = true
        if (e.target.name === 'page_title') {
            pageTouched = true
        }
    })
    form.addEventListener('change', function (e) {
        dirty = true
        if (e.target.name === 'mode' || e.target.name === 'page_mode') {
            toggleWhen()
        } else if (e.target.name === 'attach[]') {
            syncRelink()
        }
    })

    function value(name) {
        const f = form.elements[name]
        if (!f) {
            return ''
        }
        if (f instanceof RadioNodeList) {
            return f.value
        }
        if (f.type === 'checkbox') {
            return f.checked ? '1' : ''
        }
        return f.value.trim()
    }

    /** Fields depending on the choice: data-bexp-when="estate" / "existing" (development kind), "page-new" (new page). */
    function toggleWhen() {
        const mode = value('mode') || 'building'
        const page = value('page_mode')
        dialog.querySelectorAll('[data-bexp-when]').forEach(function (node) {
            const when = node.dataset.bexpWhen
            node.hidden = when === 'page-new' ? page !== 'new' : when !== mode
        })
        syncRelink()
    }

    /** Existing buildings ticked to join the new estate (checkbox elements). */
    function attached() {
        if (value('mode') !== 'estate') {
            return []
        }
        return Array.prototype.slice.call(form.querySelectorAll('input[name="attach[]"]:checked'))
    }

    /** "Unit pages of … link to the new estate page" – only with a new page and a joined building that has its own page. */
    function syncRelink() {
        const box = dialog.querySelector('[data-bexp-relink]')
        if (!box) {
            return
        }
        const own = attached().filter(function (c) { return c.dataset.page })
        box.hidden = !own.length || value('page_mode') !== 'new'
        box.querySelector('span').textContent = t.relink.replace('%s', own.map(function (c) { return '„' + c.dataset.name + '”' }).join(', '))
    }

    function fail(message, field) {
        el.error.textContent = message
        el.error.hidden = false
        if (field) {
            field.focus()
            field.setAttribute('aria-invalid', 'true')
            // correcting the field takes the message away (it stayed after a correct value until "Next")
            field.addEventListener('input', function () {
                field.removeAttribute('aria-invalid')
                if (el.error.textContent === message) {
                    el.error.hidden = true
                }
            }, { once: true })
        }
        return false
    }


    function validate(n) {
        el.error.hidden = true
        const f = form.elements
        if (n === 1) {
            if (value('mode') === 'estate' && !value('estate_name')) {
                return fail(t.required, f.estate_name)
            }
            if (value('mode') === 'existing' && !value('estate_id')) {
                return fail(t.pickEstate, f.estate_id)
            }
        } else if (n === 2) {
            const list = cards()
            const joined = attached().length > 0
            for (let i = 0; i < list.length; i++) {
                const b = list[i]
                if (joined && !b.name.trim()) {
                    continue // existing buildings joined – a new building is optional
                }
                const card = el.buildings.querySelector('[data-uid="' + b.uid + '"]')
                const field = function (name) { return card.querySelector('[data-field="' + name + '"]') }
                if (!b.name.trim()) {
                    // New estate with existing buildings to tick: the message names both ways.
                    const canJoin = value('mode') === 'estate' && form.querySelector('input[name="attach[]"]')
                    return fail(canJoin ? t.needBuilding : t.required, field('name'))
                }
                if (!Number.isInteger(b.above) || b.above < 1 || b.above > cfg.maxAbove) {
                    return fail(t.range.replace('%1$d', 1).replace('%2$d', cfg.maxAbove), field('above'))
                }
                if (!Number.isInteger(b.below) || b.below < 0 || b.below > cfg.maxBelow) {
                    return fail(t.range.replace('%1$d', 0).replace('%2$d', cfg.maxBelow), field('below'))
                }
            }
            if (!joined && !active().length) {
                return fail(t.needBuilding)
            }
        } else if (n === 3) {
            const empty = active().find(function (b) { return !chosenFloors(b).length })
            if (empty) {
                const group = el.floorGroups.querySelector('[data-uid="' + empty.uid + '"]')
                return fail(t.noFloors + (multi() ? ' (' + empty.name.trim() + ')' : ''), group.querySelector('input[type="checkbox"]'))
            }
        } else if (n === 5) {
            if (value('page_mode') === 'new' && !value('page_title')) {
                return fail(t.required, f.page_title)
            }
        }
        return true
    }

    // ---------- Budynki ----------

    /** Several buildings only in an estate (new or existing); "single building" = the first on the list. */
    function multi() {
        return value('mode') === 'estate' || value('mode') === 'existing'
    }

    /** Building cards on step 2. */
    function cards() {
        return multi() ? buildings : buildings.slice(0, 1)
    }

    /** Buildings to create: the cards, without nameless ones when existing buildings join the estate. */
    function active() {
        const joined = attached().length > 0
        return cards().filter(function (b) { return !joined || b.name.trim() })
    }

    function bname(b) {
        return b.name.trim()
    }

    /** Building cards from the PHP template; fields bound to the building object (data-uid). */
    function renderBuildings() {
        const list = cards()
        const many = multi()
        dialog.querySelectorAll('[data-bexp-multi]').forEach(function (node) {
            node.hidden = (node.dataset.bexpMulti === '1') !== many
        })
        el.add.disabled = list.length >= cfg.maxBuildings
        el.buildings.innerHTML = ''
        list.forEach(function (b, i) {
            const card = tpl.building.content.firstElementChild.cloneNode(true)
            card.dataset.uid = b.uid
            card.querySelector('.bexp-wizard__bnum').textContent = many ? String(i + 1) : ''
            card.querySelector('.bexp-wizard__bcard-head').hidden = !many
            // example name follows the card: B, C… for the next buildings (the second card also suggested "Building A")
            const nameInput = card.querySelector('[data-field="name"]')
            if (i > 0 && i < 26 && /A$/.test(nameInput.placeholder)) {
                nameInput.placeholder = nameInput.placeholder.slice(0, -1) + String.fromCharCode(65 + i)
            }
            const remove = card.querySelector('[data-bexp-remove-building]')
            remove.hidden = list.length < 2
            remove.setAttribute('aria-label', remove.textContent.trim() + ' ' + (i + 1) + (bname(b) ? ': ' + bname(b) : ''))
            ;['name', 'above', 'below'].forEach(function (name) {
                const input = card.querySelector('[data-field="' + name + '"]')
                const id = 'bexp-wizard-b' + b.uid + '-' + name
                input.id = id
                input.value = b[name]
                card.querySelector('[data-for="' + name + '"]').setAttribute('for', id)
            })
            el.buildings.appendChild(card)
        })
    }

    el.buildings.addEventListener('input', function (e) {
        const card = e.target.closest('[data-uid]')
        const b = card && buildings.find(function (x) { return String(x.uid) === card.dataset.uid })
        const name = e.target.dataset.field
        if (!b || !name) {
            return
        }
        b[name] = name === 'name' ? e.target.value : (e.target.value === '' ? NaN : Number(e.target.value))
    })
    el.buildings.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-bexp-remove-building]')
        if (!btn) {
            return
        }
        const card = btn.closest('[data-uid]')
        const index = buildings.findIndex(function (x) { return String(x.uid) === card.dataset.uid })
        if (index < 0 || buildings.length < 2) {
            return
        }
        const gone = buildings.splice(index, 1)[0]
        Object.keys(images).forEach(function (k) {
            if (k === 'b' + gone.uid || k.indexOf('b' + gone.uid + '_') === 0) {
                delete images[k]
            }
        })
        dirty = true
        renderBuildings()
        const next = el.buildings.children[Math.min(index, el.buildings.children.length - 1)]
        if (next) {
            next.querySelector('[data-field="name"]').focus()
        }
    })
    el.add.addEventListener('click', function () {
        if (buildings.length >= cfg.maxBuildings) {
            return
        }
        buildings.push(newBuilding(buildings[buildings.length - 1])) // liczba kondygnacji jak w poprzednim budynku
        dirty = true
        renderBuildings()
        const card = el.buildings.lastElementChild
        card.querySelector('[data-field="name"]').focus()
        card.scrollIntoView({ block: 'nearest' })
    })

    // ---------- Kondygnacje ----------

    function label(level) {
        if (level === 0) {
            return t.ground
        }
        return (level > 0 ? t.floor : t.level).replace('%d', level)
    }

    /** Building levels from the highest: above ground with the ground floor (0 … n-1), below ground (-1 … -m). */
    function levels(b) {
        const list = []
        for (let l = b.above - 1; l >= -b.below; l--) {
            list.push(l)
        }
        return list
    }

    function floorState(b, l) {
        if (!b.floors[l]) {
            b.floors[l] = { on: true, title: label(l) }
        }
        return b.floors[l]
    }

    function buildFloors() {
        const many = multi()
        el.floorGroups.innerHTML = ''
        active().forEach(function (b) {
            const group = tpl.floors.content.firstElementChild.cloneNode(true)
            group.dataset.uid = b.uid
            group.querySelector('h4').hidden = !many
            group.querySelector('.bexp-wizard__bname').textContent = bname(b)
            group.querySelector('tbody').innerHTML = levels(b).map(function (l) {
                const s = floorState(b, l)
                const id = 'bexp-wizard-b' + b.uid + '-floor-' + (l < 0 ? 'm' + -l : l)
                const aria = (many ? bname(b) + ': ' : '') + label(l)
                return '<tr data-level="' + l + '">' +
                    '<th scope="row" class="check-column"><input type="checkbox" id="' + id + '"' + (s.on ? ' checked' : '') + ' aria-label="' + esc(aria) + '"></th>' +
                    '<td><label for="' + id + '">' + esc(label(l)) + '</label></td>' +
                    '<td><input type="text" class="regular-text" maxlength="200" value="' + esc(s.title) + '" aria-label="' + esc(aria) + '"' + (s.on ? '' : ' disabled') + '></td>' +
                    '</tr>'
            }).join('')
            el.floorGroups.appendChild(group)
        })
    }

    const onFloor = function (e) {
        const row = e.target.closest('tr[data-level]')
        const group = e.target.closest('[data-uid]')
        const b = group && buildings.find(function (x) { return String(x.uid) === group.dataset.uid })
        if (!row || !b) {
            return
        }
        const s = floorState(b, row.dataset.level)
        if (e.target.type === 'checkbox') {
            s.on = e.target.checked
            row.querySelector('input[type="text"]').disabled = !s.on
        } else {
            s.title = e.target.value
        }
    }
    el.floorGroups.addEventListener('input', onFloor)
    el.floorGroups.addEventListener('change', onFloor)

    function chosenFloors(b) {
        return levels(b).filter(function (l) { return floorState(b, l).on })
    }

    function floorTitle(b, l) {
        return (floorState(b, l).title || '').trim() || label(l)
    }

    // ---------- Images (WP media library) ----------

    /** Estate (new) at the top, below it each building: elevation + plans of the ticked storeys. */
    function buildPlans() {
        const mode = value('mode')
        const option = mode === 'existing' ? estateOption() : null
        dialog.querySelector('[data-bexp-name="estate"]').textContent = value('estate_name')
        el.buildingImages.innerHTML = ''
        active().forEach(function (b) {
            const level = tpl.images.content.firstElementChild.cloneNode(true)
            level.dataset.uid = b.uid
            level.classList.toggle('is-nested', mode === 'estate')
            level.querySelector('.bexp-wizard__bname').textContent = bname(b) + (option ? ' (' + option.textContent.trim() + ')' : '')
            level.querySelector('[data-role="elevation"]').dataset.bexpImage = 'b' + b.uid
            level.querySelector('.bexp-wizard__plans').innerHTML = chosenFloors(b).map(function (l) {
                return '<div class="bexp-wizard__image" data-bexp-image="b' + b.uid + '_f' + l + '"><span class="bexp-wizard__image-label">' + esc(floorTitle(b, l)) + '</span></div>'
            }).join('')
            el.buildingImages.appendChild(level)
        })
        dialog.querySelectorAll('[data-bexp-image]').forEach(renderImage)
    }

    function renderImage(box) {
        const key = box.dataset.bexpImage
        const img = images[key]
        let ui = box.querySelector('.bexp-wizard__image-ui')
        if (!ui) {
            ui = document.createElement('div')
            ui.className = 'bexp-wizard__image-ui'
            box.appendChild(ui)
        }
        const name = box.querySelector('.bexp-wizard__image-label').textContent
        // Floor plan chosen and other floors of this building still without one: one click = the same plan for them
        // (usually one typical plan for all floors – picking it storey by storey was tedious).
        const empty = img && t.samePlan ? emptyPlans(box) : []
        ui.innerHTML = (img ? '<img src="' + esc(img.url) + '" alt="">' : '') +
            '<button type="button" class="button" data-bexp-pick aria-label="' + esc((img ? t.change : t.selectImage) + ': ' + name) + '">' + esc(img ? t.change : t.selectImage) + '</button>' +
            (img ? ' <button type="button" class="button-link button-link-delete" data-bexp-unpick aria-label="' + esc(t.remove + ': ' + name) + '">' + esc(t.remove) + '</button>' : '') +
            (empty.length ? '<button type="button" class="button-link bexp-wizard__same-plan" data-bexp-same-plan>' + esc(t.samePlan.replace('%d', empty.length)) + '</button>' : '')
        box.classList.toggle('has-image', !!img)
    }

    /** Other floor plan boxes of the same building without an image (none for the elevation / estate boxes). */
    function emptyPlans(box) {
        const plans = box.closest('.bexp-wizard__plans')
        if (!plans) {
            return []
        }
        return Array.prototype.filter.call(plans.querySelectorAll('[data-bexp-image]'), function (other) {
            return other !== box && !images[other.dataset.bexpImage]
        })
    }

    /** Redraws all plan boxes of the building of `box` (the "same plan" button depends on the other floors). */
    function renderPlans(box) {
        const plans = box.closest('.bexp-wizard__plans')
        if (plans) {
            plans.querySelectorAll('[data-bexp-image]').forEach(renderImage)
        } else {
            renderImage(box)
        }
    }

    dialog.addEventListener('click', function (e) {
        const pick = e.target.closest('[data-bexp-pick]')
        const unpick = e.target.closest('[data-bexp-unpick]')
        const same = e.target.closest('[data-bexp-same-plan]')
        const box = (pick || unpick || same) && (pick || unpick || same).closest('[data-bexp-image]')
        if (!box) {
            return
        }
        const key = box.dataset.bexpImage
        if (same) {
            emptyPlans(box).forEach(function (other) {
                images[other.dataset.bexpImage] = { id: images[key].id, url: images[key].url }
            })
            dirty = true
            renderPlans(box)
            box.querySelector('[data-bexp-pick]').focus()
            return
        }
        if (unpick) {
            delete images[key]
            renderPlans(box)
            box.querySelector('[data-bexp-pick]').focus()
            return
        }
        if (!window.wp || !wp.media) {
            return
        }
        const frame = wp.media({
            title: box.querySelector('.bexp-wizard__image-label').textContent,
            library: { type: 'image' },
            button: { text: t.use },
            multiple: false
        })
        frame.on('select', function () {
            const a = frame.state().get('selection').first().toJSON()
            const sizes = a.sizes || {}
            images[key] = { id: a.id, url: (sizes.medium || sizes.thumbnail || sizes.full || a).url }
            dirty = true
            renderPlans(box)
        })
        frame.on('close', function () {
            const btn = box.querySelector('[data-bexp-pick]')
            if (btn) {
                btn.focus()
            }
        })
        frame.open()
    })
    // ---------- Strona ----------

    function estateOption() {
        const select = form.elements.estate_id
        return select && select.selectedIndex > 0 ? select.options[select.selectedIndex] : null
    }

    /** Default page title = estate or building name; existing estate with a page → "No page" + a notice. */
    function preparePage() {
        const mode = value('mode')
        const option = mode === 'existing' ? estateOption() : null
        if (!pageTouched && form.elements.page_title) {
            form.elements.page_title.value = mode === 'estate' ? value('estate_name') : (option ? option.textContent.trim() : bname(buildings[0]))
        }
        if (el.existing) {
            const page = option ? option.dataset.page : ''
            el.existing.hidden = !page
            el.existing.textContent = page ? t.existingPage.replace('%s', page) : ''
            const key = option ? option.value : ''
            if (pageDefaultFor !== key && form.elements.page_mode && form.elements.page_mode instanceof RadioNodeList) {
                form.elements.page_mode.value = page ? 'none' : 'new'
                pageDefaultFor = key
                toggleWhen()
            }
        }
    }


    // ---------- Podsumowanie ----------

    /** Images that will be saved (without images of removed buildings / unticked storeys). */
    function usedImages() {
        const out = {}
        if (value('mode') === 'estate' && images.estate_image) {
            out.estate_image = images.estate_image
        }
        active().forEach(function (b) {
            if (images['b' + b.uid]) {
                out['b' + b.uid] = images['b' + b.uid]
            }
            chosenFloors(b).forEach(function (l) {
                if (images['b' + b.uid + '_f' + l]) {
                    out['b' + b.uid + '_f' + l] = images['b' + b.uid + '_f' + l]
                }
            })
        })
        return out
    }

    /** All image slots of the investment: [key, name] – the estate (new), each building's elevation, plans of its ticked storeys. */
    function imageSlots() {
        const slots = []
        if (value('mode') === 'estate') {
            slots.push(['estate_image', t.sumEstateImg])
        }
        active().forEach(function (b) {
            slots.push(['b' + b.uid, t.sumElevation.replace('%s', bname(b))])
            chosenFloors(b).forEach(function (l) {
                slots.push(['b' + b.uid + '_f' + l, t.sumPlan.replace('%s', (multi() ? bname(b) + ' › ' : '') + floorTitle(b, l))])
            })
        })
        return slots
    }

    /** Summary rows: [label, HTML] – every text in the HTML goes through esc(). */
    function buildSummary() {
        const mode = value('mode')
        const rows = []
        if (mode === 'estate') {
            rows.push([t.sumEstateNew, esc(value('estate_name'))])
        } else if (mode === 'existing') {
            const option = estateOption()
            rows.push([t.sumEstate, esc(option ? option.textContent.trim() : '')])
        }
        const joined = attached()
        if (joined.length) {
            rows.push([t.sumAttached, esc(joined.map(function (c) { return c.dataset.name }).join(', '))])
        }
        // Building: its name, under it the storeys with a label (a bare "1, 0" did not say what the numbers are).
        active().forEach(function (b) {
            rows.push([t.sumBuilding, esc(bname(b)) + '<span class="bexp-wizard__sum-sub">' + esc(t.sumFloors) + ': ' + esc(chosenFloors(b).map(function (l) { return floorTitle(b, l) }).join(', ')) + '</span>'])
        })
        // Images: "Selected 2/3" and which ones are missing.
        const slots = imageSlots()
        const used = usedImages()
        const missing = slots.filter(function (s) { return !used[s[0]] }).map(function (s) { return s[1] })
        const count = slots.length - missing.length
        rows.push([t.sumImages, (count ? esc(t.sumImageCount.replace('%1$d', count).replace('%2$d', slots.length)) : esc(t.sumNoImages)) +
            (count && missing.length ? '<span class="bexp-wizard__sum-sub">' + esc(t.sumMissing.replace('%s', missing.join(', '))) + '</span>' : '')])
        if (value('page_mode') === 'new') {
            rows.push([t.sumPage, '„' + esc(value('page_title')) + '” – ' + esc(value('page_list') ? t.sumWithList : t.sumPlanOnly) + ' ' +
                (value('page_publish') ? '<span class="bexp-wizard__badge is-published">' + esc(t.sumPublished) + '</span>' : '<span class="bexp-wizard__badge">' + esc(t.sumDraft) + '</span>')])
        } else {
            rows.push([t.sumPage, esc(t.sumNoPage)])
        }
        el.summary.innerHTML = rows.map(function (r) {
            return '<dt>' + esc(r[0]) + '</dt><dd>' + r[1] + '</dd>'
        }).join('')
    }

    // ---------- Utworzenie ----------

    function create() {
        const data = new URLSearchParams()
        data.set('action', 'bexp_wizard_create')
        data.set('nonce', cfg.nonce)
        ;['mode', 'estate_name', 'estate_id', 'page_mode', 'page_title', 'page_list', 'page_publish', 'relink'].forEach(function (name) {
            data.set(name, value(name))
        })
        attached().forEach(function (c) {
            data.append('attach[]', c.value)
        })
        const img = usedImages()
        if (img.estate_image) {
            data.set('estate_image', img.estate_image.id)
        }
        active().forEach(function (b, i) {
            const p = 'buildings[' + i + ']'
            data.set(p + '[name]', bname(b))
            data.set(p + '[above]', b.above)
            data.set(p + '[below]', b.below)
            if (img['b' + b.uid]) {
                data.set(p + '[image]', img['b' + b.uid].id)
            }
            chosenFloors(b).forEach(function (l, j) {
                const q = p + '[floors][' + j + ']'
                data.set(q + '[level]', l)
                data.set(q + '[title]', floorTitle(b, l))
                if (img['b' + b.uid + '_f' + l]) {
                    data.set(q + '[image]', img['b' + b.uid + '_f' + l].id)
                }
            })
        })

        busy = true
        el.create.disabled = true
        el.back.disabled = true
        const text = el.create.textContent
        el.create.textContent = t.creating
        el.error.hidden = true
        fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data })
            .then(function (r) { return r.json().catch(function () { return null }) })
            .then(function (res) {
                if (!res || !res.success) {
                    throw new Error(res && res.data && res.data.message ? res.data.message : t.error)
                }
                renderNext(res.data.next || [])
                go(DONE)
            })
            .catch(function (err) {
                fail(err && err.message ? err.message : t.error)
            })
            .then(function () {
                busy = false
                el.create.disabled = false
                el.back.disabled = false
                el.create.textContent = text
            })
    }

    function link(item) {
        return '<a href="' + esc(item.url) + '" target="_blank" rel="noopener">' + esc(item.text) + '</a>' // nowa karta – lista „Co dalej” zostaje otwarta
    }

    /** "What next": a link per line; the page line = its name, a "Draft" badge and two buttons (Wizard::next_steps()). */
    function renderNext(list) {
        el.next_list.innerHTML = list.map(function (item) {
            if (item.buttons) {
                return '<li><span class="bexp-wizard__next-name">' + esc(item.text) + '</span>' +
                    (item.badge ? ' <span class="bexp-wizard__badge">' + esc(item.badge) + '</span>' : '') +
                    '<span class="bexp-wizard__next-buttons">' + item.buttons.map(function (b) {
                        return '<a class="button" href="' + esc(b.url) + '" target="_blank" rel="noopener">' + esc(b.text) + '</a>'
                    }).join(' ') + '</span></li>'
            }
            return '<li>' + link(item) + (item.more ? ' ' + link(item.more) : '') + '</li>'
        }).join('')
    }

    function esc(v) {
        return String(v === undefined || v === null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
        })
    }

    // ?bexp_wizard=1 (after activation, Wizard::url()): the window opens by itself; the parameter leaves the address,
    // so a reload does not open it again.
    const here = new URL(window.location.href)
    if (here.searchParams.get('bexp_wizard') === '1') {
        here.searchParams.delete('bexp_wizard')
        window.history.replaceState(null, '', here.toString())
        open(1, document.querySelector('[data-bexp-wizard-open]'))
    }
})()
