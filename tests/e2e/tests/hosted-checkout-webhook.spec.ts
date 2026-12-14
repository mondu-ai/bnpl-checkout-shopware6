import { test, expect, request as playwrightRequest, type Page, type Route } from '@playwright/test'
import { SHOP_URL, getAdminToken, adminHeaders, registerAndCheckout } from './helpers'

/**
 * PT-6066: a storefront order is finalized by the order/authorized webhook.
 *
 * The buyer pays on the Mondu hosted checkout and Mondu sends the buyer back to the shop,
 * where the order is confirmed. A buyer who closes the page before that redirect never
 * comes back, so the webhook does the same work: the Mondu order is confirmed with the
 * shop's order number and the payment state is set. A buyer who does come back finds the
 * order finalized and lands on the finish page.
 * Runs against the sandbox account, whose webhooks reach the shop.
 */

const MONDU_API = 'https://api.demo.mondu.ai/api/v1'
const RETURN_PATH = '/payment/finalize-transaction'
const INVOICE = /Rechnungskauf|Business net|Invoice/i

type Api = { ctx: any; token: string }

async function api(): Promise<Api> {
  const ctx = await playwrightRequest.newContext({ ignoreHTTPSErrors: true })
  const { token } = await getAdminToken(ctx)
  return { ctx, token }
}

async function search(a: Api, entity: string, body: object): Promise<any[]> {
  const res = await a.ctx.post(`${SHOP_URL}/api/search/${entity}`, { headers: adminHeaders(a.token), data: body })
  return (await res.json()).data || []
}

/** The storefront order of a buyer with its payment state and its Mondu order data. */
async function shopOrderOf(a: Api, email: string): Promise<{ order: any; paymentState: string; data: any[] }> {
  const [order] = await search(a, 'order', {
    filter: [{ type: 'equals', field: 'orderCustomer.email', value: email }],
    associations: { transactions: { associations: { stateMachineState: {} } } },
    limit: 1,
  })
  expect(order, `the storefront order of ${email} was placed`).toBeTruthy()
  const data = await search(a, 'mondu-order-data', { filter: [{ type: 'equals', field: 'orderId', value: order.id }] })
  const transaction = order.transactions[order.transactions.length - 1]
  return { order, paymentState: transaction.stateMachineState.technicalName, data }
}

async function monduOrder(a: Api, uuid: string): Promise<any> {
  const res = await a.ctx.get(`${SHOP_URL}/api/_action/system-config?domain=Mond1SW6.config`, { headers: adminHeaders(a.token) })
  const apiToken = (await res.json())['Mond1SW6.config.apiToken']
  const order = await a.ctx.get(`${MONDU_API}/orders/${uuid}`, { headers: { 'Api-Token': apiToken } })
  return (await order.json()).order
}

/**
 * Calls the handler when the buyer's browser is about to return to the shop. Mondu reaches
 * the shop through a redirect, which page.route() does not see on its own, so navigations
 * are fetched without following redirects. Returning false drops the navigation.
 */
async function onReturnToShop(page: Page, handler: () => Promise<boolean>): Promise<void> {
  await page.route('**/*', async (route: Route) => {
    const request = route.request()
    if (!request.isNavigationRequest() || request.frame() !== page.mainFrame()) {
      return route.continue()
    }

    let target = request.url()
    let response = null
    if (!target.includes(RETURN_PATH)) {
      response = await route.fetch({ maxRedirects: 0 })
      target = response.headers()['location'] ?? ''
    }

    if (target.includes(RETURN_PATH) && !(await handler())) {
      return route.abort()
    }

    return response ? route.fulfill({ response }) : route.continue()
  })
}

/** Waits until the shop finalized the order and returns it. */
async function waitForFinalizedOrder(a: Api, email: string) {
  let result: Awaited<ReturnType<typeof shopOrderOf>>
  await expect(async () => {
    result = await shopOrderOf(a, email)
    expect(result.data.filter(row => row.successful)).toHaveLength(1)
    expect(['paid', 'authorized']).toContain(result.paymentState)
  }).toPass({ timeout: 90_000, intervals: [3_000] })
  return result!
}

async function expectConfirmedInMondu(a: Api, shop: Awaited<ReturnType<typeof shopOrderOf>>): Promise<void> {
  const data = shop.data.find(row => row.successful)
  const order = await monduOrder(a, data.referenceId)
  expect(order.state).toBe('confirmed')
  expect(order.external_reference_id).toBe(shop.order.orderNumber)
  expect(data.orderState).toBe('confirmed')
}

test.describe('Hosted checkout finalized by the webhook', () => {
  let a: Api

  test.beforeAll(async () => {
    a = await api()
  })

  test.afterAll(async () => {
    await a.ctx.dispose()
  })

  test('a buyer who never returns to the shop still gets a confirmed and paid order', async ({ page }) => {
    test.setTimeout(300_000)
    const buyer = `ac.good.${Date.now()}@example.com`

    let paid = false
    await registerAndCheckout(page, buyer, INVOICE, 'DE',
      async (checkout: Page) => {
        await onReturnToShop(checkout, async () => {
          paid = true
          return false
        })
      },
      async () => {
        // The buyer paid, and the browser never reaches the shop.
        await expect.poll(() => paid, { timeout: 90_000 }).toBe(true)
      }
    )
    await page.unrouteAll({ behavior: 'ignoreErrors' })
    await page.goto('about:blank')

    const shop = await waitForFinalizedOrder(a, buyer)
    await expectConfirmedInMondu(a, shop)
  })

  test('a buyer who returns after the webhook lands on the finish page', async ({ page }) => {
    test.setTimeout(300_000)
    const buyer = `ac.good.${Date.now()}@example.com`

    await registerAndCheckout(page, buyer, INVOICE, 'DE',
      async (checkout: Page) => {
        // The buyer's return is held back until the webhook finalized the order.
        await onReturnToShop(checkout, async () => {
          await waitForFinalizedOrder(a, buyer)
          return true
        })
      },
      async (checkout: Page) => {
        await checkout.waitForURL(/\/checkout\/finish/, { timeout: 150_000 })
      }
    )

    await expect(page.locator('.finish-header, .checkout-finish').first()).toBeVisible()
    const shop = await waitForFinalizedOrder(a, buyer)
    await expectConfirmedInMondu(a, shop)
  })

  test('a buyer who returns at once gets one finalized order', async ({ page }) => {
    test.setTimeout(300_000)
    const buyer = `ac.good.${Date.now()}@example.com`

    // The webhook and the return arrive together here.
    await registerAndCheckout(page, buyer, INVOICE)
    expect(page.url()).toContain('/checkout/finish')

    const shop = await waitForFinalizedOrder(a, buyer)
    await expectConfirmedInMondu(a, shop)
  })
})
