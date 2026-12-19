<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Models;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Route\MatchedElement;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Http\Request;
use JustinHoltWeb\Addi\Plugin;
use JustinHoltWeb\Addi\Services\Geo;
use JustinHoltWeb\Addi\Services\Visitors;
use Throwable;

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

    /**
     * @param  string  $uri  No leading or trailing slash; the homepage is `''`.
     * @param  array<string, string>  $queryParams
     * @param  string|null  $country  Uppercase ISO code from the CDN header, if there is one.
     * @param  string|null  $region  ISO 3166-2 (`US-CA`), when something already knows it.
     * @param  string|null  $ip  The visitor's address, for the geo database (Pro). Never stored.
     */
    public function __construct(
        public readonly int $siteId,
        public readonly string $siteUid,
        public readonly string $uri,
        public readonly ?ElementInterface $element = null,
        public readonly array $queryParams = [],
        public readonly ?string $country = null,
        ?User $user = null,
        bool $userKnown = false,
        public readonly ?string $region = null,
        public readonly ?string $ip = null,
    ) {
        if ($userKnown) {
            $this->user = $user;
            $this->userResolved = true;
        }
    }

    public static function fromRequest(?Request $request = null): self
    {
        $site = Sites::getCurrentSite();
        $request ??= request();

        $matched = null;

        try {
            $found = MatchedElement::get();
            $matched = $found instanceof ElementInterface ? $found : null;
        } catch (Throwable) {
        }

        $header = (string) Plugin::getInstance()->getSettings()->countryHeader;
        $country = $header !== '' ? strtoupper(trim((string) $request->header($header))) : '';

        $query = [];

        foreach ($request->query() as $name => $value) {
            if (is_array($value)) {
                $value = reset($value);
            }

            $query[(string) $name] = is_scalar($value) ? (string) $value : '';
        }

        return new self(
            siteId: (int) $site->id,
            siteUid: (string) $site->uid,
            uri: trim($request->craftPath(), '/'),
            element: $matched,
            queryParams: $query,
            country: preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            ip: $request->ip(),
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
        if (! $this->geoResolved) {
            $this->geoResolved = true;

            if ($this->ip !== null && Plugin::getInstance()->isPro()) {
                $found = app(Geo::class)->lookup($this->ip);
                $this->geoCountry = $found['country'] ?? null;
                $this->geoRegion = $found['region'] ?? null;
            }
        }

        return [$this->geoCountry, $this->geoRegion];
    }

    /**
     * The signed-in user — resolved on first use, and only by looking for a session cookie
     * before asking Craft. Asking Craft starts a session, and a session ends page caching.
     */
    public function user(): ?User
    {
        if (! $this->userResolved) {
            $this->user = app(Visitors::class)->identityIfSignedIn();
            $this->userResolved = true;
        }

        return $this->user;
    }
}
