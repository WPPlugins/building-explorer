/**
 * "Add several units": the names that will be created, live (Admin\BulkUnits).
 */
;(function () {
    const form = document.querySelector('[data-bexp-bulk]')
    const out = form.querySelector('[data-bexp-bulk-names]')
    form.addEventListener('input', function () {
        const first = /^\d{1,6}$/.test(form.elements.first.value) ? form.elements.first.value : '1'
        const count = Math.max(0, Math.min(parseInt(form.elements.count.max, 10), parseInt(form.elements.count.value, 10) || 0))
        const names = []
        for (let i = 0; i < count; i++) {
            names.push(form.elements.prefix.value + String(Number(first) + i).padStart(first.length, '0'))
        }
        out.textContent = names.join(', ')
    })
})()
