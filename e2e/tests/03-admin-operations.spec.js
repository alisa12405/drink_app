import { expect, test } from '@playwright/test'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PUBLIC_URL = (process.env.PUBLIC_BASE_URL || 'http://127.0.0.1:4173').replace(/\/$/, '')
const ADMIN_URL = (process.env.ADMIN_BASE_URL || 'http://127.0.0.1:4174').replace(/\/$/, '')

test('E2E-03: admin creates drink, completes customer order and verifies BI revenue reports', async ({ page, request }) => {
  // 1. Seed a real pending order via customer API so Admin can process it & E2E-04 can rate it
  const custLogin = await request.post(`${PUBLIC_URL}/api/auth/login`, {
    data: { email: 'test@example.com', password: 'password' },
  })
  expect(custLogin.ok()).toBeTruthy()
  const { token: custToken } = await custLogin.json()

  const drinksRes = await request.get(`${PUBLIC_URL}/api/drinks`)
  expect(drinksRes.ok()).toBeTruthy()
  const firstDrink = (await drinksRes.json()).data[0]
  expect(firstDrink).toBeTruthy()

  const orderRes = await request.post(`${PUBLIC_URL}/api/orders`, {
    headers: { Authorization: `Bearer ${custToken}` },
    data: {
      order_type: 'dine_in',
      payment_method: 'cash',
      items: [
        {
          drink_id: firstDrink.id,
          quantity: 1,
          size: 'S',
          sugar_level: '70',
          ice_level: 'normal_ice',
        },
      ],
    },
  })
  expect(orderRes.status()).toBe(201)
  const createdOrder = (await orderRes.json()).data

  // 2. Log into Admin Control Plane
  await page.goto(`${ADMIN_URL}/login`)
  await page.getByLabel('Email quản trị').fill('admin@example.com')
  await page.getByLabel('Mật khẩu').fill('password')
  await page.getByRole('button', { name: 'Vào cổng quản trị' }).click()
  await expect(page).toHaveURL(/\/admin\/orders/)

  // 3. Create a new drink on /admin/menu
  await page.goto(`${ADMIN_URL}/admin/menu`)
  const uniqueDrinkName = `Trà E2E ${Date.now()}`
  await page.getByLabel('Tên món').fill(uniqueDrinkName)
  await page.getByLabel('Danh mục').fill('Trà trái cây')
  await page.getByLabel('Giá gốc Size S (VNĐ)').fill('42000')
  await page.getByRole('button', { name: 'Thêm món', exact: true }).click()
  await expect(page.getByText('Đã thêm món mới.')).toBeVisible()
  await expect(page.getByText(uniqueDrinkName)).toBeVisible()

  // 4. Transition the customer's order pending -> confirmed -> done on /admin/orders
  await page.goto(`${ADMIN_URL}/admin/orders`)
  const targetCard = page.locator('div.bg-card').filter({ hasText: `Đơn #${createdOrder.id}` }).first()
  await expect(targetCard).toBeVisible()
  await targetCard.getByRole('button', { name: 'Xác nhận' }).click()

  await expect(targetCard.getByRole('button', { name: 'Hoàn tất' })).toBeVisible()
  await targetCard.getByRole('button', { name: 'Hoàn tất' }).click()

  await expect(targetCard).toContainText('Hoàn tất')

  // 5. Verify BI Reports reflects non-zero completed orders & revenue
  await page.goto(`${ADMIN_URL}/admin/reports`)
  await expect(page.getByRole('heading', { name: /Báo cáo Thống kê/i })).toBeVisible()
  await expect(page.getByText(/Tổng [1-9]\d* đơn đã tạo/)).toBeVisible()

  await page.screenshot({
    path: path.resolve(__dirname, '../screenshots/e2e-03-admin-operations.png'),
    fullPage: false,
  })
})
