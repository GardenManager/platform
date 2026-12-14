const assert = require('node:assert/strict');
const test = require('node:test');
const { checkCompatibility } = require('./compatibility.cjs');

const name = 'sample/sample.item.created.v1.schema.json';
const previous = new Map([
    [name, { properties: { data: {
        type: 'object',
        additionalProperties: false,
        required: ['resourceId'],
        properties: { resourceId: { type: 'string' } },
    } } }],
    ['envelope.schema.json', { properties: {} }],
]);
const candidate = () => structuredClone(previous);
const data = next => next.get(name).properties.data;

test('a new empty payload needs an explicit field map and remains comparable', () => {
    const next = candidate();
    delete data(next).required;
    delete data(next).properties;
    assert.throws(() => checkCompatibility(new Map(), next), /data.properties/);
    data(next).properties = {};
    checkCompatibility(new Map(), next);
    checkCompatibility(next, structuredClone(next));
});

for (const key of ['contains', 'propertyNames', 'items', 'additionalItems']) {
    test(key + ' permits annotation edits but preserves constraints', () => {
        const old = candidate();
        const inner = { type: 'string', description: 'Resource id' };
        data(old).properties.details = { [key]: key === 'items' ? [inner] : inner };
        const next = structuredClone(old);
        const child = data(next).properties.details[key];
        const schema = key === 'items' ? child[0] : child;
        schema.description = 'ID';
        checkCompatibility(old, next);
        schema.minLength = 1;
        assert.throws(() => checkCompatibility(old, next), /new version/);
    });
}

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
})) {
    test('rejects ' + label, () => {
        const next = candidate();
        change(data(next));
        assert.throws(() => checkCompatibility(previous, next), /new version/);
    });
}

test('even a new type requires closed data', () => {
    const next = candidate();
    data(next).additionalProperties = true;
    assert.throws(() => checkCompatibility(new Map(), next), /closed data/);
});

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
