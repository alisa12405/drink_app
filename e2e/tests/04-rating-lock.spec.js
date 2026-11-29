import { expect, test } from '@playwright/test'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PUBLIC_URL = (process.env.PUBLIC_BASE_URL || 'http://127.0.0.1:4173').replace(/\/$/, '')

test('E2E-04: customer rates a completed order item and rating remains locked after reload', async ({ page }) => {
  await page.goto(`${PUBLIC_URL}/login`)

  await page.getByLabel('Email').fill('test@example.com')
  await page.getByLabel('Mật khẩu').fill('password')
  await page.getByRole('button', { name: 'Đăng nhập' }).click()
  await expect(page).toHaveURL(new RegExp(`^${PUBLIC_URL}/?$`))

  await page.goto(`${PUBLIC_URL}/orders`)
  await expect(page.getByRole('heading', { name: 'Lịch sử đơn hàng' })).toBeVisible()

  // Locate the done order with an active rating form (created & completed in E2E-03)
  const activeCard = page
    .locator('div.bg-card')
    .filter({ has: page.getByRole('button', { name: 'Gửi đánh giá' }) })
    .first()
  await expect(activeCard).toBeVisible()

  const orderTitle = (await activeCard.locator('span.font-heading').first().textContent())?.trim()
  expect(orderTitle).toMatch(/Đơn #\d+/)

  const targetOrderCard = page.locator('div.bg-card', { hasText: orderTitle }).first()
  const ratingBox = targetOrderCard.locator('ul li > div.border-dashed').first()

  // 5th star button inside this rating block
  const starButtons = ratingBox.locator('button').filter({ hasNotText: /Gửi đánh giá/ })
  await starButtons.nth(4).click()
  await ratingBox.getByPlaceholder('Nhận xét (tuỳ chọn)').fill('Đồ uống ngon và mát!')
  await ratingBox.getByRole('button', { name: 'Gửi đánh giá' }).click()

  await expect(targetOrderCard.getByText('Đã đánh giá · Đã khóa')).toBeVisible()

  // Reload page and confirm rating form remains permanently locked
  await page.reload()
  const reloadedCard = page.locator('div.bg-card', { hasText: orderTitle }).first()
  await expect(reloadedCard.getByText('Đã đánh giá · Đã khóa')).toBeVisible()
  await expect(reloadedCard.getByText('Đánh giá đã gửi không thể chỉnh sửa.')).toBeVisible()
  await expect(reloadedCard.getByPlaceholder('Nhận xét (tuỳ chọn)')).toBeDisabled()

  await page.screenshot({
    path: path.resolve(__dirname, '../screenshots/e2e-04-rating-lock.png'),
    fullPage: false,
  })
})
