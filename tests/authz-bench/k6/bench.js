// One variant of `make bench-authz`: VUS virtual users send ITERATIONS requests to the worker, each naming the variant
// by QUERY and a random one of the KEYS checks of run.json. The worker measures its call of OpenFGA and reports it in
// Server-Timing; the request time includes FrankenPHP. Writes /handover/<VARIANT>.json.

import http from 'k6/http';
import { sleep } from 'k6';
import { Rate, Trend } from 'k6/metrics';

const VARIANT = __ENV.VARIANT;
const QUERY = __ENV.QUERY;
const ITERATIONS = parseInt(__ENV.ITERATIONS || '3000', 10);
const VUS = parseInt(__ENV.VUS || '4', 10);
const KEYS = parseInt(__ENV.KEYS || '200', 10);
const WARMUP = parseInt(__ENV.WARMUP || '400', 10);
const URL = 'http://bench-worker:8080/';

const call = new Trend('openfga_call', true);
const request = new Trend('request', true);
const failed = new Rate('failed');

export const options = {
    scenarios: { measure: { executor: 'shared-iterations', vus: VUS, iterations: ITERATIONS, maxDuration: '10m' } },
    thresholds: { failed: ['rate==0'] },
    summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max', 'count'],
};

export function setup() {
    for (let attempt = 0; attempt < 300; attempt++) {
        if (http.get(`${URL}?${QUERY}&key=0`).status === 200) {
            break;
        }
        sleep(0.1);
    }
    for (let index = 0; index < WARMUP; index++) {
        http.get(`${URL}?${QUERY}&key=${index % KEYS}`);
    }
}

export default function () {
    const response = http.get(`${URL}?${QUERY}&key=${Math.floor(Math.random() * KEYS)}`);
    const ok = response.status === 200 && response.json('ok') === true;
    failed.add(!ok);
    const timing = /fga;dur=([0-9.]+)/.exec(response.headers['Server-Timing'] || '');
    if (ok && timing) {
        call.add(parseFloat(timing[1]));
        request.add(response.timings.duration);
    }
}

const stats = (values) => ({ p50: values.med, p95: values['p(95)'], p99: values['p(99)'], max: values.max, count: values.count });

export function handleSummary(data) {
    const result = {
        variant: VARIANT,
        query: QUERY,
        iterations: ITERATIONS,
        vus: VUS,
        failed: data.metrics.failed.values.rate,
        call: stats(data.metrics.openfga_call.values),
        request: stats(data.metrics.request.values),
    };
    const ms = (value) => (value === undefined ? '-' : value.toFixed(2));

    return {
        [`/handover/${VARIANT}.json`]: JSON.stringify(result),
        stdout: `${VARIANT}: call p50 ${ms(result.call.p50)} p95 ${ms(result.call.p95)} p99 ${ms(result.call.p99)} ms, failed ${(result.failed * 100).toFixed(2)} %\n`,
    };
}
