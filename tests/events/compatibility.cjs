const assert = require('node:assert/strict');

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
    for (const key of ['allOf', 'oneOf', 'anyOf']) {
        if (result[key]) result[key] = result[key].map(withoutDescriptions);
    }
    for (const key of ['if', 'then', 'else', 'not', 'items', 'additionalProperties']) {
        if (Object.hasOwn(result, key) && !Array.isArray(result[key])) {
            result[key] = withoutDescriptions(result[key]);
        }
    }
    return result;
}

function checkCompatibility(previous, current) {
    for (const [file, schema] of previous) {
        assert(current.has(file), 'Removed schema: ' + file);
        const before = withoutDescriptions(schema);
        const after = withoutDescriptions(current.get(file));
        if (file !== 'envelope.schema.json') {
            const oldFields = before.properties.data.properties;
            const fields = after.properties.data.properties;
            for (const key of Object.keys(fields)) {
                if (!Object.hasOwn(oldFields, key)) delete fields[key];
            }
        }
        assert.deepEqual(after, before, file + ': only descriptions and new optional data fields are allowed. Publish a new version for breaking changes.');
    }
}

module.exports = { checkCompatibility };
