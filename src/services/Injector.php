<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Addi\Helpers\HtmlSplicer;
use JustinHoltWeb\Addi\Http\Middleware\InjectAds;
use JustinHoltWeb\Addi\Models\Context;
use JustinHoltWeb\Addi\Models\Placement;
use JustinHoltWeb\Addi\Plugin;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Splices automatic placements, and the runtime, into finished pages.
 *
 * A middleware on Craft's site group ({@see InjectAds}) rather
 * than `{{ head() }}`/`{{ endBody() }}`, because plenty of real Craft sites call neither, and a
 * plugin whose headline feature silently does nothing there is worse than one that rewrites a
 * string carefully.
 *
 * Carefully means the family convention (`plugin-response-injection`, PWA's `Injector`): leave
 * alone anything that is not a page the site rendered as a page — console, CP, action and Ajax
 * requests, previews, errors, redirects, anything whose Content-Type is not HTML (a `.json.twig`
 * template is still a template response), documents whose CSP carries `sandbox` (another plugin's
 * frame document) and AMP documents. Every hook fails quiet: an ad is never worth a 500.
 */
class Injector
{
    /** @var array<string, true> Placement uids a template already placed through `|addiContent`. */
    private array $consumed = [];

    public function handleResponse(Request $request, Response $response): void
    {
        try {
            $this->inject($request, $response);
        } catch (Throwable $e) {
            Log::error('Addi could not inject ads: '.$e->getMessage());
        }
    }

    public function inject(Request $request, Response $response): void
    {
        $settings = Plugin::getInstance()->getSettings();

        if (! $settings->enabled || ! $settings->autoInject || ! $this->isPageResponse($request, $response)) {
            return;
        }

        $html = $response->getContent();

        if (! is_string($html) || $html === '' || stripos($html, '</body>') === false) {
            return;
        }

        // An AMP page may not carry Addi's runtime (or any script of its own); it prints AMP
        // markup through craft.addi.ampPlacement() instead.
        if (Amp::isAmpDocument($html)) {
            return;
        }

        $context = Context::fromRequest($request);

        if (app(Matcher::class)->isExcluded($context->uri)) {
            return;
        }

        $original = $html;
        $html = $this->applyPlacements($html, $context, false);

        if ($this->needsRuntime($html)) {
            $html = HtmlSplicer::beforeBodyEnd($html, app(Renderer::class)->runtimeTags(
                $this->cspNonce($response, 'script'),
                $this->cspNonce($response, 'style'),
            )) ?? $html;
        }

        if ($html === $original) {
            return;
        }

        $response->setContent($html);

        // A length stamped before this ran would truncate the page at exactly the byte the splice
        // started.
        if ($response->headers->has('content-length')) {
            $response->headers->set('content-length', (string) strlen($html));
        }
    }

    /**
     * Applies the automatic placements to a page (or, with `$fragment`, the content placements to
     * one piece of content passed through `|addiContent`).
     */
    public function applyPlacements(string $html, Context $context, bool $fragment): string
    {
        $renderer = app(Renderer::class);
        $settings = Plugin::getInstance()->getSettings();

        foreach (app(Placements::class)->getAllPlacements() as $placement) {
            if (! $placement->isAutomatic() || isset($this->consumed[(string) $placement->uid])) {
                continue;
            }

            if ($fragment && ! $placement->isContent()) {
                continue;
            }

            if ($placement->isCode()) {
                $markup = $renderer->codeBlock($placement, $context);

                if ($markup === '') {
                    continue;
                }

                $html = ($placement->type === Placement::TYPE_HEAD_CODE
                    ? HtmlSplicer::beforeHeadEnd($html, $markup)
                    : HtmlSplicer::beforeBodyEnd($html, $markup)) ?? $html;

                continue;
            }

            $markup = $renderer->placementSlot($placement, $context);

            if ($markup === '') {
                continue;
            }

            if ($placement->isBodyEnd()) {
                $html = HtmlSplicer::beforeBodyEnd($html, $markup) ?? $html;

                continue;
            }

            $range = $fragment
                ? [0, strlen($html)]
                : HtmlSplicer::findContainer($html, $placement->selector !== '' ? $placement->selector : $settings->getContentSelector());

            if ($range === null) {
                continue;
            }

            [$start, $end] = $range;

            if ($placement->type === Placement::TYPE_BEFORE_CONTENT) {
                $html = HtmlSplicer::insertAt($html, $start, $markup);
            } elseif ($placement->type === Placement::TYPE_AFTER_CONTENT) {
                $html = HtmlSplicer::insertAt($html, $end, $markup);
            } else {
                $html = $this->afterParagraph($html, $start, $end, $placement, $markup);
            }

            if ($fragment) {
                $this->consumed[(string) $placement->uid] = true;
            }
        }

        return $html;
    }

    private function afterParagraph(string $html, int $start, int $end, Placement $placement, string $markup): string
    {
        $ends = HtmlSplicer::paragraphEnds($html, $start, $end);
        $count = count($ends);

        if ($placement->minParagraphs > 0 && $count < $placement->minParagraphs) {
            return $html;
        }

        if ($count >= $placement->paragraph) {
            return HtmlSplicer::insertAt($html, $ends[$placement->paragraph - 1], $markup);
        }

        return $placement->fallbackToEnd ? HtmlSplicer::insertAt($html, $end, $markup) : $html;
    }

    /** For `|addiContent`: the content placements, applied to this fragment. */
    public function applyToFragment(string $html): string
    {
        if (! Plugin::getInstance()->getSettings()->enabled || app()->runningInConsole() || request()->isCpRequest()) {
            return $html;
        }

        return $this->applyPlacements($html, Context::fromRequest(), true);
    }

    public function needsRuntime(string $html): bool
    {
        return (str_contains($html, 'data-addi-slot') || str_contains($html, 'data-addi-code'))
            && ! str_contains($html, 'data-addi-runtime');
    }

    /**
     * Whether a response is a page the site rendered as a page.
     */
    public function isPageResponse(Request $request, Response $response): bool
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return false;
        }

        if ($request->isCpRequest() || $request->isActionRequest()) {
            return false;
        }

        if ($request->ajax() || $request->header('X-Inertia') !== null || app(Visitors::class)->isPreview($request)) {
            return false;
        }

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return false;
        }

        if (! $response->isSuccessful()) {
            return false;
        }

        $contentType = strtolower((string) $response->headers->get('content-type'));

        if ($contentType !== '' && ! str_contains($contentType, 'text/html')) {
            return false;
        }

        foreach ($this->cspHeaders($response) as $policy) {
            foreach (explode(';', strtolower($policy)) as $directive) {
                if (preg_match('/^\s*sandbox(\s|$)/', $directive)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The nonce a page's CSP admits scripts (or styles) with, so Addi's own tags carry it.
     *
     * Read from `script-src-elem`, then `script-src`, then `default-src` — the order a browser
     * falls back through.
     */
    public function cspNonce(Response $response, string $kind = 'script'): ?string
    {
        $order = [$kind.'-src-elem', $kind.'-src', 'default-src'];

        foreach ($this->cspHeaders($response) as $policy) {
            $directives = [];

            foreach (explode(';', $policy) as $directive) {
                $parts = preg_split('/\s+/', trim($directive)) ?: [];
                $name = strtolower((string) array_shift($parts));

                if ($name !== '') {
                    $directives[$name] = $parts;
                }
            }

            foreach ($order as $name) {
                if (! isset($directives[$name])) {
                    continue;
                }

                foreach ($directives[$name] as $source) {
                    if (preg_match("/^'nonce-([A-Za-z0-9+\/=_\-]+)'$/", $source, $m)) {
                        return $m[1];
                    }
                }

                // The first directive present is the one that governs; a nonce elsewhere does not.
                break;
            }
        }

        return null;
    }

    /** @return string[] */
    private function cspHeaders(Response $response): array
    {
        return array_map('strval', array_filter($response->headers->all('content-security-policy'), 'is_string'));
    }

    public function reset(): void
    {
        $this->consumed = [];
    }
}
