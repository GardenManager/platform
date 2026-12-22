const assert = require('node:assert/strict');
const fs = require('node:fs');
const { Parser } = require('@asyncapi/parser');
const Ajv = require('ajv');
const formats = require('ajv-formats');
const { checkCompatibility, deadLetterHeaders, envelope, shared } = require('./compatibility.cjs');

const deadLetter = '#/components/messages/deadLetter';
const KIND = 'x-kind';
const COMMAND = 'command';
const RECIPIENT = '#/properties/data/properties/recipient';
const HOUR = 3600000;
const DAY = 24 * HOUR;
const base = 'https://contracts.invalid/events/';
const read = path => JSON.parse(fs.readFileSync(path, 'utf8'));

function schemas(directory) {
    const files = fs.readdirSync(directory, { recursive: true }).filter(file => file.endsWith('.schema.json'));
    return new Map(files.map(file => [file, read(directory + '/' + file)]));
}

// Ajv applies the keywords next to a $ref wherever a pointer reaches it, under default or $defs too; Draft 7 ignores them.
function checkRefs(file, value, pointer = '#') {
    if (typeof value !== 'object' || value === null) return;
    if (Array.isArray(value)) {
        value.forEach((item, index) => checkRefs(file, item, pointer + '/' + index));
        return;
    }
    assert(!Object.hasOwn(value, '$ref') || Object.keys(value).length === 1,
        file + ': $ref must stand alone at ' + pointer + '; combine it with other keywords through allOf');
    for (const [key, child] of Object.entries(value)) {
        checkRefs(file, child, pointer + '/' + key.replaceAll('~', '~0').replaceAll('/', '~1'));
    }
}

// Events carry identifiers only: no schema declares an email address, by its format or by the name of a field. Only a
// command may, as the format of its data field recipient.
function checkNoEmail(file, value, command, pointer = '#') {
    if (typeof value !== 'object' || value === null) return;
    if (Array.isArray(value)) {
        value.forEach((item, index) => checkNoEmail(file, item, command, pointer + '/' + index));
        return;
    }
    const recipient = command && pointer === RECIPIENT && value.format === 'email';
    assert(recipient || !['email', 'idn-email'].includes(value.format), file + ': an email address at ' + pointer + '; events carry identifiers only');
    for (const name of Object.keys(value.properties ?? {})) {
        assert(!/mail/i.test(name), file + ': the field ' + name + ' at ' + pointer + '; events carry identifiers only');
    }
    for (const [key, child] of Object.entries(value)) {
        checkNoEmail(file, child, command, pointer + '/' + key.replaceAll('~', '~0').replaceAll('/', '~1'));
    }
}

// The recipient of a command is an address of a domain reserved for examples (RFC 2606).
function checkRecipientExample(file, { data: { recipient, ...data }, ...example }) {
    assert(recipient === undefined || /^[^\s@]+@example[.](com|net|org)$/.test(recipient),
        file + ': the recipient of an example must be an address at example.com, example.net or example.org');
    checkExampleHasNoEmail(file, { ...example, data });
}

function checkExampleHasNoEmail(file, value) {
    if (typeof value === 'string') {
        assert(!/[^\s@]+@[^\s@]+\.[^\s@]+/.test(value), file + ': an email address in the example; events carry identifiers only');
    } else if (typeof value === 'object' && value !== null) {
        Object.values(value).forEach(child => checkExampleHasNoEmail(file, child));
    }
}

// The envelope leaves the tenant optional: each type requires it, or forbids it for a fact of the cell.
function checkScope(file, schema) {
    const required = (schema.required ?? []).includes('tenant');
    const tenant = schema.properties.tenant;
    assert(required ? tenant !== undefined && tenant !== false : tenant === false,
        file + ': must require the tenant, or forbid it with "tenant": false for a fact of the cell');
}

function checkSchemas(root, current, commands) {
    const ajv = formats(new Ajv({ strict: true, allErrors: true }));
    assert(current.has(envelope), 'Missing envelope schema');
    assert(current.has(deadLetterHeaders), 'Missing dead-letter headers schema');
    for (const [file, schema] of current) {
        assert.equal(schema.$schema, 'http://json-schema.org/draft-07/schema#', file + ': must declare JSON Schema Draft 7');
        checkRefs(file, schema);
        checkNoEmail(file, schema, commands.has(schema.properties?.type?.const));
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
        if (shared.includes(file)) continue;
        const type = schema.properties.type.const;
        assert.match(type, new RegExp(current.get(envelope).properties.type.pattern), file + ': invalid type');
        assert.equal(file, type.split('.')[0] + '/' + type + '.schema.json', file + ': must be named after its type');
        assert.deepEqual(schema.allOf, [{ $ref: '../' + envelope }], file + ': must extend the envelope');
        checkScope(file, schema);
        const example = read(root + '/' + file.replace('.schema.json', '.example.json'));
        assert(validate(example), file + ': invalid example: ' + ajv.errorsText(validate.errors));
        (commands.has(type) ? checkRecipientExample : checkExampleHasNoEmail)(file.replace('.schema.json', '.example.json'), example);
        types.set(type, './' + file);
    }
    assert(types.size > 0, 'No event types found');
    return types;
}

function topics(root) {
    return fs.readFileSync(root + '/topics.csv', 'utf8').trim().split(/\r?\n/).slice(1).map(row => row.split(',')[0]);
}

// The types that only channels marked with x-kind command carry.
function commandTypes(api) {
    const channels = Object.values(api.channels ?? {});
    for (const channel of channels) {
        assert([undefined, COMMAND].includes(channel[KIND]), channel.address + ': ' + KIND + ' must be ' + COMMAND);
    }
    const names = kind => channels.filter(kind).flatMap(channel => Object.values(channel.messages ?? {}).map(message => message.name));
    const events = new Set(names(channel => channel[KIND] !== COMMAND));
    return new Set(names(channel => channel[KIND] === COMMAND).filter(name => !events.has(name)));
}

// A command names people and may carry secrets, so its topic and its dead letters keep a record for a day: Kafka
// deletes closed segments only, and segment.ms bounds how long one stays open.
function checkCommandChannel(root, channel) {
    if (channel[KIND] !== COMMAND) return;
    assert(!channel.address.endsWith('.dlq'), channel.address + ': a dead-letter channel has no ' + KIND);
    const rows = fs.readFileSync(root + '/topics.csv', 'utf8').trim().split(/\r?\n/).slice(1).map(row => row.split(','));
    for (const [topic, , retention, segment, policy] of rows) {
        if (![channel.address, channel.address + '.dlq'].includes(topic)) continue;
        assert(retention > 0 && retention <= DAY, topic + ': a command topic keeps a record for a day at most');
        assert(segment > 0 && segment <= HOUR, topic + ': a command topic closes a segment after an hour at most');
        assert.equal(policy, 'delete', topic + ': a command topic deletes its records');
    }
}

// The dead letters of every topic are the original records with the dlq- headers of one shared message.
function checkDeadLetter(api) {
    const message = api.components?.messages?.deadLetter;
    assert(message, 'Missing the deadLetter message of the components');
    assert.equal(message.name, 'dead-letter', 'deadLetter: name');
    assert.deepEqual(message.headers, { $ref: './' + deadLetterHeaders }, 'deadLetter: headers');
    assert(!Object.hasOwn(message, 'payload'), 'deadLetter: the payload is the original record and has no schema');
    assert.equal(message.bindings?.kafka?.key?.type, 'string', 'deadLetter: key type');
}

async function checkDocument(root, types) {
    const source = root + '/asyncapi.json';
    const api = read(source);
    const { document, diagnostics } = await new Parser().parse(JSON.stringify(api), { source });
    const problems = diagnostics.filter(item => item.severity <= 1);
    assert(document && problems.length === 0, 'Invalid AsyncAPI document: ' + JSON.stringify(problems, null, 2));
    const channels = Object.values(api.channels);
    const addresses = channels.map(channel => channel.address);
    assert.deepEqual([...addresses].sort(), topics(root).sort(), 'AsyncAPI must match topics.csv');
    checkDeadLetter(api);
    const referenced = new Set();
    for (const channel of channels) {
        const messages = Object.values(channel.messages ?? {});
        checkCommandChannel(root, channel);
        if (channel.address.endsWith('.dlq')) {
            assert(addresses.includes(channel.address.slice(0, -'.dlq'.length)), channel.address + ': no topic whose dead letters it holds');
            assert.deepEqual(messages, [{ $ref: deadLetter }], channel.address + ': a dead-letter channel carries only the deadLetter message');
            continue;
        }
        assert(addresses.includes(channel.address + '.dlq'), 'No dead-letter channel for ' + channel.address);
        assert(messages.length > 0, 'No messages on ' + channel.address);
        for (const message of messages) {
            assert.notDeepEqual(message, { $ref: deadLetter }, channel.address + ': only a dead-letter channel carries the deadLetter message');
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
        if (channel.address.endsWith('.dlq')) continue;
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

const SEMVER = /^(0|[1-9][0-9]*)[.](0|[1-9][0-9]*)[.](0|[1-9][0-9]*)$/;
const RULE = 'x-breaking-changes';

function info(directory) {
    const file = directory + '/asyncapi.json';
    return fs.existsSync(file) ? read(file).info ?? {} : undefined;
}

function semver(version) {
    return String(version).match(SEMVER).slice(1).map(Number);
}

function compare(one, other) {
    const [a, b] = [semver(one), semver(other)];
    return a[0] - b[0] || a[1] - b[1] || a[2] - b[2];
}

// Before 1.0.0 a change may break the contracts when it raises the version of the catalog, which states that rule in
// info.x-breaking-changes. A baseline without the statement predates the rule and may be relabelled to 0.x once.
function breaks(root, previous) {
    const current = info(root) ?? {};
    assert.match(String(current.version), SEMVER, 'asyncapi.json: info.version must be MAJOR.MINOR.PATCH');
    assert(typeof current[RULE] === 'string' && current[RULE].trim() !== '', 'asyncapi.json: info.' + RULE + ' must state when the contracts may break');
    const before = info(previous);
    if (before === undefined) return false;
    if (!Object.hasOwn(before, RULE)) return semver(current.version)[0] === 0;
    assert(compare(current.version, before.version) >= 0, 'asyncapi.json: info.version must not go down from ' + before.version);
    return semver(current.version)[0] === 0 && compare(current.version, before.version) > 0;
}

async function check(root, previous) {
    const current = schemas(root);
    const types = checkSchemas(root, current, commandTypes(read(root + '/asyncapi.json')));
    await checkDocument(root, types);
    if (breaks(root, previous)) {
        checkCompatibility(new Map(), current);
        return;
    }
    checkTopics(previous, root);
    checkCompatibility(schemas(previous), current);
}

module.exports = { check };

if (require.main === module) {
    check('/contracts', '/baseline').then(
        () => console.log(breaks('/contracts', '/baseline')
            ? 'Validated envelope, examples and AsyncAPI; the catalog version ' + info('/contracts').version + ' allows breaking changes.'
            : 'Validated envelope, examples, AsyncAPI, topic catalog, topics and schema compatibility.'),
        error => {
            console.error(error);
            process.exitCode = 1;
        },
    );
}
