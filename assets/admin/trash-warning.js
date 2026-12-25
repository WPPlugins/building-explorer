/**
 * Confirmation before an estate / building / floor goes to the trash (or is deleted permanently) with everything below it.
 * Messages come from PHP (Admin\TrashWarning): data-bexp-trash on row links, bexpTrash.edit for the edit screen.
 */
(function () {
    var cfg = window.bexpTrash || {}

    // Edit screen: "Move to Trash" in the Publish box.
    var editLink = document.querySelector('#delete-action a.submitdelete')
    if (editLink && cfg.edit) {
        editLink.setAttribute('data-bexp-trash', cfg.edit)
    }

    // Row links and the edit screen link.
    document.addEventListener('click', function (event) {
        var link = event.target.closest('a[data-bexp-trash]')
        if (link && !window.confirm(link.getAttribute('data-bexp-trash'))) {
            event.preventDefault()
        }
    })

    // Bulk action "Move to Trash" / "Delete permanently".
    document.querySelectorAll('#doaction, #doaction2').forEach(function (button) {
        button.addEventListener('click', function (event) {
            var select = button.parentNode.querySelector('select')
            if (!select || (select.value !== 'trash' && select.value !== 'delete')) {
                return
            }
            var messages = []
            document.querySelectorAll('#the-list input[name="post[]"]:checked').forEach(function (box) {
                var row = document.getElementById('post-' + box.value)
                var link = row && row.querySelector('.row-actions a[data-bexp-trash]')
                if (link) {
                    messages.push('• ' + link.getAttribute('data-bexp-trash'))
                }
            })
            if (messages.length && !window.confirm(cfg.bulk + '\n\n' + messages.join('\n\n') + '\n\n' + cfg.sure)) {
                event.preventDefault()
            }
        })
    })
})()
