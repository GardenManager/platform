// The load of `make test-isolation`: alice in her tenant and bob in his hit the isolation probe of identity at once,
// on the workers of isolation-direct, connected to PostgreSQL, and of isolation-pooled, connected through PgBouncer in
// transaction mode. Every answer has to show the tenant of its own URL and nothing of the other tenant, a request of a
// tenant-less route only the memberships of its own user, their tenants and the tenant of the organization its user
// administers, and a few requests die mid-transaction after writing. The thresholds fail the run on the first wrong
// answer, and when the workers or the server connections did not switch between the tenants often enough to prove
// anything.
//
// /handover/run.json holds the tenants, their access tokens and principals, which check-isolation.php writes.
// ITERATIONS sets the requests per target, 2000 by default.

import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';

const run = JSON.parse(open('/handover/run.json'));
const TARGETS = { direct: 'http://isolation-direct:8080', pooled: 'http://isolation-pooled:8080' };
const ITERATIONS = parseInt(__ENV.ITERATIONS || '2000', 10);
const DEATHS = ['exception', 'statement-timeout', 'connection-lost', 'timeout', 'exit'];
const DEATH_RATE = 0.03;
const TENANT_LESS_RATE = 0.1;
// Each worker and each server connection has to change hands between the tenants at least this often per target.
const SWITCHES = Math.max(1, Math.floor(ITERATIONS / 20));

const workerSwitches = new Counter('worker_switches');
const backendSwitches = new Counter('backend_switches');
const backendClientSwitches = new Counter('backend_client_switches');
const deaths = new Counter('deaths');

const scenario = (target) => ({
    executor: 'shared-iterations',
    vus: 8,
    iterations: ITERATIONS,
    maxDuration: '4m',
    exec: target,
    tags: { target },
});

const thresholds = {
    checks: [{ threshold: 'rate==1', abortOnFail: true, delayAbortEval: '1s' }],
};
for (const target of Object.keys(TARGETS)) {
    thresholds[`checks{target:${target}}`] = ['rate==1'];
    thresholds[`worker_switches{target:${target}}`] = [`count>=${SWITCHES}`];
    thresholds[`backend_switches{target:${target}}`] = [`count>=${SWITCHES}`];
    for (const how of DEATHS) {
        thresholds[`deaths{target:${target},how:${how}}`] = ['count>=1'];
    }
}
// Only a pooler hands a server connection from one worker to another.
thresholds['backend_client_switches{target:pooled}'] = [`count>=${SWITCHES}`];

export const options = {
    scenarios: { direct: scenario('direct'), pooled: scenario('pooled') },
    thresholds,
    summaryTrendStats: ['med', 'p(95)', 'max'],
};

const canonical = (value) =>
    value && typeof value === 'object' && !Array.isArray(value)
        ? Object.keys(value).sort().map((key) => [key, canonical(value[key])])
        : value;
// The checks of a status; every other check looks into a 200 answer and is a check of the isolation.
const STATUS_CHECKS = ['a dying request never commits a success', 'the tenant-less request succeeds', 'the request succeeds'];

const same = (actual, expected) => JSON.stringify(canonical(actual)) === JSON.stringify(canonical(expected));
const list = (value) => (Array.isArray(value) ? value : []);
// Every visible membership is one of the own user, in the tenants `tenants` allows, and the own one is among them.
const ownMemberships = (answer, own, tenants) =>
    list(answer.memberships).every((membership) => membership.user === own.principal && tenants(membership.tenant)) &&
    list(answer.memberships).some((membership) => membership.tenant === own.id);

function parse(response) {
    try {
        return JSON.parse(response.body);
    } catch (error) {
        return {};
    }
}

function hit(target) {
    const index = Math.random() < 0.5 ? 0 : 1;
    const own = run.tenants[index];
    const other = run.tenants[1 - index];
    const base = `${TARGETS[target]}/v1/tenants/${own.id}/isolation-probe`;
    const params = { headers: { Authorization: `Bearer ${own.token}` }, tags: { target, user: own.user } };
    const tags = { target };
    const roll = Math.random();

    if (roll < DEATH_RATE) {
        const how = DEATHS[Math.floor(Math.random() * DEATHS.length)];
        const response = http.post(`${base}/die?how=${how}`, null, { ...params, tags: { ...params.tags, how } });
        // exit() ends the worker after the headers of an empty 200; its write is rolled back all the same.
        check(response, { 'a dying request never commits a success': (r) => r.status >= 500 || (how === 'exit' && r.body === '') }, tags);
        deaths.add(1, { target, how });

        return;
    }

    if (roll < DEATH_RATE + TENANT_LESS_RATE) {
        const response = http.get(`${TARGETS[target]}/v1/isolation-probe`, { ...params, tags: { ...params.tags, method: 'tenant-less' } });
        if (!check(response, { 'the tenant-less request succeeds': (r) => r.status === 200 }, tags)) {
            return;
        }
        const answer = parse(response);
        check(response, {
            'a tenant-less request has no tenant': () => answer.tenant === null,
            'app.tenant_id is empty outside a tenant': () => answer.setting === '',
            'app.principal_id is the user of the token outside a tenant': () => answer.principalSetting === own.principal,
            'outside a tenant only the memberships of the own user are visible': () => ownMemberships(answer, own, () => true),
            'outside a tenant the own tenant is visible and the other is not': () =>
                list(answer.visible).includes(own.id) && !list(answer.visible).includes(other.id),
            'outside a tenant the tenant the own user administers is visible and that of the other is not': () =>
                list(answer.visible).includes(own.administered) && !list(answer.visible).includes(other.administered),
            'the entity manager holds nothing outside a tenant': () => same(answer.identityMap, {}),
            'the principal of a tenant-less request is the user of the token': () => answer.principal === own.principal,
        }, tags);

        return;
    }

    const method = roll < (1 + DEATH_RATE + TENANT_LESS_RATE) / 2 ? 'GET' : 'POST';
    const response = http.request(method, `${base}?other=${other.id}`, null, { ...params, tags: { ...params.tags, method } });
    if (!check(response, { 'the request succeeds': (r) => r.status === 200 }, tags)) {
        return;
    }
    const answer = parse(response);
    const checks = {
        'the context holds the tenant of the URL': () => answer.tenant === own.id,
        'app.tenant_id is the tenant of the request': () => answer.setting === own.id,
        'only the own tenant row is visible': () => same(answer.visible, [own.id]),
        'app.principal_id is the user of the token inside a tenant': () => answer.principalSetting === own.principal,
        'only the memberships of the own tenant are visible': () => ownMemberships(answer, own, (tenant) => tenant === own.id),
        'the entity manager holds only the entities of the request': () =>
            same(answer.identityMap, { Tenant: [own.id], Organization: [own.organization] }),
        'the other tenant is not found by its identifier': () => answer.otherFound === false,
        'the principal is the user of the token': () => answer.principal === own.principal,
        // DBAL's default for pdo_pgsql: no named statement, which the pooler would have to keep for the session.
        'the session holds no named prepared statement': () => answer.preparedStatements === 0,
        'the own row holds only what the own requests committed': () =>
            typeof answer.ownName === 'string' && new RegExp(`^${own.id} (initial|[0-9a-f]{16} \\d+)$`).test(answer.ownName),
    };
    if (method === 'POST') {
        Object.assign(checks, {
            'the own row is updated': () => answer.ownUpdated === 1,
            'the row of the other tenant is not updated': () => answer.otherUpdated === 0,
            'a row of the other tenant is refused by its policy': () => answer.otherInserted === '42501',
        });
    }
    check(response, checks, tags);

    if (answer.workerPrevious && answer.workerPrevious !== own.id) {
        workerSwitches.add(1, tags);
    }
    if (answer.backendPrevious && answer.backendPrevious !== own.id) {
        backendSwitches.add(1, tags);
    }
    if (answer.backendPreviousWorker && answer.backendPreviousWorker !== answer.worker) {
        backendClientSwitches.add(1, tags);
    }
}

// Writes the verdict for check-isolation.sh: a mutant has to fail a check of the isolation, not only a status.
export function handleSummary(data) {
    const lines = [];
    for (const item of data.root_group.checks) {
        lines.push(`${item.fails === 0 ? 'ok  ' : 'FAIL'} ${item.name}: ${item.passes} passed, ${item.fails} failed`);
    }
    for (const [name, metric] of Object.entries(data.metrics)) {
        for (const [expression, threshold] of Object.entries(metric.thresholds || {})) {
            lines.push(`${threshold.ok ? 'ok  ' : 'FAIL'} ${name} ${expression}: ${JSON.stringify(metric.values)}`);
        }
    }
    const failed = data.root_group.checks.filter((item) => item.fails > 0).map((item) => item.name);
    let verdict = 'checks passed';
    if (failed.some((name) => !STATUS_CHECKS.includes(name))) {
        verdict = 'isolation checks failed';
    } else if (failed.length > 0) {
        verdict = 'status checks failed';
    }

    return { stdout: `${lines.join('\n')}\n`, '/handover/verdict': verdict };
}

export function direct() {
    hit('direct');
}

export function pooled() {
    hit('pooled');
}
