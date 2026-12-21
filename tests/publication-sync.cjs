// Run with node tests/publication-sync.cjs. No network requests.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const path = require('node:path');
const code = require('node:fs').readFileSync(path.join(__dirname, '../plugins/grit-daily-publishing-dashboard/publication-sync.js'), 'utf8');
const headers = ['Title','Outlet','Author','Date','Live','Source'];
let rows = [headers, ['Story','Daily','Jane','2026-01-01','https://example.org/','manual']];
let writes = 0, triggers = 0, values = [], status = 200;
let receipt = 'first', flushed = false, acknowledgements = 0, failWrite = false;
const props = new Map();
const tab = {
    getSheetId: () => 42, getMaxRows: () => 1000, getLastRow: () => values.length,
    setFrozenRows() {}, setColumnWidths() {}, setColumnWidth() {},
    getRange(row, col, n, width) {
        assert.equal(col, 1);
        assert.equal(width, 6);
        return {
            setBackground() {return this;}, setFontColor() {return this;}, setFontWeight() {},
            setValues(data) {writes++; values = data;},
        };
    },
};
const other = {getSheetId: () => 10};
const tabs = [other];
const book = {
    getSheets: () => tabs, getSheetByName: () => other,
    insertSheet(name) {assert.notEqual(name, 'Grit Daily Publications'); tabs.push(tab); return tab;},
};
const context = {
    GRIT: {sheet:'abc', key:'test', url:'https://example.org/feed'},
    SpreadsheetApp: {openById(id) {assert.equal(id, 'abc'); return book;}, flush() {if (failWrite) throw Error('write failed'); flushed = true;}},
    PropertiesService: {getScriptProperties: () => ({getProperty:k=>props.get(k), setProperty:(k,v)=>props.set(k,v)})},
    LockService: {getScriptLock: () => ({tryLock:()=>true,releaseLock(){}})},
    Utilities: {base64Encode:v=>v,computeDigest:(_,s)=>s,DigestAlgorithm:{}},
    UrlFetchApp: {fetch(url, options) {
        assert.equal(url, 'https://example.org/feed');
        assert.equal(options.headers['X-Grit-Log-Key'], 'test');
        assert.equal(options.followRedirects, false);
        if (options.headers['X-Grit-Receipt']) {
            assert.equal(options.headers['X-Grit-Receipt'], receipt);
            assert.equal(flushed, true);
            acknowledgements++;
            receipt = null;
            flushed = false;
        }
        return {getResponseCode:()=>status,getContentText:()=>JSON.stringify({rows, receipt})};
    }},
    ScriptApp: {
        getProjectTriggers:()=>triggers ? [{getHandlerFunction:()=> 'syncPublications'}] : [],
        deleteTrigger() {triggers--;},
        newTrigger() {return this;}, timeBased() {return this;},
        everyMinutes(n) {assert.equal(n,5); return this;}, create(){triggers++;},
    },
};
vm.runInNewContext(code, context);
context.install();
context.install();
assert.equal(triggers, 1);
assert.equal(tabs.length, 2);
assert.equal(writes, 1);
rows[1][0] = 'Changed title';
context.syncPublications();
assert.equal(values[1][0], 'Changed title');
assert.equal(values.length, 2);
assert.equal(acknowledgements, 1);
receipt = 'second';
failWrite = true;
assert.throws(context.syncPublications);
assert.equal(acknowledgements, 1);
failWrite = false;
context.syncPublications();
assert.equal(acknowledgements, 2);
rows = null;
context.syncPublications();
status = 403;
assert.throws(context.syncPublications);
assert.equal(writes, 4);
console.log('PASS Google sync fixture, isolated tab, duplicate prevention, edits, pause and revoke');
