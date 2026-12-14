const assert = require('node:assert/strict');
const test = require('node:test');
const { checkCompatibility } = require('./compatibility.cjs');

const name = 'audit/audit.sample.recorded.v1.schema.json';
const previous = new Map([
    [name, require('/contracts/' + name)],
    ['envelope.schema.json', require('/contracts/envelope.schema.json')],
]);
const candidate = () => structuredClone(previous);
const data = next => next.get(name).properties.data;

test('a producer can add an optional field and update descriptions', () => {
    const next = candidate();
    data(next).properties.extra = { type: 'string' };
    data(next).properties.resourceId.description = 'Resource identifier';
    next.get('envelope.schema.json').description = 'Event envelope';
    checkCompatibility(previous, next);
});

test('the original type stays when a new version appears', () => {
    const next = candidate();
    next.set(name.replace('.v1.', '.v2.'), next.get(name));
    checkCompatibility(previous, next);
    next.delete(name);
    assert.throws(() => checkCompatibility(previous, next), /Removed schema/);
});

for (const [label, change] of Object.entries({
    removal: schema => { delete schema.properties.resourceId; },
    rename: schema => {
        schema.properties.targetId = schema.properties.resourceId;
        delete schema.properties.resourceId;
    },
    restriction: schema => { schema.properties.resourceId.maxLength = 12; },
    required: schema => {
        schema.properties.extra = { type: 'string' };
        schema.required.push('extra');
    },
    'opening producer data': schema => { schema.additionalProperties = true; },
})) {
    test('rejects ' + label, () => {
        const next = candidate();
        change(data(next));
        assert.throws(() => checkCompatibility(previous, next), /new version/);
    });
}

test('even an optional extension changes the shared envelope', () => {
    const next = candidate();
    next.get('envelope.schema.json').properties.extra = { type: 'string' };
    assert.throws(() => checkCompatibility(previous, next), /new version/);
});

test('a field called description cannot be removed', () => {
    const old = candidate();
    data(old).properties.description = { type: 'string' };
    assert.throws(() => checkCompatibility(old, previous), /new version/);
});
