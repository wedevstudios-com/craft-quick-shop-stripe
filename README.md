<p align="center"><img src="src/icon.svg" width="100" height="100" alt=""></p>

# Quick Shop Stripe for Craft CMS

Takes cards, Apple Pay, Google Pay and local ways to pay in [Quick Shop](https://github.com/wedevstudios-com/craft-quick-shop),
with your Stripe account.

- Stripe's own form on your checkout and order page, in your colours and font. Customers don't leave the shop, except
  where their bank asks them to.
- What's offered follows your settings at Stripe: cards, wallets, iDEAL, Bancontact, Klarna, direct debit and more.
- Refunds from the order, in whole or in part. Refunds made at Stripe show up in the shop.
- Take the money at once, or hold it and take it when you send the goods.
- Customers who signed in can save cards for the next time. Stripe keeps them.
- Tells you when a customer has their bank take the money back, and until when you can answer.
- Card details go from the browser to Stripe and never reach your server.
- In English, German, French, Spanish and Dutch.

## Requirements

- Craft CMS 4.17, 5.12 or 6.0 beta 7, or later, and PHP 8.2 or later
- Quick Shop 1.0 or later
- A Stripe account

## Installation

Install it from the Plugin Store in your control panel, or with Composer:

```bash
composer require wedevstudios/craft-quick-shop-stripe && php craft plugin/install quick-shop-stripe
```

Then follow [Setting it up](docs/README.md).

## Support

[support@wedevstudios.com](mailto:support@wedevstudios.com) or the
[issues](https://github.com/wedevstudios-com/craft-quick-shop-stripe/issues). Please report security problems
[in private](SECURITY.md).
