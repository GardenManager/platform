const assert = require('node:assert/strict');

const envelope = 'envelope.schema.json';
const deadLetterHeaders = 'dead-letter.headers.schema.json';
// Schemas of no event type, which change only in their descriptions.
const shared = [envelope, deadLetterHeaders];

// A field named "description" is part of the contract, unlike a schema annotation.
function withoutDescriptions(schema) {
    if (typeof schema !== 'object' || schema === null) return schema;
    const result = { ...schema };
    delete result.description;
    for (const key of ['properties', 'definitions', 'patternProperties', 'dependencies']) {
        if (result[key]) {
            result[key] = Object.fromEntries(Object.entries(result[key]).map(
                ([name, value]) => [name, Array.isArray(value) ? value : withoutDescriptions(value)],
            ));
        }
    }
    for (const key of [
        'allOf', 'oneOf', 'anyOf', 'if', 'then', 'else', 'not', 'items', 'additionalItems',
        'contains', 'propertyNames', 'additionalProperties',
    ]) {
        if (!Object.hasOwn(result, key)) continue;
        const child = result[key];
        result[key] = Array.isArray(child) ? child.map(withoutDescriptions) : withoutDescriptions(child);
    }
    return result;
}

function checkCompatibility(previous, current) {
    for (const [file, schema] of current) {
        if (shared.includes(file)) continue;
        const data = schema.properties.data;
        assert.equal(data.type, 'object', file + ': expected data object');
        assert.equal(data.additionalProperties, false, file + ': expected closed data');
        assert(data.properties && typeof data.properties === 'object' && !Array.isArray(data.properties),
            file + ': expected a data.properties object, even for empty data');
    }
    for (const [file, schema] of previous) {
        assert(current.has(file), 'Removed schema: ' + file);
        const before = withoutDescriptions(schema);
        const after = withoutDescriptions(current.get(file));
        if (!shared.includes(file)) {
            const oldFields = before.properties.data.properties;
            const fields = after.properties.data.properties;
            for (const key of Object.keys(fields)) {
                if (!Object.hasOwn(oldFields, key)) delete fields[key];
            }
        }
        assert.deepEqual(after, before, file + ': only descriptions and new optional data fields are allowed. Publish a new version for breaking changes.');
    }
}

module.exports = { checkCompatibility, deadLetterHeaders, envelope, shared };
