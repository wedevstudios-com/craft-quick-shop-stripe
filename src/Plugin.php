<?php

namespace wedevstudios\quickshopstripe;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use wedevstudios\quickshop\api\events\CustomerForgotten;
use wedevstudios\quickshop\api\Extension;
use wedevstudios\quickshop\api\QuickShop;
use wedevstudios\quickshopstripe\models\Settings;
use wedevstudios\quickshopstripe\payments\Stripe;

/**
 * Quick Shop Stripe: cards, Apple Pay, Google Pay and local ways to pay for Quick Shop.
 *
 * It uses nothing of the shop but its interface for add-ons, so it works on every version of Craft that the shop does.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const HANDLE = 'quick-shop-stripe';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;

    public function init(): void
    {
        parent::init();
        if (!class_exists(QuickShop::class)) {
            return;
        }
        QuickShop::extend(self::HANDLE, '^1.0', function(Extension $shop): void {
            $stripe = new Stripe($this->getSettings(), $shop->notes());
            $shop->paymentMethods()->add($stripe);
            $shop->on(CustomerForgotten::class, static fn(CustomerForgotten $event) => $stripe->forget($event->customerId));
        }, 'Quick Shop Stripe');
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('quick-shop-stripe/settings', ['settings' => $this->getSettings(), 'hasShop' => class_exists(QuickShop::class)]);
    }
}
