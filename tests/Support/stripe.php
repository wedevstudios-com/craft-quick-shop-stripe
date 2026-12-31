<?php

use wedevstudios\quickshop\elements\Order;
use wedevstudios\quickshop\Plugin as Shop;
use wedevstudios\quickshopstripe\models\Settings;
use wedevstudios\quickshopstripe\Plugin;
use wedevstudios\quickshopstripe\tests\Support\FakeStripe;

const STRIPE = ['enabled' => true, 'publishableKey' => '$STRIPE_TEST_PUBLISHABLE', 'secretKey' => '$STRIPE_TEST_SECRET', 'webhookSecret' => '', 'hold' => false, 'saveCards' => true, 'label' => '', 'text' => ''];

/** Turns Stripe on, with a pretended one behind it. */
function withStripe(array $settings = []): FakeStripe
{
    stripeSettings()->setAttributes($settings + STRIPE, false);

    return FakeStripe::start();
}

function stripeSettings(): Settings
{
    return Plugin::getInstance()->getSettings();
}

/** An order that waits for Stripe, and its payment. @return array{Order, int, string} The ID here, and that at Stripe */
function byCard(int $variant, array $entered = []): array
{
    $order = ordered([$variant => 1], entered('stripe', $entered));
    $start = Shop::getInstance()->getOnlinePayments()->start($order);

    return [$order, (int)$start['id'], (string)Shop::getInstance()->getOnlinePayments()->find((int)$start['id'])['providerId']];
}

function paidByCard(FakeStripe $stripe, int $variant): array
{
    [$order, $id, $intent] = byCard($variant);
    $stripe->pay($intent);
    Shop::getInstance()->getOnlinePayments()->settle($id);

    return [reread($order), $id, $intent];
}

/** The variant of a product that costs 49.90; delivery is 4.90. */
function lamp(): int
{
    openShop();

    return variantId(product('Reading lamp', ['price' => '49.90', 'sku' => uniqid('LAMP-')]));
}

/** Runs with Stripe turned on for the tests' web server as well. */
function withStripeOnServer(callable $work): void
{
    $path = 'plugins.quick-shop-stripe.settings';
    $before = Craft::$app->getProjectConfig()->get($path);
    $stripe = withStripe();
    try {
        Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), STRIPE);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
        $work($stripe);
    } finally {
        FakeStripe::stop();
        Craft::$app->getProjectConfig()->set($path, $before);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
}
