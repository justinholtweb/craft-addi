<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use Illuminate\Validation\Rule;
use Override;

use function CraftCms\Cms\t;

/**
 * Where, and to whom, an ad or a placement may show.
 *
 * The properties fall into three groups, and *where each is decided* is the whole design (see
 * docs/plan.md, decision 1):
 *
 * - **Page rules** — site, section, URI, homepage, query string. The same for everybody who
 *   receives a given copy of a page, so they are decided on the server while it renders, and a
 *   cached copy stays right.
 * - **Visitor rules** — device, referrer, language, day and time, frequency cap. These differ
 *   between two people looking at the same cached copy, so they travel to the browser with each
 *   candidate and the runtime decides.
 * - **Account rules** — signed in, user group, country, region. These need the server *and* the
 *   visitor. With server delivery (Pro) they are decided exactly, in the uncached endpoint. With
 *   client delivery they are decided at render, and only ever by looking for a session cookie
 *   before asking Craft — so an anonymous visitor never has a session opened (which would end
 *   page caching for the whole site).
 *
 * Device and the page rules are Lite. Everything else is Pro, and {@see usesProConditions()} is
 * how the matcher fails closed on a downgrade.
 */
class Targeting extends ConfigModel
{
    public const string PAGES_ALL = 'all';

    public const string PAGES_HOME = 'home';

    public const string PAGES_INCLUDE = 'include';

    public const string AUTH_ANY = 'any';

    public const string AUTH_GUESTS = 'guests';

    public const string AUTH_MEMBERS = 'members';

    public const array DEVICES = ['mobile', 'tablet', 'desktop'];

    /** The keys Lite may change. A Lite save keeps the rest as a Pro licence left them. */
    public const array LITE_KEYS = ['pages', 'uriInclude', 'uriExclude', 'sectionUids', 'siteUids', 'devices'];

    // Page rules (Lite)

    public string $pages = self::PAGES_ALL;

    /** @var string[] URI patterns, `*` as a wildcard. Used when {@see} is `include`. */
    public array $uriInclude = [];

    /** @var string[] URI patterns never to show on, whatever else matched. */
    public array $uriExclude = [];

    /** @var string[] Section UIDs. Empty means any page, including pages that are not entries. */
    public array $sectionUids = [];

    /** @var string[] Site UIDs. Empty means every site. */
    public array $siteUids = [];

    // Visitor rules

    /** @var string[] Any of {@see DEVICES}. Empty means every device. Lite. */
    public array $devices = [];

    /** @var string[] Pro. The referrer must contain one of these. */
    public array $referrers = [];

    /** @var string[] Pro. Language prefixes (`en`, `de-AT`) matched against the browser's. */
    public array $languages = [];

    /** @var string[] Pro. Days of the week, `0` (Sunday) to `6`, in the site's time zone. */
    public array $days = [];

    /** Pro. `HH:MM`, in the site's time zone. */
    public ?string $timeFrom = null;

    public ?string $timeTo = null;

    /** Pro. At most this many impressions per visitor per {@see $frequencyHours}. 0 = no cap. */
    public int $frequencyCap = 0;

    public int $frequencyHours = 24;

    /** @var string[] Pro, decided on the server. `name` (present) or `name=value`. */
    public array $queryParams = [];

    // Account rules (Pro)

    public string $auth = self::AUTH_ANY;

    /** @var string[] */
    public array $userGroupUids = [];

    /** @var string[] ISO 3166 alpha-2 codes, from the CDN header or the geo database. */
    public array $countries = [];

    /** @var string[] ISO 3166-2 codes (`US-CA`, `DE-BY`), from the geo database. */
    public array $regions = [];

    #[Override]
    public function applyConfig(array $config): void
    {
        // A CP textarea posts one string; a stored config is already a list.
        foreach (['uriInclude', 'uriExclude', 'referrers', 'languages', 'queryParams', 'countries', 'regions'] as $key) {
            if (isset($config[$key]) && is_string($config[$key])) {
                $config[$key] = self::lines($config[$key]);
            }
        }

        // Checkbox groups post `''` (or nothing) when nothing is ticked.
        foreach (['sectionUids', 'siteUids', 'devices', 'days', 'userGroupUids'] as $key) {
            if (array_key_exists($key, $config) && ! is_array($config[$key])) {
                $config[$key] = in_array($config[$key], ['', null], true) ? [] : [(string) $config[$key]];
            }
        }

        parent::applyConfig($config);
    }

    #[Override]
    public function normalize(): void
    {
        $clean = static fn (array $values): array => array_values(array_unique(array_filter(
            array_map(static fn ($v) => is_scalar($v) ? trim((string) $v) : '', $values),
            static fn (string $v) => $v !== '',
        )));

        foreach (['uriInclude', 'uriExclude', 'sectionUids', 'siteUids', 'referrers', 'languages', 'queryParams', 'userGroupUids'] as $key) {
            $this->$key = $clean($this->$key);
        }

        $this->uriInclude = array_map(static fn (string $p) => trim($p, '/'), $this->uriInclude);
        $this->uriExclude = array_map(static fn (string $p) => trim($p, '/'), $this->uriExclude);
        $this->devices = array_values(array_intersect(self::DEVICES, $clean($this->devices)));
        $this->days = array_values(array_filter($clean($this->days), static fn (string $d) => ctype_digit($d) && (int) $d <= 6));
        $this->countries = array_map('strtoupper', $clean($this->countries));
        $this->regions = array_map('strtoupper', $clean($this->regions));
        $this->languages = array_map('strtolower', $this->languages);
        $this->timeFrom = $this->timeFrom !== null && trim($this->timeFrom) !== '' ? trim($this->timeFrom) : null;
        $this->timeTo = $this->timeTo !== null && trim($this->timeTo) !== '' ? trim($this->timeTo) : null;

        if ($this->frequencyCap < 0) {
            $this->frequencyCap = 0;
        }

        if ($this->frequencyHours < 1) {
            $this->frequencyHours = 24;
        }
    }

    #[Override]
    public function getRules(): array
    {
        return [
            'pages' => [Rule::in([self::PAGES_ALL, self::PAGES_HOME, self::PAGES_INCLUDE])],
            'auth' => [Rule::in([self::AUTH_ANY, self::AUTH_GUESTS, self::AUTH_MEMBERS])],
            'timeFrom' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'timeTo' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'frequencyCap' => ['integer', 'min:0', 'max:1000'],
            'frequencyHours' => ['integer', 'min:1', 'max:'.(24 * 90)],
            'countries.*' => ['regex:/^[A-Z]{2}$/'],
            'regions.*' => ['regex:/^[A-Z]{2}-[A-Z0-9]{1,3}$/'],
        ];
    }

    #[Override]
    public function getMessages(): array
    {
        return [
            'timeFrom.regex' => t('Use 24-hour time, like 09:30.', category: 'addi'),
            'timeTo.regex' => t('Use 24-hour time, like 09:30.', category: 'addi'),
            'countries.*.regex' => t('Countries are two-letter codes, like GB or US.', category: 'addi'),
            'regions.*.regex' => t('Regions look like US-CA or DE-BY.', category: 'addi'),
        ];
    }

    #[Override]
    protected function checks(): void
    {
        if ($this->pages === self::PAGES_INCLUDE && $this->uriInclude === []) {
            $this->addError('uriInclude', t('List at least one URI, or choose “All pages”.', category: 'addi'));
        }
    }

    /**
     * Whether anything here needs Pro.
     *
     * The answer a downgrade turns on: an ad carrying any of these does not serve on Lite, because
     * ignoring them would show a members-only or one-country campaign to everybody.
     */
    public function usesProConditions(): bool
    {
        return $this->referrers !== []
            || $this->languages !== []
            || $this->days !== []
            || $this->timeFrom !== null
            || $this->timeTo !== null
            || $this->frequencyCap > 0
            || $this->queryParams !== []
            || $this->auth !== self::AUTH_ANY
            || $this->userGroupUids !== []
            || $this->countries !== []
            || $this->regions !== [];
    }

    public function usesAccountConditions(): bool
    {
        return $this->auth !== self::AUTH_ANY || $this->userGroupUids !== [] || $this->countries !== [] || $this->regions !== [];
    }

    /**
     * The rules the browser decides, in the compact shape the runtime reads. Empty when there are
     * none, so a candidate with no visitor rules carries no `v` key at all.
     *
     * @return array<string, mixed>
     */
    public function browserRules(): array
    {
        return array_filter([
            'dev' => $this->devices,
            'ref' => $this->referrers,
            'lang' => $this->languages,
            'days' => array_map('intval', $this->days),
            'from' => $this->timeFrom,
            'to' => $this->timeTo,
            'cap' => $this->frequencyCap > 0 ? [$this->frequencyCap, $this->frequencyHours] : null,
        ], static fn ($v) => $v !== null && $v !== []);
    }

    /** One line for an index: where this shows. */
    public function summary(): string
    {
        $where = match ($this->pages) {
            self::PAGES_HOME => t('Homepage', category: 'addi'),
            self::PAGES_INCLUDE => t('{n} URI rules', ['n' => count($this->uriInclude)], category: 'addi'),
            default => t('All pages', category: 'addi'),
        };

        $extra = [];

        if ($this->sectionUids !== []) {
            $extra[] = t('{n} sections', ['n' => count($this->sectionUids)], category: 'addi');
        }

        if ($this->devices !== []) {
            $extra[] = implode('/', $this->devices);
        }

        if ($this->usesProConditions()) {
            $extra[] = t('visitor rules', category: 'addi');
        }

        return $extra ? $where.' · '.implode(' · ', $extra) : $where;
    }

    /** @return string[] */
    public static function lines(?string $value): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/[\r\n,]+/', (string) $value) ?: []),
            static fn ($v) => $v !== '',
        ));
    }
}
