// Consultation du catalogue : débit maximal et latence, à nombre de visiteurs constant.
import http from 'k6/http';
import { check } from 'k6';

const BASE = __ENV.BASE_URL;

export const options = {
  scenarios: {
    browse: { executor: 'constant-vus', vus: Number(__ENV.VUS || 100), duration: __ENV.DURATION || '20s' },
  },
  summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max'],
};

export default function () {
  for (const path of ['/', '/evenements/vente-flash']) {
    check(http.get(`${BASE}${path}`, { tags: { name: path } }), { 200: (r) => r.status === 200 });
  }
}

export function handleSummary({ metrics: m }) {
  const d = m.http_req_duration.values;
  const line = {
    requetes_par_s: Math.round(m.http_reqs.values.rate),
    mediane_ms: +d.med.toFixed(1),
    p95_ms: +d['p(95)'].toFixed(1),
    p99_ms: +d['p(99)'].toFixed(1),
    erreurs_pct: +(m.http_req_failed.values.rate * 100).toFixed(2),
  };
  return { stdout: JSON.stringify(line) + '\n' };
}
