/**
 * "Copy" buttons of the admin: [data-bexp-copy-from="<id>"] copies the text of the element with that id
 * (cron address / command, the message for the hosting, the AI question – Admin\AiHint). Loaded by AiHint::enqueue().
 */
;(function () {
    'use strict'

    document.addEventListener('click', function (event) {
        var btn = event.target.closest('[data-bexp-copy-from]')
        var source = btn && document.getElementById(btn.getAttribute('data-bexp-copy-from'))
        if (!source) {
            return
        }
        var label = btn.textContent
        var done = function () {
            btn.textContent = btn.getAttribute('data-bexp-copied') || label
            window.setTimeout(function () { btn.textContent = label }, 1500)
        }
        // Older way as the fallback – also when the browser refuses the clipboard (no permission).
        var fallback = function () {
            var area = document.createElement('textarea')
            area.value = source.textContent
            document.body.appendChild(area)
            area.select()
            document.execCommand('copy')
            area.remove()
            done()
        }
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(source.textContent).then(done, fallback)
        } else {
            fallback()
        }
    })

})()
