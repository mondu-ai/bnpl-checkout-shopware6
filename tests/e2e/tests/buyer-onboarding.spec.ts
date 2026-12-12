import { test, expect, Page, request as playwrightRequest } from '@playwright/test'
import * as crypto from 'crypto'
import { SHOP_URL, adminHeaders, generateEmail, getAdminToken, registerBusinessCustomer } from './helpers'

// Buyer onboarding: the "Mondu account" page, its states and the buyer webhooks.
// The webhook payloads follow the Mondu documentation: data nested in "buyer",
// limit amounts as strings. Mondu's hosted page is replaced by a stub here.

type BuyerTopic = 'buyer/accepted' | 'buyer/pending' | 'buyer/declined'

async function getWebhookSecret(): Promise<string> {
  const { token, ctx } = await getAdminToken()
  const res = await ctx.get(`${SHOP_URL}/api/_action/system-config?domain=Mond1SW6.customConfig`, {
    headers: adminHeaders(token),
  })
  const config = await res.json()
  return config['Mond1SW6.customConfig']?.webhooksSecret ?? config['Mond1SW6.customConfig.webhooksSecret'] ?? ''
}

// external_reference_id of a buyer record is "{customerId}_{salesChannelId}".
async function getExternalReferenceId(email: string): Promise<string> {
  const { token, ctx } = await getAdminToken()
  const res = await ctx.post(`${SHOP_URL}/api/search/customer`, {
    headers: adminHeaders(token),
    data: { filter: [{ type: 'equals', field: 'email', value: email }], limit: 1 },
  })
  const customer = (await res.json()).data?.[0]
  expect(customer, `customer ${email}`).toBeTruthy()
  return `${customer.id}_${customer.salesChannelId}`
}

async function sendWebhook(payload: object, secret: string) {
  const body = JSON.stringify(payload)
  const ctx = await playwrightRequest.newContext()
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

function buyerState(topic: BuyerTopic, ref: string, uuid: string) {
  return {
    topic,
    buyer: {
      uuid,
      state: topic.split('/')[1],
      external_reference_id: ref,
      company_name: 'E2E Onboarding GmbH',
      first_name: 'Test',
      last_name: 'Buyer',
    },
  }
}

// Submits the apply form; the redirect to the Mondu hosted page lands on a stub.
async function applyFromAccountPage(page: Page): Promise<string> {
  await page.route(/mondu\.ai/, (route) =>
    route.request().isNavigationRequest()
      ? route.fulfill({ status: 200, contentType: 'text/html', body: '<p>hosted onboarding stub</p>' })
      : route.continue()
  )
  await page.goto(`${SHOP_URL}/account/mondu`)
  await page.locator('#monduGdprConsent').check()
  await page.locator('#monduApplyButton').click()
  await page.waitForURL(/mondu\.ai/, { timeout: 30_000 })
  const url = page.url()
  await page.unrouteAll({ behavior: 'ignoreErrors' })
  return url
}

// Posts the apply form directly and returns where the shop redirects.
async function postApply(page: Page): Promise<string> {
  const res = await page.request.post(`${SHOP_URL}/account/mondu/apply`, {
    form: { gdprConsent: '1' },
    maxRedirects: 0,
  })
  expect(res.status()).toBe(302)
  return res.headers()['location'] || ''
}

test.describe.serial('Buyer onboarding', () => {
  const email = generateEmail()
  const buyerUuid = `e2e-buyer-${Date.now()}`
  let ref = ''
  let secret = ''

  test.beforeAll(async () => {
    secret = await getWebhookSecret()
    expect(secret, 'webhook secret').toBeTruthy()
  })

  test('the account shows the Mondu page with the application form', async ({ page }) => {
    await registerBusinessCustomer(page, email)
    ref = await getExternalReferenceId(email)

    await page.goto(`${SHOP_URL}/account`)
    await expect(page.locator('a[href$="/account/mondu"]:visible').first()).toBeVisible()

    await page.goto(`${SHOP_URL}/account/mondu`)
    await expect(page.locator('#monduApplyButton')).toBeVisible()
  })

  test('the application needs the consent', async ({ page }) => {
    await registerBusinessCustomer(page, generateEmail())
    const res = await page.request.post(`${SHOP_URL}/account/mondu/apply`, { form: {}, maxRedirects: 0 })
    expect(res.status()).toBe(302)
    expect(res.headers()['location']).toContain('/account/mondu')
  })

  test('apply, cancel and apply again', async ({ page }) => {
    await loginAs(page, email)
    expect(await applyFromAccountPage(page)).toContain('onboarding')

    await page.goto(`${SHOP_URL}/account/mondu/cancel`)
    await expect(page.locator('#monduApplyButton')).toBeVisible()

    expect(await applyFromAccountPage(page)).toContain('onboarding')
  })

  test('the success return shows the review state and blocks a new application', async ({ page }) => {
    await loginAs(page, email)
    await page.goto(`${SHOP_URL}/account/mondu/success`)
    await expect(page.locator('.account-mondu-pending')).toBeVisible()
    await expect(page.locator('#monduApplyButton')).toHaveCount(0)
    expect(await postApply(page)).toContain('/account/mondu')
  })

  test('buyer/accepted approves the customer', async ({ page }) => {
    expect(await sendWebhook(buyerState('buyer/accepted', ref, buyerUuid), secret)).toBe(200)
    await loginAs(page, email)
    await page.goto(`${SHOP_URL}/account/mondu`)
    await expect(page.locator('.account-mondu-approved')).toBeVisible()
    await expect(page.locator('.account-mondu-company')).toHaveText('E2E Onboarding GmbH')
    expect(await postApply(page)).toContain('/account/mondu')
  })

  test('returning to the success URL after the webhook keeps the approval', async ({ page }) => {
    await loginAs(page, email)
    await page.goto(`${SHOP_URL}/account/mondu/success`)
    await expect(page.locator('.account-mondu-approved')).toBeVisible()
  })

  test('buyer/limit_updated stores the amounts sent as strings', async ({ page }) => {
    const status = await sendWebhook({
      topic: 'buyer/limit_updated',
      buyer: {
        uuid: buyerUuid,
        external_reference_id: ref,
        purchasing_limit_cents: '1234567',
        balance_cents: '34567',
        max_purchase_value_cents: '1200000',
        max_collections_state: 'none',
        eligible_terms: [{ payment_method: 'invoice', net_terms: [14, 30] }],
      },
    }, secret)
    expect(status).toBe(200)

    await loginAs(page, email)
    await page.goto(`${SHOP_URL}/account/mondu`)
    const values = page.locator('.account-mondu-limit-value')
    await expect(values.nth(0)).toContainText(/12[.,]345[.,]67/)
    await expect(values.nth(1)).toContainText(/(^|\D)345[.,]67/)
    await expect(values.nth(2)).toContainText(/12[.,]000[.,]00/)
    await expect(page.locator('.account-mondu-approved table')).toContainText('14, 30')
  })

  test('buyer/declined found by uuid shows the decline without a new application', async ({ page }) => {
    // An unknown external_reference_id makes the shop fall back to the buyer uuid.
    expect(await sendWebhook(buyerState('buyer/declined', `unknown_${Date.now()}`, buyerUuid), secret)).toBe(200)
    await loginAs(page, email)
    await page.goto(`${SHOP_URL}/account/mondu`)
    await expect(page.locator('.account-mondu-declined .alert-warning')).toBeVisible()
    await expect(page.locator('#monduApplyButton')).toHaveCount(0)
    // Mondu would answer a new application with the same reference with the decline again.
    expect(await postApply(page)).toContain('/account/mondu')
    await page.goto(`${SHOP_URL}/account/mondu`)
    await expect(page.locator('.account-mondu-declined')).toBeVisible()
  })
})

test.describe('Buyer webhooks: edge cases', () => {
  let secret = ''
  test.beforeAll(async () => {
    secret = await getWebhookSecret()
  })

  test('an unknown buyer is answered with 200', async () => {
    expect(await sendWebhook(buyerState('buyer/accepted', 'nonexistent_ref', 'nonexistent-uuid'), secret)).toBe(200)
  })

  test('a buyer webhook without references is rejected with 400', async () => {
    expect(await sendWebhook({ topic: 'buyer/accepted', buyer: { state: 'accepted' } }, secret)).toBe(400)
  })

  test('a malformed buyer is rejected with 400', async () => {
    expect(await sendWebhook({ topic: 'buyer/limit_updated', buyer: 'not-an-object' }, secret)).toBe(400)
  })

  test('a wrong signature is rejected with 401', async () => {
    expect(await sendWebhook(buyerState('buyer/accepted', 'ref', 'uuid'), 'wrong-secret')).toBe(401)
  })
})

test('a guest is sent to the login page', async ({ page }) => {
  await page.goto(`${SHOP_URL}/account/mondu`)
  await expect(page).toHaveURL(/\/account\/login/)
})

async function loginAs(page: Page, email: string): Promise<void> {
  await page.goto(`${SHOP_URL}/account/login`)
  await page.locator('#loginMail, input[name="email"]').first().fill(email)
  await page.locator('#loginPassword, input[name="password"]').first().fill('Shopware123!')
  await page.locator('form[action*="login"] button[type="submit"], .login-submit .btn-primary').first().click()
  await page.waitForURL(/\/account(?!\/login)/, { timeout: 30_000 })
}
