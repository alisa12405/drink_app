import { expect, test } from '@playwright/test'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PUBLIC_URL = (process.env.PUBLIC_BASE_URL || 'http://127.0.0.1:4173').replace(/\/$/, '')

test('E2E-01: guest filters category, searches menu, customizes drink and completes checkout', async ({ page }) => {
  await page.goto(`${PUBLIC_URL}/`)

  // Wait for seeded catalog to load
  const searchInput = page.getByPlaceholder('Tìm trà sữa, cà phê...')
  await expect(searchInput).toBeVisible()
  await expect(page.locator('[aria-label^="Xem chi tiết món "]').first()).toBeVisible()

  // Filter by first real category button (after "Tất cả món")
  const categoryButtons = page.locator('nav[aria-label="Danh mục món uống"] button')
  const categoryCount = await categoryButtons.count()
  if (categoryCount > 1) {
    await categoryButtons.nth(1).click()
    await categoryButtons.nth(0).click()
  }

  // Search for a drink and open detail modal to select size/options
  await searchInput.fill('Trà')
  const drinkCard = page.locator('[aria-label^="Xem chi tiết món "]').first()
  await expect(drinkCard).toBeVisible()
  await drinkCard.click()

  const modal = page.getByRole('dialog')
  await expect(modal).toBeVisible()

  // Select Size M if available and add to cart
  const sizeM = modal.getByRole('button', { name: /Size M/i }).first()
  if ((await sizeM.count()) > 0) {
    await sizeM.click()
  }
  await modal.getByRole('button', { name: /Thêm vào giỏ/i }).click()

  // Open Cart Drawer and proceed to checkout
  await page.getByRole('button', { name: 'Mở giỏ hàng' }).click()
  await page.getByRole('button', { name: /Tiến hành thanh toán/i }).click()
  await expect(page).toHaveURL(/\/checkout/)

  // Fill guest name and confirm cash order
  await page.getByLabel('Tên khách hàng').fill('Khách E2E Test')
  await page.getByRole('button', { name: /Xác nhận đặt hàng/i }).click()

  await expect(page.getByRole('heading', { name: /Đặt hàng thành công!/i })).toBeVisible()
  await expect(page.getByText(/Mã đơn #\d+/)).toBeVisible()

  await page.screenshot({
    path: path.resolve(__dirname, '../screenshots/e2e-01-guest-checkout.png'),
    fullPage: false,
  })
})
