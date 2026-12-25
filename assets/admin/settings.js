/* A link to a setting (e.g. the chips of Estate management: #bexp-focus-prices): scroll to it and light it up for a moment. */
;(function () {
    const id = window.location.hash.slice(1)
    if (id.indexOf('bexp-focus-') !== 0) {
        return
    }
    const target = document.getElementById(id)
    if (!target) {
        return
    }
    window.setTimeout(function () {
        target.scrollIntoView({ block: 'center', behavior: 'smooth' })
        target.classList.add('bexp-flash')
        window.setTimeout(function () { target.classList.remove('bexp-flash') }, 2600)
    }, 150)
})()

/* Windows opened by a button (data-bexp-dialog-open="<dialog id>"), closed by [data-bexp-dialog-close] or Esc
 * (e.g. the text of the selection e-mail – the gear in Estate management). */
;(function () {
    document.querySelectorAll('[data-bexp-dialog-open]').forEach(function (button) {
        const dialog = document.getElementById(button.dataset.bexpDialogOpen)
        if (!dialog || typeof dialog.showModal !== 'function') {
            return
        }
        button.addEventListener('click', function () {
            dialog.showModal()
        })
        dialog.querySelectorAll('[data-bexp-dialog-close]').forEach(function (close) {
            close.addEventListener('click', function () {
                dialog.close()
            })
        })
    })
})()



/* Links that change something at once (Advanced › Uninstall) ask first. */
;(function () {
    document.querySelectorAll('a[data-bexp-confirm-link]').forEach(function (link) {
        link.addEventListener('click', function (e) {
            if (!window.confirm(link.dataset.bexpConfirmLink)) {
                e.preventDefault()
            }
        })
    })
})()

/* Building Explorer – settings page: "Select all" / "Deselect all" in the checklists (filters, columns).
 * Disabled fields (e.g. "Unit" – always in the table) stay unchanged. */
;(function () {
    document.querySelectorAll('.bexp-settings-checks').forEach(function (fieldset) {
        const bar = fieldset.querySelector('.bexp-settings-checks__all')
        if (!bar) {
            return
        }
        bar.hidden = false
        bar.addEventListener('click', function (e) {
            const button = e.target.closest('[data-bexp-check]')
            if (!button) {
                return
            }
            const on = button.dataset.bexpCheck === 'all'
            fieldset.querySelectorAll('input[type="checkbox"]:not(:disabled)').forEach(function (input) {
                input.checked = on
            })
        })
    })
})()

/* Statuses › "Names in other systems": custom names as "Custom" tags with ✕ + an "Add" field (Enter adds too,
 * does not submit the form). Tag = hidden field [aliases][]; the add field has the same name too – typed but not added
 * is saved with the form. Duplicates within a status are skipped (case-insensitive); conflicts with other statuses
 * are rejected on save (warning). Names without ✕ are read-only (no ✕). */
;(function () {
    document.querySelectorAll('.bexp-aliases').forEach(function (box) {
        const own = box.querySelector('.bexp-aliases__own')
        const input = box.querySelector('.bexp-aliases__input')
        const button = box.querySelector('.bexp-aliases__button')
        if (!own || !input || !button) {
            return
        }
        button.hidden = false
        const norm = function (text) {
            return text.trim().toLocaleLowerCase()
        }
        const existing = function () {
            return Array.from(own.querySelectorAll('input[type="hidden"]')).map(function (field) {
                return norm(field.value)
            })
        }
        const chip = function (name) {
            const item = document.createElement('span')
            item.className = 'bexp-status-names__chip is-own'
            item.append(name)
            const field = document.createElement('input')
            field.type = 'hidden'
            field.name = input.dataset.name
            field.value = name
            const remove = document.createElement('button')
            remove.type = 'button'
            remove.className = 'bexp-aliases__remove'
            remove.setAttribute('aria-label', (box.dataset.removeLabel || '%s').replace('%s', name))
            remove.textContent = '×'
            item.append(field, remove)
            return item
        }
        const add = function () {
            const names = input.value.split(/[,;]+/).map(function (name) {
                return name.trim().slice(0, 60)
            }).filter(Boolean)
            names.forEach(function (name) {
                if (!existing().includes(norm(name))) {
                    own.append(chip(name))
                }
            })
            own.hidden = !own.querySelector('.bexp-status-names__chip')
            input.value = ''
            input.focus()
        }
        button.addEventListener('click', add)
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault()
                add()
            }
        })
        own.addEventListener('click', function (e) {
            const remove = e.target.closest('.bexp-aliases__remove')
            if (!remove) {
                return
            }
            remove.closest('.bexp-status-names__chip').remove()
            own.hidden = !own.querySelector('.bexp-status-names__chip')
            input.focus()
        })
    })
})()

/*
 * Unit enquiries (Settings › General): the CF7 form list fills the shortcode field (only that is saved);
 * "Other plugin" shows a field to type it in. PHP notes concern the saved form – they disappear after the choice changes,
 * and the "no bexp-unit field" warning is shown live from the option's data-ok. "Copy" buttons at the CF7 templates.
 */
;(function () {
    const box = document.querySelector('[data-bexp-contact-form]')
    const pick = box && box.querySelector('.bexp-contact-form__pick')
    if (pick) {
        const custom = box.querySelector('.bexp-contact-form__custom')
        const input = custom.querySelector('input')
        const nofield = box.querySelector('.bexp-contact-form__nofield')
        const issues = box.querySelector('.bexp-contact-form__issues')
        const update = function (changed) {
            const isCustom = pick.value === 'custom'
            custom.hidden = !isCustom
            if (changed) {
                if (!isCustom) {
                    input.value = pick.value
                } else if (pick.querySelector('optgroup option[value="' + CSS.escape(input.value) + '"]') || input.value === '') {
                    input.value = ''
                    input.focus()
                }
                if (issues) {
                    issues.hidden = true
                }
            }
            const option = pick.options[pick.selectedIndex]
            nofield.hidden = !changed || isCustom || !option || option.value === '' || option.dataset.ok === '1'
        }
        pick.addEventListener('change', function () {
            update(true)
        })
        update(false)
    }

    // Form or contact text: only the parts of the chosen one are shown.
    const modes = document.querySelectorAll('input[name$="[contact_mode]"]')
    const showMode = function () {
        const checked = document.querySelector('input[name$="[contact_mode]"]:checked')
        const mode = checked ? checked.value : 'form'
        document.querySelectorAll('[data-bexp-contact-when]').forEach(function (part) {
            part.hidden = part.dataset.bexpContactWhen !== mode
        })
    }
    modes.forEach(function (radio) { radio.addEventListener('change', showMode) })

    document.querySelectorAll('.bexp-copy__button').forEach(function (button) {
        const label = button.textContent
        button.addEventListener('click', function () {
            const text = button.closest('.bexp-copy').querySelector('.bexp-copy__text')
            const done = function () {
                button.textContent = button.dataset.copied || label
                setTimeout(function () {
                    button.textContent = label
                }, 1800)
            }
            // Fallback (no https / clipboard refused): selection + execCommand; when that fails too – the text stays selected for Ctrl+C.
            const fallback = function () {
                text.focus()
                text.select()
                let ok = false
                try {
                    ok = document.execCommand('copy')
                } catch (e) {
                    ok = false
                }
                if (ok) {
                    done()
                }
            }
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text.value).then(done, fallback)
            } else {
                fallback()
            }
        })
    })
})()

// Units list › List splitting: "Units per page" hidden with "All at once" (an option that does not apply to the choice).
;(function () {
    const field = document.querySelector('[data-bexp-per-page]')
    if (!field) {
        return
    }
    document.addEventListener('change', function (e) {
        if (e.target.matches('[data-bexp-pagination]')) {
            field.hidden = e.target.value === 'none'
        }
    })
})()

// General › Number format: "As in the site language (…)" and an example by the chosen site language and separators;
// a thousands separator same as the decimal one is unavailable (the site would put a space in its place anyway).
;(function () {
    const box = document.querySelector('[data-bexp-number-format]')
    if (!box) {
        return
    }
    const defaults = JSON.parse(box.dataset.bexpNumberFormat || '{}')
    const language = document.getElementById('bexp-front_language')
    const thousands = box.querySelector('[data-bexp-number="thousands"]')
    const decimal = box.querySelector('[data-bexp-number="decimal"]')
    const example = box.querySelector('[data-bexp-number-example]')

    function format(value, decimals, sep) {
        const parts = value.toFixed(decimals).split('.')
        const whole = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, sep.thousands)
        return whole + (parts[1] ? sep.decimal + parts[1] : '')
    }

    function chosen(select) {
        const option = select.options[select.selectedIndex]
        return option && option.value !== '' ? option.dataset.char : null
    }

    function update() {
        const lang = defaults[language ? language.value : ''] || defaults[''] || { thousands: ',', decimal: '.' }
        const first = function (select, text) {
            select.options[0].textContent = select.options[0].dataset.template.replace('%s', text)
        }
        first(thousands, format(548250, 0, { thousands: lang.thousands, decimal: '.' }))
        first(decimal, format(54.3, 2, { thousands: '', decimal: lang.decimal }))

        const sep = { thousands: chosen(thousands), decimal: chosen(decimal) }
        if (sep.thousands === null) sep.thousands = lang.thousands
        if (sep.decimal === null) sep.decimal = lang.decimal
        Array.prototype.forEach.call(thousands.options, function (option) {
            option.disabled = option.value !== '' && option.dataset.char === sep.decimal
        })
        if (sep.thousands === sep.decimal) {
            sep.thousands = ' '
        }
        example.textContent = format(548250.5, 2, sep) + ' ' + box.dataset.currency + ' · ' + format(54.3, 2, sep) + ' m²'
    }

    ;[language, thousands, decimal].forEach(function (el) {
        if (el) el.addEventListener('change', update)
    })
    update()
})()

/* Fields that make sense only with a checkbox ticked (data-bexp-needs="<name>" = the [<name>] checkbox): hidden otherwise. */
;(function () {
    document.querySelectorAll('[data-bexp-needs]').forEach(function (field) {
        const form = field.closest('form')
        const box = form && form.querySelector('input[type="checkbox"][name$="[' + field.dataset.bexpNeeds + ']"]')
        if (!box) {
            return
        }
        const sync = function () { field.hidden = !box.checked }
        box.addEventListener('change', sync)
        sync()
    })
})()

/* Confirmation before something sensitive goes public (prices, price history, prices of sold units).
 * A checkbox with data-bexp-consent opens a window; "Confirm" (needs the tick) adds a hidden consent[key] field
 * to the form, "Cancel" puts the checkbox back. The server checks the field again (Consent, Admin\Settings::sanitize). */
;(function () {
    const dialog = document.getElementById('bexp-consent')
    const source = document.getElementById('bexp-consent-texts')
    const boxes = document.querySelectorAll('[data-bexp-consent]')
    if (!dialog || !source || !boxes.length) {
        return
    }
    const texts = JSON.parse(source.textContent)
    const check = document.getElementById('bexp-consent-check')
    const ok = dialog.querySelector('[data-bexp-consent-ok]')
    const deps = document.querySelector('[data-bexp-consent-deps]')
    const note = document.querySelector('[data-bexp-consent-off]')
    let current = null

    const syncPrices = function () {
        const prices = document.querySelector('[data-bexp-consent="prices"]')
        if (deps && prices) {
            deps.hidden = !prices.checked
        }
        if (note && prices) {
            note.hidden = prices.checked
        }
        // The list preview (Lista lokali): note + dimmed price parts while prices are off.
        const listNote = document.querySelector('[data-bexp-prices-off]')
        if (listNote && prices) {
            listNote.hidden = prices.checked
        }
        document.querySelectorAll('.bexp-lp').forEach(function (sketch) {
            sketch.classList.toggle('is-prices-off', !!prices && !prices.checked)
        })
        // Plan / unit card previews (same-origin frames): the class on their <body> dims the prices.
        document.querySelectorAll('.bexp-appearance__frame').forEach(function (frame) {
            try {
                if (prices && frame.contentDocument && frame.contentDocument.body) {
                    frame.contentDocument.body.classList.toggle('is-prices-off', !prices.checked)
                }
            } catch (e) {}
        })
    }
    const field = function (box) {
        return box.form.querySelector('input[type="hidden"][data-bexp-consent-field="' + box.dataset.bexpConsent + '"]')
    }
    const flag = function (box) {
        // The sold-prices box means "hide": making prices public = unticking it.
        return box.dataset.bexpConsentWhen === 'off' ? !box.checked : box.checked
    }
    const undo = function (box) {
        box.checked = !box.checked
        syncPrices()
    }

    boxes.forEach(function (box) {
        const initial = flag(box)
        box.addEventListener('change', function () {
            const key = box.dataset.bexpConsent
            const stale = field(box)
            if (!flag(box) || initial) {
                // Going private again (or the setting was public already): nothing to confirm.
                if (stale) {
                    stale.remove()
                }
                syncPrices()
                return
            }
            if (stale) {
                syncPrices()
                return
            }
            current = box
            dialog.querySelector('.bexp-consent__title').textContent = texts[key][0]
            dialog.querySelector('.bexp-consent__text').textContent = texts[key][1]
            check.checked = false
            ok.setAttribute('aria-disabled', 'true')
            error.textContent = ''
            dialog.showModal()
        })
    })
    // "Confirm" stays clickable (a disabled button gave no answer at all): without the tick it says what is missing.
    const error = dialog.querySelector('.bexp-consent__error')
    check.addEventListener('change', function () {
        ok.setAttribute('aria-disabled', check.checked ? 'false' : 'true')
        if (check.checked) {
            error.textContent = ''
        }
    })
    ok.addEventListener('click', function () {
        if (!check.checked) {
            error.textContent = dialog.dataset.needTick || ''
            check.focus()
            return
        }
        const hidden = document.createElement('input')
        hidden.type = 'hidden'
        hidden.name = current.name.replace(/\[[^\]]+\]$/, '') + '[consent][' + current.dataset.bexpConsent + ']'
        hidden.value = '1'
        hidden.dataset.bexpConsentField = current.dataset.bexpConsent
        current.form.appendChild(hidden)
        current = null
        dialog.close('ok')
        syncPrices()
    })
    dialog.querySelector('[data-bexp-consent-cancel]').addEventListener('click', function () {
        dialog.close('cancel')
    })
    dialog.addEventListener('close', function () {
        if (current) {
            undo(current)
            current = null
        }
    })
})()

/* Save button active only after a change (Settings page, one form for the tabs Start … Advanced).
 * - the state of the form (all named fields) is remembered after the page has loaded and compared on every input / change
 * - changed back by hand = the button is disabled again; the label next to it tells the state
 * - leaving the page with unsaved changes asks for confirmation (not when saving)
 * - the template picker saves in the background (appearance.js) and calls window.bexpSettingsDirty.reset() */
;(function initDirtyState() {
    const bar = document.querySelector('[data-bexp-save-bar]')
    const form = bar ? bar.closest('form') : null
    if (!form) {
        return
    }
    const button = bar.querySelector('input[type="submit"], button[type="submit"]')
    const label = bar.querySelector('[data-bexp-dirty-label]')
    let baseline = null
    let dirty = false
    let submitting = false

    function snapshot() {
        if (window.tinyMCE && window.tinyMCE.triggerSave) {
            window.tinyMCE.triggerSave() // editors write their text to the textarea
        }
        const parts = []
        new FormData(form).forEach(function (value, key) {
            if (typeof value === 'string') {
                parts.push(key + '=' + value)
            }
        })
        return parts.join('&')
    }
    function render() {
        if (button) {
            button.disabled = !dirty
        }
        if (label) {
            label.textContent = dirty ? label.dataset.dirty : label.dataset.clean
            label.classList.toggle('is-dirty', dirty)
        }
    }
    function check() {
        if (baseline === null) {
            return
        }
        dirty = snapshot() !== baseline
        render()
    }
    function reset() {
        baseline = snapshot()
        dirty = false
        render()
    }
    window.bexpSettingsDirty = { reset: reset, check: check }

    // Disabled until the page has finished loading and the scripts set their starting values (and the editors started).
    render()
    window.addEventListener('load', function () {
        window.setTimeout(reset, 600)
    })
    form.addEventListener('input', check)
    form.addEventListener('change', check)
    form.addEventListener('click', function () {
        window.setTimeout(check, 0) // buttons that change a field (e.g. “Select all”, tags ✕)
    })
    form.addEventListener('submit', function () {
        submitting = true
    })
    window.addEventListener('beforeunload', function (e) {
        if (dirty && !submitting) {
            e.preventDefault()
            e.returnValue = ''
        }
    })
})()



