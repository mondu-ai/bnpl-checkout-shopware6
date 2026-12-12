import { test, expect, Page, request as playwrightRequest } from '@playwright/test'
import * as crypto from 'crypto'
import { SHOP_URL, adminHeaders, generateEmail, getAdminToken, registerBusinessCustomer } from './helpers'

// Pay on account is offered only to an approved Mondu buyer onboarded through the Digital Trade Account.
// These tests cover the customers who must not see it. The sandbox merchant does not have the
// method, so the positive path needs a merchant with Pay on account enabled.

const PRODUCT_URL = '/Hauptprodukt-versandkostenfrei-mit-Hervorhebung/SWDEMO10006'

async function payOnAccountId(): Promise<string> {
  const { token, ctx } = await getAdminToken()
  const res = await ctx.post(`${SHOP_URL}/api/search/payment-method`, {
    headers: adminHeaders(token),
    data: { filter: [{ type: 'contains', field: 'handlerIdentifier', value: 'MonduBillingStatementHandler' }], limit: 1 },
  })
  const method = (await res.json()).data?.[0]
  expect(method, 'Pay on account payment method').toBeTruthy()
  return method.id
}

async function webhookSecret(): Promise<string> {
  const { token, ctx } = await getAdminToken()
  const res = await ctx.get(`${SHOP_URL}/api/_action/system-config?domain=Mond1SW6.customConfig`, { headers: adminHeaders(token) })
  const config = await res.json()
  return config['Mond1SW6.customConfig']?.webhooksSecret ?? config['Mond1SW6.customConfig.webhooksSecret'] ?? ''
}

async function externalReferenceId(email: string): Promise<string> {
  const { token, ctx } = await getAdminToken()
  const res = await ctx.post(`${SHOP_URL}/api/search/customer`, {
    headers: adminHeaders(token),
    data: { filter: [{ type: 'equals', field: 'email', value: email }], limit: 1 },
  })
  const customer = (await res.json()).data?.[0]
  return `${customer.id}_${customer.salesChannelId}`
}

async function sendWebhook(payload: object, secret: string): Promise<number> {
  const body = JSON.stringify(payload)
  const ctx = await playwrightRequest.newContext({ ignoreHTTPSErrors: true })
  const res = await ctx.post(`${SHOP_URL}/mondu/webhooks`, {
    headers: {
      'Content-Type': 'application/json',
      'X-Mondu-Signature': crypto.createHmac('sha256', secret).update(body).digest('hex'),
    },
    data: body,
  })
  const status = res.status()
  await ctx.dispose()
  return status
}

async function openConfirmPage(page: Page): Promise<void> {
  await page.goto(`${SHOP_URL}${PRODUCT_URL}`)
  await page.locator('.btn-buy').click()
  await page.waitForTimeout(2_000)
  await page.goto(`${SHOP_URL}/checkout/confirm`)
  await page.waitForSelector('.confirm-main, .checkout-container', { timeout: 15_000 })
}

async function offeredMethodIds(page: Page): Promise<string[]> {
  return page.locator('input[name="paymentMethodId"]').evaluateAll((inputs) =>
    inputs.map((input) => (input as HTMLInputElement).value)
  )
}

test.describe.serial('Pay on account', () => {
  let methodId = ''
  let secret = ''

  test.beforeAll(async () => {
    methodId = await payOnAccountId()
    secret = await webhookSecret()
  })

  test('a customer without a Mondu account does not get it', async ({ page }) => {
    await registerBusinessCustomer(page, generateEmail())
    await openConfirmPage(page)

    const offered = await offeredMethodIds(page)
    expect(offered.length, 'other payment methods are offered').toBeGreaterThan(0)
    expect(offered).not.toContain(methodId)
  })

  test('a buyer still in review does not get it', async ({ page }) => {
    const email = generateEmail()
    await registerBusinessCustomer(page, email)
    const ref = await externalReferenceId(email)
    expect(await sendWebhook({ topic: 'buyer/pending', buyer: { uuid: `e2e-poa-${Date.now()}`, state: 'pending', external_reference_id: ref } }, secret)).toBe(200)

    await openConfirmPage(page)
    expect(await offeredMethodIds(page)).not.toContain(methodId)
  })

  test('an accepted webhook without an onboarding started in the shop does not grant it', async ({ page }) => {
    const email = generateEmail()
    await registerBusinessCustomer(page, email)
    const ref = await externalReferenceId(email)
    expect(await sendWebhook({ topic: 'buyer/accepted', buyer: { uuid: `e2e-poa-${Date.now()}`, state: 'accepted', external_reference_id: ref, company_name: 'E2E Pay on account GmbH' } }, secret)).toBe(200)

    await openConfirmPage(page)
    expect(await offeredMethodIds(page)).not.toContain(methodId)
  })
})
