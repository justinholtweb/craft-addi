<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ElementSelect;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Groups;
use JustinHoltWeb\Addi\Services\Placements;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Placements. Project config, so administrators only (the route group), and saving only where
 * admin changes are allowed.
 */
class PlacementsController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly Placements $placements,
        private readonly Groups $groups,
        private readonly Ads $ads,
    ) {}

    public function index(): CpScreenResponse
    {
        $readOnly = ! Cms::config()->allowAdminChanges;
        $isPro = Plugin::getInstance()->isPro();
        $rows = [];

        foreach ($this->placements->getAllPlacements() as $placement) {
            $item = $this->itemLabel($placement->itemType, $placement->itemUid);
            $status = ! $placement->enabled
                ? t('Disabled', category: 'addi')
                : (! $isPro && $placement->usesPro() ? t('Paused on Lite', category: 'addi') : t('On', category: 'addi'));

            $row = [
                'id' => $placement->uid,
                'name' => ['html' => Html::a(e($placement->name), cp_url('addi/placements/'.$placement->uid))],
                'handle' => ['html' => Html::tag('code', e($placement->handle))],
                'type' => $placement->typeLabel(),
                'item' => $item ?? t('(missing)', category: 'addi'),
                'status' => $status,
            ];

            if (! $readOnly) {
                $row['_deleteUrl'] = cp_url('addi/placements/'.$placement->uid);
                $row['_deleteConfirmMessage'] = t('Delete “{name}”? Its figures are kept, as “(deleted placement)”.', ['name' => $placement->name], category: 'addi');
            }

            $rows[] = $row;
        }

        $table = Table::make('addi-placements')
            ->columns([
                ['key' => 'name', 'label' => t('Name', category: 'addi'), 'width' => '2fr'],
                ['key' => 'handle', 'label' => t('Handle', category: 'addi')],
                ['key' => 'type', 'label' => t('Where', category: 'addi')],
                ['key' => 'item', 'label' => t('Shows', category: 'addi')],
                ['key' => 'status', 'label' => t('Status', category: 'addi')],
            ])
            ->rows($rows)
            ->emptyMessage(t('No placements yet.', category: 'addi'));

        if (! $readOnly) {
            $table->createAction(t('New placement', category: 'addi'), cp_url('addi/placements/new'))
                ->createActionInPageHeader()
                ->deletable();
        }

        return new CpScreenResponse()
            ->title(t('Placements', category: 'addi'))
            ->ui(Ui::make([$table]));
    }

    public function create(Request $request): CpScreenResponse
    {
        $placement = new Placement;
        $type = (string) $request->query('type', Placement::TYPE_MANUAL);
        $placement->type = in_array($type, Placement::TYPES, true) ? $type : Placement::TYPE_MANUAL;

        return $this->screen($placement, $this->values($placement));
    }

    public function edit(string $placementUid): CpScreenResponse
    {
        $placement = $this->placements->getPlacementByUid($placementUid) ?? abort(404, 'Placement not found');

        return $this->screen($placement, $this->values($placement));
    }

    public function refresh(Request $request): JsonResponse
    {
        $values = (array) $request->input('values', []);

        return response()->json([
            'ui' => app(UiResolver::class)->resolve($this->formUi($values), new UiContext(values: $values, refreshable: true)),
        ]);
    }

    public function save(Request $request): Response
    {
        abort_unless(Cms::config()->allowAdminChanges, 403, 'Administrative changes are disallowed in this environment.');

        $uid = $request->input('placementUid');
        $stored = is_string($uid) && $uid !== '' ? $this->placements->getPlacementByUid($uid) : null;

        if (is_string($uid) && $uid !== '' && $stored === null) {
            abort(404, 'Placement not found');
        }

        $placement = $stored ? clone $stored : new Placement;
        $previousType = $stored?->type;

        foreach (['name', 'handle', 'type', 'itemType', 'fallbackType', 'selector', 'stickyPosition', 'cssClass', 'trigger', 'layerPosition', 'peelCorner'] as $key) {
            if ($request->has($key)) {
                $placement->$key = trim((string) $request->input($key));
            }
        }

        foreach (['paragraph', 'minParagraphs', 'triggerDelay', 'triggerScroll', 'overlayHours', 'refreshSeconds', 'refreshMax'] as $key) {
            if (is_numeric($value = $request->input($key))) {
                $placement->$key = (int) $value;
            }
        }

        foreach (['enabled', 'fallbackToEnd', 'closeable'] as $key) {
            if ($request->has($key)) {
                $placement->$key = $request->boolean($key);
            }
        }

        if ($request->has('labelMode')) {
            $placement->label = match ((string) $request->input('labelMode')) {
                'none' => '',
                'custom' => (string) $request->input('label', ''),
                default => null,
            };
        }

        $placement->itemUid = $this->resolveItem($placement->itemType, $request->input('itemGroupUid'), $request->input('itemAdId'));
        $placement->fallbackUid = $this->resolveItem($placement->fallbackType, $request->input('fallbackGroupUid'), $request->input('fallbackAdId'));

        if (is_array($targeting = $request->input('targeting'))) {
            $placement->setTargeting(Forms::mergeTargeting($placement->getTargeting(), $targeting, true));
        }

        $proType = $placement->type === Placement::TYPE_STICKY || $placement->isOverlay();

        if (! Plugin::getInstance()->isPro() && $proType && $previousType !== $placement->type) {
            throw ValidationException::withMessages(['type' => [t('This kind of placement needs Addi Pro.', category: 'addi')]]);
        }

        if (! $this->placements->savePlacement($placement)) {
            throw ValidationException::withMessages(self::fieldErrors($placement->getErrors()));
        }

        return $this->asSuccess(t('Placement saved.', category: 'addi'), redirect: cp_url('addi/placements'));
    }

    public function destroy(string $placementUid): Response
    {
        abort_unless(Cms::config()->allowAdminChanges, 403, 'Administrative changes are disallowed in this environment.');

        $placement = $this->placements->getPlacementByUid($placementUid) ?? abort(404, 'Placement not found');
        $this->placements->deletePlacement($placement);

        return $this->asSuccess(t('Placement deleted.', category: 'addi'), redirect: cp_url('addi/placements'));
    }

    // -------------------------------------------------------------------------

    /**
     * `itemUid` is posted as a group choice or an ad select, so its errors belong there.
     *
     * @param  array<string, list<string>>  $errors
     * @return array<string, list<string>>
     */
    private static function fieldErrors(array $errors): array
    {
        if (isset($errors['itemUid'])) {
            $errors['itemGroupUid'] = $errors['itemUid'];
            $errors['itemAdId'] = $errors['itemUid'];
        }

        return $errors;
    }

    /**
     * @return array<string, mixed>
     */
    private function values(Placement $placement): array
    {
        $item = $placement->itemType === Placement::ITEM_AD && $placement->itemUid ? $this->ads->getAdByUid($placement->itemUid) : null;
        $fallback = $placement->fallbackType === Placement::ITEM_AD && $placement->fallbackUid ? $this->ads->getAdByUid($placement->fallbackUid) : null;

        return [
            'placementUid' => (string) $placement->uid,
            'name' => $placement->name,
            'handle' => $placement->handle,
            'type' => $placement->type,
            'enabled' => $placement->enabled,
            'itemType' => $placement->itemType,
            'itemGroupUid' => $placement->itemType === Placement::ITEM_GROUP ? (string) $placement->itemUid : '',
            'itemAdId' => $item ? [$item->id] : [],
            'fallbackType' => $placement->fallbackType,
            'fallbackGroupUid' => $placement->fallbackType === Placement::ITEM_GROUP ? (string) $placement->fallbackUid : '',
            'fallbackAdId' => $fallback ? [$fallback->id] : [],
            'selector' => $placement->selector,
            'paragraph' => (string) $placement->paragraph,
            'minParagraphs' => (string) $placement->minParagraphs,
            'fallbackToEnd' => $placement->fallbackToEnd,
            'stickyPosition' => $placement->stickyPosition,
            'closeable' => $placement->closeable,
            'trigger' => $placement->trigger,
            'triggerDelay' => (string) $placement->triggerDelay,
            'triggerScroll' => (string) $placement->triggerScroll,
            'layerPosition' => $placement->layerPosition,
            'peelCorner' => $placement->peelCorner,
            'overlayHours' => (string) $placement->overlayHours,
            'refreshSeconds' => (string) $placement->refreshSeconds,
            'refreshMax' => (string) $placement->refreshMax,
            'labelMode' => $placement->label === null ? 'inherit' : ($placement->label === '' ? 'none' : 'custom'),
            'label' => (string) $placement->label,
            'cssClass' => $placement->cssClass,
            'targeting' => Forms::targetingValues($placement->getTargeting()),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function screen(Placement $placement, array $values): CpScreenResponse
    {
        $readOnly = ! Cms::config()->allowAdminChanges;
        $title = $placement->uid ? $placement->name : t('New placement', category: 'addi');
        $context = new UiContext(values: $values, refreshable: ! $readOnly, mode: $readOnly ? ControlMode::ReadOnly : ControlMode::Editable);

        $response = new CpScreenResponse()
            ->title($title)
            ->crumbs([new ActionItem()->label(t('Placements', category: 'addi'))->href(cp_url('addi/placements'))])
            ->redirectUrl(cp_url('addi/placements'))
            ->ui($this->formUi($values, $placement), $context, $readOnly ? [] : [
                'submit' => ['method' => 'post', 'url' => cp_url('addi/placements')],
                'refreshUrl' => cp_url('addi/placements/ui'),
            ]);

        if ($placement->uid && ! $readOnly) {
            $response->addAltAction(t('Delete placement', category: 'addi'), [
                'action' => [
                    'type' => 'http',
                    'method' => 'DELETE',
                    'url' => cp_url('addi/placements/'.$placement->uid),
                    'confirm' => t('Delete “{name}”? Its figures are kept, as “(deleted placement)”.', ['name' => $placement->name], category: 'addi'),
                ],
            ]);
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function formUi(array $values, ?Placement $placement = null): Ui
    {
        $isPro = Plugin::getInstance()->isPro();
        $type = in_array($values['type'] ?? null, Placement::TYPES, true) ? (string) $values['type'] : Placement::TYPE_MANUAL;
        $is = static fn (string ...$types): bool => in_array($type, $types, true);
        $overlay = $is(...Placement::OVERLAY_TYPES);
        $itemType = ($values['itemType'] ?? '') === Placement::ITEM_AD ? Placement::ITEM_AD : Placement::ITEM_GROUP;
        $fallbackType = ($values['fallbackType'] ?? '') === Placement::ITEM_AD ? Placement::ITEM_AD : Placement::ITEM_GROUP;
        $trigger = (string) ($values['trigger'] ?? Placement::TRIGGER_DELAY);
        $labelMode = (string) ($values['labelMode'] ?? 'inherit');
        $handle = (string) ($values['handle'] ?? '');
        $readOnly = ! Cms::config()->allowAdminChanges;

        $types = Placement::typeOptions();

        if (! $isPro) {
            foreach ([Placement::TYPE_STICKY, ...Placement::OVERLAY_TYPES] as $proType) {
                if ($proType !== $placement?->type) {
                    unset($types[$proType]);
                }
            }
        }

        $groupOptions = [['label' => t('Choose a group…', category: 'addi'), 'value' => '']];

        foreach ($this->groups->getAllGroups() as $group) {
            $groupOptions[] = ['label' => $group->name, 'value' => (string) $group->uid];
        }

        $itemTypes = Forms::options([
            Placement::ITEM_GROUP => t('A group', category: 'addi'),
            Placement::ITEM_AD => t('One ad', category: 'addi'),
        ]);

        $nodes = [HiddenField::make('placementUid')];

        if ($readOnly) {
            $nodes[] = Callout::make('addi-readonly', t('Administrative changes are disallowed in this environment, so placements are read-only here. Change them where `allowAdminChanges` is on and deploy project config.', category: 'addi'))->variant('warning');
        }

        if ($placement !== null && $placement->uid && ! $isPro && $placement->usesPro()) {
            $nodes[] = Callout::make('addi-paused', t('This placement uses Pro features (sticky, overlay or visitor targeting), so it is paused on Addi Lite.', category: 'addi'))->variant('warning');
        }

        if ($placement !== null && $placement->itemUid && $this->itemLabel($placement->itemType, $placement->itemUid) === null) {
            $nodes[] = Callout::make('addi-missing', t('What this placement showed no longer exists here. An ad is stored by its element UID, which only exists in the environment it was made in — point placements at groups to deploy them.', category: 'addi'))->variant('warning');
        }

        array_push($nodes,
            Field::make(t('Name', category: 'addi'), Text::make('name'))->required(),
            Field::make(t('Handle', category: 'addi'), Handle::make('handle'))->required()
                ->instructions($handle !== ''
                    ? t('Print it anywhere with {twig} (Twig) or {blade} (Blade).', ['twig' => '`{{ craft.addi.placement(\''.$handle.'\') }}`', 'blade' => '`@addiPlacement(\''.$handle.'\')`'], category: 'addi')
                    : t('How templates refer to it.', category: 'addi')),
            Field::make(t('Enabled', category: 'addi'), Lightswitch::make('enabled')),
            Field::make(t('Where', category: 'addi'), Choice::make('type')->options(Forms::options($types))->reactive())
                ->instructions(t('Manual placements print where a template asks. The rest are added to every matching page automatically — no template edit.', category: 'addi')),
            Field::make(t('Shows', category: 'addi'), Choice::make('itemType')->options($itemTypes)->reactive()),
            Field::make(t('Group', category: 'addi'), Choice::make('itemGroupUid')->options($groupOptions))
                ->visible($itemType === Placement::ITEM_GROUP),
            Field::make(t('Ad', category: 'addi'), ElementSelect::make('itemAdId')->elementType(Ad::class)->single())
                ->instructions(t('Pointing at one ad ties this placement to this environment; a group deploys cleanly.', category: 'addi'))
                ->visible($itemType === Placement::ITEM_AD),

            Field::make(t('Content container', category: 'addi'), Text::make('selector')->placeholder(Plugin::getInstance()->getSettings()->getContentSelector()))
                ->instructions(t('Blank uses the site-wide setting. A tag (`main`), `#id`, `.class`, `tag.class` or `[data-attribute]`.', category: 'addi'))
                ->visible($is(...Placement::CONTENT_TYPES)),
            Field::make(t('After paragraph', category: 'addi'), Number::make('paragraph')->min(1)->max(200))->visible($is(Placement::TYPE_AFTER_PARAGRAPH)),
            Field::make(t('Skip articles shorter than', category: 'addi'), Number::make('minParagraphs')->min(0)->max(500)->suffix(t('paragraphs', category: 'addi')))
                ->instructions(t('0 for no minimum.', category: 'addi'))
                ->visible($is(Placement::TYPE_AFTER_PARAGRAPH)),
            Field::make(t('Too short? Put it at the end', category: 'addi'), Lightswitch::make('fallbackToEnd'))->visible($is(Placement::TYPE_AFTER_PARAGRAPH)),

            Field::make(t('Position', category: 'addi'), Choice::make('stickyPosition')->options(Forms::options([
                'bottom' => t('Bottom', category: 'addi'),
                'top' => t('Top', category: 'addi'),
                'bottom-left' => t('Bottom left', category: 'addi'),
                'bottom-right' => t('Bottom right', category: 'addi'),
            ])))->visible($is(Placement::TYPE_STICKY)),
            Field::make(t('Visitors can close it', category: 'addi'), Lightswitch::make('closeable'))->visible($is(Placement::TYPE_STICKY)),

            Field::make(t('Opens', category: 'addi'), Choice::make('trigger')->options(Forms::options([
                Placement::TRIGGER_LOAD => t('As the page loads', category: 'addi'),
                Placement::TRIGGER_DELAY => t('After a delay', category: 'addi'),
                Placement::TRIGGER_SCROLL => t('After scrolling', category: 'addi'),
                Placement::TRIGGER_EXIT => t('When the visitor heads for the exit', category: 'addi'),
            ]))->reactive())->visible($is(Placement::TYPE_POPUP, Placement::TYPE_LAYER)),
            Field::make(t('Delay', category: 'addi'), Number::make('triggerDelay')->min(0)->max(600)->suffix(t('seconds', category: 'addi')))
                ->visible($is(Placement::TYPE_POPUP, Placement::TYPE_LAYER) && $trigger === Placement::TRIGGER_DELAY),
            Field::make(t('Scrolled', category: 'addi'), Number::make('triggerScroll')->min(1)->max(100)->suffix('%'))
                ->visible($is(Placement::TYPE_POPUP, Placement::TYPE_LAYER) && $trigger === Placement::TRIGGER_SCROLL),
            Field::make(t('Corner', category: 'addi'), Choice::make('layerPosition')->options(Forms::options([
                'bottom-right' => t('Bottom right', category: 'addi'),
                'bottom-left' => t('Bottom left', category: 'addi'),
                'bottom' => t('Bottom', category: 'addi'),
            ])))->visible($is(Placement::TYPE_LAYER)),
            Field::make(t('Corner', category: 'addi'), Choice::make('peelCorner')->options(Forms::options([
                'top-right' => t('Top right', category: 'addi'),
                'top-left' => t('Top left', category: 'addi'),
            ])))->visible($is(Placement::TYPE_PEEL)),
            Field::make(t('At most once per visitor every', category: 'addi'), Number::make('overlayHours')->min(0)->max(24 * 365)->suffix(t('hours', category: 'addi')))
                ->instructions(t('0 shows it on every page view. Remembered in the visitor’s own browser storage, never a cookie.', category: 'addi'))
                ->visible($overlay),
        );

        if (! $overlay && ! $is(Placement::TYPE_HEAD_CODE, Placement::TYPE_BODY_END_CODE)) {
            if (Edition::allowsRefresh($isPro)) {
                array_push($nodes,
                    Field::make(t('Refresh every', category: 'addi'), Number::make('refreshSeconds')->min(0)->max(3600)->suffix(t('seconds', category: 'addi')))
                        ->instructions(t('Re-rotate the slot while it stays in view. 0 for never; at least {n} seconds. AdSense units are never refreshed (Google forbids it).', ['n' => Placement::MIN_REFRESH_SECONDS], category: 'addi')),
                    Field::make(t('Stop after', category: 'addi'), Number::make('refreshMax')->min(0)->max(1000)->suffix(t('refreshes', category: 'addi')))
                        ->instructions(t('0 for no limit.', category: 'addi')),
                );
            }

            if (Edition::allowsAdblockFallback($isPro)) {
                array_push($nodes,
                    Heading::make('addi-fallback', t('Ad-blocker fallback', category: 'addi'))
                        ->description(t('Shown instead when an ad blocker removed the ad, if ad-blocker detection is on in settings.', category: 'addi')),
                    Field::make(t('Fallback shows', category: 'addi'), Choice::make('fallbackType')->options($itemTypes)->reactive()),
                    Field::make(t('Fallback group', category: 'addi'), Choice::make('fallbackGroupUid')->options($groupOptions))
                        ->visible($fallbackType === Placement::ITEM_GROUP),
                    Field::make(t('Fallback ad', category: 'addi'), ElementSelect::make('fallbackAdId')->elementType(Ad::class)->single())
                        ->visible($fallbackType === Placement::ITEM_AD),
                );
            }
        }

        array_push($nodes,
            Heading::make('addi-appearance', t('Appearance', category: 'addi')),
            Field::make(t('Ad label', category: 'addi'), Choice::make('labelMode')->options(Forms::options([
                'inherit' => t('The site-wide label', category: 'addi'),
                'custom' => t('Its own label', category: 'addi'),
                'none' => t('No label', category: 'addi'),
            ]))->reactive()),
            Field::make(t('Label', category: 'addi'), Text::make('label'))->visible($labelMode === 'custom'),
            Field::make(t('CSS classes', category: 'addi'), Text::make('cssClass'))
                ->instructions(t('Added to the slot, for styling it.', category: 'addi')),
        );

        array_push($nodes, ...Forms::targetingNodes($isPro, (string) ($values['targeting']['pages'] ?? 'all'), true));

        return Ui::make($nodes);
    }

    /**
     * The uid a posted group choice or ad select names, checked against what exists — a placement
     * must never point at something that does not.
     */
    private function resolveItem(string $type, mixed $groupUid, mixed $adIds): ?string
    {
        if ($type === Placement::ITEM_GROUP) {
            return is_string($groupUid) && $groupUid !== '' ? $this->groups->getGroupByUid($groupUid)?->uid : null;
        }

        $id = Forms::firstId($adIds);

        return $id !== null ? $this->ads->getAdById($id)?->uid : null;
    }

    private function itemLabel(string $type, ?string $uid): ?string
    {
        if (! $uid) {
            return null;
        }

        return $type === Placement::ITEM_GROUP
            ? $this->groups->getGroupByUid($uid)?->name
            : $this->ads->getAdByUid($uid)?->getUiLabel();
    }
}
