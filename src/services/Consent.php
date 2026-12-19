<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use CraftCms\Cms\Support\Facades\Plugins;
use JustinHoltWeb\Addi\Models\Settings;
use JustinHoltWeb\Addi\Plugin;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Which consent source the runtime listens to.
 *
 * The server decides only *where the answer comes from* — the same for every visitor, so safe to
 * bake into a cached page. The visitor's answer itself is read in the browser, always (Tape's
 * rule). A consent answer rendered into a cached page is served to people who never gave it.
 *
 * Toss (the family consent manager) is preferred when it is installed and its kit is on, through
 * the contract in `craft-toss/docs/consent-api.md`. Addi never names a Toss class until
 * `isPluginEnabled('toss')` says it may, and then only by string.
 */
class Consent
{
    public const string MARKETING = 'marketing';

    /** The categories an ad may require — Toss's four canonical names, minus `necessary`. */
    public const array CATEGORIES = ['marketing', 'analytics', 'preferences'];

    /** Toss's plugin class on the Craft 6 line, then on Craft 5. Named by string only. */
    private const array TOSS_CLASSES = ['JustinHoltWeb\\Toss\\Plugin', 'justinholtweb\\toss\\Plugin'];

    public function tossIsActive(): bool
    {
        try {
            if (! Plugins::isPluginEnabled('toss')) {
                return false;
            }

            foreach (self::TOSS_CLASSES as $class) {
                if (! class_exists($class)) { // @phpstan-ignore function.impossibleType (Toss may not be installed)
                    continue;
                }

                $toss = $class::getInstance();
                $consent = is_object($toss) ? ($toss->consent ?? null) : null;

                return is_object($consent) && method_exists($consent, 'isActive') && $consent->isActive();
            }
        } catch (Throwable) {
        }

        return false;
    }

    /** The mode the runtime will actually use, `auto` resolved. */
    public function effectiveMode(): string
    {
        $mode = Plugin::getInstance()->getSettings()->getConsentMode();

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
            $config['cookie'] = (string) $settings->consentCookieName;
            $config['value'] = (string) $settings->consentCookieValue;
        }

        return $config;
    }

    /** @return array<string, string> */
    public static function categoryOptions(): array
    {
        return [
            '' => t('Not needed (house ad, sets nothing)', category: 'addi'),
            'marketing' => t('Marketing', category: 'addi'),
            'analytics' => t('Analytics', category: 'addi'),
            'preferences' => t('Preferences', category: 'addi'),
        ];
    }
}
