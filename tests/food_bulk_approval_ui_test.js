// Run with Node.js; no browser, network, or database required.
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const src = fs.readFileSync(path.join(__dirname, '../assets/js/pages/food_library.js'), 'utf8');
const marker = '(function initBulkFoodApproval()';
assert.ok(src.includes(marker));
const script = src.slice(src.indexOf(marker));
function setup(responses) {
    const make = () => ({ checked: false, disabled: false, hidden: true, value: '', dataset: {},
        children: [], textContent: '', handlers: {},
        addEventListener(type, fn) { this.handlers[type] = fn; },
        reportValidity() { return true; }, replaceChildren() { this.children = []; },
        appendChild(el) { this.children.push(el); } });
    const ids = {};
    const get = id => ids[id] ||= make();
    const choices = [1,2,3].map(n => Object.assign(make(), {value: String(n), dataset: {version: String(n + 1), name: 'Food ' + n}}));
    const requests = [];
    vm.runInNewContext(script, {
        document: {getElementById: get, querySelectorAll: () => choices, createElement: make},
        window: {FOOD_LIBRARY_CONFIG: {csrfToken: 'test-token'}, addEventListener() {}, removeEventListener() {}, location: {reload() {}}},
        URLSearchParams,
        fetch: async (url, options) => {
            requests.push(Object.fromEntries(options.body));
            const r = responses.shift();
            if (r instanceof Error) throw r;
            return {ok: true, redirected: false, json: async () => r};
        }
    });
    get('bulk-food-creds').value = 'Test credentials';
    get('bulk-food-notes').value = 'Test review';
    const select = () => get('bulk-food-select-all').handlers.click();
    const confirm = () => {get('bulk-food-confirm').checked = true; get('bulk-food-confirm').handlers.change();};
    const submit = () => get('bulk-food-form').handlers.submit({preventDefault() {}});
    return {get, choices, requests, select, confirm, submit};
}
(async () => {
    const a = setup([{success:true, approved_recipe_version:2},{success:false,error:'Blocked'}, {success:true, approved_recipe_version:4}]);
    assert.equal(a.get('bulk-food-submit').disabled, true);
    a.select(); await a.submit(); assert.equal(a.requests.length, 0);
    a.confirm(); a.get('bulk-food-notes').handlers.input(); assert.equal(a.get('bulk-food-confirm').checked, false);
    a.confirm(); await a.submit();
    assert.deepEqual(a.requests.map(r => [r.food_id,r.expected_recipe_version]), [['1','2'],['2','3'],['3','4']]);
    assert.ok(a.requests.every(r => r.csrf_token === 'test-token' && r.review_confirmed === '1'));
    assert.match(a.get('bulk-food-progress').textContent, /2 approved, 1 not approved, 0 unconfirmed, 0 not attempted/);
    assert.equal(a.get('bulk-food-refresh').hidden, false);
    assert.ok(a.choices.every(c => c.disabled));
    console.log('[PASS] Confirmed exact revisions, CSRF, mixed outcomes, refresh requirement');
    const b = setup([{success:true,approved_recipe_version:2},new Error('network'),{success:true,approved_recipe_version:4}]);
    b.select(); b.confirm(); await b.submit();
    assert.equal(b.requests.length,2);
    assert.match(b.get('bulk-food-progress').textContent,/1 approved, 0 not approved, 1 unconfirmed, 1 not attempted/);
    console.log('[PASS] Uncertain network outcome stops remaining queue');
})().catch(err => {console.error(err); process.exitCode = 1;});
