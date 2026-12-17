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
        product: true, effective:{}, search: {value: query}, chosen: new Map([[3, {}]]),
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
    vm.runInContext(source.slice(source.indexOf('    const keyOf ='), source.indexOf("    search.addEventListener('input',renderDictionary);")) + '\nrenderDictionary();', context);
    return {context, items, empty, added};
}

test('global dropdown lists every active unselected attribute alphabetically without category DOM', () => {
    const {items, added} = picker();
    assert.deepEqual(items.children.map(c => c.text), ['Diccionario de atributos', 'Material', 'Puente']);
    items.children[1].action();
    assert.deepEqual(added, [2]);
    assert.deepEqual(items.children.map(c => c.text), ['Diccionario de atributos', 'Puente']);
});

test('dropdown searches translated labels and offers direct creation', () => {
    assert.deepEqual(picker('BRIDGE').items.children.map(c => c.text), ['Diccionario de atributos', 'Puente']);
    assert.match(picker('unknown').items.children[0].text,/Crear/);
    assert.deepEqual(picker('Material principal').items.children.map(c=>c.text), ['Diccionario de atributos','Material']);
});


function reviewFixture(items, protectedIds = [], dirtyIds = []) {
    const element = (tag, text) => ({tag, text, dataset:{}, children:[], append(...children) {this.children.push(...children);}, replaceChildren() {this.children=[];}, remove() {this.removed=true;}});
    const box = element('div');
    const panel = element('section');
    const added = [];
    const context = {
        excluded:new Set(), dictionary:[{id:1,code:'polarizado',name:'Polarizado',type:'boolean',active:true,options:[]}],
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
    return {context,box,panel,added};
}
const accepted = {code:'polarizado',status:'accepted',value:{attribute_id:1,mode:'value',boolean:false,options:[],ai_proposal:'server-signed'}};

test('signed false values are ready to save without approval', () => {
    const {added}=reviewFixture([accepted]);
    assert.equal(added[0].boolean,false);
    assert.equal(added[0].ai_proposal,'server-signed');
    assert.equal(added[0].dirty,true);
});

test('manual values and local edits survive generation', () => {
    for (const [protectedIds,dirtyIds] of [[[1],[]],[[],[1]]]) {
        assert.equal(reviewFixture([accepted],protectedIds,dirtyIds).added.length,0);
    }
});

test('unsigned or rejected values stay out of the form and reasons stay collapsed', () => {
    const {panel,added}=reviewFixture([{...accepted,value:{}},{status:'rejected',reason:'Falta evidencia'}]);
    assert.equal(added.length,0);
    assert.equal(panel.open,false);
    assert.match(panel.children[1].children[1].text,/Falta evidencia/);
});

test('new definitions preserve their signed draft until product save', () => {
    const definition={id:-123,code:'resistente_al_agua',active:true,pending:true};
    const value={attribute_id:-123,mode:'value',boolean:true,options:[],ai_proposal:'signed',pending_definition:'signed'};
    const {added}=reviewFixture([{code:definition.code,status:'accepted',dictionary_item:definition,value}]);
    assert.equal(added[0].pending_definition,'signed');
});
