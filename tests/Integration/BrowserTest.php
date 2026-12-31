<?php

use wedevstudios\quickshop\models\ShippingOption;
use wedevstudios\quickshop\Plugin as Shop;
use wedevstudios\quickshop\tests\Support\Web;

/** Runs tests/browser.mjs, and answers with what it says. */
function inBrowser(array $cookies, string $order = ''): string
{
    $shop = dirname((string)getenv('QSHOP_TESTS'));
    if (!is_dir("$shop/node_modules/playwright-core")) {
        test()->markTestSkipped('Quick Shop’s browser packages aren’t installed.');
    }
    $process = proc_open(['node', dirname(__DIR__) . '/browser.mjs', Web::address(), json_encode($cookies), getenv('QSHOP_TEST_RUN') . '/stripe.json', $shop, $order], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    $said = (string)stream_get_contents($pipes[1]);
    proc_close($process);

    return trim($said);
}

it('pays with the form in a browser', function() {
    $this->withoutTransaction();
    withStripeOnServer(fn() => withOpenShop(function(int $variant, array $uids): void {
        $shipping = Shop::getInstance()->getShipping();
        $later = new ShippingOption(['type' => 'flat']);
        $later->setEditor(['name' => 'Without hurry', 'enabled' => '1', 'cost' => '0']);
        $shipping->saveOption(array_values($shipping->all())[0], $later);
        $cookies = cookiesOf(shop(['variant' => $variant]));
        atCheckout(entered('stripe'), $cookies);
        expect(inBrowser($cookies))->toBe('ok');

        $order = ordered([$variant => 1], entered('stripe', ['shippingMethod' => $uids['parcel']]));
        expect(inBrowser([], $order->getPublicUrl()))->toBe('ok')->and(reread($order)->paid)->toBe(5480);
    }));
});
