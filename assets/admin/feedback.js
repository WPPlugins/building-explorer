/* Building Explorer – "still being developed" icon in the bottom-left corner of plugin screens (Admin\Feedback):
 * the icon opens / closes the bubble; Esc, × or a click outside closes it. */
;(function () {
    const box = document.querySelector('.bexp-feedback')
    if (!box) {
        return
    }
    const toggle = box.querySelector('.bexp-feedback__toggle')
    const panel = box.querySelector('.bexp-feedback__panel')

    function show(open) {
        panel.hidden = !open
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false')
        box.classList.toggle('is-open', open)
    }
    toggle.addEventListener('click', function () {
        show(panel.hidden)
    })
    box.querySelector('.bexp-feedback__close').addEventListener('click', function () {
        show(false)
        toggle.focus()
    })
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !panel.hidden) {
            show(false)
            toggle.focus()
        }
    })
    document.addEventListener('click', function (e) {
        if (!panel.hidden && !box.contains(e.target)) {
            show(false)
        }
    })
})()