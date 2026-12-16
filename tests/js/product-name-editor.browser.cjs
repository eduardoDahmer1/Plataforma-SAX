// Browser regression for the product name/AI race. All responses are mocked;
// no product is saved and no translation or AI service is called.
const {chromium} = require(process.env.SAX_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const root = path.resolve(__dirname, '../..');
const admin = fs.readFileSync(path.join(root, 'public/js/admin.js'), 'utf8');
const products = fs.readFileSync(path.join(root, 'public/js/products-admin.js'), 'utf8');
// Run the production field synchronization/translation and AI handlers.
const namesScript = admin.slice(admin.indexOf('// 1. Inicialização segura'), admin.indexOf('// ── Image preview genérico'));
const aiScript = products.slice(0, products.indexOf('// ======== Index:'));
const fixture = `<meta charset="utf-8"><form id="productEditForm"><input id="external_name" value="NOMBRE PROVEEDOR">
<input id="real-name-pt" value="Nombre guardado"><input id="real-name-es" value=""><input id="real-name-en" value="">
<input id="visual-name-input"><textarea id="real-desc-pt"></textarea><textarea id="real-desc-es"></textarea><textarea id="real-desc-en"></textarea>
<button type="button" id="translate-name-btn" onclick="translateProductField('name')">Traducir</button>
<button type="button" id="completeProductWithAiBtn" data-ai-url="/ai">Generar</button>
<div id="productEditFeedback"></div></form>
<script>window.saxProductAiContext=()=>({name:document.getElementById('real-name-pt').value});
window.saxRequestProductAi=()=>new Promise(resolve=>window.resolveAi=resolve);
window.saxToast=()=>{};</script><script>${namesScript}</script><script>${aiScript}</script>`;
const proposal = {proposal:{commercial_name:{pt_br:'Nome IA', es:'Nombre IA', en:'AI name'},descriptions:{pt_br:'Descrição',es:'Descripción',en:'Description'}}};
(async () => {
    const browser = await chromium.launch({headless:true,args:['--no-sandbox']});
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        let translations = 0;
        await page.route('http://editor.test/', route => route.fulfill({contentType:'text/html',body:fixture}));
        await page.route('https://translate.googleapis.com/**', route => {
            translations++;
            return route.fulfill({json:[[['Traducción solicitada']]]});
        });
        await page.goto('http://editor.test/');
        await page.locator('#completeProductWithAiBtn').click();
        // The removed startup task previously ran after 700 ms and overwrote PT/ES/EN.
        await page.waitForTimeout(1200);
        assert.equal(await page.locator('#real-name-pt').inputValue(), 'Nombre guardado');
        assert.equal(await page.locator('#real-name-es').inputValue(), '');
        assert.equal(translations, 0);
        await page.evaluate(data => window.resolveAi(data), proposal);
        await page.waitForFunction(() => !document.getElementById('completeProductWithAiBtn').disabled);
        assert.equal(await page.locator('#real-name-es').inputValue(), 'Nombre IA');
        assert.match(await page.locator('#productEditFeedback').textContent(), /completó el formulario/);

        // Intentional edits still trigger the existing protection against stale AI results.
        await page.locator('#completeProductWithAiBtn').click();
        await page.locator('#visual-name-input').fill('Cambio manual');
        assert.equal(await page.locator('#real-name-pt').inputValue(), 'Cambio manual');
        await page.evaluate(data => window.resolveAi(data), proposal);
        await page.waitForFunction(() => !document.getElementById('completeProductWithAiBtn').disabled);
        assert.match(await page.locator('#productEditFeedback').textContent(), /Cambiaste los datos/);
        assert.equal(await page.locator('#real-name-pt').inputValue(), 'Cambio manual');

        // Explicit translation remains available.
        page.on('dialog', dialog => dialog.accept());
        await page.locator('#translate-name-btn').click();
        await page.waitForFunction(() => !document.getElementById('translate-name-btn').disabled);
        assert.equal(translations, 3);
        assert.equal(await page.locator('#real-name-pt').inputValue(), 'Traducción solicitada');
        assert.deepEqual(errors, []);
        console.log('PASS: stable names during AI; explicit edits, translation, and stale-result protection preserved.');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
