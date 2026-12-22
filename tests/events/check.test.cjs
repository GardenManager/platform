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
const deadLetter = { $ref: '#/components/messages/deadLetter' };

// Adds the topic audit.extra.v1, which carries audit.sample.recorded.v2, and its dead letters unless asked otherwise.
function addTopic(directory, { deadLetters = true } = {}) {
    addVersion(directory);
    appendTopic(directory, 'audit.extra.v1,3,604800000,604800000,delete');
    if (deadLetters) appendTopic(directory, 'audit.extra.v1.dlq,3,1209600000,604800000,delete');
    edit(directory, 'asyncapi.json', api => {
        const extra = structuredClone(message(api));
        extra.name = 'audit.sample.recorded.v2';
        extra.payload.schema.$ref = './' + sample.replace('.v1', '.v2') + '.schema.json';
        api.channels.extra = { address: 'audit.extra.v1', messages: { sample: extra } };
        if (deadLetters) api.channels.extraDeadLetters = { address: 'audit.extra.v1.dlq', messages: { deadLetter } };
    });
}

test('the contracts pass against themselves and against a revision without contracts', async () => {
    await check(copy(), copy());
    await check(copy(), fs.mkdtempSync(path.join(os.tmpdir(), 'baseline-')));
});

test('a new topic with its dead letters, a new retention and a renamed channel key pass', async () => {
    const current = copy();
    addTopic(current);
    const csv = path.join(current, 'topics.csv');
    fs.writeFileSync(csv, fs.readFileSync(csv, 'utf8').replace('audit.events.v1,3,604800000,', 'audit.events.v1,3,86400000,'));
    edit(current, 'asyncapi.json', api => {
        api.channels = { auditEvents: api.channels.audit, ...api.channels };
        delete api.channels.audit;
    });
    await check(current, copy());
});

test('a description of the dead-letter headers may change', async () => {
    const current = copy();
    edit(current, 'dead-letter.headers.schema.json', schema => {
        schema.properties['dlq-reason'].description = 'Why the consumer refused the record.';
    });
    await check(current, copy());
});

const setVersion = (directory, version) => edit(directory, 'asyncapi.json', api => {
    api.info.version = version;
});

// The catalog version of the directory with its minor number raised.
function raisedVersion(directory) {
    const [major, minor] = read(path.join(directory, 'asyncapi.json')).info.version.split('.').map(Number);
    return `${major}.${minor + 1}.0`;
}

// Removes audit.events.v1 with its dead letters, moves its events to identity.events.v1 and makes the actor of every
// event optional.
function breakContracts(directory) {
    const csv = path.join(directory, 'topics.csv');
    fs.writeFileSync(csv, fs.readFileSync(csv, 'utf8').replace(/^audit\.events\.v1(\.dlq)?,.*\n/gm, ''));
    edit(directory, 'asyncapi.json', api => {
        Object.assign(api.channels.identity.messages, api.channels.audit.messages);
        delete api.channels.audit;
        delete api.channels.auditDeadLetters;
    });
    edit(directory, 'envelope.schema.json', schema => {
        schema.required = schema.required.filter(attribute => attribute !== 'actor');
    });
}

test('before 1.0.0 a breaking change passes when it raises the catalog version', async () => {
    const current = copy();
    breakContracts(current);
    setVersion(current, raisedVersion(current));
    await check(current, copy());
});

test('from 1.0.0 a breaking change fails also with a new catalog version', async () => {
    const current = copy();
    breakContracts(current);
    setVersion(current, '1.0.0');
    await assert.rejects(check(current, copy()), /Removed topic: audit.events.v1/);
});

test('a breaking change fails without a new catalog version', async () => {
    const current = copy();
    breakContracts(current);
    await assert.rejects(check(current, copy()), /Removed topic: audit.events.v1/);
});

test('a breaking change passes when it raises the version by its numbers, not by its text', async () => {
    const baseline = copy();
    setVersion(baseline, '0.9.0');
    const current = copy();
    breakContracts(current);
    setVersion(current, '0.10.0');
    await check(current, baseline);
});

test('the catalog version never goes down, also within 0.x', async () => {
    for (const [from, to] of [['1.0.0', '0.9.0'], ['0.3.0', '0.2.0'], ['0.10.0', '0.9.0']]) {
        const baseline = copy();
        setVersion(baseline, from);
        const current = copy();
        breakContracts(current);
        setVersion(current, to);
        await assert.rejects(check(current, baseline), new RegExp('info.version must not go down from ' + from.replaceAll('.', '[.]')));
    }
});

test('a catalog from before the versioning rule may be relabelled to 0.x with a breaking change once', async () => {
    const baseline = copy();
    edit(baseline, 'asyncapi.json', api => {
        api.info.version = '1.0.0';
        delete api.info['x-breaking-changes'];
    });
    const current = copy();
    breakContracts(current);
    await check(current, baseline);
});

const email = 'notification/notification.invitation-email.send.v1';
const setTopic = (directory, topic, settings) => {
    const csv = path.join(directory, 'topics.csv');
    fs.writeFileSync(csv, fs.readFileSync(csv, 'utf8').replace(new RegExp('^' + topic.replaceAll('.', '[.]') + ',.*$', 'm'), topic + ',3,' + settings));
};

const failures = {
    'a recipient on a channel of events': [/an email address at #\/properties\/data\/properties\/recipient; events carry identifiers only/, current => edit(current, 'asyncapi.json', api => {
        delete api.channels.sendEmail['x-kind'];
    })],
    'a recipient of a type that a channel of events carries too': [/an email address at #\/properties\/data\/properties\/recipient; events carry identifiers only/, current => edit(current, 'asyncapi.json', api => {
        api.channels.identity.messages.invitation = structuredClone(api.channels.sendEmail.messages.invitation);
    })],
    'an email address in another field of a command': [/an email address at #\/properties\/data\/properties\/inviterName; events carry identifiers only/, current => edit(current, email + '.schema.json', schema => {
        schema.properties.data.properties.inviterName.format = 'email';
    })],
    'a field of a command named after an email address': [/the field inviterEmail at #\/properties\/data; events carry identifiers only/, current => edit(current, email + '.schema.json', schema => {
        schema.properties.data.properties.inviterEmail = { type: 'string' };
    })],
    'a recipient at a real domain in an example': [/the recipient of an example must be an address at example.com/, current => edit(current, email + '.example.json', example => {
        example.data.recipient = 'invitee@garden.test';
    })],
    'an email address in another field of the example of a command': [/an email address in the example/, current => edit(current, email + '.example.json', example => {
        example.data.inviterName = 'alex@example.com';
    })],
    'a channel of another kind': [/notification.send-email.v1: x-kind must be command/, current => edit(current, 'asyncapi.json', api => {
        api.channels.sendEmail['x-kind'] = 'query';
    })],
    'a command topic that keeps a record for longer than a day': [/notification.send-email.v1: a command topic keeps a record for a day at most/, current => setTopic(current, 'notification.send-email.v1', '86400001,3600000,delete')],
    'dead letters of commands kept for longer than a day': [/notification.send-email.v1.dlq: a command topic keeps a record for a day at most/, current => setTopic(current, 'notification.send-email.v1.dlq', '1209600000,3600000,delete')],
    'a command topic without a limit of its retention': [/keeps a record for a day at most/, current => setTopic(current, 'notification.send-email.v1', '-1,3600000,delete')],
    'a command topic whose segments stay open': [/notification.send-email.v1.dlq: a command topic closes a segment after an hour at most/, current => setTopic(current, 'notification.send-email.v1.dlq', '86400000,604800000,delete')],
    'a compacted command topic': [/notification.send-email.v1: a command topic deletes its records/, current => setTopic(current, 'notification.send-email.v1', '86400000,3600000,compact')],
    'a catalog version that is no MAJOR.MINOR.PATCH': [/info.version must be MAJOR.MINOR.PATCH/, current => setVersion(current, '0.2')],
    'a catalog without its versioning rule': [/info.x-breaking-changes must state when the contracts may break/, current => edit(current, 'asyncapi.json', api => {
        delete api.info['x-breaking-changes'];
    })],
    'a field of an email address': [/the field ownerEmail at #\/properties\/data; events carry identifiers only/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.properties.ownerEmail = { type: 'string' };
    })],
    'an email address by its format': [/an email address at #\/properties\/data\/properties\/details\/properties\/reason; events carry identifiers only/, current => edit(current, sample + '.schema.json', schema => {
        schema.properties.data.properties.details.properties.reason.format = 'idn-email';
    })],
    'an email address in an example': [/an email address in the example/, current => edit(current, sample + '.example.json', example => {
        example.data.details = { reason: 'Sent to alice@example.com' };
    })],
    'a type that neither requires nor forbids the tenant': [/must require the tenant, or forbid it/, current => edit(current, sample + '.schema.json', schema => {
        delete schema.required;
    })],
    'a fact of the cell with a required tenant': [/must require the tenant, or forbid it/, current => edit(current, 'identity/identity.organization.created.v1.schema.json', schema => {
        schema.required = ['tenant'];
    })],
    'a fact of the cell with a tenant in its example': [/invalid example/, current => edit(current, 'identity/identity.organization.created.v1.example.json', example => {
        example.tenant = '01KCF2A7Q1C5W8H2J4K6M8P0QS';
    })],
    'an event of a tenant without one in its example': [/invalid example/, current => edit(current, 'identity/identity.tenant.created.v1.example.json', example => {
        delete example.tenant;
    })],
    'a missing envelope': [/Missing envelope schema/, current => fs.rmSync(path.join(current, 'envelope.schema.json'))],
    'missing dead-letter headers': [/Missing dead-letter headers schema/, current => fs.rmSync(path.join(current, 'dead-letter.headers.schema.json'))],
    'changed dead-letter headers': [/dead-letter.headers.schema.json: only descriptions/, current => edit(current, 'dead-letter.headers.schema.json', schema => {
        schema.required = schema.required.filter(header => header !== 'dlq-group');
    })],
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
    'no event type': [/No event types found/, current => {
        fs.rmSync(path.join(current, 'audit'), { recursive: true });
        fs.rmSync(path.join(current, 'identity'), { recursive: true });
        fs.rmSync(path.join(current, 'notification'), { recursive: true });
    }],
    'an invalid AsyncAPI document': [/Invalid AsyncAPI document/, current => edit(current, 'asyncapi.json', api => {
        delete api.info.title;
    })],
    'a topic without a channel': [/AsyncAPI must match topics.csv/, current => appendTopic(current, 'audit.other.v1.dlq,3,1209600000,604800000,delete')],
    'a channel without messages': [/No messages on audit.events.v1/, current => edit(current, 'asyncapi.json', api => {
        delete api.channels.audit.messages;
    })],
    'a topic without dead letters': [/No dead-letter channel for audit.extra.v1/, current => addTopic(current, { deadLetters: false })],
    'dead letters of no topic': [/audit.other.v1.dlq: no topic whose dead letters it holds/, current => {
        appendTopic(current, 'audit.other.v1.dlq,3,1209600000,604800000,delete');
        edit(current, 'asyncapi.json', api => {
            api.channels.other = { address: 'audit.other.v1.dlq', messages: { deadLetter } };
        });
    }],
    'a dead-letter channel without the deadLetter message': [/audit.events.v1.dlq: a dead-letter channel carries only the deadLetter message/, current => edit(current, 'asyncapi.json', api => {
        delete api.channels.auditDeadLetters.messages;
    })],
    'an event on a dead-letter channel': [/audit.events.v1.dlq: a dead-letter channel carries only the deadLetter message/, current => edit(current, 'asyncapi.json', api => {
        api.channels.auditDeadLetters.messages.sample = structuredClone(message(api));
    })],
    'the deadLetter message on an event channel': [/audit.events.v1: only a dead-letter channel carries the deadLetter message/, current => edit(current, 'asyncapi.json', api => {
        api.channels.audit.messages.deadLetter = deadLetter;
    })],
    'a missing deadLetter message': [/Missing the deadLetter message of the components/, current => edit(current, 'asyncapi.json', api => {
        delete api.components;
        delete api.channels.auditDeadLetters.messages;
        delete api.channels.identityDeadLetters.messages;
        delete api.channels.sendEmailDeadLetters.messages;
    })],
    'a deadLetter message of another name': [/deadLetter: name/, current => edit(current, 'asyncapi.json', api => {
        api.components.messages.deadLetter.name = 'audit.sample.failed.v1';
    })],
    'a deadLetter message with other headers': [/deadLetter: headers/, current => edit(current, 'asyncapi.json', api => {
        api.components.messages.deadLetter.headers = { type: 'object' };
    })],
    'a deadLetter message with a payload schema': [/deadLetter: the payload is the original record/, current => edit(current, 'asyncapi.json', api => {
        api.components.messages.deadLetter.payload = { type: 'string' };
    })],
    'a deadLetter message with a key that is not a string': [/deadLetter: key type/, current => edit(current, 'asyncapi.json', api => {
        api.components.messages.deadLetter.bindings.kafka.key = { type: 'integer' };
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
    'a removed dead-letter topic': [/No dead-letter channel for audit.events.v1/, current => {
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
        appendTopic(current, 'audit.records.v1,3,604800000,604800000,delete');
        appendTopic(current, 'audit.records.v1.dlq,3,1209600000,604800000,delete');
        edit(current, 'asyncapi.json', api => {
            const moved = structuredClone(message(api));
            message(api).name = 'audit.sample.recorded.v2';
            message(api).payload.schema.$ref = './' + sample.replace('.v1', '.v2') + '.schema.json';
            api.channels.records = { address: 'audit.records.v1', messages: { sample: moved } };
            api.channels.recordsDeadLetters = { address: 'audit.records.v1.dlq', messages: { deadLetter } };
        });
    }],
};

test('rejects a removed baseline topic', async () => {
    const baseline = copy();
    addTopic(baseline);
    await assert.rejects(check(copy(), baseline), /Removed topic: audit.extra.v1/);
});

for (const [name, [error, change]] of Object.entries(failures)) {
    test('rejects ' + name, async () => {
        const current = copy();
        change(current);
        await assert.rejects(check(current, copy()), error);
    });
}
