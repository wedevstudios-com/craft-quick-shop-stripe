<?php

use wedevstudios\quickshop\api\Basket;
use wedevstudios\quickshop\api\Destination;
use wedevstudios\quickshop\api\DisputeState;
use wedevstudios\quickshop\api\PaymentFormRequest;
use wedevstudios\quickshop\api\PaymentMessage;
use wedevstudios\quickshop\api\PaymentProblem;
use wedevstudios\quickshop\api\PaymentState;
use wedevstudios\quickshop\elements\Order;
use wedevstudios\quickshop\Plugin as Shop;
use wedevstudios\quickshop\services\Orders;
use wedevstudios\quickshop\tests\Support\Web;
use wedevstudios\quickshopstripe\payments\Client;
use wedevstudios\quickshopstripe\payments\Stripe;
use wedevstudios\quickshopstripe\tests\Support\FakeStripe;

afterEach(function() {
    FakeStripe::stop();
    stripeSettings()->setAttributes(['enabled' => false] + STRIPE, false);
});

function stripe(): Stripe
{
    $method = Shop::getInstance()->getOnlinePayments()->methods()['stripe'];
    assert($method instanceof Stripe);

    return $method;
}

/** The options the page's script gets. */
function formOptions(PaymentFormRequest $request): array
{
    preg_match('/data-qshop-stripe="([^"]+)"/', stripe()->form($request)?->html ?? '', $match);

    return json_decode(html_entity_decode($match[1] ?? '[]', ENT_QUOTES), true);
}

it('takes the names of variables, never keys', function() {
    $settings = stripeSettings();
    foreach (['plain words', '$DB_PASSWORD', getenv('STRIPE_TEST_SECRET'), '$STRIPE_A B', ''] as $bad) {
        $settings->setAttributes(['secretKey' => $bad] + STRIPE, false);
        expect($settings->validate(['secretKey']))->toBeFalse($bad);
    }
    $settings->setAttributes(STRIPE, false);
    expect($settings->validate())->toBeTrue()->and($settings->problem())->toBe('')->and($settings->isTest())->toBeTrue();
    // The secret one by mistake: it would be on the page for everybody to see.
    $settings->publishableKey = '$STRIPE_TEST_SECRET';
    expect($settings->publishableKey())->toBe('')->and($settings->problem())->toContain('$STRIPE_TEST_SECRET')->not->toContain('placeholder');
    $settings->setAttributes(['secretKey' => '$STRIPE_TEST_LIVE'] + STRIPE, false);
    expect($settings->isTest())->toBeFalse()->and($settings->problem())->toBe('One key is for test mode and the other for real money.');
});

it('is offered only when it can be used', function() {
    lamp();
    withStripe();
    $offers = static fn(string $currency = 'EUR'): array => array_column(stripe()->offers(new Basket([], $currency, 2, true, 1, new Destination('DE'))), 'label');
    expect($offers())->toBe(['Card and more'])->and($offers('KWD'))->toBe([]);
    stripeSettings()->label = 'Pay by card';
    expect($offers())->toBe(['Pay by card']);
    stripeSettings()->secretKey = '$STRIPE_NOT_THERE';
    expect($offers())->toBe([])->and(stripe()->form(new PaymentFormRequest('stripe', 'checkout', 'EUR', 'en')))->toBeNull();
    stripeSettings()->setAttributes(['enabled' => false] + STRIPE, false);
    expect($offers())->toBe([]);
});

it('has the customer pay exactly what the order costs, and believes only Stripe', function() {
    $variant = lamp();
    $stripe = withStripe();
    $online = Shop::getInstance()->getOnlinePayments();
    $order = ordered([$variant => 1], entered('stripe'));
    $start = $online->start($order);
    $intent = array_values($stripe->know()['payment_intents'])[0];
    expect($intent)->toMatchArray(['amount' => 5480, 'currency' => 'eur', 'capture_method' => 'automatic_async', 'metadata' => ['order' => $order->number, 'payment' => $intent['metadata']['payment']]])->not->toHaveKey('customer')
        ->and($intent['shipping']['address']['city'])->toBe('Berlin')->and($start['browser'])->toBe(['clientSecret' => $intent['client_secret']]);
    // Nobody has paid, whatever the browser says.
    expect($online->settle($start['id']))->not->toBe(PaymentState::PAID)->and(reread($order)->paid)->toBe(0);
    // Declined; the same payment is tried again with another card.
    $stripe->pay($intent['id'], 'declined');
    $online->settle($start['id']);
    expect(reread($order)->paid)->toBe(0)->and($online->start(reread($order))['id'])->toBe($start['id'])->and($stripe->log('~^POST payment_intents$~'))->toHaveCount(1);
    $stripe->pay($intent['id']);
    expect($online->settle($start['id']))->toBe(PaymentState::PAID)->and($online->settle($start['id']))->toBe(PaymentState::PAID);
    $order = reread($order);
    expect($order->paid)->toBe(5480)->and($order->confirmed)->toBeTrue()->and($order->getPaymentState())->toBe(Order::PAID);
});

it('doesn’t count another amount or currency as paid', function() {
    $variant = lamp();
    $stripe = withStripe();
    foreach ([['amount_received' => 5479], ['currency' => 'usd']] as $wrong) {
        [$order, $id, $intent] = byCard($variant);
        $stripe->pay($intent);
        $stripe->change('payment_intents', $intent, $wrong);
        Shop::getInstance()->getOnlinePayments()->settle($id);
        expect(reread($order)->getPaymentState())->not->toBe(Order::PAID);
    }
});

it('goes on after an answer got lost, and is paid once', function() {
    $variant = lamp();
    $stripe = withStripe();
    $stripe->set(['lose' => ['~^POST payment_intents$~' => 1]]);
    $order = ordered([$variant => 1], entered('stripe'));
    try {
        Shop::getInstance()->getOnlinePayments()->start($order);
    } catch (Throwable) {
    }
    $start = Shop::getInstance()->getOnlinePayments()->start(reread($order));
    $stripe->pay((string)Shop::getInstance()->getOnlinePayments()->find($start['id'])['providerId']);
    Shop::getInstance()->getOnlinePayments()->settle($start['id']);
    // Nobody ever got the secret of the first one, so it can't be paid.
    expect(reread($order)->paid)->toBe(5480)->and(array_count_values(array_column($stripe->know()['payment_intents'], 'status')))->toBe(['requires_payment_method' => 1, 'succeeded' => 1]);
});

it('says when an amount is too small', function() {
    withStripe();
    try {
        (new Client((string)getenv('STRIPE_TEST_SECRET')))->post('payment_intents', ['amount' => 10]);
        $problem = null;
    } catch (PaymentProblem $problem) {
    }
    expect($problem?->customer)->toContain('too small')->and($problem->temporary)->toBeFalse();
});

it('keeps keys out of what it says', function() {
    withStripe();
    $key = implode('_', ['sk', 'test', 'mistaken']);
    expect(fn() => (new Client($key))->get('payment_intents'))->toThrow(function(PaymentProblem $e): void {
        expect($e->getMessage())->toContain('Invalid API Key')->not->toContain('mistaken');
    });
});

it('holds money until the shop takes it or lets go of it', function() {
    $variant = lamp();
    $stripe = withStripe(['hold' => true]);
    $online = Shop::getInstance()->getOnlinePayments();
    [$order] = paidByCard($stripe, $variant);
    expect($order->held)->toBe(5480)->and($order->paid)->toBe(0)->and($order->getPaymentState())->toBe(Order::HELD);
    $online->capture((int)$order->id);
    expect(reread($order)->paid)->toBe(5480)->and(reread($order)->held)->toBe(0);

    [$other, , $intent] = paidByCard($stripe, $variant);
    Shop::getInstance()->getOrders()->changeStatus((int)$other->id, 'cancelled');
    $online->release((int)$other->id);
    $online->release((int)$other->id);
    expect(reread($other)->held)->toBe(0)->and($stripe->know()['payment_intents'][$intent]['status'])->toBe('canceled');
});

it('gives money back once, and notes what was given back at Stripe', function() {
    $variant = lamp();
    $stripe = withStripe();
    [$order, $id, $intent] = paidByCard($stripe, $variant);
    [$payment] = Shop::getInstance()->getOrders()->transactions((int)$order->id);
    $refunds = Shop::getInstance()->getRefunds();
    expect($refunds->give((int)$order->id, $payment['id'], 1000)['status'])->toBe(Orders::DONE)->and(reread($order)->refunded)->toBe(1000);
    // The answer is lost; asking again finds the one refund.
    $stripe->set(['lose' => ['~^POST refunds$~' => 1]]);
    $refunds->give((int)$order->id, $payment['id'], 480);
    Shop::getInstance()->getOnlinePayments()->settle($id);
    expect(reread($order)->refunded)->toBe(1480)->and($stripe->know()['refunds'])->toHaveCount(2);
    $stripe->change('refunds', 're_there', ['id' => 're_there', 'status' => 'succeeded', 'payment_intent' => $intent, 'amount' => 2000, 'currency' => 'eur', 'metadata' => []]);
    Shop::getInstance()->getOnlinePayments()->settle($id);
    Shop::getInstance()->getOnlinePayments()->settle($id);
    expect(reread($order)->refunded)->toBe(3480);
});

it('waits for money that takes days, and says when it doesn’t arrive', function() {
    $variant = lamp();
    $stripe = withStripe();
    [$order, $id, $intent] = byCard($variant);
    $stripe->pay($intent, 'processing');
    expect(Shop::getInstance()->getOnlinePayments()->settle($id))->toBe(PaymentState::PENDING)->and(reread($order)->paid)->toBe(0);
    $stripe->pay($intent, 'declined');
    expect(Shop::getInstance()->getOnlinePayments()->settle($id))->toBe(PaymentState::FAILED);
});

it('believes no message, and asks Stripe instead', function() {
    $variant = lamp();
    $stripe = withStripe();
    [$order, , $intent] = byCard($variant);
    $online = Shop::getInstance()->getOnlinePayments();
    $body = json_encode(['id' => 'evt_test00000001', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['object' => 'payment_intent', 'id' => $intent, 'status' => 'succeeded']]]);
    foreach ([$body, 'nonsense', '{"id":"../customers"}', '{"id":["evt_test00000001"]}'] as $made) {
        expect($online->hear('stripe', new PaymentMessage($made, [])))->toBe(400);
    }
    $stripe->pay($intent);
    $stripe->change('events', 'evt_test00000001', json_decode($body, true));
    $stripe->set(['fail' => ['~^GET events~' => 1]]);
    expect($online->hear('stripe', new PaymentMessage($body, [])))->toBe(503)->and(reread($order)->paid)->toBe(0)
        ->and($online->hear('stripe', new PaymentMessage($body, [])))->toBe(200)->and(reread($order)->paid)->toBe(5480);

    stripeSettings()->webhookSecret = '$STRIPE_TEST_SIGNING';
    $signed = static fn(int $time, string $secret): PaymentMessage => new PaymentMessage($body, ['stripe-signature' => "t=$time,v1=" . str_repeat('0', 64) . ',v1=' . hash_hmac('sha256', "$time.$body", $secret)]);
    expect($online->hear('stripe', $signed(time(), 'test-signing-secret')))->toBe(200)
        ->and($online->hear('stripe', $signed(time(), 'another')))->toBe(400)
        ->and($online->hear('stripe', $signed(time() - 3600, 'test-signing-secret')))->toBe(400)
        ->and($online->hear('stripe', new PaymentMessage($body, [])))->toBe(400);
});

it('tells the shop about disputes', function() {
    $variant = lamp();
    $stripe = withStripe();
    [$order, $id, $intent] = paidByCard($stripe, $variant);
    $charge = $stripe->know()['payment_intents'][$intent]['latest_charge'];
    $stripe->change('payment_intents', $intent, ['latest_charge' => ['disputed' => true] + $charge]);
    $due = time() + 5 * 86400;
    $stripe->change('disputes', 'du_test1', ['id' => 'du_test1', 'status' => 'needs_response', 'reason' => 'fraudulent', 'payment_intent' => $intent, 'amount' => 5480, 'currency' => 'eur', 'evidence_details' => ['due_by' => $due]]);
    Shop::getInstance()->getOnlinePayments()->settle($id);
    $disputes = Shop::getInstance()->getDisputes();
    expect($disputes->of((int)$order->id))->toHaveCount(1)->and($disputes->of((int)$order->id)[0])->toMatchArray(['status' => DisputeState::OPEN, 'amount' => 5480, 'url' => 'https://dashboard.stripe.com/test/disputes/du_test1'])
        ->and(strtotime($disputes->of((int)$order->id)[0]['due']))->toBe($due);
    $stripe->change('disputes', 'du_test1', ['status' => 'lost']);
    Shop::getInstance()->getOnlinePayments()->settle($id);
    expect($disputes->of((int)$order->id))->toBe([]);
});

it('connects once, and says what doesn’t work', function() {
    $stripe = withStripe();
    $url = 'https://shop.example.com/_quick-shop/notify/stripe';
    $connection = stripe()->connect($url, ['shop.example.com']);
    expect($connection->hearsMessages)->toBeTrue()->and($connection->notes)->toBe([])->and($connection->isTest)->toBeTrue();
    stripe()->connect($url, ['shop.example.com']);
    [$endpoint] = array_values($stripe->know()['webhook_endpoints']);
    expect($stripe->know()['webhook_endpoints'])->toHaveCount(1)->and($endpoint['enabled_events'])->toBe(Stripe::EVENTS)->and(array_column($stripe->know()['payment_method_domains'], 'domain_name'))->toContain('shop.example.com');
    // Somebody turned it off at Stripe.
    $stripe->change('webhook_endpoints', $endpoint['id'], ['status' => 'disabled']);
    stripe()->connect($url, []);
    expect(array_values($stripe->know()['webhook_endpoints'])[0]['status'])->toBe('enabled');
    // A copy of the site has another address.
    expect(stripe()->connection('https://copy.example.com/_quick-shop/notify/stripe')->hearsMessages)->toBeFalse();
    $stripe->set(['fail' => ['~^POST payment_method_domains~' => 1]]);
    $connection = stripe()->connect($url, ['shop.example.com']);
    expect($connection->hearsMessages)->toBeTrue()->and($connection->notes[0])->toContain('Apple Pay');
    stripeSettings()->secretKey = '$STRIPE_NOT_THERE';
    expect(fn() => stripe()->connect($url, []))->toThrow(PaymentProblem::class);
});

it('saves cards only for customers who signed in, and forgets them', function() {
    $stripe = withStripe();
    $request = static fn(?int $customer): PaymentFormRequest => new PaymentFormRequest('stripe', 'checkout', 'EUR', 'de', $customer);
    expect(formOptions($request(null))['session'])->toBe('')->and($stripe->log())->toBe([]);
    $id = Shop::getInstance()->getCustomers()->ofEmail('saver@example.com');
    $first = formOptions($request($id))['session'];
    // The same each time, or the form would lose what's typed into it.
    expect($first)->toStartWith('cuss_')->and(formOptions($request($id))['session'])->toBe($first);
    $known = $stripe->know()['customers'];
    expect($known)->toHaveCount(1)->and(json_encode($known))->not->toContain('saver@');
    // Somebody deletes the customer at Stripe.
    $stripe->set(['customers' => []]);
    Craft::$app->getCache()->flush();
    expect(formOptions($request($id))['session'])->toStartWith('cuss_')->and($stripe->know()['customers'])->toHaveCount(1);
    Shop::getInstance()->getPrivacy()->erase(Shop::getInstance()->getCustomers()->find($id));
    expect($stripe->know()['customers'])->toBe([]);
    stripeSettings()->saveCards = false;
    Craft::$app->getCache()->flush();
    expect(formOptions($request($id))['session'])->toBe('');
});

it('shows the form without saved cards when Stripe doesn’t answer', function() {
    $stripe = withStripe();
    $stripe->set(['fail' => ['~^POST customer~' => 9]]);
    $id = Shop::getInstance()->getCustomers()->ofEmail('other@example.com');
    $options = formOptions(new PaymentFormRequest('stripe', 'checkout', 'ISK', 'de', $id));
    expect($options['session'])->toBe('')->and($options['factor'])->toBe(100)->and($options['key'])->toBe(getenv('STRIPE_TEST_PUBLISHABLE'));
    expect(json_encode($options))->not->toContain(getenv('STRIPE_TEST_SECRET'));
});

it('is on the checkout, and pays over HTTP', function() {
    $this->withoutTransaction();
    withStripeOnServer(fn(FakeStripe $stripe) => withOpenShop(function(int $variant) use ($stripe): void {
        $cookies = cookiesOf(shop(['variant' => $variant]));
        $as = ['Cookie' => implode('; ', array_map(static fn(string $name, string $value): string => "$name=$value", array_keys($cookies), $cookies))];
        atCheckout(entered('stripe'), $cookies);
        $page = (string)Web::get('https://test.example.test/checkout', $as)->getBody();
        expect($page)->toContain('data-qshop-pay="stripe"')->toContain('data-qshop-amount="5480"')->toMatch('~data-qshop-script="[^"]+stripe\.js[^"]*"~')->not->toContain(getenv('STRIPE_TEST_SECRET'));
        $order = entered('stripe', ['do' => 'place', 'seenTotal' => '5480', 'page' => '1']);
        $answer = json_decode((string)atCheckout($order, $cookies, true)->getBody(), true);
        expect($answer['success'])->toBeTrue(json_encode($answer))->and($answer['pay']['clientSecret'])->toEndWith('_secret_test');
        $stripe->pay(array_key_first($stripe->know()['payment_intents']));
        $paid = Web::get($answer['pay']['back'], $as, options: ['allow_redirects' => false]);
        expect($paid->getHeaderLine('Location'))->toContain('/order?order=')->and(Order::find()->isConfirmed()->status(null)->one()->paid)->toBe(5480);

        // Without scripts there's no form: back at the checkout, with the cart as it was.
        $cookies = cookiesOf(shop(['variant' => $variant]));
        $placed = atCheckout(['page' => ''] + $order, $cookies);
        expect($placed->getStatusCode())->toBe(303)->and($placed->getHeaderLine('Location'))->toContain('cancel=1');
    }));
});

it('has a screen for its settings that shows no key', function() {
    $this->withoutTransaction();
    withStripe();
    asAdmin(function(string $name): void {
        $response = Web::cp($name, 'settings/plugins/quick-shop-stripe');
        expect($response->getStatusCode())->toBe(200)->and((string)$response->getBody())->toContain('$STRIPE_SECRET_KEY')->toContain('Publishable key')->not->toContain(getenv('STRIPE_TEST_SECRET'))->not->toContain(getenv('STRIPE_TEST_PUBLISHABLE'));
    });
});

it('has every text in every language', function() {
    $root = dirname(__DIR__, 2) . '/src';
    $texts = [];
    foreach (['php' => "/::t\\(\\s*'quick-shop-stripe',\\s*'((?:[^'\\\\\\\\]|\\\\\\\\.)*)'/", 'twig' => "/'((?:[^'\\\\\\\\]|\\\\\\\\.)*)'\\)?\\|t\\('quick-shop-stripe'/"] as $type => $pattern) {
        foreach (new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)), "/\\.$type$/") as $file) {
            preg_match_all($pattern, file_get_contents((string)$file), $found);
            $texts = [...$texts, ...$found[1]];
        }
    }
    $texts = array_unique([...$texts, 'These keys are for test mode: nobody pays real money.']);
    sort($texts);
    expect(count($texts))->toBeGreaterThan(30);
    foreach (['de', 'es', 'fr', 'nl'] as $language) {
        $translated = require "$root/translations/$language/quick-shop-stripe.php";
        $keys = array_keys($translated);
        sort($keys);
        expect($keys)->toBe($texts, $language);
        foreach ($translated as $text => $translation) {
            preg_match_all('/\{\w+\}/', $text, $a);
            preg_match_all('/\{\w+\}/', $translation, $b);
            expect(array_diff($a[0], $b[0]))->toBe([], "$language: $text");
        }
    }
});

it('uses nothing of the shop but its interface', function() {
    foreach (new RegexIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS)), '/\.php$/') as $file) {
        preg_match_all('/wedevstudios\\\\quickshop\\\\(\w+)/', file_get_contents((string)$file), $found);
        expect(array_diff(array_unique($found[1]), ['api']))->toBe([], (string)$file);
    }
});
