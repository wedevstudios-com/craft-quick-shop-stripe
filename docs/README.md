# Quick Shop Stripe

## Setting it up

1. At Stripe, open **Developers → API keys**. Start in test mode.
2. Put both keys into your site's environment, such as its `.env` file:

   ```
   STRIPE_PUBLISHABLE_KEY=
   STRIPE_SECRET_KEY=
   ```

   Other names work too, as long as they begin with `STRIPE_`. Keys are never saved in Craft's settings.
3. In Craft, open **Settings → Plugins → Quick Shop Stripe**, turn on **Customers can pay with Stripe**, and save.
4. Open **Quick Shop → Settings → Payment** and choose **Check the connection** at Stripe. The add-on then has Stripe
   send its messages to your shop, and registers your domain for Apple Pay and Google Pay. Do this on each site that can
   be reached from the internet, and again after its address changed.
5. Order something with [one of Stripe's test cards](https://docs.stripe.com/testing).
6. For real money, put the live keys into the environment of your live site, and check the connection there once more.

Which ways to pay are offered is up to **Settings → Payment methods** at Stripe, and to the customer's country, currency
and amount.

### Restricted keys

Instead of the secret key, you can use a restricted one. It needs to write payment intents, refunds, customers, customer
sessions, webhook endpoints and payment method domains, and to read charges, disputes and events.

### Content security policy

If your site sends one, allow `https://js.stripe.com` and `https://*.js.stripe.com` for scripts and frames,
`https://hooks.stripe.com` for frames, and `https://api.stripe.com` for connections.

## How payments go

The shop makes the order first and works out the amount. Stripe's form then confirms the payment for exactly that. An
order only counts as paid once the shop has asked Stripe and amount and currency are right. Closing the browser at the wrong
moment loses nothing: Stripe tells the shop, and the shop asks by itself every few minutes too.

Some ways to pay take days, such as direct debit. The order waits until the money is there. When it doesn't arrive, the
order says so.

**Holding money.** With **Only hold the money at first**, the order has a button to take it, and one to let go. Banks hold
it for about 7 days. The order shows until when.

**Refunds.** Give money back on the order. Refunds you make at Stripe are noted there as well.

**Disputes.** When a customer has their bank take a payment back, the shop gets an email, and the order shows until when
you can answer, with a link to the place at Stripe where you do.

## Saved cards

Customers who signed in to the shop see a box to save their card, and their saved cards the next time. Stripe keeps them
with a customer that has no more than the shop's number for them. When a customer's data is erased in Quick Shop, the
customer at Stripe is deleted too.

## What goes to Stripe

The amount, the order's number, the shop's name, and the name and address for delivery. What customers type into Stripe's
form goes from their browser to Stripe. The checkout loads Stripe's script, which Stripe also uses to detect fraud; mention
it in your privacy policy. Nothing goes to WeDevStudios.

## Currencies

Amounts are sent as Stripe counts them. Currencies with three decimals, such as the Kuwaiti dinar, aren't offered.
Whether your account takes a currency is up to Stripe.

## When something's wrong

| What you see | What to do |
|---|---|
| Stripe isn't offered at the checkout | Check that it's turned on, and that the settings show no problem with the keys. |
| The form stays empty | The browser's console says why. Often a content security policy or an ad blocker keeps Stripe's script out. |
| Apple Pay or Google Pay is missing | Check the connection, so that your domain is registered. The device has to have a card, too. |
| Payments are noted late | Stripe can't reach the site. Check the connection once it has an address on the internet. |
