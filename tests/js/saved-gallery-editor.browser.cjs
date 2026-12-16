// Uses the real Bootstrap modal and image editor with a local image fixture.
// No server writes, product saves, or changes to uploaded images.
const {chromium} = require(process.env.SAX_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '../..');
const read = name => fs.readFileSync(path.join(root, name), 'utf8');
const fixture = `<meta charset="utf-8"><style>${read('node_modules/bootstrap/dist/css/bootstrap.min.css')}</style>
<form id="productEditForm">
<div data-sax-image-gallery data-gallery-input="galleryInput" data-gallery-preview="galleryPreview"
 data-gallery-modal="modalGerenciarGaleria" data-gallery-remove-name="gallery_remove[]" data-editor-width="1080" data-editor-height="1080">
<input type="file" id="galleryInput" name="gallery[]" multiple><div id="galleryPreview"></div>
<button type="button" id="manage" data-bs-toggle="modal" data-bs-target="#modalGerenciarGaleria">Galería</button></div>
<div class="modal fade" id="modalGerenciarGaleria" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><div class="modal-body">
<div class="gallery-item"><input type="checkbox" class="gallery-checkbox"><img src="/saved.svg" width="100">
<button type="button" id="editSaved" data-image-edit-existing data-image-source="/saved.svg" data-image-path="uploads/products/saved.webp">Editar</button></div>
</div></div></div></div></form>
${read('resources/views/components/admin/image-editor.blade.php')}
<script>${read('node_modules/bootstrap/dist/js/bootstrap.bundle.min.js')}</script>
<script>window.saxToast=(type,message)=>{throw new Error(type+': '+message)};</script>
<script>${read('public/js/admin-image-editor.js')}</script>`;
(async () => {
    const browser = await chromium.launch({headless:true,args:['--no-sandbox']});
    try {
        const page = await browser.newPage({viewport:{width:1440,height:1100}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('http://editor.test/**', route => {
            assert.equal(route.request().method(), 'GET', 'No server mutations are allowed');
            if (new URL(route.request().url()).pathname === '/saved.svg') return route.fulfill({contentType:'image/svg+xml',body:'<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600"><rect width="400" height="600" fill="red"/><rect x="400" width="400" height="600" fill="blue"/></svg>'});
            return route.fulfill({contentType:'text/html',body:fixture});
        });
        await page.goto('http://editor.test/');
        const openSaved = async () => {
            await page.locator('#manage').click();
            await page.waitForFunction(() => document.querySelector('#modalGerenciarGaleria').classList.contains('show'));
            await page.locator('#editSaved').click();
            await page.waitForFunction(() => document.querySelector('#saxImageEditorModal').classList.contains('show') && !document.querySelector('[data-image-apply]').disabled);
            assert.equal(await page.locator('#modalGerenciarGaleria.show').count(), 0);
            assert.equal(await page.locator('.modal-backdrop').count(), 1);
            assert.match(await page.locator('[data-image-original-info]').textContent(), /800 × 600/);
            assert.equal(await page.locator('.gallery-checkbox').isChecked(), false);
        };
        await openSaved();
        // Cancel leaves the saved image and form untouched.
        await page.locator('#saxImageEditorModal .btn-close').click();
        await page.waitForFunction(() => getComputedStyle(document.querySelector('#saxImageEditorModal')).display === 'none');
        assert.equal(await page.locator('#galleryInput').evaluate(input => input.files.length), 0);
        assert.equal(await page.locator('[name="gallery_remove[]"]').count(), 0);
        assert.equal(await page.locator('.gallery-item').count(), 1);

        // Apply stages a replacement for the normal product save.
        await openSaved();
        await page.locator('[data-image-apply]').click();
        await page.waitForFunction(() => getComputedStyle(document.querySelector('#saxImageEditorModal')).display === 'none');
        assert.equal(await page.locator('#galleryInput').evaluate(input => input.files.length), 1);
        assert.equal(await page.locator('#galleryInput').evaluate(input => input.files[0].type), 'image/webp');
        assert.equal(await page.locator('[name="gallery_remove[]"]').inputValue(), 'uploads/products/saved.webp');
        assert.equal(await page.locator('[data-gallery-pending]').count(), 1);
        assert.equal(await page.locator('.gallery-item').count(), 0);
        // Pending images still open in the same editor.
        await page.locator('[data-gallery-edit]').click();
        await page.waitForFunction(() => document.querySelector('#saxImageEditorModal').classList.contains('show') && !document.querySelector('[data-image-apply]').disabled);
        assert.deepEqual(errors, []);
        console.log('PASS: saved gallery opens editor; cancel preserves image; apply stages replacement; pending editing works.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
