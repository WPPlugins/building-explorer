/**
 * Highlights for a few seconds the place the person came for: ?bexp_flash=… or a link with data-bexp-flash (Admin\Setup).
 */
;(function () {
    const targets = window.bexpFlash.targets
    const show = function (key, tries) {
        const selectors = targets[key]
        if (!selectors) {
            return
        }
        // the outline editor builds itself after the page has loaded – wait for the best target for a moment
        const best = document.querySelector(selectors[0])
        const el = best || (tries > 15 ? selectors.map(function (s) { return document.querySelector(s) }).find(Boolean) : null)
        if (!el) {
            if (tries <= 15) {
                setTimeout(function () { show(key, tries + 1) }, 200)
            }
            return
        }
        const box = el.closest('.postbox')
        if (box) {
            box.classList.remove('closed')
        }
        const more = el.closest('details')
        if (more) {
            more.open = true // e.g. a unit's salespeople under "More options"
        }
        el.scrollIntoView({ block: el.offsetHeight > window.innerHeight * .7 ? 'start' : 'center' })
        el.classList.remove('bexp-flash')
        void el.offsetWidth // restart the animation on a second click
        el.classList.add('bexp-flash')
        setTimeout(function () { el.classList.remove('bexp-flash') }, 5000)
    }
    document.addEventListener('click', function (e) {
        const link = e.target.closest('a[data-bexp-flash]')
        if (link && link.getAttribute('href').charAt(0) === '#') {
            e.preventDefault()
            show(link.dataset.bexpFlash, 0)
        }
    })
    const key = window.bexpFlash.open

    if (key) {
        window.addEventListener('load', function () { setTimeout(function () { show(key, 0) }, 300) })
    }
})()
