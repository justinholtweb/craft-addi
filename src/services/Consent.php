<?php

declare(strict_types=1);

namespace justinholtweb\addi\services;

use Craft;
use craft\base\Component;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\Plugin;
use Throwable;

/**
 * Which consent source the runtime listens to.
 *
 * The server decides only *where the answer comes from* — the same for every visitor, so safe to
 * bake into a cached page. The visitor's answer itself is read in the browser, always (Tape's
 * rule). A consent answer rendered into a cached page is served to people who never gave it.
 *
 * Toss (the family consent manager) is preferred when it is installed and its kit is on, through
 * the contract in `craft-toss/docs/consent-api.md`. Addi never names a Toss class until
 * `isPluginEnabled('toss')` says it may: the class name alone fatals on a site without it.
 */
class Consent extends Component
{
    public const MARKETING = 'marketing';

    /** The categories an ad may require — Toss's four canonical names, minus `necessary`. */
    public const CATEGORIES = ['marketing', 'analytics', 'preferences'];

    public function tossIsActive(): bool
    {
        try {
            if (!Craft::$app->getPlugins()->isPluginEnabled('toss')) {
                return false;
            }

            $class = 'justinholtweb\\toss\\Plugin';

            if (!class_exists($class)) {
                return false;
            }

            $toss = $class::getInstance();

            return $toss !== null && isset($toss->consent) && $toss->consent->isActive();
        } catch (Throwable) {
            return false;
        }
    }

    /** The mode the runtime will actually use, `auto` resolved. */
    public function effectiveMode(): string
    {
        $mode = Plugin::getInstance()->getSettings()->consentMode;

        if ($mode === Settings::CONSENT_AUTO) {
            return $this->tossIsActive() ? Settings::CONSENT_TOSS : Settings::CONSENT_OFF;
        }

        return $mode;
    }

    /** @return array<string, mixed> */
    public function runtimeConfig(): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $mode = $this->effectiveMode();

        $config = ['mode' => $mode];

        if ($mode === Settings::CONSENT_COOKIE) {
            $config['cookie'] = $settings->consentCookieName;
            $config['value'] = $settings->consentCookieValue;
        }

        return $config;
    }

    /** @return array<string, string> */
    public static function categoryOptions(): array
    {
        return [
            '' => Craft::t('addi', 'Not needed (house ad, sets nothing)'),
            'marketing' => Craft::t('addi', 'Marketing'),
            'analytics' => Craft::t('addi', 'Analytics'),
            'preferences' => Craft::t('addi', 'Preferences'),
        ];
    }
}
