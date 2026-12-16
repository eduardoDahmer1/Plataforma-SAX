const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/js/catalog-attributes-admin.js', 'utf8');

function picker(query = '') {
    const items = {children: [], replaceChildren() { this.children = []; }, append(...children) { this.children.push(...children); }};
    const empty = {};
    const added = [];
    const context = {
        product: true, search: {value: query}, chosen: new Map([[3, {}]]),
        dictionary: [
            {id: 1, code: 'puente', name: 'Puente', active: true, translations: {es: 'Puente', pt: 'Ponte', en: 'Bridge'}},
            {id: 2, code: 'material', name: 'Material', active: true, translations: {es: 'Material'}},
            {id: 3, code: 'color', name: 'Color', active: true, translations: {es: 'Color'}},
            {id: 4, code: 'inactive', name: 'Inactivo', active: false, translations: {es: 'Inactivo'}},
        ],
        root: {querySelector(selector) {
            if (selector === '[data-attribute-picker-items]') return items;
            if (selector === '[data-attribute-picker-empty]') return empty;
            if (selector === '#catalogAttributePicker') return {};
            throw new Error('Unexpected DOM dependency: ' + selector);
        }},
        rows: {querySelector() { return null; }},
        node: (tag, text) => ({tag, text}), button: (text, action) => ({text, action}),
        normalize: value => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim(),
        refreshSummary() {}, addRow(attribute) { added.push(attribute.id); context.chosen.set(attribute.id, {}); },
        bootstrap: {Dropdown: {getOrCreateInstance() { return {hide() {}}; }}},
    };
    vm.createContext(context);
    vm.runInContext(source.slice(source.indexOf('    function matchingAttributes('), source.indexOf("    search.addEventListener('input',renderDictionary);")) + '\nrenderDictionary();', context);
    return {context, items, empty, added};
}

test('global dropdown lists every active unselected attribute alphabetically without category DOM', () => {
    const {items, added} = picker();
    assert.deepEqual(items.children.map(c => c.text), ['Diccionario de atributos', 'Material', 'Puente']);
    items.children[1].action();
    assert.deepEqual(added, [2]);
    assert.deepEqual(items.children.map(c => c.text), ['Diccionario de atributos', 'Puente']);
});

test('dropdown searches translated labels and shows an empty state', () => {
    assert.deepEqual(picker('BRIDGE').items.children.map(c => c.text), ['Diccionario de atributos', 'Puente']);
    assert.equal(picker('unknown').empty.hidden, false);
});


function reviewFixture(items, protectedIds = [], dirtyIds = []) {
    const element = (tag, text) => ({tag, text, dataset:{}, children:[], append(...children) {this.children.push(...children);}, replaceChildren() {this.children=[];}, remove() {this.removed=true;}});
    const box = element('div');
    const panel = element('section');
    const added = [];
    const context = {
        dictionary:[{id:1,code:'polarizado',name:'Polarizado',type:'boolean',active:true,options:[]}],
        renderDictionary() {}, valueLabel(a,v) {return typeof v.boolean === 'boolean' ? (v.boolean ? 'Sí' : 'No') : '';},
        effective:{}, chosen:new Map(dirtyIds.map(id => [id,{dirty:true}])),
        read() {return protectedIds;}, rows:{querySelector() {return null;}},
        root:{open:false, querySelector(selector) {return selector === '[data-attribute-review]' ? panel : box;}, dispatchEvent() {}},
        feedback(text) {box.textContent=text;}, node:element,
        button(text, action) {return {...element('button',text),action};},
        addRow(a,state) {added.push(state);context.chosen.set(a.id,state);}, Event:class {}, URL,
    };
    vm.createContext(context);
    vm.runInContext(source.slice(source.indexOf('    function showAttributeReview('), source.indexOf('    function matchingAttributes(')), context);
    context.showAttributeReview({attribute_review:{items}});
    const cards = panel.children.filter(el => el.tag === 'article');
    const accept = index => cards[index].children.find(el => el.tag === 'div').children.find(el => /Usar propuesta|Reemplazar valor IA/.test(el.text))?.action();
    return {context,box,panel,cards,added,accept};
}
const accepted = {code:'polarizado',status:'accepted',evidence:{text:'Manufacturer confirms polarization',url:'https://manufacturer.example/model'},value:{attribute_id:1,mode:'value',boolean:true,options:[],ai_proposal:'server-signed'}};

test('proposals are separate from assignments until explicitly accepted', () => {
    const {context,box,cards,added,accept}=reviewFixture([accepted]);
    assert.equal(context.root.open,true);
    assert.equal(added.length,0);
    assert.match(box.textContent,/1 sugerencias para revisar/);
    assert(cards[0].children.some(el => el.tag === 'blockquote' && /polarization/.test(el.text)));
    accept(0);
    assert.equal(added[0].ai_proposal,'server-signed');
    assert.equal(added[0].dirty,true);
});

test('rejections display their proposed value and a specific reason', () => {
    const {cards,added}=reviewFixture([{code:'polarizado',status:'rejected',candidate:{boolean_value:false},reason:'Falta evidencia textual.'}]);
    assert.equal(added.length,0);
    assert(cards[0].children.some(el => el.text === 'Propuesto: No'));
    assert(cards[0].children.some(el => /Falta evidencia/.test(el.text || '')));
});

test('manual values and local edits survive attempts to use a proposal', () => {
    for (const [protectedIds,dirtyIds] of [[[1],[]],[[],[1]]]) {
        const {cards,added,accept}=reviewFixture([accepted],protectedIds,dirtyIds);
        accept(0);
        assert.equal(added.length,0);
        assert(cards[0].children.some(el => /manualmente|cambios pendientes/.test(el.textContent || el.text || '')));
    }
});

test('empty research keeps manual entry available', () => {
    const {panel,added}=reviewFixture([]);
    assert.equal(added.length,0);
    assert(panel.children.some(el => /cargar atributos manualmente/.test(el.text || '')));
});

test('unsigned candidates cannot be accepted as AI facts', () => {
    const {cards,added,accept}=reviewFixture([{...accepted,value:{...accepted.value,ai_proposal:null}}]);
    accept(0);
    assert.equal(added.length,0);
    assert(cards[0].children.some(el => /Falta una propuesta validada/.test(el.text || '')));
});

test('new definitions remain drafts until chosen', () => {
    const definition={id:-123,code:'resistente_al_agua',name:'Resistente al agua',type:'boolean',active:true,pending:true};
    const value={attribute_id:-123,mode:'value',boolean:true,options:[],ai_proposal:'signed',pending_definition:'signed'};
    const {context,added,accept}=reviewFixture([{code:definition.code,status:'accepted',dictionary_item:definition,value}]);
    assert.equal(context.dictionary.some(a => a.id === -123),false);
    assert.equal(added.length,0);
    accept(0);
    assert.equal(context.dictionary.find(a => a.id === -123).pending,true);
    assert.equal(added[0].pending_definition,'signed');
});

test('unsafe evidence links are never rendered as clickable sources', () => {
    const {cards}=reviewFixture([{...accepted,evidence:{text:'Some evidence',url:'javascript:alert(1)'}}]);
    assert.equal(cards[0].children.filter(el => el.tag === 'a').length,0);
});
