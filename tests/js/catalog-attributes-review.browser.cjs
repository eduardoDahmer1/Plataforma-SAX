/* Generate the isolated fixture with SAX_ATTRIBUTE_REMAKE_HTML=/tmp/attributes.html
 * php artisan test --filter=test_review_section_renders_with_pending_errors_and_preserved_drafts
 * then SAX_ATTRIBUTE_REMAKE_HTML=/tmp/attributes.html node tests/js/catalog-attributes-review.browser.cjs.
 * Every network request is intercepted; no live product or dictionary is modified.
 */
const {chromium} = require(process.env.SAX_PLAYWRIGHT_MODULE || 'playwright');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const project = process.env.SAX_ATTRIBUTE_PROJECT || path.resolve(__dirname, '../..');
const fixture = process.env.SAX_ATTRIBUTE_REMAKE_HTML;
assert(fixture, 'Set SAX_ATTRIBUTE_REMAKE_HTML to the isolated Blade fixture.');
const option = (id, code, name) => ({id,code,name,active:true,translations:{es:name,pt:name,en:name}});
const dictionary = [
    {id:1,code:'material',name:'Material',type:'single',active:true,options:[option(10,'algodon','Algodón')],translations:{es:'Material'}},
    {id:2,code:'polarizado',name:'Polarizado',type:'boolean',active:true,options:[],translations:{es:'Polarizado'}},
    {id:3,code:'ancho',name:'Ancho',type:'number',unit:'mm',active:true,options:[],translations:{es:'Ancho'}},
];
const effective = {1:{mode:'value',options:[10],source:'ai'},3:{mode:'value',options:[],number:'18',source:'manual'}};
let html = fs.readFileSync(fixture, 'utf8');
for (const [key,data] of Object.entries({dictionary,effective,protected:[3],old:[]})) {
    html = html.replace(new RegExp(`(data-attribute-${key}>)[\\s\\S]*?(</script>)`), (_,a,b) => a+JSON.stringify(data)+b);
}
(async () => {
    const browser = await chromium.launch({headless:true,args:['--no-sandbox','--disable-dev-shm-usage']});
    try {
        const page = await browser.newPage({viewport:{width:1440,height:1050}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            assert.equal(route.request().method(),'GET','Browser test must not mutate external state');
            if (url.pathname === '/editor') return route.fulfill({body:html,contentType:'text/html'});
            let file = path.join(project,'public',url.pathname);
            if (url.pathname === '/bootstrap.min.css') file = path.join(project,'node_modules/bootstrap/dist/css/bootstrap.min.css');
            if (url.pathname === '/bootstrap.bundle.min.js') file = path.join(project,'node_modules/bootstrap/dist/js/bootstrap.bundle.min.js');
            return fs.existsSync(file) && fs.statSync(file).isFile() ? route.fulfill({path:file}) : route.fulfill({body:''});
        });
        await page.goto('http://sax.test/editor');
        const root = page.locator('#catalogProductAttributes');
        await root.evaluate(el => {el.open=true;});
        const payload = () => page.locator('#productEditForm').evaluate(el => Array.from(new FormData(el).entries()));
        const dispatch = items => page.evaluate(items => window.dispatchEvent(new CustomEvent('sax:catalog-attribute-proposal',{detail:{attribute_review:{items}}})),items);
        const signed = {code:'polarizado',name:'Polarizado',status:'accepted',value:{attribute_id:2,mode:'value',boolean:false,options:[],ai_proposal:'signed'},evidence:{text:'This model has non-polarized lenses.',url:'https://manufacturer.example/model'}};
        await dispatch([signed,{code:'ancho',name:'Ancho',status:'rejected',candidate:{number_value:'21'},reason:'La variante no coincide.',evidence:{text:'<script>throw new Error("unsafe")</script>',url:'javascript:alert(1)'}}]);
        assert.deepEqual(await payload(),[],'Research must never assign attributes automatically');
        assert.equal(await root.locator('[data-attribute-suggestion]').count(),2);
        assert.match(await root.locator('[data-attribute-suggestion="ancho"]').textContent(),/Propuesto: 21.*La variante no coincide./s);
        assert.equal(await root.locator('[data-attribute-review] a').count(),1);
        await root.locator('[data-attribute-suggestion="polarizado"]').getByRole('button',{name:'Usar propuesta',exact:true}).click();
        assert((await payload()).some(([key,value]) => key.endsWith('[boolean]') && value === '0'));
        await root.locator('[data-attribute-row="2"] select.product-attributes__value-input').selectOption('1');
        assert(!(await payload()).some(([key]) => key.endsWith('[ai_proposal]')),'Manual edits must drop the previous AI signature');
        await dispatch([signed]);
        const card = root.locator('[data-attribute-suggestion="polarizado"]');
        await card.getByRole('button',{name:'Usar propuesta'}).click();
        assert.match(await card.textContent(),/cambios pendientes/);
        const material = {...dictionary[0],pending_options:true,options:[...dictionary[0].options,option(-20,'lino','Lino')]};
        await dispatch([{code:'material',name:'Material',status:'accepted',replacement:true,dictionary_item:material,
            value:{attribute_id:1,mode:'value',options:[-20],boolean:null,number:null,ai_proposal:'new-option',pending_definition:'new-option'},
            evidence:{text:'Composition: 100% linen.',url:'https://manufacturer.example/linen'}}]);
        assert.equal(await root.locator('[data-attribute-row="1"] select.product-attributes__value-input').inputValue(),'10');
        await root.getByRole('button',{name:'Reemplazar valor IA',exact:true}).click();
        assert.equal(await root.locator('[data-attribute-row="1"] select.product-attributes__value-input').inputValue(),'-20');
        assert((await payload()).some(([key,value]) => key.endsWith('[pending_definition]') && value === 'new-option'));
        for (const width of [1440,390,320]) {
            await page.setViewportSize({width,height:1050});
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Horizontal overflow at '+width);
            await root.screenshot({path:`/tmp/sax-attribute-remake/review-${width}.png`});
        }
        await root.getByRole('button',{name:'Acciones de Material',exact:true}).click();
        await root.getByRole('button',{name:'Restaurar valor guardado',exact:true}).click();
        assert.equal(await root.locator('[data-attribute-row="1"] select.product-attributes__value-input').inputValue(),'10');
        assert(!(await payload()).some(([key]) => key.startsWith('catalog_values[1]')), 'Restoring must remove pending option definitions and assignments');
        assert.deepEqual(errors,[]);
        console.log('PASS: explicit review, evidence, rejected values, false booleans, manual edits, local edit protection, pending options, desktop/mobile and no external mutations.');
    } finally {await browser.close();}
})().catch(error => {console.error(error);process.exit(1);});
