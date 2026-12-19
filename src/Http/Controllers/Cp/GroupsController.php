<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Table as TableControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Group;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Ads;
use JustinHoltWeb\Addi\Services\Groups;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Groups. Project config, so administrators only (the route group), and saving only where admin
 * changes are allowed.
 */
class GroupsController
{
    use RespondsWithFlash;

    public function __construct(private readonly Groups $groups, private readonly Ads $ads) {}

    public function index(): CpScreenResponse
    {
        $readOnly = ! Cms::config()->allowAdminChanges;
        $rows = [];

        foreach ($this->groups->getAllGroups() as $group) {
            $row = [
                'id' => $group->uid,
                'name' => ['html' => Html::a(e($group->name), cp_url('addi/groups/'.$group->uid))],
                'handle' => ['html' => Html::tag('code', e($group->handle))],
                'mode' => $group->modeLabel(),
                'ads' => (string) count($this->ads->getGroupAds((string) $group->uid)),
            ];

            if (! $readOnly) {
                $row['_deleteUrl'] = cp_url('addi/groups/'.$group->uid);
                $row['_deleteConfirmMessage'] = t('Delete “{name}”? Its ads stay; placements showing it go empty.', ['name' => $group->name], category: 'addi');
            }

            $rows[] = $row;
        }

        $table = Table::make('addi-groups')
            ->columns([
                ['key' => 'name', 'label' => t('Name', category: 'addi'), 'width' => '2fr'],
                ['key' => 'handle', 'label' => t('Handle', category: 'addi')],
                ['key' => 'mode', 'label' => t('Rotation', category: 'addi')],
                ['key' => 'ads', 'label' => t('Ads', category: 'addi')],
            ])
            ->rows($rows)
            ->emptyMessage(t('No groups yet.', category: 'addi'));

        if (! $readOnly) {
            $table->createAction(t('New group', category: 'addi'), cp_url('addi/groups/new'))
                ->createActionInPageHeader()
                ->deletable();
        }

        return new CpScreenResponse()
            ->title(t('Groups', category: 'addi'))
            ->ui(Ui::make([$table]));
    }

    public function create(): CpScreenResponse
    {
        return $this->screen(new Group);
    }

    public function edit(string $groupUid): CpScreenResponse
    {
        return $this->screen($this->groups->getGroupByUid($groupUid) ?? abort(404, 'Group not found'));
    }

    public function save(Request $request): Response
    {
        abort_unless(Cms::config()->allowAdminChanges, 403, 'Administrative changes are disallowed in this environment.');

        $plugin = Plugin::getInstance();
        $uid = $request->input('groupUid');
        $stored = is_string($uid) && $uid !== '' ? $this->groups->getGroupByUid($uid) : null;

        if (is_string($uid) && $uid !== '' && $stored === null) {
            abort(404, 'Group not found');
        }

        $group = $stored ? clone $stored : new Group;
        $group->name = trim((string) ($request->input('name') ?? $group->name));
        $group->handle = trim((string) ($request->input('handle') ?? $group->handle));
        $group->mode = (string) ($request->input('mode') ?? $group->mode);
        $group->count = Forms::int($request->input('count'), $group->count);
        $group->interval = Forms::int($request->input('interval'), $group->interval);

        if (! $plugin->isPro() && in_array($group->mode, Group::PRO_MODES, true) && $stored?->mode !== $group->mode) {
            throw ValidationException::withMessages([
                'mode' => [t('Slider, grid and split-test groups need Addi Pro.', category: 'addi')],
            ]);
        }

        if (! $this->groups->saveGroup($group)) {
            throw ValidationException::withMessages($group->getErrors());
        }

        // Members: only when the screen posted them (a partial save must not empty a group).
        $members = $request->input('members');

        if (is_array($members)) {
            $adIds = [];
            $weights = [];

            foreach ($members as $row) {
                $id = is_array($row) ? Forms::firstId($row['adId'] ?? null) : null;

                if ($id !== null) {
                    $adIds[] = $id;

                    if (is_numeric($row['weight'] ?? null)) {
                        $weights[$id] = (int) $row['weight'];
                    }
                }
            }

            $this->ads->setGroupMembers((string) $group->uid, $adIds, $weights);
        } elseif ($request->has('members')) {
            // The table posted empty: every row was removed.
            $this->ads->setGroupMembers((string) $group->uid, []);
        }

        return $this->asSuccess(t('Group saved.', category: 'addi'), redirect: cp_url('addi/groups'));
    }

    public function destroy(string $groupUid): Response
    {
        abort_unless(Cms::config()->allowAdminChanges, 403, 'Administrative changes are disallowed in this environment.');

        $group = $this->groups->getGroupByUid($groupUid) ?? abort(404, 'Group not found');
        $this->groups->deleteGroup($group);

        return $this->asSuccess(t('Group deleted.', category: 'addi'), redirect: cp_url('addi/groups'));
    }

    // -------------------------------------------------------------------------

    private function screen(Group $group): CpScreenResponse
    {
        $readOnly = ! Cms::config()->allowAdminChanges;
        $isPro = Plugin::getInstance()->isPro();
        $members = [];

        if ($group->uid) {
            foreach ($this->ads->getGroupAds((string) $group->uid) as $ad) {
                $members[] = ['adId' => (string) $ad->id, 'weight' => (string) ($ad->groupWeight ?? $ad->weight)];
            }
        }

        $adOptions = [['label' => t('Choose an ad…', category: 'addi'), 'value' => '']];

        foreach (Ad::find()->status(null)->orderBy('title')->all() as $ad) {
            $adOptions[] = ['label' => $ad->getUiLabel().' ('.$ad->typeLabel().')', 'value' => (string) $ad->id];
        }

        $values = [
            'groupUid' => (string) $group->uid,
            'name' => $group->name,
            'handle' => $group->handle,
            'mode' => $group->mode,
            'count' => (string) $group->count,
            'interval' => (string) $group->interval,
            'members' => $members,
        ];

        $modes = Group::modeOptions();

        if (! $isPro) {
            foreach (Group::PRO_MODES as $mode) {
                if ($mode !== $group->mode) {
                    unset($modes[$mode]);
                }
            }
        }

        $nodes = [HiddenField::make('groupUid')];

        if ($readOnly) {
            $nodes[] = Callout::make('addi-readonly', t('Administrative changes are disallowed in this environment, so groups are read-only here. Change them where `allowAdminChanges` is on and deploy project config.', category: 'addi'))->variant('warning');
        }

        if (! $isPro && in_array($group->mode, Group::PRO_MODES, true)) {
            $nodes[] = Callout::make('addi-mode-lite', t('This group’s mode needs Pro, so it rotates as weighted random on Lite.', category: 'addi'))->variant('warning');
        }

        array_push($nodes,
            Field::make(t('Name', category: 'addi'), Text::make('name'))->required(),
            Field::make(t('Handle', category: 'addi'), Handle::make('handle'))->required()
                ->instructions(t('How templates refer to it: `craft.addi.group(\'handle\')` or `@addiGroup(\'handle\')`.', category: 'addi')),
            Field::make(t('Rotation', category: 'addi'), Choice::make('mode')->options(Forms::options($modes)))
                ->instructions(t('Weighted random picks by weight. Ordered shows the first ad that may serve — a fallback chain. Slider, grid and split test are Pro.', category: 'addi')),
            Field::make(t('Ads at once', category: 'addi'), Number::make('count')->min(1)->max(24))
                ->instructions(t('For grids and sliders.', category: 'addi')),
            Field::make(t('Seconds per slide', category: 'addi'), Number::make('interval')->min(2)->max(600))
                ->instructions(t('For sliders.', category: 'addi')),
            Field::make(t('Ads', category: 'addi'), TableControl::make('members')
                ->columns([
                    'adId' => ['heading' => t('Ad', category: 'addi'), 'type' => 'select', 'options' => $adOptions],
                    'weight' => ['heading' => t('Weight', category: 'addi'), 'type' => 'number'],
                ])
                ->allowAdd(true)
                ->allowDelete(true)
                ->allowReorder(true)
                ->addRowLabel(t('Add an ad', category: 'addi')))
                ->instructions(t('In order: “Ordered” groups try them top to bottom. A bigger weight shows more often in a random group.', category: 'addi')),
        );

        $title = $group->uid ? $group->name : t('New group', category: 'addi');
        $context = new UiContext(values: $values, mode: $readOnly ? ControlMode::ReadOnly : ControlMode::Editable);

        $response = new CpScreenResponse()
            ->title($title)
            ->crumbs([new ActionItem()->label(t('Groups', category: 'addi'))->href(cp_url('addi/groups'))])
            ->redirectUrl(cp_url('addi/groups'))
            ->ui(Ui::make($nodes), $context, $readOnly ? [] : [
                'submit' => ['method' => 'post', 'url' => cp_url('addi/groups')],
            ]);

        if ($group->uid && $group->mode === Group::MODE_SPLIT && $isPro) {
            $response->addAltAction(t('Split-test report', category: 'addi'), ['href' => cp_url('addi/reports/groups/'.$group->uid)]);
        }

        if ($group->uid && ! $readOnly) {
            $response->addAltAction(t('Delete group', category: 'addi'), [
                'action' => [
                    'type' => 'http',
                    'method' => 'DELETE',
                    'url' => cp_url('addi/groups/'.$group->uid),
                    'confirm' => t('Delete “{name}”? Its ads stay; placements showing it go empty.', ['name' => $group->name], category: 'addi'),
                ],
            ]);
        }

        return $response;
    }
}
