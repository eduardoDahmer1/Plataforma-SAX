const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function fixture(gallery = false) {
    const listeners = {}, warnings = [], changes = [];
    const input = {files: [], dispatchEvent: event => changes.push(event.type)};
    const zone = {classList: {add() {}, remove() {}}, addEventListener: (name, fn) => {listeners[name] = fn;}};
    const source = fs.readFileSync('public/js/products-admin.js', 'utf8');
    const start = source.indexOf("document.addEventListener('DOMContentLoaded', function () {\n    function setupProductDropzone");
    assert.ok(start >= 0);
    const end = source.indexOf("\ndocument.addEventListener('DOMContentLoaded'", start + 1);
    const toast = (level, message) => warnings.push(message);
    vm.runInNewContext(source.slice(start, end), {
        document: {
            addEventListener: (name, fn) => fn(),
            getElementById: id => id === (gallery ? 'productGalleryDropzone' : 'productPhotoDropzone') ? zone
                : id === (gallery ? 'galleryInput' : 'photoInput') ? input : null,
        },
        window: {saxToast: toast}, saxToast: toast,
        Event: class {constructor(type) {this.type = type;}},
        DataTransfer: class {constructor() {this.files = []; this.items = {add: file => this.files.push(file)};}},
    });
    return {input, warnings, changes, drop: files => listeners.drop({preventDefault() {}, dataTransfer: {files}})};
}

for (const type of ['image/png', '', 'application/octet-stream', 'image/x-png']) {
    test('accepts a 100 KB PNG with MIME ' + JSON.stringify(type), () => {
        const f = fixture();
        const file = {name: 'FOTO.PNG', type, size: 100 * 1024};
        f.drop([file]);
        assert.equal(f.input.files[0], file);
        assert.deepEqual(f.changes, ['change']);
        assert.deepEqual(f.warnings, []);
    });
}

test('oversized image reports size and preserves previous selection', () => {
    const f = fixture();
    const previous = {name: 'saved.png'};
    f.input.files = [previous];
    f.drop([{name: 'large.png', type: 'image/png', size: 10 * 1024 * 1024 + 1}]);
    assert.equal(f.input.files[0], previous);
    assert.match(f.warnings[0], /limite de 10 MB/);
    assert.deepEqual(f.changes, []);
});

test('unsupported type reports format even below the size limit', () => {
    const f = fixture();
    f.drop([{name: 'fake.png', type: 'application/pdf', size: 100}]);
    assert.equal(f.input.files.length, 0);
    assert.match(f.warnings[0], /Formato/);
    assert.doesNotMatch(f.warnings[0], /10 MB/);
});

test('gallery keeps valid files and reports rejected files', () => {
    const f = fixture(true);
    const valid = {name: 'photo.webp', type: '', size: 10 * 1024 * 1024};
    f.drop([valid, {name: 'text.txt', type: '', size: 100}]);
    assert.equal(f.input.files.length, 1);
    assert.equal(f.input.files[0], valid);
    assert.equal(f.warnings.length, 1);
    assert.deepEqual(f.changes, ['change']);
});

test('dragging without a file explains how to select the image', () => {
    const f = fixture();
    f.drop([]);
    assert.match(f.warnings[0], /Nenhum arquivo recebido/);
    assert.deepEqual(f.changes, []);
});
