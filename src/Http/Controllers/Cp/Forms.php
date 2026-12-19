<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Controllers\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use JustinHoltWeb\Addi\Models\Targeting;

use function CraftCms\Cms\t;

/**
 * Pieces the CP screens share: the targeting fields (ads and placements both have them), option
 * lists, and the value shapes the Ui controls want.
 */
final class Forms
{
    /** Targeting keys edited as one-per-line textareas. */
    private const array LINE_KEYS = ['uriInclude', 'uriExclude', 'referrers', 'languages', 'queryParams', 'countries', 'regions'];

    /**
     * @param  array<array-key, string>  $map  value => label
     * @return list<array{label: string, value: string}>
     */
    public static function options(array $map): array
    {
        $options = [];

        foreach ($map as $value => $label) {
            $options[] = ['label' => (string) $label, 'value' => (string) $value];
        }

        return $options;
    }

    /**
     * Targeting as the form edits it: lists that are textareas become one line each.
     *
     * @return array<string, mixed>
     */
    public static function targetingValues(Targeting $targeting): array
    {
        $values = $targeting->toConfig();

        foreach (self::LINE_KEYS as $key) {
            $values[$key] = implode("\n", (array) $values[$key]);
        }

        $values['frequencyCap'] = (string) $values['frequencyCap'];
        $values['frequencyHours'] = (string) $values['frequencyHours'];

        return $values;
    }

    /**
     * The targeting fields, under `targeting[…]`.
     *
     * Lite edits the page rules and devices. The visitor and account rules are Pro: a Lite
     * screen says so rather than showing fields that would be ignored, and a Lite save keeps
     * whatever a Pro licence set ({@see Targeting::LITE_KEYS}).
     *
     * @return list<Node>
     */
    public static function targetingNodes(bool $isPro, string $pages, bool $forPlacement = false): array
    {
        $nodes = [
            Heading::make('addi-targeting', t('Targeting', category: 'addi'))
                ->description($forPlacement
                    ? t('Where this placement may appear. Each ad’s own targeting still applies inside it.', category: 'addi')
                    : t('Where, and to whom, this ad may show.', category: 'addi')),
            Field::make(t('Show on', category: 'addi'), Choice::make(['targeting', 'pages'])->options(self::options([
                Targeting::PAGES_ALL => t('All pages', category: 'addi'),
                Targeting::PAGES_HOME => t('The homepage only', category: 'addi'),
                Targeting::PAGES_INCLUDE => t('Only matching URIs', category: 'addi'),
            ]))->reactive()),
            Field::make(t('Matching URIs', category: 'addi'), Textarea::make(['targeting', 'uriInclude'])->rows(3)->monospace())
                ->instructions(t('One per line. `*` matches anything, so `blog/*` is every blog post.', category: 'addi'))
                ->visible($pages === Targeting::PAGES_INCLUDE),
            Field::make(t('Never on URIs', category: 'addi'), Textarea::make(['targeting', 'uriExclude'])->rows(2)->monospace())
                ->instructions(t('One per line, `*` as a wildcard.', category: 'addi')),
        ];

        $sections = self::sectionOptions();

        if ($sections !== []) {
            $nodes[] = Field::make(t('Only in sections', category: 'addi'), Choice::make(['targeting', 'sectionUids'])
                ->options($sections)->multiple()->presentation(ChoicePresentation::Checkboxes))
                ->instructions(t('None ticked means any page, including pages that are not entries.', category: 'addi'));
        }

        $sites = self::siteOptions();

        if (count($sites) > 1) {
            $nodes[] = Field::make(t('Only on sites', category: 'addi'), Choice::make(['targeting', 'siteUids'])
                ->options($sites)->multiple()->presentation(ChoicePresentation::Checkboxes))
                ->instructions(t('None ticked means every site.', category: 'addi'));
        }

        $nodes[] = Field::make(t('Devices', category: 'addi'), Choice::make(['targeting', 'devices'])->options(self::options([
            'mobile' => t('Mobile', category: 'addi'),
            'tablet' => t('Tablet', category: 'addi'),
            'desktop' => t('Desktop', category: 'addi'),
        ]))->multiple()->presentation(ChoicePresentation::Checkboxes))
            ->instructions(t('By screen width: mobile under 768px, tablet under 1024px. None ticked means every device.', category: 'addi'));

        if (! $isPro) {
            $nodes[] = Callout::make('addi-targeting-pro', t('Referrer, language, day and time, frequency caps, query strings, signed-in users, user groups, countries and regions need Addi Pro. Anything a Pro licence set is kept, and pauses the ad until Pro is back.', category: 'addi'));

            return $nodes;
        }

        $days = [];

        foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'] as $value => $label) {
            $days[(string) $value] = t($label, category: 'addi');
        }

        array_push($nodes,
            Field::make(t('Referrer contains', category: 'addi'), Textarea::make(['targeting', 'referrers'])->rows(2)->monospace())
                ->instructions(t('One per line; any match will do.', category: 'addi')),
            Field::make(t('Browser languages', category: 'addi'), Text::make(['targeting', 'languages']))
                ->instructions(t('Comma-separated, like `en, de-AT`. `en` also matches `en-GB`.', category: 'addi')),
            Field::make(t('Days', category: 'addi'), Choice::make(['targeting', 'days'])->options(self::options($days))->multiple()->presentation(ChoicePresentation::Checkboxes))
                ->instructions(t('In the site’s time zone. None ticked means every day.', category: 'addi')),
            Field::make(t('From', category: 'addi'), Text::make(['targeting', 'timeFrom'])->placeholder('09:00'))
                ->instructions(t('24-hour, like 09:00.', category: 'addi')),
            Field::make(t('Until', category: 'addi'), Text::make(['targeting', 'timeTo'])->placeholder('17:30')),
            Field::make(t('At most this many impressions per visitor', category: 'addi'), Number::make(['targeting', 'frequencyCap'])->min(0)->max(1000))
                ->instructions(t('0 for no cap. Kept in the visitor’s own browser storage — never a cookie, never sent anywhere.', category: 'addi')),
            Field::make(t('Per hours', category: 'addi'), Number::make(['targeting', 'frequencyHours'])->min(1)->max(24 * 90)),
            Field::make(t('Query string', category: 'addi'), Textarea::make(['targeting', 'queryParams'])->rows(2)->monospace())
                ->instructions(t('One per line: `name` (present) or `name=value`. Any match will do.', category: 'addi')),
            Field::make(t('Signed in', category: 'addi'), Choice::make(['targeting', 'auth'])->options(self::options([
                Targeting::AUTH_ANY => t('Everyone', category: 'addi'),
                Targeting::AUTH_GUESTS => t('Only visitors who aren’t signed in', category: 'addi'),
                Targeting::AUTH_MEMBERS => t('Only signed-in users', category: 'addi'),
            ]))),
        );

        $groups = self::userGroupOptions();

        if ($groups !== []) {
            $nodes[] = Field::make(t('User groups', category: 'addi'), Choice::make(['targeting', 'userGroupUids'])
                ->options($groups)->multiple()->presentation(ChoicePresentation::Checkboxes));
        }

        array_push($nodes,
            Field::make(t('Countries', category: 'addi'), Text::make(['targeting', 'countries']))
                ->instructions(t('Comma-separated ISO codes, like `US, CA`, from the CDN’s country header or the geo database (see settings).', category: 'addi')),
            Field::make(t('Regions', category: 'addi'), Text::make(['targeting', 'regions']))
                ->instructions(t('Comma-separated ISO 3166-2 codes, like `US-CA, DE-BY`. Needs a City database (see settings).', category: 'addi')),
        );

        return $nodes;
    }

    /**
     * Merges posted targeting over what is stored. Lite may only change the page rules and
     * devices; the rest is kept as a Pro licence left it.
     *
     * @param  array<array-key, mixed>|null  $posted
     */
    public static function mergeTargeting(Targeting $current, mixed $posted, bool $isPro): Targeting
    {
        if (! is_array($posted)) {
            return $current;
        }

        if (! $isPro) {
            $posted = array_intersect_key($posted, array_flip(Targeting::LITE_KEYS));
        }

        return Targeting::fromArray(array_merge($current->toConfig(), $posted));
    }

    /** @return list<array{label: string, value: string}> */
    public static function sectionOptions(): array
    {
        $options = [];

        foreach (Sections::getAllSections() as $section) {
            $options[] = ['label' => t((string) $section->name, category: 'site'), 'value' => (string) $section->uid];
        }

        return $options;
    }

    /** @return list<array{label: string, value: string}> */
    public static function siteOptions(): array
    {
        $options = [];

        foreach (Sites::getAllSites() as $site) {
            $options[] = ['label' => t((string) $site->getName(), category: 'site'), 'value' => (string) $site->uid];
        }

        return $options;
    }

    /** @return list<array{label: string, value: string}> */
    public static function userGroupOptions(): array
    {
        $options = [];

        foreach (UserGroups::getAllGroups() as $group) {
            $options[] = ['label' => t((string) $group->name, category: 'site'), 'value' => (string) $group->uid];
        }

        return $options;
    }

    /**
     * A date for the DateTime control, in the system's time zone.
     *
     * @return array{date: string, time: string, timezone: string}
     */
    public static function dateValue(?DateTimeInterface $value): array
    {
        $tz = Cms::systemTimezone();

        if ($value === null) {
            return ['date' => '', 'time' => '', 'timezone' => $tz];
        }

        $local = DateTime::createFromInterface($value)->setTimezone(new DateTimeZone($tz));

        return ['date' => $local->format('Y-m-d'), 'time' => $local->format('H:i'), 'timezone' => $tz];
    }

    /** A posted DateTime control value, or null when it was cleared. */
    public static function postedDate(mixed $value): ?DateTime
    {
        if ($value === null || $value === '' || (is_array($value) && empty($value['date']) && empty($value['datetime']))) {
            return null;
        }

        $date = DateTimeHelper::toDateTime($value, true);

        return $date instanceof DateTimeInterface ? DateTime::createFromInterface($date) : null;
    }

    public static function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public static function int(mixed $value, int $default): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    /** The first id an element select posted (a list, a scalar, or nothing). */
    public static function firstId(mixed $value): ?int
    {
        if (is_array($value)) {
            $value = reset($value);
        }

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
