/* Publishing an estate / building / floor: a window with a confirmation (what becomes public, what looks unfinished).
 * The tick "I confirm the data is ready" in the Publish box is what the server checks (Admin\PublishGuard); the window ticks it.
 * Without JS the person ticks the box by hand. */
;(function () {
    'use strict'

    const cfg = window.bexpPublish
    const form = document.getElementById('post')
    const button = document.getElementById('publish')
    const box = form ? form.querySelector('[name="' + (cfg && cfg.field) + '"]') : null
    if (!cfg || !form || !button || !box) {
        return
    }

    function el(tag, className, text) {
        const node = document.createElement(tag)
        if (className) {
            node.className = className
        }
        if (text) {
            node.textContent = text
        }
        return node
    }

    function open() {
        const dialog = el('dialog', 'bexp-publish')
        dialog.appendChild(el('h2', 'bexp-publish__title', cfg.t.title))
        dialog.appendChild(el('p', '', cfg.t.lead))
        if (cfg.below.length) {
            dialog.appendChild(el('p', '', cfg.t.includes.replace('%s', cfg.below.join(', '))))
        }
        if (cfg.hiddenBy) {
            dialog.appendChild(el('p', 'bexp-publish__hidden', cfg.t.hidden.replace('%s', cfg.hiddenBy)))
        }
        if (cfg.warnings.length) {
            const warn = el('div', 'bexp-publish__warnings')
            warn.appendChild(el('strong', '', cfg.t.warnings))
            const list = el('ul')
            cfg.warnings.forEach(function (text) {
                list.appendChild(el('li', '', text))
            })
            warn.appendChild(list)
            dialog.appendChild(warn)
        }
        const label = el('label', 'bexp-publish__confirm')
        const check = el('input')
        check.type = 'checkbox'
        label.appendChild(check)
        label.appendChild(document.createTextNode(' ' + cfg.t.confirm))
        dialog.appendChild(label)

        const actions = el('div', 'bexp-publish__actions')
        const cancel = el('button', 'button', cfg.t.cancel)
        cancel.type = 'button'
        const publish = el('button', 'button button-primary', cfg.t.publish)
        publish.type = 'button'
        publish.disabled = true
        actions.appendChild(cancel)
        actions.appendChild(publish)
        dialog.appendChild(actions)

        check.addEventListener('change', function () {
            publish.disabled = !check.checked
        })
        cancel.addEventListener('click', function () {
            dialog.close()
        })
        publish.addEventListener('click', function () {
            box.checked = true
            dialog.close()
            button.click() // the same click again – now with the confirmation ticked
        })
        dialog.addEventListener('close', function () {
            dialog.remove()
        })
        document.body.appendChild(dialog)
        dialog.showModal()
    }

    button.addEventListener('click', function (event) {
        if (box.checked) {
            return // confirmed in the box (or in the window)
        }
        event.preventDefault()
        event.stopImmediatePropagation()
        open()
    }, true)
})()
