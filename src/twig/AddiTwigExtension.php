<?php

declare(strict_types=1);

namespace justinholtweb\addi\twig;

use Craft;
use justinholtweb\addi\Plugin;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFilter;

/**
 * `{{ entry.body|addiContent }}` — the content placements, applied to this content.
 *
 * More reliable than the injector's container search, because the template says exactly where
 * the article is. Placements applied here are marked done for the request, so the injector does
 * not place them a second time.
 */
class AddiTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('addiContent', [$this, 'content'], ['is_safe' => ['html']]),
        ];
    }

    public function content(mixed $html): Markup
    {
        $html = (string)$html;
        $plugin = Plugin::getInstance();

        if ($plugin === null) {
            return new Markup($html, Craft::$app->charset);
        }

        return new Markup($plugin->injector->applyToFragment($html), Craft::$app->charset);
    }
}
