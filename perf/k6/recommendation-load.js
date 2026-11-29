import http from 'k6/http'
import { check } from 'k6'
import { Counter, Rate, Trend } from 'k6/metrics'

const BASE_URL = (__ENV.BASE_URL || 'http://perf-webserver').replace(/\/$/, '')
const fixtures = JSON.parse(open('/results/fixtures.json'))

const hitDuration = new Trend('rec_cache_hit_duration_ms', true)
const missDuration = new Trend('rec_cache_miss_duration_ms', true)
const cacheHitRate = new Rate('rec_x_cache_hit_rate')
const rateLimit429Count = new Rate('rec_rate_limit_429_rate')
const rl200Counter = new Counter('rec_rl_200_count')
const rl429Counter = new Counter('rec_rl_429_count')

export const options = {
  scenarios: {
    cache_miss_warmup_and_measure: {
      executor: 'shared-iterations',
      vus: 1,
      iterations: 20,
      exec: 'measureCacheMiss',
    },
    cache_hit_burst: {
      executor: 'constant-vus',
      vus: 10,
      duration: '15s',
      startTime: '5s',
      exec: 'measureCacheHit',
    },
    rate_limit_verification: {
      executor: 'per-vu-iterations',
      vus: 1,
      iterations: 8,
      startTime: '22s',
      exec: 'verifyRateLimit',
    },
  },
  thresholds: {
    rec_cache_hit_duration_ms: ['p(95)<200'],
    rec_x_cache_hit_rate: ['rate>0.90'],
  },
}

export function setup() {
  // Warm recommendation cache once using admin token (no OpenAI key -> fast hybrid)
  http.get(`${BASE_URL}/api/recommendations?occasion=th%C6%B0%20gi%C3%A3n&refresh=1`, {
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${fixtures.admin_public_token}`,
    },
  })
}

export function measureCacheMiss() {
  const res = http.get(`${BASE_URL}/api/recommendations?occasion=h%E1%BB%8Dc%20t%E1%BA%ADp&refresh=1`, {
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${fixtures.admin_public_token}`,
    },
    tags: { name: 'GET /api/recommendations (MISS)' },
  })
  missDuration.add(res.timings.duration)
  check(res, {
    'cache miss 200': (r) => r.status === 200,
    'x-cache is MISS': (r) => (r.headers['X-Cache'] || r.headers['x-cache']) === 'MISS',
  })
}

export function measureCacheHit() {
  const res = http.get(`${BASE_URL}/api/recommendations?occasion=th%C6%B0%20gi%C3%A3n`, {
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${fixtures.admin_public_token}`,
    },
    tags: { name: 'GET /api/recommendations (HIT)' },
  })
  const xCache = res.headers['X-Cache'] || res.headers['x-cache'] || ''
  hitDuration.add(res.timings.duration)
  cacheHitRate.add(xCache === 'HIT')
  check(res, {
    'cache hit 200': (r) => r.status === 200,
    'x-cache is HIT': () => xCache === 'HIT',
  })
}

export function verifyRateLimit() {
  const res = http.get(`${BASE_URL}/api/recommendations`, {
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${fixtures.rate_limit_token}`,
    },
    tags: { name: 'GET /api/recommendations (RateLimit)' },
  })
  const is429 = res.status === 429
  if (res.status === 200) rl200Counter.add(1)
  if (is429) rl429Counter.add(1)
  rateLimit429Count.add(is429)
  check(res, {
    'either 200 (<=5) or 429 (>5)': (r) => r.status === 200 || r.status === 429,
    '429 includes Retry-After': (r) => r.status !== 429 || Boolean(r.headers['Retry-After'] || r.headers['retry-after']),
  })
}
