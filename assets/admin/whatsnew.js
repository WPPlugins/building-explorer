// "What's new" (Admin\WhatsNew): window after an update; closing it (button or Esc) marks it as read.
;(function () {
    const dialog = document.querySelector('dialog.bexp-whatsnew')
    const cfg = window.bexpWhatsNew
    if (!dialog || !cfg || !dialog.showModal) {
        return
    }
    dialog.addEventListener('close', function () {
        const body = new URLSearchParams({ action: 'bexp_whatsnew_seen', nonce: cfg.nonce })
        fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body })
    })
    dialog.querySelector('[data-bexp-whatsnew-close]').addEventListener('click', function () {
        dialog.close()
    })
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-bexp-whatsnew-open]')) {
            e.preventDefault()
            dialog.showModal()
        }
    })
    if (dialog.hasAttribute('data-auto')) {
        dialog.showModal()
    }
})()
