/**
 * CSV import in batches: "Import N units" (preview) or "Continue" (interrupted import) -> next batches via AJAX
 * with a progress bar; "Stop" keeps the saved batches. At the end – redirect to the result screen.
 * Without JS the preview form saves everything in one request. Server: Bexp\Admin\Import, UnitImport.
 */
;(function () {
    'use strict'

    var cfg = window.bexpImport
    var progress = document.querySelector('[data-bexp-import-progress]')
    if (!cfg || !progress) {
        return
    }

    var running = false
    var stopped = false
    var starting = null // run start in progress – "Stop" waits for it (otherwise the run would be left without stopping)

    function post(action, data) {
        var body = new FormData()
        body.append('action', action)
        body.append('nonce', cfg.nonce)
        Object.keys(data || {}).forEach(function (key) {
            body.append(key, data[key])
        })
        return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (response) {
                return response.json().catch(function () {
                    return { success: false, data: { message: cfg.i18n.error } }
                })
            })
    }

    function showError(message) {
        running = false
        var notice = document.createElement('div')
        notice.className = 'notice notice-error inline'
        var p = document.createElement('p')
        p.textContent = message || cfg.i18n.error
        notice.appendChild(p)
        progress.prepend(notice)
        var cancel = progress.querySelector('[data-bexp-import-cancel]')
        if (cancel) {
            cancel.disabled = false
        }
    }

    function update(done, total) {
        var bar = progress.querySelector('progress')
        var count = progress.querySelector('[data-bexp-import-count]')
        bar.max = total
        bar.value = done
        count.textContent = cfg.i18n.count.replace('%1$d', done).replace('%2$d', total)
    }

    function finish(url) {
        running = false
        window.location.href = url
    }

    function step(runId, retried) {
        if (stopped) {
            return
        }
        post('bexp_import_step', { run: runId }).then(function (json) {
            if (!json.success) {
                showError(json.data && json.data.message)
                return
            }
            var data = json.data
            if (data.busy) {
                setTimeout(function () { step(runId) }, 1000)
                return
            }
            update(data.done, data.total)
            if (data.status === 'done') {
                finish(data.url)
                return
            }
            step(runId)
        }).catch(function () {
            // Temporary network error – one retry after 3 s; then a message (the import can be finished after reloading).
            if (retried) {
                showError()
                return
            }
            setTimeout(function () { step(runId, true) }, 3000)
        })
    }

    function begin() {
        running = true
        stopped = false
        progress.hidden = false
        progress.querySelectorAll('.notice-error').forEach(function (el) { el.remove() })
    }

    // Preview: "Import N units" – starts the run, the form is not submitted.
    var startButton = document.querySelector('[data-bexp-import-start]')
    if (startButton) {
        startButton.form.addEventListener('submit', function (event) {
            event.preventDefault()
            if (running) {
                return
            }
            var question = startButton.getAttribute('data-bexp-confirm-start')
            if (question && !window.confirm(question)) {
                return
            }
            begin()
            startButton.disabled = true
            var other = document.querySelector('[data-bexp-import-other]')
            if (other) {
                other.hidden = true
            }
            update(0, parseInt(startButton.getAttribute('data-total'), 10) || 0)
            starting = post('bexp_import_start').then(function (json) {
                if (!json.success) {
                    showError(json.data && json.data.message)
                    return
                }
                update(json.data.done, json.data.total)
                step(json.data.run)
            }).catch(function () {
                showError()
            })
        })
    }

    // Zatrzymanie czeka na koniec paczki w toku (serwer odpowiada busy).
    function cancel() {
        if (starting) {
            starting.then(function () { starting = null; cancel() })
            return
        }
        post('bexp_import_cancel').then(function (json) {
            if (json.success && json.data.busy) {
                setTimeout(cancel, 700)
                return
            }
            finish(json.success ? json.data.url : window.location.href)
        }).catch(function () {
            showError()
        })
    }

    progress.addEventListener('click', function (event) {
        var target = event.target.closest('[data-bexp-import-continue], [data-bexp-import-cancel]')
        if (!target) {
            return
        }
        if (target.hasAttribute('data-bexp-import-continue')) {
            if (running) {
                return
            }
            begin()
            target.hidden = true
            step(target.getAttribute('data-bexp-import-continue'))
            return
        }
        if (!window.confirm(cfg.i18n.cancel)) {
            return
        }
        stopped = true
        target.disabled = true
        cancel()
    })

    window.addEventListener('beforeunload', function (event) {
        if (running) {
            event.preventDefault()
            event.returnValue = cfg.i18n.leave
            return cfg.i18n.leave
        }
    })
})()

// "Download" menus (sample / current units): one open at a time, closed after a choice or a click outside / Esc.
;(function () {
    'use strict'

    var menus = document.querySelectorAll('.bexp-import__download')
    if (!menus.length) {
        return
    }
    function closeAll(except) {
        menus.forEach(function (menu) {
            if (menu !== except) {
                menu.open = false
            }
        })
    }
    menus.forEach(function (menu) {
        menu.addEventListener('toggle', function () {
            if (menu.open) {
                closeAll(menu)
            }
        })
        menu.querySelector('.bexp-import__formats').addEventListener('click', function (event) {
            if (event.target.closest('a, button')) {
                setTimeout(function () { menu.open = false }, 0) // after the form / link got the click
            }
        })
    })
    document.addEventListener('click', function (event) {
        if (!event.target.closest('.bexp-import__download')) {
            closeAll(null)
        }
    })
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            closeAll(null)
        }
    })
})()

// "All columns the file can have" link in step 2: opens the column list and scrolls to it.
;(function () {
    'use strict'

    document.querySelectorAll('[data-bexp-open-columns]').forEach(function (link) {
        link.addEventListener('click', function (event) {
            var card = document.getElementById('bexp-import-columns')
            if (!card) {
                return
            }
            event.preventDefault()
            card.open = true
            card.scrollIntoView({ behavior: 'smooth', block: 'start' })
        })
    })
})()

// Floors to download: shown for the chosen building only (several buildings); "All buildings" = no floor choice.
;(function () {
    'use strict'

    var groups = document.querySelectorAll('[data-bexp-floors]')
    var radios = document.querySelectorAll('input[type="radio"][name="building"]')
    if (!groups.length || !radios.length) {
        return
    }
    function update() {
        var chosen = document.querySelector('input[name="building"]:checked')
        groups.forEach(function (group) {
            group.hidden = !chosen || group.getAttribute('data-bexp-floors') !== chosen.value
        })
    }
    radios.forEach(function (radio) {
        radio.addEventListener('change', update)
    })
    update()
})()

// "I'll choose…" with no column ticked: the download is blocked and a note says why (otherwise every column came).
;(function () {
    'use strict'

    var box = document.querySelector('.bexp-import__cols')
    if (!box) {
        return
    }
    var form = box.closest('form')
    var note = form.querySelector('.bexp-import__cols-empty')
    var menu = form.querySelector('.bexp-import__download')

    function update() {
        var custom = form.querySelector('input[name="columns"][value="custom"]:checked')
        var empty = !!custom && !box.querySelector('input[name="cols[]"]:checked')
        note.hidden = !empty
        menu.classList.toggle('is-blocked', empty)
        menu.querySelector('summary').setAttribute('aria-disabled', empty ? 'true' : 'false')
        menu.querySelectorAll('.bexp-import__formats button').forEach(function (button) { button.disabled = empty })
        if (empty) {
            menu.open = false
        }
    }
    menu.querySelector('summary').addEventListener('click', function (event) {
        if (menu.classList.contains('is-blocked')) {
            event.preventDefault()
            note.hidden = false
        }
    })
    form.addEventListener('change', update)
    update()
})()
