/* Building Explorer – Settings: colors and previews (tabs Color templates, Plan, Units list, Unit card).
 *
 * Templates (Color templates): choosing another template asks first ("all your colors will be replaced"), then fills
 * the values of the template into every field ([data-key], also in the other tabs of the same form) and saves the form.
 * Any single change → after saving it is the one custom template (Appearance::save on the server).
 *
 * Color dots: every color field sits in a small window (.bexp-spot__pop) opened from its name below the preview
 * (.bexp-spot__chip) or from a dot placed on the matching element of the preview (data-target – CSS selector). Dots live in
 * one fixed layer above the page (.bexp-pins) and follow scrolling of the page and of the frame.
 *
 * Previews: Plan and Unit card – a frame with only the plugin view (?bexp_preview=1&bexp_view=plan|unit – no theme, global
 * settings; Appearance::render_preview). After every change the
 * frame gets a <style> with the current --bexp-* variables, each part on its own elements (data-bexp-scope → scopes from
 * Appearance::SCOPES), and the plan variables (--bexp-area, --bexp-dot, highlighting) on .bexp-viewer. The preview is
 * "locked": links leaving the page and form submissions are blocked. Units list – the sketch in the tab (list-preview.js).
 * The frames are on the same domain – no postMessage. */
(function () {
    const look = document.querySelector('.bexp-look')
    const form = look ? look.closest('form') : document.querySelector('.bexp-settings form[action="options.php"]')
    if (!form) {
        return
    }
    const templates = look ? JSON.parse((look.querySelector('.bexp-look__templates') || {}).textContent || '{}') : {}
    const scopes = look ? JSON.parse(look.dataset.scopes || '{}') : {}
    const undoLabel = look ? look.dataset.undoLabel || '' : ''
    const inputs = form.querySelectorAll('[data-key]')
    const scoped = form.querySelectorAll('[data-bexp-scope]')
    const rootInputs = form.querySelectorAll('[data-bexp-root-var]')
    const radios = form.querySelectorAll('input[type="radio"][name$="[appearance_template]"]')

    /* ---------- Templates ---------- */

    function activeKey() {
        const checked = form.querySelector('input[type="radio"][name$="[appearance_template]"]:checked')
        return checked ? checked.value : Object.keys(templates)[0]
    }

    function templateValue(input, template) {
        template = template === undefined ? templates[activeKey()] : template
        return template ? template.values[input.dataset.key] : undefined
    }

    function sameValue(input, value) {
        if (value === undefined) {
            return true
        }
        return input.type === 'range'
            ? Math.abs(parseFloat(input.value) - parseFloat(value)) < 0.0001
            : String(input.value).toLowerCase() === String(value).toLowerCase()
    }

    function setValue(input, value) {
        if (value !== undefined) {
            input.value = value
        }
    }

    // "↺" at every field – visible when the value differs from the chosen template.
    if (look) {
        inputs.forEach(function (input) {
            if (input.type === 'hidden') {
                return // base colors of a template (no dot) – changed only by choosing a template
            }
            const undo = document.createElement('button')
            undo.type = 'button'
            undo.className = 'button-link bexp-appearance__undo'
            undo.textContent = '↺'
            undo.title = undoLabel
            undo.setAttribute('aria-label', undoLabel)
            undo.hidden = true
            undo.addEventListener('click', function () {
                setValue(input, templateValue(input))
                input.dispatchEvent(new Event('input', { bubbles: true }))
                input.focus()
            })
            const after = input.parentNode.querySelector('.bexp-appearance__value') || input
            after.insertAdjacentElement('afterend', undo)
            input.bexpUndo = undo
        })
    }

    // The elements around a field – looked up once (refresh() runs on every color change).
    function partsOf(input) {
        if (!input.bexpParts) {
            const spot = input.closest('.bexp-spot')
            input.bexpParts = {
                out: input.parentNode.querySelector('.bexp-appearance__value'),
                row: input.closest('.bexp-color, .bexp-range'),
                spot: spot,
                swatch: spot ? spot.querySelector('.bexp-spot__swatch') : null
            }
        }
        return input.bexpParts
    }

    function showValue(input) {
        const out = partsOf(input).out
        if (out) {
            out.textContent = input.type === 'range' ? parseFloat(input.value) + ' ' + (input.dataset.unit || '') : input.value
        }
    }

    function showField(input, template) {
        const parts = partsOf(input)
        showValue(input)
        const same = sameValue(input, templateValue(input, template || null))
        if (input.bexpUndo) {
            input.bexpUndo.hidden = same
        }
        if (parts.row) {
            parts.row.classList.toggle('is-changed', !same)
        }
        if (parts.spot) {
            parts.spot.classList.toggle('is-changed', !same)
            parts.swatch.style.background = input.value
            if (parts.spot.bexpPin) {
                parts.spot.bexpPin.style.background = input.value
            }
        }
        if (same) {
            changedFields.delete(input)
        } else {
            changedFields.add(input)
        }
    }

    // only = one field changed (typing / dragging a color): just that field; otherwise all of them.
    const changedFields = new Set()
    function refresh(only) {
        const active = templates[activeKey()]
        if (only) {
            showField(only, active)
        } else {
            inputs.forEach(function (input) {
                input.bexpLast = input.value
                showField(input, active)
            })
        }
        const changed = changedFields.size
        const template = active || { builtin: true }
        form.querySelectorAll('.bexp-spots__changes').forEach(function (note) {
            note.hidden = changed === 0
            note.textContent = template.builtin ? note.dataset.builtin : note.dataset.custom
        })
        if (!only) {
            form.querySelectorAll('.bexp-template').forEach(function (card) {
                card.classList.toggle('is-active', card.querySelector('input').checked)
            })
            if (typeof syncPickers === 'function') {
                syncPickers()
            }
        }
        queueFrames()
    }

    // Live CSS into the frames at most once per frame (a color picker sends many "input" events while dragging).
    let framesQueued = false
    function queueFrames() {
        if (!framesQueued) {
            framesQueued = true
            window.requestAnimationFrame(function () {
                framesQueued = false
                updateFrames()
            })
        }
    }

    // Links with a question (deleting a template of your own).
    form.querySelectorAll('[data-bexp-confirm]').forEach(function (link) {
        link.addEventListener('click', function (e) {
            if (!window.confirm(link.dataset.bexpConfirm)) {
                e.preventDefault()
            }
        })
    })

    // Another template: confirmation, then all its values into the fields and the form saved at once.
    let chosen = activeKey()
    let applyingTemplate = false
    radios.forEach(function (radio) {
        radio.addEventListener('change', function () {
            const template = templates[radio.value]
            if (!template || radio.value === chosen) {
                return
            }
            if (!window.confirm((look.dataset.confirm || '%s').replace('%s', template.label))) {
                const previous = form.querySelector('input[type="radio"][name$="[appearance_template]"][value="' + chosen + '"]')
                if (previous) {
                    previous.checked = true
                }
                refresh()
                return
            }
            chosen = radio.value
            // The fields change one by one (events), but the previews reload only once – after the save below.
            applyingTemplate = true
            inputs.forEach(function (input) {
                setValue(input, template.values[input.dataset.key])
            })
            setList(template.list)
            refresh()
            form.dispatchEvent(new Event('change')) // the units list sketch redraws with the new colors
            applyingTemplate = false
            window.clearTimeout(reloadTimer)
            saveInBackground()
        })
    })

    // The units list setup of a template into its fields (filters, columns, layout, sorting, splitting); "change" so the
    // sketch and the dependent fields follow.
    function setList(list) {
        if (!list) {
            return
        }
        Object.keys(list).forEach(function (key) {
            const value = list[key]
            let fields = form.querySelectorAll('input[type="checkbox"][name$="[' + key + '][]"]')
            if (Array.isArray(value)) {
                fields.forEach(function (box) {
                    const on = value.indexOf(box.value) !== -1
                    if (box.checked !== on) {
                        box.checked = on
                        box.dispatchEvent(new Event('change', { bubbles: true }))
                    }
                })
                return
            }
            fields = form.querySelectorAll('[name$="[' + key + ']"]:not([type="hidden"])')
            fields.forEach(function (field) {
                let changed = false
                if (field.type === 'checkbox') {
                    changed = field.checked !== !!value
                    field.checked = !!value
                } else if (field.type === 'radio') {
                    changed = field.checked !== (field.value === String(value))
                    field.checked = field.value === String(value)
                } else if (String(field.value) !== String(value)) {
                    field.value = value
                    changed = true
                }
                if (changed) {
                    field.dispatchEvent(new Event('change', { bubbles: true }))
                }
            })
        })
    }

    // Another template = saved in the background (no page reload): the previews shown reload, a short status at the pickers.
    let saving = null
    function saveStatus(text, error) {
        form.querySelectorAll('.bexp-tplpick__status').forEach(function (status) {
            status.textContent = text
            status.classList.toggle('is-error', !!error)
        })
    }
    function saveInBackground() {
        if (window.tinyMCE && window.tinyMCE.triggerSave) {
            window.tinyMCE.triggerSave() // editors in other tabs (contact text) – their current text, not the loaded one
        }
        const data = new FormData(form)
        saveStatus(look.dataset.saving || '…')
        // getAttribute: form.action would be the hidden field named 'action' of the settings form.
        const request = window.fetch(form.getAttribute('action') || 'options.php', { method: 'POST', body: data, credentials: 'same-origin', redirect: 'manual' })
        saving = request
        request.then(function (response) {
            if (saving !== request) {
                return
            }
            // Saved = WordPress redirects back to the settings page (not followed – the page is not needed here).
            if (!response.ok && response.type !== 'opaqueredirect') {
                throw new Error(String(response.status))
            }
            saveStatus(look.dataset.saved || '✓')
            if (window.bexpSettingsDirty) {
                window.bexpSettingsDirty.reset() // everything in the form was just saved
            }
            window.setTimeout(function () {
                if (saving === request) {
                    saveStatus('')
                }
            }, 2500)
            previews.forEach(function (preview) {
                const frame = preview.querySelector('.bexp-appearance__frame')
                if (!frame.getAttribute('src')) {
                    return // a frame of another tab – loads with its page
                }
                reloadFrame(preview, frame)
            })
        }).catch(function () {
            if (saving === request) {
                saveStatus(look.dataset.saveError || '!', true)
            }
        })
    }

    // Template picker in the preview bars: ticks the radio of the Templates tab (that handler asks, fills in and saves).
    const pickers = form.querySelectorAll('[data-bexp-tplpick]')

    function syncPickers() {
        const key = activeKey()
        const template = templates[key]
        pickers.forEach(function (picker) {
            picker.querySelectorAll('[role="option"]').forEach(function (option) {
                option.setAttribute('aria-selected', option.dataset.key === key ? 'true' : 'false')
            })
            if (template) {
                picker.querySelector('.bexp-tplpick__btn .bexp-tplpick__name').textContent = template.label
                const swatches = picker.querySelectorAll('.bexp-tplpick__btn .bexp-tplpick__sw span')
                ;['surface', 'list_tint', 'text_strong', 'accent', 'area_color'].forEach(function (name, i) {
                    if (swatches[i]) {
                        swatches[i].style.background = template.values[name]
                    }
                })
            }
        })
    }

    function closePickers(except) {
        pickers.forEach(function (picker) {
            if (picker !== except) {
                picker.querySelector('.bexp-tplpick__list').hidden = true
                picker.querySelector('.bexp-tplpick__btn').setAttribute('aria-expanded', 'false')
            }
        })
    }

    pickers.forEach(function (picker) {
        const button = picker.querySelector('.bexp-tplpick__btn')
        const list = picker.querySelector('.bexp-tplpick__list')
        const options = Array.prototype.slice.call(list.querySelectorAll('[role="option"]'))

        function open() {
            closePickers(picker)
            list.hidden = false
            button.setAttribute('aria-expanded', 'true')
            const current = list.querySelector('[aria-selected="true"]') || options[0]
            if (current) {
                current.focus()
            }
        }

        function close(focusBack) {
            list.hidden = true
            button.setAttribute('aria-expanded', 'false')
            if (focusBack) {
                button.focus()
            }
        }

        function choose(option) {
            if (!option || option.getAttribute('aria-disabled') === 'true') {
                return
            }
            close(true)
            const radio = form.querySelector('input[type="radio"][name$="[appearance_template]"][value="' + option.dataset.key + '"]')
            if (radio && !radio.checked) {
                radio.checked = true
                radio.dispatchEvent(new Event('change', { bubbles: true }))
            }
            syncPickers()
        }

        button.addEventListener('click', function () {
            if (list.hidden) {
                open()
            } else {
                close(false)
            }
        })
        list.addEventListener('click', function (e) {
            choose(e.target.closest('[role="option"]'))
        })
        list.addEventListener('keydown', function (e) {
            const at = options.indexOf(document.activeElement)
            if (e.key === 'Escape') {
                e.preventDefault()
                e.stopPropagation()
                close(true)
            } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Home' || e.key === 'End') {
                e.preventDefault()
                const next = e.key === 'Home' ? 0 : e.key === 'End' ? options.length - 1 : Math.max(0, Math.min(options.length - 1, at + (e.key === 'ArrowDown' ? 1 : -1)))
                options[next].focus()
            } else if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault()
                choose(document.activeElement)
            } else if (e.key === 'Tab') {
                close(false)
            }
        })
    })
    document.addEventListener('click', function (e) {
        if (!e.target.closest('[data-bexp-tplpick]')) {
            closePickers(null)
        }
    })
    syncPickers()

    /* ---------- Previews (frames) ---------- */

    const previews = Array.prototype.slice.call(form.querySelectorAll('.bexp-appearance__preview'))

    function frameDocument(frame) {
        try {
            return frame && frame.contentDocument && frame.contentDocument.head ? frame.contentDocument : null
        } catch (e) {
            return null // another domain (e.g. a redirect) – preview without live changes
        }
    }

    function cssValue(input) {
        return input.type === 'range' ? parseFloat(input.value) + (input.dataset.unit || '') : input.value
    }

    // Variable value on .bexp-viewer: color as is, checkbox 1/0, slider × data-scale (opacity % → 0–1).
    function rootValue(input) {
        if (input.type === 'checkbox') {
            return input.checked ? '1' : '0'
        }
        return input.dataset.scale ? String(parseFloat(input.value) * parseFloat(input.dataset.scale)) : input.value
    }

    // Variables of every part on its own elements (as Appearance::css_for on the site).
    function liveCss() {
        const groups = {}
        scoped.forEach(function (input) {
            const group = input.dataset.bexpScope
            groups[group] = (groups[group] || '') + input.dataset.bexpVar + ': ' + cssValue(input) + '; '
        })
        return Object.keys(groups).map(function (group) {
            return scopes[group] ? scopes[group] + ' { ' + groups[group] + '}' : ''
        }).join('\n')
    }

    function updateFrames() {
        const css = liveCss()
        previews.forEach(function (preview) {
            const doc = frameDocument(preview.querySelector('.bexp-appearance__frame'))
            if (!doc) {
                return
            }
            let style = doc.getElementById('bexp-appearance-live')
            if (!style) {
                style = doc.createElement('style')
                style.id = 'bexp-appearance-live'
            }
            // "Edit" leads to the admin – hidden in the preview; the element under a dot – outlined while pointing at the dot.
            style.textContent = css + '\n.bexp-unit__edit, .bexp-viewer__edit { display: none !important; }' +
                '\n.bexp-spot-target { outline: 2px dashed #2271b1 !important; outline-offset: 2px !important; }'
            doc.head.appendChild(style) // always at the end – wins over the page's saved style
            doc.querySelectorAll('.bexp-viewer').forEach(function (viewer) {
                rootInputs.forEach(function (input) {
                    viewer.style.setProperty(input.dataset.bexpRootVar, rootValue(input))
                })
            })
        })
        schedule(true)
    }

    // Segments that mirror a hidden select (outline width of the highlight layers): a click sets the select (the saved field,
    // its change goes on as before), a change of the select (template, script) marks the segment.
    form.querySelectorAll('[data-bexp-mirror]').forEach(function (segment) {
        const select = document.getElementById(segment.dataset.bexpMirror)
        if (!select) {
            return
        }
        segment.addEventListener('change', function (e) {
            if (e.target.type === 'radio' && select.value !== e.target.value) {
                select.value = e.target.value
                select.dispatchEvent(new Event('change', { bubbles: true }))
            }
            e.stopPropagation() // the mirror itself is no setting
        })
        select.addEventListener('change', function () {
            segment.querySelectorAll('input[type="radio"]').forEach(function (radio) {
                radio.checked = radio.value === select.value
            })
        })
    })

    // Always-on highlighting: off – opacity hidden (does not apply), "only on hover" instead.
    function updateHighlight() {
        form.querySelectorAll('[data-bexp-highlight]').forEach(function (row) {
            const on = row.querySelector('input[type="checkbox"]').checked
            row.querySelector('.bexp-highlight__fill').hidden = !on
            row.querySelector('.bexp-highlight__off').hidden = on
            row.querySelectorAll('input[type="range"]').forEach(function (range) {
                const output = row.querySelector('output[for="' + range.id + '"]')
                if (output) {
                    output.textContent = range.value + ' %'
                }
            })
        })
    }

    // Plan settings (floor navigation, highlighting, counters) are changed by the server – the plan preview reloads with them
    // in the URL (bexp_plan[…], administrator preview only, nothing is saved).
    // Options of one floor navigation look only (e.g. the shape of the dots): hidden when another look is chosen.
    const floorNavOnly = form.querySelectorAll('[data-bexp-if-floor-nav]')
    function syncFloorNavOnly() {
        const chosen = form.querySelector('input[name$="[floor_nav]"]:checked')
        floorNavOnly.forEach(function (box) {
            box.hidden = !chosen || chosen.value !== box.dataset.bexpIfFloorNav
        })
    }
    if (floorNavOnly.length) {
        form.querySelectorAll('input[name$="[floor_nav]"]').forEach(function (input) {
            input.addEventListener('change', syncFloorNavOnly)
        })
        syncFloorNavOnly()
    }

    const planSettings = form.querySelectorAll('[data-bexp-preview-setting]')
    const planPreview = form.querySelector('[data-bexp-preview="plan"]')

    // The preview a setting belongs to: the one in the same card (option windows of the unit card…), otherwise the plan.
    function previewOf(input) {
        const card = input.closest('.bexp-card')
        return (card && card.querySelector('[data-bexp-preview]')) || planPreview
    }

    // Reloads a preview frame at the level (#hash) it shows now. The same address + a hash would only be a jump inside the page
    // (no load event – the loader would stay on forever), so then the page itself is reloaded.
    function reloadFrame(preview, frame) {
        const doc = frameDocument(frame)
        const hash = doc ? doc.defaultView.location.hash : ''
        const url = previewUrl(preview)
        setLoading(preview, true)
        if (doc && hash && doc.defaultView.location.href.split('#')[0] === new URL(url, window.location.href).href) {
            doc.defaultView.location.reload()
            return
        }
        frame.src = url + hash
    }

    function previewUrl(preview) {
        const url = (preview.querySelector('.bexp-appearance__frame').getAttribute('src') || '').split('#')[0] // the level (#bexp-ID) is added by the caller
        const own = Array.prototype.filter.call(planSettings, function (input) { return previewOf(input) === preview })
        if (!own.length) {
            return url
        }
        const target = new URL(url, window.location.href)
        own.forEach(function (input) {
            const key = 'bexp_plan[' + input.dataset.bexpPreviewSetting + ']'
            if (input.type === 'checkbox') {
                target.searchParams.set(key, input.checked ? '1' : '0')
            } else if (input.checked) {
                target.searchParams.set(key, input.value)
            }
        })
        return target.toString()
    }

    // Several quick changes (a few boxes in the table) = one reload, after a short pause.
    let reloadTimer = 0
    planSettings.forEach(function (input) {
        input.addEventListener('change', function () {
            const preview = previewOf(input)
            if (!preview || applyingTemplate) {
                return
            }
            window.clearTimeout(reloadTimer)
            reloadTimer = window.setTimeout(function () {
                // The same level after the reload (#bexp-ID of the floor / building) – the open color window keeps its dot.
                const frame = preview.querySelector('.bexp-appearance__frame')
                reloadFrame(preview, frame)
            }, 600)
        })
    })

    // "On hover" slider: while it is held / moved, the areas of its type in the plan preview look hovered (is-hover, as
    // viewer.js sets it), so the value is seen at once; shortly after letting go they go back to normal.
    let hoverTimer = 0
    let hovered = []
    let holding = false
    function showHover(type) {
        window.clearTimeout(hoverTimer)
        const doc = planPreview ? frameDocument(planPreview.querySelector('.bexp-appearance__frame')) : null
        if (doc) {
            // Every move again – the plan itself removes is-hover when the mouse leaves an area.
            endHover()
            hovered = Array.prototype.slice.call(doc.querySelectorAll('.bexp-viewer__shape.is-' + type))
            hovered.forEach(function (el) { el.classList.add('is-hover') })
        }
        if (!holding) {
            hoverTimer = window.setTimeout(endHover, 1200) // keyboard: a moment after the last arrow press
        }
    }
    function endHover() {
        window.clearTimeout(hoverTimer)
        hovered.forEach(function (el) { el.classList.remove('is-hover') })
        hovered = []
    }
    form.querySelectorAll('[data-bexp-highlight] input[name$="[hover]"]').forEach(function (range) {
        const type = range.closest('[data-bexp-highlight]').dataset.bexpHighlight
        range.addEventListener('pointerdown', function () {
            holding = true
            showHover(type)
        })
        range.addEventListener('input', function () { showHover(type) })
        range.addEventListener('blur', endHover)
    })
    document.addEventListener('pointerup', function () {
        if (holding) {
            holding = false
            window.clearTimeout(hoverTimer)
            hoverTimer = window.setTimeout(endHover, 800)
        }
    })

    // "Locked" preview: no leaving the page (admin, other pages) and no form submissions.
    function lockFrame(preview) {
        const frame = preview.querySelector('.bexp-appearance__frame')
        const doc = frameDocument(frame)
        if (!doc) {
            return
        }
        const win = doc.defaultView
        if (win.location.href === 'about:blank') {
            return // not loaded yet – lockFrame() runs again on its "load"
        }
        // A page outside the preview (e.g. the admin after a redirect) – back to the preview page.
        if (win.location.pathname.indexOf('/wp-admin') === 0 || win.location.search.indexOf('bexp_preview=1') === -1) {
            setLoading(preview, true)
            frame.src = previewUrl(preview)
            return
        }
        if (win.bexpPreviewLocked) {
            return
        }
        win.bexpPreviewLocked = true
        // At the end of bubbling (window) – the page scripts (unit window, photo zoom) have already handled their links.
        win.addEventListener('click', function (e) {
            const link = e.target.closest && e.target.closest('a[href]')
            if (!link || e.defaultPrevented) {
                return
            }
            const url = new URL(link.href, win.location.href)
            const samePage = url.origin === win.location.origin && url.pathname === win.location.pathname && url.search === win.location.search
            if (!samePage) {
                e.preventDefault()
            }
        })
        win.addEventListener('submit', function (e) {
            e.preventDefault()
            e.stopImmediatePropagation()
        }, true)
        // Dots follow scrolling inside the frame; Esc in the frame closes the color window / the zoom.
        win.addEventListener('scroll', schedule, { passive: true })
        win.addEventListener('resize', scheduleFull)
        // A click in the preview (e.g. entering a building) or going back a level: the color window closes (its element may be
        // gone) and the dots move to the new elements at once.
        const leave = function () {
            closePop(false)
            scheduleFull()
        }
        win.addEventListener('click', leave)
        win.addEventListener('popstate', leave)
        doc.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' || e.defaultPrevented) {
                return
            }
            if (openSpot) {
                closePop(true)
            } else if (!doc.querySelector('.bexp-modal.is-open, dialog[open]')) {
                onKey(e) // the unit window in the preview closes with its own Esc – then the zoom stays
            }
        })
    }

    // Loader over the frame while the whole preview reloads (it covers exactly the frame, also when zoomed).
    function setLoading(preview, on) {
        const box = preview.querySelector('.bexp-appearance__loading')
        if (!box) {
            return
        }
        const frame = preview.querySelector('.bexp-appearance__frame')
        // Only the vertical box is copied (the frame spans the full width); nothing fixed stays after loading.
        box.style.top = on && frame.offsetWidth ? frame.offsetTop + 'px' : ''
        box.style.bottom = on && frame.offsetWidth ? (preview.clientHeight - frame.offsetTop - frame.offsetHeight) + 'px' : ''
        box.classList.toggle('is-on', on)
        preview.classList.toggle('is-loading', on)
        // The dots are in a layer above the page – hidden while a preview reloads (they would sit above the loader).
        const pins = document.querySelector('.bexp-pins')
        if (pins) {
            pins.classList.toggle('is-loading', !!form.querySelector('.bexp-appearance__preview.is-loading, [data-bexp-preview].is-loading'))
        }
    }

    previews.forEach(function (preview) {
        const frame = preview.querySelector('.bexp-appearance__frame')
        setLoading(preview, !!frame.getAttribute('src')) // a frame of another tab (data-src) does not load here
        const ready = frameDocument(frame)
        if (ready && ready.readyState === 'complete' && ready.defaultView.location.href !== 'about:blank') {
            setLoading(preview, false) // loaded before this script
        }
        frame.addEventListener('load', function () {
            setLoading(preview, false)
            lockFrame(preview)
            updateFrames()
            // A color window opened from a dot whose element is gone after the reload – closed.
            window.setTimeout(function () {
                layout(true)
                if (openSpot && openSpot.bexpGroup.frame === frame && openFrom === openSpot.bexpPin && openSpot.bexpPin.hidden) {
                    closePop(false)
                }
            }, 800)
        })
        lockFrame(preview)
    })

    /* ---------- Zoomed preview ---------- */

    // The same frame becomes a layer above the screen (is-zoomed class) – moving the <iframe> in the DOM would reload
    // the page, so it stays in place and the preview state (open unit window, live changes) is kept. The units list sketch
    // (.bexp-lp-zoom) zooms the same way.
    let zoomed = null
    let backdrop = null
    const zoomables = previews.concat(Array.prototype.slice.call(form.querySelectorAll('.bexp-lp-zoom')))

    function setZoom(preview, on) {
        const zoomButton = preview.querySelector('[data-bexp-preview-zoom]')
        const closeButton = preview.querySelector('[data-bexp-preview-close]')
        const frame = preview.querySelector('.bexp-appearance__frame')
        preview.classList.toggle('is-zoomed', on)
        document.body.classList.toggle('bexp-preview-zoomed', on)
        zoomButton.setAttribute('aria-expanded', on ? 'true' : 'false')
        zoomButton.hidden = on
        closeButton.hidden = !on
        zoomed = on ? preview : null
        if (on) {
            preview.setAttribute('role', 'dialog')
            preview.setAttribute('aria-modal', 'true')
            preview.setAttribute('aria-label', frame ? frame.title : preview.dataset.label || '')
            backdrop = document.createElement('div')
            backdrop.className = 'bexp-appearance__backdrop'
            backdrop.addEventListener('click', function () { setZoom(preview, false) })
            preview.parentNode.insertBefore(backdrop, preview)
            closeButton.focus()
        } else {
            preview.removeAttribute('role')
            preview.removeAttribute('aria-modal')
            preview.removeAttribute('aria-label')
            if (backdrop) {
                backdrop.remove()
                backdrop = null
            }
            zoomButton.focus()
        }
        schedule(true)
    }

    function onKey(e) {
        if (e.key === 'Escape' && zoomed) {
            e.preventDefault()
            setZoom(zoomed, false)
        }
    }

    zoomables.forEach(function (preview) {
        preview.addEventListener('scroll', schedule, { passive: true }) // the zoomed sketch scrolls inside the layer
        const zoomButton = preview.querySelector('[data-bexp-preview-zoom]')
        const closeButton = preview.querySelector('[data-bexp-preview-close]')
        if (zoomButton) {
            zoomButton.addEventListener('click', function () { setZoom(preview, true) })
        }
        if (closeButton) {
            closeButton.addEventListener('click', function () { setZoom(preview, false) })
        }
    })

    // Saving (e.g. another template chosen in a zoomed preview) reloads the page: the zoom comes back after it.
    const ZOOM_KEY = 'bexpZoomedPreview'
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented || !zoomed) {
            return
        }
        try {
            window.sessionStorage.setItem(ZOOM_KEY, JSON.stringify({ i: zoomables.indexOf(zoomed), t: Date.now() }))
        } catch (err) { /* storage off – the page opens without the zoom */ }
    })
    try {
        const saved = JSON.parse(window.sessionStorage.getItem(ZOOM_KEY) || 'null')
        window.sessionStorage.removeItem(ZOOM_KEY)
        const again = saved && Date.now() - saved.t < 60000 ? zoomables[saved.i] : null
        if (again && !again.closest('[hidden]')) {
            window.setTimeout(function () { setZoom(again, true) }, 0) // after the dots below are set up
        }
    } catch (err) { /* nothing saved */ }

    /* ---------- Color dots ---------- */

    const groups = Array.prototype.slice.call(form.querySelectorAll('[data-bexp-spots]')).map(function (box) {
        const group = box.dataset.bexpSpots
        const preview = form.querySelector('[data-bexp-preview="' + group + '"]')
        return {
            box: box,
            spots: Array.prototype.slice.call(box.querySelectorAll('.bexp-spot')),
            // Where the elements are: a frame (plan, unit card) or the sketch on this page (units list).
            frame: preview ? preview.querySelector('.bexp-appearance__frame') : null,
            sketch: group === 'list' ? form.querySelector('.bexp-lp') : null
        }
    })
    const layer = document.createElement('div')
    layer.className = 'bexp-pins'
    document.body.appendChild(layer)
    let openSpot = null
    let openFrom = null
    // Tooltip of the dot under the mouse / focus: the name (+ the color and its value) – one element in the dot layer.
    const tip = document.createElement('div')
    tip.className = 'bexp-pin-tip'
    tip.setAttribute('role', 'tooltip')
    tip.id = 'bexp-pin-tip'
    tip.hidden = true
    layer.appendChild(tip)
    let tipSpot = null

    groups.forEach(function (g) {
        g.spots.forEach(function (spot) {
            // A color dot (field [data-key]) or a highlight layer (data-spot, settings of buildings / floors / units).
            const input = spot.querySelector('[data-key]')
            const label = spot.dataset.label || spot.querySelector('.bexp-spot__name').textContent
            const pin = document.createElement('button')
            pin.type = 'button'
            pin.className = 'bexp-pin' + (input ? '' : (spot.classList.contains('is-option') ? ' is-option' : ' is-layer'))
            pin.dataset.key = input ? input.dataset.key : spot.dataset.spot
            pin.setAttribute('aria-label', label)
            pin.dataset.label = label
            if (input) {
                pin.style.background = input.value
            }
            pin.hidden = true
            layer.appendChild(pin)
            spot.bexpPin = pin
            spot.bexpGroup = g
            pin.addEventListener('click', function () { togglePop(spot, pin) })
            spot.querySelector('.bexp-spot__chip').addEventListener('click', function (e) {
                const chip = e.currentTarget
                if (openSpot === spot) {
                    togglePop(spot, chip)
                    return
                }
                // The window opens next to the dot on the preview (the element is in view now), else below the name.
                reveal(spot).then(function () { togglePop(spot, spot.bexpPin && !spot.bexpPin.hidden ? spot.bexpPin : chip) })
            })
            ;[pin, spot.querySelector('.bexp-spot__chip')].forEach(function (el) {
                el.addEventListener('mouseenter', function () { mark(spot, true) })
                el.addEventListener('mouseleave', function () { mark(spot, false) })
                el.addEventListener('focus', function () { mark(spot, true) })
                el.addEventListener('blur', function () { mark(spot, false) })
            })
            pin.addEventListener('mouseenter', function () { showTip(spot) })
            pin.addEventListener('focus', function () { showTip(spot) })
            pin.addEventListener('mouseleave', hideTip)
            pin.addEventListener('blur', hideTip)
            pin.addEventListener('click', hideTip)
        })
    })

    // Visible elements a dot can sit on (the selector often matches many – e.g. every outline of a building).
    function targetsOf(spot) {
        const g = spot.bexpGroup
        const selector = spot.dataset.target
        const root = selector ? g.sketch || frameDocument(g.frame) : null
        if (!root) {
            return []
        }
        return Array.prototype.filter.call(root.querySelectorAll(selector), function (el) {
            const r = el.getBoundingClientRect()
            return r.width > 0 && r.height > 0
        }).slice(0, 40)
    }

    // Elements for layout(): found once per full pass, without measuring (layout measures them).
    function candidatesOf(spot) {
        const g = spot.bexpGroup
        const selector = spot.dataset.target
        const root = selector ? g.sketch || frameDocument(g.frame) : null
        return root ? Array.prototype.slice.call(root.querySelectorAll(selector), 0, 40) : []
    }

    // The element of the dot: the one chosen by layout() (spread out), else the first visible one.
    function targetOf(spot) {
        if (spot.bexpTarget && spot.bexpTarget.isConnected) {
            return spot.bexpTarget
        }
        return targetsOf(spot)[0] || null
    }

    // A name below the preview: first the preview goes where the element can be seen – the plan to the level with it
    // (estate → buildings, building → floors, floor → units, floor buttons…) – and scrolls to it; then its window opens.
    function reveal(spot) {
        const g = spot.bexpGroup
        const sleep = function (ms) { return new Promise(function (resolve) { window.setTimeout(resolve, ms) }) }
        const waitFor = function (tries) {
            return targetsOf(spot).length || tries <= 0 ? Promise.resolve(targetsOf(spot).length > 0) : sleep(50).then(function () { return waitFor(tries - 1) })
        }
        let found = Promise.resolve(targetsOf(spot).length > 0)
        const doc = g.frame ? frameDocument(g.frame) : null
        const viewerEl = doc ? doc.querySelector('.bexp-viewer') : null
        const viewer = viewerEl ? viewerEl.bexpViewer : null
        if (viewer && viewer.nodes) {
            const nodes = Object.keys(viewer.nodes).map(function (id) { return viewer.nodes[id] })
            const usable = function (n) { return n && n.children && n.children.length && viewer.reachable(n.id) }
            const first = function (type, parent) {
                const node = nodes.find(function (n) { return n.type === type && usable(n) && (!parent || n.parent === parent) })
                return node ? node.id : 0
            }
            // Levels near the current one: its floor (or the first floor of its building), its building, the estate.
            const cur = viewer.nodes[viewer.current] || {}
            const floor = cur.type === 'floor' && usable(cur) ? cur.id : (cur.type === 'building' && first('floor', cur.id)) || first('floor')
            const building = cur.type === 'building' ? cur.id : (cur.type === 'floor' && cur.parent) || first('building')
            // A highlight layer knows its level at once; a color is looked for from the nearest level.
            const levels = { highlight_unit: [floor], highlight_floor: [building], highlight_building: [viewer.rootId], floor_nav: [floor] }[spot.dataset.spot] || [floor, building, viewer.rootId]
            levels.filter(Boolean).forEach(function (id) {
                found = found.then(function (ok) {
                    if (ok || id === viewer.current) {
                        return ok
                    }
                    viewer.go(id)
                    return waitFor(6)
                })
            })
        }
        return found.then(function (ok) {
            if (!ok) {
                return // not in this preview (e.g. a setting that hides it) – the window opens below the name
            }
            spot.bexpTarget = null
            const el = targetsOf(spot)[0]
            if (g.frame) {
                const win = g.frame.contentWindow
                const r = el.getBoundingClientRect()
                if (r.top < 0 || r.bottom > win.innerHeight) {
                    win.scrollBy(0, r.top - win.innerHeight / 3)
                }
                const f = g.frame.getBoundingClientRect()
                if (f.top < 0 || f.top > window.innerHeight - 200) {
                    g.frame.scrollIntoView({ block: 'nearest' })
                }
            } else {
                el.scrollIntoView({ block: 'nearest' })
            }
            layout(true)
        })
    }

    // Pointing at a dot / name outlines every visible element of that color (e.g. all labels), not only the one with the dot.
    function mark(spot, on) {
        const list = on ? targetsOf(spot) : (spot.bexpMarked || [])
        list.forEach(function (el) {
            el.classList.toggle('bexp-spot-target', on)
        })
        spot.bexpMarked = on ? list : []
        spot.bexpPin.classList.toggle('is-hover', on)
    }

    function showTip(spot) {
        const pin = spot.bexpPin
        if (pin.hidden || openSpot === spot) {
            return
        }
        const input = spot.querySelector('[data-key]')
        tip.textContent = ''
        if (input && input.value) {
            const swatch = document.createElement('span')
            swatch.className = 'bexp-pin-tip__swatch'
            swatch.style.background = input.value
            tip.appendChild(swatch)
        }
        const name = document.createElement('span')
        name.className = 'bexp-pin-tip__name'
        name.textContent = pin.dataset.label
        tip.appendChild(name)
        if (input && input.value && input.type !== 'hidden') {
            const value = document.createElement('span')
            value.className = 'bexp-pin-tip__value'
            value.textContent = input.value
            tip.appendChild(value)
        }
        tipSpot = spot
        tip.hidden = false
        pin.setAttribute('aria-describedby', tip.id)
        placeTip()
    }

    function hideTip() {
        if (tipSpot) {
            tipSpot.bexpPin.removeAttribute('aria-describedby')
        }
        tipSpot = null
        tip.hidden = true
    }

    // Above the dot, centered; below it when there is no room; kept inside the window.
    function placeTip() {
        const pin = tipSpot.bexpPin
        if (pin.hidden || openSpot === tipSpot) {
            hideTip()
            return
        }
        const x = pin.bexpX || 0
        const y = pin.bexpY || 0
        const w = tip.offsetWidth
        const h = tip.offsetHeight
        const left = Math.min(window.innerWidth - w - 8, Math.max(8, x - w / 2))
        const above = y - 18 - h
        tip.classList.toggle('is-below', above < 8)
        tip.style.left = Math.round(left) + 'px'
        tip.style.top = Math.round(above < 8 ? y + 18 : above) + 'px'
    }

    // One layout per frame. Scrolling only moves the dots (the elements found before are measured again); a full pass
    // (schedule(true): looking for the elements again) after changes, zoom, resize and once a second.
    let scheduled = false
    let fullPass = true
    function schedule(full) {
        if (full === true) {
            fullPass = true
        }
        if (!scheduled) {
            scheduled = true
            window.requestAnimationFrame(function () {
                scheduled = false
                const full = fullPass
                fullPass = false
                layout(full)
            })
        }
    }
    function scheduleFull() {
        schedule(true)
    }

    // Dots on the elements: in the visible tab only, inside the visible part of the frame / sketch, not on top of each other.
    // Reads first (rectangles), writes at the end – no forced reflows between the dots.
    function layout(full) {
        const placed = []
        const writes = []
        groups.forEach(function (g) {
            const shown = g.box.offsetParent !== null
            // While a preview is zoomed: only its dots, cut to the visible part of the layer (the sketch scrolls inside it,
            // below the bar with "Close") – the dots are above the layer and must not stick out of it.
            const area = shown && (!zoomed || zoomed.contains(g.sketch || g.frame)) ? (g.sketch || g.frame) : null
            let box = area ? area.getBoundingClientRect() : null
            if (box && zoomed && g.sketch) {
                const z = zoomed.getBoundingClientRect()
                const bar = zoomed.querySelector('.bexp-appearance__bar')
                const top = Math.max(box.top, bar ? bar.getBoundingClientRect().bottom : z.top)
                const bottom = Math.min(box.bottom, z.bottom)
                box = bottom - top > 0 ? { top: top, bottom: bottom, left: Math.max(box.left, z.left), right: Math.min(box.right, z.right) } : null
            }
            const offset = g.frame && box ? { x: box.left + g.frame.clientLeft, y: box.top + g.frame.clientTop } : { x: 0, y: 0 }
            g.spots.forEach(function (spot) {
                const pin = spot.bexpPin
                if (full || !spot.bexpList) {
                    spot.bexpList = box ? candidatesOf(spot) : []
                }
                const folded = !!spot.closest('details:not([open])')
                const list = box && !folded ? spot.bexpList.filter(function (el) { return el.isConnected }) : []
                writes.push({ spot: spot, offstage: !!box && !folded && !!spot.dataset.target && !list.length })
                // Dot position on each element: its rectangle on the screen, cut to the visible part of the preview and of the window.
                const points = []
                list.forEach(function (el) {
                    const r = el.getBoundingClientRect()
                    const top = Math.max(offset.y + r.top, box.top, 0)
                    const bottom = Math.min(offset.y + r.bottom, box.bottom, window.innerHeight)
                    const left = Math.max(offset.x + r.left, box.left)
                    const right = Math.min(offset.x + r.right, box.right)
                    if (bottom - top < 4 || right - left < 4) {
                        return // scrolled out of the preview
                    }
                    const center = spot.dataset.anchor === 'center'
                    const x = Math.max(box.left + 10, Math.min(box.right - 10, center ? (left + right) / 2 : left))
                    const y = Math.max(Math.max(box.top, 0) + 10, Math.min(Math.min(box.bottom, window.innerHeight) - 10, center ? (top + bottom) / 2 : top))
                    const near = placed.reduce(function (min, p) { return Math.min(min, Math.hypot(p[0] - x, p[1] - y)) }, Infinity)
                    points.push({ el: el, x: x, y: y, near: near })
                })
                if (!points.length) {
                    spot.bexpTarget = null
                    writes.push({ pin: pin, hidden: true })
                    return
                }
                // An element that already has a dot (e.g. the outline with “Highlight color” and the layer of its type) – this dot
                // goes right next to it. Otherwise not all dots on the first element of each kind: the element farthest from the dots
                // placed so far; the previous choice stays while it is not crowded (dots do not jump while scrolling).
                const shared = points.find(function (p) { return placed.some(function (q) { return q[2] === p.el }) })
                const kept = points.find(function (p) { return p.el === spot.bexpTarget && p.near >= 60 })
                const best = shared || kept || points.reduce(function (a, b) { return b.near > a.near ? b : a })
                spot.bexpTarget = best.el
                let x = best.x
                const y = best.y
                for (let i = 0; i < placed.length; i++) {
                    if (Math.abs(placed[i][0] - x) < 20 && Math.abs(placed[i][1] - y) < 20) {
                        x = placed[i][0] + 22
                        i = -1
                    }
                }
                placed.push([x, y, best.el])
                writes.push({ pin: pin, hidden: false, x: Math.round(x), y: Math.round(y) })
            })
        })
        // Writes – only what changed.
        writes.forEach(function (w) {
            if (w.spot) {
                w.spot.classList.toggle('is-offstage', w.offstage)
                return
            }
            if (w.pin.hidden !== w.hidden) {
                w.pin.hidden = w.hidden
            }
            if (!w.hidden && (w.pin.bexpX !== w.x || w.pin.bexpY !== w.y)) {
                w.pin.bexpX = w.x
                w.pin.bexpY = w.y
                w.pin.style.translate = w.x + 'px ' + w.y + 'px' // with the hover scale: translate first, then scale – the dot stays in place
            }
        })
        layer.classList.toggle('is-above', !!zoomed)
        updateAreaColor()
        if (openSpot) {
            placePop()
        }
        if (tipSpot) {
            placeTip()
        }
    }

    // "Highlight color" is not used where the areas are colored by availability / status: the dot and its name are dimmed
    // (the field stays in the form – it is still saved). Decides the type of the area under the dot (estate: buildings,
    // building: floors, floor: units); with no area in view – only when all three types are colored by status.
    function updateAreaColor() {
        const input = form.querySelector('[data-key="area_color"]')
        const spot = input ? input.closest('.bexp-spot') : null
        if (!spot) {
            return
        }
        const byStatus = function (type) {
            const box = form.querySelector('[name$="[plan_highlight][' + type + '][status]"]')
            return !!box && box.checked
        }
        const el = spot.bexpTarget
        const type = el && el.classList ? ['building', 'floor', 'unit'].find(function (t) { return el.classList.contains('is-' + t) }) : ''
        const off = type ? byStatus(type) : ['building', 'floor', 'unit'].every(byStatus)
        spot.classList.toggle('is-inactive', off)
        if (spot.bexpPin) {
            spot.bexpPin.classList.toggle('is-inactive', off)
        }
    }

    /* Small window with the color field, next to the dot or the name it was opened from. */
    function togglePop(spot, from) {
        if (openSpot === spot && openFrom === from) {
            closePop(true)
            return
        }
        closePop(false)
        openSpot = spot
        openFrom = from
        const pop = spot.querySelector('.bexp-spot__pop')
        pop.hidden = false
        spot.classList.add('is-open')
        // The dot of the open window stands out (the others fade a little) – two dots side by side are told apart.
        spot.bexpPin.classList.add('is-active')
        layer.classList.add('has-active')
        spot.querySelector('.bexp-spot__chip').setAttribute('aria-expanded', 'true')
        placePop()
        const field = pop.querySelector('input:not([type="hidden"]):not(:disabled), select')
        if (field) {
            field.focus()
        }
    }

    // A part folded out inside the window changes its height – keep the window on the screen.
    form.addEventListener('toggle', function (e) {
        if (openSpot && openSpot.contains(e.target)) {
            placePop()
        }
    }, true)

    function placePop() {
        const pop = openSpot.querySelector('.bexp-spot__pop')
        const from = openFrom.hidden || layer.classList.contains('is-off') ? openSpot.querySelector('.bexp-spot__chip') : openFrom
        const r = from.getBoundingClientRect()
        const w = pop.offsetWidth
        const h = pop.offsetHeight
        let left = Math.min(window.innerWidth - w - 8, Math.max(8, r.left))
        let top = r.bottom + 6
        if (top + h > window.innerHeight - 8) {
            top = Math.max(8, r.top - h - 6)
        }
        pop.style.left = left + 'px'
        pop.style.top = top + 'px'
    }

    // "Hide the dots" next to the zoom (every preview): the dot layer off / on – one state for all previews. The names
    // below the previews still open the windows.
    form.querySelectorAll('[data-bexp-pins-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            const off = !layer.classList.contains('is-off')
            layer.classList.toggle('is-off', off)
            if (off && openSpot && openFrom === openSpot.bexpPin) {
                closePop(false)
            }
            form.querySelectorAll('[data-bexp-pins-toggle]').forEach(function (b) {
                const label = off ? b.dataset.show : b.dataset.hide
                b.setAttribute('aria-pressed', off ? 'true' : 'false')
                b.title = label
                b.querySelector('.screen-reader-text').textContent = label
                // pressed (active) = struck-through eye, not pressed = plain eye
                b.querySelector('.is-hide').toggleAttribute('hidden', !off)
                b.querySelector('.is-show').toggleAttribute('hidden', off)
            })
        })
    })

    // All dots off (the eye) – the switches of single kinds of dots do nothing then: dimmed.
    form.querySelectorAll('[data-bexp-pins-toggle]').forEach(function (button) {
        button.addEventListener('click', function () {
            const off = layer.classList.contains('is-off')
            form.querySelectorAll('[data-bexp-more-toggle], [data-bexp-options-toggle]').forEach(function (b) {
                b.disabled = off
            })
        })
    })

    // "Options": dots of the setting windows and highlight layers (not colors) – shown / hidden, one state for all previews.
    const optionToggles = form.querySelectorAll('[data-bexp-options-toggle]')
    optionToggles.forEach(function (button) {
        button.addEventListener('click', function () {
            const off = layer.classList.toggle('no-options')
            optionToggles.forEach(function (b) { b.setAttribute('aria-pressed', off ? 'false' : 'true') })
            if (off && openSpot && openFrom === openSpot.bexpPin && !openSpot.querySelector('[data-key]')) {
                closePop(false)
            }
        })
    })

    function closePop(focusBack) {
        if (!openSpot) {
            return
        }
        const spot = openSpot
        const from = openFrom
        spot.querySelector('.bexp-spot__pop').hidden = true
        spot.classList.remove('is-open')
        spot.bexpPin.classList.remove('is-active')
        layer.classList.remove('has-active')
        spot.querySelector('.bexp-spot__chip').setAttribute('aria-expanded', 'false')
        openSpot = null
        openFrom = null
        if (focusBack && from && !from.hidden) {
            from.focus()
        }
    }

    document.addEventListener('mousedown', function (e) {
        if (openSpot && !openSpot.contains(e.target) && e.target !== openFrom) {
            closePop(false)
        }
    })
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && openSpot) {
            e.preventDefault()
            closePop(true)
            return
        }
        onKey(e)
    })
    // Opening / closing "More options" shows / hides the dots of its colors; the "Element colors" button on the preview bar
    // (usable in the enlarged preview too) does the same and shows the state.
    form.querySelectorAll('.bexp-spots__more').forEach(function (more) {
        const group = more.closest('[data-bexp-spots]').dataset.bexpSpots
        const buttons = form.querySelectorAll('[data-bexp-more-toggle="' + group + '"]')
        more.addEventListener('toggle', function () {
            buttons.forEach(function (b) { b.setAttribute('aria-pressed', more.open ? 'true' : 'false') })
            scheduleFull()
        })
        buttons.forEach(function (b) {
            b.addEventListener('click', function () { more.open = !more.open })
        })
    })
    window.addEventListener('scroll', schedule, { passive: true })
    window.addEventListener('resize', scheduleFull)
    // Tab content, filters in the sketch, a level changed in the preview… – a full re-check once a second (not in a
    // background tab).
    window.setInterval(function () {
        if (!document.hidden) {
            schedule(true)
        }
    }, 1000)

    /* ---------- Changes ---------- */

    // A main color (data-bexp-main) takes along every element of the same part that still has its old value (elements
    // changed one by one keep theirs). The value before the change is kept on each field (bexpLast).
    function follow(main) {
        const before = String(main.bexpLast || '').toLowerCase()
        const now = main.value
        main.bexpLast = now
        if (!before || before === now.toLowerCase()) {
            return false
        }
        let moved = false
        scoped.forEach(function (input) {
            if (input.dataset.bexpInherit === main.dataset.key && input.dataset.bexpScope === main.dataset.bexpScope && String(input.value).toLowerCase() === before) {
                input.value = now
                input.bexpLast = now
                moved = true
            }
        })
        return moved
    }
    inputs.forEach(function (input) { input.bexpLast = input.value })

    function onField(e) {
        if (e.target.matches('[data-bexp-main]') && follow(e.target)) {
            refresh()
        } else if (e.target.matches('[data-key]')) {
            e.target.bexpLast = e.target.value
            refresh(e.target)
        } else if (e.target.matches('[data-bexp-root-var]')) {
            updateHighlight()
            queueFrames()
        }
    }
    form.addEventListener('input', onField)
    // Some browsers send only "change" for a color field – listen to both events.
    form.addEventListener('change', onField)

    updateHighlight()
    refresh()
})()
