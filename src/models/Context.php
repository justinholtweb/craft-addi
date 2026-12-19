<?php

declare(strict_types=1);

namespace justinholtweb\addi\models;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\web\Request as WebRequest;
use justinholtweb\addi\Plugin;

/**
 * Everything the matcher may know about the page being rendered.
 *
 * A value object rather than reads scattered through the matcher, so "does this ad show on
 * `blog/*`, in the News section, on the second site" can be asked in a test without an HTTP
 * request — and so it is obvious which facts are page facts (safe to bake into a cached copy) and
 * which are visitor facts (resolved lazily, and only by the account rules).
 */
class Context
{
    private bool $userResolved = false;
    private ?User $user = null;
    private bool $geoResolved = false;
    private ?string $geoCountry = null;
    private ?string $geoRegion = null;

    public function __construct(
        public readonly int $siteId,
        public readonly string $siteUid,
        /** No leading or trailing slash; the homepage is `''`. */
        public readonly string $uri,
        public readonly ?ElementInterface $element = null,
        /** @var array<string, string> */
        public readonly array $queryParams = [],
        /** Uppercase ISO code from the CDN header, if there is one. */
        public readonly ?string $country = null,
        ?User $user = null,
        bool $userKnown = false,
        /** ISO 3166-2 (`US-CA`), when something already knows it. */
        public readonly ?string $region = null,
        /** The visitor's address, for the geo database (Pro). Never stored. */
        public readonly ?string $ip = null,
    ) {
        if ($userKnown) {
            $this->user = $user;
            $this->userResolved = true;
        }
    }

    public static function fromRequest(): self
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $request = Craft::$app->getRequest();
        $matched = Craft::$app->getUrlManager()->getMatchedElement();
        $web = $request instanceof WebRequest;

        $header = Plugin::getInstance()->getSettings()->countryHeader;
        $country = $web && $header !== '' ? strtoupper(trim((string)$request->getHeaders()->get($header))) : '';

        return new self(
            siteId: (int)$site->id,
            siteUid: (string)$site->uid,
            uri: $web ? trim($request->getPathInfo(), '/') : '',
            element: $matched instanceof ElementInterface ? $matched : null,
            queryParams: $web ? array_map(
                static fn($value) => is_array($value) ? (string)reset($value) : (string)$value,
                $request->getQueryParams(),
            ) : [],
            country: preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            ip: $web ? $request->getUserIP() : null,
        );
    }

    public function isHomepage(): bool
    {
        return $this->uri === '' || $this->uri === '__home__';
    }

    public function sectionUid(): ?string
    {
        return $this->element instanceof Entry ? $this->element->getSection()?->uid : null;
    }

    /**
     * The visitor's country: the CDN header when there is one, else the geo database (Pro).
     * Looked up on first use only, so a page with no country rule never touches the database.
     */
    public function country(): ?string
    {
        return $this->country ?? $this->geo()[0];
    }

    /** The visitor's region as ISO 3166-2 (`US-CA`), from the geo database (Pro). */
    public function region(): ?string
    {
        return $this->region ?? $this->geo()[1];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function geo(): array
    {
        if (!$this->geoResolved) {
            $this->geoResolved = true;
            $plugin = Plugin::getInstance();

            if ($this->ip !== null && $plugin->isPro()) {
                $found = $plugin->geo->lookup($this->ip);
                $this->geoCountry = $found['country'] ?? null;
                $this->geoRegion = $found['region'] ?? null;
            }
        }

        return [$this->geoCountry, $this->geoRegion];
    }

    /**
     * The signed-in user — resolved on first use, and only by looking for a session cookie
     * before asking Craft. Asking Craft opens a session, and a session ends page caching.
     */
    public function user(): ?User
    {
        if (!$this->userResolved) {
            $this->user = Plugin::getInstance()->visitors->identityIfSignedIn();
            $this->userResolved = true;
        }

        return $this->user;
    }
}
