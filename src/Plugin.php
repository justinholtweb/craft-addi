<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi;

use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Cp\IconSets;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\Plugin\Plugin as BasePlugin;
use CraftCms\Cms\ProjectConfig\Events\ProjectConfigRebuilt;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Twig\Events\TwigCreated;
use CraftCms\Cms\Twig\Variables\CraftVariable;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\IconPicker;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\Permission;
use CraftCms\Cms\View\Events\TemplateGlobalsResolving;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Addi\Console\Commands\GeoLookupCommand;
use JustinHoltWeb\Addi\Console\Commands\GeoUpdateCommand;
use JustinHoltWeb\Addi\Console\Commands\ReportsSendCommand;
use JustinHoltWeb\Addi\Console\Commands\StatsPruneCommand;
use JustinHoltWeb\Addi\Console\Commands\StatsRecountCommand;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Http\Middleware\InjectAds;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Settings;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\AdsTxt;
use JustinHoltWeb\Addi\Services\Advertisers;
use JustinHoltWeb\Addi\Services\Amp;
use JustinHoltWeb\Addi\Services\Consent;
use JustinHoltWeb\Addi\Services\Geo;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Injector;
use JustinHoltWeb\Addi\Services\Matcher;
use JustinHoltWeb\Addi\Services\Placements;
use JustinHoltWeb\Addi\Services\Renderer;
use JustinHoltWeb\Addi\Services\Reports;
use JustinHoltWeb\Addi\Services\Rotation;
use JustinHoltWeb\Addi\Services\Shop;
use JustinHoltWeb\Addi\Services\Stats;
use JustinHoltWeb\Addi\Services\Tokens;
use JustinHoltWeb\Addi\Services\Visitors;
use JustinHoltWeb\Addi\Twig\AddiTwigExtension;
use JustinHoltWeb\Addi\Twig\AddiVariable;
use JustinHoltWeb\Addi\View\BladeDirectives;
use Override;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Addi — ad management for Craft.
 *
 * Ads, groups that rotate them, placements that put them on the page without a template edit,
 * scheduling, impression and click tracking, ads.txt and consent — built so that rotation and
 * counting stay right behind a full-page cache, which is where every render-time ad plugin
 * quietly goes wrong. docs/plan.md has the reasoning; CLAUDE.md the traps.
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const string EDITION_LITE = 'lite';

    public const string EDITION_PRO = 'pro';

    public const string PERMISSION_VIEW_ADS = 'addi:viewAds';

    public const string PERMISSION_MANAGE_ADS = 'addi:manageAds';

    public const string PERMISSION_CODE_ADS = 'addi:manageCodeAds';

    public const string PERMISSION_DELETE_ADS = 'addi:deleteAds';

    public const string PERMISSION_VIEW_REPORTS = 'addi:viewReports';

    public const string PERMISSION_EXPORT_REPORTS = 'addi:exportReports';

    public const string PERMISSION_MANAGE_ADVERTISERS = 'addi:manageAdvertisers';

    public string $schemaVersion = '1.0.0';

    /** Sites upgrade from Addi 5, whose final schema `database/migrations/Install.php` describes. */
    public string $minVersionRequired = '5.0.0';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    protected array $elementTypes = [
        Ad::class,
    ];

    protected array $commands = [
        StatsRecountCommand::class,
        StatsPruneCommand::class,
        ReportsSendCommand::class,
        GeoUpdateCommand::class,
        GeoLookupCommand::class,
    ];

    /** The report screens' charts and tables. Every rule is scoped to an `.addi-*` class. */
    protected array $styles = [
        __DIR__.'/../resources/css/addi-cp.css' => 'css/addi-cp.css',
    ];

    /** The front-end runtime: one ES5 script and a stylesheet, no build step, no dependencies. */
    protected array $publishables = [
        __DIR__.'/../resources/runtime' => 'runtime',
    ];

    /**
     * The advertiser report page. A project's own `templates/addi/report.twig` is found first —
     * the same override path as Addi 5.
     */
    protected array $siteTemplateRoots = [
        'addi' => __DIR__.'/../resources/site',
    ];

    #[Override]
    public static function editions(): array
    {
        return [self::EDITION_LITE, self::EDITION_PRO];
    }

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    public function register(): void
    {
        parent::register();

        // Each memoises something for the request — groups, placements, a group's ads, the geo
        // reader, the placements `|addiContent` already used — so each is one instance.
        foreach ([
            Ads::class, AdsTxt::class, Advertisers::class, Amp::class, Consent::class, Geo::class,
            Groups::class, Injector::class, Matcher::class, Placements::class, Renderer::class,
            Reports::class, Rotation::class, Shop::class, Stats::class, Tokens::class, Visitors::class,
            AddiVariable::class,
        ] as $service) {
            $this->app->singleton($service);
        }
    }

    public function boot(Router $router): void
    {
        $this->app->bind(Settings::class, fn () => $this->getSettings());

        $this->registerProjectConfig();
        $this->registerTemplates();

        // Site requests only: `craft.web` is Craft's front-end group, so the CP is never touched.
        // Prepended, so it wraps HandleTemplateRequest — which renders template-routed pages on
        // the way *out* — and sees the finished page rather than the fallback's empty 404.
        $router->prependMiddlewareToGroup('craft.web', InjectAds::class);

        Event::listen(RunningGarbageCollection::class, fn () => $this->collectGarbage());
    }

    /** Whether the Pro feature set is available. Every edition check goes through here. */
    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    /** For templates: `plugin.editionAllows('overlays')`. */
    public function editionAllows(string $feature): bool
    {
        $method = 'allows'.ucfirst($feature);

        return method_exists(Edition::class, $method) && Edition::$method($this->isPro());
    }

    /**
     * Garbage collection, as a named method so a test can call it without running every plugin's.
     */
    public function collectGarbage(): void
    {
        try {
            app(Ads::class)->deleteOrphanedMemberships();
            app(Stats::class)->prune();
        } catch (Throwable $e) {
            Log::warning('Addi garbage collection failed: '.$e->getMessage());
        }
    }

    /**
     * Advertiser report emails (Pro), daily. Cheap when nothing is due: each period is sent once,
     * whenever the scheduler first runs after it ends. `addi:reports:send` runs the same thing by
     * hand.
     */
    #[Override]
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command(ReportsSendCommand::class)
            ->dailyAt('06:00')
            ->withoutOverlapping(60)
            ->when(fn (): bool => Edition::allowsEmailReports($this->isPro()));
    }

    /**
     * Registered for every request — a permission Craft doesn't know is dropped from users and
     * groups when they're saved, so a console save would otherwise strip these.
     *
     * Code ads are nested under "manage ads" (an action under an item, never the other way
     * round), and the label says plainly what the permission means.
     */
    #[Override]
    protected function getPermissions(): array
    {
        return [
            new Permission(
                key: self::PERMISSION_VIEW_ADS,
                label: t('View ads', category: 'addi'),
                nested: collect([
                    new Permission(
                        key: self::PERMISSION_MANAGE_ADS,
                        label: t('Create and edit image and rich-content ads', category: 'addi'),
                        nested: collect([
                            new Permission(
                                key: self::PERMISSION_CODE_ADS,
                                label: t('Create and edit code ads (can add scripts to every page)', category: 'addi'),
                                warning: t('Code ads are written into pages unfiltered.', category: 'addi'),
                            ),
                            new Permission(
                                key: self::PERMISSION_DELETE_ADS,
                                label: t('Delete ads', category: 'addi'),
                            ),
                        ]),
                    ),
                ]),
            ),
            new Permission(
                key: self::PERMISSION_VIEW_REPORTS,
                label: t('View ad reports', category: 'addi'),
                nested: collect([
                    new Permission(
                        key: self::PERMISSION_EXPORT_REPORTS,
                        label: t('Export reports (Pro)', category: 'addi'),
                    ),
                ]),
            ),
            new Permission(
                key: self::PERMISSION_MANAGE_ADVERTISERS,
                label: t('Manage advertisers (Pro)', category: 'addi'),
            ),
        ];
    }

    #[Override]
    public function getCpNavItem(): NavItem|array|null
    {
        $item = parent::getCpNavItem();

        if (! $item instanceof NavItem) {
            return $item;
        }

        $user = currentUser();
        $item->label(t('Ads', category: 'addi'));
        $this->customiseNavItem($item, $this->getSettings());

        $subnav = [];

        if ($user?->can(self::PERMISSION_VIEW_ADS)) {
            $subnav[] = new NavItem()->label(t('Ads', category: 'addi'))->href('addi/ads');
        }

        if ($user?->isAdmin()) {
            $subnav[] = new NavItem()->label(t('Groups', category: 'addi'))->href('addi/groups');
            $subnav[] = new NavItem()->label(t('Placements', category: 'addi'))->href('addi/placements');
        }

        if ($user?->can(self::PERMISSION_VIEW_REPORTS)) {
            $subnav[] = new NavItem()->label(t('Reports', category: 'addi'))->href('addi/reports');
        }

        if ($this->isPro() && $user?->can(self::PERMISSION_MANAGE_ADVERTISERS)) {
            $subnav[] = new NavItem()->label(t('Advertisers', category: 'addi'))->href('addi/advertisers');
        }

        if ($user?->isAdmin()) {
            $subnav[] = new NavItem()->label(t('Settings', category: 'addi'))->href('settings/plugins/addi');
        }

        return $item->subnav($subnav);
    }

    /**
     * Applies the nav label and icon from settings. Craft's own Settings → Control Panel
     * Navigation can rename and re-icon any item too, and an override made there wins.
     */
    public function customiseNavItem(NavItem $item, Settings $settings): NavItem
    {
        $label = trim((string) $settings->navLabel);

        if ($label !== '') {
            $item->label($label);
        }

        $svg = trim((string) $settings->navIconSvg);
        $icon = trim((string) $settings->navIcon);

        try {
            if ($svg !== '') {
                // Pasted markup is drawn into every CP page, so it is always sanitised.
                $sanitised = Html::svg($svg, sanitize: true, namespace: true);

                if ($sanitised !== '') {
                    return $item->iconSvg($sanitised)->icon(null);
                }
            }

            if ($icon !== '') {
                return IconSets::parse($icon) !== null
                    ? $item->iconSvg(Icons::svg($icon))->icon(null)
                    : $item->icon($icon)->iconSvg(null);
            }
        } catch (Throwable) {
            // A bad icon setting must never take the nav down; fall back to Addi's mark.
        }

        return $item;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $isPro = $this->isPro();
        $settings = $this->getSettings();
        $pro = static fn (string $label): string => $isPro ? $label : $label.' '.t('(Pro)', category: 'addi');
        $options = static fn (array $map): array => array_map(
            static fn (string $value, string $label) => ['label' => $label, 'value' => $value],
            array_keys($map),
            array_values($map),
        );

        $nodes = [
            Heading::make('addi-delivery', t('Delivery', category: 'addi')),
            Field::make(t('Show ads', category: 'addi'), Lightswitch::make('enabled'))
                ->instructions(t('The master switch for everything Addi writes into front-end pages.', category: 'addi')),
            Field::make(t('Automatic placements', category: 'addi'), Lightswitch::make('autoInject'))
                ->instructions(t('Splice automatic placements, and the small script that draws ads, into every page. Off, templates print placements themselves and add {twig} (Twig) or {blade} (Blade) before `</body>`.', ['twig' => '`{{ craft.addi.runtime() }}`', 'blade' => '`@addiRuntime`'], category: 'addi')),
            Field::make(t('Delivery', category: 'addi'), Choice::make('deliveryMode')->options($options([
                Settings::DELIVERY_CLIENT => t('Client — cache-safe, every eligible ad in the page', category: 'addi'),
                Settings::DELIVERY_SERVER => $pro(t('Server — an uncached request per slot', category: 'addi')),
            ])))->instructions(t('Client delivery puts every eligible ad in the page and lets the visitor’s browser choose — rotation and counting stay right behind any page cache. Server delivery asks an uncached endpoint per slot: exact booked caps and signed-in/group/country targeting, at the cost of a request per slot.', category: 'addi')),
            Field::make(t('Content container', category: 'addi'), Text::make('contentSelector')->placeholder('main'))
                ->instructions(t('Where before/after-content and after-paragraph placements look for the article, unless a placement names its own: a tag (`main`), `#id`, `.class`, `tag.class` or `[data-attribute]`.', category: 'addi')),
            Field::make(t('Never inject on', category: 'addi'), Textarea::make('excludeUris')->rows(3)->monospace())
                ->instructions(t('URIs, one per line, `*` as a wildcard.', category: 'addi')),
            Field::make(t('Ad label', category: 'addi'), Text::make('adLabel'))
                ->instructions(t('Shown above every ad, unless a placement says otherwise. Blank for none.', category: 'addi')),

            Heading::make('addi-tracking', t('Tracking', category: 'addi')),
            Field::make(t('Count impressions', category: 'addi'), Lightswitch::make('trackImpressions')),
            Field::make(t('Count clicks', category: 'addi'), Lightswitch::make('trackClicks'))
                ->instructions(t('Clicks go through a signed redirect that only ever sends people to the ad’s own link.', category: 'addi')),
            Field::make(t('An impression counts', category: 'addi'), Choice::make('impressionTrigger')->options($options([
                Settings::TRIGGER_VISIBLE => t('When half the ad has been in view for a second (IAB)', category: 'addi'),
                Settings::TRIGGER_RENDER => t('As soon as the ad is drawn', category: 'addi'),
            ]))),
            Field::make(t('Ignore robots', category: 'addi'), Lightswitch::make('ignoreBots')),
            Field::make(t('Robot user agents', category: 'addi'), Textarea::make('botUserAgents')->rows(5)->monospace())
                ->instructions(t('A user agent containing any of these is not counted. One per line.', category: 'addi')),
            Field::make(t('Signed-in users', category: 'addi'), Choice::make('ignoreUsers')->options($options([
                Settings::USERS_IGNORE_ADMINS => t('Don’t count admins', category: 'addi'),
                Settings::USERS_IGNORE_ALL => t('Don’t count anyone signed in', category: 'addi'),
                Settings::USERS_COUNT => t('Count everyone', category: 'addi'),
            ])))->instructions(t('Checked only when the request carries a session cookie, so anonymous visitors never have a session started.', category: 'addi')),
            Field::make(t('Repeat clicks ignored for', category: 'addi'), Number::make('clickDedupeSeconds')->min(0)->max(86400)->suffix(t('seconds', category: 'addi')))
                ->instructions(t('From the same address and browser.', category: 'addi')),
            Field::make(t('Repeat impressions ignored for', category: 'addi'), Number::make('impressionDedupeSeconds')->min(0)->max(86400)->suffix(t('seconds', category: 'addi')))
                ->instructions(t('The same ad in the same slot, reported again by the same address and browser, counts once.', category: 'addi')),
            Field::make(t('Hits per address per minute', category: 'addi'), Number::make('rateLimit')->min(0)->max(100000))
                ->instructions(t('0 for no limit.', category: 'addi')),
            Field::make(t('Keep daily figures for', category: 'addi'), Number::make('retentionDays')->min(0)->suffix(t('days', category: 'addi')))
                ->instructions(t('0 keeps them forever. Lifetime totals are always kept.', category: 'addi')),

            Heading::make('addi-consent', t('Consent', category: 'addi')),
        ];

        if (app(Consent::class)->tossIsActive()) {
            $nodes[] = Callout::make('addi-toss', t('Toss is installed and its consent kit is on, so “Automatic” listens to Toss.', category: 'addi'));
        }

        array_push($nodes,
            Field::make(t('Consent comes from', category: 'addi'), Choice::make('consentMode')->options($options([
                Settings::CONSENT_AUTO => t('Automatic (Toss when installed, otherwise not needed)', category: 'addi'),
                Settings::CONSENT_OFF => t('Not needed — show every ad', category: 'addi'),
                Settings::CONSENT_TOSS => t('Toss', category: 'addi'),
                Settings::CONSENT_TCF => t('An IAB TCF consent platform (__tcfapi)', category: 'addi'),
                Settings::CONSENT_COOKIE => t('A cookie', category: 'addi'),
                Settings::CONSENT_MANUAL => t('My own script (Addi.consent())', category: 'addi'),
            ]))),
            Field::make(t('Cookie name', category: 'addi'), Text::make('consentCookieName'))
                ->instructions(t('For the cookie source.', category: 'addi')),
            Field::make(t('Granted when its value contains', category: 'addi'), Text::make('consentCookieValue'))
                ->instructions(t('Blank: the cookie existing is enough.', category: 'addi')),

            Heading::make('addi-networks', t('Networks', category: 'addi')),
            Field::make(t('AdSense publisher ID', category: 'addi'), Text::make('adsensePublisherId')->placeholder('ca-pub-…'))
                ->instructions(t('Like `ca-pub-1234567890123456`, or an environment variable. Used by AdSense ads (Pro) and the ads.txt line.', category: 'addi')),
            Field::make(t('Google Ad Manager network code', category: 'addi'), Text::make('gamNetworkCode'))
                ->instructions(t('Or an environment variable.', category: 'addi')),

            Heading::make('addi-adstxt', t('ads.txt', category: 'addi')),
        );

        $adsTxt = app(AdsTxt::class);

        if ($adsTxt->staticFileExists()) {
            $nodes[] = Callout::make('addi-adstxt-shadowed', t('There is an ads.txt file in the web root. The web server answers with it, not with these settings — delete it to use these.', category: 'addi'))->variant('warning');
        }

        $problems = $adsTxt->problems($settings->adsTxt);

        if ($problems !== []) {
            $lines = array_map(static fn (int $n, string $line) => t('Line {n}: {line}', ['n' => $n, 'line' => $line], category: 'addi'), array_keys($problems), $problems);
            $nodes[] = Callout::make('addi-adstxt-problems', t('These lines don’t look like ads.txt records: {lines}', ['lines' => implode('; ', $lines)], category: 'addi'))->variant('warning');
        }

        array_push($nodes,
            Field::make(t('Serve /ads.txt', category: 'addi'), Lightswitch::make('adsTxtEnabled')),
            Field::make(t('Contents', category: 'addi'), Textarea::make('adsTxt')->rows(6)->monospace())
                ->instructions(t('One seller per line: `domain, publisher ID, DIRECT|RESELLER, certification ID`.', category: 'addi')),
            Field::make(t('Add the AdSense line automatically', category: 'addi'), Lightswitch::make('adsTxtAutoAdsense'))
                ->instructions(t('From the publisher ID above, when the file doesn’t already list it.', category: 'addi')),

            Heading::make('addi-pro', $pro(t('Pro', category: 'addi'))),
            Field::make(t('Lazy-load slots', category: 'addi'), Lightswitch::make('lazyLoad'))
                ->instructions(t('Draw a slot only as it nears the screen — its impression, and any network script, wait too.', category: 'addi')),
            Field::make(t('Start loading this far below the screen', category: 'addi'), Number::make('lazyMargin')->min(0)->max(5000)->suffix(t('pixels', category: 'addi'))),
            Field::make(t('Detect ad blockers', category: 'addi'), Lightswitch::make('adblockDetection'))
                ->instructions(t('When one is detected, placements with a fallback show it instead.', category: 'addi')),
            Field::make(t('Country header', category: 'addi'), Text::make('countryHeader'))
                ->instructions(t('The request header your CDN puts the visitor’s country in (Cloudflare: `CF-IPCountry`; CloudFront: `CloudFront-Viewer-Country`).', category: 'addi')),
            Field::make(t('Geo database', category: 'addi'), Text::make('geoDatabasePath'))
                ->instructions(t('A MaxMind `.mmdb` file (GeoLite2 or GeoIP2, City or Country), used when the CDN header is missing, and for regions. Blank uses `storage/addi/GeoLite2-City.mmdb`, which `php artisan addi:geo:update` writes. Addresses are looked up in memory and never stored.', category: 'addi')),
        );

        if ($isPro) {
            $status = app(Geo::class)->status();
            $nodes[] = $status['ok']
                ? Callout::make('addi-geo', t('Using {path} ({type}, built {date}).', ['path' => (string) $status['path'], 'type' => (string) $status['type'], 'date' => $status['built']?->format('Y-m-d') ?? '?'], category: 'addi'))
                : Callout::make('addi-geo', t('No geo database yet: {error}', ['error' => (string) $status['error']], category: 'addi'))->variant('warning');
        }

        array_push($nodes,
            Field::make(t('MaxMind account ID', category: 'addi'), Text::make('maxmindAccountId'))
                ->instructions(t('For `addi:geo:update`. Use an environment variable.', category: 'addi')),
            Field::make(t('MaxMind licence key', category: 'addi'), Text::make('maxmindLicenseKey'))
                ->instructions(t('For `addi:geo:update`. Use an environment variable.', category: 'addi')),

            Heading::make('addi-advertisers', $pro(t('Advertisers', category: 'addi'))),
            Field::make(t('Report email sender name', category: 'addi'), Text::make('reportFromName'))
                ->instructions(t('The name advertiser report emails come from. Blank uses the system email settings.', category: 'addi')),
            Callout::make('addi-packages', t('Selling ad packages through Commerce comes to Addi for Craft 6 once Commerce for Craft 6 is available. Packages and bought ads from Addi 5 are kept.', category: 'addi')),

            Heading::make('addi-nav', t('Control panel', category: 'addi'))
                ->description(t('How Addi appears in the control panel’s sidebar. An override set in Settings → Control Panel Navigation takes precedence over these.', category: 'addi')),
            Field::make(t('Sidebar label', category: 'addi'), Text::make('navLabel')->placeholder(t('Ads', category: 'addi'))),
            Field::make(t('Sidebar icon', category: 'addi'), IconPicker::make('navIcon')->sets('*'))
                ->instructions(t('Leave empty for Addi’s own mark.', category: 'addi')),
            Field::make(t('Custom SVG icon', category: 'addi'), Textarea::make('navIconSvg')->rows(4)->monospace())
                ->instructions(t('Optional. Paste an `<svg>` element to use instead of the icon above. It’s sanitised before it’s drawn.', category: 'addi')),
        );

        return Ui::make($nodes);
    }

    /**
     * Take Addi's configuration with it — the migration drops the tables, but project config would
     * otherwise keep every group and placement, and a reinstall would come back with placements
     * pointing at nothing.
     */
    #[Override]
    protected function afterUninstall(): void
    {
        ProjectConfig::remove('addi', 'Remove the Addi configuration');
    }

    private function registerProjectConfig(): void
    {
        $groups = $this->app->make(Groups::class);
        $placements = $this->app->make(Placements::class);

        ProjectConfig::onAdd(Groups::CONFIG_KEY.'.{uid}', $groups->handleChanged(...))
            ->onUpdate(Groups::CONFIG_KEY.'.{uid}', $groups->handleChanged(...))
            ->onRemove(Groups::CONFIG_KEY.'.{uid}', $groups->handleDeleted(...))
            ->onAdd(Placements::CONFIG_KEY.'.{uid}', $placements->handleChanged(...))
            ->onUpdate(Placements::CONFIG_KEY.'.{uid}', $placements->handleChanged(...))
            ->onRemove(Placements::CONFIG_KEY.'.{uid}', $placements->handleChanged(...));

        Event::listen(ProjectConfigRebuilt::class, function (ProjectConfigRebuilt $event) use ($groups, $placements): void {
            $groupConfig = [];

            foreach ($groups->getAllGroups() as $group) {
                $groupConfig[(string) $group->uid] = $group->getConfig();
            }

            $placementConfig = [];

            foreach ($placements->getAllPlacements() as $placement) {
                $placementConfig[(string) $placement->uid] = $placement->getConfig();
            }

            $event->config['addi']['groups'] = $groupConfig;
            $event->config['addi']['placements'] = $placementConfig;
        });
    }

    /**
     * One template API for both engines: `craft.addi` / `addi` in Twig, `$craft->addi()` /
     * `$addi` and `@addi…` directives in Blade, and the `|addiContent` filter.
     */
    private function registerTemplates(): void
    {
        CraftVariable::macro('addi', fn () => app(AddiVariable::class));

        Event::listen(TemplateGlobalsResolving::class, function (TemplateGlobalsResolving $event): void {
            $event->globals['addi'] = app(AddiVariable::class);
        });

        Event::listen(TwigCreated::class, function (TwigCreated $event): void {
            if (! $event->twig->hasExtension(AddiTwigExtension::class)) {
                $event->twig->addExtension(new AddiTwigExtension);
            }
        });

        $this->callAfterResolving('blade.compiler', fn () => BladeDirectives::register());
    }
}
