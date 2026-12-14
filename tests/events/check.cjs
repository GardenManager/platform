const assert = require('node:assert/strict');
const fs = require('node:fs');
const { Parser } = require('@asyncapi/parser');
const Ajv = require('ajv');
const formats = require('ajv-formats');
const { checkCompatibility } = require('./compatibility.cjs');

const envelope = 'envelope.schema.json';
const base = 'https://contracts.invalid/events/';
const root = '/contracts';
const read = path => JSON.parse(fs.readFileSync(path, 'utf8'));

function schemas(directory) {
    const files = fs.readdirSync(directory, { recursive: true }).filter(file => file.endsWith('.schema.json'));
    return new Map(files.map(file => [file, read(directory + '/' + file)]));
}

function checkSchemas(current) {
    const ajv = formats(new Ajv({ strict: true, allErrors: true }));
    assert(current.has(envelope), 'Missing envelope schema');
    for (const [file, schema] of current) {
        assert.equal(schema.$schema, 'http://json-schema.org/draft-07/schema#', file);
        ajv.addSchema(schema, base + file);
    }
    const types = new Map();
    for (const [file, schema] of current) {
        const validate = ajv.getSchema(base + file);
        assert(validate, 'Cannot compile ' + file);
        if (file === envelope) continue;
        const type = schema.properties.type.const;
        assert.match(type, new RegExp(current.get(envelope).properties.type.pattern));
        assert.equal(file, type.split('.')[0] + '/' + type + '.schema.json');
        assert.deepEqual(schema.allOf, [{ $ref: '../' + envelope }], file + ': must extend the envelope');
        assert.equal(schema.properties.data.additionalProperties, false, file + ': expected closed data');
        const example = read(root + '/' + file.replace('.schema.json', '.example.json'));
        assert(validate(example), file + ': ' + ajv.errorsText(validate.errors));
        types.set(type, './' + file);
    }
    assert(types.size > 0, 'No event types found');
    return types;
}

async function checkDocument(types) {
    const source = root + '/asyncapi.json';
    const api = read(source);
    const { document, diagnostics } = await new Parser().parse(JSON.stringify(api), { source });
    const problems = diagnostics.filter(item => item.severity <= 1);
    assert(document && problems.length === 0, JSON.stringify(problems, null, 2));
    const topics = fs.readFileSync(root + '/topics.csv', 'utf8').trim().split(/\r?\n/).slice(1).map(row => row.split(',')[0]);
    const channels = Object.values(api.channels);
    assert.deepEqual(channels.map(channel => channel.address).sort(), topics.sort(), 'AsyncAPI must match topics.csv');
    const referenced = new Set();
    for (const channel of channels) {
        const messages = Object.values(channel.messages ?? {});
        assert(channel.address.endsWith('.dlq') || messages.length > 0, 'No messages on ' + channel.address);
        for (const message of messages) {
            assert(types.has(message.name), 'Unknown event: ' + message.name);
            assert.equal(message.payload.schemaFormat, 'application/schema+json;version=draft-07');
            assert.deepEqual(message.payload.schema, { $ref: types.get(message.name) }, message.name);
            assert.equal(message.bindings.kafka.key.type, 'string');
            assert.equal(message.bindings.kafka.key.format, 'uuid');
            referenced.add(message.name);
        }
    }
    assert.deepEqual(referenced, new Set(types.keys()), 'AsyncAPI must reference every event schema');
}

async function check() {
    const current = schemas(root);
    const types = checkSchemas(current);
    await checkDocument(types);
    checkCompatibility(schemas('/baseline'), current);
    console.log('Validated envelope, examples, AsyncAPI, topic catalog and schema compatibility.');
}

check().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
