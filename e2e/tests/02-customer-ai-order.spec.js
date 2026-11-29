import { expect, test } from '@playwright/test'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PUBLIC_URL = (process.env.PUBLIC_BASE_URL || 'http://127.0.0.1:4173').replace(/\/$/, '')

test('E2E-02: customer updates preferences, fetches AI recommendations, orders and cancels pending order', async ({ page }) => {
  await page.goto(`${PUBLIC_URL}/login`)

  await page.getByLabel('Email').fill('test@example.com')
  await page.getByLabel('Mật khẩu').fill('password')
  await page.getByRole('button', { name: 'Đăng nhập' }).click()
  await expect(page).toHaveURL(new RegExp(`^${PUBLIC_URL}/?$`))

  // Update preferences & allergen filter
  await page.goto(`${PUBLIC_URL}/preferences`)
  await page.getByRole('button', { name: /Ít ngọt/i }).first().click()
  await page.getByRole('button', { name: /Các loại hạt/i }).first().click()
  await page.getByRole('button', { name: 'Lưu sở thích' }).click()
  await expect(page.getByRole('status')).toBeVisible()

  // Return home and request recommendations (fallback/hybrid without external key)
  await page.goto(`${PUBLIC_URL}/`)
  await page.getByRole('button', { name: /Nhận gợi ý cho bạn/i }).click()

  // Top 5 cards should appear in RecommendationBanner
  const firstRecCard = page.locator('[aria-label^="Xem chi tiết và lý do gợi ý món "]').first()
  await expect(firstRecCard).toBeVisible({ timeout: 15_000 })

  await firstRecCard.getByRole('button', { name: /Thêm vào giỏ/i }).click()

  // Proceed to checkout from navbar cart drawer
  await page.getByRole('button', { name: 'Mở giỏ hàng' }).click()
  await page.getByRole('button', { name: /Tiến hành thanh toán/i }).click()
  await expect(page).toHaveURL(/\/checkout/)

  await page.getByRole('button', { name: /Xác nhận đặt hàng/i }).click()
  await expect(page.getByRole('heading', { name: /Đặt hàng thành công!/i })).toBeVisible()

  const orderIdText = await page.getByText(/Mã đơn #\d+/).textContent()
  const orderIdMatch = orderIdText?.match(/#(\d+)/)
  expect(orderIdMatch).toBeTruthy()
  const createdOrderNumber = orderIdMatch[1]

  // Navigate to Order History and cancel the newly created pending order
  await page.getByRole('button', { name: 'Xem lịch sử đơn hàng' }).click()
  await expect(page).toHaveURL(/\/orders/)

  const orderCard = page.locator('div', { hasText: `Đơn #${createdOrderNumber}` }).filter({ has: page.getByRole('button', { name: 'Huỷ đơn' }) }).first()
  await expect(orderCard).toBeVisible()
  await orderCard.getByRole('button', { name: 'Huỷ đơn' }).click()

  await expect(page.getByText(`Đơn #${createdOrderNumber}`).locator('..').locator('..')).toContainText('Đã huỷ')

  await page.screenshot({
    path: path.resolve(__dirname, '../screenshots/e2e-02-customer-ai-order.png'),
    fullPage: false,
  })
})
