<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers\Cp;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JustinHoltWeb\Addi\Elements\Ad;
use JustinHoltWeb\Addi\Models\Advertiser;
use JustinHoltWeb\Addi\Models\Edition;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Advertisers;
use JustinHoltWeb\Addi\Services\Reports;
use JustinHoltWeb\Addi\Services\Stats;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Advertisers (Pro).
 */
class AdvertisersController
{
    use RespondsWithFlash;

    public function __construct(private readonly Advertisers $advertisers)
    {
        abort_unless(Edition::allowsCampaigns(Plugin::getInstance()->isPro()), 403, 'Advertisers need Addi Pro.');
    }

    public function index(): CpScreenResponse
    {
        $rows = [];

        foreach ($this->advertisers->getAllAdvertisers() as $advertiser) {
            $rows[] = [
                'id' => (string) $advertiser->id,
                'name' => ['html' => Html::a(e($advertiser->name), $advertiser->getCpEditUrl())],
                'email' => $advertiser->email,
                'ads' => (string) count($this->advertisers->adIds($advertiser)),
                'reports' => $this->frequencyOptions()[$advertiser->reportFrequency] ?? $advertiser->reportFrequency,
                '_deleteUrl' => $advertiser->getCpEditUrl(),
                '_deleteConfirmMessage' => t('Delete “{name}”? Their ads keep running, with no advertiser.', ['name' => $advertiser->name], category: 'addi'),
            ];
        }

        $table = Table::make('addi-advertisers')
            ->columns([
                ['key' => 'name', 'label' => t('Name', category: 'addi'), 'width' => '2fr'],
                ['key' => 'email', 'label' => t('Email', category: 'addi')],
                ['key' => 'ads', 'label' => t('Ads', category: 'addi')],
                ['key' => 'reports', 'label' => t('Emailed reports', category: 'addi')],
            ])
            ->rows($rows)
            ->emptyMessage(t('No advertisers yet.', category: 'addi'))
            ->createAction(t('New advertiser', category: 'addi'), cp_url('addi/advertisers/new'))
            ->createActionInPageHeader()
            ->deletable();

        return new CpScreenResponse()
            ->title(t('Advertisers', category: 'addi'))
            ->ui(Ui::make([$table]));
    }

    public function create(): CpScreenResponse
    {
        return $this->screen(new Advertiser);
    }

    public function edit(int $advertiserId): CpScreenResponse
    {
        return $this->screen($this->advertisers->getAdvertiserById($advertiserId) ?? abort(404, 'Advertiser not found'));
    }

    public function save(Request $request): Response
    {
        $id = Forms::firstId($request->input('advertiserId'));
        $advertiser = $id ? ($this->advertisers->getAdvertiserById($id) ?? abort(404, 'Advertiser not found')) : new Advertiser;

        $advertiser->name = trim((string) ($request->input('name') ?? $advertiser->name));
        $advertiser->email = trim((string) ($request->input('email') ?? ''));
        $advertiser->notes = (string) ($request->input('notes') ?? '');
        $advertiser->reportFrequency = (string) ($request->input('reportFrequency') ?? $advertiser->reportFrequency);

        if (! $this->advertisers->saveAdvertiser($advertiser)) {
            throw ValidationException::withMessages($advertiser->getErrors());
        }

        return $this->asSuccess(t('Advertiser saved.', category: 'addi'), redirect: $advertiser->getCpEditUrl());
    }

    public function rotateKey(int $advertiserId): Response
    {
        $advertiser = $this->advertisers->getAdvertiserById($advertiserId) ?? abort(404, 'Advertiser not found');
        $this->advertisers->rotateKey($advertiser);

        return $this->asSuccess(t('The old report link no longer works.', category: 'addi'), redirect: $advertiser->getCpEditUrl());
    }

    /** Emails the last 30 days now, without moving the scheduled period on. */
    public function sendReport(int $advertiserId, Reports $reports, Stats $stats): Response
    {
        $advertiser = $this->advertisers->getAdvertiserById($advertiserId) ?? abort(404, 'Advertiser not found');

        if ($advertiser->email === '') {
            return $this->asFailure(t('Add an email address first.', category: 'addi'));
        }

        [$from, $to] = $stats->range(null, null);

        if (! $reports->send($advertiser, $from, $to, false)) {
            return $this->asFailure(t('The report could not be sent. Check the email settings and the logs.', category: 'addi'));
        }

        return $this->asSuccess(t('Report sent to {email}.', ['email' => $advertiser->email], category: 'addi'), redirect: $advertiser->getCpEditUrl());
    }

    public function destroy(int $advertiserId): Response
    {
        abort_unless($this->advertisers->deleteAdvertiserById($advertiserId), 404, 'Advertiser not found');

        return $this->asSuccess(t('Advertiser deleted.', category: 'addi'), redirect: cp_url('addi/advertisers'));
    }

    // -------------------------------------------------------------------------

    /** @return array<string, string> */
    private function frequencyOptions(): array
    {
        return [
            Reports::FREQUENCY_NEVER => t('Never', category: 'addi'),
            Reports::FREQUENCY_WEEKLY => t('Weekly (Mondays, for the week before)', category: 'addi'),
            Reports::FREQUENCY_MONTHLY => t('Monthly (on the 1st, for the month before)', category: 'addi'),
        ];
    }

    private function screen(Advertiser $advertiser): CpScreenResponse
    {
        $values = [
            'advertiserId' => $advertiser->id ? (string) $advertiser->id : '',
            'name' => $advertiser->name,
            'email' => $advertiser->email,
            'notes' => $advertiser->notes,
            'reportFrequency' => $advertiser->reportFrequency,
        ];

        $nodes = [
            HiddenField::make('advertiserId'),
            Field::make(t('Name', category: 'addi'), Text::make('name'))->required(),
            Field::make(t('Email', category: 'addi'), Text::make('email')->inputType('email'))
                ->instructions(t('Where emailed reports go.', category: 'addi')),
            Field::make(t('Emailed reports', category: 'addi'), Choice::make('reportFrequency')->options(Forms::options($this->frequencyOptions())))
                ->instructions(t('Sent by the Laravel scheduler (`php artisan schedule:run` every minute in cron), or by `php artisan addi:reports:send`.', category: 'addi')),
            Field::make(t('Notes', category: 'addi'), Textarea::make('notes')->rows(3)),
        ];

        $sidebar = [];

        if ($advertiser->id) {
            $reportUrl = $this->advertisers->reportUrl($advertiser);
            $sidebar[] = Heading::make('addi-report-link', t('Report link', category: 'addi'))
                ->description(t('Anyone with this link can see this advertiser’s figures, and nothing else. Rotating the key stops every link handed out so far, including ones in sent emails.', category: 'addi'));
            $sidebar[] = TemplateContent::make('addi-report-url', '<p><a href="'.e($reportUrl).'" target="_blank" rel="noopener">'.e(t('Open the report', category: 'addi')).'</a></p><p><code>'.e($reportUrl).'</code></p>');

            if ($advertiser->lastReportedThrough) {
                $sidebar[] = MarkdownContent::make('addi-last-report', t('Last emailed report covered up to {date}.', ['date' => $advertiser->lastReportedThrough], category: 'addi'));
            }

            $ads = Ad::find()->advertiserId($advertiser->id)->status(null)->all();
            $sidebar[] = Heading::make('addi-advertiser-ads', t('Ads', category: 'addi'));
            $sidebar[] = $ads === []
                ? MarkdownContent::make('addi-no-ads', t('No ads yet. Choose this advertiser on an ad to link it.', category: 'addi'))
                : TemplateContent::make('addi-ad-list', '<ul>'.implode('', array_map(
                    static fn (Ad $ad) => '<li><a href="'.e((string) $ad->getCpEditUrl()).'">'.e($ad->getUiLabel()).'</a></li>',
                    $ads,
                )).'</ul>');
        }

        $title = $advertiser->id ? $advertiser->name : t('New advertiser', category: 'addi');
        $context = new UiContext(values: $values);

        $response = new CpScreenResponse()
            ->title($title)
            ->crumbs([new ActionItem()->label(t('Advertisers', category: 'addi'))->href(cp_url('addi/advertisers'))])
            ->redirectUrl(cp_url('addi/advertisers'))
            ->ui(Ui::make($nodes), $context, array_filter([
                'submit' => ['method' => 'post', 'url' => cp_url('addi/advertisers')],
                'sidebarUi' => $sidebar !== [] ? app(UiResolver::class)->resolve(Ui::make($sidebar), $context) : null,
            ]));

        if ($advertiser->id) {
            $response->addAltAction(t('Email the last 30 days now', category: 'addi'), [
                'action' => ['type' => 'http', 'method' => 'POST', 'url' => cp_url('addi/advertisers/'.$advertiser->id.'/send-report')],
            ]);
            $response->addAltAction(t('Rotate the report key', category: 'addi'), [
                'action' => [
                    'type' => 'http',
                    'method' => 'POST',
                    'url' => cp_url('addi/advertisers/'.$advertiser->id.'/rotate-key'),
                    'confirm' => t('Every report link handed out so far will stop working. Continue?', category: 'addi'),
                ],
            ]);
            $response->addAltAction(t('Delete advertiser', category: 'addi'), [
                'action' => [
                    'type' => 'http',
                    'method' => 'DELETE',
                    'url' => $advertiser->getCpEditUrl(),
                    'confirm' => t('Delete “{name}”? Their ads keep running, with no advertiser.', ['name' => $advertiser->name], category: 'addi'),
                ],
            ]);
        }

        return $response;
    }
}
