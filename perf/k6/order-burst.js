import http from 'k6/http'
import { check, sleep } from 'k6'
import { Counter } from 'k6/metrics'

const BASE_URL = (__ENV.BASE_URL || 'http://perf-webserver').replace(/\/$/, '')
const fixtures = JSON.parse(open('/results/fixtures.json'))
const createdOrders = new Counter('orders_created_201')

export const options = {
  vus: 30,
  duration: '60s',
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<500'],
  },
}

export default function () {
  const token = fixtures.customer_tokens[__VU % fixtures.customer_tokens.length]
  const drinkId = fixtures.drink_ids[(__VU + __ITER) % fixtures.drink_ids.length]
  const sizes = ['S', 'M', 'L']
  const size = sizes[__ITER % sizes.length]
  const idempotencyKey = `k6-${__VU}-${__ITER}-${Date.now()}`

  const payload = JSON.stringify({
    order_type: __ITER % 2 === 0 ? 'dine_in' : 'takeaway',
    payment_method: 'cash',
    items: [
      {
        drink_id: drinkId,
        quantity: (__ITER % 3) + 1,
        size,
        sugar_level: '70',
        ice_level: 'normal_ice',
      },
    ],
  })

  const res = http.post(`${BASE_URL}/api/orders`, payload, {
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
      'Idempotency-Key': idempotencyKey,
    },
    tags: { name: 'POST /api/orders' },
  })

  if (res.status === 201) {
    createdOrders.add(1)
  }

  check(res, {
    'order created 201': (r) => r.status === 201,
  })

  sleep(0.1)
}
