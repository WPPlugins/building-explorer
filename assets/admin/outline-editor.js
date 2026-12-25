/* Building Explorer – outline editor (parent's plan + outlines of child items).
 * Outline points are normalized to 0–1 relative to the image dimensions. */

const SVG_NS = 'http://www.w3.org/2000/svg'
const ZOOM_LEVELS = [1, 1.5, 2, 3, 4, 6, 8, 12]
const SNAP_PX = 8 // screen px – the more zoom, the smaller the snapping area on the plan
const HANDLE_PX = 6
const HISTORY_LIMIT = 50

class OutlineEditor {
    constructor(root, cfg) {
        this.root = root
        this.cfg = cfg
        this.i18n = cfg.i18n
        this.W = cfg.image.width
        this.H = cfg.image.height
        // polygon = state in the editor, saved = state saved in the database (difference = unsaved changes).
        this.items = cfg.items.map(function (item) {
            return Object.assign({}, item, { polygon: copyPolygon(item.polygon), saved: copyPolygon(item.polygon) })
        })
        this.floors = cfg.floors || []
        this.buildings = cfg.buildings || []
        this.selected = null
        this.mode = 'idle' // idle | draw
        this.drawTarget = null // ID rysowanego elementu
        this.points = []
        this.cursor = null
        this.drag = null
        this.pan = null
        this.spaceDown = false
        this.handTool = false // "hand" mode – dragging moves the view
        this.zoomIndex = 0
        this.fullscreen = false
        this.pasteEdited = false // the user typed in the coordinates field – do not overwrite it
        this.pasteFor = null
        this.uid = root.id || 'oe'
        this.busyIds = new Set() // obrysy w trakcie zapisu
        this.history = []
        this.submitting = false

        this.build()
        this.bind()
        this.restoreView()
        // wp_localize_script zamienia liczby na tekst.
        const preselect = parseInt(cfg.select, 10)
        if (preselect && this.find(preselect)) {
            this.select(preselect)
            root.scrollIntoView({ block: 'start' })
        }
        this.render()
    }

    // ---------- Budowa interfejsu ----------

    build() {
        const t = this.i18n
        this.root.innerHTML =
            this.buildingBarHtml() +
            this.floorBarHtml() +
            // tools right above the plan
            '<div class="bexp-oe__toolbar">' +
                '<button type="button" class="button bexp-oe__undo" data-action="undo">' +
                    '<span class="dashicons dashicons-undo" aria-hidden="true"></span>' + escHtml(t.undo) + '</button>' +
                '<span class="bexp-oe__state" aria-live="polite"></span>' +
                '<span class="bexp-oe__tools">' +
                button('zoom-out', '−', t.zoomOut) +
                '<span class="bexp-oe__zoom">100%</span>' +
                button('zoom-in', '+', t.zoomIn) +
                button('zoom-fit', t.zoomFit) +
                '<button type="button" class="button bexp-oe__hand" data-action="hand" aria-pressed="false" data-tip="' + escAttr(t.hand) + '" aria-label="' + escAttr(t.hand) + '">' +
                    '<span class="dashicons dashicons-move" aria-hidden="true"></span></button>' +
                '<button type="button" class="button bexp-oe__full" data-action="fullscreen" aria-pressed="false">' +
                    '<span class="dashicons dashicons-fullscreen-alt" aria-hidden="true"></span></button>' +
                '</span>' +
            '</div>' +
            '<div class="bexp-oe__body">' +
                '<div class="bexp-oe__canvas"><div class="bexp-oe__stage">' +
                    '<img alt="" draggable="false">' +
                    '<svg xmlns="' + SVG_NS + '" viewBox="0 0 ' + this.W + ' ' + this.H + '" preserveAspectRatio="none"></svg>' +
                '</div></div>' +
                '<div class="bexp-oe__sidebar">' +
                    '<ul class="bexp-oe__list"></ul>' +
                    // Right column: hint for the current mode (walkthrough 2026-12-11: was under the list), adding a new element.
                    '<div class="bexp-oe__side">' +
                    '<div class="bexp-oe__hint description"></div>' +
                    // Coordinates of the active outline (being drawn / edited) – refreshed live. Folded under "For advanced
                    // users": pixel numbers meant nothing to most people (walkthrough 2026-12-07) – drawing with the mouse is enough.
                    '<details class="bexp-oe__aside">' +
                    '<summary>' + escHtml(t.advanced) + '</summary>' +
                    '<div class="bexp-oe__coords" aria-live="off"></div>' +
                    // Outline typed or pasted by hand (built once – the coordinates above are redrawn all the time).
                    '<details class="bexp-oe__paste" hidden>' +
                        '<summary>' + escHtml(t.paste) + '</summary>' +
                        '<label class="screen-reader-text" for="bexp-oe-paste-' + this.uid + '">' + escHtml(t.paste) + '</label>' +
                        '<textarea id="bexp-oe-paste-' + this.uid + '" rows="5" spellcheck="false" placeholder="150, 120&#10;700, 120&#10;700, 880"></textarea>' +
                        '<p class="description">' + escHtml(t.pasteHelp) + '</p>' +
                        '<p class="bexp-oe__paste-error" role="alert"></p>' +
                        button('paste', t.pasteApply) +
                    '</details>' +
                    '</details>' +
                    '</div>' +
                '</div>' +
            '</div>'

        this.canvas = this.root.querySelector('.bexp-oe__canvas')
        this.stage = this.root.querySelector('.bexp-oe__stage')
        this.svg = this.root.querySelector('svg')
        this.list = this.root.querySelector('.bexp-oe__list')
        this.coords = this.root.querySelector('.bexp-oe__coords')
        this.side = this.root.querySelector('.bexp-oe__side')
        this.aside = this.root.querySelector('.bexp-oe__aside')
        this.paste = this.root.querySelector('.bexp-oe__paste')
        this.paste.querySelector('textarea').addEventListener('input', function () {
            this.pasteEdited = true
        }.bind(this))
        this.hint = this.root.querySelector('.bexp-oe__hint')
        this.state = this.root.querySelector('.bexp-oe__state')
        this.input = document.getElementById('bexp-outlines-json')

        const img = this.root.querySelector('img')
        img.addEventListener('load', function () {
            this.sizeStage()
            this.render()
        }.bind(this))
        window.addEventListener('resize', this.sizeStage.bind(this))
        img.src = this.cfg.image.url
    }

    /** Chips of the estate's buildings (quick switch; on a floor screen leads to the same floor of the other building). */
    buildingBarHtml() {
        if (!this.buildings.length) {
            return ''
        }
        const t = this.i18n
        const chips = this.buildings.map(function (building) {
            return building.current
                ? '<span class="button bexp-oe__floor is-current" aria-current="page">' + escHtml(building.title) + '</span>'
                : '<a class="button bexp-oe__floor" href="' + escAttr(building.url) + '" data-floor="b' + building.id + '">' + escHtml(building.title) + '</a>'
        }).join('')
        return '<div class="bexp-oe__floors bexp-oe__buildings">' +
            '<nav class="bexp-oe__floor-list" aria-label="' + escAttr(t.buildingsNav) + '">' +
            '<span class="bexp-oe__bar-label">' + escHtml(t.buildingsLabel) + '</span>' + chips + '</nav>' +
        '</div>'
    }

    /** Chips of the floors of this building + copying outlines from another floor. */
    floorBarHtml() {
        if (!this.floors.length) {
            return ''
        }
        const t = this.i18n
        const chips = this.floors.map(function (floor) {
            const state = floor.drawn === 0 ? 'is-none' : (floor.drawn >= floor.total ? 'is-all' : 'is-some')
            const tip = t.floorTip.replace('%1$s', floor.title).replace('%2$s', floor.drawn).replace('%3$s', floor.total)
            const inner = '<span class="bexp-oe__dot ' + state + '" aria-hidden="true"></span>' + escHtml(floor.title)
            return floor.current
                ? '<span class="button bexp-oe__floor is-current" aria-current="page" title="' + escAttr(tip) + '">' + inner + '</span>'
                : '<a class="button bexp-oe__floor" href="' + escAttr(floor.url) + '" data-floor="' + floor.id + '" title="' + escAttr(tip) + '">' + inner + '</a>'
        }).join('')
        const sources = this.floors.filter(function (floor) { return !floor.current && floor.units.length })
        const options = sources.map(function (floor) {
            return '<option value="' + floor.id + '">' + escHtml(floor.title) + '</option>'
        }).join('')

        return '<div class="bexp-oe__floors">' +
            '<nav class="bexp-oe__floor-list" aria-label="' + escAttr(t.floorsNav) + '"><span class="bexp-oe__bar-label">' + escHtml(t.floorsLabel) + '</span>' + chips + '</nav>' +
            (sources.length ? '<span class="bexp-oe__copy" data-tip="' + escAttr(t.copyTip) + '">' +
                '<label for="bexp-oe-copy-' + this.uid + '">' + escHtml(t.copyLabel) + '</label>' +
                '<select id="bexp-oe-copy-' + this.uid + '"><option value="">' + escHtml(t.copySelect) + '</option>' + options + '</select>' +
                '<button type="button" class="button" data-action="copy-floor">' + escHtml(t.copyApply) + '</button>' +
            '</span>' : '') +
        '</div>'
    }

    // ---------- Piętra ----------

    /** Switch floors; unsaved changes need confirmation, the view (zoom / full screen) is carried over. */
    goToFloor(url) {
        if (this.dirtyItems().length && !window.confirm(this.i18n.leaveDirty)) {
            return
        }
        this.submitting = true // the browser's own "leave the page" warning would be a duplicate
        try {
            window.sessionStorage.setItem('bexpOutlineView', JSON.stringify({ zoom: this.zoomIndex, full: this.fullscreen, at: Date.now() }))
        } catch (e) { /* no storage – the view just resets */ }
        window.location.href = url
    }

    /** Next (delta 1) / previous (-1) floor from the list sorted from the lowest. */
    stepFloor(delta) {
        const index = this.floors.findIndex(function (floor) { return floor.current })
        const target = this.floors[index + delta]
        if (index >= 0 && target) {
            this.goToFloor(target.url)
        }
    }

    restoreView() {
        let saved = null
        try {
            saved = JSON.parse(window.sessionStorage.getItem('bexpOutlineView') || 'null')
            window.sessionStorage.removeItem('bexpOutlineView')
        } catch (e) { /* ignore */ }
        // Only right after switching the floor (a few seconds), not on a later visit.
        if (!saved || Date.now() - saved.at > 15000) {
            return
        }
        this.zoomIndex = Math.max(0, Math.min(ZOOM_LEVELS.length - 1, parseInt(saved.zoom, 10) || 0))
        if (saved.full) {
            this.setFullscreen(true)
        }
    }

    /** Key of a unit for matching between floors: letters before the first digit + the last number (A.1.03 → "A.#3"). */
    unitKey(title) {
        const last = String(title).match(/(\d+)\s*$/)
        return last ? (String(title).match(/^\D*/)[0] + '#' + parseInt(last[1], 10)).toLowerCase() : String(title).trim().toLowerCase()
    }

    /** Draft: outlines of matching units from another floor (nothing is saved). */
    copyFromFloor() {
        const select = this.root.querySelector('.bexp-oe__copy select')
        const source = select && this.floors.find(function (floor) { return String(floor.id) === select.value })
        if (!source) {
            return
        }
        const t = this.i18n
        const byKey = {}
        source.units.forEach(function (unit) { byKey[this.unitKey(unit.title)] = unit.polygon }, this)
        const targets = this.items.filter(function (item) { return byKey[this.unitKey(item.title)] }, this)
        if (!targets.length) {
            this.state.textContent = t.copyNone
            return
        }
        if (targets.some(function (item) { return item.polygon }) && !window.confirm(t.copyConfirm)) {
            return
        }
        this.pushHistory()
        targets.forEach(function (item) {
            item.polygon = copyPolygon(byKey[this.unitKey(item.title)])
        }, this)
        this.render()
        this.state.textContent = t.copyDone.replace('%1$s', targets.length).replace('%2$s', this.items.length)
    }

    bind() {
        const self = this

        // Floor chips: a plain click switches the floor (with a check of unsaved changes), Ctrl / middle click = new tab as usual.
        this.root.addEventListener('click', function (e) {
            const link = e.target.closest('a[data-floor]')
            if (!link || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
                return
            }
            e.preventDefault()
            self.goToFloor(link.href)
        })

        this.root.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-action]')
            if (btn && !btn.disabled) {
                e.preventDefault()
                self.action(btn.dataset.action, btn.dataset.id ? parseInt(btn.dataset.id, 10) : null)
                return
            }
            // A click anywhere in the box (outside the buttons and link) selects the item.
            const row = e.target.closest('.bexp-oe__item[data-item]')
            if (!row || e.target.closest('a, button:not(.bexp-oe__pick), .bexp-oe__aside')) {
                return
            }
            const id = parseInt(row.dataset.item, 10)
            e.preventDefault()
            if (self.mode === 'draw') {
                if (self.drawTarget === id) {
                    return // a click in the box of the item being drawn does not interrupt drawing
                }
                self.cancelDraw()
            }
            self.select(id)
            self.render()
        })

        this.root.addEventListener('pointerdown', function () {
            if (!self.root.contains(document.activeElement)) {
                self.root.focus({ preventScroll: true })
            }
        })

        this.svg.addEventListener('pointerdown', this.onPointerDown.bind(this))
        this.svg.addEventListener('pointermove', this.onPointerMove.bind(this))
        this.svg.addEventListener('pointerup', this.onPointerUp.bind(this))
        this.svg.addEventListener('pointercancel', this.onPointerUp.bind(this))
        this.svg.addEventListener('dblclick', function (e) {
            if (self.mode === 'draw') {
                e.preventDefault()
                // A double click added two points in the same place – the duplicate is removed.
                if (self.points.length > 1 && samePoint(self.points[self.points.length - 1], self.points[self.points.length - 2])) {
                    self.points.pop()
                }
                self.finishDraw()
            }
        })
        this.svg.addEventListener('contextmenu', function (e) {
            if (e.target.dataset.vertex !== undefined) {
                e.preventDefault()
                self.removeVertex(parseInt(e.target.dataset.vertex, 10))
            }
        })

        // Middle mouse button: panning the view instead of the browser's autoscroll.
        this.canvas.addEventListener('mousedown', function (e) {
            if (e.button === 1) {
                e.preventDefault()
            }
        })

        this.canvas.addEventListener('wheel', function (e) {
            if (e.ctrlKey || e.metaKey) {
                e.preventDefault()
                self.setZoom(self.zoomIndex + (e.deltaY < 0 ? 1 : -1))
            }
        }, { passive: false })

        document.addEventListener('keydown', this.onKeyDown.bind(this))
        this.initTooltips()
        document.addEventListener('keyup', function (e) {
            if (e.code === 'Space') {
                self.spaceDown = false
                self.canvas.classList.remove('is-space')
            }
        })

        if (window.ResizeObserver) {
            new ResizeObserver(function () { self.render() }).observe(this.stage)
        }

        const form = document.getElementById('post')
        if (form) {
            form.addEventListener('submit', function () { self.submitting = true })
        }
        window.addEventListener('beforeunload', function (e) {
            if (self.dirtyItems().length && !self.submitting) {
                e.preventDefault()
                e.returnValue = ''
            }
        })
    }

    // ---------- Podpowiedzi (dymek od razu po najechaniu / fokusie) ----------

    initTooltips() {
        const self = this
        this.tip = document.createElement('div')
        this.tip.className = 'bexp-oe-tip'
        this.tip.setAttribute('role', 'tooltip')
        document.body.appendChild(this.tip)

        function show(e) {
            const el = e.target.closest && e.target.closest('[data-tip]')
            if (el && self.root.contains(el)) {
                self.showTip(el)
            }
        }
        function hide(e) {
            const el = e.target.closest && e.target.closest('[data-tip]')
            if (el && (!e.relatedTarget || !el.contains(e.relatedTarget))) {
                self.hideTip()
            }
        }
        this.root.addEventListener('mouseover', show)
        this.root.addEventListener('focusin', show)
        this.root.addEventListener('mouseout', hide)
        this.root.addEventListener('focusout', hide)
        window.addEventListener('scroll', this.hideTip.bind(this), true)
    }

    showTip(el) {
        const tip = this.tip
        tip.textContent = el.dataset.tip
        tip.classList.add('is-visible')
        const r = el.getBoundingClientRect()
        const w = tip.offsetWidth
        const h = tip.offsetHeight
        let left = r.left + r.width / 2 - w / 2
        left = Math.max(8, Math.min(left, window.innerWidth - w - 8))
        let top = r.top - h - 8
        tip.classList.toggle('is-below', top < 8)
        if (top < 8) {
            top = r.bottom + 8
        }
        tip.style.left = left + 'px'
        tip.style.top = top + 'px'
        tip.style.setProperty('--bexp-arrow-x', (r.left + r.width / 2 - left) + 'px')
    }

    hideTip() {
        if (this.tip) {
            this.tip.classList.remove('is-visible')
        }
    }

    // ---------- Akcje ----------

    action(name, id) {
        switch (name) {
            case 'draw':
                this.select(id)
                // Drawing only for an item without an outline – an existing outline is edited or deleted.
                if (this.selected && !this.find(this.selected).polygon) {
                    this.startDraw(this.selected)
                }
                break
            case 'cancel':
                this.cancelDraw()
                break
            case 'edit':
                this.select(id)
                break
            case 'revert':
                this.revert(id)
                break
            case 'save':
                this.saveItem(id)
                break
            case 'remove':
                this.select(id)
                this.removeOutline()
                break
            case 'hand':
                this.handTool = !this.handTool
                break
            case 'undo':
                this.undo()
                break
            case 'zoom-in':
                this.setZoom(this.zoomIndex + 1)
                break
            case 'zoom-out':
                this.setZoom(this.zoomIndex - 1)
                break
            case 'zoom-fit':
                this.setZoom(0)
                break
            case 'fullscreen':
                this.setFullscreen(!this.fullscreen)
                break
            case 'paste':
                this.applyPaste()
                break
            case 'copy-floor':
                this.copyFromFloor()
                break
        }
        this.render()
    }

    select(id) {
        this.selected = id && this.find(id) ? id : null
        if (this.selected) {
            const row = this.list.querySelector('[data-select="' + this.selected + '"]')
            if (row) {
                row.scrollIntoView({ block: 'nearest' })
            }
        }
    }

    find(id) {
        return this.items.find(function (item) { return item.id === id }) || null
    }

    startDraw(target) {
        this.mode = 'draw'
        this.drawTarget = target
        this.points = []
        this.cursor = null
        this.root.focus({ preventScroll: true })
    }

    cancelDraw() {
        this.mode = 'idle'
        this.drawTarget = null
        this.points = []
        this.cursor = null
    }

    finishDraw() {
        if (this.points.length < 3) {
            return
        }
        const polygon = this.points.map(copyPoint)
        const target = this.drawTarget
        this.cancelDraw()

        this.pushHistory()
        this.find(target).polygon = polygon
        this.markDirty(target)
        this.select(target)
        this.render()
    }

    /** Deleting an outline – saved right away after confirmation. */
    removeOutline() {
        const item = this.selected ? this.find(this.selected) : null
        if (!item || !item.polygon || !window.confirm(this.i18n.confirmRemove)) {
            return
        }
        this.pushHistory()
        item.polygon = null
        this.select(null)
        this.saveItem(item.id)
    }

    /** Cancelling unsaved outline changes (back to the state from the database). */
    revert(id) {
        const item = this.find(id)
        if (!item) {
            return
        }
        if (this.isDirty(item)) {
            this.pushHistory()
            item.polygon = copyPolygon(item.saved)
        }
        this.select(null)
    }

    removeVertex(index) {
        const item = this.selected ? this.find(this.selected) : null
        if (!item || !item.polygon || item.polygon.length <= 3) {
            return
        }
        this.pushHistory()
        item.polygon.splice(index, 1)
        this.markDirty(item.id)
        this.render()
    }

    // ---------- Historia / zapis ----------

    pushHistory() {
        this.history.push(this.items.map(function (item) {
            return { id: item.id, polygon: item.polygon ? item.polygon.map(copyPoint) : null }
        }))
        if (this.history.length > HISTORY_LIMIT) {
            this.history.shift()
        }
    }

    undo() {
        if (this.mode === 'draw') {
            this.points.pop()
            return
        }
        const snapshot = this.history.pop()
        if (!snapshot) {
            return
        }
        const self = this
        snapshot.forEach(function (saved) {
            const item = self.find(saved.id)
            if (item && JSON.stringify(item.polygon) !== JSON.stringify(saved.polygon)) {
                item.polygon = saved.polygon
                self.markDirty(item.id)
            }
        })
    }

    /**
     * Outline from text: points in image pixels "x, y" one per line (as in the coordinates list,
     * numbering allowed) or JSON [[x, y], …]; values 0–1 = fractions of the image.
     */
    applyPaste() {
        const item = this.selected ? this.find(this.selected) : null
        const field = this.paste.querySelector('textarea')
        const error = this.paste.querySelector('.bexp-oe__paste-error')
        if (!item) {
            return
        }
        const polygon = parsePoints(field.value, this.W, this.H)
        if (!polygon) {
            error.textContent = this.i18n.pasteError
            return
        }
        error.textContent = ''
        this.pushHistory()
        item.polygon = polygon
        this.markDirty(item.id)
        this.render()
        this.pasteEdited = false
        this.state.textContent = this.i18n.pasteDone
    }

    /** The field shows the current points of the selected outline (empty = placeholder), unless the user is typing. */
    syncPaste(item) {
        const field = this.paste.querySelector('textarea')
        if (!item) {
            this.pasteFor = null
            this.pasteEdited = false
            return
        }
        if (item.id !== this.pasteFor) {
            this.pasteFor = item.id
            this.pasteEdited = false
        }
        if (this.pasteEdited) {
            return
        }
        field.value = (item.polygon || []).map(function (q) {
            return Math.round(q[0] * this.W) + ', ' + Math.round(q[1] * this.H)
        }, this).join('\n')
    }

    /** Called on every outline change – clears the "Saved" message. */
    markDirty() {
        this.state.textContent = ''
    }

    isDirty(item) {
        return JSON.stringify(item.polygon) !== JSON.stringify(item.saved)
    }

    dirtyItems() {
        return this.items.filter(this.isDirty.bind(this))
    }

    /** Unsaved outlines – sent together with the form when someone clicks "Update". */
    payload() {
        const data = {}
        this.dirtyItems().forEach(function (item) {
            data[item.id] = item.polygon ? item.polygon.map(roundPoint) : null
        })
        return data
    }

    /** Zapis jednego obrysu. */
    saveItem(id) {
        const item = this.find(id)
        if (!item || this.busyIds.has(id) || !this.isDirty(item)) {
            return
        }
        const self = this
        const sent = copyPolygon(item.polygon)
        const data = {}
        data[id] = sent ? sent.map(roundPoint) : null

        this.busyIds.add(id)
        this.state.textContent = this.i18n.saving
        this.render()

        this.request(this.cfg.rest.outlines, { outlines: data })
            .then(function () {
                item.saved = sent
                if (self.selected === id && !self.isDirty(item)) {
                    self.select(null)
                }
                self.state.textContent = self.i18n.saved
            })
            .catch(function () {
                self.state.textContent = self.i18n.error
            })
            .finally(function () {
                self.busyIds.delete(id)
                self.render()
            })
    }

    request(url, body) {
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': this.cfg.rest.nonce },
            body: JSON.stringify(body)
        }).then(function (response) {
            if (!response.ok) {
                throw new Error(response.status)
            }
            return response.json()
        })
    }

    // ---------- Pointer ----------

    onPointerDown(e) {
        // Panning the view: hand mode, space bar or middle mouse button.
        if (this.handTool || this.spaceDown || (e.pointerType === 'mouse' && e.button === 1)) {
            e.preventDefault()
            this.startPan(e, false)
            return
        }
        if (e.button !== 0 && e.pointerType === 'mouse') {
            return
        }

        if (this.mode === 'draw') {
            const p = this.point(e, null)
            if (this.points.length >= 3 && this.screenDistance(p, this.points[0]) <= SNAP_PX) {
                this.finishDraw()
                return
            }
            this.points.push(p)
            this.render()
            return
        }

        const target = e.target
        const item = this.selected ? this.find(this.selected) : null

        if (item && item.polygon && target.dataset.vertex !== undefined) {
            const index = parseInt(target.dataset.vertex, 10)
            if (e.altKey) {
                this.removeVertex(index)
                return
            }
            this.drag = { kind: 'vertex', index: index, moved: false }
        } else if (item && item.polygon && target.dataset.mid !== undefined) {
            const index = parseInt(target.dataset.mid, 10)
            const a = item.polygon[index]
            const b = item.polygon[(index + 1) % item.polygon.length]
            this.pushHistory()
            item.polygon.splice(index + 1, 0, [(a[0] + b[0]) / 2, (a[1] + b[1]) / 2])
            this.markDirty(item.id)
            this.drag = { kind: 'vertex', index: index + 1, moved: true }
        } else if (target.dataset.id !== undefined) {
            const id = parseInt(target.dataset.id, 10)
            if (id !== this.selected) {
                this.select(id)
                this.render()
                return
            }
            this.drag = { kind: 'move', start: this.point(e, null, false), origin: item.polygon.map(copyPoint), moved: false }
        } else {
            // Empty space: dragging pans the view, a plain click deselects the item.
            this.startPan(e, true)
            return
        }

        this.svg.setPointerCapture(e.pointerId)
        this.render()
    }

    startPan(e, deselectOnClick) {
        this.pan = { x: e.clientX, y: e.clientY, left: this.canvas.scrollLeft, top: this.canvas.scrollTop, moved: false, deselect: deselectOnClick }
        this.svg.setPointerCapture(e.pointerId)
    }

    onPointerMove(e) {
        if (this.pan) {
            const dx = e.clientX - this.pan.x
            const dy = e.clientY - this.pan.y
            if (!this.pan.moved && Math.hypot(dx, dy) > 3) {
                this.pan.moved = true
                this.canvas.classList.add('is-panning')
            }
            this.canvas.scrollLeft = this.pan.left - dx
            this.canvas.scrollTop = this.pan.top - dy
            return
        }

        if (this.mode === 'draw') {
            this.cursor = this.point(e, null, !e.shiftKey)
            this.renderSvg()
            return
        }

        if (!this.drag) {
            return
        }

        const item = this.find(this.selected)
        if (!this.drag.moved) {
            this.pushHistory()
            this.drag.moved = true
        }

        if (this.drag.kind === 'vertex') {
            item.polygon[this.drag.index] = this.point(e, item.id, !e.shiftKey)
        } else {
            const p = this.point(e, null, false)
            let dx = p[0] - this.drag.start[0]
            let dy = p[1] - this.drag.start[1]
            // Nie wypuszczamy obrysu poza obraz.
            this.drag.origin.forEach(function (q) {
                dx = clampShift(dx, q[0])
                dy = clampShift(dy, q[1])
            })
            item.polygon = this.drag.origin.map(function (q) { return [q[0] + dx, q[1] + dy] })
        }
        this.markDirty(item.id)
        // While dragging only the SVG; the list and the bar refresh after release.
        this.renderSvg()
    }

    onPointerUp(e) {
        if (this.svg.hasPointerCapture && this.svg.hasPointerCapture(e.pointerId)) {
            this.svg.releasePointerCapture(e.pointerId)
        }
        if (this.pan && this.pan.deselect && !this.pan.moved) {
            this.select(null)
        }
        this.canvas.classList.remove('is-panning')
        this.pan = null
        this.drag = null
        this.render()
    }

    onKeyDown(e) {
        const typing = e.target.matches && e.target.matches('input, textarea, select')
        if (e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown') && this.floors.length && this.mode !== 'draw' && !typing) {
            e.preventDefault()
            this.stepFloor(e.key === 'ArrowUp' ? 1 : -1)
            return
        }

        const active = this.mode === 'draw' || this.root.contains(document.activeElement)
        if (!active || typing) {
            return
        }

        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') {
            e.preventDefault()
            this.undo()
        } else if (e.key === 'Escape') {
            e.preventDefault()
            if (this.mode === 'draw') {
                this.cancelDraw()
            } else if (this.selected || !this.fullscreen) {
                this.select(null)
            } else {
                this.setFullscreen(false)
            }
        } else if (e.key === 'Enter' && this.mode === 'draw') {
            e.preventDefault()
            this.finishDraw()
        } else if (e.key === 'Enter' && this.selected) {
            // Enter w trakcie edycji zapisuje edytowany obrys.
            e.preventDefault()
            this.saveItem(this.selected)
        } else if (e.key === 'Backspace' || e.key === 'Delete') {
            e.preventDefault()
            if (this.mode === 'draw') {
                this.points.pop()
            } else {
                this.removeOutline()
            }
        } else if (e.code === 'Space') {
            e.preventDefault()
            this.spaceDown = true
            this.canvas.classList.add('is-space')
            return
        } else if (e.key === '+' || e.key === '=') {
            this.setZoom(this.zoomIndex + 1)
        } else if (e.key === '-') {
            this.setZoom(this.zoomIndex - 1)
        } else {
            return
        }
        this.render()
    }

    // ---------- Geometria ----------

    /** Pointer position as [x, y] 0–1; snap to the vertices of other outlines. */
    point(e, excludeId, snap) {
        const pt = this.svg.createSVGPoint()
        pt.x = e.clientX
        pt.y = e.clientY
        const p = pt.matrixTransform(this.svg.getScreenCTM().inverse())
        let result = [clamp(p.x / this.W), clamp(p.y / this.H)]

        if (snap !== false) {
            let best = null
            let bestDist = SNAP_PX
            const self = this
            this.items.forEach(function (item) {
                if (!item.polygon || item.id === excludeId) {
                    return
                }
                item.polygon.forEach(function (q) {
                    const d = self.screenDistance(result, q)
                    if (d < bestDist) {
                        bestDist = d
                        best = q
                    }
                })
            })
            if (best) {
                result = copyPoint(best)
            }
        }
        return result
    }

    /** Ile pikseli ekranu ma 1 jednostka viewBoxa. */
    scale() {
        const rect = this.svg.getBoundingClientRect()
        return rect.width ? rect.width / this.W : 1
    }

    screenDistance(a, b) {
        const s = this.scale()
        return Math.hypot((a[0] - b[0]) * this.W * s, (a[1] - b[1]) * this.H * s)
    }

    setZoom(index) {
        const next = Math.max(0, Math.min(ZOOM_LEVELS.length - 1, index))
        if (next === this.zoomIndex) {
            return
        }
        // Keep the center of the view.
        const cx = (this.canvas.scrollLeft + this.canvas.clientWidth / 2) / this.stage.offsetWidth
        const cy = (this.canvas.scrollTop + this.canvas.clientHeight / 2) / this.stage.offsetHeight
        this.zoomIndex = next
        this.sizeStage()
        this.canvas.scrollLeft = cx * this.stage.offsetWidth - this.canvas.clientWidth / 2
        this.canvas.scrollTop = cy * this.stage.offsetHeight - this.canvas.clientHeight / 2
        this.render()
    }

    /**
     * Plan width: at 100% the whole plan fits the view (width and height),
     * zoom multiplies it.
     */
    sizeStage() {
        const maxHeight = this.fullscreen ? this.canvas.clientHeight : window.innerHeight * 0.75
        const fit = Math.min(this.canvas.clientWidth, maxHeight * this.W / this.H)
        if (fit > 0) {
            this.stage.style.width = Math.floor(fit * ZOOM_LEVELS[this.zoomIndex]) + 'px'
        }
    }

    /** Editor over the whole screen (below the admin bar) – more room for the plan. */
    setFullscreen(on) {
        this.fullscreen = on
        this.root.classList.toggle('is-fullscreen', on)
        document.documentElement.classList.toggle('bexp-oe-fullscreen', on)
        this.sizeStage()
        if (!on) {
            this.root.scrollIntoView({ block: 'start' })
        }
        this.root.focus({ preventScroll: true })
    }

    // ---------- Rysowanie ----------

    render() {
        this.hideTip() // the element under the tooltip may be rebuilt
        this.renderSvg()
        this.renderList()
        this.renderToolbar()
        if (this.input) {
            this.input.value = this.dirtyItems().length ? JSON.stringify(this.payload()) : ''
        }
    }

    renderSvg() {
        const W = this.W
        const H = this.H
        const s = this.scale()
        const r = HANDLE_PX / s
        const self = this
        let html = ''

        const ordered = this.items.filter(function (item) { return item.polygon })
            .sort(function (a, b) { return (a.id === self.selected) - (b.id === self.selected) })

        ordered.forEach(function (item) {
            const isSelected = item.id === self.selected
            const pts = item.polygon.map(function (q) { return (q[0] * W) + ',' + (q[1] * H) }).join(' ')
            const c = centroid(item.polygon)
            html += '<polygon class="bexp-oe__shape' + (isSelected ? ' is-selected' : '') + (item.draft ? ' is-draft' : '') + '" data-id="' + item.id + '" points="' + pts + '" style="--bexp-color:' + escAttr(item.color) + '"></polygon>'
            html += '<text class="bexp-oe__label" x="' + (c[0] * W) + '" y="' + (c[1] * H) + '" font-size="' + (13 / s) + '" stroke-width="' + (3 / s) + '">' + escHtml(item.title) + '</text>'
        })

        const item = this.selected ? this.find(this.selected) : null
        if (this.mode === 'idle' && item && item.polygon) {
            const n = item.polygon.length
            item.polygon.forEach(function (q, i) {
                const next = item.polygon[(i + 1) % n]
                html += '<circle class="bexp-oe__mid" data-mid="' + i + '" cx="' + ((q[0] + next[0]) / 2 * W) + '" cy="' + ((q[1] + next[1]) / 2 * H) + '" r="' + (r * 0.7) + '"></circle>'
            })
            item.polygon.forEach(function (q, i) {
                html += '<circle class="bexp-oe__vertex" data-vertex="' + i + '" cx="' + (q[0] * W) + '" cy="' + (q[1] * H) + '" r="' + r + '"></circle>'
            })
        }

        if (this.mode === 'draw' && this.points.length) {
            const pts = this.points.concat(this.cursor ? [this.cursor] : [])
            html += '<polyline class="bexp-oe__drawing" points="' + pts.map(function (q) { return (q[0] * W) + ',' + (q[1] * H) }).join(' ') + '"></polyline>'
            this.points.forEach(function (q, i) {
                html += '<circle class="bexp-oe__vertex' + (i === 0 ? ' is-first' : '') + '" cx="' + (q[0] * W) + '" cy="' + (q[1] * H) + '" r="' + (i === 0 ? r * 1.4 : r) + '"></circle>'
            })
        }

        this.svg.innerHTML = html
        this.svg.classList.toggle('is-drawing', this.mode === 'draw')
        this.renderCoords()
    }

    /** Points of the active outline in image pixels (x, y); while drawing also the cursor position. */
    renderCoords() {
        const t = this.i18n
        const W = this.W
        const H = this.H
        const drawing = this.mode === 'draw'
        const item = drawing ? this.find(this.drawTarget) : (this.selected ? this.find(this.selected) : null)
        const points = drawing ? this.points : (item && item.polygon ? item.polygon : [])

        if (!item || (!drawing && !points.length)) {
            this.coords.innerHTML = '<p class="bexp-oe__coords-empty">' + escHtml(t.coordsEmpty) + '</p>'
            return
        }

        const px = function (q) { return Math.round(q[0] * W) + ', ' + Math.round(q[1] * H) }
        let html = '<div class="bexp-oe__coords-head">' +
            '<strong>' + escHtml(t.coords) + '</strong> ' +
            '<span>' + escHtml(item.title) + ' · ' + points.length + ' ' + escHtml(t.pointsShort) + '</span>' +
            '</div>'
        html += points.length
            ? '<ol class="bexp-oe__coords-list">' + points.map(function (q) { return '<li>' + px(q) + '</li>' }).join('') + '</ol>'
            : ''
        if (drawing && this.cursor) {
            html += '<p class="bexp-oe__coords-cursor">' + escHtml(t.cursor) + ': ' + px(this.cursor) + '</p>'
        }
        html += '<p class="bexp-oe__coords-unit">' + escHtml(t.coordsUnit) + '</p>'
        this.coords.innerHTML = html
    }

    renderList() {
        const t = this.i18n
        const self = this
        // "For advanced users" (points + typed coordinates) lives in the row of the item being drawn / edited – they are
        // its coordinates (walkthrough 2026-12-11). Kept out of the list while it is rebuilt, then moved back.
        const focused = this.aside.contains(document.activeElement) ? document.activeElement : null
        this.side.appendChild(this.aside)

        if (!this.items.length) {
            // As a WP notice (walkthrough 2026-12-11: a plain grey line was easy to miss).
            // The only "Add …" link of the editor (the button by the list was removed – walkthrough 2026-12-11):
            // a new item is created in the full form, its outline is drawn here after saving.
            this.list.innerHTML = '<li class="bexp-oe__empty notice notice-warning inline" role="alert"><p>' + escHtml(t.empty) +
                (this.cfg.addUrl ? ' <a href="' + escAttr(this.cfg.addUrl) + '">' + escHtml(t.add) + '</a>' : '') + '</p></li>'
            this.aside.hidden = true
            return
        }

        this.list.innerHTML = this.items.map(function (item) {
            const meta = []
            if (item.status) {
                meta.push(escHtml(item.status))
            }
            if (item.draft) {
                meta.push(escHtml(t.draft))
            }
            if (!item.polygon) {
                meta.push('<span class="bexp-oe__missing">' + escHtml(t.noOutline) + '</span>')
            } else {
                // Outline entered – a subtle green "outline drawn" instead of "no outline" (no pixel numbers).
                meta.push('<span class="bexp-oe__has">✓ ' + escHtml(t.hasOutline) + '</span>')
            }
            const dirty = self.isDirty(item)
            const saving = self.busyIds.has(item.id)
            const busy = self.mode === 'draw' || saving
            const drawing = self.mode === 'draw' && self.drawTarget === item.id
            const editing = self.mode !== 'draw' && item.polygon && item.id === self.selected

            // Actions on the outline (below the name):
            // no outline -> Draw; with an outline -> Edit / Delete icons; changed -> Save / Cancel for this outline.
            let label = ''
            let actions = ''
            if (drawing) {
                label = t.drawing
                actions = textButton('cancel', item.id, t.cancel)
            } else if (dirty || editing) {
                label = saving ? t.saving : (editing ? t.editing : t.changed)
                actions = textButton('save', item.id, t.save, busy || !dirty, 'button-primary', 'yes') +
                    textButton('revert', item.id, t.cancel, busy) +
                    (editing ? '' : iconButton('edit', item.id, 'edit', t.editTip, busy)) +
                    (item.polygon ? iconButton('remove', item.id, 'trash', t.removeTip, busy, 'bexp-oe__danger') : '')
            } else if (item.polygon) {
                actions = iconButton('edit', item.id, 'edit', t.editTip, busy) +
                    iconButton('remove', item.id, 'trash', t.removeTip, busy, 'bexp-oe__danger')
            } else {
                actions = textButton('draw', item.id, t.draw, busy, '', 'edit')
            }

            const classes = ['bexp-oe__item']
            if (item.id === self.selected) classes.push('is-selected')
            if (drawing || editing) classes.push('is-active')
            if (dirty) classes.push('is-dirty')

            // One row: name + state | actions on the outline | link to the item (always at the right edge).
            // "For advanced users" is appended below the row of the active item (end of renderList()).
            return '<li class="' + classes.join(' ') + '" data-item="' + item.id + '">' +
                '<div class="bexp-oe__head">' +
                    '<button type="button" class="bexp-oe__pick" data-select="' + item.id + '">' +
                        '<span class="bexp-dot" style="background:' + escAttr(item.color) + '"></span>' +
                        '<span class="bexp-oe__title">' + escHtml(item.title) + '</span>' +
                        '<span class="bexp-oe__meta">' + meta.join(' · ') + '</span>' +
                    '</button>' +
                    '<div class="bexp-oe__actions">' +
                        (label ? '<span class="bexp-oe__state-label">' + escHtml(label) + '</span>' : '') +
                        actions +
                    '</div>' +
                    // Navigation – separate from the actions on the outline.
                    '<a class="bexp-oe__open" href="' + escAttr(item.editUrl) + '" data-tip="' + escAttr(t.open + ' – ' + t.openTitle) + '" aria-label="' + escAttr(t.open + ': ' + item.title) + '">' +
                        '<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>' +
                    '</a>' +
                '</div>' +
            '</li>'
        }).join('')

        const target = this.mode === 'draw' ? this.drawTarget : this.selected
        const row = target ? this.list.querySelector('.bexp-oe__item[data-item="' + target + '"]') : null
        this.aside.hidden = !row
        if (row) {
            row.appendChild(this.aside)
            if (focused) {
                focused.focus({ preventScroll: true })
            }
        }
    }

    renderToolbar() {
        const t = this.i18n
        const item = this.selected ? this.find(this.selected) : null
        const q = this.root.querySelector.bind(this.root)

        q('[data-action="undo"]').disabled = this.mode === 'draw' ? !this.points.length : !this.history.length

        q('[data-action="zoom-in"]').disabled = this.zoomIndex === ZOOM_LEVELS.length - 1
        q('[data-action="zoom-out"]').disabled = this.zoomIndex === 0
        q('.bexp-oe__zoom').textContent = Math.round(ZOOM_LEVELS[this.zoomIndex] * 100) + '%'

        // Hand (panning the view) and the "grab" cursor on the zoomed plan.
        const hand = q('.bexp-oe__hand')
        hand.setAttribute('aria-pressed', this.handTool ? 'true' : 'false')
        hand.classList.toggle('is-active', !!this.handTool)
        this.canvas.classList.toggle('is-hand', !!this.handTool)
        this.canvas.classList.toggle('is-zoomed', this.zoomIndex > 0)

        this.syncPaste(item)

        // Pasting coordinates: only for the selected element, not while drawing.
        const pasteHidden = this.mode === 'draw' || !item
        if (pasteHidden !== this.paste.hidden) {
            this.paste.hidden = pasteHidden
            this.paste.querySelector('.bexp-oe__paste-error').textContent = ''
        }

        const full = q('.bexp-oe__full')
        const fullLabel = this.fullscreen ? t.fullscreenExit : t.fullscreen
        full.setAttribute('aria-pressed', this.fullscreen ? 'true' : 'false')
        full.setAttribute('aria-label', fullLabel)
        full.dataset.tip = fullLabel
        full.classList.toggle('is-active', this.fullscreen)
        full.firstChild.className = 'dashicons dashicons-' + (this.fullscreen ? 'fullscreen-exit-alt' : 'fullscreen-alt')

        // Hint under the plan: a small animation + one short sentence; the full list of keys folded below (the long
        // instructions alone were a wall of text – walkthrough 2026-12-07). Rebuilt only when the mode changes (animation keeps running).
        const kind = this.mode === 'draw' ? 'draw' : (item ? 'edit' : 'idle')
        if (this.hintKind !== kind) {
            this.hintKind = kind
            const full = kind === 'draw' ? t.drawHint : (kind === 'edit' ? t.editHint : t.idleHint)
            this.hint.innerHTML = (kind === 'idle' ? '' : hintArt(kind)) +
                '<div class="bexp-oe__hint-text"><p class="bexp-oe__hint-short">' + escHtml(t[kind + 'Short']) + ' <span class="bexp-oe__hint-pan"></span></p>' +
                (kind === 'idle' ? '' : '<details class="bexp-oe__hint-more"><summary>' + escHtml(t.hintMore) + '</summary><p>' + escHtml(full) + '</p></details>') +
                '</div>'
        }
        this.hint.querySelector('.bexp-oe__hint-pan').textContent = this.zoomIndex > 0 ? t.panHint : ''
        this.root.classList.toggle('is-drawing', this.mode === 'draw')
    }
}

// ---------- Pomocnicze ----------

/**
 * Small looping drawing of what to do: "draw" – a cursor clicks the corners one by one and closes the shape on the first
 * point; "edit" – a corner is dragged out. Without motion (prefers-reduced-motion) – the finished picture.
 */
function hintArt(kind) {
    const still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches
    const anim = function (html) { return still ? '' : html }
    const cursor = '<path d="M0 0v11l3-3 3 5 2-1-3-5h4z" fill="#1d2327" stroke="#fff" stroke-width=".8"/>'
    const box = '<rect x=".5" y=".5" width="119" height="69" rx="4" fill="#f6f7f7" stroke="#dcdcde"/>'
    let body
    if (kind === 'draw') {
        const path = 'M20 15L70 15L70 30L100 30L100 58L20 58L20 15'
        const corners = [[20, 15, 0.05], [70, 15, 0.2], [70, 30, 0.25], [100, 30, 0.34], [100, 58, 0.43], [20, 58, 0.67]]
        body = '<path d="' + path + '" fill="none" stroke="#c3c4c7" stroke-dasharray="3 3"/>' +
            '<polygon points="20,15 70,15 70,30 100,30 100,58 20,58" fill="#2271b1" opacity="' + (still ? '.2' : '0') + '">' +
                anim('<animate attributeName="opacity" values="0;0;.2;.2" keyTimes="0;.8;.85;1" dur="5s" repeatCount="indefinite"/>') + '</polygon>' +
            '<path d="' + path + '" fill="none" stroke="#2271b1" stroke-width="2" pathLength="1" stroke-dasharray="1" stroke-dashoffset="' + (still ? '0' : '1') + '">' +
                anim('<animate attributeName="stroke-dashoffset" values="1;1;0;0" keyTimes="0;.05;.8;1" dur="5s" repeatCount="indefinite"/>') + '</path>' +
            corners.map(function (c) {
                return '<circle cx="' + c[0] + '" cy="' + c[1] + '" r="3" fill="#fff" stroke="#2271b1" stroke-width="1.5" opacity="' + (still ? '1' : '0') + '">' +
                    anim('<animate attributeName="opacity" values="0;0;1;1" keyTimes="0;' + c[2] + ';' + (c[2] + 0.01) + ';1" dur="5s" repeatCount="indefinite"/>') + '</circle>'
            }).join('') +
            (still ? '' : '<g>' + cursor + '<animateMotion path="' + path + '" keyPoints="0;0;1;1" keyTimes="0;.05;.8;1" calcMode="linear" dur="5s" repeatCount="indefinite"/></g>')
    } else {
        const from = '20,15 100,15 100,58 20,58'
        const to = '20,15 110,6 100,58 20,58'
        body = '<polygon points="' + (still ? to : from) + '" fill="rgba(34,113,177,.2)" stroke="#2271b1" stroke-width="2">' +
                anim('<animate attributeName="points" values="' + from + ';' + from + ';' + to + ';' + to + ';' + from + '" keyTimes="0;.2;.55;.85;1" dur="4s" repeatCount="indefinite"/>') + '</polygon>' +
            [[20, 15], [100, 58], [20, 58]].map(function (c) {
                return '<circle cx="' + c[0] + '" cy="' + c[1] + '" r="3" fill="#fff" stroke="#2271b1" stroke-width="1.5"/>'
            }).join('') +
            '<g transform="translate(' + (still ? '110 6' : '100 15') + ')">' +
                anim('<animateTransform attributeName="transform" type="translate" values="100 15;100 15;110 6;110 6;100 15" keyTimes="0;.2;.55;.85;1" dur="4s" repeatCount="indefinite"/>') +
                '<circle r="3.5" fill="#2271b1" stroke="#fff" stroke-width="1.5"/>' + cursor + '</g>'
    }
    return '<svg class="bexp-oe__hint-art" viewBox="0 0 120 70" width="120" height="70" aria-hidden="true">' + box + body + '</svg>'
}

function button(action, label, title, extraClass) {
    return '<button type="button" class="button ' + (extraClass || '') + '" data-action="' + action + '"' +
        (title ? ' data-tip="' + escAttr(title) + '" aria-label="' + escAttr(title) + '"' : '') + '>' + escHtml(label) + '</button>'
}

/** Button with text (optionally with a dashicons icon). */
function textButton(action, id, label, disabled, extraClass, icon) {
    return '<button type="button" class="button button-small bexp-oe__btn ' + (extraClass || '') + '" data-action="' + action + '" data-id="' + id + '"' +
        (disabled ? ' disabled' : '') + '>' +
        (icon ? '<span class="dashicons dashicons-' + icon + '" aria-hidden="true"></span>' : '') +
        escHtml(label) + '</button>'
}

/** Icon button with a hint (title + aria-label). */
function iconButton(action, id, icon, label, disabled, extraClass) {
    return '<button type="button" class="button button-small bexp-oe__icon ' + (extraClass || '') + '" data-action="' + action + '" data-id="' + id + '"' +
        ' data-tip="' + escAttr(label) + '" aria-label="' + escAttr(label) + '"' + (disabled ? ' disabled' : '') + '>' +
        '<span class="dashicons dashicons-' + icon + '" aria-hidden="true"></span></button>'
}

/** Text with points -> polygon 0–1 (null when fewer than 3 points or an odd number of values). */
function parsePoints(text, W, H) {
    let values = null
    try {
        const json = JSON.parse(text)
        if (Array.isArray(json)) {
            values = json.flat(2).map(Number)
        }
    } catch (e) {
        values = null
    }
    if (!values) {
        // Numbering "1." / "1)" at the start of a line is skipped.
        const clean = text.split(/\r?\n/).map(function (line) { return line.replace(/^\s*\d+[.)]\s+/, '') }).join(' ')
        values = (clean.match(/-?\d+(?:\.\d+)?/g) || []).map(Number)
    }
    if (values.length < 6 || values.length % 2 || values.some(isNaN)) {
        return null
    }
    const fractions = values.every(function (v) { return v >= 0 && v <= 1 })
    const polygon = []
    for (let i = 0; i < values.length; i += 2) {
        polygon.push(fractions
            ? [clamp(values[i]), clamp(values[i + 1])]
            : [clamp(Math.round(values[i] / W * 100000) / 100000), clamp(Math.round(values[i + 1] / H * 100000) / 100000)])
    }
    return polygon
}

function copyPolygon(polygon) {
    return polygon ? polygon.map(copyPoint) : null
}

function escHtml(value) {
    return String(value).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    })
}

function escAttr(value) {
    return escHtml(value)
}

function copyPoint(p) {
    return [p[0], p[1]]
}

function roundPoint(p) {
    return [Math.round(p[0] * 100000) / 100000, Math.round(p[1] * 100000) / 100000]
}

function samePoint(a, b) {
    return Math.abs(a[0] - b[0]) < 1e-6 && Math.abs(a[1] - b[1]) < 1e-6
}

function clamp(v) {
    return Math.max(0, Math.min(1, v))
}

function clampShift(d, origin) {
    return Math.max(-origin, Math.min(1 - origin, d))
}

function centroid(points) {
    let x = 0
    let y = 0
    points.forEach(function (p) {
        x += p[0]
        y += p[1]
    })
    return [x / points.length, y / points.length]
}

(function () {
    init()
})()

function init() {
    const root = document.getElementById('bexp-outline-editor')
    if (root && window.bexpOutlineEditor) {
        new OutlineEditor(root, window.bexpOutlineEditor)
    }
}
