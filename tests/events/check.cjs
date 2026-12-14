const assert = require('node:assert/strict');
const fs = require('node:fs');
const { Parser } = require('@asyncapi/parser');
const Ajv = require('ajv');
const formats = require('ajv-formats');
const { checkCompatibility } = require('./compatibility.cjs');

const envelope = 'envelope.schema.json';
const base = 'https://contracts.invalid/events/';
const read = path => JSON.parse(fs.readFileSync(path, 'utf8'));

function schemas(directory) {
    const files = fs.readdirSync(directory, { recursive: true }).filter(file => file.endsWith('.schema.json'));
    return new Map(files.map(file => [file, read(directory + '/' + file)]));
}

// Ajv also takes $defs in a Draft 7 schema.
const subschemaMaps = ['properties', 'patternProperties', 'definitions', '$defs', 'dependencies'];
const subschemas = [
    'allOf', 'anyOf', 'oneOf', 'items', 'additionalItems', 'contains', 'propertyNames', 'additionalProperties',
    'if', 'then', 'else', 'not',
];

// Draft 7 ignores the keywords next to a $ref, Ajv applies them.
function checkRefs(file, schema, pointer = '#') {
    if (typeof schema !== 'object' || schema === null || Array.isArray(schema)) return;
    assert(!Object.hasOwn(schema, '$ref') || Object.keys(schema).length === 1,
        file + ': $ref must stand alone at ' + pointer + '; combine it with other keywords through allOf');
    for (const key of subschemaMaps) {
        for (const [name, child] of Object.entries(schema[key] ?? {})) {
            checkRefs(file, child, pointer + '/' + key + '/' + name);
        }
    }
    for (const key of subschemas) {
        const child = schema[key];
        if (Array.isArray(child)) {
            child.forEach((item, index) => checkRefs(file, item, pointer + '/' + key + '/' + index));
        } else {
            checkRefs(file, child, pointer + '/' + key);
        }
    }
}

function checkSchemas(root, current) {
    const ajv = formats(new Ajv({ strict: true, allErrors: true }));
    assert(current.has(envelope), 'Missing envelope schema');
    for (const [file, schema] of current) {
        assert.equal(schema.$schema, 'http://json-schema.org/draft-07/schema#', file + ': must declare JSON Schema Draft 7');
        checkRefs(file, schema);
        try {
            ajv.addSchema(schema, base + file);
        } catch (error) {
            assert.fail(file + ': cannot compile: ' + error.message);
        }
    }
    const types = new Map();
    for (const [file, schema] of current) {
        let validate;
        try {
            validate = ajv.getSchema(base + file);
        } catch (error) {
            assert.fail(file + ': cannot compile: ' + error.message);
        }
        if (file === envelope) continue;
        const type = schema.properties.type.const;
        assert.match(type, new RegExp(current.get(envelope).properties.type.pattern), file + ': invalid type');
        assert.equal(file, type.split('.')[0] + '/' + type + '.schema.json', file + ': must be named after its type');
        assert.deepEqual(schema.allOf, [{ $ref: '../' + envelope }], file + ': must extend the envelope');
        const example = read(root + '/' + file.replace('.schema.json', '.example.json'));
        assert(validate(example), file + ': invalid example: ' + ajv.errorsText(validate.errors));
        types.set(type, './' + file);
    }
    assert(types.size > 0, 'No event types found');
    return types;
}

function topics(root) {
    return fs.readFileSync(root + '/topics.csv', 'utf8').trim().split(/\r?\n/).slice(1).map(row => row.split(',')[0]);
}

async function checkDocument(root, types) {
    const source = root + '/asyncapi.json';
    const api = read(source);
    const { document, diagnostics } = await new Parser().parse(JSON.stringify(api), { source });
    const problems = diagnostics.filter(item => item.severity <= 1);
    assert(document && problems.length === 0, 'Invalid AsyncAPI document: ' + JSON.stringify(problems, null, 2));
    const channels = Object.values(api.channels);
    assert.deepEqual(channels.map(channel => channel.address).sort(), topics(root).sort(), 'AsyncAPI must match topics.csv');
    const referenced = new Set();
    for (const channel of channels) {
        const messages = Object.values(channel.messages ?? {});
        assert(channel.address.endsWith('.dlq') || messages.length > 0, 'No messages on ' + channel.address);
        for (const message of messages) {
            assert(types.has(message.name), 'Unknown event: ' + message.name);
            assert.equal(message.payload.schemaFormat, 'application/schema+json;version=draft-07', message.name + ': schema format');
            assert.deepEqual(message.payload.schema, { $ref: types.get(message.name) }, message.name + ': payload');
            assert.equal(message.bindings.kafka.key.type, 'string', message.name + ': key type');
            assert.equal(message.bindings.kafka.key.format, 'uuid', message.name + ': key format');
            referenced.add(message.name);
        }
    }
    assert.deepEqual(referenced, new Set(types.keys()), 'AsyncAPI must reference every event schema');
}

// The channel addresses of each event type in an AsyncAPI document.
function addresses(api) {
    const result = new Map();
    for (const channel of Object.values(api.channels ?? {})) {
        for (const message of Object.values(channel.messages ?? {})) {
            result.set(message.name, [...(result.get(message.name) ?? []), channel.address]);
        }
    }
    return result;
}

function checkTopics(previous, root) {
    if (fs.existsSync(previous + '/topics.csv')) {
        const current = new Set(topics(root));
        for (const topic of topics(previous)) {
            assert(current.has(topic), 'Removed topic: ' + topic + '. Topics stay; publish to a new one alongside it.');
        }
    }
    if (fs.existsSync(previous + '/asyncapi.json')) {
        const current = addresses(read(root + '/asyncapi.json'));
        for (const [type, before] of addresses(read(previous + '/asyncapi.json'))) {
            for (const address of before) {
                assert((current.get(type) ?? []).includes(address),
                    type + ' left ' + address + '. Publish a new version on another topic instead.');
            }
        }
    }
}

async function check(root, previous) {
    const current = schemas(root);
    const types = checkSchemas(root, current);
    await checkDocument(root, types);
    checkTopics(previous, root);
    checkCompatibility(schemas(previous), current);
}

module.exports = { check };

if (require.main === module) {
    check('/contracts', '/baseline').then(
        () => console.log('Validated envelope, examples, AsyncAPI, topic catalog, topics and schema compatibility.'),
        error => {
            console.error(error);
            process.exitCode = 1;
        },
    );
}
