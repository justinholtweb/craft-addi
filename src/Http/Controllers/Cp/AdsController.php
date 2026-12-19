<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers\Cp;

use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\AssetSelect;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\DateTime;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Advertisers;
use JustinHoltWeb\Addi\Services\Consent;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Renderer;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * The ad edit screen. The index is Craft's own element index (`routes/cp.php`).
 *
 * Thin on purpose: the rules that matter — who may write code, purification, URL safety — are in
 * the element's validation, so they hold for every save path and not just this one.
 */
class AdsController
{
    use RespondsWithFlash;

    public function __construct(private readonly Ads $ads) {}

    public function create(Request $request): CpScreenResponse
    {
        abort_unless($this->user()->can(Plugin::PERMISSION_MANAGE_ADS), 403);

        $ad = new Ad;
        $type = (string) $request->query('type', Ad::TYPE_IMAGE);
        $ad->type = in_array($type, Ad::TYPES, true) ? $type : Ad::TYPE_IMAGE;
        $ad->consent = Ad::defaultConsentFor($ad->type);
        $ad->enabled = true;

        return $this->screen($ad, $this->values($ad));
    }

    public function edit(int $adId): CpScreenResponse
    {
        $ad = $this->ads->getAdById($adId) ?? abort(404, 'Ad not found');

        return $this->screen($ad, $this->values($ad));
    }

    /** Rebuilds the form when the type or a targeting choice changes. */
    public function refresh(Request $request): JsonResponse
    {
        $values = (array) $request->input('values', []);
        $id = Forms::firstId($values['adId'] ?? null);
        $ad = $id ? ($this->ads->getAdById($id) ?? new Ad) : new Ad;
        $ad->type = in_array($values['type'] ?? null, Ad::TYPES, true) ? (string) $values['type'] : $ad->type;

        return response()->json([
            'ui' => app(UiResolver::class)->resolve($this->formUi($ad, $values), new UiContext(values: $values, refreshable: true)),
        ]);
    }

    public function save(Request $request): Response
    {
        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        $user = $this->user();
        $adId = Forms::firstId($request->input('adId'));
        $ad = $adId ? ($this->ads->getAdById($adId) ?? abort(404, 'Ad not found')) : new Ad;
        $previousType = $ad->id ? $ad->type : null;

        $ad->title = (string) ($request->input('title') ?? $ad->title);
        $ad->handle = $request->has('handle') ? trim((string) $request->input('handle')) : $ad->handle;

        if ($ad->handle === '' && (string) $ad->title !== '') {
            $ad->handle = $this->ads->newHandleFor((string) $ad->title);
        }

        $ad->type = (string) ($request->input('type') ?? $ad->type);
        $ad->enabled = $request->has('enabled') ? $request->boolean('enabled') : $ad->enabled;
        $ad->url = $request->has('url') ? $request->input('url') : $ad->url;
        $ad->newWindow = $request->has('newWindow') ? $request->boolean('newWindow') : $ad->newWindow;
        $ad->rel = $request->has('rel') ? (string) $request->input('rel') : $ad->rel;
        $ad->consent = $request->has('consent') ? (string) $request->input('consent') : $ad->consent;
        $ad->weight = Forms::int($request->input('weight'), $ad->weight);
        $ad->notes = $request->has('notes') ? $request->input('notes') : $ad->notes;
        $ad->altText = $request->has('altText') ? $request->input('altText') : $ad->altText;
        $ad->width = $request->has('width') ? Forms::nullableInt($request->input('width')) : $ad->width;
        $ad->height = $request->has('height') ? Forms::nullableInt($request->input('height')) : $ad->height;

        if ($request->has('assetId')) {
            $ad->assetId = Forms::firstId($request->input('assetId'));
        }

        if ($request->has('html')) {
            $ad->html = (string) $request->input('html');
        }

        // Only read when posted: an editor without the code permission is shown the code read-only
        // and posts nothing, so the stored code is untouched and the "trust by diff" check passes.
        if ($request->has('code')) {
            $ad->code = (string) $request->input('code');
        }

        if (is_array($settings = $request->input('settings'))) {
            $ad->setSettings($settings);
        }

        if ($request->has('startDate')) {
            $ad->startDate = Forms::postedDate($request->input('startDate'));
        }

        if ($request->has('endDate')) {
            $ad->endDate = Forms::postedDate($request->input('endDate'));
        }

        if (Edition::allowsCampaigns($isPro)) {
            $ad->maxImpressions = $request->has('maxImpressions') ? Forms::nullableInt($request->input('maxImpressions')) : $ad->maxImpressions;
            $ad->maxClicks = $request->has('maxClicks') ? Forms::nullableInt($request->input('maxClicks')) : $ad->maxClicks;
            $ad->advertiserId = $request->has('advertiserId') ? Forms::nullableInt($request->input('advertiserId')) : $ad->advertiserId;
        }

        $ad->setTargeting(Forms::mergeTargeting($ad->getTargeting(), $request->input('targeting'), $isPro));

        if (is_array($rows = $request->input('groupRows'))) {
            $groups = app(Groups::class);
            $weights = [];

            foreach ($rows as $row) {
                if (is_array($row) && ! empty($row['on']) && is_string($row['uid'] ?? null) && $groups->getGroupByUid($row['uid'])) {
                    $weights[$row['uid']] = Forms::int($row['weight'] ?? null, $ad->weight);
                }
            }

            $ad->setGroupWeights($weights);
        }

        if (! $isPro && $ad->isNetwork() && $previousType !== $ad->type) {
            throw ValidationException::withMessages([
                'type' => [t('AdSense and Google Ad Manager ads need Addi Pro. Paste the network’s code into a code ad instead.', category: 'addi')],
            ]);
        }

        abort_unless($ad->canSave($user), 403, 'You may not save this ad.');

        if (! Elements::saveElement($ad)) {
            throw ValidationException::withMessages($ad->errors()->getMessages() ?: [
                'title' => [t('Couldn’t save the ad.', category: 'addi')],
            ]);
        }

        return $this->asSuccess(t('Ad saved.', category: 'addi'), redirect: (string) $ad->getCpEditUrl());
    }

    public function destroy(int $adId): Response
    {
        $ad = $this->ads->getAdById($adId) ?? abort(404, 'Ad not found');

        Elements::deleteElement($ad);

        return $this->asSuccess(t('Ad deleted.', category: 'addi'), redirect: cp_url('addi/ads'));
    }

    // -------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $values
     */
    private function screen(Ad $ad, array $values): CpScreenResponse
    {
        $user = $this->user();
        $title = $ad->id ? $ad->getUiLabel() : t('New ad', category: 'addi');
        $context = new UiContext(values: $values, refreshable: true);
        $canSave = $user->can(Plugin::PERMISSION_MANAGE_ADS) && ($ad->id || $ad->canSave($user));

        $response = new CpScreenResponse()
            ->title($title)
            ->crumbs([
                new ActionItem()->label(t('Ads', category: 'addi'))->href(cp_url('addi/ads')),
            ])
            ->redirectUrl(cp_url('addi/ads'));

        $props = [
            'refreshUrl' => cp_url('addi/ads/ui'),
            'sidebarUi' => app(UiResolver::class)->resolve($this->sidebarUi($ad), $context),
        ];

        if ($canSave) {
            $props['submit'] = ['method' => 'post', 'url' => cp_url('addi/ads')];
        }

        $response->ui($this->formUi($ad, $values), $context, $props);

        if ($ad->id && $user->can(Plugin::PERMISSION_VIEW_REPORTS)) {
            $response->addAltAction(t('View report', category: 'addi'), ['href' => cp_url('addi/reports/ads/'.$ad->id)]);
        }

        if ($ad->id && $user->can(Plugin::PERMISSION_DELETE_ADS)) {
            $response->addAltAction(t('Delete ad', category: 'addi'), [
                'action' => [
                    'type' => 'http',
                    'method' => 'DELETE',
                    'url' => cp_url('addi/ads/'.$ad->id),
                    'confirm' => t('Are you sure you want to delete “{name}”?', ['name' => $ad->getUiLabel()], category: 'addi'),
                ],
            ]);
        }

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Ad $ad): array
    {
        $groupRows = [];
        $weights = $ad->getGroupWeights();

        foreach (app(Groups::class)->getAllGroups() as $group) {
            $groupRows[] = [
                'name' => $group->name,
                'uid' => $group->uid,
                'on' => array_key_exists((string) $group->uid, $weights),
                'weight' => (string) ($weights[(string) $group->uid] ?? $ad->weight),
            ];
        }

        $settings = $ad->getSettings();

        return [
            'adId' => $ad->id ? (string) $ad->id : '',
            'enabled' => $ad->enabled,
            'title' => (string) $ad->title,
            'handle' => $ad->handle,
            'type' => $ad->type,
            'url' => (string) $ad->url,
            'newWindow' => $ad->newWindow,
            'rel' => $ad->rel,
            'assetId' => $ad->assetId ? [$ad->assetId] : [],
            'altText' => (string) $ad->altText,
            'width' => $ad->width !== null ? (string) $ad->width : '',
            'height' => $ad->height !== null ? (string) $ad->height : '',
            'html' => (string) $ad->html,
            'code' => (string) $ad->code,
            'settings' => [
                'slot' => (string) ($settings['slot'] ?? ''),
                'format' => (string) ($settings['format'] ?? 'auto'),
                'fullWidth' => (bool) ($settings['fullWidth'] ?? false),
                'unitPath' => (string) ($settings['unitPath'] ?? ''),
                'sizes' => (string) ($settings['sizes'] ?? ''),
            ],
            'consent' => $ad->consent,
            'weight' => (string) $ad->weight,
            'startDate' => Forms::dateValue($ad->startDate),
            'endDate' => Forms::dateValue($ad->endDate),
            'maxImpressions' => $ad->maxImpressions !== null ? (string) $ad->maxImpressions : '',
            'maxClicks' => $ad->maxClicks !== null ? (string) $ad->maxClicks : '',
            'advertiserId' => $ad->advertiserId !== null ? (string) $ad->advertiserId : '',
            'notes' => (string) $ad->notes,
            'groupRows' => $groupRows,
            'targeting' => Forms::targetingValues($ad->getTargeting()),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function formUi(Ad $ad, array $values): Ui
    {
        $plugin = Plugin::getInstance();
        $isPro = $plugin->isPro();
        $user = $this->user();
        $type = in_array($values['type'] ?? null, Ad::TYPES, true) ? (string) $values['type'] : $ad->type;
        $is = static fn (string ...$types): bool => in_array($type, $types, true);
        $canWriteCode = $user->can(Plugin::PERMISSION_CODE_ADS);
        $pages = (string) ($values['targeting']['pages'] ?? 'all');

        $nodes = [
            HiddenField::make('adId'),
        ];

        if ($ad->id && ! $isPro && $ad->usesPro()) {
            $nodes[] = Callout::make('addi-paused', t('This ad uses Pro features (a network type or visitor targeting), so it is paused on Addi Lite. Nothing has been lost: it serves again under Pro.', category: 'addi'))->variant('warning');
        }

        if ($ad->id && ! app(Renderer::class)->isRenderable($ad)) {
            $nodes[] = Callout::make('addi-unrenderable', t('This ad can’t be drawn yet — it is missing its image, its markup, or the network ID in settings — so it is left out of rotation.', category: 'addi'))->variant('warning');
        }

        array_push($nodes,
            Field::make(t('Title', category: 'addi'), Text::make('title'))->required(),
            Field::make(t('Handle', category: 'addi'), Text::make('handle')->monospace())
                ->instructions(t('Lowercase letters, numbers and hyphens. Left blank, it’s made from the title.', category: 'addi')),
            Field::make(t('Type', category: 'addi'), Choice::make('type')->options(Forms::options(Ad::typeOptions()))->reactive()),
            Field::make(t('Link', category: 'addi'), Text::make('url')->placeholder('https://'))
                ->instructions($is(Ad::TYPE_HTML, Ad::TYPE_CODE)
                    ? t('Where `{url}` in the markup goes. A full http(s) URL or a path on this site. With click tracking on, `{url}` becomes Addi’s signed redirect to it.', category: 'addi')
                    : t('A full http(s) URL or a path on this site.', category: 'addi'))
                ->visible($is(Ad::TYPE_IMAGE, Ad::TYPE_HTML, Ad::TYPE_CODE)),
            Field::make(t('Open in a new window', category: 'addi'), Lightswitch::make('newWindow'))->visible($is(Ad::TYPE_IMAGE, Ad::TYPE_HTML)),
            Field::make(t('Link rel', category: 'addi'), Text::make('rel'))
                ->instructions(t('`sponsored` tells search engines it’s paid.', category: 'addi'))
                ->visible($is(Ad::TYPE_IMAGE)),
            Field::make(t('Image', category: 'addi'), AssetSelect::make('assetId')->elementType(Asset::class)->single())
                ->visible($is(Ad::TYPE_IMAGE)),
            Field::make(t('Alt text', category: 'addi'), Text::make('altText'))
                ->instructions(t('Blank uses the image’s own alt text.', category: 'addi'))
                ->visible($is(Ad::TYPE_IMAGE)),
            Field::make(t('Width', category: 'addi'), Number::make('width')->min(1)->max(10000)->suffix('px'))
                ->visible($is(Ad::TYPE_IMAGE, Ad::TYPE_ADSENSE)),
            Field::make(t('Height', category: 'addi'), Number::make('height')->min(1)->max(10000)->suffix('px'))
                ->visible($is(Ad::TYPE_IMAGE, Ad::TYPE_ADSENSE)),
            Field::make(t('Content', category: 'addi'), Textarea::make('html')->rows(8)->monospace())
                ->instructions(t('HTML. Cleaned when saved: no scripts, event handlers, iframes or forms. Write `{url}` where the tracked link goes.', category: 'addi'))
                ->visible($is(Ad::TYPE_HTML)),
        );

        if ($is(Ad::TYPE_CODE)) {
            if ($canWriteCode) {
                $nodes[] = Field::make(t('Code', category: 'addi'), Textarea::make('code')->rows(10)->monospace())
                    ->instructions(t('Written into the page as it is — scripts included. `{url}` becomes the tracked link.', category: 'addi'))
                    ->warning(t('Anything here runs on every page this ad shows on.', category: 'addi'));
            } else {
                $nodes[] = TemplateContent::make('addi-code-readonly', '<p>'.e(t('Only people who may write code ads can change this code. You can still change everything else.', category: 'addi')).'</p><pre><code>'.e((string) $ad->code).'</code></pre>');
            }
        }

        if ($is(Ad::TYPE_ADSENSE, Ad::TYPE_GAM) && ! $isPro) {
            $nodes[] = Callout::make('addi-network-pro', t('AdSense and Google Ad Manager ads need Addi Pro. Paste the network’s code into a code ad instead.', category: 'addi'))->variant('warning');
        }

        array_push($nodes,
            Field::make(t('Ad slot', category: 'addi'), Text::make(['settings', 'slot'])->placeholder('1234567890'))
                ->instructions(t('From AdSense → Ads → By ad unit. The publisher ID comes from settings.', category: 'addi'))
                ->visible($is(Ad::TYPE_ADSENSE)),
            Field::make(t('Format', category: 'addi'), Choice::make(['settings', 'format'])->options(Forms::options([
                'auto' => t('Responsive (auto)', category: 'addi'),
                'fixed' => t('Fixed size', category: 'addi'),
                'fluid' => t('Fluid (in-feed / in-article)', category: 'addi'),
                'rectangle' => t('Rectangle', category: 'addi'),
                'horizontal' => t('Horizontal', category: 'addi'),
                'vertical' => t('Vertical', category: 'addi'),
            ])))->visible($is(Ad::TYPE_ADSENSE)),
            Field::make(t('Full-width on mobile', category: 'addi'), Lightswitch::make(['settings', 'fullWidth']))->visible($is(Ad::TYPE_ADSENSE)),
            Field::make(t('Ad unit path', category: 'addi'), Text::make(['settings', 'unitPath'])->placeholder('/1234567/homepage_top'))
                ->instructions(t('A full path, or just the unit code to use the network code from settings.', category: 'addi'))
                ->visible($is(Ad::TYPE_GAM)),
            Field::make(t('Sizes', category: 'addi'), Text::make(['settings', 'sizes'])->placeholder('300x250, 728x90'))
                ->visible($is(Ad::TYPE_GAM)),
            Field::make(t('Needs consent for', category: 'addi'), Choice::make('consent')->options(Forms::options(Consent::categoryOptions())))
                ->instructions(t('An ad that needs consent waits for it in the visitor’s browser; until then the slot falls through to the next ad, usually a house ad.', category: 'addi')),

            Heading::make('addi-schedule', t('Schedule', category: 'addi')),
            Field::make(t('Start', category: 'addi'), DateTime::make('startDate'))
                ->instructions(t('Blank: as soon as it’s enabled.', category: 'addi')),
            Field::make(t('End', category: 'addi'), DateTime::make('endDate'))
                ->instructions(t('Blank: until it’s disabled.', category: 'addi')),
        );

        if (Edition::allowsCampaigns($isPro)) {
            $advertisers = [['label' => t('None', category: 'addi'), 'value' => '']];

            foreach (app(Advertisers::class)->getAllAdvertisers() as $advertiser) {
                $advertisers[] = ['label' => $advertiser->name, 'value' => (string) $advertiser->id];
            }

            array_push($nodes,
                Field::make(t('Booked impressions', category: 'addi'), Number::make('maxImpressions')->min(1))
                    ->instructions(t('Stops serving once reached. Blank for no cap.', category: 'addi')),
                Field::make(t('Booked clicks', category: 'addi'), Number::make('maxClicks')->min(1))
                    ->instructions(t('Stops serving once reached. Blank for no cap.', category: 'addi')),
                Field::make(t('Advertiser', category: 'addi'), Choice::make('advertiserId')->options($advertisers)),
            );
        } else {
            $nodes[] = Callout::make('addi-campaigns-pro', t('Booked impression and click caps, and advertisers, need Addi Pro.', category: 'addi'));
        }

        $nodes[] = Heading::make('addi-groups', t('Groups', category: 'addi'));

        if (($values['groupRows'] ?? []) === []) {
            $nodes[] = MarkdownContent::make('addi-no-groups', t('No groups yet. An administrator can add them under Ads → Groups.', category: 'addi'));
        } else {
            $nodes[] = Field::make(t('In groups', category: 'addi'), TableControl::make('groupRows')
                ->columns([
                    'name' => ['heading' => t('Group', category: 'addi'), 'type' => 'heading'],
                    'on' => ['heading' => t('Member', category: 'addi'), 'type' => 'lightswitch'],
                    'weight' => ['heading' => t('Weight', category: 'addi'), 'type' => 'number'],
                    'uid' => ['heading' => '', 'type' => 'hidden'],
                ])
                ->allowAdd(false)
                ->allowDelete(false)
                ->allowReorder(false))
                ->instructions(t('A bigger weight shows more often. A group’s own order and weights can also be set on the group.', category: 'addi'));
        }

        array_push($nodes, ...Forms::targetingNodes($isPro, $pages));

        array_push($nodes,
            Heading::make('addi-defaults', t('Other', category: 'addi')),
            Field::make(t('Default weight', category: 'addi'), Number::make('weight')->min(0)->max(1000))
                ->instructions(t('The weight the ad starts with when it joins a group.', category: 'addi')),
            Field::make(t('Notes', category: 'addi'), Textarea::make('notes')->rows(3)),
        );

        return Ui::make($nodes);
    }

    private function sidebarUi(Ad $ad): Ui
    {
        $nodes = [
            Field::make(t('Enabled', category: 'addi'), Lightswitch::make('enabled')),
        ];

        if ($ad->id) {
            $status = Ad::statuses()[$ad->getStatus()]['label'] ?? (string) $ad->getStatus();
            $lines = [
                '**'.t('Status', category: 'addi').':** '.$status,
                '**'.t('Schedule', category: 'addi').':** '.$ad->getScheduleSummary(),
                '**'.t('Impressions', category: 'addi').':** '.number_format($ad->totalImpressions),
                '**'.t('Clicks', category: 'addi').':** '.number_format($ad->totalClicks).' ('.$ad->getCtrLabel().')',
                '**'.t('Booked', category: 'addi').':** '.$ad->getCapsSummary(),
            ];
            $nodes[] = MarkdownContent::make('addi-ad-meta', implode("  \n", $lines));

            $renderer = app(Renderer::class);

            if (in_array($ad->type, [Ad::TYPE_IMAGE, Ad::TYPE_HTML], true) && $renderer->isRenderable($ad)) {
                // Sanitised by the Ui (not `trusted()`): a preview never runs anything.
                $nodes[] = Heading::make('addi-preview', t('Preview', category: 'addi'));
                $nodes[] = TemplateContent::make('addi-preview-html', $renderer->creative($ad, (int) Sites::getPrimarySite()->id));
            }
        }

        return Ui::make($nodes);
    }

    private function user(): User
    {
        return currentUserElement() ?? abort(403);
    }
}
