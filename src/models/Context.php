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
