<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Twig;

use Illuminate\Support\HtmlString;
use Override;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ entry.body|addiContent }}` — the content placements, applied to this content.
 *
 * More reliable than the injector's container search, because the template says exactly where
 * the article is. Placements applied here are marked done for the request, so the injector does
 * not place them a second time. Blade's `@addiContent($html)` is the same call.
 */
class AddiTwigExtension extends AbstractExtension
{
    #[Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('addiContent', [$this, 'content'], ['is_safe' => ['html']]),
        ];
    }

    public function content(mixed $html): HtmlString
    {
        return app(AddiVariable::class)->content($html);
    }
}
