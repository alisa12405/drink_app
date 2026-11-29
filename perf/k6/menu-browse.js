import http from 'k6/http'
import { check, sleep } from 'k6'
import { Counter } from 'k6/metrics'

const BASE_URL = (__ENV.BASE_URL || 'http://perf-webserver').replace(/\/$/, '')
const non200Counter = new Counter('menu_non_200_count')
let loggedSampleFailures = 0

export const options = {
  stages: [
    { duration: '25s', target: 50 },
    { duration: '35s', target: 100 },
    { duration: '40s', target: 200 },
    { duration: '20s', target: 0 },
  ],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<300'],
  },
}

function recordNon200(endpoint, res) {
  if (res.status !== 200) {
    non200Counter.add(1)
    if (loggedSampleFailures < 5) {
      loggedSampleFailures += 1
      const snippet = String(res.body || '').replace(/\s+/g, ' ').slice(0, 220)
      console.warn(`[menu-browse] ${endpoint} status=${res.status} error=${res.error || 'none'} body=${snippet}`)
    }
  }
}

export default function () {
  const drinksRes = http.get(`${BASE_URL}/api/drinks`, {
    headers: { Accept: 'application/json' },
    tags: { name: 'GET /api/drinks' },
  })
  recordNon200('GET /api/drinks', drinksRes)
  check(drinksRes, {
    'drinks 200': (r) => r.status === 200,
    'drinks payload non-empty': (r) => r.body && r.body.includes('"data"'),
  })

  const ctxRes = http.get(`${BASE_URL}/api/recommendation-context`, {
    headers: { Accept: 'application/json' },
    tags: { name: 'GET /api/recommendation-context' },
  })
  recordNon200('GET /api/recommendation-context', ctxRes)
  check(ctxRes, {
    'context 200': (r) => r.status === 200,
  })

  sleep(0.2)
}
