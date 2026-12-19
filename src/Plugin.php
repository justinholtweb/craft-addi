<?php

declare(strict_types=1);

namespace justinholtweb\addi;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\TemplateEvent;
use craft\services\Elements;
use craft\services\Gc;
use craft\services\ProjectConfig;
use craft\services\UserPermissions;
use craft\web\Response;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;
use justinholtweb\addi\elements\Ad;
use justinholtweb\addi\models\Edition;
use justinholtweb\addi\models\Settings;
use justinholtweb\addi\services\Ads;
use justinholtweb\addi\services\AdsTxt;
use justinholtweb\addi\services\Advertisers;
use justinholtweb\addi\services\Amp;
use justinholtweb\addi\services\Consent;
use justinholtweb\addi\services\Geo;
use justinholtweb\addi\services\Groups;
use justinholtweb\addi\services\Injector;
use justinholtweb\addi\services\Matcher;
use justinholtweb\addi\services\Placements;
use justinholtweb\addi\services\Renderer;
use justinholtweb\addi\services\Reports;
use justinholtweb\addi\services\Rotation;
use justinholtweb\addi\services\Shop;
use justinholtweb\addi\services\Stats;
use justinholtweb\addi\services\Tokens;
use justinholtweb\addi\services\Visitors;
use justinholtweb\addi\twig\AddiTwigExtension;
use justinholtweb\addi\twig\AddiVariable;
use justinholtweb\addi\web\assets\cp\CpAsset;
use Throwable;
use yii\base\Event;

/**
 * Addi — ad management for Craft.
 *
 * Ads, groups that rotate them, placements that put them on the page without a template edit,
 * scheduling, impression and click tracking, ads.txt and consent — built so that rotation and
 * counting stay right behind a full-page cache, which is where every render-time ad plugin
 * quietly goes wrong. docs/plan.md has the reasoning; CLAUDE.md the traps.
 *
 * @property-read Ads $ads
 * @property-read Groups $groups
 * @property-read Placements $placements
 * @property-read Matcher $matcher
 * @property-read Rotation $rotation
 * @property-read Renderer $renderer
 * @property-read Injector $injector
 * @property-read Tokens $tokens
 * @property-read Visitors $visitors
 * @property-read Stats $stats
 * @property-read Consent $consent
 * @property-read AdsTxt $adsTxt
 * @property-read Advertisers $advertisers
 * @property-read Geo $geo
 * @property-read Amp $amp
 * @property-read Reports $reports
 * @property-read Shop $shop
 * @property-read Settings $settings
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    public const PERMISSION_VIEW_ADS = 'addi:viewAds';
    public const PERMISSION_MANAGE_ADS = 'addi:manageAds';
    public const PERMISSION_CODE_ADS = 'addi:manageCodeAds';
    public const PERMISSION_DELETE_ADS = 'addi:deleteAds';
    public const PERMISSION_VIEW_REPORTS = 'addi:viewReports';
    public const PERMISSION_EXPORT_REPORTS = 'addi:exportReports';
    public const PERMISSION_MANAGE_ADVERTISERS = 'addi:manageAdvertisers';

    public const LOG_CATEGORY = 'addi';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function editions(): array
    {
        return [self::EDITION_LITE, self::EDITION_PRO];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'ads' => Ads::class,
                'groups' => Groups::class,
                'placements' => Placements::class,
                'matcher' => Matcher::class,
                'rotation' => Rotation::class,
                'renderer' => Renderer::class,
                'injector' => Injector::class,
                'tokens' => Tokens::class,
                'visitors' => Visitors::class,
                'stats' => Stats::class,
                'consent' => Consent::class,
                'adsTxt' => AdsTxt::class,
                'advertisers' => Advertisers::class,
                'geo' => Geo::class,
                'amp' => Amp::class,
                'reports' => Reports::class,
                'shop' => Shop::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerElementTypes();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerPermissions();
        $this->registerProjectConfig();
        $this->registerTwig();
        $this->registerCpAssets();
        $this->registerInjection();

        Event::on(Gc::class, Gc::EVENT_RUN, [$this, 'collectGarbage']);
    }

    /** Whether the Pro feature set is available. Every edition check goes through here. */
    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();

        if ($item === null) {
            return null;
        }

        $user = Craft::$app->getUser();
        $item['label'] = Craft::t('addi', 'Ads');
        $subnav = [];

        if ($user->checkPermission(self::PERMISSION_VIEW_ADS)) {
            $subnav['ads'] = ['label' => Craft::t('addi', 'Ads'), 'url' => 'addi/ads'];
        }

        if ($user->getIsAdmin()) {
            $subnav['groups'] = ['label' => Craft::t('addi', 'Groups'), 'url' => 'addi/groups'];
            $subnav['placements'] = ['label' => Craft::t('addi', 'Placements'), 'url' => 'addi/placements'];
        }

        if ($user->checkPermission(self::PERMISSION_VIEW_REPORTS)) {
            $subnav['reports'] = ['label' => Craft::t('addi', 'Reports'), 'url' => 'addi/reports'];
        }

        if ($this->isPro() && $user->checkPermission(self::PERMISSION_MANAGE_ADVERTISERS)) {
            $subnav['advertisers'] = ['label' => Craft::t('addi', 'Advertisers'), 'url' => 'addi/advertisers'];

            if ($this->shop->isActive()) {
                $subnav['packages'] = ['label' => Craft::t('addi', 'Packages'), 'url' => 'addi/packages'];
            }
        }

        if ($user->getIsAdmin()) {
            $subnav['settings'] = ['label' => Craft::t('addi', 'Settings'), 'url' => 'settings/plugins/addi'];
        }

        $item['subnav'] = $subnav;

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('addi/settings', [
            'settings' => $this->getSettings(),
            'plugin' => $this,
            'isPro' => $this->isPro(),
            'adsTxtProblems' => $this->adsTxt->problems($this->getSettings()->adsTxt),
            'adsTxtShadowed' => $this->adsTxt->staticFileExists(),
            'tossActive' => $this->consent->tossIsActive(),
            'geoStatus' => $this->isPro() ? $this->geo->status() : ['ok' => false, 'error' => null],
            'commerceInstalled' => self::commerceInstalled(),
            'volumeOptions' => ['' => Craft::t('addi', 'Choose a volume…')] + array_column(array_map(
                static fn($v) => ['uid' => $v->uid, 'name' => $v->name],
                Craft::$app->getVolumes()->getAllVolumes(),
            ), 'name', 'uid'),
        ]);
    }

    /**
     * Take Addi's configuration with it — the migration drops the tables, but project config would
     * otherwise keep every group and placement, and a reinstall would come back with placements
     * pointing at nothing.
     */
    protected function afterUninstall(): void
    {
        parent::afterUninstall();

        if (!Craft::$app->getProjectConfig()->getIsApplyingExternalChanges()) {
            Craft::$app->getProjectConfig()->remove('addi', 'Remove the Addi configuration');
        }
    }

    /**
     * Garbage collection, as a named method so a test can call it without firing `Gc::EVENT_RUN`
     * for every plugin in the install.
     */
    public function collectGarbage(): void
    {
        try {
            $this->ads->deleteOrphanedMemberships();
            $this->stats->prune();
        } catch (Throwable $e) {
            Craft::warning('Addi garbage collection failed: ' . $e->getMessage(), self::LOG_CATEGORY);
        }
    }

    // Registration
    // -------------------------------------------------------------------------

    private function registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, static function(RegisterComponentTypesEvent $event) {
            $event->types[] = Ad::class;

            if (self::commerceInstalled()) {
                $event->types[] = commerce\AdPackage::class;
            }
        });

        // Named by string: Commerce may not be installed, and Event::on never loads the class.
        Event::on('craft\commerce\services\Purchasables', 'registerPurchasableElementTypes', static function(RegisterComponentTypesEvent $event) {
            $event->types[] = commerce\AdPackage::class;
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, static function(RegisterUrlRulesEvent $event) {
            $event->rules += [
                'addi' => 'addi/ads/index',
                'addi/ads' => 'addi/ads/index',
                'addi/ads/new' => 'addi/ads/edit',
                'addi/ads/<adId:\d+>' => 'addi/ads/edit',
                'addi/groups' => 'addi/groups/index',
                'addi/groups/new' => 'addi/groups/edit',
                'addi/groups/<groupUid:{uid}>' => 'addi/groups/edit',
                'addi/placements' => 'addi/placements/index',
                'addi/placements/new' => 'addi/placements/edit',
                'addi/placements/<placementUid:{uid}>' => 'addi/placements/edit',
                'addi/reports' => 'addi/reports/index',
                'addi/reports/ads/<adId:\d+>' => 'addi/reports/ad',
                'addi/reports/groups/<groupUid:{uid}>' => 'addi/reports/group',
                'addi/advertisers' => 'addi/advertisers/index',
                'addi/advertisers/new' => 'addi/advertisers/edit',
                'addi/advertisers/<advertiserId:\d+>' => 'addi/advertisers/edit',
                'addi/packages' => 'addi/packages/index',
                'addi/packages/new' => 'addi/packages/edit',
                'addi/packages/<packageId:\d+>' => 'addi/packages/edit',
            ];
        });
    }

    private function registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            if ($this->getSettings()->adsTxtEnabled) {
                $event->rules['ads.txt'] = 'addi/ads-txt/index';
            }
        });
    }

    /**
     * Registered on every request, not only CP ones — `saveUserPermissions` drops names it does
     * not know, so a console save would otherwise strip these from users and groups.
     *
     * Code ads are nested under "manage ads" (an action under an item, never the other way
     * round), and the label says plainly what the permission means.
     */
    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $permissions = [
                self::PERMISSION_VIEW_ADS => [
                    'label' => Craft::t('addi', 'View ads'),
                    'nested' => [
                        self::PERMISSION_MANAGE_ADS => [
                            'label' => Craft::t('addi', 'Create and edit image and rich-content ads'),
                            'nested' => [
                                self::PERMISSION_CODE_ADS => [
                                    'label' => Craft::t('addi', 'Create and edit code ads (can add scripts to every page)'),
                                ],
                                self::PERMISSION_DELETE_ADS => [
                                    'label' => Craft::t('addi', 'Delete ads'),
                                ],
                            ],
                        ],
                    ],
                ],
                self::PERMISSION_VIEW_REPORTS => [
                    'label' => Craft::t('addi', 'View ad reports'),
                    'nested' => [
                        self::PERMISSION_EXPORT_REPORTS => ['label' => Craft::t('addi', 'Export reports (Pro)')],
                    ],
                ],
                self::PERMISSION_MANAGE_ADVERTISERS => [
                    'label' => Craft::t('addi', 'Manage advertisers and ad packages (Pro)'),
                ],
            ];

            $event->permissions[] = [
                'heading' => Craft::t('addi', 'Addi'),
                'permissions' => $permissions,
            ];
        });
    }

    private function registerProjectConfig(): void
    {
        $config = Craft::$app->getProjectConfig();

        $config
            ->onAdd(services\Groups::CONFIG_KEY . '.{uid}', [$this->groups, 'handleChanged'])
            ->onUpdate(services\Groups::CONFIG_KEY . '.{uid}', [$this->groups, 'handleChanged'])
            ->onRemove(services\Groups::CONFIG_KEY . '.{uid}', [$this->groups, 'handleDeleted'])
            ->onAdd(services\Placements::CONFIG_KEY . '.{uid}', [$this->placements, 'handleChanged'])
            ->onUpdate(services\Placements::CONFIG_KEY . '.{uid}', [$this->placements, 'handleChanged'])
            ->onRemove(services\Placements::CONFIG_KEY . '.{uid}', [$this->placements, 'handleChanged']);

        Event::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, function(\craft\events\RebuildConfigEvent $event) {
            $groups = [];

            foreach ($this->groups->getAllGroups() as $group) {
                $groups[$group->uid] = $group->getConfig();
            }

            $placements = [];

            foreach ($this->placements->getAllPlacements() as $placement) {
                $placements[$placement->uid] = $placement->getConfig();
            }

            $event->config['addi']['groups'] = $groups;
            $event->config['addi']['placements'] = $placements;
        });
    }

    private function registerTwig(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, static function(Event $event) {
            /** @var CraftVariable $variable */
            $variable = $event->sender;
            $variable->set('addi', AddiVariable::class);
        });

        Craft::$app->getView()->registerTwigExtension(new AddiTwigExtension());
    }

    private function registerCpAssets(): void
    {
        if (!Craft::$app->getRequest()->getIsCpRequest()) {
            return;
        }

        Event::on(View::class, View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE, static function(TemplateEvent $event) {
            if (str_starts_with($event->template, 'addi/')) {
                Craft::$app->getView()->registerAssetBundle(CpAsset::class);
            }
        });
    }

    private function registerInjection(): void
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }

        Event::on(Response::class, \yii\web\Response::EVENT_AFTER_PREPARE, function(Event $event) {
            /** @var Response $response */
            $response = $event->sender;
            $this->injector->handleResponse($response);
        });
    }

    /** Commerce is installed and enabled, so its classes exist. Says nothing about the edition. */
    public static function commerceInstalled(): bool
    {
        return class_exists(\craft\commerce\base\Purchasable::class)
            && Craft::$app->getPlugins()->isPluginEnabled('commerce');
    }

    /** For templates: `plugin.edition` reads oddly next to a feature name. */
    public function editionAllows(string $feature): bool
    {
        $method = 'allows' . ucfirst($feature);

        return method_exists(Edition::class, $method) && Edition::$method($this->isPro());
    }
}
