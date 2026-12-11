// Ouverture d'une vente flash : chaque utilisateur virtuel est UN acheteur qui suit tout le parcours.
// page événement -> file d'attente -> réservation -> paiement -> commande payée
import http from 'k6/http';
import { sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';

const BASE = __ENV.BASE_URL;
const EVENT = `${BASE}/evenements/vente-flash`;
const VISITORS = Number(__ENV.VISITORS || 5000);
const ARRIVAL = Number(__ENV.ARRIVAL || 10); // secondes : tout le monde arrive dans cette fenêtre

const paid = new Counter('acheteurs_servis');
const refused = new Counter('acheteurs_complet');
const serverErrors = new Counter('erreurs_5xx_ou_reseau');
const unexpected = new Counter('reponses_inattendues');
const checkout = new Trend('commande_ms', true);

export const options = {
  scenarios: {
    vente: { executor: 'per-vu-iterations', vus: VISITORS, iterations: 1, maxDuration: '8m' },
  },
  discardResponseBodies: true,
  setupTimeout: '2m',
  summaryTrendStats: ['med', 'p(95)', 'p(99)', 'max'],
};

function watch(r) {
  if (r.status === 0 || r.status >= 500) serverErrors.add(1);
  return r;
}

export default function () {
  const ip = `203.${(__VU >> 16) & 255}.${(__VU >> 8) & 255}.${__VU & 255}`;
  const headers = { 'X-Forwarded-For': ip, Origin: BASE };
  const get = (url, params = {}) => watch(http.get(url, { headers, ...params }));

  sleep(Math.random() * ARRIVAL);
  get(EVENT, { tags: { name: 'evenement' } });
  let page = get(`${EVENT}/file-attente`, { tags: { name: 'file' } });

  while (!page.url.endsWith('/reserver')) {
    const r = get(`${EVENT}/file-attente/etat`, { responseType: 'text', tags: { name: 'etat' } });
    if (r.status !== 200) { sleep(2); continue; }
    const s = r.json();
    if (s.state === 'sold_out') { refused.add(1); return; }
    if (s.state === 'waiting') { sleep(s.retry_after * (0.8 + Math.random() * 0.4)); continue; }
    page = get(`${EVENT}/file-attente`, { tags: { name: 'file' } });
  }

  sleep(1 + Math.random() * 2); // l'acheteur remplit le formulaire
  const order = watch(http.post(`${EVENT}/reserver`, {
    'form[qty_1]': String(1 + Math.floor(Math.random() * 4)),
    'form[email]': `acheteur${__VU}@bench.test`,
    'form[_token]': 'csrf-token',
  }, { headers, redirects: 0, tags: { name: 'commande' } }));
  checkout.add(order.timings.duration);

  const location = order.headers.Location || '';
  if (order.status === 422 || location.endsWith('/file-attente')) { refused.add(1); return; }
  if (!location.includes('/paiement-simule/')) { unexpected.add(1, { status: String(order.status) }); return; }

  const payUrl = location.startsWith('http') ? location : BASE + location;
  get(payUrl, { tags: { name: 'page_paiement' } });
  const done = watch(http.post(payUrl, { _token: 'csrf-token' }, { headers, tags: { name: 'paiement' } }));
  if (done.status === 200 && done.url.includes('/commande/')) paid.add(1);
  else unexpected.add(1, { status: String(done.status) });
}

export function handleSummary({ metrics: m, state }) {
  const count = (n) => (m[n] ? m[n].values.count : 0);
  const stats = (n) => { const v = m[n].values; return `${v.med.toFixed(0)} / ${v['p(95)'].toFixed(0)} / ${v['p(99)'].toFixed(0)}`; };
  return { stdout: JSON.stringify({
    visiteurs: VISITORS,
    acheteurs_servis: count('acheteurs_servis'),
    refus_complet: count('acheteurs_complet'),
    inattendus: count('reponses_inattendues'),
    erreurs_serveur: count('erreurs_5xx_ou_reseau'),
    requetes: count('http_reqs'),
    commande_med_p95_p99_ms: m.commande_ms ? stats('commande_ms') : '-',
    http_med_p95_p99_ms: stats('http_req_duration'),
    duree_s: Math.round(state.testRunDurationMs / 1000),
  }) + '\n' };
}
