/**
 * Quick edit of a unit: area, price and status filled in from the row (Admin\QuickEdit).
 */
// after the page is ready: WordPress prints inline-edit-post.js later than this script
document.addEventListener('DOMContentLoaded', function () {
    if (!window.inlineEditPost) {
        return
    }
    const edit = window.inlineEditPost.edit
    window.inlineEditPost.edit = function (id) {
        edit.apply(this, arguments)
        const postId = typeof id === 'object' ? this.getId(id) : id
        const data = document.querySelector('#post-' + postId + ' .bexp-qe-data')
        const box = document.querySelector('#edit-' + postId + ' .bexp-qe')
        if (!data || !box) {
            return
        }
        box.querySelector('.bexp-qe__area').value = data.dataset.area
        box.querySelector('.bexp-qe__price').value = data.dataset.price
        const status = box.querySelector('.bexp-qe__status')
        status.value = data.dataset.status
        const owned = data.dataset.owner !== '0'
        status.disabled = owned
        box.querySelector('.bexp-qe__owned').hidden = !owned
    }
})
