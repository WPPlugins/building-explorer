/* Building Explorer – interactive view: estate › building › floor › unit.
 * Subtree data is in <script type="application/json" class="bexp-viewer__data">,
 * unit details fetched from REST (modal window) or a separate page – depending on the settings. */

const SVG_NS = 'http://www.w3.org/2000/svg'
// URL prefix from the settings (Advanced › URLs), e.g. #unit-90; the old #bexp-90 is always recognized.
const HASH_PREFIX = '#' + ((window.bexpViewer && window.bexpViewer.hash) || 'bexp') + '-'
const HASH_LEGACY = '#bexp-'
const TIP_OFFSET = 16
const NARROW_PLAN = 640 // px – a plan narrower than this gets the phone layout (class is-narrow)

class BexpViewer {
    constructor(root, cfg) {
        this.root = root
        this.cfg = cfg
        this.t = cfg.i18n
        const data = JSON.parse(root.querySelector('.bexp-viewer__data').textContent)
        this.nodes = data.nodes
        this.statuses = data.statuses
        this.rootId = data.root
        this.followList = !!data.followList // linked list: scope of the open level (true) or always the whole embed
        this.current = this.rootId
        this.tipFor = null
        this.lastPointer = 'mouse'
        this.lists = [] // linked units lists (list="1") – they connect from units-list.js
        root.bexpViewer = this
        // Building / floor color from the settings (a theme can override the --bexp-area variable).
        if (cfg.areaColor) {
            root.style.setProperty('--bexp-area', cfg.areaColor)
        }
        // Dot color from the settings (Settings › Appearance) – the --bexp-dot variable in the dot styles.
        if (cfg.dotColor) {
            root.style.setProperty('--bexp-dot', cfg.dotColor)
        }
        // Area highlighting (Settings › Appearance): --bexp-show-<type> 1/0 (always / only on hover),
        // --bexp-fill-<type> opacity 0–1, --bexp-hover-<type> opacity on hover, --bexp-line-<type> outline width in px (0 = none);
        // type = building (estate view), floor (building view), unit (floor plan).
        Object.keys(cfg.highlight || {}).forEach(function (type) {
            const row = cfg.highlight[type]
            root.style.setProperty('--bexp-show-' + type, row.on ? '1' : '0')
            root.style.setProperty('--bexp-fill-' + type, String(row.fill / 100))
            root.style.setProperty('--bexp-hover-' + type, String((row.hover === undefined ? 50 : row.hover) / 100))
            root.style.setProperty('--bexp-line-' + type, String(row.line === false ? 0 : row.line === true || row.line === undefined ? 2 : row.line))
        })

        // Navigation look (Settings › Plan / the template): classes on the root – viewer.php sets them, an overridden template not.
        String(cfg.lookClass || '').split(' ').forEach(function (name) {
            if (name) {
                root.classList.add(name)
            }
        })

        this.el = {
            canvas: root.querySelector('.bexp-viewer__canvas'),
            back: root.querySelector('.bexp-viewer__back'),
            crumbs: root.querySelector('.bexp-viewer__crumbs'),
            nav: root.querySelector('.bexp-viewer__nav'),
            title: root.querySelector('.bexp-viewer__title'),
            counts: root.querySelector('.bexp-viewer__counts'),
            floornav: root.querySelector('.bexp-viewer__floornav'),
            stage: root.querySelector('.bexp-viewer__stage'),
            list: root.querySelector('.bexp-viewer__list'),
            legend: root.querySelector('.bexp-viewer__legend'),
            tip: root.querySelector('.bexp-viewer__tip'),
            modal: root.querySelector('.bexp-viewer__modal'),
            modalBody: root.querySelector('.bexp-viewer__modal-body')
        }

        // Narrow plan box (under 640 px – a phone, a narrow column, a sidebar layout): class is-narrow = the phone layout
        // (viewer.css, end): navigation above the image, floors and legend below – nothing over the units.
        if (window.ResizeObserver) {
            const narrow = function () {
                const on = root.clientWidth > 0 && root.clientWidth < NARROW_PLAN
                if (root.classList.contains('is-narrow') !== on) {
                    root.classList.toggle('is-narrow', on)
                }
            }
            narrow()
            new ResizeObserver(narrow).observe(root)
        }

        // "Above the plan": the navigation as a heading above the image – out of the plan box, so the layer over the
        // plan (floors, legend) keeps the size of the image.
        if (cfg.navStyle === 'above' && this.el.nav && this.el.canvas) {
            this.root.insertBefore(this.el.nav, this.el.canvas)
        }
        // Legend "below the plan": under the image, out of the layer over it.
        if (cfg.legendStyle === 'below' && this.el.legend && this.el.canvas) {
            this.el.canvas.after(this.el.legend)
        }

        // Units of this plan (and the apartments the garages / storage rooms belong to) – for the shared unit window.
        const self = this
        this.knownUnits = {}
        Object.keys(this.nodes).forEach(function (key) {
            const node = self.nodes[key]
            if (node.type === 'unit') {
                self.knownUnits[node.id] = true
                if (node.owner) {
                    self.knownUnits[node.owner.id] = true
                }
            }
        })
        this.modalProvider = {
            dialog: this.el.modal,
            cfg: cfg,
            knows: function (id) { return !!self.knownUnits[id] },
            // After the window (opened from the URL) closes – the URL of the current level.
            returnUrl: function () { return self.levelUrl(self.current) }
        }

        this.bind()
        this.fromHash(true)
        unitModal.register(this.modalProvider)
    }

    // ---------- Zdarzenia ----------

    bind() {
        const self = this

        // Floors as a drop-down : a choice jumps to the floor.
        this.root.addEventListener('change', function (e) {
            if (e.target.classList && e.target.classList.contains('bexp-viewer__floors-select') && e.target.value) {
                self.go(parseInt(e.target.value, 10))
            }
        })

        this.root.addEventListener('pointerdown', function (e) {
            self.lastPointer = e.pointerType || 'mouse'
        })

        this.root.addEventListener('click', function (e) {
            const nav = e.target.closest('[data-go]')
            if (nav) {
                e.preventDefault()
                self.go(parseInt(nav.dataset.go, 10))
                return
            }
            const target = e.target.closest('[data-node]')
            if (target && self.root.contains(target)) {
                e.preventDefault()
                const id = parseInt(target.dataset.node, 10)
                // Touch: the first tap on an outline shows the information, the second – enters.
                if (self.lastPointer === 'touch' && isShape(target) && self.tipFor !== id) {
                    self.showTip(id, target, null)
                    return
                }
                self.activate(id)
            }
        })

        this.root.addEventListener('keydown', function (e) {
            const target = e.target.closest('[data-node]')
            if (target && isShape(target) && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault()
                self.activate(parseInt(target.dataset.node, 10))
            }
        })

        // Tooltip: only over the outlines on the plan, follows the cursor.
        this.root.addEventListener('mousemove', function (e) {
            if (self.lastPointer === 'touch') {
                return
            }
            const target = e.target.closest('[data-node]')
            if (target && isShape(target)) {
                const id = parseInt(target.dataset.node, 10)
                if (self.tipFor !== id) {
                    self.showTip(id, target, e)
                    self.highlight(id, true)
                } else {
                    self.moveTip(e.clientX, e.clientY)
                }
            }
        })
        this.root.addEventListener('mouseover', function (e) {
            const target = e.target.closest('.bexp-viewer__item [data-node]')
            if (target) {
                self.highlight(parseInt(target.dataset.node, 10), true)
            }
        })
        this.root.addEventListener('mouseout', function (e) {
            const target = e.target.closest('[data-node]')
            if (target && (!e.relatedTarget || !target.contains(e.relatedTarget))) {
                if (isShape(target)) {
                    self.hideTip()
                }
                self.highlight(parseInt(target.dataset.node, 10), false)
            }
        })
        // Keyboard: tooltip at the outline (no cursor).
        this.root.addEventListener('focusin', function (e) {
            const target = e.target.closest('[data-node]')
            if (target && isShape(target)) {
                self.showTip(parseInt(target.dataset.node, 10), target, null)
            }
        })
        this.root.addEventListener('focusout', function () {
            self.hideTip()
        })

        window.addEventListener('popstate', function () {
            self.fromHash(false)
        })
    }

    // ---------- Nawigacja ----------

    /** State from the URL (#bexp-ID): a level or a unit (the plan shows its floor, unitModal opens the window). */
    fromHash(initial) {
        const match = hashId()
        const node = match ? this.nodes[match] : null
        // #bexp-ID outside this plan (e.g. a unit opened from a separate units list on the same page) – no change.
        if (match && !node && !initial) {
            return
        }

        if (node && node.type === 'unit') {
            if (this.current !== (node.parent || this.rootId) || initial) {
                this.show(node.parent || this.rootId)
            }
            return
        }
        if (node && this.reachable(node.id)) {
            this.show(node.id)
        } else if (initial || this.current !== this.rootId) {
            this.show(this.rootId)
        }
    }

    go(id) {
        if (!this.nodes[id] || id === this.current || !this.reachable(id)) {
            return
        }
        window.history.pushState(null, '', this.levelUrl(id))
        this.show(id)
        // View scrolled to the top if its start went off screen.
        if (this.root.getBoundingClientRect().top < 0) {
            this.root.scrollIntoView({ block: 'start', behavior: prefersReducedMotion() ? 'auto' : 'smooth' })
        }
    }

    /** Level URL: root = page URL without #bexp-, the rest = #bexp-ID. */
    levelUrl(id) {
        return id === this.rootId ? window.location.pathname + window.location.search : HASH_PREFIX + id
    }

    /** Can the node be opened: a unit by its status; a building / floor unless it (or a building above it) is locked. */
    isInteractive(node) {
        if (node.type === 'unit') {
            return !!node.clickable
        }
        return this.reachable(node.id)
    }

    /** False when the node or any level above it is locked (a locked building – its floors cannot be entered either). */
    reachable(id) {
        for (let node = this.nodes[id]; node; node = node.parent ? this.nodes[node.parent] : null) {
            if (node.locked) {
                return false
            }
        }
        return true
    }

    activate(id) {
        const node = this.nodes[id]
        if (!node) {
            return
        }
        if (node.type === 'unit') {
            // noUnitWindow: Plan tab preview in Settings – the unit card has its own tab (Appearance::render_preview).
            if (!node.clickable || this.cfg.noUnitWindow) {
                return
            }
            // A garage / storage room also opens its own details (the link with the apartment is visible in the window).
            if (this.cfg.displayMode === 'page') {
                window.location.href = node.url
            } else {
                this.hideTip()
                unitModal.open(id, true, this.modalProvider, null)
            }
            return
        }
        this.go(id)
    }

    // ---------- Linked units list ----------

    /** Connecting a list (units-list.js) – it gets the scope of the current level right away. */
    attachList(list) {
        this.lists.push(list)
        this.renderList(this.nodes[this.current]) // no units in the simple list (the list shows them now)
        list.setScope(this.scope(this.followList ? this.current : this.rootId))
    }

    /** List scope for a level: level type + IDs of all units below it. */
    scope(id) {
        const node = this.nodes[id]
        return { level: node.type, units: this.unitsUnder(id) }
    }

    unitsUnder(id) {
        const units = {}
        const self = this
        const walk = function (nodeId) {
            const node = self.nodes[nodeId]
            if (!node) {
                return
            }
            if (node.type === 'unit') {
                units[node.id] = true
                return
            }
            const children = node.children || []
            children.forEach(walk)
        }
        walk(id)
        return units
    }

    /** List row under the cursor / focus: highlights the unit or the building / floor it is in. */
    highlightUnit(unitId, on) {
        let node = this.nodes[unitId]
        while (node && node.parent && node.parent !== this.current) {
            node = this.nodes[node.parent]
        }
        if (node && node.parent === this.current) {
            this.highlight(node.id, on, true)
        }
    }

    // ---------- Renderowanie ----------

    show(id) {
        this.current = id
        this.hideTip()
        const node = this.nodes[id]

        this.renderNav(node)
        this.renderFloorNav(node)
        this.renderStage(node)
        this.renderDots(node)
        this.renderList(node)
        this.renderLegend(node)
        this.renderEdit(node)
        this.renderTour(node)
        this.root.dataset.level = node.type
        if (this.lists.length && this.followList) {
            const scope = this.scope(id)
            this.lists.forEach(function (list) { list.setScope(scope) })
        }
    }

    /** Back to the level above + breadcrumbs + name of the current level. */
    renderNav(node) {
        const chain = []
        let n = node
        while (n) {
            chain.unshift(n)
            n = n.parent && this.nodes[n.parent] ? this.nodes[n.parent] : null
        }

        const parent = chain.length > 1 ? chain[chain.length - 2] : null
        // Top level (e.g. estate): the panel would show only the name – redundant (the page has its own title), panel hidden.
        if (this.el.nav) {
            this.el.nav.hidden = !parent
        }
        this.el.back.hidden = !parent
        if (parent) {
            this.el.back.dataset.go = parent.id
            this.el.back.setAttribute('aria-label', this.t.backTo.replace('%s', parent.title))
            this.el.back.title = this.t.backTo.replace('%s', parent.title)
            // The parent name next to the arrow – shown only in the compact "pill" navigation (viewer.css).
            this.el.back.innerHTML = '<span aria-hidden="true">‹</span><span class="bexp-viewer__back-label" aria-hidden="true">' + esc(parent.title) + '</span>'
        }

        this.el.crumbs.hidden = chain.length < 2
        this.el.crumbs.innerHTML = chain.length < 2 ? '' : '<ol>' + chain.slice(0, -1).map(function (item) {
            return '<li><a href="' + HASH_PREFIX + item.id + '" data-go="' + item.id + '">' + esc(item.title) + '</a></li>'
        }).join('') + '</ol>'

        this.el.title.textContent = node.title
        this.el.counts.textContent = '' // availability is shown in the tooltips over the outlines
    }

    /**
     * Discreet "Edit" link (bottom right corner of the plan) to edit the current estate / building / floor – only when
     * the data has an edit URL (logged in with the capability). The element is added by the script – works in an overridden template too.
     */
    renderEdit(node) {
        let link = this.root.querySelector('.bexp-viewer__edit')
        if (!node.edit) {
            if (link) {
                link.hidden = true
            }
            return
        }
        if (!link) {
            const overlay = this.root.querySelector('.bexp-viewer__overlay') || this.el.canvas
            link = document.createElement('a')
            link.className = 'bexp-viewer__edit'
            link.innerHTML = '<svg width="12" height="12" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M11.5 1.5l3 3L5 14H2v-3z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg><span></span>'
            overlay.appendChild(link)
        }
        link.hidden = false
        link.href = node.edit
        link.querySelector('span').textContent = this.t.edit || 'Edit'
        const label = (this.t.editItem || '%s').replace('%s', node.title)
        link.title = label
        link.setAttribute('aria-label', label)
    }

    /**
     * "360° tour" / "Video" button (top right corner of the plan) – when the current estate / building has a tour (node.tour).
     * Embeddable: a window with a frame created only after the click (no connections to the service before), closing removes the frame.
     * Plain link: new tab. Elements added by the script – they work in an overridden viewer.php template too.
     */
    renderTour(node) {
        let button = this.root.querySelector('.bexp-viewer__tour')
        if (!node.tour) {
            if (button) {
                button.hidden = true
            }
            return
        }
        if (!button) {
            const overlay = this.root.querySelector('.bexp-viewer__overlay') || this.el.canvas
            button = document.createElement('button')
            button.type = 'button'
            button.className = 'bexp-viewer__tour'
            overlay.appendChild(button)
            const self = this
            button.addEventListener('click', function () {
                const current = self.nodes[self.current]
                if (current && current.tour) {
                    self.openTour(current, button)
                }
            })
        }
        const label = node.tour.kind === 'video' ? (this.t.video || 'Video') : (this.t.tour || '360° tour')
        const icon = node.tour.kind === 'video'
            ? '<path d="m6.5 4.5 8 5.5-8 5.5z" fill="currentColor"/>'
            // 360°: an object with an orbit ending in an arrow (the orbit passes behind the object).
            : '<circle cx="10" cy="7" r="3.2" fill="none" stroke="currentColor" stroke-width="1.4"/>' +
              '<path d="M6.5 15.6C3.8 15 2 13.8 2 12.4c0-1.3 1.5-2.4 3.9-3M14.1 9.4c2.4.6 3.9 1.7 3.9 3 0 1.9-3.4 3.4-7.8 3.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>' +
              '<path d="m11.6 14.3-1.6 1.6 1.6 1.6" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>'
        button.hidden = false
        button.innerHTML = '<svg width="16" height="16" viewBox="0 0 20 20" aria-hidden="true" focusable="false">' + icon + '</svg><span>' + esc(label) + '</span>' + (node.tour.src ? '' : ' <span aria-hidden="true">↗</span>')
        button.setAttribute('aria-label', label + ' – ' + node.title + (node.tour.src ? '' : ' (' + (this.t.openNew || '') + ')'))
    }

    openTour(node, opener) {
        const tour = node.tour
        if (!tour.src) {
            window.open(tour.url, '_blank', 'noopener')
            return
        }
        let d = this.root.querySelector('dialog.bexp-viewer__tour-modal')
        if (!d) {
            d = document.createElement('dialog')
            d.className = 'bexp-viewer__tour-modal'
            d.innerHTML = '<div class="bexp-viewer__tour-inner">'
                + '<div class="bexp-viewer__tour-head"><p class="bexp-viewer__tour-title"></p>'
                + '<a class="bexp-viewer__tour-link" target="_blank" rel="noopener"></a>'
                + '<button type="button" class="bexp-viewer__close" aria-label="' + esc(this.t.close || 'Close') + '">&times;</button></div>'
                + '<div class="bexp-viewer__tour-frame" data-bexp-embed></div></div>'
            this.root.appendChild(d)
            d.addEventListener('click', function (e) {
                if (e.target === d || e.target.closest('.bexp-viewer__close')) {
                    closeDialog(d)
                }
            })
            d.addEventListener('cancel', function (e) { // Esc – close with animation
                e.preventDefault()
                closeDialog(d)
            })
            d.addEventListener('close', function () {
                document.documentElement.classList.remove('bexp-modal-open')
                if (d.opener && document.contains(d.opener)) {
                    d.opener.focus({ preventScroll: true })
                }
                d.opener = null
            })
        }
        const label = tour.kind === 'video' ? (this.t.video || 'Video') : (this.t.tour || '360° tour')
        const title = node.title + ' – ' + label
        d.setAttribute('aria-label', title)
        d.querySelector('.bexp-viewer__tour-title').textContent = title
        const link = d.querySelector('.bexp-viewer__tour-link')
        link.href = tour.url
        link.innerHTML = esc(this.t.openNew || '') + ' <span aria-hidden="true">↗</span>'
        // The frame only now (after the click); the window's "close" removes it (listener on [data-bexp-embed].is-playing below).
        const box = d.querySelector('.bexp-viewer__tour-frame')
        box.querySelectorAll('iframe, .bexp-consent').forEach(function (old) { old.remove() })
        const load = function () {
            box.appendChild(embedFrame(tour.src, title))
            box.classList.add('is-playing')
        }
        // A consent plugin on the site and no consent to marketing cookies – ask first (bexpConsent).
        if (bexpConsent.missing()) {
            bexpConsent.ask(box, tour.provider, tour.url, load)
        } else {
            load()
        }
        d.opener = opener
        openDialog(d)
        document.documentElement.classList.add('bexp-modal-open')
        d.querySelector('.bexp-viewer__close').focus()
    }

    /**
     * Quick jump between siblings: floor up / down (the parent's floors are sorted from the highest)
     * and, at the building level, previous / next building of the estate.
     */
    renderFloorNav(node) {
        if (['elevator', 'tabs', 'select'].indexOf(this.cfg.floorNav) !== -1) {
            this.renderFloors(node)
            return
        }
        const parent = (node.type === 'floor' || node.type === 'building') && node.parent ? this.nodes[node.parent] : null
        // "Dots" mode (Settings › Plan) – instead of the buttons a bar of dots on the image (renderDots); like the other
        // floor looks, no "previous / next building" buttons on the building either.
        if (!parent || this.cfg.floorNav === 'dots') {
            this.el.floornav.innerHTML = ''
            return
        }
        const self = this
        const siblings = parent.children.filter(function (id) { return self.nodes[id] && self.nodes[id].type === node.type })
        if (siblings.length < 2) {
            this.el.floornav.innerHTML = ''
            return
        }
        const i = siblings.indexOf(node.id)
        const first = i > 0 ? siblings[i - 1] : null
        const second = i < siblings.length - 1 ? siblings[i + 1] : null
        const isBuilding = node.type === 'building'

        this.el.floornav.innerHTML =
            navButton(first, isBuilding ? '◀' : '▲', isBuilding ? this.t.buildingPrev : this.t.floorUp, first ? this.nodes[first].title : '') +
            navButton(second, isBuilding ? '▶' : '▼', isBuilding ? this.t.buildingNext : this.t.floorDown, second ? this.nodes[second].title : '')
    }

    /**
     * Floors of the building at once: elevator = a column of floor numbers, tabs = a row of floor names,
     * select = a drop-down. On a floor and on the building (elevation) – jumps straight to the chosen floor.
     */
    renderFloors(node) {
        const self = this
        const box = this.el.floornav
        const building = node.type === 'floor' ? this.nodes[node.parent] : (node.type === 'building' ? node : null)
        const floors = building && building.children ? building.children.filter(function (id) { return self.nodes[id] && self.nodes[id].type === 'floor' }) : []
        if (floors.length < 2) {
            box.innerHTML = ''
            return
        }
        const mode = this.cfg.floorNav
        if (mode === 'select') {
            box.innerHTML = '<label class="bexp-viewer__floors is-select"><span class="bexp-viewer__floors-label">' + esc(this.t.floors || '') + '</span>' +
                '<select class="bexp-viewer__floors-select" aria-label="' + escAttr(this.t.chooseFloor || '') + '">' +
                (node.type === 'floor' ? '' : '<option value="" selected>' + esc(this.t.chooseFloor || '') + '</option>') +
                floors.map(function (id) {
                    return '<option value="' + id + '"' + (id === node.id ? ' selected' : '') + '>' + esc(self.nodes[id].title) + '</option>'
                }).join('') + '</select></label>'
            return
        }
        box.innerHTML = '<nav class="bexp-viewer__floors is-' + mode + '" aria-label="' + escAttr(this.t.floors || '') + '"><ol>' +
            floors.map(function (id) {
                const floor = self.nodes[id]
                const active = id === node.id
                // Elevator: the storey number (the full name for screen readers and in the tooltip); tabs: the name.
                const short = mode === 'elevator' && floor.level !== undefined && floor.level !== null ? String(floor.level) : floor.title
                return '<li><a class="bexp-viewer__floors-item' + (active ? ' is-active' : '') + '" href="' + HASH_PREFIX + id + '" data-go="' + id + '"' +
                    (active ? ' aria-current="page"' : '') + ' title="' + escAttr(floor.title) + '">' +
                    (short === floor.title ? esc(short) : '<span aria-hidden="true">' + esc(short) + '</span><span class="bexp-viewer__sr">' + esc(floor.title) + '</span>') +
                    '</a></li>'
            }).join('') + '</ol></nav>'
    }

    /**
     * "Dots" mode: a vertical bar on the right, at mid-height of the image – one dot per building floor
     * (from the highest). Current floor filled; floor name on hover / focus. At the building level
     * (elevation) too – jumps straight to the chosen floor.
     */
    renderDots(node) {
        if (this.cfg.floorNav !== 'dots') {
            return
        }
        const self = this
        const building = node.type === 'floor' ? this.nodes[node.parent] : (node.type === 'building' ? node : null)
        const floors = building && building.children ? building.children.filter(function (id) { return self.nodes[id] && self.nodes[id].type === 'floor' }) : []
        if (floors.length < 2) {
            return
        }
        this.el.stage.insertAdjacentHTML('beforeend',
            '<nav class="bexp-viewer__dots" aria-label="' + escAttr(this.t.floors || '') + '"><ol>' +
            floors.map(function (id) {
                const active = id === node.id
                return '<li><a class="bexp-viewer__dot-link' + (active ? ' is-active' : '') + '" href="' + HASH_PREFIX + id + '" data-go="' + id + '"' + (active ? ' aria-current="page"' : '') + '>' +
                    '<span class="bexp-viewer__dot-label">' + esc(self.nodes[id].title) + '</span></a></li>'
            }).join('') +
            '</ol></nav>')
        // narrow plan: the dots are a scrolling row of named buttons under the image – show the current floor
        const list = this.el.stage.querySelector('.bexp-viewer__dots ol')
        const current = list && list.querySelector('.is-active')
        if (current && list.scrollWidth > list.clientWidth) {
            list.scrollLeft = current.parentElement.offsetLeft - list.offsetLeft - 8
        }
    }

    renderStage(node) {
        const stage = this.el.stage
        this.el.canvas.classList.toggle('has-plan', !!node.image)
        if (!node.image) {
            stage.innerHTML = '<p class="bexp-viewer__empty">' + esc(this.t.noPlan) + '</p>'
            return
        }

        const W = node.image.width
        const H = node.image.height
        const self = this
        let shapes = ''

        node.children.forEach(function (id) {
            const child = self.nodes[id]
            if (!child || !child.polygon || (child.type === 'unit' && !child.visible)) {
                return
            }
            const points = child.polygon.map(function (p) { return (p[0] * W) + ',' + (p[1] * H) }).join(' ')
            const info = self.stateInfo(child)
            const interactive = self.isInteractive(child)
            const label = child.title + (child.note ? ' – ' + child.note : '') + (info.label ? ' – ' + info.label : '')
            shapes += '<polygon class="bexp-viewer__shape ' + info.className + (interactive ? '' : ' is-disabled') + '"' +
                ' points="' + points + '" data-node="' + id + '" style="--bexp-shape-color:' + escAttr(info.color) + '"' +
                ' tabindex="0" role="' + (interactive ? 'button' : 'img') + '"' +
                ' aria-label="' + escAttr(label) + '"' + (interactive ? '' : ' aria-disabled="true"') + '></polygon>'
        })

        stage.innerHTML =
            '<div class="bexp-viewer__plan" style="aspect-ratio:' + W + ' / ' + H + '">' +
                '<img src="' + escAttr(node.image.url) + '"' + (node.image.srcset ? ' srcset="' + escAttr(node.image.srcset) + '" sizes="100vw"' : '') +
                ' width="' + W + '" height="' + H + '" alt="' + escAttr(node.image.alt || node.title) + '" decoding="async">' +
                '<svg xmlns="' + SVG_NS + '" viewBox="0 0 ' + W + ' ' + H + '" preserveAspectRatio="none" role="group" aria-label="' + escAttr(node.title) + '">' + shapes + '</svg>' +
            '</div>'
        this.applyMatch()
    }

    // ---------- Narrowing from the filters of the list below the plan ----------

    /** match = { unitId: true } of units matching the list filters, or null (no active filters). */
    setMatch(match) {
        this.match = match
        this.applyMatch()
    }

    /** Dims unit outlines outside the filters and buildings / floors without any matching unit. */
    applyMatch() {
        const self = this
        const match = this.match
        this.root.classList.toggle('is-filtered', !!match)
        this.el.stage.querySelectorAll('.bexp-viewer__shape').forEach(function (shape) {
            let off = false
            if (match) {
                const id = parseInt(shape.dataset.node, 10)
                off = !Object.keys(self.unitsUnder(id)).some(function (unit) { return match[unit] })
            }
            shape.classList.toggle('is-dimmed', off)
        })
    }

    /** List of items – only when the level has no image (with a plan, navigation only by clicking an outline). */
    renderList(node) {
        const self = this
        // With a linked units list only buildings / floors stay here – that list shows the units.
        const children = this.lists.length ? node.children.filter(function (id) { return self.nodes[id] && self.nodes[id].type !== 'unit' }) : node.children
        this.el.list.hidden = !!node.image || (this.lists.length > 0 && !children.length)
        if (this.el.list.hidden) {
            this.el.list.innerHTML = ''
            return
        }
        if (!children.length) {
            this.el.list.innerHTML = '<li class="bexp-viewer__item is-empty">' + esc(this.t.noUnits) + '</li>'
            return
        }
        this.el.list.innerHTML = children.map(function (id) {
            const child = self.nodes[id]
            const info = self.stateInfo(child)
            const isUnit = child.type === 'unit'
            const interactive = self.isInteractive(child)
            const metaParts = isUnit ? child.summary.slice() : [] // "Information on the plan" only in the tooltip
            if (child.owner) {
                metaParts.push(self.t.belongsTo.replace('%s', child.owner.title))
            }
            const meta = metaParts.length ? '<span class="bexp-viewer__item-meta">' + esc(metaParts.join(' · ')) + '</span>' : ''
            const state = isUnit && info.label ? '<span class="bexp-viewer__item-state">' + (isUnit ? '<span class="bexp-viewer__dot" style="background:' + escAttr(info.statusColor || info.color) + '"></span>' : '') + esc(info.label) + '</span>' : ''
            const inner = '<span class="bexp-viewer__item-title">' + esc(child.title) + '</span>' + state + meta +
                (interactive ? '<span class="bexp-viewer__item-arrow" aria-hidden="true">›</span>' : '')

            return '<li class="bexp-viewer__item ' + info.className + '">' +
                (interactive
                    ? '<button type="button" class="bexp-viewer__item-btn" data-node="' + id + '">' + inner + '</button>'
                    : '<span class="bexp-viewer__item-btn is-disabled" data-node="' + id + '">' + inner + '</span>') +
            '</li>'
        }).join('')
    }

    renderLegend(node) {
        const self = this
        const used = {}
        node.children.forEach(function (id) {
            const child = self.nodes[id]
            // Legend only for colors actually used on the plan (one color = no legend).
            if (child && child.type === 'unit' && child.visible && self.byStatus('unit')) {
                used[child.status] = true
            } else if (child && child.type !== 'unit' && self.byStatus(child.type) && child.availability) {
                // Buildings / floors colored by availability – the legend shows the colors used.
                used[child.availability] = true
            }
        })
        const keys = Object.keys(this.statuses).filter(function (key) { return used[key] })
        this.el.legend.hidden = !keys.length || !node.image
        this.el.legend.innerHTML = keys.map(function (key) {
            return '<li><span class="bexp-viewer__dot" style="background:' + escAttr(self.statuses[key].color) + '"></span>' + esc(self.statuses[key].label) + '</li>'
        }).join('')
    }

    /** Color, label and state class (unit: status color; building / floor: color from the settings or by availability). */
    /** Color by availability / status for the area type (Settings › Appearance); otherwise one color --bexp-area. */
    byStatus(type) {
        const row = (this.cfg.highlight || {})[type]
        return row ? !!row.status : type === 'unit'
    }

    stateInfo(node) {
        if (node.type === 'unit') {
            const status = this.statuses[node.status] || {}
            const statusColor = status.color || '#888'
            // statusColor – the status dot in the list below the plan always in the status color.
            return { color: this.byStatus('unit') ? statusColor : 'var(--bexp-area, var(--bexp-accent))', statusColor: statusColor, label: status.label || '', className: 'is-unit is-status-' + node.status }
        }
        const byAvailability = this.byStatus(node.type) && node.availability && this.statuses[node.availability]
        return {
            color: byAvailability ? this.statuses[node.availability].color : 'var(--bexp-area, var(--bexp-accent))',
            label: this.countsText(node),
            className: 'is-area is-' + node.type + (byAvailability ? ' is-avail-' + node.availability : '')
        }
    }

    /** Availability text (for screen readers): "Available: 1, Reserved: 2, Sold: 1". */
    countsText(node) {
        const rows = this.countsRows(node)
        if (!rows) {
            return ''
        }
        return rows.length ? rows.map(function (r) { return r.label + ': ' + r.count }).join(', ') : this.t.noUnits
    }

    /**
     * Counter rows by public statuses visible on the plan (null = counters disabled in the settings).
     * A status with "visible on the plan" unticked has no row (as in the legend); no `visible` = older data – visible.
     */
    countsRows(node) {
        if (!this.cfg.showCounts || node.type === 'unit' || !node.counts) {
            return null
        }
        if (!node.counts.total) {
            return []
        }
        const byStatus = node.counts.byStatus || {}
        const self = this
        return Object.keys(this.statuses).filter(function (key) {
            return self.statuses[key].visible !== false
        }).map(function (key) {
            return { label: self.statuses[key].label, color: self.statuses[key].color, count: byStatus[key] || 0 }
        })
    }

    /** Unit tooltip: parameters as a table (label | value) – the same look as the counts table of a building. */
    paramsTable(node) {
        if (node.params && node.params.length) {
            return '<table class="bexp-viewer__tip-table is-params"><tbody>' + node.params.map(function (p) {
                return '<tr' + (p[2] ? ' data-key="' + esc(p[2]) + '"' : '') + '><th scope="row">' + esc(p[0]) + '</th><td>' + esc(p[1]) + '</td></tr>'
            }).join('') + '</tbody></table>'
        }
        // Older page data (e.g. an overridden template) – one line.
        return node.summary && node.summary.length ? '<span class="bexp-viewer__tip-meta">' + esc(node.summary.join(' · ')) + '</span>' : ''
    }

    /** Table in the tooltip: status | count (counts in one column, right-aligned). */
    countsTable(node) {
        const rows = this.countsRows(node)
        if (!rows) {
            return ''
        }
        if (!rows.length) {
            return '<span class="bexp-viewer__tip-meta">' + esc(this.t.noUnits) + '</span>'
        }
        return '<table class="bexp-viewer__tip-table"><tbody>' + rows.map(function (r) {
            return '<tr><th scope="row"><span class="bexp-viewer__dot" style="background:' + escAttr(r.color) + '"></span>' + esc(r.label) + '</th><td>' + r.count + '</td></tr>'
        }).join('') + '</tbody></table>'
    }

    /** Outline highlight; with a linked list also of the unit rows (the unit or all units of the building / floor). */
    highlight(id, on, fromList) {
        this.root.querySelectorAll('[data-node="' + id + '"]').forEach(function (el) {
            el.classList.toggle('is-hover', on)
        })
        if (this.lists.length && !fromList && this.nodes[id]) {
            const units = Object.keys(this.unitsUnder(id))
            this.lists.forEach(function (list) { list.mark(units, on) })
        }
    }

    // ---------- Dymek ----------

    /** Shows the tooltip; with a mouse – at the cursor, from keyboard/touch – above the outline. */
    showTip(id, target, mouseEvent) {
        const node = this.nodes[id]
        if (!node) {
            return
        }
        const info = this.stateInfo(node)
        const isUnit = node.type === 'unit'
        const interactive = this.isInteractive(node)

        // Unit: status + parameters. Building/floor: table of unit counts by status (locked building: without – not on sale yet).
        const table = isUnit || node.locked ? '' : this.countsTable(node)
        this.el.tip.innerHTML =
            '<strong class="bexp-viewer__tip-title">' + esc(node.title) + '</strong>' +
            // Unit type badge (shop, garage…; apartments have none).
            (isUnit && node.typeLabel ? '<span class="bexp-viewer__tip-type">' + esc(node.typeLabel) + '</span>' : '') +
            (isUnit && info.label ? '<span class="bexp-viewer__tip-state"><span class="bexp-viewer__dot" style="background:' + escAttr(info.color) + '"></span>' + esc(info.label) + '</span>' : '') +
            (isUnit ? this.paramsTable(node) : '') +
            (node.owner ? '<span class="bexp-viewer__tip-owner">' + esc(this.t.belongsTo.replace('%s', node.owner.title)) + '</span>' : '') +
            (node.note ? '<span class="bexp-viewer__tip-note">' + esc(node.note) + '</span>' : '') +
            table +
            // On touch a hint that the second tap opens (with a mouse clickability shows by the cursor).
            (interactive && this.lastPointer === 'touch' ? '<span class="bexp-viewer__tip-cta">' + esc(isUnit ? this.t.details : this.t.enter) + ' ›</span>' : '')
        this.el.tip.hidden = false
        this.tipFor = id

        if (mouseEvent) {
            this.moveTip(mouseEvent.clientX, mouseEvent.clientY)
            return
        }
        const r = target.getBoundingClientRect()
        this.placeTip(r.left + r.width / 2, r.top, r.bottom, true)
    }

    /** Tooltip at the cursor (bottom right; at the edge – on the other side). */
    moveTip(clientX, clientY) {
        const box = this.el.canvas.getBoundingClientRect()
        const tip = this.el.tip
        let left = clientX - box.left + TIP_OFFSET
        let top = clientY - box.top + TIP_OFFSET
        if (left + tip.offsetWidth > box.width - 4) {
            left = clientX - box.left - tip.offsetWidth - TIP_OFFSET
        }
        if (top + tip.offsetHeight > box.height - 4) {
            top = clientY - box.top - tip.offsetHeight - TIP_OFFSET
        }
        tip.style.left = Math.max(4, left) + 'px'
        tip.style.top = Math.max(4, top) + 'px'
    }

    placeTip(centerX, topY, bottomY) {
        const box = this.el.canvas.getBoundingClientRect()
        const tip = this.el.tip
        let left = centerX - box.left - tip.offsetWidth / 2
        left = Math.max(4, Math.min(left, box.width - tip.offsetWidth - 4))
        let top = topY - box.top - tip.offsetHeight - 8
        if (top < 4) {
            top = bottomY - box.top + 8
        }
        tip.style.left = left + 'px'
        tip.style.top = top + 'px'
    }

    hideTip() {
        this.el.tip.hidden = true
        if (this.tipFor) {
            this.highlight(this.tipFor, false)
        }
        this.tipFor = null
    }
}

// ---------- Unit window: one per page (plan, units list, several blocks) ----------
// Views register as "providers": own <dialog> (theme styles from their container), knows(id) and returnUrl().
// A #bexp-ID URL opens the window only once – at the first provider that knows this unit (no double windows).

const unitModal = {
    providers: [],
    provider: null,
    unitId: 0,
    pushed: false,
    opener: null,
    initialDone: false,

    register(provider) {
        this.providers.push(provider)
        this.bind(provider.dialog)
        const id = hashId()
        if (!this.initialDone && id && provider.knows(id)) {
            this.initialDone = true
            this.open(id, false, provider, null)
        }
    },

    bind(dialog) {
        const self = this
        if (!dialog || dialog.dataset.bexpBound) {
            return
        }
        dialog.dataset.bexpBound = '1'
        dialog.addEventListener('click', function (e) {
            if (e.target === dialog || e.target.closest('.bexp-viewer__close')) {
                self.close(false)
                return
            }
            // Linked unit (apartment ↔ garage / storage room) – in the same window, without a new history entry.
            const link = e.target.closest('a[data-bexp-unit]')
            if (link && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) {
                e.preventDefault()
                self.navigate(parseInt(link.dataset.bexpUnit, 10))
            }
        })
        dialog.addEventListener('cancel', function (e) {
            e.preventDefault()
            self.close(false)
        })
        dialog.addEventListener('close', function () {
            document.documentElement.classList.remove('bexp-modal-open')
            if (self.opener && document.contains(self.opener)) {
                self.opener.focus({ preventScroll: true })
            }
            self.opener = null
        })
    },

    /** Open and not in the middle of the closing animation. */
    isOpen() {
        return !!(this.provider && this.provider.dialog.open && !this.provider.dialog.classList.contains('is-closing'))
    },

    /** Opens a unit; push = new history entry (#bexp-ID), opener = element the focus returns to. */
    open(id, push, provider, opener) {
        // Another window open (e.g. from a second block) – closed without touching the history.
        if (this.isOpen() && this.provider !== provider) {
            this.provider.dialog.close()
        }
        if (push) {
            if (!this.isOpen()) {
                this.opener = opener || null
            }
            window.history.pushState(null, '', HASH_PREFIX + id)
            this.pushed = true
        }
        this.provider = provider
        this.unitId = id
        this.bind(provider.dialog)

        const dialog = provider.dialog
        const body = dialog.querySelector('.bexp-viewer__modal-body')
        const t = provider.cfg.i18n
        // Window already open (e.g. apartment → garage): the old content stays dimmed until the new one loads.
        const switching = this.isOpen() && body.querySelector('.bexp-unit')
        if (switching) {
            body.classList.add('is-busy')
        } else {
            body.innerHTML = '<p class="bexp-viewer__loading">' + esc(t.loading) + '</p>'
        }
        openDialog(dialog)
        document.documentElement.classList.add('bexp-modal-open')

        const self = this
        // Logged in: nonce – REST knows the user ("Edit" button); guest: no header.
        const headers = { Accept: 'application/json' }
        if (window.bexpViewer && window.bexpViewer.nonce) {
            headers['X-WP-Nonce'] = window.bexpViewer.nonce
        }
        fetch(provider.cfg.unitUrl + id, { headers: headers, credentials: 'same-origin' })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error(response.status)
                }
                return response.json()
            })
            .then(function (data) {
                if (self.unitId !== id) {
                    return // another unit was opened in the meantime
                }
                const from = dialog.getBoundingClientRect().height
                body.classList.remove('is-busy')
                body.innerHTML = data.html
                if (switching) {
                    dialog.scrollTop = 0
                }
                animateHeight(dialog, from)
                const heading = body.querySelector('h2')
                if (heading) {
                    heading.setAttribute('tabindex', '-1')
                    heading.focus()
                }
            })
            .catch(function () {
                if (self.unitId === id) {
                    body.classList.remove('is-busy')
                    body.innerHTML = '<p class="bexp-viewer__error">' + esc(t.loadError) + '</p>'
                }
            })
    },

    /** Another unit in the open window: URL replaced (closing / Back returns to where the window was opened from). */
    navigate(id) {
        if (!this.isOpen() || !id) {
            return
        }
        window.history.replaceState(null, '', HASH_PREFIX + id)
        this.open(id, false, this.provider, null)
    },

    /** fromHistory = URL already changed (Back); otherwise we go back from the window's entry or replace the URL with the level. */
    close(fromHistory) {
        if (!this.isOpen()) {
            return
        }
        closeDialog(this.provider.dialog)
        this.unitId = 0
        if (fromHistory) {
            this.pushed = false
            return
        }
        if (this.pushed) {
            this.pushed = false
            window.history.back()
        } else {
            window.history.replaceState(null, '', this.provider.returnUrl())
        }
    },

    fromHistory() {
        const id = hashId()
        const provider = id ? this.providers.find(function (p) { return p.knows(id) }) : null
        if (provider) {
            if (!(this.isOpen() && this.unitId === id)) {
                this.open(id, false, provider, null)
            }
        } else if (this.isOpen()) {
            this.close(true)
        }
    }
}

window.addEventListener('popstate', function () {
    unitModal.fromHistory()
})
window.bexpUnitModal = unitModal

// ---------- Pomocnicze ----------

/** Opens the window (showModal); a window in the middle of the closing animation – stops it and stays open. */
function openDialog(dialog) {
    dialog.classList.remove('is-closing')
    if (!dialog.open) {
        dialog.showModal()
    }
}

/**
 * Closes the window with an animation (.is-closing class in viewer.css), then dialog.close() – the "close" event only after the animation.
 * No animation with prefers-reduced-motion. A time safeguard in case animationend never comes.
 */
function closeDialog(dialog) {
    if (!dialog || !dialog.open || dialog.classList.contains('is-closing')) {
        return
    }
    if (prefersReducedMotion()) {
        dialog.close()
        return
    }
    let done = false
    const finish = function () {
        if (done) {
            return
        }
        done = true
        dialog.removeEventListener('animationend', onEnd)
        // Reopened during the animation (openDialog removed the class) – stays open.
        if (dialog.classList.contains('is-closing')) {
            dialog.classList.remove('is-closing')
            dialog.close()
        }
    }
    const onEnd = function (e) {
        if (e.target === dialog) {
            finish()
        }
    }
    dialog.addEventListener('animationend', onEnd)
    dialog.classList.add('is-closing')
    setTimeout(finish, 350)
}
window.bexpCloseDialog = closeDialog
window.bexpOpenDialog = openDialog

/** Smooth window height change after the content is replaced (from = height before the change). */
function animateHeight(el, from) {
    if (prefersReducedMotion() || typeof el.animate !== 'function') {
        return
    }
    const to = el.getBoundingClientRect().height
    if (Math.abs(to - from) < 2) {
        return
    }
    el.animate([{ height: from + 'px' }, { height: to + 'px' }], { duration: 340, easing: 'cubic-bezier(0.2, 0.6, 0.2, 1)' })
}

/** ID from the #prefix-ID URL or the old #bexp-ID (0 = none; other suffixes are not an ID). */
function hashId() {
    const hash = window.location.hash
    const prefix = [HASH_PREFIX, HASH_LEGACY].find(function (p) {
        return hash.indexOf(p) === 0
    })
    return prefix ? parseInt(hash.slice(prefix.length), 10) || 0 : 0
}

function isShape(el) {
    return el.tagName.toLowerCase() === 'polygon'
}

function navButton(id, arrow, label, title) {
    if (!id) {
        return '<span class="bexp-viewer__floor-btn is-disabled" aria-hidden="true"><span class="bexp-viewer__floor-arrow">' + arrow + '</span>' + esc(label) + '</span>'
    }
    return '<a class="bexp-viewer__floor-btn" href="' + HASH_PREFIX + id + '" data-go="' + id + '" title="' + escAttr(title) + '">' +
        '<span class="bexp-viewer__floor-arrow" aria-hidden="true">' + arrow + '</span>' + esc(label) + '</a>'
}

function esc(value) {
    return String(value === undefined || value === null ? '' : value).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    })
}

function escAttr(value) {
    return esc(value)
}

function prefersReducedMotion() {
    return window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

// ---------- Galeria lokalu: lightbox (okno lokalu na planie, strona lokalu, lista lokali) ----------
// A separate <dialog> – opened with showModal() it lies in the layer above the unit window.

const lightbox = {
    dialog: null,
    links: [],
    index: 0,
    opener: null,

    open(links, index, opener) {
        this.links = links
        this.opener = opener
        if (!this.dialog) {
            this.build()
        }
        this.dialog.classList.toggle('is-single', links.length < 2)
        this.show(index)
        openDialog(this.dialog)
        this.dialog.querySelector('.bexp-lightbox__close').focus()
    },

    build() {
        const t = (window.bexpViewer && window.bexpViewer.i18n) || {}
        const self = this
        const d = document.createElement('dialog')
        d.className = 'bexp-lightbox'
        d.setAttribute('aria-label', t.gallery || 'Gallery')
        d.innerHTML =
            '<figure class="bexp-lightbox__figure"><img class="bexp-lightbox__img" alt=""><figcaption class="bexp-lightbox__count" aria-live="polite"></figcaption></figure>' +
            '<button type="button" class="bexp-lightbox__close" aria-label="' + escAttr(t.close || 'Close') + '">×</button>' +
            '<button type="button" class="bexp-lightbox__prev" aria-label="' + escAttr(t.prevImage || 'Previous image') + '">‹</button>' +
            '<button type="button" class="bexp-lightbox__next" aria-label="' + escAttr(t.nextImage || 'Next image') + '">›</button>'
        document.body.appendChild(d)
        this.dialog = d

        d.addEventListener('click', function (e) {
            if (e.target.closest('.bexp-lightbox__prev')) {
                self.show(self.index - 1)
            } else if (e.target.closest('.bexp-lightbox__next')) {
                self.show(self.index + 1)
            } else if (e.target.closest('.bexp-lightbox__close') || !e.target.closest('.bexp-lightbox__img')) {
                closeDialog(d) // click on the close button or the backdrop
            }
        })
        d.addEventListener('cancel', function (e) { // Esc – close with animation
            e.preventDefault()
            closeDialog(d)
        })
        d.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowLeft') {
                e.preventDefault()
                self.show(self.index - 1)
            } else if (e.key === 'ArrowRight') {
                e.preventDefault()
                self.show(self.index + 1)
            }
        })
        // Swipe with a finger / mouse sideways – next / previous photo.
        let startX = null
        d.addEventListener('pointerdown', function (e) { startX = e.clientX })
        d.addEventListener('pointerup', function (e) {
            if (startX !== null && Math.abs(e.clientX - startX) > 50 && self.links.length > 1) {
                self.show(self.index + (e.clientX < startX ? 1 : -1))
                self.swiped = true
            }
            startX = null
        })
        d.addEventListener('click', function (e) {
            if (self.swiped) { // a swipe is not a click on the backdrop
                self.swiped = false
                e.stopImmediatePropagation()
            }
        }, true)
        d.addEventListener('close', function () {
            if (self.opener && document.contains(self.opener)) {
                self.opener.focus()
            }
        })
    },

    show(index) {
        const n = this.links.length
        this.index = (index + n) % n
        const link = this.links[this.index]
        const thumb = link.querySelector('img')
        const img = this.dialog.querySelector('.bexp-lightbox__img')
        img.src = link.href
        img.alt = thumb ? thumb.alt : ''
        this.dialog.querySelector('.bexp-lightbox__count').textContent = n > 1 ? (this.index + 1) + ' / ' + n : ''
        // Neighbouring photos preloaded.
        ;[this.index + 1, this.index - 1].forEach(function (i) {
            if (n > 1) {
                new Image().src = this.links[(i + n) % n].href
            }
        }, this)
    }
}

// Unit photos ([data-bexp-media]): a thumbnail switches the large photo, a click on the large one – zoom from the current one.
document.addEventListener('click', function (e) {
    const media = e.target.closest('[data-bexp-media]')
    if (!media || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
        return
    }
    const thumb = e.target.closest('.bexp-unit__thumb')
    const stage = e.target.closest('.bexp-unit__stage-link')
    if (!thumb && !stage) {
        return
    }
    e.preventDefault()
    const thumbs = Array.prototype.slice.call(media.querySelectorAll('.bexp-unit__thumb'))
    if (thumb) {
        showMedia(media, thumb)
    } else if (thumbs.length) {
        const current = media.querySelector('.bexp-unit__thumb[aria-current="true"]') || thumbs[0]
        lightbox.open(thumbs, thumbs.indexOf(current), stage)
    } else {
        lightbox.open([stage], 0, stage)
    }
})

function showMedia(media, thumb) {
    const figure = media.querySelector('.bexp-unit__stage')
    const img = figure.querySelector('img')
    const small = thumb.querySelector('img')
    img.removeAttribute('srcset') // srcset first, then src – otherwise the browser may load the old image
    if (thumb.dataset.srcset) {
        img.srcset = thumb.dataset.srcset
    }
    img.src = thumb.dataset.large || thumb.href
    img.alt = small ? small.alt : ''
    figure.querySelector('.bexp-unit__stage-link').href = thumb.href
    figure.querySelector('.bexp-unit__stage-caption').textContent = thumb.dataset.label || ''
    figure.classList.toggle('is-plan', thumb.dataset.plan === '1')
    media.querySelectorAll('.bexp-unit__thumb').forEach(function (t) {
        if (t === thumb) {
            t.setAttribute('aria-current', 'true')
        } else {
            t.removeAttribute('aria-current')
        }
    })
}

// Group of photos: gallery (.bexp-unit__gallery) or a single element with [data-bexp-lightbox].
const LIGHTBOX_GROUP = '.bexp-unit__gallery, [data-bexp-lightbox]'

document.addEventListener('click', function (e) {
    const group = e.target.closest(LIGHTBOX_GROUP)
    const link = group ? e.target.closest('a') : null
    // Ctrl / Cmd / Shift / middle button – normal opening in a new tab.
    if (!link || !group.contains(link) || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
        return
    }
    e.preventDefault()
    const links = Array.prototype.slice.call(group.querySelectorAll('a'))
    lightbox.open(links, links.indexOf(link), link)
})

// ---------- Unit enquiry: window with the form (Settings › General › Enquiry form) ----------
// The form is in the page footer (Frontend\Contact) – the button in the unit details only opens it and writes
// the unit data into the "bexp-unit" field. The window opened with showModal() lies above the unit window; Esc closes only it.
const contactModal = {
    dialog: null,
    opener: null,

    get() {
        if (this.dialog) {
            return this.dialog
        }
        const dialog = document.querySelector('dialog.bexp-contact')
        if (!dialog) {
            return null
        }
        const self = this
        dialog.addEventListener('click', function (e) {
            if (e.target === dialog || e.target.closest('.bexp-contact__close')) {
                closeDialog(dialog)
            }
        })
        dialog.addEventListener('cancel', function (e) { // Esc – close with animation
            e.preventDefault()
            closeDialog(dialog)
        })
        dialog.addEventListener('close', function () {
            document.documentElement.classList.remove('bexp-contact-open')
            if (self.opener && document.contains(self.opener)) {
                self.opener.focus({ preventScroll: true })
            }
            self.opener = null
        })
        this.dialog = dialog
        return dialog
    },

    /** Window header: development, name, type · building · floor · status, thumbnail, area / rooms / price. */
    fill(dialog, data) {
        let info = {}
        try {
            info = JSON.parse(data.info || '{}')
        } catch (e) {
            info = {}
        }
        const set = function (selector, text) {
            const el = dialog.querySelector(selector)
            el.textContent = text || ''
            el.hidden = !text
        }
        set('.bexp-contact__investment', info.investment)
        dialog.querySelector('.bexp-contact__title').textContent = info.title || data.title || ''
        set('.bexp-contact__location', [info.type, info.building, info.status].filter(Boolean).join(' · '))
        const facts = { area: info.area, rooms: info.roomsCount, level: info.level, price: info.price }
        let any = false
        dialog.querySelectorAll('.bexp-contact__facts > [data-key]').forEach(function (row) {
            const value = facts[row.dataset.key]
            row.querySelector('dd').textContent = value || ''
            row.hidden = !value
            any = any || !!value
        })
        dialog.querySelector('.bexp-contact__facts').hidden = !any
        const figure = dialog.querySelector('.bexp-contact__image')
        figure.hidden = !info.image
        figure.classList.toggle('is-plan', info.plan === '1')
        if (info.image) {
            figure.querySelector('img').src = info.image
        }
    },

    /** The contact text for a unit: {unit} = its name, {link} = its page (text and attributes; URL-encoded in mailto: / tel:). */
    fillText(box, source, data) {
        let info = {}
        try {
            info = JSON.parse(data.info || '{}')
        } catch (e) {
            info = {}
        }
        const values = { unit: info.title || data.title || '', link: info.link || '' }
        const put = function (text, encode) {
            return text.replace(/\{(unit|link)\}/g, function (all, key) {
                return encode ? encodeURIComponent(values[key]) : values[key]
            })
        }
        const copy = source.content.cloneNode(true)
        const walker = document.createTreeWalker(copy, NodeFilter.SHOW_TEXT)
        while (walker.nextNode()) {
            walker.currentNode.nodeValue = put(walker.currentNode.nodeValue, false)
        }
        copy.querySelectorAll('*').forEach(function (el) {
            Array.prototype.slice.call(el.attributes).forEach(function (attr) {
                if (attr.value.indexOf('{') !== -1) {
                    el.setAttribute(attr.name, put(attr.value, /^(mailto|tel|sms):/i.test(attr.value)))
                }
            })
        })
        box.replaceChildren(copy)
    },

    open(button) {
        const dialog = this.get()
        if (!dialog) {
            return
        }
        const data = button.dataset
        this.fill(dialog, data)
        // A different unit than last time – clear the message of the previous submission.
        if (dialog.dataset.unit !== data.bexpContact) {
            const output = dialog.querySelector('.wpcf7-response-output')
            if (output) {
                output.textContent = ''
            }
            dialog.dataset.unit = data.bexpContact
        }
        // Unit field: by name (CF7 [hidden bexp-unit], Elementor form_fields[bexp_unit] etc.) or by the CSS class
        // bexp-unit on the field or its container (WPForms, Gravity, Fluent…) – only in the enquiry window form.
        // Contact text instead of a form: a fresh copy of the text with {unit} / {link} of this unit (also in mailto: / tel: links).
        const source = dialog.querySelector('.bexp-contact__text-src')
        if (source) {
            this.fillText(dialog.querySelector('.bexp-contact__text'), source, data)
        }
        const formBox = dialog.querySelector('.bexp-contact__form')
        ;(formBox ? formBox.querySelectorAll([
            '[name="bexp-unit"]', '[name="bexp_unit"]', '[name$="[bexp-unit]"]', '[name$="[bexp_unit]"]',
            'input.bexp-unit', 'textarea.bexp-unit',
            '.bexp-unit input:not([type="checkbox"]):not([type="radio"]):not([type="submit"]):not([type="button"])', '.bexp-unit textarea'
        ].join(', ')) : []).forEach(function (field) {
            field.value = data.summary || data.title || ''
        })
        this.opener = button
        openDialog(dialog)
        dialog.scrollTop = 0
        document.documentElement.classList.add('bexp-contact-open')
        const first = dialog.querySelector('.bexp-contact__form input:not([type="hidden"]):not([type="checkbox"]), .bexp-contact__form textarea, .bexp-contact__form select, .bexp-contact__text a[href]')
        if (first && window.matchMedia('(pointer: fine)').matches) {
            first.focus() // on a phone no focus – the keyboard does not cover the form right away
        }
    }
}

document.addEventListener('click', function (e) {
    const button = e.target.closest('[data-bexp-contact]')
    if (button && contactModal.get()) {
        e.preventDefault()
        contactModal.open(button)
    }
})

/** The frame (iframe) of a 360° tour / video – its URL is prepared and checked on the server (Bexp\Embed). */
function embedFrame(src, title) {
    const frame = document.createElement('iframe')
    frame.src = src
    frame.title = title || ''
    frame.allow = 'autoplay; fullscreen; xr-spatial-tracking; gyroscope; accelerometer; picture-in-picture; web-share'
    frame.allowFullscreen = true
    frame.referrerPolicy = 'strict-origin-when-cross-origin'
    return frame
}

/**
 * Cookie consent for tours / videos (YouTube, Vimeo, Matterport … = external content, "marketing" cookies).
 * Read from the consent plugin on the site: WP Consent API, Complianz, CookieYes, Cookiebot. No consent plugin =
 * no question (the click on "Play" is the visitor's decision; the box says where the content comes from).
 * Without consent: a short note in place of the frame – "Agree and play" (passed on to the consent plugin when it
 * can take it) or open the content in a new tab.
 */
const bexpConsent = {
    missing() {
        try {
            if (typeof window.wp_has_consent === 'function') {
                return !window.wp_has_consent('marketing')
            }
            if (typeof window.cmplz_has_consent === 'function') {
                return !window.cmplz_has_consent('marketing')
            }
            if (typeof window.getCkyConsent === 'function') {
                const c = window.getCkyConsent()
                return !(c && c.categories && c.categories.advertisement)
            }
            if (window.Cookiebot && window.Cookiebot.consent) {
                return !window.Cookiebot.consent.marketing
            }
        } catch (err) { /* a consent plugin that fails – behave as without one */ }
        return false
    },
    give() {
        try {
            if (typeof window.wp_set_consent === 'function') {
                window.wp_set_consent('marketing', 'allow')
            } else if (typeof window.cmplz_set_consent === 'function') {
                window.cmplz_set_consent('marketing', 'allow')
            }
        } catch (err) { /* the content still loads – the visitor agreed here */ }
    },
    ask(box, provider, url, load) {
        const t = (window.bexpViewer && window.bexpViewer.i18n) || {}
        const note = document.createElement('div')
        note.className = 'bexp-consent'
        note.innerHTML = '<p class="bexp-consent__text"></p><div class="bexp-consent__actions">'
            + '<button type="button" class="bexp-consent__ok"></button>'
            + '<a class="bexp-consent__link" target="_blank" rel="noopener"></a></div>'
        note.querySelector('.bexp-consent__text').textContent = (t.consentNote || 'This content from %s needs your consent to marketing cookies.').replace('%s', provider || '')
        note.querySelector('.bexp-consent__ok').textContent = t.consentOk || 'Agree and play'
        const link = note.querySelector('.bexp-consent__link')
        link.href = url
        link.textContent = (t.openNew || 'Open in a new window') + ' ↗'
        note.querySelector('.bexp-consent__ok').addEventListener('click', function () {
            bexpConsent.give()
            note.remove()
            load()
        })
        box.appendChild(note)
        return note
    },
}

// 360° tour / video in the unit details ([data-bexp-embed]): the frame is created only after the click – before that
// the page does not connect to the external service.
document.addEventListener('click', function (e) {
    const play = e.target.closest('.bexp-unit__embed-play')
    const box = play && play.closest('[data-bexp-embed]')
    if (!box || box.querySelector('iframe, .bexp-consent')) {
        return
    }
    const load = function () {
        const frame = embedFrame(box.dataset.bexpEmbed, box.dataset.title)
        play.hidden = true
        box.classList.add('is-playing')
        box.appendChild(frame)
        frame.focus()
    }
    if (bexpConsent.missing()) {
        play.hidden = true
        bexpConsent.ask(box, box.dataset.provider, box.dataset.url, load).querySelector('.bexp-consent__ok').focus()
    } else {
        load()
    }
})

// Closed window – frames removed so the video / tour does not keep playing in the background.
// "close" does not bubble, so the listener is in the capture phase.
document.addEventListener('close', function (e) {
    if (!(e.target instanceof HTMLDialogElement)) {
        return
    }
    e.target.querySelectorAll('[data-bexp-embed]').forEach(function (box) {
        box.querySelectorAll('iframe, .bexp-consent').forEach(function (frame) {
            frame.remove()
        })
        box.classList.remove('is-playing')
        const play = box.querySelector('.bexp-unit__embed-play')
        if (play) {
            play.hidden = false
        }
    })
}, true)

// (i) with a tooltip (Templates::info): shown on hover and on keyboard focus, hidden when the pointer / focus leaves;
// touch screens (no hover) – a tap toggles, a tap elsewhere closes. Esc / scroll close. Placed above the button
// (below when there is no room), kept inside the screen. Without the Popover API the button's label still carries the text.
/**
 * "Price history" window: a click on any [data-bexp-history="<unit id>"] (list column, unit window / page) loads
 * REST units/<id>/prices and shows Date | Price | Price per m², newest first. One <dialog class="bexp-history"> per
 * plan / list / unit page, created inside it on first use (template colours apply); over the unit window it opens on top.
 */
;(function initPriceHistory() {
    const cfg = window.bexpViewer || {}
    const t = cfg.i18n || {}
    let req = 0
    document.addEventListener('click', function (e) {
        const btn = e.target.closest && e.target.closest('[data-bexp-history]')
        if (!btn || e.button !== 0) {
            return
        }
        e.preventDefault()
        open(parseInt(btn.dataset.bexpHistory, 10), btn.dataset.title || '', btn)
    })

    function dialogFor(btn) {
        const root = btn.closest('.bexp-units, .bexp-viewer') || btn.closest('.bexp-unit') || document.body
        let d = Array.prototype.find.call(root.children, function (c) { return c.classList.contains('bexp-history') })
        if (d) {
            return d
        }
        const uid = 'bexp-history-' + Math.random().toString(36).slice(2, 8)
        d = document.createElement('dialog')
        d.className = 'bexp-history'
        d.setAttribute('aria-labelledby', uid)
        d.innerHTML = '<div class="bexp-history__inner"><div class="bexp-history__header">' +
            '<h2 class="bexp-history__title" id="' + uid + '"></h2>' +
            '<button type="button" class="bexp-history__close" aria-label="' + escAttr(t.close || '') + '">×</button></div>' +
            '<div class="bexp-history__body" aria-live="polite"></div></div>'
        root.appendChild(d)
        d.querySelector('.bexp-history__close').addEventListener('click', function () { closeDialog(d) })
        d.addEventListener('cancel', function (e) { e.preventDefault(); closeDialog(d) }) // Esc – only this window, with the animation
        d.addEventListener('click', function (e) {
            if (e.target === d) {
                closeDialog(d) // click on the dark background
            }
        })
        d.addEventListener('close', function () {
            if (d.opener && document.contains(d.opener)) {
                d.opener.focus()
            }
        })
        return d
    }

    function open(id, title, btn) {
        const d = dialogFor(btn)
        const body = d.querySelector('.bexp-history__body')
        d.opener = btn
        d.querySelector('.bexp-history__title').textContent = (t.history || '%s').replace('%s', title)
        body.innerHTML = '<p class="bexp-history__status">' + esc(t.loading || '') + '</p>'
        d.classList.remove('is-closing')
        if (!d.open) {
            d.showModal()
        }
        const mine = ++req
        fetch((cfg.unitUrl || '') + id + '/prices', { headers: { Accept: 'application/json' } })
            .then(function (res) { return res.ok ? res.json() : Promise.reject(res.status) })
            .then(function (data) {
                if (mine !== req) {
                    return
                }
                const rows = data && data.rows ? data.rows : []
                body.innerHTML = rows.length
                    ? '<div class="bexp-history__scroll"><table class="bexp-history__table"><thead><tr>' +
                        '<th scope="col">' + esc(t.historyDate) + '</th><th scope="col">' + esc(t.historyPrice) + '</th><th scope="col">' + esc(t.historyM2) + '</th>' +
                        '</tr></thead><tbody>' + rows.map(function (row, i) {
                            return '<tr' + (i === 0 ? ' class="is-current"' : '') + '><td>' + esc(row.date) + '</td><td>' + esc(row.price) + '</td><td>' + esc(row.priceM2 || '—') + '</td></tr>'
                        }).join('') + '</tbody></table></div>'
                    : '<p class="bexp-history__status">' + esc(t.historyEmpty) + '</p>'
            })
            .catch(function () {
                if (mine === req) {
                    body.innerHTML = '<p class="bexp-history__status">' + esc(t.loadError || '') + '</p>'
                }
            })
    }

    window.bexpPriceHistory = { open: open }
})()

;(function initInfo() {
    let open = null
    let touch = false // the last pointer was a finger – click toggles instead of hover
    const close = function () {
        if (open) {
            open.pop.hidePopover()
            open.btn.setAttribute('aria-expanded', 'false')
            open = null
        }
    }
    const place = function (btn, pop) {
        const r = btn.getBoundingClientRect()
        const w = pop.offsetWidth
        const h = pop.offsetHeight
        const left = Math.max(8, Math.min(window.innerWidth - w - 8, r.left + r.width / 2 - w / 2))
        const top = r.top - h - 8 >= 8 ? r.top - h - 8 : r.bottom + 8
        pop.style.left = Math.round(left) + 'px'
        pop.style.top = Math.round(top) + 'px'
    }
    const show = function (btn) {
        const pop = btn.parentNode.querySelector('.bexp-info__pop')
        if (!pop || !pop.showPopover || (open && open.pop === pop)) {
            return
        }
        close()
        pop.showPopover()
        place(btn, pop)
        btn.setAttribute('aria-expanded', 'true')
        open = { btn: btn, pop: pop }
    }
    document.addEventListener('pointerdown', function (e) {
        touch = e.pointerType === 'touch' || e.pointerType === 'pen'
    }, true)
    document.addEventListener('pointerover', function (e) {
        const btn = e.pointerType === 'mouse' && e.target.closest('.bexp-info__btn')
        if (btn) {
            show(btn)
        }
    })
    document.addEventListener('pointerout', function (e) {
        const btn = e.pointerType === 'mouse' && e.target.closest('.bexp-info__btn')
        if (btn && open && open.btn === btn && !btn.contains(e.relatedTarget) && !btn.matches(':focus-visible')) {
            close()
        }
    })
    document.addEventListener('focusin', function (e) {
        const btn = !touch && e.target.closest && e.target.closest('.bexp-info__btn')
        if (btn && btn.matches(':focus-visible')) {
            show(btn) // keyboard
        }
    })
    document.addEventListener('focusout', function (e) {
        if (open && e.target === open.btn && !touch && !open.btn.matches(':hover')) {
            close()
        }
    })
    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.bexp-info__btn')
        if (!btn) {
            if (open && touch) {
                close() // tap elsewhere
            }
            return
        }
        e.preventDefault() // no navigation / row click
        if (touch) {
            if (open && open.btn === btn) {
                close()
            } else {
                show(btn)
            }
        }
    })
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && open) {
            e.preventDefault() // only the tooltip closes, not the window under it
            e.stopPropagation()
            close()
        }
    }, true)
    window.addEventListener('scroll', close, true)
    window.addEventListener('resize', close)
})()

init()

function init() {
    if (!window.bexpViewer) {
        return
    }
    document.querySelectorAll('.bexp-viewer').forEach(function (root) {
        new BexpViewer(root, window.bexpViewer)
    })
}
