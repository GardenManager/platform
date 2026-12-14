const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { check } = require('./check.cjs');

// Each case changes a copy of the mounted contracts and compares it with an unchanged copy as the baseline.
const contracts = '/contracts';
const sample = 'audit/audit.sample.recorded.v1';
const read = file => JSON.parse(fs.readFileSync(file, 'utf8'));
const write = (file, json) => fs.writeFileSync(file, JSON.stringify(json, null, 4) + '\n');

function copy() {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'contracts-'));
    fs.cpSync(contracts, directory, { recursive: true });
    return directory;
}

function edit(directory, file, change) {
    const json = read(path.join(directory, file));
    change(json);
    write(path.join(directory, file), json);
}

function appendTopic(directory, line) {
    fs.appendFileSync(path.join(directory, 'topics.csv'), line + '\n');
}

// Adds audit.sample.recorded.v2 as a copy of v1.
function addVersion(directory) {
    for (const kind of ['schema', 'example']) {
        const json = read(path.join(directory, sample + '.' + kind + '.json'));
        if (kind === 'schema') json.properties.type.const = 'audit.sample.recorded.v2';
        else json.type = 'audit.sample.recorded.v2';
        write(path.join(directory, sample.replace('.v1', '.v2') + '.' + kind + '.json'), json);
    }
}

const message = api => api.channels.audit.messages.sample;

test('the contracts pass against themselves and against a revision without contracts', async () => {
    await check(copy(), copy());
    await check(copy(), fs.mkdtempSync(path.join(os.tmpdir(), 'baseline-')));
});

test('a new topic, a new retention and a renamed channel key pass', async () => {
    const current = copy();
    appendTopic(current, 'audit.extra.v1.dlq,3,1209600000,delete');
    const csv = path.join(current, 'topics.csv');
    fs.writeFileSync(csv, fs.readFileSync(csv, 'utf8').replace('audit.events.v1,3,604800000,', 'audit.events.v1,3,86400000,'));
    edit(current, 'asyncapi.json', api => {
        api.channels = { auditEvents: api.channels.audit, ...api.channels, extra: { address: 'audit.extra.v1.dlq' } };
        delete api.channels.audit;
    });
    await check(current, copy());
});

const failures = {
    'a missing envelope': [/Missing envelope schema/, current => fs.rmSync(path.join(current, 'envelope.schema.json'))],
    'another JSON Schema draft': [/must declare JSON Schema Draft 7/, current => edit(current, sample + '.schema.json', schema => {
        schema.$schema = 'http://json-schema.org/draft-04/schema#';
    })],
    'an annotation next to a $ref': [/\$ref must stand alone at #\/properties\/id/, current => edit(current, 'envelope.schema.json', schema => {
        schema.properties.id.description = 'Event id';
    })],
    'an enum next to a $ref': [/\$ref must stand alone at #\/properties\/data\/properties\/resourceId/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.properties.resourceId = {
            $ref: '../envelope.schema.json#/definitions/ulid',
            enum: ['01KCD8MRCYXGF8QNBN98VT13HQ'],
        };
    })],
    'an enum next to a $ref under $defs': [/\$ref must stand alone at #\/\$defs\/knownResource/, current => edit(current, sample + '.schema.json', schema => {
        schema.$defs = {
            knownResource: { $ref: '../envelope.schema.json#/definitions/ulid', enum: ['01KCD8MRCYXGF8QNBN98VT13HQ'] },
        };
        schema.properties.data.properties.resourceId = { $ref: '#/$defs/knownResource' };
    })],
    'an enum next to a $ref reached through an annotation': [/\$ref must stand alone at #\/properties\/data\/default\/knownResource/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.default = {
            knownResource: { $ref: '../envelope.schema.json#/definitions/ulid', enum: ['01KCD8MRCYXGF8QNBN98VT13HQ'] },
        };
        schema.properties.data.properties.resourceId = { $ref: '#/properties/data/default/knownResource' };
    })],
    'a schema the meta-schema rejects': [/cannot compile/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.properties.resourceId.type = 'text';
    })],
    'an unknown keyword': [/cannot compile: strict mode: unknown keyword/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.properties.resourceId.maxLenght = 26;
    })],
    'an unresolvable reference': [/cannot compile/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.properties.resourceId = { $ref: '../envelope.schema.json#/definitions/missing' };
    })],
    'a type without a version': [/invalid type/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.type.const = 'audit.sample.recorded';
    })],
    'a file not named after its type': [/must be named after its type/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.type.const = 'audit.sample.noted.v1';
    })],
    'a schema without the envelope': [/must extend the envelope/, current => edit(current, sample + '.schema.json', schema => {
        delete schema.allOf;
    })],
    'an invalid example': [/invalid example/, current => edit(current, sample + '.example.json', example => {
        example.data.resourceId = 'not-a-ulid';
    })],
    'a missing example': [/ENOENT/, current => fs.rmSync(path.join(current, sample + '.example.json'))],
    'no event type': [/No event types found/, current => fs.rmSync(path.join(current, 'audit'), { recursive: true })],
    'an invalid AsyncAPI document': [/Invalid AsyncAPI document/, current => edit(current, 'asyncapi.json', api => {
        delete api.info.title;
    })],
    'a topic without a channel': [/AsyncAPI must match topics.csv/, current => appendTopic(current, 'audit.other.v1.dlq,3,1209600000,delete')],
    'a channel without messages': [/No messages on audit.events.v1/, current => edit(current, 'asyncapi.json', api => {
        delete api.channels.audit.messages;
    })],
    'a message of an unknown type': [/Unknown event: audit.sample.noted.v1/, current => edit(current, 'asyncapi.json', api => {
        message(api).name = 'audit.sample.noted.v1';
    })],
    'another schema format': [/schema format/, current => edit(current, 'asyncapi.json', api => {
        message(api).payload.schemaFormat = 'application/schema+json;version=draft-04';
    })],
    'a payload that is not the reference of its schema': [/payload/, current => edit(current, 'asyncapi.json', api => {
        message(api).payload.schema = { $ref: './audit/../' + sample + '.schema.json' };
    })],
    'a key that is not a string': [/key type/, current => edit(current, 'asyncapi.json', api => {
        message(api).bindings.kafka.key = { type: 'integer' };
    })],
    'a key that is not a UUID': [/key format/, current => edit(current, 'asyncapi.json', api => {
        message(api).bindings.kafka.key.format = 'uri';
    })],
    'a schema without a message': [/AsyncAPI must reference every event schema/, addVersion],
    'a removed baseline topic': [/Removed topic: audit.events.v1.dlq/, current => {
        const csv = path.join(current, 'topics.csv');
        fs.writeFileSync(csv, fs.readFileSync(csv, 'utf8').replace(/^audit\.events\.v1\.dlq,.*\n/m, ''));
        edit(current, 'asyncapi.json', api => {
            delete api.channels.auditDeadLetters;
        });
    }],
    'a topic renamed with its dead letters in both files': [/Removed topic: audit.events.v1/, current => {
        const csv = path.join(current, 'topics.csv');
        fs.writeFileSync(csv, fs.readFileSync(csv, 'utf8').replaceAll('audit.events.v1', 'audit.records.v1'));
        edit(current, 'asyncapi.json', api => {
            api.channels.audit.address = 'audit.records.v1';
            api.channels.auditDeadLetters.address = 'audit.records.v1.dlq';
        });
    }],
    'an event version moved to another topic': [/audit.sample.recorded.v1 left audit.events.v1/, current => {
        addVersion(current);
        appendTopic(current, 'audit.records.v1,3,604800000,delete');
        edit(current, 'asyncapi.json', api => {
            const moved = structuredClone(message(api));
            message(api).name = 'audit.sample.recorded.v2';
            message(api).payload.schema.$ref = './' + sample.replace('.v1', '.v2') + '.schema.json';
            api.channels.records = { address: 'audit.records.v1', messages: { sample: moved } };
        });
    }],
};

for (const [name, [error, change]] of Object.entries(failures)) {
    test('rejects ' + name, async () => {
        const current = copy();
        change(current);
        await assert.rejects(check(current, copy()), error);
    });
}
